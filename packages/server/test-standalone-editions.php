<?php
// Tests for the editions of a server on its own, stage 1 (docs/design/standalone-editions.md): without
// the ledger nothing changes; admins list and make editions; /e/<id>/ is an edition's own pages, for
// those signed in; cron and --rebuild take every edition. Through the real entry over HTTP.
// Usage: php packages/server/test-standalone-editions.php (WGE_TEST_MYSQL: on MySQL there are none, 409)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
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

$entry = __DIR__ . '/standalone-entry.php';
$root = sys_get_temp_dir() . '/wge-test-standalone-editions-' . bin2hex(random_bytes(4));
$data = $root . '/data';
$siteDir = $root . '/site';
mkdir($data, 0775, true);
mkdir($siteDir, 0775, true);
$port = random_int(20000, 59999);
$origin = "http://127.0.0.1:{$port}";
$env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => $siteDir, 'WGE_ORIGIN' => $origin, 'WGE_SITE_URL' => 'https://fest.example/', 'WGE_SITE_NAME' => '合成の祭', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0']
    + array_diff_key(getenv(), array_flip(['WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR', 'WGE_HOME']));

// The entry on the command line: [exit code, stdout, stderr].
$run = static function (array $args, string $stdin = '') use ($entry, $data, $env): array {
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
for ($i = 0; $i < 100 && ($sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1)) === false; $i++) {
    usleep(50_000);
}
if ($sock !== false) {
    fclose($sock);
}

// A request as the editor sends it, with the cookie of whoever is named (null: none): [status, body, headers].
$cookies = [];
$http = static function (string $method, string $path, ?array $input = null, ?string $who = 'chief') use ($origin, &$cookies): array {
    $headers = ["Origin: {$origin}", 'Content-Type: application/json', 'X-WGE-Request: 1'];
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
$ledger = static function () use ($data): bool {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    return $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'editions'")->fetchColumn() !== false;
};

[$status] = $http('GET', '/api/editions', null, null);
check($status === 401, 'before signing in, the editions are not listed: ' . $status);
$http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
[$status, $body] = $http('GET', '/api/users');
check($status === 200, 'signed in');
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status, $body] = $http('POST', '/api/users', ['name' => 'kaki', 'role' => 'writer', 'password' => 'writer-password-1']);
check($status === 200, 'a writer made: ' . json_encode($body));
$http('POST', '/api/login', ['name' => 'kaki', 'password' => 'writer-password-1'], 'kaki');

if (TestDb::onMysql()) {
    // On MySQL or MariaDB the server keeps no editions (standalone-editions.md §1.3).
    [$status, $body] = $http('GET', '/api/editions');
    check($status === 200 && ($body['editions'] ?? null) === [], 'on MySQL: none listed');
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027', 'first' => ['id' => '2026', 'label' => '2026']]);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-sqlite-only', 'on MySQL: none made, 409 edition-sqlite-only: ' . json_encode($body));
} else {
    // ------------------------------------------------ without the ledger: as before
    check($publish('', 'top', 'トップ', '') === 200, 'the site at the root: a page published');
    [$status, $body] = $http('GET', '/api/ping');
    check($status === 200 && !isset($body['edition']), 'without editions ping says none');
    [$status, $body] = $http('GET', '/api/editions');
    check($status === 200 && ($body['ok'] ?? null) === true && ($body['editions'] ?? null) === [] && !$ledger(), 'none listed, and the list makes no ledger: ' . json_encode($body));
    [$status] = $http('GET', '/e/2027/api/ping');
    check($status === 403, 'without editions /e/ is no way, as before: ' . $status);
    [$status, $body] = $http('GET', '/api/editions', null, 'kaki');
    check($status === 403, 'a writer may not list them');
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年'], 'kaki');
    check($status === 403 && !$ledger(), 'nor make one');

    // ------------------------------------------------ the first one made
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年']);
    check($status === 422 && ($body['reason'] ?? null) === 'first-needed' && !$ledger(), 'the first time, the site at the root is named too: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年', 'first' => ['id' => '2026', 'label' => '2026年']]);
    check($status === 200 && ($body['edition']['state'] ?? null) === 'preparing' && $ledger(), 'made, being prepared: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(is_file($data . '/editions/2027/wge.sqlite') && is_file($data . '/editions/2027/site.json'), 'with its own database and settings');
    $settings = json_decode((string) file_get_contents($data . '/editions/2027/site.json'), true);
    check(($settings['name'] ?? null) === '合成の祭', 'its settings the site\'s as served: ' . json_encode($settings, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/editions');
    check($status === 200 && array_column($body['editions'] ?? [], 'state', 'id') === ['2026' => 'live', '2027' => 'preparing'], 'both listed: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/ping');
    check($status === 200 && ($body['edition'] ?? null) === ['id' => '2026', 'label' => '2026年', 'state' => 'live'], 'ping at the root says the live one: ' . json_encode($body['edition'] ?? null, JSON_UNESCAPED_UNICODE));

    // ------------------------------------------------ /e/<id>/: the edition's own pages
    [$status, $body] = $http('GET', '/e/2027/api/ping');
    check($status === 200 && ($body['edition']['state'] ?? null) === 'preparing' && ($body['edition']['id'] ?? null) === '2027', 'ping under /e/2027/ says that edition: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check($publish('/e/2027', 'news', '2027年のお知らせ', 'news') === 200, 'a page of 2027 published under /e/2027/');
    check(is_file($data . '/editions/2027/site/news/index.html') && !is_file($siteDir . '/news/index.html'), 'written in its own folder, never at the root');
    check(str_contains((string) @file_get_contents($data . '/editions/2027/site/news/index.html'), 'noindex'), 'one being prepared says noindex');
    check(!str_contains((string) file_get_contents($siteDir . '/index.html'), 'noindex'), 'the root\'s pages as before');
    [, $rootPages] = $http('GET', '/api/pages');
    [, $edPages] = $http('GET', '/e/2027/api/pages');
    check(!str_contains(json_encode($rootPages), '"news"') && str_contains(json_encode($edPages), '"news"') && !str_contains(json_encode($edPages), '"top"'), 'each lists its own pages');
    [$status, $body] = $http('GET', '/e/2027/api/pages', null, 'kaki');
    check($status === 200, 'a writer opens its pages too');
    [$status, $body] = $http('POST', '/e/2027/api/pages/news/publish', ['revision' => 1], 'kaki');
    check($status === 403, 'and may not publish there, as at the root: ' . $status);
    $audit = (string) file_get_contents($data . '/audit.jsonl');
    check(str_contains($audit, '"path":"/e/2027/api/pages/news/publish"'), 'the record says which edition');

    // Before signing in, nothing of it is opened.
    [$status] = $http('GET', '/e/2027/api/pages', null, null);
    check($status === 401, 'its pages need signing in');
    [$status, $body] = $http('GET', '/e/2027/api/ping', null, null);
    check($status === 401 && ($body['login'] ?? null) === true, 'its ping says to sign in, as the root\'s');
    [$status, , $headers] = $http('GET', '/e/2027/editor/', null, null);
    check($status === 302 && ($headers['location'] ?? null) === '/editor/login.html', 'its editor sends to the sign-in page at the root: ' . $status . ' ' . ($headers['location'] ?? ''));
    [$status, $body] = $http('GET', '/e/nope/api/ping', null, null);
    check($status === 401, 'nor is an edition that is not there said to be missing before signing in');

    // Only an edition's own ways.
    foreach ([['POST', '/e/2027/api/login'], ['GET', '/e/2027/api/users'], ['GET', '/e/2027/api/settings'], ['GET', '/e/2027/api/editions'], ['GET', '/e/2027/api/backups'], ['GET', '/e/2027/api/presence'], ['GET', '/e/2027/editor/plugin-ui/x/'], ['GET', '/e/2027/e/2027/api/ping']] as [$method, $path]) {
        [$status] = $http($method, $path, $method === 'POST' ? [] : null);
        check($status === 404, "{$method} {$path}: not an edition's way (404): {$status}");
    }
    [$status, $body] = $http('GET', '/e/nope/api/ping');
    check($status === 404 && ($body['reason'] ?? null) === 'edition-unknown', 'an edition not kept: 404');
    [$status, , $headers] = $http('GET', '/e/2027/editor/index.html');
    check($status === 200 && str_contains($headers['content-security-policy'] ?? '', "default-src"), 'its editor\'s files, with the editor\'s policy');

    // A second one, made as a copy of the live one.
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2028', 'label' => '2028年', 'copy' => ['from' => '2026']]);
    check($status === 200 && is_file($data . '/editions/2028/wge.sqlite'), 'one made as a copy of the site at the root: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [, $copied] = $http('GET', '/e/2028/api/pages');
    check(str_contains(json_encode($copied), '"top"'), 'with its pages');

    // ------------------------------------------------ the command line: every edition
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 0 && str_contains($out, 'edition 2027: wrote') && str_contains($out, 'edition 2028: wrote'), '--rebuild writes every edition: ' . $out . $err);
    [$code, $out, $err] = $run(['--rebuild', '--edition', '2027']);
    check($code === 0 && str_contains($out, 'edition 2027: wrote 1 published pages'), '--rebuild --edition writes the one named: ' . $out . $err);
    [$code, , $err] = $run(['--rebuild', '--edition', 'nope']);
    check($code === 1 && str_contains($err, '--edition'), 'and refuses one not kept');
    [$code, $out, $err] = $run(['--cron']);
    check($code === 0, '--cron runs over the editions: ' . $out . $err);

    // An edition that cannot be opened stops no other.
    rename($data . '/editions/2028/wge.sqlite', $data . '/editions/2028/wge.sqlite.away');
    [$status, $body] = $http('GET', '/e/2028/api/ping');
    check($status === 503 && ($body['reason'] ?? null) === 'edition-unavailable' && !str_contains(json_encode($body), $data), 'one whose database is gone: 503, without saying where: ' . json_encode($body));
    [$status] = $http('GET', '/e/2027/api/ping');
    check($status === 200, 'the others are as they were');
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 1 && str_contains($out, 'edition 2027: wrote') && str_contains($err, 'edition 2028'), '--rebuild writes the rest and says which failed: ' . $out . $err);
    rename($data . '/editions/2028/wge.sqlite.away', $data . '/editions/2028/wge.sqlite');
}

proc_terminate($server);
proc_close($server);
removeTree($root);

foreach ($failures as $failure) {
    echo "FAIL {$failure}\n";
}
echo 'php ' . PHP_VERSION . ' (standalone editions): ' . $passed . ' passed, ' . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
