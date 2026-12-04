<?php
// Tests for the editions' ways a front lets only those who manage the site use (docs/design/editions.md
// §4, §6, §8.1, stage 2): the list's state, an edition's settings, theme and data types, and taking
// one being prepared off. The entry behind a front (trusted-front.php) runs with PHP's built-in server
// and is called as a front calls it, with svc-auth signatures. Where /dev/shm is another file system
// than the temporary folder, the editions being prepared are written there (WGE_PREVIEW_DIR), as a
// front's server may keep them on another mount, so taking one off copies its folder across.
// Run: php packages/server/test-editions-admin.php

declare(strict_types=1);

require __DIR__ . '/SvcAuth.php';

use WebGenEngine\Server\SvcAuth;

$failures = 0;
$passes = 0;
function check(bool $ok, string $what): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL {$what}\n");
}

$entry = __DIR__ . '/trusted-front.php';
$tmp = sys_get_temp_dir() . '/wge-editions-admin-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$root = $tmp . '/site';
mkdir($data, 0775, true);
mkdir($root, 0775, true);
// The folder editions being prepared are written to: on another file system where there is one.
$shm = '/dev/shm';
$crossDevice = is_dir($shm) && is_writable($shm) && @stat($shm)['dev'] !== @stat($tmp)['dev'];
$previewBase = $crossDevice ? $shm . '/wge-editions-admin-' . bin2hex(random_bytes(4)) : $tmp . '/preview-base';
$preview = $previewBase . '/preview';
mkdir($preview, 0775, true);
$key = random_bytes(32);
file_put_contents($tmp . '/key', bin2hex($key));
$client = 'front-test';
$env = [
    'WGE_SVC_KEY_FILE' => $tmp . '/key',
    'WGE_SVC_CLIENT' => $client,
    'WGE_DATA' => $data,
    'WGE_SITE_DIR' => $root,
    'WGE_SITE_URL' => 'https://fest.example/',
    'WGE_SITE_NAME' => '合成の祭',
    'WGE_SITE_NAME_EN' => 'Synthetic fest',
    'WGE_SITE_LANGS' => 'ja,en',
    'WGE_BLOG_TITLE' => '合成の祭ブログ',
    'WGE_PREVIEW_DIR' => $preview,
    'WGE_PREVIEW_URL' => 'https://preview.fest.example/',
    'WGE_BACKUPS' => '0',
    // Two workers, so that two requests run at once (the edition's lock), and the tests' hooks (the
    // points where a request waits while WGE_DATA/.test-wait-<point> is there, or fails).
    'PHP_CLI_SERVER_WORKERS' => '2',
    'WGE_TEST_ADMIN' => '1',
    'PATH' => (string) getenv('PATH'),
];

// ------------------------------------------------- the server and the command line

$port = 0;
$server = null;
for ($try = 0; $try < 20 && $server === null; $try++) {
    $port = random_int(20000, 45000);
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, $entry], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, null, $env);
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        usleep(100_000);
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($sock !== false) {
            fclose($sock);
            $up = true;
        }
    }
    if ($up && proc_get_status($proc)['running']) {
        $server = $proc;
    } else {
        proc_terminate($proc);
    }
}
if ($server === null) {
    fwrite(STDERR, "cannot start PHP's built-in server\n");
    exit(1);
}
$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $n) {
        if ($n !== '.' && $n !== '..') {
            is_dir("{$dir}/{$n}") && !is_link("{$dir}/{$n}") ? $rm("{$dir}/{$n}") : @unlink("{$dir}/{$n}");
        }
    }
    @rmdir($dir);
};
register_shutdown_function(static function () use (&$server, $tmp, $previewBase, $rm): void {
    if ($server !== null) {
        proc_terminate($server);
    }
    $rm($tmp);
    $rm($previewBase);
});

/** @return array{0: int, 1: string, 2: array<string, mixed>|null} */
$request = static function (string $method, string $path, ?array $json = null, ?string $raw = null) use ($key, $client, &$port): array {
    $body = $raw ?? ($json === null ? '' : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $headers = [
        'x-svc-client' => $client,
        'x-svc-timestamp' => $ts,
        'x-svc-nonce' => $nonce,
        'x-svc-actor' => 'tester',
        'x-svc-signature' => SvcAuth::sign($key, $client, $method, $path, $ts, $nonce, 'tester', $body),
    ];
    if ($method === 'POST') {
        $headers += ['content-type' => 'application/json', 'x-wge-request' => '1'];
    }
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 60]]);
    $out = @file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        }
    }
    $out = $out === false ? '' : $out;
    $decoded = json_decode($out, true);
    return [$status, $out, is_array($decoded) ? $decoded : null];
};
$post = static fn (string $path, array $json): array => $request('POST', $path, $json);
$get = static fn (string $path): array => $request('GET', $path);
// What the server answered and said in its log, for a failure's message.
$explain = static fn (int $status, string $raw): string => $status . ' ' . substr($raw, 0, 800) . ' | log: ' . substr((string) @file_get_contents($tmp . '/server.log'), -1200);

/** @return array{0: int, 1: string, 2: string} */
$cli = static function (array $args, array $more = []) use ($entry, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY, $entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};
$publish = static function (string $prefix, string $id, string $source, ?array $meta, array $more = []) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source] + ($meta === null ? [] : ['meta' => $meta]) + $more);
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
$entryOf = static fn (array $fields): string => json_encode(['v' => 1, 'fields' => (object) $fields], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
$sha = static fn (string $file): ?string => is_file($file) ? hash_file('sha256', $file) : null;
// A request sent and left to run (its answer read later with $answer): for two at once, or one held at a hook.
$send = static function (string $path, array $json) use ($key, $client, &$port) {
    $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $sock = fsockopen('127.0.0.1', $port, $errno, $errstr, 5);
    fwrite($sock, "POST {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nx-svc-client: {$client}\r\nx-svc-timestamp: {$ts}\r\nx-svc-nonce: {$nonce}\r\nx-svc-actor: tester\r\nx-svc-signature: " . SvcAuth::sign($key, $client, 'POST', $path, $ts, $nonce, 'tester', $body) . "\r\ncontent-type: application/json\r\nx-wge-request: 1\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    return $sock;
};
/** @return array{0: int, 1: array<string, mixed>|null} */
$answer = static function ($sock): array {
    stream_set_timeout($sock, 60);
    $raw = (string) stream_get_contents($sock);
    fclose($sock);
    $status = preg_match('#^HTTP/\S+ (\d{3})#', $raw, $m) === 1 ? (int) $m[1] : 0;
    $parts = explode("\r\n\r\n", $raw, 2);
    $decoded = json_decode($parts[1] ?? '', true);
    return [$status, is_array($decoded) ? $decoded : null];
};
// Holds a hook's point (lock, write, create) while $do runs, then lets it go.
$hold = static function (string $point) use ($data): void {
    file_put_contents($data . '/.test-wait-' . $point, '');
};
$release = static function (string $point) use ($data): void {
    @unlink($data . '/.test-wait-' . $point);
};
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$defaultTheme = json_decode((string) file_get_contents(dirname(__DIR__) . '/source/theme.default.json'), true);

// ------------------------------------------------- without editions: none of these ways

[$sNo, $bNo] = $post('/api/no-such-way', ['x' => 1]);
foreach ([['GET', '/api/editions/2027/settings'], ['GET', '/api/editions/2027/theme'], ['GET', '/api/editions/2027/types'], ['POST', '/api/editions/2027/settings'], ['POST', '/api/editions/2027/theme'], ['POST', '/api/editions/2027/types'], ['POST', '/api/editions/2027/remove']] as [$method, $path]) {
    [$s, $b] = $request($method, $path, $method === 'POST' ? ['x' => 1] : null);
    [$s2, $b2] = $request($method, '/api/no-such-way', $method === 'POST' ? ['x' => 1] : null);
    check($s === 404 && $s === $s2 && $b === $b2, "without editions, {$method} {$path} is answered as any way the API does not have");
}
check(!is_dir($data . '/history') && !is_file($data . '/theme.json'), 'and nothing is written');

// ------------------------------------------------- editions to work on

check($publish('', 'top', "<Section>\n  <Heading level=\"1\">合成の祭</Heading>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), 'the live site: its first page');
[$code, , $err] = $cli(['--edition-create', '2027', '--label', '2027 年のサイト', '--first', '2026', '--first-label', '2026 年のサイト', '--site-name', '合成の祭 2027']);
check($code === 0, 'an edition to work on: ' . $err);
[$status] = $post('/api/editions', ['id' => 'plain', 'label' => 'ブログだけ', 'site' => ['name' => '']]);
check($status === 200, 'an edition that is not a site (its blog only)');
[$status] = $post('/api/editions', ['id' => 'old', 'label' => '昔のサイト']);
check($status === 200, 'an edition to make past');
check($publish('/e/2027', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2027</Heading>\n</Section>\n", ['title' => 'トップ 2027', 'path' => 'index.html']), 'its first page');

[$status, $raw, $list] = $get('/api/editions');
check($status === 200 && ($list['switching'] ?? null) === false && array_key_exists('lastSwitch', $list ?? []) && $list['lastSwitch'] === null, 'the list says no switch runs and none was made: ' . $explain($status, $raw));
check(array_column($list['editions'] ?? [], 'switchedAt', 'id') === ['2026' => null, '2027' => null, 'plain' => null, 'old' => null], 'each edition says when it was switched: never yet');

// ------------------------------------------------- the settings (editions.md §4)

[$status, , $body] = $get('/api/editions/2026/settings');
check($status === 200 && ($body['fromEnvironment'] ?? null) === true && $body['settings'] === ['name' => '合成の祭', 'nameEn' => 'Synthetic fest', 'nameJa' => '', 'langs' => 'ja,en', 'icon' => '', 'image' => '', 'pageType' => '', 'blogTitle' => '合成の祭ブログ'], 'the first edition: the environment\'s settings, read only: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $post('/api/editions/2026/settings', ['settings' => ['name' => 'x']]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-first-settings', 'its settings are not changed here');
[$status, , $body] = $get('/api/editions/2027/settings');
check($status === 200 && ($body['fromEnvironment'] ?? null) === false && ($body['settings']['name'] ?? null) === '合成の祭 2027' && ($body['settings']['blogTitle'] ?? null) === '合成の祭ブログ' && ($body['settings']['icon'] ?? null) === '', 'another edition: its site.json, every key said');
[$status, , $body] = $get('/api/editions/nope/settings');
check($status === 404 && ($body['reason'] ?? null) === 'edition-unknown', 'an edition that is not there');

$siteJson = $data . '/editions/2027/site.json';
$before = $sha($siteJson);
$refused = static function (array $settings) use ($post): array {
    [$status, , $body] = $post('/api/editions/2027/settings', ['settings' => $settings]);
    return [$status, $body['reason'] ?? null, $body['key'] ?? null];
};
check($refused(['name' => '合成の祭 2027', 'blogTitle' => 'b', 'langs' => 'ja,fr']) === [422, 'site-settings', 'langs'], 'languages not ja and en are refused, the key named');
check($refused(['name' => '合成の祭 2027', 'blogTitle' => 'b', 'colour' => 'red']) === [422, 'site-settings', 'colour'], 'an unknown setting is refused');
check($refused(['name' => 3, 'blogTitle' => 'b']) === [422, 'site-settings', 'name'], 'a setting not a string is refused');
check($refused(['name' => '合成の祭 2027', 'blogTitle' => 'b', 'icon' => 'javascript:alert(1)']) === [422, 'site-settings', 'icon'], 'an icon not a path nor an http(s) address is refused');
check($refused(['name' => '合成の祭 2027', 'blogTitle' => 'b', 'langs' => 'ja,en', 'nameEn' => "two\nlines"]) === [422, 'site-settings', 'nameEn'], "a name in English of two lines is refused");
check($refused(['blogTitle' => 'b']) === [422, 'site-settings', 'name'], 'the site\'s name is not taken away (the kind of site would change)');
check($refused(['name' => '合成の祭 2027']) === [422, 'site-settings', 'blogTitle'], 'nor the blog\'s');
[$status, , $body] = $post('/api/editions/2027/settings', ['settings' => ['a', 'b']]);
check($status === 422 && ($body['reason'] ?? null) === 'site-settings' && array_key_exists('key', $body ?? []) && $body['key'] === null, 'settings must be an object');
[$status] = $request('POST', '/api/editions/2027/settings', null, '["a"]');
check($status === 400, 'a body that is not an object');
check($sha($siteJson) === $before, 'nothing refused was written');

$new = ['name' => '合成の祭 2027 改', 'nameEn' => 'Synthetic fest 2027', 'langs' => 'ja,en', 'blogTitle' => '合成の祭ブログ', 'image' => '/img/ogp.png'];
[$status, $raw, $body] = $post('/api/editions/2027/settings', ['settings' => $new]);
check($status === 200 && ($body['rewrote'] ?? 0) >= 1 && ($body['settings']['name'] ?? null) === '合成の祭 2027 改' && ($body['settings']['icon'] ?? null) === '' && ($body['edition']['id'] ?? null) === '2027', 'the settings are replaced, and the pages written again: ' . $explain($status, $raw));
check(json_decode((string) file_get_contents($siteJson), true) === $new, 'site.json is what was sent');
check(str_contains((string) file_get_contents($preview . '/2027/index.html'), '<meta property="og:site_name" content="合成の祭 2027 改">'), 'its published page has the new name');
[, , $body] = $get('/api/editions/2027/settings');
check(($body['settings']['nameEn'] ?? null) === 'Synthetic fest 2027' && ($body['settings']['image'] ?? null) === '/img/ogp.png', 'read again, as sent');

// ------------------------------------------------- the theme (editions.md §4, rendering.md §4)

$themeFile = $data . '/editions/2027/theme.json';
[$status, $raw, $body] = $get('/api/editions/2027/theme');
check($status === 200 && $body['theme'] === null && $body['hash'] === null && $body['default'] === $defaultTheme, 'no theme of its own: none, and the default one');
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $defaultTheme]);
check($status === 400, 'the hash read is needed (null when there was no file)');
$bad = $defaultTheme;
$bad['color']['primary'] = 'red;} body{display:none';
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $bad, 'expectedHash' => null]);
check($status === 422 && ($body['reason'] ?? null) === 'theme-invalid' && ($body['key'] ?? null) === 'color.primary', 'a value not of the theme\'s form is refused, where it is said');
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => ['a', 'b'], 'expectedHash' => null]);
check($status === 422 && ($body['reason'] ?? null) === 'theme-invalid', 'a theme that is not an object is refused');
$withFont = $defaultTheme;
$withFont['font']['stylesheet'] = 'https://fonts.example/css2?family=Synthetic';
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $withFont, 'expectedHash' => null]);
check($status === 422 && ($body['reason'] ?? null) === 'theme-stylesheet' && !is_file($themeFile), 'where fonts are loaded from is not set here');

$blue = $defaultTheme;
$blue['color']['primary'] = '#123456';
$blue['decor'] = new stdClass();
[$status, $raw, $body] = $post('/api/editions/2027/theme', ['theme' => $blue, 'expectedHash' => null]);
check($status === 200 && is_string($body['hash'] ?? null) && $body['hash'] === $sha($themeFile) && ($body['rewrote'] ?? 0) >= 1, 'a theme is put, its hash that of the bytes written: ' . $explain($status, $raw));
check(str_contains((string) file_get_contents($themeFile), '"decor": {}'), 'an empty object is kept as one in the file');
[$status, $raw, $body] = $get('/api/editions/2027/theme');
check($status === 200 && ($body['hash'] ?? null) === $sha($themeFile) && str_contains($raw, '"decor":{}') && ($body['theme']['color']['primary'] ?? null) === '#123456', 'read again: the same hash, and {} said as {}');
check(str_contains((string) file_get_contents($preview . '/2027/style.css'), '#123456'), 'its pages are written with it');
check(!is_dir($data . '/editions/2027/history'), 'nothing was there before: nothing kept');
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $defaultTheme, 'expectedHash' => null]);
check($status === 409 && ($body['reason'] ?? null) === 'theme-changed' && ($body['hash'] ?? null) === $sha($themeFile), 'a theme changed since it was read is not written over');
$firstBytes = (string) file_get_contents($themeFile);
$red = $defaultTheme;
$red['color']['primary'] = '#654321';
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $red, 'expectedHash' => $sha($themeFile)]);
$history = glob($data . '/editions/2027/history/theme-*.json') ?: [];
check($status === 200 && count($history) === 1 && file_get_contents($history[0]) === $firstBytes, 'the theme before is kept in history/');
check(str_contains((string) file_get_contents($preview . '/2027/style.css'), '#654321'), 'and the pages written with the new one');

// The operator's file names where fonts are loaded from: kept as it is, never changed here.
$operator = $red;
$operator['font']['stylesheet'] = 'https://fonts.example/css2?family=Operator';
file_put_contents($themeFile, json_encode($operator, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$other = $operator;
$other['font']['stylesheet'] = 'https://fonts.example/css2?family=Other';
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $other, 'expectedHash' => $sha($themeFile)]);
check($status === 422 && ($body['reason'] ?? null) === 'theme-stylesheet', 'another place to load fonts from is refused');
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $red, 'expectedHash' => $sha($themeFile)]);
check($status === 422 && ($body['reason'] ?? null) === 'theme-stylesheet', 'and so is taking it away');
$same = $operator;
$same['color']['primary'] = '#0a0b0c';
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => $same, 'expectedHash' => $sha($themeFile)]);
check($status === 200 && json_decode((string) file_get_contents($themeFile), true)['font']['stylesheet'] === 'https://fonts.example/css2?family=Operator', 'the same place, with other colours, is written');
for ($i = 0; $i < 21; $i++) {
    $t = $operator;
    $t['color']['primary'] = sprintf('#%06x', 0x100000 + $i);
    $post('/api/editions/2027/theme', ['theme' => $t, 'expectedHash' => $sha($themeFile)]);
}
check(count(glob($data . '/editions/2027/history/theme-*.json') ?: []) === 20 && str_contains((string) file_get_contents($themeFile), '#100014'), 'the newest 20 versions before are kept');
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => null, 'expectedHash' => $sha($themeFile)]);
check($status === 200 && $body['hash'] === null && $body['theme'] === null && !is_file($themeFile), 'null takes the theme away: the default one again');
check(str_contains((string) file_get_contents($preview . '/2027/style.css'), strtolower((string) $defaultTheme['color']['primary'])) || str_contains((string) file_get_contents($preview . '/2027/style.css'), (string) $defaultTheme['color']['primary']), 'its pages are written with the default theme');

// The live one's theme: the root is written again.
$live = $defaultTheme;
$live['color']['primary'] = '#2b2b2b';
[$status, , $body] = $post('/api/editions/2026/theme', ['theme' => $live, 'expectedHash' => null]);
check($status === 200 && is_file($data . '/theme.json') && str_contains((string) file_get_contents($root . '/style.css'), '#2b2b2b'), 'the first edition\'s theme is put in WGE_DATA, and the site\'s root written with it');
[$status] = $post('/api/editions/2026/theme', ['theme' => null, 'expectedHash' => $sha($data . '/theme.json')]);
check($status === 200 && !is_file($data . '/theme.json') && count(glob($data . '/history/theme-*.json') ?: []) === 1, 'and taken away again, the one before kept in WGE_DATA/history/');

// ------------------------------------------------- the data types (editions.md §4, data.md §2)

[$status, , $body] = $get('/api/editions/plain/types');
check($status === 409 && ($body['reason'] ?? null) === 'not-a-site', 'an edition that is not a site has no types');
[$status, , $body] = $post('/api/editions/plain/types', ['types' => null, 'expectedHash' => null]);
check($status === 409 && ($body['reason'] ?? null) === 'not-a-site', 'none are put in it');

// A plugin of the operator's with a type of its own, turned on in 2027.
mkdir($data . '/editions/2027/plugins/stalls', 0775, true);
file_put_contents($data . '/editions/2027/plugins/stalls/plugin.json', json_encode(['version' => 1, 'id' => 'stalls', 'name' => '出展の一覧', 'permissions' => ['data-types'], 'types' => [['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], JSON_UNESCAPED_UNICODE));
[$status, $raw] = $post('/e/2027/api/plugins/stalls/enable', ['permissions' => ['data-types']]);
check($status === 200, 'a plugin with a type is turned on: ' . $explain($status, $raw));
$typesFile = $data . '/editions/2027/types.json';
[$status, , $body] = $get('/api/editions/2027/types');
check($status === 200 && $body['types'] === null && $body['hash'] === null && $body['pluginTypes'] === [['id' => 'stall', 'label' => '出展', 'plugin' => 'stalls']], 'no types of its own; the plugin\'s are said, so the screen uses other ids');

$event = static fn (array $values): array => ['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text'], ['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => $values]]]]];
[$status, , $body] = $post('/api/editions/2027/types', ['types' => ['version' => 2, 'types' => []], 'expectedHash' => null]);
check($status === 422 && ($body['reason'] ?? null) === 'types-invalid' && is_string($body['message'] ?? null), 'a declaration not of the form is refused, and why');
$clash = $event(['a']);
$clash['types'][0]['id'] = 'stall';
[$status, , $body] = $post('/api/editions/2027/types', ['types' => $clash, 'expectedHash' => null]);
check($status === 422 && ($body['reason'] ?? null) === 'types-invalid' && str_contains((string) ($body['message'] ?? ''), '出展の一覧') && !is_file($typesFile), 'a type with the id of a plugin\'s that is on is refused (it would turn the plugin off)');
[$status, , $body] = $post('/api/editions/2027/types', ['types' => $event(['a', 'b']), 'expectedHash' => null]);
check($status === 200 && ($body['hash'] ?? null) === $sha($typesFile) && ($body['affected'] ?? null) === [], 'a type is put');
[, , $body] = $get('/api/editions/2027/types');
check(($body['types']['types'][0]['id'] ?? null) === 'event' && count($body['pluginTypes'] ?? []) === 1, 'read again, with the plugin\'s still on');

// Things of the type: one published, one only drafted, one deleted; and one of the plugin's.
$made = true;
foreach (['data-event-x' => ['name' => '合成の合唱', 'kind' => 'a'], 'data-event-y' => ['name' => '合成の劇', 'kind' => 'b'], 'data-event-z' => ['name' => '消した企画', 'kind' => 'b']] as $id => $fields) {
    [$s] = $post('/e/2027/api/pages/' . $id . '/load', ['initialSource' => $entryOf($fields), 'create' => true]);
    $made = $made && $s === 200;
}
[$s1] = $post('/e/2027/api/pages/data-event-x/publish', ['revision' => 0]);
[$s2] = $post('/e/2027/api/pages/data-event-z/delete', []);
[$s3] = $post('/e/2027/api/pages/data-stall-s/load', ['initialSource' => $entryOf(['name' => '合成の店']), 'create' => true]);
check($made && $s1 === 200 && $s2 === 200 && $s3 === 200, 'things of the types are made');
check($publish('/e/2027', 'list', "<Section>\n  <Collection type=\"event\" />\n</Section>\n", ['title' => '企画', 'path' => 'list.html']), 'a page listing them');
check(str_contains((string) file_get_contents($preview . '/2027/list.html'), '合成の合唱'), 'the published thing is listed');

$hash = $sha($typesFile);
[$status, , $body] = $post('/api/editions/2027/types', ['types' => $event(['a', 'c']), 'expectedHash' => $hash, 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === [['type' => 'event', 'label' => '企画', 'reason' => 'invalid', 'items' => 1, 'ids' => ['data-event-y']]], 'the look: a value no longer chosen makes a thing not fit (the deleted one is not counted): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $post('/api/editions/2027/types', ['types' => null, 'expectedHash' => $hash, 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === [['type' => 'event', 'label' => '企画', 'reason' => 'removed', 'items' => 2, 'ids' => ['data-event-x', 'data-event-y']]], 'the look: the type gone takes its things off the pages; the plugin\'s are not touched: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check($sha($typesFile) === $hash && count(glob($data . '/editions/2027/history/types-*.json') ?: []) === 0, 'the look changes nothing');
[$status, , $body] = $post('/api/editions/2027/types', ['types' => $event(['a', 'c']), 'expectedHash' => null]);
check($status === 409 && ($body['reason'] ?? null) === 'types-changed', 'types changed since they were read are not written over');
[$status, $raw, $body] = $post('/api/editions/2027/types', ['types' => $event(['a', 'c']), 'expectedHash' => $hash]);
check($status === 200 && ($body['affected'][0]['ids'] ?? null) === ['data-event-y'] && ($body['rewrote'] ?? 0) >= 1, 'the types are written, saying what no longer fits: ' . $explain($status, $raw));
check(count(glob($data . '/editions/2027/history/types-*.json') ?: []) === 1, 'the types before are kept in history/');
check(str_contains((string) file_get_contents($preview . '/2027/list.html'), '合成の合唱'), 'the list is written again, the thing still in it');
[$status, , $body] = $post('/api/editions/2027/types', ['types' => null, 'expectedHash' => $sha($typesFile)]);
check($status === 200 && !is_file($typesFile) && !str_contains((string) file_get_contents($preview . '/2027/list.html'), '合成の合唱'), 'null takes the types away: the list is written empty');
[, , $body] = $get('/api/editions/2027/types');
check(array_key_exists('types', $body ?? []) && $body['types'] === null && count($body['pluginTypes'] ?? []) === 1, 'the plugin\'s type stays on');

// ------------------------------------------------- files broken by hand are mended here

// A theme.json that is not JSON: the edition is not served; the theme said as none, with why; a theme put mends it.
file_put_contents($themeFile, "{not json\n");
[$status] = $get('/e/2027/api/ping');
[$status2, , $body] = $get('/api/editions/2027/theme');
check($status === 503 && $status2 === 200 && $body['theme'] === null && ($body['hash'] ?? null) === $sha($themeFile) && is_string($body['problem'] ?? null), 'a broken theme: not served; read as none, with its hash and why');
[$status, $raw, $body] = $post('/api/editions/2027/theme', ['theme' => $defaultTheme, 'expectedHash' => $sha($themeFile)]);
[$status2] = $get('/e/2027/api/ping');
check($status === 200 && ($body['rewrote'] ?? 0) >= 1 && !isset($body['unserved']) && $status2 === 200, 'a theme put mends it: served, and its pages written again: ' . $explain($status, $raw));
// A types.json of JSON not of the form, with plugins there: said with why, the plugins' types still listed.
file_put_contents($typesFile, "{\"types\": \"x\"}\n");
[$status, $raw, $body] = $get('/api/editions/2027/types');
check($status === 200 && is_string($body['problem'] ?? null) && ($body['hash'] ?? null) === $sha($typesFile) && count($body['pluginTypes'] ?? []) === 1, 'broken types: read with why, the plugin\'s types still said: ' . $explain($status, $raw));
// Another file wrong meanwhile: what is put is kept (it is checked), and the pages wait.
[$status, $raw, $body] = $post('/api/editions/2027/theme', ['theme' => $red, 'expectedHash' => $sha($themeFile)]);
check($status === 200 && ($body['rewrote'] ?? null) === 0 && is_string($body['unserved'] ?? null) && str_contains((string) file_get_contents($themeFile), '#654321'), 'a theme put while the types are broken: kept, nothing written, and why said: ' . $explain($status, $raw));
[$status, $raw, $body] = $post('/api/editions/2027/types', ['types' => $event(['a']), 'expectedHash' => $sha($typesFile), 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === [], 'the look of types mending broken ones');
[$status, $raw, $body] = $post('/api/editions/2027/types', ['types' => $event(['a']), 'expectedHash' => $sha($typesFile)]);
[$status2] = $get('/e/2027/api/ping');
check($status === 200 && ($body['rewrote'] ?? 0) >= 1 && $status2 === 200 && str_contains((string) file_get_contents($preview . '/2027/style.css'), '#654321'), 'types put mend them: served again, written with the theme put before: ' . $explain($status, $raw));
[$status] = $post('/api/editions/2027/types', ['types' => null, 'expectedHash' => $sha($typesFile)]);
[$status2] = $post('/api/editions/2027/theme', ['theme' => null, 'expectedHash' => $sha($themeFile)]);
check($status === 200 && $status2 === 200, 'both taken away again');
// A site.json broken by hand: read as none, with why; settings put mend it.
$siteBefore = (string) file_get_contents($siteJson);
file_put_contents($siteJson, '{"name": 3}');
[$status, , $body] = $get('/api/editions/2027/settings');
check($status === 200 && ($body['settings']['name'] ?? null) === '' && is_string($body['problem'] ?? null), 'broken settings: read as none, with why');
[$status, $raw, $body] = $post('/api/editions/2027/settings', ['settings' => $new]);
[$status2] = $get('/e/2027/api/ping');
check($status === 200 && $status2 === 200 && json_decode((string) file_get_contents($siteJson), true) === $new, 'settings put mend them: ' . $explain($status, $raw));

// A site given a blog: while none of its pages would become a post.
[$status] = $post('/api/editions', ['id' => 'noblog', 'label' => 'ブログなし', 'site' => ['name' => '合成の祭', 'blogTitle' => '']]);
[$status2, $raw, $body] = $post('/api/editions/noblog/settings', ['settings' => ['name' => '合成の祭', 'blogTitle' => '合成の祭ブログ']]);
check($status === 200 && $status2 === 200, 'a site with no page without a path is given a blog: ' . $explain($status2, $raw));
[$status] = $post('/api/editions', ['id' => 'noblog2', 'label' => 'ブログなし 2', 'site' => ['name' => '合成の祭', 'blogTitle' => '']]);
[$s1] = $post('/e/noblog2/api/pages/about/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'について']]);
check($status === 200 && $s1 === 200, 'a site with a page without a path');
[$status, , $body] = $post('/api/editions/noblog2/settings', ['settings' => ['name' => '合成の祭', 'blogTitle' => '合成の祭ブログ']]);
check($status === 422 && ($body['reason'] ?? null) === 'site-settings' && ($body['key'] ?? null) === 'blogTitle', 'is not given one: that page would become a post');

// ------------------------------------------------- a past edition is not changed

$db = new PDO('sqlite:' . $data . '/wge.sqlite');
$db->exec("UPDATE editions SET state = 'past', archive_path = '2025' WHERE id = 'old'");
foreach (['settings' => ['settings' => ['name' => 'x', 'blogTitle' => 'y']], 'theme' => ['theme' => null, 'expectedHash' => null], 'types' => ['types' => null, 'expectedHash' => null]] as $what => $json) {
    [$status, , $body] = $post('/api/editions/old/' . $what, $json);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-past', "a past edition's {$what} are not written");
}

// ------------------------------------------------- the server's lock

$lockFile = $data . '/.editions.lock';
$lock = fopen($lockFile, 'c');
flock($lock, LOCK_EX);
[, , $list] = $get('/api/editions');
check(($list['switching'] ?? null) === true, 'while a switch holds the lock, the list says so');
foreach (['settings' => ['settings' => $new], 'theme' => ['theme' => null, 'expectedHash' => null], 'types' => ['types' => null, 'expectedHash' => null], 'remove' => ['confirm' => '2027']] as $what => $json) {
    [$status, , $body] = $post('/api/editions/2027/' . $what, $json);
    check($status === 409 && ($body['reason'] ?? null) === 'busy', "{$what}: busy while a switch runs (not the guard's edition-switching)");
}
[$status, , $body] = $post('/e/2027/api/pages/top/draft', ['source' => "<Text>x</Text>\n", 'baseRevision' => 0]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-switching', 'an editor\'s save waits, as before');
flock($lock, LOCK_UN);
// Held shared (a theme being written): saves go on, a switch waits.
flock($lock, LOCK_SH);
[, , $list] = $get('/api/editions');
check(($list['switching'] ?? null) === false, 'a theme being written is not a switch');
$t = $defaultTheme;
$t['color']['primary'] = '#0d0d0d';
[$status] = $post('/api/editions/2027/theme', ['theme' => $t, 'expectedHash' => null]);
check($status === 200, 'another theme is written meanwhile (its hash keeps two from crossing)');
[$status] = $post('/e/2027/api/pages/top/draft', ['source' => "<Text>x</Text>\n", 'baseRevision' => 0]);
check($status === 200, 'an editor\'s save goes on');
[$code, $out] = $cli(['--edition-switch', '2027', '--archive-path', '2026']);
check($code === 1 && (json_decode($out, true)['reason'] ?? null) === 'busy', 'a switch waits for it');
flock($lock, LOCK_UN);
fclose($lock);

// ------------------------------------------------- taking one off (editions.md §8.1)

[$status, , $body] = $post('/api/editions/nope/remove', ['confirm' => 'nope']);
check($status === 404 && ($body['reason'] ?? null) === 'edition-unknown', 'an edition that is not there');
[$status, , $body] = $post('/api/editions/2026/remove', ['confirm' => '2026']);
check($status === 409 && ($body['reason'] ?? null) === 'edition-first', 'the first edition is never taken off');
[$status, , $body] = $post('/api/editions/old/remove', ['confirm' => 'old']);
check($status === 409 && ($body['reason'] ?? null) === 'edition-not-preparing', 'nor a past one');
[$status, , $body] = $post('/api/editions/2027/remove', []);
[$status2, , $body2] = $post('/api/editions/2027/remove', ['confirm' => '2026']);
check($status === 422 && ($body['reason'] ?? null) === 'confirm-needed' && $status2 === 422 && ($body2['reason'] ?? null) === 'confirm-needed', 'the id must be typed to confirm');
[$status, , $media] = $post('/e/2027/api/media', ['data' => base64_encode($png)]);
$picture = substr($media['src'] ?? '', strlen('../media/'));
check($status === 200 && is_file($preview . '/2027/media/' . $picture), 'a picture of it, kept only where it is written');
$dataBefore = is_file($data . '/editions/2027/wge.sqlite');
[$status, $raw, $body] = $post('/api/editions/2027/remove', ['confirm' => '2027']);
$to = $data . '/' . ($body['removedTo'] ?? 'none');
check($status === 200 && preg_match('#^editions-removed/2027-\d{8}-\d{6}$#D', $body['removedTo'] ?? '') === 1, 'it is taken off, and where it went is said: ' . $explain($status, $raw));
check($dataBefore && is_file($to . '/data/wge.sqlite') && is_file($to . '/data/site.json') && is_file($to . '/data/plugins/stalls/plugin.json') && count(glob($to . '/data/history/*.json') ?: []) >= 1, 'its data is kept aside, with its history');
check(is_file($to . '/site/index.html') && is_file($to . '/site/media/' . $picture), 'where it was written is kept aside too, its picture with it' . ($crossDevice ? ' (copied from another file system)' : ' (no other file system here: renamed)'));
check(!file_exists($data . '/editions/2027') && !file_exists($preview . '/2027'), 'nothing of it is left where it was');
check(!in_array('2027', array_column($body['editions'] ?? [], 'id'), true), 'it is off the list');
[$status, $raw] = $get('/e/2027/api/ping');
check($status === 404 && $raw === "not found\n", 'and not served');
[$status, , $body] = $post('/api/editions/plain/remove', ['confirm' => 'plain']);
check($status === 200 && is_dir($data . '/' . ($body['removedTo'] ?? 'none') . '/data') && is_dir($data . '/' . ($body['removedTo'] ?? 'none') . '/site') && !file_exists($preview . '/plain'), 'one never published: its data and its empty folder are kept aside');
[, , $list] = $get('/api/editions');
check(array_column($list['editions'] ?? [], 'state', 'id') === ['2026' => 'live', 'old' => 'past', 'noblog' => 'preparing', 'noblog2' => 'preparing'], 'the ledger: the others as they were');
[$status] = $post('/api/editions', ['id' => '2027', 'label' => '2027 年のサイト（作り直し）']);
check($status === 200 && is_file($data . '/editions/2027/wge.sqlite'), 'the id can be used again');

// ------------------------------------------------- a row read before a switch is read again under the lock

[$status] = $post('/api/editions', ['id' => 'next', 'label' => '次のサイト', 'site' => ['name' => '合成の祭 次']]);
check($status === 200 && $publish('/e/next', 'top', "<Section>\n  <Heading level=\"1\">次のサイト</Heading>\n</Section>\n", ['title' => 'トップ（次）', 'path' => 'index.html']), 'an edition to switch to, with its first page');
// A theme for the live one, held after its row is read and before the lock; meanwhile it is made past.
$hold('lock');
$sock = $send('/api/editions/2026/theme', ['theme' => $defaultTheme, 'expectedHash' => $sha($data . '/theme.json')]);
usleep(500_000);
[$code, $out, $err] = $cli(['--edition-switch', 'next', '--archive-path', '2026']);
$release('lock');
[$status, $body] = $answer($sock);
check($code === 0, 'the switch ran meanwhile: ' . $out . $err);
check($status === 409 && ($body['reason'] ?? null) === 'edition-past' && !is_file($data . '/theme.json'), 'the theme read before the switch is refused once the edition is past (read again under the lock): ' . json_encode($body));
check(str_contains((string) file_get_contents($root . '/index.html'), '次のサイト') && is_file($root . '/2026/index.html'), 'the root is the new live one\'s, not written over with the past one');
// Settings for the one made live, held the same way; meanwhile the switch is taken back.
$siteNext = $sha($data . '/editions/next/site.json');
$hold('lock');
$sock = $send('/api/editions/next/settings', ['settings' => ['name' => '合成の祭 次 改', 'blogTitle' => '合成の祭ブログ']]);
usleep(500_000);
[$code, $out, $err] = $cli(['--edition-switch-undo']);
$release('lock');
[$status, $body] = $answer($sock);
check($code === 0 && $status === 409 && ($body['reason'] ?? null) === 'busy' && $sha($data . '/editions/next/site.json') === $siteNext, 'settings read while it was live are refused once it is prepared again, and nothing is written: ' . json_encode($body) . $out . $err);

// ------------------------------------------------- two changes at once: the second finds the hash changed

$t1 = $defaultTheme;
$t1['color']['primary'] = '#111111';
$t2 = $defaultTheme;
$t2['color']['primary'] = '#222222';
$hold('write');
$first = $send('/api/editions/next/theme', ['theme' => $t1, 'expectedHash' => null]);
usleep(500_000);
$second = $send('/api/editions/next/theme', ['theme' => $t2, 'expectedHash' => null]);
usleep(500_000);
$release('write');
[$s1, $b1] = $answer($first);
[$s2, $b2] = $answer($second);
check($s1 === 200 && $s2 === 409 && ($b2['reason'] ?? null) === 'theme-changed' && str_contains((string) file_get_contents($data . '/editions/next/theme.json'), '#111111'), 'two themes sent at once on the same hash: the first is written, the second waits and is refused (theme-changed): ' . json_encode([$s1, $s2, $b2['reason'] ?? null]));

// ------------------------------------------------- writing the pages again stops in the middle

file_put_contents($data . '/.test-fail-rebuild', '');
$before = (string) file_get_contents($data . '/editions/next/theme.json');
[$status, , $body] = $post('/api/editions/next/theme', ['theme' => $t2, 'expectedHash' => $sha($data . '/editions/next/theme.json')]);
unlink($data . '/.test-fail-rebuild');
check($status === 500 && ($body['reason'] ?? null) === 'storage' && ($body['restored'] ?? null) === true && file_get_contents($data . '/editions/next/theme.json') === $before, 'a rewrite that stops in the middle is answered in JSON (500 storage), the theme before put back: ' . json_encode($body));
check(str_contains((string) file_get_contents($preview . '/next/style.css'), '#111111'), 'and its pages written with it again');

// ------------------------------------------------- two made with one id at once

$hold('create');
$sock = $send('/api/editions', ['id' => 'race', 'label' => '先に来た']);
usleep(500_000);
$other = proc_open([PHP_BINARY, $entry, '--edition-create', 'race', '--label', 'あとに来た'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $otherPipes, null, $env);
usleep(500_000);
$release('create');
[$status, $body] = $answer($sock);
$otherErr = stream_get_contents($otherPipes[2]);
fclose($otherPipes[1]);
fclose($otherPipes[2]);
$otherCode = proc_close($other);
check($status === 200 && $otherCode === 1 && str_contains((string) $otherErr, 'edition-exists'), 'two made with one id at once: the first is made, the second is refused: ' . json_encode($body) . ' ' . $otherErr);
check(is_file($data . '/editions/race/site.json') && is_file($data . '/editions/race/wge.sqlite'), 'and the first one\'s folder is whole');

// ------------------------------------------------- a site.json that cannot be read: the kind from what is written

$siteFile = $data . '/editions/next/site.json';
$goodSite = (string) file_get_contents($siteFile);
check(is_dir($preview . '/next/blog'), 'the edition wrote its blog\'s folder');
file_put_contents($siteFile, "{broken\n");
[$status, , $body] = $post('/api/editions/next/settings', ['settings' => ['blogTitle' => '合成の祭ブログ']]);
check($status === 422 && ($body['key'] ?? null) === 'name', 'the site\'s name is not taken away (its ledger has files)');
[$status, , $body] = $post('/api/editions/next/settings', ['settings' => ['name' => '合成の祭 次']]);
check($status === 422 && ($body['key'] ?? null) === 'blogTitle', 'nor its blog (its blog\'s folder is there)');
[$status] = $post('/api/editions/next/settings', ['settings' => ['name' => '合成の祭 次', 'blogTitle' => '合成の祭ブログ']]);
check($status === 200, 'settings of the same kind mend it');

// ------------------------------------------------- where editions being prepared are written

[$code, , $err] = $cli(['--rebuild'], ['WGE_PREVIEW_DIR' => $root . '/preview']);
[$code2, , $err2] = $cli(['--rebuild'], ['WGE_PREVIEW_DIR' => $root]);
check($code === 1 && str_contains($err, 'WGE_PREVIEW_DIR must be outside WGE_SITE_DIR') && $code2 === 1, 'WGE_PREVIEW_DIR in the site\'s folder, or the folder itself, is refused');

$audit = (string) file_get_contents($data . '/audit.jsonl');
check(str_contains($audit, '"path":"/api/editions/2027/theme"') && str_contains($audit, '"path":"/api/editions/2027/remove"') && str_contains($audit, '"path":"/api/editions/2027/settings"') && str_contains($audit, '"path":"/api/editions/2027/types"'), 'who changed what is kept for these ways too');

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (editions admin): {$passes} passed, {$failures} failed" . ($crossDevice ? '' : ' (no other file system for the copy across)') . "\n");
exit($failures === 0 ? 0 : 1);
