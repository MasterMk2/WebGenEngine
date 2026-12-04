<?php
// Tests for switching editions (docs/design/editions.md §9, stage 3): a site in two languages with
// a blog, a data type and a plugin is switched from its first edition to a "thank you" edition (the
// first kept in 2026/), the switch is taken back, made again through the front, and then a third
// edition is made live (the second kept in 2026-thanks/). The entry behind a front (trusted-front.php)
// runs with PHP's built-in server and is called as a front calls it; the command line is run as the
// operator runs it. Run: php packages/server/test-switch.php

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
// What the server answered and what it said in its log, for a failure's message.
$explain = static fn (int $status, string $raw): string => $status . ' ' . substr($raw, 0, 1500) . ' | log: ' . substr((string) @file_get_contents($tmp . '/server.log'), -2000);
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
check(!isset($after['info/a.html']) && !isset($after['blog/trial/index.html']), 'the first one\'s pages are off the root; the dropped post is not published');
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

// ------------------------------------------------- taking it back

check($publish('', 'later', "<Text>入れ替えのあとの記事</Text>\n", ['title' => 'あと', 'date' => '2026-12-06']), 'a post written on the live site after the switch');
$before = $snapshot($root);
[$status, , $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
$back = $r['postsBack'] ?? [];
sort($back);
check($status === 200 && ($r['ready'] ?? null) === true && $back === ['gone', 'hello', 'later', 'memo'] && ($r['postsStay'] ?? null) === ['thanks-note'], 'the look of taking it back: the posts that go back, and those that stay: ' . json_encode($r));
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
[$status, , $r] = $post('/api/editions/undo-switch', []);
check($status === 409 && $r['reason'] === 'nothing-to-undo', 'it is taken back once');

// ------------------------------------------------- the switch through the front, then a third edition

[$status, $raw, $r] = $post('/api/editions/thanks/switch', ['archivePath' => '2026', 'copy' => ['img', 'map'], 'keepPosts' => ['thanks-note'], 'dropPosts' => ['trial']]);
check($status === 200 && ($r['ok'] ?? null) === true, 'the switch through the front: ' . $explain($status, $raw));
$audit = (string) file_get_contents($data . '/audit.jsonl');
check(str_contains($audit, '"path":"/api/editions/thanks/switch"'), 'who switched is kept in who changed what');
[$code, , $err] = $cli(['--edition-create', '2027', '--label', '2027 年のサイト', '--site-name', '合成の祭 2027']);
check($code === 0, 'an edition for next year: ' . $err);
check($publish('/e/2027', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2027</Heading>\n  <Text><Link href=\"/2026/\">2026</Link>・<Link href=\"/2026-thanks/\">お礼</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), 'its first page');
[$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026', '--dry-run']);
check($code === 1 && in_array('archive-taken', array_column($r['problems'] ?? [], 'reason'), true), 'a past one\'s folder is not taken by another');
[$code, $r] = $cli(['--edition-switch', '2027', '--archive-path', '2026-thanks', '--dry-run']);
check(in_array('img/icon.png', array_column($r['outside'] ?? [], 'path'), true) && !in_array('2026/index.html', array_column($r['outside'] ?? [], 'path'), true), 'the look lists the icon the thank-you one points to, not the other past one');
[$code, $r, $err] = $cli(['--edition-switch', '2027', '--archive-path', '2026-thanks', '--copy', 'img']);
check($code === 0 && ($r['ok'] ?? null) === true, 'the thank-you one is kept in 2026-thanks/, next year\'s made live: ' . $err . json_encode($r));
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
[$status, $raw, $r] = $post('/api/editions/undo-switch', []);
check($status === 200 && !is_dir($root . '/2026-thanks') && is_dir($root . '/2026') && str_contains((string) file_get_contents($root . '/index.html'), 'ご来場ありがとうございました'), 'taking the last back: the thank-you one live again, the first one still in 2026/: ' . $explain($status, $raw) . ' ' . (is_dir($root . '/2026-thanks') ? json_encode(array_keys($snapshot($root . '/2026-thanks'))) : ''));
[, , $list] = $get('/api/editions');
check(array_column($list['editions'] ?? [], 'state', 'id') === ['thanks' => 'live', '2026' => 'past', '2027' => 'preparing'], 'the ledger after it');

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (switch): {$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
