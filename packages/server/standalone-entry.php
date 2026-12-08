<?php
// Entry for running the editor on its own, with its own sign-in and roles (Standalone.php,
// docs/design/standalone.md). Two ways to run it:
//
// On a rental server (Apache, §8): the public folder holds only index.php and .htaccess (made by
// tools/build-rental.php). index.php defines WGE_HOME, the WebGenEngine folder, and requires this
// file; the settings are WGE_HOME/settings.php, which returns them as an array:
//   editorUrl          where people open the editor: https://cms.example.com/ or https://example.com/cms/
//   siteDir            folder the published pages are written to (the site's public folder)
//   siteUrl            where the published site is seen
//   siteName, blogTitle  as WGE_SITE_NAME and WGE_BLOG_TITLE below
//   siteLangs          as WGE_SITE_LANGS below
//   siteNameEn, siteNameJa  as WGE_SITE_NAME_EN and WGE_SITE_NAME_JA below
//   siteIcon, siteImage, sitePageType  as WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE below
//   sameOriginScripts  true lets plugins' scripts run on a site that shares the editor's origin (§8.3);
//                      without it, only those that come with WebGenEngine, as it ships them (plugins.md §9)
//   siteHtaccess       the site's .htaccess block: "auto" (default: not over scripts the site has of its
//                      own), true (always) or false (never) (§8.2)
//   (contact forms need no setting of their own: they send to editorUrl and answer with siteUrl, forms.md)
//   mailFrom           the address e-mail is sent from: the notices that a form took a message, which
//                      admins turn on in the list of messages (default: noreply@ the site's domain,
//                      siteUrl's host without "www."; docs/design/mail.md)
//   secondFactor       "required" (default): everyone signs in with a code from an authenticator app
//                      too, and sets it up first; "optional": each person decides (§10)
//   data               folder of the data (default: WGE_HOME/data)
//   timeZone           the site's time zone for publishing at a set time (default: Asia/Tokyo;
//                      docs/design/operations.md)
//   backups            false stops the daily backups cron takes (default: true; operations.md §3)
//
// With PHP's built-in server: php -S 127.0.0.1:8080 packages/server/standalone-entry.php
// (Not "standalone.php": on Windows and macOS that is the same file as Standalone.php.)
// Settings, by environment:
//   WGE_ORIGIN      where people open the editor, such as https://cms.example.com (several are
//                   separated by commas). Only these Host headers are answered, and the session's
//                   cookie is Secure with https://. http:// is for 127.0.0.1, localhost and [::1] only
//   WGE_BASE        the folder the editor is in on its host, such as /cms (default: none)
//   WGE_DATA        folder for wge.sqlite and audit.jsonl (default: packages/server/data)
//   WGE_SITE_DIR    folder the published pages are written to (default: WGE_DATA/site). It is not
//                   served here: a web server serves it (§8)
//   WGE_SITE_URL    where the published site is seen (http:// or https://), for "サイトを見る"
//   WGE_BLOG_TITLE  when set, the site is a blog with this name (docs/design/blog.md)
//   WGE_SITE_NAME   when set, the site is pages written where their paths say (docs/design/site.md)
//   WGE_SITE_LANGS  with a site name, its languages, the main one first: ja,en or en,ja (docs/design/i18n.md)
//   WGE_SITE_NAME_EN, WGE_SITE_NAME_JA  with languages, the site's name in one other than the main one
//   WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE  with a site name, its icon and share picture
//                   (/img/x.png or an http(s) address) and "article" for og:type (docs/design/site.md §10)
//   WGE_SAME_ORIGIN_SCRIPTS  "1" as sameOriginScripts above
//   WGE_SITE_HTACCESS  auto, always or never, as siteHtaccess above
//   WGE_TIME_ZONE   as timeZone above
//   WGE_BACKUPS     0 as backups: false above
//   WGE_SECOND_FACTOR  required (default) or optional, as secondFactor above
//   WGE_MAIL_FROM   as mailFrom above
//
// Either way, a theme of the site's own goes in the data folder as theme.json, a site's data types
// as types.json, its plugins in plugins/<id>/, and the passphrase for making the first admin from
// the screen in first-admin.txt (§8.4). The plugins that come with WebGenEngine (packages/plugins)
// are listed without being copied there (plugins.md §9). From the command line (with the same settings):
//   php packages/server/standalone-entry.php --add-admin <name>   the password from standard input,
//       never an argument nor the environment, which other people on the server may see
//   php packages/server/standalone-entry.php --rebuild   writes the published pages again (after a
//       new theme or a new version of WebGenEngine)
//   php packages/server/standalone-entry.php --cron   what cron runs every five minutes: publishes
//       the pages whose time has come and takes the day's backup (docs/design/operations.md);
//       quiet unless something fails
//   php packages/server/standalone-entry.php --reset-2fa <name>   takes off someone's second step of
//       signing in (they lost their phone and their recovery codes); they set it up again (§10.6).
//       Without a command line: put the name in the data folder's reset-second-factor.txt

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
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Forms.php';
require __DIR__ . '/Mail.php';
require __DIR__ . '/FormNotices.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\DataError;
use WebGenEngine\Server\Design;
use WebGenEngine\Server\FormNotices;
use WebGenEngine\Server\Forms;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

header_remove('X-Powered-By');
// Errors go to the log, never into an answer (they name files and settings).
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$cli = PHP_SAPI === 'cli';
$args = $cli ? array_slice($argv ?? [], 1) : [];
$refuse = static function (string $why) use ($cli): bool {
    if ($cli) {
        fwrite(STDERR, 'wge: ' . $why . "\n");
        exit(1);
    }
    error_log('wge: ' . $why . '; nothing is served');
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo "not configured\n";
    return true;
};

// The settings: WGE_HOME/settings.php when index.php named the folder (a rental server), else the environment.
$home = defined('WGE_HOME') ? (string) constant('WGE_HOME') : null;
$file = [];
if ($home !== null) {
    $file = is_file($home . '/settings.php') ? (static fn (string $f): mixed => require $f)($home . '/settings.php') : null;
    if (!is_array($file)) {
        return $refuse('settings.php must return the settings as an array');
    }
}
$setting = static function (string $key, string $env) use ($home, $file): string {
    $value = $home !== null ? ($file[$key] ?? '') : getenv($env);
    return is_bool($value) ? ($value ? '1' : '') : (is_string($value) ? trim($value) : '');
};

$packages = dirname(__DIR__);
$data = $setting('data', 'WGE_DATA') ?: ($home !== null ? $home . '/data' : __DIR__ . '/data');
$site = $setting('siteDir', 'WGE_SITE_DIR') ?: ($home !== null ? '' : $data . '/site');
if ($site === '') {
    return $refuse('settings.php: siteDir, the folder the published pages are written to, is needed');
}
// The site's .htaccess block (§8.2): "auto" writes it only while the site's folder runs no script
// of its own. Not looked into: WebGenEngine's folders and the editor's public one, which may be inside.
$siteHtaccess = $home !== null
    ? ($file['siteHtaccess'] ?? 'auto')
    : match ((string) getenv('WGE_SITE_HTACCESS')) { '', 'auto' => 'auto', 'always' => true, 'never' => false, default => null };
if (!in_array($siteHtaccess, ['auto', true, false], true)) {
    return $refuse('siteHtaccess must be "auto", true or false (WGE_SITE_HTACCESS: auto, always or never)');
}
// The second step of signing in is required unless the operator says otherwise (requirements R6, §10).
$secondFactor = $setting('secondFactor', 'WGE_SECOND_FACTOR') ?: 'required';
if (!in_array($secondFactor, ['required', 'optional'], true)) {
    return $refuse('secondFactor (WGE_SECOND_FACTOR) must be "required" or "optional"');
}
$skip = array_values(array_filter([$home, $data, $home !== null && isset($_SERVER['SCRIPT_FILENAME']) ? dirname((string) $_SERVER['SCRIPT_FILENAME']) : null]));
// The site in the editor's own public folder would put the site's .htaccess block in place of the
// editor's, and index.php would be refused from then on (§8.1): the site needs a folder of its own.
$siteReal = realpath($site);
foreach ($skip as $folder) {
    if ($siteReal !== false && $siteReal === realpath($folder)) {
        return $refuse('the site\'s folder (siteDir) is the editor\'s public folder or WebGenEngine\'s own; give the site a folder of its own');
    }
}
if (!is_dir($data)) {
    mkdir($data, 0775, true);
}
$db = PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite');
// The built-in server may run several workers (PHP_CLI_SERVER_WORKERS); they wait for each other's writes.
$db->exec('PRAGMA busy_timeout = 5000');
$accounts = new Accounts($db);

if ($cli && ($args[0] ?? '') === '--add-admin') {
    $name = strtolower($args[1] ?? '');
    if (!Accounts::validName($name) || count($args) !== 2) {
        $refuse('usage: php packages/server/standalone-entry.php --add-admin <name> (lower-case letters, digits, "-" and "_", 32 at most), the password on standard input');
    }
    $password = readPassword("password for {$name}: ");
    $problem = $password === null ? 'password-chars' : Accounts::passwordProblem($password);
    if ($problem === null && stream_isatty(STDIN) && readPassword('again: ') !== $password) {
        $refuse('the two passwords differ; nothing was made');
    }
    $made = $problem === null ? $accounts->addUser($name, 'admin', $password) : ['ok' => false, 'reason' => $problem];
    if (!$made['ok']) {
        $refuse(match ($made['reason']) {
            'exists' => "{$name} is someone already",
            'password-short' => 'the password needs ' . Accounts::MIN_PASSWORD . ' characters or more',
            'password-long' => 'the password is longer than ' . Accounts::MAX_PASSWORD_BYTES . ' bytes',
            default => 'the password has characters that cannot be used (such as control characters)',
        });
    }
    // The pages are not known here: the block keeps the page for addresses not found it has (site.md §11).
    fwrite(STDOUT, "wge: {$name} can sign in now, as an admin\n" . ($secondFactor === 'required' ? "wge: after the password, {$name} sets up the second step of signing in (an authenticator app)\n" : '') . siteHtaccessNote($site, $siteHtaccess, $skip, false));
    exit(0);
}

if ($cli && ($args[0] ?? '') === '--reset-2fa') {
    $name = strtolower($args[1] ?? '');
    if (!Accounts::validName($name) || count($args) !== 2) {
        $refuse('usage: php packages/server/standalone-entry.php --reset-2fa <name>');
    }
    if (!$accounts->resetSecondFactor($name)['ok']) {
        $refuse("{$name} is no one here");
    }
    file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/api/users/' . $name . '/second-factor', 'status' => 200], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, "wge: {$name}'s second step is taken off, and their sessions ended" . ($secondFactor === 'required' ? "; they set it up again after signing in with their password\n" : "\n"));
    exit(0);
}

// Where people open the editor: its origins, and the folder it is in on its host.
if ($home !== null) {
    $at = Standalone::editorAt($setting('editorUrl', ''));
    [$origins, $base] = $at === null ? [null, null] : [[$at[0]], $at[1]];
} else {
    $origins = Standalone::origins($setting('', 'WGE_ORIGIN'));
    $base = Standalone::base($setting('', 'WGE_BASE'));
}
if (!$cli && ($origins === null || $base === null)) {
    return $refuse($home !== null
        ? 'settings.php: editorUrl must be https://<host>[:port]/[folder/] (http:// only for 127.0.0.1, localhost and [::1])'
        : 'WGE_ORIGIN must be https://<host>[:port] (http:// only for 127.0.0.1, localhost and [::1]), and WGE_BASE a folder such as /cms');
}
$siteUrl = $setting('siteUrl', 'WGE_SITE_URL') ?: null;
if ($siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) !== 1) {
    return $refuse('the site\'s address (siteUrl / WGE_SITE_URL) must be an http:// or https:// address');
}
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
// The site's style.css has the contact forms' rules while a published page has a form (forms.md §6).
$renderer = $renderer->withFormStyles(static fn (): bool => Forms::anyPublished($db));
$blogTitle = $setting('blogTitle', 'WGE_BLOG_TITLE');
if ($blogTitle !== '' && (mb_strlen($blogTitle) > 120 || preg_match('/[\x00-\x1f\x7f]/', $blogTitle) === 1)) {
    return $refuse('the blog\'s title must be one line of 120 characters or fewer');
}
$siteName = $setting('siteName', 'WGE_SITE_NAME');
if ($siteName !== '' && !Site::validName($siteName)) {
    return $refuse('the site\'s name must be one line of 120 characters or fewer');
}
// With both, the blog is the site's blog/ (site.md §9).
$blogUrl = $siteName !== '' && $siteUrl !== null ? rtrim($siteUrl, '/') . '/blog/' : $siteUrl;
$blog = $blogTitle === '' ? null : new Blog($blogTitle, $format, $renderer, $blogUrl);
// Pages in two languages (i18n.md §1): a site's only; anything but ja and en is refused.
$siteLangs = $siteName === '' ? '' : $setting('siteLangs', 'WGE_SITE_LANGS');
$langs = $siteLangs === '' ? null : Site::parseLangs($siteLangs);
if ($siteLangs !== '' && $langs === null) {
    return $refuse('the site\'s languages (siteLangs / WGE_SITE_LANGS) must be ja,en or en,ja (the main language first)');
}
// The site's name in its other languages (i18n.md §1): siteNameEn / WGE_SITE_NAME_EN and the like.
$names = Site::parseNames($langs, static fn (string $lang): string => $setting('siteName' . ucfirst($lang), 'WGE_SITE_NAME_' . strtoupper($lang)));
if (is_string($names)) {
    return $refuse('siteNameEn, siteNameJa (WGE_SITE_NAME_EN, WGE_SITE_NAME_JA): ' . $names);
}
// The site's icon, share picture and pages' type (site.md §10): a site's only.
$share = $siteName === '' ? [] : Site::parseShare($setting('siteIcon', 'WGE_SITE_ICON'), $setting('siteImage', 'WGE_SITE_IMAGE'), $setting('sitePageType', 'WGE_SITE_PAGE_TYPE'));
if (is_string($share)) {
    return $refuse('siteIcon, siteImage, sitePageType (WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE): ' . $share);
}
$sitePages = $siteName === '' ? null : new Site($siteName, json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR), $langs, $share, $names);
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
// The site's time zone: publishing at a set time (below) and the times e-mail notices say.
$timeZone = $setting('timeZone', 'WGE_TIME_ZONE') ?: Schedules::DEFAULT_TIME_ZONE;
if (!Schedules::validTimeZone($timeZone)) {
    return $refuse('the time zone (timeZone / WGE_TIME_ZONE) must be one PHP knows, such as Asia/Tokyo');
}
// Telling people by e-mail that a form took a message, once admins turn it on in the list of
// messages (mail.md): sent from mailFrom, else noreply@ the site's domain.
$mailFrom = $setting('mailFrom', 'WGE_MAIL_FROM');
if ($mailFrom !== '' && !Mail::validAddress($mailFrom)) {
    return $refuse('mailFrom (WGE_MAIL_FROM) must be a plain e-mail address, such as noreply@example.com');
}
$notices = $origins !== null && $base !== null && $siteUrl !== null
    ? new FormNotices($db, new Mail(Mail::fromSetting($mailFrom, $siteUrl), $siteName ?: $blogTitle), $siteName ?: ($blogTitle ?: (string) parse_url($siteUrl, PHP_URL_HOST)), $origins[0] . $base . '/editor/inquiries.html', $timeZone)
    : null;
// Contact forms (forms.md): sent to the editor's address and answered with the site's own pages, so
// only with the site's address; without it the forms say they cannot be sent.
$forms = $origins !== null && $base !== null && $siteUrl !== null
    ? new Forms($db, $format, $renderer, $site, $siteUrl, $origins[0] . $base, $origins, $langs, notices: $notices)
    : null;
// Plugins' scripts only where the site is on an origin of its own, or where the operator said so
// (§8.3); from the command line without the editor's address, as if it shared it (the safe side).
$viewerScripts = ($origins !== null && Standalone::siteApart($siteUrl, $origins)) || $setting('sameOriginScripts', 'WGE_SAME_ORIGIN_SCRIPTS') === '1';
// The plugins, read as trusted-front.php reads them (plugins.md), with those that come with WGE
// (§9): only admins turn one on (Standalone::ROUTES). Where only WGE's own scripts may run, those
// are written with the bytes checked against what WGE ships.
$plugins = $sitePages !== null && (is_dir($data . '/plugins') || is_dir($packages . '/plugins')) ? Plugins::open($db, $data . '/plugins', $declared, $packages . '/plugins', !$viewerScripts) : null;
if ($plugins !== null) {
    $types = $plugins->resolve()['data'];
}
// The Host headers are the setting's, never the request's (DNS rebinding, server.md §2.2).
$hosts = $origins === null ? [] : array_map(Standalone::hostOf(...), $origins);
// Publishing at a set time, in the site's time zone, and cron (docs/design/operations.md). The
// command to register is the command line's PHP and the file the web runs first (index.php on a
// rental server), with --cron; the screen shows it to admins.
$schedules = new Schedules($db, $timeZone);
$cron = new Cron($db, $data, command: $cli ? [] : Cron::command(PHP_BINARY, PHP_BINDIR, PHP_VERSION, (string) (get_included_files()[0] ?? __FILE__), $home === null));
// The backups, in the data folder (operations.md §3): cron takes one a day unless backups: false
// (WGE_BACKUPS=0) says not to; admins take one and put one back from the screen either way.
$daily = $home !== null ? ($file['backups'] ?? true) : !in_array(strtolower(trim((string) getenv('WGE_BACKUPS'))), ['0', 'off', 'false', 'no'], true);
if (!is_bool($daily)) {
    return $refuse('settings.php: backups must be true or false');
}
$backups = new Backups($db, $data, $site, $timeZone, deny: Htaccess::denyAll(), daily: $daily);
$api = new Api($db, $site, $format, $renderer, hosts: $hosts, siteUrl: $siteUrl, blog: $blog, site: $sitePages, data: $types, plugins: $plugins, schedules: $schedules, cron: $cron, backups: $backups, design: $design, formAction: $forms === null ? null : $forms->actionFor(...));
if ($cli && ($args[0] ?? '') === '--cron') {
    // A restore the server stopped before the site's folder agreed is settled first (operations.md §3.2).
    $report = $cron->run($api, static function () use ($api, $backups, $notices): array {
        $done = $api->finishRestore() + $backups->cronStep();
        // The forms' messages that waited for the hour's e-mail notices, told of together (mail.md §4.3).
        $told = $notices?->cronStep() ?? [];
        $errors = array_merge($done['errors'] ?? [], $told['errors'] ?? []);
        return ($errors === [] ? [] : ['errors' => $errors]) + $done + $told;
    });
    // Another run holds the lock: it does the work.
    if ($report === null) {
        exit(0);
    }
    // A page published now gets the site's folder its block, as one published from the screen (§8.2).
    if (array_filter($report['published'] ?? [], static fn (array $p): bool => $p['ok']) !== [] && is_dir($site)) {
        Htaccess::ensureSite($site, $siteHtaccess, $skip, $api->notFoundAddress());
    }
    foreach ($report['errors'] ?? [] as $error) {
        fwrite(STDERR, 'wge: ' . $error . "\n");
    }
    exit(($report['errors'] ?? []) === [] ? 0 : 1);
}
if ($cli && ($args[0] ?? '') === '--rebuild') {
    $ids = $api->rebuildSite();
    $forms?->writePages();
    fwrite(STDOUT, 'wge: wrote ' . count($ids) . " published pages again, with the contents page and style.css\n" . siteHtaccessNote($site, $siteHtaccess, $skip, $api->notFoundAddress()));
    exit(0);
}
if ($cli) {
    $refuse('run it with PHP\'s built-in server (php -S 127.0.0.1:8080 packages/server/standalone-entry.php), or with --add-admin <name>, --reset-2fa <name>, --rebuild or --cron');
}
$standalone = new Standalone(
    $accounts,
    $api,
    $db,
    $packages,
    $site,
    $origins,
    $data . '/audit.jsonl',
    copySamples: $blog === null && $sitePages === null,
    // The editor's preview has the design too (design.md §7); without one, the theme as before.
    theme: $design->live() === null ? $theme : $design->theme(),
    base: $base,
    // Plugins' scripts only where the site is on an origin of its own, or where the operator said so (§8.3).
    viewerScripts: $viewerScripts,
    passphraseFile: $data . '/' . Standalone::PASSPHRASE_FILE,
    probes: $accounts->hasUsers() ? [] : probes($data, $home ?? $packages),
    siteHtaccess: $siteHtaccess,
    siteHtaccessSkip: $skip,
    forms: $forms,
    secondFactorRequired: $secondFactor === 'required',
    secondFactorResetFile: $data . '/reset-second-factor.txt',
    // The same plugins as Api's: WGE's own are told by the bytes read once, here (plugins.md §9).
    plugins: $plugins,
);
[$status, $replyHeaders, $out] = $standalone->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $_SERVER['REQUEST_URI'] ?? '/',
    (string) file_get_contents('php://input'),
    Standalone::headersFrom($_SERVER, function_exists('getallheaders') ? getallheaders() : null),
);
http_response_code($status);
foreach ($replyHeaders as $name => $value) {
    header($name . ': ' . $value);
}
echo $out;
return true;

/**
 * While the first admin is being made: addresses of WebGenEngine's own files when they are inside
 * the public folder (DOCUMENT_ROOT), for the setup page to fetch and find refused (requirements R7).
 * A small file of no worth is put in the data folder for it.
 *
 * @return list<string>
 */
function probes(string $data, string $home): array
{
    $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($root === false || $root === '' || !is_dir($data)) {
        return [];
    }
    $probe = $data . '/probe.txt';
    if (!is_file($probe)) {
        @file_put_contents($probe, "WebGenEngine: this file must not be readable from a browser\n");
    }
    $out = [];
    foreach ([$probe, $home . '/settings.php', $home . '/server/Accounts.php', $home . '/packages/server/Accounts.php'] as $file) {
        $real = realpath($file);
        if ($real !== false && str_starts_with($real, rtrim($root, '/') . '/')) {
            $out[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen(rtrim($root, '/'))));
        }
    }
    return $out;
}

// The site's .htaccess block, put in place from the command line too (the first admin may come from
// --add-admin, §8.2), and what became of it; nothing while the site's folder is not there yet.
// $notFound: Api::notFoundAddress, or false to keep what the block has (site.md §11).
function siteHtaccessNote(string $site, bool|string $mode, array $skip, string|false|null $notFound): string
{
    if (!is_dir($site)) {
        return '';
    }
    $r = Htaccess::ensureSite($site, $mode, $skip, $notFound);
    return match ($r['state']) {
        'written', 'kept' => "wge: the site's folder has the .htaccess block: no script runs there\n",
        'skipped' => "wge: the site's folder has scripts of its own (" . implode(', ', $r['scripts'] ?? []) . "); the .htaccess block was not written, so they keep running. siteHtaccess: true writes it anyway\n",
        'failed' => "wge: the .htaccess block could not be written in the site's folder\n",
        default => '',
    };
}

// One line of standard input, without its line end; typed without being shown when it is a terminal.
function readPassword(string $prompt): ?string
{
    $tty = stream_isatty(STDIN);
    $quiet = $tty && function_exists('shell_exec');
    if ($tty) {
        fwrite(STDERR, $prompt);
    }
    if ($quiet) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($quiet) {
        shell_exec('stty echo 2>/dev/null');
        fwrite(STDERR, "\n");
    }
    return $line === false ? null : rtrim($line, "\r\n");
}
