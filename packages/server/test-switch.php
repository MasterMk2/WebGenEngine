<?php
// Tests for switching editions (docs/design/editions.md §9, stage 3): a site in two languages with
// a blog, a data type and a plugin is switched from its first edition to a "thank you" edition (the
// first kept in 2026/), the switch is taken back, made again through the front, and then a third
// edition is made live (the second kept in 2026-thanks/). Where pages leave the root, small pages
// send readers on to the past folder (§9.2), and files of the operator's are taken off the root with
// the live one (retire). The entry behind a front (trusted-front.php) runs with PHP's built-in server
// and is called as a front calls it; the command line is run as the operator runs it.
// Run: php packages/server/test-switch.php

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
$tmp = sys_get_temp_dir() . '/wge-switch-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$root = $tmp . '/site';
mkdir($data, 0775, true);
mkdir($root, 0775, true);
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
    'WGE_SITE_ICON' => '/img/icon.png',
    'WGE_SITE_IMAGE' => '/img/ogp.png',
    'WGE_PREVIEW_URL' => 'https://preview.fest.example/',
    'WGE_BACKUPS' => '0',
    'PATH' => (string) getenv('PATH'),
];

// The operator's files: a data type, a plugin, and files of the site's own that WGE did not write.
file_put_contents($data . '/types.json', json_encode(['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], JSON_UNESCAPED_UNICODE));
mkdir($data . '/plugins/nav-menu', 0775, true);
foreach (['plugin.json', 'menu.js'] as $file) {
    copy(dirname(__DIR__) . '/plugins/nav-menu/' . $file, $data . '/plugins/nav-menu/' . $file);
}
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
mkdir($root . '/img', 0775, true);
mkdir($root . '/map', 0775, true);
file_put_contents($root . '/img/icon.png', $png);
file_put_contents($root . '/img/ogp.png', $png . 'ogp');
file_put_contents($root . '/map/viewer.html', "<!doctype html><title>地図</title>\n");
file_put_contents($root . '/map/data.json', "{}\n");
file_put_contents($root . '/logo-check.html', "<!doctype html><title>手で置いたページ</title>\n");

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

/** @return array{0: int, 1: string, 2: array<string, mixed>|null} */
$request = static function (string $method, string $path, ?array $json = null) use ($key, $client, &$port): array {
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
    return [$status, $out, is_array($decoded) ? $decoded : null];
};
$post = static fn (string $path, array $json): array => $request('POST', $path, $json);
// What the server answered and what it said in its log, for a failure's message; with no answer,
// how the server's process is (ended by a signal, and which).
$explain = static function (int $status, string $raw) use ($tmp, &$server): string {
    $ini = [];
    foreach (['opcache.enable', 'opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size', 'max_execution_time', 'memory_limit'] as $name) {
        $ini[$name] = ini_get($name);
    }
    $process = $status === 0 && is_resource($server) ? ' | server: ' . json_encode(array_intersect_key(proc_get_status($server), array_flip(['running', 'exitcode', 'signaled', 'termsig', 'stopped']))) . ' | php.ini: ' . json_encode($ini) : '';
    return $status . ' ' . substr($raw, 0, 1500) . $process . ' | log: ' . substr((string) @file_get_contents($tmp . '/server.log'), -2000);
};
$get = static fn (string $path): array => $request('GET', $path);

/** @return array{0: int, 1: array<string, mixed>|null, 2: string} exit code, the report, standard error */
$cli = static function (array $args, array $more = []) use ($entry, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY, $entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $report = json_decode((string) $out, true);
    return [$code, is_array($report) ? $report : null, (string) $err . (is_array($report) ? '' : (string) $out)];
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
// The snapshot without the folders named (the pictures, a past edition's folder).
$without = static fn (array $snap, array $firsts): array => array_filter($snap, static fn (string $p): bool => !in_array(explode('/', $p)[0], $firsts, true), ARRAY_FILTER_USE_KEY);

/**
 * The addresses in the page at $page (a path from the site's root) that do not reach a file of the
 * site (resolved from the page's folder, a folder meaning its index.html).
 */
$reach = static function (string $root, string $page): array {
    $html = (string) file_get_contents($root . '/' . $page);
    preg_match_all('#(?:href|src)="([^"]*)"#', $html, $m);
    $missing = [];
    foreach ($m[1] as $ref) {
        $ref = html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($ref === '' || preg_match('#^(?:[a-z]+:|//|\#)#i', $ref) === 1) {
            continue;
        }
        $path = (string) preg_replace('/[?#].*$/s', '', $ref);
        $parts = dirname($page) === '.' ? [] : explode('/', dirname($page));
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    $missing[] = $ref . ' (leaves the site)';
                    continue 2;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $full = $root . '/' . implode('/', $parts);
        if ($path === '' || str_ends_with($path, '/') || is_dir($full)) {
            $full = rtrim($full, '/') . '/index.html';
        }
        if (!is_file($full)) {
            $missing[] = $ref;
        }
    }
    return array_values(array_unique($missing));
};
$entryOf = static fn (array $fields): string => json_encode(['v' => 1, 'fields' => (object) $fields], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
$publish = static function (string $prefix, string $id, string $source, ?array $meta, array $more = []) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source] + ($meta === null ? [] : ['meta' => $meta]) + $more);
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
$ids = static fn (array $list): array => array_column($list, 'id');
// The pages switches put at the root (§9.2): their rows, by path.
// Each switch and undo takes a backup of both editions first (EditionSwitch::backupBoth), at most
// nine a second in an edition's backups folder (Backups::newId): runs made one after another wait for
// the next second only when a folder already has six taken by hand in this one. A run takes one in
// each, in this second or a later one, so none gets to nine.
$roomForBackups = static function () use ($data): void {
    $thisSecond = gmdate('Ymd-His') . '-manual';
    foreach ([$data . '/backups', ...(glob($data . '/editions/*/backups', GLOB_ONLYDIR) ?: [])] as $dir) {
        if (count(glob($dir . '/' . $thisSecond . '*') ?: []) >= 6) {
            usleep(1_000_000 - (int) (microtime(true) * 1_000_000) % 1_000_000 + 2_000);
            return;
        }
    }
};
$movedRows = static function () use ($data): array {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'moved_pages'")->fetchColumn() === false) {
        return [];
    }
    $out = [];
    foreach ($db->query('SELECT path, archive_path, switch_n, sha256 FROM moved_pages ORDER BY path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['path']] = [$r['archive_path'], (int) $r['switch_n'], $r['sha256']];
    }
    return $out;
};
// Whether the file at $path of the root is a page put by a switch, sending to $to (relative), and kept as such.
$isStub = static function (string $path, string $to) use ($root, $movedRows): bool {
    $html = (string) @file_get_contents($root . '/' . $path);
    $row = $movedRows()[$path] ?? null;
    return str_contains($html, '<meta http-equiv="refresh" content="0; url=' . $to . '">') && str_contains($html, '<a href="' . $to . '">')
        && str_contains($html, '<meta name="robots" content="noindex">') && !str_contains($html, '<script') && !str_contains($html, '<main')
        && $row !== null && $row[2] === hash('sha256', $html);
};
$postsOf = static function (string $prefix) use ($get, $ids): array {
    [, , $pages] = $get($prefix . '/api/pages');
    [, , $deleted] = $get($prefix . '/api/deleted-pages');
    $live = $ids($pages['pages'] ?? []);
    $gone = $ids($deleted['pages'] ?? []);
    sort($live);
    sort($gone);
    return ['live' => $live, 'deleted' => $gone];
};

// ------------------------------------------------- the site as it is (the first edition)

[$status] = $post('/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
check($status === 200, 'the live site: the menu plugin is turned on');
[, , $media] = $post('/api/media', ['data' => base64_encode($png . 'live')]);
$picture = $media['src'] ?? '';
$header2026 = "<Nav aria-label=\"メニュー\" narrow=\"menu\" current=\"auto\">\n  <NavLink href=\"/\">トップ</NavLink>\n  <NavLink href=\"/info/a.html\">案内</NavLink>\n  <NavLink href=\"/blog/\">ブログ</NavLink>\n  <NavLink href=\"/en/\">English</NavLink>\n</Nav>\n";
check($publish('', 'part-header', $header2026, null), 'the live site: its header with a menu that folds');
check($publish('', 'part-footer', "<Text><Link href=\"/blog/\">ブログ</Link>・<Link href=\"/\">トップ</Link></Text>\n", null), 'the live site: its footer');
$top2026 = "<Section>\n  <Heading level=\"1\">合成の祭 2026</Heading>\n  <Image src=\"{$picture}\" alt=\"会場\" />\n  <Image src=\"/img/icon.png\" alt=\"印\" />\n  <Embed src=\"/map/viewer.html\" title=\"地図\" />\n  <Text><Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/hello/\">記事</Link></Text>\n</Section>\n";
check($publish('', 'top', $top2026, ['title' => 'トップ', 'path' => 'index.html']), 'the live site: its first page, with a picture, the icon and the map');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内</Heading>\n  <Collection type=\"event\" />\n  <Text><Link href=\"/\">トップ</Link></Text>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), 'the live site: a page listing a data type');
check($publish('', 'en-top', "<Section>\n  <Heading level=\"1\">Synthetic fest 2026</Heading>\n</Section>\n", ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']), 'the live site: its English page');
[$s1] = $post('/api/pages/data-event-a/load', ['initialSource' => $entryOf(['name' => '合成の合唱']), 'create' => true]);
[$s2] = $post('/api/pages/data-event-a/publish', ['revision' => 0]);
check($s1 === 200 && $s2 === 200, 'the live site: a thing of the data type');
check($publish('', 'hello', "<Text>2026 年のこんにちは</Text>\n", ['title' => 'はじめまして', 'date' => '2026-10-01']), 'the live site: a post');
[$status] = $post('/api/pages/memo/load', ['initialSource' => "<Text>書きかけ</Text>\n", 'meta' => ['title' => 'メモ', 'date' => '2026-11-01']]);
check($status === 200, 'the live site: a post not published');
[$s1] = $post('/api/pages/gone/load', ['initialSource' => "<Text>消した</Text>\n", 'meta' => ['title' => '消した記事', 'date' => '2026-09-01']]);
[$s2] = $post('/api/pages/gone/delete', []);
check($s1 === 200 && $s2 === 200, 'the live site: a post deleted');
$root0 = $snapshot($root);
check(isset($root0['index.html'], $root0['info/a.html'], $root0['en/index.html'], $root0['blog/hello/index.html'], $root0['sitemap.xml'], $root0['_wge/plugins/nav-menu/menu.js']), 'the live site is written: pages, the blog, the sitemap, the plugin\'s script');

// ------------------------------------------------- without editions: nothing of the switch

[$code, , $err] = $cli(['--edition-switch', 'thanks', '--archive-path', '2026']);
check($code === 1 && str_contains($err, 'keeps no editions'), 'without editions, a switch is refused on the command line');
[$code, , $err] = $cli(['--edition-switch-undo']);
check($code === 1 && str_contains($err, 'keeps no editions'), 'and taking one back');
[$s1, $b1] = $post('/api/editions/thanks/switch', ['archivePath' => '2026']);
[$s2, $b2] = $post('/api/no-such-way', ['archivePath' => '2026']);
check($s1 === 404 && $s1 === $s2 && $b1 === $b2, 'without editions, the switch\'s ways are answered as any way the API does not have');
[$s1, $b1] = $post('/api/editions/undo-switch', []);
check($s1 === 404 && $b1 === $b2, 'and the undo\'s');
check($snapshot($root) === $root0, 'nothing of the site changed');

// ------------------------------------------------- the "thank you" edition, prepared

[$code, , $err] = $cli(['--edition-create', 'thanks', '--label', 'お礼版', '--first', '2026', '--first-label', '2026 年のサイト', '--site-name', '合成の祭（お礼）', '--files-from', '2026']);
check($code === 0, 'the thank-you edition is made, with the look (theme, types, plugins) of the live one: ' . $err);
check(is_file($data . '/editions/thanks/types.json') && is_file($data . '/editions/thanks/plugins/nav-menu/plugin.json'), 'its types and plugins are copied');
[$status] = $post('/e/thanks/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
check($status === 200, 'its menu plugin is turned on');
$headerThanks = "<Nav aria-label=\"メニュー\" narrow=\"menu\" current=\"auto\">\n  <NavLink href=\"/\">トップ</NavLink>\n  <NavLink href=\"/2026/\">2026 年のサイト</NavLink>\n  <NavLink href=\"/blog/\">ブログ</NavLink>\n</Nav>\n";
check($publish('/e/thanks', 'part-header', $headerThanks, null), 'its header');
check($publish('/e/thanks', 'top', "<Section>\n  <Heading level=\"1\">ご来場ありがとうございました</Heading>\n  <Text><Link href=\"/2026/\">2026 年のサイト</Link>・<Link href=\"/blog/\">ブログ</Link>・<Link href=\"/info/b.html\">お知らせ</Link></Text>\n</Section>\n", ['title' => 'お礼', 'path' => 'index.html']), 'its first page links the past site');
check($publish('/e/thanks', 'note', "<Section>\n  <Heading level=\"1\">お知らせ</Heading>\n</Section>\n", ['title' => 'お知らせ', 'path' => 'info/b.html']), 'a page one folder down');
check($publish('/e/thanks', 'en-top', "<Section>\n  <Heading level=\"1\">Thank you</Heading>\n</Section>\n", ['title' => 'Thanks', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']), 'its English page');
check($publish('/e/thanks', 'thanks-note', "<Text>お礼の記事</Text>\n", ['title' => 'お礼', 'date' => '2026-12-05']), 'a post to keep');
check($publish('/e/thanks', 'trial', "<Text>試し</Text>\n", ['title' => '試し', 'date' => '2026-12-05']), 'a post only to try the look');
check($publish('/e/thanks', 'hello', "<Text>試しのこんにちは</Text>\n", ['title' => '試し', 'date' => '2026-12-04']), 'a post with the id of a live one');
$thanksDir = $data . '/editions/thanks/site';
$prepared0 = $snapshot($thanksDir);
check(isset($prepared0['index.html'], $prepared0['blog/trial/index.html']), 'it is written where it is prepared');
check($snapshot($root) === $root0, 'the live site is as it was');

// ------------------------------------------------- the look first

[$code, $r] = $cli(['--edition-switch', 'thanks', '--dry-run']);
$reasons = array_column($r['problems'] ?? [], 'reason');
check($code === 1 && ($r['ready'] ?? null) === false && in_array('archive-path', $reasons, true) && in_array('post-decision', $reasons, true), 'without the folder and the posts chosen, it is not ready');
$undecided = [];
foreach ($r['problems'] ?? [] as $p) {
    if ($p['reason'] === 'post-decision') {
        $undecided = $p['ids'] ?? [];
    }
}
sort($undecided);
check($undecided === ['hello', 'thanks-note', 'trial'], 'each post of the prepared one is to be chosen: ' . json_encode($undecided));
$move = $ids($r['posts']['move'] ?? []);
check($move === ['gone', 'hello', 'memo'], 'the live one\'s posts all go with the live site, deleted and unpublished ones too: ' . json_encode($move));
$outside = array_column($r['outside'] ?? [], 'exists', 'path');
check(($outside['img/icon.png'] ?? null) === true && ($outside['img/ogp.png'] ?? null) === true && ($outside['map/viewer.html'] ?? null) === true, 'the files its pages point to outside what it wrote are listed: ' . json_encode(array_keys($outside)));
check(!isset($outside['logo-check.html']) && !isset($outside['blog/index.html']) && !isset($outside['blog/hello/index.html']), 'not the blog (it stays at the root), nor what no page points to');
check(($r['pending']['from']['unpublished'] ?? null) === 1, 'what is waiting is counted (a post not published)');

$problemsFor = static function (array $args) use ($cli): array {
    [, $r] = $cli(array_merge(['--edition-switch', 'thanks', '--dry-run', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello'], $args));
    return array_column($r['problems'] ?? [], 'reason');
};
check(in_array('archive-taken', $problemsFor(['--archive-path', 'img']), true), 'a folder of the site that is there already is not taken');
check(in_array('archive-path', $problemsFor(['--archive-path', 'media']), true) && in_array('archive-path', $problemsFor(['--archive-path', 'A/B']), true), 'nor media/, nor a name not lower-case');
check(in_array('copy-path', $problemsFor(['--archive-path', '2026', '--copy', 'index.html']), true), 'a file WGE wrote is not copied (it is written there)');
check(in_array('copy-path', $problemsFor(['--archive-path', '2026', '--copy', '../etc']), true) && in_array('copy-path', $problemsFor(['--archive-path', '2026', '--copy', 'nope']), true), 'nor a path out of the site, nor one not there');
[, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--keep-posts', 'thanks-note,hello', '--drop-posts', 'trial']);
check(in_array('post-conflict', array_column($r['problems'] ?? [], 'reason'), true), 'a post kept with the id of one that moves is refused');
[, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--keep-posts', 'thanks-note,trial', '--drop-posts', 'trial,hello']);
check(in_array('post-decision', array_column($r['problems'] ?? [], 'reason'), true), 'a post both kept and dropped is refused');
file_put_contents($root . '/info/b.html', "手で置いた\n");
check(in_array('path-occupied', $problemsFor(['--archive-path', '2026']), true), 'a file at the root that WGE did not write where a new page goes stops it');
unlink($root . '/info/b.html');
[$code, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--copy', 'img,map', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello']);
check($code === 0 && ($r['ready'] ?? null) === true && $r['problems'] === [] && ($r['archive']['url'] ?? null) === 'https://fest.example/2026/', 'with all chosen, it is ready, and says where the past one will be');
check(($r['stubs'] ?? null) === ['count' => 1, 'sample' => ['info/a.html']] && ($r['retire'] ?? null) === [], 'the look says where pages are put for those leaving the root (none where the new one writes): ' . json_encode($r['stubs'] ?? null));
check(($r['rootOther'] ?? null) === [['path' => 'img', 'kind' => 'dir', 'referenced' => true], ['path' => 'logo-check.html', 'kind' => 'file', 'referenced' => false], ['path' => 'map', 'kind' => 'dir', 'referenced' => true]] && ($r['rootOtherTruncated'] ?? null) === false, 'the look lists what of the root may be copied or retired, pointed to or not (not the ledger\'s files, nor media/, blog/, _wge/): ' . json_encode($r['rootOther'] ?? null));
// A file put by hand in a folder of the live one's pages, and names a path cannot have.
file_put_contents($root . '/en/old.html', "古い英語のページ\n");
file_put_contents($root . '/.htaccess', "# 運営者の設定\n");
file_put_contents($root . '/古い資料.txt', "x\n");
[, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello']);
check(array_column($r['rootOther'] ?? [], 'path') === ['en/old.html', 'img', 'logo-check.html', 'map'] && ($r['rootOther'][0] ?? null) === ['path' => 'en/old.html', 'kind' => 'file', 'referenced' => false], 'a file in a folder of its pages is looked into; .htaccess and a name a path cannot have are not listed: ' . json_encode($r['rootOther'] ?? null));
unlink($root . '/en/old.html');
unlink($root . '/.htaccess');
unlink($root . '/古い資料.txt');
// What a page put by hand that the pages point to needs in its turn, and the links that break as chosen.
$viewer = (string) file_get_contents($root . '/map/viewer.html');
$hand = [
    'map/viewer.html' => "<!doctype html><title>地図</title><!-- <img src=\"../css/commented.png\"> -->\n<LINK rel=stylesheet HREF='../css/hand.css?v=2'>\n<script src=\"../js/hand.js\">document.write('<img src=\"../css/said.png\">');</script>\n<img src=plain.svg srcset=\"../img/one.png 1x, ../img/two.png 2x\" style=\"background:url(&quot;../img/back.png&quot;)\">\n<a href=\"../sheet.html#a\">次</a><a href=\"../info/a.html\">a</a><a href=\"../blog/hello/\">b</a><a href=\"/js/from-root.js\">c</a><a href=\"https://fest.example/js/from-root.js\">d</a><a href=\"../../etc/passwd\">e</a><a href=\"nope.html\">f</a><a href=\"?a=1\">g</a>\n",
    'map/plain.svg' => '<svg/>', 'img/one.png' => '1', 'img/two.png' => '2', 'img/back.png' => 'b', 'js/hand.js' => '//', 'js/from-root.js' => '//', 'css/commented.png' => 'x', 'css/said.png' => 'x',
    'css/hand.css' => "/* url(commented.png) */\n@import \"more.css\";\n@import url(\"quoted.css\") screen;\n@import url(bare.css);\nbody { background: url( '../%E4%BC%9A%E5%A0%B4.png' ) }\n",
    'css/more.css' => ".a { background: url(hand.css) }\n", 'css/quoted.css' => '', 'css/bare.css' => '', '会場.png' => 'x', 'sheet.html' => "<!doctype html><a href=\"map/viewer.html\">戻る</a>\n",
    'alone.html' => "<!doctype html><link rel=\"stylesheet\" href=\"own/a.css\">\n", 'own/a.css' => ".a { background: url(b.png) }\n", 'own/b.png' => 'x',
];
foreach ($hand as $path => $bytes) {
    @mkdir(dirname($root . '/' . $path), 0775, true);
    file_put_contents($root . '/' . $path, $bytes);
}
$handLook = static function (string $copy, string $retire = '') use ($cli): array {
    [, $r] = $cli(array_merge(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello'], $copy === '' ? [] : ['--copy', $copy], $retire === '' ? [] : ['--retire', $retire]));
    return $r;
};
$r = $handLook('');
$by = array_column($r['outside'] ?? [], null, 'path');
$needs = ['css/bare.css', 'css/hand.css', 'css/more.css', 'css/quoted.css', 'img/back.png', 'img/icon.png', 'img/ogp.png', 'img/one.png', 'img/two.png', 'js/hand.js', 'map/plain.svg', 'map/viewer.html', 'sheet.html', '会場.png'];
check(array_column($r['outside'] ?? [], 'path') === $needs, 'what the page put by hand needs is listed too, and what that needs: not in comments or scripts, from the root, on another site, out of the site, WGE\'s, nor not there: ' . json_encode(array_column($r['outside'] ?? [], 'path'), JSON_UNESCAPED_UNICODE));
check(($by['css/hand.css']['pages'] ?? null) === ['map/viewer.html', 'css/more.css'] && ($by['css/more.css']['pages'] ?? null) === ['css/hand.css'] && in_array('index.html', $by['map/viewer.html']['pages'] ?? [], true) && in_array('sheet.html', $by['map/viewer.html']['pages'] ?? [], true) && array_unique(array_column($by, 'linked')) === [true], 'each with the files that point to it: ' . json_encode($by, JSON_UNESCAPED_UNICODE));
check(($by['会場.png']['exists'] ?? null) === true && ($by['会場.png']['copyable'] ?? null) === false && ($by['css/hand.css']['copyable'] ?? null) === true, 'and whether it may be named to copy (a name a path cannot have may not)');
$other = array_column($r['rootOther'] ?? [], 'referenced', 'path');
check($other === ['alone.html' => false, 'css' => true, 'img' => true, 'js' => true, 'logo-check.html' => false, 'map' => true, 'own' => false, 'sheet.html' => true], 'the root\'s files say whether the pages lead to them: ' . json_encode($other));
check(($r['ready'] ?? null) === true && array_column($r['broken']['items'] ?? [], 'path') === ['img/icon.png', 'img/ogp.png', 'map/viewer.html'] && ($r['broken']['count'] ?? null) === 3 && ($r['unread'] ?? null) === 0, 'nothing chosen: what the pages point to breaks, not what only the page left at the root needs; it stops nothing: ' . json_encode($r['broken'] ?? null, JSON_UNESCAPED_UNICODE));
$r = $handLook('map');
check(array_column($r['broken']['items'] ?? [], 'pages', 'path') == ['css/hand.css' => ['map/viewer.html'], 'img/back.png' => ['map/viewer.html'], 'img/icon.png' => $by['img/icon.png']['pages'], 'img/ogp.png' => $by['img/ogp.png']['pages'], 'img/one.png' => ['map/viewer.html'], 'img/two.png' => ['map/viewer.html'], 'js/hand.js' => ['map/viewer.html'], 'sheet.html' => ['map/viewer.html']], 'the map copied: what it needs breaks in its folder: ' . json_encode($r['broken'] ?? null, JSON_UNESCAPED_UNICODE));
$r = $handLook('map,img,js,sheet.html', 'css');
check(($r['ready'] ?? null) === true && ($r['broken'] ?? null) === ['count' => 1, 'items' => [['path' => '会場.png', 'pages' => ['css/hand.css'], 'copyable' => false]]], 'with all of them (one taken off the root), only what may not be named is left: ' . json_encode($r['broken'] ?? null, JSON_UNESCAPED_UNICODE));
$r = $handLook('map,img,js,css,sheet.html,alone.html');
$by = array_column($r['outside'] ?? [], null, 'path');
check(($by['own/a.css'] ?? null) === ['path' => 'own/a.css', 'exists' => true, 'pages' => ['alone.html'], 'linked' => false, 'copyable' => true] && ($by['own/b.png']['linked'] ?? null) === false && (array_column($r['rootOther'] ?? [], 'referenced', 'path')['own'] ?? null) === false, 'a page no page points to, chosen: what it needs is said, not as linked by the pages');
check(array_column($r['broken']['items'] ?? [], 'path') === ['own/a.css', '会場.png'], 'and breaks until it is chosen too: ' . json_encode($r['broken'] ?? null, JSON_UNESCAPED_UNICODE));
// A file whose name is not in UTF-8, in a folder chosen: the look is answered all the same.
file_put_contents($root . "/own/\x83\x5c.html", '<a href="../logo-check.html">x</a>');
$r = $handLook('own');
check(($r['ok'] ?? null) === true && !in_array('logo-check.html', array_column($r['outside'] ?? [], 'path'), true), 'a file whose name cannot be said is not read');
unlink($root . "/own/\x83\x5c.html");
file_put_contents($root . '/css/hand.css', $hand['css/hand.css'] . str_repeat(' ', 4 * 1024 * 1024));
$r = $handLook('');
check(($r['unread'] ?? null) === 1 && !in_array('css/more.css', array_column($r['outside'] ?? [], 'path'), true) && in_array('css/hand.css', array_column($r['outside'] ?? [], 'path'), true), 'one too big is not read, and it says so');
unlink($root . '/css/hand.css');
file_put_contents($tmp . '/elsewhere.css', '@import "more.css";');
symlink($tmp . '/elsewhere.css', $root . '/css/hand.css');
$r = $handLook('');
check(!in_array('css/more.css', array_column($r['outside'] ?? [], 'path'), true) && (array_column($r['outside'] ?? [], 'copyable', 'path')['css/hand.css'] ?? null) === false, 'nor is a link read, nor may it be named');
unlink($tmp . '/elsewhere.css');
foreach (array_keys($hand) as $path) {
    unlink($root . '/' . $path);
}
array_map(static fn (string $d): bool => rmdir($root . '/' . $d), ['css', 'js', 'own']);
file_put_contents($root . '/map/viewer.html', $viewer);
// More than the limit: the first 200 by path, and it says more were.
mkdir($root . '/zz-many', 0775);
for ($i = 0; $i < 205; $i++) {
    file_put_contents(sprintf('%s/zz-%03d.txt', $root, $i), "x\n");
}
[, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', 'zz-many', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello']);
check(count($r['rootOther'] ?? []) === 200 && ($r['rootOtherTruncated'] ?? null) === true && ($r['rootOther'][3]['path'] ?? null) === 'zz-000.txt' && !in_array('zz-many', array_column($r['rootOther'] ?? [], 'path'), true), 'at most 200, in the order of their paths, and it says more were (the past folder asked for is not listed)');
for ($i = 0; $i < 205; $i++) {
    unlink(sprintf('%s/zz-%03d.txt', $root, $i));
}
rmdir($root . '/zz-many');
[, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--copy', 'img,map', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello', '--no-stubs']);
check(($r['stubs']['count'] ?? null) === 0 && ($r['ready'] ?? null) === true, 'none with --no-stubs');
$retireLook = static function (array $retire) use ($cli): array {
    [$code, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--copy', 'img,map', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello', '--retire', implode(',', $retire)]);
    return [$code, $r['reason'] ?? null, $r['path'] ?? null, $r];
};
check(array_slice($retireLook(['index.html']), 0, 3) === [1, 'retire-path', 'index.html'], 'a file WGE wrote is not retired (it is written in the past folder)');
check(array_slice($retireLook(['nope.html']), 0, 3) === [1, 'retire-path', 'nope.html'] && array_slice($retireLook(['media']), 0, 3) === [1, 'retire-path', 'media'] && array_slice($retireLook(['../x']), 0, 3) === [1, 'retire-path', '../x'], 'nor one not there, nor the pictures, nor a path out of the site');
[$status, , $body] = $post('/api/editions/thanks/switch/preview', ['archivePath' => '2026', 'retire' => ['index.html']]);
check($status === 422 && ($body['reason'] ?? null) === 'retire-path' && ($body['path'] ?? null) === 'index.html' && is_string($body['message'] ?? null), 'through the front: 422 retire-path, with the path and why');
[$status, , $body] = $post('/api/editions/thanks/switch/preview', ['archivePath' => '2026', 'retire' => 'logo-check.html']);
[$status2, , $body2] = $post('/api/editions/thanks/switch/preview', ['archivePath' => '2026', 'stubs' => 'no']);
check($status === 400 && $status2 === 400, 'retire must be a list, stubs true or false');
// A link at the root, to a folder outside the site: never copied, retired or written through.
mkdir($tmp . '/outside', 0775);
file_put_contents($tmp . '/outside/x.txt', "外\n");
symlink($tmp . '/outside', $root . '/ext');
check(array_slice($retireLook(['ext/x.txt']), 0, 3) === [1, 'retire-path', 'ext/x.txt'] && array_slice($retireLook(['ext']), 0, 3) === [1, 'retire-path', 'ext'], 'a file through a link, or the link, is not retired');
[, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', '2026', '--copy', 'ext/x.txt', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello']);
check(in_array('copy-path', array_column($r['problems'] ?? [], 'reason'), true), 'nor copied');
[, $r] = $cli(['--edition-switch', 'thanks', '--dry-run', '--archive-path', 'ext/2026', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello']);
check(in_array('archive-taken', array_column($r['problems'] ?? [], 'reason'), true), 'nor is a past folder made through it');
unlink($root . '/ext');
check(is_file($tmp . '/outside/x.txt'), 'and nothing outside the site was touched');
file_put_contents($root . '/info/b.html', "手で置いた\n");
[$code, , , $r] = $retireLook(['info/b.html']);
check($code === 0 && ($r['ready'] ?? null) === true && ($r['retire'] ?? null) === ['info/b.html'] && ($r['stubs']['count'] ?? null) === 1, 'a file retired frees its path for the new live one (no page is put where it writes)');
unlink($root . '/info/b.html');
check($snapshot($root) === $root0 && $snapshot($thanksDir) === $prepared0, 'the look changes nothing');
[$status, , $body] = $post('/api/editions/thanks/switch/preview', ['archivePath' => '2026', 'copy' => ['img', 'map'], 'keepPosts' => ['thanks-note'], 'dropPosts' => ['trial', 'hello']]);
check($status === 200 && ($body['ready'] ?? null) === true, 'the look through the front');
[$status, , $body] = $post('/api/editions/nope/switch/preview', ['archivePath' => '2026']);
check($status === 404 && $body['reason'] === 'edition-unknown', 'the look of an edition that is not there');
[$status, , $body] = $post('/api/editions/thanks/switch', ['archivePath' => '2026']);
check($status === 409 && $body['reason'] === 'not-ready' && $snapshot($root) === $root0, 'a switch not ready is refused, and nothing changes');

// ------------------------------------------------- while a switch runs, nothing else writes

$lock = fopen($data . '/.editions.lock', 'c');
flock($lock, LOCK_EX);
[$status, , $body] = $post('/api/pages/memo/draft', ['source' => "<Text>x</Text>\n", 'baseRevision' => 0]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-switching', 'a write waits while a switch runs');
[$code, $r] = $cli(['--edition-switch', 'thanks', '--archive-path', '2026', '--copy', 'img,map', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello']);
check($code === 1 && ($r['reason'] ?? null) === 'busy', 'a second switch is refused');
[$code] = $cli(['--cron']);
check($code === 0, 'cron passes over the run');
flock($lock, LOCK_UN);
fclose($lock);

// ------------------------------------------------- a switch that fails is put back

$switchArgs = ['--edition-switch', 'thanks', '--archive-path', '2026', '--copy', 'img,map', '--keep-posts', 'thanks-note', '--drop-posts', 'trial,hello'];
foreach (['posts', 'archive', 'root', 'live', 'preview', 'ledger'] as $step) {
    [$code, $r, $err] = $cli($switchArgs, ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'switch-failed' && ($r['recovered'] ?? null) === true, "failing at {$step}: it says so and that all was put back: " . json_encode($r['errors'] ?? null) . ' ' . substr($err, 0, 2000));
    check($without($snapshot($root), ['media']) === $without($root0, ['media']) && !is_dir($root . '/2026'), "failing at {$step}: the live site is as it was, byte for byte (but the pictures), and no past folder");
    check(array_filter(array_keys(array_diff_key($snapshot($root), $root0)), static fn (string $p): bool => !str_starts_with($p, 'media/')) === [], "failing at {$step}: only pictures were added");
    check($without($snapshot($thanksDir), ['media', 'backups']) === $without($prepared0, ['media']), "failing at {$step}: the prepared one is where it was");
    [, , $list] = $get('/api/editions');
    check(array_column($list['editions'] ?? [], 'state', 'id') === ['2026' => 'live', 'thanks' => 'preparing'], "failing at {$step}: the ledger is as it was");
    check($postsOf('') === ['live' => ['hello', 'memo'], 'deleted' => ['gone']] && $postsOf('/e/thanks') === ['live' => ['hello', 'thanks-note', 'trial'], 'deleted' => []], "failing at {$step}: the posts are where they were: " . json_encode([$postsOf(''), $postsOf('/e/thanks')]));
}

// ------------------------------------------------- the switch

[$code, $r, $err] = $cli($switchArgs);
check($code === 0 && ($r['ok'] ?? null) === true, 'the switch: ' . $err . json_encode($r));
check(($r['backups']['2026'] ?? '') !== '' && ($r['backups']['thanks'] ?? '') !== '' && is_dir($data . '/backups/' . $r['backups']['2026']), 'a backup of each was taken before');
check(($r['removed'] ?? null) === ['hello'], 'the prepared post with the id of a moved one was removed; the other dropped one is only deleted');
[, , $list] = $get('/api/editions');
$states = [];
foreach ($list['editions'] ?? [] as $e) {
    $states[$e['id']] = [$e['state'], $e['url'], $e['archivePath'] ?? null];
}
check($states === ['thanks' => ['live', 'https://fest.example/', null], '2026' => ['past', 'https://fest.example/2026/', '2026']], 'the ledger: the thank-you one is live, the first one past in 2026/: ' . json_encode($states));

$after = $snapshot($root);
check(str_contains((string) file_get_contents($root . '/index.html'), 'ご来場ありがとうございました') && isset($after['info/b.html'], $after['en/index.html']), 'the root is the thank-you site');
check($isStub('info/a.html', '../2026/info/a.html') && !isset($after['blog/trial/index.html']), 'the first one\'s pages are off the root (where none is written now, a page sends on to 2026/); the dropped post is not published');
$stub = (string) file_get_contents($root . '/info/a.html');
check(str_contains($stub, '<link rel="canonical" href="https://fest.example/2026/info/a.html">') && str_contains($stub, '「2026 年のサイト」（2026/）へ移転しました') && !str_contains($stub, 'lang="en"'), 'that page: its address in 2026/ as canonical, the name tag of the past one, no English line outside en/');
check(($r['stubs'] ?? null) === ['count' => 1, 'sample' => ['info/a.html']] && $movedRows() === ['info/a.html' => ['2026', 1, hash('sha256', $stub)]], 'the switch says so, and the server\'s table keeps it (path, folder, switch, hash)');
check($reach($root, 'info/a.html') === [], 'it reaches the page in 2026/');
[, , $list] = $get('/api/editions');
check(($list['switching'] ?? null) === false && ($list['lastSwitch'] ?? null) === ['n' => 1, 'from' => '2026', 'to' => 'thanks', 'archivePath' => '2026', 'at' => $list['lastSwitch']['at'] ?? 0, 'undone' => false, 'undoneAt' => null] && is_int($list['lastSwitch']['at'] ?? null), 'the list says the last switch: ' . json_encode($list['lastSwitch'] ?? null));
check(count(array_filter(array_column($list['editions'] ?? [], 'switchedAt'), 'is_int')) === 2, 'and when each of the two was switched');
check(($after['logo-check.html'] ?? null) === $root0['logo-check.html'] && ($after['img/icon.png'] ?? null) === $root0['img/icon.png'] && ($after['map/viewer.html'] ?? null) === $root0['map/viewer.html'], 'the files WGE did not write are left at the root');
check(str_contains((string) file_get_contents($root . '/blog/hello/index.html'), '2026 年のこんにちは') && isset($after['blog/thanks-note/index.html']), 'the blog at the root: the moved post as it was, and the one kept');
$feed = (string) file_get_contents($root . '/blog/feed.xml');
check(str_contains($feed, 'https://fest.example/blog/hello/') && str_contains($feed, 'https://fest.example/blog/thanks-note/') && !str_contains($feed, 'trial'), 'its feed');
$sitemap = (string) file_get_contents($root . '/sitemap.xml');
check(str_contains($sitemap, '<loc>https://fest.example/info/b.html</loc>') && !str_contains($sitemap, '2026/') && !str_contains($sitemap, 'info/a.html'), 'the sitemap is the live one\'s');
check(!str_contains((string) file_get_contents($root . '/index.html'), 'name="robots"'), 'the live site says nothing to robots');

$archive = $root . '/2026';
check(is_file($archive . '/index.html') && str_contains((string) file_get_contents($archive . '/index.html'), '合成の祭 2026') && is_file($archive . '/info/a.html') && is_file($archive . '/en/index.html'), 'the first one is in 2026/');
check(is_file($archive . '/img/icon.png') && is_file($archive . '/img/ogp.png') && is_file($archive . '/map/viewer.html') && is_file($archive . '/map/data.json') && is_file($archive . '/' . substr($picture, 3)), 'with its pictures and the files named to copy');
check(!is_dir($archive . '/blog') && !is_file($archive . '/blog/feed.xml'), 'with no blog of its own');
$top = (string) file_get_contents($archive . '/index.html');
check(str_contains($top, 'href="../blog/"') && str_contains($top, 'href="../blog/hello/"'), 'its links to the blog go to the root\'s');
check(str_contains($top, '<link rel="canonical" href="https://fest.example/2026/">') && str_contains($top, '<meta property="og:image" content="https://fest.example/2026/media/') && !str_contains($top, 'name="robots"'), 'its address is in 2026/, its first picture shared from there');
check(str_contains((string) file_get_contents($archive . '/info/a.html'), '<meta property="og:image" content="https://fest.example/2026/img/ogp.png">'), 'the site\'s share picture, from its folder (copied there)');
check(str_contains($top, 'https://fest.example/2026/_wge/plugins/') && is_file($archive . '/_wge/plugins/nav-menu/menu.js'), 'its plugin\'s script is in its folder, and the page lets it in from there');
check(str_contains((string) file_get_contents($archive . '/info/a.html'), '合成の合唱'), 'its list of the data type is written');
// Each edition's pages are titled with its own name (rendering.md §5.2), the past one's in its folder too.
$titleOf = static fn (string $page): ?string => preg_match('#<title>([^<]*)</title>#', (string) @file_get_contents($root . '/' . $page), $m) === 1 ? $m[1] : null;
$titles = array_map($titleOf, ['2026/index.html', '2026/info/a.html', '2026/en/index.html', 'index.html', 'info/b.html', 'en/index.html']);
check($titles === ['合成の祭', '案内 – 合成の祭', 'Synthetic fest', '合成の祭（お礼）', 'お知らせ – 合成の祭（お礼）', 'Synthetic fest'], 'each edition is titled with its own name, its top pages with the name alone: ' . json_encode($titles, JSON_UNESCAPED_UNICODE));
foreach (['index.html', 'info/b.html', 'en/index.html', 'blog/index.html', 'blog/hello/index.html', '2026/index.html', '2026/info/a.html', '2026/en/index.html'] as $page) {
    $missing = $reach($root, $page);
    check($missing === [], "every address in {$page} reaches a file" . ($missing === [] ? '' : ': ' . implode(' ', $missing)));
}
$prepared = $snapshot($thanksDir);
check(array_filter(array_keys($prepared), static fn (string $p): bool => str_ends_with($p, '.html')) === [], 'nothing of the thank-you one is left where it was prepared (its pictures stay)');

check($postsOf('') === ['live' => ['hello', 'memo', 'thanks-note'], 'deleted' => ['gone', 'trial']], 'the live one has the posts: moved, kept, and the dropped one deleted: ' . json_encode($postsOf('')));
[, , $pages2026] = $get('/e/2026/api/pages');
check(($pages2026['pages'] ?? null) === [] && count($pages2026['sitePages'] ?? []) === 3, 'the past one has its pages, and no post');
[$status, , $body] = $post('/e/2026/api/pages/top/draft', ['source' => "<Text>x</Text>\n", 'baseRevision' => 0]);
check($status === 409 && $body['reason'] === 'edition-past', 'the past one is not written');
[$status, , $body] = $post('/api/pages/into/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => '2026/x.html']]);
check($status === 409 && $body['reason'] === 'path-reserved' && !is_file($archive . '/x.html'), 'the live site has no page in the past one\'s folder');
[$status, , $body] = $post('/api/pages/note/meta', ['title' => 'お知らせ', 'path' => '2026/note.html']);
check($status === 409 && $body['reason'] === 'path-reserved', 'nor is one moved there');
[$code, $r] = $cli($switchArgs);
check($code === 1 && ($r['ready'] ?? true) === false, 'a second switch of the same is refused (it is live)');

// Writing everything again changes nothing.
$before = $snapshot($root);
[$code, , $err] = $cli(['--rebuild']);
check($code === 0 && $snapshot($root) === $before, '--rebuild writes every edition, the past one too, to the same bytes: ' . $err);
[$code] = $cli(['--cron']);
check($code === 0 && $snapshot($root) === $before, '--cron runs, and leaves the past one alone');
// Pages as the version before 2026-12-12 wrote them, their <title> their own title (their og:title),
// without the site's name (rendering.md §5.2): --rebuild writes each again, the past one's too.
$retitled = [];
foreach (array_keys($before) as $path) {
    $html = str_ends_with($path, '.html') ? (string) file_get_contents($root . '/' . $path) : '';
    if (preg_match('#<meta property="og:title" content="([^"]*)">#', $html, $og) === 1 && preg_match('#<title>[^<]*</title>#', $html, $t) === 1 && $t[0] !== '<title>' . $og[1] . '</title>') {
        file_put_contents($root . '/' . $path, str_replace($t[0], '<title>' . $og[1] . '</title>', $html));
        $retitled[] = $path;
    }
}
[$code, , $err] = $cli(['--rebuild']);
check($code === 0 && in_array('2026/index.html', $retitled, true) && in_array('blog/index.html', $retitled, true) && count($retitled) >= 8 && $snapshot($root) === $before, '--rebuild writes the title of every page written before, the past one\'s too: ' . implode(' ', $retitled) . ' ' . $err);

// ------------------------------------------------- taking it back

check($publish('', 'later', "<Text>入れ替えのあとの記事</Text>\n", ['title' => 'あと', 'date' => '2026-12-06']), 'a post written on the live site after the switch');
$before = $snapshot($root);
[$status, , $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
$back = $r['postsBack'] ?? [];
sort($back);
check($status === 200 && ($r['ready'] ?? null) === true && $back === ['gone', 'hello', 'later', 'memo'] && ($r['postsStay'] ?? null) === ['thanks-note'], 'the look of taking it back: the posts that go back, and those that stay: ' . json_encode($r));
check(($r['stubs'] ?? null) === ['count' => 1, 'sample' => ['info/a.html']] && ($r['retired'] ?? null) === [], 'and the pages put that go (the page put is not counted as in the way)');
$movedBeforeUndo = $movedRows();
check($snapshot($root) === $before && is_dir($archive), 'the look changes nothing');
$postsBefore = [$postsOf(''), $postsOf('/e/2026'), $postsOf('/e/thanks')];
foreach (['posts', 'preview', 'live', 'archive', 'ledger'] as $step) {
    [$code, $r, $err] = $cli(['--edition-switch-undo'], ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'undo-failed' && ($r['recovered'] ?? null) === true, "taking back, failing at {$step}: it says so and that all was put back: " . json_encode($r['errors'] ?? null) . ' ' . substr($err, 0, 1500));
    check($without($snapshot($root), ['media']) === $without($before, ['media']), "taking back, failing at {$step}: the site is as the switch left it, byte for byte (but the pictures)");
    [, , $list] = $get('/api/editions');
    check(array_column($list['editions'] ?? [], 'state', 'id') === ['thanks' => 'live', '2026' => 'past'], "taking back, failing at {$step}: the ledger is as it was");
    check([$postsOf(''), $postsOf('/e/2026'), $postsOf('/e/thanks')] === $postsBefore, "taking back, failing at {$step}: the posts are where they were");
    check(array_filter(array_keys($snapshot($thanksDir)), static fn (string $p): bool => str_ends_with($p, '.html')) === [], "taking back, failing at {$step}: nothing is written where it was prepared");
    check($movedRows() === $movedBeforeUndo, "taking back, failing at {$step}: the pages put are kept as they were");
}
[$status, $raw, $r] = $post('/api/editions/undo-switch', []);
check($status === 200 && ($r['ok'] ?? null) === true, 'taken back through the front: ' . $explain($status, $raw));
[, , $list] = $get('/api/editions');
check(array_column($list['editions'] ?? [], 'state', 'id') === ['2026' => 'live', 'thanks' => 'preparing'], 'the ledger is as before the switch');
$undone = $snapshot($root);
check(!is_dir($archive), 'the past folder is gone: what the switch wrote and copied there');
check($without($undone, ['media', 'blog', 'sitemap.xml']) === $without($root0, ['media', 'blog', 'sitemap.xml']), 'the site is the first one again, byte for byte (but the blog, which has a new post, and the pictures)');
check(str_contains((string) file_get_contents($root . '/blog/hello/index.html'), '2026 年のこんにちは') && isset($undone['blog/later/index.html']) && !isset($undone['blog/thanks-note/index.html']), 'the blog has its posts and the one written after; not the thank-you one\'s');
check($postsOf('') === ['live' => ['hello', 'later', 'memo'], 'deleted' => ['gone']] && $postsOf('/e/thanks') === ['live' => ['thanks-note'], 'deleted' => ['trial']], 'the posts went back: ' . json_encode([$postsOf(''), $postsOf('/e/thanks')]));
$again = $snapshot($thanksDir);
check(isset($again['index.html'], $again['info/b.html'], $again['blog/thanks-note/index.html']) && !isset($again['blog/trial/index.html']) && str_contains((string) file_get_contents($thanksDir . '/index.html'), 'name="robots" content="noindex'), 'the thank-you one is prepared again where it was, with noindex');
check($movedRows() === [], 'the page put is gone, and its row');
[, , $list] = $get('/api/editions');
check(($list['lastSwitch']['undone'] ?? null) === true && is_int($list['lastSwitch']['undoneAt'] ?? null), 'the list says the last switch was taken back');
[$status, , $r] = $post('/api/editions/undo-switch', []);
check($status === 409 && $r['reason'] === 'nothing-to-undo', 'it is taken back once');

// ------------------------------------------------- the switch through the front, then a third edition

$logoCheck = (string) file_get_contents($root . '/logo-check.html');
$switchBody = ['archivePath' => '2026', 'copy' => ['img', 'map'], 'retire' => ['logo-check.html'], 'keepPosts' => ['thanks-note'], 'dropPosts' => ['trial']];
$roomForBackups();
[$status, $raw, $r] = $post('/api/editions/thanks/switch', $switchBody);
check($status === 200 && ($r['ok'] ?? null) === true, 'the switch through the front, a file of the root retired: ' . $explain($status, $raw));
$audit = (string) file_get_contents($data . '/audit.jsonl');
check(str_contains($audit, '"path":"/api/editions/thanks/switch"'), 'who switched is kept in who changed what');
check(($r['retired'] ?? null) === ['logo-check.html'] && ($r['stubs']['count'] ?? null) === 2 && ($r['n'] ?? null) === 2, 'it says what it retired and the pages it put: ' . json_encode([$r['retired'] ?? null, $r['stubs'] ?? null]));
check(file_get_contents($root . '/2026/logo-check.html') === $logoCheck && file_get_contents($data . '/switch-retired/2/logo-check.html') === $logoCheck, 'the file retired is in 2026/, and its bytes kept in switch-retired/2/');
check($isStub('logo-check.html', '2026/logo-check.html') && $isStub('info/a.html', '../2026/info/a.html'), 'where it was, a page sends on to 2026/ (and so for the page that left)');
[$status, , $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 200 && ($r['ready'] ?? null) === true && ($r['retired'] ?? null) === ['logo-check.html'] && ($r['stubs']['count'] ?? null) === 2, 'the look of taking it back: the file goes back, the pages put go');
$roomForBackups();
[$status, $raw, $r] = $post('/api/editions/undo-switch', []);
check($status === 200 && ($r['retiredBack'] ?? null) === ['logo-check.html'] && ($r['stubsRemoved'] ?? null) === 2, 'taken back: ' . $explain($status, $raw));
check(file_get_contents($root . '/logo-check.html') === $logoCheck && !is_dir($root . '/2026') && $movedRows() === [], 'the file retired is back at the root, byte for byte; 2026/ and the pages put are gone');
check($without($snapshot($root), ['media', 'blog', 'sitemap.xml']) === $without($root0, ['media', 'blog', 'sitemap.xml']), 'the site is the first one again, byte for byte (but the blog and the pictures)');
// The same switch again, the connection dropped as soon as it is sent: it runs to its end (§6).
$body = json_encode($switchBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$ts = (string) (int) floor(microtime(true) * 1000);
$nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
$roomForBackups();
$sock = fsockopen('127.0.0.1', $port);
fwrite($sock, "POST /api/editions/thanks/switch HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nx-svc-client: {$client}\r\nx-svc-timestamp: {$ts}\r\nx-svc-nonce: {$nonce}\r\nx-svc-actor: tester\r\nx-svc-signature: " . SvcAuth::sign($key, $client, 'POST', '/api/editions/thanks/switch', $ts, $nonce, 'tester', $body) . "\r\ncontent-type: application/json\r\nx-wge-request: 1\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
fclose($sock);
$list = null;
for ($i = 0; $i < 120; $i++) {
    [, , $list] = $get('/api/editions');
    if (($list['switching'] ?? true) === false && ($list['lastSwitch']['n'] ?? 0) === 3) {
        break;
    }
    usleep(250_000);
}
check(($list['lastSwitch']['n'] ?? null) === 3 && ($list['lastSwitch']['undone'] ?? null) === false && ($list['switching'] ?? null) === false && array_column($list['editions'] ?? [], 'state', 'id') === ['thanks' => 'live', '2026' => 'past'], 'a switch whose connection was dropped ran to its end; the list says so: ' . json_encode($list['lastSwitch'] ?? null));
check($isStub('logo-check.html', '2026/logo-check.html') && file_get_contents($root . '/2026/logo-check.html') === $logoCheck, 'with the file retired');
[$code, , $err] = $cli(['--edition-create', '2027', '--label', '2027 年のサイト', '--site-name', '合成の祭 2027']);
check($code === 0, 'an edition for next year: ' . $err);
check($publish('/e/2027', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2027</Heading>\n  <Text><Link href=\"/2026/\">2026</Link>・<Link href=\"/2026-thanks/\">お礼</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), 'its first page');
check($publish('/e/2027', 'guide', "<Section>\n  <Heading level=\"1\">案内 2027</Heading>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), 'a page where a page put by a switch is at the root');
[$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026', '--dry-run']);
check($code === 1 && in_array('archive-taken', array_column($r['problems'] ?? [], 'reason'), true), 'a past one\'s folder is not taken by another');
[$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026-thanks', '--dry-run']);
check(in_array('img/icon.png', array_column($r['outside'] ?? [], 'path'), true) && !in_array('2026/index.html', array_column($r['outside'] ?? [], 'path'), true), 'the look lists the icon the thank-you one points to, not the other past one');
[$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026-thanks', '--copy', 'img', '--dry-run']);
check($code === 0 && ($r['ready'] ?? null) === true && ($r['stubs'] ?? null) === ['count' => 2, 'sample' => ['en/index.html', 'info/b.html']], 'a page put by a switch is not in the way of a new page there; pages are put where the thank-you one\'s leave: ' . json_encode([$r['problems'] ?? null, $r['stubs'] ?? null]));
[$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026-thanks', '--retire', 'logo-check.html', '--dry-run']);
check(($r['reason'] ?? null) === 'retire-path' && ($r['path'] ?? null) === 'logo-check.html', 'a page put by a switch is not retired');
[$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026-thanks', '--copy', 'logo-check.html', '--dry-run']);
check(in_array('copy-path', array_column($r['problems'] ?? [], 'reason'), true), 'nor copied');
[, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026-thanks', '--dry-run']);
check(($r['rootOther'] ?? null) === [['path' => 'img', 'kind' => 'dir', 'referenced' => true], ['path' => 'map', 'kind' => 'dir', 'referenced' => false]], 'the look lists neither the pages put by switches (nor a folder for one in it) nor the past folders: ' . json_encode($r['rootOther'] ?? null));
$third = ['--edition-switch', '2027', '--archive-path', '2026-thanks', '--copy', 'img'];
$rootBefore = $snapshot($root);
$movedBefore = $movedRows();
foreach (['posts', 'archive', 'root', 'live', 'preview', 'ledger'] as $step) {
    $roomForBackups();
    [$code, $r, $err] = $cli($third, ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'switch-failed' && ($r['recovered'] ?? null) === true, "the third, failing at {$step}: all put back: " . json_encode($r['errors'] ?? null) . ' ' . substr($err, 0, 1500));
    check($without($snapshot($root), ['media']) === $without($rootBefore, ['media']) && !is_dir($root . '/2026-thanks'), "the third, failing at {$step}: the root is as it was, byte for byte, the pages put by the earlier switch too (but the pictures)");
    check($movedRows() === $movedBefore, "the third, failing at {$step}: the pages put are kept as they were");
}
$roomForBackups();
[$code, $r, $err] = $cli($third);
check($code === 0 && ($r['ok'] ?? null) === true, 'the thank-you one is kept in 2026-thanks/, next year\'s made live: ' . $err . json_encode($r));
check(str_contains((string) file_get_contents($root . '/info/a.html'), '案内 2027') && !isset($movedRows()['info/a.html']), 'the new live one wrote its page over the page put there, whose row is gone');
check($isStub('logo-check.html', '2026/logo-check.html') && $movedRows()['logo-check.html'][1] === 3, 'the page put by the earlier switch where nothing is written stays');
check($isStub('info/b.html', '../2026-thanks/info/b.html') && $isStub('en/index.html', '../2026-thanks/en/') && $movedRows()['en/index.html'][1] === 4, 'pages are put where the thank-you one\'s left');
$enStub = (string) file_get_contents($root . '/en/index.html');
check(str_contains($enStub, '<link rel="canonical" href="https://fest.example/2026-thanks/en/">') && str_contains($enStub, '<p lang="en">This page has moved to “お礼版” (2026-thanks/).') && str_contains($enStub, '「お礼版」（2026-thanks/）'), 'a folder\'s index sends to the folder; under en/ it says so in English too');
check($reach($root, 'en/index.html') === [] && $reach($root, 'info/b.html') === [], 'they reach the pages in 2026-thanks/');
check(!str_contains((string) file_get_contents($root . '/sitemap.xml'), 'en/') && !str_contains((string) file_get_contents($root . '/sitemap.xml'), 'logo-check'), 'the pages put are not in the sitemap');
[, , $list] = $get('/api/editions');
check(array_column($list['editions'] ?? [], 'archivePath', 'id') === ['2026' => '2026', 'thanks' => '2026-thanks'] && array_column($list['editions'] ?? [], 'state', 'id')['2027'] === 'live', 'two past editions, each in its folder');
$thanksTop = (string) file_get_contents($root . '/2026-thanks/index.html');
check(str_contains($thanksTop, 'ご来場ありがとうございました') && str_contains($thanksTop, 'href="../2026/"') && str_contains($thanksTop, 'href="../blog/"'), 'the thank-you one\'s links to the other past one and to the blog go to the root\'s');
check(str_contains((string) file_get_contents($root . '/2026/index.html'), '合成の祭 2026'), 'the first one is still in 2026/');
foreach (['index.html', '2026-thanks/index.html', '2026-thanks/info/b.html', '2026-thanks/en/index.html', '2026/index.html', 'blog/thanks-note/index.html', 'blog/hello/index.html'] as $page) {
    $missing = $reach($root, $page);
    check($missing === [], "after the third: every address in {$page} reaches a file" . ($missing === [] ? '' : ': ' . implode(' ', $missing)));
}
check($postsOf('') === ['live' => ['hello', 'later', 'memo', 'thanks-note'], 'deleted' => ['gone', 'trial']], 'next year\'s has every post: ' . json_encode($postsOf('')));
$before = $snapshot($root);
[$code] = $cli(['--rebuild']);
check($code === 0 && $snapshot($root) === $before, '--rebuild with two past editions gives the same bytes');
// Taking it back fails at each step: the pages put (this switch's, and the one it wrote over) as they were.
$movedAfter = $movedRows();
foreach (['posts', 'preview', 'live', 'archive', 'ledger'] as $step) {
    $roomForBackups();
    [$code, $r, $err] = $cli(['--edition-switch-undo'], ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'undo-failed' && ($r['recovered'] ?? null) === true, "taking the third back, failing at {$step}: all put back: " . json_encode($r['errors'] ?? null) . ' ' . substr($err, 0, 1500));
    check($without($snapshot($root), ['media']) === $without($before, ['media']) && $movedRows() === $movedAfter, "taking the third back, failing at {$step}: the root and the pages put as the switch left them, byte for byte (but the pictures)");
}
$roomForBackups();
[$status, $raw, $r] = $post('/api/editions/undo-switch', []);
check($status === 200 && !is_dir($root . '/2026-thanks') && is_dir($root . '/2026') && str_contains((string) file_get_contents($root . '/index.html'), 'ご来場ありがとうございました'), 'taking the last back: the thank-you one live again, the first one still in 2026/: ' . $explain($status, $raw) . ' ' . (is_dir($root . '/2026-thanks') ? json_encode(array_keys($snapshot($root . '/2026-thanks'))) : ''));
[, , $list] = $get('/api/editions');
check(array_column($list['editions'] ?? [], 'state', 'id') === ['thanks' => 'live', '2026' => 'past', '2027' => 'preparing'], 'the ledger after it');
check($without($snapshot($root), ['media', 'blog', 'sitemap.xml']) === $without($rootBefore, ['media', 'blog', 'sitemap.xml']) && $movedRows() === $movedBefore, 'the root as before the third switch: the page put that it wrote over is back, with its row');

// The live one publishes where a page was put: written over, the row gone; one changed by hand is not.
check($publish('', 'logo', "<Section>\n  <Heading level=\"1\">ロゴ</Heading>\n</Section>\n", ['title' => 'ロゴ', 'path' => 'logo-check.html']), 'a page published where a page was put');
check(str_contains((string) file_get_contents($root . '/logo-check.html'), 'ロゴ') && !isset($movedRows()['logo-check.html']), 'it is written over, its row gone');
file_put_contents($root . '/info/a.html', "手で直した\n", FILE_APPEND);
[$s1] = $post('/api/pages/again/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => 'info/a.html']]);
[$s2, , $body] = $post('/api/pages/again/publish', ['revision' => 0]);
check($s1 === 200 && $s2 === 409 && ($body['reason'] ?? null) === 'path-occupied', 'a page put and changed by hand is no longer WGE\'s: nothing is written over it');

// Before anything is published the site's folder may not be there yet: the look says what a switch
// would do, with no warning (one shown went before the answer, and the front read none).
$fresh = $tmp . '/fresh';
mkdir($fresh . '/data', 0775, true);
$freshEnv = ['WGE_DATA' => $fresh . '/data', 'WGE_SITE_DIR' => $fresh . '/site'];
[$code, , $err] = $cli(['--edition-create', 'next', '--label', '次', '--first', 'now', '--first-label', '今'], $freshEnv);
check($code === 0 && !is_dir($fresh . '/site'), 'a second edition beside a site not published yet: ' . substr($err, 0, 300));
[$code, $r, $err] = $cli(['--edition-switch', 'next', '--archive-path', 'old', '--dry-run'], $freshEnv);
check($code === 0 && ($r['ok'] ?? null) === true && ($r['rootOther'] ?? null) === [] && !str_contains($err, 'Warning'), 'its look with no folder of the site: nothing in it, no warning: ' . substr($err, 0, 300));

// The switch's writes to an edition's database wait for another's write lock (operations.md §8.2.2):
// each begins with BEGIN IMMEDIATE, so a read first (sqlite_master, a row) does not leave a read
// transaction that fails at once when it comes to write. Called directly (a lock of 300 ms is not
// to be timed through the front), on copies of two editions' databases, their tables there. A
// failure in the middle leaves nothing written and no transaction open, on PHP 8.3 too (where PDO
// does not see a BEGIN sent by exec()). SQLite's own.
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/EditionSwitch.php';
require __DIR__ . '/EditionVisibility.php';
if (TestDb::sqliteOnly('the switch\'s writes wait for the lock')) {
    $busy = $tmp . '/busy';
    mkdir($busy, 0775, true);
    $aFile = $busy . '/a.sqlite';
    $bFile = $busy . '/b.sqlite';
    copy($data . '/wge.sqlite', $aFile);
    copy((string) (glob($data . '/editions/*/wge.sqlite') ?: [''])[0], $bFile);
    $openBusy = static function (string $file): PDO {
        $db = new PDO('sqlite:' . $file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout = 3000');
        return $db;
    };
    $a = $openBusy($aFile);
    $b = $openBusy($bFile);
    $switch = (new ReflectionClass(WebGenEngine\Server\EditionSwitch::class))->newInstanceWithoutConstructor();
    $visibility = (new ReflectionClass(WebGenEngine\Server\EditionVisibility::class))->newInstanceWithoutConstructor();
    $run = static fn (object $on, string $method, mixed ...$args): mixed => (new ReflectionMethod($on, $method))->invoke($on, ...$args);
    // $work run while another process holds $file's write lock for 300 ms: what it gave or threw, how long it took, what the other said.
    $whileLocked = static function (string $file, Closure $work): array {
        $held = TestDb::holdLock($file, 300);
        $t = hrtime(true);
        try {
            $out = $work();
        } catch (Throwable $e) {
            $out = $e;
        }
        $took = (hrtime(true) - $t) / 1e9;
        return [$out, $took, TestDb::endLock($held)];
    };
    $said = static fn (mixed $out): string => $out instanceof Throwable ? $out->getMessage() : json_encode($out);
    $ids = static fn (PDO $db, string $table = 'pages', string $key = 'id'): array => array_map('strval', $db->query("SELECT \"{$key}\" FROM \"{$table}\" ORDER BY \"{$key}\"")->fetchAll(PDO::FETCH_COLUMN));
    $count = static function (PDO $db, string $table, string $key, string $id): int {
        $q = $db->prepare("SELECT COUNT(*) FROM \"{$table}\" WHERE \"{$key}\" = ?");
        $q->execute([$id]);
        return (int) $q->fetchColumn();
    };
    // No transaction left open on $db: a write of its own and a new transaction go through there, and
    // another connection, which does not wait, writes after them. One found open is rolled back
    // before the answer, so it does not hold the lock and stall the next holdLock into a fatal
    // error: the sections after still report.
    $probe = 0;
    $closed = static function (PDO $db, string $file) use (&$probe): bool {
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS busy_probe (n INTEGER)');
            // Counted from what is there now: a call after one that found a transaction open is judged by itself.
            $before = (int) $db->query('SELECT COUNT(*) FROM busy_probe')->fetchColumn();
            $db->exec('INSERT INTO busy_probe (n) VALUES (' . ++$probe . ')');
            $db->exec('BEGIN IMMEDIATE');
            $db->exec('INSERT INTO busy_probe (n) VALUES (' . ++$probe . ')');
            $db->exec('COMMIT');
            $other = new PDO('sqlite:' . $file);
            $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $other->exec('PRAGMA busy_timeout = 0');
            $other->exec('INSERT INTO busy_probe (n) VALUES (' . ++$probe . ')');
            if ((int) $other->query('SELECT COUNT(*) FROM busy_probe')->fetchColumn() === $before + 3) {
                return true;
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'busy_probe: ' . $e->getMessage() . "\n");
        }
        try {
            $db->exec('ROLLBACK');
        } catch (Throwable) {
            // None open.
        }
        return false;
    };

    $onlyA = array_values(array_diff($ids($a), $ids($b)));
    $inB = array_values(array_unique(array_diff($ids($b, 'versions', 'page'), $ids($b, 'deleted_pages'))));
    check(count($onlyA) >= 2 && count($inB) >= 2, 'the copies have posts to move: ' . json_encode([$onlyA, $inB]));
    [$post, $post2] = $onlyA + ['', ''];
    [$kept, $marked] = $inB + ['', ''];

    // copyPosts: $to's sqlite_master read first (hasTable, PRAGMA table_info).
    [$out, $took, $err] = $whileLocked($bFile, static fn () => $run($switch, 'copyPosts', $a, $b, [$post]));
    check(!$out instanceof Throwable && $err === '' && $took >= 0.15 && $count($b, 'pages', 'id', $post) === 1 && $count($b, 'versions', 'page', $post) === $count($a, 'versions', 'page', $post),
        'copying posts waits for the lock and copies them: ' . $said($out) . ' ' . round($took, 3) . ' ' . $err);
    if ($count($b, 'pages', 'id', $post) === 0) {
        $run($switch, 'copyPosts', $a, $b, [$post]);
    }
    // A post there already: the one before it is not copied either.
    $versionsBefore = $ids($b, 'versions');
    try {
        $run($switch, 'copyPosts', $a, $b, [$post2, $post]);
        $out = null;
    } catch (Throwable $e) {
        $out = $e;
    }
    check($out instanceof PDOException && str_contains($out->getMessage(), 'UNIQUE') && $count($b, 'pages', 'id', $post2) === 0 && $ids($b, 'versions') === $versionsBefore,
        'copying posts that fails in the middle copies none, with its own error: ' . $said($out));
    check($closed($b, $bFile), 'copying posts that failed leaves no transaction open');

    // deletePosts: sqlite_master read first (hasTable).
    [$out, $took, $err] = $whileLocked($bFile, static fn () => $run($switch, 'deletePosts', $b, [$post]));
    check(!$out instanceof Throwable && $err === '' && $took >= 0.15 && $count($b, 'pages', 'id', $post) === 0 && $count($b, 'versions', 'page', $post) === 0,
        'deleting posts waits for the lock and deletes them: ' . $said($out) . ' ' . round($took, 3) . ' ' . $err);

    // dropPosts, with a post a moved one takes the id of: its rows read first (rowsOf).
    [$out, $took, $err] = $whileLocked($bFile, static fn () => $run($switch, 'dropPosts', $b, [$kept], [$kept]));
    check(is_array($out) && $err === '' && $took >= 0.15 && $out['removed'] === [$kept] && ($out['rows'][$kept]['pages'] ?? []) !== [] && $count($b, 'pages', 'id', $kept) === 0,
        'dropping posts waits for the lock and removes them: ' . $said($out) . ' ' . round($took, 3) . ' ' . $err);
    $rows = is_array($out) ? $out['rows'] : [];
    if ($count($b, 'pages', 'id', $kept) === 1) {
        $rows = [$kept => $run($switch, 'rowsOf', $b, $kept)];
        $run($switch, 'deletePosts', $b, [$kept]);
    }

    // putRows: a write first.
    [$out, $took, $err] = $whileLocked($bFile, static fn () => $run($switch, 'putRows', $b, $rows));
    check(!$out instanceof Throwable && $err === '' && $took >= 0.15 && $count($b, 'pages', 'id', $kept) === 1,
        'putting rows back waits for the lock and puts them: ' . $said($out) . ' ' . round($took, 3) . ' ' . $err);
    // A row there already: the one before it is not put either.
    $again = ['busy-new' => ['pages' => [['id' => 'busy-new'] + ($rows[$kept]['pages'][0] ?? [])]]] + $rows;
    try {
        $run($switch, 'putRows', $b, $again);
        $out = null;
    } catch (Throwable $e) {
        $out = $e;
    }
    check($out instanceof PDOException && str_contains($out->getMessage(), 'UNIQUE') && $count($b, 'pages', 'id', 'busy-new') === 0,
        'putting rows back that fails in the middle puts none, with its own error: ' . $said($out));
    check($closed($b, $bFile), 'putting rows back that failed leaves no transaction open');

    // Made to fail at a page's own row: what went before it (its versions, another post marked) is there as it was.
    $b->exec("CREATE TRIGGER busy_abort_delete BEFORE DELETE ON pages WHEN OLD.id = " . $b->quote($kept) . " BEGIN SELECT RAISE(ABORT, 'made to fail'); END");
    $versionsBefore = $count($b, 'versions', 'page', $kept);
    try {
        $run($switch, 'deletePosts', $b, [$kept]);
        $out = null;
    } catch (Throwable $e) {
        $out = $e;
    }
    check($out instanceof PDOException && str_contains($out->getMessage(), 'made to fail') && $versionsBefore > 0 && $count($b, 'versions', 'page', $kept) === $versionsBefore,
        'deleting posts that fails in the middle deletes none, with its own error: ' . $said($out));
    check($closed($b, $bFile), 'deleting posts that failed leaves no transaction open');
    try {
        $run($switch, 'dropPosts', $b, [$marked, $kept], [$kept]);
        $out = null;
    } catch (Throwable $e) {
        $out = $e;
    }
    check($out instanceof PDOException && str_contains($out->getMessage(), 'made to fail') && $count($b, 'deleted_pages', 'id', $marked) === 0 && $count($b, 'versions', 'page', $kept) === $versionsBefore,
        'dropping posts that fails in the middle marks and removes none, with its own error: ' . $said($out));
    check($closed($b, $bFile), 'dropping posts that failed leaves no transaction open');
    $b->exec('DROP TRIGGER busy_abort_delete');

    // setLedger, the switch's and the visibility's: a write first.
    $ledgerOf = static fn (): array => $b->query('SELECT path, page FROM site_files ORDER BY path')->fetchAll(PDO::FETCH_KEY_PAIR);
    $ledger = $ledgerOf();
    $withBusy = $ledger + ['busy.html' => ''];
    ksort($withBusy, SORT_STRING);
    $b->exec("CREATE TRIGGER busy_abort_ledger BEFORE INSERT ON site_files WHEN NEW.path = 'busy-abort.html' BEGIN SELECT RAISE(ABORT, 'made to fail'); END");
    foreach (['the switch' => $switch, 'the visibility' => $visibility] as $who => $on) {
        [$out, $took, $err] = $whileLocked($bFile, static fn () => $run($on, 'setLedger', $b, $ledger + ['busy.html' => '']));
        check(!$out instanceof Throwable && $err === '' && $took >= 0.15 && $ledgerOf() === $withBusy,
            "{$who}'s ledger written waits for the lock: " . $said($out) . ' ' . round($took, 3) . ' ' . $err);
        try {
            $run($on, 'setLedger', $b, $ledger + ['busy-abort.html' => '']);
            $out = null;
        } catch (Throwable $e) {
            $out = $e;
        }
        check($out instanceof PDOException && str_contains($out->getMessage(), 'made to fail') && $ledgerOf() === $withBusy,
            "{$who}'s ledger that fails in the middle is as it was, with its own error: " . $said($out));
        check($closed($b, $bFile), "{$who}'s ledger that failed leaves no transaction open");
        // Back as it was, for the next; caught, so a throw here fails a check and the rest still report.
        try {
            $run($on, 'setLedger', $b, $ledger);
            $out = null;
        } catch (Throwable $e) {
            $out = $e;
        }
        check($out === null && $ledgerOf() === $ledger, "{$who}'s ledger put back as it was: " . $said($out));
    }
    $b->exec('DROP TRIGGER busy_abort_ledger');
    $a = $b = null;
}

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (switch): {$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
