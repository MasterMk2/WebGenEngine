<?php
// Tests for the editions of a server on its own, stage 1 (docs/design/standalone-editions.md): without
// the ledger nothing changes (the list says the site at the root apart, named by default, §0.8); admins
// list and make editions; /e/<id>/ is an edition's own pages, for those signed in; cron and --rebuild
// take every edition. Through the real entry over HTTP.
// Usage: php packages/server/test-standalone-editions.php (WGE_TEST_MYSQL: on MySQL there are none, 409)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Editions.php';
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
$port = TestDb::freePort();
$origin = "http://127.0.0.1:{$port}";
$env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => $siteDir, 'WGE_ORIGIN' => $origin, 'WGE_SITE_URL' => 'https://fest.example/', 'WGE_SITE_NAME' => '合成の祭', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0', 'WGE_SITE_HTACCESS' => 'always']
    + array_diff_key(getenv(), array_flip(['WGE_SITE_HTACCESS', 'WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR', 'WGE_HOME', 'WGE_EDITION_URL']));

// The entry on the command line, with the server's settings ($env as it is then; $more over them):
// [exit code, stdout, stderr].
$run = static function (array $args, string $stdin = '', array $more = []) use ($entry, $data, &$env): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data), $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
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
// ("Name: value"): [status, body, headers].
$cookies = [];
$http = static function (string $method, string $path, ?array $input = null, ?string $who = 'chief', array $more = []) use (&$origin, &$cookies): array {
    $headers = ["Origin: {$origin}", 'Content-Type: application/json', 'X-WGE-Request: 1', ...$more];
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
// The live edition under its own address (/e/<live>/, where the root's list, editor and home go) is
// named by its ping as the root's ping names it: the line under the editor's toolbar reads it
// (standalone-editions.md §2.4, 2026-12-17; before, it named none there).
$namesLive = static function (string $live, string $when) use ($http): void {
    [, $root] = $http('GET', '/api/ping');
    [$status, $body] = $http('GET', "/e/{$live}/api/ping");
    check($status === 200 && ($root['edition']['id'] ?? null) === $live && ($root['edition']['state'] ?? null) === 'live' && ($body['edition'] ?? null) === $root['edition'], "{$when}: ping under /e/{$live}/ names the live one as the root's does: " . json_encode([$root['edition'] ?? null, $body['edition'] ?? null], JSON_UNESCAPED_UNICODE));
};
// Publishing under the live one's address does all that publishing at the root does (standalone-
// editions.md §2.4, 2026-12-17; before, none of it ran there): the site's block follows its 404 page
// and its old addresses, the pages a form answers with are written again, and a page whose forms
// cannot be told apart is not published. $folder: where the live one is kept ('' at the site's top);
// the block is the site top's either way, never its folder's. Wants a page with a form published there.
$liveAfterWork = static function (string $live, string $folder, string $when) use ($http, $publish, $siteDir): void {
    $at = "/e/{$live}";
    $in = $folder === '' ? '' : "{$folder}/";
    $block = static fn (): string => (string) @file_get_contents($siteDir . '/.htaccess');
    [$status, $body] = $http('POST', "{$at}/api/pages/part-404/publish", ['revision' => 0]);
    $version = $body['published']['id'] ?? null;
    [$status2] = $http('POST', "{$at}/api/pages/part-404/undo-publish", ['versionId' => $version, 'unpublish' => true]);
    check($status === 200 && $status2 === 200 && !str_contains($block(), 'ErrorDocument 404'), "{$when}: the 404 page taken back under {$at}/: the block no longer names it, as from the root: {$status} {$status2} " . $block());
    [$status] = $http('POST', "{$at}/api/pages/part-404/publish", ['revision' => 0]);
    check($status === 200 && str_contains($block(), "ErrorDocument 404 /{$in}404.html"), "{$when}: published again there: named again: {$status} " . $block());
    check($publish($at, 'moving', '移るお知らせ', 'move-a/index.html') === 200, "{$when}: a page published under {$at}/");
    $http('POST', "{$at}/api/pages/moving/meta", ['title' => '移るお知らせ', 'path' => 'move-b/index.html']);
    [$status] = $http('POST', "{$at}/api/pages/moving/publish", ['revision' => 0]);
    check($status === 200 && str_contains($block(), "/{$in}move-a") && str_contains($block(), "/{$in}move-b/") && ($folder === '' || !is_file($siteDir . "/{$folder}/.htaccess")), "{$when}: moved there: its old address sent on by the site top's block: {$status} " . $block());
    $answer = $siteDir . '/' . $in . '_wge/forms/sent.html';
    $was = is_file($answer);
    @unlink($answer);
    check($was && $publish($at, 'another', 'もう一つ', 'another/index.html') === 200 && is_file($answer), "{$when}: a page published there writes the pages a form answers with again (one was taken away)");
    $twice = "<Section>\n  <Form name=\"apply\">\n    <Field type=\"text\" name=\"a\" label=\"A\" />\n    <Submit>送る</Submit>\n  </Form>\n  <Form name=\"apply\">\n    <Field type=\"text\" name=\"b\" label=\"B\" />\n    <Submit>送る</Submit>\n  </Form>\n</Section>\n";
    $http('POST', "{$at}/api/pages/twice/load", ['initialSource' => $twice]);
    $http('POST', "{$at}/api/pages/twice/meta", ['title' => '二つのフォーム', 'path' => 'twice/index.html']);
    [$status, $body] = $http('POST', "{$at}/api/pages/twice/publish", ['revision' => 0]);
    check($status === 422 && ($body['problem'] ?? null) === 'form-name-twice' && !is_file($siteDir . '/' . $in . 'twice/index.html'), "{$when}: two forms of one name are not published there, as at the root: {$status} " . json_encode($body, JSON_UNESCAPED_UNICODE));
};
// The tables (and their indexes) of a data folder's database, and the files under a folder with their
// bytes' hashes: what nothing may change while the server keeps no ledger (editions.md §2).
$tablesOf = static fn (string $dir): array => (new PDO('sqlite:' . $dir . '/wge.sqlite'))->query('SELECT type, name, sql FROM sqlite_master ORDER BY type, name')->fetchAll(PDO::FETCH_NUM);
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
// The year now in a time zone, as the test sees it (not the server's code): before and after a request,
// either may be the one said (a request across the new year).
$yearNow = static fn (string $zone): string => (new DateTimeImmutable('now', new DateTimeZone($zone)))->format('Y');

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
    check($status === 200 && ($body['editions'] ?? null) === [] && is_string($body['unavailable'] ?? null), 'on MySQL: none listed, and the screen told why');
    check(!array_key_exists('current', $body), 'nor the site at the root said as the first edition it would become (none may be made): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/editions/brief', null, 'kaki');
    check($status === 200 && ($body['editions'] ?? null) === [], 'on MySQL: none in brief either: ' . json_encode($body));
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027', 'first' => ['id' => '2026', 'label' => '2026']]);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-sqlite-only', 'on MySQL: none made, 409 edition-sqlite-only: ' . json_encode($body));
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027']);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-sqlite-only', 'nor without the site at the root named: ' . json_encode($body));
} else {
    // ------------------------------------------------ without the ledger: as before
    check($publish('', 'top', 'トップ', '') === 200, 'the site at the root: a page published');
    [$status, $pinged] = $http('GET', '/api/ping');
    check($status === 200 && !isset($pinged['edition']), 'without editions ping says none');
    // (The database's own files aside: a session's last use is written now and then. Its tables are compared.)
    $dataFiles = static fn (): array => array_diff_key($filesOf($data), array_flip(['audit.jsonl', 'wge.sqlite', 'wge.sqlite-wal', 'wge.sqlite-shm', 'wge.sqlite-journal']));
    $tablesBefore = $tablesOf($data);
    $dataBefore = $dataFiles();
    $siteBefore = $filesOf($siteDir);
    $before = $yearNow('Asia/Tokyo');
    [$status, $body] = $http('GET', '/api/editions');
    $after = $yearNow('Asia/Tokyo');
    check($status === 200 && ($body['ok'] ?? null) === true && ($body['editions'] ?? null) === [] && !$ledger(), 'none listed, and the list makes no ledger: ' . json_encode($body));
    check(($body['standalone'] ?? null) === true && !isset($body['unavailable']), 'the list says a server on its own, where one may be made');
    // The site at the root said apart, as the live first edition it becomes (standalone-editions.md §0.8):
    // named by default the year in the site's time zone (none set: Asia/Tokyo), in the request's language.
    $current = $body['current'] ?? null;
    $year = is_array($current) && in_array($current['id'] ?? null, [$before, $after], true) ? $current['id'] : $after;
    check($current === ['id' => $year, 'label' => "{$year} 年度", 'state' => 'live', 'atRoot' => true, 'url' => 'https://fest.example/', 'provisional' => true], 'the site at the root said as the first edition it becomes, named by default: ' . json_encode($current, JSON_UNESCAPED_UNICODE));
    [, $body] = $http('GET', '/api/editions', null, 'chief', ['X-WGE-Lang: en']);
    check(($body['current']['label'] ?? null) === ($body['current']['id'] ?? false) && ($body['current']['id'] ?? null) === $year, 'its name tag in English: the year alone: ' . json_encode($body['current'] ?? null, JSON_UNESCAPED_UNICODE));
    [, $body] = $http('GET', '/api/editions', null, 'chief', ['Accept-Language: en-US,en;q=0.9']);
    check(($body['current']['label'] ?? null) === $year, 'the browser\'s language, where the editor says none: ' . json_encode($body['current'] ?? null, JSON_UNESCAPED_UNICODE));
    [, $body] = $http('GET', '/api/editions', null, 'chief', ['X-WGE-Lang: ja', 'Accept-Language: en']);
    check(($body['current']['label'] ?? null) === "{$year} 年度", 'the editor\'s language first: ' . json_encode($body['current'] ?? null, JSON_UNESCAPED_UNICODE));
    // In brief, to all signed in (edition-switcher.md §4): none, and the site at the root not said apart.
    [$status, $body] = $http('GET', '/api/editions/brief', null, 'kaki');
    check($status === 200 && ($body['ok'] ?? null) === true && ($body['editions'] ?? null) === [] && !array_key_exists('current', $body), 'in brief, to a writer: none yet: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check($tablesOf($data) === $tablesBefore && !$ledger(), 'no table made by listing them');
    check($dataFiles() === $dataBefore && $filesOf($siteDir) === $siteBefore, 'nor any file written, in the data folder or the site\'s: ' . json_encode(array_keys(array_diff_assoc($dataFiles(), $dataBefore))));
    [$status, $body] = $http('GET', '/api/ping');
    check($status === 200 && $body === $pinged, 'ping as before: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status] = $http('GET', '/e/2027/api/ping');
    check($status === 403, 'without editions /e/ is no way, as before: ' . $status);
    [$status, $body] = $http('GET', '/api/editions', null, 'kaki');
    check($status === 403, 'a writer may not list them');
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年'], 'kaki');
    check($status === 403 && !$ledger(), 'nor make one');

    // ------------------------------------------------ the first one made
    // The site at the root named in a form not an edition's: refused, as before.
    foreach ([['id' => 'Bad Id', 'label' => '2026年'], ['id' => '2026', 'label' => ''], 'x'] as $first) {
        [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年', 'first' => $first]);
        check($status === 422 && ($body['reason'] ?? null) === 'first-needed' && !$ledger(), 'the site at the root named wrongly: refused: ' . json_encode([$first, $body], JSON_UNESCAPED_UNICODE));
    }
    // Not named: the name it takes by default (§0.8); the next one may not have it too.
    [$status, $body] = $http('POST', '/api/editions', ['id' => $year, 'label' => 'x']);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-exists' && !$ledger() && !is_dir($data . '/editions'), 'the next one named as the site at the root by default: 409, nothing made: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('POST', '/api/editions', ['copy' => ['from' => $year], 'dryRun' => true]);
    check($status === 200 && ($body['dryRun'] ?? null) === true && is_array($body['plan'] ?? null) && !$ledger() && !is_dir($data . '/editions'), 'a copy of it looked at under that name, nothing made: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check($tablesOf($data) === $tablesBefore, 'still no table made');
    // Named (as the screen sends the name its fields hold): that name.
    [$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年', 'first' => ['id' => '2026', 'label' => '2026年']]);
    check($status === 200 && ($body['edition']['state'] ?? null) === 'preparing' && $ledger(), 'made, being prepared: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(is_file($data . '/editions/2027/wge.sqlite') && is_file($data . '/editions/2027/site.json'), 'with its own database and settings');
    $settings = json_decode((string) file_get_contents($data . '/editions/2027/site.json'), true);
    check(($settings['name'] ?? null) === '合成の祭', 'its settings the site\'s as served: ' . json_encode($settings, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/editions');
    check($status === 200 && array_column($body['editions'] ?? [], 'state', 'id') === ['2026' => 'live', '2027' => 'preparing'], 'both listed: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    // In brief, to all signed in (edition-switcher.md §4): their ids, names, states and how each is shown,
    // the live one first; nothing else of the admins' list (no key, address, switch, nor its server's kind).
    $brief = [['id' => '2026', 'label' => '2026年', 'state' => 'live', 'visibility' => 'public'], ['id' => '2027', 'label' => '2027年', 'state' => 'preparing', 'visibility' => 'noindex']];
    foreach (['kaki', 'chief'] as $who) {
        [$status, $body] = $http('GET', '/api/editions/brief', null, $who);
        check($status === 200 && ($body['editions'] ?? null) === $brief && array_diff(array_keys($body), ['wge', 'ok', 'editions']) === [], "in brief, to {$who}: " . json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    [$status] = $http('GET', '/api/editions/brief', null, null);
    [$status2] = $http('POST', '/api/editions/brief', [], 'kaki');
    check($status === 401 && $status2 === 403, 'not before signing in (401), and no way to write it (not in the table: 403): ' . $status . ' ' . $status2);
    [$status, $body] = $http('GET', '/api/ping');
    // With what tells it from any other edition (edition-rename.md §3.4: its time made and its data folder's mark).
    check($status === 200 && array_diff_key($body['edition'] ?? [], ['key' => true]) === ['id' => '2026', 'label' => '2026年', 'state' => 'live'] && preg_match('/^[0-9]+-[0-9a-f]{12}$/D', (string) ($body['edition']['key'] ?? '')) === 1, 'ping at the root says the live one: ' . json_encode($body['edition'] ?? null, JSON_UNESCAPED_UNICODE));
    $namesLive('2026', 'made');
    // The site's own ways stay closed under the live one's address too (Standalone::IN_EDITION): its
    // screens ask the root's (nav-core.mjs siteWaysOf), whose pages are the live one's own. Who has a
    // page open: beaten at the root, listed at the root.
    foreach (['/e/2026/api/cron', '/e/2026/api/security/summary', '/e/2026/api/presence', '/e/2026/api/inquiries/count'] as $path) {
        [$status, $body] = $http('GET', $path);
        check($status === 404 && ($body['reason'] ?? null) === 'not-in-edition', "GET {$path}: the root's way, not the live one's: {$status} " . json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    [$status] = $http('POST', '/api/pages/top/presence', ['tab' => str_repeat('a', 22)]);
    [$status2, $body2] = $http('GET', '/api/presence', null, 'kaki');
    check($status === 200 && $status2 === 200 && ($body2['pages']['top'] ?? null) === ['chief'], 'the live one\'s page beaten at the root is listed there: ' . $status . ' ' . $status2 . ' ' . json_encode($body2, JSON_UNESCAPED_UNICODE));
    // Another process holds the write lock of the people's database (the data folder's) a moment
    // (300 ms): a beat at the root waits for it and is answered, as every write (operations.md §8.2).
    // Here the pages are in that database too: without the read closed first, a 500 at once. After
    // the switch (below) the pages are in the live one's own file, and the beat waited before too.
    $beatLocked = static function (string $page, string $when) use ($http, $data): void {
        $child = proc_open([PHP_BINARY, '-r', '$p = new PDO($argv[1]); $p->exec("BEGIN IMMEDIATE"); echo "ready\n"; usleep((int) $argv[2] * 1000); $p->exec("COMMIT");', '--', 'sqlite:' . $data . '/wge.sqlite', '300'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $ready = trim((string) fgets($pipes[1]));
        [$status, $body] = $http('POST', "/api/pages/{$page}/presence", ['tab' => str_repeat('a', 22)]);
        $childErr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($child);
        check($ready === 'ready' && $childErr === '' && $status === 200 && ($body['ok'] ?? null) === true, "{$when}: a beat waits for another's write lock held a moment, and is answered: {$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . $childErr);
    };
    $beatLocked('top', 'the first edition live');

    // ------------------------------------------------ /e/<id>/: the edition's own pages
    [$status, $body] = $http('GET', '/e/2027/api/ping');
    check($status === 200 && ($body['edition']['state'] ?? null) === 'preparing' && ($body['edition']['id'] ?? null) === '2027', 'ping under /e/2027/ says that edition: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check($publish('/e/2027', 'news', '2027年のお知らせ', 'news') === 200, 'a page of 2027 published under /e/2027/');
    check(is_file($data . '/editions/2027/site/news/index.html') && !is_file($siteDir . '/news/index.html'), 'written in its own folder, never at the root');
    check(str_contains((string) @file_get_contents($data . '/editions/2027/site/news/index.html'), 'noindex'), 'one being prepared says noindex');
    check(!str_contains((string) file_get_contents($siteDir . '/index.html'), 'noindex'), 'the root\'s pages as before');
    // Who has a page open is the site's (the root's way): an edition's beat is refused as its list is,
    // in JSON (2026-12-17; before, one being prepared answered 500).
    foreach (['/e/2027/api/pages/news/presence', '/e/2026/api/pages/top/presence'] as $path) {
        [$status, $body] = $http('POST', $path, ['tab' => str_repeat('c', 22)]);
        check($status === 404 && ($body['reason'] ?? null) === 'not-in-edition', "POST {$path}: the root's way, said as such: {$status} " . json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    [, $rootPages] = $http('GET', '/api/pages');
    [, $edPages] = $http('GET', '/e/2027/api/pages');
    check(!str_contains(json_encode($rootPages), '"news"') && str_contains(json_encode($edPages), '"news"') && !str_contains(json_encode($edPages), '"top"'), 'each lists its own pages');
    // The list's reads of its pages are its own: the drafts to publish together, and a year's check
    // (what a new year's site is for). Before 2026-12-16 they were the root's ways only.
    $http('POST', '/e/2027/api/pages/plan/load', ['initialSource' => $page('2027年の計画')]);
    [$status, $body] = $http('GET', '/e/2027/api/unpublished');
    $unpublished = array_column(is_array($body['pages'] ?? null) ? $body['pages'] : [], 'id');
    check($status === 200 && in_array('plan', $unpublished, true) && !in_array('news', $unpublished, true), 'its drafts not yet published, its own: ' . $status . ' ' . json_encode($unpublished));
    [, $rootBody] = $http('GET', '/api/unpublished');
    check(!in_array('plan', array_column(is_array($rootBody['pages'] ?? null) ? $rootBody['pages'] : [], 'id'), true), 'never the root\'s');
    [$status, $body] = $http('GET', '/e/2027/api/year-check/2026');
    check($status === 200 && ($body['year'] ?? null) === 2026 && is_array($body['pages'] ?? null), 'a year\'s check of its pages: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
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
    foreach ([['POST', '/e/2027/api/login'], ['GET', '/e/2027/api/users'], ['GET', '/e/2027/api/settings'], ['GET', '/e/2027/api/editions'], ['GET', '/e/2027/api/editions/brief'], ['GET', '/e/2027/api/backups'], ['GET', '/e/2027/api/presence'], ['GET', '/e/2027/editor/plugin-ui/x/'], ['GET', '/e/2027/e/2027/api/ping']] as [$method, $path]) {
        [$status] = $http($method, $path, $method === 'POST' ? [] : null);
        check($status === 404, "{$method} {$path}: not an edition's way (404): {$status}");
    }
    // The root's own ways asked from an edition's editor (one of the site's screens opened there): still
    // 404 and nothing opened, but said in JSON with why, so that the screen says so rather than taking
    // a page not the API's for a WAF's (standalone-editions.md §2.3, 2026-12-16).
    foreach ([['GET', '/e/2027/api/redirects'], ['GET', '/e/2027/api/settings'], ['GET', '/e/2027/api/security/summary'], ['GET', '/e/2027/api/account'], ['POST', '/e/2027/api/backups'],
        // Someone's access keys are the site's, as the people are (mcp.md §3.2).
        ['GET', '/e/2027/api/users/kaki/access-keys'], ['POST', '/e/2027/api/users/kaki/access-keys/0123456789abcdef/delete'], ['POST', '/e/2026/api/users/kaki/access-keys/0123456789abcdef/delete'],
        ['GET', '/e/2027/api/agent-proposals'], ['POST', '/e/2027/api/agent-proposals/1/done']] as [$method, $path]) {
        [$status, $body] = $http($method, $path, $method === 'POST' ? [] : null);
        check($status === 404 && ($body['reason'] ?? null) === 'not-in-edition' && is_string($body['message'] ?? null) && $body['message'] !== '', "{$method} {$path}: the root's way, said as such: {$status} " . json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    [$status, $body] = $http('GET', '/e/2027/api/nope');
    check($status === 404 && !is_array($body), 'no way at all: as before, not an answer of the API: ' . $status);
    // Signing out from an edition's editor ends the session (the root's: one for every edition).
    $http('POST', '/api/login', ['name' => 'kaki', 'password' => 'writer-password-1'], 'leaver');
    [$status] = $http('GET', '/e/2027/api/pages', null, 'leaver');
    check($status === 200, 'signed in, an edition\'s pages open: ' . $status);
    [$status, $body] = $http('POST', '/e/2027/api/logout', [], 'leaver');
    check($status === 200 && ($body['ok'] ?? null) === true, 'signing out from an edition\'s editor: ' . $status . ' ' . json_encode($body));
    [$status] = $http('GET', '/e/2027/api/pages', null, 'leaver');
    check($status === 401, 'and that session is over, there: ' . $status);
    [$status] = $http('GET', '/api/pages', null, 'leaver');
    check($status === 401, 'and at the root: ' . $status);
    // Answered as at the root, so with its guard: from another origin it is refused and the session stays.
    $http('POST', '/api/login', ['name' => 'kaki', 'password' => 'writer-password-1'], 'stayer');
    $away = stream_context_create(['http' => ['method' => 'POST', 'header' => "Origin: https://elsewhere.example\r\nContent-Type: application/json\r\nX-WGE-Request: 1\r\nCookie: " . ($cookies['stayer'] ?? ''), 'content' => '{}', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
    @file_get_contents($origin . '/e/2027/api/logout', false, $away);
    $awayHead = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    check(preg_match('#^HTTP/\S+ 403#', $awayHead[0] ?? '') === 1, 'signing out from an edition\'s address, sent from another origin: refused, as at the root: ' . ($awayHead[0] ?? ''));
    [$status] = $http('GET', '/e/2027/api/pages', null, 'stayer');
    check($status === 200, 'and that session stays: ' . $status);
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

    // ------------------------------------------------ stage 2: the switch (standalone-editions.md §2)
    // The contact forms are the root's: an edition being prepared has none (they would have nowhere to go).
    $formPage = "<Section>\n  <Heading level=\"1\">申し込み</Heading>\n  <Form name=\"apply\">\n    <Field type=\"text\" name=\"name\" label=\"お名前\" />\n    <Submit>送る</Submit>\n  </Form>\n</Section>\n";
    [$status, $body] = $http('POST', '/e/2027/api/pages/entry/load', ['initialSource' => $formPage]);
    check($status === 422 && ($body['reason'] ?? null) === 'form-closed', 'a form in 2027 while it is being prepared: none: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    // A form as a visitor's browser sends it: no cookie; no Origin, or the page's ($from). [status, Location]
    $sendForm = static function (string $pageId, ?string $from = null) use (&$origin): array {
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded' . ($from === null ? '' : "\r\nOrigin: {$from}"), 'content' => 'name=' . rawurlencode('合成 太郎'), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
        @file_get_contents($origin . "/api/forms/{$pageId}/apply", false, $context);
        $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $location = '';
        foreach ($head as $line) {
            if (preg_match('/^Location: (.*)$/i', $line, $m) === 1) {
                $location = trim($m[1]);
            }
        }
        return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, $location];
    };

    // Who may: an admin who has just signed in again; a writer never.
    [$status] = $http('POST', '/api/editions/2027/switch/preview', ['archivePath' => '2026'], 'kaki');
    check($status === 403, 'a writer may not even look at a switch');
    [$status, $body] = $http('POST', '/api/editions/2027/switch/preview', ['archivePath' => '2026']);
    check($status === 200 && ($body['ok'] ?? null) === true, 'the switch looked at first: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(!is_dir($siteDir . '/2026') && !is_file($siteDir . '/news/index.html'), 'and looking changes nothing');
    $chiefSession = $cookies['chief'];
    $http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
    [$status, $body] = $http('POST', '/api/editions/2027/switch', ['archivePath' => '2026']);
    check($status === 403 && ($body['reason'] ?? null) === 'reauth', 'the switch itself needs the password again: ' . $status . ' ' . json_encode($body));
    [$code, $out, $err] = $run(['--edition-switch', '2027', '--archive-path', '2026', '--dry-run']);
    check($code === 0 && ($decoded = json_decode($out, true)) !== null && ($decoded['ok'] ?? null) === true && !is_dir($siteDir . '/2026'), 'the command line looks at it too (--dry-run): ' . $out . $err);

    $http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
    [$status, $body] = $http('POST', '/api/editions/2027/switch', ['archivePath' => '2026']);
    check($status === 200 && ($body['ok'] ?? null) === true && !isset($body['rootNotWritten']), 'switched: 2027 at the root, 2026 under /2026/: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/2026/index.html'), 'トップ'), '2026\'s top page now in its folder');
    check(str_contains((string) @file_get_contents($siteDir . '/news/index.html'), '2027年のお知らせ'), '2027\'s page at the root');
    check(!str_contains((string) @file_get_contents($siteDir . '/news/index.html'), 'noindex'), 'no longer saying noindex');
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), '2026/'), 'where 2026\'s top was, a page that sends to its new place');
    [$status, $body] = $http('GET', '/api/ping');
    check($status === 200 && ($body['edition']['id'] ?? null) === '2027' && ($body['edition']['state'] ?? null) === 'live', 'ping at the root says 2027: ' . json_encode($body['edition'] ?? null, JSON_UNESCAPED_UNICODE));
    [, $rootPages] = $http('GET', '/api/pages');
    check(str_contains(json_encode($rootPages), '"news"') && !str_contains(json_encode($rootPages), '"top"'), 'the root lists 2027\'s pages');
    [$status, $body] = $http('GET', '/e/2026/api/ping');
    check($status === 200 && ($body['edition']['state'] ?? null) === 'past', '/e/2026/ is the past one: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    $namesLive('2027', 'switched');
    [$status] = $http('POST', '/e/2026/api/pages/top/publish', ['revision' => 1]);
    check($status === 409, 'and is not written: ' . $status);

    // The people are where they were: signing in, the list of them, the writer's session.
    [$status, $body] = $http('GET', '/api/users');
    check($status === 200 && in_array('kaki', array_column($body['users'] ?? [], 'name'), true), 'the people as before: ' . $status);
    [$status] = $http('GET', '/api/pages', null, 'kaki');
    check($status === 200, 'the writer still signed in');
    $http('POST', '/api/login', ['name' => 'kaki', 'password' => 'writer-password-1'], 'kaki');
    [$status] = $http('GET', '/api/pages', null, 'kaki');
    check($status === 200, 'and signs in again');
    [$status, $body] = $http('POST', '/api/pages/news/presence', ['tab' => str_repeat('c', 22)]);
    [$status2, $body2] = $http('GET', '/api/presence');
    check($status === 200 && $status2 === 200, 'who is editing what, after the switch: ' . $status . ' ' . $status2 . ' ' . json_encode([$body, $body2]));
    $beatLocked('news', 'after the switch');

    // The root's own: the contact form, the 404 page and the redirects (standalone-editions.md §2.4).
    [$status, $body] = $http('POST', '/api/pages/entry/load', ['initialSource' => $formPage]);
    $http('POST', '/api/pages/entry/meta', ['title' => '申し込み', 'path' => 'entry/index.html']);
    [$status2, $body2] = $http('POST', '/api/pages/entry/publish', ['revision' => 0]);
    check($status === 200 && $status2 === 200, 'a page with a form published at the root after the switch: ' . json_encode([$body, $body2], JSON_UNESCAPED_UNICODE));
    [$status, $location] = $sendForm('entry');
    check($status === 303 && str_contains($location, 'sent') && !str_contains($location, 'error'), 'the root takes 2027\'s form: ' . $status . ' ' . $location);
    check(is_file($siteDir . '/.htaccess'), 'the site\'s .htaccess written');
    $http('POST', '/api/pages/part-404/load', ['initialSource' => $page('見つかりません')]);
    [$status, $body] = $http('POST', '/api/pages/part-404/publish', ['revision' => 0]);
    check($status === 200, 'a 404 page at the root after the switch: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404'), 'and the web server told of it: ' . (string) @file_get_contents($siteDir . '/.htaccess'));
    [$status, $body] = $http('POST', '/api/pages/news/meta', ['title' => '2027年のお知らせ', 'path' => 'topics/index.html']);
    [$status2, $body2] = $http('POST', '/api/pages/news/publish', ['revision' => 0]);
    $htaccess = (string) @file_get_contents($siteDir . '/.htaccess');
    check($status2 === 200 && preg_match('#Redirect(?:Match)?\s+301\s+\S*news#', $htaccess) === 1, 'a page moved at the root leaves a redirect: ' . $status2 . ' ' . json_encode($body2, JSON_UNESCAPED_UNICODE) . ' ' . $htaccess);
    check(is_file($siteDir . '/2026/index.html'), '2026\'s folder left as it is');
    $liveAfterWork('2027', '', 'at the root');

    // The command line after the switch.
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 0 && str_contains($out, 'edition 2028: wrote') && !str_contains($out, 'edition 2027'), '--rebuild: the root is 2027, the rest by name: ' . $out . $err);
    check(str_contains((string) @file_get_contents($siteDir . '/topics/index.html'), '2027年のお知らせ') && str_contains((string) @file_get_contents($siteDir . '/2026/index.html'), 'トップ'), 'and writes 2027 at the root, 2026 in its folder');
    [$code, $out, $err] = $run(['--cron']);
    check($code === 0, '--cron after the switch: ' . $out . $err);

    // Undone: as it was.
    [$status, $body] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
    check($status === 200 && ($body['ok'] ?? null) === true && is_dir($siteDir . '/2026'), 'the undo looked at first: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('POST', '/api/editions/undo-switch', []);
    check($status === 200 && ($body['ok'] ?? null) === true, 'undone: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/ping');
    check(($body['edition']['id'] ?? null) === '2026', 'ping says 2026 again: ' . json_encode($body['edition'] ?? null));
    $namesLive('2026', 'undone');
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'トップ') && !is_file($siteDir . '/2026/index.html'), '2026 at the root again');
    [$status] = $http('GET', '/api/users');
    check($status === 200, 'the people as before');

    // ------------------------------------------------ stage 3: an edition's own ways, for the screen
    [$status, $body] = $http('GET', '/api/editions');
    check($status === 200 && ($body['standalone'] ?? null) === true && ($body['lastSwitch']['undone'] ?? null) === true && array_key_exists('switching', $body), 'the list says the last switch and that it is a server on its own\'s: ' . json_encode($body['lastSwitch'] ?? null));
    [$status, $body] = $http('GET', '/api/editions/2027/settings');
    check($status === 200 && ($body['settings']['name'] ?? null) === '合成の祭' && !isset($body['atRoot']) && is_string($body['hash'] ?? null), 'one being prepared: its settings read: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('POST', '/api/editions/2027/settings', ['settings' => ['name' => '合成の祭 2027'] + $body['settings'], 'expectedHash' => $body['hash']]);
    check($status === 200, 'and changed: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check((json_decode((string) file_get_contents($data . '/editions/2027/site.json'), true)['name'] ?? null) === '合成の祭 2027', 'in its own site.json');
    [$status, $body] = $http('GET', '/api/editions/2026/settings');
    check($status === 200 && ($body['atRoot'] ?? null) === true && ($body['settings']['name'] ?? null) === '合成の祭', 'the one at the root: read, and said to be there: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    foreach (['settings', 'theme', 'types', 'theme/restore'] as $what) {
        [$status, $body] = $http('POST', "/api/editions/2026/{$what}", ['settings' => []]);
        check($status === 409 && ($body['reason'] ?? null) === 'edition-at-root', "the one at the root: its {$what} changed on the site's own screens (409): " . json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    [, $body] = $http('POST', '/api/editions/2026/settings', ['settings' => []], 'chief', ['X-WGE-Lang: en']);
    check(is_string($body['message'] ?? null) && preg_match('/[\x{3000}-\x{30ff}\x{4e00}-\x{9fff}]/u', $body['message']) === 0, 'and said in English to an editor in English: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/editions/2027/theme');
    [$status2] = $http('GET', '/api/editions/2027/theme/history');
    [$status3] = $http('GET', '/api/editions/2027/types');
    check($status === 200 && $status2 === 200 && $status3 === 200, 'its theme, its versions before and its data types read: ' . $status . $status2 . $status3);
    [$status] = $http('GET', '/api/editions/2027/settings', null, 'kaki');
    check($status === 403, 'not by a writer');
    [$status] = $http('GET', '/api/editions/nope/settings');
    check($status === 404, 'one not kept: 404');
    [$status, $body] = $http('POST', '/api/editions/2028/remove', []);
    check($status === 422 && ($body['reason'] ?? null) === 'confirm-needed', 'taken off only with its id typed');
    [$status, $body] = $http('POST', '/api/editions/2028/remove', ['confirm' => '2028']);
    [, $listed] = $http('GET', '/api/editions');
    check($status === 200 && !in_array('2028', array_column($listed['editions'] ?? [], 'id'), true), 'taken off the list: ' . json_encode($body, JSON_UNESCAPED_UNICODE));

    // ------------------------------------------------ stage 4: how each is shown (standalone-editions.md §3)
    // 2026 at the root again, with a page for addresses not found of its own (2027's went with it).
    $http('POST', '/api/pages/part-404/load', ['initialSource' => $page('見つかりません')]);
    [$status] = $http('POST', '/api/pages/part-404/publish', ['revision' => 0]);
    check($status === 200 && str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404'), '2026 at the root has its 404 page: ' . $status);
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'noindex'], 'kaki');
    check($status === 403, 'not by a writer');
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'noindex']);
    check($status === 200 && ($body['ok'] ?? null) === true, 'the one at the root shown with noindex: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'noindex'), 'its pages at the root say so');
    $namesLive('2026', 'shown with noindex');
    check($publish('', 'n1', 'お知らせ', 'notice/index.html') === 200 && str_contains((string) @file_get_contents($siteDir . '/notice/index.html'), 'noindex'), 'and one published at the root now says so too');
    check(str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404'), 'the root keeps its 404 page: ' . (string) @file_get_contents($siteDir . '/.htaccess'));
    [$status] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'public']);
    check($status === 200 && !str_contains((string) @file_get_contents($siteDir . '/index.html'), 'noindex'), 'shown to all again');

    // One being prepared, private: seen at /view/<id>/ by whoever is signed in.
    [$status, $body] = $http('POST', '/api/editions/2027/visibility', ['visibility' => 'private']);
    check($status === 200 && ($body['ok'] ?? null) === true, '2027 made private: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check($publish('/e/2027', 'v1', '準備中のお知らせ', 'v/index.html') === 200, 'a page published in it');
    check(is_file($data . '/editions/2027/private-site/v/index.html'), 'written in its private folder');
    [, $listed] = $http('GET', '/api/editions');
    $row = array_values(array_filter($listed['editions'] ?? [], static fn (array $e): bool => $e['id'] === '2027'))[0] ?? [];
    check(($row['visibility'] ?? null) === 'private' && array_key_exists('url', $row) && $row['url'] === null && ($row['viewUrl'] ?? null) === $origin . '/view/2027/', 'listed private, seen at /view/2027/: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
    [, $brief] = $http('GET', '/api/editions/brief', null, 'kaki');
    check(array_values(array_filter($brief['editions'] ?? [], static fn (array $e): bool => $e['id'] === '2027')) === [['id' => '2027', 'label' => '2027年', 'state' => 'preparing', 'visibility' => 'private']], 'in brief, said private, without the way to view it: ' . json_encode($brief, JSON_UNESCAPED_UNICODE));
    [$status, $body, $headers] = $http('GET', '/view/2027/v/');
    check($status === 200 && str_contains((string) $body, '準備中のお知らせ'), 'an admin sees it: ' . $status);
    check(str_contains($headers['content-security-policy'] ?? '', "script-src 'none'") && str_contains($headers['content-security-policy'] ?? '', "form-action 'none'") && str_contains($headers['x-robots-tag'] ?? '', 'noindex'), 'no script runs there, no form is sent, and it is not indexed: ' . ($headers['content-security-policy'] ?? ''));
    [$status, $body] = $http('GET', '/view/2027/v/', null, 'kaki');
    check($status === 200 && str_contains((string) $body, '準備中のお知らせ'), 'so does a writer (any account)');
    [$status, , $headers] = $http('GET', '/view/2027/v/', null, null);
    check($status === 302 && ($headers['location'] ?? null) === '/editor/login.html', 'signed out: to the sign-in page: ' . $status);
    [$status, , $headers] = $http('GET', '/view/2027/v');
    check($status === 301 && ($headers['location'] ?? null) === '/view/2027/v/', 'a folder without its "/": sent on to it');
    [$status] = $http('GET', '/view/2027/../wge.sqlite');
    [$status2] = $http('GET', '/view/2027/nope.html');
    [$status3] = $http('GET', '/view/2026/');
    check($status === 404 && $status2 === 404 && $status3 === 404, 'nothing outside it, nothing not there, none not private: ' . $status . $status2 . $status3);
    [$status] = $http('POST', '/view/2027/v/', []);
    check($status === 405, 'only looked at');

    // The live one at the root made private: the root stops, the site is seen at /view/2026/.
    $htaccess = (string) @file_get_contents($siteDir . '/.htaccess');
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'private']);
    check($status === 422 && ($body['reason'] ?? null) === 'confirm-needed', 'only with its name tag typed');
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'private', 'confirm' => '2026年']);
    check($status === 200 && !isset($body['rootNotWritten']), 'made private: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(!str_contains((string) @file_get_contents($siteDir . '/index.html'), 'トップ') && is_file($data . '/private-site/index.html'), 'the root says it is stopped; its pages are in its private folder');
    check(!str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404'), 'the root has no 404 page meanwhile');
    [$status, $body] = $http('GET', '/view/2026/');
    check($status === 200 && str_contains((string) $body, 'トップ'), 'seen at /view/2026/');
    [$status, $body] = $http('GET', '/api/ping');
    check(($body['siteUrl'] ?? null) === $origin . '/view/2026/', 'the editor\'s "see the site" goes there: ' . json_encode($body['siteUrl'] ?? null));
    $namesLive('2026', 'made private');
    check($publish('', 'p1', '非公開の間のお知らせ', 'quiet/index.html') === 200 && is_file($data . '/private-site/quiet/index.html') && !is_file($siteDir . '/quiet/index.html'), 'a page published at the root meanwhile is written in the private folder');
    [$status] = $http('GET', '/api/users');
    check($status === 200, 'the people as before');
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'public']);
    check($status === 200 && !isset($body['rootNotWritten']), 'shown again: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'トップ') && is_file($siteDir . '/quiet/index.html'), 'the root as it was, with the page published meanwhile');
    check(str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404'), 'and its 404 page again: ' . $htaccess);
    [$status] = $http('GET', '/view/2026/');
    check($status === 404, 'and no longer at /view/2026/');
    [$status, $body] = $http('GET', '/api/ping');
    check(($body['siteUrl'] ?? null) === 'https://fest.example/', 'ping says the site\'s address again');

    // ------------------------------------------------ stage 4: each in its own folder (editions.md §14, standalone-editions.md §0.5)
    [$status] = $http('POST', '/api/editions/2027/visibility', ['visibility' => 'noindex']);
    check($status === 200, '2027 hidden from search engines again (as one being prepared is)');
    [$status, $body] = $http('POST', '/api/editions/folders', ['folder' => '2026', 'dryRun' => true], 'kaki');
    check($status === 403, 'a writer may not even look at the move to folders');
    [$status, $body] = $http('POST', '/api/editions/folders', ['folder' => '2026', 'dryRun' => true]);
    check($status === 200 && ($body['ready'] ?? null) === true && !is_dir($siteDir . '/2026'), 'the move of 2026 to its folder looked at first, nothing changed: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$code, $out, $err] = $run(['--edition-folders', '--folder', '2026', '--dry-run']);
    check($code === 0 && (json_decode($out, true)['ready'] ?? null) === true && !is_dir($siteDir . '/2026'), 'the command line looks at it too: ' . $out . $err);
    [$code, , $err] = $run(['--edition-folders', '--dry-run']);
    check($code === 1 && str_contains($err, 'usage'), 'and wants the folder named');
    $http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
    [$status, $body] = $http('POST', '/api/editions/folders', ['folder' => '2026', 'confirm' => '2026年']);
    check($status === 403 && ($body['reason'] ?? null) === 'reauth', 'the move itself needs the password again');
    $http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
    [$status, $body] = $http('POST', '/api/editions/folders', ['folder' => '2026']);
    check($status === 422 && ($body['reason'] ?? null) === 'confirm-needed', 'and its name tag typed');
    [$status, $body] = $http('POST', '/api/editions/folders', ['folder' => '2026', 'confirm' => '2026年']);
    check($status === 200 && ($body['ok'] ?? null) === true && !isset($body['rootNotWritten']), 'moved to its folder: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    $top = (string) @file_get_contents($siteDir . '/index.html');
    check(str_contains($top, 'url=2026/') && !str_contains($top, 'トップ'), 'the site\'s top sends to 2026/: ' . $top);
    check(str_contains((string) @file_get_contents($siteDir . '/2026/index.html'), 'トップ') && is_file($siteDir . '/2026/quiet/index.html'), '2026\'s pages in its folder');
    check(str_contains((string) @file_get_contents($siteDir . '/notice/index.html'), '2026/notice/'), 'its old addresses lead there');
    check(str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /2026/404.html') && is_file($siteDir . '/2026/404.html'), 'the web server shows its 404 page, now in its folder: ' . (string) @file_get_contents($siteDir . '/.htaccess'));
    [$status, $body] = $http('GET', '/api/ping');
    check(($body['siteUrl'] ?? null) === 'https://fest.example/2026/' && ($body['edition']['id'] ?? null) === '2026', 'the site\'s screens are 2026\'s, seen in its folder: ' . json_encode([$body['siteUrl'] ?? null, $body['edition'] ?? null], JSON_UNESCAPED_UNICODE));
    $namesLive('2026', 'in its folder');
    // In brief (edition-switcher.md §4): its folder said, to a writer too; nothing else added.
    [$status, $body] = $http('GET', '/api/editions/brief', null, 'kaki');
    $briefRow = array_values(array_filter($body['editions'] ?? [], static fn (array $e): bool => $e['id'] === '2026'))[0] ?? null;
    check($status === 200 && $briefRow === ['id' => '2026', 'label' => '2026年', 'state' => 'live', 'visibility' => 'public', 'folder' => '2026']
        && array_diff(array_keys($body), ['wge', 'ok', 'editions']) === [], 'in brief, its folder said: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/editions/2026/settings');
    check($status === 200 && ($body['atRoot'] ?? null) === true, 'its settings still those of the site\'s own screens');

    // At work in its folder: published pages, contact forms, old addresses.
    check($publish('', 'f1', 'フォルダのお知らせ', 'folder-news/index.html') === 200, 'a page published');
    check(is_file($siteDir . '/2026/folder-news/index.html') && !is_file($siteDir . '/folder-news/index.html'), 'written in 2026/, not at the top');
    check(str_contains((string) @file_get_contents($siteDir . '/2026/folder-news/index.html'), '../style.css'), 'its links stay in its folder');
    [$status, $body] = $http('POST', '/api/pages/entry/load', ['initialSource' => $formPage]);
    $http('POST', '/api/pages/entry/meta', ['title' => '申し込み', 'path' => 'entry/index.html']);
    [$status2, $body2] = $http('POST', '/api/pages/entry/publish', ['revision' => 0]);
    check($status === 200 && $status2 === 200, 'a page with a form published: ' . json_encode([$body, $body2], JSON_UNESCAPED_UNICODE));
    [$status, $location] = $sendForm('entry');
    check($status === 303 && str_contains($location, 'fest.example/2026/') && str_contains($location, 'sent'), 'its form is taken, and answered in its folder: ' . $status . ' ' . $location);
    $http('POST', '/api/pages/f1/meta', ['title' => 'フォルダのお知らせ', 'path' => 'folder-topics/index.html']);
    [$status] = $http('POST', '/api/pages/f1/publish', ['revision' => 0]);
    $htaccess = (string) @file_get_contents($siteDir . '/.htaccess');
    check($status === 200 && str_contains($htaccess, '/2026/folder-news') && str_contains($htaccess, '/2026/folder-topics/'), 'a page moved in it leaves a redirect: ' . $htaccess);
    $liveAfterWork('2026', '2026', 'in its folder');
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 0 && is_file($siteDir . '/2026/folder-topics/index.html') && !is_file($siteDir . '/folder-topics/index.html') && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2026/'), '--rebuild writes 2026 in its folder and leaves the top: ' . $out . $err);
    [$code, $out, $err] = $run(['--cron']);
    check($code === 0, '--cron: ' . $out . $err);

    // 2027 made live in a folder of its own: 2026 stays where it is, and may still be edited.
    [$status, $body] = $http('POST', '/api/editions/2027/switch/preview', ['folder' => '2027']);
    check($status === 200 && ($body['ready'] ?? null) === true, 'the switch to 2027/ looked at: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('POST', '/api/editions/2027/switch', ['folder' => '2027', 'archivePath' => '2026']);
    check($status === 422 && ($body['reason'] ?? null) === 'folder-switch', 'no archive path then: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('POST', '/api/editions/2027/switch', ['folder' => '2027']);
    check($status === 200 && ($body['ok'] ?? null) === true && !isset($body['rootNotWritten']), 'switched: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2027/'), 'the site\'s top sends to 2027/');
    check(str_contains((string) @file_get_contents($siteDir . '/2027/topics/index.html'), '2027年のお知らせ') && !str_contains((string) @file_get_contents($siteDir . '/2027/topics/index.html'), 'noindex'), '2027\'s pages in its folder, shown to all');
    check(str_contains((string) @file_get_contents($siteDir . '/2026/index.html'), 'トップ') && is_file($siteDir . '/2026/folder-topics/index.html') && str_contains((string) @file_get_contents($siteDir . '/notice/index.html'), '2026/notice/'), '2026\'s addresses all as they were');
    check(str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /2027/404.html'), 'the 404 page is 2027\'s: ' . (string) @file_get_contents($siteDir . '/.htaccess'));
    [$status, $body] = $http('GET', '/api/ping');
    check(($body['siteUrl'] ?? null) === 'https://fest.example/2027/' && ($body['edition']['id'] ?? null) === '2027', 'the site\'s screens are 2027\'s: ' . json_encode([$body['siteUrl'] ?? null, $body['edition'] ?? null], JSON_UNESCAPED_UNICODE));
    $namesLive('2027', 'switched to its folder');
    check($publish('/e/2026', 'f2', '結果報告', 'report/index.html') === 200 && is_file($siteDir . '/2026/report/index.html'), 'the past one in its folder is still written');
    [$status, $location] = $sendForm('entry');
    check($status === 303 && str_contains($location, 'fest.example/2027/') && str_contains($location, 'sent'), 'the forms are 2027\'s now, answered in its folder: ' . $status . ' ' . $location);

    // Where the top sends.
    [$status, $body] = $http('POST', '/api/editions/top', ['id' => '2026'], 'kaki');
    check($status === 403, 'not chosen by a writer');
    [$status, $body] = $http('POST', '/api/editions/top', ['id' => '2026']);
    check($status === 200 && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2026/'), 'the top sent to 2026/ for now: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$code, $out, $err] = $run(['--edition-top', '2027']);
    check($code === 0 && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2027/'), 'and to 2027/ again from the command line: ' . $out . $err);

    // Undone: 2026 live in its folder again, 2027 being prepared.
    [$status, $body] = $http('POST', '/api/editions/undo-switch', []);
    check($status === 200 && ($body['ok'] ?? null) === true && !isset($body['rootNotWritten']), 'the switch undone: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/ping');
    check(($body['edition']['id'] ?? null) === '2026' && ($body['siteUrl'] ?? null) === 'https://fest.example/2026/' && !is_dir($siteDir . '/2027'), '2026 live in its folder again: ' . json_encode($body['edition'] ?? null));
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2026/') && str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /2026/404.html'), 'the top and the 404 page 2026\'s');

    // The live one in its folder made private: the site's top says it is stopped, and it is seen at /view/2026/.
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'private', 'confirm' => '2026年']);
    check($status === 200 && !isset($body['rootNotWritten']), 'made private: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    $namesLive('2026', 'made private in its folder');
    $top = (string) @file_get_contents($siteDir . '/index.html');
    check($top !== '' && !str_contains($top, 'url=2026/') && !is_file($siteDir . '/2026/index.html'), 'the top no longer sends, and its folder is no longer served: ' . $top);
    check(!str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404'), 'no 404 page meanwhile');
    [$status, $body] = $http('GET', '/view/2026/');
    check($status === 200 && str_contains((string) $body, 'トップ'), 'seen at /view/2026/');
    check($publish('', 'p2', '非公開の間のお知らせ 2', 'quiet2/index.html') === 200 && is_file($data . '/private-site/quiet2/index.html'), 'a page published meanwhile is written in the private folder');
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'public']);
    check($status === 200 && !isset($body['rootNotWritten']), 'shown again: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2026/') && is_file($siteDir . '/2026/quiet2/index.html') && str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /2026/404.html'), 'the top sends to it again, with the page published meanwhile and its 404 page');
    [$status] = $http('GET', '/api/users');
    check($status === 200, 'the people as before');

    // ------------------------------------------------ stage 4: each at an address of its own (editions.md §14.11, standalone-editions.md §0.6)
    // The setting checked before anything starts, as the front's.
    [$code, , $err] = $run(['--rebuild'], '', ['WGE_EDITION_URL' => 'https://{folder}.Fest.example/']);
    check($code === 1 && str_contains($err, 'editionUrl (WGE_EDITION_URL) must be'), 'an address of the wrong form is refused: ' . $err);
    [$code, , $err] = $run(['--rebuild'], '', ['WGE_EDITION_URL' => 'https://fest.example/{folder}/']);
    check($code === 1 && str_contains($err, 'editionUrl (WGE_EDITION_URL) must be'), 'so is a folder in the path: ' . $err);
    [$code, , $err] = $run(['--rebuild'], '', ['WGE_EDITION_URL' => 'https://{folder}.fest.example/', 'WGE_SITE_URL' => '']);
    check($code === 1 && str_contains($err, 'needs siteUrl'), 'and one without the site\'s top: ' . $err);
    $topBefore = (string) @file_get_contents($siteDir . '/index.html');
    [$code, $out, $err] = $run(['--rebuild'], '', ['WGE_EDITION_URL' => '']);
    check($code === 0 && !str_contains($out, 'the site\'s top again') && (string) @file_get_contents($siteDir . '/index.html') === $topBefore, 'an empty one is none: ' . $out . $err);

    // Set, and every page written again: each year at its own address, the top sending there.
    $env['WGE_EDITION_URL'] = 'https://{folder}.fest.example/';
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 0 && str_contains($out, 'wrote the page at the site\'s top again'), '--rebuild writes the page at the site\'s top again first: ' . $out . $err);
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=https://2026.fest.example/'), 'the top sends to 2026\'s own address: ' . (string) @file_get_contents($siteDir . '/index.html'));
    $page2026 = (string) @file_get_contents($siteDir . '/2026/index.html');
    check(str_contains($page2026, 'href="https://2026.fest.example/"') && !str_contains($page2026, 'fest.example/2026/'), '2026\'s pages say its own address: ' . $page2026);
    check(str_contains((string) @file_get_contents($siteDir . '/2026/sitemap.xml'), 'https://2026.fest.example/'), 'its sitemap too');
    $htaccess = (string) @file_get_contents($siteDir . '/.htaccess');
    check(str_contains($htaccess, '# BEGIN WebGenEngine') && !str_contains($htaccess, 'ErrorDocument 404') && preg_match('#Redirect(?:Match)?\s+301#', $htaccess) !== 1, 'the site\'s top keeps its block, without 2026\'s 404 page nor its old addresses (they are that host\'s): ' . $htaccess);
    // Its old addresses' 301 lines in its own folder's block, from that host's "/" (standalone-editions.md §0.7), no 404 page there.
    $own = (string) @file_get_contents($siteDir . '/2026/.htaccess');
    check(str_contains($own, '# BEGIN WebGenEngine') && str_contains($own, 'RedirectMatch 301 ^/folder-news/?$ /folder-topics/') && !str_contains($own, 'ErrorDocument'), '2026\'s folder has its own block with its 301 lines from its host\'s root: ' . $own);
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 0 && !str_contains($out, 'the site\'s top again') && !str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404'), 'again: nothing to change at the top: ' . $out . $err);

    // The server with it: the site's screens are 2026's, seen at its own address.
    proc_terminate($server);
    proc_close($server);
    $port = TestDb::freePort();
    $origin = "http://127.0.0.1:{$port}";
    $env['WGE_ORIGIN'] = $origin;
    // (A change of the editions waits after it opened the site while the file hold is there: the tests' own, edition-rename.md §9.8.)
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", TestDb::entryRouter($data, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['WGE_TEST_WRITE_HOLD' => $root . '/hold'] + $env);
    TestDb::waitForServer($server, $port);
    $http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
    $http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
    [$status, $body] = $http('GET', '/api/ping');
    check($status === 200 && ($body['siteUrl'] ?? null) === 'https://2026.fest.example/', 'ping says 2026\'s own address: ' . json_encode($body['siteUrl'] ?? null));
    [$status, $listed] = $http('GET', '/api/editions');
    $row = array_values(array_filter($listed['editions'] ?? [], static fn (array $e): bool => $e['id'] === '2026'))[0] ?? [];
    check(($row['url'] ?? null) === 'https://2026.fest.example/' && ($listed['top']['url'] ?? null) === 'https://2026.fest.example/' && ($listed['top']['rootUrl'] ?? null) === 'https://fest.example/', 'the list says it, and the site\'s top apart: ' . json_encode([$row['url'] ?? null, $listed['top'] ?? null]));
    check($publish('', 'h1', '別アドレスのお知らせ', 'host-news/index.html') === 200 && str_contains((string) @file_get_contents($siteDir . '/2026/host-news/index.html'), 'https://2026.fest.example/host-news/'), 'a page published there');
    $http('POST', '/api/pages/h1/meta', ['title' => '別アドレスのお知らせ', 'path' => 'host-topics/index.html']);
    [$status] = $http('POST', '/api/pages/h1/publish', ['revision' => 0]);
    $htaccess = (string) @file_get_contents($siteDir . '/.htaccess');
    check($status === 200 && str_contains($htaccess, '# BEGIN WebGenEngine') && !str_contains($htaccess, 'ErrorDocument 404') && preg_match('#Redirect(?:Match)?\s+301#', $htaccess) !== 1, 'publishing writes the block without them too: ' . $htaccess);
    check(str_contains((string) @file_get_contents($siteDir . '/2026/host-news/index.html'), 'host-topics/'), 'the page moved leaves a page that sends on, in its folder');
    check(str_contains((string) @file_get_contents($siteDir . '/2026/.htaccess'), 'RedirectMatch 301 ^/host-news/?$ /host-topics/'), 'and a 301 line in its folder\'s block');
    // Under its own editor's address too (2026-12-17): the line in its folder's block, none at the top.
    check($publish('/e/2026', 'h4', '別アドレスで移る', 'host-a/index.html') === 200, 'a page published under /e/2026/ at its own address');
    $http('POST', '/e/2026/api/pages/h4/meta', ['title' => '別アドレスで移る', 'path' => 'host-b/index.html']);
    [$status] = $http('POST', '/e/2026/api/pages/h4/publish', ['revision' => 0]);
    $own = (string) @file_get_contents($siteDir . '/2026/.htaccess');
    $htaccess = (string) @file_get_contents($siteDir . '/.htaccess');
    check($status === 200 && str_contains($own, 'RedirectMatch 301 ^/host-a/?$ /host-b/') && preg_match('#Redirect(?:Match)?\s+301#', $htaccess) !== 1, 'moved under /e/2026/: the 301 line in its folder\'s block, as from the root, none at the top: ' . $status . ' ' . $own);
    // The screen of old addresses: the block is its folder's, its lines counted (standalone-editions.md §0.7).
    [$status, $body] = $http('GET', '/api/redirects');
    $moved = array_values(array_filter($body['redirects'] ?? [], static fn (array $r): bool => $r['from'] === '/host-news/'))[0] ?? [];
    check($status === 200 && ($body['siteBlock'] ?? null) === 'on' && ($body['counts']['lines'] ?? 0) >= 2 && ($moved['line'] ?? null) === true && !isset($moved['lineWhy']) && ($moved['page'] ?? null) === true && ($moved['state'] ?? null) === 'active', 'the screen of old addresses counts the 301 lines of its folder\'s block: ' . json_encode([$body['siteBlock'] ?? null, $body['counts'] ?? null, $moved], JSON_UNESCAPED_UNICODE));
    // Old addresses that are neither a folder nor a page's file, as an import may keep them: a 301 line in its
    // folder's block (Apache), and the page put as a folder's (/host-plain → host-plain/index.html) for a web
    // server that reads no .htaccess. A script's name has neither: the block refuses it first.
    (new PDO('sqlite:' . $data . '/wge.sqlite'))->exec("INSERT INTO redirects (from_path, to_kind, to_id, origin, run, at) VALUES ('/host-plain', 'page', 'h1', 'import', NULL, 0), ('/host-old.php', 'page', 'h1', 'import', NULL, 0)");
    check($publish('', 'h2', '別アドレスのお知らせ 2', 'host-more/index.html') === 200, 'another page published there');
    check(str_contains((string) @file_get_contents($siteDir . '/2026/host-plain/index.html'), '../host-topics/') && !file_exists($siteDir . '/2026/host-old.php'), '/host-plain gets its page as a folder\'s, a script\'s name none');
    [$status, $body] = $http('GET', '/api/redirects');
    $byFrom = array_column($body['redirects'] ?? [], null, 'from');
    check(($byFrom['/host-plain']['page'] ?? null) === true && ($byFrom['/host-plain']['line'] ?? null) === true && ($byFrom['/host-plain']['state'] ?? null) === 'active' && ($byFrom['/host-old.php']['line'] ?? null) === false && ($byFrom['/host-old.php']['lineWhy'] ?? null) === 'script' && ($byFrom['/host-old.php']['page'] ?? null) === false && ($byFrom['/host-old.php']['state'] ?? null) === 'none', 'the screen: /host-plain sent on by both, /host-old.php stopped (a script\'s name, which the block refuses first): ' . json_encode([$byFrom['/host-plain'] ?? null, $byFrom['/host-old.php'] ?? null], JSON_UNESCAPED_UNICODE));
    $own = (string) @file_get_contents($siteDir . '/2026/.htaccess');
    check(str_contains($own, 'RedirectMatch 301 ^/host-plain$ /host-topics/') && !str_contains($own, 'host-old'), 'the plain one in its folder\'s block, the script\'s none: ' . $own);
    // A folder whose address would be the site's own (www. or not) is refused.
    [$status, $body] = $http('POST', '/api/editions/2027/switch/preview', ['folder' => 'www']);
    $problem = array_values(array_filter($body['problems'] ?? [], static fn (array $p): bool => ($p['reason'] ?? null) === 'folder-host'))[0] ?? null;
    check($status === 200 && ($body['ready'] ?? null) === false && ($problem['host'] ?? null) === 'www.fest.example', 'a folder named www would be the site\'s top: folder-host: ' . json_encode($body, JSON_UNESCAPED_UNICODE));

    // 2027 made live in its own folder: at its own address.
    [$status, $body] = $http('POST', '/api/editions/2027/switch', ['folder' => '2027']);
    check($status === 200 && ($body['ok'] ?? null) === true && !isset($body['rootNotWritten']), 'switched to 2027/: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=https://2027.fest.example/'), 'the top sends to 2027\'s own address');
    check(str_contains((string) @file_get_contents($siteDir . '/2027/topics/index.html'), 'href="https://2027.fest.example/topics/"'), '2027\'s pages say its own address');
    $htaccess = (string) @file_get_contents($siteDir . '/.htaccess');
    check(is_file($siteDir . '/2027/404.html') && !str_contains($htaccess, 'ErrorDocument 404') && preg_match('#Redirect(?:Match)?\s+301#', $htaccess) !== 1, '2027\'s 404 page in its folder, and none at the site\'s top: ' . $htaccess);
    [$status, $body] = $http('GET', '/api/ping');
    check(($body['siteUrl'] ?? null) === 'https://2027.fest.example/' && ($body['edition']['id'] ?? null) === '2027', 'the site\'s screens are 2027\'s, at its own address: ' . json_encode([$body['siteUrl'] ?? null, $body['edition'] ?? null]));
    check(str_contains((string) @file_get_contents($siteDir . '/2026/host-topics/index.html'), 'https://2026.fest.example/host-topics/'), '2026 stays at its own');
    check(!file_exists($siteDir . '/2026/.htaccess') && str_contains((string) @file_get_contents($siteDir . '/2027/.htaccess'), 'RedirectMatch 301 ^/news/?$ /topics/'), 'the block in 2027\'s folder now, 2026\'s taken out (a past one sends none on): ' . (string) @file_get_contents($siteDir . '/2027/.htaccess'));
    [$status, $body] = $http('POST', '/api/editions/undo-switch', []);
    check($status === 200 && ($body['ok'] ?? null) === true && !isset($body['leftInFolder']) && !is_dir($siteDir . '/2027'), 'the switch undone: 2027\'s folder taken away whole, its block too: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(str_contains((string) @file_get_contents($siteDir . '/2026/.htaccess'), 'RedirectMatch 301 ^/host-news/?$ /host-topics/'), '2026\'s block back in its folder');
    [$status, $body] = $http('POST', '/api/editions/2027/switch', ['folder' => '2027']);
    check($status === 200 && ($body['ok'] ?? null) === true && str_contains((string) @file_get_contents($siteDir . '/2027/.htaccess'), 'RedirectMatch 301 ^/news/?$ /topics/'), 'switched to 2027/ again: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    // Made private, its folder keeps nothing of WebGenEngine's; shown again, its block back.
    [$status, $body] = $http('POST', '/api/editions/2027/visibility', ['visibility' => 'private', 'confirm' => '2027年']);
    check($status === 200 && ($body['ok'] ?? null) === true && !isset($body['leftBehind']) && !file_exists($siteDir . '/2027/.htaccess'), '2027 made private: no block left in its folder: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('POST', '/api/editions/2027/visibility', ['visibility' => 'public']);
    check($status === 200 && ($body['ok'] ?? null) === true && str_contains((string) @file_get_contents($siteDir . '/2027/.htaccess'), 'RedirectMatch 301 ^/news/?$ /topics/') && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=https://2027.fest.example/'), 'shown again: its block back: ' . json_encode($body, JSON_UNESCAPED_UNICODE));

    // Refused, the folders' blocks untouched (edition-rename.md §9.8): an operation that may take a folder away
    // takes WebGenEngine's block out of every folder itself, under its lock, once nothing refuses it. One refused
    // (another edition's key, the server's lock held, what stands in the way) never takes 2027's block out nor
    // writes it again meanwhile: its 301 lines are there all along (the file's time, set in the past, kept).
    $http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
    [, $listed] = $http('GET', '/api/editions');
    $keyOf = array_column(array_map(static fn (array $e): array => [$e['id'], $e['key'] ?? null], $listed['editions'] ?? []), 1, 0);
    $own2027 = $siteDir . '/2027/.htaccess';
    $ownBefore = (string) @file_get_contents($own2027);
    $untouched = static function () use ($own2027, $ownBefore): bool {
        clearstatcache();
        return is_file($own2027) && (string) file_get_contents($own2027) === $ownBefore && filemtime($own2027) === 1_000_000_000;
    };
    $other = ['X-WGE-Edition-Key: ' . ($keyOf['2026'] ?? '')];
    foreach ([
        ['/api/editions/2027/rename', ['folder' => 'k2027', 'confirm' => '2027年'], $other, 409, 'edition-changed', 'its public folder renamed, another edition\'s key'],
        ['/api/editions/2027/visibility', ['visibility' => 'noindex'], $other, 409, 'edition-changed', 'how it is shown, another edition\'s key'],
        ['/api/editions/2026/switch', ['folder' => 'x2026'], [], 409, 'not-ready', 'a switch to a past one (refused under the lock)'],
        ['/api/editions/folders', ['folder' => 'x2027', 'confirm' => '2027年'], [], 409, 'not-ready', 'the move to folders, in folders already (refused under the lock)'],
    ] as [$path, $input, $more, $want, $reason, $what]) {
        touch($own2027, 1_000_000_000);
        [$status, $body] = $http('POST', $path, $input, 'chief', $more);
        check($status === $want && ($body['reason'] ?? null) === $reason && $untouched(), "{$what}: {$want} {$reason}, 2027's block untouched: {$status} " . json_encode($body['reason'] ?? $body, JSON_UNESCAPED_UNICODE) . ' ' . json_encode([filemtime($own2027), (string) @file_get_contents($own2027) === $ownBefore]));
    }
    $lock = fopen($data . '/.editions.lock', 'c');
    flock($lock, LOCK_EX);
    foreach ([
        ['/api/editions/undo-switch', [], 'the switch taken back'],
        ['/api/editions/2027/rename', ['folder' => 'k2027', 'confirm' => '2027年'], 'its public folder renamed'],
        ['/api/editions/2027/visibility', ['visibility' => 'noindex'], 'how it is shown'],
        ['/api/editions/2026/switch', ['folder' => 'x2026'], 'a switch'],
        ['/api/editions/folders', ['folder' => 'x2027', 'confirm' => '2027年'], 'the move to folders'],
    ] as [$path, $input, $what]) {
        touch($own2027, 1_000_000_000);
        [$status, $body] = $http('POST', $path, $input);
        check($status === 409 && ($body['reason'] ?? null) === 'busy' && $untouched(), "{$what} while the server's lock is held: 409 busy, 2027's block untouched: {$status} " . json_encode($body['reason'] ?? $body));
    }
    foreach ([[['--edition-switch-undo'], 'busy'], [['--edition-rename', '2027', '--folder', 'k2027'], 'busy']] as [$args, $reason]) {
        touch($own2027, 1_000_000_000);
        [$code, $out] = $run($args);
        check($code === 1 && (json_decode($out, true)['reason'] ?? null) === $reason && $untouched(), implode(' ', $args) . " while the lock is held: {$reason}, 2027's block untouched: {$code} " . substr($out, 0, 200));
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    touch($own2027, 1_000_000_000);
    [$code, $out] = $run(['--edition-folders', '--folder', 'x2027']);
    check($code === 1 && (json_decode($out, true)['reason'] ?? null) === 'not-ready' && $untouched(), '--edition-folders, in folders already: not-ready, 2027\'s block untouched: ' . $code . ' ' . substr($out, 0, 200));
    // Asked before another operation moved the live one: held once it opened the site (2027 live in its folder,
    // its block with 2027's old addresses), the switch taken back meanwhile from the command line (2026 live in
    // its folder again, its block with its own), then let go and refused (another edition's key). 2026's block
    // keeps 2026's lines: never 2027's, those of the site the request had opened.
    $hold = $root . '/hold';
    $client = <<<'PHP'
[, $origin, $cookie, $key, $out] = $argv;
$context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Origin: {$origin}\r\nContent-Type: application/json\r\nX-WGE-Request: 1\r\nX-WGE-Edition-Key: {$key}\r\nCookie: {$cookie}", 'content' => json_encode(['visibility' => 'noindex']), 'ignore_errors' => true, 'timeout' => 60]]);
$text = @file_get_contents($origin . '/api/editions/2027/visibility', false, $context);
$head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
file_put_contents($out, (preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? $m[1] : '0') . "\n" . $text);
PHP;
    touch($hold);
    $proc = proc_open([PHP_BINARY, '-r', $client, '--', $origin, $cookies['chief'], (string) ($keyOf['2026'] ?? ''), $root . '/held.txt'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $clientPipes);
    for ($i = 0; $i < 200 && !is_file($hold . '.held'); $i++) {
        usleep(50_000);
    }
    check(is_file($hold . '.held'), 'a change of how 2027 is shown waits once it opened the site (the tests\' hold)');
    [$code, $out] = $run(['--edition-switch-undo']);
    unlink($hold);
    proc_close($proc);
    [$answer, $text] = explode("\n", (string) @file_get_contents($root . '/held.txt'), 2) + [1 => ''];
    $own2026 = (string) @file_get_contents($siteDir . '/2026/.htaccess');
    check($code === 0 && !is_dir($siteDir . '/2027') && str_contains($own2026, 'RedirectMatch 301 ^/host-news/?$ /host-topics/'), 'meanwhile the switch taken back: 2026 live in its folder, its block there: ' . substr($out, 0, 200) . ' ' . $own2026);
    check($answer === '409' && (json_decode($text, true)['reason'] ?? null) === 'edition-changed' && str_contains($own2026, 'RedirectMatch 301 ^/host-news/?$ /host-topics/') && !str_contains($own2026, '^/news/?$'),
        'the change asked before it: refused, 2026\'s block left with its own lines (none of 2027\'s): ' . $answer . ' ' . $text . ' ' . $own2026);
    @unlink($hold . '.held');
    [$status, $body] = $http('POST', '/api/editions/2027/switch', ['folder' => '2027']);
    check($status === 200 && ($body['ok'] ?? null) === true && str_contains((string) @file_get_contents($siteDir . '/2027/.htaccess'), 'RedirectMatch 301 ^/news/?$ /topics/') && !file_exists($siteDir . '/2026/.htaccess'), 'switched to 2027/ again: ' . json_encode($body['ok'] ?? $body, JSON_UNESCAPED_UNICODE));
    // Done without moving the live one (how the past 2026 is shown): the blocks taken out under its lock, then
    // put back as the live one has them now (§9.8): 2027's folder written anew with its 301 lines, none in 2026's.
    touch($own2027, 1_000_000_000);
    [$status, $body] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'noindex']);
    clearstatcache();
    check($status === 200 && ($body['ok'] ?? null) === true && filemtime($own2027) !== 1_000_000_000 && str_contains((string) @file_get_contents($own2027), 'RedirectMatch 301 ^/news/?$ /topics/') && !file_exists($siteDir . '/2026/.htaccess'),
        'the past 2026 shown with noindex: 2027\'s block taken out and written again, its 301 lines there: ' . json_encode($body['ok'] ?? $body, JSON_UNESCAPED_UNICODE));
    [$status] = $http('POST', '/api/editions/2026/visibility', ['visibility' => 'public']);
    check($status === 200 && str_contains((string) @file_get_contents($own2027), 'RedirectMatch 301 ^/news/?$ /topics/'), '2026 shown to everyone again, 2027\'s block as it was');

    // Its contact form (standalone-editions.md §0.6): the page at that address, served as files, sends to the editor.
    check(str_contains((string) @file_get_contents($siteDir . '/2027/entry/index.html'), 'action="' . $origin . '/api/forms/entry/apply"'), 'the form at 2027\'s address sends to the editor\'s, not to that host');
    [$status, $location] = $sendForm('entry', 'https://2027.fest.example');
    check($status === 303 && $location === 'https://2027.fest.example/_wge/forms/sent.html' && is_file($siteDir . '/2027/_wge/forms/sent.html'), 'sent from 2027\'s address: taken, and answered there: ' . $status . ' ' . $location);
    [$status, $location] = $sendForm('entry', 'https://fest.example');
    check($status === 303 && $location === 'https://2027.fest.example/_wge/forms/sent.html', 'from the same page at the site\'s top (fest.example/2027/): taken too: ' . $status . ' ' . $location);
    [$status, $location] = $sendForm('entry', 'https://other.example');
    check($status === 303 && str_contains($location, 'error-refused'), 'from another site: refused, as always: ' . $status . ' ' . $location);

    // A folder whose host is another's: said by --rebuild, and seen in its folder of the site.
    [$code, $out, $err] = $run(['--rebuild'], '', ['WGE_SITE_URL' => 'https://2027.fest.example/']);
    check($code === 0 && str_contains($err, 'edition 2027: 2027.fest.example would be the host of siteUrl (WGE_SITE_URL)') && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2027/'), '--rebuild says a folder whose address is taken, and the top sends to its folder: ' . $out . $err);
    [$code, $out, $err] = $run(['--rebuild', '--edition', '2026']);
    check($code === 0 && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2027/'), 'one other than the top\'s named: the top left as it is: ' . $out . $err);
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 0 && !str_contains($err, 'would be the host') && str_contains($out, 'the site\'s top again') && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=https://2027.fest.example/'), 'as set again: the top at its own address: ' . $out . $err);
    check(str_contains((string) @file_get_contents($siteDir . '/2027/.htaccess'), 'RedirectMatch 301 ^/news/?$ /topics/'), 'and its folder\'s block again');
    // A line of the operator's own beside it, kept when the block is taken out (below).
    file_put_contents($siteDir . '/2027/.htaccess', "# the operator's own\n", FILE_APPEND);

    // Taken away: as before, each year in its folder of the site.
    unset($env['WGE_EDITION_URL']);
    [$code, $out, $err] = $run(['--rebuild']);
    check($code === 0 && str_contains($out, 'the site\'s top again') && str_contains((string) @file_get_contents($siteDir . '/index.html'), 'url=2027/'), 'taken away, --rebuild sends the top to 2027/ again: ' . $out . $err);
    check(str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /2027/404.html'), 'and the site\'s top shows its 404 page again: ' . (string) @file_get_contents($siteDir . '/.htaccess'));
    $own = (string) @file_get_contents($siteDir . '/2027/.htaccess');
    check(!str_contains($own, '# BEGIN WebGenEngine') && str_contains($own, "# the operator's own") && !file_exists($siteDir . '/2026/.htaccess') && str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'RedirectMatch 301 ^/2027/news/?$ /2027/topics/'), 'the block taken out of the folders, the operator\'s line kept, the 301 lines at the site\'s top again: ' . $own);
    $page2027 = (string) @file_get_contents($siteDir . '/2027/topics/index.html');
    check(str_contains($page2027, 'https://fest.example/2027/topics/') && !str_contains($page2027, '2027.fest.example'), '2027\'s pages in its folder of the site again: ' . $page2027);

    // ------------------------------------------------ the first made without naming the site at the root (standalone-editions.md §0.8)
    // Another server, without the ledger, at a time fixed for the test (WGE_TEST_NOW): 2026-12-31 20:00
    // UTC, already 2027 in the site's time zone (none set: Asia/Tokyo), so the year is the site's, not UTC's.
    check(\WebGenEngine\Server\Editions::yearIn('Asia/Tokyo', 1_798_747_200_000) === '2027' && \WebGenEngine\Server\Editions::yearIn('UTC', 1_798_747_200_000) === '2026'
        && \WebGenEngine\Server\Editions::yearIn('America/Los_Angeles', 1_798_747_200_000) === '2026' && \WebGenEngine\Server\Editions::yearIn('Nowhere/Never', 1_798_747_200_000) === '2026', 'the year in a time zone (one PHP does not know: UTC\'s)');
    $rootB = $root . '/b';
    $dataB = $rootB . '/data';
    $siteB = $rootB . '/site';
    mkdir($dataB, 0775, true);
    mkdir($siteB, 0775, true);
    $portB = TestDb::freePort();
    $origin = "http://127.0.0.1:{$portB}";
    $envB = ['WGE_DATA' => $dataB, 'WGE_SITE_DIR' => $siteB, 'WGE_ORIGIN' => $origin, 'WGE_TEST_NOW' => '1798747200000'] + $env;
    [$code] = $run(['--add-admin', 'chief'], "chief-password-1\n", $envB);
    check($code === 0, 'another server: an admin made');
    $serverB = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$portB}", TestDb::entryRouter($dataB, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $envB);
    TestDb::waitForServer($serverB, $portB);
    $http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1'], 'b');
    check($http('GET', '/api/users', null, 'b')[0] === 200, 'signed in there');
    [$status, $body] = $http('GET', '/api/editions', null, 'b');
    check($status === 200 && ($body['editions'] ?? null) === [] && ($body['current'] ?? null) === ['id' => '2027', 'label' => '2027 年度', 'state' => 'live', 'atRoot' => true, 'url' => 'https://fest.example/', 'provisional' => true], 'the site at the root named by the site\'s year: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    $tablesB = $tablesOf($dataB);
    [$status, $body] = $http('POST', '/api/editions', ['id' => 'next', 'label' => '次の年', 'copy' => ['from' => '2027']], 'b');
    check($status === 200 && ($body['edition']['id'] ?? null) === 'next' && ($body['edition']['state'] ?? null) === 'preparing' && $tablesOf($dataB) !== $tablesB, 'the next one made without naming the site at the root, as a copy of it: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/editions', null, 'b');
    $listed = array_map(static fn (array $e): array => [$e['id'], $e['label'], $e['state']], $body['editions'] ?? []);
    check($status === 200 && $listed === [['2027', '2027 年度', 'live'], ['next', '次の年', 'preparing']] && !array_key_exists('current', $body), 'the ledger: the site at the root live under the name it was said to take, the next one being prepared, and no longer said apart: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    [$status, $body] = $http('GET', '/api/ping', null, 'b');
    check($status === 200 && array_diff_key($body['edition'] ?? [], ['key' => true]) === ['id' => '2027', 'label' => '2027 年度', 'state' => 'live'] && is_string($body['edition']['key'] ?? null) && ($body['siteUrl'] ?? null) === 'https://fest.example/', 'ping at the root says it, its address as it was: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    check(is_file($dataB . '/editions/next/wge.sqlite') && !is_dir($dataB . '/editions/2027'), 'the site at the root\'s data where it was (nothing moved), the next one\'s its own');
    proc_terminate($serverB);
    proc_close($serverB);
}

proc_terminate($server);
proc_close($server);
removeTree($root);

foreach ($failures as $failure) {
    echo "FAIL {$failure}\n";
}
echo 'php ' . PHP_VERSION . ' (standalone editions): ' . $passed . ' passed, ' . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
