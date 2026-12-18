<?php
// Pages moved by a switch (2026-12-05, editions.md §9.2): where a page leaves the site's root for
// a past edition's folder, a small page is put in its place that sends the reader on to it. They
// are kept in a table of the server (the first edition's database), never in an edition's ledger
// of files, so --rebuild never touches them; the live edition may write a page over one that is
// as it was put (its SHA-256 the same), and its row goes. While the past edition they lead to is
// private (2026-12-07, editions.md §5.1), they are taken off the root, their rows and bytes kept
// apart (moved_pages_hidden), and put back when it is shown again. Spec: docs/design/editions.md §9.2.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class MovedPages
{
    public const TABLE = 'moved_pages';
    /** The pages put for a past edition that is private now: off the root, kept to be put back (§5.1). */
    public const HIDDEN = 'moved_pages_hidden';

    public function __construct(
        /** The first edition's database, where the server's tables are */
        private readonly PDO $db,
    ) {
    }

    public function exists(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::TABLE . "'")->fetchColumn() !== false;
    }

    /**
     * Every page put, by path from the site's root.
     *
     * @return array<string, array{path: string, archive_path: string, switch_n: int, sha256: string}>
     */
    public function all(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT path, archive_path, switch_n, sha256 FROM ' . self::TABLE . ' ORDER BY path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['path']] = ['path' => (string) $r['path'], 'archive_path' => (string) $r['archive_path'], 'switch_n' => (int) $r['switch_n'], 'sha256' => (string) $r['sha256']];
        }
        return $out;
    }

    /**
     * Whether the file at $file (the site's root's $path) is a page this table put, as it was put:
     * then the live edition may write over it (Api::mayWrite), and a switch counts it as free.
     */
    public function isStub(string $path, string $file): bool
    {
        if (!is_file($file) || is_link($file) || !$this->exists()) {
            return false;
        }
        $q = $this->db->prepare('SELECT sha256 FROM ' . self::TABLE . ' WHERE path = ?');
        $q->execute([$path]);
        $sha = $q->fetchColumn();
        return is_string($sha) && hash_equals($sha, (string) hash_file('sha256', $file));
    }

    /** The live edition wrote a file at $path (Api::writeOwned): a page put there is gone. */
    public function written(string $path): void
    {
        if ($this->exists()) {
            $this->db->prepare('DELETE FROM ' . self::TABLE . ' WHERE path = ?')->execute([$path]);
        }
    }

    /**
     * Rows put (or put again): the table is made by the first. In the caller's transaction, if any.
     *
     * @param iterable<array{path: string, archive_path: string, switch_n: int, sha256: string}> $rows
     */
    public function record(iterable $rows): void
    {
        $this->make();
        $q = $this->db->prepare('INSERT OR REPLACE INTO ' . self::TABLE . ' (path, archive_path, switch_n, sha256) VALUES (?, ?, ?, ?)');
        foreach ($rows as $r) {
            $q->execute([$r['path'], $r['archive_path'], $r['switch_n'], $r['sha256']]);
        }
    }

    /** @param list<string> $paths */
    public function forget(array $paths): void
    {
        if ($paths === [] || !$this->exists()) {
            return;
        }
        $q = $this->db->prepare('DELETE FROM ' . self::TABLE . ' WHERE path = ?');
        foreach ($paths as $path) {
            $q->execute([$path]);
        }
    }

    /**
     * The rows as they are and the bytes of the pages that are as they were put, before a switch or
     * its undo changes them: a failure puts them back with restore().
     *
     * @return array{rows: array<string, array{path: string, archive_path: string, switch_n: int, sha256: string}>, bytes: array<string, string>, made: bool}
     */
    public function snapshot(string $root): array
    {
        $rows = $this->all();
        $bytes = [];
        foreach ($rows as $path => $row) {
            if ($this->isStub($path, $root . '/' . $path)) {
                $bytes[$path] = (string) file_get_contents($root . '/' . $path);
            }
        }
        return ['rows' => $rows, 'bytes' => $bytes, 'made' => $this->exists()];
    }

    /**
     * Puts back what snapshot() kept: each page where nothing is (a page that is there as it was is
     * left; another file is never written over), then the rows as they were.
     */
    public function restore(array $snapshot, string $root): void
    {
        foreach ($snapshot['bytes'] as $path => $bytes) {
            $file = $root . '/' . $path;
            if (!file_exists($file) && !is_link($file)) {
                self::write($file, $bytes);
            }
        }
        if (!$snapshot['made'] && !$this->exists()) {
            return;
        }
        // The write lock first: make() reads when the table is there (operations.md §8.2.1).
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->make();
            $this->db->exec('DELETE FROM ' . self::TABLE);
            $this->record($snapshot['rows']);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The page put at $path (a path from the site's root ending in .html) for one moved to
     * $archivePath/$path, the past edition named $label (editions.md §9.2): no script; noindex; its
     * address in the past folder as canonical (with the site's URL); sent on at once by refresh, and
     * a link. A folder's index.html goes to the folder; under en/ it says so in English too. With
     * $base (an edition's address of its own, Editions::hostUrlOf; the move to folders alone gives
     * one, §14.11.4), it sends to the page there instead, its canonical address too. With $up, the
     * page is put $up folders below the site's root, at <those folders>/$path (the old folder of an
     * edition whose public folder was renamed, edition-rename.md §4.3): its way to the site's root is
     * that much longer; what it says and where it sends are the same.
     */
    public static function page(string $path, string $archivePath, string $label, ?string $siteUrl, ?string $base = null, int $up = 0): string
    {
        $target = $archivePath . '/' . Site::addressOf($path);
        $relative = str_repeat('../', Site::depth($path) + max(0, $up)) . $target;
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $canonical = $siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) === 1
            ? '<link rel="canonical" href="' . $h(rtrim($siteUrl, '/') . '/' . $target) . '">' . "\n"
            : '';
        // At the edition's address of its own (editions.md §14.11.4): there, and its canonical address.
        $where = $archivePath . '/';
        if ($base !== null && preg_match('#^https?://[a-z0-9.-]+(?::[0-9]{1,5})?/$#D', $base) === 1) {
            $relative = $base . Site::addressOf($path);
            $canonical = '<link rel="canonical" href="' . $h($relative) . '">' . "\n";
            $where = $base;
        }
        $english = str_starts_with($path, 'en/')
            ? '<p lang="en">This page has moved to “' . $h($label) . '” (' . $h($where) . '). <a href="' . $h($relative) . '">Open the page</a></p>' . "\n"
            : '';
        return "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "<title>このページは移転しました</title>\n"
            . "<meta name=\"robots\" content=\"noindex\">\n"
            . $canonical
            . '<meta http-equiv="refresh" content="0; url=' . $h($relative) . '">' . "\n"
            . "</head>\n<body>\n"
            . '<p>このページは「' . $h($label) . '」（' . $h($where) . '）へ移転しました。<a href="' . $h($relative) . '">移転先のページを開く</a></p>' . "\n"
            . $english
            . "</body>\n</html>\n";
    }

    /** Writes a page put by a switch: its folders first, then the file in one rename. */
    public static function write(string $file, string $bytes): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $bytes) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ' . basename($file));
        }
    }

    // ------------------------------------------------------------ a private past edition's (editions.md §5.1)

    /**
     * The pages kept apart while their past edition is private, by path (with their bytes).
     *
     * @return array<string, array{path: string, archive_path: string, switch_n: int, sha256: string, html: string}>
     */
    public function hidden(): array
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::HIDDEN . "'")->fetchColumn() === false) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT path, archive_path, switch_n, sha256, html FROM ' . self::HIDDEN . ' ORDER BY path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['path']] = ['path' => (string) $r['path'], 'archive_path' => (string) $r['archive_path'], 'switch_n' => (int) $r['switch_n'], 'sha256' => (string) $r['sha256'], 'html' => (string) $r['html']];
        }
        return $out;
    }

    /**
     * Pages kept apart, not put at the root (a switch that makes a private live edition past, or
     * hide()): the table is made by the first. In the caller's transaction, if any.
     *
     * @param iterable<array{path: string, archive_path: string, switch_n: int, sha256: string, html: string}> $rows
     */
    public function recordHidden(iterable $rows): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS moved_pages_hidden (
            path TEXT PRIMARY KEY,
            archive_path TEXT NOT NULL,
            switch_n INTEGER NOT NULL,
            sha256 TEXT NOT NULL,
            html TEXT NOT NULL
        )');
        $q = $this->db->prepare('INSERT OR REPLACE INTO ' . self::HIDDEN . ' (path, archive_path, switch_n, sha256, html) VALUES (?, ?, ?, ?, ?)');
        foreach ($rows as $r) {
            $q->execute([$r['path'], $r['archive_path'], $r['switch_n'], $r['sha256'], $r['html']]);
        }
    }

    /**
     * Takes the pages put for $archivePath off the root, those as they were put (another is no
     * longer WGE's, and stays), their rows and bytes kept apart. Returns the paths taken off.
     *
     * @return list<string>
     */
    public function hide(string $archivePath, string $root): array
    {
        $rows = [];
        foreach ($this->all() as $path => $row) {
            if ($row['archive_path'] === $archivePath && $this->isStub($path, $root . '/' . $path)) {
                $rows[$path] = $row + ['html' => (string) file_get_contents($root . '/' . $path)];
            }
        }
        if ($rows === []) {
            return [];
        }
        // The write lock first: recordHidden() reads when its table is there (operations.md §8.2.1).
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->recordHidden($rows);
            $this->forget(array_keys($rows));
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        foreach (array_keys($rows) as $path) {
            StoppedPages::removeFile($root, (string) $path);
        }
        return array_map('strval', array_keys($rows));
    }

    /**
     * Puts the pages kept apart for $archivePath back at the root where nothing is (a path a page
     * of the live edition took meanwhile keeps that page: the one kept goes). Returns [put back,
     * dropped].
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public function show(string $archivePath, string $root): array
    {
        $put = [];
        $dropped = [];
        foreach ($this->hidden() as $path => $row) {
            if ($row['archive_path'] !== $archivePath) {
                continue;
            }
            $file = $root . '/' . $path;
            if (file_exists($file) || is_link($file) || !self::linkFree($root, $path)) {
                $dropped[] = $path;
                continue;
            }
            self::write($file, $row['html']);
            $put[] = $path;
        }
        if ($put === [] && $dropped === []) {
            return [[], []];
        }
        $hidden = $this->hidden();
        // The write lock first: record() reads when the table is there (operations.md §8.2.1).
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->record(array_map(static fn (string $p): array => ['path' => $p, 'archive_path' => $hidden[$p]['archive_path'], 'switch_n' => $hidden[$p]['switch_n'], 'sha256' => hash('sha256', $hidden[$p]['html'])], $put));
            $q = $this->db->prepare('DELETE FROM ' . self::HIDDEN . ' WHERE path = ?');
            foreach (array_merge($put, $dropped) as $path) {
                $q->execute([$path]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return [array_map('strval', $put), array_map('strval', $dropped)];
    }

    /** The rows of pages kept apart at $paths taken away (no file is there to take). In the caller's transaction, if any. @param list<string> $paths */
    public function forgetHidden(array $paths): void
    {
        if ($paths === [] || $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::HIDDEN . "'")->fetchColumn() === false) {
            return;
        }
        $q = $this->db->prepare('DELETE FROM ' . self::HIDDEN . ' WHERE path = ?');
        foreach ($paths as $path) {
            $q->execute([$path]);
        }
    }

    /** The pages kept apart as they are, for restoreHidden(). @return array{made: bool, rows: array<string, array<string, mixed>>} */
    public function hiddenSnapshot(): array
    {
        return ['made' => $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::HIDDEN . "'")->fetchColumn() !== false, 'rows' => $this->hidden()];
    }

    /** The pages kept apart as hiddenSnapshot() said (the rows only; the files are restore()'s). */
    public function restoreHidden(array $snapshot): void
    {
        if (!$snapshot['made'] && $this->hiddenSnapshot()['made'] === false) {
            return;
        }
        // The write lock first: recordHidden() reads when its table is there (operations.md §8.2.1).
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->recordHidden([]);
            $this->db->exec('DELETE FROM ' . self::HIDDEN);
            $this->recordHidden($snapshot['rows']);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Whether no folder on the way to $root/$path is a link (a page is never written outside the site). */
    private static function linkFree(string $root, string $path): bool
    {
        $at = $root;
        foreach (explode('/', $path) as $part) {
            $at .= '/' . $part;
            if (is_link($at)) {
                return false;
            }
        }
        return true;
    }

    private function make(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS moved_pages (
            path TEXT PRIMARY KEY,
            archive_path TEXT NOT NULL,
            switch_n INTEGER NOT NULL,
            sha256 TEXT NOT NULL
        )');
    }
}
