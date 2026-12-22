<?php
// Tests for Search Console's token and Google Analytics (docs/design/analytics.md): checked as the
// site's other settings are (Editions::checkSettings), written in the head of the pages for everyone
// (the token on the site's top page only, Google's tag and the site's file _wge/analytics.js on each),
// let in by the plugins' policy where a page has one, never where the site shares the editor's origin
// and the operator did not allow its scripts (SiteAdmin, standalone-entry.php), and all as before once
// taken away. Usage: php packages/server/test-analytics.php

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
$tmp = sys_get_temp_dir() . '/wge-test-analytics-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

// Search Console's and Google's values as they look (made up: never sent anywhere here).
$token = 'fGBeZPfzbeHfcug7kdVRU0MRGBO8AasaTeK-bk_dH_M';
$id = 'G-T1ABC2DE3F';
$verifyLine = '<meta name="google-site-verification" content="' . $token . '">';
$tagLine = static fn (string $id): string => '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $id . '"></script>';
$fileLine = static function (string $id, string $up): string {
    $bytes = Site::analyticsScript($id);
    return '<script src="' . $up . '_wge/analytics.js?v=' . substr(hash('sha256', $bytes), 0, 16) . '" integrity="sha384-' . base64_encode(hash('sha384', $bytes, true)) . '" defer></script>';
};
$menu = "<Section>\n  <Nav aria-label=\"合成のメニュー\" narrow=\"menu\">\n    <NavLink href=\"/\">トップ</NavLink>\n    <NavLink href=\"/menu.html\">メニュー</NavLink>\n  </Nav>\n</Section>\n";
$contact = "<Section>\n  <Form name=\"inquiry\">\n    <Field type=\"email\" name=\"email\" label=\"メールアドレス\" required=\"true\" />\n    <Submit>送信する</Submit>\n  </Form>\n</Section>\n";

// ------------------------------------------------- part 1: the values, checked as the site's other settings

$checked = static fn (array $s): array|string => Editions::checkSettings(static fn (string $k): string => $s[$k] ?? '', static fn (string $k): string => 'settings.' . $k);
$keyOf = static function (array $s): ?string {
    $key = null;
    Editions::checkSettings(static fn (string $k): string => $s[$k] ?? '', static fn (string $k): string => $k, $key);
    return $key;
};
check(Editions::SETTINGS['verification'] === 'WGE_SITE_VERIFICATION' && Editions::SETTINGS['analytics'] === 'WGE_SITE_ANALYTICS', 'the settings\' keys and the environment\'s names');
check(SiteAdmin::KEYS['verification'] === 'siteVerification' && SiteAdmin::KEYS['analytics'] === 'siteAnalytics', 'and settings.php\'s names');
check($checked([])['google'] === [] && $checked(['name' => '合成'])['google'] === [], 'none: none');
check($checked(['name' => '合成', 'verification' => $token, 'analytics' => $id])['google'] === ['verification' => $token, 'analytics' => $id], 'both, for a site of pages');
check($checked(['blogTitle' => '合成の日記', 'analytics' => $id])['google'] === ['analytics' => $id] && $checked(['verification' => $token])['google'] === ['verification' => $token], 'any kind of site has them (a blog alone, none chosen yet)');
foreach ([substr($token, 0, 42), $token . 'A', '+nxGUDJ4QpAZ5l9Bsjdi102tLVC21AIh5d1Nl23908vVuFHs34=', '<meta name="google-site-verification" content="' . $token . '">', substr($token, 0, 42) . '"', substr($token, 0, 42) . ' '] as $bad) {
    check($keyOf(['verification' => $bad]) === 'verification' && is_string($checked(['verification' => $bad])), 'a token refused: ' . $bad);
}
foreach (['UA-12345-1', 'GTM-ABC1234', 'AW-123456789', 'g-t1abc2de3f', 'G-ABC', 'G-' . str_repeat('A', 21), 'G-ABC"><x', 'G-ABC DEF', $id . "\n"] as $bad) {
    check($keyOf(['name' => '合成', 'analytics' => $bad]) === 'analytics', 'a measurement ID refused: ' . json_encode($bad));
}
check(str_contains((string) $checked(['analytics' => 'UA-1']), 'settings.analytics') && str_contains((string) $checked(['verification' => 'x']), 'settings.verification'), 'the refusal names the setting as the caller does');
// The site's file: Google's own lines, ASCII, and what a page says of it is its hash.
$bytes = Site::analyticsScript($id);
check(str_starts_with($bytes, Site::ANALYTICS_HEADER) && str_contains($bytes, "window.dataLayer = window.dataLayer || [];\nfunction gtag() { dataLayer.push(arguments); }\ngtag('js', new Date());\ngtag('config', '{$id}');\n") && preg_match('/[^\x0a\x20-\x7e]/', $bytes) !== 1, 'the file: Google\'s lines for the ID, ASCII only');
$head = Site::analyticsHead($id, 2);
check($head === ['id' => $id, 'src' => '../../_wge/analytics.js?v=' . substr(hash('sha256', $bytes), 0, 16), 'integrity' => 'sha384-' . base64_encode(hash('sha384', $bytes, true))] && Site::analyticsHead($id, '/fest/')['src'] === '/fest/_wge/analytics.js?v=' . substr(hash('sha256', $bytes), 0, 16), 'what a page says of it: from two folders down, or from the site\'s path');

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
$open = static function (?string $verification, ?string $analytics) use ($db, $siteDir, $format, $renderer, $now, $siteUrl, $editor, $site, $packages, $tmp): array {
    $forms = new Forms($db, $format, $renderer->withFormStyles(static fn (): bool => Forms::anyPublished($db)), $siteDir, $siteUrl, $editor, [$editor], null, $now, analytics: $analytics);
    $plugins = Plugins::open($db, $tmp . '/no-plugins', null, $packages . '/plugins');
    $api = new Api($db, $siteDir, $format, $renderer->withFormStyles(static fn (): bool => Forms::anyPublished($db)), $now, siteUrl: $siteUrl, blog: new Blog('合成の便り', $format, $renderer, $siteUrl . 'blog/'), site: $site, plugins: $plugins, formAction: $forms->actionFor(...), verification: $verification, analytics: $analytics);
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

// Nothing published: written again with Google's values, nothing is written (the kind may still change).
[$api, $forms] = $open($token, $id);
$api->rebuildSite();
check(!file_exists($siteDir . '/_wge') && !in_array('_wge/analytics.js', array_column($ledger(), 'path'), true) && !str_contains($read('blog/index.html'), 'google'), 'with nothing published, writing again with them writes nothing of Google\'s (the blog\'s empty contents page as before, no file, no row of the ledger): ' . json_encode([array_keys(snapshot($siteDir)), $ledger()]));
// (As before, that writes the blog's contents page, its feed and the sitemap: it is left as it was found.)
removeTree($siteDir);
mkdir($siteDir);
$db->exec('DELETE FROM site_files');

// Published without them: the site as before (this is what it must be again once they are taken away).
[$api, $forms] = $open(null, null);
$post('/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
check($publish('top', "<Text>合成のトップ</Text>\n", ['title' => 'トップ', 'path' => 'index.html']), 'the top page');
check($publish('deep', "<Text>合成の奥</Text>\n", ['title' => '奥', 'path' => 'a/b.html']), 'a page one folder down');
check($publish('menu', $menu, ['title' => 'メニュー', 'path' => 'menu.html']), 'a page with a menu that folds (the plugins\' policy)');
check($publish('contact', $contact, ['title' => 'お問い合わせ', 'path' => 'contact.html']), 'a page with a form');
check($publish(Site::NOT_FOUND, "<Text>見つかりません</Text>\n", ['title' => '見つかりません', 'path' => '404.html']), 'the page for addresses not found');
check($publish('20261209-a1b2', "<Text>合成の記事</Text>\n", ['title' => '記事', 'date' => '2026-12-09']), 'a post of the site\'s blog');
$forms->writePages();
$before = snapshot($siteDir);
$ledgerBefore = $ledger();
check(isset($before['index.html'], $before['menu.html'], $before['404.html'], $before['blog/index.html'], $before['blog/20261209-a1b2/index.html'], $before['_wge/forms/sent.html'], $before['_wge/plugins/nav-menu/menu.js']) && !isset($before['_wge/analytics.js']), 'the site without them: its pages, blog, the forms\' pages and the menu\'s script, no file of Google\'s: ' . implode(' ', array_keys($before)));
foreach ($before as $path => $_) {
    if (str_ends_with($path, '.html')) {
        $html = $read($path);
        check(!str_contains($html, 'google') && !str_contains($html, 'analytics'), "{$path} without them says nothing of Google");
    }
}

// With them: every page written again.
[$api, $forms] = $open($token, $id);
$api->rebuildSite();
$forms->writePages();
$file = $read('_wge/analytics.js');
check($file === Site::analyticsScript($id), 'the site\'s file is written with the pages: ' . json_encode($file));
check(in_array(['path' => '_wge/analytics.js', 'page' => ''], $ledger(), true), 'in the ledger, as the plugins\' scripts are (WGE\'s own file)');
$top = $read('index.html');
check(substr_count($top, $verifyLine) === 1 && str_contains($top, "<link rel=\"icon\" href=\"img/icon.png\">\n{$verifyLine}\n"), 'the top page: Search Console\'s token once, after the icon');
check(str_contains($top, "<link rel=\"stylesheet\" href=\"style.css\">\n" . $tagLine($id) . "\n" . $fileLine($id, '') . "\n</head>"), 'the top page: Google\'s tag and the site\'s file last in the head, with its version and hash');
check(!str_contains($top, 'Content-Security-Policy'), 'a page without the plugins\' scripts has no policy (as before)');
$deep = $read('a/b.html');
check(!str_contains($deep, 'google-site-verification') && str_contains($deep, $tagLine($id) . "\n" . $fileLine($id, '../') . "\n</head>"), 'a page one folder down: no token, the file from ../');
$menuPage = $read('menu.html');
$menuJs = (string) file_get_contents($packages . '/plugins/nav-menu/menu.js');
check(str_contains($menuPage, '<meta http-equiv="Content-Security-Policy" content="script-src https://fest.example/fest/_wge/plugins/ https://fest.example/fest/_wge/analytics.js https://www.googletagmanager.com; object-src \'none\'; base-uri \'none\'">'), 'a page with the plugins\' policy lets in the site\'s file and Google\'s tag, nothing else: ' . (preg_match('#<meta http-equiv[^>]*>#', $menuPage, $m) === 1 ? $m[0] : ''));
check(str_contains($menuPage, 'menu.js?v=' . substr(hash('sha256', $menuJs), 0, 16) . '" integrity="sha384-' . base64_encode(hash('sha384', $menuJs, true)) . "\" defer></script>\n" . $tagLine($id) . "\n" . $fileLine($id, '')), 'the menu\'s script first, then Google\'s');
$notFound = $read('404.html');
check(str_contains($notFound, $tagLine($id) . "\n" . $fileLine($id, '/fest/')) && !str_contains($notFound, 'google-site-verification'), 'the page for addresses not found: the file from the site\'s path (it is shown at any address), no token');
$post1 = $read('blog/20261209-a1b2/index.html');
$contents = $read('blog/index.html');
check(str_contains($post1, $fileLine($id, '../../')) && !str_contains($post1, 'google-site-verification'), 'a post of the site\'s blog: the file from two folders down');
check(str_contains($contents, $fileLine($id, '../')) && !str_contains($contents, 'google-site-verification'), 'the blog\'s contents page: from one folder down, no token (not the site\'s top)');
$sent = $read('_wge/forms/sent.html');
check(str_contains($sent, $tagLine($id) . "\n" . $fileLine($id, '../../')) && !str_contains($sent, 'google-site-verification'), 'the page a form answers with: the file from its folder (a message sent is seen as a visit to it)');
foreach (array_keys(snapshot($siteDir)) as $path) {
    if (!str_ends_with($path, '.html')) {
        continue;
    }
    $html = $read($path);
    // The structured data (rendering.md §5.1) is data, not a script that runs.
    $inline = array_filter(scriptsIn($html), static fn (string $tag): bool => !str_contains($tag, ' src="') && $tag !== '<script type="application/ld+json">');
    check($inline === [] && substr_count($html, 'googletagmanager.com/gtag/js') === 1 && substr_count($html, 'google-site-verification') === ($path === 'index.html' ? 1 : 0), "{$path}: Google's tag once, no script written in the page, the token on the top page only");
}
check(!str_contains($read('sitemap.xml'), 'analytics') && !str_contains($read('sitemap.xml'), '_wge'), 'the site\'s file is not in the sitemap');

// Another ID: the file and every page follow it.
[$api, $forms] = $open($token, 'G-OTHER12345');
$api->rebuildSite();
$forms->writePages();
check($read('_wge/analytics.js') === Site::analyticsScript('G-OTHER12345') && str_contains($read('a/b.html'), $fileLine('G-OTHER12345', '../')) && str_contains($read('_wge/forms/sent.html'), $fileLine('G-OTHER12345', '../../')), 'another ID: the file and the pages\' hashes follow it');
$left = array_filter(array_keys(snapshot($siteDir)), static fn (string $p): bool => str_contains((string) file_get_contents($siteDir . '/' . $p), $id));
check($left === [], 'the ID before is nowhere: ' . implode(' ', $left));

// The token alone.
[$api, $forms] = $open($token, null);
$api->rebuildSite();
$forms->writePages();
check(str_contains($read('index.html'), $verifyLine) && !str_contains($read('index.html'), 'googletagmanager') && !is_file($siteDir . '/_wge/analytics.js') && !in_array('_wge/analytics.js', array_column($ledger(), 'path'), true), 'the token alone: on the top page; Google Analytics taken away, its file and its row with it');

// Taken away: the site as it was before, byte for byte, and its ledger.
[$api, $forms] = $open(null, null);
$api->rebuildSite();
$forms->writePages();
check(snapshot($siteDir) === $before, 'both taken away: every file of the site is as before, byte for byte: ' . json_encode(array_keys(array_diff_assoc(snapshot($siteDir), $before) + array_diff_assoc($before, snapshot($siteDir)))));
check($ledger() === $ledgerBefore, 'and the ledger is as before');

// A file of Google Analytics' that WGE did not write: not written over, and no page loads it.
file_put_contents($siteDir . '/_wge/analytics.js', "// the operator's own\n");
[$api, $forms] = $open($token, $id);
$api->rebuildSite();
check($read('_wge/analytics.js') === "// the operator's own\n" && !str_contains($read('a/b.html'), 'googletagmanager') && str_contains($read('index.html'), $verifyLine), 'an operator\'s own file there: left as it is, no page loads Google\'s tag (the token is still written)');
[$api, $forms] = $open(null, null);
$api->rebuildSite();
check($read('_wge/analytics.js') === "// the operator's own\n", 'and taking them away does not take it away');
unlink($siteDir . '/_wge/analytics.js');

// Publishing a page writes the file with it (a request that writes one page).
[$api, $forms] = $open(null, $id);
[, $state] = $post('/api/pages/deep/load', ['initialSource' => '']);
[, $saved] = $post('/api/pages/deep/draft', ['source' => "<Text>合成の奥 2</Text>\n", 'baseRevision' => $state['draft']['revision']]);
[$status] = $post('/api/pages/deep/publish', ['revision' => $saved['draft']['revision']]);
check($status === 200 && $read('_wge/analytics.js') === Site::analyticsScript($id) && str_contains($read('a/b.html'), $fileLine($id, '../')), 'a page published writes the site\'s file with it');
[$api, $forms] = $open(null, null);
$api->rebuildSite();
check(!is_file($siteDir . '/_wge/analytics.js'), 'and the next rebuild without it takes it away');

// ------------------------------------------------- part 3: editions behind a front (editions.md §5.1)

$edDir = $tmp . '/edition';
mkdir($edDir);
$edDb = PageStore::openDatabase('sqlite::memory:');
$edition = static fn (bool $noindex, bool $past): Api => new Api($edDb, $edDir, $format, $renderer, $now, siteUrl: 'https://fest.example/2026/', site: new Site('合成の祭', $schema), noindex: $noindex, past: $past, verification: $token, analytics: $id);
$edApi = $edition(false, false);
$edApi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 't', 'path' => 'index.html']]), $json);
$edApi->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check(str_contains((string) file_get_contents($edDir . '/index.html'), $verifyLine) && is_file($edDir . '/_wge/analytics.js'), 'a live edition shown to everyone: both');
$edition(true, false)->rebuildSite();
$edTop = (string) file_get_contents($edDir . '/index.html');
check(!str_contains($edTop, 'google') && !str_contains($edTop, 'analytics') && !is_file($edDir . '/_wge/analytics.js') && str_contains($edTop, 'noindex'), 'an edition not for everyone (being prepared, searched away from, private): neither, and the file taken away');
$edition(false, true)->rebuildSite();
$edTop = (string) file_get_contents($edDir . '/index.html');
check(!str_contains($edTop, 'google-site-verification') && str_contains($edTop, $fileLine($id, '')), 'a past edition, in a folder of the site: Google Analytics, but not the token (its index is not the site\'s top)');
$edApi = $edDb = null;

// ------------------------------------------------- part 4: a blog alone, and a site of no kind yet

$blogDir = $tmp . '/blog';
mkdir($blogDir);
$blogDb = PageStore::openDatabase('sqlite::memory:');
$blogApi = static fn (?string $analytics): Api => new Api($blogDb, $blogDir, $format, $renderer, $now, siteUrl: 'https://diary.example/', blog: new Blog('合成の日記', $format, $renderer, 'https://diary.example/'), verification: $token, analytics: $analytics);
$b = $blogApi($id);
$b->handle('POST', '/api/pages/20261209-c3d4/load', json_encode(['initialSource' => "<Text>合成の日記</Text>\n", 'meta' => ['title' => '日記', 'date' => '2026-12-09']]), $json);
$b->handle('POST', '/api/pages/20261209-c3d4/publish', json_encode(['revision' => 0]), $json);
$blogTop = (string) file_get_contents($blogDir . '/index.html');
check(str_contains($blogTop, $verifyLine) && str_contains($blogTop, $fileLine($id, '')), 'a blog alone: its contents page is the site\'s top, with both');
check(str_contains((string) file_get_contents($blogDir . '/20261209-c3d4/index.html'), $fileLine($id, '../')) && !str_contains((string) file_get_contents($blogDir . '/20261209-c3d4/index.html'), 'google-site-verification'), 'its post: the file from one folder down');
check((string) file_get_contents($blogDir . '/_wge/analytics.js') === Site::analyticsScript($id) && $blogDb->query('SELECT COUNT(*) FROM site_files')->fetchColumn() === 0, 'its file is written as its style.css is, with no ledger (a blog keeps none)');
$blogApi(null)->rebuildSite();
check(!file_exists($blogDir . '/_wge') && !str_contains((string) file_get_contents($blogDir . '/20261209-c3d4/index.html'), 'googletagmanager'), 'taken away: the file and its folder go');
mkdir($blogDir . '/_wge');
file_put_contents($blogDir . '/_wge/analytics.js', "// someone's\n");
$blogApi($id)->rebuildSite();
check((string) file_get_contents($blogDir . '/_wge/analytics.js') === "// someone's\n" && !str_contains((string) file_get_contents($blogDir . '/index.html'), 'googletagmanager'), 'a file WGE did not write (it does not start with its line) is not written over, and not loaded');
$blogApi(null)->rebuildSite();
check((string) file_get_contents($blogDir . '/_wge/analytics.js') === "// someone's\n", 'nor taken away');
$b = $blogDb = null;

$plainDir = $tmp . '/plain';
mkdir($plainDir);
$plain = new Api(PageStore::openDatabase('sqlite::memory:'), $plainDir, $format, $renderer, $now, verification: $token, analytics: $id);
$plain->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n"]), $json);
$plain->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check(str_contains((string) file_get_contents($plainDir . '/index.html'), $verifyLine) && is_file($plainDir . '/_wge/analytics.js'), 'a site of no kind: its one page is the top, with both');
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

[$status, $body] = $ss('GET', '/api/settings');
check($status === 200 && $body['analyticsAllowed'] === false && $body['settings']['verification'] === '' && $body['settings']['analytics'] === '' && count($body['settings']) === 12, 'the settings say both (empty), and that Google Analytics may not be on here (the site shares the editor\'s origin): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'analytics' => $id], 'expectedHash' => null]);
check($status === 422 && $body['reason'] === 'site-settings' && $body['key'] === 'analytics' && $body['message'] === Words::in('ja')->t(SiteAdmin::ANALYTICS_REFUSED) && $siteJson() === null, 'where the site shares the editor\'s origin, Google Analytics is refused, saying why, and nothing is written');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'verification' => 'not-a-token'], 'expectedHash' => null]);
check($status === 422 && $body['key'] === 'verification' && $siteJson() === null, 'a token not of its form is refused, the key named');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'verification' => $token], 'expectedHash' => null]);
check($status === 200 && $siteJson() === ['name' => '合成の喫茶', 'verification' => $token] && $body['rewrote'] === 0, 'the token is no script: it is saved here (nothing published yet: nothing written)');
$ss('POST', '/api/pages/top/load', ['initialSource' => "<Text>合成の喫茶</Text>\n"]);
$ss('POST', '/api/pages/top/publish', ['revision' => 0]);
$ss('POST', '/api/pages/menu/load', ['initialSource' => $menu, 'meta' => ['title' => 'メニュー', 'path' => 'menu.html']]);
$ss('POST', '/api/pages/menu/publish', ['revision' => 0]);
[$status] = $ss('POST', '/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
check($status === 200 && str_contains($ssRead('index.html'), $verifyLine) && str_contains($ssRead('menu.html'), 'script-src http://127.0.0.1:8771/_wge/plugins/; '), 'the top page has the token; the menu (WGE\'s own plugin) runs with its policy');

// Where the site's own scripts may run (on an origin of its own, or the operator said so).
$allowed = true;
[, $body] = $ss('GET', '/api/settings');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'verification' => $token, 'analytics' => $id], 'expectedHash' => $body['hash']]);
check($status === 200 && $body['analyticsAllowed'] === true && $body['rewrote'] >= 2 && $siteJson() === ['name' => '合成の喫茶', 'verification' => $token, 'analytics' => $id], 'there, it is saved and every published page written again: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(str_contains($ssRead('index.html'), $fileLine($id, '')) && str_contains($ssRead('menu.html'), 'script-src http://127.0.0.1:8771/_wge/plugins/ http://127.0.0.1:8771/_wge/analytics.js https://www.googletagmanager.com; ') && $ssRead('_wge/analytics.js') === Site::analyticsScript($id), 'the pages load it; the menu\'s policy lets the site\'s file and Google\'s tag in');

// The same site later shares the editor's origin: what was saved is held, not written.
$allowed = false;
[, $body] = $ss('GET', '/api/settings');
check($body['analyticsAllowed'] === false && $body['settings']['analytics'] === $id, 'held: the setting is still said, with that it may not be on here');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶 改', 'verification' => $token, 'analytics' => $id], 'expectedHash' => $body['hash']]);
check($status === 200 && $siteJson()['analytics'] === $id && !str_contains($ssRead('index.html'), 'googletagmanager') && !str_contains($ssRead('menu.html'), 'googletagmanager') && !is_file($ssDir . '/site/_wge/analytics.js') && str_contains($ssRead('index.html'), '合成の喫茶 改'), 'the rest is saved with the value held as it was; the pages written again without Google\'s tag, its file taken away');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶 改', 'verification' => $token, 'analytics' => 'G-OTHER12345'], 'expectedHash' => $siteJson() === null ? null : hash_file('sha256', $ssDir . '/site.json')]);
check($status === 422 && $body['key'] === 'analytics' && $siteJson()['analytics'] === $id, 'but another ID is not taken');
[$status, $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶 改', 'verification' => $token, 'analytics' => ''], 'expectedHash' => hash_file('sha256', $ssDir . '/site.json')]);
check($status === 200 && !array_key_exists('analytics', $siteJson()), 'and taking it away is');

// What settings.php gives, where the site shares the editor's origin: read only, and held.
$operator = ['analytics' => $id];
[, $body] = $ss('GET', '/api/settings');
check($body['fixed'] === ['analytics'] && $body['settings']['analytics'] === $id && $body['analyticsAllowed'] === false, 'settings.php\'s ID is said read only');
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'verification' => $token, 'analytics' => $id], 'expectedHash' => $body['hash']]);
check($status === 200 && !str_contains($ssRead('index.html'), 'googletagmanager') && !array_key_exists('analytics', $siteJson()), 'and not written where the site shares the editor\'s origin (the operator allows the site\'s scripts with sameOriginScripts)');
$allowed = true;
[, $body] = $ss('GET', '/api/settings');
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'verification' => ''], 'expectedHash' => $body['hash']]);
check($status === 200 && str_contains($ssRead('index.html'), $fileLine($id, '')) && !str_contains($ssRead('index.html'), 'google-site-verification'), 'where it may run, settings.php\'s ID is written; the token taken away from the screen goes');
$operator = [];

// A blog alone keeps them (any kind of site has them).
$bDir = $tmp . '/screen-blog';
mkdir($bDir . '/site', 0775, true);
$bDb = PageStore::openDatabase('sqlite:' . $bDir . '/wge.sqlite');
$bAccounts = new Accounts($bDb, $now, hashOptions: ['cost' => 4]);
$bAccounts->addUser('admin', 'admin', $pw['admin']);
$bOpen = static function () use ($packages, $bDir, $bDb, $format, $origins, $host): array|string {
    $screen = SiteAdmin::readScreen($bDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $bDir, $bDir . '/site', 'http://127.0.0.1:8771/', $bDb, $format, SiteAdmin::merged(static fn (string $k): string => '', $screen), $origins, '', [$host], new Schedules($bDb), new Cron($bDb, $bDir), new Backups($bDb, $bDir, $bDir . '/site', settingsFile: SiteAdmin::FILE), onlyBundled: false);
};
$bAdmin = new SiteAdmin($bDir, static fn (string $k): string => '', $bOpen, $bDb, $packages . '/source', scriptsAllowed: true);
[$status, $body] = $bAdmin->handle('POST', 'settings', json_encode(['settings' => ['blogTitle' => '合成の日記', 'verification' => $token, 'analytics' => $id], 'expectedHash' => null]));
check($status === 200 && $body['kind'] === 'blog' && json_decode((string) file_get_contents($bDir . '/site.json'), true) === ['blogTitle' => '合成の日記', 'verification' => $token, 'analytics' => $id], 'a blog alone keeps both');
$bOpened = $bOpen();
$bOpened['api']->handle('POST', '/api/pages/20261209-e5f6/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 'x', 'date' => '2026-12-09']]), ['host' => $host] + $json);
$bOpened['api']->handle('POST', '/api/pages/20261209-e5f6/publish', json_encode(['revision' => 0]), ['host' => $host] + $json);
check(str_contains((string) file_get_contents($bDir . '/site/index.html'), $verifyLine) && str_contains((string) file_get_contents($bDir . '/site/index.html'), $fileLine($id, '')), 'and its contents page has them once a post is published');
$bOpened = $bAdmin = $bDb = $bAccounts = null;

// ------------------------------------------------- part 6: the entry (standalone-entry.php): where the editor is decides

$entryDir = $tmp . '/entry';
mkdir($entryDir . '/site', 0775, true);
$eDb = PageStore::openDatabase('sqlite:' . $entryDir . '/wge.sqlite');
$eApi = new Api($eDb, $entryDir . '/site', $format, $renderer, $now, siteUrl: 'http://127.0.0.1:8771/', site: new Site('合成の入口', $schema));
$eApi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 't', 'path' => 'index.html']]), $json);
$eApi->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
$eApi = $eDb = null;
$runEntry = static function (array $env) use ($entryDir, $token): array {
    $inherited = array_diff_key(getenv(), array_flip(['WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_DIR', 'WGE_SITE_URL', 'WGE_SECOND_FACTOR', 'WGE_SITE_VERIFICATION', 'WGE_SITE_ANALYTICS', 'WGE_SAME_ORIGIN_SCRIPTS']));
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/standalone-entry.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $entryDir, 'WGE_SITE_NAME' => '合成の入口', 'WGE_SITE_URL' => 'http://127.0.0.1:8771/', 'WGE_SITE_VERIFICATION' => $token] + $env + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out . $err, (string) @file_get_contents($entryDir . '/site/index.html')];
};
[$code, $said, $html] = $runEntry(['WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_ANALYTICS' => $id]);
check($code === 0 && str_contains($html, $fileLine($id, '')) && str_contains($html, $verifyLine), '--rebuild with the editor on another origin than the site\'s: written: ' . $said);
// It notes that this version wrote every page, so cron does not write them again (site.md §3.3).
$noted = json_decode((string) @file_get_contents($entryDir . '/rewrite.json'), true);
check(is_array($noted) && preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', (string) ($noted['writtenBy'] ?? '')) === 1 && array_key_exists('queue', $noted) && $noted['queue'] === null, '--rebuild notes the version that wrote every page, nothing left: ' . json_encode($noted));
[$code, $said, $html] = $runEntry(['WGE_SITE_ANALYTICS' => $id]);
check($code === 0 && !str_contains($html, 'googletagmanager') && str_contains($html, $verifyLine) && !is_file($entryDir . '/site/_wge/analytics.js'), '--rebuild not knowing where the editor is: as if it shared the site\'s origin (the safe side): not written, the token is: ' . $said);
[$code, $said, $html] = $runEntry(['WGE_ORIGIN' => 'http://127.0.0.1:8771', 'WGE_SITE_ANALYTICS' => $id]);
check($code === 0 && !str_contains($html, 'googletagmanager'), '--rebuild with the editor at the site\'s origin: not written');
[$code, $said, $html] = $runEntry(['WGE_SITE_ANALYTICS' => $id, 'WGE_SAME_ORIGIN_SCRIPTS' => '1']);
check($code === 0 && str_contains($html, $fileLine($id, '')), '--rebuild where the operator allowed the site\'s scripts: written');
[$code, $said] = $runEntry(['WGE_SITE_ANALYTICS' => 'UA-12345-1']);
check($code === 1 && str_contains($said, 'siteAnalytics (WGE_SITE_ANALYTICS)'), 'an ID not of its form stops it, naming the setting: ' . trim($said));
// A page's file that cannot be written whole (here a folder in its place; the folder full alike): said,
// it fails, and every page is left to write again (not noted as written by this version).
unlink($entryDir . '/site/index.html');
mkdir($entryDir . '/site/index.html/in', 0775, true);
[$code, $said] = $runEntry([]);
$noted = json_decode((string) @file_get_contents($entryDir . '/rewrite.json'), true);
check($code === 1 && str_contains($said, 'could not write ') && str_contains($said, 'index.html') && is_dir($entryDir . '/site/index.html/in') && ($noted['queue']['why'] ?? null) === 'update',
    '--rebuild that cannot write a page: it says which and fails, the pages left to write again: ' . trim($said) . ' ' . json_encode($noted['queue']['left'] ?? null));

// ------------------------------------------------- part 7: the deepest pages, a category's after its first (rendering.md §7.9)

// A site with its blog, Google Analytics and a menu that folds in its header; eleven posts in a category: the
// category's second page is five folders down (blog/category/<name>/page/2/), the deepest WGE writes. It was not
// written while the renderer took four folders up at most to Google's file and a plugin's script (both kept it
// as it was: the menu's script and Analytics were missing there).
$dpDir = $tmp . '/deepest';
mkdir($dpDir, 0775, true);
$dpDb = PageStore::openDatabase('sqlite:' . $tmp . '/deepest.sqlite');
$dpPlugins = Plugins::open($dpDb, $tmp . '/no-plugins', null, $packages . '/plugins');
$dp = new Api($dpDb, $dpDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', blog: new Blog('合成の便り', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), plugins: $dpPlugins, analytics: $id);
$dpp = static fn (string $path, array $body = []): array => $dp->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$dpp('/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
$dpp('/api/pages/part-header/load', ['initialSource' => $menu]);
$dpp('/api/pages/part-header/publish', ['revision' => 0]);
$dpp('/api/pages/top/load', ['initialSource' => "<Text>合成のトップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$dpp('/api/pages/top/publish', ['revision' => 0]);
[, $dpCat] = $dpp('/api/terms', ['kind' => 'category', 'name' => 'お知らせ']);
for ($i = 1; $i <= 11; $i++) {
    $pid = sprintf('20261201-dp%02d', $i);
    $dpp("/api/pages/{$pid}/load", ['initialSource' => "<Text>記事 {$i}</Text>\n", 'meta' => ['title' => "記事 {$i}", 'date' => sprintf('2026-12-%02d', $i)]]);
    $dpp("/api/pages/{$pid}/publish", ['revision' => 0]);
    $dpp("/api/pages/{$pid}/terms", ['categories' => [$dpCat['term']['id']], 'tags' => []]);
}
$dpRead = static fn (string $path): string => (string) @file_get_contents($dpDir . '/' . $path);
$dpDeep = $dpRead('blog/category/' . $dpCat['term']['slug'] . '/page/2/index.html');
check(str_contains($dpDeep, '<script src="../../../../../_wge/analytics.js?v=') && str_contains($dpDeep, '<script src="../../../../../_wge/plugins/nav-menu/menu.js?v=') && str_contains($dpDeep, '記事 1'),
    'a category\'s second page, five folders down: Google\'s file and the menu\'s script from there, its posts listed: ' . substr($dpDeep, 0, 900));
check(str_contains($dpRead('blog/page/2/index.html'), '<script src="../../../_wge/analytics.js?v=') && str_contains($dpRead('blog/category/' . $dpCat['term']['slug'] . '/index.html'), '<script src="../../../_wge/plugins/nav-menu/menu.js?v='), 'the contents\' second page and the category\'s first, three folders down, as before');
$dp = $dpDb = $dpPlugins = null;

removeTree($tmp);
$db = $ssDb = $accounts = $api = $forms = null;

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (analytics): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
