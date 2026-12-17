<?php
// The editor's code, answered before anything else (docs/design/standalone.md §7.2): the files of
// packages/editor/ and packages/source/ that are the same for everyone (scripts, stylesheets, the
// words, the schema), never a page (*.html, whose policy names the theme's fonts), the site's theme
// (/source/theme.json) or a plugin's screen (/editor/plugin-ui/). The entry asks it before it reads
// the large files, opens the database or reads the cookie; Standalone::respond() asks it too, so that
// both give the same answer. What it does not answer (another host, a query, escapes, dot segments, a
// file not there…) goes on as before.
//
// They are kept by the browser and asked again each time (no-cache, private): the answer to an
// If-None-Match that names the file's SHA-256 is 304 with no body. No max-age: after an update, a page
// would otherwise run the new modules with the old (§7.2). Every other answer of the editor's stays
// no-store, private (requirements §3.3).

declare(strict_types=1);

namespace WebGenEngine\Server;

// The files and the request's headers, as the rest of the server reads them.
require_once __DIR__ . '/EditorPlace.php';
require_once __DIR__ . '/StaticFiles.php';

final class EditorFiles
{
    /**
     * The editor's Content-Security-Policy without the theme's fonts (Standalone::POLICY, standalone.md
     * §7.1): a script or a stylesheet takes no part of the page's policy, and a worker's (classic-worker.mjs)
     * fetches nothing.
     */
    public const POLICY = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' blob: https:; font-src 'self'; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
    /** Kept, and asked again before each use (never a max-age: §7.2). */
    public const CACHE = 'no-cache, private';
    /** The rest of Standalone::HEADERS, as on every answer of the editor's. */
    public const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => self::POLICY,
        'Referrer-Policy' => 'same-origin',
    ];
    /** An edition's id (Editions::ID, written out: this file is read alone). */
    private const EDITION = '[a-z0-9][a-z0-9-]{0,31}';

    /**
     * Whether /e/<id>/ gives the editor's code too (standalone-editions.md §2.3): where the data folder
     * has editions/, on SQLite (on MySQL or MariaDB there are none, §1.3). The entry says it before it
     * opens the database, Standalone after, from this same look, so that the two answer alike.
     */
    public static function editionsAt(string $data, mixed $database): bool
    {
        return $database === null && is_dir($data . '/editions');
    }

    /**
     * In the entry, from the request as PHP has it: the answer, or null to go on as before. Only for
     * one of the editor's hosts ($hosts, as Standalone::hosts()), under its folder ($base).
     *
     * @param array<string, mixed> $server $_SERVER
     * @param array<string, string>|false|null $all getallheaders()
     * @param list<string> $hosts
     * @return array{0: int, 1: array<string, string>, 2: string}|null
     */
    public static function early(string $packages, array $server, array|false|null $all, array $hosts, string $base, bool $editions): ?array
    {
        $headers = EditorPlace::headersFrom($server, $all);
        $target = (string) ($server['REQUEST_URI'] ?? '');
        if (!in_array(strtolower($headers['host'] ?? ''), $hosts, true)) {
            return null;
        }
        if ($base !== '') {
            if (!str_starts_with($target, $base . '/')) {
                return null;
            }
            $target = substr($target, strlen($base));
        }
        return self::answer($packages, (string) ($server['REQUEST_METHOD'] ?? ''), $target, $headers, $editions);
    }

    /**
     * The answer for $path (the request's, without the editor's folder; not decoded), or null when it
     * is not one of these files or the file is not there.
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}|null
     */
    public static function answer(string $packages, string $method, string $path, array $headers, bool $editions): ?array
    {
        $way = self::wayOf($method, $path, $editions);
        $file = $way === null ? null : StaticFiles::read($packages . '/' . $way[0], $way[1]);
        if ($file === null) {
            return null;
        }
        $tag = '"' . hash('sha256', $file[1]) . '"';
        // The 304 says the file's type too: without it PHP adds its default (text/html), which a cache
        // that takes a 304's headers in would keep in place of the module's (standalone.md §7.2).
        $out = ['Content-Type' => $file[0], 'Cache-Control' => self::CACHE, 'ETag' => $tag] + self::HEADERS;
        if (self::matches((string) ($headers['if-none-match'] ?? ''), $tag)) {
            return [304, $out, ''];
        }
        return [200, $out, $file[1]];
    }

    /**
     * [folder, path in it] of one of these files, or null: GET, a plain path (as Standalone's: no query,
     * no escapes, no "..", no "//"; nor a dot segment or a hidden file, which StaticFiles never gives),
     * under /editor/ or /source/, or the same under /e/<id>/ where $editions; not a folder, not a page, not the theme, not the plugins' screens' way (in any case of
     * their letters: a server whose files' names take any case would give them).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function wayOf(string $method, string $path, bool $editions): ?array
    {
        if ($method !== 'GET' || preg_match('#^/[A-Za-z0-9._/-]*$#D', $path) !== 1 || str_contains($path, '..') || str_contains($path, '//') || str_contains($path, '/.')) {
            return null;
        }
        if ($editions && preg_match('#^/e/' . self::EDITION . '(/.*)$#D', $path, $e) === 1) {
            $path = $e[1];
        }
        if (preg_match('#^/(editor|source)/(.+)$#D', $path, $m) !== 1 || str_ends_with($m[2], '/')) {
            return null;
        }
        $lower = strtolower($path);
        if (str_starts_with($lower, '/editor/plugin-ui/') || $lower === '/source/theme.json') {
            return null;
        }
        $type = pathinfo($m[2], PATHINFO_EXTENSION);
        return $type === 'html' || !isset(StaticFiles::TYPES[$type]) ? null : [$m[1], $m[2]];
    }

    /**
     * Whether an If-None-Match header names $tag: one of a list, weak (W/) or not, or "*". The tag as
     * a server in front changed it is taken too: mod_deflate's "-gzip", mod_brotli's "-br", and ";gzip".
     */
    public static function matches(string $header, string $tag): bool
    {
        $bare = trim($tag, '"');
        foreach (explode(',', $header) as $one) {
            $one = trim($one);
            if ($one === '*') {
                return true;
            }
            if (str_starts_with($one, 'W/')) {
                $one = substr($one, 2);
            }
            if (preg_match('/^"([^"]*)"(?:;gzip)?$/D', $one, $m) !== 1) {
                continue;
            }
            if (preg_replace('/(?:-gzip|-br|;gzip)$/D', '', $m[1]) === $bare || $m[1] === $bare) {
                return true;
            }
        }
        return false;
    }
}
