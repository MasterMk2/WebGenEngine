<?php
// Tests for the editions (docs/design/editions.md, stage 1): the entry behind a front
// (trusted-front.php) is run with PHP's built-in server and called as a front calls it, with
// svc-auth signatures; the command line (--edition-create, --rebuild, --cron) is run as the
// operator runs it. Run: php packages/server/test-editions.php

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
$tmp = sys_get_temp_dir() . '/wge-editions-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0775, true);
mkdir($tmp . '/site', 0775, true);
$key = random_bytes(32);
file_put_contents($tmp . '/key', bin2hex($key));
$client = 'front-test';
$env = [
    'WGE_SVC_KEY_FILE' => $tmp . '/key',
    'WGE_SVC_CLIENT' => $client,
    'WGE_DATA' => $tmp . '/data',
    'WGE_SITE_DIR' => $tmp . '/site',
    'WGE_SITE_URL' => 'https://fest.example/',
    'WGE_SITE_NAME' => '合成の祭',
    'WGE_BLOG_TITLE' => '合成の祭ブログ',
    'WGE_PREVIEW_URL' => 'https://preview.fest.example/',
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
register_shutdown_function(static function () use (&$server, $tmp): void {
    if ($server !== null) {
        proc_terminate($server);
    }
    $rm = static function (string $dir) use (&$rm): void {
        foreach (scandir($dir) ?: [] as $n) {
            if ($n !== '.' && $n !== '..') {
                is_dir("{$dir}/{$n}") && !is_link("{$dir}/{$n}") ? $rm("{$dir}/{$n}") : @unlink("{$dir}/{$n}");
            }
        }
        @rmdir($dir);
    };
    $rm($tmp);
});

/**
 * A request as the front sends it, signed for $signFor (the path itself unless told).
 *
 * @return array{0: int, 1: string, 2: array<string, mixed>|null}
 */
$request = static function (string $method, string $path, ?array $json = null, ?string $signFor = null, array $more = []) use ($key, $client, &$port): array {
    $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $actor = 'tester';
    $headers = [
        'x-svc-client' => $client,
        'x-svc-timestamp' => $ts,
        'x-svc-nonce' => $nonce,
        'x-svc-actor' => $actor,
        'x-svc-signature' => SvcAuth::sign($key, $client, $method, $signFor ?? $path, $ts, $nonce, $actor, $body),
    ];
    if ($json !== null) {
        $headers += ['content-type' => 'application/json', 'x-wge-request' => '1'];
    }
    $headers = $more + $headers;
    $lines = [];
    foreach ($headers as $name => $value) {
        if ($value !== null) {
            $lines[] = $name . ': ' . $value;
        }
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 20]]);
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

/** @return array{0: int, 1: string, 2: string} exit code, standard output, standard error */
$cli = static function (array $args, array $more = []) use ($entry, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY, $entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};

/** Every file under $dir, by path, with its SHA-256: what was written, byte for byte. */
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

// A page from the site's root to the other, a picture the editor put in, and a page of a post.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$top = static fn (string $name, string $img = ''): string => "<Section>\n  <Heading level=\"1\">{$name}</Heading>\n  <Text><Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/\">ブログ</Link>・<Link href=\"/\">トップ</Link></Text>\n" . ($img === '' ? '' : "  <Image src=\"{$img}\" alt=\"会場\" />\n") . "</Section>\n";
$info = "<Section>\n  <Heading level=\"1\">案内</Heading>\n  <Text><Link href=\"/index.html\">トップへ</Link>・<Link href=\"/\">トップ</Link></Text>\n</Section>\n";
$header = "<Nav current=\"auto\">\n  <NavLink href=\"/\">トップ</NavLink>\n  <NavLink href=\"/info/a.html\">案内</NavLink>\n</Nav>\n";
$publishPage = static function (string $prefix, string $id, string $source, array $meta) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source, 'meta' => $meta]);
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
$publishPart = static function (string $prefix, string $id, string $source) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source]);
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};

// ------------------------------------------------- without editions: as before

[$status, , $ping0] = $get('/api/ping');
check($status === 200 && ($ping0['site'] ?? null) === true && !array_key_exists('edition', $ping0), 'without editions, ping says nothing of them');
[$s1, $b1] = $get('/api/editions');
[$s2, $b2] = $get('/api/no-such-way');
check($s1 === $s2 && $b1 === $b2 && $s1 === 404, 'without editions, GET /api/editions is answered as any way the API does not have');
[$status, $body] = $get('/e/2027/api/ping');
check($status === 404 && $body === "not found\n", 'without editions, /e/… is not found, as before');
check($publishPage('', 'top', $top('合成の祭'), ['title' => 'トップ', 'path' => 'index.html']), 'the live site: its first page');
check($publishPage('', 'info', $info, ['title' => '案内', 'path' => 'info/a.html']), 'the live site: a page one folder down');
check($publishPart('', 'part-header', $header), 'the live site: its header');
check($publishPage('', 'hello', "<Text>こんにちは</Text>\n", ['title' => 'はじめまして', 'date' => '2026-12-01']), 'the live site: a post');
$live0 = $snapshot($tmp . '/site');
check(isset($live0['index.html'], $live0['info/a.html'], $live0['sitemap.xml'], $live0['blog/feed.xml']), 'the live site has its pages, its sitemap and its feed');
check(!str_contains((string) file_get_contents($tmp . '/site/index.html'), 'name="robots"'), 'the live site says nothing to robots');

// A look at what a copy of the site as it is would take (editions.md §8): before the ledger is made,
// and it makes none.
[$code, $out, $err] = $cli(['--edition-create', '2027', '--label', 'x', '--first', '2026', '--first-label', '2026 年のサイト', '--copy-from', '2026', '--dry-run']);
$plan = json_decode($out, true);
check($code === 0 && is_array($plan) && [$plan['from'], $plan['pages'], $plan['parts'], $plan['posts'], $plan['media']] === ['2026', 2, 1, 1, 0], 'a look at a copy of the site as it is, on the command line: ' . $out . $err);
$noLedger = new PDO('sqlite:' . $tmp . '/data/wge.sqlite');
check($noLedger->query("SELECT 1 FROM sqlite_master WHERE name = 'editions'")->fetchColumn() === false && !is_dir($tmp . '/data/editions') && $snapshot($tmp . '/site') === $live0, 'and it makes no ledger, no folder, and changes nothing of the site');
unset($noLedger);

// ------------------------------------------------- making an edition on the command line

[$code, , $err] = $cli(['--edition-create', '2027', '--label', '2027 年のサイト']);
check($code === 1 && str_contains($err, 'first-needed') && !is_dir($tmp . '/data/editions/2027'), 'the first time, the site as it is must be named too; nothing is made without');
[$code, , $err] = $cli(['--edition-create', 'Bad!', '--label', 'x', '--first', '2026', '--first-label', '2026 年のサイト']);
check($code === 1 && str_contains($err, 'edition-id'), 'a bad id is refused');
[$code, $out] = $cli(['--edition-create', '2027', '--label', '2027 年のサイト', '--first', '2026', '--first-label', '2026 年のサイト', '--site-name', '合成の祭 2027']);
check($code === 0 && str_contains($out, 'made the edition 2027'), 'an edition is made on the command line');
$settings = json_decode((string) file_get_contents($tmp . '/data/editions/2027/site.json'), true);
check($settings === ['name' => '合成の祭 2027', 'blogTitle' => '合成の祭ブログ'], "its site.json: the name given, the rest the live one's");
check(is_file($tmp . '/data/editions/2027/wge.sqlite') && is_dir($tmp . '/data/editions/2027/site'), 'its database and the folder it is written to');
check($snapshot($tmp . '/site') === $live0, 'making it changes nothing of the live site');
[$code, , $err] = $cli(['--edition-create', '2027', '--label', 'again']);
check($code === 1 && str_contains($err, 'edition-exists'), 'an id taken is refused');

[$status, , $list] = $get('/api/editions');
check($status === 200 && array_map(static fn (array $e): array => [$e['id'], $e['label'], $e['state'], $e['url']], $list['editions'] ?? []) === [['2026', '2026 年のサイト', 'live', 'https://fest.example/'], ['2027', '2027 年のサイト', 'preparing', 'https://preview.fest.example/2027/']], 'GET /api/editions lists them, the live one first, with where each is seen');
[$status, , $ping1] = $get('/api/ping');
$withoutEdition = $ping1;
unset($withoutEdition['edition']);
check($status === 200 && $ping1['edition'] === ['id' => '2026', 'label' => '2026 年のサイト', 'state' => 'live'] && $withoutEdition === $ping0, 'ping says which edition, and nothing else changes');
[, $b1] = $get('/e/2026/api/ping');
[, $b2] = $get('/api/ping');
check($b1 === $b2, '/e/<the live one> is the live one');
[$status, , $ping27] = $get('/e/2027/api/ping');
check($status === 200 && $ping27['edition'] === ['id' => '2027', 'label' => '2027 年のサイト', 'state' => 'preparing'] && $ping27['siteName'] === '合成の祭 2027' && $ping27['siteUrl'] === 'https://preview.fest.example/2027/', "/e/2027 is the edition being prepared, with its own settings and address");
[$status, , $pages] = $get('/e/2027/api/pages');
check($status === 200 && $pages['pages'] === [] && $pages['sitePages'] === [], 'it starts with nothing: no page of the live one is in it');

// ------------------------------------------------- publishing in it

[$status, , $media] = $post('/e/2027/api/media', ['data' => base64_encode($png)]);
check($status === 200 && str_starts_with($media['src'] ?? '', '../media/'), 'a picture is kept for it');
$picture = substr($media['src'] ?? '', strlen('../media/'));
check($publishPage('/e/2027', 'top', $top('合成の祭 2027', $media['src'] ?? ''), ['title' => 'トップ 2027', 'path' => 'index.html']), 'its first page is published');
check($publishPage('/e/2027', 'info', $info, ['title' => '案内 2027', 'path' => 'info/a.html']), 'a page one folder down');
check($publishPart('/e/2027', 'part-header', $header), 'its header');
check($publishPage('/e/2027', 'news', "<Text>準備中</Text>\n", ['title' => 'お知らせ', 'date' => '2026-12-04']), 'a post');
$preview = $tmp . '/data/editions/2027/site';
$written = $snapshot($preview);
check(isset($written['index.html'], $written['info/a.html'], $written['blog/index.html'], $written['blog/news/index.html'], $written['media/' . $picture]), 'it is written to its own folder: pages, the blog, the picture');
check(!isset($written['sitemap.xml']) && !isset($written['blog/feed.xml']), 'no sitemap and no feed for an edition being prepared');
foreach (['index.html', 'info/a.html', 'blog/index.html', 'blog/news/index.html'] as $page) {
    $html = (string) file_get_contents($preview . '/' . $page);
    check(str_contains($html, "<title>") && preg_match('#<title>[^<]*</title>\n<meta name="robots" content="noindex, nofollow">#', $html) === 1, "{$page} says noindex first");
}
// Its pages are titled with its own name (rendering.md §5.2): its top page with the name alone.
$titleIn = static fn (string $page): ?string => preg_match('#<title>([^<]*)</title>#', (string) file_get_contents($preview . '/' . $page), $m) === 1 ? $m[1] : null;
$titles27 = array_map($titleIn, ['index.html', 'info/a.html', 'blog/index.html', 'blog/news/index.html']);
check($titles27 === ['合成の祭 2027', '案内 2027 – 合成の祭 2027', '合成の祭ブログ – 合成の祭 2027', 'お知らせ – 合成の祭 2027'], 'its pages are titled with its own name: ' . json_encode($titles27, JSON_UNESCAPED_UNICODE));
check(!str_contains((string) file_get_contents($preview . '/blog/index.html'), 'feed.xml'), 'its blog offers no feed');
check(str_contains((string) file_get_contents($preview . '/index.html'), '<link rel="canonical" href="https://preview.fest.example/2027/">'), 'its pages are at its own address');
check($snapshot($tmp . '/site') === $live0, 'publishing in it changes nothing of the live site, byte for byte');

// Every address a page writes reaches a file of the edition's own folder (site.md §3.1): it can be
// written anywhere, as a past one will be under the site's folder.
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
foreach (['index.html', 'info/a.html', 'blog/index.html', 'blog/news/index.html'] as $page) {
    $missing = $reach($preview, $page);
    check($missing === [], "every address in {$page} reaches a file of the edition's folder" . ($missing === [] ? '' : ': ' . implode(' ', $missing)));
}
check(str_contains((string) file_get_contents($preview . '/info/a.html'), 'href="../index.html"'), 'an address from the root is written relative to the page');

[$status] = $get('/e/2027/media/' . $picture);
check($status === 200, 'its picture is served for its editor');
[$status] = $get('/media/' . $picture);
check($status === 404, "the live one's editor has no such picture");
[$status, , $theme] = $get('/e/2027/source/theme.json');
check($status === 200 && is_array($theme), 'its theme for the preview');
[$status, $html] = $get('/e/2027/editor/index.html');
check($status === 200 && str_contains($html, 'editor.mjs'), 'its editor is served under /e/2027/');
$audit = (string) file_get_contents($tmp . '/data/audit.jsonl');
check(str_contains($audit, '"path":"/e/2027/api/pages/top/publish"'), 'who changed what in it is kept with /e/2027 in the path');

// ------------------------------------------------- signatures and unknown editions

[$status] = $request('GET', '/e/2026/api/ping', null, '/e/2027/api/ping');
check($status === 403, 'a request signed for one edition is refused for another');
[$status] = $request('GET', '/e/2027/api/ping', null, '/api/ping');
check($status === 403, 'a request signed without /e/<id> is refused with it');
[$status, $body] = $get('/e/nope/api/ping');
check($status === 404 && $body === "not found\n", 'an edition that is not there is not found');
[$status] = $get('/e/2027/../api/ping');
check($status === 404, 'no way out of an edition');

// ------------------------------------------------- making one through the front

[$status, , $body] = $request('POST', '/api/editions', ['id' => '2028', 'label' => 'x'], null, ['x-wge-request' => null]);
check($status === 403, 'POST /api/editions wants the header the editor sends');
[$status, , $body] = $post('/api/editions', ['id' => '2027', 'label' => 'x']);
check($status === 409 && $body['reason'] === 'edition-exists', 'an id taken is refused');
[$status, , $body] = $post('/api/editions', ['id' => 'Bad!', 'label' => 'x']);
check($status === 422 && $body['reason'] === 'edition-id', 'a bad id is refused');
[$status, , $body] = $post('/api/editions', ['id' => '2029', 'label' => ""]);
check($status === 422 && $body['reason'] === 'edition-label', 'a name tag is needed');
[$status, , $body] = $post('/api/editions', ['id' => '2029', 'label' => '2029', 'site' => ['langs' => 'ja,fr']]);
check($status === 422 && $body['reason'] === 'site-settings' && !is_dir($tmp . '/data/editions/2029'), 'settings are checked as the environment is, and nothing is made when they are wrong');
[$status, , $body] = $post('/api/editions', ['id' => '2029', 'label' => '2029', 'site' => ['colour' => 'red']]);
check($status === 422 && $body['reason'] === 'site-settings', 'an unknown setting is refused');
[$status, , $body] = $post('/api/editions', ['id' => '2029', 'label' => '2029', 'filesFrom' => 'nope']);
check($status === 404 && $body['reason'] === 'edition-unknown', 'files from an edition that is not there');
copy(dirname(__DIR__) . '/source/theme.default.json', $tmp . '/data/theme.json');
[$status, , $body] = $post('/api/editions', ['id' => '2028', 'label' => '2028 年のサイト', 'filesFrom' => '2026', 'site' => ['name' => '合成の祭 2028']]);
unlink($tmp . '/data/theme.json');
check($status === 200 && $body['edition']['id'] === '2028' && count($body['editions']) === 3, 'an edition is made through the front');
check(is_file($tmp . '/data/editions/2028/theme.json') && !is_file($tmp . '/data/editions/2028/types.json'), "the operator's files are copied from the edition named, those it has");
$lines = array_filter(explode("\n", (string) file_get_contents($tmp . '/data/audit.jsonl')));
check(str_contains((string) end($lines), '"path":"/api/editions"'), 'making one is kept in who changed what');
// Renaming one is a server on its own's (edition-rename.md §2): behind a front it is answered as any
// way the front does not have, and nothing changes (the front keeps the editions' ids).
[$s1, , $b1] = $post('/api/editions/2028/rename', ['label' => 'x', 'id' => '2031']);
[$s2, , $b2] = $post('/api/editions/2028/no-such-way', ['label' => 'x', 'id' => '2031']);
[, , $listAfter] = $get('/api/editions');
check($s1 === $s2 && $b1 === $b2 && in_array($s1, [403, 404], true) && (array_column($listAfter['editions'] ?? [], 'label', 'id')['2028'] ?? null) === '2028 年のサイト' && array_filter($listAfter['editions'] ?? [], static fn (array $e): bool => array_key_exists('renamedFrom', $e)) === [], 'POST /api/editions/<id>/rename behind a front: as a way it does not have, nothing renamed: ' . json_encode([$s1, $b1, $s2, $b2], JSON_UNESCAPED_UNICODE));
$renames = (new PDO('sqlite:' . $tmp . '/data/wge.sqlite'))->query("SELECT 1 FROM sqlite_master WHERE name = 'edition_renames'")->fetchColumn();
check($renames === false, 'and no table of old ids made');
// The key a server on its own checks an edition's writes against (X-WGE-Edition-Key, edition-rename.md
// §8.2) is not a front's: one sent through it changes nothing of the answer, and the list says no key.
[, , $got] = $get('/api/editions/2028/settings');
[$s1, , $b1] = $request('POST', '/api/editions/2028/settings', ['settings' => $got['settings'] ?? [], 'expectedHash' => $got['hash'] ?? null], null, ['x-wge-edition-key' => '1-aaaaaaaaaaaa']);
check($s1 === 200 && ($b1['ok'] ?? null) === true && array_filter($listAfter['editions'] ?? [], static fn (array $e): bool => array_key_exists('key', $e)) === [], 'behind a front an edition\'s key is not asked for: a write with another\'s is as before: ' . json_encode([$s1, $b1], JSON_UNESCAPED_UNICODE));
[$s1, , $b1] = $request('POST', '/api/editions', ['copy' => ['from' => '2027'], 'dryRun' => true], null, ['x-wge-edition-key' => '1-aaaaaaaaaaaa']);
check($s1 === 200 && ($b1['dryRun'] ?? null) === true, 'nor for the edition a new one copies from: as before: ' . json_encode([$s1, $b1], JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- one that cannot be served stops no other

[$status] = $post('/api/editions', ['id' => '2030', 'label' => '2030']);
file_put_contents($tmp . '/data/editions/2030/site.json', '{"name": 3}');
[$status, $body] = $get('/e/2030/api/ping');
check($status === 503 && $body === "not configured\n", 'an edition whose settings are wrong is not served');
[$status] = $get('/api/ping');
[$status2] = $get('/e/2027/api/ping');
check($status === 200 && $status2 === 200, 'the others are');
[$code, $out, $err] = $cli(['--rebuild']);
check($code === 1 && str_contains($out, 'edition 2026: wrote') && str_contains($out, 'edition 2027: wrote') && str_contains($out, 'edition 2028: wrote') && str_contains($err, 'edition 2030'), '--rebuild writes every edition, and says which could not be');
check($snapshot($tmp . '/site') === $live0, 'writing the live one again gives the same bytes');
[$code, $out] = $cli(['--rebuild', '--edition', '2027']);
check($code === 0 && substr_count($out, 'wrote') === 1 && str_contains($out, 'edition 2027'), '--rebuild --edition writes the one named');
// Its pages as the version before 2026-12-12 wrote them, their <title> their own title (their
// og:title), without its name (rendering.md §5.2): --rebuild writes each again.
$prepared27 = $snapshot($preview);
$retitled27 = [];
foreach (array_keys($prepared27) as $page) {
    $html = str_ends_with($page, '.html') ? (string) file_get_contents($preview . '/' . $page) : '';
    if (preg_match('#<meta property="og:title" content="([^"]*)">#', $html, $og) === 1 && preg_match('#<title>[^<]*</title>#', $html, $t) === 1 && $t[0] !== '<title>' . $og[1] . '</title>') {
        file_put_contents($preview . '/' . $page, str_replace($t[0], '<title>' . $og[1] . '</title>', $html));
        $retitled27[] = $page;
    }
}
[$code] = $cli(['--rebuild', '--edition', '2027']);
check($code === 0 && count($retitled27) >= 4 && $snapshot($preview) === $prepared27, 'an edition being prepared: --rebuild writes the title of every page written before: ' . implode(' ', $retitled27));
[$code, , $err] = $cli(['--rebuild', '--edition', 'nope']);
check($code === 1 && str_contains($err, 'no edition nope'), '--rebuild --edition of one that is not there');
[$code, , $err] = $cli(['--cron']);
check($code === 1 && str_contains($err, 'edition 2030'), '--cron says which edition could not be opened');
$db = new PDO('sqlite:' . $tmp . '/data/wge.sqlite');
$report = json_decode((string) $db->query('SELECT report FROM cron_runs ORDER BY started_at DESC LIMIT 1')->fetchColumn(), true);
check(isset($report['editions']['2027'], $report['editions']['2028']) && !isset($report['editions']['2030']) && count($report['errors'] ?? []) === 1, "cron's record: each edition being prepared, and the one that could not be opened");
check(is_dir($tmp . '/data/editions/2027/backups'), "an edition's daily backup is in its own folder");

// ------------------------------------------------- a past edition is read, never written

$db->exec("UPDATE editions SET state = 'past', archive_path = '2025' WHERE id = '2028'");
[$status, , $body] = $get('/e/2028/api/ping');
check($status === 200 && $body['edition']['state'] === 'past' && $body['siteUrl'] === 'https://fest.example/2025/', 'a past edition is seen under the site, in its folder');
[$status, , $body] = $post('/e/2028/api/pages/top/load', ['initialSource' => '', 'meta' => ['title' => 't', 'path' => 'index.html']]);
check($status === 409 && $body['reason'] === 'edition-past', 'nothing is written to a past edition');
[$status] = $get('/e/2028/api/pages');
check($status === 200, 'it is read');
check($db->query("SELECT COUNT(*) FROM editions WHERE state = 'live'")->fetchColumn() === 1, 'one live edition');
$twoLive = false;
try {
    $db->exec("UPDATE editions SET state = 'live' WHERE id = '2027'");
} catch (\PDOException) {
    $twoLive = true;
}
check($twoLive, 'the database keeps it to one live edition');

// ------------------------------------------------- a copy of the first edition (editions.md §8)

// The first edition's own rows (its pages and what it wrote), apart from the server's.
$firstRows = static function () use ($tmp): array {
    $pdo = new PDO('sqlite:' . $tmp . '/data/wge.sqlite');
    $out = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT IN ('editions', 'svc_nonces', 'cron_runs', 'edition_switches', 'moved_pages') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $out[$table] = $pdo->query('SELECT * FROM "' . $table . '"')->fetchAll(PDO::FETCH_ASSOC);
    }
    return $out;
};
$rowsBefore = $firstRows();
$liveBefore = $snapshot($tmp . '/site');
[$code, $out, $err] = $cli(['--edition-create', '2031', '--label', '2031 年のサイト', '--copy-from', '2026']);
check($code === 0 && str_contains($out, 'made the edition 2031') && str_contains($out, '"pages": 2'), 'an edition made as a copy of the first one, on the command line: ' . $out . $err);
check($firstRows() === $rowsBefore && $snapshot($tmp . '/site') === $liveBefore, 'the first edition is the same, row for row, and so is the live site');
[$status, , $pages] = $get('/e/2031/api/pages');
$ids = array_column($pages['sitePages'] ?? [], 'published', 'id');
ksort($ids);
check($status === 200 && $ids === ['info' => false, 'top' => false] && ($pages['pages'] ?? null) === [], 'its pages are the live one\'s, as drafts; the post stays with the live one');
$ok = true;
foreach (['part-header', 'top', 'info'] as $id) {
    [$s] = $post('/e/2031/api/pages/' . $id . '/publish', ['revision' => 0]);
    $ok = $ok && $s === 200;
}
$copyDir = $tmp . '/data/editions/2031/site';
check($ok && is_file($copyDir . '/index.html') && is_file($copyDir . '/info/a.html'), 'published there, in its own folder');
foreach (['index.html', 'info/a.html'] as $page) {
    $missing = $reach($copyDir, $page);
    check($missing === [], "every address in the copy's {$page} reaches a file of its folder" . ($missing === [] ? '' : ': ' . implode(' ', $missing)));
}
check($snapshot($tmp . '/site') === $liveBefore, 'and the live site is still the same');

// ------------------------------------------------- the ledger's writes wait for another's write lock (operations.md §8.2.2)

// Each transaction takes the write lock first (BEGIN IMMEDIATE): one that read first (the table
// there already, CREATE TABLE IF NOT EXISTS) would fail at once with "database is locked" while
// another process held it. Called on Editions itself, on a database of its own.
require_once __DIR__ . '/PageStore.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/Editions.php';
require_once __DIR__ . '/test-db-open.php';
if (TestDb::sqliteOnly('the ledger\'s writes that wait for another process\'s write lock')) {
    $txData = $tmp . '/txn-data';
    $txSite = $tmp . '/txn-site';
    mkdir($txData, 0775, true);
    mkdir($txSite, 0775, true);
    $txFile = $txData . '/wge.sqlite';
    $txHook = null;
    $txDb = new PDO('sqlite:' . $txFile);
    $txDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // Shorter than Db::BUSY_MS, longer than the lock held below.
    $txDb->exec('PRAGMA busy_timeout = 3000');
    $tx = new \WebGenEngine\Server\Editions($txDb, $txData, $txSite, 'https://fest.example/', testHook: static function (string $point) use (&$txHook): void {
        if ($point === 'create' && $txHook !== null) {
            $run = $txHook;
            $txHook = null;
            $run();
        }
    });
    $txEnv = static fn (string $key): string => '';
    $txSays = static fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // $work run while another process holds the write lock for $ms: what it gave (or the message of what it threw), how long it took, what the other said.
    $txLocked = static function (Closure $work, int $ms = 300) use ($txFile): array {
        $held = TestDb::holdLock($txFile, $ms);
        $t = hrtime(true);
        try {
            $out = $work();
        } catch (\Throwable $e) {
            $out = 'threw: ' . $e->getMessage();
        }
        $took = (hrtime(true) - $t) / 1e9;
        return [$out, $took, TestDb::endLock($held)];
    };
    $txState = static fn (): array => array_column($txDb->query('SELECT id, state FROM editions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'state', 'id');
    // Null when the connection is left in no transaction: a plain write, then a transaction of its own, go through.
    $txFree = static function () use ($txDb): ?string {
        try {
            $txDb->exec('CREATE TABLE IF NOT EXISTS txn_probe (n INTEGER)');
            $txDb->exec('INSERT INTO txn_probe VALUES (1)');
            $txDb->exec('BEGIN IMMEDIATE');
            $txDb->exec('INSERT INTO txn_probe VALUES (2)');
            $txDb->exec('COMMIT');
            return null;
        } catch (\Throwable $e) {
            try {
                $txDb->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            return $e->getMessage();
        }
    };
    // Every table of the database (but the probe's) and its rows: what a failure taken back must leave as it was.
    $txLedger = static function () use ($txDb): array {
        $out = [];
        foreach ($txDb->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name <> 'txn_probe' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $out[$table] = $txDb->query('SELECT * FROM "' . $table . '" ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
        }
        return $out;
    };
    // Whether $table in $ledger has a row with the values in $match (compared as text, null as '').
    $txHas = static function (array $ledger, string $table, array $match): bool {
        $want = array_map('strval', $match);
        foreach ($ledger[$table] ?? [] as $row) {
            if (array_map('strval', array_intersect_key($row, $want)) == $want && count(array_intersect_key($row, $want)) === count($want)) {
                return true;
            }
        }
        return false;
    };
    // $run given an $also that notes the ledger then throws: what was thrown, the ledger while it ran, the ledger after.
    $txFailIn = static function (Closure $run) use ($txLedger): array {
        $during = null;
        $thrown = null;
        try {
            $run(static function () use (&$during, $txLedger): void {
                $during = $txLedger();
                throw new \RuntimeException('made to fail in also');
            });
        } catch (\Throwable $e) {
            $thrown = $e->getMessage();
        }
        return [$thrown, $during, $txLedger()];
    };

    // The ledger and the tables of the switches and of the folders, made before any lock is held: each
    // transaction below reads first then (CREATE TABLE IF NOT EXISTS reads a table there).
    [$s] = $tx->create(['id' => 'b', 'label' => 'B', 'first' => ['id' => 'a', 'label' => 'A']], $txEnv);
    [$s2] = $tx->create(['id' => 'c', 'label' => 'C'], $txEnv);
    $tx->recordSwitch('a', 'b', 'y2026', [], $tx->nextSwitch());
    $tx->recordFolders('b', 'fb', [], $tx->nextSwitch());
    check($s === 200 && $s2 === 200 && $txState() === ['a' => 'past', 'b' => 'live', 'c' => 'preparing'], 'the ledger made: ' . $txSays($txState()));
    // The states (id => [state, archive path]) and the folders as a step starts from, set by hand: no step hangs on the one before.
    $txSet = static function (array $states, array $folders) use ($txDb): void {
        $txDb->exec("UPDATE editions SET state = 'preparing', archive_path = NULL");
        $q = $txDb->prepare('UPDATE editions SET state = ?, archive_path = ? WHERE id = ?');
        foreach ($states as $id => [$state, $archive]) {
            $q->execute([$state, $archive, $id]);
        }
        $txDb->exec('DELETE FROM edition_folders');
        $q = $txDb->prepare('INSERT INTO edition_folders (id, folder, since) VALUES (?, ?, 1)');
        foreach ($folders as $id => $folder) {
            $q->execute([$id, $folder]);
        }
    };

    // make (create): held longer, as it does some work (the new edition's database) before its transaction.
    [[$s, $body], $took, $err] = $txLocked(static fn (): array => $tx->create(['id' => 'm', 'label' => 'M'], $txEnv), 1000);
    check($s === 200 && ($txState()['m'] ?? null) === 'preparing' && $took >= 0.15 && $err === '', 'an edition made while another holds the write lock waits and is made: ' . $txSays([$s, $body['reason'] ?? null, $took, $err]));

    // recordSwitch and recordUndo (its first statement a write).
    $txSet(['a' => ['live', null]], []);
    [$out, $took, $err] = $txLocked(static fn () => $tx->recordSwitch('a', 'b', 'y2026', [], $tx->nextSwitch()));
    check($out === null && array_intersect_key($txState(), ['a' => 1, 'b' => 1]) === ['a' => 'past', 'b' => 'live'] && $took >= 0.15 && $err === '', 'recordSwitch waits for the lock: ' . $txSays([$out, $took, $err, $txState()]));
    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], []);
    [$out, $took, $err] = $txLocked(static fn () => $tx->recordUndo($tx->nextSwitch() - 1, 'a', 'b'));
    check($out === null && array_intersect_key($txState(), ['a' => 1, 'b' => 1]) === ['a' => 'live', 'b' => 'preparing'] && $took >= 0.15 && $err === '', 'recordUndo waits for the lock: ' . $txSays([$out, $took, $err, $txState()]));

    // recordFolders and recordFoldersUndo: the live one in its own folder and back.
    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], []);
    [$out, $took, $err] = $txLocked(static fn () => $tx->recordFolders('b', 'fb', [], $tx->nextSwitch()));
    check($out === null && $tx->folders() === ['b' => 'fb'] && $took >= 0.15 && $err === '', 'recordFolders waits for the lock: ' . $txSays([$out, $took, $err, $tx->folders()]));
    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], ['b' => 'fb']);
    [$out, $took, $err] = $txLocked(static fn () => $tx->recordFoldersUndo($tx->nextSwitch() - 1, 'b'));
    check($out === null && $tx->folders() === [] && $took >= 0.15 && $err === '', 'recordFoldersUndo waits for the lock: ' . $txSays([$out, $took, $err, $tx->folders()]));

    // recordFolderSwitch and recordFolderSwitchUndo (its first statement a write): b in its folder, c made live in its own.
    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], ['b' => 'fb']);
    [$out, $took, $err] = $txLocked(static fn () => $tx->recordFolderSwitch('b', 'c', 'fb', 'fc', [], $tx->nextSwitch()));
    check($out === null && array_intersect_key($txState(), ['b' => 1, 'c' => 1]) === ['b' => 'past', 'c' => 'live'] && $tx->folders() === ['b' => 'fb', 'c' => 'fc'] && $took >= 0.15 && $err === '', 'recordFolderSwitch waits for the lock: ' . $txSays([$out, $took, $err, $txState(), $tx->folders()]));
    $txSet(['a' => ['past', 'y2026'], 'b' => ['past', 'fb'], 'c' => ['live', null]], ['b' => 'fb', 'c' => 'fc']);
    [$out, $took, $err] = $txLocked(static fn () => $tx->recordFolderSwitchUndo($tx->nextSwitch() - 1, 'b', 'c', null));
    check($out === null && array_intersect_key($txState(), ['b' => 1, 'c' => 1]) === ['b' => 'live', 'c' => 'preparing'] && $tx->folders() === ['b' => 'fb'] && $took >= 0.15 && $err === '', 'recordFolderSwitchUndo waits for the lock: ' . $txSays([$out, $took, $err, $txState(), $tx->folders()]));

    // recordRename and forget: their first statements writes.
    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], ['b' => 'fb']);
    [$out, $took, $err] = $txLocked(static fn () => $tx->recordRename('c', 'c2', 'C2', false));
    check($out === null && ($txState()['c2'] ?? null) === 'preparing' && $took >= 0.15 && $err === '', 'recordRename waits for the lock: ' . $txSays([$out, $took, $err, $txState()]));
    [$out, $took, $err] = $txLocked(static fn () => $tx->forget('c2'));
    check($out === true && !isset($txState()['c2']) && $took >= 0.15 && $err === '', 'forget waits for the lock: ' . $txSays([$out, $took, $err, $txState()]));

    // inTransaction: what it runs reads first (as the clean-up after a folder's rename, EditionSwitch).
    $txDb->exec('CREATE TABLE IF NOT EXISTS folder_renames (old_path TEXT PRIMARY KEY, new_path TEXT NOT NULL, at INTEGER NOT NULL)');
    $txDb->exec("INSERT INTO folder_renames VALUES ('old-b', 'fb', 1)");
    [$out, $took, $err] = $txLocked(static function () use ($tx): bool {
        $dropped = false;
        $tx->inTransaction(static function () use ($tx, &$dropped): void {
            $dropped = $tx->dropFolderRename('old-b', 'fb');
        });
        return $dropped;
    });
    check($out === true && $tx->folderRenames() === [] && $took >= 0.15 && $err === '', 'inTransaction, what it runs reading first, waits for the lock: ' . $txSays([$out, $took, $err, $tx->folderRenames()]));
    check($txFree() === null, 'after them all, no transaction is left open');

    // Taken back: a failure inside leaves nothing of it, the message its own, and no transaction open.
    $txDb->exec("INSERT INTO folder_renames VALUES ('old-c', 'fb', 1)");
    $thrown = null;
    try {
        $tx->inTransaction(static function () use ($tx, $txDb): void {
            $tx->dropFolderRename('old-c', 'fb');
            $txDb->exec("INSERT INTO folder_renames VALUES ('old-d', 'fb', 2)");
            throw new \RuntimeException('made to fail inside');
        });
    } catch (\Throwable $e) {
        $thrown = $e->getMessage();
    }
    $free = $txFree();
    check($thrown === 'made to fail inside' && $tx->folderRenames() === ['old-c' => 'fb'] && $free === null, 'inTransaction: a failure inside is taken back whole, the connection free: ' . $txSays([$thrown, $tx->folderRenames(), $free ?? null]));
    $thrown = null;
    $before = $txState();
    $n = $tx->nextSwitch();
    try {
        $tx->recordSwitch('b', 'a', 'y2027', [], $n, static function (): void {
            throw new \RuntimeException('made to fail in also');
        });
    } catch (\Throwable $e) {
        $thrown = $e->getMessage();
    }
    $free = $txFree();
    check($thrown === 'made to fail in also' && $txState() === $before && $tx->nextSwitch() === $n && $free === null, 'recordSwitch: a failure in what it also runs is taken back whole, the connection free: ' . $txSays([$thrown, $txState(), $free ?? null]));

    // The other writes of the ledger the same way (operations.md §8.2.2): what each wrote before $also
    // threw is there while it runs and gone after, the error its own, the connection free.
    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], []);
    $before = $txLedger();
    $n = $tx->nextSwitch();
    [$thrown, $during, $after] = $txFailIn(static fn (Closure $also) => $tx->recordFolders('b', 'fb', [], $n, $also));
    $was = [$txHas($during ?? [], 'edition_folders', ['id' => 'b', 'folder' => 'fb']), $txHas($during ?? [], 'edition_switches', ['n' => $n])];
    $left = [$txHas($after, 'edition_folders', ['id' => 'b']), $txHas($after, 'edition_switches', ['n' => $n])];
    $free = $txFree();
    check($thrown === 'made to fail in also' && $was === [true, true] && $left === [false, false] && $after === $before && $free === null, 'recordFolders: a failure in what it also runs is taken back whole, the connection free: ' . $txSays([$thrown, $was, $left, $after === $before, $free ?? null]));

    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], ['b' => 'fb']);
    $last = $tx->nextSwitch() - 1;
    $txDb->exec('UPDATE edition_switches SET undone_at = NULL WHERE n = ' . $last);
    $before = $txLedger();
    [$thrown, $during, $after] = $txFailIn(static fn (Closure $also) => $tx->recordFoldersUndo($last, 'b', $also));
    $was = [$txHas($during ?? [], 'edition_folders', ['id' => 'b']), $txHas($during ?? [], 'edition_switches', ['n' => $last, 'undone_at' => null])];
    $left = [$txHas($after, 'edition_folders', ['id' => 'b', 'folder' => 'fb']), $txHas($after, 'edition_switches', ['n' => $last, 'undone_at' => null])];
    $free = $txFree();
    check($thrown === 'made to fail in also' && $was === [false, false] && $left === [true, true] && $after === $before && $free === null, 'recordFoldersUndo: a failure in what it also runs is taken back whole, the connection free: ' . $txSays([$thrown, $was, $left, $after === $before, $free ?? null]));

    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], ['b' => 'fb']);
    $before = $txLedger();
    $n = $tx->nextSwitch();
    [$thrown, $during, $after] = $txFailIn(static fn (Closure $also) => $tx->recordFolderSwitch('b', 'm', 'fb', 'fm', [], $n, $also));
    $was = [$txHas($during ?? [], 'editions', ['id' => 'b', 'state' => 'past']), $txHas($during ?? [], 'editions', ['id' => 'm', 'state' => 'live']), $txHas($during ?? [], 'edition_folders', ['id' => 'm', 'folder' => 'fm']), $txHas($during ?? [], 'edition_switches', ['n' => $n])];
    $left = [$txHas($after, 'editions', ['id' => 'b', 'state' => 'past']), $txHas($after, 'editions', ['id' => 'm', 'state' => 'live']), $txHas($after, 'edition_folders', ['id' => 'm']), $txHas($after, 'edition_switches', ['n' => $n])];
    $free = $txFree();
    check($thrown === 'made to fail in also' && $was === [true, true, true, true] && $left === [false, false, false, false] && $after === $before && $free === null, 'recordFolderSwitch: a failure in what it also runs is taken back whole, the connection free: ' . $txSays([$thrown, $was, $left, $after === $before, $free ?? null]));

    $txSet(['a' => ['past', 'y2026'], 'b' => ['past', 'fb'], 'm' => ['live', null]], ['b' => 'fb', 'm' => 'fm']);
    $last = $tx->nextSwitch() - 1;
    $txDb->exec('UPDATE edition_switches SET undone_at = NULL WHERE n = ' . $last);
    $before = $txLedger();
    [$thrown, $during, $after] = $txFailIn(static fn (Closure $also) => $tx->recordFolderSwitchUndo($last, 'b', 'm', null, $also));
    $was = [$txHas($during ?? [], 'editions', ['id' => 'b', 'state' => 'live']), $txHas($during ?? [], 'editions', ['id' => 'm', 'state' => 'preparing']), $txHas($during ?? [], 'edition_folders', ['id' => 'm']), $txHas($during ?? [], 'edition_switches', ['n' => $last, 'undone_at' => null])];
    $left = [$txHas($after, 'editions', ['id' => 'b', 'state' => 'past']), $txHas($after, 'editions', ['id' => 'm', 'state' => 'live']), $txHas($after, 'edition_folders', ['id' => 'm', 'folder' => 'fm']), $txHas($after, 'edition_switches', ['n' => $last, 'undone_at' => null])];
    $free = $txFree();
    check($thrown === 'made to fail in also' && $was === [true, true, false, false] && $left === [true, true, true, true] && $after === $before && $free === null, 'recordFolderSwitchUndo: a failure in what it also runs is taken back whole, the connection free: ' . $txSays([$thrown, $was, $left, $after === $before, $free ?? null]));

    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], []);
    $last = $tx->nextSwitch() - 1;
    $txDb->exec('UPDATE edition_switches SET undone_at = NULL WHERE n = ' . $last);
    $before = $txLedger();
    [$thrown, $during, $after] = $txFailIn(static fn (Closure $also) => $tx->recordUndo($last, 'a', 'b', null, null, $also));
    $was = [$txHas($during ?? [], 'editions', ['id' => 'a', 'state' => 'live']), $txHas($during ?? [], 'editions', ['id' => 'b', 'state' => 'preparing']), $txHas($during ?? [], 'edition_switches', ['n' => $last, 'undone_at' => null])];
    $left = [$txHas($after, 'editions', ['id' => 'a', 'state' => 'past', 'archive_path' => 'y2026']), $txHas($after, 'editions', ['id' => 'b', 'state' => 'live']), $txHas($after, 'edition_switches', ['n' => $last, 'undone_at' => null])];
    $free = $txFree();
    check($thrown === 'made to fail in also' && $was === [true, true, false] && $left === [true, true, true] && $after === $before && $free === null, 'recordUndo: a failure in what it also runs is taken back whole, the connection free: ' . $txSays([$thrown, $was, $left, $after === $before, $free ?? null]));

    // recordRename sending the old id on: the table of the old ids made in it goes too, if it was not there.
    $txSet(['a' => ['past', 'y2026'], 'b' => ['live', null]], ['b' => 'fb']);
    $before = $txLedger();
    [$thrown, $during, $after] = $txFailIn(static fn (Closure $also) => $tx->recordRename('m', 'm2', 'M2', true, $also));
    $was = [$txHas($during ?? [], 'editions', ['id' => 'm2', 'label' => 'M2']), $txHas($during ?? [], 'editions', ['id' => 'm']), $txHas($during ?? [], 'edition_renames', ['old_id' => 'm', 'new_id' => 'm2'])];
    $left = [$txHas($after, 'editions', ['id' => 'm2']), $txHas($after, 'editions', ['id' => 'm', 'label' => 'M']), $txHas($after, 'edition_renames', ['old_id' => 'm'])];
    $free = $txFree();
    check($thrown === 'made to fail in also' && $was === [true, false, true] && $left === [false, true, false] && $after === $before && $free === null, 'recordRename: a failure in what it also runs is taken back whole, the connection free: ' . $txSays([$thrown, $was, $left, $after === $before, $free ?? null]));
    $gone = $tx->forget('nope');
    $free = $txFree();
    check($gone === false && $free === null, 'forget of none there: false, the connection free: ' . $txSays([$gone, $free ?? null]));
    // make: its id made an old id sent on just before (the hook), refused after its row is written.
    $txHook = static function () use ($txDb): void {
        $txDb->exec('CREATE TABLE IF NOT EXISTS edition_renames (old_id TEXT PRIMARY KEY, new_id TEXT NOT NULL, at INTEGER NOT NULL)');
        $txDb->exec("INSERT INTO edition_renames VALUES ('d', 'b', 1)");
    };
    [$s, $body] = $tx->create(['id' => 'd', 'label' => 'D'], $txEnv);
    $free = $txFree();
    check($s === 409 && ($body['reason'] ?? null) === 'edition-id-renamed' && !isset($txState()['d']) && !is_dir($txData . '/editions/d') && $free === null, 'make: refused after its row was written, the row taken back, the connection free: ' . $txSays([$s, $body, $txState(), $free ?? null]));
    $txDb->exec("DELETE FROM edition_renames WHERE old_id = 'd'");

    // The lock not had within the wait (held by a second connection until let go): the error as it
    // is, nothing run, no transaction left.
    $txOther = new PDO('sqlite:' . $txFile);
    $txOther->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $txDb->exec('PRAGMA busy_timeout = 100');
    $txOther->exec('BEGIN IMMEDIATE');
    $ran = false;
    $out = 'went through';
    try {
        $tx->inTransaction(static function () use (&$ran, $tx): void {
            $ran = true;
            $tx->dropFolderRename('old-c', 'fb');
        });
    } catch (\Throwable $e) {
        $out = ($ran ? 'ran: ' : '') . $e->getMessage();
    }
    [$s, $body] = $tx->create(['id' => 'e', 'label' => 'E'], $txEnv);
    $txOther->exec('ROLLBACK');
    unset($txOther);
    $txDb->exec('PRAGMA busy_timeout = 3000');
    check(!$ran && str_contains($out, 'locked') && !str_contains($out, 'no transaction') && $tx->folderRenames() === ['old-c' => 'fb'], 'inTransaction, the lock not had: the error is the lock\'s, nothing run: ' . $txSays($out));
    $free = $txFree();
    check($s === 500 && ($body['reason'] ?? null) === 'storage' && !isset($txState()['e']) && !is_dir($txData . '/editions/e') && $free === null, 'make, the lock not had: nothing made, its folder taken away, the connection free: ' . $txSays([$s, $body, $free ?? null]));
    [$s] = $tx->create(['id' => 'e', 'label' => 'E'], $txEnv);
    check($s === 200 && ($txState()['e'] ?? null) === 'preparing', 'and made once the lock is let go');
    unset($tx, $txDb);
}

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (editions): {$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
