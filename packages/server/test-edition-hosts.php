<?php
// Tests for the editions kept each in its own folder of the site and seen each at an address of its
// own (WGE_EDITION_URL, https://{folder}.fest.example/; docs/design/editions.md §14.11, the second
// stage): the setting's form, the address each folder makes and the hosts none may make
// (folder-host), the page at the site's top and the pages put by the move to folders sending there,
// and then a site of three years (one past at the root's way, two in folders) written again with
// the setting: its pages' canonical address, sitemap and feed at the edition's own address, the links to the other years absolute, every absolute address on a host
// of the site's; the top sending on to the address of its own; and the same site, the setting
// taken away (or empty), byte for byte as without it. The entry behind a front (trusted-front.php)
// runs with PHP's built-in server and is called as a front calls it; the command line is run as the
// operator runs it.
// Run: php packages/server/test-edition-hosts.php

declare(strict_types=1);

require __DIR__ . '/SvcAuth.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/MovedPages.php';
require __DIR__ . '/StoppedPages.php';
require __DIR__ . '/TopPage.php';
require __DIR__ . '/Site.php';

use WebGenEngine\Server\Editions;
use WebGenEngine\Server\MovedPages;
use WebGenEngine\Server\SvcAuth;
use WebGenEngine\Server\TopPage;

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
$tmp = sys_get_temp_dir() . '/wge-hosts-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$root = $tmp . '/site';
mkdir($data, 0775, true);
mkdir($root, 0775, true);
$key = random_bytes(32);
file_put_contents($tmp . '/key', bin2hex($key));
$client = 'front-test';
$hostUrl = 'https://{folder}.fest.example/';
$env = [
    'WGE_SVC_KEY_FILE' => $tmp . '/key',
    'WGE_SVC_CLIENT' => $client,
    'WGE_DATA' => $data,
    'WGE_SITE_DIR' => $root,
    'WGE_SITE_URL' => 'https://www.fest.example/',
    'WGE_SITE_NAME' => '合成の祭',
    'WGE_BLOG_TITLE' => '合成の祭ブログ',
    'WGE_PREVIEW_URL' => 'https://preview.fest.example/',
    'WGE_VIEW_ORIGIN' => 'https://view.fest.example',
    'WGE_VIEW_LINK' => 'https://admin.fest.example/site-editor/view/{id}',
    'WGE_BACKUPS' => '0',
    'PATH' => (string) getenv('PATH'),
];
$with = ['WGE_EDITION_URL' => $hostUrl];

$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $n) {
        if ($n !== '.' && $n !== '..') {
            is_dir("{$dir}/{$n}") && !is_link("{$dir}/{$n}") ? $rm("{$dir}/{$n}") : @unlink("{$dir}/{$n}");
        }
    }
    @rmdir($dir);
};
/** Every file under $dir, by path, with its SHA-256. */
$snapshot = static function (string $dir): array {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $out[str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1))] = hash_file('sha256', $file->getPathname());
    }
    ksort($out);
    return $out;
};
$changed = static fn (array $a, array $b): array => array_keys(array_diff_assoc($a, $b) + array_diff_assoc($b, $a));

// ------------------------------------------------- the setting's form

foreach (['https://{folder}.fest.example/', 'http://{folder}.localhost:8080/', 'https://{folder}.a.b-c.example/', 'https://{folder}.example:443/'] as $url) {
    check(Editions::validEditionUrl($url), 'may be WGE_EDITION_URL: ' . $url);
}
foreach (['', 'https://fest.example/{folder}/', 'https://{folder}.fest.example', 'https://{folder}.fest.example/x/', 'https://x{folder}.fest.example/',
    'https://{folder}-x.fest.example/', 'https://{folder}{folder}.fest.example/', 'https://{folder}.{folder}.example/', 'https://u@{folder}.fest.example/',
    'https://{folder}.fest.example/?a', 'https://{folder}.fest.example/#a', 'https://{folder}.Fest.example/', 'ftp://{folder}.fest.example/',
    'https://{folder}.fest.example:0/', 'https://{folder}.fest.example:70000/', "https://{folder}.fest.example/\n", 'https://{folder}.-a.example/',
    'https://{folder}/', 'https://{folder}.fest..example/', 'https://{folder}.0.0.1/', 'https://{folder}.fest.123/', 'https://{folder}.0x1/', 'https://{folder}.fest.0x7f/', 'https://{folder}.fest.example./', 'javascript://{folder}.x/', '//{folder}.fest.example/', 'https://{folder}.fest.example/ ', 7, null] as $url) {
    check(!Editions::validEditionUrl($url), 'may not be WGE_EDITION_URL: ' . json_encode($url));
}

// ------------------------------------------------- the address each folder makes, and the hosts none may make

$memory = new PDO('sqlite::memory:');
$memory->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$memory->exec("CREATE TABLE editions (id TEXT PRIMARY KEY, label TEXT NOT NULL, state TEXT NOT NULL, dir TEXT NOT NULL UNIQUE, archive_path TEXT UNIQUE, created_at INTEGER NOT NULL, switched_at INTEGER)");
$memory->exec("INSERT INTO editions VALUES ('2023', '2023', 'past', '.', 'old/2023', 1, NULL), ('2024', '2024', 'past', 'editions/2024', 'www', 2, NULL), ('2025', '2025', 'past', 'editions/2025', '2025', 3, NULL), ('2026', '2026', 'live', 'editions/2026', NULL, 4, NULL), ('2027', '2027', 'preparing', 'editions/2027', NULL, 5, NULL)");
$others = ['WGE_SITE_URL' => 'www.fest.example', 'WGE_PREVIEW_URL' => 'preview.fest.example', 'WGE_VIEW_ORIGIN' => 'view.fest.example', 'WGE_VIEW_LINK' => 'admin.fest.example'];
$plain = new Editions($memory, $tmp . '/unit-data', $tmp . '/unit-site', 'https://www.fest.example/', previewUrl: 'https://preview.fest.example/');
$away = new Editions($memory, $tmp . '/unit-data', $tmp . '/unit-site', 'https://www.fest.example/', previewUrl: 'https://preview.fest.example/', viewOrigin: 'https://view.fest.example', editionUrl: $hostUrl, otherHosts: $others);
$sorted = static function (array $a): array {
    ksort($a);
    return $a;
};
$plain->setFolder('2025', '2025');
$plain->setFolder('2024', 'www');
$plain->setFolder('2026', 'fest-2026');
$rows = [];
foreach ($plain->all() as $row) {
    $rows[$row['id']] = $row;
}
check($plain->editionUrl() === null && $plain->hostUrlOf('2025') === null && $plain->folderHostTaken('www') === null && $plain->outerUrls($rows['2026']) === [], 'without the setting: no address of its own, no host taken, no absolute links');
check($plain->siteUrlOf($rows['2025']) === 'https://www.fest.example/2025/' && $plain->siteUrlOf($rows['2026']) === 'https://www.fest.example/fest-2026/', 'without the setting: in its folder of the site, as before');
check($away->editionUrl() === $hostUrl && $away->rootUrl() === 'https://www.fest.example/', 'the setting and the site\'s top are said');
check($away->hostUrlOf('2025') === 'https://2025.fest.example/' && $away->hostUrlOf('fest-2026') === 'https://fest-2026.fest.example/', 'a folder\'s own address: the setting with its name');
foreach (['www' => 'WGE_SITE_URL', 'preview' => 'WGE_PREVIEW_URL', 'view' => 'WGE_VIEW_ORIGIN', 'admin' => 'WGE_VIEW_LINK'] as $folder => $by) {
    check($away->folderHostTaken($folder) === $by && $away->hostUrlOf($folder) === null && $away->hostFor($folder) === $folder . '.fest.example', 'folder-host: ' . $folder . ' would be the host of ' . $by);
}
$long = new Editions($memory, $tmp . '/unit-data', $tmp . '/unit-site', 'https://www.fest.example/', editionUrl: 'https://{folder}.' . str_repeat('a', 60) . '.' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.example/');
check($long->folderHostTaken(str_repeat('d', 63)) === 'length' && $long->hostUrlOf(str_repeat('d', 63)) === null && $long->folderHostTaken('2025') === null, 'a host longer than a host may be: taken (length)');
check($away->hostUrlOf('media') === null && $away->hostUrlOf('Bad') === null && $away->hostUrlOf('a/b') === null, 'never of a name a folder may not have');
check($away->siteUrlOf($rows['2025']) === 'https://2025.fest.example/' && $away->siteUrlOf($rows['2026']) === 'https://fest-2026.fest.example/', 'the editions in folders are seen at their own addresses');
check($away->siteUrlOf($rows['2024']) === 'https://www.fest.example/www/', 'one whose host is another\'s stays in its folder of the site');
check($away->siteUrlOf($rows['2023']) === 'https://www.fest.example/old/2023/' && $away->siteUrlOf($rows['2027']) === 'https://preview.fest.example/2027/', 'a past one at the root\'s way and one being prepared: as before');
$private = ['visibility_set' => 'private'] + $rows['2025'];
check($away->siteUrlOf($private) === 'https://view.fest.example/_view/2025/', 'a private one: the way of viewing, as before');
check($sorted($away->outerUrls($rows['2026'])) === ['2025' => 'https://2025.fest.example', 'old' => 'https://www.fest.example/old', 'www' => 'https://www.fest.example/www'], 'at its own address: every other year absolute (theirs, or under the site\'s top): ' . json_encode($away->outerUrls($rows['2026'])));
check($sorted($away->outerUrls($rows['2024'])) === ['2025' => 'https://2025.fest.example', 'fest-2026' => 'https://fest-2026.fest.example'], 'in its folder of the site: the others\' own addresses alone: ' . json_encode($away->outerUrls($rows['2024'])));
check($sorted($away->outerUrls($rows['2023'])) === ['2025' => 'https://2025.fest.example', 'fest-2026' => 'https://fest-2026.fest.example'], 'a past one at the root\'s way: the others\' own addresses alone');
check($away->outerUrls($private) === $away->outerUrls($rows['2025']) && isset($away->outerUrls($rows['2024'])['2025']), 'one private: its own address is still its own (not the way of viewing)');

// ------------------------------------------------- the page at the top and the pages put

$plainTop = TopPage::pageFor('redirect', '2026', null, true);
check($plainTop === TopPage::pageFor('redirect', '2026', null, true, null) && str_contains($plainTop, 'content="0; url=2026/"'), 'without an address: to the folder, as before');
$awayTop = TopPage::pageFor('redirect', '2026', null, true, 'https://2026.fest.example/');
check(str_contains($awayTop, '<meta http-equiv="refresh" content="0; url=https://2026.fest.example/">') && str_contains($awayTop, '<a href="https://2026.fest.example/">https://2026.fest.example/</a>') && !str_contains($awayTop, 'url=2026/') && !str_contains($awayTop, 'canonical'), 'with its own address: sent on there, no canonical');
foreach (['javascript:alert(1)', 'https://evil.example/x', 'https://a.example/"><script>', '//evil.example/'] as $bad) {
    check(TopPage::pageFor('redirect', '2026', null, true, $bad) === $plainTop, 'an address not of the form is never sent to: ' . $bad);
}
$stub = MovedPages::page('access/index.html', '2026', '2026 年のサイト', 'https://www.fest.example/', 'https://2026.fest.example/');
check(str_contains($stub, 'content="0; url=https://2026.fest.example/access/"') && str_contains($stub, '<link rel="canonical" href="https://2026.fest.example/access/">') && str_contains($stub, '（https://2026.fest.example/）へ移転しました') && !str_contains($stub, '../2026/'), 'a page put by the move to folders: to the page at its own address');
check(MovedPages::page('access/index.html', '2026', '2026 年のサイト', 'https://www.fest.example/') === MovedPages::page('access/index.html', '2026', '2026 年のサイト', 'https://www.fest.example/', null), 'without one: as before');
check(MovedPages::page('a.html', '2026', 'x', null, 'https://evil.example/x') === MovedPages::page('a.html', '2026', 'x', null), 'a base not of the form is never used');

// ------------------------------------------------- the server and the command line

$port = 0;
$server = null;
$startServer = static function (array $more) use (&$port, &$server, $entry, $tmp, &$env): void {
    if ($server !== null) {
        proc_terminate($server);
        $server = null;
    }
    for ($try = 0; $try < 20 && $server === null; $try++) {
        $port = random_int(20000, 45000);
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, $entry], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, null, $more + $env);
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
};
register_shutdown_function(static function () use (&$server, $tmp, $rm): void {
    if ($server !== null) {
        proc_terminate($server);
    }
    $rm($tmp);
});
$startServer([]);

/** @return array{0: int, 1: array<string, mixed>|null, 2: string} */
$request = static function (string $method, string $path, ?array $json = null) use ($key, $client, &$port): array {
    $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $actor = 'tester';
    $headers = [
        'x-svc-client' => $client,
        'x-svc-timestamp' => $ts,
        'x-svc-nonce' => $nonce,
        'x-svc-actor' => $actor,
        'x-svc-signature' => SvcAuth::sign($key, $client, $method, $path, $ts, $nonce, $actor, $body),
    ];
    if ($json !== null) {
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
    return [$status, is_array($decoded) ? $decoded : null, $out];
};
$post = static fn (string $path, array $json): array => $request('POST', $path, $json);
$get = static fn (string $path): array => $request('GET', $path);
/** @return array{0: int, 1: array<string, mixed>|null, 2: string, 3: string} exit code, the report, standard error (and output not JSON), standard output */
$run = static function (array $args, array $more = []) use ($entry, &$env): array {
    $proc = proc_open(array_merge([PHP_BINARY, $entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $report = json_decode($out, true);
    return [$code, is_array($report) ? $report : null, $err . (is_array($report) ? '' : $out), $out];
};
$publish = static function (string $prefix, string $id, string $source, ?array $meta) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source] + ($meta === null ? [] : ['meta' => $meta]));
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
$reasonsOf = static fn (?array $r): array => array_column($r['problems'] ?? [], 'reason');
// A move and its undo each take a backup by hand, at most nine a second in a folder (Backups::newId).
$roomForBackups = static function () use ($data): void {
    $thisSecond = gmdate('Ymd-His') . '-manual';
    foreach ([$data . '/backups', ...(glob($data . '/editions/*/backups', GLOB_ONLYDIR) ?: [])] as $dir) {
        if (count(glob($dir . '/' . $thisSecond . '*') ?: []) >= 6) {
            usleep(1_000_000 - (int) (microtime(true) * 1_000_000) % 1_000_000 + 2_000);
            return;
        }
    }
};

// The server refuses a setting not of the form, and one without the site's top.
[$code, , $err] = $run(['--rebuild'], ['WGE_EDITION_URL' => 'https://fest.example/{folder}/']);
check($code === 1 && str_contains($err, 'WGE_EDITION_URL must be'), 'a setting not of the form: the server does not start: ' . $err);
[$code, , $err] = $run(['--rebuild'], $with + ['WGE_SITE_URL' => '']);
check($code === 1 && str_contains($err, 'WGE_EDITION_URL needs WGE_SITE_URL'), 'without the site\'s top: the server does not start: ' . $err);

// 2024 at the root, then 2025 made live by a switch (2024 past at the root's way, in 2024/), then 2025
// moved to its folder, then 2026 made live in its own: the site of the first stage, without the setting.
check($publish('', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2024</Heading>\n  <Text><Link href=\"/info/a.html\">案内</Link>・<Link href=\"/2025/\">次の年</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2024: its first page');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内 2024</Heading>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), '2024: a page in a folder');
[$code, , $err] = $run(['--edition-create', '2025', '--label', '2025 年のサイト', '--first', '2024', '--first-label', '2024 年のサイト', '--site-name', '合成の祭 2025']);
check($code === 0, '2025 made: ' . $err);
check($publish('/e/2025', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2025</Heading>\n  <Text><Link href=\"/2024/\">2024 年</Link>・<Link href=\"/access/\">アクセス</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2025: its first page');
check($publish('/e/2025', 'access', "<Section>\n  <Heading level=\"1\">アクセス 2025</Heading>\n  <Text><Link href=\"/\">トップ</Link></Text>\n</Section>\n", ['title' => 'アクセス', 'path' => 'access/index.html']), '2025: its access page');
check($publish('/e/2025', 'news25', "<Text>2025 年のお知らせ</Text>\n", ['title' => 'お知らせ', 'date' => '2025-10-01']), '2025: a post');
[$code, $r, $err] = $run(['--edition-switch', '2025', '--archive-path', '2024', '--keep-posts', 'news25']);
check($code === 0, '2025 made live, 2024 kept in 2024/: ' . $err . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));

// The move to folders with the setting: its look says the address of its own, refuses a host that
// is another's; done, its pages put send there; then taken back, and done again without the setting.
foreach (['www', 'preview', 'view', 'admin'] as $folder) {
    [$code, $r] = $run(['--edition-folders', '--folder', $folder, '--dry-run'], $with);
    $p = array_values(array_filter($r['problems'] ?? [], static fn (array $x): bool => $x['reason'] === 'folder-host'));
    check($code === 1 && ($p[0]['host'] ?? null) === $folder . '.fest.example', 'the move to folders refuses ' . $folder . ' (folder-host): ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
}
[$code, $r] = $run(['--edition-folders', '--folder', 'www', '--dry-run']);
check(!in_array('folder-host', $reasonsOf($r), true), 'without the setting, no folder-host');
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025', '--dry-run'], $with);
$notes = implode(' ', $r['notes'] ?? []);
check($code === 0 && ($r['ready'] ?? null) === true && ($r['folder']['url'] ?? null) === 'https://2025.fest.example/' && ($r['top']['url'] ?? null) === 'https://www.fest.example/', 'its look: the folder at its own address: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
check(str_contains($notes, 'https://2025.fest.example/sitemap.xml') && str_contains($notes, '新しいプロパティ') && str_contains($notes, 'https://2025.fest.example/ のページへ案内します'), 'its notes say the address of its own: ' . $notes);
$samples = array_column($r['stubs']['sample'] ?? [], 'to', 'path');
check(($samples['access/index.html'] ?? null) === 'https://2025.fest.example/access/', 'the pages put go to the address of its own: ' . json_encode($samples));
$roomForBackups();
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025'], $with);
check($code === 0, 'moved with the setting: ' . $err);
$top = (string) @file_get_contents($root . '/index.html');
$access = (string) @file_get_contents($root . '/access/index.html');
check(str_contains($top, 'content="0; url=https://2025.fest.example/"'), 'the top sends on to the address of its own');
check(str_contains($access, 'content="0; url=https://2025.fest.example/access/"') && str_contains($access, 'rel="canonical" href="https://2025.fest.example/access/"'), 'a page put sends on to the page at the address of its own');
check(str_contains((string) @file_get_contents($root . '/2025/index.html'), 'rel="canonical" href="https://2025.fest.example/"'), 'the folder\'s pages say the address of its own');
$roomForBackups();
[$code, , $err] = $run(['--edition-switch-undo'], $with);
check($code === 0 && !is_dir($root . '/2025') && str_contains((string) @file_get_contents($root . '/index.html'), '合成の祭 2025'), 'taken back: ' . $err);
$roomForBackups();
[$code, , $err] = $run(['--edition-folders', '--folder', '2025']);
check($code === 0 && str_contains((string) @file_get_contents($root . '/index.html'), 'content="0; url=2025/"'), 'moved again without the setting: the top sends on to the folder: ' . $err);
check(str_contains((string) @file_get_contents($root . '/access/index.html'), 'url=../2025/access/'), 'the pages put go to the folder, as before');

// 2026, made live in its own folder: links to the other years, its blog.
[$code, , $err] = $run(['--edition-create', '2026', '--label', '2026 年のサイト', '--site-name', '合成の祭 2026']);
check($code === 0, '2026 made: ' . $err);
check($publish('/e/2026', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2026</Heading>\n  <Text><Link href=\"/2025/access/\">去年のアクセス</Link>・<Link href=\"/2025/\">2025 年</Link>・<Link href=\"/2024/?from=2026#top\">2024 年</Link>・<Link href=\"/blog/\">ブログ</Link>・<Link href=\"/info/c.html\">案内</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2026: its first page');
check($publish('/e/2026', 'info-c', "<Section>\n  <Heading level=\"1\">案内 2026</Heading>\n  <Text><Link href=\"/2025/\">2025 年</Link></Text>\n</Section>\n", ['title' => '案内', 'path' => 'info/c.html']), '2026: a page in a folder');
check($publish('/e/2026', 'news26', "<Text>2026 年のお知らせ</Text>\n", ['title' => 'お知らせ', 'date' => '2026-10-01']), '2026: a post');
foreach (['www', 'preview', 'view', 'admin'] as $folder) {
    [$code, $r] = $run(['--edition-switch', '2026', '--folder', $folder, '--keep-posts', 'news26', '--dry-run'], $with);
    check(in_array('folder-host', $reasonsOf($r), true), 'the switch between folders refuses ' . $folder . ' (folder-host): ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
}
// The site's top at its bare name: www is its other name (a web server often serves both).
[$code, $r] = $run(['--edition-switch', '2026', '--folder', 'www', '--keep-posts', 'news26', '--dry-run'], $with + ['WGE_SITE_URL' => 'https://fest.example/']);
$p = array_values(array_filter($r['problems'] ?? [], static fn (array $x): bool => $x['reason'] === 'folder-host'));
check(($p[0]['host'] ?? null) === 'www.fest.example', 'the site\'s top at fest.example: www refused (folder-host): ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
[$code, $r] = $run(['--edition-switch', '2026', '--folder', '2026', '--keep-posts', 'news26', '--dry-run'], $with);
check($code === 0 && ($r['folder']['url'] ?? null) === 'https://2026.fest.example/' && ($r['top']['now']['url'] ?? null) === 'https://2025.fest.example/' && ($r['top']['after']['url'] ?? null) === 'https://2026.fest.example/', 'its look says the addresses of their own: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$roomForBackups();
[$code, $r, $err] = $run(['--edition-switch', '2026', '--folder', '2026', '--keep-posts', 'news26']);
check($code === 0, '2026 made live in its folder (without the setting): ' . $err . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
// An edition writes no page for addresses not found (Api::notFoundRoot: the site without editions alone).
check(!is_file($root . '/2026/404.html') && !is_file($root . '/2026/.htaccess'), 'an edition writes no page for addresses not found, as before');

// ------------------------------------------------- the same site, without the setting, as the first stage wrote it

// Written again once first: 2024, past at the root's way, was written before 2025 had a folder, so
// its link to /2025/ is written into the site's 2025/ by the first --rebuild (the first stage's way).
[$code, , $err] = $run(['--rebuild']);
check($code === 0, 'written again once: ' . $err);
$plainSite = $snapshot($root);
$plainTop = (string) file_get_contents($root . '/index.html');
check(str_contains($plainTop, 'url=2026/') && str_contains((string) file_get_contents($root . '/2026/index.html'), 'href="../2025/access/"'), 'the first stage: the top to the folder, the links to the other years in the site');
[$code, , $err, $out] = $run(['--rebuild']);
check($code === 0 && $snapshot($root) === $plainSite && !str_contains($out, 'top'), 'without the setting, written again: not a byte changes: ' . $err . json_encode($changed($snapshot($root), $plainSite)));
[$code, , $err] = $run(['--rebuild'], ['WGE_EDITION_URL' => '']);
check($code === 0 && $snapshot($root) === $plainSite, 'an empty setting is none: ' . $err . json_encode($changed($snapshot($root), $plainSite)));
[$status, $list] = $get('/api/editions');
check($status === 200 && !isset($list['top']['rootUrl']) && ($list['top']['url'] ?? null) === 'https://www.fest.example/2026/', 'the list without the setting: as before: ' . json_encode($list['top'] ?? null));
$plainList = $list;

// ------------------------------------------------- the setting, then written again

[$code, , $err, $out] = $run(['--rebuild'], $with);
check($code === 0 && str_contains($out, "wrote the page at the site's top again"), 'written again with the setting, the top too: ' . $err . $out);
$hostSite = $snapshot($root);
$topNow = (string) file_get_contents($root . '/index.html');
check(str_contains($topNow, '<meta http-equiv="refresh" content="0; url=https://2026.fest.example/">') && str_contains($topNow, 'href="https://2026.fest.example/"'), 'the top sends on to the address of its own');
$read = static fn (string $path): string => (string) @file_get_contents($root . '/' . $path);
$p26 = $read('2026/index.html');
check(str_contains($p26, '<link rel="canonical" href="https://2026.fest.example/">') && str_contains($p26, '<meta property="og:url" content="https://2026.fest.example/">'), '2026: its canonical address and og:url at its own');
check(str_contains($p26, 'href="https://2025.fest.example/access/"') && str_contains($p26, 'href="https://2025.fest.example/"'), '2026: the links to 2025 at its own address');
check(str_contains($p26, 'href="https://www.fest.example/2024/?from=2026#top"'), '2026: the link to 2024 (at the root\'s way) under the site\'s top, its query and fragment kept');
check(str_contains($p26, 'href="blog/"') && str_contains($p26, 'href="info/c.html"'), '2026: its own pages and blog in it, as before');
check(str_contains($read('2026/info/c.html'), 'href="https://2025.fest.example/"'), '2026: a page a folder down links 2025 at its own address too');
$p25 = $read('2025/index.html');
check(str_contains($p25, '<link rel="canonical" href="https://2025.fest.example/">') && str_contains($p25, 'href="https://www.fest.example/2024/"'), '2025 (past, in its folder): at its own address, 2024 under the site\'s top');
check(str_contains($read('2024/index.html'), 'href="https://2025.fest.example/"'), '2024 (past at the root\'s way): the link to 2025 at its own address');
check(!str_contains($read('2024/index.html'), 'href="../2025/'), '2024: no link into the site\'s 2025/ left');
check(str_contains($read('2024/index.html'), 'rel="canonical" href="https://www.fest.example/2024/"'), '2024: still under the site\'s top');
$sitemap = $read('2026/sitemap.xml');
preg_match_all('#<loc>([^<]*)</loc>#', $sitemap, $m);
check($m[1] !== [] && array_filter($m[1], static fn (string $u): bool => !str_starts_with($u, 'https://2026.fest.example/')) === [], '2026\'s sitemap: every address at its own: ' . json_encode($m[1]));
$feed = $read('2026/blog/feed.xml');
check($feed !== '' && str_contains($feed, 'https://2026.fest.example/blog/news26/') && !str_contains($feed, 'www.fest.example/2026'), '2026\'s feed: at its own address');
check(str_contains($read('2025/sitemap.xml'), '<loc>https://2025.fest.example/</loc>'), '2025\'s sitemap: at its own address');
// Every page of the editions in folders: no link left into the site's other years, every absolute
// address on a host of the site's.
$hosts = ['2025.fest.example', '2026.fest.example', 'www.fest.example'];
$stray = [];
foreach (array_keys($hostSite) as $path) {
    if (!preg_match('#^(2025|2026)/.*\.(html|xml)$#', $path)) {
        continue;
    }
    $html = $read($path);
    if (preg_match('#(?:href|src)="(?:\.\./)+(?:2024|2025|2026)/#', $html) === 1) {
        $stray[] = $path . ': a link into the site';
    }
    preg_match_all('#https?://([a-z0-9.-]+)#i', $html, $mm);
    foreach (array_unique($mm[1]) as $host) {
        if (!in_array(strtolower($host), $hosts, true) && !in_array(strtolower($host), ['www.w3.org', 'www.sitemaps.org', 'schema.org', 'purl.org', 'www.google.com', 'www.googletagmanager.com'], true)) {
            $stray[] = $path . ': ' . $host;
        }
    }
}
check($stray === [], 'no link into the site\'s other years, no host but the site\'s: ' . json_encode($stray));
check(array_keys($hostSite) === array_keys($plainSite), 'the same files, where they were (only addresses in them change)');

// What the front sees.
$startServer($with);
[$status, $list] = $get('/api/editions');
$urls = array_column($list['editions'] ?? [], 'url', 'id');
check($status === 200 && ($list['top']['rootUrl'] ?? null) === 'https://www.fest.example/' && ($list['top']['url'] ?? null) === 'https://2026.fest.example/', 'the list says the top\'s own address and where it sends: ' . json_encode($list['top'] ?? null));
check(($urls['2026'] ?? null) === 'https://2026.fest.example/' && ($urls['2025'] ?? null) === 'https://2025.fest.example/' && ($urls['2024'] ?? null) === 'https://www.fest.example/2024/', 'each edition\'s address: ' . json_encode($urls));
[$status, $body] = $post('/api/editions/top', ['id' => '2026']);
check($status === 200 && ($body['changed'] ?? null) === false && $snapshot($root) === $hostSite, 'the same target again: nothing changes');
[$code, , $err, $out] = $run(['--rebuild'], $with);
check($code === 0 && $snapshot($root) === $hostSite && !str_contains($out, 'top'), 'written again: not a byte changes: ' . $err . json_encode($changed($snapshot($root), $hostSite)));
// The top changed by hand: never written over.
file_put_contents($root . '/index.html', $plainTop);
[$code, , $err, $out] = $run(['--rebuild'], $with);
check($code === 0 && (string) file_get_contents($root . '/index.html') === $plainTop && !str_contains($out, 'top'), 'the top changed by hand (to the first stage\'s page): never written over');
file_put_contents($root . '/index.html', $topNow);
// To the past one: sent to its own address.
[$status, $body] = $post('/api/editions/top', ['id' => '2025']);
check($status === 200 && str_contains((string) file_get_contents($root . '/index.html'), 'url=https://2025.fest.example/'), 'the top to the past one: at its own address');
[$status] = $post('/api/editions/top', ['id' => '2026']);
check($status === 200 && $snapshot($root) === $hostSite, 'and back');
// A server's warning for a folder whose host is another's: none here.
[$code, , $err] = $run(['--rebuild'], $with);
check($code === 0 && !str_contains($err, 'would be the host of'), 'no folder\'s host is another\'s: ' . $err);
// The top taken away by hand: never put again by --rebuild (only by a change of where it sends).
unlink($root . '/index.html');
[$code, , $err, $out] = $run(['--rebuild'], $with);
check($code === 0 && !file_exists($root . '/index.html') && !str_contains($out, 'top'), 'the top taken away: --rebuild never puts it again: ' . $err . $out);
file_put_contents($root . '/index.html', $topNow);
// Its words alone differ (the target's settings not read for a moment): the same target is not
// written again (to the past one, as the live one's settings are read for every request).
[$status] = $post('/api/editions/top', ['id' => '2025']);
$top25 = (string) file_get_contents($root . '/index.html');
$settings25 = $data . '/editions/2025/site.json';
$settingsBytes = (string) file_get_contents($settings25);
file_put_contents($settings25, '{');
[$status, $body] = $post('/api/editions/top', ['id' => '2025']);
file_put_contents($settings25, $settingsBytes);
check($status === 200 && ($body['changed'] ?? null) === false && (string) file_get_contents($root . '/index.html') === $top25 && str_contains($top25, '合成の祭 2025'), 'the same target while its settings cannot be read: not written again: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status] = $post('/api/editions/top', ['id' => '2026']);
check($status === 200 && (string) file_get_contents($root . '/index.html') === $topNow, 'back to the live one');
[$code, , $err] = $run(['--rebuild'], ['WGE_EDITION_URL' => 'https://{folder}.fest.example/', 'WGE_SITE_URL' => 'https://2025.fest.example/']);
check($code === 0 && str_contains($err, 'edition 2025: 2025.fest.example would be the host of WGE_SITE_URL'), 'a folder whose host is the site\'s: said, kept in its folder: ' . $err);
check(str_contains($read('2025/index.html'), 'rel="canonical" href="https://2025.fest.example/2025/"'), 'that one in its folder of the site');

// ------------------------------------------------- the setting taken away

[$code, , $err, $out] = $run(['--rebuild']);
check($code === 0 && str_contains($out, "wrote the page at the site's top again") && $snapshot($root) === $plainSite, 'the setting taken away, written again: the site byte for byte as the first stage wrote it: ' . $err . json_encode($changed($snapshot($root), $plainSite)));
$startServer([]);
[$status, $list] = $get('/api/editions');
check($status === 200 && $list === $plainList, 'and the list as before');

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (edition hosts): {$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
