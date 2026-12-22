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
//   WGE_SITE_VERIFICATION, WGE_SITE_ANALYTICS  Search Console's token (in the head of the site's top
//                     page) and Google Analytics' measurement ID (G-…, every page): the first edition's;
//                     the others' are in their site.json. Not written on pages that are not for
//                     everyone (being prepared, noindex, private) (docs/design/analytics.md)
//   WGE_SITE_TAG_MANAGER  Google Tag Manager's container ID (GTM-…, every page, as Google Analytics'
//                     and never with it): the first edition's; the others' in their site.json
//                     (docs/design/tag-manager.md)
//   WGE_PREVIEW_DIR, WGE_PREVIEW_URL  where editions being prepared are written and seen, each in a
//                     folder of its id (docs/design/editions.md §5). Without the folder, each is
//                     written to WGE_DATA/editions/<id>/site/; without the address, none is linked
//   WGE_EDITION_URL   https://{folder}.fest.example/: each edition kept in its own folder of the site
//                     is seen at this address, its folder's name for {folder} (editions.md §14.11): its
//                     pages' canonical address, sitemap and feed, the links to the other years and the
//                     page at the site's top say it. Still written in WGE_SITE_DIR/<folder>/ (the web
//                     server serves that folder at that host). Needs WGE_SITE_URL; after setting it,
//                     changing it or taking it away, run --rebuild once
// A site's plugins go in WGE_DATA/plugins/<id>/ (docs/design/plugins.md); each does nothing until
// an admin turns it on.
// A theme of the site's own goes in WGE_DATA/theme.json (docs/design/rendering.md §4); without
// it the default theme is used. The fonts admins choose on the screen are kept in the database and
// laid over it (docs/design/design.md). After a new theme or a new version of WGE, write the published
// pages again with the same settings: php packages/server/trusted-front.php --rebuild
// (every edition; --edition <id> for one).
// Cron runs php packages/server/trusted-front.php --cron every five minutes, with the same settings
// (docs/design/operations.md). WGE_TIME_ZONE is the site's time zone for it (default Asia/Tokyo);
// it takes a backup a day in WGE_DATA/backups/ unless WGE_BACKUPS=0.
// Editions (docs/design/editions.md): WGE_DATA itself is the first one; another is made with
//   php packages/server/trusted-front.php --edition-create <id> --label <name tag>
//     [--first <id> --first-label <name tag>] [--site-name <name>] [--files-from <id>]
//     [--copy-from <id> [--copy-items pages,parts,look,design] [--copy-entries <type,…>] [--dry-run]]
// (--first names the site as it is, the first time; --copy-from makes it a copy of that edition: its
// pages, header and footer as drafts, its look, its design, and the things of the types named; with
// --dry-run it only says what would be copied), or by the front with POST /api/editions.
// Its settings are WGE_DATA/editions/<id>/site.json; its theme, types and plugins beside it.
// A prepared edition is made live, the live one kept as a past one in a folder of the site, with
//   php packages/server/trusted-front.php --edition-switch <id> --archive-path <folder>
//     [--copy <path,…>] [--retire <path,…>] [--keep-posts <id,…>] [--drop-posts <id,…>] [--no-stubs] [--dry-run]
// (--dry-run only looks; --retire takes files of the root off it with the live one; where pages leave
// the root, small pages send readers on to the past folder unless --no-stubs; editions.md §9), and the
// last switch is taken back with
//   php packages/server/trusted-front.php --edition-switch-undo [--dry-run]
// or by the front with POST /api/editions/<id>/switch/preview, …/switch and /api/editions/undo-switch.
// The live edition at the root is moved to its own folder, a page at the site's top sending the reader
// on to it (editions.md §14.4), with
//   php packages/server/trusted-front.php --edition-folders --folder <name> [--copy <path,…>] [--retire <path,…>] [--dry-run]
// or by the front with POST /api/editions/folders ({folder, confirm: the live one's name tag, dryRun?,
// copy?, retire?}); --edition-switch-undo and /api/editions/undo-switch take it back while it is the last.
// Where the page at the site's top sends then (an edition in its own folder, not private; §14.6) is
// changed with
//   php packages/server/trusted-front.php --edition-top <id>
// or by the front with POST /api/editions/top ({id}).
// While the live edition is in its own folder, a switch writes the prepared one in a folder of its own
// and leaves the live one in its folder as it is (no post moves; editions.md §14.7), with
//   php packages/server/trusted-front.php --edition-switch <id> --folder <name> [--keep-posts <id,…>] [--drop-posts <id,…>] [--dry-run]
// or by the front with …/switch ({folder, keepPosts?, dropPosts?}); it is taken back as a switch is.
// The front may also change an edition's settings, theme and types, and take one being prepared off
// (GET|POST /api/editions/<id>/settings, …/theme, …/types; POST …/remove; editions.md §4, §6, §8.1).
// How an edition is shown (public, noindex or private; editions.md §5.1) is changed with
//   php packages/server/trusted-front.php --edition-visibility <id> --visibility <public|noindex|private> [--confirm <name tag>] [--revoke] [--sweep]
// or by the front with POST /api/editions/<id>/visibility (the live one made private needs its name tag).
//   WGE_VIEW_ORIGIN   https://host[:port]: the origin private editions are viewed on, at /_view/<id>/, with
//                     a ticket the front signs (docs/design/server.md §6.5). Never the front's origin: the
//                     entrance web server of that origin passes /_view/ alone on to this server. The
//                     host of WGE_SITE_URL or WGE_PREVIEW_URL turns the way off (their pages' scripts
//                     could read it); the editor goes on.
//   WGE_VIEW_LINK     the front's address that opens a private edition to whom it lets in, with {id} for
//                     the edition's id (https://front.example/site-editor/view/{id}): the editions' screen
//                     links "委員に見せる" there (editions.md §8.6). The front makes the ticket and sends
//                     the browser on to WGE_VIEW_ORIGIN/_view/<id>/_ticket/<ticket>.
// php packages/server/trusted-front.php --edition-visibility-check ends 1 (and says what) while any
// edition is shown other than its state's own: run it before going back to a WGE before 2026-12-07.
// It ends 1 too while any edition is kept in its own folder or a page is put at the site's top
// (folders, topPage; editions.md §14.9): never go back to a WGE before 2026-12-12 then.
// Without a usable key and client ID nothing is served: it never falls back to router.php's
// open behaviour.

declare(strict_types=1);

// The language of what is answered (admin-english.md §4.3, §30), as standalone-entry.php sets it: the
// front passes x-wge-lang on; a command's is WGE_LANG.
require_once __DIR__ . '/Words.php';
\WebGenEngine\Server\Words::speak(PHP_SAPI === 'cli'
    ? \WebGenEngine\Server\Words::in((string) getenv('WGE_LANG'))
    : \WebGenEngine\Server\Words::forServer($_SERVER));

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
require __DIR__ . '/SvcAuth.php';
require __DIR__ . '/Front.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/EditionSwitch.php';
require __DIR__ . '/SiteFiles.php';
require __DIR__ . '/EditionAdmin.php';
require __DIR__ . '/EditionCopy.php';
require __DIR__ . '/MovedPages.php';
require __DIR__ . '/StoppedPages.php';
require __DIR__ . '/TopPage.php';
require __DIR__ . '/Redirects.php';
require __DIR__ . '/EditionVisibility.php';
require __DIR__ . '/PrivateView.php';
require __DIR__ . '/../source/php/Fonts.php';
// The uploaded files listed to be chosen again, once the front passes their ways (media.md §6).
require __DIR__ . '/Media.php';

use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Design;
use WebGenEngine\Server\EditionAdmin;
use WebGenEngine\Server\EditionCopy;
use WebGenEngine\Server\EditionSwitch;
use WebGenEngine\Server\EditionVisibility;
use WebGenEngine\Server\Editions;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\DataError;
use WebGenEngine\Server\Db;
use WebGenEngine\Server\Front;
use WebGenEngine\Server\MovedPages;
use WebGenEngine\Server\Redirects;
use WebGenEngine\Server\PrivateView;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\StoppedPages;
use WebGenEngine\Server\SvcAuth;
use WebGenEngine\Server\TopPage;
use WebGenEngine\Server\Words;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

header_remove('X-Powered-By');
// Every answer is taken for the type it says, never for another it may look like (server.md §6.3).
// An answer that says it again (the way of viewing, PrivateView) replaces it: one, never two.
header('X-Content-Type-Options: nosniff');

$args = PHP_SAPI === 'cli' ? array_slice($argv ?? [], 1) : [];
$rebuild = in_array('--rebuild', $args, true);
$cronRun = in_array('--cron', $args, true);
$createRun = in_array('--edition-create', $args, true);
$switchRun = in_array('--edition-switch', $args, true);
$undoRun = in_array('--edition-switch-undo', $args, true);
$foldersRun = in_array('--edition-folders', $args, true);
$topRun = in_array('--edition-top', $args, true);
$visibilityRun = in_array('--edition-visibility', $args, true);
$visibilityCheck = in_array('--edition-visibility-check', $args, true);
// A command line option's value: the word after it ("" when it is the last), null when it is not there.
$option = static function (string $name) use ($args): ?string {
    $at = array_search($name, $args, true);
    return $at === false ? null : (string) ($args[$at + 1] ?? '');
};
$refuse = static function (string $why) use ($rebuild, $cronRun, $createRun, $switchRun, $undoRun, $foldersRun, $topRun, $visibilityRun, $visibilityCheck): bool {
    if ($rebuild || $cronRun || $createRun || $switchRun || $undoRun || $foldersRun || $topRun || $visibilityRun || $visibilityCheck) {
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
$previewUrl = getenv('WGE_PREVIEW_URL') ?: null;
if ($previewUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $previewUrl) !== 1) {
    return $refuse('WGE_PREVIEW_URL must be an http:// or https:// address');
}
$previewDir = getenv('WGE_PREVIEW_DIR') ?: null;
// Each edition in its own folder at an address of its own (editions.md §14.11): none, and they are
// seen in their folders of the site, as before.
$editionUrl = getenv('WGE_EDITION_URL') ?: null;
if ($editionUrl !== null && !Editions::validEditionUrl($editionUrl)) {
    return $refuse('WGE_EDITION_URL must be http(s)://{folder}.<host>/ ({folder} once, as the whole first name of the host; the path / alone; lower case)');
}
if ($editionUrl !== null && $siteUrl === null) {
    return $refuse('WGE_EDITION_URL needs WGE_SITE_URL (the site\'s top)');
}
// The origin private editions are viewed on (editions.md §5.1): none, and there is no such way.
$viewOrigin = getenv('WGE_VIEW_ORIGIN') ?: null;
// The front's way in to view a private edition (editions.md §8.6): its address with {id} for the
// edition's id, shown as "委員に見せる" on the editions' screen. None: the screen says why.
$viewLink = getenv('WGE_VIEW_LINK') ?: null;
if ($viewLink !== null && preg_match('#^https?://[^\s"<>{}]*\{id\}[^\s"<>{}]*$#D', $viewLink) !== 1) {
    return $refuse('WGE_VIEW_LINK must be an http:// or https:// address with {id} once (where the edition\'s id goes)');
}
// Whether the way of viewing was asked for at all, and why it is off when it is (said in the list).
$viewAsked = $viewOrigin !== null || $viewLink !== null;
$viewOff = null;
if ($viewOrigin !== null && !PrivateView::validOrigin($viewOrigin)) {
    return $refuse('WGE_VIEW_ORIGIN must be an https:// origin (a host and a port at most, no path)');
}

$packages = dirname(__DIR__);
$data = getenv('WGE_DATA') ?: __DIR__ . '/data';
$site = getenv('WGE_SITE_DIR') ?: $data . '/site';
if (!is_dir($data)) {
    mkdir($data, 0775, true);
}
// Editions being prepared are written apart from the live site: never in its folder (taking one off
// moves its folder, editions.md §8.1).
if ($previewDir !== null) {
    $real = static fn (string $path): string => rtrim((string) (realpath($path) ?: $path), '/');
    if ($real($previewDir) === $real($site) || str_starts_with($real($previewDir) . '/', $real($site) . '/')) {
        return $refuse('WGE_PREVIEW_DIR must be outside WGE_SITE_DIR');
    }
}
// For the tests only: WGE_TEST_ADMIN=1 waits at a point while WGE_DATA/.test-wait-<point> is there
// (up to 30 s), adding a line to it on getting there, and fails it where WGE_DATA/.test-fail-<point>
// is (editions.md §13).
$testHook = getenv('WGE_TEST_ADMIN') === '1' ? static function (string $point) use ($data): void {
    // PHP keeps what is_file found: forgotten each time, so a file the test took away is seen gone.
    $there = static function (string $file): bool {
        clearstatcache(true, $file);
        return is_file($file);
    };
    $wait = $data . '/.test-wait-' . $point;
    // "here", so the test goes on once a request is held, not after a guessed time; never making the
    // file (r+), so one the test took away meanwhile stays away.
    if ($there($wait) && ($f = @fopen($wait, 'r+')) !== false) {
        fseek($f, 0, SEEK_END);
        fwrite($f, "here\n");
        fclose($f);
    }
    for ($i = 0; $i < 300 && $there($wait); $i++) {
        usleep(100_000);
    }
    if ($there($data . '/.test-fail-' . $point)) {
        throw new \RuntimeException('made to fail at ' . $point . ' (WGE_TEST_ADMIN)');
    }
} : null;
// One connection to each database in a run (a switch opens an edition more than once, editions.md §9).
$openDatabase = static function (string $dir): PDO {
    static $open = [];
    if (isset($open[$dir])) {
        return $open[$dir];
    }
    return $open[$dir] = Db::open($dir);
};
$db = $openDatabase($data);

$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
// Publishing at a set time and cron (docs/design/operations.md). The front relays their ways to
// whom it lets (operations.md §7); cron runs this file with --cron.
$timeZone = trim((string) getenv('WGE_TIME_ZONE')) ?: Schedules::DEFAULT_TIME_ZONE;
if (!Schedules::validTimeZone($timeZone)) {
    return $refuse('WGE_TIME_ZONE must be a time zone PHP knows, such as Asia/Tokyo');
}
// Cron is the server's, one for every edition: its record is in the first edition's database.
$cron = new Cron($db, $data, command: PHP_SAPI === 'cli' ? [] : Cron::command(PHP_BINARY, PHP_BINDIR, PHP_VERSION, __FILE__, true));
// The backups in each edition's backups/ (operations.md §3); WGE_BACKUPS=0 stops the daily ones.
$dailyBackups = !in_array(strtolower(trim((string) getenv('WGE_BACKUPS'))), ['0', 'off', 'false', 'no'], true);
$env = static fn (string $name): string => (string) getenv($name);
// Never on the host of the site nor of the place where editions are prepared (whatever the scheme):
// their pages' scripts would read a private edition with the viewer's cookie (server.md §6.5). The way
// is then off.
if ($viewOrigin !== null) {
    foreach (['WGE_SITE_URL' => $siteUrl, 'WGE_PREVIEW_URL' => $previewUrl] as $name => $url) {
        if ($url !== null && PrivateView::hostOf($url) === PrivateView::hostOf($viewOrigin)) {
            $why = 'WGE_VIEW_ORIGIN is the host of ' . $name . ': the way of viewing private editions is off';
            PHP_SAPI === 'cli' ? fwrite(STDERR, 'wge: ' . $why . "\n") : PrivateView::logOnce($data . '/.view-log.json', $why, (int) floor(microtime(true) * 1000));
            $viewOrigin = null;
            $viewOff = 'same-host';
            break;
        }
    }
}
// No folder may make the host of the site, of the place editions are prepared, of the way of viewing
// (as set, even when it is turned off) nor of the front (editions.md §14.11.1 5).
$otherHosts = [];
foreach (['WGE_SITE_URL' => $siteUrl, 'WGE_PREVIEW_URL' => $previewUrl, 'WGE_VIEW_ORIGIN' => getenv('WGE_VIEW_ORIGIN') ?: null, 'WGE_VIEW_LINK' => $viewLink] as $name => $url) {
    $host = Editions::hostOf($url);
    if ($host !== null) {
        $otherHosts[$name] = $host;
    }
}
// The site's top by its other usual name too (www. or not): a web server often serves both, and a
// folder named www would send the top on to itself.
if (isset($otherHosts['WGE_SITE_URL'])) {
    $h = $otherHosts['WGE_SITE_URL'];
    $otherHosts['WGE_SITE_URL (www)'] = str_starts_with($h, 'www.') ? substr($h, 4) : 'www.' . $h;
}
$editions = new Editions($db, $data, $site, $siteUrl, $previewDir, $previewUrl, testHook: $testHook, viewOrigin: $viewOrigin, editionUrl: $editionUrl, otherHosts: $otherHosts);
// The way of viewing a private edition (server.md §6.5): on its own origin, with a ticket of the
// front's, never with its signature; answered before the live edition is opened, so a request from
// outside costs no more. Without WGE_VIEW_ORIGIN there is none: the front's, as before.
if ($viewOrigin !== null && PHP_SAPI !== 'cli' && PrivateView::isFor((string) ($_SERVER['REQUEST_URI'] ?? ''))) {
    $view = new PrivateView($editions, $key, $client, $db, $viewOrigin, $data . '/audit.jsonl', logFile: $data . '/.view-log.json');
    [$status, $replyHeaders, $out] = $view->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', (string) ($_SERVER['REQUEST_URI'] ?? '/'), array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER));
    http_response_code($status);
    foreach ($replyHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $out;
    return true;
}
// The pages a switch put at the root for those moved to a past edition's folder (editions.md §9.2).
$movedPages = new MovedPages($db);
// The pages put at the root while the live edition is private (editions.md §5.2).
$stoppedPages = new StoppedPages($db);
// The page put at the site's top while the editions are each in their own folder (editions.md §14.6).
$topPage = new TopPage($db);

/**
 * Opens one edition (editions.md §3, §4): its theme, design, settings and data types, and the Api
 * over them. A string says why it cannot be served.
 *
 * @param \Closure(string): string $get its settings, by key of Editions::SETTINGS
 * @param \Closure(string): string $nameOf a setting's name, for what is wrong
 * @param array{depth: int, first: list<string>, urls?: array<string, string>}|null $outer a past edition, in a folder of the site
 *   (editions.md §9): its addresses from the root stay in it, but those to the blog and to other past
 *   editions; its blog is not written (the posts went with the live site, §9.1)
 * @param MovedPages|null $moved the pages switches put at the root, for the edition written there (§9.2)
 * @param bool|null $past whether its Api is a past one's (no blog, no structured data nor token; §9):
 *   null, where it has $outer (as before). An edition in its own folder has $outer but writes as a
 *   live one (editions.md §14.3)
 * @return array{api: Api, backups: Backups, db: PDO, siteDir: string, theme: array|null, copySamples: bool}|string
 */
$open = static function (string $dataDir, string $siteDir, ?string $url, \Closure $get, \Closure $nameOf, PDO $edDb, ?array $said, bool $noindex, ?array $outer = null, array $reserved = [], ?MovedPages $moved = null, ?bool $past = null) use ($packages, $format, $timeZone, $cron, $dailyBackups): array|string {
    $theme = null;
    if (is_file($dataDir . '/theme.json')) {
        $theme = json_decode((string) file_get_contents($dataDir . '/theme.json'), true);
        if (!is_array($theme)) {
            return 'theme.json is not a JSON object';
        }
        // What this version does not know (a later version's) is left out, as standalone-entry.php
        // does (SiteAdmin::open, updates.md §11); the file stays as it is.
        [$theme] = Renderer::knownTheme(json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR), $theme);
    }
    try {
        $renderer = Renderer::fromFiles($packages . '/source', $theme);
    } catch (RenderError $e) {
        return 'theme.json: ' . $e->getMessage();
    }
    // The fonts admins chose on the screen, over the theme (design.md): each page is written with the
    // theme they make when it is written, so publishing a design writes every page with it at once.
    $design = Design::open($edDb, $packages . '/source', $theme);
    $renderer = $renderer->withTheme($design->theme(...));
    // The layouts' parts that stand anywhere (a sidebar, two columns at a ratio) have their rules in
    // style.css while a published page uses them (rendering.md §7.21; no layouts behind a front).
    $renderer = $renderer->withLayoutStyles(static fn (): bool => Api::layoutsUsed($edDb));
    // The site's name, languages, icon and blog, checked as they always were (site.md, i18n.md, blog.md).
    $settings = Editions::checkSettings($get, $nameOf);
    if (is_string($settings)) {
        return $settings;
    }
    ['blogTitle' => $blogTitle, 'siteName' => $siteName, 'langs' => $langs, 'names' => $names, 'share' => $share, 'google' => $google] = $settings;
    // With both, the blog is the site's blog/ (site.md §9): the site's address is the site's, and the blog's is under it.
    $blogUrl = $siteName !== '' && $url !== null ? rtrim($url, '/') . '/blog/' : $url;
    $blog = $blogTitle === '' ? null : new Blog($blogTitle, $format, $renderer, $blogUrl, noindex: $noindex);
    $sitePages = $siteName === '' ? null : new Site($siteName, json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR), $langs, $share, $names);
    if ($sitePages !== null && $outer !== null) {
        $sitePages = $sitePages->withOuter($outer['depth'], $outer['first'], $outer['urls'] ?? []);
    }
    // A site's data types (data.md §2): refused as a wrong theme is, so nothing half-declared is served.
    $types = null;
    $declared = null;
    if ($sitePages !== null && is_file($dataDir . '/types.json')) {
        try {
            $declared = json_decode((string) file_get_contents($dataDir . '/types.json'), true, 64, JSON_THROW_ON_ERROR);
            $types = Data::fromDeclaration($declared);
        } catch (\JsonException) {
            return 'types.json is not JSON';
        } catch (DataError $e) {
            return 'types.json: ' . $e->getMessage();
        }
    }
    // The plugins (plugins.md): a plugin that cannot be read is listed with why and never turns on,
    // and the site is served as without it. Its types join those of types.json only once it is on.
    $plugins = $sitePages !== null && is_dir($dataDir . '/plugins') ? Plugins::open($edDb, $dataDir . '/plugins', $declared) : null;
    if ($plugins !== null) {
        $types = $plugins->resolve()['data'];
    }
    $backups = new Backups($edDb, $dataDir, $siteDir, $timeZone, daily: $dailyBackups);
    // Nothing takes what a contact form sends here (forms.md §8): a source with a form is neither saved
    // nor published, and the pages published with one before are written as forms that cannot send.
    // A published page's old address goes on to it by a page put there (redirects.md §6: no .htaccess
    // is written here); not where the server keeps editions, whose folders a switch moves (as site.md
    // §11): Api stops them there, and takes away the pages put before editions were made.
    $api = new Api($edDb, $siteDir, $format, $renderer, siteUrl: $url, blog: $blog, site: $sitePages, data: $types, plugins: $plugins, schedules: new Schedules($edDb, $timeZone), cron: $cron, backups: $backups, design: $design, noForms: true, edition: $said, noindex: $noindex, past: $past ?? $outer !== null, reserved: $reserved, moved: $moved, verification: $google['verification'] ?? null, analytics: $google['analytics'] ?? null, tagManager: $google['tagManager'] ?? null, media: new \WebGenEngine\Server\Media($edDb, $siteDir, static fn (): array => ['icon' => $get('icon'), 'image' => $get('image')]), redirects: new Redirects($edDb));
    return [
        'api' => $api,
        'backups' => $backups,
        'db' => $edDb,
        'siteDir' => $siteDir,
        // The editor's preview has the design too (design.md §7); without one, the theme as before.
        'theme' => $design->live() === null ? $theme : $design->theme(),
        'copySamples' => $blog === null && $sitePages === null,
    ];
};
$envNames = static fn (string $key): string => Editions::SETTINGS[$key];
// An edition of the ledger, opened: the first one with the first database, each other with its own.
$openEdition = static function (array $row) use ($editions, $env, $envNames, $open, $openDatabase, $db, $movedPages): array|string {
    $get = $editions->settingsOf($row, $env);
    if (is_string($get)) {
        return $get;
    }
    $first = Editions::isFirst($row);
    $dataDir = $editions->dataOf($row);
    if (!$first && !is_file($dataDir . '/wge.sqlite')) {
        return 'its database is missing';
    }
    $nameOf = $first ? $envNames : static fn (string $key): string => Editions::SETTINGS_FILE . ': ' . $key;
    $folder = $editions->folderOf($row);
    if ($folder !== null) {
        // In its own folder, whatever its state (editions.md §14.3): its blog is its own, and only the
        // other editions' folders and the past ones' are the site's root's. It writes as a live one
        // (its blog, its structured data, its token), never at the root (no pages switches put).
        $others = $editions->archiveFirsts($row['id']);
        // At an address of its own (§14.11.3), the other years at theirs or under the site's top.
        [$outer, $reserved, $moved, $past] = [['depth' => 1, 'first' => $others, 'urls' => $editions->outerUrls($row)], $others, null, false];
    } else {
        // A past one: the blog and the other past ones' folders are the site's root's (editions.md §9).
        $outer = $row['state'] === 'past' && is_string($row['archive_path'] ?? null)
            ? ['depth' => substr_count($row['archive_path'], '/') + 1, 'first' => array_merge(['blog'], $editions->archiveFirsts($row['id'])), 'urls' => $editions->outerUrls($row)]
            : null;
        // Only the one written at the root may write over the pages switches put there (§9.2): a
        // private live one is written in its data.
        [$reserved, $moved, $past] = [$outer === null ? $editions->archiveFirsts() : [], $row['state'] === 'live' && !Editions::isPrivate($row) ? $movedPages : null, null];
    }
    try {
        // Its pages say noindex as it is shown (§5.1). Ping says its folder where it is kept in one
        // (§14.14: the editor's line says a past one there may be edited).
        return $open($dataDir, $editions->siteDirOf($row), $editions->siteUrlOf($row), $get, $nameOf, $first ? $db : $openDatabase($dataDir), Editions::said($row) + (Editions::visibilityOf($row) === Editions::DEFAULT_VISIBILITY[$row['state']] ? [] : ['visibility' => Editions::visibilityOf($row)]) + ($folder !== null ? ['folder' => $folder] : []), Editions::noindexOf($row), $outer, $reserved, $moved, $past);
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
};

// Switching (editions.md §9): on the command line, as the operator runs it; the report as JSON.
$failAt = (string) getenv('WGE_TEST_SWITCH_FAIL');
$switcher = new EditionSwitch($editions, $openEdition, $site, in_array($failAt, EditionSwitch::STEPS, true) ? $failAt : null, $movedPages, $stoppedPages, $topPage, $env, ((string) getenv('WGE_TEST_SWITCH_IO')) ?: null);
// An edition's settings, theme and types, and taking one off, for the front (editions.md §4, §6, §8.1).
$admin = new EditionAdmin($editions, $openEdition, static fn (string $dir): PDO => $dir === $data ? $db : $openDatabase($dir), $packages . '/source', $env, $previewDir, $testHook, $topPage);
// Made as a copy of another (editions.md §8): its pages, parts, things, design and pictures.
$copier = new EditionCopy($editions, $openEdition, $format, testHook: $testHook);
// How each is shown: public, noindex or private (editions.md §5.1).
$visibility = new EditionVisibility($editions, $openEdition, $env, $site, $movedPages, $stoppedPages, static fn (string $dir): PDO => $dir === $data ? $db : $openDatabase($dir), $testHook, $topPage);
// A command line option's list: the words between commas, none when it is not there or empty.
$list = static fn (?string $value): array => $value === null || trim($value) === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));

if ($createRun) {
    $input = ['id' => $option('--edition-create'), 'label' => $option('--label')];
    if ($option('--first') !== null) {
        $input['first'] = ['id' => $option('--first'), 'label' => $option('--first-label')];
    }
    if ($option('--site-name') !== null) {
        $input['site'] = ['name' => $option('--site-name')];
    }
    if ($option('--files-from') !== null) {
        $input['filesFrom'] = $option('--files-from');
    }
    if ($option('--copy-from') !== null) {
        $copy = ['from' => $option('--copy-from')];
        if ($option('--copy-items') !== null) {
            $named = $list($option('--copy-items'));
            foreach ($named as $item) {
                if (!in_array($item, EditionCopy::WHAT, true)) {
                    fwrite(STDERR, 'wge: --copy-items takes ' . implode(', ', EditionCopy::WHAT) . "\n");
                    exit(1);
                }
            }
            foreach (EditionCopy::WHAT as $what) {
                $copy[$what] = in_array($what, $named, true);
            }
        }
        $copy['entries'] = $list($option('--copy-entries'));
        $input['copy'] = $copy;
    }
    $dry = in_array('--dry-run', $args, true);
    if ($dry) {
        $input['dryRun'] = true;
    }
    [$status, $reply] = $editions->create($input, $env, $copier);
    if ($status !== 200) {
        fwrite(STDERR, 'wge: the edition was not made: ' . $reply['reason'] . (isset($reply['key']) ? ' [' . $reply['key'] . ']' : '') . (isset($reply['message']) ? ' (' . $reply['message'] . ')' : '') . "\n");
        exit(1);
    }
    if ($dry) {
        fwrite(STDOUT, json_encode($reply['plan'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        exit(0);
    }
    fwrite(STDOUT, 'wge: made the edition ' . $reply['edition']['id'] . ', being prepared; it is written to ' . $editions->siteDirOf($editions->find($reply['edition']['id'])) . "\n");
    if (isset($reply['copied'])) {
        fwrite(STDOUT, json_encode($reply['copied'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }
    exit(0);
}
if ($visibilityCheck) {
    // Before going back to a WGE that does not know how editions are shown (editions.md §11): 1 while
    // any is shown other than its state's own, or anything of it is left.
    // And while any edition is kept in its own folder, or a page is put at the site's top (§14.9):
    // a WGE before 2026-12-12 would write the live one at the root over them.
    $report = ['editions' => [], 'stoppedPages' => count($stoppedPages->all()), 'stubsKeptApart' => count($movedPages->hidden()), 'privateFolders' => [], 'folders' => [], 'topPage' => $topPage->row() !== null];
    foreach ($editions->folders() as $id => $folder) {
        $report['folders'][] = ['id' => (string) $id, 'folder' => $folder];
    }
    foreach ($editions->all() as $row) {
        if ($row['visibility_set'] !== null) {
            $report['editions'][] = ['id' => $row['id'], 'state' => $row['state'], 'visibility' => Editions::visibilityOf($row), 'own' => Editions::DEFAULT_VISIBILITY[$row['state']]];
        }
    }
    foreach (array_merge([$data], glob($data . '/editions/*', GLOB_ONLYDIR) ?: []) as $dir) {
        if (is_dir($dir . '/' . Editions::PRIVATE_DIR)) {
            $report['privateFolders'][] = substr($dir . '/' . Editions::PRIVATE_DIR, strlen($data) + 1);
        }
    }
    $clean = $report['editions'] === [] && $report['stoppedPages'] === 0 && $report['stubsKeptApart'] === 0 && $report['privateFolders'] === [];
    $inFolders = $report['folders'] !== [] || $report['topPage'];
    $report = ['ok' => $clean && !$inFolders, 'message' => match (true) {
        $inFolders => 'the editions are kept each in its own folder: never go back to a WGE before 2026-12-12 (editions.md §14.9)' . ($clean ? '' : '; and set every edition back to its state\'s own way (--edition-visibility) before going back to a WGE before 2026-12-07'),
        $clean => 'every edition is shown as its state\'s own; nothing is kept apart',
        default => 'set every edition back to its state\'s own way (--edition-visibility) before going back to a WGE before 2026-12-07',
    }] + $report;
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    exit($report['ok'] ? 0 : 1);
}
if ($visibilityRun) {
    if (!$editions->exist()) {
        fwrite(STDERR, "wge: this server keeps no editions\n");
        exit(1);
    }
    $input = ['visibility' => $option('--visibility')];
    if ($option('--confirm') !== null) {
        $input['confirm'] = $option('--confirm');
    }
    // To a private one: --revoke (the cookies given before), --sweep (WGE's files left where it was served).
    foreach (['revoke', 'sweep'] as $flag) {
        if (in_array('--' . $flag, $args, true)) {
            $input[$flag] = true;
        }
    }
    [$status, $reply] = $visibility->change((string) $option('--edition-visibility'), $input);
    fwrite(STDOUT, json_encode($reply, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    exit($status === 200 && ($reply['ok'] ?? false) === true ? 0 : 1);
}
if ($topRun) {
    if (!$editions->exist()) {
        fwrite(STDERR, "wge: this server keeps no editions\n");
        exit(1);
    }
    // Where the page at the site's top sends (editions.md §14.6), as the front changes it.
    [$status, $reply] = $switcher->changeTop(['id' => (string) $option('--edition-top')]);
    fwrite(STDOUT, json_encode($reply, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    exit($status === 200 && ($reply['ok'] ?? false) === true ? 0 : 1);
}
if ($switchRun || $undoRun || $foldersRun) {
    if (!$editions->exist()) {
        fwrite(STDERR, "wge: this server keeps no editions\n");
        exit(1);
    }
    $dry = in_array('--dry-run', $args, true);
    if ($undoRun) {
        [$status, $reply] = $switcher->undo($dry);
    } elseif ($foldersRun) {
        // The operator runs it: the live one's name tag is not asked (editions.md §14.4).
        $input = ['folder' => (string) $option('--folder'), 'copy' => $list($option('--copy')), 'retire' => $list($option('--retire'))] + ($dry ? ['dryRun' => true] : []);
        [$status, $reply] = $switcher->folders($input, true);
    } else {
        $input = ['copy' => $list($option('--copy')), 'retire' => $list($option('--retire')), 'keepPosts' => $list($option('--keep-posts')), 'dropPosts' => $list($option('--drop-posts')), 'stubs' => !in_array('--no-stubs', $args, true)];
        if ($option('--archive-path') !== null) {
            $input['archivePath'] = $option('--archive-path');
        }
        // The new live one's folder, while the live one is in its own (editions.md §14.7).
        if ($option('--folder') !== null) {
            $input['folder'] = $option('--folder');
        }
        $id = (string) $option('--edition-switch');
        [$status, $reply] = $dry ? $switcher->preview($id, $input) : $switcher->run($id, $input);
    }
    fwrite(STDOUT, json_encode($reply, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    $fine = $status === 200 && ($reply['ok'] ?? false) === true && (!$dry || ($reply['ready'] ?? false) === true);
    exit($fine ? 0 : 1);
}
// After WGE_EDITION_URL is set, changed or taken away (editions.md §14.11.1 6), --rebuild writes the
// page at the site's top again first, where it sends on and is as it was put, if where it sends
// differs from where the server says now: as "--edition-top" to the same one does, under its own lock, taken and let go before the
// editions are written again. A folder whose host is another's is said: it stays in its folder.
if ($rebuild && $editions->exist()) {
    if ($editionUrl !== null) {
        foreach ($editions->folders() as $id => $folder) {
            if (($by = $editions->folderHostTaken($folder)) !== null) {
                fwrite(STDERR, 'wge: edition ' . $id . ': ' . $editions->hostFor($folder) . ' would be the host of ' . $by . ': it is seen in its folder of the site (' . $folder . "/)\n");
            }
        }
    }
    $topRow = $topPage->row();
    if ($topRow !== null && $topRow['kind'] === 'redirect' && $topPage->mayRewrite($site) && in_array($option('--edition'), [null, $topRow['id']], true)) {
        [$status, $reply] = $switcher->changeTop(['id' => $topRow['id']]);
        if ($status !== 200) {
            fwrite(STDERR, 'wge: the page at the site\'s top was not written again: ' . (string) ($reply['reason'] ?? $status) . "\n");
        } elseif (($reply['changed'] ?? false) === true) {
            fwrite(STDOUT, "wge: wrote the page at the site's top again\n");
        }
    }
}
// While a switch runs, nothing else writes (it holds the lock; editions.md §9); and while these write,
// none starts: they hold the same lock, shared, to their end (held until the process ends).
$writing = null;
if (($rebuild || $cronRun) && $editions->exist()) {
    $writing = $editions->lockShared();
}
if (($rebuild || $cronRun) && ($editions->exist() ? $writing === null : $editions->switching())) {
    fwrite(STDERR, "wge: a switch of editions is running; try again when it has ended\n");
    exit($cronRun ? 0 : 1);
}

// The live edition: without editions, the site as it always was.
$liveRow = $editions->live();
$live = $liveRow === null
    ? $open($data, $site, $siteUrl, static fn (string $key): string => trim($env(Editions::SETTINGS[$key])), $envNames, $db, null, false)
    : $openEdition($liveRow);
if (is_string($live)) {
    return $refuse($live);
}
$api = $live['api'];
$backups = $live['backups'];

if ($cronRun) {
    $report = $cron->run($api, static function () use ($api, $backups, $editions, $openEdition): array {
        $report = $api->finishRestore() + $backups->cronStep();
        // The editions being prepared too, each on its own: one that cannot be opened stops no other;
        // and the past ones kept in their own folders, written as live ones (editions.md §14.3).
        foreach ($editions->all() as $row) {
            if ($row['state'] !== 'preparing' && !($row['state'] === 'past' && $row['folder'] !== null)) {
                continue;
            }
            $edition = $openEdition($row);
            if (is_string($edition)) {
                $report['errors'][] = Cron::unopened($row['id'], $edition, static fn (): array|string => $openEdition($row));
                continue;
            }
            try {
                $report['editions'][$row['id']] = ['published' => $edition['api']->publishDue(Cron::PUBLISH_LIMIT)] + $edition['api']->finishRestore() + $edition['backups']->cronStep();
            } catch (\Throwable $e) {
                $report['errors'][] = 'edition ' . $row['id'] . ': ' . $e->getMessage();
            }
        }
        return $report;
    });
    foreach ($report['errors'] ?? [] as $error) {
        fwrite(STDERR, 'wge: ' . Cron::shown($error) . "\n");
    }
    exit(($report['errors'] ?? []) === [] ? 0 : 1);
}
if ($rebuild) {
    $only = $option('--edition');
    if ($liveRow === null) {
        if ($only !== null) {
            fwrite(STDERR, "wge: this server keeps no editions\n");
            exit(1);
        }
        $ids = $api->rebuildSite();
        fwrite(STDOUT, 'wge: wrote ' . count($ids) . " published pages again, with the contents page and style.css\n");
        exit(0);
    }
    // Every edition, or the one named; one that cannot be opened stops no other (editions.md §7).
    $rows = array_values(array_filter($editions->all(), static fn (array $row): bool => $only === null || $row['id'] === $only));
    if ($rows === []) {
        fwrite(STDERR, "wge: no edition {$only}\n");
        exit(1);
    }
    $failed = false;
    foreach ($rows as $row) {
        $edition = $row['id'] === $liveRow['id'] ? $live : $openEdition($row);
        if (is_string($edition)) {
            fwrite(STDERR, 'wge: edition ' . $row['id'] . ': ' . $edition . "\n");
            $failed = true;
            continue;
        }
        $ids = $edition['api']->rebuildSite();
        fwrite(STDOUT, 'wge: edition ' . $row['id'] . ': wrote ' . count($ids) . " published pages again, with the contents page and style.css\n");
    }
    exit($failed ? 1 : 0);
}
$front = new Front(
    new SvcAuth($key, $client, $db),
    $api,
    $packages,
    $live['siteDir'],
    $data . '/audit.jsonl',
    copySamples: $live['copySamples'],
    theme: $live['theme'],
    // /e/<id>: the edition named, opened when asked (the live one is the one opened above).
    edition: static function (string $id) use ($editions, $liveRow, $live, $openEdition): array|string|null {
        $row = $editions->find($id);
        if ($row === null) {
            return null;
        }
        $edition = $liveRow !== null && $row['id'] === $liveRow['id'] ? $live : $openEdition($row);
        return is_string($edition) ? $edition : $edition + ['state' => $row['state'], 'folder' => $row['folder']];
    },
    // POST /api/editions makes one; GET lists them once there are any (editions.md §6, §8). The
    // switch, its look first, and taking the last one back (§9). An edition's settings, theme and
    // types, and taking one off (§4, §8.1).
    editions: static function (string $method, string $path, string $body, array $headers) use ($editions, $env, $switcher, $admin, $copier, $visibility, $viewOrigin, $viewLink, $viewAsked, $viewOff): ?array {
        // Without editions, these ways are not here (answered as any way the API does not have).
        if ($path !== '/api/editions' && !$editions->exist()) {
            return null;
        }
        if ($method === 'POST') {
            if (($headers['x-wge-request'] ?? '') !== '1' || !str_starts_with($headers['content-type'] ?? '', 'application/json')) {
                return [403, ['ok' => false, 'reason' => 'forbidden']];
            }
            // These may take long (a switch writes two whole sites): they run to their end even when
            // the front stops waiting or the connection drops; the front reads the list again (§6).
            ignore_user_abort(true);
            set_time_limit(0);
            if ($path === '/api/editions/undo-switch') {
                $input = json_decode($body, true);
                return $switcher->undo(is_array($input) && ($input['dryRun'] ?? false) === true);
            }
            // The live one moved to its own folder, its look first with dryRun (editions.md §14.4).
            if ($path === '/api/editions/folders') {
                return $switcher->folders(json_decode($body, true));
            }
            // Where the page at the site's top sends (§14.6).
            if ($path === '/api/editions/top') {
                return $switcher->changeTop(json_decode($body, true));
            }
            if (preg_match('#^/api/editions/(' . Editions::ID . ')/switch(/preview)?$#D', $path, $m) === 1) {
                return isset($m[2]) ? $switcher->preview($m[1], json_decode($body, true)) : $switcher->run($m[1], json_decode($body, true));
            }
            // The settings', the theme's and the types' versions before: one put back (site-settings.md §6,
            // §6.2.6), as the settings, the theme and the types are written.
            if (preg_match('#^/api/editions/(' . Editions::ID . ')/(settings|theme|types|remove|settings/restore|theme/restore|types/restore)$#D', $path, $m) === 1) {
                return $admin->post($m[1], $m[2], $body);
            }
            if (preg_match('#^/api/editions/(' . Editions::ID . ')/visibility$#D', $path, $m) === 1) {
                return $visibility->change($m[1], json_decode($body, true));
            }
            // The versions before are only read (GET); only POST /api/editions itself makes one.
            if ($path !== '/api/editions') {
                return [405, ['ok' => false, 'reason' => 'method']];
            }
            return $editions->create(json_decode($body, true), $env, $copier);
        }
        if (preg_match('#^/api/editions/(' . Editions::ID . ')/(settings|theme|types|settings/history|theme/history|types/history)$#D', $path, $m) === 1) {
            return $method === 'GET' ? $admin->get($m[1], $m[2]) : [405, ['ok' => false, 'reason' => 'method']];
        }
        if (preg_match('#^/api/editions/' . Editions::ID . '/(?:settings|theme|types)/restore$#D', $path) === 1) {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        if (preg_match('#^/api/editions/' . Editions::ID . '/visibility$#D', $path) === 1) {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        if ($path !== '/api/editions') {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        if (!$editions->exist()) {
            return null;
        }
        if ($method !== 'GET') {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        // What is where a private one was served, if anything (editions.md §5.1): WGE's files left
        // there (taken off with sweep), and others' (never touched).
        [$status, $listed] = $admin->list();
        foreach ($listed['editions'] as $i => $said) {
            $row = ($said['visibility'] ?? null) === 'private' ? $editions->find($said['id']) : null;
            [$left, $foreign] = $row === null ? [[], []] : $visibility->leftPublic($row);
            if ($left !== []) {
                $listed['editions'][$i]['leftPublic'] = count($left);
            }
            if ($foreign !== []) {
                $listed['editions'][$i]['foreign'] = count($foreign);
            }
        }
        // The way in to view a private one (editions.md §8.6): the front's address, or why there is none.
        // Said once one is private, or the way was asked for (else the list is as before).
        if ($viewAsked || in_array('private', array_column($listed['editions'], 'visibility'), true)) {
            if ($viewOrigin !== null && $viewLink !== null) {
                $listed['viewLink'] = $viewLink;
            } else {
                $listed['viewOff'] = $viewOff ?? ($viewOrigin === null ? 'origin-missing' : 'link-missing');
            }
        }
        return [$status, $listed];
    },
);
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
// While a switch runs, every write waits (editions.md §9): the answer says so, and nothing is changed.
// An edition's settings, theme, types, taking one off and how it is shown go on to take the lock
// themselves, and say "busy" (§6). With editions, each other write holds the lock, shared, to its
// end, so no switch nor change of how one is shown starts while it writes (§5.1); a switch and its
// undo take it exclusively themselves, and are only turned away while another runs, as before.
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
$own = preg_match('#^/api/editions/' . Editions::ID . '/(?:settings|theme|types|remove|visibility|settings/restore|theme/restore|types/restore)$#D', $uri) === 1;
// The move to folders and the change of the page at the top take it exclusively too (editions.md §14.14).
$exclusive = preg_match('#^/api/editions/(?:' . Editions::ID . '/switch|undo-switch|folders|top)$#D', $uri) === 1;
$writing = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$own) {
    $held = !$exclusive && $editions->exist();
    if ($held) {
        $writing = $editions->lockShared();
    }
    if ($writing !== null && $testHook !== null) {
        // For the tests only: a write held here, with the lock shared.
        $testHook('writing');
    }
    if ($held ? $writing === null : $editions->switching()) {
        http_response_code(409);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['wge' => 1, 'ok' => false, 'reason' => 'edition-switching', 'message' => Words::say('site.edition.switching')], JSON_UNESCAPED_UNICODE);
        return true;
    }
}
// The writes that may write every published page again (a design, a plugin, a restore, a page that
// is a part, a thing or a post; editions.md §6): run to their end, whatever PHP's time limit (30 s in
// the built-in server without php.ini) and even when the front stops waiting. The editions' own ways
// do the same where they are answered.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && preg_match('#^(?:/e/' . Editions::ID . ')?/api/(?:design/(?:publish|undo-publish)|plugins/' . Plugins::ID . '/(?:enable|disable)|backups/' . Backups::ID . '/restore|pages/[a-z0-9][a-z0-9-]{0,63}/(?:publish|undo-publish|meta|delete|restore))$#D', (string) ($_SERVER['REQUEST_URI'] ?? '')) === 1) {
    ignore_user_abort(true);
    set_time_limit(0);
}
[$status, $replyHeaders, $out] = $front->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', (string) file_get_contents('php://input'), $headers);
if ($writing !== null) {
    $editions->unlock($writing);
}
http_response_code($status);
foreach ($replyHeaders as $name => $value) {
    header($name . ': ' . $value);
}
echo $out;
return true;
