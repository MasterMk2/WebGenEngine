<?php
// Entry for running the editor on its own, with its own sign-in and roles (Standalone.php,
// docs/design/standalone.md), with PHP's built-in server:
//   php -S 127.0.0.1:8080 packages/server/standalone-entry.php
// (Not "standalone.php": on Windows and macOS that is the same file as Standalone.php.)
// Settings, by environment:
//   WGE_ORIGIN      where people open the editor, such as https://cms.example.com (several are
//                   separated by commas). Only these Host headers are answered, and the session's
//                   cookie is Secure with https://. http:// is for 127.0.0.1, localhost and [::1] only
//   WGE_DATA        folder for wge.sqlite and audit.jsonl (default: packages/server/data)
//   WGE_SITE_DIR    folder the published pages are written to (default: WGE_DATA/site). It is not
//                   served here (standalone.md §7)
//   WGE_SITE_URL    where the published site is seen (http:// or https://), for "サイトを見る"
//   WGE_BLOG_TITLE  when set, the site is a blog with this name (docs/design/blog.md)
//   WGE_SITE_NAME   when set, the site is pages written where their paths say (docs/design/site.md)
// A theme of the site's own goes in WGE_DATA/theme.json, a site's data types in
// WGE_DATA/types.json, and its plugins in WGE_DATA/plugins/<id>/, as with trusted-front.php.
// The first admin is made here, the password read from standard input (never an argument nor the
// environment, which other people on the server may see):
//   php packages/server/standalone-entry.php --add-admin <name>
// After a new theme or a new version of WGE, write the published pages again with the same
// settings: php packages/server/standalone-entry.php --rebuild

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
require __DIR__ . '/Standalone.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\DataError;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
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

$packages = dirname(__DIR__);
$data = getenv('WGE_DATA') ?: __DIR__ . '/data';
$site = getenv('WGE_SITE_DIR') ?: $data . '/site';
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
    fwrite(STDOUT, "wge: {$name} can sign in now, as an admin\n");
    exit(0);
}

$origins = Standalone::origins((string) getenv('WGE_ORIGIN'));
if (!$cli && $origins === null) {
    return $refuse('WGE_ORIGIN must be https://<host>[:port] (http:// only for 127.0.0.1, localhost and [::1])');
}
$siteUrl = getenv('WGE_SITE_URL') ?: null;
if ($siteUrl !== null && preg_match('#^https?://[^\s"<>]+$#D', $siteUrl) !== 1) {
    return $refuse('WGE_SITE_URL must be an http:// or https:// address');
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
$blogTitle = trim((string) getenv('WGE_BLOG_TITLE'));
if ($blogTitle !== '' && (mb_strlen($blogTitle) > 120 || preg_match('/[\x00-\x1f\x7f]/', $blogTitle) === 1)) {
    return $refuse('WGE_BLOG_TITLE must be one line of 120 characters or fewer');
}
$siteName = trim((string) getenv('WGE_SITE_NAME'));
if ($siteName !== '' && !Site::validName($siteName)) {
    return $refuse('WGE_SITE_NAME must be one line of 120 characters or fewer');
}
// With both, the blog is the site's blog/ (site.md §9).
$blogUrl = $siteName !== '' && $siteUrl !== null ? rtrim($siteUrl, '/') . '/blog/' : $siteUrl;
$blog = $blogTitle === '' ? null : new Blog($blogTitle, $format, $renderer, $blogUrl);
$sitePages = $siteName === '' ? null : new Site($siteName, json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR));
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
// The plugins, read as trusted-front.php reads them (plugins.md): only admins turn one on (Standalone::ROUTES).
$plugins = $sitePages !== null && is_dir($data . '/plugins') ? Plugins::open($db, $data . '/plugins', $declared) : null;
if ($plugins !== null) {
    $types = $plugins->resolve()['data'];
}
// The Host headers are the setting's, never the request's (DNS rebinding, server.md §2.2).
$hosts = $origins === null ? [] : array_map(Standalone::hostOf(...), $origins);
$api = new Api($db, $site, $format, $renderer, hosts: $hosts, siteUrl: $siteUrl, blog: $blog, site: $sitePages, data: $types, plugins: $plugins);
if ($cli && ($args[0] ?? '') === '--rebuild') {
    $ids = $api->rebuildSite();
    fwrite(STDOUT, 'wge: wrote ' . count($ids) . " published pages again, with the contents page and style.css\n");
    exit(0);
}
if ($cli) {
    $refuse('run it with PHP\'s built-in server (php -S 127.0.0.1:8080 packages/server/standalone-entry.php), or with --add-admin <name> or --rebuild');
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
    theme: $theme,
);
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
[$status, $replyHeaders, $out] = $standalone->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', (string) file_get_contents('php://input'), $headers);
http_response_code($status);
foreach ($replyHeaders as $name => $value) {
    header($name . ': ' . $value);
}
echo $out;
return true;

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
