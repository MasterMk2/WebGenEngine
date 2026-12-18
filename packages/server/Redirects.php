<?php
// Redirects from old addresses (docs/design/redirects.md): where a WordPress export's post, page,
// category or tag was (wp-import.md §5.3), or where a published page was before its path changed
// (site.md §3), goes on to where it is now. Each is kept by what it leads to (a page's id or a
// category's or tag's), so it follows that one when it moves again, and stops while it is not
// published. Api decides which go out (only where no page, file or folder of the site's is) and
// writes them twice: a 301 in WebGenEngine's block of the site's .htaccess (Htaccess::site; ASCII
// addresses only), and a small page at the old address that sends the reader on (meta refresh,
// canonical, a link), in the ledger of the site's files, for a server that does not read .htaccess.
// Where the server keeps editions, none goes out (Api stops them; their folders a switch moves).

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Redirects
{
    public const TABLE = 'redirects';
    /** Old addresses kept at most: an import adds no more past it (said in its report). */
    public const MAX_ROWS = 10_000;
    /** 301 lines in the site's .htaccess at most: Apache reads that file on every request (redirects.md §4). */
    public const MAX_LINES = 1_000;
    /** Pages put at old addresses at most: some servers limit the files of an account (requirements R7). */
    public const MAX_PAGES = 5_000;
    /** An address in a 301 line at most, in bytes (the block stays far under what the security status reads). */
    public const MAX_LINE_PATH = 255;
    /** An old address kept at most, in bytes. */
    public const MAX_PATH = 1_000;
    /** How each came to be: a WordPress import, or a published page's path that changed. */
    public const ORIGINS = ['import', 'moved'];
    /** A name a web server may run, whatever its case: never a folder or a file of a page put here. */
    private const SCRIPT_NAME = '/\.(php[0-9]*|phtml|pht|phps|phar|cgi|pl|py|sh)$/i';
    /** An address a 301 line may have: plain letters, digits and . _ ~ - between its slashes. */
    private const LINEABLE = '#^/(?:[A-Za-z0-9_~-][A-Za-z0-9._~-]*/)*(?:[A-Za-z0-9_~-][A-Za-z0-9._~-]*)?$#D';

    public function __construct(
        private readonly PDO $db,
        /**
         * Folders under the site's root, from it ("cms"), that are the editor's (standalone.md §8.1 B):
         * no old address there goes anywhere, as its .htaccess sends every request to index.php.
         *
         * @var list<string>
         */
        private readonly array $editorFolders = [],
    ) {
    }

    /**
     * The folders of $dirs (the editor's, WebGenEngine's) that are inside $siteDir, from it.
     *
     * @param list<string> $dirs
     * @return list<string>
     */
    public static function foldersUnder(string $siteDir, array $dirs): array
    {
        $root = realpath($siteDir);
        $out = [];
        foreach ($dirs as $dir) {
            $real = realpath($dir);
            if ($root !== false && $real !== false && str_starts_with($real, rtrim($root, '/') . '/')) {
                $out[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen(rtrim($root, '/')) + 1));
            }
        }
        return $out;
    }

    /** @return list<string> */
    public function editorFolders(): array
    {
        return $this->editorFolders;
    }

    public function exists(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::TABLE . "'")->fetchColumn() !== false;
    }

    /**
     * Every one, by its old address, in the order of the addresses.
     *
     * @return array<string, array{from: string, kind: string, id: string, origin: string, run: int|null, at: int, stub: string|null, sha: string|null}>
     */
    public function all(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT from_path, to_kind, to_id, origin, run, at, stub, stub_sha FROM ' . self::TABLE . ' ORDER BY from_path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['from_path']] = [
                'from' => (string) $r['from_path'],
                'kind' => (string) $r['to_kind'],
                'id' => (string) $r['to_id'],
                'origin' => (string) $r['origin'],
                'run' => $r['run'] === null ? null : (int) $r['run'],
                'at' => (int) $r['at'],
                'stub' => $r['stub'] === null ? null : (string) $r['stub'],
                'sha' => $r['stub_sha'] === null ? null : (string) $r['stub_sha'],
            ];
        }
        return $out;
    }

    public function count(): int
    {
        return $this->exists() ? (int) $this->db->query('SELECT COUNT(*) FROM ' . self::TABLE)->fetchColumn() : 0;
    }

    /**
     * Old addresses kept, each with what it leads to ("page" and a page's id, "term" and a category's
     * or tag's id). $rows' "from" are as fromPath() gives them. An import's ("import") leaves one kept
     * before as it is; a page's path that changed ("moved") takes the address, the page having been
     * there. Past MAX_ROWS, no more are added. In the caller's transaction, if any; the table is made
     * by the first.
     *
     * @param iterable<array{from: string, kind: string, id: string}> $rows
     * @return array{added: int, existing: int, full: int}
     */
    public function add(iterable $rows, string $origin, ?int $run, int $at): array
    {
        if (!in_array($origin, self::ORIGINS, true)) {
            throw new \InvalidArgumentException('an origin is one of ' . implode(', ', self::ORIGINS));
        }
        $out = ['added' => 0, 'existing' => 0, 'full' => 0];
        if (is_array($rows) && $rows === []) {
            // None to keep: no table either (a site that keeps none stays as it was).
            return $out;
        }
        $this->make();
        $count = $this->count();
        // The page put at the old address (stub) stays with it when the address is taken again: read
        // first, not by a subquery of the table written (MariaDB takes one; MySQL may refuse it,
        // error 1093, not yet run; mysql.md §8.8).
        $has = $this->db->prepare('SELECT stub, stub_sha FROM ' . self::TABLE . ' WHERE from_path = ?');
        $insert = $this->db->prepare(($origin === 'moved' ? 'INSERT OR REPLACE' : 'INSERT OR IGNORE') . ' INTO ' . self::TABLE . ' (from_path, to_kind, to_id, origin, run, at, stub, stub_sha) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $r) {
            if (!in_array($r['kind'], ['page', 'term'], true) || self::fromPath($r['from'])[0] !== $r['from']) {
                throw new \InvalidArgumentException('not an old address to keep: ' . $r['from']);
            }
            $has->execute([$r['from']]);
            $stub = $has->fetch(PDO::FETCH_NUM);
            // Closed before the write: a read left open on the connection makes SQLite refuse the write
            // at once, never waiting for another's lock (operations.md §8.2).
            $has->closeCursor();
            $there = $stub !== false;
            if ($there && $origin !== 'moved') {
                $out['existing']++;
                continue;
            }
            if (!$there && $count >= self::MAX_ROWS) {
                $out['full']++;
                continue;
            }
            $insert->execute([$r['from'], $r['kind'], $r['id'], $origin, $run, $at, $there ? $stub[0] : null, $there ? $stub[1] : null]);
            $out['added']++;
            $count += $there ? 0 : 1;
        }
        return $out;
    }

    /**
     * Takes the old addresses $froms away; returns those there were, as they were (their pages put
     * at the old addresses are the caller's to take away).
     *
     * @param list<string> $froms
     * @return list<array{from: string, kind: string, id: string, origin: string, run: int|null, at: int, stub: string|null, sha: string|null}>
     */
    public function delete(array $froms): array
    {
        $all = $this->all();
        $gone = [];
        $q = $this->exists() ? $this->db->prepare('DELETE FROM ' . self::TABLE . ' WHERE from_path = ?') : null;
        foreach (array_unique($froms) as $from) {
            if ($q !== null && isset($all[$from])) {
                $q->execute([$from]);
                $gone[] = $all[$from];
            }
        }
        return $gone;
    }

    /** A page's own address now ($from) leads nowhere else: a redirect from it to the page itself goes. */
    public function dropSelf(string $from, string $kind, string $id): void
    {
        if ($this->exists()) {
            $this->db->prepare('DELETE FROM ' . self::TABLE . ' WHERE from_path = ? AND to_kind = ? AND to_id = ?')->execute([$from, $kind, $id]);
        }
    }

    /**
     * Where each page put at an old address is now (null: none), as Api wrote or took them away.
     *
     * @param array<string, array{0: string|null, 1: string|null}> $stubs from → [path, SHA-256]
     */
    public function setStubs(array $stubs): void
    {
        if ($stubs === [] || !$this->exists()) {
            return;
        }
        $q = $this->db->prepare('UPDATE ' . self::TABLE . ' SET stub = ?, stub_sha = ? WHERE from_path = ?');
        foreach ($stubs as $from => [$path, $sha]) {
            $q->execute([$path, $sha, (string) $from]);
        }
    }

    /** @return array<string, string> each page put at an old address now, by its path, with the old address */
    public function stubPaths(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT stub, from_path FROM ' . self::TABLE . ' WHERE stub IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['stub']] = (string) $r['from_path'];
        }
        return $out;
    }

    /** Whether the file at $path (from the site's root) is a page put at an old address. */
    public function isStub(string $path): bool
    {
        if (!$this->exists()) {
            return false;
        }
        $q = $this->db->prepare('SELECT 1 FROM ' . self::TABLE . ' WHERE stub = ?');
        $q->execute([$path]);
        return $q->fetchColumn() !== false;
    }

    /** A page of the site's was written at $path: the page put there for an old address is gone. */
    public function stubTaken(string $path): void
    {
        if ($this->exists()) {
            $this->db->prepare('UPDATE ' . self::TABLE . ' SET stub = NULL, stub_sha = NULL WHERE stub = ?')->execute([$path]);
        }
    }

    // ------------------------------------------------------------ addresses

    /**
     * An old address (a path from the site's root, as a browser sends it: "/2024/05/hello/",
     * "/%e4%bc%9a%e7%a4%be/") as it is kept: its names decoded (UTF-8), a folder's with its last "/"
     * (WordPress's addresses are folders, with or without it; "/a/index.html" is the folder "/a/"),
     * and a file's (a last name with an extension) without. Or null and why: "query" (an address with
     * "?", which neither a 301 here nor a page matches: ?p=12), "root" (the site's own address, its top
     * page), "invalid" (not a path, ".." or a name starting with ".", a control character or "%" in a
     * name decoded, not UTF-8, too long). What it gives, given again, is given back as it is.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function fromPath(string $raw): array
    {
        if (str_contains($raw, '?')) {
            return [null, 'query'];
        }
        $raw = explode('#', $raw, 2)[0];
        if ($raw === '' || $raw[0] !== '/' || strlen($raw) > self::MAX_PATH * 3) {
            return [null, 'invalid'];
        }
        $segments = explode('/', substr($raw, 1));
        $folder = end($segments) === '';
        if ($folder) {
            array_pop($segments);
        }
        $names = [];
        foreach ($segments as $segment) {
            $name = rawurldecode($segment);
            // A "%", "#" or "?" left after decoding would be read again as another address: not kept.
            if ($name === '' || str_starts_with($name, '.') || preg_match('#[\x00-\x1f\x7f/\\\\%\#?]#', $name) === 1 || !mb_check_encoding($name, 'UTF-8')) {
                return [null, 'invalid'];
            }
            $names[] = $name;
        }
        if ($names !== [] && !$folder && strtolower((string) end($names)) === 'index.html') {
            array_pop($names);
            $folder = true;
        }
        if ($names === []) {
            return [null, 'root'];
        }
        if (!$folder && preg_match('/\.[A-Za-z0-9]{1,8}$/D', (string) end($names)) !== 1) {
            $folder = true;
        }
        $path = '/' . implode('/', $names) . ($folder ? '/' : '');
        return strlen($path) > self::MAX_PATH ? [null, 'invalid'] : [$path, null];
    }

    /** Whether $path (an old address, or where it leads) can be written in a 301 line: ASCII names only. */
    public static function lineable(string $path): bool
    {
        return strlen($path) <= self::MAX_LINE_PATH && preg_match(self::LINEABLE, $path) === 1;
    }

    /**
     * Whether $from's last name is a script's (.php and the like, with its last "/" or not): the site's
     * .htaccess block refuses it before a 301 line could send it on (Apache decides Require before the
     * fixups where a .htaccess's RedirectMatch runs; test-apache.php's E), so it has no line, as it has no
     * page (stubOf). As Htaccess::refusedName.
     */
    public static function refusedName(string $from): bool
    {
        return preg_match(self::SCRIPT_NAME, rtrim($from, '/')) === 1;
    }

    /**
     * Where the page put at the old address $from is, from the site's root: a folder's index.html,
     * or a file of a page (.html, .htm). Null where none is put: another file (an old "x.php" or a
     * picture), or a name a web server may run on the way.
     *
     * $asFolder: the site is an edition seen at an address of its own (Api's siteAway, standalone-
     * editions.md §0.6), whose old addresses no 301 line sends on. There an address that is neither
     * (/about, /feed, /old.aspx) has its page as a folder's (about/index.html): the web server sends
     * /about on to /about/ (Apache's DirectorySlash, nginx's and Caddy's own), which the page sends on.
     * A name a web server may run still has none.
     */
    public static function stubOf(string $from, bool $asFolder = false): ?string
    {
        $path = str_ends_with($from, '/') ? substr($from, 1) . 'index.html' : (preg_match('/\.html?$/Di', $from) === 1 ? substr($from, 1) : ($asFolder ? substr($from, 1) . '/index.html' : null));
        if ($path === null) {
            return null;
        }
        foreach (explode('/', $path) as $name) {
            if (preg_match(self::SCRIPT_NAME, $name) === 1) {
                return null;
            }
        }
        return $path;
    }

    /**
     * The page put at $stub (a path from the site's root) for an old address, leading to $target (an
     * address from the site's root: "" for the top, "blog/20240501-a1b2/", "about.html"): sent on at
     * once by refresh, the new address as canonical (with the site's URL), and a link. No script.
     * Not noindex: a search engine takes such a page as the address having moved for good (redirects.md §3).
     * In English where it leads to a page under en/.
     */
    public static function page(string $stub, string $target, ?string $siteUrl): string
    {
        $encoded = implode('/', array_map('rawurlencode', explode('/', $target)));
        $relative = str_repeat('../', substr_count($stub, '/')) . $encoded;
        $relative = $relative === '' ? './' : $relative;
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $canonical = $siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) === 1
            ? '<link rel="canonical" href="' . $h(rtrim($siteUrl, '/') . '/' . $encoded) . '">' . "\n"
            : '';
        $english = str_starts_with($target, 'en/');
        return "<!doctype html>\n<html lang=\"" . ($english ? 'en' : 'ja') . "\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . ($english ? 'This page has moved' : 'このページは移転しました') . "</title>\n"
            . $canonical
            . '<meta http-equiv="refresh" content="0; url=' . $h($relative) . '">' . "\n"
            . "</head>\n<body>\n"
            . ($english
                ? '<p>This page has moved. <a href="' . $h($relative) . '">Open the page</a></p>'
                : '<p>このページは移転しました。<a href="' . $h($relative) . '">移転先のページを開く</a></p>')
            . "\n</body>\n</html>\n";
    }

    private function make(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS redirects (
            from_path TEXT PRIMARY KEY,
            to_kind TEXT NOT NULL,
            to_id TEXT NOT NULL,
            origin TEXT NOT NULL,
            run INTEGER,
            at INTEGER NOT NULL,
            stub TEXT,
            stub_sha TEXT
        )');
    }
}
