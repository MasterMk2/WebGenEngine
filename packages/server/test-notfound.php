<?php
// Tests for a site's page for addresses it does not have (docs/design/site.md §11): made and
// published as a page, written at 404.html with its addresses from the site's path on its host (it
// is shown at any address, however deep), noindex, out of the sitemap and the list of pages; the
// site's .htaccess shows it (Htaccess.php, standalone.md §8.2); without it, all is as before.
// Usage: php packages/server/test-notfound.php (WGE_TEST_MYSQL: its data in MySQL, test-db-open.php)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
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
            is_dir("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

/** Every href and src in a page, as written. @return list<string> */
function addressesIn(string $html): array
{
    preg_match_all('#\s(?:href|src)="([^"]*)"#', $html, $m);
    return $m[1];
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-notfound-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$header = "<SkipLink>本文へ移動</SkipLink>\n<Section>\n  <Nav aria-label=\"合成のメニュー\" narrow=\"menu\" current=\"auto\">\n    <NavLink href=\"/\">トップ</NavLink>\n    <NavLink href=\"/exhibitors.html\">出展</NavLink>\n    <NavLink href=\"/404.html\">見つからない</NavLink>\n  </Nav>\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"合成のロゴ\" />\n</Section>\n";
$notFoundPage = "<Section>\n  <Heading level=\"1\">合成のページは見つかりません</Heading>\n  <Text><Link href=\"/exhibitors.html\">出展</Link>・<Link href=\"/#access\">アクセス</Link>・<Link href=\"https://other.example/a\">よそ</Link></Text>\n  <Image src=\"../media/fedcba9876543210.png\" alt=\"合成の絵\" />\n  <Button href=\"/\" variant=\"primary\">トップページへ</Button>\n</Section>\n";

// ------------------------------------------------- part 1: the site's path from its host's root

foreach ([['https://fest.example', '/'], ['https://fest.example/', '/'], ['https://fest.example/fest', '/fest/'], ['http://127.0.0.1:8770/site/', '/site/'], ['https://h.example/a/b.c/~d_e-f/', '/a/b.c/~d_e-f/']] as [$url, $root]) {
    check(Site::rootOf($url) === $root, "the site's path of {$url} is {$root}");
}
foreach ([null, '', 'fest.example/x/', 'https://fest.example/%E7%A5%AD/', 'https://fest.example/a b/', 'https://fest.example/../x/', 'https://fest.example/x/./', 'https://fest.example/?q=1', 'https://fest.example/#x', 'https://fest.example/x"y/'] as $url) {
    check(Site::rootOf($url) === null, 'no path for the page for addresses not found from ' . json_encode($url));
}
check(Site::up(0) === '' && Site::up(2) === '../../' && Site::up('/fest/') === '/fest/', 'up: ../ for each folder, or the site\'s path as it is');
check(Site::relative('/exhibitors.html', '/fest/') === '/fest/exhibitors.html' && Site::relative('/', '/fest/') === '/fest/' && Site::relative('/#access', '/fest/') === '/fest/#access' && Site::relative('../media/a.png', '/fest/') === '/fest/media/a.png' && Site::relative('https://x.example/', '/fest/') === 'https://x.example/', 'from the site\'s path: pages, the top, a place in a page and pictures; other sites as they are');
// At the top, a path from the root ("/…") never becomes another site's address with its "/" taken
// off (the review of the plugins' parts, 2026-12-11): "/https://x" is a path of this site, so it stays one.
check(Site::relative('/https://x.example/a.png', '') === './https://x.example/a.png' && Site::relative('/http:x.example/', '') === './http:x.example/' && Site::relative('/mailto:a@x.example', '') === './mailto:a@x.example'
    && Site::relative('/\\\\x.example/', '') === './\\\\x.example/' && Site::relative('/\\x', '') === './\\x' && Site::relative('/a.html', '') === 'a.html' && Site::relative('/a:b/', '') === './a:b/' && Site::relative('/a/b:c', '') === 'a/b:c'
    && Site::relative('/https://x.example/', '../') === '../https://x.example/', 'at the top, a path that would read as another site (a scheme, a "\") keeps "./" before it; deeper, "../" does');
// From the host's root ("/", the page shown at any address of a site at its host's root, site.md §11), a
// "\" after it would make "/\": another host (the review of #150). And a tab or a line break, which a
// browser drops, is dropped before anything is judged (/<tab>/x would be "//x").
check(Site::relative('/\\evil.example/x', '/') === '/./\\evil.example/x' && Site::relative('/\\\\evil.example/x', '/') === '/./\\\\evil.example/x' && Site::relative('/a.html', '/') === '/a.html' && Site::relative('/javascript:x', '/') === '/javascript:x',
    'from the host\'s root, a "\" after it keeps "./" before it: a path of this site');
check(Site::relative("/java\tscript:x", '') === './javascript:x' && Site::relative("/java\r\nscript:x", '/') === '/javascript:x' && Site::relative("\t/a.html", '') === 'a.html' && Site::relative("/\t/evil.example/x", '/') === '//evil.example/x',
    'tabs and line breaks are dropped first, as a browser does: what is judged is what it reads ("/java<tab>script:" a path of this site; "/<tab>/x" another host, as "//x" is)');
// A space or another control character after the "/", which a browser drops from the front once the "/"
// is gone (" javascript:x" is javascript:), keeps "./" before it at the top (the review of #150, PoC 14).
check(Site::relative('/ javascript:x', '') === './ javascript:x' && Site::relative("/\x0cjavascript:x", '') === "./\x0cjavascript:x" && Site::relative("/\x00x", '') === "./\x00x" && Site::relative('/ a.html', '../') === '../ a.html',
    'at the top, a space or a control character after the "/" keeps "./" before it');
check(Site::defaultPath(Site::NOT_FOUND) === '404.html' && Site::defaultPath('top') === 'index.html' && Site::defaultPath('a') === 'a/index.html', 'its path is fixed; the others\' as before');

// ------------------------------------------------- part 2: without a site address (or as before)

$bare = $tmp . '/bare';
mkdir($bare);
$bareDb = TestDb::open('sqlite::memory:');
$bareApi = new Api($bareDb, $bare, $format, $renderer, site: new Site('合成の祭', $schema));
[$status, $body] = $bareApi->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage]), $json);
check($status === 404 && $body['reason'] === 'not-found', 'without the site\'s address there is no page for addresses not found (part-… are not pages, as before)');
check($bareApi->notFoundAddress() === null, 'and no address for the web server');
$tablesBefore = $bareDb->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$urlApi = new Api($bareDb, $bare, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
[, $ping] = $urlApi->handle('GET', '/api/ping', '', []);
[, $pages] = $urlApi->handle('GET', '/api/pages', '', []);
check(array_keys($ping) === ['wge', 'ok', 'siteUrl', 'site', 'siteName', 'parts'] && !array_key_exists('notFound', $pages) && array_keys($pages) === ['wge', 'ok', 'pages', 'parts'], 'with an address but not made: ping and the list say nothing new: ' . json_encode([array_keys($ping), array_keys($pages)]));
check($tablesBefore === $bareDb->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN), 'nor are tables made');
// An edition's site (editions.md): its folders are moved by a switch, so no such page there.
$edApi = new Api(TestDb::open('sqlite::memory:'), $bare, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), edition: ['id' => 'y2026', 'label' => '2026', 'state' => 'live']);
[$status] = $edApi->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage]), $json);
check($status === 404, 'an edition\'s site has none');
// A blog alone has none either.
$blogApi = new Api(TestDb::open('sqlite::memory:'), $bare, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/'));
[$status] = $blogApi->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage]), $json);
check($status === 404, 'nor a blog alone');
$bareApi = $urlApi = $edApi = $blogApi = $bareDb = null;

// ------------------------------------------------- part 3: made, published, written from the site's path

$siteDir = $tmp . '/site';
mkdir($siteDir);
$db = TestDb::open('sqlite::memory:');
$plugins = Plugins::open($db, $tmp . '/no-plugins', null, $packages . '/plugins');
$site = new Site('合成の祭', $schema, null, Site::parseShare('/img/icon.png', '/img/ogp.png', ''));
$clock = 9_000_000;
$api = new Api($db, $siteDir, $format, $renderer, static function () use (&$clock): int {
    return $clock += 1000;
}, siteUrl: 'https://fest.example/fest/', site: $site, plugins: $plugins);
$post = static fn (string $path, array $body = []): array => $api->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$read = static fn (string $path): string => (string) @file_get_contents($siteDir . '/' . $path);
$page = static function (string $id, string $path, string $source) use ($post): void {
    $post("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
    $post("/api/pages/{$id}/publish", ['revision' => 0]);
};
$post('/api/pages/part-header/load', ['initialSource' => $header]);
$post('/api/pages/part-header/publish', ['revision' => 0]);
$post('/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
$page('top', 'index.html', "<Text>合成のトップ</Text>\n");
$page('exh', 'exhibitors.html', "<Text>合成の出展</Text>\n");

[$status, $body] = $post('/api/pages/part-404/load', ['initialSource' => $notFoundPage]);
check($status === 200 && $body['meta'] === ['title' => 'ページが見つかりません', 'date' => '', 'description' => '', 'path' => '404.html', 'livePath' => null], 'made as a page, with its title and its fixed path: ' . json_encode($body['meta'] ?? null));
[, $list] = $api->handle('GET', '/api/pages', '', []);
check(!in_array(Site::NOT_FOUND, array_column($list['pages'], 'id'), true) && $list['notFound'] === ['id' => 'part-404', 'title' => 'ページが見つかりません', 'path' => '404.html', 'livePath' => null, 'published' => false, 'savedAt' => null], 'listed apart from the pages (so never offered as a link), once made: ' . json_encode($list['notFound'] ?? null));
[$status, $body] = $post('/api/pages/other/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'ほか', 'path' => '404.html']]);
check($status === 409 && $body['reason'] === 'path-taken', 'no other page takes its path');
[$status, $body] = $post('/api/pages/part-404/meta', ['title' => '合成の 404', 'path' => 'missing.html']);
check($status === 409 && $body['reason'] === 'not-found-page', 'its path is not changed');
[$status, $body] = $post('/api/pages/part-404/meta', ['title' => '合成の 404', 'path' => '404.html', 'description' => 'なし']);
check($status === 200 && $body['meta']['title'] === '合成の 404' && $body['meta']['path'] === '404.html', 'its title is');
[$status, $body] = $post('/api/pages/part-404/delete');
check($status === 409 && $body['reason'] === 'not-found-page', 'it is not deleted (as the header and footer); it can be taken off the site');
[$status, $body] = $post('/api/pages/part-404/load', ['initialSource' => '', 'meta' => ['title' => 'x', 'path' => 'x.html']]);
check($status === 409 && $body['reason'] === 'not-found-page', 'nor given another path when opened');

[$status] = $post('/api/pages/part-404/publish', ['revision' => 0]);
$html = $read('404.html');
check($status === 200 && $html !== '', 'published, it is written at 404.html');
check(str_contains($html, '<meta name="robots" content="noindex, nofollow">') && !str_contains($html, 'rel="canonical"') && !str_contains($html, 'og:') && str_contains($html, '<title>合成の 404 – 合成の祭</title>') && str_contains($html, '<html lang="ja">'), 'noindex, and no address of its own for search engines or sharing; titled with the site\'s name (rendering.md §5.2)');
$addresses = addressesIn($html);
$off = array_values(array_filter($addresses, static fn (string $a): bool => !str_starts_with($a, '/fest/') && !str_starts_with($a, '#') && !str_starts_with($a, 'https://')));
check($off === [], 'every address on it is from the site\'s path on its host, a place in the page or another site, never relative: ' . json_encode($off));
foreach (['/fest/style.css', '/fest/img/icon.png', '/fest/media/0123456789abcdef.png', '/fest/media/fedcba9876543210.png', '/fest/', '/fest/exhibitors.html', '/fest/#access', 'https://other.example/a', '#wge-main'] as $want) {
    check(in_array($want, $addresses, true), "its addresses include {$want}");
}
$menuJs = (string) file_get_contents($packages . '/plugins/nav-menu/menu.js');
check(str_contains($html, '<script src="/fest/_wge/plugins/nav-menu/menu.js?v=' . substr(hash('sha256', $menuJs), 0, 16) . '" integrity="sha384-' . base64_encode(hash('sha384', $menuJs, true)) . '" defer></script>'), 'the folding menu\'s script (its header has the menu) from the site\'s path too');
check(preg_match('#<a class="wge-nav-link" href="[^"]*" aria-current#', $html) !== 1, 'no page of the menu is marked on it');
check(str_contains($read('index.html'), 'href="style.css"') && str_contains($read('index.html'), 'href="exhibitors.html"'), 'the other pages stay relative, as before');
check(!str_contains($read('sitemap.xml'), '404') && str_contains($read('sitemap.xml'), '<loc>https://fest.example/fest/exhibitors.html</loc>'), 'it is not in the sitemap');
check($api->notFoundAddress() === '/fest/404.html', 'the address a web server shows for addresses not found: ' . json_encode($api->notFoundAddress()));
[, $list] = $api->handle('GET', '/api/pages', '', []);
check($list['notFound']['published'] === true && $list['notFound']['livePath'] === '404.html' && $list['notFound']['title'] === '合成の 404', 'listed as published');
// A new header goes in it too, as in every page.
[, $state] = $post('/api/pages/part-header/load', ['initialSource' => '']);
[, $saved] = $post('/api/pages/part-header/draft', ['source' => "<Nav aria-label=\"合成\">\n  <NavLink href=\"/exhibitors.html\">合成の新しいメニュー</NavLink>\n</Nav>\n", 'baseRevision' => $state['draft']['revision']]);
$post('/api/pages/part-header/publish', ['revision' => $saved['draft']['revision']]);
check(str_contains($read('404.html'), '<a class="wge-nav-link" href="/fest/exhibitors.html">合成の新しいメニュー</a>') && !str_contains($read('404.html'), '<script'), 'the header published again is in it, from the site\'s path; without the folding menu, no script');
// --rebuild writes it again, the same.
$before = $read('404.html');
$api->rebuildSite();
check($read('404.html') === $before, 'written again by --rebuild, the same bytes');
// As the version before 2026-12-12 wrote it, without the site's name in its title (rendering.md §5.2): written again.
file_put_contents($siteDir . '/404.html', str_replace('<title>合成の 404 – 合成の祭</title>', '<title>合成の 404</title>', $before));
$api->rebuildSite();
check(str_contains($before, '<title>合成の 404 – 合成の祭</title>') && $read('404.html') === $before, 'one written before the site\'s name was in its title is written again with it');
// Taken off the site: the file goes, and so does the web server's address.
[, $versions] = $api->handle('GET', '/api/pages/part-404/versions', '', []);
[$status] = $post('/api/pages/part-404/undo-publish', ['versionId' => $versions['versions'][0]['id'], 'unpublish' => true]);
check($status === 200 && !is_file($siteDir . '/404.html') && $api->notFoundAddress() === null, 'taken off the site, 404.html goes and the web server is not told of it');
$post('/api/pages/part-404/publish', ['revision' => 0]);
check(is_file($siteDir . '/404.html') && $api->notFoundAddress() === '/fest/404.html', 'and comes back when published again');

// ------------------------------------------------- part 4: its path taken before it is made

$takenDir = $tmp . '/taken';
mkdir($takenDir);
$takenApi = new Api(TestDb::open('sqlite::memory:'), $takenDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
$takenApi->handle('POST', '/api/pages/mine/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成の自前', 'path' => '404.html']]), $json);
[$status, $body] = $takenApi->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage]), $json);
check($status === 409 && $body['reason'] === 'path-taken', 'a page of a person\'s at 404.html (as main allows): the page for addresses not found is not made');
$takenApi = null;
// A 404.html WGE did not write (the operator's own): made, but not published over it.
$ownDir = $tmp . '/own';
mkdir($ownDir);
file_put_contents($ownDir . '/404.html', 'the operator\'s own');
$ownApi = new Api(TestDb::open('sqlite::memory:'), $ownDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
$ownApi->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage]), $json);
[$status, $body] = $ownApi->handle('POST', '/api/pages/part-404/publish', json_encode(['revision' => 0]), $json);
check($status === 409 && $body['reason'] === 'path-occupied' && file_get_contents($ownDir . '/404.html') === 'the operator\'s own' && $ownApi->notFoundAddress() === null, 'a 404.html of the operator\'s own is not written over (path-occupied), and the web server is not pointed at it');
$ownApi = null;

// ------------------------------------------------- part 5: a site with its blog, and with two languages

$sbDir = $tmp . '/site-blog';
mkdir($sbDir);
$sb = new Api(TestDb::open('sqlite::memory:'), $sbDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$sb->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage]), $json);
[, $list] = $sb->handle('GET', '/api/pages', '', []);
check(!in_array('part-404', array_column($list['pages'], 'id'), true) && !in_array('part-404', array_column($list['sitePages'], 'id'), true) && ($list['notFound']['id'] ?? null) === 'part-404', 'with a blog, it is neither a post (it has no path written) nor one of the site\'s pages');
[$status] = $sb->handle('POST', '/api/pages/part-404/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && is_file($sbDir . '/404.html') && !is_dir($sbDir . '/blog/part-404'), 'and is written at 404.html, not as a post');
$sb = null;
$i18nDir = $tmp . '/i18n';
mkdir($i18nDir);
$i18n = new Api(TestDb::open('sqlite::memory:'), $i18nDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema, ['ja', 'en']));
[$status, $body] = $i18n->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage, 'meta' => ['title' => 'Not found', 'path' => 'en/404.html', 'lang' => 'en', 'of' => 'top']]), $json);
check($status === 409 && $body['reason'] === 'not-found-page', 'it is not a translation');
$i18n->handle('POST', '/api/pages/part-404/load', json_encode(['initialSource' => $notFoundPage]), $json);
[$status, $body] = $i18n->handle('POST', '/api/pages/nf-en/load', json_encode(['initialSource' => $notFoundPage, 'meta' => ['title' => 'Not found', 'path' => 'en/404.html', 'lang' => 'en', 'of' => 'part-404']]), $json);
check($status === 422 && ($body['field'] ?? null) === 'of', 'nor has one (v0: the main language\'s one page)');
$i18n->handle('POST', '/api/pages/part-404/publish', json_encode(['revision' => 0]), $json);
check(str_contains((string) file_get_contents($i18nDir . '/404.html'), '<html lang="ja">') && !str_contains((string) file_get_contents($i18nDir . '/404.html'), 'hreflang'), 'in the main language, with no links to other languages');
$i18n = null;

// ------------------------------------------------- part 6: the site's .htaccess (standalone.md §8.2)

// The block as it was written before 2026-12-10, without the type's header (standalone.md §8.2).
$oldSiteBlock = "# BEGIN WebGenEngine\n# The published site: pages and files only, no script runs here.\nOptions -Indexes\n<FilesMatch \"(?i)\\.(php[0-9]*|phtml|pht|phps|phar|cgi|pl|py|sh)$\">\nRequire all denied\n</FilesMatch>\n<FilesMatch \"^\\.\">\nRequire all denied\n</FilesMatch>\n# END WebGenEngine\n";
$nosniff = "<IfModule mod_headers.c>\nHeader unset X-Content-Type-Options\nHeader always set X-Content-Type-Options nosniff\n</IfModule>\n";
check(Htaccess::site() === str_replace("# END WebGenEngine\n", "# A browser takes each file for the type it is served as, never for another it may look like.\n" . $nosniff . "# END WebGenEngine\n", $oldSiteBlock), 'without the page, the site\'s block is as before, byte for byte, with nosniff where mod_headers is');
$withNf = Htaccess::site('/fest/404.html');
check(str_contains($withNf, "\nErrorDocument 404 /fest/404.html\n") && preg_match('/[^\x0a\x20-\x7e]/', $withNf) !== 1 && !str_contains($withNf, 'php_'), 'with it, ErrorDocument 404 from the host\'s root, in ASCII');
foreach (['404.html', '/fest/missing.html', '/fest dir/404.html', '/%E7%A5%AD/404.html', "/x\n/404.html", '//evil.example/404.html'] as $bad) {
    try {
        Htaccess::site($bad);
        check(false, 'refused: ' . json_encode($bad));
    } catch (\InvalidArgumentException) {
        check(true, 'refused: ' . json_encode($bad));
    }
}
$ht = $tmp . '/ht';
mkdir($ht);
check(Htaccess::ensureSite($ht, 'auto', [], '/404.html') === ['state' => 'written', 'notFound' => 'block'] && str_contains((string) file_get_contents($ht . '/.htaccess'), 'ErrorDocument 404 /404.html'), 'ensureSite puts it in the block');
check(Htaccess::ensureSite($ht, 'auto', [], false) === ['state' => 'kept', 'notFound' => 'block'], 'false keeps what the block has (--add-admin, which does not know the pages)');
check(Htaccess::ensureSite($ht, 'auto', [], null) === ['state' => 'written'] && !str_contains((string) file_get_contents($ht . '/.htaccess'), 'ErrorDocument'), 'null takes it out (the page taken off the site)');
check(Htaccess::ensureSite($ht, 'auto', [], false) === ['state' => 'kept'] && !str_contains((string) file_get_contents($ht . '/.htaccess'), 'ErrorDocument'), 'and false then keeps none');
file_put_contents($ht . '/.htaccess', "ErrorDocument 404 /my-own.html\n" . (string) file_get_contents($ht . '/.htaccess'));
check(Htaccess::ensureSite($ht, 'auto', [], '/404.html') === ['state' => 'kept', 'notFound' => 'operator'] && substr_count((string) file_get_contents($ht . '/.htaccess'), 'ErrorDocument') === 1, 'the operator\'s own ErrorDocument 404 outside the block is left to win: WGE writes none');
check(Htaccess::ensureSite($ht, false, [], '/404.html') === ['state' => 'off'], 'siteHtaccess false: nothing written, nor said to be');
$ht2 = $tmp . '/ht2';
mkdir($ht2);
file_put_contents($ht2 . '/form.php', '<?php');
check(Htaccess::ensureSite($ht2, 'auto', [], '/404.html') === ['state' => 'skipped', 'scripts' => ['form.php']] && !is_file($ht2 . '/.htaccess'), '"auto" with a script of the site\'s own: nothing written, the page is not said to be shown');
// A site whose block was written before nosniff (2026-12-10): the next time the block is looked at
// (publishing, --rebuild, --add-admin, cron), it is written as it is now, the operator's lines and the
// page for addresses not found kept, even with "auto" and a script of the site's own (§8.2: a block
// there already is written again).
$ht3 = $tmp . '/ht3';
mkdir($ht3);
file_put_contents($ht3 . '/form.php', '<?php');
$ownLine = "# the operator's own\nAddType text/plain .log\n";
file_put_contents($ht3 . '/.htaccess', $ownLine . "\n" . str_replace("Options -Indexes\n", "Options -Indexes\nErrorDocument 404 /404.html\n", $oldSiteBlock));
$upgraded = Htaccess::ensureSite($ht3, 'auto', [], false);
$htText = (string) file_get_contents($ht3 . '/.htaccess');
check($upgraded === ['state' => 'written', 'notFound' => 'block'] && $htText === $ownLine . "\n" . Htaccess::site('/404.html') && str_contains($htText, $nosniff), 'an old block is written again with nosniff, under "auto" with the site\'s script too, its page for addresses not found and the operator\'s lines kept: ' . json_encode($upgraded));
file_put_contents($ht3 . '/.htaccess', $oldSiteBlock);
check(Htaccess::ensureSite($ht3, 'auto', [], null) === ['state' => 'written'] && file_get_contents($ht3 . '/.htaccess') === Htaccess::site(), 'and when publishing, the same');
file_put_contents($ht3 . '/.htaccess', $oldSiteBlock);
check(Htaccess::ensureSite($ht3, false, [], null) === ['state' => 'off'] && file_get_contents($ht3 . '/.htaccess') === $oldSiteBlock, 'siteHtaccess false leaves the file as it is, the old block too');

// ------------------------------------------------- part 7: on its own (Standalone): publishing it writes the block

$cheap = ['cost' => 4];
$host = '127.0.0.1:8770';
$sa = new Standalone($accounts = new Accounts($db, null, hashOptions: $cheap), $api, $db, $packages, $siteDir, ['http://127.0.0.1:8770'], null, null, copySamples: false, siteHtaccess: true);
$accounts->addUser('chief', 'admin', 'chief-password-1');
[, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => 'chief', 'password' => 'chief-password-1']), ['host' => $host] + $json);
preg_match('/^wge-session=([^;]+)/', $h['Set-Cookie'] ?? '', $m);
$as = ['host' => $host, 'cookie' => 'wge-session=' . ($m[1] ?? '')] + $json;
[$status, , $out] = $sa->handle('POST', '/api/pages/part-404/publish', json_encode(['revision' => 0]), $as);
$reply = json_decode($out, true);
check($status === 200 && ($reply['htaccess'] ?? null) === ['state' => 'written', 'notFound' => 'block'] && str_contains((string) file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /fest/404.html'), 'publishing it writes ErrorDocument in the site\'s block, and its answer says so: ' . $out);
[$status, , $out] = $sa->handle('POST', '/api/pages/exh/publish', json_encode(['revision' => 0]), $as);
check(!array_key_exists('htaccess', json_decode($out, true)) && str_contains((string) file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /fest/404.html'), 'another page\'s answer is as before, and the block keeps it');
[, $versions] = $api->handle('GET', '/api/pages/part-404/versions', '', []);
[$status, , $out] = $sa->handle('POST', '/api/pages/part-404/undo-publish', json_encode(['versionId' => $versions['versions'][0]['id'], 'unpublish' => true]), $as);
check($status === 200 && !str_contains((string) file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument') && str_contains((string) file_get_contents($siteDir . '/.htaccess'), '# BEGIN WebGenEngine'), 'taken off the site, the block loses it');
// A site's folder with a script of its own ("auto"): the answer says nothing was written, never the
// scripts' names (an editor may publish the page; they are the operator's to see).
$sa2 = new Standalone($accounts, $api, $db, $packages, $ht2, ['http://127.0.0.1:8770'], null, null, copySamples: false, siteHtaccess: 'auto');
[$status, , $out] = $sa2->handle('POST', '/api/pages/part-404/publish', json_encode(['revision' => 0]), $as);
check($status === 200 && (json_decode($out, true)['htaccess'] ?? null) === ['state' => 'skipped'] && !str_contains($out, 'form.php') && !is_file($ht2 . '/.htaccess'), 'with a script of the site\'s own, the answer says only that nothing was written: ' . $out);
$sa2 = null;

$sa = $api = $db = $accounts = $plugins = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (not found): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
