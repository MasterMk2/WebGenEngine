<?php
// Tests for Google Tag Manager (docs/design/tag-manager.md): the container's ID checked as the site's
// other settings are (Editions::checkSettings), never with Google Analytics' measurement ID; written in
// the head of the pages for everyone as high as may be (the site's file _wge/tag-manager.js, run
// first, then the container); let in by the plugins' policy where a page has one; never where the
// site shares the editor's origin and the operator did not allow its scripts (SiteAdmin,
// standalone-entry.php); and all as before once taken away. Usage: php packages/server/test-tag-manager.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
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
require __DIR__ . '/Forms.php';
require __DIR__ . '/Mail.php';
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
// SiteAdmin::open gives Api the uploaded files' list (media.md).
require __DIR__ . '/Media.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Editions;
use WebGenEngine\Server\Forms;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Words;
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

/** Every file under $dir with its SHA-256, by its path from $dir. @return array<string, string> */
function snapshot(string $dir): array
{
    $out = [];
    $walk = static function (string $at) use (&$walk, &$out, $dir): void {
        foreach (scandir($at) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            is_dir("{$at}/{$name}") ? $walk("{$at}/{$name}") : $out[substr("{$at}/{$name}", strlen($dir) + 1)] = hash_file('sha256', "{$at}/{$name}");
        }
    };
    $walk($dir);
    ksort($out);
    return $out;
}

/** The <script> elements of a page, as written. @return list<string> */
function scriptsIn(string $html): array
{
    preg_match_all('#<script\b[^>]*>#', $html, $m);
    return $m[0];
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-tag-manager-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

// Google's values as they look (made up: the placeholder of Google's own guides; never sent anywhere here).
$id = 'GTM-XXXXXXX';
$other = 'GTM-YYYYYYY';
$gaId = 'G-T1ABC2DE3F';
$token = 'fGBeZPfzbeHfcug7kdVRU0MRGBO8AasaTeK-bk_dH_M';
$verifyLine = '<meta name="google-site-verification" content="' . $token . '">';
$containerLine = static fn (string $id): string => '<script async src="https://www.googletagmanager.com/gtm.js?id=' . $id . '"></script>';
$fileLine = static function (string $up): string {
    $bytes = Site::tagManagerScript();
    return '<script src="' . $up . '_wge/tag-manager.js?v=' . substr(hash('sha256', $bytes), 0, 16) . '" integrity="sha384-' . base64_encode(hash('sha384', $bytes, true)) . '"></script>';
};
// The two lines, as they are written: the site's file first (no async, no defer: it runs before the parser goes on), then the container.
$lines = static fn (string $id, string $up): string => $fileLine($up) . "\n" . $containerLine($id);
$menu = "<Section>\n  <Nav aria-label=\"合成のメニュー\" narrow=\"menu\">\n    <NavLink href=\"/\">トップ</NavLink>\n    <NavLink href=\"/menu.html\">メニュー</NavLink>\n  </Nav>\n</Section>\n";
$contact = "<Section>\n  <Form name=\"inquiry\">\n    <Field type=\"email\" name=\"email\" label=\"メールアドレス\" required=\"true\" />\n    <Submit>送信する</Submit>\n  </Form>\n</Section>\n";

// ------------------------------------------------- part 1: the value, checked as the site's other settings

$checked = static fn (array $s): array|string => Editions::checkSettings(static fn (string $k): string => $s[$k] ?? '', static fn (string $k): string => 'settings.' . $k);
$keyOf = static function (array $s): ?string {
    $key = null;
    Editions::checkSettings(static fn (string $k): string => $s[$k] ?? '', static fn (string $k): string => $k, $key);
    return $key;
};
check(Editions::SETTINGS['tagManager'] === 'WGE_SITE_TAG_MANAGER' && SiteAdmin::KEYS['tagManager'] === 'siteTagManager', 'the setting\'s key, the environment\'s name and settings.php\'s');
check(SiteAdmin::nameOf('tagManager') === 'siteTagManager (WGE_SITE_TAG_MANAGER)', 'how a refusal names it');
check($checked(['name' => '合成', 'tagManager' => $id])['google'] === ['tagManager' => $id], 'a site of pages');
check($checked(['blogTitle' => '合成の日記', 'tagManager' => $id])['google'] === ['tagManager' => $id] && $checked(['tagManager' => $id, 'verification' => $token])['google'] === ['verification' => $token, 'tagManager' => $id], 'any kind of site has it (a blog alone, none chosen yet), with the token');
check($checked(['tagManager' => 'GTM-ABCD'])['google'] === ['tagManager' => 'GTM-ABCD'] && $checked(['tagManager' => 'GTM-' . str_repeat('A', 20)])['google'] === ['tagManager' => 'GTM-' . str_repeat('A', 20)], '4 to 20 letters and digits after GTM-');
foreach (['G-T1ABC2DE3F', 'UA-12345-1', 'gtm-xxxxxxx', 'GTM-ABC', 'GTM-' . str_repeat('A', 21), 'GTM-ABC1"><x', 'GTM-ABC DEF', $id . "\n", 'GTM-XXXXXXX&gtm_auth=x', '<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-XXXXXXX"></script>'] as $bad) {
    check($keyOf(['name' => '合成', 'tagManager' => $bad]) === 'tagManager', 'a container ID refused: ' . json_encode($bad));
}
check(str_contains((string) $checked(['tagManager' => 'x']), 'settings.tagManager'), 'the refusal names the setting as the caller does');
// Google Analytics or Google Tag Manager, never both (tag-manager.md §4).
$both = $checked(['name' => '合成', 'analytics' => $gaId, 'tagManager' => $id]);
check(is_string($both) && str_contains($both, 'settings.tagManager') && str_contains($both, 'settings.analytics') && $keyOf(['name' => '合成', 'analytics' => $gaId, 'tagManager' => $id]) === 'tagManager', 'both: refused, the key Tag Manager\'s, both named: ' . json_encode($both));
check($keyOf(['analytics' => 'UA-1', 'tagManager' => $id]) === 'analytics' && $keyOf(['analytics' => $gaId, 'tagManager' => 'x']) === 'tagManager' && !str_contains((string) $checked(['analytics' => $gaId, 'tagManager' => 'x']), 'analytics'), 'a wrong value is said as it is before both are');
// The site's file: Google's lines that come before the container, ASCII, the same for every container.
$bytes = Site::tagManagerScript();
check(str_starts_with($bytes, Site::TAG_MANAGER_HEADER) && substr($bytes, strlen(Site::TAG_MANAGER_HEADER)) === "window.dataLayer = window.dataLayer || [];\nfunction gtag() { dataLayer.push(arguments); }\ngtag('js', new Date());\n" && preg_match('/[^\x0a\x20-\x7e]/', $bytes) !== 1, 'the file: Google\'s lines, ASCII only');
check(!str_contains($bytes, 'GTM-') && !str_contains($bytes, 'config'), 'no ID in it (the container\'s address has it), and no measurement');
check(Site::TAG_MANAGER_FILE === '_wge/tag-manager.js' && Site::TAG_MANAGER_HEADER !== Site::ANALYTICS_HEADER, 'beside Google Analytics\' file, with a first line of its own');
$head = Site::tagManagerHead($id, 2);
check($head === ['id' => $id, 'src' => '../../_wge/tag-manager.js?v=' . substr(hash('sha256', $bytes), 0, 16), 'integrity' => 'sha384-' . base64_encode(hash('sha384', $bytes, true))] && Site::tagManagerHead($id, '/fest/')['src'] === '/fest/_wge/tag-manager.js?v=' . substr(hash('sha256', $bytes), 0, 16), 'what a page says of it: from two folders down, or from the site\'s path');

// ------------------------------------------------- part 2: a site of pages, with its blog, a menu that folds, forms and the page for addresses not found

$siteDir = $tmp . '/site';
mkdir($siteDir);
$db = PageStore::openDatabase('sqlite:' . $tmp . '/site.sqlite');
$siteUrl = 'https://fest.example/fest/';
$editor = 'https://cms.example.com';
$site = new Site('合成の祭', $schema, null, Site::parseShare('/img/icon.png', '', ''));
$clock = 9_000_000;
$now = static function () use (&$clock): int {
    return $clock += 1000;
};
// The site opened as the entry opens it, with Google's values or without them.
$open = static function (?string $verification, ?string $tagManager, ?string $analytics = null) use ($db, $siteDir, $format, $renderer, $now, $siteUrl, $editor, $site, $packages, $tmp): array {
    $forms = new Forms($db, $format, $renderer->withFormStyles(static fn (): bool => Forms::anyPublished($db)), $siteDir, $siteUrl, $editor, [$editor], null, $now, analytics: $analytics, tagManager: $tagManager);
    $plugins = Plugins::open($db, $tmp . '/no-plugins', null, $packages . '/plugins');
    $api = new Api($db, $siteDir, $format, $renderer->withFormStyles(static fn (): bool => Forms::anyPublished($db)), $now, siteUrl: $siteUrl, blog: new Blog('合成の便り', $format, $renderer, $siteUrl . 'blog/'), site: $site, plugins: $plugins, formAction: $forms->actionFor(...), verification: $verification, analytics: $analytics, tagManager: $tagManager);
    return [$api, $forms];
};
[$api, $forms] = $open(null, null);
$post = static function (string $path, array $body = []) use (&$api, $json): array {
    return $api->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
};
$read = static fn (string $path): string => (string) @file_get_contents($siteDir . '/' . $path);
$publish = static function (string $id, string $source, array $meta) use ($post): bool {
    [$s1] = $post("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => $meta]);
    [$s2] = $post("/api/pages/{$id}/publish", ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
$ledger = static fn (): array => $db->query('SELECT path, page FROM site_files ORDER BY path')->fetchAll(PDO::FETCH_ASSOC);

// Nothing published: written again with it, nothing is written (the kind may still change).
[$api, $forms] = $open(null, $id);
$api->rebuildSite();
check(!file_exists($siteDir . '/_wge') && !in_array('_wge/tag-manager.js', array_column($ledger(), 'path'), true) && !str_contains($read('blog/index.html'), 'googletagmanager'), 'with nothing published, writing again with it writes nothing of Google\'s: ' . json_encode([array_keys(snapshot($siteDir)), $ledger()]));
removeTree($siteDir);
mkdir($siteDir);
$db->exec('DELETE FROM site_files');

// Published without it: the site as before (this is what it must be again once it is taken away).
[$api, $forms] = $open(null, null);
$post('/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
check($publish('top', "<Text>合成のトップ</Text>\n", ['title' => 'トップ', 'path' => 'index.html']), 'the top page');
check($publish('deep', "<Text>合成の奥</Text>\n", ['title' => '奥', 'path' => 'a/b.html']), 'a page one folder down');
check($publish('menu', $menu, ['title' => 'メニュー', 'path' => 'menu.html']), 'a page with a menu that folds (the plugins\' policy)');
check($publish('contact', $contact, ['title' => 'お問い合わせ', 'path' => 'contact.html']), 'a page with a form');
check($publish(Site::NOT_FOUND, "<Text>見つかりません</Text>\n", ['title' => '見つかりません', 'path' => '404.html']), 'the page for addresses not found');
check($publish('20261211-a1b2', "<Text>合成の記事</Text>\n", ['title' => '記事', 'date' => '2026-12-11']), 'a post of the site\'s blog');
$forms->writePages();
$before = snapshot($siteDir);
$ledgerBefore = $ledger();
check(isset($before['index.html'], $before['menu.html'], $before['404.html'], $before['blog/index.html'], $before['blog/20261211-a1b2/index.html'], $before['_wge/forms/sent.html'], $before['_wge/plugins/nav-menu/menu.js']) && !isset($before['_wge/tag-manager.js']), 'the site without it: its pages, blog, the forms\' pages and the menu\'s script: ' . implode(' ', array_keys($before)));

// With it (and the token): every page written again.
[$api, $forms] = $open($token, $id);
$api->rebuildSite();
$forms->writePages();
check($read('_wge/tag-manager.js') === Site::tagManagerScript(), 'the site\'s file is written with the pages');
check(in_array(['path' => '_wge/tag-manager.js', 'page' => ''], $ledger(), true), 'in the ledger, as the plugins\' scripts are (WGE\'s own file)');
$top = $read('index.html');
check(str_contains($top, "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n" . $lines($id, '') . "\n<title>"), 'the top page: the site\'s file, then the container, right after the viewport, before the title (as high as may be)');
check(substr_count($top, $verifyLine) === 1 && !str_contains($top, 'Content-Security-Policy'), 'the token as before; a page without the plugins\' scripts has no policy');
$deep = $read('a/b.html');
check(str_contains($deep, $lines($id, '../')) && !str_contains($deep, 'google-site-verification'), 'a page one folder down: the file from ../');
$menuPage = $read('menu.html');
check(str_contains($menuPage, '<meta http-equiv="Content-Security-Policy" content="script-src https://fest.example/fest/_wge/plugins/ https://fest.example/fest/_wge/tag-manager.js https://www.googletagmanager.com; object-src \'none\'; base-uri \'none\'">' . "\n" . $lines($id, '') . "\n<title>"), 'a page with the plugins\' policy: it lets in the site\'s file and Google\'s tag, nothing else, and comes first: ' . (preg_match('#<meta http-equiv[^>]*>#', $menuPage, $m) === 1 ? $m[0] : ''));
$notFound = $read('404.html');
check(str_contains($notFound, $lines($id, '/fest/')), 'the page for addresses not found: the file from the site\'s path (it is shown at any address)');
check(str_contains($read('blog/20261211-a1b2/index.html'), $lines($id, '../../')) && str_contains($read('blog/index.html'), $lines($id, '../')), 'the blog\'s post and contents page: from two folders down and one');
check(str_contains($read('_wge/forms/sent.html'), $lines($id, '../../')), 'the page a form answers with: the file from its folder');
foreach (array_keys(snapshot($siteDir)) as $path) {
    if (!str_ends_with($path, '.html')) {
        continue;
    }
    $html = $read($path);
    // The structured data (rendering.md §5.1) is data, not a script that runs.
    $inline = array_filter(scriptsIn($html), static fn (string $tag): bool => !str_contains($tag, ' src="') && $tag !== '<script type="application/ld+json">');
    $init = strpos($html, '_wge/tag-manager.js?v=');
    $container = strpos($html, 'googletagmanager.com/gtm.js');
    check($inline === [] && substr_count($html, 'googletagmanager.com/gtm.js?id=' . $id) === 1 && $init !== false && $container !== false && $init < $container && !str_contains($html, 'gtag/js') && !str_contains($html, 'ns.html'), "{$path}: the site's file before the container, once, no script written in the page, nothing of Google Analytics', no <noscript> frame");
}
check(!str_contains($read('sitemap.xml'), 'tag-manager') && !str_contains($read('sitemap.xml'), '_wge'), 'the site\'s file is not in the sitemap');

// Another container: the pages follow it; the file stays as it is (it has no ID).
$fileBefore = hash_file('sha256', $siteDir . '/_wge/tag-manager.js');
[$api, $forms] = $open($token, $other);
$api->rebuildSite();
$forms->writePages();
check(hash_file('sha256', $siteDir . '/_wge/tag-manager.js') === $fileBefore && str_contains($read('a/b.html'), $lines($other, '../')) && str_contains($read('_wge/forms/sent.html'), $lines($other, '../../')), 'another container: the pages load it, the site\'s file the same');
$left = array_filter(array_keys(snapshot($siteDir)), static fn (string $p): bool => str_contains((string) file_get_contents($siteDir . '/' . $p), $id));
check($left === [], 'the container before is nowhere: ' . implode(' ', $left));

// From Google Analytics to Google Tag Manager and back: each file goes with its setting.
[$api, $forms] = $open($token, null, $gaId);
$api->rebuildSite();
$forms->writePages();
check(is_file($siteDir . '/_wge/analytics.js') && !is_file($siteDir . '/_wge/tag-manager.js') && !in_array('_wge/tag-manager.js', array_column($ledger(), 'path'), true) && !str_contains($read('index.html'), 'gtm.js') && str_contains($read('index.html'), 'gtag/js?id=' . $gaId), 'Google Analytics instead: its file and tag, Tag Manager\'s file and row taken away');
[$api, $forms] = $open($token, $id);
$api->rebuildSite();
$forms->writePages();
check(!is_file($siteDir . '/_wge/analytics.js') && is_file($siteDir . '/_wge/tag-manager.js') && !str_contains($read('menu.html'), 'analytics') && str_contains($read('menu.html'), '_wge/tag-manager.js https://www.googletagmanager.com;'), 'Tag Manager again: Google Analytics\' file goes, the policy lets in Tag Manager\'s only');

// Taken away: the site as it was before, byte for byte, and its ledger.
[$api, $forms] = $open(null, null);
$api->rebuildSite();
$forms->writePages();
check(snapshot($siteDir) === $before, 'taken away: every file of the site is as before, byte for byte: ' . json_encode(array_keys(array_diff_assoc(snapshot($siteDir), $before) + array_diff_assoc($before, snapshot($siteDir)))));
check($ledger() === $ledgerBefore, 'and the ledger is as before');

// A file of Tag Manager's that WGE did not write: not written over, and no page loads the container.
file_put_contents($siteDir . '/_wge/tag-manager.js', "// the operator's own\n");
[$api, $forms] = $open(null, $id);
$api->rebuildSite();
check($read('_wge/tag-manager.js') === "// the operator's own\n" && !str_contains($read('a/b.html'), 'googletagmanager') && !str_contains($read('index.html'), 'googletagmanager'), 'an operator\'s own file there: left as it is, no page loads the container');
[$api, $forms] = $open(null, null);
$api->rebuildSite();
check($read('_wge/tag-manager.js') === "// the operator's own\n", 'and taking it away does not take that file away');
unlink($siteDir . '/_wge/tag-manager.js');

// Publishing a page writes the file with it (a request that writes one page).
[$api, $forms] = $open(null, $id);
[, $state] = $post('/api/pages/deep/load', ['initialSource' => '']);
[, $saved] = $post('/api/pages/deep/draft', ['source' => "<Text>合成の奥 2</Text>\n", 'baseRevision' => $state['draft']['revision']]);
[$status] = $post('/api/pages/deep/publish', ['revision' => $saved['draft']['revision']]);
check($status === 200 && $read('_wge/tag-manager.js') === Site::tagManagerScript() && str_contains($read('a/b.html'), $lines($id, '../')), 'a page published writes the site\'s file with it');
[$api, $forms] = $open(null, null);
$api->rebuildSite();
check(!is_file($siteDir . '/_wge/tag-manager.js'), 'and the next rebuild without it takes it away');

// ------------------------------------------------- part 3: editions behind a front (editions.md §5.1)

$edDir = $tmp . '/edition';
mkdir($edDir);
$edDb = PageStore::openDatabase('sqlite::memory:');
$edition = static fn (bool $noindex, bool $past): Api => new Api($edDb, $edDir, $format, $renderer, $now, siteUrl: 'https://fest.example/2026/', site: new Site('合成の祭', $schema), noindex: $noindex, past: $past, tagManager: $id);
$edApi = $edition(false, false);
$edApi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 't', 'path' => 'index.html']]), $json);
$edApi->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check(str_contains((string) file_get_contents($edDir . '/index.html'), $lines($id, '')) && is_file($edDir . '/_wge/tag-manager.js'), 'a live edition shown to everyone: written');
$edition(true, false)->rebuildSite();
$edTop = (string) file_get_contents($edDir . '/index.html');
check(!str_contains($edTop, 'googletagmanager') && !str_contains($edTop, 'tag-manager') && !is_file($edDir . '/_wge/tag-manager.js') && str_contains($edTop, 'noindex'), 'an edition not for everyone (being prepared, searched away from, private): not written, the file taken away');
$edition(false, true)->rebuildSite();
check(str_contains((string) file_get_contents($edDir . '/index.html'), $lines($id, '')), 'a past edition, in a folder of the site: written (its site.json\'s)');
$edApi = $edDb = null;

// ------------------------------------------------- part 4: a blog alone, and a site of no kind yet

$blogDir = $tmp . '/blog';
mkdir($blogDir);
$blogDb = PageStore::openDatabase('sqlite::memory:');
$blogApi = static fn (?string $tagManager): Api => new Api($blogDb, $blogDir, $format, $renderer, $now, siteUrl: 'https://diary.example/', blog: new Blog('合成の日記', $format, $renderer, 'https://diary.example/'), tagManager: $tagManager);
$b = $blogApi($id);
$b->handle('POST', '/api/pages/20261211-c3d4/load', json_encode(['initialSource' => "<Text>合成の日記</Text>\n", 'meta' => ['title' => '日記', 'date' => '2026-12-11']]), $json);
$b->handle('POST', '/api/pages/20261211-c3d4/publish', json_encode(['revision' => 0]), $json);
check(str_contains((string) file_get_contents($blogDir . '/index.html'), $lines($id, '')) && str_contains((string) file_get_contents($blogDir . '/20261211-c3d4/index.html'), $lines($id, '../')), 'a blog alone: its contents page and its post');
check((string) file_get_contents($blogDir . '/_wge/tag-manager.js') === Site::tagManagerScript() && $blogDb->query('SELECT COUNT(*) FROM site_files')->fetchColumn() === 0, 'its file is written as its style.css is, with no ledger (a blog keeps none)');
$blogApi(null)->rebuildSite();
check(!file_exists($blogDir . '/_wge') && !str_contains((string) file_get_contents($blogDir . '/20261211-c3d4/index.html'), 'googletagmanager'), 'taken away: the file and its folder go');
mkdir($blogDir . '/_wge');
file_put_contents($blogDir . '/_wge/tag-manager.js', "// someone's\n");
$blogApi($id)->rebuildSite();
check((string) file_get_contents($blogDir . '/_wge/tag-manager.js') === "// someone's\n" && !str_contains((string) file_get_contents($blogDir . '/index.html'), 'googletagmanager'), 'a file WGE did not write (it does not start with its line) is not written over, and not loaded');
$blogApi(null)->rebuildSite();
check((string) file_get_contents($blogDir . '/_wge/tag-manager.js') === "// someone's\n", 'nor taken away');
$b = $blogDb = null;

$plainDir = $tmp . '/plain';
mkdir($plainDir);
$plain = new Api(PageStore::openDatabase('sqlite::memory:'), $plainDir, $format, $renderer, $now, tagManager: $id);
$plain->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n"]), $json);
$plain->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check(str_contains((string) file_get_contents($plainDir . '/index.html'), $lines($id, '')) && is_file($plainDir . '/_wge/tag-manager.js'), 'a site of no kind: its one page');
$plain = null;

// ------------------------------------------------- part 5: from the screen (SiteAdmin), where the site may or may not run its own scripts

$host = '127.0.0.1:8770';
$pw = ['admin' => 'admin-password-1'];
$operator = [];
$allowed = false;
$ssDir = $tmp . '/screen';
mkdir($ssDir . '/site', 0775, true);
$ssDb = PageStore::openDatabase('sqlite:' . $ssDir . '/wge.sqlite');
$accounts = new Accounts($ssDb, $now, hashOptions: ['cost' => 4]);
$accounts->addUser('admin', 'admin', $pw['admin']);
$operatorOf = static function (string $key) use (&$operator): string {
    return $operator[$key] ?? '';
};
$schedules = new Schedules($ssDb);
$cron = new Cron($ssDb, $ssDir);
$backups = new Backups($ssDb, $ssDir, $ssDir . '/site', settingsFile: SiteAdmin::FILE);
$origins = ['http://127.0.0.1:8770'];
$ssOpen = static function () use ($packages, $ssDir, $ssDb, $format, $operatorOf, $origins, $host, $schedules, $cron, $backups, &$allowed): array|string {
    $screen = SiteAdmin::readScreen($ssDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $ssDir, $ssDir . '/site', 'http://127.0.0.1:8771/', $ssDb, $format, SiteAdmin::merged($operatorOf, $screen), $origins, '', [$host], $schedules, $cron, $backups, onlyBundled: !$allowed);
};
$cookie = null;
$ss = static function (string $method, string $target, mixed $body = null) use ($ssOpen, $accounts, $ssDb, $packages, $ssDir, $origins, $operatorOf, $now, &$cookie, $json, $host, $pw, &$allowed): array {
    $opened = $ssOpen();
    if (is_string($opened)) {
        return [503, $opened];
    }
    $sa = new Standalone($accounts, $opened['api'], $ssDb, $packages, $ssDir . '/site', $origins, null, $now, copySamples: $opened['copySamples'], theme: $opened['theme'], forms: $opened['forms'], viewerScripts: $allowed, siteAdmin: new SiteAdmin($ssDir, $operatorOf, $ssOpen, $ssDb, $packages . '/source', scriptsAllowed: $allowed), plugins: $opened['plugins']);
    if ($cookie === null) {
        [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => 'admin', 'password' => $pw['admin']]), ['host' => $host] + $json);
        preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
        $cookie = $m[1] ?? '';
    }
    $h = ['host' => $host, 'cookie' => 'wge-session=' . $cookie] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770'] : []);
    [$status, , $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $h);
    return [$status, json_decode($out, true) ?? $out];
};
$ssRead = static fn (string $path): string => (string) @file_get_contents($ssDir . '/site/' . $path);
$siteJson = static fn (): ?array => is_file($ssDir . '/site.json') ? json_decode((string) file_get_contents($ssDir . '/site.json'), true) : null;
$hashNow = static fn (): ?string => is_file($ssDir . '/site.json') ? hash_file('sha256', $ssDir . '/site.json') : null;

[$status, $body] = $ss('GET', '/api/settings');
check($status === 200 && $body['analyticsAllowed'] === false && $body['settings']['tagManager'] === '' && count($body['settings']) === 12, 'the settings say it (empty), and that Google\'s scripts may not run here (the site shares the editor\'s origin): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'tagManager' => $id], 'expectedHash' => null]);
check($status === 422 && $body['reason'] === 'site-settings' && $body['key'] === 'tagManager' && $body['message'] === Words::in('ja')->t(SiteAdmin::TAG_MANAGER_REFUSED) && $siteJson() === null, 'where the site shares the editor\'s origin, it is refused, saying why, and nothing is written');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'tagManager' => 'G-T1ABC2DE3F'], 'expectedHash' => null]);
check($status === 422 && $body['key'] === 'tagManager' && !str_contains($body['message'], 'analytics') && $siteJson() === null, 'an ID not of its form is refused (before where it may run), the key named');
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶'], 'expectedHash' => null]);
$ss('POST', '/api/pages/top/load', ['initialSource' => "<Text>合成の喫茶</Text>\n"]);
$ss('POST', '/api/pages/top/publish', ['revision' => 0]);
$ss('POST', '/api/pages/menu/load', ['initialSource' => $menu, 'meta' => ['title' => 'メニュー', 'path' => 'menu.html']]);
$ss('POST', '/api/pages/menu/publish', ['revision' => 0]);
[$status2] = $ss('POST', '/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
check($status === 200 && $status2 === 200 && str_contains($ssRead('menu.html'), 'script-src http://127.0.0.1:8771/_wge/plugins/; ') && !str_contains($ssRead('index.html'), 'googletagmanager'), 'the site with a menu, no container');

// Where the site's own scripts may run (on an origin of its own, or the operator said so).
$allowed = true;
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'analytics' => $gaId, 'tagManager' => $id], 'expectedHash' => $hashNow()]);
check($status === 422 && $body['key'] === 'tagManager' && str_contains($body['message'], 'settings.analytics') && $siteJson() === ['name' => '合成の喫茶'], 'both in one save: refused, the key Tag Manager\'s, nothing written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'analytics' => $gaId], 'expectedHash' => $hashNow()]);
check($status === 200 && str_contains($ssRead('index.html'), 'gtag/js?id=' . $gaId) && is_file($ssDir . '/site/_wge/analytics.js'), 'Google Analytics first');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'analytics' => $gaId, 'tagManager' => $id], 'expectedHash' => $hashNow()]);
check($status === 422 && $body['key'] === 'tagManager' && $siteJson()['analytics'] === $gaId && !array_key_exists('tagManager', $siteJson()), 'Tag Manager beside the measurement ID kept is refused; the measurement ID stays');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'analytics' => '', 'tagManager' => $id], 'expectedHash' => $hashNow()]);
check($status === 200 && $body['analyticsAllowed'] === true && $body['rewrote'] >= 2 && $siteJson() === ['name' => '合成の喫茶', 'tagManager' => $id], 'changed over in one save: saved and every published page written again: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(str_contains($ssRead('index.html'), $lines($id, '')) && str_contains($ssRead('menu.html'), 'script-src http://127.0.0.1:8771/_wge/plugins/ http://127.0.0.1:8771/_wge/tag-manager.js https://www.googletagmanager.com; ') && $ssRead('_wge/tag-manager.js') === Site::tagManagerScript() && !is_file($ssDir . '/site/_wge/analytics.js') && !str_contains($ssRead('index.html'), 'gtag/js'), 'the pages load the container; the menu\'s policy lets in its file and Google\'s tag; Google Analytics\' file is gone');

// The same site later shares the editor's origin: what was saved is held, not written.
$allowed = false;
[, $body] = $ss('GET', '/api/settings');
check($body['analyticsAllowed'] === false && $body['settings']['tagManager'] === $id, 'held: the setting is still said, with that Google\'s scripts may not run here');
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶 改', 'tagManager' => $id], 'expectedHash' => $body['hash']]);
check($status === 200 && $siteJson()['tagManager'] === $id && !str_contains($ssRead('index.html'), 'googletagmanager') && !str_contains($ssRead('menu.html'), 'googletagmanager') && !is_file($ssDir . '/site/_wge/tag-manager.js') && str_contains($ssRead('index.html'), '合成の喫茶 改'), 'the rest is saved with the value held as it was; the pages written again without the container, its file taken away');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶 改', 'tagManager' => $other], 'expectedHash' => $hashNow()]);
check($status === 422 && $body['key'] === 'tagManager' && $body['message'] === Words::in('ja')->t(SiteAdmin::TAG_MANAGER_REFUSED) && $siteJson()['tagManager'] === $id, 'but another container is not taken');
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶 改', 'tagManager' => ''], 'expectedHash' => $hashNow()]);
check($status === 200 && !array_key_exists('tagManager', $siteJson()), 'and taking it away is');

// What settings.php gives: read only, and never with the screen's measurement ID (or the other way).
$allowed = true;
$operator = ['tagManager' => $id];
[, $body] = $ss('GET', '/api/settings');
check($body['fixed'] === ['tagManager'] && $body['settings']['tagManager'] === $id, 'settings.php\'s container is said read only');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'analytics' => $gaId], 'expectedHash' => $body['hash']]);
check($status === 422 && $body['key'] === 'tagManager' && !array_key_exists('analytics', $siteJson()), 'a measurement ID from the screen beside it is refused');
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶'], 'expectedHash' => $hashNow()]);
check($status === 200 && str_contains($ssRead('index.html'), $lines($id, '')), 'where it may run, settings.php\'s container is written');
$operator = ['analytics' => $gaId];
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'tagManager' => $id], 'expectedHash' => $hashNow()]);
check($status === 422 && $body['key'] === 'tagManager' && !array_key_exists('tagManager', $siteJson()), 'and a container from the screen beside settings.php\'s measurement ID');
$operator = [];

// A blog alone keeps it (any kind of site has it).
$bDir = $tmp . '/screen-blog';
mkdir($bDir . '/site', 0775, true);
$bDb = PageStore::openDatabase('sqlite:' . $bDir . '/wge.sqlite');
$bOpen = static function () use ($packages, $bDir, $bDb, $format, $origins, $host): array|string {
    $screen = SiteAdmin::readScreen($bDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $bDir, $bDir . '/site', 'http://127.0.0.1:8771/', $bDb, $format, SiteAdmin::merged(static fn (string $k): string => '', $screen), $origins, '', [$host], new Schedules($bDb), new Cron($bDb, $bDir), new Backups($bDb, $bDir, $bDir . '/site', settingsFile: SiteAdmin::FILE), onlyBundled: false);
};
$bAdmin = new SiteAdmin($bDir, static fn (string $k): string => '', $bOpen, $bDb, $packages . '/source', scriptsAllowed: true);
[$status, $body] = $bAdmin->handle('POST', 'settings', json_encode(['settings' => ['blogTitle' => '合成の日記', 'tagManager' => $id], 'expectedHash' => null]));
check($status === 200 && $body['kind'] === 'blog' && json_decode((string) file_get_contents($bDir . '/site.json'), true) === ['blogTitle' => '合成の日記', 'tagManager' => $id], 'a blog alone keeps it');
$bOpened = $bOpen();
$bOpened['api']->handle('POST', '/api/pages/20261211-e5f6/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 'x', 'date' => '2026-12-11']]), ['host' => $host] + $json);
$bOpened['api']->handle('POST', '/api/pages/20261211-e5f6/publish', json_encode(['revision' => 0]), ['host' => $host] + $json);
check(str_contains((string) file_get_contents($bDir . '/site/index.html'), $lines($id, '')), 'and its contents page has it once a post is published');
$bOpened = $bAdmin = $bDb = null;

// ------------------------------------------------- part 6: the entry (standalone-entry.php): where the editor is decides

$entryDir = $tmp . '/entry';
mkdir($entryDir . '/site', 0775, true);
$eDb = PageStore::openDatabase('sqlite:' . $entryDir . '/wge.sqlite');
$eApi = new Api($eDb, $entryDir . '/site', $format, $renderer, $now, siteUrl: 'http://127.0.0.1:8771/', site: new Site('合成の入口', $schema));
$eApi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 't', 'path' => 'index.html']]), $json);
$eApi->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
$eApi = $eDb = null;
$runEntry = static function (array $env) use ($entryDir): array {
    $inherited = array_diff_key(getenv(), array_flip(['WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_DIR', 'WGE_SITE_URL', 'WGE_SECOND_FACTOR', 'WGE_SITE_VERIFICATION', 'WGE_SITE_ANALYTICS', 'WGE_SITE_TAG_MANAGER', 'WGE_SAME_ORIGIN_SCRIPTS']));
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/standalone-entry.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $entryDir, 'WGE_SITE_NAME' => '合成の入口', 'WGE_SITE_URL' => 'http://127.0.0.1:8771/'] + $env + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out . $err, (string) @file_get_contents($entryDir . '/site/index.html')];
};
[$code, $said, $html] = $runEntry(['WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_TAG_MANAGER' => $id]);
check($code === 0 && str_contains($html, $lines($id, '')), '--rebuild with the editor on another origin than the site\'s: written: ' . $said);
[$code, $said, $html] = $runEntry(['WGE_SITE_TAG_MANAGER' => $id]);
check($code === 0 && !str_contains($html, 'googletagmanager') && !is_file($entryDir . '/site/_wge/tag-manager.js'), '--rebuild not knowing where the editor is: as if it shared the site\'s origin (the safe side): not written: ' . $said);
[$code, $said, $html] = $runEntry(['WGE_ORIGIN' => 'http://127.0.0.1:8771', 'WGE_SITE_TAG_MANAGER' => $id]);
check($code === 0 && !str_contains($html, 'googletagmanager'), '--rebuild with the editor at the site\'s origin: not written');
[$code, $said, $html] = $runEntry(['WGE_SITE_TAG_MANAGER' => $id, 'WGE_SAME_ORIGIN_SCRIPTS' => '1']);
check($code === 0 && str_contains($html, $lines($id, '')), '--rebuild where the operator allowed the site\'s scripts: written');
[$code, $said] = $runEntry(['WGE_SITE_TAG_MANAGER' => 'G-T1ABC2DE3F']);
check($code === 1 && str_contains($said, 'siteTagManager (WGE_SITE_TAG_MANAGER)'), 'an ID not of its form stops it, naming the setting: ' . trim($said));
[$code, $said] = $runEntry(['WGE_SITE_TAG_MANAGER' => $id, 'WGE_SITE_ANALYTICS' => $gaId, 'WGE_SAME_ORIGIN_SCRIPTS' => '1']);
check($code === 1 && str_contains($said, 'siteTagManager (WGE_SITE_TAG_MANAGER)') && str_contains($said, 'siteAnalytics (WGE_SITE_ANALYTICS)'), 'both stop it, naming both: ' . trim($said));

removeTree($tmp);
$db = $ssDb = $accounts = $api = $forms = null;

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (tag manager): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
