<?php
// Tests for taking a site's source out as a zip and putting it back (SiteSource.php,
// docs/design/site-export.md): every table WebGenEngine makes is said to be read or left out; the zip
// holds each page, part, post and thing as it is kept, the settings for reading, and nothing of the
// people, the forms' messages or the server's paths; taken out and put back untouched it writes
// nothing; changed by hand it writes drafts only (the site's folder, the settings and what is
// published stay as they were), refuses what it must with its reason, and deletes nothing; admins
// only, through Standalone as the entry wires it. Usage: php packages/server/test-site-source.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Forms.php';
require __DIR__ . '/Mail.php';
// Its data in SQLite, or in MySQL where WGE_TEST_MYSQL names a server (CI's mysql jobs).
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/FormNotices.php';
require __DIR__ . '/FormRules.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/SiteFiles.php';
require __DIR__ . '/SiteAdmin.php';
require __DIR__ . '/Media.php';
require __DIR__ . '/Zip.php';
require __DIR__ . '/SiteSource.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\SiteSource;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Zip;
use WebGenEngine\Source\SourceFormat;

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

/** Every file under $dir with its bytes' hash and its time, by path. @return array<string, string> */
function folderState(string $dir): array
{
    $out = [];
    $walk = static function (string $at) use (&$walk, &$out, $dir): void {
        foreach (is_dir($at) ? scandir($at) : [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $at . '/' . $name;
            if (is_dir($path)) {
                $walk($path);
            } else {
                clearstatcache(true, $path);
                $out[substr($path, strlen($dir) + 1)] = hash_file('sha256', $path) . ' ' . filemtime($path);
            }
        }
    };
    $walk($dir);
    ksort($out);
    return $out;
}

/**
 * Every table's rows, in order: what a check must leave as it was. The sessions are left out (signing
 * in, and a session's time of use, written once a minute of the test's clock).
 */
function tablesState(PDO $db): array
{
    $out = [];
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT IN ('sessions', 'session_info', 'login_attempts') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $out[$table] = $db->query('SELECT * FROM "' . $table . '" ORDER BY 1, 2')->fetchAll(PDO::FETCH_ASSOC);
    }
    return $out;
}

/** The files of a zip, by name. @return array<string, string> */
function unzip(string $zip): array
{
    $out = [];
    foreach (Zip::read($zip) as $e) {
        if (!$e['dir']) {
            $out[$e['name']] = Zip::extract($zip, $e);
        }
    }
    return $out;
}

/** A zip of $files ([name => bytes]), as a person might make one again (no manifest of WGE's own needed). */
function zipOf(array $files): string
{
    $list = [];
    foreach ($files as $name => $bytes) {
        // A name of digits only is an integer key here.
        $list[] = [(string) $name, $bytes];
    }
    return Zip::build($list, 1_765_262_400, 'Asia/Tokyo');
}

/** A zip of $files stored, every name marked UTF-8, built by hand (Zip::build writes ASCII names only). */
function zipUtf8(array $files): string
{
    $local = '';
    $central = '';
    foreach ($files as $name => $bytes) {
        $name = (string) $name;
        $common = pack('vvvvvVVVv', 10, 0x0800, 0, 0, 0x5821, crc32($bytes), strlen($bytes), strlen($bytes), strlen($name));
        $central .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvvVV', 0, 0, 0, 0, 0, strlen($local)) . $name;
        $local .= "PK\x03\x04" . $common . pack('v', 0) . $name . $bytes;
    }
    return $local . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($central), strlen($local), 0);
}

/** The check's items by file. */
function byFile(array $body): array
{
    $out = [];
    foreach ($body['items'] ?? [] as $item) {
        $out[$item['file']] = $item;
    }
    return $out;
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-site-source-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$clock = 1_765_262_400_000;
$now = static function () use (&$clock): int {
    return $clock += 1000;
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$host = '127.0.0.1:8770';
$pw = ['admin' => 'admin-password-1', 'editor' => 'editor-password-1', 'writer' => 'writer-password-1'];

/**
 * A site on its own, wired as standalone-entry.php wires it: its data folder with site.json (and
 * theme.json, types.json when given), and a way to send a request as one of its people.
 */
function makeSite(string $dir, array $screen, ?array $types, string $siteUrl = 'http://127.0.0.1:8771/', ?int $limit = null, array $options = []): array
{
    global $packages, $format, $now, $host, $pw, $json;
    mkdir($dir . '/site', 0775, true);
    file_put_contents($dir . '/' . SiteAdmin::FILE, json_encode($screen, JSON_UNESCAPED_UNICODE));
    if ($types !== null) {
        file_put_contents($dir . '/types.json', json_encode($types, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        copy($packages . '/source/theme.default.json', $dir . '/theme.json');
    }
    $db = TestDb::open('sqlite:' . $dir . '/wge.sqlite');
    $accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
    foreach (['admin', 'editor', 'writer'] as $role) {
        $accounts->addUser($role, $role, $pw[$role]);
    }
    $operator = static fn (string $key): string => '';
    $schedules = new Schedules($db);
    $cron = new Cron($db, $dir);
    $backups = new Backups($db, $dir, $dir . '/site', settingsFile: SiteAdmin::FILE);
    $origins = ['http://127.0.0.1:8770'];
    $open = static function () use ($packages, $dir, $db, $format, $operator, $origins, $host, $schedules, $cron, $backups, $siteUrl): array|string {
        $screen = SiteAdmin::readScreen($dir . '/' . SiteAdmin::FILE);
        return is_string($screen) ? $screen : SiteAdmin::open($packages, $dir, $dir . '/site', $siteUrl, $db, $format, SiteAdmin::merged($operator, $screen), $origins, '', [$host], $schedules, $cron, $backups);
    };
    $cookies = [];
    $source = null;
    $as = static function (?string $who, string $method, string $target, mixed $body = null, array $extra = []) use ($open, $accounts, $db, $packages, $dir, $origins, $operator, $now, &$cookies, $json, $host, $pw, $siteUrl, $limit, &$source, $options): array {
        $opened = $open();
        if (is_string($opened)) {
            return [503, $opened, []];
        }
        // options: SiteSource's own named arguments, and "settings" for its settings (a closure).
        $settings = $options['settings'] ?? SiteAdmin::merged($operator, SiteAdmin::readScreen($dir . '/' . SiteAdmin::FILE));
        $source = new SiteSource($opened['api'], $db, SourceFormat::fromSchemaFile($packages . '/source/schema.json'), $opened['data'], $dir . '/site', $dir, $settings, $siteUrl, 'Asia/Tokyo', $now, $limit, ...array_diff_key($options, ['settings' => true]));
        $sa = new Standalone($accounts, $opened['api'], $db, $packages, $dir . '/site', $origins, $dir . '/audit.jsonl', $now, copySamples: $opened['copySamples'], theme: $opened['theme'], forms: $opened['forms'], siteAdmin: new SiteAdmin($dir, $operator, $open, $db, $packages . '/source'), plugins: $opened['plugins'], siteSource: $source);
        if ($who !== null && !isset($cookies[$who])) {
            [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $who, 'password' => $pw[$who]]), ['host' => $host] + $json);
            preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
            $cookies[$who] = $m[1] ?? '';
        }
        $h = ['host' => $host] + ($who === null ? [] : ['cookie' => 'wge-session=' . $cookies[$who]]) + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770'] : []) + $extra;
        [$status, $headers, $out] = $sa->handle($method, $target, is_string($body) ? $body : ($body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), $h);
        return [$status, str_starts_with($headers['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out, $headers];
    };
    // The SiteSource of the last request (by reference: an arrow function would keep the null of now).
    return ['db' => $db, 'dir' => $dir, 'as' => $as, 'source' => static function () use (&$source): ?SiteSource {
        return $source;
    }];
}

// ------------------------------------------------- part 1: every table is read or left out

$made = [];
foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
    if (!str_starts_with(basename($file), 'test')) {
        preg_match_all('/CREATE TABLE IF NOT EXISTS ([a-z_]+)/', (string) file_get_contents($file), $m);
        $made = array_merge($made, $m[1]);
    }
}
$made = array_values(array_unique($made));
check(count($made) >= 20 && array_diff($made, array_keys(SiteSource::TABLES)) === [], 'every table WebGenEngine makes is said to be read or left out by the export: not said ' . json_encode(array_values(array_diff($made, array_keys(SiteSource::TABLES)))));
check(array_diff(array_unique(array_values(SiteSource::TABLES)), ['read', 'left']) === [], 'each is "read" or "left"');
check(array_diff(Backups::RESTORED, array_keys(SiteSource::TABLES)) === [] && array_diff(Backups::KEPT, array_keys(SiteSource::TABLES)) === [], 'the tables a restore puts back or keeps are each said here too (a table added to one is added here)');
check(array_filter(Backups::KEPT, static fn (string $t): bool => SiteSource::TABLES[$t] !== 'left') === [], 'none of the tables a restore keeps (people, sign-in, the server\'s own records) is read');
check(array_diff(['pages', 'versions', 'page_meta', 'page_lang', 'design_draft', 'design_versions'], array_keys(array_filter(SiteSource::TABLES, static fn (string $v): bool => $v === 'read'))) === [], 'the pages, their versions, titles, languages and fonts are read');
foreach (['form_messages', 'users', 'second_factors', 'recovery_codes', 'sessions', 'plugin_state', 'form_notify'] as $table) {
    check((SiteSource::TABLES[$table] ?? null) === 'left', "{$table} is left out");
}
check(SiteSource::iniBytes('8M') === 8_388_608 && SiteSource::iniBytes('128m') === 134_217_728 && SiteSource::iniBytes('1G') === 1_073_741_824 && SiteSource::iniBytes('512K') === 524_288 && SiteSource::iniBytes('-1') === -1 && SiteSource::iniBytes('0') === 0 && SiteSource::iniBytes('x') === 0, 'php.ini sizes are read');
check(SiteSource::pageIdFor('index.html', []) === 'top' && SiteSource::pageIdFor('en/about.html', []) === 'en-about' && SiteSource::pageIdFor('part-x.html', []) === 'page-part-x' && SiteSource::pageIdFor('data-x.html', []) === 'page-data-x' && SiteSource::pageIdFor('a.html', ['a' => true, 'a-2' => true]) === 'a-3', 'a new page\'s id is made as the editor makes it (posts-core.mjs pageIdFor)');

// ------------------------------------------------- part 2: a site with a blog and two languages, taken out

$types = ['version' => 1, 'types' => [[
    'id' => 'exhibitor', 'label' => '出展', 'title' => 'name',
    'fields' => [['name' => 'name', 'label' => '企画名', 'type' => 'text', 'required' => true], ['name' => 'about', 'label' => '紹介', 'type' => 'longtext']],
]]];
$s = makeSite($tmp . '/full', ['name' => '合成の祭', 'nameEn' => 'Synthetic Fest', 'langs' => 'ja,en', 'blogTitle' => '合成のブログ', 'analytics' => '', 'verification' => str_repeat('a', 43)], $types);
$as = $s['as'];
$db = $s['db'];
$entry = static fn (array $fields): string => json_encode(['v' => 1, 'fields' => $fields], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
$admin = static fn (string $method, string $target, mixed $body = null, array $extra = []): array => $as('admin', $method, $target, $body, $extra);
[, $media] = $admin('POST', '/api/media', ['data' => base64_encode($png)]);
$picture = substr($media['src'], strlen('../media/'));
$top = "<Section>\n  <Heading level=\"1\">合成のトップ</Heading>\n  <Image src=\"../media/{$picture}\" alt=\"合成の絵\" />\n</Section>\n";
$admin('POST', '/api/pages/top/load', ['initialSource' => $top, 'meta' => ['title' => '合成のトップ', 'path' => 'index.html']]);
$admin('POST', '/api/pages/top/publish', ['revision' => 0]);
$admin('POST', '/api/pages/access/load', ['initialSource' => "<Text>合成のアクセス</Text>\n", 'meta' => ['title' => 'アクセス', 'path' => 'access.html', 'description' => '合成の説明']]);
$admin('POST', '/api/pages/en-top/load', ['initialSource' => "<Text>Synthetic top</Text>\n", 'meta' => ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']]);
$admin('POST', '/api/pages/en-top/publish', ['revision' => 0]);
$admin('POST', '/api/pages/part-header/load', ['initialSource' => "<Section padding=\"sm\">\n  <Text>合成の祭</Text>\n</Section>\n"]);
$admin('POST', '/api/pages/part-header/publish', ['revision' => 0]);
$admin('POST', '/api/pages/part-header-en/load', ['initialSource' => "<Text>Synthetic Fest</Text>\n"]);
$admin('POST', '/api/pages/part-404/load', ['initialSource' => "<Heading level=\"1\">合成の 404</Heading>\n"]);
$admin('POST', '/api/pages/hello/load', ['initialSource' => "<Text>合成の記事</Text>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-12-01']]);
$admin('POST', '/api/pages/hello/publish', ['revision' => 0]);
$admin('POST', '/api/pages/data-exhibitor-chorus/load', ['initialSource' => $entry(['name' => '合成のコーラス']), 'create' => true]);
$admin('POST', '/api/pages/data-exhibitor-chorus/publish', ['revision' => 0]);
[, $saved] = $admin('POST', '/api/pages/data-exhibitor-chorus/draft', ['source' => $entry(['name' => '合成のコーラス', 'about' => '下書きだけの紹介']), 'baseRevision' => 0]);
$admin('POST', '/api/pages/old/load', ['initialSource' => "<Text>合成の古いページ</Text>\n", 'meta' => ['title' => '古い', 'path' => 'old.html']]);
$admin('POST', '/api/pages/old/delete', []);
[$status] = $admin('POST', '/api/design/draft', ['design' => ['fonts' => ['body' => 'noto-sans-jp']], 'baseRevision' => 0]);
check($status === 200 && ($saved['ok'] ?? false), 'the synthetic site is made');

[$status, $info] = $admin('GET', '/api/site-source');
check($status === 200 && $info['kind'] === 'site-blog' && $info['zlib'] === true && $info['limit'] > 1_000_000 && $info['media']['draft'] === ['count' => 1, 'bytes' => strlen($png)] && $info['media']['published'] === ['count' => 1, 'bytes' => strlen($png)], 'what the screen is told first: the kind, zlib, the limit and the pictures: ' . json_encode($info));

$tablesBefore = tablesState($db);
$siteBefore = folderState($s['dir'] . '/site');
[$status, $zip, $headers] = $admin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
check($status === 200 && $headers['Content-Type'] === 'application/zip' && preg_match('/^attachment; filename="webgenengine-draft-\d{8}-\d{4}\.zip"$/D', $headers['Content-Disposition']) === 1 && ($headers['Cache-Control'] ?? '') === 'no-store, private', 'taken out: a zip, named by the time, never kept by a cache: ' . json_encode($headers));
$files = unzip($zip);
check(array_keys($files) === ['manifest.json', 'README.txt', 'site.json', 'theme.json', 'types.json', 'design.json', 'pages/access.wge', 'pages/en/index.wge', 'pages/index.wge', 'parts/404.wge', 'parts/header-en.wge', 'parts/header.wge', 'posts/hello.wge', 'data/exhibitor/chorus.json'], 'the files, in the order the design says (the page in the bin left out, no pictures): ' . json_encode(array_keys($files)));
$drafts = $db->query('SELECT id, draft_source FROM pages')->fetchAll(PDO::FETCH_KEY_PAIR);
check($files['pages/index.wge'] === $drafts['top'] && $files['pages/access.wge'] === $drafts['access'] && $files['pages/en/index.wge'] === $drafts['en-top'] && $files['parts/header.wge'] === $drafts['part-header'] && $files['parts/404.wge'] === $drafts['part-404'] && $files['posts/hello.wge'] === $drafts['hello'] && $files['data/exhibitor/chorus.json'] === $drafts['data-exhibitor-chorus'], 'each is the draft as it is kept, byte for byte');
check(str_contains($files['data/exhibitor/chorus.json'], '下書きだけの紹介'), 'a thing\'s draft, not its live version');
$manifest = json_decode($files['manifest.json'], true);
check($manifest['format'] === 'webgenengine-site-source' && $manifest['version'] === 1 && $manifest['of'] === 'draft' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+09:00$/D', $manifest['exported']) === 1 && $manifest['site'] === ['kind' => 'site-blog', 'name' => '合成の祭', 'langs' => ['ja', 'en']], 'the manifest says the form, its version, what and when (in the site\'s time zone), and the site: ' . json_encode(array_diff_key($manifest, ['files' => 1]), JSON_UNESCAPED_UNICODE));
$listed = [];
foreach ($manifest['files'] as $item) {
    $listed[$item['file']] = $item;
}
check(array_keys($listed) === array_slice(array_keys($files), 2), 'every file but the manifest and README is listed');
$hashes = true;
foreach ($listed as $file => $item) {
    $hashes = $hashes && $item['sha256'] === hash('sha256', $files[$file]);
}
check($hashes, 'each with its bytes\' hash');
check($listed['pages/index.wge'] === ['file' => 'pages/index.wge', 'kind' => 'page', 'id' => 'top', 'title' => '合成のトップ', 'path' => 'index.html', 'description' => '', 'lang' => 'ja', 'published' => true, 'sha256' => hash('sha256', $files['pages/index.wge'])], 'a page: its id, title, path, description, language, whether published: ' . json_encode($listed['pages/index.wge'], JSON_UNESCAPED_UNICODE));
check($listed['pages/en/index.wge']['lang'] === 'en' && $listed['pages/en/index.wge']['of'] === 'top' && $listed['pages/access.wge']['published'] === false && $listed['pages/access.wge']['description'] === '合成の説明', 'a translation says what it translates');
check($listed['parts/header.wge']['kind'] === 'part' && $listed['parts/header-en.wge']['lang'] === 'en' && $listed['parts/404.wge']['kind'] === 'part' && $listed['parts/404.wge']['id'] === 'part-404', 'the parts, a language\'s and the page for addresses not found among them');
check($listed['posts/hello.wge']['date'] === '2026-12-01' && $listed['data/exhibitor/chorus.json']['type'] === 'exhibitor' && $listed['data/exhibitor/chorus.json']['title'] === '合成のコーラス', 'a post has its date, a thing its type and title');
$siteJson = json_decode($files['site.json'], true);
check($siteJson === ['name' => '合成の祭', 'nameEn' => 'Synthetic Fest', 'langs' => 'ja,en', 'blogTitle' => '合成のブログ', 'verification' => str_repeat('a', 43)], 'site.json: the settings as served, the empty ones left out: ' . json_encode($siteJson, JSON_UNESCAPED_UNICODE));
check(json_decode($files['design.json'], true) === ['fonts' => ['body' => 'noto-sans-jp']] && $files['theme.json'] === file_get_contents($s['dir'] . '/theme.json') && $files['types.json'] === file_get_contents($s['dir'] . '/types.json'), 'the fonts\' draft, theme.json and types.json as they are');
check(!str_contains($zip, $tmp) && !str_contains(implode('', $files), $tmp) && !str_contains($zip, 'admin-password') && !str_contains($zip, 'wge-session'), 'nothing of the server\'s folders nor of the people is in it');
check(str_contains($files['README.txt'], 'manifest.json') && str_contains($files['README.txt'], '下書き'), 'README.txt says what it is');
check(str_contains($files['README.txt'], '・新しいページは pages/ に .wge のファイルを追加すると作成できます') && str_contains($files['README.txt'], 'テキストエディタで編集してください') && preg_match('/足す|足すと|直し|消し|作れ/u', $files['README.txt']) !== 1, 'README.txt in the words of the screens (wording.md: 追加, 編集, 削除, 作成)');
check(tablesState($db) === $tablesBefore && folderState($s['dir'] . '/site') === $siteBefore, 'taking it out changes no table and no file of the site');
check(str_contains((string) file_get_contents($s['dir'] . '/audit.jsonl'), '"actor":"admin","path":"/api/site-source/export","status":200'), 'who took it out, and when, is recorded');

[$status, $published] = $admin('POST', '/api/site-source/export', ['of' => 'published', 'media' => false]);
$pfiles = unzip($published);
check($status === 200 && !isset($pfiles['pages/access.wge']) && !isset($pfiles['parts/404.wge']) && isset($pfiles['pages/index.wge'], $pfiles['posts/hello.wge']) && !str_contains($pfiles['data/exhibitor/chorus.json'], '下書きだけの紹介') && json_decode($pfiles['manifest.json'], true)['of'] === 'published' && !isset($pfiles['design.json']), 'the published versions: only what is published, as it is published (no fonts are published yet)');
[$status, $withMedia] = $admin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => true]);
$mfiles = unzip($withMedia);
check($status === 200 && ($mfiles['media/' . $picture] ?? null) === $png && json_decode($mfiles['manifest.json'], true)['files'][count($mfiles) - 3]['kind'] === 'media', 'with the pictures: the one a page uses, listed');
// A post's featured picture (blog.md §15): in its item, its file with the pictures and counted on the screen,
// though no source names it. Then back as it was (the file taken away once nothing names it).
[, $fiUp] = $admin('POST', '/api/media', ['data' => base64_encode($png . "\0featured")]);
$fiName = substr((string) ($fiUp['src'] ?? ''), strlen('../media/'));
[$fiSet] = $admin('POST', '/api/pages/hello/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'featured' => $fiName]);
[$status, $fiZip] = $admin('POST', '/api/site-source/export', ['of' => 'published', 'media' => true]);
$fiFiles = unzip($fiZip);
$fiItem = array_column(json_decode($fiFiles['manifest.json'], true)['files'], null, 'file')['posts/hello.wge'] ?? [];
[, $fiInfo] = $admin('GET', '/api/site-source');
check($fiSet === 200 && $status === 200 && ($fiItem['featured'] ?? null) === $fiName && isset($fiFiles['media/' . $fiName]) && ($fiInfo['media']['published']['count'] ?? null) === 2,
    'a post\'s featured picture: in its item, its file with the pictures, counted: ' . json_encode([$fiSet, $fiItem, array_keys($fiFiles), $fiInfo['media'] ?? null]));
// Read back: the same; once the site's is cleared, the manifest's said and never put back (site-export.md §4.4).
[$status, $fiBack] = $admin('POST', '/api/site-source/check', ['zip' => base64_encode($fiZip)]);
$fiHello = array_column($fiBack['items'] ?? [], null, 'file')['posts/hello.wge'] ?? [];
check($status === 200 && ($fiHello['state'] ?? null) === 'same' && !isset($fiHello['meta']), 'its export read back: the post the same: ' . json_encode($fiHello, JSON_UNESCAPED_UNICODE));
[$fiOff] = $admin('POST', '/api/pages/hello/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'featured' => '']);
[$status, $fiBack] = $admin('POST', '/api/site-source/check', ['zip' => base64_encode($fiZip)]);
$fiHello = array_column($fiBack['items'] ?? [], null, 'file')['posts/hello.wge'] ?? [];
check($fiOff === 200 && $status === 200 && ($fiHello['meta'] ?? null) === ['featured'], 'cleared on the site: the manifest\'s featured picture said, not put back: ' . json_encode($fiHello, JSON_UNESCAPED_UNICODE));
[$fiGone] = $admin('POST', '/api/media/' . $fiName . '/delete', []);
check($fiGone === 200, 'back as it was');
// A title for search results and "not shown in search engines" (wp-import.md §12.9): in the item of a post
// and of a page when set, none when not; read back the same; changed on the site, said, never put back.
$seTopMeta = ['title' => '合成のトップ', 'path' => 'index.html'];
[$status, $seZip] = $admin('POST', '/api/site-source/export', ['of' => 'published', 'media' => false]);
$seItems = array_column(json_decode(unzip($seZip)['manifest.json'], true)['files'], null, 'file');
check($status === 200 && !array_key_exists('seoTitle', $seItems['posts/hello.wge'] ?? ['seoTitle' => 1]) && !array_key_exists('noindex', $seItems['posts/hello.wge'] ?? []) && !array_key_exists('seoTitle', $seItems['pages/index.wge'] ?? ['seoTitle' => 1]), 'none set: the items as before');
$seNone = $seZip;
[$seSet] = $admin('POST', '/api/pages/hello/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'seoTitle' => '合成の記事を読む', 'noindex' => true]);
[$seSet2] = $admin('POST', '/api/pages/top/meta', $seTopMeta + ['seoTitle' => '合成の祭 | 公式サイト']);
// A zip without them (none set then, or made before them: the keys are written only when set) says the
// site's differ; never put back.
[$status, $seBack] = $admin('POST', '/api/site-source/check', ['zip' => base64_encode($seNone)]);
$seByFile = array_column($seBack['items'] ?? [], null, 'file');
check($status === 200 && ($seByFile['posts/hello.wge']['meta'] ?? null) === ['seoTitle', 'noindex'] && ($seByFile['pages/index.wge']['meta'] ?? null) === ['seoTitle'], 'a zip without them: said as differing: ' . json_encode([$seByFile['posts/hello.wge'] ?? null, $seByFile['pages/index.wge'] ?? null], JSON_UNESCAPED_UNICODE));
[$status, $seZip] = $admin('POST', '/api/site-source/export', ['of' => 'published', 'media' => false]);
$seItems = array_column(json_decode(unzip($seZip)['manifest.json'], true)['files'], null, 'file');
check($seSet === 200 && $seSet2 === 200 && $status === 200 && ($seItems['posts/hello.wge']['seoTitle'] ?? null) === '合成の記事を読む' && ($seItems['posts/hello.wge']['noindex'] ?? null) === true
    && ($seItems['pages/index.wge']['seoTitle'] ?? null) === '合成の祭 | 公式サイト' && !array_key_exists('noindex', $seItems['pages/index.wge'] ?? []),
    'a title for search results and noindex: in the items when set: ' . json_encode([$seSet, $seSet2, $seItems['posts/hello.wge'] ?? null, $seItems['pages/index.wge'] ?? null], JSON_UNESCAPED_UNICODE));
[$status, $seBack] = $admin('POST', '/api/site-source/check', ['zip' => base64_encode($seZip)]);
$seHello = array_column($seBack['items'] ?? [], null, 'file')['posts/hello.wge'] ?? [];
check($status === 200 && ($seHello['state'] ?? null) === 'same' && !isset($seHello['meta']), 'read back: the post the same: ' . json_encode($seHello, JSON_UNESCAPED_UNICODE));
$admin('POST', '/api/pages/hello/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'seoTitle' => '', 'noindex' => false]);
$admin('POST', '/api/pages/top/meta', $seTopMeta + ['seoTitle' => '']);
[$status, $seBack] = $admin('POST', '/api/site-source/check', ['zip' => base64_encode($seZip)]);
$seByFile = array_column($seBack['items'] ?? [], null, 'file');
check($status === 200 && ($seByFile['posts/hello.wge']['meta'] ?? null) === ['seoTitle', 'noindex'] && ($seByFile['pages/index.wge']['meta'] ?? null) === ['seoTitle'], 'taken off on the site: the manifest\'s said, not put back: ' . json_encode([$seByFile['posts/hello.wge'] ?? null, $seByFile['pages/index.wge'] ?? null], JSON_UNESCAPED_UNICODE));
// Setting it and clearing it wrote the published post and lists again: the same bytes, but a later time
// once a second has gone by. The site's folder is the same byte for byte, and compared from here on.
$bytesOf = static fn (array $state): array => array_map(static fn (string $v): string => explode(' ', $v)[0], $state);
check($bytesOf(folderState($s['dir'] . '/site')) === $bytesOf($siteBefore), 'the published pages after the featured picture was set and cleared: the same, byte for byte');
$siteBefore = folderState($s['dir'] . '/site');
foreach ([['of' => 'all'], ['of' => 'draft', 'media' => 'yes'], [1, 2], 'x'] as $body) {
    [$status] = $admin('POST', '/api/site-source/export', $body);
    check($status === 400, 'a choice not known is refused: ' . json_encode($body));
}
foreach ([['editor', 'GET', '/api/site-source'], ['editor', 'POST', '/api/site-source/export'], ['writer', 'POST', '/api/site-source/check'], ['editor', 'POST', '/api/site-source/import']] as [$who, $method, $target]) {
    [$status, $body] = $as($who, $method, $target, $method === 'POST' ? ['of' => 'draft'] : null);
    check($status === 403 && $body['need'] === 'admin', "{$who} may not {$method} {$target}");
}
[$status, $body] = $as(null, 'POST', '/api/site-source/export', ['of' => 'draft']);
check($status === 401, 'nor anyone not signed in');

// ------------------------------------------------- part 3: put back untouched, nothing is written

$check = static fn (string $zip): array => $admin('POST', '/api/site-source/check', ['zip' => base64_encode($zip)]);
$import = static fn (string $zip, string $plan): array => $admin('POST', '/api/site-source/import', ['zip' => base64_encode($zip), 'plan' => $plan]);
$tablesBefore = tablesState($db);
[$status, $body] = $check($zip);
check($status === 200 && array_unique(array_column($body['items'], 'state')) === ['same'] && count($body['items']) === 12 && $body['of'] === 'draft', 'the zip as it was taken out: every file the same: ' . json_encode(array_count_values(array_column($body['items'], 'state'))));
check(!str_contains(json_encode($body), '"source"') && !str_contains(json_encode($body), '"revision"'), 'the check says what it would do, not the sources');
[$status, $result] = $import($zip, $body['plan']);
check($status === 200 && $result['results'] === [] && $result['done'] === 0, 'put back: nothing to do');
[$status, $body] = $check($published);
check($status === 200 && array_unique(array_column($body['items'], 'state')) === ['same'], 'the published versions taken out and put back untouched: the same too (their drafts are not touched)');
[$status, $body] = $check($withMedia);
check($status === 200 && byFile($body)['media/' . $picture]['state'] === 'same', 'a picture the site has: the same');
check(tablesState($db) === $tablesBefore && folderState($s['dir'] . '/site') === $siteBefore, 'checking and putting back untouched change no table (no revision, no version) and no file');
// Opened and saved again by an editor that writes Windows' line ends and a BOM: still the same.
$crlf = $files;
$crlf['pages/index.wge'] = "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $files['pages/index.wge']);
$crlf['site.json'] = str_replace("\n", "\r\n", $files['site.json']);
[$status, $body] = $check(zipOf($crlf));
check($status === 200 && array_unique(array_column($body['items'], 'state')) === ['same'], 'a BOM and CRLF line ends alone are no change (§4.5)');
// Zipped again with the folder it was taken out to, with entries for the folders.
$wrapped = [];
foreach ($files as $name => $bytes) {
    $wrapped['webgenengine-draft/' . $name] = $bytes;
}
[$status, $body] = $check(zipOf($wrapped));
check($status === 200 && array_unique(array_column($body['items'], 'state')) === ['same'] && isset(byFile($body)['pages/index.wge']), 'zipped again with its folder: the folder is taken off');
// The folder renamed in Japanese and zipped by Explorer: its name in Shift_JIS without the UTF-8 mark
// ("ソース", 83 5C 81 5B 83 58, the same length as XXXXXX: the names are put in after, the CRCs are the contents').
$sjis = str_replace('XXXXXX/', "\x83\x5C\x81\x5B\x83\x58/", zipOf(array_combine(array_map(static fn (string $n): string => 'XXXXXX/' . $n, array_keys($files)), array_values($files))));
[$status, $body] = $check($sjis);
check($status === 200 && array_unique(array_column($body['items'], 'state')) === ['same'] && isset(byFile($body)['pages/index.wge']), 'zipped again by Explorer with a Japanese name for the folder: the folder is taken off too');
[$status, $body] = $check(str_replace('XXXXXX.wge', "\x83\x5C\x81\x5B\x83\x58.wge", zipOf(['pages/XXXXXX.wge' => "<Text>x</Text>\n", 'XXXXXX.wge' => "<Text>x</Text>\n"])));
check($status === 422 && $body['reason'] === 'manifest' && $body['problem'] === 'names', 'a zip whose names cannot be read and no manifest found: said so, not "no manifest"');

// ------------------------------------------------- part 4: changed by hand

$hand = $files;
$hand['pages/access.wge'] = "<Text>合成のアクセス（直した）</Text>\n";
$hand['pages/index.wge'] = str_replace('<Heading level="1">', "<Heading level=\"1\">\n<Txt>", $files['pages/index.wge']);
$hand['pages/company.wge'] = "<Section>\n  <Heading level=\"1\">合成の  会社\n  概要</Heading>\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"無い絵\" />\n</Section>\n";
$hand['pages/guide/map.wge'] = "<Text>見出しのない合成のページ</Text>\r\n";
$hand['pages/en/about.wge'] = "<Text>Synthetic about</Text>\n";
$hand['pages/BAD NAME.wge'] = "<Text>x</Text>\n";
$hand['pages/old.wge'] = "<Text>合成の古いページを作り直す</Text>\n";
$hand['posts/new-post.wge'] = "<Heading level=\"2\">合成の新しい記事</Heading>\n";
$hand['posts/top.wge'] = "<Text>x</Text>\n";
$hand['data/exhibitor/chorus.json'] = $entry(['name' => '合成のコーラス（直した）']);
$hand['data/exhibitor/band.json'] = "{\n  \"v\": 1,\n  \"fields\": {\n    \"name\": \"合成のバンド\"\n  }\n}\n";
$hand['data/exhibitor/bad.json'] = $entry(['nope' => 'x']);
$hand['data/sponsor/a.json'] = $entry(['name' => 'x']);
$hand['parts/footer.wge'] = "<Text>合成のフッター</Text>\n";
// A language the site does not have (a part of any other name is one people make, part 12).
$hand['parts/header-fr.wge'] = "<Text>x</Text>\n";
$hand['site.json'] = str_replace('合成の祭', '合成の祭り', $files['site.json']);
$hand['notes.txt'] = "合成のメモ\n";
$hand['__MACOSX/pages/._index.wge'] = "\0\0";
$hand['media/0000000000000000.png'] = $png;
$hand['media/0123456789abcdef.png'] = $png;
unset($hand['posts/hello.wge']);
$m = json_decode($hand['manifest.json'], true);
foreach ($m['files'] as $k => $item) {
    if ($item['file'] === 'pages/access.wge') {
        $m['files'][$k]['title'] = 'アクセス（manifest で直した）';
    }
}
$hand['manifest.json'] = json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$handZip = zipOf($hand);
$tablesBefore = tablesState($db);
[$status, $body] = $check($handZip);
$items = byFile($body);
$state = static fn (string $file): string => ($items[$file]['state'] ?? 'none') . (isset($items[$file]['reason']) ? ':' . $items[$file]['reason'] : '');
check($status === 200, 'checked');
check($state('pages/access.wge') === 'change' && $items['pages/access.wge']['meta'] === ['title'], 'a page changed by hand: changed; its title in the manifest is said, never put back: ' . json_encode($items['pages/access.wge'] ?? null, JSON_UNESCAPED_UNICODE));
check($state('pages/index.wge') === 'error' && $items['pages/index.wge']['error']['code'] === 'E_UNKNOWN_COMPONENT' && $items['pages/index.wge']['error']['line'] === 3 && $items['pages/index.wge']['error']['column'] === 1 && str_contains($items['pages/index.wge']['error']['message'], 'Txt'), 'a page with a mistake: not put back, with its line, column and the parser\'s words: ' . json_encode($items['pages/index.wge'] ?? null, JSON_UNESCAPED_UNICODE));
check($state('pages/company.wge') === 'new' && $items['pages/company.wge']['id'] === 'company' && $items['pages/company.wge']['path'] === 'company.html' && $items['pages/company.wge']['title'] === '合成の 会社概要' && $items['pages/company.wge']['missingMedia'] === ['0123456789abcdef.png'], 'a new page: its id and path from its name, its title from its first heading, a picture no one has said: ' . json_encode($items['pages/company.wge'] ?? null, JSON_UNESCAPED_UNICODE));
check($state('pages/guide/map.wge') === 'new' && $items['pages/guide/map.wge']['id'] === 'guide-map' && $items['pages/guide/map.wge']['title'] === 'map', 'one in a folder, without a heading: titled by its name');
check($state('pages/en/about.wge') === 'refused:translation', 'a new page in the other language\'s folder: not made (translations are made on the screen)');
check($state('pages/BAD NAME.wge') === 'refused:path', 'a name that is no address: refused');
check($state('pages/old.wge') === 'refused:path-taken', 'the address of a page in the bin: refused (it may be restored)');
check($state('posts/new-post.wge') === 'new' && $items['posts/new-post.wge']['title'] === '合成の新しい記事' && $items['posts/new-post.wge']['date'] === '2025-12-09', 'a new post: titled by its heading, dated today in the site\'s time zone: ' . json_encode($items['posts/new-post.wge'] ?? null, JSON_UNESCAPED_UNICODE));
check($state('posts/top.wge') === 'refused:id', 'a post may not be called top');
check($state('data/exhibitor/chorus.json') === 'change' && $state('data/exhibitor/band.json') === 'new' && $items['data/exhibitor/band.json']['title'] === '合成のバンド', 'a thing changed and a new one');
check($state('data/exhibitor/bad.json') === 'error' && $items['data/exhibitor/bad.json']['error'] === ['code' => 'E_DATA_FIELD', 'field' => 'nope'], 'a thing that is not its type\'s: the field named');
check($state('data/sponsor/a.json') === 'refused:no-type', 'a type not declared: refused');
check($state('parts/footer.wge') === 'new' && $items['parts/footer.wge']['id'] === 'part-footer' && $state('parts/header-fr.wge') === 'refused:part', 'a footer the site lacked is made; a header of a language the site has not is not');
check($state('posts/hello.wge') === 'missing', 'a file taken away: said, never deleted');
check($state('site.json') === 'kept:settings' && $state('theme.json') === 'same', 'the settings changed by hand: said, never put back');
check($state('notes.txt') === 'unread:unknown' && $state('__MACOSX/pages/._index.wge') === 'unread:unknown' && $state('media/0000000000000000.png') === 'kept:unused' && $state('media/0123456789abcdef.png') === 'unread:media', 'what WGE never wrote: said, not read (a picture nothing uses; one a new page uses but not named by its content)');
check(tablesState($db) === $tablesBefore && folderState($s['dir'] . '/site') === $siteBefore, 'the check writes nothing');

// Something changes after the check: the put back is refused, nothing written, the new check said.
$admin('POST', '/api/pages/access/draft', ['source' => "<Text>合成のアクセス（画面で）</Text>\n", 'baseRevision' => 0]);
[$status, $refused] = $import($handZip, $body['plan']);
check($status === 409 && $refused['reason'] === 'plan-changed' && byFile($refused)['pages/access.wge']['state'] === 'conflict', 'changed on the screen after the check: refused, the new check says the page is in conflict');
check(json_decode((string) json_encode(array_map(static fn ($r) => $r, tablesState($db)['pages'] ?? [])), true) !== [] && $db->query("SELECT draft_source FROM pages WHERE id = 'company'")->fetchColumn() === false, 'and nothing is made');
[$status, $body] = $check($handZip);
check($state('pages/access.wge') === 'change' && byFile($body)['pages/access.wge']['state'] === 'conflict', 'a page changed on the screen after it was taken out is not written over (§4.2)');

$drafts = $db->query('SELECT id, draft_revision FROM pages')->fetchAll(PDO::FETCH_KEY_PAIR);
$published0 = (int) $db->query("SELECT COUNT(*) FROM versions WHERE kind = 'publish'")->fetchColumn();
$live0 = $db->query('SELECT id, published FROM pages WHERE published IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$theme = (string) file_get_contents($s['dir'] . '/theme.json');
$screenFile = (string) file_get_contents($s['dir'] . '/site.json');
[$status, $result] = $import($handZip, $body['plan']);
$done = [];
foreach ($result['results'] as $r) {
    $done[$r['file']] = $r['state'];
}
check($status === 200 && $result['failed'] === 0 && $done === ['data/exhibitor/band.json' => 'done', 'data/exhibitor/chorus.json' => 'done', 'parts/footer.wge' => 'done', 'pages/company.wge' => 'done', 'pages/guide/map.wge' => 'done', 'posts/new-post.wge' => 'done'], 'put back: the things, the part, the pages and the post, each done: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
$after = $db->query('SELECT id, draft_source, draft_revision, published FROM pages')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
check($after['data-exhibitor-chorus']['draft_source'] === $hand['data/exhibitor/chorus.json'] && (int) $after['data-exhibitor-chorus']['draft_revision'] === $drafts['data-exhibitor-chorus'] + 1, 'a changed thing: its draft, one revision on');
check($after['company']['draft_source'] === $hand['pages/company.wge'] && $after['company']['published'] === null && $after['guide-map']['draft_source'] === "<Text>見出しのない合成のページ</Text>\n", 'new pages: drafts, never published; Windows\' line ends made LF');
$meta = $db->query('SELECT id, title, path, date FROM page_meta')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
check($meta['company']['title'] === '合成の 会社概要' && $meta['company']['path'] === 'company.html' && $meta['new-post']['date'] === '2025-12-09' && ($meta['new-post']['path'] ?? '') === '', 'with their titles and paths; the post with its date and no path');
check($meta['access']['title'] === 'アクセス' && $after['access']['draft_source'] === "<Text>合成のアクセス（画面で）</Text>\n" && $after['top']['draft_source'] === $files['pages/index.wge'] && isset($after['hello']), 'what was refused or not listed is as it was: the title, the page in conflict, the page with a mistake, the post taken away');
check((int) $db->query("SELECT COUNT(*) FROM versions WHERE kind = 'publish'")->fetchColumn() === $published0 && $db->query('SELECT id, published FROM pages WHERE published IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === $live0, 'nothing is published: no version published is added, the live one of each page is as it was');
check(folderState($s['dir'] . '/site') === $siteBefore && (string) file_get_contents($s['dir'] . '/theme.json') === $theme && (string) file_get_contents($s['dir'] . '/site.json') === $screenFile, 'the site\'s folder (the published pages, the pictures) and the settings are as they were');
[$status, $body] = $check($handZip);
$again = byFile($body);
check($again['pages/company.wge']['state'] === 'same' && $again['pages/company.wge']['reason'] === 'already' && $again['data/exhibitor/chorus.json']['state'] === 'same' && $again['posts/new-post.wge']['state'] === 'same', 'the same zip checked again: what was put back is the same now');
[$status, $result] = $import($handZip, $body['plan']);
check($status === 200 && $result['done'] === 0, 'and putting it back again writes nothing');
check(str_contains((string) file_get_contents($s['dir'] . '/audit.jsonl'), '"path":"/api/site-source/import","status":200'), 'putting back is recorded');

// ------------------------------------------------- part 5: published versions, the bin, the manifest not trusted

// The published version of a page whose draft differs: putting a change back would lose the draft.
$pub = unzip($published);
$pub['data/exhibitor/chorus.json'] = $entry(['name' => '合成のコーラス（公開版を直した）']);
[$status, $body] = $check(zipOf($pub));
check(byFile($body)['data/exhibitor/chorus.json']['state'] === 'conflict', 'the published version changed by hand where the draft is ahead: not written over the draft');
$pub = unzip($published);
$pub['posts/hello.wge'] = "<Text>合成の記事（公開版を直した）</Text>\n";
[$status, $body] = $check(zipOf($pub));
check(byFile($body)['posts/hello.wge']['state'] === 'change', 'one whose draft is what is published: changed');
// A page put in the bin after it was taken out.
$admin('POST', '/api/pages/guide-map/delete', []);
[, $z2] = $admin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$admin('POST', '/api/pages/guide-map/restore', []);
[, $z3] = $admin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$admin('POST', '/api/pages/guide-map/delete', []);
$f3 = unzip($z3);
$f3['pages/guide/map.wge'] = "<Text>直した</Text>\n";
[$status, $body] = $check(zipOf($f3));
check(!isset(unzip($z2)['pages/guide/map.wge']) && byFile($body)['pages/guide/map.wge']['state'] === 'refused' && byFile($body)['pages/guide/map.wge']['reason'] === 'deleted', 'a page in the bin is not taken out, and one put there since is not written: restore it first');
$admin('POST', '/api/pages/guide-map/restore', []);
// The manifest is not trusted: a file moved to another kind's place, an id twice, a hash not of its form.
$bad = $files;
$bm = json_decode($bad['manifest.json'], true);
foreach ($bm['files'] as $k => $item) {
    if ($item['file'] === 'pages/access.wge') {
        $bm['files'][$k]['kind'] = 'part';
    }
    if ($item['file'] === 'posts/hello.wge') {
        $bm['files'][$k]['id'] = 'top';
        $bm['files'][$k]['file'] = 'posts/top.wge';
    }
    if ($item['file'] === 'pages/en/index.wge') {
        $bm['files'][$k]['sha256'] = 'x';
    }
}
$bm['files'][] = ['file' => 'pages/index.wge', 'kind' => 'page', 'id' => 'access', 'sha256' => str_repeat('0', 64)];
$bad['manifest.json'] = json_encode($bm);
$bad['posts/top.wge'] = "<Text>x</Text>\n";
[$status, $body] = $check(zipOf($bad));
$bi = $body['items'];
// A post's id said to be a page's, the file moved to where a page's would be: the server's kind decides.
$moved = $files;
$mm = json_decode($moved['manifest.json'], true);
foreach ($mm['files'] as $k => $item) {
    if ($item['file'] === 'posts/hello.wge') {
        $mm['files'][$k] = ['file' => 'pages/hello.wge', 'kind' => 'page'] + $item;
    }
}
$moved['manifest.json'] = json_encode($mm);
$moved['pages/hello.wge'] = "<Text>合成の記事をページとして</Text>\n";
unset($moved['posts/hello.wge']);
[$status, $mb] = $check(zipOf($moved));
check(byFile($mb)['pages/hello.wge']['state'] === 'refused' && byFile($mb)['pages/hello.wge']['reason'] === 'kind', 'a post\'s id said to be a page\'s: refused, the server\'s kind is the kind');
$second = array_values(array_filter($bi, static fn (array $i): bool => $i['file'] === 'pages/index.wge'));
check($status === 200 && byFile($body)['pages/access.wge']['state'] === 'unread' && byFile($body)['pages/en/index.wge']['reason'] === 'manifest-item' && byFile($body)['posts/top.wge']['reason'] === 'manifest-item' && count($second) === 2 && $second[1]['reason'] === 'manifest-item' && byFile($body)['posts/hello.wge']['reason'] === 'already', 'the manifest is not trusted: a kind not of its place, a hash not of its form, an id twice and a file named twice are not read; a file it no longer names is judged as a new one: ' . json_encode(array_map(static fn ($i) => [$i['file'], $i['state'], $i['reason'] ?? null], $bi), JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- part 6: the zip refused as a whole

$refusals = [
    ['not a zip', ['zip' => base64_encode('not a zip at all')], 422, 'zip', 'not-zip'],
    ['no manifest', ['zip' => base64_encode(zipOf(['pages/index.wge' => 'x']))], 422, 'manifest', 'missing'],
    ['a manifest not JSON', ['zip' => base64_encode(zipOf(['manifest.json' => '{']))], 422, 'manifest', 'json'],
    ['another format', ['zip' => base64_encode(zipOf(['manifest.json' => '{"format": "other", "version": 1, "files": []}']))], 422, 'manifest', 'format'],
    ['a later version', ['zip' => base64_encode(zipOf(['manifest.json' => '{"format": "webgenengine-site-source", "version": 2, "files": []}']))], 422, 'manifest', 'version'],
    ['files not a list', ['zip' => base64_encode(zipOf(['manifest.json' => '{"format": "webgenengine-site-source", "version": 1, "files": "x"}']))], 422, 'manifest', 'files'],
    ['not base64', ['zip' => '***'], 400, 'bad-request', null],
    ['no zip', ['plan' => 'x'], 400, 'bad-request', null],
    ['a symlink in it', ['zip' => base64_encode(str_replace(pack('V', 0o100644 << 16), pack('V', 0o120777 << 16), zipOf(['manifest.json' => '{}'])))], 422, 'zip', 'symlink'],
];
foreach ($refusals as [$what, $body, $code, $reason, $detail]) {
    [$status, $answer] = $admin('POST', '/api/site-source/check', $body);
    check($status === $code && $answer['reason'] === $reason && ($detail === null || ($answer['zip'] ?? $answer['problem'] ?? null) === $detail), "refused ({$what}): {$status} " . json_encode($answer));
}
[$status, $answer] = $admin('POST', '/api/site-source/check', '', ['content-length' => '20000000']);
check($status === 413 && $answer['reason'] === 'too-large' && is_int($answer['limit']), 'a body PHP threw away for its size: too large, with the limit');
[$status, $answer] = $admin('POST', '/api/site-source/import', ['zip' => base64_encode($zip)]);
check($status === 400, 'putting back without the check\'s plan is refused');
$small = makeSite($tmp . '/small', ['name' => '合成の小さなサイト'], null, limit: 3000);
[$status, $answer] = ($small['as'])('admin', 'POST', '/api/site-source/check', ['zip' => base64_encode(str_repeat('x', 5000))]);
check($status === 413 && $answer['limit'] === 3000, 'larger than the limit: refused before it is read');
[, $m2] = ($small['as'])('admin', 'POST', '/api/media', ['data' => base64_encode($png . str_repeat("\0", 4000))]);
($small['as'])('admin', 'POST', '/api/pages/top/load', ['initialSource' => "<Image src=\"{$m2['src']}\" alt=\"\" />\n", 'meta' => ['title' => 't', 'path' => 'index.html']]);
[$status, $answer] = ($small['as'])('admin', 'GET', '/api/site-source');
check($status === 200 && $answer['limit'] === 3000 && $answer['media']['draft'] === ['count' => 1, 'bytes' => strlen($png) + 4000], 'the screen is told the limit and how large the pictures are');
[$status, $answer] = ($small['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => true]);
check($status === 413 && $answer['reason'] === 'too-large' && $answer['limit'] === 3000 && $answer['bytes'] > 4000, 'with pictures larger than the limit: not made, saying how large: ' . json_encode($answer));
[$status] = ($small['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
check($status === 200, 'without them it is');

// ------------------------------------------------- part 7: pictures put back, other kinds of site, nothing made when unused

unlink($s['dir'] . '/site/media/' . $picture);
[$status, $body] = $check($withMedia);
check(byFile($body)['media/' . $picture]['state'] === 'new', 'a picture the site lost: put back');
[$status, $result] = $import($withMedia, $body['plan']);
check($status === 200 && $result['done'] === 1 && (string) file_get_contents($s['dir'] . '/site/media/' . $picture) === $png, 'as the editor sends one (named by its content)');

foreach ([['blog', ['blogTitle' => '合成のブログだけ']], ['none', []], ['site', ['name' => '合成のサイトだけ']]] as [$kind, $screen]) {
    $k = makeSite($tmp . '/kind-' . $kind, $screen, null);
    // Opened once as the entry opens it on any request (the plugins' table is made then), then asked.
    ($k['as'])('admin', 'GET', '/api/ping');
    $tablesBefore = tablesState($k['db']);
    [$status, $info] = ($k['as'])('admin', 'GET', '/api/site-source');
    check($status === 200 && $info['kind'] === $kind && tablesState($k['db']) === $tablesBefore, "a site of kind {$kind}: told, and no table made");
    if ($kind === 'blog') {
        ($k['as'])('admin', 'POST', '/api/pages/a1/load', ['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成', 'date' => '2026-12-01']]);
    } else {
        ($k['as'])('admin', 'POST', '/api/pages/top/load', ['initialSource' => "<Text>合成</Text>\n"] + ($kind === 'site' ? ['meta' => ['title' => '合成', 'path' => 'index.html']] : []));
    }
    [$status, $kz] = ($k['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
    $kf = unzip($kz);
    check($status === 200 && isset($kf[$kind === 'blog' ? 'posts/a1.wge' : 'pages/index.wge']), "{$kind}: its page in the zip: " . json_encode(array_keys($kf)));
    $kf['pages/more.wge'] = "<Text>x</Text>\n";
    [$status, $body] = ($k['as'])('admin', 'POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($kf))]);
    $ki = byFile($body);
    check(array_unique(array_column(array_filter($body['items'], static fn ($i) => $i['file'] !== 'pages/more.wge'), 'state')) === ['same'] && $ki['pages/more.wge']['state'] === ($kind === 'site' ? 'new' : 'refused'), "{$kind}: put back untouched it is the same; a new page is made only on a site of pages: " . json_encode($ki['pages/more.wge']));
}

// ------------------------------------------------- part 8: what the security review found (2026-12-10)

/** $f run; anything it throws is a failure named $what (a 500 the server let out). */
$safely = static function (string $what, \Closure $f): mixed {
    try {
        return $f();
    } catch (\Throwable $e) {
        check(false, "{$what}: threw " . get_class($e) . ': ' . substr($e->getMessage(), 0, 160));
        return null;
    }
};

// Mid-1: ids and names of digits only are array keys PHP makes integers.
$n = makeSite($tmp . '/digits', ['name' => '合成の祭', 'blogTitle' => '合成のブログ'], null);
$nAdmin = static fn (string $m, string $t, mixed $b = null): array => ($n['as'])('admin', $m, $t, $b);
$nAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $nZip] = $nAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
[$status] = ($n['as'])('editor', 'POST', '/api/pages/2024/load', ['initialSource' => "<Text>合成の 2024 年</Text>\n", 'meta' => ['title' => '2024 年', 'date' => '2026-12-01']]);
check($status === 200, 'an editor writes a post named 2024');
$got = $safely('info with a post named 2024', static fn () => $nAdmin('GET', '/api/site-source'));
check(($got[0] ?? null) === 200, 'what the screen is told, with a post named only by digits: ' . json_encode($got[0] ?? null));
$got = $safely('export with a post named 2024', static fn () => $nAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]));
check(($got[0] ?? null) === 200 && is_string($got[1] ?? null) && isset(unzip($got[1])['posts/2024.wge']), 'taken out, the post named 2024 in it');
$got = $safely('check with a post named 2024', static fn () => $nAdmin('POST', '/api/site-source/check', ['zip' => base64_encode($nZip)]));
check(($got[0] ?? null) === 200 && array_unique(array_column($got[1]['items'] ?? [], 'state')) === ['same'], 'the zip from before checked, the post named 2024 on the server');
$nFiles = unzip($nZip);
$got = $safely('check with posts/2025.wge', static fn () => $nAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($nFiles + ['posts/2025.wge' => "<Heading level=\"1\">合成の 2025 年</Heading>\n", '1' => 'x']))]));
$items = byFile($got[1] ?? []);
check(($got[0] ?? null) === 200 && ($items['posts/2025.wge']['state'] ?? null) === 'new' && ($items['posts/2025.wge']['id'] ?? null) === '2025' && ($items['1']['state'] ?? null) === 'unread', 'a new post named 2025 and a file named 1: judged, the id a string: ' . json_encode(array_values(array_intersect_key($items, ['posts/2025.wge' => 1, '1' => 1])), JSON_UNESCAPED_UNICODE));
$got = $safely('import of posts/2025.wge', static fn () => $nAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($nFiles + ['posts/2025.wge' => "<Heading level=\"1\">合成の 2025 年</Heading>\n", '1' => 'x'])), 'plan' => $got[1]['plan'] ?? '']));
check(($got[0] ?? null) === 200 && ($got[1]['done'] ?? null) === 1, 'put back: the post named 2025 is made');
$wrappedDigits = [];
foreach ($nFiles as $name => $bytes) {
    $wrappedDigits['src/' . $name] = $bytes;
}
$got = $safely('check of src/1', static fn () => $nAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($wrappedDigits + ['src/1' => 'x']))]));
check(($got[0] ?? null) === 200 && (byFile($got[1] ?? [])['1']['state'] ?? null) === 'unread', 'a file named 1 under the folder taken off: not read, no error');
($n['as'])('editor', 'POST', '/api/pages/2024/delete', []);
$got = $safely('check with 2024 in the bin', static fn () => $nAdmin('POST', '/api/site-source/check', ['zip' => base64_encode($nZip)]));
check(($got[0] ?? null) === 200, 'with the post named 2024 in the bin, checked too');

// Names of digits only in the zip, on a site with no such id (plan() and unwrap() on their own).
$n0 = makeSite($tmp . '/digits-zip', ['name' => '合成の祭', 'blogTitle' => '合成のブログ'], null);
($n0['as'])('admin', 'POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $n0Zip] = ($n0['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$n0Files = unzip($n0Zip);
$got = $safely('check of 1 and posts/7 where no id is digits', static fn () => ($n0['as'])('admin', 'POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($n0Files + ['1' => 'x', 'posts/7.wge' => "<Text>合成の 7</Text>\n"]))]));
$items = byFile($got[1] ?? []);
check(($got[0] ?? null) === 200 && ($items['1']['state'] ?? null) === 'unread' && ($items['posts/7.wge']['id'] ?? null) === '7', 'a site with no id of digits: a file named 1 and a post named 7 in the zip are judged');
$wrapped0 = [];
foreach ($n0Files + ['2' => 'x'] as $name => $bytes) {
    $wrapped0['src/' . $name] = $bytes;
}
$got = $safely('check of src/2 where no id is digits', static fn () => ($n0['as'])('admin', 'POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($wrapped0))]));
check(($got[0] ?? null) === 200 && (byFile($got[1] ?? [])['2']['state'] ?? null) === 'unread', 'and under the folder taken off, src/2');

// Anything SiteSource throws is a 500 that says nothing of where.
$th = makeSite($tmp . '/throws', ['name' => '合成の祭'], null, options: ['settings' => static function (string $key): string {
    throw new \RuntimeException('secret detail at /srv/site/data/settings.php');
}]);
$got = $safely('a SiteSource that throws', static fn () => ($th['as'])('admin', 'GET', '/api/site-source'));
check(($got[0] ?? null) === 500 && ($got[1]['reason'] ?? null) === 'failed' && !str_contains(json_encode($got[1] ?? null), 'secret') && !str_contains(json_encode($got[1] ?? null), '/srv/'), 'a SiteSource that throws: 500 failed, the message and the place not said: ' . json_encode($got[1] ?? null));

// Mid-2: what a change writes is said as the server knows it, never as the manifest says it.
$r = makeSite($tmp . '/relabel', ['name' => '合成の祭'], null);
$rAdmin = static fn (string $m, string $t, mixed $b = null): array => ($r['as'])('admin', $m, $t, $b);
$rAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$rAdmin('POST', '/api/pages/news/load', ['initialSource' => "<Text>合成のお知らせ</Text>\n", 'meta' => ['title' => 'お知らせ', 'path' => 'news.html']]);
[, $rZip] = $rAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$rFiles = unzip($rZip);
$rm = json_decode($rFiles['manifest.json'], true);
foreach ($rm['files'] as &$item) {
    if ($item['file'] === 'pages/news.wge') {
        [$item['id'], $item['sha256']] = ['top', hash('sha256', $rFiles['pages/index.wge'])];
    } elseif ($item['file'] === 'pages/index.wge') {
        [$item['id'], $item['sha256'], $item['title']] = ['news', hash('sha256', $rFiles['pages/news.wge']), 'トップ'];
    }
}
unset($item);
$relabel = $rFiles;
$relabel['manifest.json'] = json_encode($rm, JSON_UNESCAPED_UNICODE);
$relabel['pages/news.wge'] = "<Heading level=\"1\">合成の書き換え</Heading>\n";
[$status, $body] = $rAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($relabel))]);
$ri = byFile($body);
check(($ri['pages/news.wge']['state'] ?? null) === 'refused' && ($ri['pages/news.wge']['reason'] ?? null) === 'moved' && ($ri['pages/news.wge']['title'] ?? null) === 'トップ' && ($ri['pages/news.wge']['path'] ?? null) === 'index.html', 'a file whose name is not the address of the page the manifest points it at: refused, the page said as the server has it: ' . json_encode($ri['pages/news.wge'] ?? null, JSON_UNESCAPED_UNICODE));
[$status, $res] = $rAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($relabel)), 'plan' => $body['plan'] ?? '']);
check($r['db']->query("SELECT draft_source FROM pages WHERE id = 'top'")->fetchColumn() === $rFiles['pages/index.wge'], 'and the top page is not written');
$titled = $rFiles;
$tm = json_decode($titled['manifest.json'], true);
foreach ($tm['files'] as &$item) {
    if ($item['file'] === 'pages/news.wge') {
        $item['title'] = '別の題名';
    }
}
unset($item);
$titled['manifest.json'] = json_encode($tm, JSON_UNESCAPED_UNICODE);
$titled['pages/news.wge'] = "<Text>合成のお知らせ（直した）</Text>\n";
[$status, $body] = $rAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($titled))]);
$ti = byFile($body)['pages/news.wge'] ?? [];
check(($ti['state'] ?? null) === 'change' && ($ti['title'] ?? null) === 'お知らせ' && ($ti['path'] ?? null) === 'news.html' && ($ti['meta'] ?? null) === ['title'], 'a change says the title and address the server has; the manifest\'s other title is said as not put back: ' . json_encode($ti, JSON_UNESCAPED_UNICODE));
[$status, $res] = $rAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($titled)), 'plan' => $body['plan'] ?? '']);
check(($res['results'][0]['title'] ?? null) === 'お知らせ' && ($res['results'][0]['path'] ?? null) === 'news.html', 'and so does what was put back');

// Mid-3: a picture or PDF no source uses is not added to the site; one a source uses is.
$m = makeSite($tmp . '/unused', ['name' => '合成の祭'], null);
$mAdmin = static fn (string $method, string $t, mixed $b = null): array => ($m['as'])('admin', $method, $t, $b);
$mAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $mZip] = $mAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$named = static fn (string $bytes, string $ext): string => 'media/' . substr(hash('sha256', $bytes), 0, 16) . '.' . $ext;
$pdf = "%PDF-1.4\n<html><script>alert(1)</script></html>\n%%EOF\n";
$gif = "GIF89a<?php echo 'x'; ?>";
$used = $png . 'used';
$mFiles = unzip($mZip) + [$named($pdf, 'pdf') => $pdf, $named($gif, 'gif') => $gif, $named($used, 'png') => $used];
$mFiles['pages/pic.wge'] = "<Image src=\"../" . $named($used, 'png') . "\" alt=\"合成\" />\n";
[$status, $body] = $mAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($mFiles))]);
$mi = byFile($body);
check(($mi[$named($pdf, 'pdf')]['state'] ?? null) === 'kept' && ($mi[$named($pdf, 'pdf')]['reason'] ?? null) === 'unused' && ($mi[$named($gif, 'gif')]['reason'] ?? null) === 'unused' && ($mi[$named($used, 'png')]['state'] ?? null) === 'new', 'files no source uses are not added (said why); the one a new page uses is: ' . json_encode(array_map(static fn ($i) => [$i['state'], $i['reason'] ?? null], array_intersect_key($mi, [$named($pdf, 'pdf') => 1, $named($gif, 'gif') => 1, $named($used, 'png') => 1]))));
[$status, $res] = $mAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($mFiles)), 'plan' => $body['plan'] ?? '']);
$written = array_map('basename', glob($m['dir'] . '/site/media/*') ?: []);
check($written === [basename($named($used, 'png'))], 'put back: only the used one is in the site\'s media/: ' . json_encode($written));
// The list of uploaded files (media.md): putting back sends no file's own name, so a site whose list
// has no table keeps its database as it was; where there is one, the file is listed with its use.
check($m['db']->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'media'")->fetchColumn() === false, 'a site that never named an upload: putting a picture back makes no table "media"');
$mm = makeSite($tmp . '/listed', ['name' => '合成の祭'], null);
$mmAdmin = static fn (string $method, string $t, mixed $b = null): array => ($mm['as'])('admin', $method, $t, $b);
$mmAdmin('POST', '/api/media', ['data' => base64_encode($png), 'name' => '合成のロゴ.png']);
$mmAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $mmZip] = $mmAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$mmFiles = unzip($mmZip) + [$named($used, 'png') => $used, 'pages/pic.wge' => "<Image src=\"../" . $named($used, 'png') . "\" alt=\"合成\" />\n"];
[, $body] = $mmAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($mmFiles))]);
[, $res] = $mmAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($mmFiles)), 'plan' => $body['plan'] ?? '']);
[$status, $list] = $mmAdmin('GET', '/api/media');
$listed = array_values(array_filter($list['files'] ?? [], static fn ($f) => $f['file'] === basename($named($used, 'png'))));
check($status === 200 && ($res['done'] ?? null) === 2 && count($listed) === 1 && $listed[0]['name'] === null && $listed[0]['pages'] === 1 && str_contains(json_encode($listed[0]['usedBy']), 'draft'), 'a site with the list: the picture put back is listed, without a name, used by the new page\'s draft: ' . json_encode($listed[0] ?? null, JSON_UNESCAPED_UNICODE));

// Low-4: a page at a long address the editor allows, and two pages one file would hold, never stop the export.
$l = makeSite($tmp . '/long', ['name' => '合成の祭', 'blogTitle' => '合成のブログ'], null);
$lAdmin = static fn (string $method, string $t, mixed $b = null): array => ($l['as'])('admin', $method, $t, $b);
$long = implode('/', [str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64)]) . '.html';
[$status] = ($l['as'])('editor', 'POST', '/api/pages/longpage/load', ['initialSource' => "<Text>合成の長いアドレス</Text>\n", 'meta' => ['title' => '長い', 'path' => $long]]);
$lAdmin('POST', '/api/pages/news/load', ['initialSource' => "<Text>合成の記事</Text>\n", 'meta' => ['title' => '記事', 'date' => '2026-12-01']]);
$lAdmin('POST', '/api/pages/news2/load', ['initialSource' => "<Text>合成のページ</Text>\n", 'meta' => ['title' => 'ページ', 'path' => 'news/index.html']]);
check($status === 200, 'an editor makes a page at a long address');
$got = $safely('export with a long address', static fn () => $lAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]));
check(($got[0] ?? null) === 200 && isset(unzip((string) $got[1])['pages/' . substr($long, 0, -5) . '.wge']), 'taken out, with the page at the long address');
[$status, $body] = $lAdmin('POST', '/api/site-source/check', ['zip' => base64_encode((string) ($got[1] ?? ''))]);
check($status === 200 && array_unique(array_column($body['items'] ?? [], 'state')) === ['same'], 'and put back untouched as the same');
// The blog taken away while nothing was published: the post "news" is now a page at news/index.html, as "news2" is.
file_put_contents($l['dir'] . '/site.json', json_encode(['name' => '合成の祭'], JSON_UNESCAPED_UNICODE));
$got = $safely('export with two pages for one file', static fn () => $lAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]));
$lm = is_string($got[1] ?? null) ? json_decode(unzip($got[1])['manifest.json'], true) : [];
check(($got[0] ?? null) === 200 && count($lm['skipped'] ?? []) === 1 && in_array($lm['skipped'][0]['id'] ?? null, ['news', 'news2'], true) && ($lm['skipped'][0]['reason'] ?? null) === 'same-file', 'two pages for one file: taken out without the second, which the manifest names: ' . json_encode($lm['skipped'] ?? null));

// Low-5: each file put back is in the record of changes, as a save from the editor is.
$auditLines = (string) file_get_contents($m['dir'] . '/audit.jsonl');
check(str_contains($auditLines, '"path":"/api/pages/pic/load","status":200') && str_contains($auditLines, '"path":"/api/media","status":200'), 'putting back records each page and picture it wrote');

// Low-6: new files at most maxNew in one put back; the check holds one file at a time; the export
// says it is too large before it reads the drafts.
$c = makeSite($tmp . '/capped', ['name' => '合成の祭'], null, options: ['maxNew' => 3]);
$cAdmin = static fn (string $method, string $t, mixed $b = null): array => ($c['as'])('admin', $method, $t, $b);
$got = $safely('a site with maxNew', static function () use ($cAdmin): array {
    $cAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    [, $z] = $cAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
    $f = unzip((string) $z);
    for ($i = 1; $i <= 5; $i++) {
        $f["pages/p{$i}.wge"] = "<Text>合成 {$i}</Text>\n";
    }
    return [...$cAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($f))]), zipOf($f)];
});
$newStates = static fn (array $body): array => array_count_values(array_map(static fn ($i) => $i['state'] . ':' . ($i['reason'] ?? ''), array_filter($body['items'] ?? [], static fn ($i) => str_starts_with($i['file'], 'pages/p'))));
$states = $newStates($got[1] ?? []);
check($states === ['new:' => 3, 'refused:too-many-new' => 2], 'at most maxNew new files in one put back; the rest said so: ' . json_encode($states));
if (isset($got[3])) {
    // The same zip put back again goes on where the first stopped (as after a put back cut off).
    [, $res] = $cAdmin('POST', '/api/site-source/import', ['zip' => base64_encode($got[3]), 'plan' => $got[1]['plan']]);
    [, $again] = $cAdmin('POST', '/api/site-source/check', ['zip' => base64_encode($got[3])]);
    check(($res['done'] ?? null) === 3 && $newStates($again) === ['same:already' => 3, 'new:' => 2], 'and the same zip again makes the rest, those made said as put back already: ' . json_encode($newStates($again)));
}
$g = makeSite($tmp . '/memory', ['name' => '合成の祭'], null);
$gAdmin = static fn (string $method, string $t, mixed $b = null): array => ($g['as'])('admin', $method, $t, $b);
$gAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $gZip] = $gAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$gFiles = unzip($gZip);
$big = "<Text>" . str_repeat('あ', 600_000) . "</Text>\n";
for ($i = 1; $i <= 20; $i++) {
    $gFiles["pages/big{$i}.wge"] = $big;
}
$gBody = ['zip' => base64_encode(zipOf($gFiles))];
$gFiles = $big = null;
gc_collect_cycles();
memory_reset_peak_usage();
$before = memory_get_usage();
[$status, $body] = $gAdmin('POST', '/api/site-source/check', $gBody);
$grew = memory_get_peak_usage() - $before;
check($status === 200 && count(array_filter($body['items'] ?? [], static fn ($i) => $i['state'] === 'new')) === 20 && $grew < 20_000_000, 'a check of 20 new pages of 1.8 MB (36 MB opened) holds about one at a time: ' . round($grew / 1048576, 1) . ' MB');
$x = makeSite($tmp . '/rawcap', ['name' => '合成の祭'], null, limit: 3000);
($x['as'])('admin', 'POST', '/api/pages/top/load', ['initialSource' => '<Text>' . str_repeat('合成', 4000) . "</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[$status, $answer] = ($x['as'])('admin', 'GET', '/api/site-source');
check($status === 200 && ($answer['bytes']['draft'] ?? 0) > 20_000, 'the screen is told how large the drafts are: ' . json_encode($answer['bytes'] ?? null));
[$status, $answer] = ($x['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
check($status === 413 && ($answer['reason'] ?? null) === 'too-large' && ($answer['bytes'] ?? 0) > 20_000, 'drafts larger than the export can hold: 413 before they are read, saying how large: ' . json_encode($answer));

// Info-7: names are said safely, whichever way they came.
$d = makeSite($tmp . '/shown', ['name' => '合成の祭'], null);
($d['as'])('admin', 'POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $dZip] = ($d['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$dFiles = unzip($dZip);
[$status, $body] = ($d['as'])('admin', 'POST', '/api/site-source/check', ['zip' => base64_encode(zipUtf8($dFiles + ["pages/a\u{202E}.wge" => "<Text>x</Text>\n"]))]);
$files = array_column($body['items'] ?? [], 'file');
check($status === 200 && in_array('pages/a\\u{202E}.wge', $files, true) && !str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), "\u{202E}"), 'a name with a direction mark is said with it as a code: ' . json_encode($files, JSON_UNESCAPED_UNICODE));

// The parser's limits (source-format.md §12): a source of too many parts or nested too deep is that
// file's error with its line and column, one past 2,000,000 bytes is not read; pages the manifest
// names and new ones alike, and nothing is written.
$l = makeSite($tmp . '/limits', ['name' => '合成の祭'], null);
foreach (['top' => 'index', 'a' => 'a', 'b' => 'b'] as $id => $name) {
    ($l['as'])('admin', 'POST', "/api/pages/{$id}/load", ['initialSource' => "<Heading level=\"1\">合成の {$name}</Heading>\n", 'meta' => ['title' => $name, 'path' => "{$name}.html"]]);
}
[, $lZip] = ($l['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$tooMany = "<Stack>\n" . str_repeat("  <Divider />\n", 20000) . "</Stack>\n";
$tooDeep = str_repeat('<Stack>', 65) . str_repeat('</Stack>', 65) . "\n";
$tooLarge = '<Text>' . str_repeat('a', 2_000_000) . "</Text>\n";
$lFiles = unzip($lZip);
check(isset($lFiles['pages/index.wge'], $lFiles['pages/a.wge'], $lFiles['pages/b.wge']), 'the three pages taken out');
$lFiles = ['pages/index.wge' => $tooMany, 'pages/a.wge' => $tooDeep, 'pages/b.wge' => $tooLarge, 'pages/many.wge' => $tooMany, 'pages/deep.wge' => $tooDeep, 'pages/large.wge' => $tooLarge] + $lFiles;
$lTables = tablesState($l['db']);
[$status, $body] = ($l['as'])('admin', 'POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($lFiles))]);
$items = byFile($body);
$said = static fn (string $file): string => ($items[$file]['state'] ?? 'none') . ':' . ($items[$file]['error']['code'] ?? $items[$file]['reason'] ?? '') . (isset($items[$file]['error']['line']) ? " {$items[$file]['error']['line']}:{$items[$file]['error']['column']}" : '');
foreach (['pages/index.wge' => 'error:E_TOO_MANY 20001:3', 'pages/a.wge' => 'error:E_TOO_DEEP 1:449', 'pages/b.wge' => 'unread:too-large', 'pages/many.wge' => 'error:E_TOO_MANY 20001:3', 'pages/deep.wge' => 'error:E_TOO_DEEP 1:449', 'pages/large.wge' => 'unread:too-large'] as $file => $want) {
    check($status === 200 && $said($file) === $want, "{$file}: {$want}, that file alone (" . $said($file) . ')');
}
check(str_contains($items['pages/index.wge']['error']['message'] ?? '', '20,000') && str_contains($items['pages/a.wge']['error']['message'] ?? '', '64'), 'with the parser\'s words and the limit: ' . json_encode([$items['pages/index.wge']['error']['message'] ?? null, $items['pages/a.wge']['error']['message'] ?? null], JSON_UNESCAPED_UNICODE));
[$status, $result] = ($l['as'])('admin', 'POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($lFiles)), 'plan' => $body['plan'] ?? '']);
check(tablesState($l['db']) === $lTables, 'and putting it back writes nothing: ' . $status . ' ' . json_encode($result['results'] ?? $result, JSON_UNESCAPED_UNICODE));
// ------------------------------------------------- part 9: a frame of the site's own (rendering.md §7.2)

// A zip changed by hand so that its Embeds frame the site's own paths. What the format knows is no
// page of the site (a "." or ".." segment, the reserved folder _wge) is refused at the check with its
// line, and never put back. The editor's folder (/cms/ where it shares the site's origin, §8.1 B of
// standalone.md) is the operator's to choose, so the format cannot know it and such an Embed is put
// back as a draft: there the guard is the editor's answers, which no page may frame (X-Frame-Options:
// DENY, frame-ancestors 'none'; test-standalone.php, and test-apache.php in a browser's place).
$e = makeSite($tmp . '/frames', ['name' => '合成の祭'], null);
$eAdmin = static fn (string $m, string $t, mixed $b = null): array => ($e['as'])('admin', $m, $t, $b);
$eAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[$status, $eZip, $eHeaders] = $eAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
check($status === 200 && ($eHeaders['X-Frame-Options'] ?? null) === 'DENY' && in_array("frame-ancestors 'none'", array_map('trim', explode(';', $eHeaders['Content-Security-Policy'] ?? '')), true), 'the zip taken out is an answer no page may frame either: ' . json_encode($eHeaders));
$framing = [
    'pages/index.wge' => "<Heading level=\"1\">合成のトップ</Heading>\n<Embed src=\"/../cms/editor/index.html\" title=\"合成の枠\" />\n",
    'pages/frame-dots.wge' => "<Embed src=\"/map/%2e%2E/cms/editor/\" title=\"合成の枠\" />\n",
    'pages/frame-reserved.wge' => "<Embed src=\"/_wge/analytics.js\" title=\"合成の枠\" />\n",
    'parts/header.wge' => "<Embed src=\"/./cms/api/ping\" title=\"合成の枠\" />\n",
    'pages/frame-cms.wge' => "<Embed src=\"/cms/editor/login.html\" title=\"合成の枠\" />\n",
    'pages/frame-editor.wge' => "<Embed src=\"/editor/\" title=\"合成の枠\" />\n",
];
$eHand = zipOf(array_replace(unzip($eZip), $framing));
[$status, $body] = $eAdmin('POST', '/api/site-source/check', ['zip' => base64_encode($eHand)]);
$items = byFile($body);
$said = array_map(static fn (string $file): array => [$items[$file]['state'] ?? null, $items[$file]['error']['code'] ?? null, $items[$file]['error']['line'] ?? null, $items[$file]['error']['column'] ?? null], array_combine(array_keys($framing), array_keys($framing)));
check($status === 200 && $said === [
    'pages/index.wge' => ['error', 'E_UNSAFE_URL', 2, 12],
    'pages/frame-dots.wge' => ['error', 'E_UNSAFE_URL', 1, 12],
    'pages/frame-reserved.wge' => ['error', 'E_UNSAFE_URL', 1, 12],
    'parts/header.wge' => ['error', 'E_UNSAFE_URL', 1, 12],
    'pages/frame-cms.wge' => ['new', null, null, null],
    'pages/frame-editor.wge' => ['new', null, null, null],
], 'the check: a dot segment or the reserved folder refused with its line and column, a page or a part; the editor\'s folder not known to the format: ' . json_encode($said));
check(str_contains($items['pages/index.wge']['error']['message'] ?? '', '「.」「..」の階層') && str_contains($items['pages/frame-reserved.wge']['error']['message'] ?? '', '_wge'), 'with the parser\'s words, for someone to fix: ' . json_encode($items['pages/index.wge']['error']['message'] ?? null, JSON_UNESCAPED_UNICODE));
[$status, $result] = $eAdmin('POST', '/api/site-source/import', ['zip' => base64_encode($eHand), 'plan' => $body['plan']]);
$done = [];
foreach ($result['results'] ?? [] as $r) {
    $done[$r['file']] = $r['state'];
}
$eDrafts = $e['db']->query('SELECT id, draft_source FROM pages')->fetchAll(PDO::FETCH_KEY_PAIR);
check($status === 200 && $done === ['pages/frame-cms.wge' => 'done', 'pages/frame-editor.wge' => 'done'], 'put back: only the two the format let be (drafts; the editor\'s answers are the guard there): ' . json_encode($result, JSON_UNESCAPED_UNICODE));
check($eDrafts['top'] === "<Heading level=\"1\">合成のトップ</Heading>\n" && !isset($eDrafts['frame-dots']) && !isset($eDrafts['frame-reserved']) && !isset($eDrafts['part-header']) && array_filter($eDrafts, static fn (string $s): bool => str_contains($s, '..') || str_contains($s, '_wge') || str_contains($s, '/./')) === [], 'what was refused is nowhere: the top page as it was, no page or part made of it');
$e = $eAdmin = null;

// ------------------------------------------------- part 10: what the second review found (2026-12-10)

// Mid-3, the rest: a picture or PDF is used when the parser reads it in an attribute that links (an
// Image's src, a Link's href, ...) or in a thing's image field; words in a text or a comment are no use.
$u = makeSite($tmp . '/linked', ['name' => '合成の祭', 'blogTitle' => '合成のブログ'], null);
$uAdmin = static fn (string $method, string $t, mixed $b = null): array => ($u['as'])('admin', $method, $t, $b);
$uAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $uZip] = $uAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$file = static fn (string $bytes, string $ext): string => substr(hash('sha256', $bytes), 0, 16) . '.' . $ext;
$inText = "%PDF-1.4\n合成 1: named in a text\n%%EOF\n";
$inComment = "%PDF-1.4\n合成 2: named in a comment\n%%EOF\n";
$inHeading = "%PDF-1.4\n合成 3: named in a part's heading\n%%EOF\n";
$linked = "%PDF-1.4\n合成 4: a link's href\n%%EOF\n";
$pictured = $png . '合成 5';
$uFiles = unzip($uZip) + [
    'media/' . $file($inText, 'pdf') => $inText, 'media/' . $file($inComment, 'pdf') => $inComment, 'media/' . $file($inHeading, 'pdf') => $inHeading,
    'media/' . $file($linked, 'pdf') => $linked, 'media/' . $file($pictured, 'png') => $pictured,
    'pages/notes.wge' => "<Heading level=\"1\">メモ</Heading>\n<Text>../media/" . $file($inText, 'pdf') . "</Text>\n<!-- ../media/" . $file($inComment, 'pdf') . " -->\n",
    'parts/footer.wge' => "<Heading level=\"2\">../media/" . $file($inHeading, 'pdf') . "</Heading>\n",
    'pages/papers.wge' => "<Heading level=\"1\">資料</Heading>\n<Text><Link href=\"../media/" . $file($linked, 'pdf') . "\">資料</Link></Text>\n<Image src=\"../media/" . $file($pictured, 'png') . "\" alt=\"合成\" />\n",
];
[$status, $body] = $uAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($uFiles))]);
$ui = byFile($body);
$mediaStates = [];
foreach ([$file($inText, 'pdf') => 'text', $file($inComment, 'pdf') => 'comment', $file($inHeading, 'pdf') => 'heading', $file($linked, 'pdf') => 'link', $file($pictured, 'png') => 'image'] as $name => $how) {
    $mediaStates[$how] = ($ui['media/' . $name]['state'] ?? '?') . ':' . ($ui['media/' . $name]['reason'] ?? '');
}
check($mediaStates === ['text' => 'kept:unused', 'comment' => 'kept:unused', 'heading' => 'kept:unused', 'link' => 'new:', 'image' => 'new:'], 'a file named in a text, a comment or a heading is not used; a Link\'s href and an Image\'s src are: ' . json_encode($mediaStates));
[$status, $res] = $uAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($uFiles)), 'plan' => $body['plan'] ?? '']);
$uWritten = array_map('basename', glob($u['dir'] . '/site/media/*') ?: []);
sort($uWritten);
$uWant = [$file($linked, 'pdf'), $file($pictured, 'png')];
sort($uWant);
check($uWritten === $uWant, 'put back: only the linked PDF and the picture are in the site\'s media/: ' . json_encode($uWritten));
// A thing's image field uses its picture; its text field does not.
$ut = makeSite($tmp . '/linked-data', ['name' => '合成の祭'], ['version' => 1, 'types' => [['id' => 'exhibitor', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text'], ['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image']]]]]);
($ut['as'])('admin', 'POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $utZip] = ($ut['as'])('admin', 'POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$logo = $png . '合成のロゴ';
$named2 = $png . '合成の名前に書いただけ';
$utFiles = unzip($utZip) + ['media/' . $file($logo, 'png') => $logo, 'media/' . $file($named2, 'png') => $named2,
    'data/exhibitor/chorus.json' => json_encode(['v' => 1, 'fields' => ['name' => '../media/' . $file($named2, 'png'), 'logo' => '../media/' . $file($logo, 'png')]], JSON_PRETTY_PRINT) . "\n"];
[, $body] = ($ut['as'])('admin', 'POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($utFiles))]);
$uti = byFile($body);
check(($uti['data/exhibitor/chorus.json']['state'] ?? null) === 'new' && ($uti['media/' . $file($logo, 'png')]['state'] ?? null) === 'new' && ($uti['media/' . $file($named2, 'png')]['reason'] ?? null) === 'unused', 'a thing: its image field\'s picture is used, a picture named in its text field is not: ' . json_encode(array_map(static fn ($i) => [$i['state'], $i['reason'] ?? $i['error'] ?? null], $uti), JSON_UNESCAPED_UNICODE));

// The picture is added after what uses it, and only when that was written: a post Api refuses when
// written (a blog's folder for categories, once there are some; the check cannot tell) adds nothing.
$uAdmin('POST', '/api/terms', ['kind' => 'category', 'name' => '合成のお知らせ']);
$refusedPic = $png . '合成 6: only a refused post uses it';
$keptPic = $png . '合成 7: a written post uses it';
$uFiles2 = unzip($uZip) + ['media/' . $file($refusedPic, 'png') => $refusedPic, 'media/' . $file($keptPic, 'png') => $keptPic,
    'posts/category.wge' => "<Heading level=\"1\">カテゴリの記事</Heading>\n<Image src=\"../media/" . $file($refusedPic, 'png') . "\" alt=\"合成\" />\n",
    'posts/hello.wge' => "<Heading level=\"1\">こんにちは</Heading>\n<Image src=\"../media/" . $file($keptPic, 'png') . "\" alt=\"合成\" />\n"];
[, $body] = $uAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($uFiles2))]);
$ui2 = byFile($body);
check(($ui2['posts/category.wge']['state'] ?? null) === 'new' && ($ui2['media/' . $file($refusedPic, 'png')]['state'] ?? null) === 'new', 'the check: the post at the categories\' folder and its picture look new (Api refuses it only when written)');
$auditBefore = count(file($u['dir'] . '/audit.jsonl') ?: []);
[$status, $res] = $uAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($uFiles2)), 'plan' => $body['plan'] ?? '']);
$byResult = [];
foreach ($res['results'] ?? [] as $r) {
    $byResult[$r['file']] = $r['state'] . ':' . ($r['reason'] ?? '');
}
check(($byResult['posts/category.wge'] ?? null) === 'failed:reserved-id' && ($byResult['media/' . $file($refusedPic, 'png')] ?? null) === 'failed:not-used' && ($byResult['media/' . $file($keptPic, 'png')] ?? null) === 'done:' && !is_file($u['dir'] . '/site/media/' . $file($refusedPic, 'png')) && is_file($u['dir'] . '/site/media/' . $file($keptPic, 'png')), 'put back: the refused post\'s picture is not added (not-used); the written post\'s is: ' . json_encode($byResult));
$newLines = array_map(static fn (string $l): string => (string) (json_decode($l, true)['path'] ?? ''), array_slice(file($u['dir'] . '/audit.jsonl', FILE_IGNORE_NEW_LINES) ?: [], $auditBefore));
check(array_search('/api/pages/hello/load', $newLines, true) < array_search('/api/media', $newLines, true), 'the record says the post was written before its picture: ' . json_encode($newLines));

// Low-5, the rest: each file put back is in the record as it is written, not when all are done, so
// what was written is there however the put back ends.
$w = makeSite($tmp . '/recorded', ['name' => '合成の祭'], null);
$wAdmin = static fn (string $method, string $t, mixed $b = null): array => ($w['as'])('admin', $method, $t, $b);
$wAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $wZip] = $wAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$wFiles = unzip($wZip) + ['pages/one.wge' => "<Heading level=\"1\">一</Heading>\n", 'pages/two.wge' => "<Heading level=\"1\">二</Heading>\n"];
[, $body] = $wAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($wFiles))]);
$lines = [];
$crashed = null;
try {
    // A record that stops the put back once it has noted the first file (as a crash would).
    ($w['source'])()->handle('POST', 'import', json_encode(['zip' => base64_encode(zipOf($wFiles)), 'plan' => $body['plan'] ?? '']), ['host' => $host, 'x-svc-actor' => ''], static function (string $api, int $status) use (&$lines): void {
        $lines[] = [$api, $status];
        throw new \RuntimeException('stopped after the first file');
    });
} catch (\RuntimeException $e) {
    $crashed = $e->getMessage();
}
$written = $w['db']->query("SELECT id FROM pages WHERE id IN ('one', 'two') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
check($crashed === 'stopped after the first file' && $lines === [['/api/pages/one/load', 200]] && $written === ['one'], 'the record is told of each file as it is written: stopped after the first, that one is in it: ' . json_encode([$crashed, $lines, $written]));

// ------------------------------------------------- part 11: what the third review found (2026-12-11)

// L1: a Quote's cite links on the page only when the Quote names its source (schema.json's
// render.caption, Renderer::renderFramed); with none, or an empty one, it is an attribute of the
// <blockquote> that no one sees, and a PDF it names is not used: in a file put back, nor in a page
// already on the server.
$q = makeSite($tmp . '/quoted', ['name' => '合成の祭'], null);
$qAdmin = static fn (string $method, string $t, mixed $b = null): array => ($q['as'])('admin', $method, $t, $b);
$quote = static fn (string $attrs): string => "<Quote{$attrs}>\n  <Text>合成の引用</Text>\n</Quote>\n";
$citedOnly = "%PDF-1.4\n合成 8: a Quote's cite, no source\n%%EOF\n";
$citedEmpty = "%PDF-1.4\n合成 9: a Quote's cite, its source empty\n%%EOF\n";
$citedShown = "%PDF-1.4\n合成 10: a Quote's cite and its source\n%%EOF\n";
$serverCited = "%PDF-1.4\n合成 11: a page on the server cites it, no source\n%%EOF\n";
$serverShown = "%PDF-1.4\n合成 12: a page on the server cites it with its source\n%%EOF\n";
$qAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Heading level=\"1\">合成のトップ</Heading>\n" . $quote(' cite="../media/' . $file($serverCited, 'pdf') . '"') . $quote(' source="合成の出典" cite="../media/' . $file($serverShown, 'pdf') . '"'), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[, $qZip] = $qAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$qMedia = [$file($citedOnly, 'pdf') => 'cite', $file($citedEmpty, 'pdf') => 'cite, source empty', $file($citedShown, 'pdf') => 'cite and source', $file($serverCited, 'pdf') => 'server: cite', $file($serverShown, 'pdf') => 'server: cite and source'];
$qFiles = unzip($qZip) + array_combine(array_map(static fn (string $n): string => 'media/' . $n, array_keys($qMedia)), [$citedOnly, $citedEmpty, $citedShown, $serverCited, $serverShown]) + [
    'pages/quotes.wge' => "<Heading level=\"1\">引用</Heading>\n" . $quote(' cite="../media/' . $file($citedOnly, 'pdf') . '"') . $quote(' source="" cite="../media/' . $file($citedEmpty, 'pdf') . '"') . $quote(' source="合成の出典" cite="../media/' . $file($citedShown, 'pdf') . '"'),
];
[$status, $body] = $qAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($qFiles))]);
$qi = byFile($body);
$qStates = [];
foreach ($qMedia as $name => $how) {
    $qStates[$how] = ($qi['media/' . $name]['state'] ?? '?') . ':' . ($qi['media/' . $name]['reason'] ?? '');
}
check($status === 200 && ($qi['pages/quotes.wge']['state'] ?? null) === 'new' && $qStates === ['cite' => 'kept:unused', 'cite, source empty' => 'kept:unused', 'cite and source' => 'new:', 'server: cite' => 'kept:unused', 'server: cite and source' => 'new:'], 'a Quote\'s cite uses its PDF only with a source to show it as a link (in a file put back and on the server): ' . json_encode($qStates));
[$status, $res] = $qAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($qFiles)), 'plan' => $body['plan'] ?? '']);
$qWritten = array_map('basename', glob($q['dir'] . '/site/media/*') ?: []);
sort($qWritten);
$qWant = [$file($citedShown, 'pdf'), $file($serverShown, 'pdf')];
sort($qWant);
check($status === 200 && $qWritten === $qWant, 'put back: only the PDFs a source shows as a link are in the site\'s media/: ' . json_encode($qWritten));

// ------------------------------------------------- part 12: the site's own parts (nocode-plugins.md §2.6)
// Taken out as parts/<name>.wge, their names to show in the manifest; put back, a part changed by hand is
// its draft, a new one is made (its own name to show), and one against a definition's rules, or a page
// marking a slot, is an error with its place, as Api would refuse it.
$pp = makeSite($tmp . '/parts', ['name' => '合成の店'], null);
$ppAdmin = static fn (string $method, string $t, mixed $b = null): array => ($pp['as'])('admin', $method, $t, $b);
$ppCard = "<Heading level=\"2\" slot=\"name\">お名前</Heading>\n";
$ppAdmin('POST', '/api/pages/part-staff-card/load', ['initialSource' => $ppCard, 'meta' => ['label' => 'スタッフ', 'slots' => [['name' => 'name', 'label' => '名前']]]]);
$ppAdmin('POST', '/api/pages/top/load', ['initialSource' => "<Part name=\"staff-card\" />\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[$status, $ppZip] = $ppAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$ppFiles = unzip((string) $ppZip);
$ppListed = array_column(json_decode($ppFiles['manifest.json'] ?? '{}', true)['files'] ?? [], null, 'file');
check($status === 200 && ($ppFiles['parts/staff-card.wge'] ?? null) === $ppCard && ($ppListed['parts/staff-card.wge']['kind'] ?? null) === 'part' && ($ppListed['parts/staff-card.wge']['label'] ?? null) === 'スタッフ'
    && ($ppListed['parts/staff-card.wge']['slots'] ?? null) === [['name' => 'name', 'label' => '名前']], 'a part is taken out under parts/, its names in the manifest: ' . json_encode($ppListed['parts/staff-card.wge'] ?? null, JSON_UNESCAPED_UNICODE));
$ppHand = $ppFiles;
$ppHand['parts/staff-card.wge'] = "<Heading level=\"3\" slot=\"name\">お名前</Heading>\n";
$ppHand['parts/badge.wge'] = "<Text slot=\"words\">新しい印</Text>\n";
$ppHand['parts/broken.wge'] = "<Stack>\n  <Heading level=\"1\">題</Heading>\n</Stack>\n";
$ppHand['parts/post.wge'] = "<Text>記事の型</Text>\n";
$ppHand['pages/slotted.wge'] = "<Section>\n  <Text slot=\"lead\">前書き</Text>\n</Section>\n";
// The layouts (classic-theme-import.md §3.7): a page's, made; the top page's, against its rules; a
// layout's part in a page, refused as Api refuses it (a site without a blog has no layout of posts).
$ppHand['parts/page.wge'] = "<Stack>\n  <Content />\n  <Aside>\n    <Part name=\"staff-card\" />\n  </Aside>\n</Stack>\n";
$ppHand['parts/front.wge'] = "<Text>トップの型</Text>\n";
$ppHand['pages/titled.wge'] = "<Section>\n  <PostTitle />\n</Section>\n";
[$status, $body] = $ppAdmin('POST', '/api/site-source/check', ['zip' => base64_encode(zipOf($ppHand))]);
$ppItems = byFile($body);
$ppSaid = static fn (string $file): string => ($ppItems[$file]['state'] ?? 'none') . ':' . ($ppItems[$file]['error']['code'] ?? $ppItems[$file]['reason'] ?? '') . (isset($ppItems[$file]['error']['line']) ? '@' . $ppItems[$file]['error']['line'] . ':' . $ppItems[$file]['error']['column'] : '');
check($status === 200 && $ppSaid('parts/staff-card.wge') === 'change:' && $ppSaid('parts/badge.wge') === 'new:' && $ppSaid('parts/broken.wge') === 'error:part-heading1@2:3' && $ppSaid('parts/post.wge') === 'refused:part' && $ppSaid('pages/slotted.wge') === 'error:part-slot@2:3',
    'checked: a part changed, a new one, one against the rules and a page with a slot (with their places), a template\'s name refused: ' . json_encode(array_map($ppSaid, ['parts/staff-card.wge', 'parts/badge.wge', 'parts/broken.wge', 'parts/post.wge', 'pages/slotted.wge'])));
check($ppSaid('parts/page.wge') === 'new:' && $ppSaid('parts/front.wge') === 'error:template-missing@1:1' && $ppSaid('pages/titled.wge') === 'error:template-only@2:3',
    'checked: a layout made, one against its kind\'s rules, a layout\'s part in a page refused: ' . json_encode(array_map($ppSaid, ['parts/page.wge', 'parts/front.wge', 'pages/titled.wge'])));
[$status, $res] = $ppAdmin('POST', '/api/site-source/import', ['zip' => base64_encode(zipOf($ppHand)), 'plan' => $body['plan'] ?? '']);
$ppDrafts = $pp['db']->query("SELECT id, draft_source FROM pages WHERE id LIKE 'part-%'")->fetchAll(PDO::FETCH_KEY_PAIR);
[, $ppList] = $ppAdmin('GET', '/api/pages');
$ppParts = array_column($ppList['userParts'] ?? [], null, 'id');
check($status === 200 && ($ppDrafts['part-staff-card'] ?? null) === $ppHand['parts/staff-card.wge'] && ($ppDrafts['part-badge'] ?? null) === $ppHand['parts/badge.wge'] && !isset($ppDrafts['part-broken']) && !isset($ppDrafts['part-post'])
    && ($ppParts['part-badge']['label'] ?? null) === 'badge' && ($ppParts['part-staff-card']['label'] ?? null) === 'スタッフ', 'put back: the part changed is its draft, the new one made with its own name to show, nothing else: ' . json_encode([$ppDrafts, array_keys($ppParts)], JSON_UNESCAPED_UNICODE));
check(($ppDrafts['part-page'] ?? null) === $ppHand['parts/page.wge'] && !isset($ppDrafts['part-front']) && array_column($ppList['layouts'] ?? [], 'id') === ['part-page'] && !isset($ppParts['part-page']),
    'put back: the layout is made as a layout (listed apart from the parts), the one against its rules not: ' . json_encode(array_column($ppList['layouts'] ?? [], 'id')));
// Taken out again, the layout is parts/page.wge.
[, $ppZip2] = $ppAdmin('POST', '/api/site-source/export', ['of' => 'draft', 'media' => false]);
$ppFiles2 = unzip((string) $ppZip2);
check(($ppFiles2['parts/page.wge'] ?? null) === $ppHand['parts/page.wge'] && (array_column(json_decode($ppFiles2['manifest.json'] ?? '{}', true)['files'] ?? [], null, 'file')['parts/page.wge']['kind'] ?? null) === 'part', 'a layout is taken out under parts/, as a part');

echo 'php ' . PHP_VERSION . ' (site source): ' . $passed . ' passed, ' . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo "  FAIL: {$f}\n";
}
removeTree($tmp);
exit($failures === [] ? 0 : 1);
