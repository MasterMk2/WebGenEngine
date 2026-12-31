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
//   editionUrl         where each edition kept in its own folder of the site is seen, at an address of
//                      its own: https://{folder}.example.com/ ({folder} once, as the whole first name of
//                      the host; the path / alone; lower case). The web server serves siteDir/<folder>/
//                      as that host's files, nothing else (no script, nor the editor). Needs siteUrl. A
//                      folder whose host would be the site's (www. or not) or the editor's stays in its
//                      folder of the site. WebGenEngine writes the old addresses' 301 lines of the live
//                      one in the block of its folder's .htaccess (Apache reads it as that host's).
//                      After setting, changing or taking it away, run --rebuild
//                      (editions.md §14.11, docs/design/standalone-editions.md §0.6, §0.7). Default: none
//                      (each edition in its folder of the site, siteUrl/<folder>/)
//   siteName, blogTitle  as WGE_SITE_NAME and WGE_BLOG_TITLE below
//   siteLangs          as WGE_SITE_LANGS below
//   siteNameEn, siteNameJa  as WGE_SITE_NAME_EN and WGE_SITE_NAME_JA below
//   siteIcon, siteImage, sitePageType  as WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE below
//   siteVerification, siteAnalytics  as WGE_SITE_VERIFICATION and WGE_SITE_ANALYTICS below
//   siteTagManager     as WGE_SITE_TAG_MANAGER below
//   sameOriginScripts  true lets plugins' scripts run on a site that shares the editor's origin (§8.3);
//                      without it, only those that come with WebGenEngine, as it ships them (plugins.md §9)
//   rawHtml            true lets admins publish an Html box's content as written, each content they
//                      trust (scripts, iframes…), where the site is apart from the editor's origin
//                      (never by sameOriginScripts; rendering.md §7.23);
//                      without it, every Html box is sanitized. Turned off: --rebuild writes them all again
//   siteHtaccess       the site's .htaccess block: "auto" (default: not over scripts the site has of its
//                      own), true (always) or false (never) (§8.2)
//   sameOriginPasskeys true lets people sign in with passkeys where the site shares the editor's origin
//                      (default: only where the site is apart; docs/design/passkey.md §2.4)
//   (contact forms need no setting of their own: they send to editorUrl and answer with siteUrl, forms.md)
//   mailFrom           the address e-mail is sent from: the notices that a form took a message, which
//                      admins turn on in the list of messages, and those people take of a sign-in from a
//                      new browser and of requests to publish (default: smtp's user when it is an address,
//                      else noreply@ the site's domain, siteUrl's host without "www."; docs/design/mail.md)
//   smtp               e-mail through an SMTP server in place of PHP's mail(): ['host' => …, 'port' => 587,
//                      'security' => 'starttls' or 'tls', 'user' => …, 'password' => …, 'timeout' => 10]
//                      (default: none; always encrypted, the certificate always checked; mail.md §16).
//                      In place of 'password', 'passwordFile' => an absolute path: the password is read
//                      from that file, kept out of WebGenEngine's folder (one line; mail.md §16.5)
//   externalLogin      signing in with another provider's accounts (OpenID Connect): ['issuer' => …,
//                      'clientId' => …, 'clientSecretFile' => the absolute path of a file holding the
//                      client's secret (read as passwordFile is), 'label' => the button's words,
//                      'idTokenAlg' => 'ES256', 'RS256', 'ES384' or 'ML-DSA-87', 'scopes' => ['openid', 'profile'],
//                      'requireAmr' => ['mfa'], 'maxAge' => 600, 'roleClaim' => 'roles',
//                      'roles' => [claim's value => 'admin', 'editor' or 'writer']]
//                      (default: none; docs/design/external-login.md §2)
//   secondFactor       "required" (default): everyone signs in with a code from an authenticator app
//                      too, and sets it up first; "optional": each person decides (§10)
//   trustedProxies     the fronts (a cache, a load balancer) whose X-Forwarded-For says where a request
//                      comes from, for the limit on sign-ins by source: addresses and CIDRs, such as
//                      ['198.51.100.0/24'] (default: none; only REMOTE_ADDR is read; standalone.md §4.4.1)
//   data               folder of the data (default: WGE_HOME/data)
//   database           MySQL or MariaDB in place of SQLite: ['driver' => 'mysql', 'host' => …, 'name' => …,
//                      'user' => …, 'password' => …, 'prefix' => 'wge_'] (default: null, SQLite in the data
//                      folder; docs/design/mysql.md §3.1). In place of 'password', 'passwordFile' => an
//                      absolute path: the password is read from that file, kept out of WebGenEngine's folder
//   timeZone           the site's time zone for publishing at a set time (default: Asia/Tokyo;
//                      docs/design/operations.md); '' leaves it to admins on the site settings
//                      screen (docs/design/site-settings.md §12)
//   backups            false stops the daily backups cron takes (default: true; operations.md §3)
//   autoUpdate         WebGenEngine's own updates, signed (docs/design/updates.md): "patch" (default:
//                      cron switches to a release of the same x.y by itself, admins to others), "all",
//                      "manual" (admins only) or "off" (never looked for)
// After an update, WGE_HOME is the new version's folder, WebGenEngine's folder's versions/<name>/:
// settings.php and the data stay in WebGenEngine's folder (Updates::kitOf).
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
//   WGE_EDITION_URL as editionUrl above (cron and --rebuild with the same value: else each writes the
//                   editions' addresses its own way)
//   WGE_BLOG_TITLE  when set, the site is a blog with this name (docs/design/blog.md)
//   WGE_SITE_NAME   when set, the site is pages written where their paths say (docs/design/site.md)
//   WGE_SITE_LANGS  with a site name, its languages, the main one first: ja,en or en,ja (docs/design/i18n.md)
//   WGE_SITE_NAME_EN, WGE_SITE_NAME_JA  with languages, the site's name in one other than the main one
//   WGE_SITE_ICON, WGE_SITE_IMAGE, WGE_SITE_PAGE_TYPE  with a site name, its icon and share picture
//                   (/img/x.png or an http(s) address) and "article" for og:type (docs/design/site.md §10)
//   WGE_SITE_VERIFICATION  Search Console's token (the content of its google-site-verification tag),
//                   written in the head of the site's top page (docs/design/analytics.md)
//   WGE_SITE_ANALYTICS  Google Analytics' measurement ID (G-…): every published page loads Google's tag.
//                   Only where plugins' scripts may run (WGE_SAME_ORIGIN_SCRIPTS below, standalone.md §8.3)
//   WGE_SITE_TAG_MANAGER  Google Tag Manager's container ID (GTM-…): every published page loads the
//                   container, as Google Analytics' tag is loaded and where it may be; never with
//                   WGE_SITE_ANALYTICS (docs/design/tag-manager.md)
//   WGE_SAME_ORIGIN_SCRIPTS  "1" as sameOriginScripts above
//   WGE_RAW_HTML    "1" as rawHtml above
//   WGE_SAME_ORIGIN_PASSKEYS  "1" as sameOriginPasskeys above
//   WGE_SITE_HTACCESS  auto, always or never, as siteHtaccess above
//   WGE_TIME_ZONE   as timeZone above
//   WGE_BACKUPS     0 as backups: false above
//   WGE_SECOND_FACTOR  required (default) or optional, as secondFactor above
//   WGE_TRUSTED_PROXIES  as trustedProxies above, separated by commas
//   WGE_MAIL_FROM   as mailFrom above
//   WGE_SMTP_FILE   a PHP file that returns smtp above (the password is never an environment variable)
//   WGE_EXTERNAL_LOGIN_FILE  a PHP file that returns externalLogin above
//
// Where settings.php (or the environment) leaves siteName, blogTitle, siteLangs, siteNameEn/Ja,
// siteIcon, siteImage, sitePageType, siteVerification, siteAnalytics or siteTagManager empty, admins choose them on
// the screen ("サイトの設定"), kept
// in the data folder's site.json; a value written here always comes first, and the screen shows it
// read only (docs/design/site-settings.md).
// Either way, a theme of the site's own goes in the data folder as theme.json, a site's data types
// as types.json (both may be changed on the screen too: "テーマ", "データの型"), its plugins in
// plugins/<id>/, and the passphrase for making the first admin from the screen in first-admin.txt
// (§8.4). The plugins that come with WebGenEngine (packages/plugins) are listed without being copied
// there (plugins.md §9). From the command line (with the same settings):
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
//   php packages/server/standalone-entry.php --import-wxr <file> [--links <links.json>] [--yoast <yoast.json>] [--aioseo <aioseo.json>] [--forms <forms.json>] [--dry-run]
//       takes a WordPress export in: its posts and pages as drafts (docs/design/wp-import.md); --dry-run
//       only says what it would make; --links names the migration plugin's table of addresses, so that
//       links to the posts and pages of its other files go to their new addresses too (§12.1); --yoast
//       its Yoast SEO's data, the descriptions and titles as Yoast writes them out (§12.2); --aioseo its
//       All in One SEO's, the same (§12.7); --forms the
//       forms the editor's core made of its Contact Form 7's (cf7-core.mjs toImport, as JSON: not in the
//       zip), put where the pages show them (wp-plugin-data.md §2.5). The report is on the screen
//       "WordPress からインポート"
//   php index.php --db-export <folder>   writes the site's tables' rows in a folder made new there
//       (not in the published site nor beside it; it holds what signs people in, their second step's
//       secrets too), to move the site between SQLite and MySQL or MariaDB or to another server
//       (docs/design/mysql.md §4.2); says the folder inside it to give --db-import
//   php index.php --db-import <folder> [--replace]   puts the tables of such a folder in, all
//       checked first, in one transaction; --replace replaces the rows there are, the people and
//       their second step among them. An export alone: a backup's folder is refused
//   php index.php --restore-backup <name>   puts a backup of data/backups/ back as the screen does
//       (the people, their second step and the plugins' approvals as they are now), for when the
//       screen cannot be opened (standalone.md §8.8)
//   php index.php --accept-htaccess public|site|site-configs|above   on a rental server's kit: what
//       changed outside WebGenEngine's block of the editor's or the site's .htaccess, in the
//       .htaccess, .user.ini, php.ini and links below the site's folder, or in the .htaccess of the
//       folders above both, accepted as it is now (what the security screen cannot show whole;
//       docs/design/security-status.md §4.8)
//   php index.php --measure-limits   measures the command line's PHP again (cron's): how long it may
//       run and how much memory it may take, written to the data folder's php-limits-cli.json; the
//       web's PHP is measured again on the operations screen (docs/design/installer.md §16.1)
// On a rental server only (index.php, docs/design/updates.md):
//   php <public folder>/index.php --update     looks for a new version now and switches to it,
//       whatever autoUpdate says (the operator asks)
//   php <public folder>/index.php --rollback   back to the version before the one running
//   (--self-check <data folder> <site folder> is the updater's trial of a version, on copies)

declare(strict_types=1);

// No answer from here is kept by a cache in front (requirements R6), not even PHP's own 500 for an
// error nothing catches: said before anything that could fail. The answers below say it again; only
// the editor's code, the same for everyone, says no-cache, private with its ETag in its place: kept by
// the browser alone, and asked again before each use (EditorFiles, standalone.md §7.2).
if (PHP_SAPI !== 'cli') {
    header('Cache-Control: no-store, private');
}

// Small files only, before the settings are read: where the editor is, and its code answered before
// anything else (EditorFiles, docs/design/standalone.md §7.2). The large ones are read after.
require_once __DIR__ . '/EditorPlace.php';
require_once __DIR__ . '/StaticFiles.php';
require_once __DIR__ . '/EditorFiles.php';

use WebGenEngine\Server\AccessKeys;
use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Db;
use WebGenEngine\Server\EditorFiles;
use WebGenEngine\Server\EditorPlace;
use WebGenEngine\Server\Editions;
use WebGenEngine\Server\EditionSwitch;
use WebGenEngine\Server\ExternalLogin;
use WebGenEngine\Server\FormRules;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\Limits;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\MovedPages;
use WebGenEngine\Server\MysqlOutage;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\Passkeys;
use WebGenEngine\Server\PluginAdopt;
use WebGenEngine\Server\PluginFiles;
use WebGenEngine\Server\Redirects;
use WebGenEngine\Server\Rewrites;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Security;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\SiteSource;
use WebGenEngine\Server\Smtp;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Updates;
use WebGenEngine\Server\Words;
use WebGenEngine\Server\WpImport;
use WebGenEngine\Server\WpThemeParts;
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

// The settings: WGE_HOME/settings.php when index.php named the folder (a rental server), else the
// environment. After an update, WGE_HOME is a version kept in WebGenEngine's folder ($kit), where
// settings.php and the data stay (updates.md §4).
$home = defined('WGE_HOME') ? (string) constant('WGE_HOME') : null;
$kit = $home === null ? null : EditorPlace::kitOf($home);
$file = [];
if ($kit !== null) {
    $file = is_file($kit . '/settings.php') ? (static fn (string $f): mixed => require $f)($kit . '/settings.php') : null;
    if (!is_array($file)) {
        return $refuse('settings.php must return the settings as an array');
    }
}
// The updater's trial of this version (updates.md §5): the data and the site are copies, in folders
// of the check's own, never the site's. A backup of rows (MySQL's, mysql.md §4.2) comes as --rows=,
// which fill a database of the check's own; on MySQL, tables of a throwaway prefix of the updater's
// (--db-prefix=), which it takes away after.
$check = $cli && $home !== null && ($args[0] ?? '') === '--self-check' ? [(string) ($args[1] ?? ''), (string) ($args[2] ?? '')] : null;
$checkMore = [];
foreach ($check === null ? [] : array_slice($args, 3) as $more) {
    if ($checkMore === null || preg_match('/^--(rows|db-prefix)=(.+)$/D', (string) $more, $m) !== 1 || isset($checkMore[$m[1]])) {
        $checkMore = null;
        break;
    }
    $checkMore[$m[1]] = $m[2];
}
if ($check !== null && ($checkMore === null || count($args) < 3 || !is_dir($check[0]) || !is_dir($check[1]) || (isset($checkMore['rows']) && !is_dir($checkMore['rows'])) || (isset($checkMore['db-prefix']) && !isset($checkMore['rows'])))) {
    return $refuse('usage: php index.php --self-check <data folder> <site folder> [--rows=<folder> [--db-prefix=<prefix>]] (the updater runs it)');
}
$setting = static function (string $key, string $env) use ($home, $file): string {
    $value = $home !== null ? ($file[$key] ?? '') : getenv($env);
    return is_bool($value) ? ($value ? '1' : '') : (is_string($value) ? trim($value) : '');
};

$packages = dirname(__DIR__);
$dataSetting = $setting('data', 'WGE_DATA');
// settings.php's data as a relative path: from WebGenEngine's folder, as the guard in index.php reads
// it (updates.md §6), never from wherever PHP runs (cron and the web run from different folders).
if ($check === null && $home !== null && $kit !== null && $dataSetting !== '' && preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $dataSetting) !== 1) {
    $dataSetting = $kit . '/' . $dataSetting;
}
$data = $check[0] ?? ($dataSetting ?: ($kit !== null ? $kit . '/data' : __DIR__ . '/data'));
$site = $check[1] ?? ($setting('siteDir', 'WGE_SITE_DIR') ?: ($home !== null ? '' : $data . '/site'));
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
$skip = array_values(array_unique(array_filter([$kit, $home, $data, $home !== null && isset($_SERVER['SCRIPT_FILENAME']) ? dirname((string) $_SERVER['SCRIPT_FILENAME']) : null])));
// The site in the editor's own public folder would put the site's .htaccess block in place of the
// editor's, and index.php would be refused from then on (§8.1): the site needs a folder of its own.
$siteReal = realpath($site);
foreach ($skip as $folder) {
    if ($siteReal !== false && $siteReal === realpath($folder)) {
        return $refuse('the site\'s folder (siteDir) is the editor\'s public folder or WebGenEngine\'s own; give the site a folder of its own');
    }
}
// Where people open the editor: its origins, and the folder it is in on its host (refused below,
// after the command line's tasks, which may not know it).
if ($home !== null) {
    $at = EditorPlace::editorAt($setting('editorUrl', ''));
    [$origins, $base] = $at === null ? [null, null] : [[$at[0]], $at[1]];
} else {
    $origins = EditorPlace::origins($setting('', 'WGE_ORIGIN'));
    $base = EditorPlace::base($setting('', 'WGE_BASE'));
}
// The database (docs/design/mysql.md): SQLite in the data folder, or settings.php's database (MySQL
// or MariaDB, D13); one written wrong is refused, before anything is made there. The tests' constant
// WGE_TEST_DATABASE, defined before this file is read (test-db-open.php, as the command line's
// auto_prepend_file), names their server without settings.php; it is read only without WGE_HOME
// (a server's index.php defines WGE_HOME), and nothing on a server defines it.
$testDatabase = $home === null && defined('WGE_TEST_DATABASE') ? constant('WGE_TEST_DATABASE') : null;
$database = $home !== null ? ($file['database'] ?? null) : $testDatabase;
// The editor's code (scripts, stylesheets, words, the schema: the same for everyone), answered here,
// before the large files are read, the database opened or the cookie read (EditorFiles, standalone.md
// §7.2), and as Standalone would answer it. Only where the settings read so far are right: else on
// as before, to the 503 below. A request it does not answer goes on as before. The tests' constant
// WGE_TEST_NO_EARLY_FILES (test-editor-files.php, defined in the router of a php -S of theirs) has it
// go the whole way, to be compared with this; read only without WGE_HOME, as WGE_TEST_DATABASE.
// /e/<id>/ gives it too where the data folder has editions (EditorFiles::editionsAt): Standalone is told
// the same, so that the two never differ.
$editionCode = EditorFiles::editionsAt($data, $database);
if (!$cli && $origins !== null && $base !== null && !($home === null && defined('WGE_TEST_NO_EARLY_FILES'))) {
    $codeFile = EditorFiles::early($packages, $_SERVER, function_exists('getallheaders') ? getallheaders() : null, array_map(EditorPlace::hostOf(...), $origins), $base, $editionCode);
    if ($codeFile !== null) {
        http_response_code($codeFile[0]);
        foreach ($codeFile[1] as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $codeFile[2];
        return true;
    }
}

// The language of what is answered (admin-english.md §4.3, §30): the request's, before anything is read
// that may say something is wrong (the plugins, the data types); a command's is WGE_LANG (ja or en, §4.5).
require_once __DIR__ . '/Words.php';
\WebGenEngine\Server\Words::speak($cli
    ? \WebGenEngine\Server\Words::in((string) getenv('WGE_LANG'))
    : \WebGenEngine\Server\Words::forServer($_SERVER));

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
// MySQL or MariaDB, where settings.php names one (Db::open; docs/design/mysql.md), and the tables it
// makes beforehand (the catalog, §2.4).
require __DIR__ . '/MysqlDb.php';
require __DIR__ . '/Schema.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/PluginUi.php';
require __DIR__ . '/Forms.php';
require __DIR__ . '/Mail.php';
require __DIR__ . '/FormNotices.php';
// The forms' rules (docs/design/rules.md).
require __DIR__ . '/FormRules.php';
// The people's own e-mail notices, and SMTP (mail.md §12–§16).
require __DIR__ . '/Notices.php';
require __DIR__ . '/Smtp.php';
// A secret read from a file of its own (smtp's passwordFile, externalLogin's clientSecretFile).
require __DIR__ . '/SecretFile.php';
// The notices sent once the answer is out (mail.md §22).
require __DIR__ . '/Outbox.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';
// The site's settings, theme and data types from the screen (site-settings.md): checked as an edition's.
require __DIR__ . '/Editions.php';
// An edition made as a copy of another (standalone-editions.md §3, editions.md §8).
require __DIR__ . '/EditionCopy.php';
require __DIR__ . '/SiteFiles.php';
require __DIR__ . '/SiteAdmin.php';
// The security status, and WebGenEngine's own files checked against the kit's list (security-status.md).
require __DIR__ . '/Integrity.php';
require __DIR__ . '/Security.php';
// The uploaded files listed to be chosen again (media.md).
require __DIR__ . '/Media.php';
// Signing in with a passkey (docs/design/passkey.md).
require __DIR__ . '/Passkeys.php';
// People's AI agents: their access keys and the way in over MCP (docs/design/mcp.md).
require __DIR__ . '/AccessKeys.php';
require __DIR__ . '/Proposals.php';
require __DIR__ . '/Mcp.php';
// Signing in with another provider's account (external-login.md).
require __DIR__ . '/ExternalLogin.php';
// The site's source as a zip, taken out and put back as drafts (site-export.md).
require __DIR__ . '/Zip.php';
require __DIR__ . '/SiteSource.php';
// A plugin as a zip, taken out and added from the screen (nocode-plugins.md §4.3, §4.4).
require __DIR__ . '/PluginFiles.php';
require __DIR__ . '/PluginAdopt.php';
// Taking a WordPress export in (wp-import.md), with ACF's values (wp-plugin-data.md §9.11).
require __DIR__ . '/Wxr.php';
require __DIR__ . '/WpContent.php';
require __DIR__ . '/PhpSerialized.php';
require __DIR__ . '/WpData.php';
require __DIR__ . '/WpImport.php';
// WebGenEngine's own updates, signed (updates.md).
require __DIR__ . '/Updates.php';
// Old addresses sent on to where their pages are now (redirects.md).
require __DIR__ . '/Redirects.php';
// A block theme's header and footer made the site's drafts (theme-import.md §11).
require __DIR__ . '/WpThemeParts.php';


// The fronts trusted to say where a request comes from (X-Forwarded-For), for the limit on sign-ins
// by source (standalone.md §4.4.1): none unless the operator names them.
$proxies = $home !== null ? ($file['trustedProxies'] ?? []) : (string) getenv('WGE_TRUSTED_PROXIES');
$proxies = is_string($proxies) || is_array($proxies) ? Accounts::proxies($proxies) : null;
if ($proxies === null) {
    return $refuse('trustedProxies (WGE_TRUSTED_PROXIES) must be addresses or CIDRs, such as 198.51.100.0/24');
}
// Its password may be in a file of its own, passwordFile (mysql.md §3.1; as smtp's, mail.md §16.5):
// read here on every start (cron's and the updater's self-check's too), never from inside the
// site's folder; the reason it is refused never has the password in it.
[$database, $databaseWhy] = \WebGenEngine\Server\MysqlDb::passwordFromFile($database, [$site]);
if ($databaseWhy !== null) {
    return $refuse($databaseWhy);
}
// settings.php's as it is, checked below (a site's prefix never one of the throwaway ones').
$siteDatabase = $database;
// A self-check on MySQL works on tables of its own (a throwaway prefix of the updater's, of its form,
// never the site's own prefix), filled from a backup's rows: never on the site's tables.
if ($check !== null && ($database !== null || isset($checkMore['db-prefix']))) {
    $throwaway = (string) ($checkMore['db-prefix'] ?? '');
    if (!is_array($database) || preg_match(\WebGenEngine\Server\MysqlDb::THROWAWAY, $throwaway) !== 1 || $throwaway === (string) ($database['prefix'] ?? \WebGenEngine\Server\MysqlSql::DEFAULT_PREFIX)) {
        return $refuse('self-check: on MySQL, only on the tables of a throwaway prefix of the updater\'s (--db-prefix=), filled from a backup\'s rows (--rows=), never on the site\'s own');
    }
    $database = ['prefix' => $throwaway] + $database;
}
$databaseProblem = Db::databaseProblem($siteDatabase);
if ($databaseProblem !== null) {
    return $refuse($databaseProblem);
}
// A PHP that cannot connect to one is the server's setting, not the database not reached (below).
if ($database !== null && !in_array('mysql', \PDO::getAvailableDrivers(), true)) {
    return $refuse('settings.php: database names MySQL or MariaDB, but this PHP has no pdo_mysql (docs/design/mysql.md)');
}
if (!is_dir($data)) {
    mkdir($data, 0775, true);
}
try {
    $db = Db::open($data, $database);
} catch (\PDOException $e) {
    // A self-check whose database the server would not open (its limit of connections, not reached,
    // full; Updates::serverWouldNot): its copy of the data not made ready, not the version's failure
    // (Updates::NOT_PREPARED). Anything else (the version's own making of its tables) fails it, as
    // before; on MySQL said with the error's number alone. The server's words are not said (they
    // name the user and the host), and no outage of the site's is noted for a check's copy.
    if ($check !== null) {
        if (Updates::serverWouldNot($e->getMessage())) {
            fwrite(STDERR, Updates::NOT_PREPARED . "its database could not be opened\n");
            exit(Updates::NOT_PREPARED_CODE);
        }
        if ($database !== null) {
            fwrite(STDERR, 'wge: self-check: its database refused it (error ' . MysqlOutage::code($e) . ")\n");
            exit(1);
        }
        throw $e;
    }
    if ($database === null) {
        throw $e;
    }
    // MySQL or MariaDB not reached (mysql.md §3.7): noted in the data folder for the security status
    // screen (MysqlOutage), and said with the server's error number alone, never its words (they
    // name the user and the host). Cron ends with an error; the editor and the API answer 503.
    $code = MysqlOutage::note($data, $e, (int) floor(microtime(true) * 1000));
    if ($cli) {
        fwrite(STDERR, "wge: the database (MySQL or MariaDB) could not be reached (error {$code}); nothing was done\n");
        exit(1);
    }
    error_log("wge: the database (MySQL or MariaDB) could not be reached (error {$code})");
    http_response_code(503);
    header('Cache-Control: no-store, private');
    header('Retry-After: 60');
    $asked = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    // The site's visitors (a form sent, a page's link to look at): in Japanese, as before; what they are
    // told is not in the language of a request (admin-english.md §30.2).
    // (The way after the editor's own folder, which may have such a name itself.)
    $way = $base !== null && str_starts_with($asked, $base . '/') ? substr($asked, strlen($base)) : $asked;
    $said = preg_match('#^(?:/index\.php)?(?:/e/[^/]+)?/(?:api/forms|preview)/#', $way) === 1 ? Words::in('ja') : Words::now();
    $words = $said->t('site.database.unreachable', ['code' => $code]);
    if (str_contains($asked, '/api/')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'reason' => 'database-unreachable', 'message' => $words], JSON_UNESCAPED_UNICODE), "\n";
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $words, "\n";
    }
    return true;
}
// Sign-ins counted by where they come from too (standalone.md §4.4.1): '' on the command line.
$accounts = new Accounts($db, source: $cli ? '' : Accounts::sourceOf($_SERVER, $proxies));

// The self-check's own database filled from the backup's rows (--rows; Updates::fillCheck), before
// anything reads it: rows it cannot read back or does not know fail the version; the server
// refusing them (its limits, a full disk) is its copy not made ready.
if ($check !== null && isset($checkMore['rows'])) {
    $unfilled = Updates::fillCheck($db, $checkMore['rows']);
    if ($unfilled !== null && !$unfilled['prepared']) {
        fwrite(STDERR, Updates::NOT_PREPARED . "the database refused the backup's rows\n");
        exit(Updates::NOT_PREPARED_CODE);
    }
    if ($unfilled !== null) {
        return $refuse('self-check: ' . $unfilled['reason']);
    }
}

// Every table written to a folder, or put in from one (docs/design/mysql.md §4.2): to move the site
// between SQLite and MySQL or MariaDB, or to another server. The rows alone; the site's files and
// the data folder's go as files.
if ($cli && in_array($args[0] ?? '', ['--db-export', '--db-import'], true)) {
    $folder = (string) ($args[1] ?? '');
    $replace = $args[0] === '--db-import' && ($args[2] ?? null) === '--replace';
    if ($folder === '' || str_starts_with($folder, '--') || count($args) !== ($replace ? 3 : 2)) {
        $refuse('usage: php index.php --db-export <folder> (the site\'s tables written in a folder made new there, never in the published site nor beside it; what signs people in is in it), or --db-import <folder> [--replace] (the tables of an export put in; --replace replaces the rows there are, the people and their second step among them)');
    }
    // --db-import takes an export alone. A backup's folder (its manifest's kind auto, manual, restore
    // or update) is put back with --restore-backup, as the screen does: --db-import would replace the
    // people, their second step and the plugins' approvals with the backup's (Backups::KEPT).
    $manifest = $args[0] === '--db-import' ? json_decode((string) @file_get_contents(rtrim($folder, '/') . '/manifest.json'), true) : null;
    $given = is_array($manifest) && is_string($manifest['kind'] ?? null) ? $manifest['kind'] : null;
    $done = match (true) {
        $args[0] === '--db-export' => Backups::export($db, $folder, $site, Htaccess::denyAll(), $data),
        $given !== null && $given !== 'export' => ['ok' => false, 'reason' => 'nothing put in; this is a backup, not an export: put a backup back with --restore-backup <its name>, as the screen does (the people, their second step and the plugins\' approvals stay as they are now)'],
        default => Backups::import($db, $folder, $replace),
    };
    // Done, refused (409) or failed (500): said in the audit log alike, and on one line.
    file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/command-line/' . substr($args[0], 2), 'status' => $done['ok'] ? 200 : (!empty($done['failed']) ? 500 : 409)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    if (!$done['ok']) {
        $refuse(($args[0] === '--db-export' ? 'not written: ' : 'not put in: ') . str_replace("\n", ' ', (string) $done['reason']));
    }
    fwrite(STDOUT, 'wge: ' . ($args[0] === '--db-export' ? 'wrote' : 'put in') . ' ' . count($done['tables']) . ' tables, ' . array_sum($done['tables']) . ' rows' . (isset($done['folder']) ? ' in ' . $done['folder'] : '') . "\n");
    exit(0);
}

if ($cli && ($args[0] ?? '') === '--add-admin') {
    $name = strtolower($args[1] ?? '');
    if (!Accounts::validName($name) || count($args) !== 2) {
        $refuse('usage: php index.php --add-admin <name> (lower-case letters, digits, "-" and "_", 32 at most), the password on standard input');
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
    // The pages are not known here: the block keeps the page for addresses not found it has (site.md
    // §11), and the old addresses' lines (redirects.md §4).
    fwrite(STDOUT, "wge: {$name} can sign in now, as an admin\n" . ($secondFactor === 'required' ? "wge: after the password, {$name} sets up the second step of signing in (an authenticator app)\n" : '') . siteHtaccessNote($site, $siteHtaccess, $skip, false, false));
    exit(0);
}

if ($cli && ($args[0] ?? '') === '--reset-2fa') {
    $name = strtolower($args[1] ?? '');
    if (!Accounts::validName($name) || count($args) !== 2) {
        $refuse('usage: php index.php --reset-2fa <name>');
    }
    if (!$accounts->resetSecondFactor($name)['ok']) {
        $refuse("{$name} is no one here");
    }
    // The browsers known for the sign-in notices are new again too (mail.md §13.1).
    Notices::forget($db, $name);
    file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/api/users/' . $name . '/second-factor', 'status' => 200], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, "wge: {$name}'s second step is taken off, and their sessions ended" . ($secondFactor === 'required' ? "; they set it up again after signing in with their password\n" : "\n"));
    exit(0);
}

// The limits of the command line's PHP measured again (installer.md §16.1): cron's PHP, whose
// max_execution_time and memory_limit are not the web's. Written to a file of its own
// (Limits::CLI_FILE); the web's record, the installer's or the screen's, stays as it is.
if ($cli && ($args[0] ?? '') === '--measure-limits') {
    if (count($args) !== 1) {
        $refuse('usage: php index.php --measure-limits (the command line\'s PHP measured again: how long it may run and how much memory it may take, written to the data folder\'s ' . Limits::CLI_FILE . ')');
    }
    $measured = Limits::in($data)->measureAgain((int) floor(microtime(true) * 1000));
    file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/command-line/measure-limits', 'status' => $measured !== null ? 200 : 500], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    if ($measured === null) {
        $refuse('not measured: the data folder\'s ' . Limits::CLI_FILE . ' could not be written');
    }
    $seconds = $measured['time']['limit'];
    $bytes = $measured['memory']['limit'];
    $can = static fn (?bool $yes, string $what): string => $yes === null ? '' : ($yes ? ', can be ' : ', cannot be ') . $what;
    fwrite(STDOUT, 'wge: measured; time limit ' . ($seconds === 0 ? 'none' : $seconds . ' s') . $can($measured['time']['extend'], 'extended')
        . '; memory limit ' . match (true) { $bytes === null => 'unknown', $bytes === -1 => 'none', default => round($bytes / 1048576) . ' MB' } . $can($measured['memory']['raise'], 'raised')
        . '; written to data/' . Limits::CLI_FILE . "\n");
    exit(0);
}

// Where people open the editor (read above, before the large files): refused here, as it always was.
if (!$cli && ($origins === null || $base === null)) {
    return $refuse($home !== null
        ? 'settings.php: editorUrl must be https://<host>[:port]/[folder/] (http:// only for 127.0.0.1, localhost and [::1]; the folder not ending in e/<name>, the editions\' way)'
        : 'WGE_ORIGIN must be https://<host>[:port] (http:// only for 127.0.0.1, localhost and [::1]), and WGE_BASE a folder such as /cms (not ending in e/<name>, the editions\' way)');
}
$siteUrl = $setting('siteUrl', 'WGE_SITE_URL') ?: null;
if ($siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) !== 1) {
    return $refuse('the site\'s address (siteUrl / WGE_SITE_URL) must be an http:// or https:// address');
}
// Each edition kept in its own folder seen at an address of its own (editions.md §14.11, standalone-
// editions.md §0.6): none, and they are seen in their folders of the site, as before. As trusted-front.php's.
$editionUrl = $setting('editionUrl', 'WGE_EDITION_URL') ?: null;
if ($editionUrl !== null && !Editions::validEditionUrl($editionUrl)) {
    return $refuse('editionUrl (WGE_EDITION_URL) must be http(s)://{folder}.<host>/ ({folder} once, as the whole first name of the host; the path / alone; lower case)');
}
if ($editionUrl !== null && $siteUrl === null) {
    return $refuse('editionUrl (WGE_EDITION_URL) needs siteUrl (WGE_SITE_URL): the site\'s top');
}
// No folder may make the host of the site (by its other usual name too, www. or not: a web server often
// serves both, and a folder named www would send the top on to itself) nor of the editor (editions.md
// §14.11.1 5): such a folder is seen in its folder of the site. Hosts without their ports, as Editions
// compares them. The command line may not know the editor's address (WGE_ORIGIN unset): there only the
// site's are known.
$otherHosts = [];
if (($h = Editions::hostOf($siteUrl)) !== null) {
    $otherHosts['siteUrl (WGE_SITE_URL)'] = $h;
    $otherHosts['siteUrl (WGE_SITE_URL), www'] = str_starts_with($h, 'www.') ? substr($h, 4) : 'www.' . $h;
}
foreach ($origins ?? [] as $i => $o) {
    if (($h = Editions::hostOf($o)) !== null) {
        $otherHosts['editorUrl (WGE_ORIGIN)' . ($i === 0 ? '' : ', ' . ($i + 1))] = $h;
    }
}
unset($h, $i, $o);
// The edition written at the site's root (standalone-editions.md §2.4): the live one. Without the
// ledger, and before a switch, the first, kept in the data folder itself, exactly as always. After one,
// the live edition's own data folder and database: its settings, theme, types, pages, forms, old
// addresses and backups. The people, their sign-ins and the server's own records stay in the first's
// ($data, $db) whichever edition is live. On SQLite only (§1.3); never in an update's self-check,
// whose copy of the data has no editions' folders.
$rootRow = null;
$siteData = $data;
$siteDb = $db;
// The live edition, whichever it is (null: no ledger): how the root is shown follows it (standalone-
// editions.md §3): its pages say noindex when it is shown so; made private, the site at the root is
// written in its private folder, seen at /view/<id>/ by whoever is signed in, and the root keeps the
// pages that say it is stopped.
$rootLive = null;
$rootPrivate = null;
// The live edition's own folder of the site, where it is kept in one (editions.md §14, standalone-
// editions.md §0.5): the site the screens edit is written there, and the site's top is the page that
// sends to the year chosen. Null: written at the root, as always.
$rootFolder = null;
// Where the site at the root is written and seen: the site's folder and address, or, the live edition
// made private, its private folder and the way of viewing it.
$rootSiteDir = $site;
$rootSiteUrl = $siteUrl;
// Whether the live edition in its own folder is seen at an address of its own (editions.md §14.11,
// standalone-editions.md §0.6). The site's .htaccess block (Htaccess::ensureSite: publishing, cron,
// --rebuild, an import, a switch) is then the site's top's, another host's root: it says nothing of the
// edition's page for addresses not found nor of its old addresses, which Api says from that host's "/"
// ("/404.html", "/old/"). The block itself is written all the same.
$rootAway = false;
$viewBase = $origins === null ? null : $origins[0] . $base . '/view/';
if ($database === null && $check === null) {
    $ledger = new Editions($db, $data, $site, $siteUrl, viewBase: $viewBase, editionUrl: $editionUrl, otherHosts: $otherHosts);
    $liveNow = $ledger->exist() ? $ledger->live() : null;
    $rootLive = $liveNow;
    if ($liveNow !== null && Editions::isPrivate($liveNow)) {
        $rootPrivate = $liveNow;
    }
    $rootFolder = $liveNow === null ? null : $ledger->folderOf($liveNow);
    $rootAway = $rootPrivate === null && $rootFolder !== null && $ledger->hostUrlOf($rootFolder) !== null;
    if ($rootPrivate !== null || $rootFolder !== null) {
        $rootSiteDir = $ledger->siteDirOf($liveNow);
        $rootSiteUrl = $ledger->siteUrlOf($liveNow);
    }
    if ($liveNow !== null && !Editions::isFirst($liveNow)) {
        $rootRow = $liveNow;
        $siteData = $ledger->dataOf($liveNow);
        if (!is_file($siteData . '/wge.sqlite')) {
            return $refuse('the live edition ' . $liveNow['id'] . ': its database is missing (' . $liveNow['dir'] . '/wge.sqlite in the data folder)');
        }
        $siteDb = Db::open($siteData, null);
    }
    unset($ledger, $liveNow);
}
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
// The site's kind, names, languages, icon and share picture (site-settings.md §2): what the operator
// wrote (settings.php, or the environment) comes first; where it says nothing, what admins chose on
// the screen (the data folder's site.json). Nothing chosen there: as it always was.
// The time zone too, a site on its own's only (site-settings.md §12): its environment's name is SiteAdmin::ENV's.
$operator = static fn (string $key): string => $setting(SiteAdmin::KEYS[$key], Editions::SETTINGS[$key] ?? SiteAdmin::ENV[$key]);
// The site at the root's: the first edition's are the operator's over the screen's, as always; another
// edition's are its own site.json's, but for the time zone, the server's (as an edition's, §2.1).
$siteOperator = $rootRow === null ? $operator : static fn (string $key): string => $key === 'timeZone' ? $operator('timeZone') : '';
$screenNow = SiteAdmin::readScreen($siteData . '/' . SiteAdmin::FILE);
if (is_string($screenNow)) {
    return $refuse($screenNow . ' (the site\'s settings chosen on the screen: put it right, or take it away to choose them again)');
}
// The site's time zone: publishing at a set time (below), the day of a daily backup, the times e-mail
// notices say. The operator's (settings.php, or the environment) must be one PHP knows; where it says
// none, the one admins chose on the screen (site.json), else Asia/Tokyo (site-settings.md §12).
if (!Schedules::validTimeZone($operator('timeZone') ?: Schedules::DEFAULT_TIME_ZONE)) {
    return $refuse('the time zone (timeZone / WGE_TIME_ZONE) must be one PHP knows, such as Asia/Tokyo');
}
$timeZone = SiteAdmin::timeZoneOf(SiteAdmin::merged($siteOperator, $screenNow));
// The address e-mail notices are sent from (mail.md): mailFrom, else noreply@ the site's domain.
$mailFrom = $setting('mailFrom', 'WGE_MAIL_FROM');
if ($mailFrom !== '' && !Mail::validAddress($mailFrom)) {
    return $refuse('mailFrom (WGE_MAIL_FROM) must be a plain e-mail address, such as noreply@example.com');
}
// SMTP in place of mail() where the operator named a server (mail.md §16): settings.php's smtp, or the
// file WGE_SMTP_FILE names. Its password may be in a file of its own, passwordFile (§16.5), read here on
// every start (the command line's too), never from inside the site's folder. The reason it is refused
// never has the password in it.
$smtpFile = $home === null ? (string) getenv('WGE_SMTP_FILE') : '';
if ($smtpFile !== '' && !is_file($smtpFile)) {
    return $refuse('WGE_SMTP_FILE must name a PHP file that returns the smtp settings');
}
$smtp = Smtp::fromSettings($home !== null ? ($file['smtp'] ?? null) : ($smtpFile === '' ? null : (static fn (string $f): mixed => require $f)($smtpFile)), [$site]);
if (is_string($smtp)) {
    return $refuse($smtp);
}
// Signing in with another provider's account (external-login.md §2): settings.php's externalLogin, or
// the file WGE_EXTERNAL_LOGIN_FILE names. The client's secret is read from its own file; the reason
// it is refused never has the secret in it.
$externalFile = $home === null ? (string) getenv('WGE_EXTERNAL_LOGIN_FILE') : '';
if ($externalFile !== '' && !is_file($externalFile)) {
    return $refuse('WGE_EXTERNAL_LOGIN_FILE must name a PHP file that returns the externalLogin settings');
}
$external = ExternalLogin::settings($home !== null ? ($file['externalLogin'] ?? null) : ($externalFile === '' ? null : (static fn (string $f): mixed => require $f)($externalFile)), $secondFactor === 'required', [$site]);
if (is_string($external)) {
    return $refuse($external);
}
// Most SMTP servers take mail only from the address one signs in with: that is the sender, unless mailFrom says another.
if ($mailFrom === '' && $smtp !== null && Mail::validAddress((string) $smtp->user())) {
    $mailFrom = (string) $smtp->user();
}
// Plugins' scripts only where the site is on an origin of its own, or where the operator said so
// (§8.3); from the command line without the editor's address, as if it shared it (the safe side).
// Without either, only WGE's own plugins' scripts run (plugins.md §9).
$viewerScripts = ($origins !== null && Standalone::siteApart($siteUrl, $origins)) || $setting('sameOriginScripts', 'WGE_SAME_ORIGIN_SCRIPTS') === '1';
// The Host headers are the setting's, never the request's (DNS rebinding, server.md §2.2).
$hosts = $origins === null ? [] : array_map(Standalone::hostOf(...), $origins);
// Publishing at a set time, in the site's time zone, and cron (docs/design/operations.md). The
// command to register is the command line's PHP and the file the web runs first (index.php on a
// rental server), with --cron; the screen shows it to admins.
$schedules = new Schedules($siteDb, $timeZone);
// (That file: the first included, but on the web, where php.ini's auto_prepend_file may come before it,
// the script asked for. The updates look at it too: which version it names now.)
$entryFile = (string) (get_included_files()[0] ?? __FILE__);
if (!$cli && $home !== null && basename($entryFile) !== 'index.php' && basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'index.php') {
    $entryFile = (string) $_SERVER['SCRIPT_FILENAME'];
}
$indexFile = realpath($entryFile);
$cron = new Cron($db, $data, command: $cli ? [] : Cron::command(PHP_BINARY, PHP_BINDIR, PHP_VERSION, $entryFile, $home === null));
// The backups, in the data folder (operations.md §3): cron takes one a day unless backups: false
// (WGE_BACKUPS=0) says not to; admins take one and put one back from the screen either way.
$daily = $home !== null ? ($file['backups'] ?? true) : !in_array(strtolower(trim((string) getenv('WGE_BACKUPS'))), ['0', 'off', 'false', 'no'], true);
if (!is_bool($daily)) {
    return $refuse('settings.php: backups must be true or false');
}
// site.json goes with theme.json and types.json into each backup (site-settings.md §6). The site at the
// root's; after a switch, the first edition's too, every day, for the people kept in its database
// (standalone-editions.md §2.6): written where it is now, a past edition's folder.
$backups = new Backups($siteDb, $siteData, $rootSiteDir, $timeZone, deny: Htaccess::denyAll(), daily: $daily, settingsFile: SiteAdmin::FILE);
$firstBackups = null;
// WebGenEngine's own updates, signed (updates.md): only a rental server's kit, run through its
// index.php (whose one line names the program); cron switches, and tries a version first with the
// command line's PHP. Not in the updater's own trial of a version.
$autoUpdate = $file['autoUpdate'] ?? 'patch';
$autoUpdate = $autoUpdate === true ? 'patch' : ($autoUpdate === false ? 'off' : $autoUpdate);
if ($home !== null && !in_array($autoUpdate, Updates::POLICIES, true)) {
    return $refuse('settings.php: autoUpdate must be "patch", "all", "manual" or "off"');
}
// What is left of the published pages to write again, and the version that last wrote them all (site.md
// §3.2, §3.3): by cron, or where it does not run by the editors' requests, for this version once it is
// out of its trial. Written all for an update, the pages a contact form answers with too, and the
// update's history says how many, and which stayed as they were. A step's time is shorter where the
// installer found the server's max_execution_time short (Limits: the record of this PHP alone; the
// web's is not the command line's, which --measure-limits writes in a file of its own).
$limits = Limits::in($data);
$rewrites = new Rewrites($siteData . '/' . Rewrites::FILE, version: Updates::VERSION, onTrial: static function () use (&$updates): bool {
    return $updates?->onTrial() ?? false;
}, finished: static function (array $done) use (&$updates, &$forms): void {
    $forms?->writePages();
    $updates?->rewritten((string) $done['version'], $done['pages'], $done['failed']);
}, limits: $limits);
$updates = $kit !== null && $check === null
    ? new Updates($kit, $home, $indexFile !== false && basename($indexFile) === 'index.php' ? $indexFile : null, $data, $autoUpdate, backups: $backups, php: $cli ? PHP_BINARY : null, database: is_array($database) ? $database : null)
    : null;
// The e-mail notices wait here until the answer is out, and are sent then (mail.md §22): a visitor's
// message, a sign-in or a request to publish is answered without waiting for the mail server. The
// command line has no one waiting for an answer: there, they are sent at once.
$outbox = $cli ? null : new Outbox();
// The site as its files and settings make it: its theme, design, kind, data types, plugins, contact
// forms, and the Api over them. Opened the same way again after the screen changes them (SiteAdmin).
// Old addresses sent on (redirects.md): none under the editor's folder or WebGenEngine's, where they may be inside the site's.
$redirects = new Redirects($siteDb, Redirects::foldersUnder($site, $skip));
// The time zone it is opened with is the settings' as they are when it is opened (SiteAdmin::open):
// where they give none, Asia/Tokyo, never the zone this request began with (the screen's may have been
// taken away since, and the pages written again then are written in Japan's: site-settings.md §12).
// Raw HTML of admins (rendering.md §7.23): where the operator allows it, and only where the site is apart
// from the editor's origin: a script there would act as whoever opens the page on the editor's origin.
// Never by sameOriginScripts, which lets the operator's plugins' files run there, not what is trusted on
// the screen (the review of #277, low 2).
$rawHtml = $setting('rawHtml', 'WGE_RAW_HTML') === '1' && $origins !== null && Standalone::siteApart($siteUrl, $origins);
// The editions (standalone-editions.md): the sites of other years kept beside this one, each with its
// own database, settings, theme and types in data/editions/<id>/, opened as this one is when asked
// (/e/<id>/, cron, --rebuild, the switch). The site at the root is the live one, opened below as it
// always was (no 404 page, old address nor contact form stops because editions are kept): before a
// switch the first, after one the live edition's own (§2.4). Without the ledger nothing here changes
// anything. On SQLite only (§1.3).
// Each said with its key (Editions::keyOf), which the screens send back with their writes of it
// (X-WGE-Edition-Key, edition-rename.md §3.4, §8.2): a server on its own's answers only.
$editions = $database === null ? new Editions($db, $data, $site, $siteUrl, viewBase: $viewBase, editionUrl: $editionUrl, otherHosts: $otherHosts, keysSaid: true) : null;

$editionsKept = $editions?->exist() ?? false;
// The site at the root while no ledger is kept (standalone-editions.md §0.8): the live first edition it
// becomes when the second is made, at the root as it is, named by default the year now in the site's
// time zone ("2026"), its name tag in the request's language ("2026 年度", in English "2026"). The list
// says it apart (current), the ledger written as before only when the second is made. The time for the
// tests only (WGE_TEST_NOW, milliseconds), never on a rental server.
$testNow = $home === null ? (string) getenv('WGE_TEST_NOW') : '';
$currentSite = static function (array $headers) use ($timeZone, $siteUrl, $testNow): array {
    $year = Editions::yearIn($timeZone, ctype_digit($testNow) ? (int) $testNow : (int) floor(microtime(true) * 1000));
    return ['id' => $year, 'label' => \WebGenEngine\Server\Words::forRequest($headers)->t('editions.first-label', ['year' => $year]), 'state' => 'live', 'atRoot' => true, 'url' => $siteUrl, 'provisional' => true];
};
// The switch, and the pages it puts where pages left the root (standalone-editions.md §2.5, editions.md
// §9): read only where the server keeps editions, so a site without them carries none of it.
if ($editionsKept) {
    require_once __DIR__ . '/EditionSwitch.php';
    require_once __DIR__ . '/MovedPages.php';
    require_once __DIR__ . '/StoppedPages.php';
    require_once __DIR__ . '/TopPage.php';
    require_once __DIR__ . '/EditionAdmin.php';
    require_once __DIR__ . '/EditionVisibility.php';
    require_once __DIR__ . '/PrivateView.php';
    // An edition renamed: its name tag and the address name of its editor (edition-rename.md §3).
    require_once __DIR__ . '/EditionRename.php';
}
// The pages a switch put at the root for those moved to a past edition's folder (editions.md §9.2):
// the live one at the root may write over them; kept in the first database, as the ledger.
$movedPages = $editionsKept ? new MovedPages($db) : null;
// The pages put at the root while the live edition is private (editions.md §5.2).
$stoppedPages = $editionsKept ? new \WebGenEngine\Server\StoppedPages($db) : null;
// The page put at the site's top once the editions are each kept in their own folder: it sends to the
// one chosen (editions.md §14.6), or says the site is stopped while that one is private.
$topPage = $editionsKept ? new \WebGenEngine\Server\TopPage($db) : null;
// The past editions' folders at the root, which the live one's pages may not use (editions.md §5).
$reservedAtRoot = $editionsKept ? $editions->archiveFirsts() : [];
// The live one in its own folder (editions.md §14.3): its addresses from the root stay in it, but those
// to the other editions' folders and the past ones'; it writes as a live one (its blog, its sitemap),
// and its pages may not use those folders. Its 404 page, old addresses and contact forms go on as at
// the root (standalone-editions.md §0.5).
$rootOuter = null;
if ($editionsKept && $rootFolder !== null && $rootLive !== null) {
    $reservedAtRoot = $editions->archiveFirsts($rootLive['id']);
    $rootOuter = ['depth' => 1, 'first' => $reservedAtRoot, 'urls' => $editions->outerUrls($rootLive)];
}
// Where the site at the root was opened above, as the ledger said then (edition-rename.md §9.6): the live
// edition's data folder, how it is shown, its own folder, where it is written and seen, whether at an
// address of its own, and the other editions' folders its pages keep off and link out to. A write takes
// the shared lock only after (below): an operation that moved the live one meanwhile (its folder renamed,
// the move to folders or its undo, a switch, how it is shown) let go of its lock before, and the site
// opened above would write where the live one no longer is. $rootPlace reads the same from the ledger
// as it is, under that lock: any difference refuses the write (409 edition-switching), as cron and
// --rebuild end. Null: no ledger.
$rootPlace = static function (?Editions $ledger): ?array {
    if ($ledger === null || !$ledger->exist()) {
        return null;
    }
    $live = $ledger->live();
    if ($live === null) {
        return ['live' => null];
    }
    $folder = $ledger->folderOf($live);
    $apart = Editions::isPrivate($live) || $folder !== null;
    return ['dir' => $live['dir'], 'visibility' => Editions::visibilityOf($live), 'folder' => $folder,
        'siteDir' => $apart ? $ledger->siteDirOf($live) : null, 'siteUrl' => $apart ? $ledger->siteUrlOf($live) : null,
        'away' => !Editions::isPrivate($live) && $folder !== null && $ledger->hostUrlOf($folder) !== null,
        'reserved' => $ledger->archiveFirsts($folder === null ? null : $live['id']), 'urls' => $folder === null ? null : $ledger->outerUrls($live)];
};
$rootOpened = !$editionsKept ? null : ($rootLive === null ? ['live' => null] : ['dir' => $rootLive['dir'], 'visibility' => Editions::visibilityOf($rootLive), 'folder' => $rootFolder,
    'siteDir' => $rootPrivate !== null || $rootFolder !== null ? $rootSiteDir : null, 'siteUrl' => $rootPrivate !== null || $rootFolder !== null ? $rootSiteUrl : null,
    'away' => $rootAway, 'reserved' => $reservedAtRoot, 'urls' => $rootOuter['urls'] ?? null]);
// For the tests only (WGE_TEST_WRITE_HOLD, never on a rental server): a write, and cron and --rebuild, wait
// here before they take the shared lock while that file is there (saying so in <file>.held): as one begun
// before an operation that moved the live edition meanwhile (edition-rename.md §9.6).
$holdForTest = static function () use ($home): void {
    $file = $home === null ? (string) getenv('WGE_TEST_WRITE_HOLD') : '';
    if ($file === '' || !is_file($file)) {
        return;
    }
    @touch($file . '.held');
    for ($i = 0; $i < 300 && is_file($file); $i++) {
        usleep(50_000);
    }
};
$open = static function () use ($packages, $siteData, $rootSiteDir, $rootSiteUrl, $siteDb, $format, $siteOperator, $origins, $base, $hosts, $schedules, $cron, $backups, $mailFrom, $viewerScripts, $smtp, $outbox, $redirects, $rewrites, $rawHtml, $reservedAtRoot, $editionsKept, $movedPages, $rootLive, $rootPrivate, $rootFolder, $rootOuter, $rootAway, $siteUrl): array|string {
    $screen = SiteAdmin::readScreen($siteData . '/' . SiteAdmin::FILE);
    // Made private, it is said to be an edition (no 404 page, old address nor form at the root, which
    // keeps the stopped pages); shown with noindex, its pages say so (standalone-editions.md §3).
    $said = $rootPrivate === null ? null : Editions::said($rootPrivate) + ['visibility' => 'private'] + ($rootFolder !== null ? ['folder' => $rootFolder] : []);
    $noindex = $rootLive !== null && Editions::noindexOf($rootLive);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $siteData, $rootSiteDir, $rootSiteUrl, $siteDb, $format, SiteAdmin::merged($siteOperator, $screen), $origins, $base, $hosts, $schedules, $cron, $backups, $mailFrom, Schedules::DEFAULT_TIME_ZONE, !$viewerScripts, $smtp, $outbox, $redirects, $rewrites, $rawHtml, $said, $noindex, $reservedAtRoot, $editionsKept && $rootPrivate === null && $rootFolder === null ? $movedPages : null, $rootOuter, $rootOuter === null ? null : false, $rootAway ? $siteUrl : null);
};
$opened = $open();
if (is_string($opened)) {
    return $refuse($opened);
}
['api' => $api, 'forms' => $forms, 'notices' => $notices, 'plugins' => $plugins, 'design' => $design, 'theme' => $theme] = $opened;
// A ping publishes the pages whose time has come where cron does not run (Api::catchUp), and writes pages
// again: a write, though a request that only reads (edition-rename.md §9.7). Only under the editions'
// lock, shared, taken without waiting, and while the live one is where the site was opened ($rootPlace);
// else nothing now (the next ping, or cron). Held to its end. Where no ledger is kept: as before (no
// lock file made).
if ($editionsKept) {
    $api->guardCatchUp(static function () use ($editions, $rootPlace, $rootOpened): ?\Closure {
        $lock = $editions->lockShared();
        if ($lock === null) {
            return null;
        }
        if ($rootPlace($editions) !== $rootOpened) {
            $editions->unlock($lock);
            return null;
        }
        return static function () use ($editions, $lock): void {
            $editions->unlock($lock);
        };
    });
}
// The first edition's settings as an edition's are read (Editions::SETTINGS, by the environment's
// name): the site's as served, the operator's over the screen's.
$editionEnv = static function (string $name) use ($operator, $data): string {
    $key = array_search($name, Editions::SETTINGS, true);
    $screen = SiteAdmin::readScreen($data . '/' . SiteAdmin::FILE);
    return $key === false || is_string($screen) ? '' : SiteAdmin::merged($operator, $screen)($key);
};
// One connection to each database in a request or run (a switch opens an edition more than once, as
// trusted-front.php's): the first's and the root's are those opened above.
$connections = [$data => $db, $siteData => $siteDb];
$databaseOf = static function (string $dir) use (&$connections): \PDO {
    return $connections[$dir] ??= Db::open($dir, null);
};
// An edition's settings: the first's the operator's over its screen's (as always); another's its own
// site.json's, the time zone the server's (the operator's, else its own). A string says what is wrong.
$settingsOf = static function (array $row, string $dir) use ($operator): \Closure|string {
    $screen = SiteAdmin::readScreen($dir . '/' . SiteAdmin::FILE);
    if (is_string($screen)) {
        return $screen;
    }
    return SiteAdmin::merged(Editions::isFirst($row) ? $operator : static fn (string $key): string => $key === 'timeZone' ? $operator('timeZone') : '', $screen);
};
// An edition opened at the site's root, as the switch makes it live or its undo the first again
// (standalone-editions.md §2.4): as the site at the root is opened above, with its own data folder,
// database and settings, so its 404 page, old addresses and contact forms are written there.
// One kept in its own folder (editions.md §14.3) is opened the same way, written there: its addresses
// from the root stay in it, but those to the other editions' folders, and it writes as a live one.
// The same for an edition's Api (/e/<id>/api/ping, §9.7): where it is written and what it keeps off and
// links out to, as the row it was opened with says; read again (by its data folder, which no rename moves)
// under the lock.
$editionPlace = static fn (array $row): array => ['state' => $row['state'], 'visibility' => Editions::visibilityOf($row), 'folder' => $editions->folderOf($row), 'archive' => $row['archive_path'] ?? null,
    'siteDir' => $editions->siteDirOf($row), 'siteUrl' => $editions->siteUrlOf($row), 'reserved' => $editions->archiveFirsts($row['id']), 'urls' => $editions->outerUrls($row)];
$guardEdition = static function (array $opened) use ($editions, $editionPlace): \Closure {
    $was = $editionPlace($opened);
    return static function () use ($editions, $editionPlace, $opened, $was): ?\Closure {
        $lock = $editions->lockShared();
        if ($lock === null) {
            return null;
        }
        $now = null;
        foreach ($editions->all() as $row) {
            if ($row['dir'] === $opened['dir']) {
                $now = $row;
            }
        }
        if ($now === null || $editionPlace($now) !== $was) {
            $editions->unlock($lock);
            return null;
        }
        return static function () use ($editions, $lock): void {
            $editions->unlock($lock);
        };
    };
};
$openAtRoot = static function (array $row) use ($editions, $databaseOf, $settingsOf, $packages, $site, $siteUrl, $format, $origins, $base, $hosts, $cron, $mailFrom, $viewerScripts, $smtp, $outbox, $skip, $rawHtml, $movedPages, $guardEdition): array|string {
    $folder = $editions->folderOf($row);
    $dirOut = $folder === null ? $site : $editions->siteDirOf($row);
    $urlOut = $folder === null ? $siteUrl : $editions->siteUrlOf($row);
    $others = $editions->archiveFirsts($folder === null ? null : $row['id']);
    $outer = $folder === null ? null : ['depth' => 1, 'first' => $others, 'urls' => $editions->outerUrls($row)];
    $dir = $editions->dataOf($row);
    if (!Editions::isFirst($row) && !is_file($dir . '/wge.sqlite')) {
        return 'its database is missing';
    }
    $get = $settingsOf($row, $dir);
    if (is_string($get)) {
        return $get;
    }
    try {
        $edDb = $databaseOf($dir);
        $zone = SiteAdmin::timeZoneOf($get);
        $edBackups = new Backups($edDb, $dir, $dirOut, $zone, deny: Htaccess::denyAll(), daily: false, settingsFile: SiteAdmin::FILE);
        $o = SiteAdmin::open($packages, $dir, $dirOut, $urlOut, $edDb, $format, $get, $origins, $base, $hosts, new Schedules($edDb, $zone), $cron, $edBackups, $mailFrom, Schedules::DEFAULT_TIME_ZONE, !$viewerScripts, $smtp, $outbox, new Redirects($edDb, Redirects::foldersUnder($site, $skip)), null, $rawHtml, null, Editions::noindexOf($row), $others, $folder === null ? $movedPages : null, $outer, $outer === null ? null : false, $folder !== null && $editions->hostUrlOf($folder) !== null ? $siteUrl : null);
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    if (is_string($o)) {
        return $o;
    }
    $o['api']->guardCatchUp($guardEdition($row));
    return ['api' => $o['api'], 'db' => $edDb, 'siteDir' => $dirOut, 'theme' => $o['design']->live() === null ? $o['theme'] : $o['design']->theme(), 'copySamples' => $o['copySamples'], 'backups' => $edBackups, 'forms' => $o['forms']];
};
$openEdition = static function (array $row) use ($editions, $api, $siteDb, $site, $design, $theme, $opened, $backups, $forms, $rootRow, $rootPrivate, $rootLive, $rootFolder, $rootSiteDir, $reservedAtRoot, $rootOuter, $openAtRoot, $databaseOf, $settingsOf, $packages, $format, $origins, $base, $hosts, $cron, $mailFrom, $viewerScripts, $smtp, $outbox, $guardEdition): array|string {
    // The live one is written at the root (§2.4): the one this request serves there is the site opened
    // above; another (the switch's new live one, the first again by its undo) is opened as it is.
    // Kept in its own folder, it is opened there as it is at the root (standalone-editions.md §0.5).
    if ($row['state'] === 'live' && !Editions::isPrivate($row)) {
        // (Not where this request opened it private: shown again, it is opened at the root anew.)
        // Nor where it is now shown otherwise than this request opened it (noindex or not), nor
        // where it is now kept elsewhere (moved to its folder, or back to the root), nor where the
        // other editions' folders it keeps its pages from and links out to are no longer those it was
        // opened with (a public folder renamed in this request, edition-rename.md §4.2).
        if ($rootPrivate === null && $editions->folderOf($row) === $rootFolder && Editions::noindexOf($row) === ($rootLive !== null && Editions::noindexOf($rootLive)) && ($rootRow === null ? Editions::isFirst($row) : $row['dir'] === $rootRow['dir'])
            && $editions->archiveFirsts($rootFolder === null ? null : $row['id']) === $reservedAtRoot && ($rootOuter === null || $editions->outerUrls($row) === $rootOuter['urls'])) {
            return ['api' => $api, 'db' => $siteDb, 'siteDir' => $rootSiteDir, 'theme' => $design->live() === null ? $theme : $design->theme(), 'copySamples' => $opened['copySamples'], 'backups' => $backups, 'forms' => $forms];
        }
        return $openAtRoot($row);
    }
    $dir = $editions->dataOf($row);
    if (!Editions::isFirst($row) && !is_file($dir . '/wge.sqlite')) {
        return 'its database is missing';
    }
    $get = $settingsOf($row, $dir);
    if (is_string($get)) {
        return $get;
    }
    // A past one, in a folder of the site: its addresses from the root stay in it, but those to the
    // blog and to the other past ones (editions.md §9). One being prepared may not use their folders.
    // One in its own folder, whatever its state (§14.3): its blog is its own, and only the other
    // editions' folders are the root's; it writes as a live one (a private live one comes here).
    $folder = $editions->folderOf($row);
    if ($folder !== null) {
        $others = $editions->archiveFirsts($row['id']);
        [$outer, $reserved, $past] = [['depth' => 1, 'first' => $others, 'urls' => $editions->outerUrls($row)], $others, false];
    } else {
        $outer = $row['state'] === 'past' && is_string($row['archive_path'] ?? null)
            ? ['depth' => substr_count($row['archive_path'], '/') + 1, 'first' => array_merge(['blog'], $editions->archiveFirsts($row['id'])), 'urls' => $editions->outerUrls($row)]
            : null;
        [$reserved, $past] = [$outer === null ? $editions->archiveFirsts() : [], null];
    }
    try {
        $edDb = $databaseOf($dir);
        $siteDir = $editions->siteDirOf($row);
        $zone = SiteAdmin::timeZoneOf($get);
        // Its own backups, taken from the screen and by a switch (cron takes the day's of the root's,
        // and of the first's, where the people are).
        $edBackups = new Backups($edDb, $dir, $siteDir, $zone, deny: Htaccess::denyAll(), daily: false, settingsFile: SiteAdmin::FILE);
        $o = SiteAdmin::open($packages, $dir, $siteDir, $editions->siteUrlOf($row), $edDb, $format, $get, $origins, $base, $hosts, new Schedules($edDb, $zone), $cron, $edBackups, $mailFrom, Schedules::DEFAULT_TIME_ZONE, !$viewerScripts, $smtp, $outbox, new Redirects($edDb), null, false, Editions::said($row) + (Editions::visibilityOf($row) === Editions::DEFAULT_VISIBILITY[$row['state']] ? [] : ['visibility' => Editions::visibilityOf($row)]) + ($folder !== null ? ['folder' => $folder] : []), Editions::noindexOf($row), $reserved, null, $outer, $past);
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    if (is_string($o)) {
        return $o;
    }
    $o['api']->guardCatchUp($guardEdition($row));
    return ['api' => $o['api'], 'db' => $edDb, 'siteDir' => $siteDir, 'theme' => $o['design']->live() === null ? $o['theme'] : $o['design']->theme(), 'copySamples' => $o['copySamples'], 'backups' => $edBackups];
};
$editionCopy = $editions === null ? null : new \WebGenEngine\Server\EditionCopy($editions, $openEdition, $format);
// After a switch, the first edition (where the people are) backed up every day too, where it is written now.
if ($rootRow !== null) {
    foreach ($editions->all() as $row) {
        if (Editions::isFirst($row)) {
            $firstBackups = new Backups($db, $data, $editions->siteDirOf($row), $timeZone, deny: Htaccess::denyAll(), daily: $daily, settingsFile: SiteAdmin::FILE);
        }
    }
}
// How each is shown: public, noindex or private (editions.md §5.1, standalone-editions.md §3). A private
// one is written in its data and seen at /view/<id>/ by whoever is signed in; the live one made private
// leaves the root the pages that say it is stopped.
$visibility = !$editionsKept ? null : new \WebGenEngine\Server\EditionVisibility($editions, $openEdition, $editionEnv, $site, $movedPages, $stoppedPages, $databaseOf, null, $topPage);
// The switch (editions.md §9, standalone-editions.md §2.5): the live one written in a folder of the
// site as a past one, the one prepared written at the root, and the pages put where pages left. Its
// failures for the tests only (WGE_TEST_SWITCH_FAIL, WGE_TEST_SWITCH_IO), never on a rental server. A
// private one's public folder is renamed only once what it left where it was served is swept
// (leftPublic, edition-rename.md §9.8).
$failAt = $home === null ? (string) getenv('WGE_TEST_SWITCH_FAIL') : '';
$switcher = !$editionsKept ? null : new EditionSwitch($editions, $openEdition, $site, in_array($failAt, EditionSwitch::STEPS, true) ? $failAt : null, $movedPages, $stoppedPages, $topPage, $editionEnv, $home === null ? (((string) getenv('WGE_TEST_SWITCH_IO')) ?: null) : null, $visibility->leftPublic(...));
// An edition's settings, theme and data types, their versions before, and taking one off (editions.md
// §8.4, standalone-editions.md §2.3): as the front's. The one at the root has them on the site's own
// screens (サイト設定・デザイン・データの種類), so here they are only read (§2.1).
$editionAdmin = !$editionsKept ? null : new \WebGenEngine\Server\EditionAdmin($editions, $openEdition, $databaseOf, $packages . '/source', $editionEnv, null, null, $topPage);
// An edition's name tag and id (edition-rename.md §3): nothing of the published site moves; its old id
// may go on sending to the new one. The addresses said to change are the editor's (WGE_ORIGIN, the folder).
// A private one's pages name its way of viewing (/view/<id>/): written again, under the rename's lock,
// with its new id (the review of #367). And its public folder (§4): its published files written again in
// the new one, as the switch writes them.
$renamer = !$editionsKept ? null : new \WebGenEngine\Server\EditionRename($editions, $origins === null ? null : $origins[0] . $base, static function (array $row) use ($openEdition): int|string {
    $edition = $openEdition($row);
    return is_string($edition) ? $edition : count($edition['api']->rebuildSite());
}, $switcher);
// The security status (security-status.md). WebGenEngine's own files are checked only in a rental
// server's kit (WGE_HOME), against its list; the public folder is index.php's. Without the list,
// nothing is checked and nothing written. A public folder that cannot be found is said so (§4.3).
// The database remembers that a list was checked with, and signs the records of the files moved aside.
$script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath((string) $_SERVER['SCRIPT_FILENAME']) : false;
// publicServed: the public folder as the request reached it (not made real), for the folders above
// as Apache walks them; cron's check from the command line takes the last request's (Integrity).
// After an update the list is the running version's, whose signed manifest names it; every program
// folder kept in WebGenEngine's folder is compared with its own (updates.md §7). The running version's
// trial.json is the one the updater's switch wrote, or told of.
$integrity = $kit !== null ? new Integrity($kit, $script === false ? null : dirname($script), $data, $site, db: $db, siteCompared: $siteHtaccess !== false,
    publicServed: !$cli && isset($_SERVER['SCRIPT_FILENAME']) ? dirname((string) $_SERVER['SCRIPT_FILENAME']) : null,
    program: $home === $kit ? null : $home, signed: static fn (string $folder, string $list): ?bool => Updates::listSigned($folder, $list, Updates::KEYS),
    trial: $updates === null ? null : $updates->switchedTrial(...),
    // The editions' folders' .htaccess, whose block WebGenEngine writes (standalone-editions.md §0.7).
    ownBlocks: $editionsKept ? array_map(static fn (string $f): string => $f . '/.htaccess', array_values($editions->folders())) : []) : null;
// Passkeys where the site is apart, or where the operator said so (passkey.md §2.4): the security
// status says when they are on although the site shares the editor's origin.
$sameOriginPasskeys = $setting('sameOriginPasskeys', 'WGE_SAME_ORIGIN_PASSKEYS') === '1';
$passkeysAllowed = ($origins !== null && Standalone::siteApart($siteUrl, $origins)) || $sameOriginPasskeys;
$security = new Security($accounts, $cron, $backups, $integrity, [
    'secondFactorRequired' => $secondFactor === 'required',
    'editorOrigins' => $origins ?? [],
    'siteUrl' => $siteUrl,
    'sameOriginScripts' => $setting('sameOriginScripts', 'WGE_SAME_ORIGIN_SCRIPTS') === '1',
    'sameOriginPasskeys' => $sameOriginPasskeys,
    'siteDir' => $site,
    'siteHtaccess' => $siteHtaccess,
    'siteSkip' => $skip,
    // The old addresses' 301 lines as the database has them: each in the site's block must be one of
    // them (redirects.md §4, security-status.md §4.8).
    'redirectLines' => static fn (): array => $api->redirectLines(),
    'passphraseFile' => $data . '/' . Standalone::PASSPHRASE_FILE,
    'documentRoot' => $_SERVER['DOCUMENT_ROOT'] ?? null,
    'home' => $kit ?? $packages,
    'data' => $data,
    // The updates' item (updates.md §8): a rental server's kit only.
    'updates' => $updates === null ? null : $updates->item(...),
    // The database's item (mysql.md §3.7): the data on MySQL or MariaDB, never while the entry refuses it.
    'mysql' => $database !== null,
    // The keys of theme.json and site.json this version does not use (a later version's, updates.md §11).
    'unused' => $opened['unused'],
// The summary's check once the answer is out (security-status.md §4.5.1); the command line has none.
], db: $db, outbox: $outbox);
// The people's own e-mail notices (mail.md §12), for Standalone and for the passkeys added, sent once
// the answer is out (§22); and the security status's to the admins (security-status.md §13), which
// cron sends too, at once. Cron's environment may not say where the editor is: then no address.
$people = new Notices($db, $opened['mail'], $opened['mailName'] ?: ($origins === null ? 'WebGenEngine' : Standalone::hostOf($origins[0])), $origins === null ? '' : $origins[0] . $base, $timeZone, outbox: $outbox);
// The contact forms' notices go to a user's address in that user's language (admin-english.md §35.3).
$notices?->people($people->langAt(...));
// The updater's trial of this version (updates.md §5): it loaded, opened the copy of the data, and
// writes the published pages into the check's own folder. Nothing else is done.
if ($check !== null) {
    $ids = $api->rebuildSite();
    $forms?->writePages();
    fwrite(STDOUT, 'wge: self-check ok ' . Updates::VERSION . ' (' . count($ids) . " published pages written)\n");
    exit(0);
}
// The editions' own folders' blocks (standalone-editions.md §0.7): the live edition's folder, where it
// is seen at an address of its own, has the site's block with its old addresses' 301 lines from that
// host's "/" (the web server serves the folder as that host's root; only Apache reads them), and no page
// for addresses not found (the same files are at <top>/<folder>/ too, where "/404.html" is the top's).
// Every other edition's folder has WebGenEngine's block taken out: a past one sends no old address on
// (its Api's are stopped), and a folder an operation may take away keeps nothing of WebGenEngine's but
// what its ledger has. $api: the live edition's Api; null takes every block out (before such an operation).
$folderBlocks = static function ($api) use ($editions, $site, $siteHtaccess, $skip): void {
    if ($editions === null || !$editions->exist()) {
        return;
    }
    $live = $editions->live();
    $folder = $api === null || $live === null || Editions::isPrivate($live) ? null : $editions->folderOf($live);
    $keep = $folder !== null && $siteHtaccess !== false && $editions->hostUrlOf($folder) !== null ? $folder : null;
    foreach ($editions->folders() as $f) {
        $dir = $site . '/' . $f;
        if (!is_dir($dir) || is_link($dir)) {
            continue;
        }
        if ($f === $keep) {
            Htaccess::ensureSite($dir, $siteHtaccess, $skip, null, $api->redirectLines());
        } else {
            Htaccess::takeOut($dir);
        }
    }
};
// After a switch or its undo, the site at the root is another edition's (standalone-editions.md §2.4):
// the pages its forms answer with and the site's .htaccess (its old addresses, its 404 page) written as
// it has them, as a publish there writes them. A string says why it could not be opened.
$afterSwitch = static function () use ($editions, $openEdition, $site, $siteHtaccess, $skip, $security, $folderBlocks): ?string {
    $live = $editions?->live();
    $now = $live === null ? 'no edition is live' : $openEdition($live);
    if (is_string($now)) {
        $folderBlocks(null);
        return $now;
    }
    // Made private (standalone-editions.md §3), the root has no 404 page nor old addresses: its pages
    // say it is stopped. Nor where the live one is now seen at an address of its own (§0.6): those are
    // that host's (as $rootAway says; from the ledger as it is now, the move to folders being this request's).
    $private = Editions::isPrivate($live);
    $folder = $editions->folderOf($live);
    $none = $private || ($folder !== null && $editions->hostUrlOf($folder) !== null);
    if (!$private) {
        ($now['forms'] ?? null)?->writePages();
    }
    if (is_dir($site)) {
        $security->siteBlockWritten(Htaccess::ensureSite($site, $siteHtaccess, $skip, $none ? null : $now['api']->notFoundAddress(), $none ? [] : $now['api']->redirectLines(), hadBlock: $security->siteHadBlock()));
    }
    // Its own folder's block where it is seen at an address of its own; every other folder's out (§0.7).
    $folderBlocks($private ? null : $now['api']);
    return null;
};
// An operation that may take a folder away (a switch, its undo, the move to folders, how one is shown, a
// public folder renamed) finds no block of WebGenEngine's in any folder (standalone-editions.md §0.7):
// $operation is given what takes them out, which it calls under its own lock once nothing refuses it
// (edition-rename.md §9.8; the lock is not taken here: each takes it itself, on a handle of its own). One
// refused (another edition's key, the lock held, what stands in the way) has taken none out: nothing is
// written after. Else, done as $rootAgain says (the live one changed), the root as the live one has it now
// (afterSwitch); otherwise the blocks back as the live one has them now, opened anew where it is not the
// one this request opened (another operation may have moved it before this one took the lock).
$withBlocksOut = static function (\Closure $operation, \Closure $rootAgain) use ($editions, $openEdition, $folderBlocks, $afterSwitch): array {
    $out = false;
    [$status, $reply] = $operation(static function () use (&$out, $folderBlocks): void {
        $folderBlocks(null);
        $out = true;
    });
    if (!$out) {
        return [$status, $reply];
    }
    if ($rootAgain($status, $reply)) {
        if (($why = $afterSwitch()) !== null) {
            $reply['rootNotWritten'] = $why;
        }
        return [$status, $reply];
    }
    $live = $editions?->live();
    $folder = $live === null || Editions::isPrivate($live) ? null : $editions->folderOf($live);
    $now = $folder !== null && $editions->hostUrlOf($folder) !== null ? $openEdition($live) : null;
    // Not opened: its folder keeps no block (as afterSwitch), and the answer says why.
    if (is_string($now)) {
        $reply['rootNotWritten'] = $now;
    }
    $folderBlocks(is_array($now) ? $now['api'] : null);
    return [$status, $reply];
};
// A switch, its undo or the move to folders done, or a public folder renamed: the root written again as
// the live one has it now.
$switchDone = static fn (int $status, array $reply): bool => $status === 200 && ($reply['ok'] ?? false) === true;
$folderRenamed = static fn (int $status, array $reply): bool => $status === 200 && ($reply['ok'] ?? false) === true && ($reply['changed'] ?? false) === true;
// The switch from the command line (standalone-editions.md §2.5), where the screen's request may be cut
// short: the report as JSON, as trusted-front.php's. The live one moved to its own folder, the page at
// the site's top sent to another, and a switch while the live one is in its folder (editions.md §14.4,
// §14.6, §14.7; standalone-editions.md §0.5) the same way.
//   --edition-switch <id> --archive-path <folder> [--copy <path,…>] [--retire <path,…>]
//       [--keep-posts <id,…>] [--drop-posts <id,…>] [--no-stubs] [--dry-run]
//   --edition-switch <id> --folder <name> [--keep-posts <id,…>] [--drop-posts <id,…>] [--dry-run]
//   --edition-switch-undo [--dry-run]
//   --edition-folders --folder <name> [--copy <path,…>] [--retire <path,…>] [--dry-run]
//   --edition-top <id>
if ($cli && in_array($args[0] ?? '', ['--edition-switch', '--edition-switch-undo', '--edition-folders', '--edition-top'], true)) {
    if ($switcher === null || !$editionsKept) {
        $refuse('this server keeps no editions');
    }
    $run = $args[0];
    $undoRun = $run === '--edition-switch-undo';
    // The options each takes; the first argument is an edition's id for the switch and the top.
    $named = ['--edition-switch' => true, '--edition-top' => true][$run] ?? false;
    $takes = [
        '--edition-switch' => ['--archive-path', '--copy', '--retire', '--keep-posts', '--drop-posts', '--folder'],
        '--edition-switch-undo' => [],
        '--edition-folders' => ['--folder', '--copy', '--retire'],
        '--edition-top' => [],
    ][$run];
    $flagsTaken = ['--edition-switch' => ['--dry-run', '--no-stubs'], '--edition-switch-undo' => ['--dry-run'], '--edition-folders' => ['--dry-run'], '--edition-top' => []][$run];
    $options = [];
    $flags = [];
    $usage = $named && (($args[1] ?? '') === '' || str_starts_with($args[1], '--'));
    for ($i = $named ? 2 : 1; $i < count($args) && !$usage; $i++) {
        if (in_array($args[$i], $flagsTaken, true) && !isset($flags[$args[$i]])) {
            $flags[$args[$i]] = true;
        } elseif (in_array($args[$i], $takes, true) && !isset($options[$args[$i]]) && ($args[$i + 1] ?? '') !== '') {
            $options[$args[$i]] = $args[++$i];
        } else {
            $usage = true;
        }
    }
    $usage = $usage || ($run === '--edition-folders' && !isset($options['--folder']));
    if ($usage) {
        $refuse('usage: php index.php --edition-switch <id> --archive-path <folder> [--copy <path,…>] [--retire <path,…>] [--keep-posts <id,…>] [--drop-posts <id,…>] [--no-stubs] [--dry-run], --edition-switch <id> --folder <name> [--keep-posts <id,…>] [--drop-posts <id,…>] [--dry-run], --edition-switch-undo [--dry-run], --edition-folders --folder <name> [--copy <path,…>] [--retire <path,…>] [--dry-run], or --edition-top <id>');
    }
    $dry = isset($flags['--dry-run']);
    $list = static fn (?string $value): array => $value === null ? [] : array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    // One that may take a folder away finds no block of WebGenEngine's there (standalone-editions.md
    // §0.7): taken out by it once nothing refuses it, put back after as the live one has them then
    // ($withBlocksOut, edition-rename.md §9.8). The page at the site's top changes nothing else at the root.
    if ($undoRun) {
        [$status, $reply] = $withBlocksOut(static fn (\Closure $out): array => $switcher->undo($dry, $out), $switchDone);
        $path = '/api/editions/undo-switch';
    } elseif ($run === '--edition-folders') {
        // The operator runs it: no name tag to type (as trusted-front.php's).
        $input = ['folder' => $options['--folder'], 'copy' => $list($options['--copy'] ?? null), 'retire' => $list($options['--retire'] ?? null)] + ($dry ? ['dryRun' => true] : []);
        [$status, $reply] = $withBlocksOut(static fn (\Closure $out): array => $switcher->folders($input, true, $out), $switchDone);
        $path = '/api/editions/folders';
    } elseif ($run === '--edition-top') {
        [$status, $reply] = $switcher->changeTop(['id' => $args[1]]);
        $path = '/api/editions/top';
    } else {
        $input = ['keepPosts' => $list($options['--keep-posts'] ?? null), 'dropPosts' => $list($options['--drop-posts'] ?? null)];
        // Kept in folders, the new live one's folder is all it takes (editions.md §14.7).
        if (isset($options['--folder'])) {
            $input['folder'] = $options['--folder'];
        }
        if (isset($options['--copy']) || isset($options['--retire']) || isset($options['--archive-path']) || isset($flags['--no-stubs']) || !isset($options['--folder'])) {
            $input += ['copy' => $list($options['--copy'] ?? null), 'retire' => $list($options['--retire'] ?? null), 'stubs' => !isset($flags['--no-stubs'])];
        }
        if (isset($options['--archive-path'])) {
            $input['archivePath'] = $options['--archive-path'];
        }
        [$status, $reply] = $dry ? $switcher->preview($args[1], $input) : $withBlocksOut(static fn (\Closure $out): array => $switcher->run($args[1], $input, null, $out), $switchDone);
        $path = '/api/editions/' . $args[1] . '/switch';
    }
    if (!$dry) {
        file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => $path, 'status' => $status], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
    fwrite(STDOUT, json_encode($reply, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    exit($status === 200 && ($reply['ok'] ?? false) === true && (!$dry || ($reply['ready'] ?? true) === true) ? 0 : 1);
}
// An edition renamed from the command line (edition-rename.md §3.6): its id (--to) and its name tag
// (--label), its old id sent on to the new one unless --no-redirect; --dry-run says what would change.
// Its public folder too (--folder, §4): its old folder's pages send on to the new one unless
// --no-redirect; the operator runs it, no name tag to type. Where the screen's request may be cut short
// (§4.1). The report as JSON, recorded as the screen's way under #command-line.
//   --edition-rename <id> [--to <new id>] [--label <name tag>] [--folder <public folder>] [--no-redirect] [--dry-run]
if ($cli && ($args[0] ?? '') === '--edition-rename') {
    if ($renamer === null || !$editionsKept) {
        $refuse('this server keeps no editions');
    }
    $options = [];
    $flags = [];
    $usage = ($args[1] ?? '') === '' || str_starts_with($args[1], '--');
    for ($i = 2; $i < count($args) && !$usage; $i++) {
        if (in_array($args[$i], ['--no-redirect', '--dry-run'], true) && !isset($flags[$args[$i]])) {
            $flags[$args[$i]] = true;
        } elseif (in_array($args[$i], ['--to', '--label', '--folder'], true) && !isset($options[$args[$i]]) && ($args[$i + 1] ?? '') !== '') {
            $options[$args[$i]] = $args[++$i];
        } else {
            $usage = true;
        }
    }
    if ($usage || $options === []) {
        $refuse('usage: php index.php --edition-rename <id> [--to <new id>] [--label <name tag>] [--folder <public folder>] [--no-redirect] [--dry-run] (--to, --label or --folder, or more of them)');
    }
    $dry = isset($flags['--dry-run']);
    $input = (isset($options['--to']) ? ['id' => $options['--to']] : []) + (isset($options['--label']) ? ['label' => $options['--label']] : [])
        + ['redirect' => !isset($flags['--no-redirect'])]
        + (isset($options['--folder']) ? ['folder' => $options['--folder'], 'folderRedirect' => !isset($flags['--no-redirect'])] : []) + ($dry ? ['dryRun' => true] : []);
    // Its public folder moved: no folder keeps a block of WebGenEngine's meanwhile, the root written again
    // after (§0.7); the blocks taken out by the rename once nothing refuses it (edition-rename.md §9.8).
    [$status, $reply] = $withBlocksOut(static fn (\Closure $out): array => $renamer->rename($args[1], $input, null, true, $out), $folderRenamed);
    if (!$dry) {
        file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/api/editions/' . $args[1] . '/rename', 'status' => $status], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
    fwrite(STDOUT, json_encode($reply, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    exit($status === 200 && ($reply['ok'] ?? false) === true && ($reply['problems'] ?? []) === [] ? 0 : 1);
}
// After editionUrl (WGE_EDITION_URL) is set, changed or taken away (editions.md §14.11.1 6, standalone-
// editions.md §0.6), --rebuild writes the page at the site's top again first, where it sends on and is
// as it was put, if where it sends differs from where the server says now: as "--edition-top" to the same
// one does, under its own lock, taken and let go before the editions are written again (the shared lock
// below). Not with --edition naming another. A folder whose host is another's is said: it stays in its
// folder of the site. As trusted-front.php's.
if ($cli && $editionsKept && ($args[0] ?? '') === '--rebuild') {
    if ($editionUrl !== null) {
        foreach ($editions->folders() as $id => $folder) {
            if (($by = $editions->folderHostTaken($folder)) !== null) {
                fwrite(STDERR, 'wge: edition ' . $id . ': ' . $editions->hostFor($folder) . ' would be the host of ' . $by . ': it is seen in its folder of the site (' . $folder . "/)\n");
            }
        }
    }
    $topRow = $topPage?->row();
    $named = ($args[1] ?? null) === '--edition' ? (string) ($args[2] ?? '') : null;
    if ($topRow !== null && $topRow['kind'] === 'redirect' && $topPage->mayRewrite($site) && in_array($named, [null, $topRow['id']], true)) {
        [$status, $reply] = $switcher->changeTop(['id' => $topRow['id']]);
        if ($status !== 200) {
            fwrite(STDERR, 'wge: the page at the site\'s top was not written again: ' . (string) ($reply['reason'] ?? $status) . "\n");
        } elseif (($reply['changed'] ?? false) === true) {
            fwrite(STDOUT, "wge: wrote the page at the site's top again\n");
        }
    }
}
// While a switch runs, cron and --rebuild do not write (it holds the lock, editions.md §9); while they
// write, none starts: they hold the same lock, shared, to their end (until the process ends).
if ($cli && $editionsKept && in_array($args[0] ?? '', ['--cron', '--rebuild'], true)) {
    $holdForTest();
}
// (The lock kept in a variable: a handle let go at once would let the lock go with it.)
$cliWriting = null;
if ($cli && $editionsKept && in_array($args[0] ?? '', ['--cron', '--rebuild'], true)) {
    $cliWriting = $editions->lockShared();
    if ($cliWriting === null) {
        fwrite(STDERR, "wge: a switch of editions is running; try again when it has ended\n");
        exit($args[0] === '--cron' ? 0 : 1);
    }
    // The live one moved since this began (§9.6): nothing written where it no longer is.
    if ($rootPlace($editions) !== $rootOpened) {
        fwrite(STDERR, "wge: the live edition moved while this began (a switch, a move to folders or a rename of its folder); try again\n");
        exit($args[0] === '--cron' ? 0 : 1);
    }
}
if ($cli && ($args[0] ?? '') === '--cron') {
    // A restore the server stopped before the site's folder agreed is settled first (operations.md §3.2).
    $report = $cron->run($api, static function () use ($api, $backups, $firstBackups, $notices, $security, $updates, $rewrites, $people, $editions, $editionsKept, $openEdition): array {
        // After a switch, the first edition's day's backup too, for the people kept in its database (§2.6).
        $done = $api->finishRestore() + $backups->cronStep();
        if ($firstBackups !== null) {
            try {
                $first = $firstBackups->cronStep();
                if ($first !== []) {
                    $done['firstEdition'] = $first;
                }
            } catch (\Throwable $e) {
                $done['errors'][] = 'the first edition\'s backup: ' . Db::errorShown($e);
            }
        }
        // The forms' messages that waited for the hour's e-mail notices, told of together (mail.md §4.3).
        $told = $notices?->cronStep() ?? [];
        $errors = array_merge($done['errors'] ?? [], $told['errors'] ?? []);
        // WebGenEngine's own files, once a day: how many findings (or what stopped the check), in the
        // record only (no output). It never throws, so the backup and the notices above are recorded.
        // Then WebGenEngine's own updates (updates.md §6): the same, never throwing, in the record only.
        $report = ($errors === [] ? [] : ['errors' => $errors]) + $done + $told + $security->cronStep() + ($updates?->cronStep() ?? []);
        // Then the admins told by e-mail of what turned bad or good again (security-status.md §13):
        // this run is recorded, so cron is not stopped. Never throwing either: what it sent, or what
        // stopped it, in the record only (no output).
        $report += $security->tell($people);
        // Then the published pages written again a step at a time (site.md §3.2): every page once the
        // version running is out of its trial and did not write them (an update a success), and what a
        // request left of a post's change ($rewrites says when all are written). Never throwing either.
        try {
            $rewrite = $rewrites->cronStep($api, Updates::VERSION, $updates?->onTrial() ?? false);
        } catch (\Throwable $e) {
            // A server's error by its number alone in cron's report (Db::errorShown: its words name the user and the host).
            $rewrite = ['rewrite' => ['error' => Db::errorShown($e)]];
        }
        $report += $rewrite;
        // The editions being prepared too, each on its own: one that cannot be opened stops no other
        // (standalone-editions.md §4, as editions.md §7); and the past ones kept in their own folders,
        // written as live ones (editions.md §14.3).
        foreach ($editionsKept ? $editions->all() : [] as $row) {
            if ($row['state'] !== 'preparing' && !($row['state'] === 'past' && $editions->folderOf($row) !== null)) {
                continue;
            }
            $edition = $openEdition($row);
            if (is_string($edition)) {
                $report['errors'][] = Cron::unopened($row['id'], $edition, static fn (): array|string => $openEdition($row));
                continue;
            }
            try {
                $report['editions'][$row['id']] = ['published' => $edition['api']->publishDue(Cron::PUBLISH_LIMIT)] + $edition['api']->finishRestore();
            } catch (\Throwable $e) {
                $report['errors'][] = 'edition ' . $row['id'] . ': ' . Db::errorShown($e);
            }
        }
        return $report;
    });
    // Another run holds the lock: it does the work.
    if ($report === null) {
        exit(0);
    }
    // A page published now gets the site's folder its block, as one published from the screen (§8.2).
    if (array_filter($report['published'] ?? [], static fn (array $p): bool => $p['ok']) !== [] && is_dir($site)) {
        $security->siteBlockWritten(Htaccess::ensureSite($site, $siteHtaccess, $skip, $rootAway ? null : $api->notFoundAddress(), $rootAway ? [] : $api->redirectLines(), hadBlock: $security->siteHadBlock()));
        $folderBlocks($api);
    }
    foreach ($report['errors'] ?? [] as $error) {
        fwrite(STDERR, 'wge: ' . Cron::shown($error) . "\n");
    }
    exit(($report['errors'] ?? []) === [] ? 0 : 1);
}
// WebGenEngine's own updates from the command line (updates.md §6): now, whatever autoUpdate says.
if ($cli && in_array($args[0] ?? '', ['--update', '--rollback'], true)) {
    if ($updates === null || count($args) !== 1) {
        $refuse('--update and --rollback are for a rental server\'s kit, run through its index.php (php <public folder>/index.php --update)');
    }
    $done = $args[0] === '--update' ? $updates->now() : $updates->rollback(Updates::VERSION, '#command-line');
    if (!$done['ok']) {
        $refuse(($args[0] === '--update' ? 'no update: ' : 'no rollback: ') . $done['reason'] . (isset($done['output']) ? "\n" . $done['output'] : ''));
    }
    fwrite(STDOUT, $args[0] === '--update'
        ? 'wge: switched to ' . $done['version'] . ' (on trial until cron keeps it)' . (isset($done['selfCheck']) ? '; it could not be tried first here' : '') . "\n"
        : 'wge: back to ' . $done['to'] . "\n");
    exit(0);
}
// The site's posts and pages from a WordPress export, as drafts (wp-import.md). The forms of Contact Form
// 7 it puts take no name the site's rules name (rules.json's on.form, any rule, whether its file is
// right or not: wp-plugin-data.md §2.11).
$ruleForms = static function () use ($siteData): array {
    $file = $siteData . '/' . FormRules::FILE;
    $doc = is_file($file) ? json_decode((string) file_get_contents($file), true, 64) : null;
    $names = [];
    foreach (is_array($doc) && is_array($doc['rules'] ?? null) ? $doc['rules'] : [] as $rule) {
        if (is_string($rule['on']['form'] ?? null)) {
            $names[] = $rule['on']['form'];
        }
    }
    return $names;
};
// Where the installer found a request's time short, an import from the screen goes in steps, what it
// read and converted kept between its requests in the data folder (wp-import.md §13; no backup copies it).
$wpImport = new WpImport($siteDb, $api, $format, $timeZone, ruleForms: $ruleForms, limits: $limits, steps: $siteData . '/import-steps');
if ($cli && ($args[0] ?? '') === '--import-wxr') {
    // The file, then in any order: --dry-run, --links <links.json> (one of the migration plugin's split
    // files: where the posts and pages of the others are, wp-import.md §12.1), --yoast <yoast.json>
    // (its Yoast SEO's data, §12.2), --aioseo <aioseo.json> (its All in One SEO's, §12.7) and --forms
    // <forms.json> (the forms of its Contact Form 7, as the editor's core makes them: wp-plugin-data.md §2.5).
    $dryRun = false;
    $side = ['--links' => null, '--yoast' => null, '--aioseo' => null, '--forms' => null];
    $usage = ($args[1] ?? '') === '' || str_starts_with($args[1], '--');
    for ($i = 2; $i < count($args) && !$usage; $i++) {
        if ($args[$i] === '--dry-run' && !$dryRun) {
            $dryRun = true;
        } elseif (array_key_exists($args[$i], $side) && $side[$args[$i]] === null && ($args[$i + 1] ?? '') !== '') {
            $side[$args[$i]] = $args[++$i];
        } else {
            $usage = true;
        }
    }
    if ($usage) {
        $refuse('usage: php index.php --import-wxr <file> [--links <links.json>] [--yoast <yoast.json>] [--aioseo <aioseo.json>] [--forms <forms.json>] [--dry-run]');
    }
    [$status, $out] = $wpImport->fromFile($args[1], $dryRun, '#command-line', $side['--links'], $side['--yoast'], $side['--forms'], $side['--aioseo']);
    if ($status !== 200) {
        $refuse((string) ($out['message'] ?? $out['reason'] ?? 'refused'));
    }
    $c = $out['report']['counts'];
    if (!$dryRun) {
        file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/api/import', 'status' => 200], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
    fwrite(STDOUT, sprintf("wge: %s %d drafts (%d posts and pages in the file), %d taken in before, %d left out; %d pictures as placeholder photos, %d places to fix by hand\n", $dryRun ? 'would make' : 'made', $c['create'], $c['posts'] + $c['pages'], $c['exists'], $c['skip'], $c['images'], $c['notes'])
        . (($t = $out['report']['terms']['result'] ?? null) !== null && $t['posts'] > 0 ? sprintf("wge: %s %d posts their categories and tags (%d categories and %d tags %s, %d there already, %d left out)\n", $dryRun ? 'would give' : 'gave', $t['posts'], $t['category']['made'], $t['tag']['made'], $dryRun ? 'to make' : 'made', $t['category']['found'] + $t['tag']['found'], $t['skippedCount']) : '')
        // Links to the posts and pages of the export's other files (§12.1): those yet to be made open once their files are taken in.
        . (($l = $out['report']['links'] ?? null) !== null ? sprintf("wge: %d links to the posts and pages of the export's other files go to their new addresses; %d of them are not taken in yet%s\n", $l['used'], $l['usedPlanned'], $l['laterFiles'] === [] ? '' : ' (take in the files ' . implode(', ', $l['laterFiles']) . ' too)') : '')
        // The forms of Contact Form 7 put in the pages (wp-plugin-data.md §2.5); the rest of their shortcodes stay words.
        . (($f = $out['report']['forms'] ?? null) !== null ? sprintf("wge: %s %d of the %d forms of Contact Form 7 in the pages (%d places); %d places left as words, %d of them naming no form sent\n", $dryRun ? 'would put' : 'put', count(array_filter($f['items'], static fn (array $i): bool => $i['placed'] > 0)), $f['sent'], $f['placed'], $f['notPlaced'] + $f['missing'], $f['missing']) : '')
        . ($dryRun ? '' : 'wge: the report is on the screen "' . Words::say('site.import.screen') . '" (import ' . $out['run'] . ")\n")
        // Old addresses that lead to pages published already: their 301 lines in the site's block (redirects.md §4).
        . ($dryRun || !($api->redirects()?->exists() ?? false) ? '' : siteHtaccessNote($site, $siteHtaccess, $skip, $rootAway ? null : $api->notFoundAddress(), $rootAway ? [] : $api->redirectLines(), $security)));
    if (!$dryRun && ($api->redirects()?->exists() ?? false)) {
        $folderBlocks($api);
    }
    exit(0);
}
if ($cli && ($args[0] ?? '') === '--rebuild' && ($args[1] ?? '') === '--edition') {
    // One edition's pages written again (standalone-editions.md §4): the root's with its own id, as below otherwise.
    $row = $editionsKept && count($args) === 3 ? $editions->find((string) $args[2]) : null;
    if ($row === null) {
        $refuse($editionsKept ? 'usage: php index.php --rebuild --edition <id> (an edition this server keeps)' : 'this server keeps no editions');
    }
    $edition = $openEdition($row);
    if (is_string($edition)) {
        $refuse('edition ' . $row['id'] . ': ' . $edition);
    }
    $ids = $edition['api']->rebuildSite();
    fwrite(STDOUT, 'wge: edition ' . $row['id'] . ': wrote ' . count($ids) . " published pages again, with the contents page and style.css\n");
    exit(0);
}
if ($cli && ($args[0] ?? '') === '--rebuild') {
    $ids = $api->rebuildSite();
    // The other editions too, each on its own: one that cannot be opened stops no other (editions.md §7).
    $editionsFailed = false;
    foreach ($editionsKept ? $editions->all() : [] as $row) {
        // The live one is the root's, written above (§2.4).
        if ($row['state'] === 'live') {
            continue;
        }
        $edition = $openEdition($row);
        if (is_string($edition)) {
            fwrite(STDERR, 'wge: edition ' . $row['id'] . ': ' . $edition . "\n");
            $editionsFailed = true;
            continue;
        }
        fwrite(STDOUT, 'wge: edition ' . $row['id'] . ': wrote ' . count($edition['api']->rebuildSite()) . " published pages again\n");
    }
    $forms?->writePages();
    // A file that could not be written whole (the folder full, say) stays as it was: said, and every
    // page left to write again for this version, so that cron (or the editors' requests) does once it
    // can, and the screens say it is not done (site.md §3.3).
    if (($unsaved = $api->unsaved()) !== []) {
        fwrite(STDERR, 'wge: could not write ' . count($unsaved) . ' files of the site (each left as it was; is the disk full?): ' . implode(', ', array_slice($unsaved, 0, 10)) . "\n");
        try {
            $rewrites->startAll(Updates::VERSION, $api->rebuildUnits());
        } catch (\Throwable $e) {
            fwrite(STDERR, 'wge: ' . $e->getMessage() . "\n");
        }
        exit(1);
    }
    // Every page written by this version: cron has nothing left to write again (site.md §3.2).
    $rewrites->markWritten(Updates::VERSION);
    fwrite(STDOUT,'wge: wrote ' . count($ids) . " published pages again, with the contents page and style.css\n" . siteHtaccessNote($site, $siteHtaccess, $skip, $rootAway ? null : $api->notFoundAddress(), $rootAway ? [] : $api->redirectLines(), $security));
    // The editions' folders' blocks as the setting says now (§0.7): taken out where it was taken away.
    $folderBlocks($api);
    exit($editionsFailed ? 1 : 0);
}
// A backup put back from the command line, for when the screen cannot be opened (standalone.md
// §8.8): as the screen "バックアップ" puts one back (Api's restore): a backup of now taken first,
// the tables of Backups::RESTORED put back, the people, their second step and the plugins' approvals
// as they are now (Backups::KEPT), the pictures gone from media/ brought back, the pages written again.
if ($cli && ($args[0] ?? '') === '--restore-backup') {
    $id = (string) ($args[1] ?? '');
    if (count($args) !== 2 || preg_match('/^' . Backups::ID . '$/D', $id) !== 1) {
        $refuse('usage: php index.php --restore-backup <the backup\'s name, as in data/backups/> (put back as the screen does: the people, their second step and the plugins\' approvals stay as they are now)');
    }
    [$status, $reply] = $api->restoreFromBackup($id);
    file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/command-line/restore-backup', 'status' => $status], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    if ($status !== 200) {
        $refuse('not put back: ' . (string) ($reply['reason'] ?? $status) . (isset($reply['before']) ? ' (the site as it was is in the backup ' . $reply['before'] . ')' : ''));
    }
    $unwritten = is_array($reply['unwritten'] ?? null) ? count($reply['unwritten']) : 0;
    fwrite(STDOUT, 'wge: put back ' . $id . '; the site as it was is in the backup ' . (string) ($reply['before'] ?? '') . ($unwritten > 0 ? "; {$unwritten} pages not written over (files there that WebGenEngine did not write)" : '') . "\n");
    exit(0);
}
// What changed outside WebGenEngine's block of a .htaccess, or in the site's other .htaccess, .user.ini
// and php.ini, accepted as it is now by the operator (security-status.md §4.8): what the screen cannot
// show whole (too many lines, a line too long, a link) is accepted only here.
if ($cli && ($args[0] ?? '') === '--accept-htaccess') {
    $what = $args[1] ?? '';
    if ($integrity === null || count($args) !== 2 || !in_array($what, ['public', 'site', 'site-configs', 'above'], true)) {
        $refuse('usage: php index.php --accept-htaccess public|site|site-configs|above (the editor\'s .htaccess, the site\'s, the .htaccess, .user.ini and php.ini below the site\'s folder and its links, or the .htaccess in the folders above both: what changed in them, accepted as it is now)');
    }
    $change = match ($what) { 'site-configs' => $integrity->configsChange(), 'above' => $integrity->aboveChange(), default => $integrity->outsideChange($what) };
    $done = $integrity->acceptAsItIs($what, '#command-line');
    if (!$done['ok']) {
        $refuse('not accepted: ' . $done['reason']);
    }
    file_put_contents($data . '/audit.jsonl', json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'actor' => '#command-line', 'path' => '/api/security/htaccess/accept', 'status' => 200], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    $counts = $change === null || $change === [] || isset($change['unchecked']) ? 'nothing had changed' : (isset($change['many'])
        ? "{$change['lineCount']} lines now, {$change['acceptedLineCount']} before"
        : implode(', ', array_map(static fn (string $k): string => ($change[$k . 'Count'] ?? 0) . " {$k}", array_values(array_filter(['added', 'changed', 'removed'], static fn (string $k): bool => isset($change[$k . 'Count']))))));
    fwrite(STDOUT, "wge: accepted {$what} as it is now ({$counts})\n");
    exit(0);
}
if ($cli) {
    // As put on a server, the public folder's index.php runs this file (tools/build-rental.php); while
    // developing, this file itself.
    $refuse('usage: php index.php --add-admin <name> | --reset-2fa <name> | --rebuild | --cron | --update | --rollback | --restore-backup <name> | --db-export <folder> | --db-import <folder> [--replace] | --import-wxr <file> | --accept-htaccess public|site|site-configs|above | --measure-limits | --edition-switch <id> --archive-path <folder> | --edition-switch-undo | --edition-folders --folder <name> | --edition-top <id> | --edition-rename <id> [--to <new id>] [--label <name tag>] [--folder <public folder>] [--no-redirect] [--dry-run] (while developing: php -S 127.0.0.1:8080 packages/server/standalone-entry.php, or php packages/server/standalone-entry.php --…)');
}
// The site's settings, theme and data types from the admins' screen (site-settings.md); a plugin's zip
// taken into the site writes its types through the same (nocode-plugins.md §4.9).
$siteAdmin = new SiteAdmin($siteData, $siteOperator, $open, $siteDb, $packages . '/source', scriptsAllowed: $viewerScripts);
$pluginFiles = $plugins === null ? null : new PluginFiles($api, $plugins, $format, $site, $timeZone, forms: $forms === null ? null : $forms->publishedForms(...));
// The editions' own ways (standalone-editions.md §2.3, §3): what Standalone's 'editions' answers. Each
// edition is said with its key from the row it is said from ($editions' keysSaid).
$editionsWays = static function (string $method, string $path, string $body, array $headers) use ($editions, $editionEnv, $editionCopy, $switcher, $editionAdmin, $visibility, $currentSite, $renamer, $holdForTest, $withBlocksOut, $switchDone, $folderRenamed): ?array {
    // The editions in brief, to all signed in (Standalone::ROUTES; edition-switcher.md §4): read without
    // the lock, no table made (all() reads none without the ledger; an older edition_visibility gains its
    // columns as at every start, live() reading all() before this). MySQL and MariaDB keep none: none listed.
    if ($path === '/api/editions/brief') {
        return $method === 'GET' ? [200, ['ok' => true, 'editions' => $editions === null ? [] : Editions::brief($editions->all())]] : null;
    }
    // (The tests' hold, WGE_TEST_WRITE_HOLD: a change asked before another moved the live one, the
    // site opened above as it was then; edition-rename.md §9.8.)
    if ($method === 'POST' && $editions !== null) {
        $holdForTest();
    }
    if ($editions === null) {
        if ($path !== '/api/editions') {
            return null;
        }
        return $method === 'GET' ? [200, ['ok' => true, 'editions' => [], 'standalone' => true, 'unavailable' => Words::say('site.edition.sqlite-only')]]
            : [409, ['ok' => false, 'reason' => 'edition-sqlite-only', 'message' => Words::say('site.edition.sqlite-only')]];
    }
    if ($path !== '/api/editions') {
        if ($switcher === null || $editionAdmin === null) {
            return null;
        }
        // What the screen was given with the edition it writes (the list's row, ping): another edition
        // with that id now refuses the write, checked under the server's lock (edition-rename.md §8.2).
        // Never sent (the command line, a screen before it): as before.
        $key = is_string($headers['x-wge-edition-key'] ?? null) ? $headers['x-wge-edition-key'] : null;
        // Its settings, theme and data types, and their versions before (as the front's).
        if (preg_match('#^/api/editions/(' . Editions::ID . ')/(settings|theme|types)(/history|/restore)?$#D', $path, $m) === 1) {
            $what = $m[2] . ($m[3] ?? '');
            $row = $editions->find($m[1]);
            // (Kept in its own folder, the live one is still the one the site's screens edit, §0.5.)
            $atRoot = $row !== null && $row['state'] === 'live';
            if ($method === 'GET') {
                if (($m[3] ?? '') === '/restore') {
                    return null;
                }
                [$status, $reply] = $editionAdmin->get($m[1], $what);
                return [$status, $reply + ($atRoot && $status === 200 ? ['atRoot' => true] : [])];
            }
            if (($m[3] ?? '') === '/history') {
                return null;
            }
            // The one at the root is changed on the site's own screens, which write the same files (§2.1).
            if ($atRoot) {
                return [409, ['ok' => false, 'reason' => 'edition-at-root', 'message' => Words::say('site.edition.at-root')]];
            }
            return $editionAdmin->post($m[1], $what, $body, $key);
        }
        if (preg_match('#^/api/editions/(' . Editions::ID . ')/remove$#D', $path, $m) === 1) {
            return $method === 'POST' ? $editionAdmin->post($m[1], 'remove', $body, $key) : null;
        }
        // Its name tag and id (edition-rename.md §3): nothing of the published site is written, so nothing
        // at the root is written again after (a private one's pages, in its data, are: $renamer); it takes
        // the server's lock itself, alone (its look none).
        if (preg_match('#^/api/editions/(' . Editions::ID . ')/rename$#D', $path, $m) === 1) {
            if ($method !== 'POST' || $renamer === null) {
                return null;
            }
            // A private one's pages are written again: to its end even when the browser stops waiting.
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            $input = json_decode($body, true);
            // Its public folder renamed too (§4.2): the published files move; no folder keeps a block of
            // WebGenEngine's meanwhile (standalone-editions.md §0.7), taken out by the rename under its lock
            // once the key (§9.5) and its look let it (§9.8), and after it the root is written again as the
            // live one has it now. Its name tag and id alone take none out.
            return $withBlocksOut(static fn (\Closure $out): array => $renamer->rename($m[1], $input, $key, false, $out), $folderRenamed);
        }
        // How it is shown (editions.md §5.1): its files move, so it runs to its end as a switch does.
        // The live one changed, the root is written again as it is shown now (standalone-editions.md §3).
        if (preg_match('#^/api/editions/(' . Editions::ID . ')/visibility$#D', $path, $m) === 1) {
            if ($method !== 'POST' || $visibility === null) {
                return null;
            }
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            // Its folder may be taken away: no block of WebGenEngine's left in it (standalone-editions.md §0.7),
            // taken out by the change once nothing refuses it (edition-rename.md §9.8).
            return $withBlocksOut(static fn (\Closure $out): array => $visibility->change($m[1], json_decode($body, true), $key, $out),
                static fn (int $status, array $reply): bool => $status === 200 && ($reply['ok'] ?? false) === true && ($editions->live()['id'] ?? null) === $m[1]);
        }
        if ($method !== 'POST') {
            return null;
        }
        // A switch writes two whole sites: it runs to its end even when the browser stops waiting.
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $input = json_decode($body, true);
        // One that may take a folder away finds no block of WebGenEngine's there (standalone-editions.md
        // §0.7): taken out by it once nothing refuses it, put back after as the live one has them then
        // (edition-rename.md §9.8). Its look (dryRun, preview) takes none out.
        if ($path === '/api/editions/undo-switch') {
            $dry = is_array($input) && ($input['dryRun'] ?? false) === true;
            return $withBlocksOut(static fn (\Closure $out): array => $switcher->undo($dry, $out), $switchDone);
        }
        if (preg_match('#^/api/editions/(' . Editions::ID . ')/switch(/preview)?$#D', $path, $m) === 1) {
            return isset($m[2]) ? $switcher->preview($m[1], $input, $key) : $withBlocksOut(static fn (\Closure $out): array => $switcher->run($m[1], $input, $key, $out), $switchDone);
        }
        if ($path === '/api/editions/folders') {
            // The live one moved to its own folder, its look first with dryRun (editions.md §14.4).
            return $withBlocksOut(static fn (\Closure $out): array => $switcher->folders($input, false, $out), $switchDone);
        }
        if ($path === '/api/editions/top') {
            // Where the page at the site's top sends (§14.6): nothing else at the root changes.
            return $switcher->changeTop($input, $key);
        }
        return null;
    }
    if ($method === 'POST') {
        // Copying a whole site may take long: it runs to its end even when the browser stops waiting.
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $input = json_decode($body, true);
        // The first time, the site at the root not named: the name the list says (current, §0.8).
        // One named in a form not an edition's is refused as before (first-needed).
        if (is_array($input) && ($input === [] || !array_is_list($input)) && !isset($input['first']) && !$editions->exist()) {
            $current = $currentSite($headers);
            $input['first'] = ['id' => $current['id'], 'label' => $current['label']];
        }
        // The edition it copies from (copy.from, filesFrom), named by the key the screen was given with it
        // (edition-rename.md §8.2): checked where its row is read again under the server's lock.
        return $editions->create($input, $editionEnv, $editionCopy, is_string($headers['x-wge-edition-key'] ?? null) ? $headers['x-wge-edition-key'] : null);
    }
    // The list as the front's (whether a switch runs, the last one, for its undo), said to be a
    // server on its own's: the screen offers what this one has (standalone-editions.md §2.3).
    if ($editionAdmin !== null) {
        [$status, $listed] = $editionAdmin->list();
        return [$status, $listed + ['standalone' => true]];
    }
    // Without the ledger the editions are none, as before; the site at the root is said apart, as
    // the live first edition it becomes, under the name it takes by default (§0.8). Nothing written.
    $kept = $editions->exist();
    return [200, ['ok' => true, 'editions' => $kept ? $editions->described() : [], 'standalone' => true] + ($kept ? [] : ['current' => $currentSite($headers)])];
};
$standalone = new Standalone(
    $accounts,
    $api,
    $siteDb,
    $packages,
    $site,
    $origins,
    $data . '/audit.jsonl',
    copySamples: $opened['copySamples'],
    // The editor's preview has the design too (design.md §7); without one, the theme as before.
    theme: $design->live() === null ? $theme : $design->theme(),
    // theme.json's own fonts are shown on the design screen too: their hosts are let in by the editor's
    // policy, whatever the design (standalone.md §7.1).
    fontThemes: [$theme],
    // An http:// public site's origin, for the security screen's check of its folder (standalone.md §7.1.2).
    siteUrl: $siteUrl,
    // Where the time limit is short and cannot be extended, a backup's ticket says so (installer.md §16.1).
    limits: $limits,
    base: $base,
    // Plugins' scripts only where the site is on an origin of its own, or where the operator said so (§8.3).
    viewerScripts: $viewerScripts,
    passphraseFile: $data . '/' . Standalone::PASSPHRASE_FILE,
    probes: $accounts->hasUsers() ? [] : probes($data, $kit ?? $packages),
    siteHtaccess: $siteHtaccess,
    siteHtaccessSkip: $skip,
    forms: $forms,
    // The forms' rules, seen and changed by admins (rules.md).
    rules: $opened['rules'],
    // Why the forms are off, when they are: their ways' 404 says it (no site's address set).
    formsOff: $opened['formsOff'] ?? null,
    secondFactorRequired: $secondFactor === 'required',
    secondFactorResetFile: $data . '/reset-second-factor.txt',
    // The site's settings, theme and data types from the admins' screen (site-settings.md).
    // Google Analytics and Google Tag Manager only where plugins' scripts may run (analytics.md, tag-manager.md).
    siteAdmin: $siteAdmin,
    // The same plugins as Api's: WGE's own are told by the bytes read once, here (plugins.md §9).
    plugins: $plugins,
    // Taking a WordPress export in, admins only (wp-import.md §6).
    wpImport: $wpImport,
    security: $security,
    // The people's own e-mail: a sign-in from a new browser, requests to publish (mail.md §12).
    notices: $people,
    // Signing in with a passkey, on top of the second step (passkey.md); where the site shares the
    // editor's origin, only when the operator said so (§2.4). A passkey added is told of to the person
    // by e-mail, in fixed words, where they confirmed an address (mail.md §14.1, passkey.md §6).
    passkeys: new Passkeys($db, $accounts, onAdded: Passkeys::noticeBy($people), allowed: $passkeysAllowed),
    // The site's source as a zip (site-export.md): its settings as served, as site.json says them.
    siteSource: new SiteSource($api, $siteDb, $format, $opened['data'], $rootSiteDir, $siteData, SiteAdmin::merged($siteOperator, SiteAdmin::readScreen($siteData . '/' . SiteAdmin::FILE)), $rootSiteUrl, $timeZone),
    // WebGenEngine's own updates (updates.md §9), a rental server's kit only.
    updates: $updates,
    // A block theme's header and footer as drafts of the site's, admins only (theme-import.md §11).
    themeParts: new WpThemeParts($siteDb, $api, $format),
    // A plugin as a zip: the site's parts and types taken out, and one without scripts added from the
    // screen in the data folder's plugins-added/, admins only (nocode-plugins.md §4.3, §4.4). Its rules are
    // checked against the forms the site publishes before it is added (§5.9).
    pluginFiles: $pluginFiles,
    // A plugin's zip taken into the site: its parts as drafts, its types into types.json, its rules
    // (turned off) into rules.json, each by its own screen's way, admins only (nocode-plugins.md §4.9).
    // Signing in with another provider's account (external-login.md); its documents kept in the data folder.
    externalLogin: $external === null ? null : new ExternalLogin($db, $external['config'], $external['secret'], $data . '/external-login.json'),
    pluginAdopt: $pluginFiles === null ? null : new PluginAdopt($pluginFiles, $api, $plugins, $siteAdmin, $opened['rules'], $forms === null ? null : $forms->publishedForms(...)),
    // /e/<id>/: an edition's own pages, opened when asked, by those signed in (standalone-editions.md §2.3).
    edition: !$editionsKept ? null : static function (string $id) use ($editions, $openEdition): array|string|null {
        $row = $editions->find($id);
        if ($row === null) {
            return null;
        }
        $edition = $openEdition($row);
        // Whether it is stopped (private): the live one not stopped is the site at the root, whose
        // publishing does the root's after-work at its address too (Standalone::forEdition).
        // And what tells it from any other, against which the editor's writes are checked (edition-rename.md §3.4).
        return is_string($edition) ? $edition : $edition + ['state' => $row['state'], 'folder' => $editions->folderOf($row), 'private' => Editions::isPrivate($row), 'key' => Editions::keyOf($row), 'label' => $row['label']];
    },
    // GET /api/editions lists them (none before the first is made: the site at the root said apart, as
    // current, standalone-editions.md §0.8); POST makes one, the first time with the site at the root
    // named too (first: {id, label}; not given, the name current says). On MySQL or MariaDB there are
    // none (§1.3).
    // The switch, its look first, and taking the last one back (§2.3, §2.5): Standalone asks who one is
    // again first, and turns them away where PHP's time is short.
    editions: $editionsWays,
    // The live edition, said by ping at the root, once the server keeps editions.
    // With what tells it from any other (edition-rename.md §3.4), which ping says too.
    here: $editionsKept && ($liveRow = $editions->live()) !== null ? Editions::said($liveRow) + ['key' => Editions::keyOf($liveRow)] : null,
    // After a switch, the people and their sessions are in the first database, the site's in the live one's.
    people: $rootRow === null ? null : $db,
    // A private edition's pages, at /view/<id>/ to whoever is signed in (standalone-editions.md §3).
    view: !$editionsKept ? null : static function (string $id, string $rest, string $viewBase, string $method) use ($editions): ?array {
        $row = $editions->find($id);
        return $row === null || !Editions::isPrivate($row) ? null : \WebGenEngine\Server\PrivateView::fileOf($editions, $method, $row, $rest, $viewBase);
    },
    // The live edition seen at an address of its own: the site's .htaccess block says nothing of its
    // page for addresses not found nor of its old addresses (standalone-editions.md §0.6); its own
    // folder's block has its 301 lines (§0.7).
    siteAwayDir: $rootAway ? $rootSiteDir : null,
    // An old id of an edition renamed, sent on to its id now (edition-rename.md §3.3): only one no edition has.
    renamed: !$editionsKept ? null : static fn (string $id): ?string => $editions->find($id) === null ? $editions->renamedTo($id) : null,
    // The editor's code under /e/<id>/, as the fast way above gives it (standalone.md §7.2).
    editionCode: $editionCode,
    // People's AI agents (mcp.md): their access keys, kept with the people and their sessions (the first
    // database, after a switch of editions too), and the way in at <editor>/api/mcp.
    accessKeys: new AccessKeys($db, $accounts),
    // What those agents ask an admin to change, pressed on the home screen (mcp.md §5.2).
    proposals: new \WebGenEngine\Server\Proposals($db),
);
// While a switch of editions runs, every other write waits (editions.md §9): the answer says so and
// nothing is changed. Each write holds the lock, shared, to its end. Without editions, as before.
$editionsWriting = null;
// The editions' own ways are not held: making one waits for nothing, and the switch takes the lock
// itself, for itself alone.
if ($editionsKept && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && preg_match('#/api/editions(?:/[^/]+/(?:switch(?:/preview)?|settings|theme|types|remove|visibility|rename|settings/restore|theme/restore|types/restore)|/undo-switch|/folders|/top)?$#D', explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2)[0]) !== 1) {
    $holdForTest();
    $editionsWriting = $editions->lockShared();
    // The live one moved since this request began (§9.6): what was opened above writes where it no
    // longer is. Refused as while a switch runs; nothing done.
    if ($editionsWriting !== null && $rootPlace($editions) !== $rootOpened) {
        $editions->unlock($editionsWriting);
        $editionsWriting = null;
    }
    if ($editionsWriting === null) {
        http_response_code(409);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode(['ok' => false, 'reason' => 'edition-switching', 'message' => Editions::busy()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return true;
    }
}
// Changing them writes every published page again: let it finish however long it takes, and if the
// browser goes meanwhile (as an edition's are, editions.md §6). A rental server may have turned
// either off (disable_functions): then as it is.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && preg_match('#/api/' . Standalone::LONG_WRITES . '$#D', (string) ($_SERVER['REQUEST_URI'] ?? '')) === 1) {
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
}
// (The tests' hold for a request that only reads, a ping among them: §9.7.)
if ($editionsKept && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $holdForTest();
}
[$status, $replyHeaders, $out] = $standalone->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $_SERVER['REQUEST_URI'] ?? '/',
    (string) file_get_contents('php://input'),
    Standalone::headersFrom($_SERVER, function_exists('getallheaders') ? getallheaders() : null),
);
// Notices waiting (mail.md §22.3): the answer goes on to the end even if the browser goes first, and,
// where PHP cannot end it itself, it says its length and that the connection closes after it.
// Without any, the answer as it always was.
$waiting = $outbox !== null && $outbox->count() > 0;
if ($waiting) {
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    // (An answer sent as it is written says its own length already: the CSV of the messages, a backup taken out.)
    if (is_string($out)) {
        $replyHeaders = Outbox::closing((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $status, $out) + $replyHeaders;
    }
}
// The CSV of the messages (forms.md §7.2) and a backup taken out (operations.md §3.3): what waits
// (every admin's notice) is sent before it, so that they are told even when its sending is cut off
// (the browser stopped, a server's time limit).
if ($waiting && $out instanceof \Closure) {
    if (function_exists('set_time_limit')) {
        @set_time_limit($outbox->limit($smtp));
    }
    $outbox->run();
    $waiting = false;
}
http_response_code($status);
foreach ($replyHeaders as $name => $value) {
    // Several of one name (the session's cookie and the browser's mark, mail.md §13) are each sent.
    foreach ((array) $value as $i => $one) {
        header($name . ': ' . $one, $i === 0);
    }
}
if ($out instanceof \Closure) {
    // An answer too large to hold (the CSV of the messages, forms.md §7.2; a backup taken out,
    // operations.md §3.3): sent as it is written, past any of PHP's output buffers, so that its memory
    // stays small (one that cannot be ended, as Outbox::endAnswer: no loop for ever).
    while (ob_get_level() > 0 && @ob_end_flush()) {
    }
    $out();
} else {
    echo $out;
}
if ($waiting) {
    // The answer ended (PHP-FPM, LiteSpeed, or flushed), the time to send counted afresh (with the longer
    // work's: a ping's catching up, the summary's check; operations.md §1.2.1), then sent.
    Outbox::endAnswer();
    if (function_exists('set_time_limit')) {
        @set_time_limit($outbox->limit($smtp));
    }
    $outbox->run();
}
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
// $notFound: Api::notFoundAddress, or false to keep what the block has (site.md §11); $redirects:
// Api::redirectLines, or false to keep those it has (redirects.md §4); $hadBlock: the block was there
// once (Security::siteHadBlock(), security-status.md §4.8).
function siteHtaccessNote(string $site, bool|string $mode, array $skip, string|false|null $notFound, array|false $redirects, ?Security $security = null): string
{
    if (!is_dir($site)) {
        return '';
    }
    $r = Htaccess::ensureSite($site, $mode, $skip, $notFound, $redirects, hadBlock: $security?->siteHadBlock() ?? false);
    $security?->siteBlockWritten($r);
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
