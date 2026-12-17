<?php
// Tests for renaming an edition on a server on its own, stage A (docs/design/edition-rename.md §3): its
// name tag and its id, POST /api/editions/<id>/rename and --edition-rename. Who may and what is refused,
// the ledger and the tables that name an edition following the new id while its data folder and the
// published site stay byte for byte, the old id sent on (302 for the editor's pages and the private
// view, 409 for the API; a → b → c, back to an old id, 転送をやめる) or let go at once, a tab left open
// refused once another edition has its id (the key: the time made with the data folder's mark), the
// last switch still taken back, the server's lock, and the command line. Through the real entry over HTTP.
// Usage: php packages/server/test-edition-rename.php (SQLite only: on MySQL a server keeps no editions)

declare(strict_types=1);

require __DIR__ . '/test-db-open.php';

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

if (TestDb::onMysql()) {
    echo 'php ' . PHP_VERSION . " (edition rename): skipped on MySQL (a server keeps no editions there)\n";
    exit(0);
}

$entry = __DIR__ . '/standalone-entry.php';
$root = sys_get_temp_dir() . '/wge-test-edition-rename-' . bin2hex(random_bytes(4));
$data = $root . '/data';
$siteDir = $root . '/site';
mkdir($data, 0775, true);
mkdir($siteDir, 0775, true);
$port = TestDb::freePort();
$origin = "http://127.0.0.1:{$port}";
$env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => $siteDir, 'WGE_ORIGIN' => $origin, 'WGE_SITE_URL' => 'https://fest.example/', 'WGE_SITE_NAME' => '合成の祭', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0', 'WGE_SITE_HTACCESS' => 'always']
    + array_diff_key(getenv(), array_flip(['WGE_SITE_HTACCESS', 'WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR', 'WGE_HOME', 'WGE_EDITION_URL']));

// The entry on the command line: [exit code, stdout, stderr].
$run = static function (array $args, string $stdin = '') use ($entry, $data, &$env): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data), $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};
[$code] = $run(['--add-admin', 'chief'], "chief-password-1\n");
check($code === 0, 'an admin made from the command line');

$server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", TestDb::entryRouter($data, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
TestDb::waitForServer($server, $port);

// A request as the editor sends it, with the cookie of whoever is named (null: none), and $more headers
// ("Name: value"); $plain leaves out the editor's own header and JSON type: [status, body, headers].
$cookies = [];
$http = static function (string $method, string $path, ?array $input = null, ?string $who = 'chief', array $more = [], bool $plain = false) use (&$origin, &$cookies): array {
    $headers = ["Origin: {$origin}", ...($plain ? [] : ['Content-Type: application/json', 'X-WGE-Request: 1']), ...$more];
    if ($who !== null && isset($cookies[$who])) {
        $headers[] = 'Cookie: ' . $cookies[$who];
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $input === null ? '' : json_encode($input, JSON_UNESCAPED_UNICODE), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
    $text = @file_get_contents($origin . $path, false, $context);
    $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    $named = [];
    foreach ($head as $line) {
        if (preg_match('/^Set-Cookie: (wge-session=[A-Za-z0-9_-]{43})/i', $line, $m) === 1 && $who !== null) {
            $cookies[$who] = $m[1];
        }
        if (preg_match('/^([A-Za-z-]+): (.*)$/', $line, $m) === 1) {
            $named[strtolower($m[1])] = $m[2];
        }
    }
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, json_decode((string) $text, true) ?? $text, $named];
};
$page = static fn (string $title): string => "<Section>\n  <Heading level=\"1\">{$title}</Heading>\n</Section>\n";
$publish = static function (string $prefix, string $id, string $title, string $path) use ($http, $page): int {
    $http('POST', "{$prefix}/api/pages/{$id}/load", ['initialSource' => $page($title)]);
    $http('POST', "{$prefix}/api/pages/{$id}/meta", ['title' => $title, 'path' => $path]);
    [$status] = $http('POST', "{$prefix}/api/pages/{$id}/publish", ['revision' => 0]);
    return $status;
};
// The first database's rows, as the test reads them (a table not there: none, so that what failed is said).
$rows = static function (string $sql) use ($data): array {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    try {
        return $db->query($sql)->fetchAll(PDO::FETCH_NUM);
    } catch (PDOException) {
        return [];
    }
};
$tableThere = static fn (string $name): bool => $rows("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '{$name}'") !== [];
$renamesNow = static function () use ($rows, $tableThere): array {
    $out = [];
    foreach ($tableThere('edition_renames') ? $rows('SELECT old_id, new_id FROM edition_renames ORDER BY old_id') : [] as [$old, $new]) {
        $out[$old] = $new;
    }
    return $out;
};
// The files under a folder with their bytes' hashes: the published site, which a rename never writes.
$filesOf = static function (string $dir) use (&$filesOf): array {
    $out = [];
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        if (!is_dir("{$dir}/{$name}")) {
            $out[$name] = hash_file('sha256', "{$dir}/{$name}");
            continue;
        }
        foreach ($filesOf("{$dir}/{$name}") as $path => $hash) {
            $out["{$name}/{$path}"] = $hash;
        }
    }
    return $out;
};
$listed = static function () use ($http): array {
    [, $body] = $http('GET', '/api/editions');
    $out = [];
    foreach (is_array($body['editions'] ?? null) ? $body['editions'] : [] as $e) {
        $out[$e['id']] = $e;
    }
    return $out;
};
$keyOf = static function (string $prefix) use ($http): ?string {
    [$status, $body] = $http('GET', "{$prefix}/api/ping");
    return $status === 200 && is_string($body['edition']['key'] ?? null) ? $body['edition']['key'] : null;
};
$says = static fn (array $body): string => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status] = $http('POST', '/api/users', ['name' => 'kaki', 'role' => 'writer', 'password' => 'writer-password-1']);
check($status === 200, 'a writer made');
$http('POST', '/api/login', ['name' => 'kaki', 'password' => 'writer-password-1'], 'kaki');

// ------------------------------------------------ without the ledger: no such way, nothing written
check($publish('', 'top', 'トップ', '') === 200, 'the site at the root: a page published');
$tablesBefore = $rows('SELECT type, name, sql FROM sqlite_master ORDER BY type, name');
$siteBefore = $filesOf($siteDir);
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['label' => '2026 年']);
check($status === 404 && ($body['reason'] ?? null) === 'not-found', 'without the ledger: 404, as the other ways of an edition: ' . $status . ' ' . $says((array) $body));
[$status] = $http('POST', '/api/editions/2026/rename', ['label' => '2026 年'], 'kaki');
check($status === 403, 'a writer: 403 there too');
[$code, , $err] = $run(['--edition-rename', '2026', '--label', 'x']);
check($code === 1 && str_contains($err, 'keeps no editions'), 'the command line: none kept: ' . $err);
check($rows('SELECT type, name, sql FROM sqlite_master ORDER BY type, name') === $tablesBefore && !$tableThere('editions') && $filesOf($siteDir) === $siteBefore, 'no table made, no file of the site written');

// ------------------------------------------------ two editions, made together: one time made
[$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年', 'first' => ['id' => '2026', 'label' => '2026年']]);
check($status === 200, 'the first two made: ' . $says((array) $body));
check($publish('/e/2027', 'news', '2027年のお知らせ', 'news') === 200, 'a page of 2027 published under /e/2027/');
$list = $listed();
check(isset($list['2026'], $list['2027']) && $list['2026']['createdAt'] === $list['2027']['createdAt'], 'the site at the root and the one made with the ledger have the same time made (why the key is more than the time): ' . $says($list));
$key26 = $keyOf('/e/2026');
$key27 = $keyOf('/e/2027');
$created = (string) ($list['2026']['createdAt'] ?? '');
check($key26 === $created . '-' . substr(hash('sha256', '.'), 0, 12) && $key27 === $created . '-' . substr(hash('sha256', 'editions/2027'), 0, 12) && $key26 !== $key27, 'each one\'s ping says its key, apart from the other\'s: ' . $key26 . ' ' . $key27);
check($keyOf('') === $key26, 'the root\'s ping says the live one\'s key, as /e/<live>/');

// ------------------------------------------------ who may, and what is refused (nothing changes)
$ledgerBefore = $rows('SELECT id, label, state, dir FROM editions ORDER BY id');
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['label' => 'x'], 'kaki');
check($status === 403 && ($body['reason'] ?? null) === 'forbidden', 'a writer may not rename one: ' . $status);
[$status] = $http('POST', '/api/editions/2027/rename', ['label' => 'x'], null);
check($status === 401, 'nor one not signed in: ' . $status);
[$status] = $http('POST', '/api/editions/2027/rename', ['label' => 'x'], 'chief', [], true);
check($status === 403, 'nor a request without the editor\'s own header (another site\'s form): ' . $status);
[$status, $body] = $http('POST', '/api/editions/nope/rename', ['label' => 'x']);
check($status === 404 && ($body['reason'] ?? null) === 'edition-unknown', 'an edition not kept: 404');
foreach ([
    [['x'], 400, 'bad-request'],
    [[], 400, 'bad-request'],
    // Stage B's folder (§4): one being prepared has no public folder.
    [['folder' => 'f2027'], 422, 'folder-none'],
    [['folder' => 5], 400, 'bad-request'],
    [['id' => '2030', 'redirect' => 'yes'], 400, 'bad-request'],
    [['dropRedirect' => '2020', 'label' => 'x'], 400, 'bad-request'],
    [['id' => 'Bad Id'], 422, 'edition-id'],
    [['id' => '-2030'], 422, 'edition-id'],
    [['label' => ''], 422, 'edition-label'],
    [['label' => "二行\nの名前"], 422, 'edition-label'],
    [['id' => '2026'], 409, 'edition-exists'],
] as [$input, $want, $reason]) {
    [$status, $body] = $http('POST', '/api/editions/2027/rename', $input);
    check($status === $want && ($body['reason'] ?? null) === $reason, 'refused: ' . $says($input) . ' → ' . $status . ' ' . $says((array) $body));
}
check($rows('SELECT id, label, state, dir FROM editions ORDER BY id') === $ledgerBefore && !$tableThere('edition_renames'), 'none of them changed the ledger, nor made the table of old ids');

// ------------------------------------------------ the name tag only: no address changes
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['label' => '2027 年度', 'dryRun' => true]);
check($status === 200 && ($body['dryRun'] ?? null) === true && ($body['changes'] ?? null) === [] && ($body['problems'] ?? null) === [] && $listed()['2027']['label'] === '2027年', 'its look: no address changes, nothing changed: ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['label' => ' 2027 年度 ']);
check($status === 200 && ($body['changed'] ?? null) === true && ($body['changes'] ?? null) === [] && ($body['edition']['id'] ?? null) === '2027' && ($body['edition']['label'] ?? null) === '2027 年度', 'the name tag changed (its spaces at either end taken off): ' . $says((array) $body));
[, $ping] = $http('GET', '/e/2027/api/ping');
check(($ping['edition']['label'] ?? null) === '2027 年度' && ($ping['edition']['key'] ?? null) === $key27, 'its ping says it, its key as it was');
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['label' => '2027 年度', 'id' => '2027']);
check($status === 200 && ($body['changed'] ?? null) === false, 'the same again: nothing changes: ' . $says((array) $body));
check($filesOf($siteDir) === $siteBefore, 'the site as it was');

// ------------------------------------------------ a tab left open: the ids of two swapped
$site0 = $filesOf($siteDir);
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['id' => '2025', 'dryRun' => true]);
check($status === 200 && ($body['changes'] ?? null) === [['kind' => 'editor', 'from' => "{$origin}/e/2026/editor/", 'to' => "{$origin}/e/2025/editor/"]] && ($body['problems'] ?? null) === [] && isset($listed()['2026']), 'its look: the editor\'s address, before → after, nothing changed: ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['id' => '2025', 'redirect' => false]);
check($status === 200 && ($body['edition']['id'] ?? null) === '2025' && ($body['edition']['state'] ?? null) === 'live' && ($body['redirect'] ?? null) === false && ($body['renamedFrom'] ?? null) === [], 'the live one at the root renamed 2025, its old address let go: ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['id' => '2026', 'redirect' => false]);
check($status === 200 && ($body['edition']['id'] ?? null) === '2026', '2027 renamed 2026, the id just let go: ' . $says((array) $body));
check($rows('SELECT id, dir FROM editions ORDER BY id') === [['2025', '.'], ['2026', 'editions/2027']] && is_dir($data . '/editions/2027') && !is_dir($data . '/editions/2026') && !is_dir($data . '/editions/2025'), 'the ledger names them anew; their data folders stay where they were: ' . $says($rows('SELECT id, dir FROM editions')));
check($filesOf($siteDir) === $site0, 'the published site: not a byte changed');
[, $ping] = $http('GET', '/api/ping');
check(($ping['edition']['id'] ?? null) === '2025' && ($ping['edition']['key'] ?? null) === $key26 && $keyOf('/e/2025') === $key26 && $keyOf('/e/2026') === $key27, 'each keeps its key under its new id; the root\'s ping says the live one as 2025');
// The page open at /e/2026/ since before (2026 then: the live one) saves there: refused, nothing written.
[, $before26] = $http('GET', '/e/2026/api/pages');
[$status, $body] = $http('POST', '/e/2026/api/pages/top/load', ['initialSource' => $page('どこかのトップ')], 'chief', ["X-WGE-Edition-Key: {$key26}"]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-changed' && is_string($body['message'] ?? null), 'a tab of the edition renamed away, saving at its old address another has now: 409 edition-changed: ' . $status . ' ' . $says((array) $body));
[$status, $body] = $http('POST', '/e/2026/api/pages/news/publish', ['revision' => 0], 'chief', ["X-WGE-Edition-Key: {$key26}"]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-changed', 'its publish too');
[$status, $body] = $http('POST', '/e/2026/api/pages/top/load', ['initialSource' => $page('x')], 'chief', ['X-WGE-Edition-Key: x']);
check($status === 409 && ($body['reason'] ?? null) === 'edition-changed', 'a key not of the form: refused as well');
[$status, $body] = $http('GET', '/e/2026/api/pages', null, 'chief', ["X-WGE-Edition-Key: {$key26}"]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-changed', 'a request that only reads, with that key: refused too (it only ever refuses)');
[, $after26] = $http('GET', '/e/2026/api/pages');
check($after26 === $before26 && !str_contains($says((array) $after26), '"top"'), 'nothing was written to the edition that has the id now');
[$status] = $http('POST', '/e/2025/api/pages/top/load', ['initialSource' => $page('トップ')], 'chief', ["X-WGE-Edition-Key: {$key26}"]);
check($status === 200, 'with its key at its new address: as before: ' . $status);
[$status] = $http('POST', '/e/2026/api/pages/news/load', ['initialSource' => $page('2027年のお知らせ')], 'chief', ["X-WGE-Edition-Key: {$key27}"]);
check($status === 200, 'the edition that has the id now, with its own key: as before: ' . $status);
[$status] = $http('POST', '/e/2026/api/pages/fresh/load', ['initialSource' => $page('新しい下書き')]);
[, $pages26] = $http('GET', '/e/2026/api/pages');
check($status === 200 && str_contains($says((array) $pages26), '"fresh"'), 'without the key (the command line, a screen before it): as before: ' . $status);
// Not sent on: the old address leads nowhere.
[$status] = $http('GET', '/e/2027/editor/posts.html');
[$status2, $body2] = $http('GET', '/e/2027/api/ping');
check($status === 404 && $status2 === 404 && ($body2['reason'] ?? null) === 'edition-unknown', 'the old address of one renamed without sending on: 404: ' . $status . ' ' . $status2);
// An old id let go is free at once; but a data folder named by one stays the renamed one's.
[$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => 'x']);
check($status === 409 && ($body['reason'] ?? null) === 'edition-folder' && ($body['by']['id'] ?? null) === '2026' && str_contains((string) ($body['message'] ?? ''), '2026'), 'one made 2027: its data folder is the renamed one\'s: 409, said so: ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['id' => '2030', 'redirect' => false]);
check($status === 200, '2026 renamed 2030 too');
[$status, $body] = $http('POST', '/api/editions', ['id' => '2026', 'label' => '新しい 2026']);
check($status === 200 && is_dir($data . '/editions/2026'), 'an id let go is any edition\'s again: 2026 made anew: ' . $says((array) $body));
$keyNew = $keyOf('/e/2026');
check($keyNew !== null && $keyNew !== $key26 && $keyNew !== $key27, 'with a key of its own');
[$status, $body] = $http('POST', '/e/2026/api/pages/top/load', ['initialSource' => $page('x')], 'chief', ["X-WGE-Edition-Key: {$key27}"]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-changed', 'a tab of the one that had 2026 before: refused there too');

// ------------------------------------------------ the root's ways of an edition, by its id: a screen left open (the review of #367)
// The list, the theme's, types' and settings' pages write at /api/editions/<id>/…: with the key of the
// edition they showed, refused once another has the id (checked under the server's lock), as under /e/<id>/.
$list = $listed();
check(($list['2026']['key'] ?? null) === $keyNew && ($list['2030']['key'] ?? null) === $key27 && ($list['2025']['key'] ?? null) === $key26, 'the list says each one\'s key, as its ping does: ' . $says(array_map(static fn (array $e): ?string => $e['key'] ?? null, $list)));
$defaultTheme = json_decode((string) file_get_contents(__DIR__ . '/../source/theme.default.json'), true);
$themeOf = static function (string $hex) use ($defaultTheme): array {
    $t = $defaultTheme;
    $t['color']['primary'] = $hex;
    return $t;
};
[, $read] = $http('GET', '/api/editions/2026/theme');
$themeFile = $data . '/editions/2026/theme.json';
$themeBefore = @file_get_contents($themeFile);
$stale = ["X-WGE-Edition-Key: {$key27}"];
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
foreach ([
    ['/api/editions/2026/theme', ['theme' => $themeOf('#a1a1a1'), 'expectedHash' => $read['hash'] ?? null]],
    ['/api/editions/2026/theme/restore', ['name' => 'x', 'expectedHash' => null]],
    ['/api/editions/2026/types', ['types' => [], 'expectedHash' => null]],
    ['/api/editions/2026/types/restore', ['name' => 'x', 'expectedHash' => null, 'dryRun' => true]],
    ['/api/editions/2026/settings', ['settings' => ['name' => 'x'], 'expectedHash' => null]],
    ['/api/editions/2026/settings/restore', ['name' => 'x', 'expectedHash' => null]],
    ['/api/editions/2026/visibility', ['visibility' => 'private']],
    ['/api/editions/2026/rename', ['label' => 'x']],
    ['/api/editions/2026/rename', ['id' => '2040', 'dryRun' => true]],
    ['/api/editions/2026/rename', ['dropRedirect' => '2027']],
    ['/api/editions/2026/remove', ['confirm' => '2026']],
    ['/api/editions/2026/switch/preview', ['archivePath' => 'y2025']],
    ['/api/editions/2026/switch', ['archivePath' => 'y2025']],
] as [$path, $input]) {
    [$status, $body] = $http('POST', $path, $input, 'chief', $stale);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-changed' && is_string($body['message'] ?? null), "a screen left open since 2026 was another edition: POST {$path}: refused: {$status} " . $says((array) $body));
}
$list = $listed();
check(@file_get_contents($themeFile) === $themeBefore && ($list['2026']['label'] ?? null) === '新しい 2026' && ($list['2026']['state'] ?? null) === 'preparing' && ($list['2026']['visibility'] ?? null) === 'noindex' && ($list['2025']['state'] ?? null) === 'live', 'nothing of the edition that has the id now changed: ' . $says((array) ($list['2026'] ?? [])));
[$status] = $http('POST', '/api/editions/2026/theme', ['theme' => $themeOf('#b2b2b2'), 'expectedHash' => $read['hash'] ?? null], 'chief', ["X-WGE-Edition-Key: {$keyNew}"]);
check($status === 200 && str_contains((string) @file_get_contents($themeFile), '#b2b2b2'), 'with the key of the edition it is now: as before: ' . $status);
[, $read] = $http('GET', '/api/editions/2026/theme');
[$status] = $http('POST', '/api/editions/2026/theme', ['theme' => $themeOf('#c3c3c3'), 'expectedHash' => $read['hash'] ?? null]);
check($status === 200 && str_contains((string) @file_get_contents($themeFile), '#c3c3c3'), 'without the key (the command line, a screen before it): as before: ' . $status);
[$status, $body] = $http('POST', '/api/editions/2030/rename', ['label' => '2027 年度'], 'chief', ["X-WGE-Edition-Key: {$key27}"]);
check($status === 200 && ($body['changed'] ?? null) === false, 'the one it was, at its own id with its key: as before: ' . $status);
// The edition a new one copies from (copy.from, filesFrom), chosen on a list left open: the key of the
// one chosen, checked where its rows are read again under the server's lock (the second review of #367).
$editionsBefore = $rows('SELECT id FROM editions ORDER BY id');
foreach ([
    ['id' => 'c1', 'label' => '写し', 'copy' => ['from' => '2026']],
    ['copy' => ['from' => '2026'], 'dryRun' => true],
    ['id' => 'c2', 'label' => '見た目だけ', 'filesFrom' => '2026'],
] as $input) {
    [$status, $body] = $http('POST', '/api/editions', $input, 'chief', $stale);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-changed', 'a new one copied from "2026", chosen when 2026 was another edition: refused: ' . $says($input) . ' → ' . $status . ' ' . $says((array) $body));
}
check($rows('SELECT id FROM editions ORDER BY id') === $editionsBefore && !is_dir($data . '/editions/c1') && !is_dir($data . '/editions/c2'), 'nothing made');
[$status, $body] = $http('POST', '/api/editions', ['copy' => ['from' => '2026'], 'dryRun' => true], 'chief', ["X-WGE-Edition-Key: {$keyNew}"]);
[$status2, $body2] = $http('POST', '/api/editions', ['id' => 'c3', 'label' => '見た目だけ', 'filesFrom' => '2026'], 'chief', ["X-WGE-Edition-Key: {$keyNew}"]);
check($status === 200 && ($body['dryRun'] ?? null) === true && $status2 === 200 && is_file($data . '/editions/c3/theme.json') && str_contains((string) file_get_contents($data . '/editions/c3/theme.json'), '#c3c3c3'), 'with the key of the edition it is now: as before (its look copied): ' . $status . ' ' . $status2);
[$status] = $http('POST', '/api/editions', ['copy' => ['from' => '2026'], 'dryRun' => true]);
check($status === 200, 'without the key: as before: ' . $status);
// Each said with its key from the same read of the ledger as the rest of it (Editions' keysSaid): the
// answers of a write too.
check(($body2['edition']['key'] ?? null) === ($listed()['c3']['key'] ?? false) && is_string($body2['edition']['key'] ?? null) && ($body2['editions'][count($body2['editions']) - 1]['key'] ?? null) !== null, 'the answer of making one says its key: ' . $says((array) ($body2['edition'] ?? [])));

// ------------------------------------------------ sent on (as chosen by default)
$site1 = $filesOf($siteDir);
[$status, $body] = $http('POST', '/api/editions/2025/rename', ['id' => '2024']);
check($status === 200 && ($body['redirect'] ?? null) === true && ($body['renamedFrom'] ?? null) === ['2025'] && $renamesNow() === ['2025' => '2024'], 'renamed 2024, its old id sent on (the table made now): ' . $says((array) $body));
check($filesOf($siteDir) === $site1, 'the published site: not a byte changed');
[$status, , $headers] = $http('GET', '/e/2025/editor/posts.html');
check($status === 302 && ($headers['location'] ?? null) === '/e/2024/editor/posts.html' && str_contains($headers['cache-control'] ?? '', 'no-store'), 'its editor\'s old address: 302 to the same page at the new one: ' . $status . ' ' . ($headers['location'] ?? ''));
[$status, , $headers] = $http('GET', '/e/2025/editor/');
check($status === 302 && ($headers['location'] ?? null) === '/e/2024/editor/', 'its folder too');
// The editor's code (its modules, the source's schema) is the same at every id, answered before the
// edition is looked for (standalone.md §7.2, 2026-12-18; before, sent on as the pages are): a page left
// open at the old id goes on reading it, and nothing is said of the new id.
[$status, $body, $headers] = $http('GET', '/e/2025/source/schema.json');
[, $bodyNew] = $http('GET', '/e/2024/source/schema.json');
check($status === 200 && !isset($headers['location']) && $body === $bodyNew && ($headers['cache-control'] ?? null) === 'no-cache, private', 'and the code a page left open reads: the same at the old id, never sent on: ' . $status . ' ' . ($headers['location'] ?? ''));
[$status, , $headers] = $http('GET', '/e/2025/editor/posts.html', null, 'kaki');
check($status === 302 && ($headers['location'] ?? null) === '/e/2024/editor/posts.html', 'for anyone signed in');
[$status, $body] = $http('POST', '/e/2025/api/pages/top/publish', ['revision' => 0], 'kaki');
[$statusNew, $bodyNew] = $http('POST', '/e/2024/api/pages/top/publish', ['revision' => 0], 'kaki');
check($status === 403 && ($body['reason'] ?? null) === 'forbidden' && [$status, $body] === [$statusNew, $bodyNew], 'a way a writer may not use, at the old id: refused as at the new one, the new id not said (the review of #367): ' . $status . ' ' . $says((array) $body));
[$status, , $headers] = $http('GET', '/e/2025/editor/posts.html', null, null);
check($status === 302 && ($headers['location'] ?? null) === '/editor/login.html', 'one not signed in: to the sign-in page, as before (nothing said of the new id)');
[$status, $body] = $http('POST', '/e/2025/api/pages/top/load', ['initialSource' => $page('x')]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-renamed' && ($body['id'] ?? null) === '2024' && is_string($body['message'] ?? null), 'its API\'s old address: 409 edition-renamed, never sent on: ' . $status . ' ' . $says((array) $body));
[$status, $body] = $http('GET', '/e/2025/api/ping');
check($status === 409 && ($body['reason'] ?? null) === 'edition-renamed', 'its ping too');
[$status] = $http('POST', '/e/2025/api/pages/top/load', ['initialSource' => $page('x')], 'chief', [], true);
check($status === 403, 'a write without the editor\'s header: refused before (403)');
[$status] = $http('GET', '/e/2025/api/settings');
check($status === 404, 'a way an edition does not have: as before');
check(($listed()['2024']['renamedFrom'] ?? null) === ['2025'], 'the list says the old id sent on');
[$status, $body] = $http('POST', '/api/editions', ['id' => '2025', 'label' => 'x']);
check($status === 409 && ($body['reason'] ?? null) === 'edition-id-renamed' && ($body['id'] ?? null) === '2024' && !is_dir($data . '/editions/2025'), 'an old id sent on is no new edition\'s: ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/2030/rename', ['id' => '2025']);
check($status === 409 && ($body['reason'] ?? null) === 'edition-id-renamed', 'nor another\'s new id: ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/2030/rename', ['id' => '2025', 'dryRun' => true]);
check($status === 200 && ($body['problems'][0]['reason'] ?? null) === 'edition-id-renamed' && is_string($body['problems'][0]['message'] ?? null), 'its look says why');
// a → b → c: the first old id sent straight to the last.
[$status] = $http('POST', '/api/editions/2024/rename', ['id' => '2023']);
check($status === 200 && $renamesNow() === ['2024' => '2023', '2025' => '2023'], 'renamed again: every old id sent to the new one: ' . $says($renamesNow()));
[$status, , $headers] = $http('GET', '/e/2025/editor/');
check($status === 302 && ($headers['location'] ?? null) === '/e/2023/editor/', 'straight, never through the id between');
// Back to one of its old ids: that one is no longer sent on.
[$status, $body] = $http('POST', '/api/editions/2023/rename', ['id' => '2025']);
check($status === 200 && $renamesNow() === ['2023' => '2025', '2024' => '2025'] && ($body['renamedFrom'] ?? null) === ['2023', '2024'], 'back to 2025 (its own old id): taken back, the others sent to it: ' . $says($renamesNow()));
[$status, $body] = $http('GET', '/e/2025/api/ping');
check($status === 200 && ($body['edition']['id'] ?? null) === '2025' && ($body['edition']['key'] ?? null) === $key26, '/e/2025/ is it again');
// 転送をやめる.
[$status, $body] = $http('POST', '/api/editions/2025/rename', ['dropRedirect' => '2024']);
check($status === 200 && ($body['renamedFrom'] ?? null) === ['2023'] && $renamesNow() === ['2023' => '2025'], 'one old id no longer sent on: ' . $says((array) $body));
[$status] = $http('GET', '/e/2024/editor/');
check($status === 404, 'its address leads nowhere now');
[$status, $body] = $http('POST', '/api/editions/2025/rename', ['dropRedirect' => '2024']);
check($status === 404 && ($body['reason'] ?? null) === 'redirect-unknown', 'again: none to stop');
[$status, $body] = $http('POST', '/api/editions/2030/rename', ['dropRedirect' => '2023']);
check($status === 404 && ($body['reason'] ?? null) === 'redirect-unknown' && $renamesNow() === ['2023' => '2025'], 'nor another edition\'s');
[$status, $body] = $http('POST', '/api/editions/2025/rename', ['dropRedirect' => '2023'], 'kaki');
check($status === 403 && $renamesNow() === ['2023' => '2025'], 'nor by a writer');
[$status, $body] = $http('POST', '/api/editions/2030/rename', ['id' => '2024', 'dryRun' => true]);
check($status === 200 && ($body['problems'] ?? null) === [], 'the id let go may be another\'s');

// ------------------------------------------------ a private one: its view's old address sent on
[$status, $body] = $http('POST', '/api/editions/2030/visibility', ['visibility' => 'private']);
check($status === 200, '2030 made private: ' . $says((array) $body));
[$status] = $http('GET', '/view/2030/news/');
check($status === 200, 'seen at /view/2030/');
[$status, $body] = $http('POST', '/api/editions/2030/rename', ['id' => '2031', 'dryRun' => true]);
check($status === 200 && ($body['changes'] ?? null) === [['kind' => 'editor', 'from' => "{$origin}/e/2030/editor/", 'to' => "{$origin}/e/2031/editor/"], ['kind' => 'view', 'from' => "{$origin}/view/2030/", 'to' => "{$origin}/view/2031/"]], 'its look says the view\'s address too: ' . $says((array) $body));
// Its pages, written where it is kept privately, name its view (canonical, og:url): written again with
// the new one (the review of #367). The published site's folder is not written.
$privateSite = $data . '/editions/2027/private-site';
$privateText = static fn (): string => implode("\n", array_map(static fn (string $p): string => (string) file_get_contents($privateSite . '/' . $p), array_keys($filesOf($privateSite))));
$site4 = $filesOf($siteDir);
check(str_contains($privateText(), "{$origin}/view/2030/news/"), 'its pages kept privately name its view: ' . substr_count($privateText(), '/view/2030/'));
[$status, $body] = $http('POST', '/api/editions/2030/rename', ['id' => '2031']);
check($status === 200 && ($listed()['2031']['viewUrl'] ?? null) === "{$origin}/view/2031/", 'renamed: listed with its new view');
check(str_contains($privateText(), "{$origin}/view/2031/news/") && !str_contains($privateText(), '/view/2030/') && ($body['rewrote'] ?? null) > 0, 'its pages kept privately written again with its new view, none with the old: ' . $says(['rewrote' => $body['rewrote'] ?? null, 'old' => substr_count($privateText(), '/view/2030/')]));
check($filesOf($siteDir) === $site4, 'the published site: not a byte changed');
[$status, , $headers] = $http('GET', '/view/2030/news/');
check($status === 302 && ($headers['location'] ?? null) === '/view/2031/news/', 'the view\'s old address: 302 to the same page: ' . $status . ' ' . ($headers['location'] ?? ''));
[$status, , $headers] = $http('GET', '/view/2030/news/', null, null);
check($status === 302 && ($headers['location'] ?? null) === '/editor/login.html', 'one not signed in: the sign-in page, as before');
[$status] = $http('GET', '/view/2031/news/', null, 'kaki');
check($status === 200, 'seen at its new view by anyone signed in');

// ------------------------------------------------ the last switch, taken back after a rename
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
check($publish('/e/2026', 'next', '次の年', 'next') === 200, 'a page of the new 2026');
[$status, $body] = $http('POST', '/api/editions/2026/switch', ['archivePath' => 'y2025']);
check($status === 200 && ($body['ok'] ?? null) === true, 'switched: 2026 live, 2025 in y2025/: ' . $says((array) $body));
$site2 = $filesOf($siteDir);
[$status] = $http('POST', '/api/editions/2025/rename', ['id' => '2022']);
[$status2] = $http('POST', '/api/editions/2026/rename', ['id' => '2028', 'label' => '2028 年度']);
check($status === 200 && $status2 === 200, 'the past one and the live one renamed');
check($rows('SELECT from_id, to_id FROM edition_switches ORDER BY n DESC LIMIT 1') === [['2022', '2028']], 'the record of the switch names them anew: ' . $says($rows('SELECT from_id, to_id FROM edition_switches')));
check($filesOf($siteDir) === $site2, 'the published site: not a byte changed (the past one\'s folder y2025/ too)');
[, $ping] = $http('GET', '/api/ping');
check(($ping['edition']['id'] ?? null) === '2028' && ($ping['edition']['label'] ?? null) === '2028 年度', 'the root says the live one by its new name');
[$status, $body] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
check($status === 200 && ($body['ok'] ?? null) === true && ($body['ready'] ?? true) === true, 'the switch\'s undo looked at: ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/undo-switch', []);
check($status === 200 && ($body['ok'] ?? null) === true, 'and taken back: ' . $says((array) $body));
$list = $listed();
check(($list['2022']['state'] ?? null) === 'live' && ($list['2028']['state'] ?? null) === 'preparing', 'the renamed ones are where they were: ' . $says(array_map(static fn (array $e): string => $e['state'], $list)));
check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'トップ') && !is_file($siteDir . '/y2025/index.html'), 'the site at the root as before the switch');

// ------------------------------------------------ in its own folder: the folder's row and the site's top follow
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status, $body] = $http('POST', '/api/editions/folders', ['folder' => 'f22', 'confirm' => '2026年']);
check($status === 200 && ($body['ok'] ?? null) === true, 'the live one moved to its folder f22/: ' . $says((array) $body));
$site3 = $filesOf($siteDir);
[$status] = $http('POST', '/api/editions/2022/rename', ['id' => '2021']);
check($status === 200 && $rows('SELECT id, folder FROM edition_folders') === [['2021', 'f22']] && $rows('SELECT id FROM top_page') === [['2021']], 'its folder\'s row and the site\'s top name it anew: ' . $says([$rows('SELECT id, folder FROM edition_folders'), $rows('SELECT id FROM top_page')]));
[, $body] = $http('GET', '/api/editions');
check(($body['top']['id'] ?? null) === '2021' && $filesOf($siteDir) === $site3, 'the list says the top sends to it; the site not a byte changed: ' . $says((array) ($body['top'] ?? [])));
// Where the site's top sends, chosen on a list left open: the key of the edition chosen (the review of #367).
[$status, $body] = $http('POST', '/api/editions/top', ['id' => '2021'], 'chief', ["X-WGE-Edition-Key: {$key27}"]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-changed', 'the site\'s top sent to "2021" with another edition\'s key: refused: ' . $status . ' ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/top', ['id' => '2021'], 'chief', ["X-WGE-Edition-Key: {$key26}"]);
check($status === 200, 'with its own key: as before: ' . $status . ' ' . $says((array) $body));
[$status, $body] = $http('POST', '/api/editions/undo-switch', []);
check($status === 200 && ($body['ok'] ?? null) === true && $rows('SELECT id FROM edition_folders') === [], 'the move to its folder taken back: ' . $says((array) $body));

// ------------------------------------------------ the server's lock: one at a time with the others
$lock = fopen($data . '/.editions.lock', 'c');
flock($lock, LOCK_EX);
[$status, $body] = $http('POST', '/api/editions/2031/rename', ['label' => '待つ']);
[$status2, $body2] = $http('POST', '/api/editions/2031/rename', ['label' => '待つ', 'dryRun' => true]);
flock($lock, LOCK_UN);
fclose($lock);
check($status === 409 && ($body['reason'] ?? null) === 'busy' && ($listed()['2031']['label'] ?? null) !== '待つ', 'while another holds the server\'s lock: 409 busy, nothing changed: ' . $status . ' ' . $says((array) $body));
check($status2 === 200 && ($body2['dryRun'] ?? null) === true, 'its look waits for no lock');

// ------------------------------------------------ the command line
[$code, $out, $err] = $run(['--edition-rename', '2031', '--to', '2032', '--dry-run']);
$said = json_decode($out, true);
check($code === 0 && ($said['dryRun'] ?? null) === true && ($said['changes'][0]['to'] ?? null) === "{$origin}/e/2032/editor/" && isset($listed()['2031']), '--edition-rename --dry-run: its look, nothing changed: ' . $out . $err);
[$code, $out, $err] = $run(['--edition-rename', '2031', '--to', '2032', '--label', 'コマンドの名前', '--no-redirect']);
$said = json_decode($out, true);
check($code === 0 && ($said['edition']['id'] ?? null) === '2032' && ($said['edition']['label'] ?? null) === 'コマンドの名前' && ($said['redirect'] ?? null) === false, '--edition-rename: renamed: ' . $out . $err);
check($renamesNow() === ['2022' => '2021', '2023' => '2021', '2025' => '2021', '2026' => '2028', '2030' => '2032'], 'not sent on from 2031, but the older 2030 still sent on, to it now; every other old id to its edition\'s id now: ' . $says($renamesNow()));
$audit = (string) file_get_contents($data . '/audit.jsonl');
check(str_contains($audit, '"actor":"#command-line","path":"/api/editions/2031/rename","status":200') && str_contains($audit, '"path":"/api/editions/2027/rename"'), 'recorded, the screen\'s under who and the command line\'s under #command-line');
foreach ([['--edition-rename'], ['--edition-rename', '2032'], ['--edition-rename', '2032', '--to'], ['--edition-rename', '2032', '--to', '2033', '--folder'], ['--edition-rename', '2032', '--to', '2033', '--nope']] as $args) {
    [$code, , $err] = $run($args);
    check($code === 1 && str_contains($err, 'usage'), implode(' ', $args) . ': usage: ' . $err);
}
[$code, $out] = $run(['--edition-rename', '2032', '--to', '2023']);
check($code === 1 && (json_decode($out, true)['reason'] ?? null) === 'edition-id-renamed', 'an old id sent on: refused there too: ' . $out);
[$code, $out] = $run(['--edition-rename', 'nope', '--label', 'x']);
check($code === 1 && (json_decode($out, true)['reason'] ?? null) === 'edition-unknown', 'one not kept: refused');

// ------------------------------------------------ taken off: its old ids no longer sent on
[$status, $body] = $http('POST', '/api/editions/2032/remove', ['confirm' => '2032']);
check($status === 200 && $renamesNow() === ['2022' => '2021', '2023' => '2021', '2025' => '2021', '2026' => '2028'], 'one taken off the list: its old ids go with it, the others\' stay: ' . $says([$body, $renamesNow()]));
[$status] = $http('GET', '/e/2030/editor/');
check($status === 404, 'its old address leads nowhere');

// ------------------------------------------------ one who must set up the second step first is told nothing of a rename (the review of #367)
[$status] = $http('POST', '/api/editions/2028/visibility', ['visibility' => 'private']);
[$status2, , $headers] = $http('GET', '/view/2026/');
check($status === 200 && $status2 === 302 && ($headers['location'] ?? null) === '/view/2028/', '2028 (once 2026, sent on) made private: its view\'s old address sent on: ' . $status . ' ' . $status2);
proc_terminate($server);
proc_close($server);
$env['WGE_SECOND_FACTOR'] = 'required';
$server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", TestDb::entryRouter($data, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
TestDb::waitForServer($server, $port);
[$status, $body] = $http('GET', '/api/ping', null, 'kaki');
check($status === 403 && ($body['reason'] ?? null) === 'enroll', 'the second step required now: the writer, with the password only, must set it up first: ' . $status);
// At an old id sent on (2023 → 2021): refused as at the new one, never told it. Its API as the new id's
// (403 enroll); an editor's page or file to the sign-in page, as for one not signed in, which sends them
// on to set the second step up.
foreach (['/e/2023/api/ping', '/e/2023/api/pages', '/e/2023/api/pages/top/publish'] as $path) {
    $method = str_ends_with($path, '/publish') ? 'POST' : 'GET';
    [$status, $body, $headers] = $http($method, $path, $method === 'POST' ? ['revision' => 0] : null, 'kaki');
    [$statusNew, $bodyNew] = $http($method, str_replace('/e/2023/', '/e/2021/', $path), $method === 'POST' ? ['revision' => 0] : null, 'kaki');
    check($status === 403 && ($body['reason'] ?? null) === 'enroll' && [$status, $body] === [$statusNew, $bodyNew] && !isset($headers['location']), "{$method} {$path} by one who must set up the second step: refused as at the new id, the new id not said: {$status} " . $says((array) $body));
}
foreach (['/e/2023/editor/index.html', '/e/2023/editor/'] as $path) {
    [$status, $body, $headers] = $http('GET', $path, null, 'kaki');
    check($status === 302 && ($headers['location'] ?? null) === '/editor/login.html' && !str_contains($says((array) $body), '2021'), "GET {$path} by one who must set up the second step: to the sign-in page, the new id not said: {$status} " . ($headers['location'] ?? ''));
}
// The editor's code is everyone's, at any id (standalone.md §7.2): nothing of the new id in it.
[$status, $body, $headers] = $http('GET', '/e/2023/source/schema.json', null, 'kaki');
[, $bodyRoot] = $http('GET', '/source/schema.json', null, null);
check($status === 200 && !isset($headers['location']) && $body === $bodyRoot, 'GET /e/2023/source/schema.json by one who must set up the second step: the code, as anyone\'s, the new id not said: ' . $status);
// The private view: one who must set up the second step sees none of it, at its old address or its own.
foreach (['/view/2026/', '/view/2026/next/', '/view/2028/'] as $path) {
    [$status, , $headers] = $http('GET', $path, null, 'kaki');
    check($status === 302 && ($headers['location'] ?? null) === '/editor/login.html', "GET {$path} by one who must set up the second step: to the sign-in page, as one not signed in: {$status} " . ($headers['location'] ?? ''));
}
proc_terminate($server);
proc_close($server);

// ------------------------------------------------ made while renames run (the review of #367): the table's rule holds
// One made without the server's lock (its own only) checks its id first; two renames in between (a → x,
// not sent on; x → b, sent on) leave x an old id sent on. The edition x is not made then (409), and the
// renames after are as before.
require_once __DIR__ . '/PageStore.php';
require_once __DIR__ . '/SvcAuth.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/Editions.php';
$unitData = $root . '/unit-data';
$unitSite = $root . '/unit-site';
mkdir($unitData, 0775, true);
mkdir($unitSite, 0775, true);
$hook = null;
$pdo = new PDO('sqlite:' . $unitData . '/wge.sqlite');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$unit = new \WebGenEngine\Server\Editions($pdo, $unitData, $unitSite, 'https://x.example/', testHook: static function (string $point) use (&$hook): void {
    if ($point === 'create' && $hook !== null) {
        $run = $hook;
        $hook = null;
        $run();
    }
});
$noEnv = static fn (string $key): string => '';
[$status] = $unit->create(['id' => 'a', 'label' => 'A', 'first' => ['id' => 'r', 'label' => 'R']], $noEnv);
$pdo2 = new PDO('sqlite:' . $unitData . '/wge.sqlite');
$pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$other = new \WebGenEngine\Server\Editions($pdo2, $unitData, $unitSite, 'https://x.example/');
$hook = static function () use ($other): void {
    $other->recordRename('a', 'x', 'A', false);
    $other->recordRename('x', 'b', 'A', true);
};
[$status2, $body2] = $unit->create(['id' => 'x', 'label' => 'X'], $noEnv);
$ids = array_column($pdo2->query('SELECT id, dir FROM editions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'dir', 'id');
check($status === 200 && $status2 === 409 && ($body2['reason'] ?? null) === 'edition-id-renamed' && !isset($ids['x']) && $other->renames() === ['x' => 'b'] && !is_dir($unitData . '/editions/x'), 'one made as x while a → x → b (sent on) ran: refused, nothing made, the table as it must be: ' . $says([$status2, $body2, $ids, $other->renames()]));
$thrown = null;
try {
    $other->recordRename('r', 'r2', 'R', false);
} catch (\Throwable $e) {
    $thrown = $e->getMessage();
}
check($thrown === null, 'a rename after it: as before: ' . (string) $thrown);
// Each row said with its key from the same read of the ledger as the rest of the row (a server on its
// own's Editions, keysSaid: the second review of #367); a front's says none, as before.
try {
    $keyed = new \WebGenEngine\Server\Editions($pdo2, $unitData, $unitSite, 'https://x.example/', keysSaid: true);
    $rowsNow = $other->all();
    $want = array_combine(array_column($rowsNow, 'id'), array_map([\WebGenEngine\Server\Editions::class, 'keyOf'], $rowsNow));
    check(array_column($keyed->described(), 'key', 'id') === $want && ($keyed->describedOne($rowsNow[0])['key'] ?? null) === $want[$rowsNow[0]['id']], 'a server on its own\'s list: each row with its own key: ' . $says(array_column($keyed->described(), 'key', 'id')));
    check(array_filter($other->described(), static fn (array $e): bool => array_key_exists('key', $e)) === [], 'a front\'s: none, as before');
} catch (\Error $e) {
    check(false, 'a server on its own\'s list with its keys: ' . $e->getMessage());
}
unset($pdo, $pdo2, $unit, $other);

removeTree($root);

foreach ($failures as $failure) {
    echo "FAIL {$failure}\n";
}
echo 'php ' . PHP_VERSION . ' (edition rename): ' . $passed . ' passed, ' . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
