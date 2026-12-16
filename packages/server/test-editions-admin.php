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
require __DIR__ . '/SiteFiles.php';

use WebGenEngine\Server\SiteFiles;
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
// Until a request is held at the point: the hook adds a line to the file on getting there (10 s at
// most). One that waits for a lock instead never gets there: for it, the time stays guessed.
$reached = static function (string $point) use ($data): void {
    $file = $data . '/.test-wait-' . $point;
    for ($i = 0; $i < 500; $i++) {
        clearstatcache(true, $file);
        if ((int) @filesize($file) > 0) {
            return;
        }
        usleep(20_000);
    }
    check(false, "a request held at {$point} (none got there in 10 s)");
};
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$defaultTheme = json_decode((string) file_get_contents(dirname(__DIR__) . '/source/theme.default.json'), true);

// ------------------------------------------------- without editions: none of these ways

[$sNo, $bNo] = $post('/api/no-such-way', ['x' => 1]);
foreach ([['GET', '/api/editions/2027/settings'], ['GET', '/api/editions/2027/theme'], ['GET', '/api/editions/2027/types'], ['POST', '/api/editions/2027/settings'], ['POST', '/api/editions/2027/theme'], ['POST', '/api/editions/2027/types'], ['POST', '/api/editions/2027/remove'],
    ['GET', '/api/editions/2027/settings/history'], ['POST', '/api/editions/2027/settings/restore']] as [$method, $path]) {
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
check($status === 200 && ($body['fromEnvironment'] ?? null) === true && $body['settings'] === ['name' => '合成の祭', 'nameEn' => 'Synthetic fest', 'nameJa' => '', 'langs' => 'ja,en', 'icon' => '', 'image' => '', 'pageType' => '', 'blogTitle' => '合成の祭ブログ', 'verification' => '', 'analytics' => '', 'tagManager' => ''], 'the first edition: the environment\'s settings, read only (Search Console\'s token, Google Analytics and Google Tag Manager too, analytics.md, tag-manager.md): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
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

// The hash read (2026-12-06, the editions' screen): given back, a change made meanwhile is refused.
$read = $body['hash'] ?? null;
check(is_string($read) && $read === $sha($siteJson), 'the settings read say the file\'s SHA-256: ' . json_encode($read));
[, , $first] = $get('/api/editions/2026/settings');
check(array_key_exists('hash', $first ?? []) && $first['hash'] === null, 'the first edition\'s (the environment\'s) say none');
$other = ['name' => '合成の祭 2027 別', 'blogTitle' => '合成の祭ブログ'];
[$status, , $body] = $post('/api/editions/2027/settings', ['settings' => $other, 'expectedHash' => str_repeat('0', 64)]);
check($status === 409 && ($body['reason'] ?? null) === 'settings-changed' && ($body['hash'] ?? null) === $read && $sha($siteJson) === $read, 'a hash not the file\'s: refused, the hash now said, nothing written');
[$status] = $post('/api/editions/2027/settings', ['settings' => $other, 'expectedHash' => 'abc']);
check($status === 400 && $sha($siteJson) === $read, 'a hash not of the form: 400, nothing written');
[$status, $raw, $body] = $post('/api/editions/2027/settings', ['settings' => $other, 'expectedHash' => $read]);
check($status === 200 && ($body['hash'] ?? null) === $sha($siteJson) && $body['hash'] !== $read, 'the hash read: written, and the new hash said: ' . $explain($status, $raw));
[, , $again] = $get('/api/editions/2027/settings');
check(($again['hash'] ?? null) === ($body['hash'] ?? false), 'the hash said is the one read next');
[$status, , $body] = $post('/api/editions/2027/settings', ['settings' => $new, 'expectedHash' => $read]);
check($status === 409 && ($body['reason'] ?? null) === 'settings-changed' && ($again['settings']['name'] ?? null) === '合成の祭 2027 別', 'the hash read before that write is refused');
[$status] = $post('/api/editions/2027/settings', ['settings' => $new]);
check($status === 200 && json_decode((string) file_get_contents($siteJson), true) === $new, 'without a hash, written as before (a front\'s older screen)');

// Search Console's token and Google Analytics (2026-12-09, analytics.md): an edition's settings too,
// written only on pages for everyone. Made-up values, never sent anywhere here.
$token = 'fGBeZPfzbeHfcug7kdVRU0MRGBO8AasaTeK-bk_dH_M';
$gaId = 'G-T1ABC2DE3F';
check($refused($new + ['verification' => 'not-a-token']) === [422, 'site-settings', 'verification'], 'a token not of its form is refused, the key named');
check($refused($new + ['analytics' => 'UA-12345-1']) === [422, 'site-settings', 'analytics'], 'a measurement ID not of its form is refused, the key named');
[$status, $raw, $body] = $post('/api/editions/2027/settings', ['settings' => $new + ['verification' => $token, 'analytics' => $gaId]]);
check($status === 200 && ($body['settings']['verification'] ?? null) === $token && ($body['settings']['analytics'] ?? null) === $gaId && json_decode((string) file_get_contents($siteJson), true) === $new + ['verification' => $token, 'analytics' => $gaId], 'an edition keeps both in its site.json: ' . $explain($status, $raw));
$prepared = (string) file_get_contents($preview . '/2027/index.html');
check(!str_contains($prepared, 'google') && !str_contains($prepared, 'analytics') && !file_exists($preview . '/2027/_wge/analytics.js'), 'being prepared (searched away from, at the preview place), neither is written');
[$status, $raw] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
$shown = (string) file_get_contents($preview . '/2027/index.html');
check($status === 200 && str_contains($shown, '<meta name="google-site-verification" content="' . $token . '">') && str_contains($shown, '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $gaId . '"></script>') && is_file($preview . '/2027/_wge/analytics.js'), 'shown to everyone, both are written, with the site\'s file: ' . $explain($status, $raw));
[$status] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
$prepared = (string) file_get_contents($preview . '/2027/index.html');
check($status === 200 && !str_contains($prepared, 'google') && !file_exists($preview . '/2027/_wge/analytics.js'), 'searched away from again: both gone, and the file with them');
// The first edition's, from the environment: what --rebuild is given.
[$code, , $err] = $cli(['--rebuild'], ['WGE_SITE_VERIFICATION' => $token, 'WGE_SITE_ANALYTICS' => $gaId]);
$live = (string) file_get_contents($root . '/index.html');
check($code === 0 && str_contains($live, '<meta name="google-site-verification" content="' . $token . '">') && str_contains((string) file_get_contents($root . '/blog/index.html'), 'googletagmanager') === false && is_file($root . '/_wge/analytics.js') && str_contains($live, 'gtag/js?id=' . $gaId), 'the live edition, from the environment: both on its top page (its blog has no post yet: nothing of Google\'s there): ' . $err);
check(!str_contains((string) file_get_contents($preview . '/2027/index.html'), 'google'), 'and the edition being prepared is still without them');
[$code] = $cli(['--rebuild']);
check($code === 0 && !str_contains((string) file_get_contents($root . '/index.html'), 'google') && !file_exists($root . '/_wge/analytics.js'), 'without them in the environment: taken away again');
[$code, , $err] = $cli(['--rebuild'], ['WGE_SITE_ANALYTICS' => 'GTM-ABC1234']);
check($code === 1 && str_contains($err, 'WGE_SITE_ANALYTICS'), 'an ID not of its form stops it, naming the variable: ' . trim($err));
[$status] = $post('/api/editions/2027/settings', ['settings' => $new]);
check($status === 200 && json_decode((string) file_get_contents($siteJson), true) === $new, 'and taken away from the edition again');

// Google Tag Manager (2026-12-11, tag-manager.md): the same way, and never with Google Analytics.
$gtmId = 'GTM-XXXXXXX';
check($refused($new + ['tagManager' => $gaId]) === [422, 'site-settings', 'tagManager'], 'a container ID not of its form (a measurement ID) is refused, the key named');
[$status, , $body] = $post('/api/editions/2027/settings', ['settings' => $new + ['analytics' => $gaId, 'tagManager' => $gtmId]]);
check($status === 422 && ($body['key'] ?? null) === 'tagManager' && str_contains((string) ($body['message'] ?? ''), 'settings.analytics') && json_decode((string) file_get_contents($siteJson), true) === $new, 'with a measurement ID too: refused, naming both, nothing written: ' . json_encode($body));
[$status, $raw, $body] = $post('/api/editions/2027/settings', ['settings' => $new + ['tagManager' => $gtmId]]);
check($status === 200 && ($body['settings']['tagManager'] ?? null) === $gtmId && json_decode((string) file_get_contents($siteJson), true) === $new + ['tagManager' => $gtmId], 'an edition keeps it in its site.json: ' . $explain($status, $raw));
$prepared = (string) file_get_contents($preview . '/2027/index.html');
check(!str_contains($prepared, 'googletagmanager') && !file_exists($preview . '/2027/_wge/tag-manager.js'), 'being prepared, it is not written');
[$status, $raw] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
$shown = (string) file_get_contents($preview . '/2027/index.html');
check($status === 200 && str_contains($shown, '<script async src="https://www.googletagmanager.com/gtm.js?id=' . $gtmId . '"></script>') && is_file($preview . '/2027/_wge/tag-manager.js') && !str_contains($shown, 'gtag/js'), 'shown to everyone, the container is loaded, with the site\'s file: ' . $explain($status, $raw));
[$status] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($status === 200 && !str_contains((string) file_get_contents($preview . '/2027/index.html'), 'googletagmanager') && !file_exists($preview . '/2027/_wge/tag-manager.js'), 'searched away from again: gone, the file with it');
[$code, , $err] = $cli(['--rebuild'], ['WGE_SITE_TAG_MANAGER' => $gtmId]);
check($code === 0 && str_contains((string) file_get_contents($root . '/index.html'), 'gtm.js?id=' . $gtmId) && is_file($root . '/_wge/tag-manager.js'), 'the live edition, from the environment: --rebuild writes it: ' . $err);
[$code, , $err] = $cli(['--rebuild'], ['WGE_SITE_TAG_MANAGER' => $gtmId, 'WGE_SITE_ANALYTICS' => $gaId]);
check($code === 1 && str_contains($err, 'WGE_SITE_TAG_MANAGER') && str_contains($err, 'WGE_SITE_ANALYTICS'), 'with a measurement ID too, it stops, naming both: ' . trim($err));
[$code] = $cli(['--rebuild']);
check($code === 0 && !str_contains((string) file_get_contents($root . '/index.html'), 'googletagmanager') && !file_exists($root . '/_wge/tag-manager.js'), 'without it in the environment: taken away again');
[$status] = $post('/api/editions/2027/settings', ['settings' => $new]);
check($status === 200 && json_decode((string) file_get_contents($siteJson), true) === $new, 'and taken away from the edition again (Google Tag Manager)');

// The settings' versions before (site-settings.md §6.2.6; v1's D4, the latter half): each save kept site.json
// before it in history/ (site-*.json); listed, the newest first, and one put back through a save's checks.
$siteVersions = static fn (): array => array_map('basename', glob($data . '/editions/2027/history/site-*.json') ?: []);
[$status, $raw, $body] = $get('/api/editions/2027/settings/history');
$versions = $body['versions'] ?? [];
check($status === 200 && count($versions) === 7 && count($siteVersions()) === 7 && ($body['hash'] ?? null) === $sha($siteJson) && ($body['kept'] ?? null) === 20
    && ($versions[0]['settings'] ?? null) === ['name' => '合成の祭 2027 改', 'nameEn' => 'Synthetic fest 2027', 'langs' => 'ja,en', 'image' => '/img/ogp.png', 'blogTitle' => '合成の祭ブログ', 'tagManager' => $gtmId]
    && array_keys(array_filter(array_column($versions, 'current'))) === [1, 3, 5] && ($versions[4]['settings'] ?? null) === ['name' => '合成の祭 2027 別', 'blogTitle' => '合成の祭ブログ']
    && is_int($versions[0]['at'] ?? null) && ($versions[0]['hash'] ?? null) === $sha($data . '/editions/2027/history/' . ($versions[0]['name'] ?? '-')),
    'each save kept the settings before it; listed, the newest first, each in the order of the keys: ' . $explain($status, $raw));
foreach (['../site.json', 'site.json', 'history/' . ($versions[0]['name'] ?? ''), '..%2Fsite.json', ($versions[0]['name'] ?? '') . '/../../site.json', 'theme-20000101-000000.json', 'types-20000101-000000.json', '', null] as $name) {
    [$status, , $body] = $post('/api/editions/2027/settings/restore', ['name' => $name, 'expectedHash' => $sha($siteJson)]);
    check($status === 400 && ($body['reason'] ?? null) === 'bad-request', 'a name not of a settings version is refused: ' . json_encode($name));
}
$hashNow = $sha($siteJson);
[$status, , $body] = $post('/api/editions/2027/settings/restore', ['name' => 'site-20000101-000000.json', 'expectedHash' => $hashNow]);
check($status === 404 && ($body['reason'] ?? null) === 'version-unknown', 'a version not kept: 404');
[$status, , $body] = $post('/api/editions/2027/settings/restore', ['name' => $versions[4]['name'] ?? '', 'expectedHash' => str_repeat('a', 64)]);
[$s2, , $b2] = $post('/api/editions/2027/settings/restore', ['name' => $versions[4]['name'] ?? '', 'expectedHash' => null, 'dryRun' => true]);
check($status === 409 && ($body['reason'] ?? null) === 'settings-changed' && ($body['hash'] ?? null) === $hashNow && $s2 === 409 && ($b2['reason'] ?? null) === 'settings-changed' && $sha($siteJson) === $hashNow,
    'read before another\'s change (or the look of it): refused, the hash now said, nothing written');
[$status] = $post('/api/editions/2027/settings/restore', ['name' => $versions[4]['name'] ?? '']);
[$s2] = $post('/api/editions/2027/settings/restore', ['name' => $versions[4]['name'] ?? '', 'expectedHash' => $hashNow, 'dryRun' => null]);
check($status === 400 && $s2 === 400 && $sha($siteJson) === $hashNow && count($siteVersions()) === 7, 'the hash read is needed (a save\'s may be left out by a front\'s older screen; this way is new); dryRun is true or false');
// Put there by hand: a version of another kind (refused as a save is), a key an edition does not have (its site.json would not be read).
file_put_contents($data . '/editions/2027/history/site-20000101-000000.json', json_encode(['name' => '合成の祭 2027'], JSON_UNESCAPED_UNICODE));
file_put_contents($data . '/editions/2027/history/site-20000102-000000.json', json_encode(['name' => '合成の祭 2027', 'blogTitle' => '合成の祭ブログ', 'timeZone' => 'Europe/London'], JSON_UNESCAPED_UNICODE));
[, , $body] = $get('/api/editions/2027/settings/history');
$byName = array_column($body['versions'] ?? [], null, 'name');
check(($byName['site-20000101-000000.json']['settings'] ?? null) === ['name' => '合成の祭 2027'] && array_key_exists('settings', $byName['site-20000102-000000.json'] ?? []) && $byName['site-20000102-000000.json']['settings'] === null
    && is_string($byName['site-20000102-000000.json']['problem'] ?? null), 'one put there by hand is listed as an edition reads its site.json (a key it does not have: not read, with why): ' . json_encode($byName, JSON_UNESCAPED_UNICODE));
foreach (['site-20000101-000000.json' => 'blogTitle', 'site-20000102-000000.json' => 'timeZone'] as $name => $key) {
    foreach ([false, true] as $dry) {
        [$status, , $body] = $post('/api/editions/2027/settings/restore', ['name' => $name, 'expectedHash' => $hashNow, 'dryRun' => $dry]);
        check($status === 422 && ($body['reason'] ?? null) === 'site-settings' && ($body['key'] ?? null) === $key && $sha($siteJson) === $hashNow && count($siteVersions()) === 9,
            "{$name}: 422, {$key} named" . ($dry ? ' (the look too)' : '') . ', nothing written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
    }
}
unlink($data . '/editions/2027/history/site-20000101-000000.json');
unlink($data . '/editions/2027/history/site-20000102-000000.json');
// The look, then the version put back: site.json as it was, the pages written again with it, the one before kept.
[$status, , $body] = $post('/api/editions/2027/settings/restore', ['name' => $versions[4]['name'] ?? '', 'expectedHash' => $hashNow, 'dryRun' => true]);
check($status === 200 && ($body['settings']['name'] ?? null) === '合成の祭 2027 別' && array_key_exists('nameEn', $body['settings'] ?? []) && $body['settings']['nameEn'] === '' && !isset($body['restored'])
    && ($body['hash'] ?? null) === $hashNow && $sha($siteJson) === $hashNow && count($siteVersions()) === 7, 'the look: the version\'s settings, every key said; nothing written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $raw, $body] = $post('/api/editions/2027/settings/restore', ['name' => $versions[4]['name'] ?? '', 'expectedHash' => $hashNow]);
check($status === 200 && ($body['restored'] ?? null) === ($versions[4]['name'] ?? '') && $sha($siteJson) === ($versions[4]['hash'] ?? '') && ($body['hash'] ?? null) === $sha($siteJson) && ($body['rewrote'] ?? 0) >= 1
    && ($body['edition']['id'] ?? null) === '2027' && count($siteVersions()) === 8 && str_contains((string) file_get_contents($preview . '/2027/index.html'), '<meta property="og:site_name" content="合成の祭 2027 別">'),
    'a version put back: site.json as it was, its pages written again, the one before kept: ' . $explain($status, $raw));
$before = array_column($get('/api/editions')[2]['editions'] ?? [], 'id');
[$status] = $request('GET', '/api/editions/2027/settings/restore');
[$s2] = $post('/api/editions/2027/settings/history', ['label' => 'x', 'id' => 'x5']);
check($status === 405 && $s2 === 405 && $before !== [] && array_column($get('/api/editions')[2]['editions'] ?? [], 'id') === $before, 'settings versions read only by GET, put back only by POST (405 otherwise; no edition made)');
// The first edition's settings are the environment's: no version of them, none put back.
[$status, $raw, $body] = $get('/api/editions/2026/settings/history');
[$s2, , $b2] = $post('/api/editions/2026/settings/restore', ['name' => 'site-20000101-000000.json', 'expectedHash' => null]);
check($status === 200 && ($body['versions'] ?? null) === [] && array_key_exists('hash', $body ?? []) && $body['hash'] === null && $s2 === 409 && ($b2['reason'] ?? null) === 'edition-first-settings',
    'the first edition: none listed, none put back: ' . $explain($status, $raw));
[$status] = $post('/api/editions/2027/settings', ['settings' => $new, 'expectedHash' => $sha($siteJson)]);
check($status === 200 && json_decode((string) file_get_contents($siteJson), true) === $new && count($siteVersions()) === 9, 'and saved as before again (a version more)');
// What would be written is measured too (the review of #311, 低-3): a value a site without a name does
// not use is not checked, and a line separator is written escaped (six bytes for three).
$plainJson = $data . '/editions/plain/site.json';
$plainHash = $sha($plainJson);
[, , $body] = $get('/api/editions/plain/settings');
$plainBlog = ($body['settings']['blogTitle'] ?? '') !== '' ? $body['settings']['blogTitle'] : 'ブログ';
$wide = ['blogTitle' => $plainBlog, 'nameEn' => str_repeat("\u{2028}", 21500)];
@mkdir($data . '/editions/plain/history', 0775, true);
$wideBytes = json_encode($wide, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
file_put_contents($data . '/editions/plain/history/site-20000101-000000.json', $wideBytes);
$plainKept = static fn (): int => count(glob($data . '/editions/plain/history/site-*.json') ?: []);
$plainCount = $plainKept();
foreach ([false, true] as $dry) {
    [$status, , $body] = $post('/api/editions/plain/settings/restore', ['name' => 'site-20000101-000000.json', 'expectedHash' => $plainHash, 'dryRun' => $dry]);
    check(strlen($wideBytes) <= SiteFiles::VERSION_BYTES && $status === 422 && ($body['reason'] ?? null) === 'site-settings' && array_key_exists('key', $body) && $body['key'] === null && str_contains((string) ($body['message'] ?? ''), '64 KB')
        && $sha($plainJson) === $plainHash && $plainKept() === $plainCount,
        'a version that would be written larger than a version may be: 422' . ($dry ? ' (the look too)' : '') . ', nothing written: ' . json_encode([$status, $body], JSON_UNESCAPED_UNICODE));
}
[$status, , $body] = $post('/api/editions/plain/settings', ['settings' => $wide, 'expectedHash' => $plainHash]);
check($status === 422 && ($body['reason'] ?? null) === 'site-settings' && $sha($plainJson) === $plainHash && $plainKept() === $plainCount, 'saved the same: refused the same: ' . json_encode([$status, $body], JSON_UNESCAPED_UNICODE));
unlink($data . '/editions/plain/history/site-20000101-000000.json');
unset($siteVersions, $versions, $byName, $hashNow, $plainJson, $plainHash, $plainBlog, $wide, $wideBytes, $plainKept, $plainCount);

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
// (Its site.json's versions are kept there by now: only the theme's are looked for.)
check(glob($data . '/editions/2027/history/theme-*.json') === [], 'nothing was there before: nothing kept');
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
// More versions kept in one second than are kept at all (a fast machine): a name the pruning freed
// is never taken again, or the newest would sort as the oldest of its second and be lost.
$keepDir = $data . '/keep-one-second';
mkdir($keepDir);
for ($i = 0; $i < 25; $i++) {
    SiteFiles::keep($keepDir, 'theme', (string) $i, '20261212-120000');
}
$keptBytes = array_map(static fn (string $path): string => (string) file_get_contents($path), glob($keepDir . '/history/theme-*.json') ?: []);
sort($keptBytes, SORT_NUMERIC);
check($keptBytes === array_map('strval', range(5, 24)), 'kept 25 times in one second: the newest 20 stay: ' . json_encode($keptBytes));
// The wall clock set back (in WSL2 by about 0.6 s every 33 s or so; a server's by its time service): one kept
// after it is still the newest, listed first and pruned last. It takes the second of the newest kept when that
// is later than now (by an hour at most; past that, its own: a file put there by hand, a clock put right).
// Before 2026-12-12 it sorted as older than the one kept before it, and test-standalone put back the wrong one.
$backDir = $data . '/keep-clock-back';
mkdir($backDir);
$before = SiteFiles::keep($backDir, 'theme', 'before', '20261212-120001');
$after = SiteFiles::keep($backDir, 'theme', 'after', '20261212-120000');
$farBack = SiteFiles::keep($backDir, 'theme', 'far back', '20261212-100000');
for ($i = 0; $i < 19; $i++) {
    SiteFiles::keep($backDir, 'theme', "then {$i}", '20261212-120000');
}
$left = array_map(static fn (string $path): string => (string) file_get_contents($path), glob($backDir . '/history/theme-*.json') ?: []);
check(basename($before) === 'theme-20261212-120001.json' && basename($after) === 'theme-20261212-120001-2.json' && basename($farBack) === 'theme-20261212-100000.json'
    && !in_array('before', $left, true) && in_array('after', $left, true) && !in_array('far back', $left, true) && count($left) === 20,
    'kept after the clock went back: the newest still, the one before pruned first: ' . json_encode([basename($before), basename($after), basename($farBack), $left], JSON_UNESCAPED_UNICODE));
[$status, , $body] = $post('/api/editions/2027/theme', ['theme' => null, 'expectedHash' => $sha($themeFile)]);
check($status === 200 && $body['hash'] === null && $body['theme'] === null && !is_file($themeFile), 'null takes the theme away: the default one again');
check(str_contains((string) file_get_contents($preview . '/2027/style.css'), strtolower((string) $defaultTheme['color']['primary'])) || str_contains((string) file_get_contents($preview . '/2027/style.css'), (string) $defaultTheme['color']['primary']), 'its pages are written with the default theme');

// The versions before (site-settings.md §6; v1's D4): listed, the newest first, and one put back as a save is.
[$status, $raw, $body] = $get('/api/editions/2027/theme/history');
$versions = $body['versions'] ?? [];
$primaries = array_map(static fn (array $v): ?string => $v['theme']['color']['primary'] ?? null, $versions);
check($status === 200 && count($versions) === 20 && array_key_exists('hash', $body) && $body['hash'] === null && array_filter(array_column($versions, 'current')) === [] && $primaries[0] === '#100014' && $primaries[19] === '#100001',
    'an edition\'s versions before: the newest 20, the newest first: ' . json_encode($primaries));
[$status, , $body] = $post('/api/editions/2027/theme/restore', ['name' => '../theme.json', 'expectedHash' => null]);
check($status === 400 && ($body['reason'] ?? null) === 'bad-request', 'a name not of a version kept is refused');
[$status, , $body] = $post('/api/editions/2027/theme/restore', ['name' => $versions[0]['name'], 'expectedHash' => str_repeat('a', 64)]);
check($status === 409 && ($body['reason'] ?? null) === 'theme-changed' && !is_file($themeFile), 'read before another\'s change: refused');
// These load the fonts from where the operator's file said; the theme now (none) from nowhere: not put back here, as a save would not.
[$status, , $body] = $post('/api/editions/2027/theme/restore', ['name' => $versions[0]['name'], 'expectedHash' => null]);
check($status === 422 && ($body['reason'] ?? null) === 'theme-stylesheet' && !is_file($themeFile), 'a version that loads its fonts from elsewhere than now is not put back');
// The operator's file again (the same place to load fonts from): put back.
file_put_contents($themeFile, json_encode($operator, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
[$status, $raw, $body] = $post('/api/editions/2027/theme/restore', ['name' => $versions[0]['name'], 'expectedHash' => $sha($themeFile)]);
check($status === 200 && ($body['restored'] ?? null) === $versions[0]['name'] && $sha($themeFile) === $versions[0]['hash'] && str_contains((string) file_get_contents($preview . '/2027/style.css'), '#100014')
    && count(glob($data . '/editions/2027/history/theme-*.json') ?: []) === 20, 'a version put back: the theme as it was, its pages written with it, the theme before kept: ' . $explain($status, substr($raw, 0, 300)));
$editionsNow = static fn (): array => array_column($get('/api/editions')[2]['editions'] ?? [], 'id');
$before = $editionsNow();
[$status] = $request('GET', '/api/editions/2027/theme/restore');
[$s2] = $post('/api/editions/2027/theme/history', ['label' => 'x', 'id' => 'x2']);
check($status === 405 && $s2 === 405 && $before !== [] && $editionsNow() === $before, 'read only by GET, put back only by POST (405 otherwise; no edition made): ' . json_encode([$status, $s2, $before, $editionsNow()]));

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

// The types' versions before (site-settings.md §6.2.4): listed, the newest first, and one put back as a save is.
[$status, $raw, $body] = $get('/api/editions/2027/types/history');
$versions = $body['versions'] ?? [];
check($status === 200 && count($versions) === 2 && array_key_exists('hash', $body) && $body['hash'] === null && array_column($versions, 'summary') === [[['id' => 'event', 'label' => '企画', 'fields' => 2]], [['id' => 'event', 'label' => '企画', 'fields' => 2]]]
    && array_filter(array_column($versions, 'current')) === [], 'an edition\'s types versions before, the newest first: ' . $explain($status, $raw));
foreach (['../types.json', '..%2Ftypes.json', 'history/' . ($versions[0]['name'] ?? ''), 'theme-20000101-000000.json'] as $name) {
    [$status, , $body] = $post('/api/editions/2027/types/restore', ['name' => $name, 'expectedHash' => null]);
    check($status === 400 && ($body['reason'] ?? null) === 'bad-request', 'a name not of a types version is refused: ' . $name);
}
[$status, , $body] = $post('/api/editions/2027/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => null]);
check($status === 404 && ($body['reason'] ?? null) === 'version-unknown', 'a version not kept: 404');
[$status, , $body] = $post('/api/editions/2027/types/restore', ['name' => $versions[0]['name'] ?? '', 'expectedHash' => str_repeat('a', 64)]);
check($status === 409 && ($body['reason'] ?? null) === 'types-changed' && !is_file($typesFile), 'read before another\'s change: refused');
// One of a type a plugin that is on has (put there by hand): not put back.
file_put_contents($data . '/editions/2027/history/types-20000101-000000.json', json_encode($clash, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $post('/api/editions/2027/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => null]);
check($status === 422 && ($body['reason'] ?? null) === 'types-invalid' && str_contains((string) ($body['message'] ?? ''), '出展の一覧') && !is_file($typesFile), 'a version with a plugin\'s type that is on is not put back');
unlink($data . '/editions/2027/history/types-20000101-000000.json');
[$status, , $body] = $post('/api/editions/2027/types/restore', ['name' => $versions[1]['name'] ?? '', 'expectedHash' => null, 'dryRun' => true]);
check($status === 200 && ($body['types'] ?? null) === $event(['a', 'b']) && ($body['affected'] ?? null) === [] && !is_file($typesFile), 'the look: the version\'s declaration, nothing written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(($body['collections'] ?? null) === [] && ($body['collectionsTotal'] ?? null) === 0 && ($body['rules'] ?? null) === [] && !array_key_exists('unchecked', $body), 'with no types now, the look of one bringing the type back finds no list made empty, and no rules: ' . json_encode($body, JSON_UNESCAPED_UNICODE));

[$status, $raw, $body] = $post('/api/editions/2027/types/restore', ['name' => $versions[0]['name'] ?? '', 'expectedHash' => null]);
check($status === 200 && ($body['restored'] ?? null) === $versions[0]['name'] && $sha($typesFile) === $versions[0]['hash'] && ($body['rewrote'] ?? 0) >= 1 && str_contains((string) file_get_contents($preview . '/2027/list.html'), '合成の合唱')
    && count(glob($data . '/editions/2027/history/types-*.json') ?: []) === 2, 'a version put back: the types as they were, the list written with its thing again: ' . $explain($status, substr($raw, 0, 300)));
// What else a version would change (site-settings.md §6.2.3, PR 3), put there by hand: one making a new
// item required leaves the things without it ("incomplete"); one without the type writes the list as an empty
// frame ("collections"). The edition has no rules.
$withPlace = $event(['a', 'b']);
$withPlace['types'][0]['fields'][] = ['name' => 'place', 'label' => '場所', 'type' => 'text', 'required' => true];
file_put_contents($data . '/editions/2027/history/types-20000102-000000.json', json_encode($withPlace, JSON_UNESCAPED_UNICODE));
file_put_contents($data . '/editions/2027/history/types-20000103-000000.json', json_encode(['version' => 1, 'types' => [['id' => 'other', 'label' => '別', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], JSON_UNESCAPED_UNICODE));
[$status, $raw, $body] = $post('/api/editions/2027/types/restore', ['name' => 'types-20000102-000000.json', 'expectedHash' => $sha($typesFile), 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === [['type' => 'event', 'label' => '企画', 'reason' => 'incomplete', 'items' => 2, 'ids' => ['data-event-x', 'data-event-y']]]
    && ($body['collections'] ?? null) === [] && ($body['rules'] ?? null) === [], 'the look of a version making an item required: the things left without it: ' . $explain($status, $raw));
[$status, $raw, $body] = $post('/api/editions/2027/types/restore', ['name' => 'types-20000103-000000.json', 'expectedHash' => $sha($typesFile), 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === [['type' => 'event', 'label' => '企画', 'reason' => 'removed', 'items' => 2, 'ids' => ['data-event-x', 'data-event-y']]]
    && ($body['collections'] ?? null) === [['id' => 'list', 'title' => '企画', 'type' => 'event', 'reason' => 'type']] && ($body['collectionsTotal'] ?? null) === 1 && ($body['rules'] ?? null) === [] && !array_key_exists('unchecked', $body),
    'the look of a version without the type: its things, and the list it would write as an empty frame: ' . $explain($status, $raw));
// The schedules cannot be counted (a table that is not as Schedules makes it): said so, not taken as none
// (the review of #312). A rules.json in the edition's folder is not looked at (an edition has no rules).
$edDb = new PDO('sqlite:' . $data . '/editions/2027/wge.sqlite');
$edDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$edHad = $edDb->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schedules'")->fetchColumn() !== false;
if ($edHad) {
    $edDb->exec('ALTER TABLE schedules RENAME TO schedules_kept');
}
$edDb->exec('CREATE TABLE schedules (page TEXT PRIMARY KEY)');
file_put_contents($data . '/editions/2027/rules.json', '{');
[$status, $raw, $body] = $post('/api/editions/2027/types/restore', ['name' => 'types-20000103-000000.json', 'expectedHash' => $sha($typesFile), 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === [['type' => 'event', 'label' => '企画', 'reason' => 'removed', 'items' => 2, 'ids' => ['data-event-x', 'data-event-y']]]
    && ($body['unchecked'] ?? null) === ['schedules'] && ($body['rules'] ?? null) === [], 'schedules that cannot be counted are said so; the edition\'s rules are not looked at: ' . $explain($status, $raw));
[$status, $raw, $body] = $post('/api/editions/2027/types', ['types' => json_decode((string) file_get_contents($data . '/editions/2027/history/types-20000103-000000.json'), true), 'expectedHash' => $sha($typesFile), 'dryRun' => true]);
check($status === 200 && ($body['unchecked'] ?? null) === ['schedules'], 'the save\'s look too: ' . $explain($status, $raw));
$edDb->exec('DROP TABLE schedules');
if ($edHad) {
    $edDb->exec('ALTER TABLE schedules_kept RENAME TO schedules');
}
$edDb = null;
unlink($data . '/editions/2027/rules.json');
unlink($data . '/editions/2027/history/types-20000102-000000.json');
unlink($data . '/editions/2027/history/types-20000103-000000.json');
// The forms' rules are looked at only where the site says it has them (SiteAdmin), and then FormRules must be
// there (the review of #312: not guessed from whether the class was loaded). This test loads no FormRules.
$thrown = static function (bool $rules) use ($tmp): ?string {
    try {
        new SiteFiles($tmp, static fn (): string => 'none', static fn (): PDO => new PDO('sqlite::memory:'), dirname(__DIR__) . '/source', static fn (): string => 'none', rules: $rules);
        return null;
    } catch (\Throwable $e) {
        return get_class($e);
    }
};
check(!class_exists(\WebGenEngine\Server\FormRules::class, false) && $thrown(false) === null && $thrown(true) === \LogicException::class, 'a site said to have rules without FormRules loaded is a mistake of the code: ' . json_encode([$thrown(false), $thrown(true)]));
unset($edDb, $edHad, $thrown);

$before = $editionsNow();
[$status] = $request('GET', '/api/editions/2027/types/restore');
[$s2] = $post('/api/editions/2027/types/history', ['label' => 'x', 'id' => 'x3']);
check($status === 405 && $s2 === 405 && $editionsNow() === $before, 'types read only by GET, put back only by POST (405 otherwise; no edition made)');
[$status] = $post('/api/editions/2027/types', ['types' => null, 'expectedHash' => $sha($typesFile)]);
check($status === 200 && !is_file($typesFile), 'and taken away again');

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
check(($body['hash'] ?? null) === hash('sha256', '{"name": 3}'), 'and the hash of the file as it is, so the screen can put it right');
[$status, $raw, $body] = $post('/api/editions/2027/settings', ['settings' => $new, 'expectedHash' => $body['hash'] ?? null]);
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
foreach (['settings' => ['settings' => ['name' => 'x', 'blogTitle' => 'y']], 'theme' => ['theme' => null, 'expectedHash' => null], 'types' => ['types' => null, 'expectedHash' => null],
    'theme/restore' => ['name' => 'theme-20000101-000000.json', 'expectedHash' => null], 'types/restore' => ['name' => 'types-20000101-000000.json', 'expectedHash' => null],
    'settings/restore' => ['name' => 'site-20000101-000000.json', 'expectedHash' => null]] as $what => $json) {
    [$status, , $body] = $post('/api/editions/old/' . $what, $json);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-past', "a past edition's {$what} are not written");
}
// A past edition's types versions are listed (only not put back: §6.2.4).
[$status, $raw, $body] = $get('/api/editions/old/types/history');
check($status === 200 && ($body['versions'] ?? null) === [], 'a past edition\'s types versions are listed: ' . $explain($status, $raw));
// And its settings' versions (§6.2.6): listed, only not put back.
[$status, $raw, $body] = $get('/api/editions/old/settings/history');
check($status === 200 && is_array($body['versions'] ?? null) && ($body['kept'] ?? null) === 20, 'a past edition\'s settings versions are listed: ' . $explain($status, $raw));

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
$reached('lock');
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
$reached('lock');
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
$reached('write');
$second = $send('/api/editions/next/theme', ['theme' => $t2, 'expectedHash' => null]);
// The second waits for the site's lock, before the point: guessed.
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
// With 20 versions kept already, the oldest stays when it stops (the review of #304: keep() pruned it before
// the file was written, and the one kept was taken back: one fewer, and the oldest put back was gone): a
// theme saved, types saved, and the oldest of the types put back.
$nextTheme = $data . '/editions/next/theme.json';
$nextTypes = $data . '/editions/next/types.json';
$shop = static fn (string $label): array => ['version' => 1, 'types' => [['id' => 'shop', 'label' => $label, 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]];
[$status] = $post('/api/editions/next/types', ['types' => $shop('店'), 'expectedHash' => $sha($nextTypes)]);
foreach (['theme' => json_encode($t1), 'types' => null] as $kind => $bytes) {
    // An hour apart and long ago (keep() takes its own second): the oldest is <kind>-20000101-000000.json.
    for ($i = 1, $n = 20 - count(glob($data . "/editions/next/history/{$kind}-*.json") ?: []); $i <= $n; $i++) {
        file_put_contents(sprintf('%s/editions/next/history/%s-200001%02d-000000.json', $data, $kind, $i), $bytes ?? json_encode($shop('店 ' . $i), JSON_UNESCAPED_UNICODE));
    }
}
$themeBefore = (string) file_get_contents($nextTheme);
$typesBefore = (string) file_get_contents($nextTypes);
file_put_contents($data . '/.test-fail-rebuild', '');
[$s1, , $b1] = $post('/api/editions/next/theme', ['theme' => $t2, 'expectedHash' => $sha($nextTheme)]);
[$s2, , $b2] = $post('/api/editions/next/types', ['types' => $shop('店 改'), 'expectedHash' => $sha($nextTypes)]);
[$s3, , $b3] = $post('/api/editions/next/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => $sha($nextTypes)]);
unlink($data . '/.test-fail-rebuild');
$kept = static fn (string $kind): array => array_map('basename', glob($data . "/editions/next/history/{$kind}-*.json") ?: []);
check($status === 200 && [$s1, $b1['reason'] ?? null, $b1['restored'] ?? null, $s2, $b2['reason'] ?? null, $b2['restored'] ?? null, $s3, $b3['reason'] ?? null, $b3['restored'] ?? null] === [500, 'storage', true, 500, 'storage', true, 500, 'storage', true]
    && file_get_contents($nextTheme) === $themeBefore && file_get_contents($nextTypes) === $typesBefore
    && count($kept('theme')) === 20 && in_array('theme-20000101-000000.json', $kept('theme'), true) && count($kept('types')) === 20 && in_array('types-20000101-000000.json', $kept('types'), true),
    'stopped with 20 versions kept: the files as they were, the 20 versions as they were, the oldest still there: ' . json_encode([$status, $s1, $s2, $s3, $b3['reason'] ?? null, count($kept('theme')), count($kept('types')), $kept('types')[0] ?? null]));
// Once it goes through, the oldest is pruned after (20 kept, the types before among them).
[$status, , $body] = $post('/api/editions/next/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => $sha($nextTypes)]);
$keptBytes = array_map(static fn (string $name): string => (string) file_get_contents($data . '/editions/next/history/' . $name), $kept('types'));
check($status === 200 && ($body['restored'] ?? null) === 'types-20000101-000000.json' && count($kept('types')) === 20 && !in_array('types-20000101-000000.json', $kept('types'), true) && in_array($typesBefore, $keptBytes, true),
    'put back once it goes through: the oldest pruned after, the types before kept: ' . json_encode([$status, $body['reason'] ?? null, $kept('types')]));
[$status] = $post('/api/editions/next/types', ['types' => null, 'expectedHash' => $sha($nextTypes)]);
check($status === 200 && !is_file($nextTypes), 'and the types taken away again');
unset($nextTheme, $nextTypes, $shop, $themeBefore, $typesBefore, $kept, $keptBytes);

// ------------------------------------------------- two made with one id at once

$hold('create');
$sock = $send('/api/editions', ['id' => 'race', 'label' => '先に来た']);
$reached('create');
$other = proc_open([PHP_BINARY, $entry, '--edition-create', 'race', '--label', 'あとに来た'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $otherPipes, null, $env);
// The command line waits for the lock of making one (Editions::create), before the point: guessed.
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

// ------------------------------------------------- made as a copy of another (editions.md §8)

/** Every file under $dir, by path, with its SHA-256. */
$snapshot = static function (string $dir): array {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $out[substr($file->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $file->getPathname());
    }
    ksort($out);
    return $out;
};
/** An edition's every row (its own tables) and every file of its data and of where it is written. */
$whole = static function (string $dataDir, string $siteDir) use ($snapshot): array {
    $pdo = new PDO('sqlite:' . $dataDir . '/wge.sqlite');
    $rows = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $all = $pdo->query('SELECT * FROM "' . $table . '"')->fetchAll(PDO::FETCH_ASSOC);
        $all = array_map(static fn (array $r): string => json_encode($r, JSON_UNESCAPED_UNICODE), $all);
        sort($all);
        $rows[$table] = $all;
    }
    $files = $snapshot($dataDir);
    unset($files['wge.sqlite'], $files['wge.sqlite-journal']);
    return ['rows' => $rows, 'data' => $files, 'site' => $snapshot($siteDir)];
};
/** The addresses of a written page that reach no file of the folder it is written in. */
$reach = static function (string $root, string $page): array {
    $html = (string) file_get_contents($root . '/' . $page);
    preg_match_all('#(?:href|src)="([^"]*)"#', $html, $m);
    $missing = [];
    foreach ($m[1] as $ref) {
        if ($ref === '' || preg_match('#^(?:[a-z]+:|//|\#)#i', $ref) === 1) {
            continue;
        }
        $path = preg_replace('/[?#].*$/', '', $ref);
        $dir = dirname($page) === '.' ? '' : dirname($page) . '/';
        $full = $root . '/' . $dir . $path;
        if (str_ends_with($path, '/') || $path === '' || is_dir($full)) {
            $full = rtrim($full, '/') . '/index.html';
        }
        if (!is_file($full)) {
            $missing[] = $ref;
        }
    }
    return $missing;
};
$ledger = static function () use ($get): array {
    [, , $list] = $get('/api/editions');
    return array_column($list['editions'] ?? [], 'state', 'id');
};

// The edition copied: a site in two languages with a blog, its look (a theme, types, a plugin with a
// type of its own that is on), a design, pictures, pages published and drafted, a translation, a
// page deleted, a translation whose original was deleted, the header and footer (and the English
// header), a post, things of three types (one deleted), a schedule and a request to publish.
[$status, $raw] = $post('/api/editions', ['id' => 'src', 'label' => '写し元', 'site' => ['name' => '合成の祭 写し元']]);
check($status === 200, 'an edition to copy: ' . $explain($status, $raw));
$srcData = $data . '/editions/src';
$srcSite = $preview . '/src';
$srcTheme = $defaultTheme;
$srcTheme['color']['primary'] = '#3a5f8a';
[$s1] = $post('/api/editions/src/theme', ['theme' => $srcTheme, 'expectedHash' => null]);
$srcTypes = ['version' => 1, 'types' => [
    ['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text'], ['name' => 'photo', 'label' => '写真', 'type' => 'image'], ['name' => 'place', 'label' => '場所', 'type' => 'ref', 'to' => 'room'], ['name' => 'link', 'label' => '案内', 'type' => 'url']]],
    ['id' => 'room', 'label' => '部屋', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]],
]];
[$s2] = $post('/api/editions/src/types', ['types' => $srcTypes, 'expectedHash' => null]);
mkdir($srcData . '/plugins/stalls', 0775, true);
file_put_contents($srcData . '/plugins/stalls/plugin.json', json_encode(['version' => 1, 'id' => 'stalls', 'name' => '出展の一覧', 'permissions' => ['data-types'], 'types' => [['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], JSON_UNESCAPED_UNICODE));
[$s3] = $post('/e/src/api/plugins/stalls/enable', ['permissions' => ['data-types']]);
[$s4] = $post('/e/src/api/design/draft', ['design' => ['fonts' => ['heading' => 'zen-maru-gothic']], 'baseRevision' => 0]);
[$s5] = $post('/e/src/api/design/publish', ['revision' => 1]);
check([$s1, $s2, $s3, $s4, $s5] === [200, 200, 200, 200, 200], 'its theme, types, plugin and design: ' . json_encode([$s1, $s2, $s3, $s4, $s5]));
$pictures = [];
foreach (['a' => $png, 'b' => $png . "\0b", 'c' => $png . "\0c"] as $k => $bytes) {
    [, , $m] = $post('/e/src/api/media', ['data' => base64_encode($bytes)]);
    $pictures[$k] = substr($m['src'] ?? '', strlen('../media/'));
}
check(count(array_filter($pictures, static fn (string $p): bool => is_file($srcSite . '/media/' . $p))) === 3, 'three pictures of it, one used by a page, one by a thing, one by nothing');
$srcTop = "<Section>\n  <Heading level=\"1\">写し元</Heading>\n  <Text><Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/\">ブログ</Link>・<Link href=\"/list.html\">企画</Link></Text>\n  <Image src=\"../media/{$pictures['a']}\" alt=\"会場\" />\n</Section>\n";
$infoLive = "<Section>\n  <Heading level=\"1\">案内（公開中）</Heading>\n  <Text><Link href=\"/\">トップ</Link></Text>\n</Section>\n";
$made = [
    $publish('/e/src', 'top', $srcTop, ['title' => 'トップ', 'path' => 'index.html']),
    $publish('/e/src', 'info', $infoLive, ['title' => '案内', 'path' => 'info/a.html']),
    // Its id before its original's ("en-info" < "info"): the copy makes every page before tying a translation to its original.
    $publish('/e/src', 'en-info', "<Section>\n  <Heading level=\"1\">Guide</Heading>\n  <Text><Link href=\"/\">Top</Link></Text>\n</Section>\n", ['title' => 'Guide', 'path' => 'en/info/a.html', 'lang' => 'en', 'of' => 'info']),
    $publish('/e/src', 'list', "<Section>\n  <Collection type=\"event\" />\n</Section>\n", ['title' => '企画', 'path' => 'list.html']),
    $publish('/e/src', 'part-header', "<Nav current=\"auto\">\n  <NavLink href=\"/\">トップ</NavLink>\n  <NavLink href=\"/info/a.html\">案内</NavLink>\n  <NavLink href=\"/list.html\">企画</NavLink>\n</Nav>\n", null),
    $publish('/e/src', 'part-footer', "<Text>合成の祭 運営</Text>\n", null),
    $publish('/e/src', 'part-header-en', "<Nav current=\"auto\">\n  <NavLink href=\"/en/info/a.html\">Guide</NavLink>\n</Nav>\n", null),
    $publish('/e/src', 'news', "<Text>お知らせ</Text>\n", ['title' => 'お知らせ', 'date' => '2026-12-05']),
];
[$sd] = $post('/e/src/api/pages/info/draft', ['source' => "<Section>\n  <Heading level=\"1\">案内（書きかけ）</Heading>\n</Section>\n", 'baseRevision' => 0]);
[$s6] = $post('/e/src/api/pages/draftonly/load', ['initialSource' => "<Text>まだ下書き</Text>\n", 'meta' => ['title' => '下書きだけ', 'path' => 'draft.html']]);
[$s6b] = $post('/e/src/api/pages/draftonly/meta', ['title' => '下書きだけ', 'path' => 'draft.html', 'seoTitle' => '下書きだけ | 合成の祭', 'noindex' => true]);
$s6 = $s6 === 200 && $s6b === 200 ? 200 : [$s6, $s6b];
[$s7] = $post('/e/src/api/pages/old/load', ['initialSource' => "<Text>古い</Text>\n", 'meta' => ['title' => '古い', 'path' => 'old.html']]);
[$s8] = $post('/e/src/api/pages/old/delete', []);
[$s9] = $post('/e/src/api/pages/gone/load', ['initialSource' => "<Text>消す</Text>\n", 'meta' => ['title' => '消すページ', 'path' => 'gone.html']]);
[$s10] = $post('/e/src/api/pages/gone-en/load', ['initialSource' => "<Text>Gone</Text>\n", 'meta' => ['title' => 'Gone', 'path' => 'en/gone.html', 'lang' => 'en', 'of' => 'gone']]);
[$s11] = $post('/e/src/api/pages/gone/delete', []);
check(!in_array(false, $made, true) && [$sd, $s6, $s7, $s8, $s9, $s10, $s11] === [200, 200, 200, 200, 200, 200, 200], 'its pages, parts and post: ' . json_encode([$made, $sd, $s6, $s7, $s8, $s9, $s10, $s11]));
$things = [
    'data-event-x' => ['name' => '合成の合唱', 'photo' => '../media/' . $pictures['b'], 'place' => 'r1', 'link' => '/info/a.html'],
    'data-event-y' => ['name' => '合成の劇'],
    'data-event-z' => ['name' => '消した企画'],
    'data-room-r1' => ['name' => '合成ホール'],
    'data-stall-s' => ['name' => '合成の店'],
];
$ok = true;
foreach ($things as $id => $fields) {
    [$s] = $post('/e/src/api/pages/' . $id . '/load', ['initialSource' => $entryOf($fields), 'create' => true]);
    $ok = $ok && $s === 200;
}
foreach (['data-event-x', 'data-room-r1'] as $id) {
    [$s] = $post('/e/src/api/pages/' . $id . '/publish', ['revision' => 0]);
    $ok = $ok && $s === 200;
}
[$s] = $post('/e/src/api/pages/data-event-z/delete', []);
$at = (new DateTimeImmutable('+30 days', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d\TH:i');
[$s12, $raw12] = $post('/e/src/api/pages/draftonly/schedule', ['revision' => 0, 'at' => $at]);
[$s13, $raw13] = $post('/e/src/api/pages/draftonly/request', ['revision' => 0, 'note' => '見てください']);
check($ok && $s === 200 && $s12 === 200 && $s13 === 200, 'its things, a schedule and a request: ' . $raw12 . $raw13);
check(str_contains((string) file_get_contents($srcSite . '/list.html'), '合成の合唱'), 'its list shows its thing');

$srcBefore = $whole($srcData, $srcSite);
$rootBefore = $snapshot($root);
$ledgerBefore = $ledger();
$nothingMade = static function (string $id) use ($data, $preview, $ledger, &$ledgerBefore): bool {
    return !file_exists($data . '/editions/' . $id) && !file_exists($preview . '/' . $id) && $ledger() === $ledgerBefore;
};

// What would be copied: the defaults (pages, parts, look, design; no things).
[$status, $raw, $body] = $post('/api/editions', ['copy' => ['from' => 'src'], 'dryRun' => true]);
$plan = $body['plan'] ?? [];
check($status === 200 && ($body['dryRun'] ?? null) === true, 'a look at what would be copied, without an id nor a name tag: ' . $explain($status, $raw));
check([$plan['from'] ?? null, $plan['pages'] ?? null, $plan['translations'] ?? null, $plan['parts'] ?? null, $plan['posts'] ?? null] === ['src', 5, 1, 3, 1], 'by default: the pages (the translation among them), the three parts; the post is left: ' . json_encode($plan, JSON_UNESCAPED_UNICODE));
check(($plan['entries'] ?? null) === [['type' => 'event', 'label' => '企画', 'items' => 2, 'copied' => false], ['type' => 'room', 'label' => '部屋', 'items' => 1, 'copied' => false], ['type' => 'stall', 'label' => '出展', 'items' => 1, 'copied' => false]], 'every type of it with its things (the deleted one not counted), none copied by default');
check([$plan['media'] ?? null, $plan['mediaMissing'] ?? null] === [1, 0], 'the picture the pages use (not the thing\'s, nor the one nothing uses)');
check(($plan['look'] ?? null) === ['theme.json', 'types.json', 'plugins/'] && ($plan['design'] ?? null) === true && ($plan['plugins'] ?? null) === [['id' => 'stalls', 'name' => '出展の一覧']], 'its look and design; the plugin that is on is named, to be turned on again');
check(($plan['skipped'] ?? null) === [['id' => 'gone-en', 'reason' => 'original']] && ($plan['links'] ?? null) === ['count' => 0, 'sample' => []], 'the translation whose original was deleted is left; every link reaches what is copied');
[$status, , $body] = $post('/api/editions', ['copy' => ['from' => 'src', 'entries' => ['event']], 'dryRun' => true]);
$plan = $body['plan'] ?? [];
check($status === 200 && ($plan['media'] ?? null) === 2 && ($plan['entries'][0]['copied'] ?? null) === true && ($plan['links'] ?? null) === ['count' => 1, 'sample' => [['from' => 'data-event-x', 'to' => 'data-room-r1']]], 'with the things of a type: their pictures too, and a thing pointing to one not copied is said: ' . json_encode($plan, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $post('/api/editions', ['copy' => ['from' => 'src', 'pages' => false, 'look' => false, 'design' => false], 'dryRun' => true]);
$plan = $body['plan'] ?? [];
check($status === 200 && [$plan['pages'], $plan['parts'], $plan['look'], $plan['design'], $plan['plugins'], $plan['links']['count']] === [0, 3, [], false, [], 4] && in_array(['from' => 'part-header', 'to' => '/list.html'], $plan['links']['sample'], true), 'the parts alone: their links to the pages not copied are counted: ' . json_encode($plan, JSON_UNESCAPED_UNICODE));
check($whole($srcData, $srcSite) === $srcBefore && $ledger() === $ledgerBefore, 'a look changes nothing');

// Refused, and nothing made.
$copyRefused = static function (array $input) use ($post): array {
    [$status, , $body] = $post('/api/editions', ['id' => 'cpx', 'label' => '断られる'] + $input);
    return [$status, $body['reason'] ?? null, $body['key'] ?? null];
};
check($copyRefused(['copy' => ['from' => 'src', 'what' => true]]) === [422, 'edition-copy', 'copy.what'], 'something not known in copy is refused');
check($copyRefused(['copy' => ['from' => 'src', 'pages' => 'yes']]) === [422, 'edition-copy', 'copy.pages'], 'what to copy is true or false');
check($copyRefused(['copy' => ['pages' => true]]) === [422, 'edition-copy', 'copy.from'], 'the edition copied is named');
check($copyRefused(['copy' => ['from' => 'nope']]) === [404, 'edition-unknown', 'copy.from'], 'one that is not there');
check($copyRefused(['copy' => ['from' => 'src', 'look' => false, 'entries' => ['event']]]) === [422, 'edition-copy', 'copy.entries'], 'things without the types they are of');
check($copyRefused(['copy' => ['from' => 'src', 'entries' => ['nope']]]) === [422, 'edition-copy', 'copy.entries'], 'things of a type it does not have');
check($copyRefused(['copy' => ['from' => 'src', 'entries' => 'event']]) === [422, 'edition-copy', 'copy.entries'], 'the types are a list');
check($copyRefused(['copy' => ['from' => 'src'], 'filesFrom' => 'src']) === [422, 'edition-copy', 'filesFrom'], 'filesFrom and copy together');
check($copyRefused(['copy' => ['from' => 'src'], 'site' => ['blogTitle' => '']]) === [422, 'edition-copy', 'site'], 'another kind of site (no blog): its pages would be read otherwise');
check($copyRefused(['copy' => ['from' => 'src'], 'site' => ['langs' => '']]) === [422, 'edition-copy', 'site'], 'another kind of site (one language)');
check($copyRefused(['dryRun' => true]) === [422, 'edition-copy', 'dryRun'], 'a look needs copy');
check($copyRefused(['copy' => ['from' => 'src'], 'dryRun' => 'yes'])[0] === 400, 'dryRun is true or false');
check($copyRefused(['copy' => ['from' => 'src'], 'site' => ['name' => '合成の祭 写し元 2']])[0] === 200 && is_file($data . '/editions/cpx/wge.sqlite'), 'the settings given over the copied one\'s, of the same kind, are taken');
[, , $cpxSettings] = $get('/api/editions/cpx/settings');
check(($cpxSettings['settings']['name'] ?? null) === '合成の祭 写し元 2' && ($cpxSettings['settings']['nameEn'] ?? null) === 'Synthetic fest' && ($cpxSettings['settings']['langs'] ?? null) === 'ja,en', 'a copy\'s settings start from the edition copied: ' . json_encode($cpxSettings, JSON_UNESCAPED_UNICODE));
$ledgerBefore = $ledger();
check($nothingMade('cpy'), 'nothing else was made');

// Made as a copy, with the things of two types (one a plugin's).
[$status, $raw, $body] = $post('/api/editions', ['id' => 'cp1', 'label' => '写した版', 'copy' => ['from' => 'src', 'entries' => ['event', 'stall']]]);
$copied = $body['copied'] ?? [];
check($status === 200 && ($body['edition']['state'] ?? null) === 'preparing' && [$copied['pages'] ?? null, $copied['parts'] ?? null, $copied['media'] ?? null] === [5, 3, 2], 'it is made, saying what was copied: ' . $explain($status, $raw));
[, , $cpSettings] = $get('/api/editions/cp1/settings');
check(($cpSettings['settings']['name'] ?? null) === '合成の祭 写し元', 'its settings are those of the edition copied (not the live one\'s)');
check($whole($srcData, $srcSite) === $srcBefore, 'the edition copied is the same, row for row and byte for byte');
check($snapshot($root) === $rootBefore, 'and so is the live site');
$cpData = $data . '/editions/cp1';
$cpSite = $preview . '/cp1';
[$status, , $pages] = $get('/e/cp1/api/pages');
$ids = static fn (array $list): array => array_values(array_map(static fn (array $p): string => $p['id'], $list));
$sitePages = $ids($pages['sitePages'] ?? []);
sort($sitePages);
check($status === 200 && $sitePages === ['draftonly', 'en-info', 'info', 'list', 'top'] && ($pages['pages'] ?? null) === [], 'its pages are the pages copied, and no post: ' . json_encode($pages, JSON_UNESCAPED_UNICODE));
check(array_filter($pages['sitePages'] ?? [], static fn (array $p): bool => $p['published'] !== false || $p['livePath'] !== null) === [], 'each a draft, on the site nowhere yet');
$paths = array_column($pages['sitePages'] ?? [], 'path', 'id');
ksort($paths);
check($paths === ['draftonly' => 'draft.html', 'en-info' => 'en/info/a.html', 'info' => 'info/a.html', 'list' => 'list.html', 'top' => 'index.html'] && (array_column($pages['sitePages'] ?? [], 'of', 'id')['en-info'] ?? null) === 'info', 'at the same addresses, the translation with its original: ' . json_encode($paths));
$parts = $ids(array_filter($pages['parts'] ?? [], static fn (array $p): bool => $p['loaded'] === true));
sort($parts);
check($parts === ['part-footer', 'part-header', 'part-header-en'], 'its header and footer, the English header too: ' . json_encode($pages['parts'] ?? null));
$entryIds = $ids($pages['entries'] ?? []);
sort($entryIds);
check($entryIds === ['data-event-x', 'data-event-y'], 'its things of the type declared; the deleted one is not copied, those of the plugin wait for it: ' . json_encode($pages['entries'] ?? null, JSON_UNESCAPED_UNICODE));
[$status, , $loaded] = $post('/e/cp1/api/pages/info/load', ['initialSource' => '']);
check($status === 200 && ($loaded['draft']['source'] ?? null) === $infoLive && ($loaded['draft']['revision'] ?? null) === 0 && array_key_exists('published', $loaded) && $loaded['published'] === null, 'a page published there: the version published, as the draft (not the draft written since)');
[, , $loaded] = $post('/e/cp1/api/pages/draftonly/load', ['initialSource' => '']);
check(($loaded['draft']['source'] ?? null) === "<Text>まだ下書き</Text>\n", 'a page never published: its draft');
// Its title for search results and "not shown in search engines" (wp-import.md §12.9) go with it.
check(($loaded['meta']['seoTitle'] ?? null) === '下書きだけ | 合成の祭' && ($loaded['meta']['noindex'] ?? null) === true, 'a page\'s title for search results and noindex are copied: ' . json_encode($loaded['meta'] ?? null, JSON_UNESCAPED_UNICODE));
[, , $versions] = $get('/e/cp1/api/pages/info/versions');
check(($versions['versions'] ?? null) === [], 'no history comes with it');
[, , $deleted] = $get('/e/cp1/api/deleted-pages');
check(($deleted['sitePages'] ?? null) === [] && ($deleted['entries'] ?? null) === [], 'nor what was deleted');
$cpDb = new PDO('sqlite:' . $cpData . '/wge.sqlite');
$tables = $cpDb->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
check(!in_array('schedules', $tables, true) && !in_array('review_requests', $tables, true) && (int) $cpDb->query('SELECT COUNT(*) FROM versions')->fetchColumn() === 0 && (int) $cpDb->query('SELECT COUNT(*) FROM site_files')->fetchColumn() === 0, 'nor its schedules, its requests, its versions or the files it wrote');
check((int) $cpDb->query("SELECT COUNT(*) FROM pages WHERE id IN ('news', 'old', 'gone', 'gone-en', 'data-event-z', 'data-room-r1')")->fetchColumn() === 0 && (int) $cpDb->query("SELECT COUNT(*) FROM pages WHERE id = 'data-stall-s'")->fetchColumn() === 1, 'the post, the deleted pages and the things of a type not chosen are not there; the plugin\'s thing is');
foreach (['theme.json', 'types.json', 'plugins/stalls/plugin.json'] as $file) {
    check($sha($cpData . '/' . $file) === $sha($srcData . '/' . $file), "its look: {$file} copied");
}
[, , $plugins] = $get('/e/cp1/api/plugins');
check(($plugins['plugins'][0]['state'] ?? null) !== 'on', 'the plugin is not on: an admin turns it on there');
[, , $design] = $get('/e/cp1/api/design');
check(($design['live']['n'] ?? null) === 1 && ($design['live']['design']['fonts']['heading'] ?? null) === 'zen-maru-gothic' && ($design['history'] ?? null) !== null && count($design['history']) === 1, 'its design: the one published there, as its first version: ' . json_encode($design['live'] ?? null, JSON_UNESCAPED_UNICODE));
$expected = ['media/' . $pictures['a'] => $sha($srcSite . '/media/' . $pictures['a']), 'media/' . $pictures['b'] => $sha($srcSite . '/media/' . $pictures['b'])];
ksort($expected);
check($snapshot($cpSite) === $expected, 'where it is written: the two pictures used, and nothing else yet' . ($crossDevice ? ' (copied across file systems)' : '') . ': ' . json_encode(array_keys($snapshot($cpSite))));
[$status] = $get('/e/cp1/media/' . $pictures['a']);
check($status === 200, 'its editor shows the picture');

// Published there, every link of every page reaches a file of its own folder.
$ok = true;
foreach (['part-header', 'part-footer', 'part-header-en', 'top', 'info', 'en-info', 'draftonly', 'list', 'data-event-x', 'data-event-y'] as $id) {
    [$s, $r] = $post('/e/cp1/api/pages/' . $id . '/publish', ['revision' => 0]);
    if ($s !== 200) {
        $ok = false;
        fwrite(STDERR, "publish {$id}: {$r}\n");
    }
}
check($ok, 'every page copied is published there as it is');
foreach (['index.html', 'info/a.html', 'en/info/a.html', 'draft.html', 'list.html'] as $page) {
    $missing = is_file($cpSite . '/' . $page) ? $reach($cpSite, $page) : ['(not written)'];
    check($missing === [], "every address in {$page} reaches a file of the copy's folder" . ($missing === [] ? '' : ': ' . implode(' ', $missing)));
}
check(str_contains((string) file_get_contents($cpSite . '/list.html'), '合成の合唱') && str_contains((string) file_get_contents($cpSite . '/style.css'), '#3a5f8a'), 'its list shows the thing copied, with the theme copied');
[$status] = $post('/e/cp1/api/plugins/stalls/enable', ['permissions' => ['data-types']]);
[, , $pages] = $get('/e/cp1/api/pages');
check($status === 200 && in_array('data-stall-s', $ids($pages['entries'] ?? []), true), 'the plugin turned on there: its thing copied shows');
check($whole($srcData, $srcSite) === $srcBefore && $snapshot($root) === $rootBefore, 'the edition copied and the live site are still the same');

// The parts alone, without the look: a header pointing to pages not there.
[$status, $raw, $body] = $post('/api/editions', ['id' => 'cp2', 'label' => '共通の部分だけ', 'copy' => ['from' => 'src', 'pages' => false, 'look' => false, 'design' => false]]);
[, , $pages] = $get('/e/cp2/api/pages');
check($status === 200 && ($pages['sitePages'] ?? null) === [] && count(array_filter($pages['parts'] ?? [], static fn (array $p): bool => $p['loaded'] === true)) === 3 && !is_file($data . '/editions/cp2/theme.json') && !is_dir($data . '/editions/cp2/plugins') && ($body['copied']['links']['count'] ?? null) === 4, 'the parts alone: no page, no look, the links to the pages said: ' . json_encode([$status, $pages['sitePages'] ?? null, count($pages['parts'] ?? []), $body['copied'] ?? $body], JSON_UNESCAPED_UNICODE));
[, , $design] = $get('/e/cp2/api/design');
check(is_array($design) && array_key_exists('live', $design) && $design['live'] === null, 'no design');

// The pages alone, without the look: a list of a type the new edition does not have.
[$status] = $post('/api/editions', ['id' => 'cp5', 'label' => 'ページだけ', 'copy' => ['from' => 'src', 'parts' => false, 'look' => false, 'design' => false]]);
[$s1, $r1] = $post('/e/cp5/api/pages/list/publish', ['revision' => 0]);
$listHtml = (string) @file_get_contents($preview . '/cp5/list.html');
check($status === 200 && $s1 === 200 && $listHtml !== '' && !str_contains($listHtml, '合成の合唱'), 'a page listing a type the edition does not have is published, its list empty: ' . $r1 . ' ' . substr($listHtml, (int) strpos($listHtml, '<main'), 400));

// Stopped in the middle: nothing is left, the ledger is as it was.
$ledgerBefore = $ledger();
file_put_contents($data . '/.test-fail-copy', '');
[$status, , $body] = $post('/api/editions', ['id' => 'cp3', 'label' => '止まる', 'copy' => ['from' => 'src', 'entries' => ['event']]]);
check($status === 500 && ($body['reason'] ?? null) === 'storage' && $nothingMade('cp3'), 'a copy stopped after its pictures: 500, and nothing of it is left: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
// Where it is written was there before (WGE_PREVIEW_DIR): only what the copy wrote is taken away.
mkdir($preview . '/cp4', 0775, true);
file_put_contents($preview . '/cp4/keep.txt', 'the operator\'s');
[$status] = $post('/api/editions', ['id' => 'cp4', 'label' => '止まる', 'copy' => ['from' => 'src', 'entries' => ['event']]]);
check($status === 500 && $snapshot($preview . '/cp4') === ['keep.txt' => hash('sha256', 'the operator\'s')] && !file_exists($data . '/editions/cp4') && $ledger() === $ledgerBefore, 'a folder there before keeps what it had, and only that');
unlink($data . '/.test-fail-copy');
$rm($preview . '/cp4');
check($whole($srcData, $srcSite) === $srcBefore, 'the edition copied is still the same');
[$code, , $err] = $cli(['--edition-create', 'cp3', '--label', 'x', '--copy-from', 'src', '--copy-items', 'pages,wings']);
check($code === 1 && str_contains($err, '--copy-items') && $nothingMade('cp3'), 'the command line refuses what it does not know');

// Two copies at once: the second waits for the first; meanwhile the server's lock is held, shared.
$hold('create');
$sock = $send('/api/editions', ['id' => 'cpa', 'label' => '先に来た写し', 'copy' => ['from' => 'src']]);
// A copy gets to the point under the lock (Editions::create): held there, the lock is.
$reached('create');
[$status, , $body] = $post('/api/editions/cp2/remove', ['confirm' => 'cp2']);
check($status === 409 && ($body['reason'] ?? null) === 'busy', 'while a copy is made, nothing takes an edition off (nor switches): busy');
$other = proc_open([PHP_BINARY, $entry, '--edition-create', 'cpb', '--label', 'あとに来た写し', '--copy-from', 'src', '--copy-items', 'pages'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $otherPipes, null, $env);
usleep(700_000);
$waiting = proc_get_status($other)['running'];
$release('create');
[$status, $body] = $answer($sock);
$otherOut = stream_get_contents($otherPipes[1]);
$otherErr = stream_get_contents($otherPipes[2]);
fclose($otherPipes[1]);
fclose($otherPipes[2]);
$otherCode = proc_close($other);
check($waiting && $status === 200 && $otherCode === 0 && str_contains((string) $otherOut, '"pages": 5'), 'two copies at once: the second waits for the first, and both are made: ' . json_encode($body) . ' ' . $otherErr);
check(is_file($data . '/editions/cpb/wge.sqlite') && !is_file($data . '/editions/cpb/theme.json') && is_file($data . '/editions/cpa/theme.json'), 'each as it asked (the second: the pages alone)');
check($whole($srcData, $srcSite) === $srcBefore, 'the edition copied is still the same');

$audit = (string) file_get_contents($data . '/audit.jsonl');
check(str_contains($audit, '"path":"/api/editions/2027/theme"') && str_contains($audit, '"path":"/api/editions/2027/remove"') && str_contains($audit, '"path":"/api/editions/2027/settings"') && str_contains($audit, '"path":"/api/editions/2027/types"'), 'who changed what is kept for these ways too');

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (editions admin): {$passes} passed, {$failures} failed" . ($crossDevice ? '' : ' (no other file system for the copy across)') . "\n");
exit($failures === 0 ? 0 : 1);
