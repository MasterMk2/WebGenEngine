<?php
// Tests for the editor's code answered before anything else (EditorFiles.php, docs/design/standalone.md
// §7.2): which paths it answers and which go on as before; its headers (no-cache with its ETag, 304
// with none of the body; every other answer no-store); and, through the real entry over HTTP, its
// answers the same as the whole way's, for a table of paths (cases, escapes, dot segments, a query,
// another host, a folder, /e/<id>/), with no cookie, a good one and one that is over; the session's
// last use not counted by a page opened, and no cookie ever set by the code's answers.
// Usage: php packages/server/test-editor-files.php

declare(strict_types=1);

require __DIR__ . '/EditorPlace.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/EditorFiles.php';
require __DIR__ . '/test-db-open.php';

use WebGenEngine\Server\EditorFiles;
use WebGenEngine\Server\EditorPlace;

$failures = [];
$passed = 0;

function check(bool $ok, string $what): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
    } else {
        $failures[] = $what;
    }
}

function removeTree(string $dir): void
{
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

$packages = dirname(__DIR__);

// ------------------------------------------------- part 1: which paths, and the answer

$way = static fn (string $path, bool $editions = false, string $method = 'GET'): ?array => EditorFiles::wayOf($method, $path, $editions);
foreach (['/editor/editor.mjs' => ['editor', 'editor.mjs'], '/editor/editor.css' => ['editor', 'editor.css'], '/editor/words/ja/common.json' => ['editor', 'words/ja/common.json'],
    '/editor/words/ja.json' => ['editor', 'words/ja.json'], '/source/schema.json' => ['source', 'schema.json'], '/source/theme.default.json' => ['source', 'theme.default.json'],
    '/editor/classic-worker.mjs' => ['editor', 'classic-worker.mjs'], '/editor/plugin-ui.mjs' => ['editor', 'plugin-ui.mjs']] as $path => $expected) {
    check($way($path) === $expected, "{$path}: the editor's code");
}
foreach (['/editor/index.html', '/editor/', '/editor', '/editor/plugin-ui.html', '/editor/x.HTML', '/editor/x.php', '/editor/x', '/source/theme.json', '/source/Theme.json', '/source/THEME.JSON',
    '/editor/plugin-ui/x.mjs', '/editor/Plugin-UI/x.mjs', '/editor/PLUGIN-UI/', '/editor/words/', '/editor/sample/', '/editor/../server/Api.php', '/editor/%2e%2e/server/Api.php',
    '/editor//editor.mjs', '/editor/./editor.mjs', '/editor/editor.mjs?x=1', '/editor/editor.mjs?', "/editor/editor.mjs\0", '/editor/editor%2emjs', '/editor/editor.mjs/', '/editor/Editor.MJS',
    '/server/Api.php', '/api/ping', '/media/0123456789abcdef.png', '/e/2027/editor/editor.mjs', '/', ''] as $path) {
    check($way($path) === null, json_encode($path) . ': not the code\'s (goes on as before)');
}
check($way('/editor/editor.mjs', false, 'HEAD') === null && $way('/editor/editor.mjs', false, 'POST') === null && $way('/editor/editor.mjs', false, 'get') === null, 'GET only');
foreach (['/e/2027/editor/editor.mjs' => ['editor', 'editor.mjs'], '/e/nope/source/schema.json' => ['source', 'schema.json'], '/e/x/editor/words/en.json' => ['editor', 'words/en.json']] as $path => $expected) {
    check($way($path, true) === $expected, "{$path}: where there are editions, the same code under any id");
}
foreach (['/e/2027/editor/index.html', '/e/2027/editor/', '/e/2027/source/theme.json', '/e/2027/source/Theme.json', '/e/2027/editor/plugin-ui/x.mjs', '/e/2027/editor/Plugin-UI/x.mjs',
    '/e/NOPE/editor/editor.mjs', '/e//editor/editor.mjs', '/e/2027/e/2027/editor/editor.mjs', '/e/2027/api/ping', '/e/2027', '/e/' . str_repeat('a', 33) . '/editor/editor.mjs'] as $path) {
    check($way($path, true) === null, "{$path}: not the code's, under /e/<id>/ either");
}

$file = (string) file_get_contents($packages . '/editor/editor.mjs');
$tag = '"' . hash('sha256', $file) . '"';
$reply = EditorFiles::answer($packages, 'GET', '/editor/editor.mjs', [], false);
$protect = ['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Content-Security-Policy' => EditorFiles::POLICY, 'Referrer-Policy' => 'same-origin'];
check($reply === [200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-cache, private', 'ETag' => $tag] + $protect, $file], 'the file, kept but asked again (no-cache, private, never a max-age), its SHA-256 its ETag, with the editor\'s guards');
check(!str_contains(EditorFiles::POLICY, 'googleapis') && str_contains(EditorFiles::POLICY, "script-src 'self'") && str_contains(EditorFiles::POLICY, "frame-ancestors 'none'"), 'the policy without the theme\'s fonts');
$bare = trim($tag, '"');
foreach ([$tag, "W/{$tag}", '*', "\"x\", {$tag}", "\"x\",W/{$tag}", "\"{$bare}-gzip\"", "\"{$bare}-br\"", "\"{$bare};gzip\"", "{$tag};gzip", "W/\"{$bare}-gzip\""] as $asked) {
    $r = EditorFiles::answer($packages, 'GET', '/editor/editor.mjs', ['if-none-match' => $asked], false);
    // (Its type too: else PHP adds its default text/html, which a cache that takes a 304's headers in
    // would keep in place of the module's.)
    check($r === [304, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-cache, private', 'ETag' => $tag] + $protect, ''], "If-None-Match {$asked}: 304, no body, the same type, ETag and guards");
}
foreach (['', '"x"', $bare, "\"{$bare}x\"", "\"{$bare}-deflate\"", 'W/"x"', '"' . strtoupper($bare) . '"', "\"{$bare}", "\"\"{$bare}\""] as $asked) {
    check(EditorFiles::answer($packages, 'GET', '/editor/editor.mjs', ['if-none-match' => $asked], false)[0] === 200, "If-None-Match {$asked}: not this file's, the file");
}
check(EditorFiles::answer($packages, 'GET', '/editor/nope.mjs', [], false) === null && EditorFiles::answer($packages, 'GET', '/editor/.hidden.mjs', [], false) === null, 'a file not there, or hidden: goes on as before');
$words = EditorFiles::answer($packages, 'GET', '/editor/words/en.json', [], false);
check(($words[0] ?? null) === 200 && ($words[1]['Content-Type'] ?? null) === 'application/json; charset=utf-8' && is_array(json_decode($words[2] ?? '', true)), 'words/en.json: the tables as one');
check(EditorFiles::editionsAt(sys_get_temp_dir(), null) === false, 'no editions/ in the data folder: none');
$withEditions = sys_get_temp_dir() . '/wge-test-editor-files-editions-' . bin2hex(random_bytes(4));
mkdir("{$withEditions}/editions", 0775, true);
check(EditorFiles::editionsAt($withEditions, null) === true, 'editions/ in the data folder, on SQLite: editions');
check(EditorFiles::editionsAt($withEditions, ['driver' => 'mysql', 'host' => 'db', 'name' => 'wge', 'user' => 'wge']) === false, 'editions/ in the data folder, on MySQL or MariaDB: none, as before (standalone-editions.md §1.3)');
rmdir("{$withEditions}/editions");
rmdir($withEditions);
// The entry's look: only the editor's hosts, and only under its folder (a prefix of the folder's length
// that is not the folder, or the folder's name with more after it, goes on as before).
$early = static fn (string $uri, string $host = 'cms.example'): ?int => EditorFiles::early($packages, ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => $host], null, ['cms.example'], '/cms', false)[0] ?? null;
check($early('/cms/editor/editor.mjs') === 200, 'early: under the editor\'s folder, the code');
foreach (['/editor/editor.mjs', '/xyz/editor/editor.mjs', '/cmsx/editor/editor.mjs', '/CMS/editor/editor.mjs', '/cm/editor/editor.mjs', '/cms', '/cms/'] as $uri) {
    check($early($uri) === null, "early {$uri}: outside the editor's folder, goes on as before");
}
check($early('/cms/editor/editor.mjs', 'evil.example') === null, 'early: another host, goes on as before');

// ------------------------------------------------- part 2: through the entry, the same as the whole way

/** A request as written (raw, so that escapes and dot segments go as they are): [status, headers by lower-case name, body]. */
function raw(int $port, string $method, string $path, array $headers): array
{
    $sock = fsockopen('127.0.0.1', $port, $errno, $error, 30);
    fwrite($sock, "{$method} {$path} HTTP/1.0\r\n" . implode('', array_map(static fn (string $h): string => $h . "\r\n", $headers)) . "\r\n");
    $text = (string) stream_get_contents($sock);
    fclose($sock);
    [$head, $body] = array_pad(explode("\r\n\r\n", $text, 2), 2, '');
    $lines = explode("\r\n", $head);
    $named = [];
    foreach (array_slice($lines, 1) as $line) {
        [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
        $name = strtolower(trim($name));
        $named[$name] = isset($named[$name]) ? $named[$name] . ' | ' . trim($value) : trim($value);
    }
    unset($named['date'], $named['host'], $named['connection']);
    ksort($named);
    return [preg_match('#^HTTP/\S+ (\d{3})#', $lines[0], $m) === 1 ? (int) $m[1] : 0, $named, $body];
}

$entry = __DIR__ . '/standalone-entry.php';
$root = sys_get_temp_dir() . '/wge-test-editor-files-' . bin2hex(random_bytes(4));
$table = ['/editor/editor.mjs', '/editor/editor.css', '/editor/words.mjs', '/editor/classic-worker.mjs', '/editor/words/ja/common.json', '/editor/words/ja.json', '/editor/words/en.json', '/editor/words/fr.json',
    '/source/schema.json', '/source/theme.default.json', '/source/theme.json', '/source/Theme.json', '/source/THEME.JSON',
    '/editor/index.html', '/editor/', '/editor', '/editor/EDITOR.MJS', '/editor/Editor.mjs', '/editor/plugin-ui/x.mjs', '/editor/Plugin-UI/x.mjs', '/editor/PLUGIN-UI/', '/editor/plugin-ui.html', '/editor/plugin-ui.mjs',
    '/editor/%2e%2e/server/Api.php', '/editor/%2E%2E/server/Api.php', '/editor/..%2fserver/Api.php', '/editor/../server/Api.php', '/editor//editor.mjs', '/editor/./editor.mjs', '/editor/editor.mjs?x=1', '/editor/editor.mjs?',
    '/editor/editor.mjs%00', '/editor/editor%2emjs', '/editor/editor.mjs/', '/editor/nope.mjs', '/editor/.hidden', '/editor/x.php', '/server/Api.php', '/source/php/Renderer.php', '/editor/sample/', '/editor/words/', '/editor/words/ja/',
    '/e/2027/editor/editor.mjs', '/e/2027/editor/editor.css', '/e/2027/editor/index.html', '/e/2027/editor/', '/e/2027/source/schema.json', '/e/2027/source/theme.json', '/e/2027/source/Theme.json', '/e/nope/editor/editor.mjs',
    '/e/2026/editor/editor.mjs', '/e/2027/editor/plugin-ui/x.mjs', '/e/2027/editor/Plugin-UI/x.mjs', '/e/NOPE/editor/editor.mjs', '/e/2027/editor/words/ja.json', '/e/2027/editor/nope.mjs', '/e/2027/editor/../editor/editor.mjs',
    '/e/2027/e/2027/editor/editor.mjs'];
// The paths whose answer is the code's (no-cache and its ETag), where the set-up has editions or not.
$isCode = static function (string $path, bool $editions): bool {
    $path = $editions ? (string) preg_replace('#^/e/[a-z0-9][a-z0-9-]{0,31}(?=/)#', '', $path) : $path;
    return in_array($path, ['/editor/editor.mjs', '/editor/editor.css', '/editor/words.mjs', '/editor/classic-worker.mjs', '/editor/words/ja/common.json', '/editor/words/ja.json', '/editor/words/en.json', '/source/schema.json', '/source/theme.default.json'], true);
};
$sessions = static fn (string $data): ?PDO => TestDb::onMysql() ? null : new PDO('sqlite:' . $data . '/wge.sqlite');

foreach (['plain' => [], 'folder' => ['WGE_BASE' => '/cms'], 'editions' => [], 'editions-folder-only' => []] as $setup => $more) {
    $data = "{$root}/{$setup}";
    mkdir("{$data}/site", 0775, true);
    $port = TestDb::freePort();
    $slowPort = TestDb::freePort();
    while ($slowPort === $port) {
        $slowPort = TestDb::freePort();
    }
    $origin = "http://127.0.0.1:{$port}";
    // Both servers answer to the first's host: the second is asked with it too.
    $env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => "{$data}/site", 'WGE_ORIGIN' => "{$origin},http://127.0.0.1:{$slowPort}", 'WGE_SITE_URL' => 'https://fest.example/', 'WGE_SITE_NAME' => '試験', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0'] + $more
        + array_diff_key(getenv(), array_flip(['WGE_HOME', 'WGE_BASE', 'WGE_ORIGIN', 'WGE_DATA', 'WGE_SITE_DIR', 'WGE_SITE_URL', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_HTACCESS', 'WGE_EDITION_URL']));
    $add = proc_open([PHP_BINARY, ...TestDb::entryArgs($data), $entry, '--add-admin', 'chief'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    fwrite($pipes[0], "chief-password-1\n");
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    check(proc_close($add) === 0, "{$setup}: an admin made");
    // The whole way: the same entry, told by the tests' constant not to answer early.
    $slowRouter = "{$root}/{$setup}-slow.php";
    file_put_contents($slowRouter, "<?php\ndefine('WGE_TEST_NO_EARLY_FILES', true);\nreturn require " . var_export(TestDb::entryRouter($data, $entry), true) . ";\n");
    $quiet = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
    $early = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", TestDb::entryRouter($data, $entry)], $quiet, $p1, null, $env);
    $slow = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$slowPort}", $slowRouter], $quiet, $p2, null, $env);
    check(TestDb::waitForServer($early, $port) && TestDb::waitForServer($slow, $slowPort), "{$setup}: both servers answer");
    $base = $more['WGE_BASE'] ?? '';
    $host = "Host: 127.0.0.1:{$port}";
    $json = static function (string $method, string $path, array $input, ?string $cookie = null) use ($port, $host, $origin): array {
        $body = json_encode($input);
        $sock = fsockopen('127.0.0.1', $port, $errno, $error, 60);
        fwrite($sock, "{$method} {$path} HTTP/1.0\r\n{$host}\r\nOrigin: {$origin}\r\nX-WGE-Request: 1\r\nContent-Type: application/json\r\n" . ($cookie === null ? '' : "Cookie: {$cookie}\r\n") . 'Content-Length: ' . strlen($body) . "\r\n\r\n{$body}");
        $text = (string) stream_get_contents($sock);
        fclose($sock);
        return [preg_match('#^HTTP/\S+ (\d{3})#', $text, $m) === 1 ? (int) $m[1] : 0, preg_match('/^Set-Cookie: (wge-session=[A-Za-z0-9_-]{43})/mi', $text, $c) === 1 ? $c[1] : null];
    };
    [, $cookie] = $json('POST', "{$base}/api/login", ['name' => 'chief', 'password' => 'chief-password-1']);
    check($cookie !== null, "{$setup}: signed in");
    $editions = false;
    if ($setup === 'editions' && TestDb::sqliteOnly('editions')) {
        $json('POST', '/api/account/reauth', ['password' => 'chief-password-1'], $cookie);
        [$status] = $json('POST', '/api/editions', ['id' => '2027', 'label' => '2027', 'first' => ['id' => '2026', 'label' => '2026']], $cookie);
        check($status === 200 && is_dir("{$data}/editions"), "{$setup}: editions made ({$status})");
        $editions = true;
    }
    if ($setup === 'editions-folder-only') {
        // A first edition whose making failed half way leaves editions/ without the ledger: the code is
        // given under /e/<id>/ (by the folder, both ways alike); every other way there is refused as before.
        mkdir("{$data}/editions");
        $editions = !TestDb::onMysql();
    }
    $stale = 'wge-session=' . str_repeat('A', 43);
    foreach ($table as $path) {
        foreach (['none' => null, 'good' => $cookie, 'over' => $stale] as $who => $c) {
            $headers = [$host, ...($c === null ? [] : ["Cookie: {$c}"])];
            $fast = raw($port, 'GET', $base . $path, $headers);
            $whole = raw($slowPort, 'GET', $base . $path, $headers);
            check($fast === $whole, "{$setup} GET {$path} ({$who}): the same as the whole way: " . json_encode([$fast[0], $whole[0], array_diff_assoc($fast[1], $whole[1]), array_diff_assoc($whole[1], $fast[1]), strlen($fast[2]), strlen($whole[2])], JSON_UNESCAPED_SLASHES));
            // (A server whose files' names take any case gives /editor/Editor.mjs too, as it always did.)
            $code = $isCode($path, $editions) || (EditorFiles::answer($packages, 'GET', $path, [], $editions)[0] ?? null) === 200;
            // (The plugins' screens' way has headers of its own, PluginUi::notFound.)
            check(!isset($fast[1]['x-powered-by']) && ($fast[1]['x-content-type-options'] ?? null) === 'nosniff' && (str_contains(strtolower($path), '/plugin-ui/') || (($fast[1]['x-frame-options'] ?? null) === 'DENY' && isset($fast[1]['content-security-policy']) && ($fast[1]['referrer-policy'] ?? null) === 'same-origin')), "{$setup} GET {$path} ({$who}): the editor's guards, no X-Powered-By ({$fast[0]})");
            if ($code) {
                check($fast[0] === 200 && ($fast[1]['cache-control'] ?? null) === 'no-cache, private' && ($fast[1]['etag'] ?? null) === '"' . hash('sha256', $fast[2]) . '"' && !isset($fast[1]['set-cookie']) && ($fast[1]['content-security-policy'] ?? null) === EditorFiles::POLICY, "{$setup} GET {$path} ({$who}): the code, no-cache with its ETag, no cookie set ({$fast[0]} " . ($fast[1]['cache-control'] ?? '') . ')');
            } else {
                check(($fast[1]['cache-control'] ?? null) === 'no-store, private' && !isset($fast[1]['etag']), "{$setup} GET {$path} ({$who}): no-store, private as every other answer ({$fast[0]} " . ($fast[1]['cache-control'] ?? '') . ')');
            }
        }
    }
    // Another host, a request not GET, the folder's base left out, and the code asked again.
    foreach ([['GET', ['Host: evil.example']], ['GET', ['Host: 127.0.0.1']], ['HEAD', [$host]], ['POST', [$host, 'Content-Length: 0']]] as [$method, $headers]) {
        $fast = raw($port, $method, "{$base}/editor/editor.mjs", $headers);
        check($fast === raw($slowPort, $method, "{$base}/editor/editor.mjs", $headers) && $fast[0] === 403 && ($fast[1]['cache-control'] ?? null) === 'no-store, private', "{$setup} {$method} {$headers[0]}: as the whole way, refused ({$fast[0]})");
    }
    if ($base !== '') {
        // Outside the folder: no folder, another of the folder's length, the folder's name with more.
        foreach (['/editor/editor.mjs', '/xyz/editor/editor.mjs', '/cmsx/editor/editor.mjs', '/cms/../editor/editor.mjs'] as $outside) {
            $fast = raw($port, 'GET', $outside, [$host]);
            check($fast === raw($slowPort, 'GET', $outside, [$host]) && $fast[0] === 404, "{$setup} {$outside}: outside the editor's folder, as the whole way ({$fast[0]})");
        }
    }
    foreach (['/editor/editor.mjs', '/editor/words/ja.json', '/source/schema.json'] as $path) {
        $first = raw($port, 'GET', $base . $path, [$host]);
        $etag = $first[1]['etag'] ?? '';
        foreach ([$etag, "W/{$etag}", '"' . trim($etag, '"') . '-gzip"', '"x", ' . $etag] as $asked) {
            $again = raw($port, 'GET', $base . $path, [$host, "If-None-Match: {$asked}"]);
            $whole = raw($slowPort, 'GET', $base . $path, [$host, "If-None-Match: {$asked}"]);
            check($again[0] === 304 && $again[2] === '' && ($again[1]['content-type'] ?? null) === ($first[1]['content-type'] ?? '-') && ($again[1]['etag'] ?? null) === $etag && ($again[1]['cache-control'] ?? null) === 'no-cache, private' && ($again[1]['x-content-type-options'] ?? null) === 'nosniff' && ($again[1]['content-security-policy'] ?? null) === EditorFiles::POLICY && !isset($again[1]['set-cookie']) && $again === $whole, "{$setup} {$path} If-None-Match {$asked}: 304, no body, the 200's type (not PHP's text/html), as the whole way (" . ($again[1]['content-type'] ?? 'none') . ')');
        }
        $changed = raw($port, 'GET', $base . $path, [$host, 'If-None-Match: "0000"']);
        check($changed[0] === 200 && $changed[2] === $first[2], "{$setup} {$path}: another ETag, the file");
    }
    // A page opened, or its theme read, never counts as using the session (a screen left open keeps it by
    // its pings and its API's); ping does, a minute after the last count.
    $db = $sessions($data);
    if ($db !== null && $cookie !== null) {
        $hash = hash('sha256', substr($cookie, strlen('wge-session=')));
        $past = (int) floor(microtime(true) * 1000) - 600_000;
        $db->prepare('UPDATE sessions SET seen_at = ? WHERE token_hash = ?')->execute([$past, $hash]);
        $seen = static function () use ($db, $hash): int {
            $q = $db->prepare('SELECT seen_at FROM sessions WHERE token_hash = ?');
            $q->execute([$hash]);
            return (int) $q->fetchColumn();
        };
        foreach (['/editor/index.html', '/editor/', '/editor/editor.mjs', '/source/theme.json', '/editor/words/ja.json'] as $path) {
            raw($port, 'GET', $base . $path, [$host, "Cookie: {$cookie}"]);
            raw($slowPort, 'GET', $base . $path, [$host, "Cookie: {$cookie}"]);
        }
        check($seen() === $past, "{$setup}: the editor's pages and files read: the session's last use not counted");
        raw($port, 'GET', "{$base}/api/ping", [$host, "Cookie: {$cookie}"]);
        check($seen() > $past, "{$setup}: ping counts it");
        // A session that is over: its cookie forgotten by a page opened, never by the code's answers.
        $db->prepare('UPDATE sessions SET seen_at = 0 WHERE token_hash = ?')->execute([$hash]);
        $page = raw($port, 'GET', "{$base}/editor/index.html", [$host, "Cookie: {$cookie}"]);
        check($page[0] === 200 && str_contains($page[1]['set-cookie'] ?? '', 'wge-session=;'), "{$setup}: a page opened with a session that is over forgets its cookie, as before");
    }
    proc_terminate($early);
    proc_close($early);
    proc_terminate($slow);
    proc_close($slow);
}

// ------------------------------------------------- part 3: settings that are not right: nothing early

$data = "{$root}/broken";
mkdir("{$data}/site", 0775, true);
$port = TestDb::freePort();
foreach ([['WGE_ORIGIN' => 'http://example.com'], ['WGE_ORIGIN' => "http://127.0.0.1:{$port}", 'WGE_BASE' => '/cms/e/2027'], ['WGE_ORIGIN' => "http://127.0.0.1:{$port}", 'WGE_SECOND_FACTOR' => 'sometimes'], ['WGE_ORIGIN' => "http://127.0.0.1:{$port}", 'WGE_SITE_HTACCESS' => 'maybe']] as $broken) {
    $env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => "{$data}/site"] + $broken + array_diff_key(getenv(), array_flip(['WGE_HOME', 'WGE_BASE', 'WGE_ORIGIN', 'WGE_DATA', 'WGE_SITE_DIR', 'WGE_SECOND_FACTOR', 'WGE_SITE_HTACCESS']));
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", TestDb::entryRouter($data, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
    TestDb::waitForServer($server, $port);
    $reply = raw($port, 'GET', ($broken['WGE_BASE'] ?? '') . '/editor/editor.mjs', ["Host: 127.0.0.1:{$port}"]);
    check($reply[0] === 503 && trim($reply[2]) === 'not configured' && ($reply[1]['cache-control'] ?? null) === 'no-store, private', json_encode($broken) . ': the 503, as before, the code not given (' . $reply[0] . ')');
    proc_terminate($server);
    proc_close($server);
}

removeTree($root);
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (editor files): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
