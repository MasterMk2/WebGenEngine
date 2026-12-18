<?php
// Pages put at the site's root while the live edition is private (2026-12-07, editions.md §5.2):
// "ただいま公開を停止しています" at the root and at each path the live edition wrote there, while its
// real pages are written where no web server serves them. As the pages a switch puts (MovedPages):
// kept in a table of the server (the first edition's database), never in an edition's ledger of
// files, so --rebuild never touches them; only those as they were put (their SHA-256 the same) are
// WGE's, and taken away again. Spec: docs/design/editions.md §5.2.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class StoppedPages
{
    public const TABLE = 'stopped_pages';

    public function __construct(
        /** The first edition's database, where the server's tables are */
        private readonly PDO $db,
    ) {
    }

    public function exists(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::TABLE . "'")->fetchColumn() !== false;
    }

    /** Every page put, by path from the site's root: its SHA-256. @return array<string, string> */
    public function all(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT path, sha256 FROM ' . self::TABLE . ' ORDER BY path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['path']] = (string) $r['sha256'];
        }
        return $out;
    }

    /** Whether the file at $file (the root's $path) is a page put here, as it was put. */
    public function isStopped(string $path, string $file): bool
    {
        if (!is_file($file) || is_link($file) || !$this->exists()) {
            return false;
        }
        $q = $this->db->prepare('SELECT sha256 FROM ' . self::TABLE . ' WHERE path = ?');
        $q->execute([$path]);
        $sha = $q->fetchColumn();
        return is_string($sha) && hash_equals($sha, (string) hash_file('sha256', $file));
    }

    /** Rows put: the table is made by the first. In the caller's transaction, if any. @param array<string, string> $rows path => SHA-256 */
    public function record(array $rows): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS stopped_pages (path TEXT PRIMARY KEY, sha256 TEXT NOT NULL)');
        $q = $this->db->prepare('INSERT OR REPLACE INTO ' . self::TABLE . ' (path, sha256) VALUES (?, ?)');
        foreach ($rows as $path => $sha) {
            $q->execute([(string) $path, $sha]);
        }
    }

    /** No page is put any more (the rows go; the files are the caller's). */
    public function clear(): void
    {
        if ($this->exists()) {
            $this->db->exec('DELETE FROM ' . self::TABLE);
        }
    }

    /**
     * Takes away the pages put that are as they were put (another file at a path is left: no longer
     * WGE's), and every row. Returns the paths taken away.
     *
     * @return list<string>
     */
    public function takeAway(string $root): array
    {
        $out = [];
        foreach (array_keys($this->all()) as $path) {
            if ($this->isStopped($path, $root . '/' . $path)) {
                self::removeFile($root, $path);
                $out[] = $path;
            }
        }
        $this->clear();
        return $out;
    }

    /**
     * The rows and the bytes of the pages that are as they were put, before they are changed: a
     * failure puts them back with restore().
     *
     * @return array{rows: array<string, string>, bytes: array<string, string>}
     */
    public function snapshot(string $root): array
    {
        $rows = $this->all();
        $bytes = [];
        foreach ($rows as $path => $sha) {
            if ($this->isStopped($path, $root . '/' . $path)) {
                $bytes[$path] = (string) file_get_contents($root . '/' . $path);
            }
        }
        return ['rows' => $rows, 'bytes' => $bytes];
    }

    /** Puts back what snapshot() kept: each page where nothing is, then the rows as they were. */
    public function restore(array $snapshot, string $root): void
    {
        foreach ($snapshot['bytes'] as $path => $bytes) {
            $file = $root . '/' . $path;
            if (!file_exists($file) && !is_link($file)) {
                MovedPages::write($file, $bytes);
            }
        }
        if ($snapshot['rows'] === [] && !$this->exists()) {
            return;
        }
        // The write lock first: clear() reads whether the table is there (operations.md §8.2.2).
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->clear();
            $this->record($snapshot['rows']);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The page put (editions.md §5.2): the same at every path, so it has no link to another; no
     * script; noindex, nofollow. Its words are made from the site's name ($name in Japanese, $nameEn
     * in English); with English among the site's languages, it says so in English too.
     */
    public static function page(string $name, ?string $nameEn): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $english = $nameEn === null ? '' : '<p lang="en">' . $h($nameEn) . ' is not available at the moment.</p>' . "\n";
        return "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . $h($name) . "（公開を停止しています）</title>\n"
            . "<meta name=\"robots\" content=\"noindex, nofollow\">\n"
            . "</head>\n<body>\n"
            . '<p>' . $h($name) . "は、ただいま公開を停止しています。</p>\n"
            . $english
            . "</body>\n</html>\n";
    }

    /** The page's words from the site's settings (Editions::checkSettings): its name in Japanese, and in English when it has English. */
    public static function pageFor(array $checked): string
    {
        [$ja, $en] = self::namesFor($checked);
        return self::page($ja, $en);
    }

    /**
     * The site's name in Japanese, and in English when English is among its languages (null when
     * not), from its settings (Editions::checkSettings): the blog's name where the site has none.
     * The top page put at the root says them too (TopPage, editions.md §14.6).
     *
     * @return array{0: string, 1: string|null}
     */
    public static function namesFor(array $checked): array
    {
        $langs = $checked['langs'] ?? null;
        $main = $langs[0] ?? 'ja';
        $siteName = $checked['siteName'] !== '' ? $checked['siteName'] : $checked['blogTitle'];
        $names = $checked['names'] ?? [];
        $ja = $main === 'ja' ? $siteName : ($names['ja'] ?? $siteName);
        $en = $langs !== null && in_array('en', $langs, true) ? ($main === 'en' ? $siteName : ($names['en'] ?? $siteName)) : null;
        return [$ja, $en];
    }

    /** Removes $root/$path, then the folders it leaves empty, up to $root. */
    public static function removeFile(string $root, string $path): void
    {
        if (is_file($root . '/' . $path) || is_link($root . '/' . $path)) {
            unlink($root . '/' . $path);
        }
        for ($sub = dirname($path); $sub !== '.' && $sub !== ''; $sub = dirname($sub)) {
            $full = $root . '/' . $sub;
            if (!is_dir($full) || (scandir($full) ?: []) !== ['.', '..']) {
                break;
            }
            rmdir($full);
        }
    }
}
