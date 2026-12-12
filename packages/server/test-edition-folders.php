<?php
// Tests for the editions kept each in its own folder of the site (docs/design/editions.md §14, the
// first stage): the names a folder may have and when one is free, where such an edition is written
// and seen whatever its state, its links (to the other years' folders, to its own blog), a past one
// written as a live one (and a past one at the root still read only), what the list says (each
// one's folder, the page put at the site's top, the last switch's kind), the page put at the top
// (TopPage) byte for byte, and a server that keeps none of them as it was. No way here moves the
// live edition to a folder yet: the rows are put in the database as that way will put them. The
// entry behind a front (trusted-front.php) runs with PHP's built-in server and is called as a front
// calls it; the command line is run as the operator runs it.
// Run: php packages/server/test-edition-folders.php

declare(strict_types=1);

require __DIR__ . '/SvcAuth.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/MovedPages.php';
require __DIR__ . '/StoppedPages.php';
require __DIR__ . '/TopPage.php';

use WebGenEngine\Server\Editions;
use WebGenEngine\Server\StoppedPages;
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
$tmp = sys_get_temp_dir() . '/wge-folders-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$root = $tmp . '/site';
mkdir($data, 0775, true);
mkdir($root, 0775, true);
$key = random_bytes(32);
file_put_contents($tmp . '/key', bin2hex($key));
$client = 'front-test';
$token = 'abcdefghijABCDEFGHIJ0123456789-_abcdefghijk';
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
    'WGE_SITE_VERIFICATION' => $token,
    'WGE_PREVIEW_URL' => 'https://preview.fest.example/',
    'WGE_BACKUPS' => '0',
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
$tablesOf = static function (PDO $db): array {
    return $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
};

// ------------------------------------------------- the names a folder may have

foreach (['2026', 'a', 'fest-2026', '0', str_repeat('a', 63)] as $name) {
    check(Editions::validFolder($name), 'a folder may be named ' . $name);
}
foreach (['', '-a', 'a-', 'A', '2026/x', 'a_b', 'xn--fest', 'media', 'blog', '_wge', '_view', "2026\n", str_repeat('a', 64), '.', '..', 'a.b', 7] as $name) {
    check(!Editions::validFolder($name), 'a folder is not named ' . json_encode($name));
}

// ------------------------------------------------- where an edition in a folder is, and when a folder is free

$memory = new PDO('sqlite::memory:');
$memory->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$unitRoot = $tmp . '/unit-site';
mkdir($unitRoot, 0775, true);
$unit = new Editions($memory, $tmp . '/unit-data', $unitRoot, 'https://fest.example/');
check(!$unit->foldersExist() && $unit->folders() === [], 'without the table, no edition is in a folder');
$unit->setFolder('x', null);
check(!$unit->foldersExist(), 'setting none makes no table');
$memory->exec("CREATE TABLE editions (id TEXT PRIMARY KEY, label TEXT NOT NULL, state TEXT NOT NULL, dir TEXT NOT NULL UNIQUE, archive_path TEXT UNIQUE, created_at INTEGER NOT NULL, switched_at INTEGER)");
$memory->exec("INSERT INTO editions VALUES ('2024', '2024', 'past', '.', '2024', 1, NULL), ('2025', '2025', 'past', 'editions/2025', '2025', 2, NULL), ('2026', '2026', 'live', 'editions/2026', NULL, 3, NULL), ('2027', '2027', 'preparing', 'editions/2027', NULL, 4, NULL)");
$unit->setFolder('2025', '2025');
$unit->setFolder('2026', 'fest-2026');
check($unit->foldersExist() && $unit->folders() === ['2025' => '2025', '2026' => 'fest-2026'], 'the table is made by the first folder set, a row for each');
$threw = false;
try {
    $unit->setFolder('2027', 'media');
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'a name a folder may not have is never set');
$threw = false;
try {
    $unit->setFolder('2027', '2025');
} catch (\PDOException) {
    $threw = true;
}
check($threw && $unit->folders() === ['2025' => '2025', '2026' => 'fest-2026'], 'a folder another edition has is refused, never taken from it');
$unit->setFolder('2026', 'fest-2026');
check($unit->folders() === ['2025' => '2025', '2026' => 'fest-2026'], 'an edition set to its own folder again keeps it');
$rows = [];
foreach ($unit->all() as $row) {
    $rows[$row['id']] = $row;
}
check($rows['2024']['folder'] === null && $rows['2025']['folder'] === '2025' && $rows['2026']['folder'] === 'fest-2026' && $rows['2027']['folder'] === null, 'each row says its folder, null where it has none');
check($unit->siteDirOf($rows['2026']) === $unitRoot . '/fest-2026' && $unit->siteUrlOf($rows['2026']) === 'https://fest.example/fest-2026/', 'the live one in its folder: written there and seen there');
check($unit->siteDirOf($rows['2025']) === $unitRoot . '/2025' && $unit->siteUrlOf($rows['2025']) === 'https://fest.example/2025/', 'a past one in its folder: the same');
check($unit->siteDirOf($rows['2024']) === $unitRoot . '/2024' && $unit->siteUrlOf($rows['2024']) === 'https://fest.example/2024/', 'a past one at the root\'s way: in its archive folder, as before');
check($unit->siteDirOf(Editions::placed($rows['2026'], 'past', 'other')) === $unitRoot . '/fest-2026', 'whatever its state, one in a folder is there');
check($unit->siteDirOf(['folder' => '2027'] + $rows['2027']) === $unitRoot . '/2027' && $unit->siteUrlOf(['folder' => '2027'] + $rows['2027']) === 'https://fest.example/2027/', 'a row given with its folder is taken as it says, before the table');
check($unit->siteDirOf(['folder' => null] + $rows['2026']) === $unitRoot, 'and a row given with none is at the root\'s way, whatever the table says');
$bare = $rows['2026'];
unset($bare['folder']);
check($unit->folderOf($bare) === 'fest-2026', 'a row without the key is read from the table');
$private = ['visibility_set' => 'private'] + $rows['2026'];
check($unit->siteDirOf($private) === $tmp . '/unit-data/editions/2026/private-site' && $unit->siteUrlOf($private) === null, 'a private one in a folder is written in its data, as a private one always is');
check(Editions::pastAtRoot($rows['2024']) && !Editions::pastAtRoot($rows['2025']) && !Editions::pastAtRoot($rows['2026']), 'only a past one at the root\'s way is read only');
$firsts = $unit->archiveFirsts();
sort($firsts);
$firstsBut = $unit->archiveFirsts('2026');
sort($firstsBut);
check($firsts === ['2024', '2025', 'fest-2026'] && $firstsBut === ['2024', '2025'], 'the first folders kept: the past ones\' and those of the editions in folders, the live one\'s too');

check($unit->folderTaken('2024') === 'edition' && $unit->folderTaken('2025') === 'edition' && $unit->folderTaken('fest-2026') === 'edition', 'taken: a past one\'s folder, another edition\'s folder');
check($unit->folderTaken('fest-2026', '2026') === null, 'but not by the edition itself');
check($unit->folderTaken('2027') === null, 'a name nothing has is free');
mkdir($unitRoot . '/img', 0775);
file_put_contents($unitRoot . '/robots.txt', "User-agent: *\n");
mkdir($unitRoot . '/empty', 0775);
check($unit->folderTaken('img') === 'root' && $unit->folderTaken('robots.txt') === 'root' && $unit->folderTaken('empty') === 'root', 'taken: anything at the root by that name, a folder empty or not, a file');
if (@symlink($tmp, $unitRoot . '/elsewhere') && @symlink($tmp . '/nothing-here', $unitRoot . '/gone')) {
    check($unit->folderTaken('elsewhere') === 'root' && $unit->folderTaken('gone') === 'root', 'taken: a link, one leading nowhere too');
}
$memory->exec('CREATE TABLE moved_pages (path TEXT PRIMARY KEY, archive_path TEXT NOT NULL, switch_n INTEGER NOT NULL, sha256 TEXT NOT NULL)');
$memory->exec("INSERT INTO moved_pages VALUES ('access/index.html', '2024', 1, 'x')");
$memory->exec('CREATE TABLE moved_pages_hidden (path TEXT PRIMARY KEY, archive_path TEXT NOT NULL, switch_n INTEGER NOT NULL, sha256 TEXT NOT NULL, html TEXT NOT NULL)');
$memory->exec("INSERT INTO moved_pages_hidden VALUES ('kept/a.html', '2024', 1, 'x', '')");
check($unit->folderTaken('access') === 'stub' && $unit->folderTaken('kept') === 'stub', 'taken: the first folder of a page a switch put at the root, shown or kept apart');
$unit->setFolder('2026', null);
check($unit->folders() === ['2025' => '2025'], 'a folder set to none takes its row away');

// ------------------------------------------------- the page put at the top (TopPage)

$expected = "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
    . "<title>祭 &lt;&quot;合成&quot;&gt; &amp; &apos;展&apos;</title>\n"
    . "<meta name=\"robots\" content=\"noindex\">\n"
    . "<meta name=\"google-site-verification\" content=\"{$token}\">\n"
    . "<meta http-equiv=\"refresh\" content=\"0; url=2026/\">\n"
    . "</head>\n<body>\n"
    . "<p>祭 &lt;&quot;合成&quot;&gt; &amp; &apos;展&apos;は <a href=\"2026/\">2026/</a> にあります。</p>\n"
    . "<p lang=\"en\">Fest &lt;b&gt; is at <a href=\"2026/\">2026/</a>.</p>\n"
    . "</body>\n</html>\n";
check(TopPage::redirect('2026', '祭 <"合成"> & \'展\'', 'Fest <b>', $token) === $expected, 'the page that sends the reader on: its bytes, every value escaped');
$plain = TopPage::redirect('2026', '合成の祭', null, null);
check(!str_contains($plain, 'canonical') && !str_contains($plain, '<script') && !str_contains($plain, 'lang="en"') && !str_contains($plain, 'google-site-verification') && str_contains($plain, '<meta http-equiv="refresh" content="0; url=2026/">'), 'no canonical, no script; no English line nor token where there is none');
check(str_contains(TopPage::redirect('2026', null, null, null), '<title>2026/</title>') && str_contains(TopPage::redirect('2026', null, null, null), '<p>このサイトは <a href="2026/">2026/</a> にあります。</p>'), 'without the site\'s name: the folder\'s name alone');
$checked = ['blogTitle' => 'ブログ', 'siteName' => '合成の祭 2026', 'langs' => ['ja', 'en'], 'names' => ['en' => 'Synthetic fest 2026'], 'share' => [], 'google' => ['verification' => $token]];
check(TopPage::pageFor('redirect', '2026', $checked, true) === TopPage::redirect('2026', '合成の祭 2026', 'Synthetic fest 2026', $token), 'from the edition\'s settings: its name in each language and its token');
check(TopPage::pageFor('redirect', '2026', $checked, false) === TopPage::redirect('2026', '合成の祭 2026', 'Synthetic fest 2026', null), 'the token only while it is shown to everyone');
check(TopPage::pageFor('redirect', '2026', ['siteName' => ''] + $checked, true) === TopPage::redirect('2026', null, null, $token), 'a site without a name: the folder\'s name alone (never the blog\'s, never the name tag)');
check(TopPage::pageFor('stopped', '2026', $checked, true) === StoppedPages::pageFor($checked) && str_contains(StoppedPages::pageFor($checked), 'Synthetic fest 2026 is not available'), 'stopped: the words of a stopped site, the same bytes');
check(StoppedPages::pageFor(['siteName' => '', 'blogTitle' => 'ブログ', 'langs' => null, 'names' => []]) === StoppedPages::page('ブログ', null), 'the stopped site\'s words are as before');

$topDb = new PDO('sqlite::memory:');
$topDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$top = new TopPage($topDb);
$topRoot = $tmp . '/top-site';
mkdir($topRoot, 0775, true);
check(!$top->exists() && $top->row() === null && $top->state($topRoot) === null && $top->said($unit, $topRoot) === null, 'none put: no table, no row, nothing said');
$before = $top->snapshot($topRoot);
$a = TopPage::redirect('2025', '合成の祭', null, null);
$shaA = $top->put($topRoot, $a);
check($shaA === hash('sha256', $a) && file_get_contents($topRoot . '/index.html') === $a && !$top->exists(), 'put: the file, and its SHA-256 to record (no table yet)');
$top->restore($before, $topRoot, [$shaA]);
check(!file_exists($topRoot . '/index.html') && !$top->exists(), 'put back as it was: a page written where nothing was is taken away, and no table is made');
$top->put($topRoot, $a);
$top->record('2025', 'redirect', $shaA);
check($top->row() === ['path' => 'index.html', 'id' => '2025', 'kind' => 'redirect', 'sha256' => $shaA] && $top->isRecorded($topRoot) && $top->state($topRoot) === 'ok', 'recorded: its row, and the file as it was put');
$said = $top->said($unit, $topRoot);
check($said === ['id' => '2025', 'url' => 'https://fest.example/2025/', 'kind' => 'redirect', 'state' => 'ok'], 'what the list says of it: ' . json_encode($said));
$kept = $top->snapshot($topRoot);
$b = TopPage::redirect('2026', '合成の祭', null, null);
$shaB = $top->put($topRoot, $b);
$top->restore($kept, $topRoot, [$shaB]);
check(file_get_contents($topRoot . '/index.html') === $a && $top->row()['sha256'] === $shaA, 'a failure puts the page before back over the one written meanwhile');
$top->put($topRoot, $b);
$top->record('2026', 'redirect', $shaB);
$top->restore($kept, $topRoot);
check(file_get_contents($topRoot . '/index.html') === $a && $top->row()['id'] === '2025', 'and over one recorded meanwhile, the row as it was');
file_put_contents($topRoot . '/index.html', 'the operator\'s');
check(!$top->isRecorded($topRoot) && $top->state($topRoot) === 'changed', 'changed by hand: no longer WGE\'s');
$top->restore($kept, $topRoot, [$shaB]);
check(file_get_contents($topRoot . '/index.html') === 'the operator\'s', 'an operator\'s file is never written over when putting back');
$operators = $top->snapshot($topRoot);
check($operators['bytes'] === null && $operators['there'] === true, 'nor kept as WGE\'s');
check($top->remove($topRoot) === false && file_get_contents($topRoot . '/index.html') === 'the operator\'s' && $top->row() === null, 'taken away: the row only, the operator\'s file stays');
unlink($topRoot . '/index.html');
$top->record('2025', 'redirect', $shaA);
check($top->state($topRoot) === 'missing', 'nothing there: missing');
$top->put($topRoot, $a);
$stopped = TopPage::pageFor('stopped', '2025', $checked, true);
$top->record('2025', 'stopped', $top->put($topRoot, $stopped));
check(($top->said($unit, $topRoot)['stopped'] ?? null) === true && $top->said($unit, $topRoot)['kind'] === 'stopped', 'stopped: said so');
check($top->remove($topRoot) === true && !file_exists($topRoot . '/index.html') && $top->row() === null, 'taken away: the file as it was put, and the row');
$threw = false;
try {
    $top->record('2025', 'other', $shaA);
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'a kind not known is never recorded');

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
register_shutdown_function(static function () use (&$server, $tmp, $rm): void {
    if ($server !== null) {
        proc_terminate($server);
    }
    $rm($tmp);
});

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

/** @return array{0: int, 1: string, 2: string} exit code, standard output, standard error */
$cli = static function (array $args) use ($entry, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY, $entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};
$publish = static function (string $prefix, string $id, string $source, ?array $meta) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source] + ($meta === null ? [] : ['meta' => $meta]));
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
$database = static function () use ($data): PDO {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
};
$listed = static function () use ($get): array {
    [$status, $body] = $get('/api/editions');
    $by = [];
    foreach ($body['editions'] ?? [] as $said) {
        $by[$said['id']] = $said;
    }
    return [$status, $body ?? [], $by];
};
/**
 * The addresses in the page at $page (a path from the site's root) that do not reach a file of the
 * site (resolved from the page's folder, a folder meaning its index.html).
 */
$reach = static function (string $page) use ($root): array {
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

// ------------------------------------------------- a server that keeps no edition in a folder: as before

check($publish('', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2024</Heading>\n  <Text><Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), 'the site as it is: its first page');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内 2024</Heading>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), 'the site as it is: a page in a folder');
check($publish('', 'hello', "<Text>2024 年のこんにちは</Text>\n", ['title' => 'はじめまして', 'date' => '2024-10-01']), 'the site as it is: a post');
[$code, , $err] = $cli(['--edition-create', '2026', '--label', '2026 年のサイト', '--first', '2024', '--first-label', '2024 年のサイト', '--site-name', '合成の祭 2026']);
check($code === 0, 'the first edition named, and 2026 made: ' . $err);
[$code, , $err] = $cli(['--edition-create', '2025', '--label', '2025 年のサイト', '--site-name', '合成の祭 2025']);
check($code === 0, '2025 made: ' . $err);
$root0 = $snapshot($root);
check(isset($root0['index.html'], $root0['info/a.html'], $root0['blog/hello/index.html'], $root0['sitemap.xml']), 'the live site is written at the root');
$db = $database();
$tables0 = $tablesOf($db);
unset($db);
check(!in_array(Editions::FOLDERS, $tables0, true) && !in_array(TopPage::TABLE, $tables0, true), 'no table of folders nor of the page at the top is made');
[$status, $list0, $by0] = $listed();
check($status === 200 && !array_key_exists('top', $list0) && array_key_exists('lastSwitch', $list0) && $list0['lastSwitch'] === null, 'the list says no page at the top, no switch');
check(array_filter($by0, static fn (array $said): bool => array_key_exists('folder', $said)) === [] && ($by0['2024']['url'] ?? null) === 'https://fest.example/' && ($by0['2026']['url'] ?? null) === 'https://preview.fest.example/2026/', 'no edition says a folder; their addresses as before');
[$code, $out] = $cli(['--edition-visibility-check']);
$report = json_decode($out, true);
check($code === 0 && ($report['ok'] ?? null) === true && ($report['folders'] ?? null) === [] && ($report['topPage'] ?? null) === false, 'the check before going back: nothing in folders, no page at the top (0)');
[$code] = $cli(['--rebuild']);
[$code2] = $cli(['--cron']);
$db = $database();
// Cron's own record is made by its first run, as always.
$tables1 = array_values(array_diff($tablesOf($db), ['cron_runs']));
check($code === 0 && $code2 === 0 && $snapshot($root) === $root0 && $tables1 === array_values(array_diff($tables0, ['cron_runs'])), 'writing every edition again and cron: not a byte of the site changes, and no table is made: ' . json_encode([array_keys(array_diff_assoc($snapshot($root), $root0)), array_diff($tables1, $tables0)]));
unset($db);

// ------------------------------------------------- each in its folder (the rows put as the move to folders will put them)

// 2024 (the first) past at the root's way, in 2024/; 2025 past in its folder 2025/; 2026 live in its
// folder 2026/. The live one leaves first (one live edition at most).
$db = $database();
$db->exec("UPDATE editions SET state = 'past', archive_path = '2024' WHERE id = '2024'");
$db->exec("UPDATE editions SET state = 'past', archive_path = '2025' WHERE id = '2025'");
$db->exec("UPDATE editions SET state = 'live' WHERE id = '2026'");
$db->exec('CREATE TABLE edition_folders (id TEXT PRIMARY KEY, folder TEXT NOT NULL UNIQUE, since INTEGER NOT NULL)');
$db->exec("INSERT INTO edition_folders VALUES ('2025', '2025', 1), ('2026', '2026', 1)");
unset($db);
// What 2024 wrote at the root is no edition's now: taken away, and 2024 written again in its folder.
foreach (scandir($root) ?: [] as $name) {
    if ($name !== '.' && $name !== '..') {
        is_dir($root . '/' . $name) ? $rm($root . '/' . $name) : unlink($root . '/' . $name);
    }
}
[$code, $out, $err] = $cli(['--rebuild', '--edition', '2024']);
check($code === 0 && is_file($root . '/2024/index.html') && is_file($root . '/2024/info/a.html') && !is_dir($root . '/2024/blog'), 'a past one at the root\'s way: written in its folder, without its blog, as before: ' . $err);

$top26 = "<Section>\n  <Heading level=\"1\">合成の祭 2026</Heading>\n  <Text><Link href=\"/2025/\">2025 年</Link>・<Link href=\"/2024/\">2024 年</Link>・<Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/\">ブログ</Link>・<Link href=\"/\">トップ</Link></Text>\n</Section>\n";
check($publish('', 'top', $top26, ['title' => 'トップ', 'path' => 'index.html']), '2026, live in its folder: its first page');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内 2026</Heading>\n  <Text><Link href=\"/\">トップ</Link>・<Link href=\"/2025/\">2025 年</Link>・<Link href=\"/blog/news26/\">記事</Link></Text>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), '2026: a page in a folder');
check($publish('', 'news26', "<Text>2026 年のお知らせ</Text>\n", ['title' => 'お知らせ', 'date' => '2026-10-01']), '2026: a post');
check($publish('/e/2025', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2025</Heading>\n  <Text><Link href=\"/2026/\">2026 年</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2025, past in its folder, is written: its first page');
check($publish('/e/2025', 'report25', "<Text>2025 年の報告</Text>\n", ['title' => '報告', 'date' => '2025-12-01']), '2025: a post, after it became past');
[$status, $body] = $post('/e/2024/api/pages/top/load', ['initialSource' => '', 'meta' => ['title' => 't', 'path' => 'index.html']]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-past', 'a past one at the root\'s way is still read only');

$site = $snapshot($root);
foreach (['2026/index.html', '2026/info/a.html', '2026/blog/index.html', '2026/blog/news26/index.html', '2026/blog/feed.xml', '2026/sitemap.xml', '2026/style.css', '2025/index.html', '2025/blog/report25/index.html', '2025/blog/feed.xml', '2025/sitemap.xml'] as $path) {
    check(isset($site[$path]), 'written in its folder: ' . $path);
}
check(array_filter(array_keys($site), static fn (string $p): bool => !str_contains($p, '/')) === [], 'nothing is written at the root itself: ' . implode(' ', array_filter(array_keys($site), static fn (string $p): bool => !str_contains($p, '/'))));
$html26 = (string) file_get_contents($root . '/2026/index.html');
check(str_contains($html26, 'href="../2025/"') && str_contains($html26, 'href="../2024/"'), 'its links to the other years\' folders go up to the root');
check(str_contains($html26, 'href="info/a.html"') && str_contains($html26, 'href="blog/"') && !str_contains($html26, 'href="../blog/"'), 'its own pages and its own blog stay in its folder');
check($reach('2026/index.html') === [] && $reach('2026/info/a.html') === [] && $reach('2025/index.html') === [] && $reach('2026/blog/news26/index.html') === [], 'every link reaches a file: ' . json_encode([$reach('2026/index.html'), $reach('2026/info/a.html'), $reach('2025/index.html'), $reach('2026/blog/news26/index.html')]));
check(str_contains($html26, '<link rel="canonical" href="https://fest.example/2026/">') && str_contains((string) file_get_contents($root . '/2026/sitemap.xml'), '<loc>https://fest.example/2026/info/a.html</loc>'), 'its addresses are its folder\'s');
check(str_contains($html26, '<meta name="google-site-verification" content="' . $token . '">') && str_contains((string) file_get_contents($root . '/2025/index.html'), 'google-site-verification'), 'its top page has its token, a past one in its folder\'s too');
check(!str_contains((string) file_get_contents($root . '/2024/index.html'), 'google-site-verification'), 'a past one at the root\'s way has none, as before');
check(str_contains((string) file_get_contents($root . '/2026/blog/feed.xml'), 'https://fest.example/2026/blog/news26/'), 'its feed says its blog\'s addresses');
[$status, $body] = $post('/api/pages/odd/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => '2025/x.html']]);
check($status === 409 && ($body['reason'] ?? null) === 'path-reserved', 'a page of the live one never takes another year\'s folder\'s name');
[$status, $body] = $post('/e/2025/api/pages/odd/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => '2024/x.html']]);
check($status === 409 && ($body['reason'] ?? null) === 'path-reserved', 'nor a page of a past one in its folder');
[$status, $body] = $post('/e/2025/api/pages/odd2/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => 'blog-notes/x.html']]);
check($status === 200, 'a name of its own is its own');
[$status, $ping] = $get('/e/2025/api/ping');
check($status === 200 && ($ping['siteUrl'] ?? null) === 'https://fest.example/2025/' && ($ping['edition']['state'] ?? null) === 'past', 'a past one in its folder is seen there');

// ------------------------------------------------- a past one in its folder: its settings, theme and types

[$status, $settings] = $get('/api/editions/2025/settings');
check($status === 200 && ($settings['settings']['name'] ?? null) === '合成の祭 2025', 'its settings are read');
[$status, $body] = $post('/api/editions/2025/settings', ['settings' => ['name' => '合成の祭 2025（報告）'] + $settings['settings'], 'expectedHash' => $settings['hash']]);
check($status === 200 && ($body['ok'] ?? null) === true && ($body['edition']['url'] ?? null) === 'https://fest.example/2025/', 'and changed: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(str_contains((string) file_get_contents($root . '/2025/index.html'), '合成の祭 2025（報告）'), 'its pages are written again with them');
[$status, $theme] = $get('/api/editions/2025/theme');
[$status2, $body] = $post('/api/editions/2025/theme', ['theme' => $theme['theme'] ?? null, 'expectedHash' => $theme['hash'] ?? null]);
check($status === 200 && $status2 === 200 && ($body['ok'] ?? null) === true, 'its theme is written, never refused for being past: ' . $status2 . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[, $types] = $get('/api/editions/2025/types');
[$status, $body] = $post('/api/editions/2025/types', ['types' => ['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], 'expectedHash' => $types['hash'] ?? null, 'dryRun' => true]);
check($status === 200 && ($body['ok'] ?? null) === true, 'nor its types: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
foreach (['theme', 'types', 'theme/restore'] as $what) {
    [$status, $body] = $post('/api/editions/2024/' . $what, []);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-past', 'a past one at the root\'s way: its ' . $what . ' refused, as before');
}

// ------------------------------------------------- cron and --rebuild

$db = $database();
$db->exec('DELETE FROM cron_runs');
unset($db);
[$code, , $err] = $cli(['--cron']);
$db = $database();
$cronReport = json_decode((string) $db->query('SELECT report FROM cron_runs ORDER BY started_at DESC LIMIT 1')->fetchColumn(), true);
unset($db);
check($code === 0 && isset($cronReport['editions']['2025']) && !isset($cronReport['editions']['2024']) && !isset($cronReport['editions']['2026']), 'cron runs the past one in its folder too (the live one as the site), not the one at the root\'s way: ' . $err . json_encode($cronReport['editions'] ?? null));
$site1 = $snapshot($root);
[$code, $out, $err] = $cli(['--rebuild']);
check($code === 0 && substr_count($out, 'wrote') === 3 && $snapshot($root) === $site1, 'writing every edition again gives the same bytes, each in its folder: ' . $err);

// ------------------------------------------------- what the list says

[$status, $list, $by] = $listed();
check($status === 200 && ($by['2026']['folder'] ?? null) === '2026' && ($by['2026']['url'] ?? null) === 'https://fest.example/2026/' && ($by['2026']['state'] ?? null) === 'live', 'the live one: its folder and its address');
check(($by['2025']['folder'] ?? null) === '2025' && ($by['2025']['url'] ?? null) === 'https://fest.example/2025/' && ($by['2025']['archivePath'] ?? null) === '2025', 'the past one in its folder: the same, its archive path its folder');
check(!array_key_exists('folder', $by['2024'] ?? []) && ($by['2024']['url'] ?? null) === 'https://fest.example/2024/', 'the past one at the root\'s way says none');
check(!array_key_exists('top', $list), 'no page at the top yet: none said');
$pageTop = TopPage::redirect('2026', '合成の祭 2026', 'Synthetic fest', $token);
file_put_contents($root . '/index.html', $pageTop);
$db = $database();
$db->exec("CREATE TABLE top_page (path TEXT PRIMARY KEY, id TEXT NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('redirect', 'stopped')), sha256 TEXT NOT NULL)");
$db->prepare("INSERT INTO top_page VALUES ('index.html', '2026', 'redirect', ?)")->execute([hash('sha256', $pageTop)]);
$db->exec('CREATE TABLE edition_switches (n INTEGER PRIMARY KEY, at INTEGER NOT NULL, from_id TEXT NOT NULL, to_id TEXT NOT NULL, archive_path TEXT NOT NULL, record TEXT NOT NULL, undone_at INTEGER)');
$db->exec("INSERT INTO edition_switches VALUES (1, 5, '2024', '2025', '2024', '{}', NULL)");
unset($db);
[, $list] = $listed();
check(($list['top'] ?? null) === ['id' => '2026', 'url' => 'https://fest.example/2026/', 'kind' => 'redirect', 'state' => 'ok'], 'the page at the top: where it sends, what it is, as it was put: ' . json_encode($list['top'] ?? null));
check(is_array($list['lastSwitch'] ?? null) && !array_key_exists('kind', $list['lastSwitch']) && !array_key_exists('folder', $list['lastSwitch']), 'a switch of the root\'s way says no kind, as before');
$db = $database();
$db->exec("INSERT INTO edition_switches VALUES (2, 6, '2026', '2026', '2026', '{\"kind\":\"folders\",\"folder\":\"2026\"}', NULL)");
unset($db);
[, $list] = $listed();
check(($list['lastSwitch']['kind'] ?? null) === 'folders' && ($list['lastSwitch']['folder'] ?? null) === '2026' && ($list['lastSwitch']['n'] ?? null) === 2, 'the move to folders says its kind and folder');
[$code] = $cli(['--rebuild']);
[, $list] = $listed();
check($code === 0 && (string) file_get_contents($root . '/index.html') === $pageTop && ($list['top']['state'] ?? null) === 'ok', '--rebuild never touches the page at the top');
file_put_contents($root . '/index.html', $pageTop . '<!-- by hand -->');
[, $list] = $listed();
check(($list['top']['state'] ?? null) === 'changed', 'changed by hand: said so');
unlink($root . '/index.html');
[, $list] = $listed();
check(($list['top']['state'] ?? null) === 'missing', 'taken away: said so');

[$code, $out] = $cli(['--edition-visibility-check']);
$report = json_decode($out, true);
check($code === 1 && ($report['ok'] ?? null) === false && ($report['folders'] ?? null) === [['id' => '2025', 'folder' => '2025'], ['id' => '2026', 'folder' => '2026']] && ($report['topPage'] ?? null) === true && str_contains((string) ($report['message'] ?? ''), '2026-12-12'), 'the check before going back: the editions in folders and the page at the top (1)');

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (edition folders): {$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
