<?php
// Tests for how each edition is shown (docs/design/editions.md §5.1, §5.2: public, noindex, private,
// and the live one stopped) and the way of viewing a private one with the front's ticket
// (server.md §6.5). The entry behind a front (trusted-front.php) runs with PHP's built-in server and
// is called as a front calls it, with svc-auth signatures, and as a browser calls the way of viewing,
// on its own origin. Where /dev/shm is another file system than the temporary folder, the editions
// being prepared are written there (WGE_PREVIEW_DIR), so the pictures cross file systems.
// Run: php packages/server/test-edition-visibility.php

declare(strict_types=1);

require __DIR__ . '/SvcAuth.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/PrivateView.php';

use WebGenEngine\Server\Editions;
use WebGenEngine\Server\PrivateView;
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

// ------------------------------------------------- the ticket's form, as a front makes it (fixtures/view-ticket.json)

$fx = json_decode((string) file_get_contents(__DIR__ . '/fixtures/view-ticket.json'), true, 16, JSON_THROW_ON_ERROR);
$fxKey = (string) hex2bin($fx['keyHex']);
check(PrivateView::ticket($fxKey, $fx['client'], $fx['edition'], $fx['created'], $fx['origin'], $fx['exp'], $fx['actor'], $fx['nonce']) === $fx['ticket'], 'the ticket made as the fixture says (payload, then the HMAC over wge-view/v1, the client and the payload)');
check(explode('.', $fx['ticket'])[0] === $fx['payload'] && hash_hmac('sha256', $fx['signed'], $fxKey) === explode('.', $fx['ticket'])[1] && $fx['signed'] === "wge-view/v1\n" . $fx['client'] . "\n" . $fx['payload'], 'the fixture\'s parts agree');
$memory = new PDO('sqlite::memory:');
$fxView = new PrivateView(new Editions($memory, sys_get_temp_dir(), sys_get_temp_dir(), null), $fxKey, $fx['client'], $memory, $fx['origin'], null, static fn (): int => $fx['now']);
$fxOther = new PrivateView(new Editions($memory, sys_get_temp_dir(), sys_get_temp_dir(), null), $fxKey, $fx['client'], new PDO('sqlite::memory:'), 'https://other.example.org', null, static fn (): int => $fx['now']);
check($fxOther->take($fx['edition'], $fx['created'], $fx['ticket']) === null, 'not on another origin');
check($fxView->take($fx['edition'], $fx['created'] + 1, $fx['ticket']) === null, 'nor for the edition made at another time');
check($fxView->take($fx['edition'], $fx['created'], $fx['ticket']) === $fx['actor'], 'a ticket of the fixture is taken at its time, and says who');
check($fxView->take($fx['edition'], $fx['created'], $fx['ticket']) === null, 'once only');
check(PrivateView::hostOf('https://Preview.Example.org:443/2027/') === 'preview.example.org' && PrivateView::hostOf('http://example.org:8443/') === 'example.org:8443' && PrivateView::hostOf('http://a.example') === PrivateView::hostOf('https://a.example') && PrivateView::hostOf('http://a.example:80') === 'a.example', 'an address\'s host (the scheme left out, a scheme\'s own port left out)');
$late = new PrivateView(new Editions($memory, sys_get_temp_dir(), sys_get_temp_dir(), null), $fxKey, $fx['client'], new PDO('sqlite::memory:'), 'https://view.example.org', null, static fn (): int => $fx['exp']);
check($late->take($fx['edition'], $fx['created'], $fx['ticket']) === null, 'not when it has ended');
check(!PrivateView::validOrigin('http://view.example.org') && !PrivateView::validOrigin('https://view.example.org/x') && PrivateView::validOrigin('https://view.example.org:8443'), 'the origin is https, a host and a port at most');

// ------------------------------------------------- the server and the command line

$entry = __DIR__ . '/trusted-front.php';
$tmp = sys_get_temp_dir() . '/wge-visibility-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$root = $tmp . '/site';
mkdir($data, 0775, true);
mkdir($root, 0775, true);
$shm = '/dev/shm';
$crossDevice = is_dir($shm) && is_writable($shm) && @stat($shm)['dev'] !== @stat($tmp)['dev'];
$previewBase = $crossDevice ? $shm . '/wge-visibility-' . bin2hex(random_bytes(4)) : $tmp . '/preview-base';
$preview = $previewBase . '/preview';
mkdir($preview, 0775, true);
$key = random_bytes(32);
file_put_contents($tmp . '/key', bin2hex($key));
$client = 'front-test';
$viewHost = 'view.fest.example';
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
    'WGE_VIEW_ORIGIN' => 'https://' . $viewHost,
    'WGE_BACKUPS' => '0',
    'PHP_CLI_SERVER_WORKERS' => '2',
    'WGE_TEST_ADMIN' => '1',
    'PATH' => (string) getenv('PATH'),
];

$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $n) {
        if ($n !== '.' && $n !== '..') {
            is_dir("{$dir}/{$n}") && !is_link("{$dir}/{$n}") ? $rm("{$dir}/{$n}") : @unlink("{$dir}/{$n}");
        }
    }
    @rmdir($dir);
};
$servers = [];
/** Starts the entry with PHP's built-in server; its port. */
$start = static function (array $env) use ($entry, $tmp, &$servers): int {
    for ($try = 0; $try < 20; $try++) {
        $port = random_int(20000, 45000);
        // As the image runs it (Dockerfile): errors to the log only, without the arguments' values.
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'zend.exception_ignore_args=1', '-S', '127.0.0.1:' . $port, $entry], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, null, $env);
        for ($i = 0; $i < 50; $i++) {
            usleep(100_000);
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($sock !== false) {
                fclose($sock);
                if (proc_get_status($proc)['running']) {
                    $servers[] = $proc;
                    return $port;
                }
            }
        }
        proc_terminate($proc);
    }
    fwrite(STDERR, "cannot start PHP's built-in server\n");
    exit(1);
};
register_shutdown_function(static function () use (&$servers, $tmp, $previewBase, $rm): void {
    foreach ($servers as $s) {
        proc_terminate($s);
    }
    $rm($tmp);
    $rm($previewBase);
});
$port = $start($env);

/** A request as a front sends it (signed). @return array{0: int, 1: string, 2: array<string, mixed>|null} */
$request = static function (string $method, string $path, ?array $json = null, ?int $at = null, bool $bare = false) use ($key, $client, &$port): array {
    $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $headers = [
        'x-svc-client' => $client,
        'x-svc-timestamp' => $ts,
        'x-svc-nonce' => $nonce,
        'x-svc-actor' => 'tester',
        'x-svc-signature' => SvcAuth::sign($key, $client, $method, $path, $ts, $nonce, 'tester', $body),
    ];
    if ($method === 'POST' && !$bare) {
        $headers += ['content-type' => 'application/json', 'x-wge-request' => '1'];
    }
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 60]]);
    $out = @file_get_contents('http://127.0.0.1:' . ($at ?? $port) . $path, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        }
    }
    $out = $out === false ? '' : $out;
    $decoded = json_decode($out, true);
    // The server changed files: what this process found of them before is forgotten.
    clearstatcache();
    return [$status, $out, is_array($decoded) ? $decoded : null];
};
$post = static fn (string $path, array $json): array => $request('POST', $path, $json);
$get = static fn (string $path): array => $request('GET', $path);
/** A request as a browser sends it, raw. @return array{0: int, 1: array<string, list<string>>, 2: string} */
$browse = static function (string $method, string $path, array $headers = [], ?int $at = null) use (&$port, $viewHost): array {
    $sock = fsockopen('127.0.0.1', $at ?? $port, $errno, $errstr, 5);
    $lines = ["{$method} {$path} HTTP/1.1", 'Host: ' . ($headers['host'] ?? $viewHost), 'Connection: close'];
    unset($headers['host']);
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    fwrite($sock, implode("\r\n", $lines) . "\r\n\r\n");
    stream_set_timeout($sock, 30);
    $raw = (string) stream_get_contents($sock);
    fclose($sock);
    clearstatcache();
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    $status = preg_match('#^HTTP/\S+ (\d{3})#', $head, $m) === 1 ? (int) $m[1] : 0;
    $out = [];
    foreach (array_slice(explode("\r\n", $head), 1) as $line) {
        [$n, $v] = array_pad(explode(':', $line, 2), 2, '');
        $out[strtolower(trim($n))][] = trim($v);
    }
    return [$status, $out, $body];
};
$h = static fn (array $headers, string $name): string => implode(', ', $headers[$name] ?? []);

// Every answer of the entry says nosniff once: the editor's files and the API's, signed or not (server.md §6.3).
foreach (['/editor/', '/editor/editor.mjs', '/api/ping'] as $path) {
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    [$signedStatus, $signedHeaders] = $browse('GET', $path, ['host' => '127.0.0.1', 'x-svc-client' => $client, 'x-svc-timestamp' => $ts, 'x-svc-nonce' => $nonce, 'x-svc-actor' => 'tester', 'x-svc-signature' => SvcAuth::sign($key, $client, 'GET', $path, $ts, $nonce, 'tester', '')]);
    [$bareStatus, $bareHeaders] = $browse('GET', $path, ['host' => '127.0.0.1']);
    check($signedStatus === 200 && $h($signedHeaders, 'x-content-type-options') === 'nosniff' && $bareStatus === 403 && $h($bareHeaders, 'x-content-type-options') === 'nosniff', "{$path} says nosniff once, signed ({$signedStatus}) and not ({$bareStatus})");
}
// An answer's headers but its date (it changes each second).
$headersOf = static fn (array $headers): array => array_diff_key($headers, ['date' => 1]);
/** @return array{0: int, 1: array<string, mixed>|null, 2: string} */
$cli = static function (array $args, array $more = []) use ($entry, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY, $entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    clearstatcache();
    $report = json_decode((string) $out, true);
    return [$code, is_array($report) ? $report : null, (string) $err . (is_array($report) ? '' : (string) $out)];
};
$publish = static function (string $prefix, string $id, string $source, ?array $meta) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source] + ($meta === null ? [] : ['meta' => $meta]));
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
/** Every file under $dir, by path, with its SHA-256. */
$snapshot = static function (string $dir): array {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $out[str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1))] = is_link($file->getPathname()) ? 'link' : hash_file('sha256', $file->getPathname());
    }
    ksort($out);
    return $out;
};
$without = static fn (array $snap, array $firsts): array => array_filter($snap, static fn (string $p): bool => !in_array(explode('/', $p)[0], $firsts, true), ARRAY_FILTER_USE_KEY);
$tables = static function () use ($data): array {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    return array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
};
$rowsOf = static function (string $table) use ($data): array {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $db->quote($table))->fetchColumn() === false) {
        return [];
    }
    return $db->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
};
$editionOf = static function (string $id) use ($get): ?array {
    [, , $b] = $get('/api/editions');
    foreach ($b['editions'] ?? [] as $e) {
        if ($e['id'] === $id) {
            return $e;
        }
    }
    return null;
};
$nonce = static fn (): string => rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
$now = static fn (): int => (int) floor(microtime(true) * 1000);
$createdOf = static fn (string $id): int => (int) ($editionOf($id)['createdAt'] ?? 0);
$sinceOf = static function (string $id) use ($rowsOf): ?int {
    foreach ($rowsOf(Editions::VISIBILITY_TABLE) as $r) {
        if ($r['id'] === $id) {
            return $r['since'] === null ? null : (int) $r['since'];
        }
    }
    return null;
};
$ticketFor = static fn (string $id, ?int $exp = null, string $actor = 'member-1', ?string $k = null, ?int $created = null, ?string $origin = null): string => PrivateView::ticket($k ?? $key, $client, $id, $created ?? $createdOf($id), $origin ?? 'https://' . $viewHost, $exp ?? $now() + 60_000, $actor, $nonce());
/** Takes a ticket for $id as a browser does: the cookie set, or null. */
$enter = static function (string $id) use ($browse, $ticketFor): ?string {
    [$status, $headers] = $browse('GET', '/_view/' . $id . '/_ticket/' . $ticketFor($id));
    $set = $headers['set-cookie'][0] ?? '';
    return $status === 303 ? explode(';', $set)[0] : null;
};
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$explain = static fn (int $status, string $raw): string => $status . ' ' . substr($raw, 0, 600) . ' | log: ' . substr((string) @file_get_contents($tmp . '/server.log'), -1000);

// ------------------------------------------------- the live site, and editions

[, , $media] = $post('/api/media', ['data' => base64_encode($png . 'live')]);
$picture = $media['src'] ?? '';
check($picture !== '', 'a picture of the live site');
check($publish('', 'part-header', "<Nav aria-label=\"メニュー\">\n  <NavLink href=\"/\">トップ</NavLink>\n  <NavLink href=\"/info/a.html\">案内</NavLink>\n  <NavLink href=\"/blog/\">ブログ</NavLink>\n</Nav>\n", null), 'the live site: its header');
check($publish('', 'top', "<Section>\n  <Heading level=\"1\">合成の祭</Heading>\n  <Image src=\"{$picture}\" alt=\"会場\" />\n  <Text><Link href=\"/info/a.html\">案内</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), 'the live site: its first page');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内</Heading>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), 'the live site: a page in a folder');
check($publish('', 'en-top', "<Section>\n  <Heading level=\"1\">Synthetic fest</Heading>\n</Section>\n", ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']), 'the live site: its English page');
check($publish('', 'hello', "<Text>こんにちは</Text>\n", ['title' => 'はじめまして', 'date' => '2026-10-01']), 'the live site: a post');
// The operator's files at the root: never touched by any of this.
mkdir($root . '/img', 0775, true);
file_put_contents($root . '/img/icon.png', $png . 'icon');
file_put_contents($root . '/logo-check.html', "<!doctype html><title>check</title>\n");
// Without editions: the new way is not here, as any way the API does not have (editions.md §2).
[$s1, $b1] = $post('/api/editions/2027/visibility', ['visibility' => 'private']);
[$s2, $b2] = $post('/api/no-such-way', ['visibility' => 'private']);
check($s1 === 404 && $s1 === $s2 && $b1 === $b2, 'without editions, the way of showing is answered as any way the API does not have');
[$code, , $err] = $cli(['--edition-visibility', '2026', '--visibility', 'private']);
check($code === 1 && str_contains($err, 'keeps no editions'), 'and refused on the command line');
[$s] = $browse('GET', '/_view/2026/');
check($s === 404, 'and nothing is viewed');
check(!in_array(Editions::VISIBILITY_TABLE, $tables(), true), 'and no table is made');
[$code, $r] = $cli(['--edition-visibility-check']);
check($code === 0 && ($r['ok'] ?? null) === true, 'the check before going back: nothing to say without editions');
[$code, , $err] = $cli(['--edition-create', '2027', '--label', '2027 年のサイト', '--first', '2026', '--first-label', '2026 年のサイト', '--site-name', '合成の祭 2027']);
check($code === 0, 'the first edition named, and 2027 made: ' . $err);
[, , $m2] = $post('/e/2027/api/media', ['data' => base64_encode($png . 'next')]);
$picture27 = $m2['src'] ?? '';
check($publish('/e/2027', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2027</Heading>\n  <Image src=\"{$picture27}\" alt=\"次\" />\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2027: its first page, with a picture');
check($publish('/e/2027', 'info', "<Section>\n  <Heading level=\"1\">案内 2027</Heading>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), '2027: a page in a folder');
check($publish('/e/2027', 'trial', "<Text>試し</Text>\n", ['title' => '試し', 'date' => '2026-12-01']), '2027: a post, to try the blog');
$p27 = $preview . '/2027';
check(is_file($p27 . '/index.html') && is_file($p27 . '/blog/trial/index.html') && is_file($p27 . '/' . ltrim(str_replace('../', '', $picture27), '/')), '2027 is written where it is prepared');
$root0 = $snapshot($root);
$prev0 = $snapshot($p27);
$data0 = $snapshot($data);
$tables0 = $tables();
check(isset($root0['sitemap.xml'], $root0['blog/feed.xml'], $root0['index.html'], $root0['blog/hello/index.html']), 'the live site has its sitemap and its feed');

// ------------------------------------------------- as it was: each state's own way, and nothing changes

$e26 = $editionOf('2026');
$e27 = $editionOf('2027');
check(($e26['visibility'] ?? null) === 'public' && ($e27['visibility'] ?? null) === 'noindex', 'the list says how each is shown: the live one to everyone, the one being prepared but to search engines');
check(($e26['url'] ?? null) === 'https://fest.example/' && ($e27['url'] ?? null) === 'https://preview.fest.example/2027/' && !array_key_exists('viewUrl', $e27), 'and their addresses as before');
[$s1, , $b1] = $post('/api/editions/2026/visibility', ['visibility' => 'public']);
[$s2, , $b2] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($s1 === 200 && $s2 === 200 && ($b1['changed'] ?? null) === false && ($b2['changed'] ?? null) === false, 'choosing the way an edition is shown already changes nothing');
check($snapshot($root) === $root0 && $snapshot($p27) === $prev0 && $tables() === $tables0 && !in_array(Editions::VISIBILITY_TABLE, $tables(), true), 'not a byte of the site nor of where it is prepared, and no table is made');
[$code, $r] = $cli(['--edition-visibility-check']);
check($code === 0 && ($r['ok'] ?? null) === true && ($r['editions'] ?? null) === [], 'the check: each is shown as its state\'s own (0)');
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'hidden']);
check($s === 400, 'a way not known is refused');
[$s] = $post('/api/editions/nope/visibility', ['visibility' => 'public']);
check($s === 404, 'an edition not known is not found');
[$s] = $get('/api/editions/2027/visibility');
check($s === 405, 'the way is changed by POST only');
[$s] = $request('POST', '/api/editions/2027/visibility', ['visibility' => 'private'], null, true);
check($s === 403, 'and as the other ways, a POST without the editor\'s headers is refused');

// ------------------------------------------------- a write holds the lock, shared, to its end

// A save held midway (the tests' hook, while WGE_DATA/.test-wait-writing is there): changing how an
// edition is shown, which moves its files, waits for no write; it is refused meanwhile.
file_put_contents($data . '/.test-wait-writing', '');
$body = json_encode(['source' => "<Section>
  <Heading level=\"1\">合成の祭</Heading>
</Section>
", 'baseRevision' => 999], JSON_UNESCAPED_UNICODE);
$ts = (string) (int) floor(microtime(true) * 1000);
$nn = $nonce();
$held = fsockopen('127.0.0.1', $port, $errno, $errstr, 5);
fwrite($held, "POST /e/2027/api/pages/top/draft HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nx-svc-client: {$client}\r\nx-svc-timestamp: {$ts}\r\nx-svc-nonce: {$nn}\r\nx-svc-actor: tester\r\nx-svc-signature: " . SvcAuth::sign($key, $client, 'POST', '/e/2027/api/pages/top/draft', $ts, $nn, 'tester', $body) . "\r\ncontent-type: application/json\r\nx-wge-request: 1\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
usleep(700_000);
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
unlink($data . '/.test-wait-writing');
stream_set_timeout($held, 30);
$heldAnswer = (string) stream_get_contents($held);
fclose($held);
check($s === 409 && ($b['reason'] ?? null) === 'busy' && ($b['message'] ?? null) === Editions::busy() && preg_match('#^HTTP/\S+ (200|409)#', $heldAnswer) === 1, 'while a save writes, the way an edition is shown is not changed (busy); the save ends');
check(($editionOf('2027')['visibility'] ?? null) === 'noindex' && $snapshot($p27) === $prev0, 'and nothing moved');
// Held only for a moment (a list read, a short save): a person's change waits for it, and is done.
$lockFile = fopen($data . '/.editions.lock', 'c');
flock($lockFile, LOCK_SH);
// How long it waited, by the clock that never goes back (the wall clock is set back now and then: in WSL2 by about 0.6 s).
$t0 = hrtime(true);
$body = json_encode(['visibility' => 'public']);
$ts = (string) (int) floor(microtime(true) * 1000);
$nn = $nonce();
$sock = fsockopen('127.0.0.1', $port, $errno, $errstr, 5);
fwrite($sock, "POST /api/editions/2027/visibility HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nx-svc-client: {$client}\r\nx-svc-timestamp: {$ts}\r\nx-svc-nonce: {$nn}\r\nx-svc-actor: tester\r\nx-svc-signature: " . SvcAuth::sign($key, $client, 'POST', '/api/editions/2027/visibility', $ts, $nn, 'tester', $body) . "\r\ncontent-type: application/json\r\nx-wge-request: 1\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
usleep(500_000);
flock($lockFile, LOCK_UN);
fclose($lockFile);
stream_set_timeout($sock, 60);
$waited = (string) stream_get_contents($sock);
fclose($sock);
clearstatcache();
check(preg_match('#^HTTP/\S+ 200#', $waited) === 1 && (hrtime(true) - $t0) / 1e9 >= 0.4 &&($editionOf('2027')['visibility'] ?? null) === 'public', 'a lock held for half a second: the change waits for it and is done (not busy)');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($s === 200 && $snapshot($p27) === $prev0, 'and back as it was');

// ------------------------------------------------- noindex: the live one, and back

[$s, $raw, $b] = $post('/api/editions/2026/visibility', ['visibility' => 'noindex']);
check($s === 200 && ($b['changed'] ?? null) === true && ($b['visibility'] ?? null) === 'noindex', 'the live one shown but to search engines: ' . $explain($s, $raw));
check(!is_file($root . '/sitemap.xml') && !is_file($root . '/blog/feed.xml'), 'its sitemap and feed are taken away');
$noindexed = static function (string $dir, array $pages): bool {
    foreach ($pages as $page) {
        if (!is_file($dir . '/' . $page) || !str_contains((string) file_get_contents($dir . '/' . $page), '<meta name="robots" content="noindex, nofollow">')) {
            return false;
        }
    }
    return true;
};
check($noindexed($root, ['index.html', 'info/a.html', 'en/index.html', 'blog/index.html', 'blog/hello/index.html']), 'every page, the posts and the blog\'s contents say noindex, nofollow');
check(!str_contains((string) file_get_contents($root . '/blog/index.html'), 'feed.xml'), 'the blog\'s contents link to no feed');
check(!str_contains((string) file_get_contents($root . '/blog/hello/index.html'), 'feed.xml') && file_get_contents($root . '/blog/style.css') === file_get_contents($root . '/style.css'), 'nor does a post, and the blog\'s style.css has nothing for one (blog.md §17)');
check(is_file($root . '/logo-check.html') && is_file($root . '/img/icon.png'), 'the operator\'s files stay');
check(($editionOf('2026')['visibility'] ?? null) === 'noindex', 'the list says so');
[$code, $r] = $cli(['--edition-visibility', '2026', '--visibility', 'public']);
check($code === 0 && ($r['visibility'] ?? null) === 'public', 'shown to everyone again, on the command line');
check($snapshot($root) === $root0, 'the live site is as it was, byte for byte (its sitemap, feed and pages)');
check(!array_key_exists('2026', array_column($rowsOf(Editions::VISIBILITY_TABLE), 'visibility', 'id')), 'and its own way is kept as none');

// ------------------------------------------------- public: the one being prepared, and back

[$s, $raw, $b] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
check($s === 200 && ($b['visibility'] ?? null) === 'public', 'the one being prepared shown to everyone: ' . $explain($s, $raw));
check(!str_contains((string) file_get_contents($p27 . '/index.html'), 'name="robots"') && is_file($p27 . '/sitemap.xml') && is_file($p27 . '/blog/feed.xml'), 'its pages say no noindex, and its sitemap and feed are written');
check(str_contains((string) file_get_contents($p27 . '/sitemap.xml'), 'https://preview.fest.example/2027/'), 'at its address');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($s === 200 && $snapshot($p27) === $prev0, 'back to its own way: where it is prepared is as it was, byte for byte');
check($snapshot($root) === $root0, 'the live site did not change meanwhile');

// ------------------------------------------------- private: the one being prepared

file_put_contents($p27 . '/keep.txt', "the operator's\n");
$prev1 = $snapshot($p27);
$pictureFile = ltrim(str_replace('../', '', $picture27), '/');
$pictureBytes = (string) file_get_contents($p27 . '/' . $pictureFile);
$leftBytes27 = (string) file_get_contents($p27 . '/index.html');
[$s, $raw, $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private']);
check($s === 200 && ($b['visibility'] ?? null) === 'private', 'the one being prepared made private: ' . $explain($s, $raw));
$priv27 = $data . '/editions/2027/' . Editions::PRIVATE_DIR;
check($snapshot($p27) === ['keep.txt' => hash('sha256', "the operator's\n")], 'nothing of WGE\'s is left where it was prepared (and the operator\'s file stays)');
check(($b['leftBehind'] ?? null) === ['keep.txt'], 'the answer says what was left there');
check(is_file($priv27 . '/index.html') && is_file($priv27 . '/info/a.html') && is_file($priv27 . '/blog/trial/index.html') && (string) @file_get_contents($priv27 . '/' . $pictureFile) === $pictureBytes, 'it is written in its data, its picture with the same bytes');
check($noindexed($priv27, ['index.html', 'info/a.html', 'blog/index.html']) && !is_file($priv27 . '/sitemap.xml') && !is_file($priv27 . '/blog/feed.xml'), 'with noindex, and no sitemap nor feed');
$e27 = $editionOf('2027');
check(($e27['visibility'] ?? null) === 'private' && $e27['url'] === null && ($e27['viewUrl'] ?? null) === 'https://' . $viewHost . '/_view/2027/', 'the list: private, no address, the way of viewing');
[$s] = $get('/e/2027/' . $pictureFile);
check($s === 200, 'the editor still shows its picture');
check($snapshot($root) === $root0, 'the live site did not change');

// ------------------------------------------------- the way of viewing it

[$s, $hd, $body] = $browse('GET', '/_view/2027/');
[$s2, $hd2, $body2] = $browse('GET', '/_view/nothing-here/');
check($s === 404 && $s2 === 404 && $body === $body2 && $headersOf($hd) === $headersOf($hd2) && str_contains($body, '開き直して'), 'without a ticket nor a cookie: the same answer as for an edition that is not there (404, a page that says where to open it from)');
$closed = $body;
$closedHeaders = $hd;
check(str_contains($h($hd, 'x-robots-tag'), 'noindex') && str_contains($h($hd, 'cache-control'), 'no-store') && $h($hd, 'content-security-policy') === "frame-ancestors 'none'" && $h($hd, 'cross-origin-opener-policy') === 'same-origin' && $h($hd, 'cross-origin-resource-policy') === 'same-origin', 'every answer: not for search engines nor caches, never framed, nor read by another origin');
[$s, $hd, $body] = $browse('GET', '/_view/2027/', ['cookie' => '__Secure-wge-view-2027=x.y']);
[$s2, $hd2, $body2] = $browse('GET', '/_view/nothing-here/', ['cookie' => '__Secure-wge-view-nothing-here=x.y']);
check($s === 404 && $body === $closed && $headersOf($hd) === $headersOf($closedHeaders) && $s2 === 404 && $body2 === $closed && $headersOf($hd2) === $headersOf($closedHeaders), 'with a cookie that is not taken: the same answer, whether the edition is there or not');
[$s, $hd, $body] = $browse('GET', '/_view/2027/_ticket/x');
[$s2, $hd2, $body2] = $browse('GET', '/_view/nothing-here/_ticket/x');
check($s === 404 && $body === $closed && $headersOf($hd) === $headersOf($closedHeaders) && $s2 === 404 && $body2 === $closed && $headersOf($hd2) === $headersOf($closedHeaders), 'a ticket that is not taken: the same answer too, whether the edition is there or not');
$t = $ticketFor('2027');
[$s, $hd] = $browse('GET', '/_view/2027/_ticket/' . $t);
$set = $hd['set-cookie'][0] ?? '';
check($s === 303 && $h($hd, 'location') === '/_view/2027/', 'a ticket: sent on to the edition');
check(str_starts_with($set, '__Secure-wge-view-2027=') && str_contains($set, 'Path=/_view/2027/;') && str_contains($set, 'HttpOnly') && str_contains($set, 'Secure') && str_contains($set, 'SameSite=Lax') && str_contains($set, 'Max-Age=3600'), 'with a cookie for that edition\'s path only, HttpOnly, Secure, SameSite=Lax, an hour: ' . $set);
check(str_contains($h($hd, 'x-robots-tag'), 'noindex'), 'not for search engines either');
$cookie = explode(';', $set)[0];
[$s, $hd, $body] = $browse('GET', '/_view/2027/', ['cookie' => $cookie]);
check($s === 200 && $body === file_get_contents($priv27 . '/index.html') && str_starts_with($h($hd, 'content-type'), 'text/html'), 'with the cookie: its first page');
check($h($hd, 'x-robots-tag') === 'noindex, nofollow' && str_contains($h($hd, 'cache-control'), 'no-store') && $h($hd, 'x-content-type-options') === 'nosniff', 'said not for search engines, not kept');
[$s, , $body] = $browse('GET', '/_view/2027/' . $pictureFile, ['cookie' => $cookie]);
check($s === 200 && $body === $pictureBytes, 'its picture');
[$s, , $body] = $browse('GET', '/_view/2027/style.css?v=1', ['cookie' => $cookie]);
check($s === 200 && $body === file_get_contents($priv27 . '/style.css'), 'its style (a query is let be)');
[$s, $hd] = $browse('GET', '/_view/2027/info', ['cookie' => $cookie]);
check($s === 301 && $h($hd, 'location') === '/_view/2027/info/', 'a folder without its slash: sent on with it');
[$s, $hd] = $browse('GET', '/_view/2027');
check($s === 301 && $h($hd, 'location') === '/_view/2027/', 'the edition without its slash too');
[$s, , $body] = $browse('HEAD', '/_view/2027/', ['cookie' => $cookie]);
check($s === 200 && $body === '', 'HEAD: no body');
[$s, $hd] = $browse('POST', '/_view/2027/', ['cookie' => $cookie, 'content-length' => '0']);
check($s === 405 && $h($hd, 'allow') === 'GET, HEAD', 'it only shows: POST is not allowed');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $t);
check($s === 404, 'a ticket taken twice is refused (the same answer)');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $ticketFor('2027', $now() - 1000));
check($s === 404, 'one that has ended (the same answer)');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $ticketFor('2027', $now() + 3_600_000));
check($s === 404, 'one whose end is too far ahead (the same answer)');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $ticketFor('2027', null, 'member-1', random_bytes(32)));
check($s === 404, 'one signed with another key (the same answer)');
$good = $ticketFor('2027');
[$p, $sig] = explode('.', $good);
$forged = rtrim(strtr(base64_encode((string) json_encode(['v' => 1, 'e' => '2027', 'exp' => $now() + 60_000, 'actor' => 'someone-else', 'nonce' => $nonce()])), '+/', '-_'), '=') . '.' . $sig;
[$s] = $browse('GET', '/_view/2027/_ticket/' . $forged);
check($s === 404, 'one whose payload was changed (the same answer)');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $p . '.' . str_repeat('0', 64));
check($s === 404, 'one whose signature was changed (the same answer)');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $ticketFor('2026'));
check($s === 404, 'one for another edition (the same answer)');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $ticketFor('2027', null, 'member-1', null, $createdOf('2027') + 1));
check($s === 404, 'one for the edition made at another time (the same answer)');
[$s] = $browse('GET', '/_view/2027/_ticket/' . $ticketFor('2027', null, 'member-1', null, null, 'https://preview.fest.example'));
check($s === 404, 'one for another origin (the same answer)');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => '__Secure-wge-view-2027=' . substr(explode('=', $cookie, 2)[1], 0, -1) . (str_ends_with($cookie, '0') ? '1' : '0')]);
check($s === 404, 'a cookie changed is refused (the same answer)');
$cookieFor = static function (string $id, int $created, int $exp, ?int $since = null) use ($key, $client, $sinceOf): string {
    $payload = rtrim(strtr(base64_encode((string) json_encode(['e' => $id, 'c' => $created, 'g' => $since ?? $sinceOf($id), 'exp' => $exp, 'actor' => 'x'], JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    return PrivateView::cookieName($id) . '=' . $payload . '.' . hash_hmac('sha256', $client . "\n" . $payload, hash_hmac('sha256', PrivateView::COOKIE_VERSION, $key, true));
};
$created27 = (int) ($editionOf('2027')['createdAt'] ?? 0);
[$s] = $browse('GET', '/_view/2027/', ['cookie' => $cookieFor('2027', $created27, $now() + 60_000)]);
check($s === 200, 'a cookie made as WGE makes it is let in (the test makes them too)');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => $cookieFor('2027', $created27, $now() - 1000)]);
check($s === 404, 'one that has ended is not (the same answer)');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => $cookieFor('2027', $created27 + 1, $now() + 60_000)]);
check($s === 404, 'nor one of an edition made again with the same id (the same answer)');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => $cookieFor('2027', $created27, $now() + 60_000, (int) $sinceOf('2027') - 1)]);
check($s === 404, 'nor one of an earlier time the edition was made private (the same answer)');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => str_replace('wge-view-2027=', 'wge-view-2026=', $cookieFor('2027', $created27, $now() + 60_000))]);
check($s === 404, 'one under another edition\'s name is not this edition\'s: as none');
foreach (['/_view/2027/../2026/', '/_view/2027/%2e%2e/x', '/_view/2027/.hidden', '/_view/2027/info/../index.html', '/_view/2027//index.html', '/_view/2027/x.php'] as $bad) {
    [$s] = $browse('GET', $bad, ['cookie' => $cookie]);
    check($s === 404, "a path out of the way is not found: {$bad}");
}
file_put_contents($tmp . '/outside.html', "outside\n");
symlink($tmp . '/outside.html', $priv27 . '/linked.html');
symlink($tmp, $priv27 . '/dirlink');
[$s1] = $browse('GET', '/_view/2027/linked.html', ['cookie' => $cookie]);
[$s2] = $browse('GET', '/_view/2027/dirlink/outside.html', ['cookie' => $cookie]);
check($s1 === 404 && $s2 === 404, 'nor through a link');
unlink($priv27 . '/linked.html');
unlink($priv27 . '/dirlink');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => $cookie, 'host' => '127.0.0.1:' . $port]);
check($s === 404, 'on another host (the front\'s, say): not found');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => $cookie, 'x-svc-client' => $client]);
check($s === 404, 'with a front\'s signature headers: refused (never through the front)');
[$s] = $browse('GET', '/_view/2026/');
check($s === 404, 'an edition that is not private is not here');
[$s, , $body] = $browse('GET', '/api/ping');
check($s === 403 && json_decode($body, true)['reason'] === 'forbidden', 'the editor\'s ways stay the front\'s: unsigned, refused as before');
[$s] = $get('/api/ping');
check($s === 200, 'signed, answered');
// The list says the front's way in is not set (WGE_VIEW_LINK), and ping says how an edition is shown
// when it is not its state's own (editions.md §8.6).
[, , $b] = $get('/api/editions');
check(($b['viewOff'] ?? null) === 'link-missing' && !array_key_exists('viewLink', $b), 'the list: the way of viewing is on, but the front\'s way in is not set (link-missing)');
[, , $b] = $get('/e/2027/api/ping');
[, , $b2] = $get('/api/ping');
check(($b['edition']['visibility'] ?? null) === 'private' && ($b2['edition'] ?? null) === ['id' => '2026', 'label' => '2026 年のサイト', 'state' => 'live'], 'ping says private for the private one; nothing more for one shown as its state\'s own');
$audit = (string) file_get_contents($data . '/audit.jsonl');
check(str_contains($audit, '"actor":"member-1","path":"/_view/2027/_ticket","status":303'), 'the tickets taken are in the record of changes, with who');
$log = (string) file_get_contents($tmp . '/server.log');
check(substr_count($log, 'refused a ticket (time) (the way of viewing)') === 1 && substr_count($log, 'refused a ticket (edition) (the way of viewing)') === 1, 'a reason of refusal is logged once, however many times it comes (two of each came)');
$counted = json_decode((string) @file_get_contents($data . '/.view-log.json'), true);
check(($counted['refused a ticket (time) (the way of viewing)']['more'] ?? null) === 1, 'the others are counted, to be said with the next');
[$code, $r] = $cli(['--edition-visibility-check']);
check($code === 1 && ($r['ok'] ?? null) === false && ($r['editions'][0]['id'] ?? null) === '2027' && ($r['editions'][0]['visibility'] ?? null) === 'private' && in_array('editions/2027/' . Editions::PRIVATE_DIR, $r['privateFolders'] ?? [], true), 'the check before going back: 1, saying which is private and where its files are');
// The same private again changes nothing; revoke makes the cookies given before no longer taken.
$since0 = $sinceOf('2027');
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private']);
[$s2] = $browse('GET', '/_view/2027/', ['cookie' => $cookie]);
check($s === 200 && ($b['changed'] ?? null) === false && !isset($b['revoked']) && !isset($b['swept']) && $sinceOf('2027') === $since0 && $s2 === 200, 'the same private again: nothing changes (the cookie is still taken)');
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'revoke' => true]);
[$s2] = $browse('GET', '/_view/2027/', ['cookie' => $cookie]);
$fresh = $enter('2027');
[$s3] = $browse('GET', '/_view/2027/', ['cookie' => (string) $fresh]);
check($s === 200 && ($b['revoked'] ?? null) === true && !isset($b['swept']) && $s2 === 404 && $s3 === 200, 'revoke: the cookies given before are refused, a new ticket lets one in');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'revoke' => 'yes']);
[$s2] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex', 'sweep' => true]);
check($s === 400 && $s2 === 400 && ($editionOf('2027')['visibility'] ?? null) === 'private', 'revoke and sweep are true or false, and for private only');
// What is left where it was served: WGE's (its bytes, as it wrote them) is listed and swept; anything else is said, never touched.
file_put_contents($p27 . '/index.html', $leftBytes27);
mkdir($p27 . '/info', 0775, true);
file_put_contents($p27 . '/info/a.html', "the operator's\n");
$e27 = $editionOf('2027');
check(($e27['leftPublic'] ?? null) === 1 && ($e27['foreign'] ?? null) === 1, 'listed: one WGE left (leftPublic), one not WGE\'s (foreign)');
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private']);
check($s === 200 && !isset($b['swept']) && is_file($p27 . '/index.html'), 'the same private again does not sweep');
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'sweep' => true]);
check($s === 200 && ($b['swept'] ?? null) === 1 && ($b['foreign'] ?? null) === ['count' => 1, 'sample' => ['info/a.html']] && !is_file($p27 . '/index.html') && (string) file_get_contents($p27 . '/info/a.html') === "the operator's\n" && is_file($p27 . '/keep.txt'), 'sweep: WGE\'s file taken off; the other one said (foreign) and left as it is');
check(!array_key_exists('leftPublic', (array) $editionOf('2027')) && ($editionOf('2027')['foreign'] ?? null) === 1, 'the list then: none of WGE\'s, still the foreign one');
unlink($p27 . '/info/a.html');
rmdir($p27 . '/info');
$cookie = (string) $enter('2027');

// ------------------------------------------------- a private one, edited, copied, taken off

check($publish('/e/2027', 'more', "<Text>足した</Text>\n", ['title' => '足した', 'path' => 'more.html']), 'a page published while it is private');
check(is_file($priv27 . '/more.html') && !is_file($p27 . '/more.html') && $snapshot($root) === $root0, 'is written in its data, nowhere served');
[$s, $raw, $b] = $post('/api/editions', ['id' => '2028', 'label' => '2028 年のサイト', 'copy' => ['from' => '2027']]);
check($s === 200 && ($b['edition']['visibility'] ?? null) === 'private', 'a copy of a private one starts private: ' . $explain($s, $raw));
check(!is_dir($preview . '/2028') && is_file($data . '/editions/2028/' . Editions::PRIVATE_DIR . '/' . $pictureFile), 'its pictures are copied into its data, never where it would be served');
$cookie28 = $enter('2028');
[$s] = $browse('GET', '/_view/2028/', ['cookie' => $cookie]);
check($cookie28 !== null && $s === 404, 'the cookie of one edition does not open another');
[$s, , $b] = $post('/api/editions/2028/remove', ['confirm' => '2028']);
$removed = $data . '/' . ($b['removedTo'] ?? 'x');
check($s === 200 && is_file($removed . '/data/' . Editions::PRIVATE_DIR . '/' . $pictureFile), 'taken off: its private place goes with its data');
check(!in_array('2028', array_column($rowsOf(Editions::VISIBILITY_TABLE), 'id'), true), 'and its way of being shown with it');

// ------------------------------------------------- private, then back: as it was

// A file WGE left there with the bytes it wrote is its own (written over); the operator's file is not.
file_put_contents($p27 . '/index.html', $leftBytes27);
mkdir($p27 . '/info', 0775, true);
file_put_contents($p27 . '/info/a.html', "the operator's\n");
$privBefore = $snapshot($priv27);
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($s === 409 && ($b['reason'] ?? null) === 'path-occupied' && ($b['paths'] ?? null) === ['info/a.html'] && (string) file_get_contents($p27 . '/info/a.html') === "the operator's\n" && $snapshot($priv27) === $privBefore, 'shown again where a file not WGE\'s is at one of its paths: refused (409 path-occupied), nothing changed');
unlink($p27 . '/info/a.html');
rmdir($p27 . '/info');
[$s, $raw] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($s === 200, 'shown again but to search engines: ' . $explain($s, $raw));
$prev2 = $snapshot($p27);
check(array_diff_key($prev2, ['more.html' => 1]) === $prev1, 'where it is prepared: as it was, byte for byte, with the page published meanwhile');
check(is_file($p27 . '/more.html') && !is_dir($priv27), 'its private place is gone');
[$s] = $browse('GET', '/_view/2027/', ['cookie' => $cookie]);
check($s === 404, 'and its cookie opens nothing any more');
[, , $vs] = $get('/e/2027/api/pages/more/versions');
$liveVersion = array_values(array_filter($vs['versions'] ?? [], static fn (array $v): bool => ($v['live'] ?? false) === true))[0]['id'] ?? 0;
[$s] = $post('/e/2027/api/pages/more/undo-publish', ['versionId' => $liveVersion, 'unpublish' => true]);
check($s === 200 && $snapshot($p27) === $prev1, 'the page taken back: as before');
unlink($p27 . '/keep.txt');

// ------------------------------------------------- changing it fails midway: put back

foreach (['visibility-written', 'visibility-cleared'] as $point) {
    file_put_contents($data . '/.test-fail-' . $point, '');
    [$s, $raw, $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private']);
    unlink($data . '/.test-fail-' . $point);
    check($s === 500 && ($b['restored'] ?? null) === true, "making it private fails at {$point}: put back: " . $explain($s, $raw));
    check($snapshot($p27) === $prev0 && !is_dir($priv27) && ($editionOf('2027')['visibility'] ?? null) === 'noindex', "at {$point}: where it is prepared is as it was, byte for byte, and it is not private");
}

// ------------------------------------------------- a switch with a private one being prepared, and its undo

[$s, $raw] = $post('/api/editions/2027/visibility', ['visibility' => 'private']);
check($s === 200, '2027 private again');
// A table made before its last columns (since, written): read as it is, the columns added.
$vdb = new PDO('sqlite:' . $data . '/wge.sqlite');
$vdb->exec('CREATE TABLE ev_old AS SELECT id, visibility FROM edition_visibility; DROP TABLE edition_visibility; ALTER TABLE ev_old RENAME TO edition_visibility');
$vdb = null;
[$s, , $b] = $get('/api/editions');
$vdb = new PDO('sqlite:' . $data . '/wge.sqlite');
$columns = array_column($vdb->query('PRAGMA table_info(edition_visibility)')->fetchAll(PDO::FETCH_ASSOC), 'name');
$vdb = null;
check($s === 200 && ($editionOf('2027')['visibility'] ?? null) === 'private' && in_array('since', $columns, true) && in_array('written', $columns, true), 'a table of an earlier version: still read (no 500), its columns added');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'revoke' => true]);
check($s === 200 && $sinceOf('2027') !== null, 'and revoked, it is of a time again');
$cookie = (string) $enter('2027');
$root1 = $snapshot($root);
[$s, , $look] = $post('/api/editions/2027/switch/preview', ['archivePath' => '2026', 'keepPosts' => ['trial'], 'copy' => ['img']]);
check($s === 200 && ($look['ready'] ?? null) === true && ($look['visibility']['to'] ?? null) === ['now' => 'private', 'after' => 'public'], 'the look says the one prepared privately becomes public');
check(count($look['visibility']['notes'] ?? []) === 2, 'and that such a switch is not taken back: ' . json_encode($look['visibility'] ?? null, JSON_UNESCAPED_UNICODE));
$priv27Prepared = $snapshot($priv27);
$prevEmpty = $snapshot($p27);
$tablesB = [$rowsOf('editions'), $rowsOf('moved_pages'), $rowsOf(Editions::VISIBILITY_TABLE)];
foreach (['posts', 'archive', 'root', 'live', 'preview', 'ledger'] as $step) {
    [$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026', '--keep-posts', 'trial', '--copy', 'img'], ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['recovered'] ?? null) === true, "the switch of one prepared privately fails at {$step}: put back");
    check($snapshot($root) === $root1, "at {$step}: the root as it was, byte for byte (no picture of the private one left there)");
    check($snapshot($priv27) === $priv27Prepared && $snapshot($p27) === $prevEmpty, "at {$step}: the private one where it was, nothing where it would be served");
    check([$rowsOf('editions'), $rowsOf('moved_pages'), $rowsOf(Editions::VISIBILITY_TABLE)] === $tablesB, "at {$step}: the ledger and the tables as they were");
}
[$s, $raw, $b] = $post('/api/editions/2027/switch', ['archivePath' => '2026', 'keepPosts' => ['trial'], 'copy' => ['img']]);
check($s === 200, 'switched: ' . $explain($s, $raw));
check(($editionOf('2027')['visibility'] ?? null) === 'public' && ($editionOf('2026')['visibility'] ?? null) === 'public', 'the new live one is public; the past one public, its own way');
check(is_file($root . '/index.html') && str_contains((string) file_get_contents($root . '/index.html'), '合成の祭 2027') && !str_contains((string) file_get_contents($root . '/index.html'), 'name="robots"') && is_file($root . '/sitemap.xml'), 'written at the root for everyone');
check(is_file($root . '/2026/index.html') && is_file($root . '/' . $pictureFile), 'the past one in its folder, the picture at the root');
[$s] = $post('/api/editions/2026/visibility', ['visibility' => 'noindex']);
check($s === 200 && ($editionOf('2026')['visibility'] ?? null) === 'noindex', 'the past one shown but to search engines meanwhile');
[$s, , $u] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($s === 200 && ($u['ready'] ?? null) === true, 'it can be taken back (neither is private now)');
[$s, $raw] = $post('/api/editions/undo-switch', []);
check($s === 200, 'taken back: ' . $explain($s, $raw));
check(($editionOf('2026')['visibility'] ?? null) === 'public' && is_file($root . '/sitemap.xml'), 'the live one again as it was shown before the switch (public, its sitemap): what was chosen for it as a past one goes');
check(($editionOf('2027')['visibility'] ?? null) === 'private' && is_file($priv27 . '/index.html') && $snapshot($p27) === [], 'prepared again as it was shown before: private, in its data, nothing where it would be served');
check($without($snapshot($root), ['media']) === $without($root1, ['media']), 'the live site as it was (but the pictures, copied and kept)');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($s === 200, '2027 back to its own way');

// ------------------------------------------------- the switch, then the past one: noindex and private

check($publish('', 'gone', "<Section>\n  <Heading level=\"1\">消えるページ</Heading>\n</Section>\n", ['title' => '消える', 'path' => 'old/gone.html']), 'a page 2027 does not have, so a stub is put for it');
[$s, $raw] = $post('/api/editions/2027/switch', ['archivePath' => '2026', 'keepPosts' => ['trial'], 'copy' => ['img']]);
check($s === 200, 'switched again: ' . $explain($s, $raw));
$stub = $root . '/old/gone.html';
check(is_file($stub) && count($rowsOf('moved_pages')) >= 1, 'a stub where a page left the root');
$root2 = $snapshot($root);
$arch0 = $snapshot($root . '/2026');
check(isset($arch0['sitemap.xml'], $arch0['img/icon.png']), 'the past folder: its sitemap, and the file copied there');
[$s] = $post('/api/editions/2026/visibility', ['visibility' => 'noindex']);
check($s === 200 && $noindexed($root . '/2026', ['index.html', 'info/a.html', 'en/index.html']) && !is_file($root . '/2026/sitemap.xml'), 'the past one but to search engines: noindex, no sitemap');
check($without($snapshot($root), ['2026']) === $without($root2, ['2026']), 'nothing else at the root changed');
[$s] = $post('/api/editions/2026/visibility', ['visibility' => 'public']);
check($s === 200 && $snapshot($root) === $root2, 'back: as it was, byte for byte');
$stubBytes = (string) file_get_contents($stub);
$stubPaths = array_column($rowsOf('moved_pages'), 'path');
[$s, $raw, $b] = $post('/api/editions/2026/visibility', ['visibility' => 'private']);
check($s === 200 && ($b['stubsHidden'] ?? 0) >= 1, 'the past one made private: ' . $explain($s, $raw));
$priv26 = $data . '/' . Editions::PRIVATE_DIR;
check(!is_file($root . '/2026/index.html') && !is_dir($root . '/2026/media') && is_file($root . '/2026/img/icon.png'), 'off its folder (the file copied there by the switch, not WGE\'s page, stays)');
check(($b['leftBehind'] ?? []) === ['img/icon.png'], 'and the answer says so');
check(is_file($priv26 . '/index.html') && is_file($priv26 . '/' . $pictureFile), 'in the first edition\'s data, its pictures with it');
check(!is_file($stub) && $rowsOf('moved_pages') === [] && count($rowsOf('moved_pages_hidden')) >= 1, 'the stub leading to it is taken off the root, kept apart');
check($without($snapshot($root), ['2026']) === array_diff_key($without($root2, ['2026']), array_flip($stubPaths)), 'nothing else at the root changed: ' . json_encode($stubPaths));
$c26 = $enter('2026');
[$s, , $body] = $browse('GET', '/_view/2026/', ['cookie' => (string) $c26]);
check($s === 200 && str_contains($body, '合成の祭'), 'it is seen through the way of viewing');
[$s, $u] = [0, null];
[$s, , $u] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($s === 200 && ($u['ready'] ?? null) === false && in_array('edition-private', array_column($u['problems'] ?? [], 'reason'), true), 'a switch whose past one is private is not taken back');
[$s, $raw, $b] = $post('/api/editions/2026/visibility', ['visibility' => 'public']);
check($s === 200 && ($b['stubsShown'] ?? 0) >= 1, 'shown again: ' . $explain($s, $raw));
check($snapshot($root) === $root2 && (string) file_get_contents($stub) === $stubBytes && count($rowsOf('moved_pages')) >= 1 && $rowsOf('moved_pages_hidden') === [], 'the past folder and the stub as they were, byte for byte');
check(!is_dir($priv26), 'its private place is gone');

// ------------------------------------------------- the live one stopped (private), and back

$live2027 = $editionOf('2027');
$liveLabel = $live2027['label'] ?? '';
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private']);
check($s === 422 && ($b['reason'] ?? null) === 'confirm-needed', 'stopping the live site needs its name tag');
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'confirm' => '2027']);
check($s === 422 && ($b['reason'] ?? null) === 'confirm-needed', 'not its id, nor a slip');
check($snapshot($root) === $root2, 'and nothing changed');
$archBefore = $snapshot($root . '/2026');
[$s, $raw, $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'confirm' => $liveLabel]);
check($s === 200 && ($b['visibility'] ?? null) === 'private' && ($b['stopped'] ?? 0) >= 4, 'with its name tag, the live site is stopped: ' . $explain($s, $raw));
$stoppedHtml = (string) file_get_contents($root . '/index.html');
check(str_contains($stoppedHtml, 'ただいま公開を停止しています') && str_contains($stoppedHtml, '<meta name="robots" content="noindex, nofollow">') && !str_contains($stoppedHtml, '<script') && str_contains($stoppedHtml, 'is not available at the moment') && str_contains($stoppedHtml, '合成の祭 2027'), 'the page that says so: noindex, nofollow, no script, in English too, with the site\'s name');
$same = true;
foreach (['index.html', 'info/a.html', 'blog/index.html', 'blog/hello/index.html', 'blog/trial/index.html'] as $page) {
    $same = $same && is_file($root . '/' . $page) && file_get_contents($root . '/' . $page) === $stoppedHtml;
}
check($same, 'the same page where it wrote its pages, its posts and the blog\'s contents');
check(!is_file($root . '/sitemap.xml') && !is_file($root . '/blog/feed.xml') && !is_file($root . '/style.css') && !is_dir($root . '/media'), 'its sitemap, feed, style and pictures are off the root');
check(is_file($root . '/logo-check.html') && is_file($root . '/img/icon.png') && $snapshot($root . '/2026') === $archBefore && (string) file_get_contents($stub) === $stubBytes && ($root2['en/index.html'] ?? null) === hash_file('sha256', $root . '/en/index.html'), 'the operator\'s files, the past folder and the stubs (also where 2027 has no page) are not touched');
$priv27 = $data . '/editions/2027/' . Editions::PRIVATE_DIR;
check(is_file($priv27 . '/index.html') && str_contains((string) file_get_contents($priv27 . '/index.html'), '合成の祭 2027') && is_file($priv27 . '/' . $pictureFile) && is_file($priv27 . '/blog/hello/index.html'), 'its real pages, posts and pictures in its data');
$c27 = $enter('2027');
[$s, , $body] = $browse('GET', '/_view/2027/blog/hello/', ['cookie' => (string) $c27]);
check($s === 200 && str_contains($body, 'こんにちは'), 'seen through the way of viewing');
check(($editionOf('2027')['visibility'] ?? null) === 'private' && $editionOf('2027')['url'] === null, 'the list says it');
[$s, $raw] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
check($s === 200, 'shown to everyone again: ' . $explain($s, $raw));
check($snapshot($root) === $root2, 'the live site as it was, byte for byte: pages, posts, sitemap, feed, pictures; the pages that said it was stopped gone');
check($rowsOf('stopped_pages') === [] && !is_dir($priv27), 'none is kept, and its private place is gone');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'confirm' => $liveLabel]);
check($s === 200, 'stopped again');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'noindex']);
check($s === 200 && $noindexed($root, ['index.html', 'info/a.html', 'blog/hello/index.html']) && !str_contains((string) file_get_contents($root . '/index.html'), '停止') && !is_file($root . '/sitemap.xml'), 'back but to search engines: its real pages, with noindex');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
check($s === 200 && $snapshot($root) === $root2, 'and to everyone: as it was');

// Stopping fails midway: as it was.
foreach (['visibility-written', 'visibility-cleared'] as $point) {
    file_put_contents($data . '/.test-fail-' . $point, '');
    [$s, $raw, $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'confirm' => $liveLabel]);
    unlink($data . '/.test-fail-' . $point);
    check($s === 500 && ($b['restored'] ?? null) === true && $snapshot($root) === $root2 && $rowsOf('stopped_pages') === [], "stopping fails at {$point}: the live site as it was, byte for byte: " . $explain($s, $raw));
}
// Shown again fails midway: still stopped, as it was.
$realInfo = (string) file_get_contents($root . '/info/a.html');
[$s] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'confirm' => $liveLabel]);
// A page published while stopped where a stub of a past edition is at the root (its path is free there).
check($publish('/e/2027', 'oldgone', "<Text>古い道の新しいページ</Text>\n", ['title' => '古い道', 'path' => 'old/gone.html']) && (string) file_get_contents($stub) === $stubBytes, 'a page published while stopped at the path of a stub: the stub stays at the root');
$rootStopped = $snapshot($root);
$privStopped = $snapshot($priv27);
$movedStopped = $rowsOf('moved_pages');
foreach (['visibility-written', 'visibility-cleared'] as $point) {
    file_put_contents($data . '/.test-fail-' . $point, '');
    [$s, $raw, $b] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
    unlink($data . '/.test-fail-' . $point);
    check($rowsOf('moved_pages') === $movedStopped && (string) file_get_contents($stub) === $stubBytes, "showing it again fails at {$point}: the stub it wrote over is back, file and row");
    check($s === 500 && ($b['restored'] ?? null) === true && $snapshot($root) === $rootStopped && $snapshot($priv27) === $privStopped, "showing it again fails at {$point}: still stopped, as it was: " . $explain($s, $raw));
}
// Published while stopped: into its data; the root as it is.
check($publish('/e/2027', 'news', "<Text>お知らせ</Text>\n", ['title' => 'お知らせ', 'path' => 'news.html']), 'a page published while the site is stopped');
check(is_file($priv27 . '/news.html') && $snapshot($root) === $rootStopped, 'goes into its data; the root does not change');
check($publish('/e/2027', 'late', "<Text>あとで</Text>\n", ['title' => 'あとで', 'path' => 'late.html']), 'another, while stopped');
file_put_contents($root . '/news.html', "the operator's\n");
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
check($s === 409 && ($b['reason'] ?? null) === 'path-occupied' && ($b['path'] ?? null) === 'news.html' && (string) file_get_contents($root . '/news.html') === "the operator's\n", 'shown again where the operator put a file at a page published while stopped: refused, the file not written over');
unlink($root . '/news.html');
check($snapshot($root) === $rootStopped, 'and the root as it was');
// At the root while stopped: the real page left (its bytes as WGE wrote it) is WGE's; the operator's
// own notice over the page that says it is stopped is not.
$stoppedBytes = (string) file_get_contents($root . '/index.html');
file_put_contents($root . '/info/a.html', $realInfo);
file_put_contents($root . '/index.html', "<p>the operator's own notice</p>\n");
$e27 = $editionOf('2027');
check(($e27['leftPublic'] ?? null) === 1 && ($e27['foreign'] ?? null) === 1, 'listed: the real page left (leftPublic), the operator\'s notice (foreign)');
[$s, , $b] = $post('/api/editions/2027/visibility', ['visibility' => 'private', 'sweep' => true]);
check($s === 200 && ($b['swept'] ?? null) === 1 && ($b['foreign']['sample'] ?? null) === ['index.html'] && (string) file_get_contents($root . '/info/a.html') === $stoppedBytes && (string) file_get_contents($root . '/index.html') === "<p>the operator's own notice</p>\n", 'sweep: the page left says it is stopped again; the operator\'s notice is not touched');
file_put_contents($root . '/index.html', $stoppedBytes);
check($snapshot($root) === $rootStopped, 'and the root as it was (the notice put back by hand)');
[, , $m3] = $post('/e/2027/api/media', ['data' => base64_encode($png . 'post')]);
$postPicture = ltrim(str_replace('../', '', (string) ($m3['src'] ?? '')), '/');
check($publish('/e/2027', 'photo', "<Image src=\"../{$postPicture}\" alt=\"写真\" />\n", ['title' => '写真', 'date' => '2026-12-05']) && is_file($priv27 . '/' . $postPicture) && !is_file($root . '/' . $postPicture), 'a post with a picture, while stopped: in its data only');
[, , $m4] = $post('/e/2027/api/media', ['data' => base64_encode($png . 'draft')]);
$draftPicture = ltrim(str_replace('../', '', (string) ($m4['src'] ?? '')), '/');
[$s] = $post('/e/2027/api/pages/sketch/load', ['initialSource' => "<Image src=\"../{$draftPicture}\" alt=\"下書き\" />\n", 'meta' => ['title' => '下書き', 'date' => '2026-12-06']]);
check($s === 200 && is_file($priv27 . '/' . $draftPicture), 'a post only drafted, with a picture of its own');
$rootStopped = $snapshot($root);

// ------------------------------------------------- a switch from a stopped live one

[$code, , $err] = $cli(['--edition-create', '2029', '--label', '2029 年のサイト', '--files-from', '2027']);
check($code === 0, '2029 made: ' . $err);
check($publish('/e/2029', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2029</Heading>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2029: its first page');
check($publish('/e/2029', 'late', "<Text>2029 のあとで</Text>\n", ['title' => 'あとで', 'path' => 'late.html']), '2029: a page where the stopped one published one while stopped');
file_put_contents($root . '/late.html', "the operator's\n");
[$code, $r] = $cli(['--edition-switch', '2029', '--archive-path', '2027', '--dry-run']);
check(in_array('late.html', array_column(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'path-occupied'), 'path'), true), 'a file at the root WGE did not write, where the stopped one has a page (in its data) and the new one writes, stops it');
unlink($root . '/late.html');
$args = ['--edition-switch', '2029', '--archive-path', '2027'];
[$code, $r] = $cli(array_merge($args, ['--dry-run']));
check($code === 0 && ($r['visibility']['from'] ?? null) === ['now' => 'private', 'after' => 'private'] && str_contains(implode(' ', $r['visibility']['notes'] ?? []), '非公開'), 'the look says the stopped one stays private as a past one');
check(($r['problems'] ?? null) === [], 'the pages that say it is stopped are WGE\'s: nothing is in the way');
$priv27Before = $snapshot($priv27);
$tablesBefore = [$rowsOf('editions'), $rowsOf('stopped_pages'), $rowsOf('moved_pages'), $rowsOf('moved_pages_hidden'), $rowsOf(Editions::VISIBILITY_TABLE)];
foreach (['posts', 'archive', 'root', 'live', 'preview', 'ledger'] as $step) {
    [$code, $r] = $cli($args, ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'switch-failed' && ($r['recovered'] ?? null) === true, "the switch from a stopped one fails at {$step}: put back");
    check($snapshot($root) === $rootStopped, "at {$step}: the root as it was, byte for byte (still stopped)");
    check($snapshot($priv27) === $priv27Before, "at {$step}: the stopped one's own place as it was");
    check([$rowsOf('editions'), $rowsOf('stopped_pages'), $rowsOf('moved_pages'), $rowsOf('moved_pages_hidden'), $rowsOf(Editions::VISIBILITY_TABLE)] === $tablesBefore, "at {$step}: the ledger and the tables as they were");
}
[$code, $r, $err] = $cli($args);
check($code === 0 && ($r['stubsHidden'] ?? 0) >= 1, 'switched from the stopped one: ' . $err);
check(($editionOf('2027')['visibility'] ?? null) === 'private' && ($editionOf('2027')['state'] ?? null) === 'past' && ($editionOf('2029')['visibility'] ?? null) === 'public', '2027 is past and still private; 2029 is live, public');
check(!is_dir($root . '/2027') && is_file($priv27 . '/index.html') && !is_dir($priv27 . '/blog'), '2027 is written as a past one in its data, not in a folder of the site, without the blog');
check(str_contains((string) file_get_contents($root . '/index.html'), '合成の祭 2029') && $rowsOf('stopped_pages') === [] && is_file($root . '/blog/hello/index.html') && is_file($root . '/blog/photo/index.html'), 'the root: 2029, with the posts; no page says it is stopped');
check(is_file($root . '/' . $postPicture) && !is_file($root . '/' . $pictureFile) && !is_file($root . '/' . $draftPicture) && count(glob($root . '/media/*') ?: []) === 1, 'of the stopped one\'s pictures, only the one its published post uses is copied to the root: the others (a draft\'s too) stay private');
check(!is_file($root . '/info/a.html') && !is_file($root . '/news.html') && count($rowsOf('moved_pages_hidden')) >= 2, 'the stubs leading to 2027 are kept apart, not put');
check($snapshot($root . '/2026') === $archBefore && (string) file_get_contents($stub) === $stubBytes, 'the older past folder and its stub are not touched');
[$s, , $u] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($s === 200 && ($u['ready'] ?? null) === false && in_array('edition-private', array_column($u['problems'] ?? [], 'reason'), true), 'and it is not taken back while 2027 is private');
[$s, $raw, $b] = $post('/api/editions/2027/visibility', ['visibility' => 'public']);
check($s === 200 && ($b['stubsShown'] ?? 0) >= 2, '2027 shown as a past one: ' . $explain($s, $raw));
check(is_file($root . '/2027/index.html') && is_file($root . '/2027/news.html') && is_file($root . '/info/a.html') && str_contains((string) file_get_contents($root . '/info/a.html'), '2027/info/a.html'), 'in its folder of the site, and the stubs put');
check(!is_dir($priv27), 'its private place is gone');
[$s, , $u] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($s === 200 && ($u['ready'] ?? null) === false && in_array('edition-private', array_column($u['problems'] ?? [], 'reason'), true), 'still not taken back: 2027 was stopped before that switch, and would come back live, not stopped');

// ------------------------------------------------- without WGE_VIEW_ORIGIN: no such way, as before

$port2 = $start(array_diff_key($env, ['WGE_VIEW_ORIGIN' => 1]));
[$s1, , $b1] = $browse('GET', '/_view/2027/', [], $port2);
[$s2, , $b2] = $browse('GET', '/api/ping', [], $port2);
check($s1 === 403 && $s1 === $s2 && $b1 === $b2, 'without WGE_VIEW_ORIGIN, /_view/ is the front\'s, refused unsigned as any other way');
[$s, , $b] = $request('GET', '/api/editions', null, $port2);
check($s === 200 && ($b['editions'][0]['visibility'] ?? null) !== null, 'and the list still says how each is shown');
check(!array_key_exists('viewLink', $b) && !array_key_exists('viewOff', $b), 'none private and the way not asked for: nothing of it in the list (as before)');
$port4 = $start(['WGE_VIEW_ORIGIN' => 'https://preview.fest.example', 'WGE_VIEW_LINK' => 'https://front.example/site-editor/view/{id}'] + $env);
[, , $b] = $request('GET', '/api/editions', null, $port4);
check(($b['viewOff'] ?? null) === 'same-host' && !array_key_exists('viewLink', $b), 'the way of viewing off for the same host: the list says so (same-host), and gives no way in');
$port5 = $start(['WGE_VIEW_LINK' => 'https://front.example/site-editor/view/{id}'] + $env);
[, , $b] = $request('GET', '/api/editions', null, $port5);
check(($b['viewLink'] ?? null) === 'https://front.example/site-editor/view/{id}' && !array_key_exists('viewOff', $b), 'with WGE_VIEW_LINK and the way on: the list gives the front\'s way in');
$port6 = $start(array_diff_key(['WGE_VIEW_LINK' => 'https://front.example/site-editor/view/{id}'] + $env, ['WGE_VIEW_ORIGIN' => 1]));
[, , $b] = $request('GET', '/api/editions', null, $port6);
check(($b['viewOff'] ?? null) === 'origin-missing', 'WGE_VIEW_LINK without WGE_VIEW_ORIGIN: the list says the way of viewing is missing');
foreach (['https://front.example/view/', 'https://front.example/{id}/{id}', 'javascript:{id}', 'https://front.example/ {id}'] as $bad) {
    [$code, , $err] = $cli(['--rebuild'], ['WGE_VIEW_LINK' => $bad]);
    check($code === 1 && str_contains($err, 'WGE_VIEW_LINK'), "a WGE_VIEW_LINK not of the form is refused: {$bad}");
}
[$code, , $err] = $cli(['--rebuild'], ['WGE_VIEW_ORIGIN' => 'http://view.fest.example']);
check($code === 1 && str_contains($err, 'WGE_VIEW_ORIGIN'), 'a WGE_VIEW_ORIGIN that is not https is refused');

// ------------------------------------------------- on the origin of the place being prepared: off

$port3 = $start(['WGE_VIEW_ORIGIN' => 'https://preview.fest.example'] + $env);
[$s1, , $b1] = $browse('GET', '/_view/2027/', ['host' => 'preview.fest.example'], $port3);
[$s2, , $b2] = $browse('GET', '/api/ping', ['host' => 'preview.fest.example'], $port3);
check($s1 === 403 && $s1 === $s2 && $b1 === $b2, 'WGE_VIEW_ORIGIN on the origin of WGE_PREVIEW_URL: the way of viewing is off (the front\'s, as without it)');
check(str_contains((string) file_get_contents($tmp . '/server.log'), 'WGE_VIEW_ORIGIN is the host of WGE_PREVIEW_URL'), 'and the log says why');
[$s] = $request('GET', '/api/ping', null, $port3);
check($s === 200, 'the editor goes on');
[$code, , $err] = $cli(['--rebuild'], ['WGE_VIEW_ORIGIN' => 'https://fest.example']);
check($code === 0 && str_contains($err, 'WGE_VIEW_ORIGIN is the host of WGE_SITE_URL'), 'on the site\'s host too: the command line says so, and goes on');
[$code, , $err] = $cli(['--rebuild'], ['WGE_VIEW_ORIGIN' => 'https://preview.fest.example', 'WGE_PREVIEW_URL' => 'http://preview.fest.example/']);
check($code === 0 && str_contains($err, 'WGE_VIEW_ORIGIN is the host of WGE_PREVIEW_URL'), 'the same host by another scheme is the same host');

// ------------------------------------------------- the way of viewing answers before the live edition is opened

$liveTheme = $data . '/editions/2029/theme.json';
file_put_contents($liveTheme, '{');
[$s1] = $get('/api/ping');
[$s2, , $b2] = $browse('GET', '/_view/2027/');
[$s3] = $browse('GET', '/_view/nothing-here/');
check($s1 === 503 && $s2 === 404 && $s3 === 404 && $b2 === $closed, 'with the live edition not served (a broken theme), the way of viewing still answers: it never opens the live one');
unlink($liveTheme);
[$s1] = $get('/api/ping');
check($s1 === 200, 'served again');
[$code, $r] = $cli(['--edition-visibility-check']);
check($code === 0 && ($r['ok'] ?? null) === true && ($r['privateFolders'] ?? null) === [], 'the check at the end: every edition as its state\'s own, nothing left (0)');

fwrite(STDOUT, 'php ' . PHP_VERSION . " (edition visibility): {$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
