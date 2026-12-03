<?php
// Entry for running the editor behind a trusted front (Front.php, docs/design/server.md §6), with
// PHP's built-in server:
//   php -S 0.0.0.0:8080 packages/server/trusted-front.php
// Settings, by environment:
//   WGE_SVC_KEY_FILE  the key shared with the front (hex or base64 of 32 random bytes or more)
//   WGE_SVC_CLIENT    the client ID the front signs with
//   WGE_DATA          folder for wge.sqlite and audit.jsonl (default: packages/server/data)
//   WGE_SITE_DIR      folder the published pages are written to (default: WGE_DATA/site)
//   WGE_SITE_URL      where the published site is seen (http:// or https://), for "サイトを見る"
//   WGE_BLOG_TITLE    when set, the site is a blog with this name: its contents page and feed
//                     are made from the published posts (docs/design/blog.md)
//   WGE_SITE_NAME     when set, the site is pages written where their paths say, with a header and
//                     footer shared by them all (docs/design/site.md). With WGE_BLOG_TITLE too, the
//                     blog is the site's blog/ (site.md §9)
//   WGE_SITE_LANGS    with WGE_SITE_NAME, the site's languages, the main one first: ja,en or en,ja
//                     (pages in two languages, docs/design/i18n.md)
//   WGE_SITE_NAME_EN, WGE_SITE_NAME_JA  with WGE_SITE_LANGS, the site's name in a language other
//                     than the main one, for its pages in that language (i18n.md §1)
//   WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE  with WGE_SITE_NAME, the site's icon and share
//                     picture (/img/x.png or an http(s) address), and "article" to give pages other
//                     than a folder's index og:type article (docs/design/site.md §10)
// A site's plugins go in WGE_DATA/plugins/<id>/ (docs/design/plugins.md); each does nothing until
// an admin turns it on.
// A theme of the site's own goes in WGE_DATA/theme.json (docs/design/rendering.md §4); without
// it the default theme is used. The fonts admins choose on the screen are kept in the database and
// laid over it (docs/design/design.md). After a new theme or a new version of WGE, write the published
// pages again with the same settings: php packages/server/trusted-front.php --rebuild
// Cron runs php packages/server/trusted-front.php --cron every five minutes, with the same settings
// (docs/design/operations.md). WGE_TIME_ZONE is the site's time zone for it (default Asia/Tokyo);
// it takes a backup a day in WGE_DATA/backups/ unless WGE_BACKUPS=0.
// Without a usable key and client ID nothing is served: it never falls back to router.php's
// open behaviour.

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/SvcAuth.php';
require __DIR__ . '/Front.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';

use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Design;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\DataError;
use WebGenEngine\Server\Front;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\SvcAuth;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

header_remove('X-Powered-By');

$rebuild = PHP_SAPI === 'cli' && in_array('--rebuild', $argv ?? [], true);
$cronRun = PHP_SAPI === 'cli' && in_array('--cron', $argv ?? [], true);
$refuse = static function (string $why) use ($rebuild, $cronRun): bool {
    if ($rebuild || $cronRun) {
        fwrite(STDERR, 'wge: ' . $why . "\n");
        exit(1);
    }
    error_log('wge: ' . $why . '; nothing is served');
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "not configured\n";
    return true;
};

$keyFile = (string) getenv('WGE_SVC_KEY_FILE');
$client = (string) getenv('WGE_SVC_CLIENT');
$key = $keyFile !== '' && is_file($keyFile) && is_readable($keyFile) && filesize($keyFile) <= 4096
    ? SvcAuth::parseKey((string) file_get_contents($keyFile))
    : null;
if ($key === null || preg_match('/^[\x21-\x7e]{1,64}$/D', $client) !== 1) {
    return $refuse('WGE_SVC_KEY_FILE (32 random bytes or more) and WGE_SVC_CLIENT are needed');
}
$siteUrl = getenv('WGE_SITE_URL') ?: null;
if ($siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) !== 1) {
    return $refuse('WGE_SITE_URL must be an http:// or https:// address');
}

$packages = dirname(__DIR__);
$data = getenv('WGE_DATA') ?: __DIR__ . '/data';
$site = getenv('WGE_SITE_DIR') ?: $data . '/site';
if (!is_dir($data)) {
    mkdir($data, 0775, true);
}
$db = PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite');
// The built-in server may run several workers (PHP_CLI_SERVER_WORKERS); they wait for each other's writes.
$db->exec('PRAGMA busy_timeout = 5000');

$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$theme = null;
if (is_file($data . '/theme.json')) {
    $theme = json_decode((string) file_get_contents($data . '/theme.json'), true);
    if (!is_array($theme)) {
        return $refuse('theme.json is not a JSON object');
    }
}
try {
    $renderer = Renderer::fromFiles($packages . '/source', $theme);
} catch (RenderError $e) {
    return $refuse('theme.json: ' . $e->getMessage());
}
// The fonts admins chose on the screen, over the theme (design.md): each page is written with the
// theme they make when it is written, so publishing a design writes every page with it at once.
$design = Design::open($db, $packages . '/source', $theme);
$renderer = $renderer->withTheme($design->theme(...));
$blogTitle = trim((string) getenv('WGE_BLOG_TITLE'));
if ($blogTitle !== '' && (mb_strlen($blogTitle) > 120 || preg_match('/[\x00-\x1f\x7f]/', $blogTitle) === 1)) {
    return $refuse('WGE_BLOG_TITLE must be one line of 120 characters or fewer');
}
$siteName = trim((string) getenv('WGE_SITE_NAME'));
if ($siteName !== '' && !Site::validName($siteName)) {
    return $refuse('WGE_SITE_NAME must be one line of 120 characters or fewer');
}
// With both, the blog is the site's blog/ (site.md §9): WGE_SITE_URL is the site's, and the blog's is under it.
$blogUrl = $siteName !== '' && $siteUrl !== null ? rtrim($siteUrl, '/') . '/blog/' : $siteUrl;
$blog = $blogTitle === '' ? null : new Blog($blogTitle, $format, $renderer, $blogUrl);
// Pages in two languages (i18n.md §1): a site's only; anything but ja and en is refused.
$siteLangs = $siteName === '' ? '' : trim((string) getenv('WGE_SITE_LANGS'));
$langs = $siteLangs === '' ? null : Site::parseLangs($siteLangs);
if ($siteLangs !== '' && $langs === null) {
    return $refuse('WGE_SITE_LANGS must be ja,en or en,ja (the main language first)');
}
// The site's name in its other languages (i18n.md §1): WGE_SITE_NAME_EN and the like.
$names = Site::parseNames($langs, static fn (string $lang): string => (string) getenv('WGE_SITE_NAME_' . strtoupper($lang)));
if (is_string($names)) {
    return $refuse('WGE_SITE_NAME_EN, WGE_SITE_NAME_JA: ' . $names);
}
// The site's icon, share picture and pages' type (site.md §10): a site's only.
$share = $siteName === '' ? [] : Site::parseShare(trim((string) getenv('WGE_SITE_ICON')), trim((string) getenv('WGE_SITE_IMAGE')), trim((string) getenv('WGE_SITE_PAGE_TYPE')));
if (is_string($share)) {
    return $refuse('WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE: ' . $share);
}
$sitePages = $siteName === '' ? null : new Site($siteName, json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR), $langs, $share, $names);
// A site's data types (data.md §2): refused as a wrong theme is, so nothing half-declared is served.
$types = null;
$declared = null;
if ($sitePages !== null && is_file($data . '/types.json')) {
    try {
        $declared = json_decode((string) file_get_contents($data . '/types.json'), true, 64, JSON_THROW_ON_ERROR);
        $types = Data::fromDeclaration($declared);
    } catch (\JsonException) {
        return $refuse('types.json is not JSON');
    } catch (DataError $e) {
        return $refuse('types.json: ' . $e->getMessage());
    }
}
// The plugins (plugins.md): a plugin that cannot be read is listed with why and never turns on,
// and the site is served as without it. Its types join those of types.json only once it is on.
$plugins = $sitePages !== null && is_dir($data . '/plugins') ? Plugins::open($db, $data . '/plugins', $declared) : null;
if ($plugins !== null) {
    $types = $plugins->resolve()['data'];
}
// Publishing at a set time and cron (docs/design/operations.md). The front relays their ways to
// whom it lets (operations.md §7); cron runs this file with --cron.
$timeZone = trim((string) getenv('WGE_TIME_ZONE')) ?: Schedules::DEFAULT_TIME_ZONE;
if (!Schedules::validTimeZone($timeZone)) {
    return $refuse('WGE_TIME_ZONE must be a time zone PHP knows, such as Asia/Tokyo');
}
$cron = new Cron($db, $data, command: PHP_SAPI === 'cli' ? [] : Cron::command(PHP_BINARY, PHP_BINDIR, PHP_VERSION, __FILE__, true));
// The backups in WGE_DATA/backups/ (operations.md §3); WGE_BACKUPS=0 stops the daily ones.
$backups = new Backups($db, $data, $site, $timeZone, daily: !in_array(strtolower(trim((string) getenv('WGE_BACKUPS'))), ['0', 'off', 'false', 'no'], true));
// Nothing takes what a contact form sends here (forms.md §8): a source with a form is neither saved
// nor published, and the pages published with one before are written as forms that cannot send.
$api = new Api($db, $site, $format, $renderer, siteUrl: $siteUrl, blog: $blog, site: $sitePages, data: $types, plugins: $plugins, schedules: new Schedules($db, $timeZone), cron: $cron, backups: $backups, design: $design, noForms: true);
if ($cronRun) {
    $report = $cron->run($api, static fn (): array => $api->finishRestore() + $backups->cronStep());
    foreach ($report['errors'] ?? [] as $error) {
        fwrite(STDERR, 'wge: ' . $error . "\n");
    }
    exit(($report['errors'] ?? []) === [] ? 0 : 1);
}
if ($rebuild) {
    $ids = $api->rebuildSite();
    fwrite(STDOUT, 'wge: wrote ' . count($ids) . " published pages again, with the contents page and style.css\n");
    exit(0);
}
$front = new Front(
    new SvcAuth($key, $client, $db),
    $api,
    $packages,
    $site,
    $data . '/audit.jsonl',
    copySamples: $blog === null && $sitePages === null,
    // The editor's preview has the design too (design.md §7); without one, the theme as before.
    theme: $design->live() === null ? $theme : $design->theme(),
);
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
[$status, $replyHeaders, $out] = $front->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', (string) file_get_contents('php://input'), $headers);
http_response_code($status);
foreach ($replyHeaders as $name => $value) {
    header($name . ': ' . $value);
}
echo $out;
return true;
