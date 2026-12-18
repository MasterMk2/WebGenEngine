<?php
// Tests for the old addresses sent on (docs/design/redirects.md): kept from a WordPress import and
// from a published page's path that changed (Redirects.php), written as 301 lines in the site's
// .htaccess block (Htaccess.php; ASCII only, each its own address) and as small pages at the old
// addresses (in the ledger of the site's files), the site's own pages first; listed and deleted by
// admins (Standalone); the security status reading the block with them as WebGenEngine's.
// The exports are synthetic, written here; none is a real one.
// Usage: php packages/server/test-redirects.php (WGE_TEST_MYSQL: its data in MySQL, test-db-open.php)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/test-db-open.php';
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
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Integrity.php';
require __DIR__ . '/Security.php';
require __DIR__ . '/SiteSource.php';
require __DIR__ . '/Wxr.php';
require __DIR__ . '/WpContent.php';
require __DIR__ . '/PhpSerialized.php';
require __DIR__ . '/WpData.php';
require __DIR__ . '/WpImport.php';
require __DIR__ . '/Redirects.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Redirects;
use WebGenEngine\Server\Security;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\SiteSource;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\WpImport;
use WebGenEngine\Source\Renderer;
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

/** Every file under $dir, by path from it. @return list<string> */
function filesIn(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return [];
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $out[] = substr(str_replace('\\', '/', (string) $f), strlen($dir) + 1);
    }
    sort($out);
    return $out;
}

/** The ledger of the site's files, path → page. */
function ledgerOf(PDO $db): array
{
    $out = [];
    foreach ($db->query('SELECT path, page FROM site_files ORDER BY path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string) $r['path']] = (string) $r['page'];
    }
    return $out;
}

/** A redirect's row of GET /api/redirects, by its old address. */
function rowOf(array $list, string $from): ?array
{
    foreach ($list['redirects'] ?? [] as $r) {
        if ($r['from'] === $from) {
            return $r;
        }
    }
    return null;
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-redirects-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$clock = 1_796_871_600_000;
$now = static function () use (&$clock): int {
    return $clock += 1000;
};

// A synthetic export of a WordPress site at https://old.example.com/ (WXR 1.2).
$item = static fn (int $id, string $link, string $type = 'post', string $name = '', string $terms = '', string $status = 'publish'): string => '<item><title>合成の ' . $id . '</title><link>' . $link . '</link><guid isPermaLink="false">https://old.example.com/?p=' . $id . '</guid><content:encoded><![CDATA[<p>合成の本文 ' . $id . '</p>]]></content:encoded><wp:post_id>' . $id . '</wp:post_id><wp:post_date>2024-05-0' . ($id % 9 + 1) . ' 09:00:00</wp:post_date><wp:post_name>' . ($name !== '' ? $name : 'p' . $id) . '</wp:post_name><wp:status>' . $status . '</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>' . $type . '</wp:post_type>' . $terms . '</item>';
$export = static fn (array $items): string => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>合成の旧サイト</title><link>https://old.example.com</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://old.example.com</wp:base_site_url><wp:base_blog_url>https://old.example.com</wp:base_blog_url>'
    . '<wp:category><wp:category_nicename>news</wp:category_nicename><wp:category_parent></wp:category_parent><wp:cat_name><![CDATA[お知らせ]]></wp:cat_name></wp:category>'
    . '<wp:category><wp:category_nicename>event</wp:category_nicename><wp:category_parent>news</wp:category_parent><wp:cat_name><![CDATA[催し]]></wp:cat_name></wp:category>'
    . '<wp:tag><wp:tag_slug>%e5%ad%a3%e7%af%80</wp:tag_slug><wp:tag_name><![CDATA[季節]]></wp:tag_name></wp:tag>'
    . implode('', $items) . '</channel></rss>';
$cat = static fn (string $slug, string $name): string => '<category domain="category" nicename="' . $slug . '"><![CDATA[' . $name . ']]></category>';
$tag = '<category domain="post_tag" nicename="%e5%ad%a3%e7%af%80"><![CDATA[季節]]></category>';
$xml = $export([
    $item(31, 'https://old.example.com/2024/05/hello/', 'post', 'hello', $cat('event', '催し') . $tag),
    $item(32, 'https://old.example.com/2024/05/%e4%bc%9a%e7%a4%be/', 'post', '%e4%bc%9a%e7%a4%be', $cat('news', 'お知らせ')),
    $item(33, 'https://old.example.com/?p=33', 'post', 'plain'),
    $item(34, 'https://www.old.example.com/old-post.html', 'post', 'old-post'),
    $item(41, 'https://old.example.com/about/', 'page', 'about'),
    $item(42, 'https://old.example.com/company/%e6%b2%bf%e9%9d%a9/', 'page', '%e6%b2%bf%e9%9d%a9'),
    $item(43, 'https://elsewhere.example/x/', 'page', 'x'),
]);
$send = static fn (string $xml, bool $dryRun): string => json_encode(['name' => 'export.xml', 'data' => base64_encode($xml), 'dryRun' => $dryRun]);

// ------------------------------------------------- part 1: old addresses as they are kept

foreach ([
    ['/2024/05/hello/', '/2024/05/hello/'],
    ['/2024/05/hello', '/2024/05/hello/'],
    ['/about.html', '/about.html'],
    ['/about/index.html', '/about/'],
    ['/old.php', '/old.php'],
    ['/2024/05/%e4%bc%9a%e7%a4%be/', '/2024/05/会社/'],
    ['/a/b/#frag', '/a/b/'],
    ['/会社', '/会社/'],
] as [$raw, $kept]) {
    check(Redirects::fromPath($raw) === [$kept, null], "kept as {$kept}: {$raw} → " . json_encode(Redirects::fromPath($raw), JSON_UNESCAPED_UNICODE));
}
foreach ([
    ['/?p=12', 'query'], ['/archives/1?x=1', 'query'], ['/', 'root'], ['/index.html', 'root'], ['', 'invalid'], ['relative/x/', 'invalid'],
    ['/a/../b/', 'invalid'], ['/./a/', 'invalid'], ['/.htaccess', 'invalid'], ['/a//b/', 'invalid'], ['/a%2Fb/', 'invalid'], ['/a%00/', 'invalid'],
    ['/%ff%fe/', 'invalid'], ['/a%2541/', 'invalid'], ['/a%23b/', 'invalid'], ['/a%3Fb/', 'invalid'], ['/' . str_repeat('a', 1001), 'invalid'],
] as [$raw, $why]) {
    check(Redirects::fromPath($raw) === [null, $why], "not kept ({$why}): " . json_encode($raw));
}
foreach (['/2024/05/hello/', '/2024/05/会社/', '/about.html', '/old.php'] as $kept) {
    check(Redirects::fromPath($kept) === [$kept, null], "what it gives is given back as it is: {$kept}");
}
check(Redirects::lineable('/2024/05/hello/') && Redirects::lineable('/a_b~c-d.html') && Redirects::lineable('/') && !Redirects::lineable('/2024/05/会社/') && !Redirects::lineable('/a b/') && !Redirects::lineable('/a+b/') && !Redirects::lineable('/a/.x/') && !Redirects::lineable('/' . str_repeat('a', 300) . '/'), 'a 301 line takes plain ASCII names only');
check(Redirects::stubOf('/2024/05/hello/') === '2024/05/hello/index.html' && Redirects::stubOf('/about.html') === 'about.html' && Redirects::stubOf('/a.HTM') === 'a.HTM' && Redirects::stubOf('/2024/05/会社/') === '2024/05/会社/index.html', 'the page put at a folder is its index.html; a page\'s file is itself');
check(Redirects::stubOf('/old.php') === null && Redirects::stubOf('/feed.xml') === null && Redirects::stubOf('/x.php/') === null && Redirects::stubOf('/cgi.pl/a/') === null, 'no page where the old address is another file, or a name a web server may run is on the way');
$stubHtml = Redirects::page('2024/05/hello/index.html', 'blog/20240501-a1b2/', 'https://fest.example/fest/');
check(str_contains($stubHtml, '<meta http-equiv="refresh" content="0; url=../../../blog/20240501-a1b2/">') && str_contains($stubHtml, '<link rel="canonical" href="https://fest.example/fest/blog/20240501-a1b2/">') && str_contains($stubHtml, '<a href="../../../blog/20240501-a1b2/">移転先のページを開く</a>'), 'the page: refresh at once, canonical, a link, each from where it is: ' . $stubHtml);
check(!str_contains($stubHtml, '<script') && !str_contains($stubHtml, 'noindex') && str_contains($stubHtml, '<html lang="ja">'), 'no script; not noindex (the address moved for good)');
check(str_contains(Redirects::page('about.html', '', null), 'url=./"') && !str_contains(Redirects::page('about.html', '', null), 'canonical'), 'to the top from the root: ./, and no canonical without the site\'s address');
$enStub = Redirects::page('en/old/index.html', 'en/new.html', 'https://fest.example/');
check(str_contains($enStub, '<html lang="en">') && str_contains($enStub, 'url=../../en/new.html') && str_contains($enStub, 'This page has moved'), 'in English to a page under en/');
check(str_contains(Redirects::page('tag/季節/index.html', 'blog/tag/季節/', 'https://f.example/'), 'url=../../blog/tag/%E5%AD%A3%E7%AF%80/'), 'names not ASCII are written encoded');

// ------------------------------------------------- part 2: the 301 lines in the site's block, and the security status

$lines = [['/fest/2024/05/hello/', '/fest/blog/20240501-a1b2/'], ['/fest/old.php', '/fest/'], ['/fest/a.b/c.html', '/fest/x.html']];
$block = Htaccess::site('/fest/404.html', $lines);
check(str_contains($block, "ErrorDocument 404 /fest/404.html\n# Addresses the site had before go on to where they are now.\nRedirectMatch 301 ^/fest/2024/05/hello/?$ /fest/blog/20240501-a1b2/\nRedirectMatch 301 ^/fest/old\.php$ /fest/\nRedirectMatch 301 ^/fest/a\.b/c\.html$ /fest/x.html\n<FilesMatch"), 'the lines after the page for addresses not found, each matching its own address (a folder with or without its last "/"): ' . $block);
check(preg_match('/[^\x0a\x20-\x7e]/', $block) !== 1 && !str_contains($block, 'php_') && !str_contains($block, 'RewriteRule') && !preg_match('/^Redirect /m', $block), 'ASCII only, no php_value, no mod_rewrite, never a Redirect that takes every address below');
check(Htaccess::site() === Htaccess::site(null, []) && !str_contains(Htaccess::site(), 'Redirect'), 'without any: the block as before, byte for byte');
check(Htaccess::redirectsIn($block) === $lines, 'read back as written: ' . json_encode(Htaccess::redirectsIn($block)));
foreach ([
    [['/fest/a/', "/fest/b/\nErrorDocument 404 /x"]], [['/fest/a b/', '/fest/b/']], [['/fest/a/', 'https://evil.example/']], [['/fest/a/', '//evil.example/']],
    [['/fest/会社/', '/fest/b/']], [['/fest/../x/', '/fest/b/']], [['/fest/a/', '/fest/$1/']], [['/fest/a"/', '/fest/b/']], [['/', '/fest/b/']],
    [['/fest/.git/', '/fest/']], [['/fest/a/', '/fest/b/', '/c/']], [['/' . str_repeat('a', 401), '/b/']], ['/fest/a/'],
] as $bad) {
    $refused = false;
    try {
        Htaccess::site(null, $bad);
    } catch (\InvalidArgumentException) {
        $refused = true;
    }
    check($refused, 'refused: ' . json_encode($bad, JSON_UNESCAPED_UNICODE));
}
$tooMany = array_map(static fn (int $n): array => ['/a' . $n . '/', '/b/'], range(1, Htaccess::MAX_REDIRECTS + 1));
$refused = false;
try {
    Htaccess::site(null, $tooMany);
} catch (\InvalidArgumentException) {
    $refused = true;
}
check($refused && strlen(Htaccess::site(null, array_slice(array_map(static fn (int $n): array => ['/' . str_repeat('a', Htaccess::MAX_REDIRECT_PATH - 6) . $n, '/' . str_repeat('b', Htaccess::MAX_REDIRECT_PATH - 1)], range(10000, 10999)), 0, Htaccess::MAX_REDIRECTS))) < 1_000_000, 'at most ' . Htaccess::MAX_REDIRECTS . ' lines, and the block at its longest stays under what the security status reads (1 MB)');
check(Htaccess::MAX_REDIRECTS === Redirects::MAX_LINES, 'the two limits of the lines are one');
// Written, kept by --add-admin (false), taken away when none.
$ht = $tmp . '/ht';
mkdir($ht);
check(Htaccess::ensureSite($ht, true, [], null, $lines) === ['state' => 'written'] && file_get_contents($ht . '/.htaccess') === Htaccess::site(null, $lines), 'written in the block');
check(Htaccess::ensureSite($ht, true, [], false, false) === ['state' => 'kept'] && file_get_contents($ht . '/.htaccess') === Htaccess::site(null, $lines), 'kept as they are where the pages are not known (--add-admin)');
check(Htaccess::ensureSite($ht, true, [], null) === ['state' => 'written'] && file_get_contents($ht . '/.htaccess') === Htaccess::site(), 'none given: taken out');
file_put_contents($ht . '/.htaccess', str_replace('/fest/x.html', 'https://evil.example/', Htaccess::site(null, $lines)));
check(Htaccess::ensureSite($ht, true, [], false, false) === ['state' => 'written'] && file_get_contents($ht . '/.htaccess') === Htaccess::site(), 'lines not as WebGenEngine writes them are not kept');
// The security status takes the block with its lines as WebGenEngine's; a changed line makes it another.
file_put_contents($ht . '/.htaccess', "# the operator's own\n\n" . Htaccess::site('/fest/404.html', $lines));
check(Security::siteState($ht, true, [])['state'] === 'ok', 'the security status: the block with its 301 lines is WebGenEngine\'s: ' . json_encode(Security::siteState($ht, true, [])));
foreach ([
    'another site' => ['/fest/x.html', 'https://evil.example/'],
    'a pattern of its own' => ['^/fest/old\.php$', '^/fest/old'],
    'a line between' => ["RedirectMatch 301 ^/fest/old\\.php$ /fest/\n", "RedirectMatch 301 ^/fest/old\\.php$ /fest/\nAddHandler application/x-httpd-php .jpg\n"],
    'a Redirect' => ['RedirectMatch 301 ^/fest/old\.php$', 'Redirect 301 /fest/old.php'],
] as $what => [$from, $to]) {
    file_put_contents($ht . '/.htaccess', str_replace($from, $to, Htaccess::site('/fest/404.html', $lines)));
    check(Security::siteState($ht, true, [])['state'] === 'changed', "the security status: {$what} in the block is a change");
}

// ------------------------------------------------- part 3: a WordPress import into a site with a blog

$siteDir = $tmp . '/site';
$db = TestDb::open('sqlite::memory:');
$redirects = new Redirects($db);
$api = new Api($db, $siteDir, $format, $renderer, $now, siteUrl: 'https://fest.example/fest/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/fest/blog/'), site: new Site('合成の祭', $schema), redirects: $redirects);
$post = static fn (string $path, array $body = []): array => $api->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$importer = new WpImport($db, $api, $format, now: $now);
$tablesBefore = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
[$status, $dry] = $importer->handle('POST', '/api/import', $send($xml, true), 'chief');
// 3 posts (one Japanese), 1 page (Japanese), 2 categories (the child under its parent) and a tag
// (Japanese): 7, 3 of them by a page only; ?p=33 and the page of another host cannot be.
$expected = ['made' => 7, 'kept' => 0, 'pageOnly' => 3, 'none' => 2, 'full' => 0];
check($status === 200 && ($dry['report']['redirects'] ?? null) === $expected, 'the check: 7 to keep, 3 of them by a page only, 2 that cannot be: ' . json_encode($dry['report']['redirects'] ?? null));
check($tablesBefore === $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN), 'the check makes no table');
[$status, $done] = $importer->handle('POST', '/api/import', $send($xml, false), 'chief');
check($status === 200 && ($done['report']['redirects'] ?? null) === $expected, 'the import keeps as many as the check said: ' . json_encode($done['report']['redirects'] ?? null));
$ids = [];
foreach ($done['report']['items'] as $it) {
    $ids[$it['wp']] = $it['id'] ?? null;
}
$kept = $redirects->all();
check(array_keys($kept) === ['/2024/05/hello/', '/2024/05/会社/', '/category/news/', '/category/news/event/', '/company/沿革/', '/old-post.html', '/tag/季節/'], 'kept: ' . json_encode(array_keys($kept), JSON_UNESCAPED_UNICODE));
check(($kept['/2024/05/hello/'] ?? null) !== null && $kept['/2024/05/hello/']['kind'] === 'page' && $kept['/2024/05/hello/']['id'] === $ids[31] && $kept['/2024/05/hello/']['origin'] === 'import' && $kept['/2024/05/hello/']['run'] === 1, 'a post\'s old address leads to its id, from import 1');
check(!isset($kept['/about/']) && !isset($kept['/x/']), 'the page whose address stays is not kept, nor one of another site');
check(($kept['/company/沿革/']['id'] ?? null) === $ids[42] && ($kept['/old-post.html']['id'] ?? null) === $ids[34], 'a page whose Japanese address could not be kept here, and a post of www.: kept');
check(isset($kept['/category/news/event/']) && ($kept['/category/news/event/']['kind'] ?? null) === 'term' && isset($kept['/tag/季節/']), 'the category (under its parent, as WordPress\'s address is) and the tag, to the ones made: ' . json_encode(array_keys($kept), JSON_UNESCAPED_UNICODE));
check(filesIn($siteDir) === [] && $api->redirectLines() === [], 'all drafts: nothing is sent on yet, nothing written');
[, $list] = $api->handle('GET', '/api/redirects', '', []);
$helloRow = rowOf($list, '/2024/05/hello/') ?? [];
check(($list['counts'] ?? null) === ['total' => count($kept), 'active' => 0, 'lines' => 0, 'pages' => 0, 'linesOver' => 0, 'pagesOver' => 0] && ($helloRow['state'] ?? null) === 'not-live' && array_key_exists('to', $helloRow) && $helloRow['to'] === null && $helloRow['title'] === '合成の 31', 'the list: each stopped while what it leads to is not published: ' . json_encode($list['counts'] ?? null));
[$status] = $importer->handle('POST', '/api/import', $send($xml, false), 'chief');
check($status === 200 && count($redirects->all()) === count($kept), 'the same file again keeps none twice');

// Published: the page at the old address and its 301 line.
$post('/api/pages/' . $ids[31] . '/publish', ['revision' => 0]);
$hello = (string) @file_get_contents($siteDir . '/2024/05/hello/index.html');
check(str_contains($hello, 'url=../../../blog/' . $ids[31] . '/"') && str_contains($hello, 'href="https://fest.example/fest/blog/' . $ids[31] . '/"'), 'published: a page at the old address sends on to the post: ' . $hello);
check((ledgerOf($db)['2024/05/hello/index.html'] ?? null) === '' && ($redirects->all()['/2024/05/hello/']['stub'] ?? null) === '2024/05/hello/index.html', 'in the ledger as a file of WebGenEngine\'s, and in the row');
check($api->redirectLines() === [['/fest/2024/05/hello/', '/fest/blog/' . $ids[31] . '/'], ['/fest/category/news/', '/fest/blog/category/news/'], ['/fest/category/news/event/', '/fest/blog/category/event/']], 'its 301 line, from the site\'s path on its host, and its category\'s and the parent\'s (their pages list it now): ' . json_encode($api->redirectLines()));
check(is_file($siteDir . '/category/news/event/index.html') && is_file($siteDir . '/tag/季節/index.html') && str_contains((string) file_get_contents($siteDir . '/tag/季節/index.html'), 'url=../../blog/tag/'), 'the category\'s and the tag\'s old addresses get their pages too; the tag (Japanese) has a page only');
$post('/api/pages/' . $ids[32] . '/publish', ['revision' => 0]);
check(is_file($siteDir . '/2024/05/会社/index.html') && count($api->redirectLines()) === 3, 'a Japanese old address: a page only, never a line (the category news now has a published post too)');
[, $list] = $api->handle('GET', '/api/redirects', '', []);
$jp = rowOf($list, '/2024/05/会社/');
check(($jp['state'] ?? null) === 'active' && $jp['line'] === false && $jp['lineWhy'] === 'not-ascii' && $jp['page'] === true && $jp['title'] === '合成の 32', 'the list says it goes by a page only, and why: ' . json_encode($jp, JSON_UNESCAPED_UNICODE));
// A category's old address is never taken away as a category's page (termFiles): another publish keeps
// it, and so does a post's new title, which writes the categories' pages again without the redirects.
$post('/api/pages/' . $ids[34] . '/publish', ['revision' => 0]);
check(is_file($siteDir . '/category/news/event/index.html') && is_file($siteDir . '/category/news/index.html') && is_file($siteDir . '/old-post.html'), 'the pages at old addresses of categories stay when the categories\' pages are written again');
$post('/api/pages/' . $ids[31] . '/meta', ['title' => '合成の 31（新しいタイトル）', 'date' => '2024-05-05']);
check(is_file($siteDir . '/category/news/event/index.html') && (ledgerOf($db)['category/news/event/index.html'] ?? null) === '', 'a post given a new title: the categories\' pages are written again, the pages at their old addresses stay');
// Taken back: its page and line go.
$live = static fn (string $id): int => (int) $db->query('SELECT published FROM pages WHERE id = ' . $db->quote($id))->fetchColumn();
$post('/api/pages/' . $ids[31] . '/undo-publish', ['versionId' => $live($ids[31]), 'unpublish' => true]);
check(!is_file($siteDir . '/2024/05/hello/index.html') && !is_dir($siteDir . '/2024/05/hello') && !isset(ledgerOf($db)['2024/05/hello/index.html']) && !in_array(['/fest/2024/05/hello/', '/fest/blog/' . $ids[31] . '/'], $api->redirectLines(), true), 'taken back: its page and its folder go, and its line');
check(array_key_exists('/2024/05/hello/', $redirects->all()) && $redirects->all()['/2024/05/hello/']['stub'] === null && is_dir($siteDir . '/2024/05/会社'), 'the row stays, without a page; the other old address\'s page stays');
$post('/api/pages/' . $ids[31] . '/publish', ['revision' => 0]);
check(is_file($siteDir . '/2024/05/hello/index.html'), 'published again: back');

// A page whose path came back with a backup or a zip (no redirect was synced since): published over
// the page put at that old address, which is no longer the redirect's.
$post('/api/pages/zip-page/load', ['initialSource' => "<Text>合成の戻ったページ</Text>\n", 'meta' => ['title' => '合成の戻ったページ', 'path' => 'zip-page.html']]);
$db->exec("UPDATE page_meta SET path = 'old-post.html' WHERE id = 'zip-page'");
[$status] = $post('/api/pages/zip-page/publish', ['revision' => 0]);
check($status === 200 && str_contains((string) file_get_contents($siteDir . '/old-post.html'), '合成の戻ったページ') && ledgerOf($db)['old-post.html'] === 'zip-page' && $redirects->all()['/old-post.html']['stub'] === null, 'a page put back at an old address\'s path is published over the page put there: ' . $status);
$post('/api/pages/zip-page/undo-publish', ['versionId' => $live('zip-page'), 'unpublish' => true]);
$db->exec("UPDATE page_meta SET path = 'zip-page.html' WHERE id = 'zip-page'");
$api->syncRedirects();
check(str_contains((string) @file_get_contents($siteDir . '/old-post.html'), 'url=blog/'), 'taken back and given another path: the redirect goes out again');

// The site's own page first: a page at an old address's path is published over it, and the redirect stops.
$post('/api/pages/hello-page/load', ['initialSource' => "<Text>合成のページ</Text>\n", 'meta' => ['title' => '合成の上書き', 'path' => '2024/05/hello/index.html']]);
[, $list] = $api->handle('GET', '/api/redirects', '', []);
check((rowOf($list, '/2024/05/hello/')['state'] ?? null) === 'page' && !is_file($siteDir . '/2024/05/hello/index.html') && !in_array('/fest/2024/05/hello/', array_column($api->redirectLines(), 0), true), 'a draft page with that path already stops it (its 301 would hide the page once published): ' . json_encode(rowOf($list, '/2024/05/hello/')));
[$status] = $post('/api/pages/hello-page/publish', ['revision' => 0]);
check($status === 200 && str_contains((string) file_get_contents($siteDir . '/2024/05/hello/index.html'), '合成のページ') && ledgerOf($db)['2024/05/hello/index.html'] === 'hello-page', 'published: the site\'s page is there, its own');
// A page put at an old address is never in the way of a page published there later.
$post('/api/pages/hello-page/delete', []);
[, $list] = $api->handle('GET', '/api/redirects', '', []);
check((rowOf($list, '/2024/05/hello/')['state'] ?? null) === 'page', 'published, it cannot be deleted; the redirect stays stopped');
$post('/api/pages/hello-page/undo-publish', ['versionId' => $live('hello-page'), 'unpublish' => true]);
$post('/api/pages/hello-page/delete', []);
[, $list] = $api->handle('GET', '/api/redirects', '', []);
check((rowOf($list, '/2024/05/hello/')['state'] ?? null) === 'page', 'deleted, its path stays taken (it may be restored), so the redirect stays stopped');

// Someone else's file at an old address: never written over, and no 301 hides it.
file_put_contents($siteDir . '/old-post.html', 'their own'); // as if the operator put it back by hand
$db->exec("DELETE FROM site_files WHERE path = 'old-post.html'");
$api->syncRedirects();
[, $list] = $api->handle('GET', '/api/redirects', '', []);
check(file_get_contents($siteDir . '/old-post.html') === 'their own' && (rowOf($list, '/old-post.html')['state'] ?? null) === 'occupied' && !in_array('/fest/old-post.html', array_column($api->redirectLines(), 0), true), 'a file someone else put there: left, said, and no line');
unlink($siteDir . '/old-post.html');
$api->syncRedirects();
check(is_file($siteDir . '/old-post.html') && in_array('/fest/old-post.html', array_column($api->redirectLines(), 0), true), 'gone: the redirect goes out again');

// A page put at an old address that something else wrote over since (a blog writes its posts without
// the ledger): deleting the redirect leaves that file, and lets go of its row of the ledger.
file_put_contents($siteDir . '/tag/季節/index.html', 'written over');
[$status] = $post('/api/redirects/delete', ['from' => ['/tag/季節/']]);
check($status === 200 && file_get_contents($siteDir . '/tag/季節/index.html') === 'written over' && !isset(ledgerOf($db)['tag/季節/index.html']), 'a page put at an old address and written over since: its file is not taken away');
unlink($siteDir . '/tag/季節/index.html');

// Deleted by an admin: its page goes with it.
[$status, $gone] = $post('/api/redirects/delete', ['from' => ['/2024/05/会社/', '/nothing/']]);
check($status === 200 && $gone['deleted'] === 1 && !is_dir($siteDir . '/2024/05/会社') && !isset($redirects->all()['/2024/05/会社/']) && !isset(ledgerOf($db)['2024/05/会社/index.html']), 'deleted: the row, its page and its folder; one not there is passed over');
foreach ([['from' => '/x/'], ['from' => []], ['from' => [1]], ['from' => ['a' => '/x/']], []] as $bad) {
    [$status] = $post('/api/redirects/delete', $bad);
    check($status === 400, 'a delete that names none as a list of addresses: 400 ' . json_encode($bad));
}
[$status] = $api->handle('POST', '/api/redirects/delete', json_encode(['from' => ['/old-post.html']]), ['content-type' => 'application/json']);
check($status === 403 && isset($redirects->all()['/old-post.html']), 'without the editor\'s header (CSRF): refused, nothing deleted');
[$status] = $api->handle('DELETE', '/api/redirects', '', []);
check($status === 405, 'another method: 405');

// ------------------------------------------------- part 3b: the categories' and tags' bases the old site set (redirects.md §2.2)

// The export's table of addresses says where the categories' and tags' addresses start, as the old site's
// permalink settings made them (links.json's terms): their old addresses are kept there, not under
// WordPress's defaults. A site without pretty addresses (null) keeps none of that kind; an export of an
// older plugin (none said) keeps the defaults, as above.
$linksOf = static fn (mixed $terms): array => ['version' => 1, 'base' => 'https://old.example.com', 'items' => []] + ($terms === false ? [] : ['terms' => $terms]);
$sendL = static fn (string $xml, bool $dryRun, array $links): string => json_encode(['name' => 'export.xml', 'data' => base64_encode($xml), 'dryRun' => $dryRun, 'links' => $links], JSON_UNESCAPED_SLASHES);
/** A site with a blog of its own folder: [Redirects, Api, WpImport, its folder]. */
$termSite = static function () use ($format, $renderer, $schema, $now, $tmp): array {
    static $n = 0;
    $n++;
    $db = TestDb::open('sqlite::memory:');
    $redirects = new Redirects($db);
    $dir = $tmp . '/bases-' . $n;
    $api = new Api($db, $dir, $format, $renderer, $now, siteUrl: 'https://fest.example/fest/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/fest/blog/'), site: new Site('合成の祭', $schema), redirects: $redirects);
    return [$redirects, $api, new WpImport($db, $api, $format, now: $now), $dir];
};
$idOf = static function (array $report, int $wp): ?string {
    foreach ($report['items'] ?? [] as $it) {
        if ($it['wp'] === $wp) {
            return $it['id'] ?? null;
        }
    }
    return null;
};
$termRows = static fn (Redirects $r): array => array_values(array_filter(array_keys($r->all()), static fn (string $from): bool => ($r->all()[$from]['kind'] ?? null) === 'term'));
// Changed bases, one of them written encoded (話題): the check counts them as the import keeps them.
[$rB, $apiB, $impB] = $termSite();
$bases = ['category' => '/topics/', 'tag' => '/%E8%A9%B1%E9%A1%8C/'];
[$status, $dryB] = $impB->handle('POST', '/api/import', $sendL($xml, true, $linksOf($bases)), 'chief');
[$status2, $doneB] = $impB->handle('POST', '/api/import', $sendL($xml, false, $linksOf($bases)), 'chief');
check($status === 200 && $status2 === 200 && $termRows($rB) === ['/topics/news/', '/topics/news/event/', '/話題/季節/'] && ($dryB['report']['redirects']['made'] ?? null) === ($doneB['report']['redirects']['made'] ?? false), 'the bases the old site set: its categories (the child under its parent) and its tag kept there, counted alike by the check: ' . json_encode([$status, $status2, $termRows($rB), $dryB['report']['redirects'] ?? null, $doneB['report']['redirects'] ?? null, $doneB['message'] ?? null], JSON_UNESCAPED_UNICODE));
// Published, the post's category goes on from its old address under the base the old site set.
$apiB->handle('POST', '/api/pages/' . $idOf($doneB['report'] ?? [], 31) . '/publish', json_encode(['revision' => 0]), $json);
[, $listB] = $apiB->handle('GET', '/api/redirects', '', []);
check((rowOf($listB, '/topics/news/event/')['state'] ?? null) === 'active' && (rowOf($listB, '/topics/news/event/')['to'] ?? null) === '/blog/category/event/' && in_array(['/fest/topics/news/event/', '/fest/blog/category/event/'], $apiB->redirectLines(), true), 'published: the category\'s old address under its base goes on to it, a 301 line too: ' . json_encode([rowOf($listB, '/topics/news/event/'), $apiB->redirectLines()], JSON_UNESCAPED_UNICODE));
// A site without pretty addresses for its categories (null), its tags at the default: only the tag's.
[$rN, , $impN] = $termSite();
[$status] = $impN->handle('POST', '/api/import', $sendL($xml, false, $linksOf(['category' => null, 'tag' => '/tag/'])), 'chief');
check($status === 200 && $termRows($rN) === ['/tag/季節/'], 'categories at ?cat= (null): none kept for them; the tag as said: ' . json_encode($termRows($rN), JSON_UNESCAPED_UNICODE));
// Without terms in the table (an older plugin's export): the defaults, as before; an empty object too.
foreach ([false, []] as $none) {
    [$rD, , $impD] = $termSite();
    [$status] = $impD->handle('POST', '/api/import', $sendL($xml, false, $linksOf($none)), 'chief');
    check($status === 200 && $termRows($rD) === ['/category/news/', '/category/news/event/', '/tag/季節/'], 'without the bases said: WordPress\'s defaults: ' . json_encode([$none, $termRows($rD)], JSON_UNESCAPED_UNICODE));
}
// A base of one of WGE's own folders (media/): kept, and it goes nowhere (WGE's first), said in the list.
[$rM, $apiM, $impM, $dirM] = $termSite();
[$status, $doneM] = $impM->handle('POST', '/api/import', $sendL($xml, false, $linksOf(['category' => '/media/', 'tag' => '/tag/'])), 'chief');
$apiM->handle('POST', '/api/pages/' . $idOf($doneM['report'] ?? [], 32) . '/publish', json_encode(['revision' => 0]), $json);
[, $listM] = $apiM->handle('GET', '/api/redirects', '', []);
check($status === 200 && (rowOf($listM, '/media/news/')['state'] ?? null) === 'reserved' && !is_dir($dirM . '/media/news') && $apiM->redirectLines() === [], 'a base of WGE\'s own folder: kept, going nowhere, no page put there, no 301 line: ' . json_encode([rowOf($listM, '/media/news/'), $apiM->redirectLines()], JSON_UNESCAPED_UNICODE));
// What the export cannot say is refused, nothing written: a base that is not a path from the home
// address as the plugin writes one (another host's, "..", decoded "%", a space, no last "/", not a string).
foreach (['//evil.example/', '/../', '/%2e%2e/', '/a%25b/', '/a%20b/', '/topics', 'topics/', '/a//b/', 7, ['/x/']] as $bad) {
    [$rX, , $impX] = $termSite();
    [$status, $out] = $impX->handle('POST', '/api/import', $sendL($xml, false, $linksOf(['category' => $bad])), 'chief');
    check($status === 422 && ($out['code'] ?? null) === 'links' && str_contains($out['message'] ?? '', 'terms.category') && $rX->all() === [], 'a base the plugin never writes: refused, nothing kept: ' . json_encode([$bad, $status, $out['message'] ?? null], JSON_UNESCAPED_UNICODE));
}
[$status, $out] = $impX->handle('POST', '/api/import', $sendL($xml, false, $linksOf(['/topics/'])), 'chief');
check($status === 422 && str_contains($out['message'] ?? '', 'terms'), 'terms as a list: refused');
[$rB, $apiB, $impB, $rN, $impN, $rD, $impD, $rM, $apiM, $impM, $rX, $impX, $doneB, $doneM] = array_fill(0, 14, null);

// ------------------------------------------------- part 4: a published page's path that changed

$post('/api/pages/access/load', ['initialSource' => "<Text>合成のアクセス</Text>\n", 'meta' => ['title' => '合成のアクセス', 'path' => 'access.html']]);
$post('/api/pages/access/publish', ['revision' => 0]);
$post('/api/pages/access/meta', ['title' => '合成のアクセス', 'path' => 'guide/access/index.html']);
check(is_file($siteDir . '/access.html') && !isset($redirects->all()['/access.html']), 'a new path takes effect when published: nothing is kept before');
[$status] = $post('/api/pages/access/publish', ['revision' => 0]);
$moved = $redirects->all()['/access.html'] ?? null;
check($status === 200 && $moved !== null && $moved['origin'] === 'moved' && $moved['id'] === 'access' && $moved['run'] === null, 'published at its new path: its old address is kept, as moved: ' . json_encode($moved));
check(is_file($siteDir . '/guide/access/index.html') && str_contains((string) @file_get_contents($siteDir . '/access.html'), 'url=guide/access/"') && ledgerOf($db)['access.html'] === '', 'the old file is now a page that sends on to the new one');
check(in_array(['/fest/access.html', '/fest/guide/access/'], $api->redirectLines(), true), 'and a 301 line');
$post('/api/pages/access/meta', ['title' => '合成のアクセス', 'path' => 'map.html']);
$post('/api/pages/access/publish', ['revision' => 0]);
check(str_contains((string) @file_get_contents($siteDir . '/access.html'), 'url=map.html"') && str_contains((string) @file_get_contents($siteDir . '/guide/access/index.html'), 'url=../../map.html"') && in_array(['/fest/access.html', '/fest/map.html'], $api->redirectLines(), true), 'moved again: both old addresses go on to where it is now, never by way of the other');
$post('/api/pages/access/meta', ['title' => '合成のアクセス', 'path' => 'access.html']);
[$status] = $post('/api/pages/access/publish', ['revision' => 0]);
check($status === 200 && str_contains((string) file_get_contents($siteDir . '/access.html'), '合成のアクセス') && ledgerOf($db)['access.html'] === 'access' && !isset($redirects->all()['/access.html']), 'back at its first path: the page is published over the page put there, and the redirect to itself goes');
check(isset($redirects->all()['/map.html']) && isset($redirects->all()['/guide/access/']), 'the two it left are kept');

// WebGenEngine's own places: never.
$redirects->add([['from' => '/media/x/', 'kind' => 'page', 'id' => 'access'], ['from' => '/blog/old/', 'kind' => 'page', 'id' => 'access'], ['from' => '/style.css', 'kind' => 'page', 'id' => 'access'], ['from' => '/_wge/x/', 'kind' => 'page', 'id' => 'access'], ['from' => '/sitemap.xml', 'kind' => 'page', 'id' => 'access']], 'import', null, 1);
$api->syncRedirects();
[, $list] = $api->handle('GET', '/api/redirects', '', []);
check(array_map(static fn (string $f): ?string => rowOf($list, $f)['state'] ?? null, ['/media/x/', '/blog/old/', '/style.css', '/_wge/x/', '/sitemap.xml']) === ['reserved', 'reserved', 'reserved', 'reserved', 'reserved'] && !is_dir($siteDir . '/media/x') && !is_dir($siteDir . '/blog/old'), 'WebGenEngine\'s own folders and files: never');
// Its own files' names as a folder (a category's base /style.css/, #226's review, low 1) and its own
// places in other cases (info 4): never either. A folder of such a name would keep WGE from writing
// the file (the top page, the style sheet) with a 409 that never says why.
$asFolders = ['/style.css/news/', '/index.html/x/', '/404.html/x/', '/feed.xml/x/', '/sitemap.xml/x/', '/Media/x/', '/_WGE/x/', '/BLOG/x/'];
$redirects->add(array_map(static fn (string $f): array => ['from' => $f, 'kind' => 'page', 'id' => 'access'], $asFolders), 'import', null, 1);
$api->syncRedirects();
[, $list] = $api->handle('GET', '/api/redirects', '', []);
$asFolderStates = array_map(static fn (string $f): ?string => rowOf($list, $f)['state'] ?? null, $asFolders);
check($asFolderStates === array_fill(0, count($asFolders), 'reserved') && !is_dir($siteDir . '/style.css') && !is_dir($siteDir . '/index.html') && !is_dir($siteDir . '/Media'), 'WebGenEngine\'s own files\' names as a folder, and its own folders in capitals: never: ' . json_encode(array_combine($asFolders, $asFolderStates)));
$redirects->delete($asFolders);
$api->syncRedirects();
// A link on the way: never written through.
symlink($tmp, $siteDir . '/linked');
$redirects->add([['from' => '/linked/x/', 'kind' => 'page', 'id' => 'access']], 'import', null, 1);
$api->syncRedirects();
[, $list] = $api->handle('GET', '/api/redirects', '', []);
check((rowOf($list, '/linked/x/')['state'] ?? null) === 'occupied' && !is_dir($tmp . '/x'), 'a link on the way: never written through');
unlink($siteDir . '/linked');
// The editor's folder in the site's (standalone.md §8.1 B).
mkdir($siteDir . '/cms');
$withEditor = new Api($db, $siteDir, $format, $renderer, $now, siteUrl: 'https://fest.example/fest/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/fest/blog/'), site: new Site('合成の祭', $schema), redirects: new Redirects($db, Redirects::foldersUnder($siteDir, [$siteDir . '/cms', $tmp . '/elsewhere'])));
$redirects->add([['from' => '/cms/', 'kind' => 'page', 'id' => 'access'], ['from' => '/cms/old/', 'kind' => 'page', 'id' => 'access']], 'import', null, 1);
[, $list] = $withEditor->handle('GET', '/api/redirects', '', []);
check((rowOf($list, '/cms/')['state'] ?? null) === 'editor' && (rowOf($list, '/cms/old/')['state'] ?? null) === 'editor' && !in_array('/fest/cms/', array_column($withEditor->redirectLines(), 0), true), 'the editor\'s folder: never (its .htaccess sends everything to index.php)');
check(Redirects::foldersUnder($siteDir, [$siteDir . '/cms', $tmp . '/elsewhere', $siteDir]) === ['cms'], 'the editor\'s folders under the site\'s, by path from it');
$withEditor = null;
$redirects->delete(['/cms/', '/cms/old/', '/linked/x/', '/media/x/', '/blog/old/', '/style.css', '/_wge/x/', '/sitemap.xml']);

// Without a site's address: pages only, no line (as the page for addresses not found).
$noUrl = new Api($db, $siteDir, $format, $renderer, $now, blog: new Blog('合成のブログ', $format, $renderer), site: new Site('合成の祭', $schema), redirects: $redirects);
[, $list] = $noUrl->handle('GET', '/api/redirects', '', []);
check($noUrl->redirectLines() === [] && (rowOf($list, '/map.html')['lineWhy'] ?? null) === 'no-site-url' && (rowOf($list, '/map.html')['page'] ?? null) === true, 'without the site\'s address: no line, the pages still');
$noUrl = null;

// A script's name (/old-form.php, /contact.cgi/): the site's block refuses it before a 301 line could send
// it on (Apache decides Require first; test-apache.php's E), and no page is put there: no line, stopped.
// A line of one left in a block (as WebGenEngine wrote them before) sends nothing on: still WebGenEngine's.
$redirects->add([['from' => '/old-form.php', 'kind' => 'page', 'id' => 'access'], ['from' => '/contact.cgi/', 'kind' => 'page', 'id' => 'access']], 'import', null, 1);
$api->syncRedirects();
[, $list] = $api->handle('GET', '/api/redirects', '', []);
$script = rowOf($list, '/old-form.php') ?? [];
check(($script['line'] ?? null) === false && ($script['lineWhy'] ?? null) === 'script' && ($script['page'] ?? null) === false && ($script['state'] ?? null) === 'none' && (rowOf($list, '/contact.cgi/')['lineWhy'] ?? null) === 'script' && !in_array('/fest/old-form.php', array_column($api->redirectLines(), 0), true), 'a script\'s name: no line, no page, stopped: ' . json_encode($script));
check(Htaccess::refusedName('/fest/old.php') && Htaccess::refusedName('/x.PHP7/') && !Htaccess::refusedName('/fest/index.php/2024/x/') && Redirects::refusedName('/old.cgi') && !Redirects::refusedName('/old.html'), 'a script\'s name is the last name\'s');
file_put_contents($ht . '/.htaccess', Htaccess::site(null, [...$api->redirectLines(), ['/fest/old-form.php', '/fest/']]));
check(Security::siteState($ht, true, [], static fn (): array => $api->redirectLines())['state'] === 'ok', 'a script\'s line left in a block: still WebGenEngine\'s');
file_put_contents($ht . '/.htaccess', Htaccess::site(null, [...$api->redirectLines(), ['/fest/elsewhere/', '/fest/']]));
check(Security::siteState($ht, true, [], static fn (): array => $api->redirectLines())['state'] === 'changed', 'another line the database does not have: a change, as before');
$redirects->delete(['/old-form.php', '/contact.cgi/']);
$api->syncRedirects();

// The limit of the lines: past it, a page only.
$many = array_map(static fn (int $n): array => ['from' => '/many/' . $n . '/', 'kind' => 'page', 'id' => 'access'], range(1, Redirects::MAX_LINES + 5));
$redirects->add($many, 'import', null, 1);
$api->syncRedirects();
[, $list] = $api->handle('GET', '/api/redirects', '', []);
$past = array_filter($list['redirects'], static fn (array $r): bool => ($r['lineWhy'] ?? null) === 'too-many');
check(count($api->redirectLines()) === Redirects::MAX_LINES && count($past) > 0 && array_filter($past, static fn (array $r): bool => !$r['page']) === [] && strlen(Htaccess::site(null, $api->redirectLines())) < 1_000_000 && $list['counts']['linesOver'] === count($past), 'at most ' . Redirects::MAX_LINES . ' lines; the rest by a page only, counted in the summary: ' . count($past));
[$status, $gone] = $post('/api/redirects/delete', ['from' => array_column($many, 'from')]);
check($status === 200 && $gone['deleted'] === count($many) && !is_dir($siteDir . '/many') && count($api->redirectLines()) < Redirects::MAX_LINES, 'deleted at once: their pages and folders go');

// The table's own limit: an import keeps no more past it.
$before = $redirects->count();
$fill = array_map(static fn (int $n): array => ['from' => '/fill/' . $n . '/', 'kind' => 'page', 'id' => 'none'], range(1, Redirects::MAX_ROWS - $before));
check($redirects->add($fill, 'import', null, 1) === ['added' => Redirects::MAX_ROWS - $before, 'existing' => 0, 'full' => 0] && $redirects->add([['from' => '/one-more/', 'kind' => 'page', 'id' => 'x']], 'import', null, 1) === ['added' => 0, 'existing' => 0, 'full' => 1], 'at most ' . Redirects::MAX_ROWS . ' kept; past it none is added, and it says how many');
[$status, $dryFull] = $importer->handle('POST', '/api/import', $send($export([$item(91, 'https://old.example.com/full-a/', 'post', 'full-a')]), true), 'chief');
check(($dryFull['report']['redirects']['full'] ?? null) === 1, 'the check says how many would not be kept: ' . json_encode($dryFull['report']['redirects'] ?? null));
$db->exec("DELETE FROM redirects WHERE from_path LIKE '/fill/%'");

// ------------------------------------------------- part 5: a blog on its own

$blogDir = $tmp . '/blog';
$bdb = TestDb::open('sqlite::memory:');
$bRedirects = new Redirects($bdb);
$bApi = new Api($bdb, $blogDir, $format, $renderer, $now, siteUrl: 'https://blog.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://blog.example/'), redirects: $bRedirects);
[$status, $bDone] = (new WpImport($bdb, $bApi, $format, now: $now))->handle('POST', '/api/import', $send($xml, false), 'chief');
$bIds = [];
foreach ($bDone['report']['items'] as $it) {
    $bIds[$it['wp']] = $it['id'] ?? null;
}
check($status === 200 && isset($bRedirects->all()['/category/news/event/']) && !isset($bRedirects->all()['/category/news/']), 'a blog alone: its categories are at /category/<slug>/ as WordPress\'s, so the one without a parent is the same; the child\'s address is kept: ' . json_encode(array_keys($bRedirects->all()), JSON_UNESCAPED_UNICODE));
$bApi->handle('POST', '/api/pages/' . $bIds[31] . '/publish', json_encode(['revision' => 0]), $json);
[, $bList] = $bApi->handle('GET', '/api/redirects', '', []);
check((rowOf($bList, '/category/news/event/')['state'] ?? null) === 'reserved' && (rowOf($bList, '/tag/季節/')['state'] ?? null) === 'reserved' && is_file($blogDir . '/category/news/index.html') && !is_dir($blogDir . '/category/news/event'), 'but a blog alone keeps its category/ and tag/ folders to its own pages: those go nowhere (redirects.md §8)');
check(str_contains((string) @file_get_contents($blogDir . '/2024/05/hello/index.html'), 'url=../../../' . $bIds[31] . '/"') && in_array(['/2024/05/hello/', '/' . $bIds[31] . '/'], $bApi->redirectLines(), true), 'a post of a blog alone: at <id>/ from the root');
$bRedirects->add([['from' => '/' . $bIds[32] . '/x/', 'kind' => 'page', 'id' => $bIds[31]], ['from' => '/tag/old/', 'kind' => 'page', 'id' => $bIds[31]], ['from' => '/feed.xml', 'kind' => 'page', 'id' => $bIds[31]], ['from' => '/page/2/', 'kind' => 'page', 'id' => $bIds[31]]], 'import', null, 1);
[, $bList] = $bApi->handle('GET', '/api/redirects', '', []);
check((rowOf($bList, '/' . $bIds[32] . '/x/')['state'] ?? null) === 'page' && (rowOf($bList, '/tag/old/')['state'] ?? null) === 'reserved' && (rowOf($bList, '/feed.xml')['state'] ?? null) === 'reserved' && (rowOf($bList, '/page/2/')['state'] ?? null) === 'reserved' && !is_file($blogDir . '/page/2/index.html'),
    'a blog alone: a post\'s folder, its categories\' and tags\' folders, its list\'s pages (page/<n>/, blog.md §14) and its feed are its own');
$bApi = $bdb = $bRedirects = null;

// ------------------------------------------------- part 6: without them (another entry, a front's editions): as before

$plainDir = $tmp . '/plain';
$pdb = TestDb::open('sqlite::memory:');
$plain = new Api($pdb, $plainDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
$plain->handle('POST', '/api/pages/a/load', json_encode(['initialSource' => "<Text>a</Text>\n", 'meta' => ['title' => 'a', 'path' => 'a.html']]), $json);
$plain->handle('POST', '/api/pages/a/publish', json_encode(['revision' => 0]), $json);
$plain->handle('POST', '/api/pages/a/meta', json_encode(['title' => 'a', 'path' => 'b.html']), $json);
$plain->handle('POST', '/api/pages/a/publish', json_encode(['revision' => 0]), $json);
[$status] = $plain->handle('GET', '/api/redirects', '', []);
check($status === 404 && filesIn($plainDir) === ['b.html', 'sitemap.xml', 'style.css'] && $plain->redirectLines() === [] && !in_array('redirects', $pdb->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN), true), 'without redirects given: no way, no table, the old address 404 as before: ' . json_encode(filesIn($plainDir)));
$withRedirects = new Api($pdb, $plainDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), redirects: new Redirects($pdb));
[$status, $empty] = $withRedirects->handle('GET', '/api/redirects', '', []);
check($status === 200 && $empty['redirects'] === [] && !in_array('redirects', $pdb->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN), true), 'given, none kept yet: an empty list, still no table');
[$status, $same] = (new WpImport($pdb, $withRedirects, $format, now: $now))->handle('POST', '/api/import', $send($export([$item(41, 'https://old.example.com/about/', 'page', 'about')]), false), 'chief');
check($status === 200 && ($same['report']['redirects'] ?? null) === ['made' => 0, 'kept' => 0, 'pageOnly' => 0, 'none' => 0, 'full' => 0] && !in_array('redirects', $pdb->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN), true), 'an import whose addresses all stay: none kept, and no table');
$plain = $withRedirects = $pdb = null;

// A front's site that comes to keep editions (editions.md): none goes out there, a page's path that
// changes adds none, the ways are not there, and the pages put at old addresses before go.
$edDir = $tmp . '/edition';
$edb = TestDb::open('sqlite::memory:');
$beforeEditions = new Api($edb, $edDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), redirects: new Redirects($edb));
$beforeEditions->handle('POST', '/api/pages/a/load', json_encode(['initialSource' => "<Text>合成のエー</Text>\n", 'meta' => ['title' => 'a', 'path' => 'a.html']]), $json);
$beforeEditions->handle('POST', '/api/pages/a/publish', json_encode(['revision' => 0]), $json);
$beforeEditions->handle('POST', '/api/pages/a/meta', json_encode(['title' => 'a', 'path' => 'b.html']), $json);
$beforeEditions->handle('POST', '/api/pages/a/publish', json_encode(['revision' => 0]), $json);
check(str_contains((string) @file_get_contents($edDir . '/a.html'), 'url=b.html'), 'before editions: a page at the old address');
$edition = new Api($edb, $edDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), edition: ['id' => 'y2026', 'label' => '2026', 'state' => 'live'], redirects: new Redirects($edb));
[$status] = $edition->handle('GET', '/api/redirects', '', []);
check($status === 404 && $edition->redirects() === null && $edition->redirectLines() === [], 'an edition\'s site: no ways, no lines');
$edition->rebuildSite();
check(!is_file($edDir . '/a.html') && !isset(ledgerOf($edb)['a.html']) && isset((new Redirects($edb))->all()['/a.html']), 'written again: the page put before is taken away (the row is kept)');
$edition->handle('POST', '/api/pages/a/meta', json_encode(['title' => 'a', 'path' => 'd.html']), $json);
[$status] = $edition->handle('POST', '/api/pages/a/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && !isset((new Redirects($edb))->all()['/b.html']) && !is_file($edDir . '/b.html'), 'a page moved in an edition: its old address is kept nowhere (as before)');
$beforeEditions = $edition = $edb = null;

// ------------------------------------------------- part 7: on its own (Standalone): admins only, and the block follows

$cheap = ['cost' => 4];
$host = '127.0.0.1:8770';
$accounts = new Accounts($db, null, hashOptions: $cheap);
$sa = new Standalone($accounts, $api, $db, $packages, $siteDir, ['http://127.0.0.1:8770'], null, null, copySamples: false, siteHtaccess: true, wpImport: $importer);
$cookies = [];
foreach (['chief' => 'admin', 'pen' => 'editor'] as $name => $role) {
    $accounts->addUser($name, $role, "{$name}-password-1");
    [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $name, 'password' => "{$name}-password-1"]), ['host' => $host] + $json);
    preg_match('/^wge-session=([^;]+)/', $h['Set-Cookie'] ?? '', $m);
    $cookies[$name] = ['host' => $host, 'cookie' => 'wge-session=' . ($m[1] ?? '')] + $json;
}
[$status, , $out] = $sa->handle('GET', '/api/redirects', '', $cookies['pen']);
check($status === 403 && (json_decode($out, true)['need'] ?? null) === 'admin', 'an editor: 403, admins only');
[$status, , $out] = $sa->handle('POST', '/api/redirects/delete', json_encode(['from' => ['/map.html']]), $cookies['pen']);
check($status === 403 && isset($redirects->all()['/map.html']), 'an editor cannot delete one');
[$status, , $out] = $sa->handle('GET', '/api/redirects', '', $cookies['chief']);
$sList = json_decode($out, true);
check($status === 200 && ($sList['siteBlock'] ?? null) === 'none' && rowOf($sList, '/map.html') !== null, 'an admin: the list, and that the site\'s folder has no block yet: ' . json_encode($sList['siteBlock'] ?? null));
[$status] = $sa->handle('POST', '/api/pages/access/publish', json_encode(['revision' => 0]), $cookies['chief']);
$htText = (string) file_get_contents($siteDir . '/.htaccess');
check($status === 200 && str_contains($htText, 'RedirectMatch 301 ^/fest/map\.html$ /fest/access.html') && str_contains($htText, 'RedirectMatch 301 ^/fest/guide/access/?$ /fest/access.html') && $htText === Htaccess::site(null, $api->redirectLines()), 'publishing writes the lines in the site\'s block');
check(Security::siteState($siteDir, true, [])['state'] === 'ok', 'and the security status takes the block as WebGenEngine\'s');
// Compared with the database's lines (security-status.md §4.8): a line of the same form added to the
// block by whoever can write the .htaccess is not one of them, so the block is changed; read back
// only, it would pass.
$fromDb = static fn (): array => $api->redirectLines();
$keptHt = (string) file_get_contents($siteDir . '/.htaccess');
check(Security::siteState($siteDir, true, [], $fromDb)['state'] === 'ok', 'the security status with the database\'s lines: the block as written is WebGenEngine\'s');
file_put_contents($siteDir . '/.htaccess', Htaccess::site(null, [...$api->redirectLines(), ['/fest/x.html', '/fest/access.html']]));
check(Security::siteState($siteDir, true, [], $fromDb)['state'] === 'changed' && Security::siteState($siteDir, true, [])['state'] === 'ok', 'a 301 line the database does not have, added in the same form: a change against the database (read back alone, it passed)');
file_put_contents($siteDir . '/.htaccess', Htaccess::site(null, array_slice($api->redirectLines(), 1)));
check(Security::siteState($siteDir, true, [], $fromDb)['state'] === 'ok', 'a line the database has that the block lacks (the block not written since): not a change');
file_put_contents($siteDir . '/.htaccess', $keptHt);
[, , $out] = $sa->handle('GET', '/api/redirects', '', $cookies['chief']);
check((json_decode($out, true)['siteBlock'] ?? null) === 'on', 'the list says the block is there');
[$status] = $sa->handle('POST', '/api/redirects/delete', json_encode(['from' => ['/map.html']]), $cookies['chief']);
$htText = (string) file_get_contents($siteDir . '/.htaccess');
check($status === 200 && !str_contains($htText, '/fest/map\.html') && str_contains($htText, '/fest/guide/access/') && !is_file($siteDir . '/map.html'), 'deleted from the screen: its line and its page go at once');
// A new page given an old address's path: its line and its page go at once, before it is published there.
check(str_contains((string) file_get_contents($siteDir . '/.htaccess'), '/fest/guide/access/') && is_file($siteDir . '/guide/access/index.html'), 'before: /guide/access/ is sent on');
[$status] = $sa->handle('POST', '/api/pages/guide-page/load', json_encode(['initialSource' => "<Text>合成の案内</Text>\n", 'meta' => ['title' => '合成の案内', 'path' => 'guide/access/index.html']]), $cookies['chief']);
check($status === 200 && !str_contains((string) file_get_contents($siteDir . '/.htaccess'), '/fest/guide/access/') && !is_file($siteDir . '/guide/access/index.html'), 'a new page given that path: its line and its page are gone at once');
// An import whose old address leads to a post published already (taken in before, by its guid): its
// page and its line go out with the import's answer.
[$status, , $out] = $sa->handle('POST', '/api/import', $send($export([$item(34, 'https://old.example.com/renamed-post/', 'post', 'renamed-post')]), false), $cookies['chief']);
$htText = (string) file_get_contents($siteDir . '/.htaccess');
check($status === 200 && (json_decode($out, true)['report']['redirects']['made'] ?? null) === 1 && str_contains($htText, 'RedirectMatch 301 ^/fest/renamed-post/?$ /fest/blog/' . $ids[34] . '/') && is_file($siteDir . '/renamed-post/index.html'), 'an import that leads an old address to a published post: its page and its line at once: ' . $out);
[$status, , $out] = $sa->handle('POST', '/api/import', $send($export([$item(35, 'https://old.example.com/dry/', 'post', 'dry')]), true), $cookies['chief']);
check($status === 200 && (json_decode($out, true)['report']['redirects']['made'] ?? null) === 1 && !isset($redirects->all()['/dry/']), 'the check keeps none');
$sa2 = new Standalone($accounts, $api, $db, $packages, $siteDir, ['http://127.0.0.1:8770'], null, null, copySamples: false, siteHtaccess: false);
[, , $out] = $sa2->handle('GET', '/api/redirects', '', $cookies['chief']);
check((json_decode($out, true)['siteBlock'] ?? null) === 'off', 'siteHtaccess false: the list says no block is written (pages only)');
$sa = $sa2 = null;

// ------------------------------------------------- part 8: the tables of backups and of the site's source

check(in_array(Redirects::TABLE, Backups::KEPT, true) && !in_array(Redirects::TABLE, Backups::RESTORED, true) && !in_array(Redirects::TABLE, Backups::NOT_COPIED, true), 'a backup holds them; a restore keeps them as they are (they follow the pages at the old addresses, as site_files)');
check((SiteSource::TABLES[Redirects::TABLE] ?? null) === 'left', 'not the site\'s source');
check(in_array(['GET', '#^/api/redirects$#D', 'admin'], Standalone::ROUTES, true) && in_array(['POST', '#^/api/redirects/delete$#D', 'admin'], Standalone::ROUTES, true), 'their ways, admins only');

// ------------------------------------------------- part 9: another's write lock (operations.md §8.2)

// An old address kept already, taken again as moved: written once another process lets go of its write
// lock, not refused at once for the read of the row left open on the same connection.
if (TestDb::sqliteOnly('redirects under another write lock')) {
    $lockFile = $tmp . '/busy.sqlite';
    $ldb = TestDb::open('sqlite:' . $lockFile);
    $ldb->exec('PRAGMA busy_timeout = 2000');
    $lRedirects = new Redirects($ldb);
    $lRedirects->add([['from' => '/old-busy/', 'kind' => 'page', 'id' => 'first']], 'import', null, 1);
    $held = TestDb::holdLock($lockFile, 300);
    $t0 = hrtime(true) / 1e9;
    try {
        $lAdded = $lRedirects->add([['from' => '/old-busy/', 'kind' => 'page', 'id' => 'second']], 'moved', null, 2);
    } catch (\PDOException $e) {
        $lAdded = $e->getMessage();
    }
    $lTook = hrtime(true) / 1e9 - $t0;
    $childErr = TestDb::endLock($held);
    $lRow = $ldb->query("SELECT to_id, origin FROM redirects WHERE from_path = '/old-busy/'")->fetch(PDO::FETCH_NUM);
    check($childErr === '' && $lAdded === ['added' => 1, 'existing' => 0, 'full' => 0] && $lRow === ['second', 'moved'] && $lTook >= 0.15, sprintf('an old address taken again as moved waits for another\'s write lock (%.2f s): %s', $lTook, json_encode([$lAdded, $lRow, $childErr])));
    $lRedirects = $ldb = null;
}

$api = $db = $redirects = $importer = $accounts = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (redirects): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
