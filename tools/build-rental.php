<?php
// Makes the files to put on a rental server (docs/design/standalone.md §8): a public folder with
// index.php and .htaccess only, and the WebGenEngine folder with the program, the settings and the
// data, under a name no one guesses. Only what runs there is copied: no tests, no fixtures, no
// development server (router.php, which anyone could save and publish with), no scripts.
//
//   php tools/build-rental.php <out folder> [--inside] [--home=<path from the public folder>]
//       [--version=<x.y.z>] [--update-keys=<file>] [--update-source=<url>]
//
// By default the WebGenEngine folder is meant to go beside the public folder (../wge-<random>).
// --inside puts it in the public folder, for servers where nothing can be put outside it; its
// .htaccess refuses every request either way (requirements R7: wherever it is put).
// --version, --update-keys and --update-source write a release's version (tools/build-update.php),
// or a test kit's release keys and releases' address, into Updates.php (docs/design/updates.md §3):
// the keys file has one key a line, "<name> <ML-DSA-87 public key in base64>". Without --update-keys the
// keys are Updates::KEYS', and nothing is made while none is registered there: a kit without a key
// would never find an update (an empty keys file makes one on purpose, for the tests).

declare(strict_types=1);

require __DIR__ . '/../packages/server/Htaccess.php';
require __DIR__ . '/../packages/server/Integrity.php';
require __DIR__ . '/../packages/server/Zip.php';
require __DIR__ . '/../packages/server/Updates.php';

use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\MlDsa;
use WebGenEngine\Server\Updates;

$args = array_slice($argv, 1);
$out = null;
$inside = false;
$homeFromPublic = null;
$version = null;
$updateKeys = null;
$updateSource = null;
foreach ($args as $arg) {
    if ($arg === '--inside') {
        $inside = true;
    } elseif (str_starts_with($arg, '--home=')) {
        $homeFromPublic = substr($arg, 7);
    } elseif (str_starts_with($arg, '--version=')) {
        $version = substr($arg, 10);
        if (!Updates::validVersion($version)) {
            fail('--version= is a version such as 1.2.3');
        }
    } elseif (str_starts_with($arg, '--update-keys=')) {
        $updateKeys = readKeys(substr($arg, 14));
    } elseif (str_starts_with($arg, '--update-source=')) {
        $updateSource = substr($arg, 16);
        if (preg_match('#^(?:https://[A-Za-z0-9.-]+|http://(?:127\.0\.0\.1|localhost)(?::[0-9]{1,5})?)(?:/[A-Za-z0-9._~/-]*)?$#D', $updateSource) !== 1) {
            fail('--update-source= is an https:// address (http:// only for 127.0.0.1 and localhost)');
        }
    } elseif ($out === null && !str_starts_with($arg, '--')) {
        $out = $arg;
    } else {
        fail("unknown argument: {$arg}");
    }
}
if ($out === null) {
    fail('usage: php tools/build-rental.php <out folder> [--inside] [--home=<path from the public folder>] [--version=<x.y.z>] [--update-keys=<file>] [--update-source=<url>]');
}
if (file_exists($out) && (!is_dir($out) || (scandir($out) ?: []) !== ['.', '..'])) {
    fail("{$out} is there already and not empty; nothing was written");
}
if ($inside && $homeFromPublic !== null) {
    fail('--inside and --home= are two answers to the same question; give one');
}
if ($updateKeys === null && Updates::usable(Updates::KEYS) === []) {
    fail('Updates::KEYS has no release key registered yet, and a kit without one would never find an update: put the public key there (docs/design/updates.md §10), or give a keys file with --update-keys= (for a kit to try: packages/server/fixtures/update-keys-tests.txt); nothing was written');
}

$name = 'wge-' . bin2hex(random_bytes(8));
$homeFromPublic ??= $inside ? $name : '../' . $name;
if (preg_match('#^(\.\./)*[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#D', $homeFromPublic) !== 1) {
    fail('--home= is a relative path of plain names, such as ../wge or ../../private/wge');
}
$repo = dirname(__DIR__);
$public = $out . '/public';
$home = $inside ? $public . '/' . $name : $out . '/' . $name;

// The program: the files that run, as in the Dockerfile, with the standalone entry instead of the front's.
$server = ['Accounts.php', 'Api.php', 'Blog.php', 'Data.php', 'Htaccess.php', 'PageStore.php', 'Plugins.php', 'Site.php', 'Standalone.php', 'StaticFiles.php', 'standalone-entry.php'];
// Where the editor is, and its code answered before the large files are read (docs/design/standalone.md
// §7.2): the entry reads them first, Standalone.php, Integrity.php and Updates.php read them too.
$server = [...$server, 'EditorPlace.php', 'EditorFiles.php'];
// MySQL or MariaDB where settings.php names one (docs/design/mysql.md): the entry reads it, and the
// catalog of the tables it makes (§2.4).
$server = [...$server, 'MysqlDb.php', 'Schema.php'];
// Contact forms (forms.md): the server on its own takes their messages.
$server[] = 'Forms.php';
// Publishing at a set time, cron and the backups (docs/design/operations.md).
$server = [...$server, 'Schedules.php', 'Cron.php', 'Backups.php'];
// The site's design: the fonts admins choose on the screen (docs/design/design.md).
$server[] = 'Design.php';
// The site's kind, names, icon, theme and data types, chosen on the screen and checked as an
// edition's are (docs/design/site-settings.md).
$server = [...$server, 'Editions.php', 'SiteFiles.php', 'SiteAdmin.php'];
// The editions: an edition made as a copy of another (docs/design/standalone-editions.md §3).
$server[] = 'EditionCopy.php';
// And switched: the pages put where pages left the root (standalone-editions.md §2.5).
$server = [...$server, 'EditionSwitch.php', 'MovedPages.php', 'StoppedPages.php', 'TopPage.php'];
// Their settings, theme and types, and how each is shown: a private one at /view/<id>/ (§3).
$server = [...$server, 'EditionAdmin.php', 'EditionVisibility.php', 'PrivateView.php'];
// Their name tags and ids changed, the old ids sent on (docs/design/edition-rename.md §3).
$server[] = 'EditionRename.php';
// E-mail, and the notices that a contact form took a message (docs/design/mail.md).
$server = [...$server, 'Mail.php', 'FormNotices.php'];
// The forms' rules (docs/design/rules.md).
$server[] = 'FormRules.php';
// The security status, and the check of these files against the list written below (security-status.md).
$server = [...$server, 'Integrity.php', 'Security.php'];
// The uploaded files listed to be chosen again (docs/design/media.md).
$server[] = 'Media.php';
// A blog's categories and tags (docs/design/taxonomy.md).
$server[] = 'Taxonomy.php';
// Taking a WordPress export in (docs/design/wp-import.md), with ACF's values (wp-plugin-data.md §9.11).
$server = [...$server, 'Wxr.php', 'WpContent.php', 'PhpSerialized.php', 'WpData.php', 'WpImport.php'];
// A block theme's header and footer made the site's drafts (docs/design/theme-import.md §11).
$server[] = 'WpThemeParts.php';
// The people's own e-mail notices (a sign-in from a new browser, requests to publish), and SMTP (mail.md §12–§16).
$server = [...$server, 'Notices.php', 'Smtp.php', 'SecretFile.php'];
// What the mails to WGE's users share: their language, a time and a name in it (docs/design/admin-english.md §35).
$server[] = 'MailWords.php';
// The notices sent once the answer is out (mail.md §22).
$server[] = 'Outbox.php';
// Signing in with a passkey (docs/design/passkey.md).
$server[] = 'Passkeys.php';
// People's AI agents: their access keys and the way in over MCP (docs/design/mcp.md).
$server = [...$server, 'AccessKeys.php', 'Mcp.php', 'Proposals.php'];
// Signing in with another provider's account (docs/design/external-login.md).
$server[] = 'ExternalLogin.php';
// The site's source as a zip, taken out and put back (docs/design/site-export.md).
$server = [...$server, 'Zip.php', 'SiteSource.php'];
// A plugin as a zip, taken out and added from the screen (docs/design/nocode-plugins.md §4.3, §4.4).
$server[] = 'PluginFiles.php';
// A plugin's zip taken into the site, its parts, types and rules the site's own (nocode-plugins.md §4.9).
$server[] = 'PluginAdopt.php';
// A plugin's screen in the admin: its shell, files and headers (docs/design/plugin-admin-ui.md).
$server[] = 'PluginUi.php';
// WebGenEngine's own updates, signed (docs/design/updates.md); its version, keys and the releases'
// address as given here (Updates::stamp).
$server[] = 'Updates.php';
// The ML-DSA check of the updates, the external sign-in and the passkeys (docs/design/post-quantum.md).
$server[] = 'MlDsa.php';
// Old addresses sent on to where their pages are now (docs/design/redirects.md).
$server[] = 'Redirects.php';
// Links that show a page's draft to someone not signed in (docs/design/editor-ux.md §3.15).
$server[] = 'PreviewLinks.php';
// Last year still written in the pages (docs/design/editor-ux.md §3.18).
$server[] = 'YearCheck.php';
// The server's words in each language, and their tables (docs/design/admin-english.md).
$server[] = 'Words.php';
copyTree($repo . '/packages/server/words', $home . '/packages/server/words', static fn (string $f): bool => str_ends_with($f, '.json'));
foreach ($server as $file) {
    $content = read($repo . '/packages/server/' . $file);
    if ($file === 'Updates.php') {
        try {
            $content = Updates::stamp($content, $version, $updateKeys, $updateSource);
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
    }
    put($home . '/packages/server/' . $file, $content);
}
// The ML-DSA signature check in pure PHP: the files of pqcrypto_compat it needs, as they are, with its
// licence (post-quantum.md §3).
copyTree($repo . '/packages/pqcrypto-compat', $home . '/packages/pqcrypto-compat', static fn (string $f): bool => true);
$source = ['schema.json', 'theme.default.json', 'render/base.css', 'js/render.mjs', 'js/sanitize-html.mjs', 'js/source-format.mjs', 'php/HtmlSanitizer.php', 'php/Renderer.php', 'php/SourceFormat.php'];
// The site's parts, expanded by both renderers (source-format.md §13).
$source = [...$source, 'js/parts.mjs', 'php/Parts.php'];
// The site's layouts, a page put in its own before it is written (rendering.md §7.21).
$source = [...$source, 'js/templates.mjs', 'php/Templates.php'];
// The plugins' displays, each thing of a list filled and written (display-templates.md; Renderer.php reads it).
$source = [...$source, 'js/displays.mjs', 'php/Displays.php'];
// The fonts a design may choose, read by the server and the screen alike (design.md).
$source = [...$source, 'fonts.json', 'js/fonts.mjs', 'php/Fonts.php'];
// The words of what a source breaks, which both read, and their table (docs/design/admin-english.md §36).
$source = [...$source, 'js/messages.mjs', 'php/Messages.php'];
copyTree($repo . '/packages/source/words', $home . '/packages/source/words', static fn (string $f): bool => str_ends_with($f, '.json'));
foreach ($source as $file) {
    put($home . '/packages/source/' . $file, read($repo . '/packages/source/' . $file));
}
copyTree($repo . '/packages/editor', $home . '/packages/editor', static fn (string $f): bool => !str_ends_with($f, '.test.mjs') && $f !== 'serve.mjs');
// The plugins that come with WebGenEngine: listed on the screen as they are, with no copy in
// data/plugins/ (plugins.md §9).
copyTree($repo . '/packages/plugins', $home . '/packages/plugins', static fn (string $f): bool => true);

put($home . '/.htaccess', Htaccess::denyAll());
put($home . '/data/.htaccess', Htaccess::denyAll());
put($home . '/settings.php', <<<'PHP'
<?php
// WebGenEngine's settings (docs/design/standalone.md §8). Write the values below, put the
// passphrase for the first admin in data/first-admin.txt, then open the editor's address.
// This file stays in the WebGenEngine folder; no browser can read it.
return [
    // Where people open the editor: 'https://cms.example.com/', or 'https://example.com/cms/'
    // when it is a folder of the site's own address (§8.1).
    'editorUrl' => '',
    // Where the published site is seen, such as 'https://example.com/'.
    'siteUrl' => '',
    // The site's public folder on this server, which WebGenEngine writes the pages to, such as
    // __DIR__ . '/../public_html'.
    'siteDir' => '',
    // The database: null keeps the data in SQLite, in the data folder. MySQL or MariaDB
    // (docs/design/mysql.md §3.1): ['driver' => 'mysql',
    // 'host' => 'localhost', 'port' => 3306, 'name' => '…', 'user' => '…', 'password' => '…',
    // 'prefix' => 'wge_']. In place of 'password', 'passwordFile' => the absolute path of a file
    // holding the password alone, outside this folder (one line; never inside siteDir).
    'database' => null,
    // The rest of these, down to 'siteTagManager', may be left '': admins then choose them on the
    // editor's screen ("サイト設定"), right after the first admin is made. A value written here
    // comes first, and the screen shows it without letting it be changed (site-settings.md).
    // A site of pages with a header and footer: its name ('' for none). With a blog in it, the
    // blog's title too; a blog alone: its title only.
    'siteName' => '',
    'blogTitle' => '',
    // A site of pages in two languages: 'ja,en' (the main language first); '' for one language.
    'siteLangs' => '',
    // The site's name in its other language, for its pages in that language ('' for the one name):
    // 'siteNameEn' for a 'ja,en' site, 'siteNameJa' for an 'en,ja' one.
    'siteNameEn' => '',
    'siteNameJa' => '',
    // A site's icon and share picture: a path from the site's root ('/img/icon.png') or an
    // http(s) address; '' for none. 'article' gives pages other than a folder's index og:type article.
    'siteIcon' => '',
    'siteImage' => '',
    'sitePageType' => '',
    // Search Console's token (the content of its google-site-verification tag), written in the head
    // of the site's top page; Google Analytics' measurement ID ('G-…'), loaded by every published
    // page: only where the site's own scripts may run (another origin than the editor's, or
    // sameOriginScripts below). '' for none (docs/design/analytics.md).
    'siteVerification' => '',
    'siteAnalytics' => '',
    // Google Tag Manager's container ID ('GTM-…'), loaded by every published page as Google
    // Analytics' tag is, and where it may be; not with 'siteAnalytics' (set Google Analytics up in
    // the container then). '' for none (docs/design/tag-manager.md).
    'siteTagManager' => '',
    // Plugins' scripts (and Google Analytics or Tag Manager) on the published pages when the editor and the site
    // share one origin. They then run with the editor's rights; leave it false unless you have read §8.3.
    'sameOriginScripts' => false,
    // An Html box's content published as written (scripts, iframes…), each content an admin allows, where
    // the site is apart from the editor's origin, whatever sameOriginScripts says (docs/design/rendering.md
    // §7.23). false: every Html box is sanitized. After turning it off, run --rebuild so that the
    // published pages lose them at once.
    'rawHtml' => false,
    // The .htaccess block that runs no script in the site's folder (§8.2): 'auto' writes it only
    // while that folder has no scripts of its own (a contact form's PHP keeps running, and the
    // setup page says so); true always writes it (such scripts stop); false never does.
    'siteHtaccess' => 'auto',
    // The site's time zone, such as 'Asia/Tokyo': the times given for publishing at a set time, the
    // day of a daily backup, the times e-mail says (docs/design/operations.md). '' leaves it to admins
    // on the editor's site settings screen, Asia/Tokyo until they choose (docs/design/site-settings.md §12).
    'timeZone' => '',
    // A backup a day, taken by cron into data/backups/ (docs/design/operations.md). Leave it true.
    'backups' => true,
    // WebGenEngine's own updates, signed by its release key (docs/design/updates.md): 'patch' has
    // cron switch to a fix of this version (1.2.x) by itself and admins choose the others; 'all' has
    // it switch to every new version; 'manual' leaves each to admins; 'off' never looks for one.
    // The version before is kept, and put back if the new one stops on an error.
    'autoUpdate' => 'patch',
    // The second step of signing in (§10): 'required' has everyone sign in with a code from an
    // authenticator app on their phone too, and set it up first; 'optional' leaves it to each person.
    // Someone who lost both their phone and their recovery codes: an admin takes it off for them, or
    // put their name in data/reset-second-factor.txt.
    'secondFactor' => 'required',
    // Passkeys (docs/design/passkey.md) when the editor and the site share one origin (the editor in a
    // folder of the site): a script on a page of the site could have an admin's device sign in and take
    // the session elsewhere. Leave it false unless the site runs no script but WebGenEngine's own.
    'sameOriginPasskeys' => false,
    // The address e-mail is sent from: the notices that a contact form took a message, which admins
    // turn on in the list of messages, and those people take on their own account page (a sign-in
    // from a new browser, requests to publish) (docs/design/mail.md). '' is smtp's user below when it
    // is an address, else noreply@ the site's domain. An address of the site's own domain is less
    // likely to be taken for junk.
    'mailFrom' => '',
    // Leave it null to send with this server's own mail (PHP's mail()). Where that does not arrive,
    // the server company's (or another) SMTP server may send instead (mail.md §16):
    //   'smtp' => ['host' => 'smtp.example.jp', 'port' => 587, 'security' => 'starttls',
    //              'user' => 'noreply@example.jp', 'password' => '…'],
    // 'security' is 'starttls' (port 587) or 'tls' (port 465): it is always encrypted, and the
    // server's certificate always checked. The password stays in this file only; or, where this
    // folder is copied elsewhere (a backup of the whole folder), in a file of its own outside it,
    // named in place of 'password' (one line; never inside siteDir; mail.md §16.5):
    //              'user' => 'noreply@example.jp', 'passwordFile' => '/path/outside/this/folder/smtp-password'],
    'smtp' => null,
    // Signing in with another provider's accounts (OpenID Connect; docs/design/external-login.md). Leave
    // it null for this site's own accounts only (they stay either way). The client's secret is not
    // written here: put it alone in a file outside the public folder, and name the file:
    //   'externalLogin' => ['issuer' => 'https://id.example.org', 'clientId' => 'wge',
    //                       'clientSecretFile' => '/run/secrets/wge-oidc', 'label' => '〇〇でログイン',
    //                       'requireAmr' => ['mfa'], 'maxAge' => 600,
    //                       'roleClaim' => 'roles', 'roles' => ['admin' => 'admin', 'editor' => 'editor', 'writer' => 'writer']],
    // The provider sends people back to editorUrl + api/login/external/callback (register it there).
    // Where secondFactor is 'required', requireAmr must have 'mfa' (the provider's second step).
    'externalLogin' => null,
];

PHP);

put($public . '/.htaccess', Htaccess::editor());
// The guard of a version on trial (docs/design/updates.md §6), as it is in index.php.
$guard = <<<'PHP'
// A new version on trial (docs/design/updates.md §6): if it stops on an error of its own before cron
// keeps it, this file is put back as it was before the update, and the version before runs again.
// Only for a version folder (versions/<version>-<random>) the data folder's state names as on trial
// (by that name: the whole path may be another), and only back to what its before.json holds when
// that names the folder before in its one line and is, but for the line, that folder's own index.php
// (its list's SHA-256) or, back to the kit as made (whose list is never signed), one of the index.php
// WebGenEngine's kits have had (this version's own list's "indexes"): else nothing is written (the
// security reviews of 2026-12-11, updates.md §6). The server's limits of memory or time are not the version's errors.
if (is_file($home . '/trial.json')) {
    register_shutdown_function(static function () use ($home): void {
        $e = error_get_last();
        if ($e === null || ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) === 0
            || preg_match('/^(?:Allowed memory size|Maximum execution time|Out of memory)/', (string) $e['message']) === 1) {
            return;
        }
        $version = '/^\d{1,4}\.\d{1,4}\.\d{1,4}-[0-9a-f]{8}$/D';
        $self = realpath($home);
        if ($self === false || basename(dirname($self)) !== 'versions' || preg_match($version, basename($self)) !== 1 || !is_file($self . '/trial.json')) {
            return;
        }
        $kit = dirname($self, 2);
        $settings = is_file($kit . '/settings.php') ? (static fn (string $f): mixed => include $f)($kit . '/settings.php') : null;
        $data = is_array($settings) && is_string($settings['data'] ?? null) && trim($settings['data']) !== '' ? trim($settings['data']) : $kit . '/data';
        // A data folder named from WebGenEngine's folder (not from wherever PHP runs).
        $data = preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $data) === 1 ? $data : $kit . '/' . $data;
        $state = json_decode((string) @file_get_contents($data . '/updates/state.json'), true);
        $before = json_decode((string) @file_get_contents($self . '/before.json'), true);
        $index = is_array($before) && is_string($before['index'] ?? null) ? str_replace("\r\n", "\n", $before['index']) : '';
        $line = '/^\$home = (__DIR__ \. )?\'([A-Za-z0-9._\/~-]*)\';$/m';
        $back = preg_match_all($line, $index, $m) === 1 ? realpath(($m[1][0] !== '' ? __DIR__ : '') . $m[2][0]) : false;
        $sha = hash('sha256', (string) preg_replace($line, "\$home = '';", $index));
        $own = json_decode((string) @file_get_contents($self . '/checksums.json'), true);
        $list = $back === false || $back === $kit ? null : json_decode((string) @file_get_contents($back . '/checksums.json'), true);
        $known = $back === $kit ? in_array($sha, is_array($own['indexes'] ?? null) ? $own['indexes'] : [], true) : hash_equals((string) ($list['public']['index.php']['sha256'] ?? '-'), $sha);
        if (!is_array($state) || ($state['trial']['folder'] ?? null) !== 'versions/' . basename($self) || $back === false
            || ($back !== $kit && (dirname($back) !== $kit . '/versions' || preg_match($version, basename($back)) !== 1)) || !$known) {
            error_log('wge: the new version stopped on an error while on trial; the version before was not put back (not on trial as the state says, or what to put back is not as the update wrote it)');
            return;
        }
        $part = __DIR__ . '/.wge-index-' . bin2hex(random_bytes(6));
        if (@file_put_contents($part, $index) === strlen($index) && @rename($part, __FILE__)) {
            @file_put_contents($self . '/failed.json', json_encode(['at' => time(), 'type' => $e['type'], 'message' => substr((string) $e['message'], 0, 500), 'file' => basename((string) $e['file']), 'line' => $e['line']]));
            @unlink($self . '/trial.json');
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate(__FILE__, true);
            }
            error_log('wge: the new version stopped on an error while on trial (' . substr((string) $e['message'], 0, 300) . '); the version before is back');
        }
        @unlink($part);
    });
}
PHP;
put($public . '/index.php', <<<PHP
<?php
// WebGenEngine: the only PHP file the web server runs here (docs/design/standalone.md §8). The
// rest of WebGenEngine is in the folder named below, which no browser can open.
ini_set('display_errors', '0');
// No answer is kept by a cache in front, not even PHP's own for an error (requirements R6).
header('Cache-Control: no-store, private');
\$home = __DIR__ . '/{$homeFromPublic}';
if (!is_file(\$home . '/packages/server/standalone-entry.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "not configured\\n";
    return;
}
define('WGE_HOME', \$home);
{$guard}
require WGE_HOME . '/packages/server/standalone-entry.php';

PHP);

// Last, once every file is written: the SHA-256 of each, which the security status checks them with,
// and an installer may check what it unpacked with (security-status.md §4.1).
put($home . '/' . Integrity::LIST_FILE, Integrity::listJson(Integrity::listFor($home, $public)));

$where = $inside
    ? "public の中にある {$name} は、public と一緒にそのまま置きます（このフォルダは .htaccess でブラウザからの取得をすべて断ります）。"
    : "{$name} は、public の中身を置くフォルダの 1 つ上（例：public_html と同じ階層）に置きます。\n"
        . "   サブドメインの公開フォルダが本体の公開フォルダ（public_html）の中にある契約では、1 つ上もまだ公開フォルダの中です。\n"
        . "   そのままでも .htaccess で読めませんが、できれば public_html の外に置き、index.php の \$home をその場所に書き換えます\n"
        . "   （例：__DIR__ . '/../../{$name}'）。";
// The same in English (docs/design/admin-english.md §37).
$whereEnglish = $inside
    ? "{$name}, inside public, goes with it as it is (its .htaccess refuses every request from a browser)."
    : "{$name} goes one level above the folder that holds public’s contents (for example, beside public_html).\n"
        . "   On plans where a subdomain’s public folder is inside the main one (public_html), one level above is still in a public folder.\n"
        . "   Its .htaccess keeps browsers out there too, but place it outside public_html if you can, and change \$home in index.php\n"
        . "   to that location (for example, __DIR__ . '/../../{$name}').";
put($out . '/README.txt', <<<TXT
WebGenEngine をレンタルサーバーに置く（docs/design/standalone.md §8）

1. public の中身（index.php と .htaccess）を、編集画面を開くアドレスの公開フォルダに置きます。
   例：サブドメイン cms.example.com の公開フォルダ。公開サイトとは別のサブドメインを勧めます（§8.1）。
   そのフォルダにすでに .htaccess があるときは、置き換えずに、# BEGIN WebGenEngine から
   # END WebGenEngine までの区画をその末尾に足します（サーバーが自動で入れた行を消さないため）。
2. {$where}
   {$name} の名前は推測されにくいように乱数にしてあります。変えずに使ってください。
   {$name}/checksums.json は、配布したファイルの一覧です。消したり書き換えたりしないでください
   （管理画面の「セキュリティ」が、これと照らしてファイルの書き換えや見覚えのないファイルを確かめます）。
3. {$name}/settings.php に、編集画面のアドレス・公開サイトのアドレス・公開サイトのフォルダを書きます。
4. {$name}/data/first-admin.txt を作り、20 文字以上のセットアップ用パスフレーズを 1 行で書きます。
   セットアップ用パスフレーズはほかで使っていないものにし、人に教えません。最初の管理者を作ると、このファイルは消えます。
5. ブラウザで編集画面のアドレスを開き、「最初の管理者を作成」からセットアップ用パスフレーズ・ユーザー名・パスワードを入れます。
   画面が、公開フォルダの中に置いた WebGenEngine のファイルがブラウザから読めないことを確かめます。
   続けて、サイトの種類（ホームページ・ブログ・両方）と名前を画面で決めます。名前・アイコン・言語・テーマ・データの種類は
   あとから「サイト設定」などの画面で変えられるので、settings.php に書かなくてかまいません（書けば、そちらが先です）。
   Search Console の所有権の確認と Google アナリティクスも「サイト設定」で決めます。Google アナリティクスは、
   編集画面と公開サイトを別のアドレス（サブドメインなど）に分けたときだけ使えます。
   Google タグ マネージャーも同じで、「サイト設定」で決め、別のアドレスに分けたときだけ使えます。
   Google アナリティクスとどちらか一方だけで、タグ マネージャーを使うときは Google アナリティクスをコンテナの中で設定します。
6. 公開サイトのフォルダの .htaccess に、WebGenEngine が区画（そのフォルダでスクリプトを動かさない設定）を足します。
   そのフォルダにすでに PHP などのスクリプト（問い合わせフォームなど）があるときは、止めないよう区画を足さず、
   画面でそのことを知らせます。足すかどうかは settings.php の siteHtaccess で決められます。
7. サーバーの管理画面で cron を 1 件、5 分ごとに登録します（docs/design/operations.md）。登録するコマンドは、
   管理者を作ったあとの画面に出ます（版の付いた PHP のパスと、public に置いた index.php のパスに --cron）。
   cron が最初に動いたことを画面が確かめるまで、設置は終わっていません。予約した公開と毎日のバックアップは cron が行います。

WebGenEngine の更新は、配布元（GitHub のリリース）の署名を確認してから、cron が行います（docs/design/updates.md）。
修正版（例：1.2.3 → 1.2.4）は自動で、それ以外は管理画面の「バックアップと定期実行」で管理者が選びます（settings.php の autoUpdate）。
更新しても {$name} の settings.php と data はそのままで、新しい版は {$name}/versions/ の下に置かれ、index.php の \$home の行が書き換わります。
外部への接続ができないサーバーでは、リリースの wge-update.json と wge-update-<版>.zip を {$name}/data/updates/inbox/ に置くと、それを使います。

メールは、このサーバーのメール送信機能（PHP の mail 関数）で送信します。届かないときは、settings.php の smtp に
サーバー会社の SMTP サーバー（ホスト名・ポート・ユーザー名・パスワード）を書くと、そこから送信します（暗号化した接続だけ）。
パスワードを settings.php に書きたくないとき（{$name} のフォルダごとバックアップするときなど）は、password の代わりに
passwordFile にパスワードだけを書いたファイルの絶対パスを書きます（1 行。公開サイトのフォルダの中には置けません）。

外部のアカウント（OpenID Connect の発行元）でログインさせるときは、settings.php の externalLogin に発行元とクライアントを書き、
クライアントの秘密は公開フォルダの外の別のファイルに 1 行で置いて、そのファイルの絶対パスを clientSecretFile に書きます（docs/design/external-login.md）。
発行元には、戻り先として editorUrl に api/login/external/callback を足したアドレスを登録します。このサイトのアカウント（管理者など）はそのまま使えます。

HTTPS を有効にしてから開いてください（http:// の編集画面は動きません）。
mod_rewrite が使えないサーバーでは、編集画面が開きません。

------------------------------------------------------------------------
In English

Placing WebGenEngine on a rental server (docs/design/standalone.md §8)

1. Place the contents of public (index.php and .htaccess) in the public folder of the URL you will open the admin
   interface at: for example, the public folder of the subdomain cms.example.com. A subdomain other than the
   published site’s is recommended (§8.1).
   If that folder already has an .htaccess, do not replace it: add the block from # BEGIN WebGenEngine to
   # END WebGenEngine at its end, so that the lines your server put there stay.
2. {$whereEnglish}
   The name {$name} is random so that nobody can guess it. Use it as it is.
   {$name}/checksums.json lists the files as they were distributed. Do not delete or change it: Security in the
   admin interface compares the files with it to find changed files and files it does not know.
3. In {$name}/settings.php, write the admin interface’s URL, the published site’s URL, and the published site’s folder.
4. Create {$name}/data/first-admin.txt with a setup passphrase of at least 20 characters on one line.
   Use one you use nowhere else, and tell nobody. The file is deleted when the first administrator is created.
5. Open the admin interface’s URL in a browser, select “Create the first administrator”, and enter the setup passphrase,
   a username and a password.
   The screen checks that a browser cannot read the WebGenEngine files placed inside a public folder.
   Next, choose the kind of site (a website, a blog, or both) and its name on the screen. You can change the name, icon,
   languages, theme and content types later in Site settings and other screens, so you do not have to write them in
   settings.php (what is written there comes first).
   Search Console verification and Google Analytics are also set in Site settings. Google Analytics is available only
   when the admin interface and the published site have separate origins (for example, separate subdomains).
   Google Tag Manager works the same way: set it in Site settings, with separate origins only.
   Use either Google Analytics or Tag Manager, not both. With Tag Manager, set up Google Analytics inside the container.
6. WebGenEngine adds a block to the .htaccess in the published site’s folder, so that no script runs there.
   If that folder already has scripts such as PHP (a contact form, for example), the block is not added, so that they
   keep working, and the screen says so. siteHtaccess in settings.php decides whether it is added.
7. In your hosting control panel, add one cron job that runs every 5 minutes (docs/design/operations.md). The command to
   add is shown on the screen after you create the administrator (the path of PHP with its version, then the path of
   the index.php in public, then --cron).
   Setup is not finished until the screen confirms that cron has run for the first time. Cron publishes scheduled
   content and makes the daily backups.

Cron updates WebGenEngine, after checking the signature of the distributor (the releases on GitHub) (docs/design/updates.md).
Fixes (for example, 1.2.3 to 1.2.4) are installed automatically. An administrator chooses the others in
Backups & scheduled tasks in the admin interface (autoUpdate in settings.php).
An update leaves settings.php and data in {$name} as they are. The new version goes in {$name}/versions/, and the \$home
line of index.php changes to it.
On a server that cannot connect to other servers, put the release’s wge-update.json and wge-update-<version>.zip in
{$name}/data/updates/inbox/, and they are used.

Email is sent with this server’s mail feature (PHP’s mail function). If it does not arrive, write your hosting
provider’s SMTP server (host, port, username and password) in smtp in settings.php, and email is sent from there
(encrypted connections only).
If you do not want the password in settings.php (for example, because you back up the whole {$name} folder), write
passwordFile instead of password: the absolute path of a file that holds the password alone (one line; it cannot be
inside the published site’s folder).

To let people sign in with accounts from elsewhere (an OpenID Connect issuer), write the issuer and the client in
externalLogin in settings.php, put the client secret alone on one line in a file outside the public folder, and write
that file’s absolute path in clientSecretFile (docs/design/external-login.md).
With the issuer, register editorUrl followed by api/login/external/callback as the redirect URL. This site’s own
accounts (administrators and others) keep working.

Turn on HTTPS before you open it (the admin interface does not work over http://).
The admin interface does not open on a server without mod_rewrite.

TXT);

$count = count(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS))));
fwrite(STDOUT, "wge: wrote {$count} files to {$out}" . ($inside ? ' (the WebGenEngine folder inside public)' : '') . "\n");
exit(0);

function read(string $file): string
{
    $text = file_get_contents($file);
    if ($text === false) {
        fail("cannot read {$file}");
    }
    return $text;
}

function put(string $file, string $content): void
{
    if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true)) {
        fail('cannot make ' . dirname($file));
    }
    if (file_put_contents($file, $content) !== strlen($content)) {
        fail("cannot write {$file}");
    }
}

// Copies a folder's files (not hidden ones), those $keep keeps by their names.
function copyTree(string $from, string $to, \Closure $keep): void
{
    foreach (scandir($from) ?: [] as $name) {
        if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
            continue;
        }
        if (is_dir($from . '/' . $name)) {
            copyTree($from . '/' . $name, $to . '/' . $name, $keep);
        } elseif ($keep($name)) {
            put($to . '/' . $name, read($from . '/' . $name));
        }
    }
}

// A keys file: one key a line, "<name> <ML-DSA-87 public key in base64>" (tools/build-update.php --make-key prints one).
// An empty file gives no keys (a kit whose auto-update is "not ready", for tests).
function readKeys(string $file): array
{
    $raw = trim(read($file));
    if ($raw === '') {
        return [];
    }
    $keys = [];
    foreach (preg_split('/\R/', $raw) ?: [] as $line) {
        if (preg_match('#^([a-z0-9][a-z0-9-]{0,31}) ([A-Za-z0-9+/]{3456})$#D', trim($line), $m) !== 1 || strlen((string) base64_decode($m[2], true)) !== MlDsa::KEY_BYTES[87] || isset($keys[$m[1]])) {
            fail("{$file}: each line is a key's name and its ML-DSA-87 public key in base64 (\"<name> <3456 characters>\")");
        }
        $keys[$m[1]] = $m[2];
    }
    return $keys;
}

function fail(string $why): never
{
    fwrite(STDERR, 'wge: ' . $why . "\n");
    exit(1);
}
