<?php
// Pages moved by a switch (2026-12-05, editions.md §9.2): where a page leaves the site's root for
// a past edition's folder, a small page is put in its place that sends the reader on to it. They
// are kept in a table of the server (the first edition's database), never in an edition's ledger
// of files, so --rebuild never touches them; the live edition may write a page over one that is
// as it was put (its SHA-256 the same), and its row goes. Spec: docs/design/editions.md §9.2.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class MovedPages
{
    public const TABLE = 'moved_pages';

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
        $this->db->beginTransaction();
        try {
            $this->make();
            $this->db->exec('DELETE FROM ' . self::TABLE);
            $this->record($snapshot['rows']);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The page put at $path (a path from the site's root ending in .html) for one moved to
     * $archivePath/$path, the past edition named $label (editions.md §9.2): no script; noindex; its
     * address in the past folder as canonical (with the site's URL); sent on at once by refresh, and
     * a link. A folder's index.html goes to the folder; under en/ it says so in English too.
     */
    public static function page(string $path, string $archivePath, string $label, ?string $siteUrl): string
    {
        $target = $archivePath . '/' . Site::addressOf($path);
        $relative = str_repeat('../', Site::depth($path)) . $target;
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $canonical = $siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) === 1
            ? '<link rel="canonical" href="' . $h(rtrim($siteUrl, '/') . '/' . $target) . '">' . "\n"
            : '';
        $english = str_starts_with($path, 'en/')
            ? '<p lang="en">This page has moved to “' . $h($label) . '” (' . $h($archivePath) . '/). <a href="' . $h($relative) . '">Open the page</a></p>' . "\n"
            : '';
        return "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "<title>このページは移りました</title>\n"
            . "<meta name=\"robots\" content=\"noindex\">\n"
            . $canonical
            . '<meta http-equiv="refresh" content="0; url=' . $h($relative) . '">' . "\n"
            . "</head>\n<body>\n"
            . '<p>このページは「' . $h($label) . '」（' . $h($archivePath) . '/）へ移りました。<a href="' . $h($relative) . '">移った先のページを開く</a></p>' . "\n"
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
