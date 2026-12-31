<?php
// Tests for the security status and the check of WebGenEngine's own files (Integrity.php,
// Security.php, their rows of Standalone::ROUTES, Cache-Control on every answer, the entry's --cron;
// docs/design/security-status.md).
// Usage: php packages/server/test-security.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Media.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/PluginUi.php';
require __DIR__ . '/Forms.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Integrity.php';
require __DIR__ . '/Security.php';
// The database's item (MysqlOutage, mysql.md §3.7).
require __DIR__ . '/MysqlDb.php';
// Security counts the second step as the gate does (Passkeys::needsMoreThanPassword), and the table's
// passkey rows are asked too (passkey.md §3, §6).
require __DIR__ . '/Passkeys.php';
require __DIR__ . '/test-passkey-authenticator.php';
// The e-mail to the admins (§13); the tables as the catalog has them, for the entry's database.
require __DIR__ . '/Mail.php';
require __DIR__ . '/Notices.php';
require __DIR__ . '/Outbox.php';
require_once __DIR__ . '/Schema.php';
// Another process's write lock (TestDb::holdLock).
require __DIR__ . '/test-db-open.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Db;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\MysqlOutage;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Passkeys;
use WebGenEngine\Server\Schema;
use WebGenEngine\Server\Security;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\TestAuthenticator;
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
    if (is_link($dir)) {
        unlink($dir);
        return;
    }
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            removeTree("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    } elseif (file_exists($dir)) {
        // A file, or a named pipe the review's cases make.
        unlink($dir);
    }
}

function put(string $file, string $text): void
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }
    file_put_contents($file, $text);
}

function copyTree(string $from, string $to): void
{
    foreach (scandir($from) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name === 'data') {
            continue;
        }
        is_dir("{$from}/{$name}") ? copyTree("{$from}/{$name}", "{$to}/{$name}") : put("{$to}/{$name}", (string) file_get_contents("{$from}/{$name}"));
    }
}

/** Every file under $dir with its content, by path. */
function treeOf(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $out[substr((string) $file, strlen($dir) + 1)] = (string) file_get_contents((string) $file);
    }
    ksort($out);
    return $out;
}

/** The findings of a check as "scope:path:kind[:what]", sorted. */
function found(array $checked): array
{
    $out = array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . $f['kind'] . (isset($f['what']) ? ':' . $f['what'] : ''), $checked['findings'] ?? []);
    sort($out);
    return $out;
}

function idOf(array $checked, string $scope, string $path): ?string
{
    foreach ($checked['findings'] ?? [] as $f) {
        if ($f['scope'] === $scope && $f['path'] === $path) {
            return $f['id'];
        }
    }
    return null;
}

$tmp = sys_get_temp_dir() . '/wge-security-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$packages = dirname(__DIR__);
$clock = (int) strtotime('2026-12-09T09:00:00Z') * 1000;
$now = static function () use (&$clock): int {
    return $clock;
};

// index.php as tools/build-rental.php writes it (the Apache test runs the real one).
$indexPhp = static fn (string $home): string => <<<PHP
<?php
// WebGenEngine: the only PHP file the web server runs here (docs/design/standalone.md §8). The
// rest of WebGenEngine is in the folder named below, which no browser can open.
ini_set('display_errors', '0');
// No answer is kept by a cache in front, not even PHP's own for an error (requirements R6).
header('Cache-Control: no-store, private');
\$home = __DIR__ . '/{$home}';
if (!is_file(\$home . '/packages/server/standalone-entry.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "not configured\\n";
    return;
}
define('WGE_HOME', \$home);
require WGE_HOME . '/packages/server/standalone-entry.php';

PHP;
$settingsPhp = <<<'PHP'
<?php
// WebGenEngine's settings (docs/design/standalone.md §8).
return [
    'editorUrl' => 'https://cms.example.com/',
    'siteUrl' => "https://example.com/",
    'siteDir' => __DIR__ . '/../site',
    'data' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'wge-data',
    'mailFrom' => getenv('WGE_TEST_NOTHING') ?: '',
    'limits' => array(1, -2, 3.5, null, true, false),
    /* a block comment */
    'note' => <<<'TXT'
    a nowdoc
    TXT,
    'sameOriginScripts' => false,
];

PHP;

/**
 * A kit as tools/build-rental.php lays it out (some of its files): [home, public, data]. The
 * WebGenEngine folder beside the public folder, or inside it with $inside.
 */
function makeKit(string $root, string $packages, \Closure $indexPhp, string $settingsPhp, bool $inside = false): array
{
    $public = "{$root}/public";
    $home = $inside ? "{$public}/wge-0123456789abcdef" : "{$root}/wge-0123456789abcdef";
    foreach (['server/Api.php', 'server/Htaccess.php', 'editor/index.html', 'editor/editor.css', 'editor/session.mjs', 'plugins/nav-menu/plugin.json'] as $file) {
        put("{$home}/packages/{$file}", (string) file_get_contents("{$packages}/{$file}"));
    }
    put("{$home}/.htaccess", Htaccess::denyAll());
    put("{$home}/data/.htaccess", Htaccess::denyAll());
    put("{$home}/settings.php", $settingsPhp);
    put("{$public}/.htaccess", Htaccess::editor());
    put("{$public}/index.php", $indexPhp($inside ? 'wge-0123456789abcdef' : '../wge-0123456789abcdef'));
    put("{$home}/" . Integrity::LIST_FILE, Integrity::listJson(Integrity::listFor($home, $public, (int) strtotime('2026-12-09T08:00:00Z'))));
    return [$home, $public, "{$home}/data"];
}

// ------------------------------------------------- part 1: the list and its rules (§4.1)

[$home, $public, $data] = makeKit("{$tmp}/kit", $packages, $indexPhp, $settingsPhp);
$list = json_decode((string) file_get_contents("{$home}/checksums.json"), true);
check(array_keys($list) === ['wge', 'v', 'algorithm', 'made', 'home', 'sizes', 'public', 'operator'] && $list['wge'] === 'checksums' && $list['v'] === 1 && $list['algorithm'] === 'sha256' && $list['made'] === '2026-12-09T08:00:00Z' && $list['operator'] === ['settings.php'], 'the list says what it is, when it was made, and that settings.php is the operator\'s');
$names = array_keys($list['home']);
$sorted = $names;
sort($sorted, SORT_STRING);
check($names === $sorted && in_array('.htaccess', $names, true) && in_array('data/.htaccess', $names, true) && in_array('packages/server/Api.php', $names, true) && !in_array('settings.php', $names, true) && !in_array('checksums.json', $names, true) && count($names) === 8, 'the WebGenEngine folder\'s files, sorted, with both .htaccess and not settings.php nor the list: ' . json_encode($names));
check($list['home']['packages/server/Api.php'] === hash_file('sha256', "{$packages}/server/Api.php"), 'a file\'s SHA-256 is its bytes\'');
check($list['public'] === ['.htaccess' => ['sha256' => hash('sha256', rtrim(Htaccess::editor(), "\n")), 'compare' => 'block'], 'index.php' => ['sha256' => $list['public']['index.php']['sha256'], 'compare' => 'home-line']], 'the public folder\'s two: the .htaccess by its block, index.php without its home line');
// index.php: wherever the operator says the folder is, the same; anything more on the line, not.
$same = hash('sha256', Integrity::homeLine($indexPhp('../wge-0123456789abcdef')));
check($same === $list['public']['index.php']['sha256'] && $same === hash('sha256', Integrity::homeLine($indexPhp('../../private/wge-x'))) && $same === hash('sha256', Integrity::homeLine(str_replace("__DIR__ . '/../wge-0123456789abcdef'", "'/srv/site/wge-x'", $indexPhp('../wge-0123456789abcdef')))), 'index.php\'s home line is the same whatever folder it names (with __DIR__ or not)');
check($same === hash('sha256', Integrity::homeLine(str_replace("\n", "\r\n", $indexPhp('../wge-x')))), 'and with CRLF line ends');
check($same !== hash('sha256', Integrity::homeLine(str_replace("wge-0123456789abcdef';", "wge-0123456789abcdef'; system('id');", $indexPhp('../wge-0123456789abcdef')))), 'a line with more on it is not a home line: it changes the hash');
check($same !== hash('sha256', Integrity::homeLine(str_replace("define(", "\$home = __DIR__ . '/../evil';\ndefine(", $indexPhp('../wge-0123456789abcdef')))), 'two home lines are not put right: it changes the hash');
check($same !== hash('sha256', Integrity::homeLine($indexPhp('../wge-x') . "eval(\$_GET['x']);\n")), 'code added after the require changes it');
$block = Integrity::block(Htaccess::editor());
check($block !== null && Integrity::block("Options +FollowSymLinks\r\n" . str_replace("\n", "\r\n", Htaccess::editor()) . "# the server's own\n") === $block, 'the block is the same with lines around it and CRLF');
check(Integrity::block(str_replace('Require all denied', 'Require all granted', Htaccess::editor())) !== $block && Integrity::block("Options -Indexes\n") === null, 'a block changed inside differs; no block is null');
// settings.php: values only (§4.4).
check(Integrity::settingsAreValues($settingsPhp), 'the settings with strings, numbers, __DIR__, dirname(), getenv(), DIRECTORY_SEPARATOR, array(), a nowdoc and comments are values');
check(Integrity::settingsAreValues("<?php\nreturn ['a' => \\dirname(__DIR__) . '/x', 'b' => <<<TXT\nplain\nTXT];\n"), 'with \\dirname() and a heredoc without variables too');
foreach ([
    "<?php\nsystem('id');\nreturn [];\n" => 'a call',
    "<?php\nreturn ['a' => 'system'('id')];\n" => 'a string called',
    "<?php\nreturn ['a' => getenv('x')('y')];\n" => 'a call of what a call gave',
    "<?php\nreturn ['a' => \$_GET['x']];\n" => 'a variable',
    "<?php\nreturn ['a' => `id`];\n" => 'backticks',
    "<?php\ninclude 'x.php';\nreturn [];\n" => 'include',
    "<?php\nreturn ['a' => eval('1;')];\n" => 'eval',
    "<?php\nreturn ['a' => <<<TXT\n{\$x}\nTXT];\n" => 'a heredoc with a variable',
    "<?php\nreturn [];\n?>\n<b>shown</b>\n" => 'text after the closing tag',
    "<?php\nreturn ['a' => (function () { return 1; })()];\n" => 'a closure',
    "<?php\nreturn ['a' => new ArrayObject()];\n" => 'new',
    "<?php\nreturn ['a' => dirname(...)];\n" => 'a callable',
    "<?php\nreturn ['a' => true('x')];\n" => 'true called',
    "<?php\nreturn ['a' => ('x')];\n" => 'brackets not after dirname or getenv',
    "<?php\nreturn [\n" => 'not PHP',
] as $code => $what) {
    check(!Integrity::settingsAreValues($code), "settings.php with {$what} is not values only");
}

// ------------------------------------------------- part 2: checking (§4.2, §4.3)

$integrity = new Integrity($home, $public, $data, "{$tmp}/kit/site", $now);
$checked = $integrity->check('screen');
check($checked['state'] === 'checked' && $checked['findings'] === [] && $checked['known'] === 10 && $checked['made'] === '2026-12-09T08:00:00Z' && $checked['by'] === 'screen', 'a kit as it was made: nothing found, the ten files of the list compared: ' . json_encode(found($checked)));
$state = json_decode((string) file_get_contents("{$data}/integrity.json"), true);
check($state['at'] === $clock && $state['list'] === hash_file('sha256', "{$home}/checksums.json") && $state['findings'] === [], 'the check is kept in the data folder, with the list\'s hash');

// Without a list (php -S, a kit made before the list): nothing checked, nothing written.
mkdir("{$tmp}/bare/data", 0775, true);
$bare = new Integrity("{$tmp}/bare", null, "{$tmp}/bare/data", null, $now);
check($bare->check('screen') === ['state' => 'none'] && $bare->recent(1000, 'summary') === ['state' => 'none'] && treeOf("{$tmp}/bare") === [] && !$bare->hasList(), 'without a list: nothing checked, nothing written');

// Changed, its line ends only, missing.
$api = "{$home}/packages/server/Api.php";
$apiBytes = (string) file_get_contents($api);
file_put_contents($api, $apiBytes . "\n// added\n");
file_put_contents("{$home}/packages/editor/index.html", str_replace("\n", "\r\n", (string) file_get_contents("{$packages}/editor/index.html")));
rename("{$home}/packages/editor/editor.css", "{$tmp}/editor.css");
$checked = $integrity->check('screen');
check(found($checked) === ['home:packages/editor/editor.css:missing', 'home:packages/server/Api.php:changed'], 'a file changed and one gone are found; one whose line ends became CRLF is not: ' . json_encode(found($checked)));
file_put_contents($api, $apiBytes);
rename("{$tmp}/editor.css", "{$home}/packages/editor/editor.css");
check($integrity->check('screen')['findings'] === [], 'put back, nothing is found');

// Strangers in the WebGenEngine folder.
$strangers = [
    'packages/server/shell.php' => '<?php echo 1;',
    'packages/editor/login2.html' => '<form>',
    'notes.txt' => 'a note',
    '.DS_Store' => 'junk',
    'packages/._index.html' => 'junk',
    'packages/._x.php' => '<?php',
    'packages/editor/.htaccess' => 'Require all granted',
    'x.php.jpg' => '<?php',
    '.user.ini' => 'memory_limit=1G',
];
foreach ($strangers as $rel => $text) {
    put("{$home}/{$rel}", $text);
}
symlink('/etc/hostname', "{$home}/packages/editor/link.html");
file_put_contents("{$home}/settings.php", $settingsPhp . "system('id');\n");
$checked = $integrity->check('screen');
check(found($checked) === [
    'home:.user.ini:unknown:config',
    'home:notes.txt:unknown:other',
    'home:packages/._x.php:unknown:script',
    'home:packages/editor/.htaccess:unknown:config',
    'home:packages/editor/link.html:link',
    'home:packages/editor/login2.html:unknown:served',
    'home:packages/server/shell.php:unknown:script',
    'home:settings.php:settings',
    'home:x.php.jpg:unknown:script',
], 'in the WebGenEngine folder: scripts (x.php.jpg too), settings, a page the editor would serve, other files, a link, and settings.php with code; not what a computer leaves (.DS_Store, ._ names): ' . json_encode(found($checked)));
$shell = null;
foreach ($checked['findings'] as $f) {
    if ($f['path'] === 'packages/server/shell.php') {
        $shell = $f;
    }
}
check(preg_match('/^[0-9a-f]{16}$/D', (string) ($shell['id'] ?? '')) === 1 && ($shell['bytes'] ?? null) === 13 && ($shell['since'] ?? null) === $clock && !str_contains(json_encode($checked), $tmp), 'a finding has an id, its size and when it was first found; no path of the server is in it');
foreach ($strangers as $rel => $text) {
    unlink("{$home}/{$rel}");
}
unlink("{$home}/packages/editor/link.html");
file_put_contents("{$home}/settings.php", $settingsPhp);

// The public folder: its own two by their parts, then scripts and what changes how PHP runs.
file_put_contents("{$public}/index.php", $indexPhp('../../elsewhere/wge-0123456789abcdef'));
file_put_contents("{$public}/.htaccess", "# the server's own\nOptions +FollowSymLinks\nHeader always set X-Robots-Tag noindex\n\n" . Htaccess::editor());
put("{$public}/favicon.ico", 'icon');
put("{$public}/index.html", 'the server\'s first page');
put("{$public}/.user.ini", "memory_limit = 256M\n");
$checked = $integrity->check('screen');
check($checked['findings'] === [], 'the public folder: index.php naming another folder, the server\'s lines around the block, files that are not scripts, a .user.ini that adds nothing: none found: ' . json_encode(found($checked)));
file_put_contents("{$public}/index.php", $indexPhp('../wge-0123456789abcdef') . "@eval(\$_POST['x']);\n");
file_put_contents("{$public}/.htaccess", str_replace("<Files \"index.php\">\nRequire all granted", "<Files \"*.php\">\nRequire all granted", Htaccess::editor()));
put("{$public}/.user.ini", "auto_prepend_file = /tmp/x.php\n");
put("{$public}/evil.PHP", '<?php');
put("{$public}/img/.htaccess", 'AddHandler php-script .jpg');
put("{$public}/img/a.jpg", 'not a picture');
$checked = $integrity->check('screen');
check(found($checked) === ['public:.htaccess:changed', 'public:.user.ini:unknown:config', 'public:evil.PHP:unknown:script', 'public:img/.htaccess:unknown:config', 'public:index.php:changed'], 'the public folder: index.php with code added, the block changed, a .user.ini adding a file to every script, a script in capitals, a .htaccess below: ' . json_encode(found($checked)));
file_put_contents("{$public}/index.php", $indexPhp('../wge-0123456789abcdef'));
file_put_contents("{$public}/.htaccess", Htaccess::editor());
foreach (['.user.ini', 'evil.PHP', 'img/.htaccess', 'img/a.jpg', 'favicon.ico', 'index.html'] as $rel) {
    unlink("{$public}/{$rel}");
}
rmdir("{$public}/img");

// The data folder: only what could run there, or let it be read.
put("{$data}/x.php", '<?php');
put("{$data}/backups/.htaccess", Htaccess::denyAll());
put("{$data}/plugins/p/.htaccess", "Require all granted\n");
put("{$data}/plugins/p/plugin.json", '{}');
put("{$data}/media/a.jpg", 'a picture');
put("{$data}/quarantine/old.php", '<?php');
put("{$data}/.user.ini", "auto_append_file=\"/tmp/y\"\n");
file_put_contents("{$data}/.htaccess", "Require all granted\n");
$checked = $integrity->check('screen');
check(found($checked) === ['data:.user.ini:unknown:config', 'data:plugins/p/.htaccess:unknown:config', 'data:quarantine/old.php:unknown:quarantine', 'data:x.php:unknown:script', 'home:data/.htaccess:changed'], 'the data folder: a script, a .htaccess that is not WebGenEngine\'s refusal, a .user.ini, a stranger in the quarantine; its own .htaccess changed (on the list); not the backups\' .htaccess nor pictures: ' . json_encode(found($checked)));
foreach (['x.php', 'backups/.htaccess', 'plugins/p/.htaccess', 'plugins/p/plugin.json', 'media/a.jpg', 'quarantine/old.php', '.user.ini'] as $rel) {
    unlink("{$data}/{$rel}");
}
file_put_contents("{$data}/.htaccess", Htaccess::denyAll());
check($integrity->check('screen')['findings'] === [], 'all put back: none found');

// A data folder elsewhere (settings.php's "data"): its own .htaccess is WebGenEngine's refusal, or changed.
// (A kit of its own: this one's data folder keeps the checks, which would be strangers in the folder then.)
[$home2, $public2] = makeKit("{$tmp}/kit2", $packages, $indexPhp, $settingsPhp);
mkdir("{$tmp}/kit2/wge-data", 0775, true);
$elsewhere = new Integrity($home2, $public2, "{$tmp}/kit2/wge-data", null, $now);
check($elsewhere->check('screen')['findings'] === [], 'a data folder elsewhere without a .htaccess: nothing to say (it may be outside every public folder)');
file_put_contents("{$tmp}/kit2/wge-data/.htaccess", "Options -Indexes\n");
check(found($elsewhere->check('screen')) === ['data:.htaccess:changed'], 'with one that does not refuse everything: changed');
file_put_contents("{$tmp}/kit2/wge-data/.htaccess", str_replace("\n", "\r\n", Htaccess::denyAll()));
check($elsewhere->check('screen')['findings'] === [], 'WebGenEngine\'s refusal with CRLF: fine');
removeTree("{$tmp}/kit2");

// The site's folder inside the WebGenEngine folder or the public one is not looked into (its own scripts).
put("{$home}/site/contact.php", '<?php');
$withSite = new Integrity($home, $public, $data, "{$home}/site", $now);
check($withSite->check('screen')['findings'] === [], 'the site\'s folder is not looked into, wherever it is');
removeTree("{$home}/site");

// When each was first found: carried from one check to the next.
put("{$home}/a.php", '<?php');
$first = $clock;
$integrity->check('screen');
$clock += 60_000;
put("{$home}/b.php", '<?php');
$since = array_column($integrity->check('cron')['findings'], 'since', 'path');
check($since === ['a.php' => $first, 'b.php' => $clock], 'each finding keeps when it was first found');
unlink("{$home}/a.php");
unlink("{$home}/b.php");

// The list itself: broken, then taken away after a check with it, then back.
$listText = (string) file_get_contents("{$home}/checksums.json");
file_put_contents("{$home}/checksums.json", '{"wge": "checksums", "v": 1}');
check(found($integrity->check('screen')) === ['home:checksums.json:list-broken'], 'a list that is not one: list-broken');
file_put_contents("{$home}/checksums.json", str_replace('"packages/server/Api.php"', '"../outside.php"', $listText));
check(found($integrity->check('screen')) === ['home:checksums.json:list-broken'], 'a list naming a path outside: list-broken');
unlink("{$home}/checksums.json");
check(found($integrity->check('screen')) === ['home:checksums.json:list-missing'] && found($integrity->recent(3_600_000, 'summary')) === ['home:checksums.json:list-missing'], 'checked with a list before and gone now: list-missing (taking it away does not stop the checks)');
file_put_contents("{$home}/checksums.json", $listText);
check($integrity->check('screen')['findings'] === [], 'back: nothing found');

// Too many entries to look through.
$few = new Integrity($home, $public, $data, null, $now, lookAt: 5);
check(in_array('home::incomplete', found($few->check('screen')), true), 'past the entries it may look at: incomplete');
$integrity->check('screen');

// recent(): the last check while it is young and made with this list, else a new one.
$at = $clock;
$clock += 30 * 60_000;
check($integrity->recent(3_600_000, 'summary')['at'] === $at, 'a check of half an hour ago is used again');
$clock += 31 * 60_000;
check($integrity->recent(3_600_000, 'summary')['at'] === $clock, 'one older than an hour is made again');

// ------------------------------------------------- part 3: moving aside and back (§5)

put("{$home}/packages/server/shell.php", "<?php echo 'RAN';\n");
put("{$public}/evil.phtml", '<?php');
put("{$data}/plugins/p/x.php", '<?php');
$checked = $integrity->check('screen');
$id = idOf($checked, 'home', 'packages/server/shell.php');
$done = $integrity->quarantine((string) $id, 'chief');
$qid = $done['quarantined']['id'] ?? '';
$kept = "{$data}/quarantine/{$qid}";
check($done['ok'] === true && !is_file("{$home}/packages/server/shell.php") && file_get_contents("{$kept}.bin") === "<?php echo 'RAN';\n", 'a stranger is moved aside, its bytes kept');
$record = json_decode((string) file_get_contents("{$kept}.json"), true);
check($record['scope'] === 'home' && $record['path'] === 'packages/server/shell.php' && $record['sha256'] === hash('sha256', "<?php echo 'RAN';\n") && $record['by'] === 'chief' && $record['at'] === $clock, 'with a record beside it: where it was, its hash, who and when');
check(file_get_contents("{$data}/quarantine/.htaccess") === Htaccess::denyAll(), 'the quarantine refuses everything');
check(array_values(array_filter(scandir("{$data}/quarantine"), static fn (string $n): bool => !in_array($n, ['.', '..', '.htaccess', '.lock'], true))) === [$qid . '.bin', $qid . '.json'], 'under a name of its own (no .php anywhere in it)');
check(idOf($done['files'], 'home', 'packages/server/shell.php') === null && $integrity->quarantined() === [['id' => $qid, 'scope' => 'home', 'path' => 'packages/server/shell.php', 'bytes' => 18, 'at' => $clock, 'by' => 'chief']], 'it is no longer found, and is listed as moved aside');
foreach (['public' => 'evil.phtml', 'data' => 'plugins/p/x.php'] as $scope => $rel) {
    $moved = $integrity->quarantine((string) idOf($checked, $scope, $rel), 'chief');
    check($moved['ok'] === true && !is_file(($scope === 'public' ? $public : $data) . '/' . $rel), "a stranger in the {$scope} folder is moved aside too");
}
// Only strangers found now: nothing of the list, no other id, no path.
file_put_contents($api, $apiBytes . '// changed');
$changedId = idOf($integrity->check('screen'), 'home', 'packages/server/Api.php');
check($integrity->quarantine((string) $changedId, 'chief') === ['ok' => false, 'reason' => 'no-finding'] && is_file($api), 'a file of the list that changed is not moved (it is put back from the kit)');
file_put_contents($api, $apiBytes);
check($integrity->quarantine('0123456789abcdef', 'chief') === ['ok' => false, 'reason' => 'no-finding'] && $integrity->quarantine((string) $id, 'chief') === ['ok' => false, 'reason' => 'no-finding'], 'an id found by no check now (or moved already) is refused');
// Busy while another holds the lock.
$lock = fopen("{$data}/quarantine/.lock", 'c');
flock($lock, LOCK_EX);
put("{$home}/c.php", '<?php');
$cId = idOf($integrity->check('screen'), 'home', 'c.php');
check($integrity->quarantine((string) $cId, 'chief') === ['ok' => false, 'reason' => 'busy'] && is_file("{$home}/c.php"), 'busy while another move holds the lock');
flock($lock, LOCK_UN);
fclose($lock);
unlink("{$home}/c.php");

// Back where it was.
$done = $integrity->restore($qid, 'second');
check($done['ok'] === true && file_get_contents("{$home}/packages/server/shell.php") === "<?php echo 'RAN';\n" && !is_file("{$kept}.bin"), 'put back where it was, the same bytes');
$record = json_decode((string) file_get_contents("{$kept}.json"), true);
check(($record['restored'] ?? null) === ['at' => $clock, 'by' => 'second'] && !in_array($qid, array_column($integrity->quarantined(), 'id'), true) && idOf($done['files'], 'home', 'packages/server/shell.php') !== null, 'recorded as put back, no longer listed, and found again by the check');
check($integrity->restore($qid, 'second') === ['ok' => false, 'reason' => 'no-quarantine'] && $integrity->restore('not-an-id', 'x') === ['ok' => false, 'reason' => 'no-quarantine'] && $integrity->restore('fedcba9876543210', 'x') === ['ok' => false, 'reason' => 'no-quarantine'], 'put back once only; an id of nothing is refused');
// Not over a file that is there now, nor into a folder that is gone, nor through a link, nor changed bytes.
$moveAside = static function (Integrity $integrity, string $scope, string $rel): string {
    return (string) ($integrity->quarantine((string) idOf($integrity->check('screen'), $scope, $rel), 'chief')['quarantined']['id'] ?? '');
};
$q = $moveAside($integrity, 'home', 'packages/server/shell.php');
put("{$home}/packages/server/shell.php", 'put there meanwhile');
check($integrity->restore($q, 'chief') === ['ok' => false, 'reason' => 'occupied'] && file_get_contents("{$home}/packages/server/shell.php") === 'put there meanwhile' && is_file("{$data}/quarantine/{$q}.bin"), 'a file there now is not written over; the one moved aside stays');
unlink("{$home}/packages/server/shell.php");
symlink('/etc/hostname', "{$home}/packages/server/shell.php");
check($integrity->restore($q, 'chief') === ['ok' => false, 'reason' => 'link'], 'nor a link there');
unlink("{$home}/packages/server/shell.php");
put("{$home}/packages/gone/x.php", '<?php');
$q2 = $moveAside($integrity, 'home', 'packages/gone/x.php');
rmdir("{$home}/packages/gone");
check($integrity->restore($q2, 'chief') === ['ok' => false, 'reason' => 'no-folder'] && !is_dir("{$home}/packages/gone"), 'a folder that is gone is not made again');
mkdir("{$tmp}/elsewhere", 0775, true);
symlink("{$tmp}/elsewhere", "{$home}/packages/gone");
check($integrity->restore($q2, 'chief') === ['ok' => false, 'reason' => 'link'] && scandir("{$tmp}/elsewhere") === ['.', '..'], 'nor through a folder that is a link now (nothing written where it points)');
unlink("{$home}/packages/gone");
file_put_contents("{$data}/quarantine/{$q}.bin", 'other bytes');
check($integrity->restore($q, 'chief') === ['ok' => false, 'reason' => 'changed'] && !is_file("{$home}/packages/server/shell.php"), 'bytes that are not those moved are not put back');
// A file in a folder reached by a link is never found, so never moved.
mkdir("{$tmp}/linked", 0775, true);
put("{$tmp}/linked/y.php", '<?php');
symlink("{$tmp}/linked", "{$home}/packages/linked");
$checked = $integrity->check('screen');
check(idOf($checked, 'home', 'packages/linked/y.php') === null && in_array('home:packages/linked:link', found($checked), true) && $integrity->quarantine((string) idOf($checked, 'home', 'packages/linked'), 'chief') === ['ok' => false, 'reason' => 'no-finding'] && is_link("{$home}/packages/linked"), 'a link is found but never followed, nor moved');
unlink("{$home}/packages/linked");
// Nothing moved aside where there is no list.
check($bare->restore('0123456789abcdef', 'x') === ['ok' => false, 'reason' => 'no-quarantine'] && $bare->quarantine('0123456789abcdef', 'x') === ['ok' => false, 'reason' => 'no-list'] && treeOf("{$tmp}/bare") === [], 'without a list, nothing is moved and no folder is made');
removeTree("{$data}/quarantine");
removeTree("{$data}/plugins");

// ------------------------------------------------- part 4: the items (§3)

$db = PageStore::openDatabase('sqlite::memory:');
$accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
$accounts->addUser('chief', 'admin', 'chief-password-1');
$accounts->addUser('writer', 'writer', 'writer-password-1');
$accounts->addUser('gone', 'editor', 'gone-password-12');
$accounts->setDisabled('gone', true);
$cron = new Cron($db, $data, $now);
$siteDir = "{$tmp}/kit/site";
$backups = new Backups($db, $data, $siteDir, now: $now);
$setup = [
    'secondFactorRequired' => true,
    'editorOrigins' => ['https://cms.example.com'],
    'siteUrl' => 'https://example.com/',
    'sameOriginScripts' => false,
    'siteDir' => $siteDir,
    'siteHtaccess' => 'auto',
    'siteSkip' => [],
    'passphraseFile' => "{$data}/first-admin.txt",
    'phpVersion' => '8.3.36',
    'documentRoot' => "{$tmp}/kit/public",
    'home' => $home,
    'data' => $data,
];
$security = static fn (array $more = [], ?Integrity $files = null, ?Backups $b = null): Security => new Security($accounts, $cron, $b ?? $backups, $files ?? $integrity, $more + $setup, $now);
$item = static function (array $report, string $id): ?array {
    foreach ($report['items'] as $item) {
        if ($item['id'] === $id) {
            return $item;
        }
    }
    return null;
};
$report = $security()->report();
check(array_column($report['items'], 'id') === ['cron', 'backups', 'second-factor', 'php', 'https', 'site-scripts', 'same-origin', 'files'] && $report['now'] === $clock, 'the items, in their order: ' . json_encode(array_column($report['items'], 'id')));
// cron
check($item($report, 'cron') === ['id' => 'cron', 'level' => 'alert', 'state' => 'never', 'lastRun' => null, 'now' => $clock], 'cron that never ran: an alert');
// The database (mysql.md §3.7): an item only where the data is on MySQL or MariaDB. The entry asks
// for it only then (and takes MySQL, Db::NOT_YET gone).
$entryText = (string) file_get_contents(__DIR__ . '/standalone-entry.php');
check($item($report, 'database') === null, 'SQLite: no item for the database');
check(str_contains($entryText, "'mysql' => \$database !== null,") && !defined(Db::class . '::NOT_YET') && !str_contains($entryText, 'NOT_YET'), 'the entry asks for the database\'s item only with MySQL, and takes MySQL');
// With MySQL, as the entry will ask once it takes one (SQLite's PDO standing in for the server here).
$outage = new \PDOException('SQLSTATE[HY000] [2002] Connection refused (wge_user@db.example.com)');
$databaseItem = static fn (?\PDO $on = null): ?array => $item((new Security($accounts, $cron, $backups, $integrity, ['mysql' => true] + $setup, $now, $on ?? $db))->report(), 'database');
$first = (new Security($accounts, $cron, $backups, $integrity, ['mysql' => true] + $setup, $now, $db))->report()['items'][0]['id'] ?? null;
check($databaseItem() === ['id' => 'database', 'level' => 'ok', 'state' => 'ok'] && $first === 'database', 'MySQL answering, nothing noted: the item first, ok');
check(MysqlOutage::note($data, $outage, $clock - 3_600_000) === 2002 && MysqlOutage::note($data, $outage, $clock - 60_000) === 2002, 'the times it was not reached noted, with the server\'s error number');
$noted = (string) file_get_contents("{$data}/" . MysqlOutage::FILE);
check(MysqlOutage::read($data, $clock) === ['first' => $clock - 3_600_000, 'last' => $clock - 60_000, 'count' => 2, 'code' => 2002] && !str_contains($noted, 'wge_user') && !str_contains($noted, 'example.com'), 'noted: when, how many times, the error number; never the server\'s words (the user, the host): ' . trim($noted));
check($databaseItem() === ['id' => 'database', 'level' => 'notice', 'state' => 'was-unreachable', 'last' => $clock - 60_000, 'count' => 2, 'code' => 2002, 'now' => $clock], 'told the next time the screen opens (a notice): ' . json_encode($databaseItem()));
$clock += MysqlOutage::SHOWN_MS;
check($databaseItem() === ['id' => 'database', 'level' => 'ok', 'state' => 'ok'], 'a week after the last: told no more');
MysqlOutage::note($data, $outage, $clock);
check((MysqlOutage::read($data, $clock)['count'] ?? null) === 1 && (MysqlOutage::read($data, $clock)['first'] ?? null) === $clock, 'one noted after that counts from one again');
$clock -= MysqlOutage::SHOWN_MS;
unlink("{$data}/" . MysqlOutage::FILE);
// Not answering now (gone away in the middle of the request): an alert with the number alone.
$gone = new class ('sqlite::memory:') extends \PDO {
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        throw new \PDOException('SQLSTATE[HY000] [2006] MySQL server has gone away (wge_user@db.example.com)');
    }
};
$goneItem = $databaseItem($gone);
check($goneItem === ['id' => 'database', 'level' => 'alert', 'state' => 'unreachable', 'code' => 2006, 'now' => $clock] && !str_contains((string) json_encode($goneItem), 'wge_user'), 'not answering now: an alert, the error number alone: ' . json_encode($goneItem));
check(MysqlOutage::read($data) === null && MysqlOutage::read("{$data}/nowhere") === null, 'nothing noted: nothing read');
// The note is the data folder's own file: one that is a link (to another's file, or one the note
// would overwrite) is never written nor read through (#190's review, a note).
$noteFile = "{$data}/" . MysqlOutage::FILE;
$elsewhere = "{$data}/elsewhere.json";
$elsewhereText = json_encode(['first' => $clock - 60_000, 'last' => $clock - 60_000, 'count' => 5, 'code' => 2002]) . "\n";
file_put_contents($elsewhere, $elsewhereText);
symlink($elsewhere, $noteFile);
MysqlOutage::note($data, $outage, $clock);
check(file_get_contents($elsewhere) === $elsewhereText && is_link($noteFile), 'a note that is a link: nothing written through it');
check(MysqlOutage::read($data, $clock) === null, 'nor read through it: ' . json_encode(MysqlOutage::read($data, $clock)));
unlink($noteFile);
unlink($elsewhere);
// What cannot be is not taken (#190's review, a note): a count of one or more, the first not after
// the last, the last not after now (a few minutes' leeway).
foreach ([
    'a count of none' => ['first' => $clock - 60_000, 'last' => $clock - 60_000, 'count' => 0, 'code' => 2002],
    'a count below none' => ['first' => $clock - 60_000, 'last' => $clock - 60_000, 'count' => -3, 'code' => 2002],
    'the first after the last' => ['first' => $clock - 60_000, 'last' => $clock - 120_000, 'count' => 2, 'code' => 2002],
    'the last after now' => ['first' => $clock - 60_000, 'last' => $clock + 86_400_000, 'count' => 2, 'code' => 2002],
    'a number below none' => ['first' => $clock - 60_000, 'last' => $clock - 60_000, 'count' => 1, 'code' => -1],
] as $what => $bad) {
    file_put_contents($noteFile, json_encode($bad) . "\n");
    check(MysqlOutage::read($data, $clock) === null, "a note that cannot be ({$what}): not taken");
}
file_put_contents($noteFile, json_encode(['first' => $clock - 60_000, 'last' => $clock + 60_000, 'count' => 1, 'code' => 2002]) . "\n");
check((MysqlOutage::read($data, $clock)['count'] ?? null) === 1, 'the last a minute after now (clocks a little apart): taken');
unlink($noteFile);
$format = SourceFormat::fromSchemaFile("{$packages}/source/schema.json");
$renderer = Renderer::fromFiles("{$packages}/source");
$apiForCron = new Api($db, $siteDir, $format, $renderer, $now, hosts: ['cms.example.com']);
$cron->run($apiForCron);
check($item($security()->report(), 'cron')['level'] === 'ok', 'once it ran: fine');
$clock += 16 * 60_000;
check($item($security()->report(), 'cron')['state'] === 'stale' && $item($security()->report(), 'cron')['level'] === 'alert', 'stopped for 16 minutes: an alert');
// backups
check($item($security()->report(), 'backups') === ['id' => 'backups', 'level' => 'alert', 'state' => 'none', 'latest' => null], 'no backup while cron should take them: an alert');
$taken = $backups->take('manual');
$at = $clock;
check(($taken['complete'] ?? null) === true && $item($security()->report(), 'backups')['state'] === 'ok' && $item($security()->report(), 'backups')['latest']['at'] === $at, 'a backup now: fine');
$clock += 2 * 86_400_000 + 1;
check($item($security()->report(), 'backups')['state'] === 'old' && $item($security()->report(), 'backups')['level'] === 'alert', 'the newest two days old: an alert');
// Cut off on opening the editor three days in a row, so none tried there any more (Backups::whenOpened,
// operations.md §3.2; the review of #223): said with the backups, until one is made another way.
file_put_contents("{$data}/backups/.opened.json", json_encode(['at' => $clock, 'day' => gmdate('Y-m-d', intdiv($clock, 1000)), 'state' => 'stopped', 'cut' => 3]));
check(($item($security()->report(), 'backups')['cutOff'] ?? null) === 3, 'the backups on opening given up after three cut off in a row: said with the backups');
unlink("{$data}/backups/.opened.json");
check(!array_key_exists('cutOff', $item($security()->report(), 'backups')), 'not given up: nothing said of it');
$off = new Backups($db, $data, $siteDir, now: $now, daily: false);
check($item($security([], null, $off)->report(), 'backups')['state'] === 'off' && $item($security([], null, $off)->report(), 'backups')['level'] === 'notice', 'the daily ones off by the operator\'s setting: a notice');
$clock = $at + 60_000;
// the second step
check($item($security()->report(), 'second-factor') === ['id' => 'second-factor', 'level' => 'notice', 'required' => true, 'without' => ['chief', 'writer'], 'withoutCount' => 2], 'required, and two have not set it up yet (the disabled one not counted): a notice with their names');
foreach (['chief' => 'chief-password-1', 'writer' => 'writer-password-1'] as $name => $password) {
    $begun = $accounts->beginSecondFactor($name);
    $accounts->confirmSecondFactor($name, $password, Accounts::totp((string) Accounts::base32Decode($begun['secret']), intdiv($clock, 30_000)));
}
check($item($security()->report(), 'second-factor')['level'] === 'ok', 'everyone with it: fine');
check($item($security(['secondFactorRequired' => false])->report(), 'second-factor')['level'] === 'notice', 'optional by the operator\'s setting: a notice even when everyone has it');
// A passkey (passkey.md §6): counted by the gate's own test. Whoever has one has the second step, so
// is never among those without it; taking the second step off takes the passkeys with it.
$accounts->addUser('keeper', 'editor', 'keeper-password-1');
$begun = $accounts->beginSecondFactor('keeper');
$keeperSecret = (string) Accounts::base32Decode($begun['secret']);
$accounts->confirmSecondFactor('keeper', 'keeper-password-1', Accounts::totp($keeperSecret, intdiv($clock, 30_000)));
$keeperCode = static function () use (&$clock, $keeperSecret): string {
    // A code of the next step each time: each is taken once.
    $clock += 30_000;
    return Accounts::totp($keeperSecret, intdiv($clock, 30_000));
};
$pk = new Passkeys($db, $accounts, $now);
$pkOrigin = 'http://localhost:8961';
$begun = $pk->answer('POST', '/api/account/passkeys/begin', (string) json_encode(['password' => 'keeper-password-1', 'current' => $keeperCode()]), ['name' => 'keeper'], 'a-session', $pkOrigin, [], '');
$answer = (new TestAuthenticator(-7))->register('localhost', $pkOrigin, (string) ($begun['body']['publicKey']['challenge'] ?? ''));
$added = $pk->answer('POST', '/api/account/passkeys', (string) json_encode(['name' => '仕事のパソコン'] + $answer), ['name' => 'keeper'], 'a-session', $pkOrigin, [], '');
$sf = $item($security()->report(), 'second-factor');
check($added['status'] === 200 && Passkeys::holders($db) === ['keeper'] && $sf === ['id' => 'second-factor', 'level' => 'ok', 'required' => true, 'without' => [], 'withoutCount' => 0], 'someone with a passkey (on top of the second step) is not among those without it, and the item is as before: ' . json_encode($sf));
$removed = $accounts->removeSecondFactor('keeper', 'keeper-password-1', $keeperCode());
$sf = $item($security()->report(), 'second-factor');
check(($removed['ok'] ?? null) === true && Passkeys::holders($db) === [] && $sf['without'] === ['keeper'] && $sf['level'] === 'notice', 'the second step taken off takes the passkey with it, and they are counted again: ' . json_encode($sf));
$accounts->setDisabled('keeper', true);
// Another provider's account (external-login.md §6.1): it has no WGE password and cannot set up
// WGE's second step (the provider enforces mfa when secondFactor is required), so it is never
// listed among users without the second step.
$ext = $accounts->openExternal('https://idp.example.com', ['sub' => 'user-42', 'role' => 'editor', 'name' => '外部 太郎']);
$sfExtReq = $item($security()->report(), 'second-factor');
$sfExtOpt = $item($security(['secondFactorRequired' => false])->report(), 'second-factor');
check(($ext['ok'] ?? null) === true && $sfExtReq === ['id' => 'second-factor', 'level' => 'ok', 'required' => true, 'without' => [], 'withoutCount' => 0], 'an external account is not counted as missing WGE\'s second step when required: ' . json_encode($sfExtReq));
check($sfExtOpt === ['id' => 'second-factor', 'level' => 'notice', 'required' => false, 'without' => [], 'withoutCount' => 0], 'nor when optional: ' . json_encode($sfExtOpt));
// PHP
$day = static fn (string $d): int => (int) strtotime($d . 'T09:00:00Z') * 1000;
foreach ([
    ['8.3.36', '2026-12-09', 'security', 'ok'],
    ['8.4.1', '2026-12-09', 'active', 'ok'],
    ['8.5.12', '2026-12-09', 'active', 'ok'],
    ['8.2.30', '2026-12-09', 'ending', 'notice'],
    ['8.2.30', '2027-01-01', 'ended', 'alert'],
    ['8.1.33', '2026-12-09', 'ended', 'alert'],
    ['8.0.30', '2026-12-09', 'ended', 'alert'],
    ['7.4.33', '2026-12-09', 'ended', 'alert'],
    ['8.3.0', '2027-06-30', 'security', 'ok'],
    ['8.3.0', '2027-07-10', 'ending', 'notice'],
    ['8.6.0', '2026-12-09', 'newer', 'ok'],
    ['9.0.0', '2030-01-01', 'newer', 'ok'],
] as [$version, $date, $state, $level]) {
    $php = Security::phpItem($version, $day($date));
    check($php['state'] === $state && $php['level'] === $level && $php['asOf'] === '2026-12', "PHP {$version} on {$date}: {$state} ({$php['state']})");
}
check(Security::phpItem('8.3.36', $day('2026-12-09'))['securityUntil'] === '2027-12-31' && !isset(Security::phpItem('8.6.0', $day('2026-12-09'))['securityUntil']), 'with the last day of its security fixes when the table has it');
// HTTPS, from the settings
foreach ([
    [['https://cms.example.com'], 'https://example.com/', 'https', 'https', 'ok'],
    [['https://cms.example.com'], 'http://example.com/', 'https', 'http', 'alert'],
    [['http://127.0.0.1:8770'], 'http://127.0.0.1:8771/', 'local', 'local', 'ok'],
    [['https://cms.example.com'], null, 'https', 'none', 'ok'],
    [[], 'http://localhost/', null, 'local', 'ok'],
] as [$origins, $url, $editor, $site, $level]) {
    $https = $item($security(['editorOrigins' => $origins, 'siteUrl' => $url])->report(), 'https');
    check($https === ['id' => 'https', 'level' => $level, 'editor' => $editor, 'site' => $site], 'HTTPS of ' . json_encode([$origins, $url]) . ": {$level}");
}
// The site's folder and its scripts (read only).
$scripts = static fn (array $more = []): array => $item($security($more)->report(), 'site-scripts');
check($scripts() === ['id' => 'site-scripts', 'mode' => 'auto', 'level' => 'ok', 'state' => 'no-folder'], 'no site folder yet: nothing to say');
mkdir($siteDir, 0775, true);
check($scripts()['state'] === 'missing' && $scripts()['level'] === 'alert', 'a site folder without the block nor scripts: missing');
put("{$siteDir}/contact.php", '<?php');
check($scripts() === ['id' => 'site-scripts', 'mode' => 'auto', 'level' => 'notice', 'state' => 'skipped', 'scripts' => ['contact.php'], 'many' => false] && !is_file("{$siteDir}/.htaccess"), 'with a script of the site\'s own: not written (auto), a notice naming it; nothing written here');
check($scripts(['siteHtaccess' => true])['state'] === 'missing', 'with "always", the block missing is an alert');
check($scripts(['siteHtaccess' => false]) === ['id' => 'site-scripts', 'mode' => 'never', 'level' => 'alert', 'state' => 'off'], 'off by the operator\'s setting: an alert');
Htaccess::ensureSite($siteDir, true);
check($scripts()['state'] === 'ok', 'the block in place: fine');
Htaccess::ensureSite($siteDir, true, [], '/404.html');
check($scripts()['state'] === 'ok', 'with the page for addresses not found too');
// The block as written before nosniff (2026-12-10) is WebGenEngine's still, until the next publish
// writes it again (standalone.md §8.2); a part of the nosniff lines left is a change.
$current = (string) file_get_contents("{$siteDir}/.htaccess");
file_put_contents("{$siteDir}/.htaccess", str_replace(Htaccess::SITE_NOSNIFF, '', $current));
$oldWithPage = $scripts()['state'];
file_put_contents("{$siteDir}/.htaccess", "# the server's own\n" . str_replace(Htaccess::SITE_NOSNIFF, '', Htaccess::site()));
$oldBare = $scripts()['state'];
file_put_contents("{$siteDir}/.htaccess", str_replace("Header unset X-Content-Type-Options\n", '', $current));
check(str_contains($current, 'X-Content-Type-Options nosniff') && $oldWithPage === 'ok' && $oldBare === 'ok' && $scripts()['state'] === 'changed', "the block written before nosniff, with or without the page for addresses not found, is fine; one with a line of it taken away is a change ({$oldWithPage} {$oldBare})");
file_put_contents("{$siteDir}/.htaccess", $current);
file_put_contents("{$siteDir}/.htaccess", str_replace('Require all denied', 'Require all granted', (string) file_get_contents("{$siteDir}/.htaccess")));
check($scripts()['state'] === 'changed' && $scripts()['level'] === 'alert', 'a block changed: an alert');
removeTree($siteDir);
// The editor's and the site's origins.
check($item($security()->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'ok', 'state' => 'apart'], 'apart: fine');
check($item($security(['siteUrl' => 'https://www.cms.example.com/'])->report(), 'same-origin')['state'] === 'same', 'the same origin (but for www.), without the setting: fine');
check($item($security(['siteUrl' => 'https://cms.example.com/', 'sameOriginScripts' => true])->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'notice', 'state' => 'allowed'], 'the same origin with sameOriginScripts: a notice');
check($item($security(['siteUrl' => null])->report(), 'same-origin')['state'] === 'no-site', 'no site address: nothing to say');
// Passkeys let in by the operator where the site is not apart (passkey.md §2.4): a notice that says so.
check($item($security(['sameOriginPasskeys' => true])->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'ok', 'state' => 'apart'], 'apart, with sameOriginPasskeys: as without it (passkeys are used there anyway)');
check($item($security(['siteUrl' => 'https://cms.example.com/', 'sameOriginPasskeys' => true])->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'notice', 'state' => 'same', 'passkeys' => true], 'the same origin with sameOriginPasskeys: a notice that says so');
check($item($security(['siteUrl' => 'https://cms.example.com/', 'sameOriginScripts' => true, 'sameOriginPasskeys' => true])->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'notice', 'state' => 'allowed', 'passkeys' => true], 'with sameOriginScripts too: one notice that says both');
check($item($security(['siteUrl' => null, 'sameOriginPasskeys' => true])->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'notice', 'state' => 'no-site', 'passkeys' => true], 'no site address, counted as one origin as the entry counts it: the setting lets passkeys in, a notice');
$notices = static fn (array $more): int => $security($more)->summary()['notices'];
check($notices(['siteUrl' => 'https://cms.example.com/', 'sameOriginPasskeys' => true]) === $notices(['siteUrl' => 'https://cms.example.com/']) + 1, 'and the mark on the other screens counts it');
// The passphrase left.
file_put_contents("{$data}/first-admin.txt", 'a passphrase of twenty and more');
check($item($security()->report(), 'passphrase') === ['id' => 'passphrase', 'level' => 'alert'], 'the passphrase file left after the first admin: an alert');
unlink("{$data}/first-admin.txt");
// The files.
check($item($security()->report(), 'files')['level'] === 'ok' && $item($security()->report(), 'files')['findings'] === [] && $item($security()->report(), 'files')['quarantined'] === [] && $item($security()->report(), 'files')['made'] === '2026-12-09T08:00:00Z', 'the files as they were made: fine, with when the kit was made');
put("{$home}/notes.txt", 'a note');
check($item($security()->report(), 'files')['level'] === 'notice', 'a file that is not a script nor served: a notice');
put("{$home}/packages/server/zz.php", '<?php');
$files = $item($security()->report(), 'files');
check($files['level'] === 'alert' && array_column($files['findings'], 'path') === ['packages/server/zz.php', 'notes.txt'] && $files['total'] === 2, 'a script: an alert, listed before the notice');
for ($i = 0; $i < 60; $i++) {
    put(sprintf('%s/packages/many/%02d.php', $home, $i), '<?php');
}
$files = $item($security()->report(), 'files');
check(count($files['findings']) === 50 && $files['total'] === 62, 'fifty findings at most, and how many there are');
removeTree("{$home}/packages/many");
unlink("{$home}/notes.txt");
unlink("{$home}/packages/server/zz.php");
check($item($security([], $bare)->report(), 'files') === ['id' => 'files', 'level' => 'notice', 'state' => 'none'] && $item((new Security($accounts, $cron, $backups, null, $setup, $now))->report(), 'files')['state'] === 'none', 'without a list or a WebGenEngine folder: not checked (a notice)');
// The addresses the screen fetches: those of WebGenEngine's own files in the public folder.
check($security()->report()['probes'] === [], 'the WebGenEngine folder outside the public folder: nothing to fetch');
[$inHome, $inPublic, $inData] = makeKit("{$tmp}/inside", $packages, $indexPhp, $settingsPhp, true);
$inside = $security(['documentRoot' => $inPublic, 'home' => $inHome, 'data' => $inData]);
check($inside->report()['probes'] === ['/wge-0123456789abcdef/settings.php', '/wge-0123456789abcdef/checksums.json'], 'inside it: settings.php and the list (Accounts.php is not in this small kit): ' . json_encode($inside->report()['probes']));
file_put_contents("{$inData}/probe.txt", 'x');
check(($inside->report()['probes'][0] ?? null) === '/wge-0123456789abcdef/data/probe.txt', 'probe.txt when the setup made it, first');
unlink("{$inData}/probe.txt");
check(!is_file("{$inData}/probe.txt") && !in_array('probe.txt', scandir($inData), true), 'never made here');
// The summary: how many alerts and notices; the files from a check of the last hour.
$summary = $security()->summary();
check(array_keys($summary) === ['alerts', 'notices'] && $summary['alerts'] === 1, 'the summary counts: ' . json_encode($summary));
$keptAt = json_decode((string) file_get_contents("{$data}/integrity.json"), true)['at'];
$clock += 10 * 60_000;
put("{$home}/later.php", '<?php');
check($security()->summary()['alerts'] === 1 && json_decode((string) file_get_contents("{$data}/integrity.json"), true)['at'] === $keptAt, 'within the hour, the summary uses the last check (nothing new found yet)');
$clock += 51 * 60_000;
check($security()->summary()['alerts'] === 2, 'after an hour, it checks again and finds it');
unlink("{$home}/later.php");
// Cron: once a day, a count in its record; nothing where there is nothing to check with.
$clock += 86_400_000;
check($security()->cronStep() === ['integrity' => ['findings' => 0]], 'cron checks once a day: the number found');
$clock += 3_600_000;
check($security()->cronStep() === [], 'not again the same day');
check($security([], $bare)->cronStep() === [] && (new Security($accounts, $cron, $backups, null, $setup, $now))->cronStep() === [] && treeOf("{$tmp}/bare") === [], 'no list: nothing, and nothing written');

// ------------------------------------------------- part 5: the gate (Standalone::ROUTES) and Cache-Control on every answer

$gdb = PageStore::openDatabase('sqlite::memory:');
$gAccounts = new Accounts($gdb, $now, hashOptions: ['cost' => 4]);
foreach (['admin', 'editor', 'writer'] as $role) {
    $gAccounts->addUser($role, $role, "{$role}-password-1");
}
$gSite = "{$tmp}/gate-site";
$gCron = new Cron($gdb, $data, $now);
$gBackups = new Backups($gdb, $data, $gSite, now: $now);
$gApi = new Api($gdb, $gSite, $format, $renderer, $now, hosts: ['127.0.0.1:8770'], blog: new Blog('合成', $format, $renderer), cron: $gCron, backups: $gBackups);
$gSecurity = new Security($gAccounts, $gCron, $gBackups, $integrity, ['editorOrigins' => ['http://127.0.0.1:8770']] + $setup, $now);
$gate = new Standalone($gAccounts, $gApi, $gdb, $packages, $gSite, ['http://127.0.0.1:8770'], null, $now, security: $gSecurity, passkeys: new Passkeys($gdb, $gAccounts, $now));
$json = ['content-type' => 'application/json', 'x-wge-request' => '1', 'host' => '127.0.0.1:8770'];
$cookies = [];
foreach (['admin', 'editor', 'writer'] as $role) {
    [, $h] = $gate->handle('POST', '/api/login', json_encode(['name' => $role, 'password' => "{$role}-password-1"]), $json);
    preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'], $m);
    $cookies[$role] = $m[1];
}
$as = static function (?string $role, string $method, string $target, ?array $body = null, array $more = []) use ($gate, $json, &$cookies): array {
    [$status, $headers, $out] = $gate->handle($method, $target, $body === null ? '' : json_encode($body), $more + $json + ($role === null ? [] : ['cookie' => 'wge-session=' . $cookies[$role]]));
    return [$status, json_decode($out, true) ?? $out, $headers];
};
put("{$home}/gate.php", '<?php');
foreach ([['GET', '/api/security', null], ['GET', '/api/security/summary', null], ['POST', '/api/security/quarantine', ['id' => '0123456789abcdef']], ['POST', '/api/security/quarantine/0123456789abcdef/restore', []], ['POST', '/api/security/htaccess/accept', ['scope' => 'public', 'sha256' => str_repeat('0', 64)]]] as [$method, $target, $body]) {
    [$status] = $as(null, $method, $target, $body);
    check($status === 401, "{$method} {$target} before signing in: 401 ({$status})");
    foreach (['writer', 'editor'] as $role) {
        [$status, $reply] = $as($role, $method, $target, $body);
        check($status === 403 && ($reply['need'] ?? null) === 'admin', "{$method} {$target} as {$role}: 403 needing admin ({$status})");
    }
}
[$status, $reply] = $as('admin', 'GET', '/api/security');
check($status === 200 && $reply['ok'] === true && count($reply['items']) >= 8 && $item($reply, 'files')['findings'][0]['path'] === 'gate.php', 'an admin sees the status, the stranger among the files');
[$status, $reply] = $as('admin', 'GET', '/api/security/summary');
check($status === 200 && isset($reply['alerts'], $reply['notices']), 'and the summary');
$gateId = $item($as('admin', 'GET', '/api/security')[1], 'files')['findings'][0]['id'];
[$status, $reply] = $as('admin', 'POST', '/api/security/quarantine', ['id' => $gateId]);
check($status === 403 && $reply['reason'] === 'reauth' && is_file("{$home}/gate.php"), 'moving aside needs the admin to confirm who they are first: 403 reauth, nothing moved');
[$status] = $as('admin', 'POST', '/api/account/reauth', ['password' => 'admin-password-1']);
[$status2, $reply] = $as('admin', 'POST', '/api/security/quarantine', ['id' => $gateId]);
check($status === 200 && $status2 === 200 && $reply['ok'] === true && !is_file("{$home}/gate.php") && ($reply['files']['quarantined'][0]['by'] ?? null) === 'admin', 'confirmed: moved aside, recorded under the admin\'s name');
[$status, $reply] = $as('admin', 'POST', '/api/security/quarantine', ['id' => 'nope']);
check($status === 400 && $reply['reason'] === 'bad-request', 'an id that is not one: 400');
[$status, $reply] = $as('admin', 'POST', '/api/security/quarantine', ['id' => $gateId]);
check($status === 404 && $reply['reason'] === 'no-finding', 'moved already: 404 no-finding');
[$status, $reply] = $as('admin', 'POST', '/api/security/quarantine', ['path' => 'packages/server/Api.php']);
check($status === 400 && is_file($api), 'a path is never taken');
$qGate = (string) ($item($as('admin', 'GET', '/api/security')[1], 'files')['quarantined'][0]['id'] ?? '');
[$status, $reply] = $as('admin', 'POST', "/api/security/quarantine/{$qGate}/restore", []);
check($status === 200 && ($reply['restored']['path'] ?? null) === 'gate.php' && is_file("{$home}/gate.php"), "and put back ({$status} {$qGate})");
[$status, $reply] = $as('admin', 'POST', "/api/security/quarantine/{$qGate}/restore", []);
check($status === 404 && ($reply['reason'] ?? null) === 'no-quarantine', 'once');
$clock += 11 * 60_000;
[$status, $reply] = $as('admin', 'POST', '/api/security/quarantine', ['id' => $gateId]);
check($status === 403 && $reply['reason'] === 'reauth', 'ten minutes later it is asked again');
// The look that the published site refuses scripts (§3.2) writes two harmless files of its own and
// takes them away: an admin's, not asked to confirm who they are again (the screen does it each time).
[$status, $reply] = $as('admin', 'POST', '/api/security/site-probe', []);
[$editorStatus] = $as('editor', 'POST', '/api/security/site-probe', []);
check(($reply['reason'] ?? null) !== 'reauth' && $status !== 403 && $editorStatus === 403, 'the look at the site\'s scripts: an admin\'s, without confirming again; never an editor\'s (' . $status . ' ' . json_encode($reply) . ')');
unlink("{$home}/gate.php");
// Without a Security (another entry): the ways answer 404 for an admin, and nothing else changes.
$plain = new Standalone($gAccounts, $gApi, $gdb, $packages, $gSite, ['http://127.0.0.1:8770'], null, $now);
[$status] = $plain->handle('GET', '/api/security', '', $json + ['cookie' => 'wge-session=' . $cookies['admin']]);
check($status === 404, 'without the security status: 404');
// A sample of every row of the table, so that each is asked (by every one of the four).
$samples = [
    ['GET', '/'], ['GET', '/editor/'], ['GET', '/source/theme.json'], ['GET', '/source/schema.json'], ['GET', '/media/0123456789abcdef.png'],
    ['GET', '/api/ping'], ['POST', '/api/login'], ['GET', '/api/setup'], ['POST', '/api/setup/check'],
    ['POST', '/api/account/password'], ['GET', '/api/pages'], ['GET', '/api/deleted-pages'], ['POST', '/api/media'], ['POST', '/api/pages/nopage/load'],
    ['POST', '/api/pages/nopage/meta'], ['GET', '/api/pages/nopage/versions'], ['POST', '/api/pages/nopage/presence'], ['GET', '/api/presence'], ['GET', '/api/pages/part-nopart/impact'], ['GET', '/api/pages/nopage/raw-html'], ['POST', '/api/pages/nopage/raw-html'], ['POST', '/api/pages/nopage/publish'], ['GET', '/api/plugins'], ['POST', '/api/plugins/nothing/enable'],
    ['GET', '/api/reviews'], ['POST', '/api/pages/nopage/request'], ['POST', '/api/pages/nopage/reject'], ['GET', '/api/users'], ['POST', '/api/users'],
    ['POST', '/api/users/nobody/role'], ['POST', '/api/forms/nopage/inquiry'], ['GET', '/api/inquiries'], ['POST', '/api/inquiries/1/read'], ['POST', '/api/inquiries/delete'],
    ['GET', '/api/inquiries/notify'], ['POST', '/api/inquiries/notify'], ['POST', '/api/inquiries/notify/add'], ['GET', '/api/rules'], ['POST', '/api/rules/test'], ['POST', '/api/rules/plugin'], ['GET', '/api/schedules'], ['POST', '/api/pages/nopage/schedule'], ['GET', '/api/cron'], ['GET', '/api/limits'], ['POST', '/api/limits/measure'],
    ['GET', '/api/backups'], ['POST', '/api/backups'], ['POST', '/api/backups/20261201-000000-auto/restore'], ['POST', '/api/backups/20261201-000000-auto/download'], ['GET', '/api/backups/download/' . str_repeat('0', 64)], ['GET', '/api/design'], ['POST', '/api/design/draft'],
    ['GET', '/api/settings'], ['POST', '/api/settings'], ['GET', '/api/account'], ['POST', '/api/account/lang'], ['POST', '/api/account/reauth'], ['POST', '/api/account/second-factor/begin'],
    ['POST', '/api/account/sessions/end-others'], ['POST', '/api/users/nobody/second-factor'], ['GET', '/api/security'], ['POST', '/api/security/quarantine'],
    // The theme's versions before, and one put back (site-settings.md §6.1).
    ['GET', '/api/theme/history'], ['POST', '/api/theme/restore'],
    // The data types' versions before, and one put back (site-settings.md §6.2).
    ['GET', '/api/types/history'], ['POST', '/api/types/restore'],
    // The site's settings' versions before, and one put back (site-settings.md §6.2.6).
    ['GET', '/api/settings/history'], ['POST', '/api/settings/restore'],
    // The media list (media.md) and a blog's categories and tags (taxonomy.md).
    ['GET', '/api/media'], ['POST', '/api/media/0123456789abcdef.png/delete'], ['GET', '/api/terms'], ['POST', '/api/terms'], ['POST', '/api/pages/nopage/terms'],
    // Taking a WordPress export in (wp-import.md), a block theme's header and footer (theme-import.md §11),
    // and the old addresses sent on (redirects.md).
    ['GET', '/api/import'], ['POST', '/api/import'], ['GET', '/api/import/theme-parts'], ['POST', '/api/import/theme-parts'],
    // Block markup of the migration plugin's export made components (classic-theme-import.md §7 T5).
    ['POST', '/api/import/blocks'],
    // The next request of an import in steps, and its cancel (wp-import.md §13).
    ['POST', '/api/import/steps/' . str_repeat('0', 32)],
    ['GET', '/api/redirects'], ['POST', '/api/redirects/delete'],
    // One's own e-mail notices, and how this server sends (mail.md §12.2).
    ['GET', '/api/notices'], ['POST', '/api/notices/address'], ['GET', '/api/notices/mail'],
    // Passkeys (passkey.md §3): signing in with one, one's own, and an admin taking someone's off.
    ['POST', '/api/login/passkey/begin'], ['GET', '/api/account/passkeys'], ['POST', '/api/account/passkeys/begin'], ['POST', '/api/users/nobody/passkeys'],
    // Another provider's account (external-login.md §3): begun, the way back, and who one is confirmed there.
    ['POST', '/api/login/external/begin'], ['GET', '/api/login/external/callback'], ['POST', '/api/account/reauth/external'],
    // The site's source as a zip (site-export.md).
    ['GET', '/api/site-source'], ['POST', '/api/site-source/check'],
    // A plugin as a zip, taken out and added from the screen (nocode-plugins.md §4.3, §4.4).
    ['GET', '/api/plugin-files'], ['POST', '/api/plugin-files/check'],
    // A plugin's zip taken into the site (nocode-plugins.md §4.9).
    ['POST', '/api/plugin-files/adopt'],
    // A plugin's screen in the admin (plugin-admin-ui.md §1.3, §2.6): its shell, the rest of its way, the screens one may open.
    ['GET', '/editor/plugin-ui/map/'], ['GET', '/editor/plugin-ui/_wge/api.mjs'], ['GET', '/api/plugin-ui'],
    // WebGenEngine's own updates (updates.md §9).
    ['GET', '/api/updates'], ['POST', '/api/updates/check'],
    // The lines outside a .htaccess's block, accepted (security-status.md §4.8).
    ['POST', '/api/security/htaccess/accept'],
    // The look that the published site refuses scripts (§3.2).
    ['POST', '/api/security/site-probe'],
    // The editions, listed and made (standalone-editions.md §3), and in brief to all signed in (edition-switcher.md §4).
    ['GET', '/api/editions'], ['POST', '/api/editions'], ['GET', '/api/editions/brief'],
    // A switch of editions, looked at first and made, and undone (standalone-editions.md §2).
    ['POST', '/api/editions/2027/switch/preview'], ['POST', '/api/editions/2027/switch'], ['POST', '/api/editions/undo-switch'],
    // An edition's settings, theme and data types, and taking one off (standalone-editions.md §2.3).
    ['GET', '/api/editions/2027/settings'], ['POST', '/api/editions/2027/theme'], ['POST', '/api/editions/2027/remove'], ['POST', '/api/editions/2027/visibility'], ['POST', '/api/editions/folders'],
    // An edition renamed (edition-rename.md §3.1).
    ['POST', '/api/editions/2027/rename'],
    // Links that show a draft without signing in (editor-ux.md §3.15): made and listed, and one opened.
    ['GET', '/api/pages/nopage/preview-links'], ['POST', '/api/pages/nopage/preview-links'], ['GET', '/preview/' . str_repeat('A', 43) . '/'],
    // The drafts not yet on the site, to publish together (editor-ux.md §3.17).
    ['GET', '/api/unpublished'],
    ['GET', '/api/year-check/2026'],
    // A page's draft read without making it, one's access keys, and the way in of AI agents (mcp.md §3):
    // here without access keys, so 404, never kept by a cache all the same.
    ['GET', '/api/pages/nopage/draft'], ['GET', '/api/account/access-keys'], ['POST', '/api/account/access-keys'], ['POST', '/api/account/access-keys/0123456789abcdef/delete'],
    ['POST', '/api/mcp'], ['GET', '/api/mcp'], ['DELETE', '/api/mcp'],
    // Someone's access keys, seen and deleted by an admin (mcp.md §3.2): 404 here, as one's own.
    ['GET', '/api/users/nobody/access-keys'], ['POST', '/api/users/nobody/access-keys/0123456789abcdef/delete'],
    // What one's AI agents ask one to change (mcp.md §5.2): 404 here, without them.
    ['GET', '/api/agent-proposals'], ['POST', '/api/agent-proposals/1/done'],
    // Last: it ends the sessions the rows before are asked with.
    ['POST', '/api/logout'],
];
$rows = [];
foreach ($samples as [$method, $target]) {
    $rows[] = array_search(Standalone::routeOf($method, $target), Standalone::ROUTES, true);
}
check(count(array_unique(array_filter($rows, 'is_int'))) === count(Standalone::ROUTES), 'the samples reach every row of the table: missing rows ' . json_encode(array_values(array_diff(array_keys(Standalone::ROUTES), $rows))));
$without = [];
$asked = 0;
$code = 0;
foreach ($samples as [$method, $target]) {
    foreach ([null, 'writer', 'editor', 'admin'] as $role) {
        // The form's way takes a plain form (no JSON, no cookie); the rest as the editor sends them.
        $more = str_starts_with($target, '/api/forms/') ? ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'http://127.0.0.1:8770'] : [];
        [$status, , $headers] = $as($role, $method, $target, $method === 'POST' ? [] : null, $more);
        $asked++;
        // The editor's code alone (EditorFiles: the same for everyone, never a page, the theme or a
        // plugin's screen) is kept and asked again with its ETag (standalone.md §7.2); all else no-store.
        $isCode = $status === 200 && \WebGenEngine\Server\EditorFiles::wayOf($method, $target, false) !== null;
        $code += $isCode ? 1 : 0;
        if (($headers['Cache-Control'] ?? null) !== ($isCode ? 'no-cache, private' : 'no-store, private') || isset($headers['ETag']) !== $isCode) {
            $without[] = "{$method} {$target} as " . ($role ?? 'nobody') . " ({$status})";
        }
    }
}
check($code === 4, "the editor's code among the rows (/source/schema.json, by each of four): {$code}");
foreach ([['GET', '/api/nothing'], ['HEAD', '/editor/'], ['GET', '/editor/../server/Api.php'], ['GET', '/editor/nope.html'], ['GET', '/api/pages?x=1'], ['DELETE', '/api/pages/live']] as [$method, $target]) {
    [$status, , $headers] = $as('admin', $method, $target);
    $asked++;
    if (($headers['Cache-Control'] ?? null) !== 'no-store, private') {
        $without[] = "{$method} {$target} ({$status})";
    }
}
[$status, $headers] = $gate->handle('GET', '/api/ping', '', ['host' => 'evil.example']);
[$status2, $headers2] = $gate->handle('POST', '/api/pages', '{}', ['host' => '127.0.0.1:8770']);
$asked += 2;
check($without === [] && ($headers['Cache-Control'] ?? null) === 'no-store, private' && ($headers2['Cache-Control'] ?? null) === 'no-store, private', "every one of {$asked} answers (each row by four, the ways not in the table, a wrong Host, no CSRF header) is never kept by a cache, but the editor's code, kept and asked again: missing " . json_encode($without));

// ------------------------------------------------- part 6: the entry (php -S and --cron)

// A kit with the whole program copied (the entry runs from it), and its list.
[$kitHome, $kitPublic, $kitData] = makeKit("{$tmp}/entry", $packages, $indexPhp, $settingsPhp);
copyTree($packages, "{$kitHome}/packages");
mkdir("{$tmp}/entry/site", 0775, true);
// WebGenEngine's own updates off (updates.md §6): with the release keys in Updates::KEYS, cron's run
// would ask GitHub for the latest release, and what it finds (none, or one published since) would
// change what this part reads. The updates' own tests are test-update.php's, offline.
file_put_contents("{$kitHome}/settings.php", "<?php\nreturn ['editorUrl' => 'http://127.0.0.1:8925/', 'siteUrl' => 'http://127.0.0.1:8926/', 'siteDir' => " . var_export("{$tmp}/entry/site", true) . ", 'secondFactor' => 'optional', 'autoUpdate' => 'off'];\n");
file_put_contents("{$kitHome}/checksums.json", Integrity::listJson(Integrity::listFor($kitHome, $kitPublic)));
$run = static function (array $args, array $env = [], string $cwd = '/'): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env + ['PATH' => (string) getenv('PATH')]);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$kdb = new PDO('sqlite:' . $kitData . '/wge.sqlite');
$report = json_decode((string) $kdb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && $out === '' && $err === '' && ($report['integrity'] ?? null) === ['findings' => 0] && is_file("{$kitData}/integrity.json"), "index.php --cron checks the files once a day, quietly, into its record ({$code} {$out}{$err}): " . json_encode($report));
put("{$kitHome}/packages/server/dropped.php", '<?php');
// The entry runs on the real clock, which a virtual machine's time sync may step back a little
// between the two runs (about 0.6 s every half minute under WSL2's Docker; 1 run in 120 failed so):
// a last check dated after now is rightly taken as none (part 7's 8), and checked again. Dated a
// minute back, the check is still under a day old, whatever such a step.
$kState = json_decode((string) file_get_contents("{$kitData}/integrity.json"), true);
$kState['at'] -= 60_000;
file_put_contents("{$kitData}/integrity.json", json_encode($kState, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$report = json_decode((string) $kdb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && $out === '' && $err === '' && !isset($report['integrity']), "not again the same day ({$code} {$out}{$err}): " . json_encode($report));
unlink("{$kitData}/integrity.json");
// An admin with an address confirmed (§13): cron's run tells them of the file found. Whether this
// server can hand it over (sendmail) is the host's: what it answered is in cron's record only.
$kdb->exec((string) Schema::TABLES['users'][0]);
$kdb->exec((string) Schema::TABLES['user_mail'][0]);
$kdb->exec("INSERT INTO users (name, password_hash, role, disabled, created_at, password_at) VALUES ('boss', 'x', 'admin', 0, 1, 1)");
$kdb->exec("INSERT INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES ('boss', 'boss@example.com', 1, 1, 1, 1)");
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$report = json_decode((string) $kdb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && $out === '' && $err === '' && ($report['integrity'] ?? null) === ['findings' => 1] && !isset($report['errors']), 'a file found: counted in the record, nothing printed, not an error (cron says nothing unless it fails)');
// Whether it was handed over (told) is the host's (sendmail here or not): the state only.
$turns = $kdb->query('SELECT topic, bad FROM security_notices ORDER BY topic')->fetchAll(PDO::FETCH_NUM);
$tried = $kdb->query("SELECT user, error FROM mail_notices WHERE kind = 'security'")->fetchAll(PDO::FETCH_NUM);
check(array_map(static fn (array $r): string => implode(':', $r), $turns) === ['checks:0', 'cron:0', 'files:1'] && array_column($tried, 0) === ['boss'] && array_keys($report['securityNotices'] ?? []) === ['files'], 'cron\'s run told the admin of the file found (cron itself running, and the check completed: kept as good, §13.1), and its record says so: ' . json_encode([$turns, $tried, $report['securityNotices'] ?? null]));
// The record of the turns broken: cron's output stays empty, its exit 0, what stopped it in its record.
$kdb->exec('ALTER TABLE security_notices RENAME TO security_notices_kept');
$kdb->exec('CREATE VIEW security_notices AS SELECT 1 AS topic');
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$report = json_decode((string) $kdb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && $out === '' && $err === '' && is_string($report['securityNotices']['error'] ?? null) && !isset($report['errors']), "the turns' record broken: nothing printed, exit 0, what stopped it in the record ({$code} {$out}{$err}): " . json_encode($report['securityNotices'] ?? null));
$kdb->exec('DROP VIEW security_notices');
$kdb->exec('ALTER TABLE security_notices_kept RENAME TO security_notices');
// §13.1: the last check three days old, and the day's check does not end (a listed file made huge:
// sparse, 16 GB); the run killed on its way, as a host would: its try is left marked. The next run
// does not check again within the hour, and so goes on to its end and tells the admin (the e-mail,
// Security::tell, comes after the check). The list as made before the files' sizes (a list with them
// tells a file of another size without reading it: part 16), so that the check reads it through.
$kitListText = (string) file_get_contents("{$kitHome}/checksums.json");
file_put_contents("{$kitHome}/checksums.json", Integrity::listJson(array_diff_key(json_decode($kitListText, true), ['sizes' => 1])));
$bigFile = "{$kitHome}/packages/editor/security-core.mjs";
$bigKept = (string) file_get_contents($bigFile);
$big = fopen($bigFile, 'c');
ftruncate($big, 16_000_000_000);
fclose($big);
$kState = json_decode((string) file_get_contents("{$kitData}/integrity.json"), true);
$kState['at'] = (int) floor(microtime(true) * 1000) - 3 * 86_400_000;
file_put_contents("{$kitData}/integrity.json", json_encode($kState, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
$killed = proc_open([PHP_BINARY, "{$kitPublic}/index.php", '--cron'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', ['PATH' => (string) getenv('PATH')]);
fclose($pipes[0]);
// Killed once the check has begun (its try marked), whatever this machine's speed.
for ($i = 0; $i < 600 && !is_file("{$kitData}/" . Integrity::TRIES_FILE); $i++) {
    usleep(50_000);
}
usleep(300_000);
proc_terminate($killed, 9);
proc_close($killed);
$kTries = json_decode((string) @file_get_contents("{$kitData}/" . Integrity::TRIES_FILE), true);
$row = $kdb->query('SELECT finished_at FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetch(PDO::FETCH_NUM);
$kAt = json_decode((string) file_get_contents("{$kitData}/integrity.json"), true)['at'] ?? null;
check(is_int($kTries['since'] ?? null) && ($kTries['last'] ?? null) === $kTries['since'] && $row[0] === null && $kAt === $kState['at'], 'cron killed during the check: its try marked, the run unfinished, the last result as it was: ' . json_encode([$kTries, $row, $kAt]));
$began = microtime(true);
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$row = $kdb->query('SELECT finished_at, report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetch(PDO::FETCH_NUM);
$report = json_decode((string) $row[1], true);
$kAfter = json_decode((string) @file_get_contents("{$kitData}/" . Integrity::TRIES_FILE), true);
$turns = $kdb->query("SELECT bad FROM security_notices WHERE topic = 'checks'")->fetchColumn();
check($code === 0 && $out === '' && $err === '' && $row[0] !== null && !isset($report['integrity']) && $kAfter === $kTries && microtime(true) - $began < 60, 'the next run: no check within the hour, so it ends: ' . json_encode([$code, $out, $err, $report]));
check((int) $turns === 1 && array_key_exists('checks', $report['securityNotices'] ?? []), 'and tells the admin the checks have not completed (cron running, the last check three days old): ' . json_encode([$turns, $report['securityNotices'] ?? null]));
file_put_contents($bigFile, $bigKept);
file_put_contents("{$kitHome}/checksums.json", $kitListText);
unlink("{$kitData}/" . Integrity::TRIES_FILE);
// The entry by the environment (php -S): no WebGenEngine folder, no list, nothing of it in the record nor the data folder.
$envData = "{$tmp}/env-data";
[$code, $out, $err] = $run(["{$packages}/server/standalone-entry.php", '--cron'], ['WGE_DATA' => $envData]);
$edb = new PDO('sqlite:' . $envData . '/wge.sqlite');
$report = json_decode((string) $edb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && !isset($report['integrity']) && !is_file("{$envData}/integrity.json") && !is_dir("{$envData}/quarantine"), "without a WebGenEngine folder: nothing checked nor written ({$code} {$err}) " . json_encode($report));

/** A request to PHP's built-in server: [status, headers by lower-case name]. */
function fetchFrom(string $url): array
{
    $out = @file_get_contents($url, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10, 'follow_location' => 0]]));
    $status = 0;
    $headers = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = array_map('trim', explode(':', $line, 2));
            $headers[strtolower($name)] = $value;
        }
    }
    return [$status, $headers, (string) $out];
}

/** PHP's built-in server on $port with $router, until $stop() (and the answer of $ask once it is up). */
function serve(int $port, string $router, array $env): \Closure
{
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-S', "127.0.0.1:{$port}", $router], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname($router), $env + ['PATH' => (string) getenv('PATH')]);
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(100_000);
    }
    return static function () use ($proc): void {
        proc_terminate($proc);
        proc_close($proc);
    };
}
// Something the entry does not catch (here a data folder that is a file, so no database opens): the
// answer is PHP's own 500, and still never kept by a cache (requirements R6).
file_put_contents("{$tmp}/not-a-folder", 'x');
$stop = serve(8925, "{$packages}/server/standalone-entry.php", ['WGE_DATA' => "{$tmp}/not-a-folder", 'WGE_ORIGIN' => 'http://127.0.0.1:8925']);
[$status, $headers] = fetchFrom('http://127.0.0.1:8925/api/ping');
$stop();
check($status === 500 && ($headers['cache-control'] ?? null) === 'no-store, private', 'an error the entry does not catch: 500, never kept by a cache (' . $status . ' ' . ($headers['cache-control'] ?? 'none') . ')');
// The kit's index.php in front (as Apache runs it): its answers too, before signing in and after.
$stop = serve(8925, "{$kitPublic}/index.php", []);
[$status, $headers, $body] = fetchFrom('http://127.0.0.1:8925/api/ping');
[$status2, $headers2] = fetchFrom('http://127.0.0.1:8925/api/security');
[$status3, $headers3] = fetchFrom('http://127.0.0.1:8925/editor/');
$stop();
check($status === 401 && $status2 === 401 && $status3 === 200 && ($headers['cache-control'] ?? null) === 'no-store, private' && ($headers2['cache-control'] ?? null) === 'no-store, private' && ($headers3['cache-control'] ?? null) === 'no-store, private', "through the kit's index.php: ping, the security status and the editor, never kept by a cache ({$status} {$status2} {$status3})");
// Where cron has never run, an admin's request through the kit's index.php writes the published pages
// again after a new version (here the pages last noted as another version's), as cron would
// (site.md §3.3): the entry gives the screens' Api the version running.
$kdb->exec('DELETE FROM cron_runs');
file_put_contents("{$kitData}/rewrite.json", json_encode(['v' => 1, 'writtenBy' => '0.0.1', 'queue' => null]) . "\n");
$proc = proc_open([PHP_BINARY, "{$kitPublic}/index.php", '--add-admin', 'admin'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', ['PATH' => (string) getenv('PATH')]);
fwrite($pipes[0], "admin-password-1\n");
fclose($pipes[0]);
stream_get_contents($pipes[1]);
stream_get_contents($pipes[2]);
$added = proc_close($proc);
$stop = serve(8925, "{$kitPublic}/index.php", []);
@file_get_contents('http://127.0.0.1:8925/api/login', false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'timeout' => 10,
    'header' => "Content-Type: application/json\r\nX-WGE-Request: 1\r\nOrigin: http://127.0.0.1:8925\r\nSec-Fetch-Site: same-origin\r\n", 'content' => json_encode(['name' => 'admin', 'password' => 'admin-password-1'])]]));
$cookie = '';
foreach ($http_response_header ?? [] as $line) {
    if (preg_match('/^Set-Cookie:\s*([^=;\s]*session[^=;\s]*=[^;]+)/i', $line, $m) === 1) {
        $cookie = $m[1];
    }
}
$pinged = @file_get_contents('http://127.0.0.1:8925/api/ping', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10, 'header' => "Cookie: {$cookie}\r\n"]]));
// The summary through the entry (§4.5.1, #385; the review of #385/#386, low 3): the entry gives Security its
// outbox, so that with no check kept the summary answers at once with "checking", and checks once the answer
// is out; the next summary counts what it found (the script dropped there).
@unlink("{$kitData}/integrity.json");
@unlink("{$kitData}/" . Integrity::TRIES_FILE);
$summaryOf = static fn (): ?array => json_decode((string) @file_get_contents('http://127.0.0.1:8925/api/security/summary', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30, 'header' => "Cookie: {$cookie}\r\n"]])), true);
$kSummary = $summaryOf();
$kSummary2 = null;
for ($i = 0; $i < 50 && !is_file("{$kitData}/integrity.json"); $i++) {
    usleep(100_000);
}
$kSummary2 = $summaryOf();
$kKept = json_decode((string) @file_get_contents("{$kitData}/integrity.json"), true);
$stop();
check(($kSummary['checking'] ?? null) === true && is_array($kSummary2) && !isset($kSummary2['checking']) && ($kSummary2['alerts'] ?? 0) > ($kSummary['alerts'] ?? 0) && ($kKept['by'] ?? null) === 'summary'
    && in_array('packages/server/dropped.php', array_column($kKept['findings'] ?? [], 'path'), true),
    'through the entry: the summary answers "checking" at once, checks after its answer, and the next one counts the script found: ' . json_encode([$kSummary, $kSummary2, $kKept['by'] ?? null]));
$noted = json_decode((string) @file_get_contents("{$kitData}/rewrite.json"), true);
check($added === 0 && $cookie !== '' && (json_decode((string) $pinged, true)['ok'] ?? null) === true && is_string($noted['writtenBy'] ?? null) && $noted['writtenBy'] !== '0.0.1'
    && preg_match('/^\d+\.\d+\.\d+$/D', $noted['writtenBy']) === 1 && array_key_exists('queue', $noted) && $noted['queue'] === null,
    'where cron never ran, an admin\'s request through the kit\'s index.php writes the pages again for the version running: ' . json_encode([$added, $cookie !== '', $noted]));
removeTree("{$kitHome}/packages/server/dropped.php");

// ------------------------------------------------- part 7: the security review of 2026-12-10 (§4.6)

// Each case on the code before the review failed (throwing, dying, hanging, or finding nothing): what
// throws is caught here as a failure, and what dies or hangs runs in a child process with a limit of
// memory and time. What depends on file permissions runs as an unprivileged user (root reads anything).
$try = static function (string $what, \Closure $run): mixed {
    try {
        return $run();
    } catch (\Throwable $e) {
        check(false, "{$what}: threw " . $e::class . ': ' . $e->getMessage());
        return null;
    }
};
$fresh = static fn (string $name): array => makeKit("{$tmp}/review/{$name}", $packages, $indexPhp, $settingsPhp);
file_put_contents("{$tmp}/child.php", <<<'PHP'
<?php
// A check in a process of its own (test-security.php part 7): args: server folder, home, public ("-"),
// data, site ("-"), and what to do: "check", "quarantine=<path>", "site", or "lines" (part 9: the
// check and the site's lines outside the block, with a database of its own in the data folder).
declare(strict_types=1);
[, $server, $home, $public, $data, $site, $do] = $argv;
foreach (['Htaccess', 'Integrity', 'Accounts', 'Cron', 'Backups', 'Security'] as $class) {
    require "{$server}/{$class}.php";
}
use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\Security;
$in = new Integrity($home, $public === '-' ? null : $public, $data, $site === '-' ? null : $site);
$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
if ($do === 'lines') {
    $db = new PDO('sqlite:' . $data . '/lines.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $in = new Integrity($home, $public, $data, $site, null, db: $db);
    $c = $in->check('child');
    $s = $in->outsideChange('site');
    $keys = array_flip(['many', 'lineCount', 'acceptedLineCount', 'addedCount']);
    $public = array_values(array_filter($c['findings'], static fn (array $f): bool => $f['kind'] === 'outside-changed'))[0]['lines'] ?? null;
    echo json_encode(['public' => $public === null ? null : array_intersect_key($public, $keys), 'site' => $s === null ? null : array_intersect_key($s, $keys), 'peak' => memory_get_peak_usage()], $flags), "\n";
} elseif (str_starts_with($do, 'basedir=')) {
    // part 12: the check under open_basedir (the folders named, the server's own and the kit's).
    $db = new PDO('sqlite:' . $data . '/basedir.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $in = new Integrity($home, $public, $data, $site === '-' ? null : $site, null, db: $db);
    ini_set('open_basedir', substr($do, 8));
    $c = $in->check('child');
    echo json_encode(array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . $f['kind'], $c['findings'] ?? []), $flags), "\n";
} elseif ($do === 'check') {
    $c = $in->check('child');
    echo json_encode(array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . $f['kind'] . (isset($f['what']) ? ':' . $f['what'] : ''), $c['findings'] ?? []), $flags), "\n";
} elseif ($do === 'stopped') {
    // part 15: a check ended on its way with nothing after it run, as a time-out or a kill ends it.
    $in = new Integrity($home, $public === '-' ? null : $public, $data, $site === '-' ? null : $site, signed: static function (): never {
        exit(9);
    });
    $in->check('child');
} elseif ($do === 'summary-after') {
    // part 19: the summary with the entry's outbox (its work run after it), and the next summary.
    require "{$server}/Outbox.php";
    $db = new PDO('sqlite::memory:');
    $out = new WebGenEngine\Server\Outbox();
    $s = new Security(new WebGenEngine\Server\Accounts($db), new WebGenEngine\Server\Cron($db, $data), new WebGenEngine\Server\Backups($db, $data, $data . '/site'), $in, [], null, null, Security::CHECK_LIMIT_MS, $out);
    $first = $s->summary();
    $queued = $out->count();
    $out->run();
    echo json_encode(['first' => $first, 'queued' => $queued, 'next' => $s->summary(), 'tries' => is_file($data . '/' . Integrity::TRIES_FILE)], $flags), "\n";
} elseif ($do === 'summary-unkept') {
    // part 19: cron runs; the summary an hour after the check kept, its work after it, and the next one 11 minutes on.
    require "{$server}/Outbox.php";
    $clock = json_decode((string) file_get_contents($data . '/' . Integrity::STATE_FILE), true)['at'] + 60_000;
    $now = static function () use (&$clock): int {
        return $clock;
    };
    $in = new Integrity($home, $public, $data, null, $now);
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE cron_runs (started_at INTEGER NOT NULL, finished_at INTEGER, sapi TEXT NOT NULL, php TEXT NOT NULL, php_version TEXT NOT NULL, report TEXT NOT NULL)');
    $out = new WebGenEngine\Server\Outbox();
    $s = new Security(new WebGenEngine\Server\Accounts($db), new WebGenEngine\Server\Cron($db, $data, $now), new WebGenEngine\Server\Backups($db, $data, $data . '/site'), $in, [], $now, null, Security::CHECK_LIMIT_MS, $out);
    $said = [];
    foreach ([0, 60, 11] as $minutes) {
        $clock += $minutes * 60_000;
        $db->exec("INSERT INTO cron_runs VALUES ({$clock}, {$clock}, 'cli', 'php', '8.3', '{}')");
        $said[] = $s->summary();
        $out->run();
    }
    echo json_encode(['said' => $said, 'tries' => $in->tries() !== null, 'by' => $in->latest()['by'] ?? null], $flags), "\n";
} elseif (str_starts_with($do, 'quarantine=')) {
    $path = substr($do, 11);
    foreach ($in->check('child')['findings'] as $f) {
        if ($f['path'] === $path) {
            echo json_encode(@$in->quarantine($f['id'], 'child'), $flags), "\n";
        }
    }
} else {
    // The site's folder, read as the security status reads it (before the review: a private method).
    $site = $site === '-' ? '' : $site;
    if (method_exists(Security::class, 'siteState')) {
        $state = Security::siteState($site, 'auto', []);
    } else {
        $db = new PDO('sqlite::memory:');
        $s = new Security(new WebGenEngine\Server\Accounts($db), new WebGenEngine\Server\Cron($db, $data), new WebGenEngine\Server\Backups($db, $data, $site), $in, ['siteDir' => $site, 'siteHtaccess' => 'auto']);
        $state = (new ReflectionMethod(Security::class, 'siteScriptsItem'))->invoke($s);
    }
    echo json_encode($state, $flags), "\n";
}
PHP);
/** The child's [exit code, what it printed (decoded), what it said on stderr]; as "nobody" when asked and run as root. */
$child = static function (array $kit, string $do = 'check', ?string $site = null, bool $unprivileged = false, int $seconds = 20, ?int $blocks = null) use ($tmp): array {
    $cmd = ['timeout', (string) $seconds, PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'display_errors=stderr', "{$tmp}/child.php", __DIR__, $kit[0], $kit[1] ?? '-', $kit[2], $site ?? '-', $do];
    if ($unprivileged && function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $cmd = ['su', '-s', '/bin/sh', 'nobody', '-c', implode(' ', array_map('escapeshellarg', $cmd))];
    }
    if ($blocks !== null) {
        // No file written past so many blocks (512 or 1024 bytes, by the shell): the write fails, as with the disk or the quota full.
        $cmd = ['/bin/sh', '-c', 'trap "" XFSZ; ulimit -f "$1"; shift; exec "$@"', 'sh', (string) $blocks, ...$cmd];
    }
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', ['PATH' => (string) getenv('PATH')]);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($p), json_decode(trim($out), true), trim($err)];
};
$readable = static function (string $dir): void {
    // So that "nobody" can read and write where the case needs it (the kits are root's here).
    exec('chmod -R a+rwX ' . escapeshellarg($dir));
};

// 1-A: a file name that is not UTF-8 (Shift_JIS 「メモ.txt」, and an attacker's "\xff.php"): the check
// goes on, the names are shown escaped and the files can be moved aside and back by their bytes.
[$h, $p, $d] = $fresh('names');
$named = new Integrity($h, $p, $d, null, $now);
put("{$h}/\x83\x81\x83\x82.txt", 'memo');
put("{$p}/\xff.php", '<?php echo 1;');
$checked = $try('1-A a name that is not UTF-8', static fn (): array => $named->check('screen'));
check(found($checked ?? []) === ['home:\x83\x81\x83\x82.txt:unknown:other', 'public:\xFF.php:unknown:script'], '1-A names that are not UTF-8 are found, shown with \xNN: ' . json_encode(found($checked ?? []), JSON_INVALID_UTF8_SUBSTITUTE));
$state = json_decode((string) @file_get_contents("{$d}/integrity.json"), true);
check(is_array($state) && in_array(bin2hex("\xff.php"), array_column($state['findings'] ?? [], 'pathHex'), true), '1-A the last result is kept, with the bytes of the name');
$moved = $try('1-A moving aside a file whose name is not UTF-8', static fn (): array => $named->quarantine((string) idOf($checked ?? [], 'public', '\xFF.php'), 'chief'));
check(($moved['ok'] ?? false) === true && !file_exists("{$p}/\xff.php"), '1-A it is moved aside by its id');
$back = $try('1-A putting it back', static fn (): array => $named->restore((string) ($moved['quarantined']['id'] ?? ''), 'chief'));
check(($back['ok'] ?? false) === true && is_file("{$p}/\xff.php"), '1-A and put back under its own bytes');
// Through the way in: the status and the summary answer (before: 500), the name in letters.
put("{$home}/\xfe-review.txt", 'x');
[, $h2] = $gate->handle('POST', '/api/login', json_encode(['name' => 'admin', 'password' => 'admin-password-1']), $json);
preg_match('/^wge-session=([^;]*)/', $h2['Set-Cookie'] ?? '', $m);
$cookies['admin'] = $m[1] ?? '';
[$status, $reply] = $try('1-A the status through the way in', static fn (): array => $as('admin', 'GET', '/api/security')) ?? [0, null];
[$status2, $reply2] = $try('1-A the summary through the way in', static fn (): array => $as('admin', 'GET', '/api/security/summary')) ?? [0, null];
check($status === 200 && is_array($reply) && str_contains(json_encode($reply), '\\\\xFE-review.txt') && $status2 === 200 && ($reply2['alerts'] ?? 0) >= 1, "1-A the status and the summary answer with such a name ({$status} {$status2})");
unlink("{$home}/\xfe-review.txt");
// A check that stops anyhow: the screen, the mark and cron still say something (the files item an
// alert that says so), and cron keeps the rest of its run. (Why it stopped goes to the error log.)
ini_set('error_log', "{$tmp}/error.log");
$stopping = new Integrity($h, $p, $d, null, $now);
(new ReflectionProperty(Integrity::class, 'now'))->setValue($stopping, static function (): int {
    throw new RuntimeException('the check stopped');
});
$sec = new Security($accounts, $cron, $backups, $stopping, $setup, $now);
$report = $try('1-A the status while the check stops', static fn (): array => $sec->report());
$filesItem = $report === null ? null : $item($report, 'files');
check(($filesItem['level'] ?? null) === 'alert' && ($filesItem['state'] ?? null) === 'error', '1-A the files item says the check could not be made, as an alert: ' . json_encode($filesItem));
$summary = $try('1-A the summary while the check stops', static fn (): array => $sec->summary());
check(($summary['alerts'] ?? 0) >= 1, '1-A the mark counts it');
$step = $try('1-A cron while the check stops', static fn (): array => $sec->cronStep());
check(($step['integrity']['error'] ?? null) === 'the check stopped' && !isset($step['errors']), '1-A cron records why, among what it did, not as an error it prints: ' . json_encode($step));
// The entry's --cron with such a name: quiet, exit 0, the count in its record (before: exit 1 every run, the record lost).
put("{$kitHome}/\x83\x81\x83\x82.txt", 'memo');
@unlink("{$kitData}/integrity.json");
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$report = json_decode((string) $kdb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && $out === '' && $err === '' && ($report['integrity'] ?? null) === ['findings' => 1] && !isset($report['errors']), "1-A index.php --cron with a name that is not UTF-8: quiet, the count in its record ({$code} {$out}{$err}) " . json_encode($report));
unlink("{$kitHome}/\x83\x81\x83\x82.txt");

// 1-S: files read without a limit (300 MB, empty): the check reads none of them through, and tells of them.
[$h, $p, $d] = $big = $fresh('big');
foreach (["{$d}/sub/.htaccess", "{$p}/sub/.user.ini", "{$h}/settings.php"] as $file) {
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }
    $f = fopen($file, 'w');
    ftruncate($f, 300 * 1024 * 1024);
    fclose($f);
}
[$code, $got, $err] = $child($big);
check($code === 0 && is_array($got) && array_diff(['data:sub/.htaccess:unknown:config', 'public:sub/.user.ini:unknown:config', 'home:settings.php:settings'], $got) === [], "1-S files of 300 MB, under 128 MB of memory: the check ends and tells of them ({$code}) " . json_encode($got) . ' ' . substr($err, 0, 160));
mkdir("{$tmp}/review/big-site", 0775, true);
$f = fopen("{$tmp}/review/big-site/.htaccess", 'w');
ftruncate($f, 300 * 1024 * 1024);
fclose($f);
[$code, $got, $err] = $child($big, 'site', "{$tmp}/review/big-site");
check($code === 0 && ($got['state'] ?? null) === 'changed' && ($got['level'] ?? null) === 'alert', "1-S the site's .htaccess of 300 MB: read no further than a .htaccess ever is, told of ({$code}) " . json_encode($got) . ' ' . substr($err, 0, 160));
removeTree("{$tmp}/review/big");
removeTree("{$tmp}/review/big-site");

// 1-H: a named pipe where a .user.ini or a .htaccess is looked for: never opened (it would wait forever).
if (function_exists('posix_mkfifo')) {
    [$h, $p, $d] = $pipes = $fresh('fifo');
    mkdir("{$p}/sub", 0775, true);
    mkdir("{$d}/sub", 0775, true);
    posix_mkfifo("{$p}/sub/.user.ini", 0644);
    posix_mkfifo("{$d}/sub/.htaccess", 0644);
    $t = microtime(true);
    [$code, $got] = $child($pipes, 'check', null, false, 10);
    check($code === 0 && microtime(true) - $t < 9 && is_array($got) && array_diff(['public:sub/.user.ini:special', 'data:sub/.htaccess:special'], $got) === [], sprintf('1-H named pipes are told of, never read (%d after %.1fs) %s', $code, microtime(true) - $t, json_encode($got)));
    removeTree("{$tmp}/review/fifo");
}

// 2: lines outside WebGenEngine's block of the editor's .htaccess that make another file run, or the
// block not apply; the site's own redirects are fine, a handler outside its block is not.
[$h, $p, $d] = $fresh('outside');
$out2 = new Integrity($h, $p, $d, null, $now);
$whats = static function (?array $checked): array {
    foreach ($checked['findings'] ?? [] as $f) {
        if ($f['kind'] === 'outside') {
            return array_column($f['detail'] ?? [], 'what');
        }
    }
    return [];
};
file_put_contents("{$p}/.htaccess", "RewriteEngine On\nRewriteRule ^logo\\.jpg$ - [L]\n" . Htaccess::editor() . "\n<Files \"logo.jpg\">\nSetHandler application/x-httpd-php\nRequire all granted\n</Files>\nphp_value auto_prepend_file /srv/site/logo.jpg\nOptions +ExecCGI\n");
$checked = $try('2 lines outside the block', static fn (): array => $out2->check('screen'));
check($whats($checked) === ['RewriteEngine', 'RewriteRule', 'SetHandler', '<Files> Require all granted', 'php_value', 'Options'], '2 handlers, rewriting, a <Files> that grants, PHP settings and CGI outside the block are told of: ' . json_encode($whats($checked)));
file_put_contents("{$p}/.htaccess", "<IfModule mod_nothing.c>\n" . Htaccess::editor() . "</IfModule>\n");
check($whats($try('2 the block in a section', static fn (): array => $out2->check('screen'))) === ['<IfModule>'], '2 the block inside a section that may not hold is told of');
file_put_contents("{$p}/.htaccess", Htaccess::editor() . "RewriteEngine Off\n");
check($whats($try('2 rewriting off after the block', static fn (): array => $out2->check('screen'))) === ['RewriteEngine'], '2 rewriting turned off after the block is told of');
file_put_contents("{$p}/.htaccess", "# the server's\nOptions -ExecCGI +FollowSymLinks\nHeader set X-A b\n" . Htaccess::editor());
check(($try('2 harmless lines', static fn (): array => $out2->check('screen'))['findings'] ?? null) === [], '2 harmless lines outside the block: nothing');
mkdir("{$tmp}/review/outside-site", 0775, true);
file_put_contents("{$tmp}/review/outside-site/.htaccess", "RewriteEngine On\nRewriteRule ^old$ /new [R=301,L]\n" . Htaccess::site());
[, $redirects] = $child([$h, $p, $d], 'site', "{$tmp}/review/outside-site");
file_put_contents("{$tmp}/review/outside-site/.htaccess", Htaccess::site() . "AddHandler application/x-httpd-php .jpg\n");
[, $handler] = $child([$h, $p, $d], 'site', "{$tmp}/review/outside-site");
check(($redirects['state'] ?? null) === 'ok' && ($handler['state'] ?? null) === 'outside' && ($handler['level'] ?? null) === 'alert' && array_column($handler['detail'] ?? [], 'what') === ['AddHandler'], "2 the site's redirects are its own; a handler outside its block is told of: " . json_encode([$redirects, $handler]));

// 3: the quarantine holds what WebGenEngine puts there, nothing else; its .htaccess is written again.
[$h, $p, $d] = $fresh('quarantine');
$q3 = new Integrity($h, $p, $d, null, $now);
mkdir("{$d}/quarantine/sub", 0775, true);
file_put_contents("{$d}/quarantine/.htaccess", "RewriteEngine Off\nRequire all granted\n");
foreach (['0123456789abcdef.bin', '0123456789abcdef.json', '.lock', '0123456789abcdef.json.wge-01234567', 'x.php', 'sub/y.txt'] as $name) {
    file_put_contents("{$d}/quarantine/{$name}", 'x');
}
$checked = $try('3 the quarantine', static fn (): array => $q3->check('screen'));
check(found($checked ?? []) === ['data:quarantine/.htaccess:changed', 'data:quarantine/sub/y.txt:unknown:quarantine', 'data:quarantine/x.php:unknown:quarantine'], '3 in the quarantine, a .htaccess that grants and files WebGenEngine did not put there are told of: ' . json_encode(found($checked ?? [])));
check(($try('3 moving aside', static fn (): array => $q3->quarantine((string) idOf($checked ?? [], 'data', 'quarantine/x.php'), 'chief'))['ok'] ?? false) === true && file_get_contents("{$d}/quarantine/.htaccess") === Htaccess::denyAll(), '3 a move writes its .htaccess again');

// 4: a folder that can be entered but not listed (0111): told of (Apache still serves what is in it).
[$h, $p, $d] = $dark = $fresh('unlisted');
mkdir("{$p}/x", 0755);
file_put_contents("{$p}/x/evil.php", '<?php');
mkdir("{$d}/y", 0755);
chmod("{$p}/x", 0111);
chmod("{$d}/y", 0111);
[$code, $got, $err] = $child($dark, 'check', null, true);
chmod("{$p}/x", 0755);
chmod("{$d}/y", 0755);
check($code === 0 && is_array($got) && array_diff(['public:x:unreadable', 'data:y:unreadable'], $got) === [], "4 folders that cannot be listed are told of ({$code}) " . json_encode($got) . ' ' . substr($err, 0, 160));

// 5: a .user.ini read as PHP reads it: a value in quotes that starts with a space, one past the end of
// what is read (9 MB of comments first), one that does not parse; none for one that adds nothing.
[$h, $p, $d] = $fresh('ini');
$q5 = new Integrity($h, $p, $d, null, $now);
$ini = static function (string $text) use ($p, $q5, $try): array {
    file_put_contents("{$p}/.user.ini", $text);
    return found($try('5 a .user.ini', static fn (): array => $q5->check('screen')) ?? []);
};
$config = ['public:.user.ini:unknown:config'];
check($ini("auto_prepend_file = \" x.png\"\n") === $config, '5 a value in quotes that starts with a space adds a file');
check($ini(str_repeat(';' . str_repeat('x', 98) . "\n", 92000) . "auto_prepend_file = x.png\n") === $config, '5 one past 9 MB of comments is told of (not read through: taken as one that adds)');
check($ini("AUTO_APPEND_FILE=y\n") === $config && $ini("a = {\n[x\n") === $config, '5 in capitals, and one that does not parse, are told of');
check($ini("memory_limit = 256M\nauto_prepend_file = \"\"\n") === [], '5 one that adds nothing: nothing');

// 6: a limit for each place, the most exposed first: what fills the WebGenEngine folder does not hide
// the public folder, the backups' pictures do not count, and a place not looked through is an alert.
[$h, $p, $d] = $fresh('budget');
for ($i = 0; $i < 30; $i++) {
    touch(sprintf('%s/._%05d', $h, $i));
    put(sprintf('%s/backups/media/%016x.jpg', $d, $i), 'p');
}
put("{$d}/backups/media/x.php", '<?php');
put("{$p}/sub/evil.php", '<?php');
$q6 = new Integrity($h, $p, $d, null, $now, lookAt: 10);
$checked = $try('6 limits', static fn (): array => $q6->check('screen'));
$got = found($checked ?? []);
check(in_array('public:sub/evil.php:unknown:script', $got, true) && in_array('data:backups/media/x.php:unknown:script', $got, true) && in_array('home::incomplete', $got, true) && !in_array('data::incomplete', $got, true), '6 the public folder and the backups\' pictures looked through though the WebGenEngine folder is full: ' . json_encode($got));
$level = $try('6 the level', static fn (): array => (new Security($accounts, $cron, $backups, $q6, $setup, $now))->report());
check(($level === null ? null : $item($level, 'files')['level']) === 'alert', '6 a place not looked through to its end is an alert');

// 7: the list and the last result both taken away, or the last result made empty: still told of.
[$h, $p, $d] = $fresh('gone');
$q7 = $try('7 with the database', static fn (): Integrity => new Integrity($h, $p, $d, null, $now, db: PageStore::openDatabase('sqlite::memory:')));
if ($q7 instanceof Integrity) {
    $q7->check('screen');
    $listText = (string) file_get_contents("{$h}/checksums.json");
    unlink("{$h}/checksums.json");
    unlink("{$d}/integrity.json");
    check(found($q7->check('screen')) === ['home:checksums.json:list-missing'], '7 both taken away: the database remembers a list was checked with');
    file_put_contents("{$h}/checksums.json", $listText);
}
$q7b = new Integrity($h, $p, $d, null, $now);
$q7b->check('screen');
unlink("{$h}/checksums.json");
file_put_contents("{$d}/integrity.json", '{}');
check(found($try('7 an empty last result', static fn (): array => $q7b->check('screen')) ?? []) === ['home:checksums.json:list-missing'], '7 a last result that does not read is taken as one checked with a list');

// 8: a last result dated after now is not taken (it would hold the next check off).
[$h, $p, $d] = $fresh('future');
$q8 = new Integrity($h, $p, $d, null, $now);
$q8->check('screen');
$st = json_decode((string) file_get_contents("{$d}/integrity.json"), true);
$st['at'] = $clock + 10 * 365 * 86_400_000;
file_put_contents("{$d}/integrity.json", json_encode($st));
put("{$p}/sub/evil.php", '<?php');
check(in_array('public:sub/evil.php:unknown:script', found($try('8 the summary', static fn (): array => $q8->recent(3_600_000, 'summary')) ?? []), true), '8 the summary checks again');
file_put_contents("{$d}/integrity.json", json_encode($st));
check(($try('8 cron', static fn (): array => (new Security($accounts, $cron, $backups, $q8, $setup, $now))->cronStep())['integrity']['findings'] ?? 0) === 1, '8 cron checks again');

// 9: a record written into the quarantine by hand (not signed by this server) is neither listed nor put back.
[$h, $p, $d] = $fresh('forged');
$q9 = $try('9 with the database', static fn (): Integrity => new Integrity($h, $p, $d, null, $now, db: PageStore::openDatabase('sqlite::memory:')));
if ($q9 instanceof Integrity) {
    $q9->check('screen');
    put("{$d}/quarantine/aaaaaaaaaaaaaaaa.bin", "auto_prepend_file = x.png\n");
    file_put_contents("{$d}/quarantine/aaaaaaaaaaaaaaaa.json", json_encode(['v' => 1, 'id' => 'aaaaaaaaaaaaaaaa', 'scope' => 'public', 'path' => '.user.ini', 'sha256' => hash('sha256', "auto_prepend_file = x.png\n"), 'bytes' => 26, 'at' => $clock, 'by' => 'admin']));
    check($q9->quarantined() === [] && $q9->restore('aaaaaaaaaaaaaaaa', 'admin') === ['ok' => false, 'reason' => 'no-quarantine'] && !file_exists("{$p}/.user.ini"), '9 a record written by hand is neither listed nor put back');
    put("{$p}/own.php", '<?php');
    $done = $q9->quarantine((string) idOf($q9->check('screen'), 'public', 'own.php'), 'chief');
    check(count($q9->quarantined()) === 1 && ($q9->restore((string) ($done['quarantined']['id'] ?? ''), 'chief')['ok'] ?? false) === true, '9 one moved aside here is listed and put back');
}

// 10: a stranger PHP cannot read is not moved aside (it could never be put back).
[$h, $p, $d] = $locked = $fresh('unreadable');
put("{$p}/sub/evil.php", '<?php');
$readable("{$tmp}/review/unreadable");
chmod("{$p}/sub/evil.php", 0);
[$code, $got, $err] = $child($locked, 'quarantine=sub/evil.php', null, true);
check(($got['reason'] ?? null) === 'unreadable' && file_exists("{$p}/sub/evil.php"), "10 a file that cannot be read is left where it is ({$code}) " . json_encode($got) . ' ' . substr($err, 0, 160));
chmod("{$p}/sub/evil.php", 0644);

// 12: a public folder that cannot be found is said so (not passed over in silence).
[$h, , $d] = $fresh('nopublic');
check(found($try('12 no public folder', static fn (): array => (new Integrity($h, null, $d, null, $now))->check('screen')) ?? []) === ['public::unchecked'], '12 a public folder not known: told of');

// Cron's runs that started long ago and never finished (each killed on its way): the cron item says so.
$db->exec("INSERT INTO cron_runs (started_at, finished_at, sapi, php, php_version, report) VALUES ({$clock} - 1200000, NULL, 'cli', 'php', '8.3', '{}'), ({$clock} - 60000, {$clock} - 59000, 'cli', 'php', '8.3', '{}')");
$cronItem = $try('cron runs stopped', static fn (): array => $item((new Security($accounts, $cron, $backups, null, $setup, $now, db: $db))->report(), 'cron'));
check(($cronItem['state'] ?? null) === 'stopping' && ($cronItem['level'] ?? null) === 'alert' && ($cronItem['stopped'] ?? null) === 1, 'a run that never finished is told of, though cron runs: ' . json_encode($cronItem));

// After the review's fixes (a second look): a second block of WebGenEngine's marks put after the real
// one, a directive cut over two lines with "\", the site's RewriteRule giving a handler; the site's own
// scripts with names that are not UTF-8 through the way in; and how many findings a place may have.
[$h, $p, $d] = $fresh('second');
$q2b = new Integrity($h, $p, $d, null, $now);
file_put_contents("{$p}/.htaccess", Htaccess::editor() . "# BEGIN WebGenEngine\n<Files \"logo.jpg\">\nSetHandler application/x-httpd-php\n</Files>\n# END WebGenEngine\n");
check($whats($try('2 a second block', static fn (): array => $q2b->check('screen'))) === ['SetHandler'], '2 lines in a second block of the marks, after the real one, are outside it: ' . json_encode($whats($q2b->check('screen'))));
file_put_contents("{$p}/.htaccess", Htaccess::editor() . "Set\\\nHandler application/x-httpd-php\n");
check($whats($try('2 a line cut with a backslash', static fn (): array => $q2b->check('screen'))) === ['SetHandler'], '2 a directive cut over two lines with a backslash is read as Apache reads it');
file_put_contents("{$tmp}/review/outside-site/.htaccess", Htaccess::site() . "RewriteEngine On\nRewriteRule \\.jpg$ - [H=application/x-httpd-php]\nRewriteRule ^old$ /new [R=301,L]\n");
[, $handler] = $child([$h, $p, $d], 'site', "{$tmp}/review/outside-site");
check(($handler['state'] ?? null) === 'outside' && array_column($handler['detail'] ?? [], 'what') === ['RewriteRule [H=]'], "2 the site's RewriteRule that gives a handler is told of (its redirects are not): " . json_encode($handler));
mkdir($siteDir, 0775, true);
put("{$siteDir}/\xff-form.php", '<?php');
[$status, $reply] = $try('1-A the site\'s script named in bytes through the way in', static fn (): array => $as('admin', 'GET', '/api/security')) ?? [0, null];
$siteItem = is_array($reply) ? $item($reply, 'site-scripts') : null;
check($status === 200 && ($siteItem['scripts'] ?? null) === ['\xFF-form.php'], "1-A the site's own script whose name is not UTF-8: the status answers, the name in letters ({$status}) " . json_encode($siteItem));
removeTree($siteDir);
[$h, $p, $d] = $fresh('many');
mkdir("{$d}/quarantine", 0775, true);
for ($i = 0; $i < 1500; $i++) {
    touch("{$d}/quarantine/stray-{$i}");
}
$manyFound = found($try('6 many findings', static fn (): array => (new Integrity($h, $p, $d, null, $now))->check('screen')) ?? []);
check(count($manyFound) === 1001 && in_array('data::incomplete', $manyFound, true), '6 a place gives a thousand findings at most, then says it was not looked through: ' . count($manyFound));

// ------------------------------------------------- part 8: the second review of 2026-12-10 (reading a .htaccess as Apache does)

// N1: Apache joins a line to the next only when its very last character is "\": after "\ " (a space
// after it) it does not, so the next line is a directive. "\\" it joins (a server of another kind
// may not). The check reads such lines both ways and tells of what either reading finds.
[$h, $p, $d] = $fresh('n1');
$n1 = new Integrity($h, $p, $d, null, $now);
$editorWith = static function (string $before, string $after = '') use ($p, $n1, $whats, $try): array {
    file_put_contents("{$p}/.htaccess", $before . Htaccess::editor() . $after);
    return $whats($try('N1 a .htaccess', static fn (): array => $n1->check('screen')));
};
check($editorWith("# server settings \\ \nRewriteEngine On\n# server settings \\ \nRewriteRule ^logo\\.jpg$ - [L]\n", "\n# PHP version \\ \nAddHandler application/x-httpd-php .jpg\n") === ['RewriteEngine', 'RewriteRule', 'AddHandler'], 'N1a lines after a comment ending in "\\ " (a space after the backslash) are directives: told of');
check($editorWith("# server settings \\\\\nRewriteEngine On\n", "\n# PHP version \\\\\nAddHandler application/x-httpd-php .jpg\n") === ['RewriteEngine', 'AddHandler'], 'N1b lines after a comment ending in "\\\\" (joined by Apache, maybe not by another server): told of');
check($editorWith("# server settings \\ \n<IfModule !mod_rewrite.c>\n", "</IfModule>\n") === ['<IfModule>'], 'N1c the block inside a section opened after a "\\ " line: told of');
check($editorWith("# a comment \\\nAddHandler application/x-httpd-php .jpg\n") === ['AddHandler'], 'N1 a line Apache joins to a comment above is told of all the same (read both ways)');
check($editorWith('', "Set\\\nHandler application/x-httpd-php\n") === ['SetHandler'], 'N1 a directive cut over two lines is still read joined');

// N2: the marks are WebGenEngine's only alone on their line: a directive before "# BEGIN WebGenEngine"
// on the same line is outside the block (Apache runs it), and the block is then not found.
[$h, $p, $d] = $fresh('n2');
$n2 = new Integrity($h, $p, $d, null, $now);
file_put_contents("{$p}/.htaccess", 'AddType application/x-httpd-php .jpg ' . Htaccess::editor());
$checked = $try('N2 a directive on the mark\'s line', static fn (): array => $n2->check('screen'));
check(in_array('public:.htaccess:changed', found($checked ?? []), true) && in_array('AddType', $whats($checked), true), 'N2 a directive before the mark on its line: the block is not WebGenEngine\'s, and the directive is told of: ' . json_encode([found($checked ?? []), $whats($checked)]));
check(Integrity::block('AddType application/x-httpd-php .jpg ' . Htaccess::editor()) === null && Integrity::block("# keep\n" . Htaccess::editor()) === rtrim(Htaccess::editor(), "\n"), 'N2 block(): the marks alone on their lines only');
$n2site = "{$tmp}/review/n2-site";
mkdir($n2site, 0775, true);
file_put_contents("{$n2site}/.htaccess", 'AddHandler application/x-httpd-php .jpg ' . Htaccess::site());
$state = $try('N2 the site', static fn (): array => Security::siteState($n2site, 'auto', []));
check(($state['level'] ?? null) === 'alert' && ($state['state'] ?? null) === 'changed', "N2 the site's .htaccess with a directive on the mark's line: changed: " . json_encode($state));
// A script put there too does not make it the site's own PHP (skipped, a notice): the block was here.
file_put_contents("{$n2site}/x.php", '<?php');
$state = $try('N2 the site with a script', static fn (): array => Security::siteState($n2site, 'auto', []));
check(($state['level'] ?? null) === 'alert' && ($state['state'] ?? null) === 'changed', "N2 the same with a script in the folder: changed all the same: " . json_encode($state));
Htaccess::ensureSite($n2site, 'auto');
$written = (string) file_get_contents("{$n2site}/.htaccess");
$state = $try('N2 the site written again', static fn (): array => Security::siteState($n2site, 'auto', []));
check(preg_match_all('/^# BEGIN WebGenEngine$/m', $written) === 1 && str_starts_with($written, 'AddHandler application/x-httpd-php .jpg # BEGIN WebGenEngine') && ($state['state'] ?? null) === 'outside' && in_array('AddHandler', array_column($state['detail'] ?? [], 'what'), true), 'N2 the next publish writes the block again, the script there or not, and the line before is told of: ' . json_encode($state));
unlink("{$n2site}/x.php");

// N3: a RewriteRule's flags in quotes, as Apache reads its arguments.
$siteWith = static function (string $after) use ($n2site, $try): ?array {
    file_put_contents("{$n2site}/.htaccess", Htaccess::site() . $after);
    return $try('a site .htaccess', static fn (): array => Security::siteState($n2site, 'auto', []));
};
foreach (["\"[H=application/x-httpd-php]\"", "'[H=application/x-httpd-php]'", '[handler=application/x-httpd-php]', '"[T=application/x-httpd-php]"'] as $flags) {
    $state = $siteWith("RewriteEngine On\nRewriteRule \\.jpg$ - {$flags}\n");
    check(($state['state'] ?? null) === 'outside', "N3 the site's RewriteRule with {$flags}: told of: " . json_encode($state));
}
check(($siteWith("RewriteEngine On\nRewriteRule ^old$ \"/new?type=1\" [R=301,L]\n")['state'] ?? null) === 'ok', "N3 the site's redirect is its own");

// N4: a section that grants with another Require than "all granted".
foreach (["<Files \"x.php\">\nRequire expr true\n</Files>\n", "<FilesMatch \"^x\\.php$\">\nRequire method GET POST\n</FilesMatch>\n", "<Files \"x.php\">\nRequire ip 0.0.0.0/0\n</Files>\n", "<Files \"x.php\">\n<RequireAny>\nRequire expr true\n</RequireAny>\n</Files>\n", "<If \"true\">\nRequire all granted\n</If>\n"] as $grant) {
    $state = $siteWith($grant);
    check(($state['state'] ?? null) === 'outside', 'N4 a section that grants (' . strtok(substr($grant, 0, strpos($grant, "\n</")), "\n") . '…): told of: ' . json_encode($state));
}
check(($siteWith("<Files \"x.php\">\nRequire all denied\n</Files>\n")['state'] ?? null) === 'ok', 'N4 a section that refuses: fine');
// The block refuses in <FilesMatch>, which Apache applies after the folder's own lines: a password
// for the folder (<Limit>, <IfModule> around it) does not win over it.
check(($siteWith("AuthType Basic\nAuthName \"members\"\nAuthUserFile /srv/.htpasswd\n<Limit GET POST>\nRequire valid-user\n</Limit>\n<IfModule mod_authz_core.c>\nRequire all granted\n</IfModule>\n")['state'] ?? null) === 'ok', "N4 the folder's own password and grants: fine");

// After the second review: a directive's name in quotes (Apache takes it as an argument) and a form
// feed before it (Apache skips it as a space) run a file all the same.
foreach (["\"AddHandler\" application/x-httpd-php .jpg\n" => 'AddHandler', "'AddHandler' application/x-httpd-php .jpg\n" => 'AddHandler', "\fAddHandler application/x-httpd-php .jpg\n" => 'AddHandler', "\"<Files\" \"x.php\">\nRequire all granted\n</Files>\n" => '<Files> Require all granted', "\"<FilesMatch\" \"^x\\.php$\">\n\"Require\" all granted\n\"</FilesMatch>\"\n" => '<FilesMatch> Require all granted'] as $line => $what) {
    $state = $siteWith($line);
    check(($state['state'] ?? null) === 'outside' && array_column($state['detail'] ?? [], 'what') === [$what], 'a name in quotes or after a form feed: told of: ' . json_encode($line) . ' ' . json_encode($state));
}
check($editorWith('', "\"RewriteEngine\" Off\n") === ['RewriteEngine'], "a name in quotes in the editor's folder: told of");
check(($siteWith("\f# a comment\n")['state'] ?? null) === 'ok', 'a comment after a form feed is a comment');

// N5: a stranger whose name has a backslash (a plain name where folders are split by "/") is moved aside and back.
if (DIRECTORY_SEPARATOR === '/') {
    [$h, $p, $d] = $fresh('backslash');
    $n5 = new Integrity($h, $p, $d, null, $now);
    put("{$p}/a\\b.php", '<?php');
    $moved = $try('N5 moving aside', static fn (): array => $n5->quarantine((string) idOf($n5->check('screen'), 'public', 'a\\b.php'), 'chief'));
    check(($moved['ok'] ?? false) === true && !file_exists("{$p}/a\\b.php"), 'N5 a name with a backslash is moved aside: ' . json_encode($moved['reason'] ?? null));
    $back = $try('N5 putting back', static fn (): array => $n5->restore((string) ($moved['quarantined']['id'] ?? ''), 'chief'));
    check(($back['ok'] ?? false) === true && is_file("{$p}/a\\b.php"), 'N5 and put back');
}

// ------------------------------------------------- part 9: the lines outside the block against those accepted (§4.8); CRLF; the installer's marks

// Each review found another way Apache reads a .htaccess otherwise than the directives' list does
// (§4.6, §4.7). Besides the list, the lines outside WebGenEngine's block are kept as the first check
// saw them (or as an admin accepted them), and any change is told of, whatever the list says. On the
// code before, every case here fails (what is not there throws, and is caught as a failure).
$crlf = static fn (string $text): string => str_replace("\n", "\r\n", $text);

// The lines outside the block are put right only as far as WebGenEngine's own writing of its block
// changes them (Htaccess::withBlock): writing it never makes them differ, wherever the block is, with
// CRLF or not, with or without a line end at the end.
foreach ([
    'an empty file' => ['', Htaccess::site()],
    'line ends only' => ["\n\r\n\n", Htaccess::site()],
    'the server\'s lines without a block, no line end at the end' => ["# the server's\nOptions -Indexes", Htaccess::site()],
    'the server\'s lines in CRLF without a block' => [$crlf("# the server's\nHeader set X-A b\n\n"), Htaccess::site()],
    'the block alone, written with another' => [Htaccess::site(), Htaccess::site('/404.html')],
    'lines before and after the block' => ["# before\n" . Htaccess::editor() . "# after\n", Htaccess::editor()],
    'the same in CRLF, blank lines after the block' => [$crlf("# before\n" . Htaccess::editor() . "\n\n# after\n"), Htaccess::editor()],
    'the block first' => [Htaccess::site() . "\n\nAddDefaultCharset UTF-8\n", Htaccess::site('/404.html')],
    'the block last in CRLF, no line end after it' => ["# before\r\n" . rtrim($crlf(Htaccess::site()), "\r\n"), Htaccess::site()],
    'blank lines around the block' => ["a\n\n\n" . Htaccess::site() . "\n\n\nb\n", Htaccess::site('/fest/404.html')],
    'a directive on the mark\'s line (no block)' => ['AddType text/plain .jpg ' . Htaccess::site(), Htaccess::site()],
] as $what => [$before, $block]) {
    $same = $try("9 the lines outside: {$what}", static fn (): bool => Integrity::outsideLines($before) === Integrity::outsideLines(Htaccess::withBlock($before, $block)));
    check($same === true, "9 writing the block keeps the lines outside it: {$what}");
}
// But the bytes of the lines are compared: a blank line between two of them, a space at a line's end.
$differ = $try('9 what is compared', static fn (): array => [
    Integrity::outsideLines("a\nb\n" . Htaccess::site()) === Integrity::outsideLines("a\n\nb\n" . Htaccess::site()),
    Integrity::outsideLines("a\n" . Htaccess::site()) === Integrity::outsideLines("a \n" . Htaccess::site()),
    Integrity::outsideLines("a\n" . Htaccess::site()) === Integrity::outsideLines(Htaccess::site() . "a\n"),
    Integrity::outsideLines("a\n" . Htaccess::site()) === Integrity::outsideLines($crlf("a\n" . Htaccess::site())),
]);
check($differ === [false, false, false, true], '9 a blank line between two lines, a space at a line\'s end, a line moved past the block are changes; CRLF is not: ' . json_encode($differ));

// A kit, a site's folder with a line of the server's own, and a database: the first check keeps the
// lines outside both blocks as they are. Both are compared by the check of the files (cron's too);
// each change is told of as a finding, its lines with where they are (security-status.md §4.8).
[$h, $p, $d] = $fresh('lines');
[$hL, $pL, $dL] = [$h, $p, $d];
$siteL = "{$tmp}/review/lines-site";
put("{$siteL}/.htaccess", "# the server's own\nOptions -Indexes\n");
put("{$siteL}/sub/a.txt", "a page's file\n");
Htaccess::ensureSite($siteL, true);
$lineDb = PageStore::openDatabase('sqlite::memory:');
$watch = new Integrity($h, $p, $d, $siteL, $now, db: $lineDb);
$secL = new Security($accounts, $cron, $backups, $watch, ['siteDir' => $siteL, 'siteHtaccess' => 'auto'] + $setup, $now);
$siteItemL = static fn (?Security $s = null): ?array => $try('9 the site\'s item', static fn (): ?array => $item(($s ?? $secL)->report(), 'site-scripts'));
$changeOf = static function (?array $checked, string $scope = 'public', string $kind = 'outside-changed'): ?array {
    foreach ($checked['findings'] ?? [] as $f) {
        if ($f['kind'] === $kind && $f['scope'] === $scope) {
            return $f;
        }
    }
    return null;
};
$watchCheck = static fn (?Integrity $in = null): ?array => $try('9 a check', static fn (): array => ($in ?? $watch)->check('screen'));
$siteLines = static fn (?Integrity $in = null): ?array => $changeOf($watchCheck($in), 'site')['lines'] ?? null;
$texts = static fn (?array $entries): array => array_column($entries ?? [], 'text');
$bodyOf = static fn (string $scope, ?array $lines): array => ['scope' => $scope, 'sha256' => (string) ($lines['sha256'] ?? ''), 'base' => (string) ($lines['base'] ?? '')];
$checked = $watchCheck();
$siteFirst = $siteItemL();
$keys = $lineDb->query("SELECT k FROM integrity_state WHERE k LIKE 'outside:%' ORDER BY k")->fetchAll(PDO::FETCH_COLUMN);
check(($checked['findings'] ?? null) === [] && $siteFirst === ['id' => 'site-scripts', 'mode' => 'auto', 'level' => 'ok', 'state' => 'ok'] && $keys === ['outside:public', 'outside:site'], '9 the first check takes the lines outside both blocks as they are, and finds nothing: ' . json_encode([found($checked ?? []), $siteFirst, $keys]));
$publicHt = (string) file_get_contents("{$p}/.htaccess");
$siteHt = (string) file_get_contents("{$siteL}/.htaccess");

// Lines the directives' list does not know (security-status.md §4.7, the weaknesses left): PHP's
// settings through the environment (PHP-FPM reads PHP_VALUE), suPHP's and FastCGI's own directives,
// mod_rewrite's E= flag. The list says nothing of them; the lines changed are told of, where they are.
file_put_contents("{$p}/.htaccess", $publicHt . "SetEnv PHP_VALUE \"auto_prepend_file=/srv/www/cms/logo.jpg\"\n");
$checked = $watchCheck();
$f = $changeOf($checked);
check(found($checked ?? []) === ['public:.htaccess:outside-changed'] && ($f['lines']['added'] ?? null) === [['side' => 'after', 'line' => substr_count($publicHt, "\n") + 1, 'text' => 'SetEnv PHP_VALUE "auto_prepend_file=/srv/www/cms/logo.jpg"']] && ($f['lines']['removed'] ?? null) === [] && ($f['lines']['acceptable'] ?? null) === true
    && ($f['lines']['accepted']['by'] ?? null) === '' && is_int($f['lines']['accepted']['at'] ?? null) && ($f['lines']['sha256'] ?? '') === hash('sha256', (string) $try('9 the lines', static fn (): string => Integrity::outsideText((string) file_get_contents("{$p}/.htaccess")))),
    '9 the editor\'s public folder: SetEnv PHP_VALUE outside the block, which the list does not know, is told of as a line added, with its line: ' . json_encode($f));
$files = $try('9 the files item', static fn (): array => $item($secL->report(), 'files'));
check(($files['level'] ?? null) === 'alert' && ($files['findings'][0]['kind'] ?? null) === 'outside-changed', '9 an alert, as a stranger .htaccess is (it changes what runs there)');
file_put_contents("{$siteL}/.htaccess", $siteHt . "RewriteEngine On\nRewriteRule \\.jpg$ - [E=PHP_VALUE:auto_prepend_file=x.jpg]\nsuPHP_ConfigPath /srv/www/site/img\nFcgidWrapper /usr/bin/php-cgi .jpg\n");
$si = $siteItemL();
$sl = $siteLines();
check(($si['state'] ?? null) === 'ok' && ($sl['addedCount'] ?? null) === 4 && ($texts($sl['added'] ?? null)[1] ?? null) === 'RewriteRule \\.jpg$ - [E=PHP_VALUE:auto_prepend_file=x.jpg]', '9 the site\'s folder: lines the list does not know leave its state "ok", and the check of the files tells of them: ' . json_encode([$si, $sl]));
$summary = $try('9 the summary', static fn (): array => $secL->summary());
check(($summary['alerts'] ?? 0) >= 1 && $changeOf($watchCheck(), 'site') !== null && $changeOf($watchCheck()) !== null, '9 the mark counts it: ' . json_encode($summary));

// The shapes of the second review's proofs (§4.7 N1-N4), put after the first check: the list knows
// them now, and the lines changed are told of besides, by their bytes.
foreach ([
    'N1 a comment ending in "\\ "' => ["# PHP version \\ \nAddHandler application/x-httpd-php .jpg\n", '', ['# PHP version \\ ', 'AddHandler application/x-httpd-php .jpg']],
    'N1 a name cut over two lines' => ["Add\\\nHandler application/x-httpd-php .jpg\n", '', ['Add\\', 'Handler application/x-httpd-php .jpg']],
    'a name in quotes, after a form feed' => ["\"AddHandler\" application/x-httpd-php .jpg\n\fSetHandler application/x-httpd-php\n", '', ['"AddHandler" application/x-httpd-php .jpg', '\x0CSetHandler application/x-httpd-php']],
] as $what => [$after, , $added]) {
    file_put_contents("{$p}/.htaccess", $publicHt . $after);
    $f = $changeOf($watchCheck());
    check($texts($f['lines']['added'] ?? null) === $added, "9 {$what} in the editor's folder: the lines added are told of: " . json_encode($f['lines'] ?? null));
}
file_put_contents("{$p}/.htaccess", 'AddType application/x-httpd-php .jpg ' . $publicHt);
$checked = $watchCheck();
$f = $changeOf($checked);
check(in_array('public:.htaccess:changed', found($checked ?? []), true) && ($texts($f['lines']['added'] ?? null)[0] ?? null) === 'AddType application/x-httpd-php .jpg # BEGIN WebGenEngine', '9 N2 a directive on the mark\'s line: the block is not found, and every line it held is told of as outside: ' . json_encode($f['lines']['added'] ?? null));
foreach ([
    'N3 flags in quotes' => "RewriteEngine On\nRewriteRule \\.jpg$ - \"[H=application/x-httpd-php]\"\n",
    'N4 Require expr true' => "<Files \"x.php\">\nRequire expr true\n</Files>\n",
] as $what => $after) {
    file_put_contents("{$siteL}/.htaccess", $siteHt . $after);
    $si = $siteItemL();
    $sl = $siteLines();
    check(($si['state'] ?? null) === 'outside' && $texts($sl['added'] ?? null) === explode("\n", rtrim($after, "\n")), "9 {$what} in the site's folder: the list's state, and the lines added: " . json_encode([$si, $sl]));
}

// What does not count: CRLF, line ends next to the block and at the ends. What does: the order of the
// lines (told as a line taken away from one place and added at another), a line taken away.
file_put_contents("{$p}/.htaccess", "\r\n" . $crlf($publicHt) . "\r\n\r\n");
file_put_contents("{$siteL}/.htaccess", $crlf("# the server's own\nOptions -Indexes\n\n\n") . Htaccess::site());
$checked = $watchCheck();
check($changeOf($checked) === null && $changeOf($checked, 'site') === null, '9 CRLF and line ends next to the block are no change: ' . json_encode(found($checked ?? [])));
file_put_contents("{$siteL}/.htaccess", "Options -Indexes\n# the server's own\n" . Htaccess::site());
$sl = $siteLines();
check(($sl['removed'] ?? null) === [['side' => 'before', 'line' => 1, 'text' => "# the server's own"]] && ($sl['added'] ?? null) === [['side' => 'before', 'line' => 2, 'text' => "# the server's own"]], '9 two lines swapped: one taken from its place and added at another, with where: ' . json_encode($sl));
file_put_contents("{$siteL}/.htaccess", "# the server's own\n" . Htaccess::site() . "Options -Indexes\n");
$sl = $siteLines();
check(($sl['removed'] ?? null) === [['side' => 'before', 'line' => 2, 'text' => 'Options -Indexes']] && ($sl['added'] ?? null) === [['side' => 'after', 'line' => 2 + substr_count(Htaccess::site(), "\n"), 'text' => 'Options -Indexes']], '9 a line moved past the block: taken away before it, added after it: ' . json_encode($sl));
file_put_contents("{$siteL}/.htaccess", "# the server's own\n" . Htaccess::site());
$sl = $siteLines();
check($texts($sl['removed'] ?? null) === ['Options -Indexes'] && ($sl['removedCount'] ?? null) === 1 && ($sl['added'] ?? null) === [], '9 a line taken away: told of: ' . json_encode($sl));
// Thirty-one long lines: all shown, whole (each under 1,000 letters), and so may be accepted; bytes
// that are not UTF-8 nor letters shown as \xNN.
file_put_contents("{$siteL}/.htaccess", $siteHt . implode("\n", array_map(static fn (int $i): string => "Header set X-{$i} " . str_repeat('v', 300), range(1, 30))) . "\nHeader set X-Name \xff\x01\n");
$sl = $siteLines();
check(count($sl['added'] ?? []) === 31 && ($sl['addedCount'] ?? null) === 31 && mb_strlen((string) ($sl['added'][0]['text'] ?? '')) === 315 && ($sl['acceptable'] ?? null) === true, '9 thirty-one lines added, each of 315 letters: all shown whole, to be accepted');
file_put_contents("{$siteL}/.htaccess", $siteHt . "Header set X-Name \xff\x01\n");
check($texts($siteLines()['added'] ?? null) === ['Header set X-Name \xFF\x01'] && json_encode($secL->report()) !== false, '9 a line\'s bytes that are not UTF-8 nor letters, shown as \xNN; the answer is JSON');

// WebGenEngine's own writing of the blocks is no change: the site's block written again on a publish
// (here with the page for addresses not found), the editor's in a CRLF .htaccess.
file_put_contents("{$siteL}/.htaccess", $siteHt);
file_put_contents("{$p}/.htaccess", $crlf("# the server's\n" . $publicHt));
$lineDb->exec("DELETE FROM integrity_state WHERE k LIKE 'outside:%'");
$watchCheck();
Htaccess::ensureSite($siteL, true, [], '/404.html');
Htaccess::write($p, Htaccess::editor());
$checked = $watchCheck();
$rewrote = [str_contains((string) file_get_contents("{$siteL}/.htaccess"), 'ErrorDocument 404 /404.html'), $changeOf($checked), $changeOf($checked, 'site')];
check($rewrote[0] && $rewrote[1] === null && $rewrote[2] === null, '9 the blocks written by WebGenEngine (the site\'s on a publish, the editor\'s in CRLF): no change: ' . json_encode($rewrote));
$siteHt = (string) file_get_contents("{$siteL}/.htaccess");

// Accepting: only the lines the admin was shown (the hash of the lines now and of those they were
// compared with), whoever accepted is kept; the list's own finding stays (§10 the 11).
file_put_contents("{$siteL}/.htaccess", $siteHt . "AddHandler application/x-httpd-php .jpg\n");
$sl = $siteLines();
$accept = static fn (array $body, ?Security $s = null): ?array => $try('9 accepting', static fn (): array => ($s ?? $secL)->handle('POST', '/api/security/htaccess/accept', (string) json_encode($body), 'chief'));
check(($accept(['scope' => 'elsewhere'] + $bodyOf('site', $sl))[0] ?? null) === 400 && ($accept(['scope' => 'site'])[0] ?? null) === 400 && ($accept(['sha256' => 'X' . substr((string) ($sl['sha256'] ?? ''), 1)] + $bodyOf('site', $sl))[0] ?? null) === 400 && ($accept(['base' => 'nope'] + $bodyOf('site', $sl))[0] ?? null) === 400, '9 accepting: a place that is not one, no hash, a hash that is not one: 400');
file_put_contents("{$siteL}/.htaccess", $siteHt . "AddHandler application/x-httpd-php .jpg\nAddHandler application/x-httpd-php .png\n");
[$status, $reply] = $accept($bodyOf('site', $sl)) ?? [0, []];
check($status === 409 && ($reply['reason'] ?? null) === 'stale' && ($siteLines()['addedCount'] ?? null) === 2, "9 lines changed again since they were shown are not accepted: 409 stale ({$status})");
$sl = $siteLines();
[$status, $reply] = $accept($bodyOf('site', $sl)) ?? [0, []];
$si = $siteItemL();
check($status === 200 && ($reply['accepted'] ?? null) === ['scope' => 'site', 'at' => $clock, 'by' => 'chief'] && ($si['state'] ?? null) === 'outside' && ($si['level'] ?? null) === 'alert' && $siteLines() === null, "9 accepted: the lines changed are no longer told of; the directives the list knows still are ({$status}) " . json_encode($si));
$clock += 60_000;
file_put_contents("{$siteL}/.htaccess", $siteHt . "AddHandler application/x-httpd-php .jpg\n");
$sl = $siteLines();
check(($sl['accepted'] ?? null) === ['at' => $clock - 60_000, 'by' => 'chief'] && $texts($sl['removed'] ?? null) === ['AddHandler application/x-httpd-php .png'], '9 a change after: told of against what chief accepted, and when');
file_put_contents("{$siteL}/.htaccess", $siteHt);
[$status] = $accept($bodyOf('site', $siteLines())) ?? [0];
check($status === 200 && $siteLines() === null, '9 and accepted again as it was');
// The editor's folder, the same.
file_put_contents("{$p}/.htaccess", $publicHt . "Header set X-Robots-Tag noindex\n");
$f = $changeOf($watchCheck());
[$status] = $accept($bodyOf('public', $f['lines'] ?? null)) ?? [0];
$kept = json_decode((string) file_get_contents("{$d}/integrity.json"), true);
check($status === 200 && ($kept['by'] ?? null) === 'accept' && ($kept['findings'] ?? null) === [], "9 the editor's folder: a line of the server's accepted, and checked again at once (the mark uses the last check for an hour) ({$status})");
check(($watchCheck()['findings'] ?? null) === [], '9 and nothing found after');

// Through the way in: admins only, after confirming who they are (§10.6), as moving a file aside.
$gate2 = new Standalone($gAccounts, $gApi, $gdb, $packages, $gSite, ['http://127.0.0.1:8770'], null, $now, security: $secL);
$cookies2 = [];
foreach (['admin', 'editor'] as $role) {
    [, $h2] = $gate2->handle('POST', '/api/login', json_encode(['name' => $role, 'password' => "{$role}-password-1"]), $json);
    preg_match('/^wge-session=([^;]*)/', $h2['Set-Cookie'] ?? '', $m);
    $cookies2[$role] = $m[1] ?? '';
}
$as2 = static function (string $role, string $target, array $body) use ($gate2, $json, &$cookies2): array {
    [$status, , $out] = $gate2->handle('POST', $target, (string) json_encode($body), $json + ['cookie' => 'wge-session=' . $cookies2[$role]]);
    return [$status, json_decode($out, true)];
};
file_put_contents("{$p}/.htaccess", $publicHt . "Header set X-Frame-Options DENY\n");
$f = $changeOf($watchCheck());
$body = $bodyOf('public', $f['lines'] ?? null);
[$s1, $r1] = $as2('editor', '/api/security/htaccess/accept', $body);
[$s2, $r2] = $as2('admin', '/api/security/htaccess/accept', $body);
[$s3] = $as2('admin', '/api/account/reauth', ['password' => 'admin-password-1']);
[$s4, $r4] = $as2('admin', '/api/security/htaccess/accept', $body);
check($s1 === 403 && ($r1['need'] ?? null) === 'admin' && $s2 === 403 && ($r2['reason'] ?? null) === 'reauth' && $s3 === 200 && $s4 === 200 && ($r4['accepted']['by'] ?? null) === 'admin' && $changeOf($watchCheck()) === null, "9 through the way in: an editor is refused, an admin is asked who they are first, then it is accepted under their name ({$s1} {$s2} {$s3} {$s4})");

// Kept lines that do not read: every line there now is told of (never taken again unseen).
$lineDb->exec("UPDATE integrity_state SET v = '{\"v\":1}' WHERE k = 'outside:public'");
$f = $changeOf($watchCheck());
check($texts($f['lines']['added'] ?? null) === ['Header set X-Frame-Options DENY'] && ($f['lines']['accepted'] ?? null) === ['at' => null, 'by' => null], '9 kept lines that do not read: the lines there now are told of until accepted: ' . json_encode($f['lines'] ?? null));
[$status] = $accept($bodyOf('public', $f['lines'] ?? null)) ?? [0];
check($status === 200 && $changeOf($watchCheck()) === null, '9 and accepted again');
// A .htaccess that cannot be read through (1 MB and more): the other checks tell of it; nothing more here.
file_put_contents("{$p}/.htaccess", $publicHt . str_repeat("# a comment that goes on and on\n", 40_000));
$checked = $watchCheck();
check(in_array('public:.htaccess:changed', found($checked ?? []), true) && $changeOf($checked) === null, '9 a .htaccess too big to read: changed (as before), and no lines told of: ' . json_encode(found($checked ?? [])));
file_put_contents("{$p}/.htaccess", $publicHt . "Header set X-Frame-Options DENY\n");
// Just under 1 MB of short lines (the most lines a .htaccess read through can have), in a process of
// 128 MB: kept, then every line changed: told of with how many lines, not line by line, and quickly.
[$h, $p2, $d2] = $big = $fresh('many-lines');
$siteMany = "{$tmp}/review/many-lines-site";
$short = static function (string $line, string $block): string {
    $room = 999_000 - strlen($block);
    return "a\n" . str_repeat($line . "\n", intdiv($room, strlen($line) + 1) - 2) . "b\n" . $block;
};
put("{$siteMany}/.htaccess", $short('#', Htaccess::site()));
file_put_contents("{$p2}/.htaccess", $short('', Htaccess::editor()));
[$code1, $got1, $err1] = $child($big, 'lines', $siteMany);
put("{$siteMany}/.htaccess", $short('x', Htaccess::site()));
file_put_contents("{$p2}/.htaccess", $short('#', Htaccess::editor()));
$t = microtime(true);
[$code2, $got2, $err2] = $child($big, 'lines', $siteMany);
$took = microtime(true) - $t;
check($code1 === 0 && ($got1['site'] ?? 'none') === [] && is_array($got1) && array_key_exists('public', $got1) && $got1['public'] === null && $code2 === 0 && ($got2['public']['many'] ?? null) === true && ($got2['public']['lineCount'] ?? 0) > 400_000 && ($got2['site']['many'] ?? null) === true && ($got2['site']['acceptedLineCount'] ?? 0) > 400_000 && $took < 10,
    sprintf('9 just under 1 MB of short lines, under 128 MB: kept, then told of by how many lines (%d %d, %.1fs, peak %.0f MB) %s %s', $code1, $code2, $took, ($got2['peak'] ?? 0) / 1e6, json_encode([$got1, $got2]), substr($err1 . $err2, 0, 200)));
removeTree("{$tmp}/review/many-lines");
removeTree($siteMany);
// The site's .htaccess kept out by the operator (siteHtaccess: false): theirs, not compared.
file_put_contents("{$siteL}/.htaccess", $siteHt . "AddDefaultCharset UTF-8\n");
$theirs = $try('9 siteHtaccess false', static fn (): Integrity => new Integrity($hL, $pL, $dL, $siteL, $now, db: $lineDb, siteCompared: false));
$off = $siteItemL(new Security($accounts, $cron, $backups, $watch, ['siteDir' => $siteL, 'siteHtaccess' => false] + $setup, $now));
$offFound = $theirs instanceof Integrity ? found($theirs->check('screen')) : null;
check($off === ['id' => 'site-scripts', 'mode' => 'never', 'level' => 'alert', 'state' => 'off'] && is_array($offFound) && !in_array('site:.htaccess:outside-changed', $offFound, true), '9 siteHtaccess false: the site\'s item as before, its lines not compared: ' . json_encode([$off, $offFound]));
file_put_contents("{$siteL}/.htaccess", $siteHt);
// Where there is no list (php -S, a kit made before the list): nothing compared, nothing kept, no table.
$bareDb = PageStore::openDatabase('sqlite::memory:');
mkdir("{$tmp}/bare2/data", 0775, true);
$bare2 = new Integrity("{$tmp}/bare2", null, "{$tmp}/bare2/data", $siteL, $now, db: $bareDb);
$secBare = new Security($accounts, $cron, $backups, $bare2, ['siteDir' => $siteL, 'siteHtaccess' => 'auto'] + $setup, $now);
file_put_contents("{$siteL}/.htaccess", $siteHt . "AddDefaultCharset UTF-8\n");
$siteBare = $siteItemL($secBare);
[$status] = $accept(['scope' => 'site', 'sha256' => str_repeat('0', 64), 'base' => str_repeat('0', 64)], $secBare) ?? [0];
$tables = $bareDb->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
check($bare2->check('screen') === ['state' => 'none'] && $try('9 no list', static fn (): ?array => $bare2->outsideChange('site')) === null && $siteBare === ['id' => 'site-scripts', 'mode' => 'auto', 'level' => 'ok', 'state' => 'ok'] && $status === 404 && !in_array('integrity_state', $tables, true) && treeOf("{$tmp}/bare2") === [], "9 without a list: nothing compared nor kept, no table made, accepting is 404 ({$status}) " . json_encode($tables));
file_put_contents("{$siteL}/.htaccess", $siteHt);

// CRLF (an FTP client's text mode): the block is found, written in place and read as with LF.
$crlfText = $crlf("# the server's\nOptions +FollowSymLinks\n" . Htaccess::editor() . "\n# after\n");
[$b, $e] = Htaccess::blockAt($crlfText);
check($b === strlen("# the server's\r\nOptions +FollowSymLinks\r\n") && substr($crlfText, (int) $b, (int) $e - (int) $b) === rtrim($crlf(Htaccess::editor()), "\r\n"), 'CRLF: blockAt finds the block from its first mark to its last');
$rewritten = Htaccess::withBlock($crlfText, Htaccess::editor());
check(preg_match_all('/^# BEGIN WebGenEngine\r?$/m', $rewritten) === 1 && preg_match_all('/^# END WebGenEngine\r?$/m', $rewritten) === 1 && str_starts_with($rewritten, "# the server's\r\nOptions +FollowSymLinks\r\n# BEGIN WebGenEngine\n") && str_ends_with($rewritten, "# after\r\n"), 'CRLF: withBlock writes the block in place of the one there, once, the lines around it kept: ' . json_encode($rewritten));
check(Integrity::block($crlfText) === rtrim(Htaccess::editor(), "\n") && Integrity::block($rewritten) === Integrity::block($crlfText) && Htaccess::withBlock($rewritten, Htaccess::editor()) === $rewritten, 'CRLF: the check reads the same block as with LF, before and after it is written; written again, nothing changes');
[$h, $p, $d] = $fresh('crlf');
file_put_contents("{$p}/.htaccess", $crlf(Htaccess::editor()));
$crlfCheck = new Integrity($h, $p, $d, null, $now);
check(($crlfCheck->check('screen')['findings'] ?? null) === [], 'CRLF: a kit whose editor .htaccess came in CRLF: nothing found');
file_put_contents("{$p}/.htaccess", $crlf("# the server's\n" . Htaccess::editor() . "AddHandler application/x-httpd-php .jpg\n"));
$f = $crlfCheck->check('screen')['findings'];
check(array_column($f, 'kind') === ['outside'] && ($f[0]['detail'] ?? null) === [['what' => 'AddHandler', 'line' => 2 + substr_count(Htaccess::editor(), "\n")]], 'CRLF: a directive after the block, by its line: ' . json_encode($f));
$crlfSite = "{$tmp}/review/crlf-site";
put("{$crlfSite}/.htaccess", $crlf("# the server's\n" . Htaccess::site() . "# after\n"));
$state1 = Security::siteState($crlfSite, 'auto', [])['state'];
$w1 = Htaccess::ensureSite($crlfSite, true)['state'];
$w2 = Htaccess::ensureSite($crlfSite, true)['state'];
$written = (string) file_get_contents("{$crlfSite}/.htaccess");
check($state1 === 'ok' && $w1 === 'written' && $w2 === 'kept' && Security::siteState($crlfSite, 'auto', [])['state'] === 'ok' && preg_match_all('/^# BEGIN WebGenEngine\r?$/m', $written) === 1 && str_starts_with($written, "# the server's\r\n"), "CRLF: the site's block in CRLF is WebGenEngine's; written again once (LF), then kept ({$state1} {$w1} {$w2})");

// The installer's test of whether WebGenEngine is set up (tools/installer.php, wgi_installed): the block
// as Htaccess::blockAt() finds it, by a copy of the rule (the installer runs on its own). Taken out
// of its source and given the same texts. (Where tools/ is not there, as in test-docker.sh, not compared.)
$installer = __DIR__ . '/../../tools/installer.php';
if (is_file($installer)) {
    $source = (string) file_get_contents($installer);
    $installed = preg_match('/^function wgi_installed\(\)\n\{\n.*?^\}$/ms', $source, $m) === 1 ? $m[0] : '';
    check(str_contains($installed, 'wgi_has_block(') && !str_contains($installed, 'strpos'), 'the installer: whether it is set up asks wgi_has_block(), not where the mark\'s words are');
    if (preg_match('/^function wgi_has_block\(\$text\)\n\{\n.*?^\}$/ms', $source, $m) === 1) {
        eval(str_replace('function wgi_has_block(', 'function wgi_has_block_as_written(', $m[0]));
        $differ = [];
        foreach ([
            Htaccess::editor(), $crlf(Htaccess::editor()), "# the server's\n" . Htaccess::editor() . "# after\n", rtrim(Htaccess::editor(), "\n"),
            'AddType application/x-httpd-php .jpg ' . Htaccess::editor(),
            "# BEGIN WebGenEngine\nRequire all denied\n", "# END WebGenEngine\n# BEGIN WebGenEngine\n",
            "# BEGIN WebGenEngine \n# END WebGenEngine\n", " # BEGIN WebGenEngine\n# END WebGenEngine\n", "# BEGIN WebGenEngine\n\t# END WebGenEngine\n",
            "# BEGIN WebGenEngine\r\r\n# END WebGenEngine\n", "# BEGIN WebGenEngine\r# END WebGenEngine\r",
            "x # BEGIN WebGenEngine\n# BEGIN WebGenEngine\n# END WebGenEngine\n", "# BEGIN WebGenEngine\n# END WebGenEngine x\n# END WebGenEngine\n",
            '', "# begin webgenengine\n# end webgenengine\n", "\xEF\xBB\xBF# BEGIN WebGenEngine\n# END WebGenEngine\n",
            "# BEGIN WebGenEngine\n# END WebGenEngine\r\r\n", "# BEGIN WebGenEngine\n# END WebGenEngine\r\r\nAddType x .jpg\n# END WebGenEngine\n", "# BEGIN WebGenEngine\r\r\r\n# END WebGenEngine\r\n",
        ] as $text) {
            // The installer, the writing of the block and the check: one answer (the review of 2026-12-11).
            $theirs = wgi_has_block_as_written($text);
            if ($theirs !== (Htaccess::blockAt($text)[0] !== null) || $theirs !== (Integrity::block($text) !== null)) {
                $differ[] = $text;
            }
        }
        check($differ === [], 'the installer\'s wgi_has_block(), Htaccess::blockAt() and Integrity::block() give the same answer for every text: differ for ' . json_encode($differ));
    } else {
        check(false, 'the installer has wgi_has_block()');
    }
} else {
    echo "note: tools/installer.php is not here; the installer's rule is not compared\n";
}

// ------------------------------------------------- part 10: the review of the lines outside the block (2026-12-11)

// R1 (high): where the block is, by one rule for every reader, on the bytes as they are: a mark with
// "\r\r\n" after it is none (Apache reads that line as a comment like any other). Before, block() made
// CRLF LF first (so "\r\r\n" was a mark) while the lines outside did not: a line between such an END
// and a second END was in no one's sight, and ran.
$inner = substr(Htaccess::site(), strlen(Htaccess::BEGIN) + 1, -strlen(Htaccess::END) - 1);
$ours = Integrity::block(Htaccess::site());
$astray = [];
foreach ([0, 1, 2, 3] as $rb) {
    foreach ([0, 1, 2, 3] as $re) {
        $t = "# the server's\n" . Htaccess::BEGIN . str_repeat("\r", $rb) . "\n" . $inner . Htaccess::END . str_repeat("\r", $re) . "\nRedirect 302 /index.html https://elsewhere.example/\n" . Htaccess::END . "\n";
        [$b, $e] = Htaccess::blockAt($t);
        $block = Integrity::block($t);
        $outside = (string) $try('R1 the lines outside', static fn (): string => implode("\n", Integrity::outsideLines($t)));
        $same = ($b === null) === ($block === null) && ($b === null || $block === str_replace("\r\n", "\n", substr($t, (int) $b, (int) $e - (int) $b)));
        $hidden = $block === $ours && !str_contains($outside, 'Redirect');
        $installer = !function_exists('wgi_has_block_as_written') || wgi_has_block_as_written($t) === ($b !== null);
        if (!$same || $hidden || !$installer) {
            $astray[] = "{$rb}/{$re}";
        }
    }
}
check($astray === [], 'R1 block() reads the block where blockAt() finds it, as the lines outside and the installer do, whatever "\r" follow the marks; a line between an END with "\r\r\n" and a second END is never out of sight: astray ' . json_encode($astray));
[$h1, $p1, $d1] = $fresh('r1');
$siteR1 = "{$tmp}/review/r1-site";
put("{$siteR1}/.htaccess", Htaccess::site());
$r1 = new Integrity($h1, $p1, $d1, $siteR1, $now, db: PageStore::openDatabase('sqlite::memory:'));
$r1->check('screen');
$hide = static fn (string $block, string $lines): string => rtrim($block, "\n") . "\r\r\n" . $lines . Htaccess::END . "\n";
put("{$siteR1}/.htaccess", $hide(Htaccess::site(), "Redirect 302 /index.html https://elsewhere.example/\nHeader always unset X-Content-Type-Options\n"));
file_put_contents("{$p1}/.htaccess", $hide(Htaccess::editor(), "Header always unset X-Frame-Options\n"));
$state = Security::siteState($siteR1, 'auto', []);
$found1 = found($r1->check('screen'));
check(($state['level'] ?? null) === 'alert' && ($state['state'] ?? null) === 'changed' && in_array('public:.htaccess:changed', $found1, true), 'R1 lines after an END mark with "\r\r\n" (Apache runs them): the site\'s block and the editor\'s are told of as changed: ' . json_encode([$state, $found1]));
// The site's block in CRLF with its page for addresses not found, written again keeping that page
// (--add-admin's way): the page stays (before, the CRLF block hid its ErrorDocument line).
put("{$tmp}/review/r1-404/.htaccess", $crlf(Htaccess::site('/404.html')));
Htaccess::ensureSite("{$tmp}/review/r1-404", true, [], false);
check(str_contains((string) file_get_contents("{$tmp}/review/r1-404/.htaccess"), "ErrorDocument 404 /404.html\n"), 'R1 a CRLF block written again keeping its page for addresses not found: the page stays');

// R2 (medium): only what is shown is accepted. Every line that changed is in the answer, whole, with
// where it is, or the change cannot be accepted from the screen (more than 100 lines, a line of more
// than 1,000 letters, too many lines to compare): the server refuses it, whatever the screen sends.
file_put_contents("{$siteL}/.htaccess", $siteHt . implode('', array_map(static fn (int $i): string => "# server panel setting {$i}\n", range(1, 100))) . "Redirect 302 /index.html https://elsewhere.example/\n");
$sl = $siteLines();
[$status, $reply] = $accept($bodyOf('site', $sl)) ?? [0, []];
check(($sl['acceptable'] ?? null) === false && ($sl['addedCount'] ?? null) === 101 && count($sl['added'] ?? []) <= 20 && $status === 409 && ($reply['reason'] ?? null) === 'not-shown', "R2 101 lines added (the 101st a Redirect): not all shown, so not accepted ({$status}) " . json_encode($reply));
file_put_contents("{$siteL}/.htaccess", $siteHt . 'Header set X-Long ' . str_repeat('v', 1000) . "\n");
$sl = $siteLines();
[$status] = $accept($bodyOf('site', $sl)) ?? [0];
check(($sl['acceptable'] ?? null) === false && $status === 409, "R2 a line of more than 1,000 letters: not accepted from the screen ({$status})");
file_put_contents("{$siteL}/.htaccess", $siteHt . "# a\n" . str_repeat("\n", 20_000) . "# b\nRedirect 302 /index.html https://elsewhere.example/\n");
$sl = $siteLines();
[$status] = $accept($bodyOf('site', $sl)) ?? [0];
check(($sl['many'] ?? null) === true && ($sl['acceptable'] ?? null) === false && $status === 409, "R2 20,000 blank lines and a Redirect: too many to compare, not accepted from the screen ({$status})");
file_put_contents("{$siteL}/.htaccess", $siteHt . "Header set X-A b\n");
$sl = $siteLines();
[$status, $reply] = $accept(['base' => str_repeat('0', 64)] + $bodyOf('site', $sl)) ?? [0, []];
[$status2] = $accept($bodyOf('site', $sl)) ?? [0];
check($status === 409 && ($reply['reason'] ?? null) === 'stale' && $status2 === 200, "R2 compared with other lines than those kept now (another admin accepted meanwhile): 409 stale; with those kept, accepted ({$status} {$status2})");
file_put_contents("{$siteL}/.htaccess", $siteHt);
$accept($bodyOf('site', $siteLines()));
// Letters that change how a line looks (right-to-left, zero width, line separators, C1 controls) are
// shown as \uXXXX, so that what is shown is what is there.
$fmt = $try('R2 shown', static fn (): string => Integrity::shown("a\u{202E}b\u{200B}c\u{2028}d\u{0085}e\u{2066}f\u{FEFF}g\x01"));
check($fmt === str_replace('|', '\\', 'a|u202Eb|u200Bc|u2028d|u0085e|u2066f|uFEFFg|x01'), 'R2 format characters shown as \\uXXXX (the backslash written as |): ' . json_encode($fmt));
// What the screen cannot show, the operator accepts from the command line (index.php --accept-htaccess).
// Cron's first check kept the site's lines too (the time before the first look is shorter).
$cronKept = $kdb->query("SELECT k FROM integrity_state WHERE k = 'outside:site'")->fetchColumn();
put("{$tmp}/entry/site/.htaccess", Htaccess::site() . "# a\n" . str_repeat("\n", 20_000) . "# b\nRedirect 302 / https://elsewhere.example/\n");
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--accept-htaccess', 'site']);
[$code2, , $err2] = $run(["{$kitPublic}/index.php", '--accept-htaccess', 'elsewhere']);
$kin = new Integrity($kitHome, $kitPublic, $kitData, "{$tmp}/entry/site", $now, db: $kdb);
$after = $try('R2 after the command', static fn (): ?array => $kin->outsideChange('site'));
check($cronKept === 'outside:site' && $code === 0 && str_contains($out, 'accepted') && $after === [] && $code2 !== 0 && str_contains((string) @file_get_contents("{$kitData}/audit.jsonl"), '"actor":"#command-line","path":"/api/security/htaccess/accept"'), "R2 cron keeps the site's lines; the command line accepts too many lines to show, recorded ({$code} {$code2}) " . json_encode([$cronKept, $out, $err, $after]));

// R3 (medium): the block taken away (or the whole .htaccess) and a script put there. The site had the
// block, so it is told of as taken away (an alert, not "its own scripts"), and the next publish
// writes the block again over the script.
[$h3, $p3, $d3] = $fresh('r3');
$siteR3 = "{$tmp}/review/r3-site";
put("{$siteR3}/.htaccess", Htaccess::site());
$r3 = new Integrity($h3, $p3, $d3, $siteR3, $now, db: PageStore::openDatabase('sqlite::memory:'));
$sec3 = new Security($accounts, $cron, $backups, $r3, ['siteDir' => $siteR3, 'siteHtaccess' => 'auto'] + $setup, $now);
$r3->check('screen');
unlink("{$siteR3}/.htaccess");
put("{$siteR3}/shell.php", '<?php');
$si = $siteItemL($sec3);
$had = $try('R3 the site had the block', static fn (): bool => $sec3->siteHadBlock());
$written = $try('R3 the block written again', static fn (): array => Htaccess::ensureSite($siteR3, 'auto', [], null, hadBlock: $had === true)) ?? [];
check(($si['state'] ?? null) === 'removed' && ($si['level'] ?? null) === 'alert' && ($si['scripts'] ?? null) === ['shell.php'] && $had === true && ($written['state'] ?? null) === 'written' && Integrity::block((string) @file_get_contents("{$siteR3}/.htaccess")) === $ours, 'R3 the .htaccess taken away and a script put there: told of as taken away, and written again on the next publish: ' . json_encode([$si, $had, $written]));
file_put_contents("{$siteR3}/.htaccess", "# the server's own\n");
check(($siteItemL($sec3)['state'] ?? null) === 'removed', 'R3 the block\'s lines alone taken away: the same');
$siteR3b = "{$tmp}/review/r3b-site";
put("{$siteR3b}/form.php", '<?php');
$r3b = new Integrity($h3, $p3, $d3, $siteR3b, $now, db: PageStore::openDatabase('sqlite::memory:'));
$r3b->check('screen');
check(($siteItemL(new Security($accounts, $cron, $backups, $r3b, ['siteDir' => $siteR3b, 'siteHtaccess' => 'auto'] + $setup, $now))['state'] ?? null) === 'skipped', 'R3 a site that never had the block (scripts of its own from the first): skipped, a notice, as before');
$entrySource = (string) file_get_contents(__DIR__ . '/standalone-entry.php');
// (Standalone's siteBlock reads the status through blockSecurity: the root's, the live edition's copy's too, 2026-12-17.)
check(str_contains((string) file_get_contents(__DIR__ . '/Standalone.php'), 'hadBlock: $this->blockSecurity?->siteHadBlock()') && str_contains($entrySource, 'hadBlock: $security->siteHadBlock()') && str_contains($entrySource, 'hadBlock: $security?->siteHadBlock()') && substr_count($entrySource, '$api->redirectLines(), $security)') >= 2, 'R3 every publish (the screen\'s, cron\'s, --rebuild, an import) hands whether the site had the block to the writing of it');
// (The review of #366: blockSecurity is the root's Security, given on to the live edition's copy alone,
// and that copy writes the block only with the root's own Api, so that one opened anew while a switch
// or a change of the way ended meanwhile never writes the site's block with the old place.)
$standaloneR3 = (string) file_get_contents(__DIR__ . '/Standalone.php');
check(str_contains($standaloneR3, '$this->blockSecurity = $security;') && str_contains($standaloneR3, "'blockSecurity' => \$theSite ? \$this->blockSecurity : null"), 'R3 the status a publish hands on is the root\'s Security, at the root and in the live edition\'s copy alone');
check(str_contains($standaloneR3, "(\$opened['api'] ?? null) === \$this->api"), 'R3 the live edition\'s copy writes the site\'s block only with the Api the root was given');

// R4 (medium): .htaccess, .user.ini and php.ini in the folders below the site's: kept by their path
// and bytes at the first check, any change told of (with their lines), and accepted as they are.
$cfgOf = static fn (?array $checked): ?array => $changeOf($checked, 'site', 'configs-changed')['configs'] ?? null;
check($cfgOf($watchCheck()) === null, 'R4 as kept: nothing');
put("{$siteL}/sub2/.htaccess", "AddHandler application/x-httpd-php .jpg\n");
$checked = $watchCheck();
$cfg = $cfgOf($checked);
check(($cfg['added'] ?? null) === [['path' => 'sub2/.htaccess', 'lines' => ['AddHandler application/x-httpd-php .jpg']]] && ($cfg['changed'] ?? null) === [] && ($cfg['removed'] ?? null) === [] && ($cfg['acceptable'] ?? null) === true, 'R4 a .htaccess put in a folder below the site\'s (Apache runs .jpg there as PHP): told of with its lines: ' . json_encode([found($checked ?? []), $cfg]));
check(($try('R4 the files item', static fn (): array => $item($secL->report(), 'files'))['level'] ?? null) === 'alert', 'R4 an alert');
[$status] = $accept($bodyOf('site-configs', $cfg)) ?? [0];
check($status === 200 && $cfgOf($watchCheck()) === null, "R4 accepted: no longer told of ({$status})");
file_put_contents("{$siteL}/sub2/.htaccess", "AddHandler application/x-httpd-php .jpg .png\n");
put("{$siteL}/sub3/.user.ini", "auto_prepend_file = /srv/x.png\n");
$cfg = $cfgOf($watchCheck());
check(($cfg['changed'] ?? null) === [['path' => 'sub2/.htaccess', 'lines' => ['AddHandler application/x-httpd-php .jpg .png']]] && ($cfg['added'] ?? null) === [['path' => 'sub3/.user.ini', 'lines' => ['auto_prepend_file = /srv/x.png']]], 'R4 one changed, a .user.ini added: told of with their lines: ' . json_encode($cfg));
unlink("{$siteL}/sub2/.htaccess");
unlink("{$siteL}/sub3/.user.ini");
mkdir("{$siteL}/sub4", 0775, true);
symlink('/etc/hostname', "{$siteL}/sub4/.htaccess");
$cfg = $cfgOf($watchCheck());
[$status, $reply] = $accept($bodyOf('site-configs', $cfg)) ?? [0, []];
check(($cfg['removed'] ?? null) === [['path' => 'sub2/.htaccess']] && ($cfg['added'] ?? null) === [['path' => 'sub4/.htaccess', 'state' => 'link']] && ($cfg['acceptable'] ?? null) === false && $status === 409 && ($reply['reason'] ?? null) === 'not-shown', "R4 one taken away, a link put there: told of; a link's lines cannot be shown, so not accepted from the screen ({$status}) " . json_encode($cfg));
unlink("{$siteL}/sub4/.htaccess");
[$status] = $accept($bodyOf('site-configs', $cfgOf($watchCheck()))) ?? [0];
check($status === 200 && $cfgOf($watchCheck()) === null, "R4 accepted as it is now ({$status})");

// R4b: an edition's folder's .htaccess whose block WebGenEngine writes (standalone-editions.md §0.7): its
// own writing is no change, whatever 301 lines it has; anything else in it, inside the block or out, is.
$own = new Integrity($hL, $pL, $dL, $siteL, $now, db: $lineDb, ownBlocks: ['2027/.htaccess']);
mkdir("{$siteL}/2027", 0775, true);
Htaccess::ensureSite("{$siteL}/2027", true, [], null, [['/old/', '/new/']]);
check($cfgOf($watchCheck($own)) === null, 'R4b WebGenEngine\'s block in an edition\'s folder: not told of');
Htaccess::ensureSite("{$siteL}/2027", true, [], null, [['/old/', '/newer/'], ['/old.php', '/new/']]);
check($cfgOf($watchCheck($own)) === null, 'R4b written again with other lines: not told of either');
file_put_contents("{$siteL}/2027/.htaccess", "AddHandler application/x-httpd-php .jpg\n", FILE_APPEND);
check(array_column($cfgOf($watchCheck($own))['added'] ?? [], 'path') === ['2027/.htaccess'], 'R4b a line put beside the block: told of');
Htaccess::ensureSite("{$siteL}/2027", true, [], null, [['/old/', '/new/']]);
$ownText = (string) file_get_contents("{$siteL}/2027/.htaccess");
file_put_contents("{$siteL}/2027/.htaccess", str_replace("AddHandler application/x-httpd-php .jpg\n", '', str_replace(Htaccess::END, "AddHandler application/x-httpd-php .png\n" . Htaccess::END, $ownText)));
check(array_column($cfgOf($watchCheck($own))['added'] ?? [], 'path') === ['2027/.htaccess'], 'R4b a line put inside the block: told of');
check(array_column($cfgOf($watchCheck())['added'] ?? [], 'path') === ['2027/.htaccess'], 'R4b a check not told of the editions\' folders counts it as any other');
unlink("{$siteL}/2027/.htaccess");
rmdir("{$siteL}/2027");
check($cfgOf($watchCheck($own)) === null && $cfgOf($watchCheck()) === null, 'R4b taken away: as it was');
// Taking the block out (Htaccess::takeOut): the lines outside it stay; nothing else, the file goes.
mkdir("{$tmp}/review/takeout", 0775, true);
Htaccess::ensureSite("{$tmp}/review/takeout", true, [], null, [['/old/', '/new/']]);
check(Htaccess::takeOut("{$tmp}/review/takeout") === 'removed' && !file_exists("{$tmp}/review/takeout/.htaccess"), 'R4b the block alone taken out: the file goes');
file_put_contents("{$tmp}/review/takeout/.htaccess", "# the operator's own\n");
Htaccess::ensureSite("{$tmp}/review/takeout", true, [], null, [['/old/', '/new/']]);
check(Htaccess::takeOut("{$tmp}/review/takeout") === 'removed' && file_get_contents("{$tmp}/review/takeout/.htaccess") === "# the operator's own\n", 'R4b beside the operator\'s line: the line stays as it was');
check(Htaccess::takeOut("{$tmp}/review/takeout") === 'none', 'R4b no block: nothing done');

// R5 (low): the lines kept cannot be read nor kept (the database read only, or busy): said, never silent.
$roFile = "{$tmp}/review/ro.sqlite";
(new PDO('sqlite:' . $roFile))->exec('CREATE TABLE other (a TEXT)');
$ro = new PDO('sqlite:' . $roFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
[$h5, $p5, $d5] = $fresh('r5');
$found5 = found($try('R5 a check', static fn (): array => (new Integrity($h5, $p5, $d5, $siteL, $now, db: $ro))->check('screen')) ?? []);
check(in_array('public:.htaccess:outside-unchecked', $found5, true) && in_array('site:.htaccess:outside-unchecked', $found5, true), 'R5 nothing kept and the database read only: told of as not compared: ' . json_encode($found5));

// R6 (low): settings.php's siteDir pointed at a folder that is not there: the lines kept were another
// folder's, so it is said (an alert), and nothing is accepted there; at another folder that is there,
// its lines are told of as changed, and accepted there it is the site's folder from then on.
$nowhere = new Integrity($hL, $pL, $dL, "{$tmp}/review/nowhere", $now, db: $lineDb);
$found6 = found($nowhere->check('screen'));
[$status, $reply] = $accept(['scope' => 'site', 'sha256' => str_repeat('a', 64), 'base' => str_repeat('a', 64)], new Security($accounts, $cron, $backups, $nowhere, ['siteDir' => "{$tmp}/review/nowhere"] + $setup, $now)) ?? [0, []];
check(in_array('site::site-missing', $found6, true) && !in_array('site:.htaccess:outside-changed', $found6, true) && $status === 409 && ($reply['reason'] ?? null) === 'no-folder', "R6 the site's folder not there: told of, nothing accepted there ({$status}) " . json_encode($found6));
put("{$tmp}/review/elsewhere-site/.htaccess", $siteHt);
$elsewhere = new Integrity($hL, $pL, $dL, "{$tmp}/review/elsewhere-site", $now, db: $lineDb);
$f6 = $changeOf($elsewhere->check('screen'), 'site');
[$status] = $accept($bodyOf('site', $f6['lines'] ?? null), new Security($accounts, $cron, $backups, $elsewhere, ['siteDir' => "{$tmp}/review/elsewhere-site"] + $setup, $now)) ?? [0];
check(($f6['lines']['otherFolder'] ?? null) === true && ($f6['lines']['added'] ?? null) === [] && $status === 200 && $changeOf($elsewhere->check('screen'), 'site') === null, "R6 another folder with the same lines: told of as another folder, accepted there ({$status}) " . json_encode($f6));

// ------------------------------------------------- part 11: the second review of the lines outside the block (2026-12-11)

// A kit whose editor's public folder and site's folder share a parent (as an addon domain's folder in
// the main domain's public_html), a database, and the first check.
[$h11, $p11, $d11] = $fresh('followups');
$site11 = "{$tmp}/review/followups/site";
put("{$site11}/index.html", "<p>site</p>\n");
put("{$site11}/sub/a.txt", "a page's file\n");
put("{$tmp}/review/outside-dir/evil.jpg", "<?php echo 'RAN';\n");
$db11 = PageStore::openDatabase('sqlite::memory:');
$in11 = new Integrity($h11, $p11, $d11, $site11, $now, db: $db11);
$sec11 = new Security($accounts, $cron, $backups, $in11, ['siteDir' => $site11, 'siteHtaccess' => 'auto'] + $setup, $now);
$check11 = static fn (): ?array => $try('S a check', static fn (): array => $in11->check('screen'));
$first11 = $check11();
check(($first11['findings'] ?? null) === [], 'S the first check: nothing found: ' . json_encode(found($first11 ?? [])));

// S1 (low): a link to a folder put in the site's folder (Apache follows it, and reads the .htaccess
// there) is a change, whatever its name; pointed elsewhere, another. Its lines cannot be shown, so only
// the command line accepts it. What is behind a link the first check saw is not looked at (accepted).
symlink("{$tmp}/review/outside-dir", "{$site11}/sub3");
$checked = $check11();
$cfg = $changeOf($checked, 'site', 'configs-changed')['configs'] ?? null;
[$status, $reply] = $accept($bodyOf('site-configs', $cfg), $sec11) ?? [0, []];
check(($cfg['added'] ?? null) === [['path' => 'sub3', 'state' => 'link']] && ($cfg['acceptable'] ?? null) === false && $status === 409 && ($reply['reason'] ?? null) === 'not-shown', "S1 a link to a folder put in the site's folder: told of, and not accepted from the screen ({$status}) " . json_encode([found($checked ?? []), $cfg]));
$taken = $try('S1 accepted from the command line', static fn (): array => $in11->acceptAsItIs('site-configs', '#command-line'));
check(($taken['ok'] ?? null) === true && $changeOf($check11(), 'site', 'configs-changed') === null, 'S1 the operator accepts it from the command line: no longer told of');
mkdir("{$tmp}/review/outside-dir2", 0775, true);
unlink("{$site11}/sub3");
symlink("{$tmp}/review/outside-dir2", "{$site11}/sub3");
$cfg = $changeOf($check11(), 'site', 'configs-changed')['configs'] ?? null;
check(($cfg['changed'] ?? null) === [['path' => 'sub3', 'state' => 'link']], 'S1 the link pointed elsewhere: changed: ' . json_encode($cfg));
unlink("{$site11}/sub3");
symlink("{$tmp}/review/outside-dir", "{$site11}/sub3");
$try('S1 accepted back', static fn (): array => $in11->acceptAsItIs('site-configs', '#command-line'));
put("{$tmp}/review/outside-dir/.htaccess", "AddHandler application/x-httpd-php .jpg\n");
check($changeOf($check11(), 'site', 'configs-changed') === null, 'S1 what is behind an accepted link is not looked at (a weakness kept, §4.8)');
unlink("{$tmp}/review/outside-dir/.htaccess");
unlink("{$site11}/sub3");
$try('S1 accepted as it was', static fn (): array => $in11->acceptAsItIs('site-configs', '#command-line'));

// S2 (low): WebGenEngine writing the site's block (a publish) keeps that the block was there, at once,
// not at the next check: taken away with a script put there before that check, it is "removed", and
// the next publish writes it again.
$fresh2 = static function () use ($h11, $p11, $d11, $tmp, $now, $accounts, $cron, $backups, $setup): array {
    $site = "{$tmp}/review/followups/site2";
    removeTree($site);
    put("{$site}/index.html", "<p>site</p>\n");
    $in = new Integrity($h11, $p11, $d11, $site, $now, db: PageStore::openDatabase('sqlite::memory:'));
    $in->check('screen');
    return [$site, $in, new Security($accounts, $cron, $backups, $in, ['siteDir' => $site, 'siteHtaccess' => 'auto'] + $setup, $now)];
};
[$site2, $in2, $sec2] = $fresh2();
$wrote = Htaccess::ensureSite($site2, 'auto');
$try('S2 the block written is kept', static fn (): mixed => $sec2->siteBlockWritten($wrote));
unlink("{$site2}/.htaccess");
put("{$site2}/shell.php", '<?php');
$si = $siteItemL($sec2);
check(($wrote['state'] ?? null) === 'written' && ($si['state'] ?? null) === 'removed' && ($si['level'] ?? null) === 'alert' && $sec2->siteHadBlock() === true, 'S2 the block written by a publish, then taken away before the next check with a script put there: removed: ' . json_encode($si));
[$site2, $in2, $sec2] = $fresh2();
$try('S2 nothing written', static fn (): mixed => $sec2->siteBlockWritten(['state' => 'skipped', 'scripts' => ['x.php']]));
check($sec2->siteHadBlock() === false, 'S2 a block not written (skipped, failed, off) keeps nothing');
$standalone = (string) file_get_contents(__DIR__ . '/Standalone.php');
$entry = (string) file_get_contents(__DIR__ . '/standalone-entry.php');
check(str_contains($standalone, '$this->blockSecurity?->siteBlockWritten(') && substr_count($entry, 'siteBlockWritten(') >= 2, 'S2 the screen\'s publishes and the command line\'s (cron, --rebuild, an import) keep it');

// S3 (medium): the .htaccess in the folders above the editor's public folder and the site's folder
// (Apache reads them for every folder below, AllowOverride permitting): kept at the first check and
// compared, as the site's other files are. A shared parent's handler and auto_prepend_file ran the
// attacker's file before index.php, and the site's pictures as PHP (the review's out4).
$parent = "{$tmp}/review/followups";
put("{$parent}/.htaccess", "AddHandler application/x-httpd-php .jpg\nphp_value auto_prepend_file {$tmp}/review/outside-dir/evil.jpg\n");
$checked = $check11();
$above = $changeOf($checked, 'above', 'above-changed')['configs'] ?? null;
check(($above['added'] ?? null) === [['scope' => 'public', 'path' => '../.htaccess', 'lines' => ['AddHandler application/x-httpd-php .jpg', "php_value auto_prepend_file {$tmp}/review/outside-dir/evil.jpg"]]] && ($above['acceptable'] ?? null) === true, 'S3 a .htaccess put in the folder above both: told of with its lines, by where it is from the editor\'s folder: ' . json_encode([found($checked ?? []), $above]));
check(($try('S3 the files item', static fn (): array => $item($sec11->report(), 'files'))['level'] ?? null) === 'alert', 'S3 an alert');
[$status] = $accept($bodyOf('above', $above), $sec11) ?? [0];
check($status === 200 && $changeOf($check11(), 'above', 'above-changed') === null, "S3 accepted: no longer told of ({$status})");
file_put_contents("{$parent}/.htaccess", "Header set X-Above 1\n");
$above = $changeOf($check11(), 'above', 'above-changed')['configs'] ?? null;
check(($above['changed'] ?? null) === [['scope' => 'public', 'path' => '../.htaccess', 'lines' => ['Header set X-Above 1']]], 'S3 changed: told of: ' . json_encode($above));
unlink("{$parent}/.htaccess");
$above = $changeOf($check11(), 'above', 'above-changed')['configs'] ?? null;
check(($above['removed'] ?? null) === [['scope' => 'public', 'path' => '../.htaccess']], 'S3 taken away: told of: ' . json_encode($above));
$accept($bodyOf('above', $above), $sec11);
// A site's folder elsewhere: what is above it, by where it is from the site's folder.
$siteFar = "{$tmp}/review/far/deep/site";
put("{$siteFar}/index.html", "<p>site</p>\n");
$inFar = new Integrity($h11, $p11, $d11, $siteFar, $now, db: PageStore::openDatabase('sqlite::memory:'));
$inFar->check('screen');
put("{$tmp}/review/far/.htaccess", "Header set X-Far 1\n");
$above = $changeOf($try('S3 far', static fn (): array => $inFar->check('screen')), 'above', 'above-changed')['configs'] ?? null;
check(($above['added'] ?? null) === [['scope' => 'site', 'path' => '../../.htaccess', 'lines' => ['Header set X-Far 1']]], 'S3 above a site\'s folder elsewhere: by where it is from the site\'s folder: ' . json_encode($above));
unlink("{$tmp}/review/far/.htaccess");

// S4: letters that look like nothing or like something else are shown as \uXXXX too: combining marks,
// spaces but the plain one, and the fillers that look blank (the review's T4); a plain space stays.
$fmt = $try('S4 shown', static fn (): string => Integrity::shown("a\u{0336}b\u{3164}c\u{00A0}d\u{3000}e f\u{20DD}g"));
check($fmt === str_replace('|', '\\', 'a|u0336b|u3164c|u00A0d|u3000e f|u20DDg'), 'S4 combining marks, the Hangul filler, no-break and ideographic spaces as \uXXXX (the backslash written as |): ' . json_encode($fmt));

// ------------------------------------------------- part 12: the short look at the follow-ups (2026-12-11)

// L1 (low): the folders above as Apache walks them: the site's folder named by a way through a link
// (siteDir as settings.php says it), and the editor's public folder as the request reached it
// (SCRIPT_FILENAME's folder): a .htaccess above on that way, not on the real one, is told of.
$k12 = "{$tmp}/review/lows";
[$h12, $p12, $d12] = $fresh('lows');
put("{$k12}/real/site/index.html", "<p>site</p>\n");
mkdir("{$k12}/alias", 0775, true);
symlink("{$k12}/real/site", "{$k12}/alias/site");
mkdir("{$k12}/web", 0775, true);
symlink($p12, "{$k12}/web/public");
$db12 = PageStore::openDatabase('sqlite::memory:');
$in12 = $try('L1 an Integrity with the ways as served', static fn (): Integrity => new Integrity($h12, $p12, $d12, "{$k12}/alias/site", $now, db: $db12, publicServed: "{$k12}/web/public"));
$aboveOf = static fn (?Integrity $in): ?array => $in === null ? null : ($changeOf($try('L a check', static fn (): array => $in->check('screen')), 'above', 'above-changed')['configs'] ?? null);
$aboveOf($in12);
put("{$k12}/alias/.htaccess", "AddHandler application/x-httpd-php .jpg\n");
put("{$k12}/web/.htaccess", "Header set X-Web 1\n");
$above = $aboveOf($in12);
check(($above['added'] ?? null) === [['scope' => 'public-path', 'path' => '../.htaccess', 'lines' => ['Header set X-Web 1']], ['scope' => 'site-path', 'path' => '../.htaccess', 'lines' => ['AddHandler application/x-httpd-php .jpg']]], 'L1 a .htaccess above the site\'s folder on the way through a link, and above the editor\'s as served: told of: ' . json_encode($above));
// cron's check (the command line: no request) walks the way the last request came by, the same files.
$above = $aboveOf($try('L1 cron\'s Integrity', static fn (): Integrity => new Integrity($h12, $p12, $d12, "{$k12}/alias/site", $now, db: $db12)));
check(array_column($above['added'] ?? [], 'scope') === ['public-path', 'site-path'], 'L1 cron\'s check, with no request: the same folders above: ' . json_encode($above));
unlink("{$k12}/alias/.htaccess");
unlink("{$k12}/web/.htaccess");

// L2 (low): a .htaccess above that this account does not own (the server company's, another
// account's) is never shown on the admins' screen (it may hold another's secrets): its path only,
// and only the command line accepts it. One of this account's own is shown as before.
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $in12b = new Integrity($h12, $p12, $d12, "{$k12}/real/site", $now, db: PageStore::openDatabase('sqlite::memory:'));
    $aboveOf($in12b);
    put("{$k12}/.htaccess", "SetEnv EXAMPLE_TOKEN example-value\n");
    chown("{$k12}/.htaccess", 'nobody');
    $above = $aboveOf($in12b);
    check(($above['added'] ?? null) === [['scope' => 'public', 'path' => '../.htaccess', 'state' => 'other-owner']] && ($above['acceptable'] ?? null) === false && !str_contains((string) json_encode($above), 'EXAMPLE_TOKEN'), 'L2 a .htaccess above owned by another: its path only, never its lines, not accepted from the screen: ' . json_encode($above));
    $r = $in12b->acceptOutside('above', (string) ($above['sha256'] ?? ''), (string) ($above['base'] ?? ''), 'chief');
    check(($r['reason'] ?? null) === 'not-shown', 'L2 the server refuses it from the screen (not-shown): ' . json_encode($r['reason'] ?? $r));
    chown("{$k12}/.htaccess", 0);
    $above = $aboveOf($in12b);
    check(($above['added'][0]['lines'] ?? null) === ['SetEnv EXAMPLE_TOKEN example-value'], 'L2 the same owned by this account: shown');
    unlink("{$k12}/.htaccess");
} else {
    echo "note: not root here; L2 (a file of another owner) is not tried\n";
}

// L3 (low): the mark that WebGenEngine wrote the site's block is the folder's it was written in: with
// siteDir moved to a folder that never had it (a form of its own), the site's own scripts are left
// running (skipped), not taken for the block taken away.
$siteA = "{$k12}/markA";
$siteB = "{$k12}/markB";
put("{$siteA}/index.html", "<p>a</p>\n");
put("{$siteB}/contact.php", '<?php');
$db12c = PageStore::openDatabase('sqlite::memory:');
$inA = new Integrity($h12, $p12, $d12, $siteA, $now, db: $db12c);
$inA->check('screen');
Htaccess::ensureSite($siteA, 'auto');
$inA->noteBlock('site');
$inB = new Integrity($h12, $p12, $d12, $siteB, $now, db: $db12c);
$secB = new Security($accounts, $cron, $backups, $inB, ['siteDir' => $siteB, 'siteHtaccess' => 'auto'] + $setup, $now);
$siB = $siteItemL($secB);
check($inA->hadBlock('site') === true && $inB->hadBlock('site') === false && ($siB['state'] ?? null) === 'skipped' && (Htaccess::ensureSite($siteB, 'auto', [], null, hadBlock: $inB->hadBlock('site'))['state'] ?? null) === 'skipped', 'L3 siteDir moved to a folder with a form of its own: skipped, the form left running (the mark is the other folder\'s): ' . json_encode($siB));
// The lines kept with the block seen (folder A), then the admin accepts the other folder (otherFolder):
// the block seen in A is not carried to B.
put("{$siteA}/.htaccess", Htaccess::site());
$inA->check('screen');
check($inB->hadBlock('site') === false, 'L3 the block seen in the lines kept for the first folder: not the second\'s');
$moved =$changeOf($inB->check('screen'), 'site', 'outside-changed')['lines'] ?? [];
$r = $inB->acceptOutside('site', (string) ($moved['sha256'] ?? ''), (string) ($moved['base'] ?? ''), 'chief');
check(($moved['otherFolder'] ?? null) === true && ($r['ok'] ?? null) === true && $inB->hadBlock('site') === false && ($siteItemL($secB)['state'] ?? null) === 'skipped', 'L3 the other folder accepted: the block seen in the first is not carried to it: ' . json_encode([$moved['otherFolder'] ?? null, $r['ok'] ?? $r, $inB->hadBlock('site')]));
check($inA->hadBlock('site') === true, 'L3 and back in the first folder: its mark stays (written there): ' . json_encode($inA->hadBlock('site')));

// L4 (low): folders above that PHP may not look at (open_basedir): said, as a notice, never silent.
[$h13, $p13, $d13] = $basedirKit = $fresh('lows-basedir');
[$code, $got, $err] = $child($basedirKit, 'basedir=' . "{$tmp}/review/lows-basedir/" . PATH_SEPARATOR . __DIR__ . '/');
check($code === 0 && is_array($got) && in_array('above::above-unseen', $got, true) && trim((string) $err) === '', "L4 folders above past open_basedir: told of, and PHP warns of nothing ({$code}) " . json_encode($got) . ' ' . substr((string) $err, 0, 200));
$noBasedir = found($try('L4 without open_basedir', static fn (): array => (new Integrity($h13, $p13, $d13, null, $now, db: PageStore::openDatabase('sqlite::memory:')))->check('screen')) ?? []);
check(!in_array('above::above-unseen', $noBasedir, true), 'L4 without open_basedir: nothing of it');
$level = $try('L4 a notice', static fn (): array => (new \ReflectionMethod(Security::class, 'filesItem'))->invoke(new Security($accounts, $cron, $backups, null, $setup, $now), ['state' => 'checked', 'at' => $clock, 'made' => null, 'known' => 1, 'findings' => [['id' => 'x', 'scope' => 'above', 'path' => '', 'kind' => 'above-unseen', 'since' => $clock]]]));
check(($level['level'] ?? null) === 'notice', 'L4 a notice, not an alert (nothing is known to be wrong): ' . json_encode($level['level'] ?? null));

// ------------------------------------------------- part 13: the published site refusing scripts, seen from the browser (C15, §3.2)
// The server puts a picture and a script beside it in the site's folder, by an unguessable name; the
// script, run, answers the same picture and nothing else. The screen loads both as pictures (another
// origin's pictures load without CORS): the picture alone is the site refusing scripts, the script too
// is scripts running, neither is not known. Taken away once looked at, or else by the next report or
// cron's step two minutes on; only the ones it put there.
$probeSite = "{$tmp}/probe-site";
$probeData = "{$tmp}/probe-data";
mkdir($probeSite, 0775, true);
mkdir($probeData, 0775, true);
$probeSetup = ['siteDir' => $probeSite, 'siteUrl' => 'https://example.com/', 'data' => $probeData] + $setup;
$probeMs = defined(Security::class . '::SITE_PROBE_MS') ? constant(Security::class . '::SITE_PROBE_MS') : 120_000;
$sec = new Security($accounts, $cron, $backups, null, $probeSetup, $now);
check(($sec->report()['siteProbe'] ?? null) === true, 'the screen is told the look can be made');
[$status, $made] = $sec->handle('POST', '/api/security/site-probe', '', 'chief');
$probeName = basename((string) ($made['script'] ?? ''), '.php');
check($status === 200 && preg_match('/^wge-check-[0-9a-f]{16}$/D', $probeName) === 1 && ($made['image'] ?? null) === "https://example.com/{$probeName}.gif" && is_file("{$probeSite}/{$probeName}.gif") && is_file("{$probeSite}/{$probeName}.php"), 'a picture and a script put in the site\'s folder, by an unguessable name: ' . json_encode($made));
$probeScript = (string) @file_get_contents("{$probeSite}/{$probeName}.php");
$ran = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$probeSite}/{$probeName}.php"));
check($ran !== '' && $ran === file_get_contents("{$probeSite}/{$probeName}.gif") && preg_match('/\$_|\$GLOBALS|getenv|php:\/\/|include|require|eval|exec/i', $probeScript) === 0, 'the script, run, answers the picture alone, and reads nothing');
[$status, $probeDone] = $sec->handle('POST', '/api/security/site-probe/done', '', 'chief');
check($status === 200 && !file_exists("{$probeSite}/{$probeName}.gif") && !file_exists("{$probeSite}/{$probeName}.php"), 'taken away once the screen has looked');
// Run, the script leaves a mark beside it (<name>.ran, empty): told to the screen by "done", so that a
// script that ran and answered what is not a picture (a php.ini's auto_prepend_file that prints, an
// error shown before it: the review of #232, low 1) is not taken for refused. The mark goes too.
check(($probeDone['ran'] ?? null) === true && !file_exists("{$probeSite}/{$probeName}.ran"), 'the script run leaves a mark, told by "done" and taken away: ' . json_encode($probeDone));
[, $unrun] = $sec->handle('POST', '/api/security/site-probe', '', 'chief');
[, $unrunDone] = $sec->handle('POST', '/api/security/site-probe/done', '', 'chief');
check(($unrun['ok'] ?? null) === true && ($unrunDone['ran'] ?? null) === false, 'not run: no mark ("ran" false)');
[, $left] = $sec->handle('POST', '/api/security/site-probe', '', 'chief');
$leftName = basename((string) ($left['script'] ?? ''), '.php');
file_put_contents("{$probeSite}/wge-check-0123456789abcdef.php", 'not the look\'s own');
$clock += 30_000;
$sec->report();
$early = is_file("{$probeSite}/{$leftName}.php");
$clock += $probeMs;
$sec->report();
check($early && !is_file("{$probeSite}/{$leftName}.php") && !is_file("{$probeSite}/{$leftName}.gif") && is_file("{$probeSite}/wge-check-0123456789abcdef.php"), 'one left behind (the screen closed): taken away by the next report two minutes on, only the ones it put there');
[, $again] = $sec->handle('POST', '/api/security/site-probe', '', 'chief');
$againName = basename((string) ($again['script'] ?? ''), '.php');
$clock += $probeMs + 1;
$sec->cronStep();
check($againName !== '' && !is_file("{$probeSite}/{$againName}.php"), 'and by cron\'s step');
[, $first] = $sec->handle('POST', '/api/security/site-probe', '', 'chief');
[, $second] = $sec->handle('POST', '/api/security/site-probe', '', 'chief');
check(!is_file($probeSite . '/' . basename((string) ($first['script'] ?? 'x'), '.php') . '.php') && is_file($probeSite . '/' . basename((string) ($second['script'] ?? 'x'), '.php') . '.php'), 'one look at a time: a new one takes the one before away');
$sec->handle('POST', '/api/security/site-probe/done', '', 'chief');
$noUrl = new Security($accounts, $cron, $backups, null, ['siteUrl' => null] + $probeSetup, $now);
[$status, $reply] = $noUrl->handle('POST', '/api/security/site-probe', '', 'chief');
check(($noUrl->report()['siteProbe'] ?? null) === false && $status === 404 && ($reply['reason'] ?? null) === 'no-site', 'no address of the site: no look (404 no-site)');
// A note whose time is ahead (a clock set back since, or written by another): taken as old, so that
// the report and cron take its files away (the review of #232, information).
file_put_contents("{$probeSite}/wge-check-aaaaaaaaaaaaaaaa.gif", 'x');
file_put_contents("{$probeSite}/wge-check-aaaaaaaaaaaaaaaa.php", 'x');
file_put_contents("{$probeData}/site-probe.json", json_encode(['name' => 'wge-check-aaaaaaaaaaaaaaaa', 'at' => $clock + 86_400_000]));
$sec->report();
check(!is_file("{$probeSite}/wge-check-aaaaaaaaaaaaaaaa.php") && !is_file("{$probeSite}/wge-check-aaaaaaaaaaaaaaaa.gif"), 'a note whose time is ahead is taken as old: its files go at the next report');
// Two looks at once (two tabs of the screen, two processes): each one's taking away, noting and
// putting is one step under a lock in the data folder, so that no file is put that the note does not
// name (the review of #232, low 2: 668 left by 2 × 300 before).
$race = "{$tmp}/probe-race.php";
file_put_contents($race, <<<'PHP'
    <?php
    declare(strict_types=1);
    [, $server, $site, $data, $start, $n] = $argv;
    foreach (['../source/php/SourceFormat.php', '../source/php/Renderer.php', 'PageStore.php', 'Api.php', 'Taxonomy.php', 'Media.php', 'Blog.php', 'Site.php', 'Data.php', 'Plugins.php', 'StaticFiles.php', 'Accounts.php', 'Htaccess.php', 'Standalone.php', 'Forms.php', 'Schedules.php', 'Cron.php', 'Backups.php', 'Integrity.php', 'Security.php', 'MysqlDb.php', 'Passkeys.php'] as $f) {
        require_once $server . '/' . $f;
    }
    $db = WebGenEngine\Server\PageStore::openDatabase('sqlite::memory:');
    $now = static fn (): int => (int) floor(microtime(true) * 1000);
    $sec = new WebGenEngine\Server\Security(new WebGenEngine\Server\Accounts($db, $now, hashOptions: ['cost' => 4]), new WebGenEngine\Server\Cron($db, $data, $now), new WebGenEngine\Server\Backups($db, $data, $site, now: $now), null, ['siteDir' => $site, 'siteUrl' => 'https://example.com/', 'data' => $data], $now);
    while (microtime(true) < (float) $start) {
        usleep(1000);
    }
    $bad = 0;
    for ($i = 0; $i < (int) $n; $i++) {
        [$s] = $sec->handle('POST', '/api/security/site-probe', '', 'chief');
        $bad += $s === 200 ? 0 : 1;
    }
    echo $bad;
    PHP);
$raceSite = "{$tmp}/race-site";
$raceData = "{$tmp}/race-data";
mkdir($raceSite, 0775, true);
mkdir($raceData, 0775, true);
$raceStart = (string) (microtime(true) + 1.5);
$racers = [];
foreach ([1, 2] as $r) {
    $racers[] = proc_open([PHP_BINARY, $race, __DIR__, $raceSite, $raceData, $raceStart, '150'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $racePipes[$r]);
}
$raceBad = '';
foreach ($racers as $i => $p) {
    $raceBad .= stream_get_contents($racePipes[$i + 1][1]) . stream_get_contents($racePipes[$i + 1][2]);
    proc_close($p);
}
$raceSec = new Security($accounts, $cron, $backups, null, ['siteDir' => $raceSite, 'siteUrl' => 'https://example.com/', 'data' => $raceData] + $setup, $now);
$raceSec->handle('POST', '/api/security/site-probe/done', '', 'chief');
$raceLeft = array_values(array_filter(scandir($raceSite) ?: [], static fn (string $f): bool => str_starts_with($f, 'wge-check-')));
check($raceBad === '00' && $raceLeft === [], 'two looks at once: once looked at, no file of theirs is left in the site\'s folder (' . count($raceLeft) . ' left; ' . $raceBad . ')');

// ------------------------------------------------- part 14: the e-mail to the admins (§13)

$mDb = PageStore::openDatabase('sqlite::memory:');
$mAccounts = new Accounts($mDb, $now, hashOptions: ['cost' => 4]);
foreach (['chief' => 'admin', 'ed' => 'editor'] as $name => $role) {
    $mAccounts->addUser($name, $role, "{$name}-password-1");
}
mkdir("{$tmp}/mail-data", 0775, true);
$mCron = new Cron($mDb, "{$tmp}/mail-data", $now);
$mSite = "{$tmp}/mail-site";
$mBackups = new Backups($mDb, "{$tmp}/mail-data", $mSite, now: $now);
[$mHome, $mPublic, $mData] = $fresh('mail');
$mFiles = new Integrity($mHome, $mPublic, $mData, null, $now);
// The updates' item as Updates::item() gives it (the fields alarms() reads).
$mUpdate = ['id' => 'updates', 'level' => 'ok', 'state' => 'not-ready', 'version' => '1.2.0', 'latest' => null, 'reason' => null];
$mSecurity = new Security($mAccounts, $mCron, $mBackups, $mFiles, ['updates' => static function () use (&$mUpdate): array {
    return $mUpdate;
}] + $setup, $now);
check($mSecurity->alarms() === [], 'nothing known yet (cron never ran, no check of the files, the updates not ready): nothing to tell: ' . json_encode($mSecurity->alarms()));
$mApi = new Api($mDb, $mSite, $format, $renderer, $now, hosts: ['cms.example.com']);
$mCron->run($mApi);
$mFiles->check('cron');
check($mSecurity->alarms() === ['cron' => ['bad' => false, 'state' => 'ok', 'lastRun' => $clock, 'stopped' => 0], 'files' => ['bad' => false, 'total' => 0], 'checks' => ['bad' => false, 'lastChecked' => $clock]], 'cron ran, the files checked clean: all good (the check completed, §13.1): ' . json_encode($mSecurity->alarms()));
put("{$mHome}/packages/server/shell.php", '<?php');
$atBefore = $mFiles->latest()['at'] ?? null;
$clock += 60_000;
check(($mSecurity->alarms()['files'] ?? null) === ['bad' => false, 'total' => 0] && ($mFiles->latest()['at'] ?? null) === $atBefore, 'a script put in, not checked yet: still good, and alarms() never checks');
$mFiles->check('screen');
check(($mSecurity->alarms()['files'] ?? null) === ['bad' => true, 'total' => 1], 'checked: the script found, bad: ' . json_encode($mSecurity->alarms()['files'] ?? null));
$clock += 16 * 60_000;
$cronAlarm = $mSecurity->alarms()['cron'] ?? null;
check(($cronAlarm['bad'] ?? null) === true && ($cronAlarm['state'] ?? null) === 'stale', 'cron stopped for 16 minutes: bad: ' . json_encode($cronAlarm));
// The updates: gone back, stuck, failed (not by an admin's own going back); off, not ready and on
// their way (applying, on trial, trying again, not checked for a week) not known.
$updatesBad = static function (array $item) use (&$mUpdate, $mSecurity): mixed {
    $mUpdate = $item + ['id' => 'updates', 'level' => 'notice', 'version' => '1.2.0', 'latest' => '1.3.0', 'reason' => null];
    return $mSecurity->alarms()['updates']['bad'] ?? 'unknown';
};
$seen = [];
foreach (['rolled-back', 'stuck', 'failed', 'available', 'current', 'retrying', 'applying', 'trial', 'stale', 'off', 'not-ready'] as $state) {
    $seen[$state] = $updatesBad(['state' => $state]);
}
$seen['failed:reverted'] = $updatesBad(['state' => 'failed', 'reason' => 'reverted']);
check($seen === ['rolled-back' => true, 'stuck' => true, 'failed' => true, 'available' => false, 'current' => false, 'retrying' => 'unknown', 'applying' => 'unknown', 'trial' => 'unknown', 'stale' => 'unknown', 'off' => 'unknown', 'not-ready' => 'unknown', 'failed:reverted' => false], 'the updates: bad when gone back, stuck or failed; an admin\'s own going back is not; off, not ready and on their way are not known: ' . json_encode($seen));
// An item that cannot be made now: not known (never a turn told of a passing failure).
$broken = new Security($mAccounts, $mCron, $mBackups, $mFiles, ['updates' => static function (): array {
    throw new \RuntimeException('the state file could not be read');
}] + $setup, $now);
check(!array_key_exists('updates', $broken->alarms()), 'the updates\' item failing: not known');
$mUpdate = ['id' => 'updates', 'level' => 'ok', 'state' => 'current', 'version' => '1.2.0', 'latest' => null, 'reason' => null];

// tell(): cron's runs look each time; opening the editor only while cron is not running.
$mOutbox = [];
$mMail = new Mail('noreply@example.com', '合成', static function (string $to, string $subject) use (&$mOutbox): bool {
    $mOutbox[] = $to . ' ' . preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?= ?/', static fn (array $m): string => (string) base64_decode($m[1], true), $subject);
    return true;
});
$mNotices = new Notices($mDb, $mMail, '合成', 'https://cms.example.com', 'Asia/Tokyo', $now);
$mNotices->manage('POST', '/api/notices/address', ['address' => 'chief@example.com'], ['name' => 'chief'], true, null, '');
foreach (['chief', 'ed'] as $name) {
    $mDb->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.com"]);
}
$mOutbox = [];
check($mSecurity->tell(null) === [], 'no notices here (another entry): nothing');
$told = $mSecurity->tell($mNotices);
check(array_keys($told['securityNotices'] ?? []) === ['cron', 'files'] && $mOutbox === ['chief@example.com 【合成】セキュリティの確認が必要です：定期実行（cron）', 'chief@example.com 【合成】セキュリティの確認が必要です：本体ファイル'], 'cron stopped and a script found: the admin told of each, the editor not: ' . json_encode([$told, $mOutbox]));
$mOutbox = [];
check($mSecurity->tell($mNotices, opening: true) === [] && $mOutbox === [], 'opening the editor while cron has stopped: looked, nothing new');
// Cron runs again: opening the editor leaves it to cron, which tells it is solved.
$mCron->run($mApi);
check($mSecurity->tell($mNotices, opening: true) === [] && $mOutbox === [], 'cron running: opening the editor does not look (cron does)');
$told = $mSecurity->tell($mNotices);
check($told === ['securityNotices' => ['cron' => ['sent']]] && $mOutbox === ['chief@example.com 【合成】セキュリティの問題が解消しました：定期実行（cron）'], 'cron\'s run: it is solved, told once: ' . json_encode($mOutbox));

// Through the gate: anyone signed in opening the editor (an editor here) while cron has stopped tells
// the admins; the answer is the same, and no check of the files is made.
$mGate = new Standalone($mAccounts, $mApi, $mDb, $packages, $mSite, ['https://cms.example.com'], null, $now, security: $mSecurity, notices: $mNotices);
$mJson = ['content-type' => 'application/json', 'x-wge-request' => '1', 'host' => 'cms.example.com', 'origin' => 'https://cms.example.com'];
[, $h] = $mGate->handle('POST', '/api/login', json_encode(['name' => 'ed', 'password' => 'ed-password-1']), $mJson);
// The session's cookie (on https, __Host-), the first of those set (the browser's mark is the other).
preg_match('/^((?:__Host-)?wge-session=[^;]*)/', (string) ((array) ($h['Set-Cookie'] ?? ''))[0], $m);
$edCookie = ['cookie' => $m[1] ?? ''];
$mOutbox = [];
[$status, , $out] = $mGate->handle('GET', '/api/ping', '', $mJson + $edCookie);
$quiet = json_decode($out, true);
check($status === 200 && $mOutbox === [], 'cron running: a ping tells nothing');
$clock += 16 * 60_000;
$atBefore = $mFiles->latest()['at'] ?? null;
[$status, , $out] = $mGate->handle('GET', '/api/ping', '', $mJson + $edCookie);
$stopped = json_decode($out, true);
check($status === 200 && array_keys($stopped ?? []) === array_keys($quiet ?? []) && ($stopped['account']['name'] ?? null) === 'ed', 'the ping\'s answer as before: ' . json_encode(array_keys($stopped ?? [])));
check($mOutbox === ['chief@example.com 【合成】セキュリティの確認が必要です：定期実行（cron）'] && ($mFiles->latest()['at'] ?? null) === $atBefore, 'cron stopped, an editor opens the editor: the admin is told, and no check is made: ' . json_encode($mOutbox));
$mOutbox = [];
$mGate->handle('GET', '/api/ping', '', $mJson + $edCookie);
check($mOutbox === [], 'and not again at the next ping');
[$status] = $mGate->handle('GET', '/api/ping', '', $mJson);
check($status === 401 && $mOutbox === [], 'before signing in: 401, nothing looked at');
// An update failed and told of, then tried again: while it is on its way, not "solved"; solved once
// it is current (a passing state never makes a pair of notices).
$mUpdate = ['id' => 'updates', 'level' => 'notice', 'state' => 'failed', 'version' => '1.2.0', 'latest' => '1.3.0', 'reason' => 'check-failed'];
$mOutbox = [];
$told = $mSecurity->tell($mNotices);
$onTheWay = [];
foreach (['applying', 'trial', 'retrying', 'stale', 'off'] as $state) {
    $mUpdate['state'] = $state;
    $onTheWay[$state] = $mSecurity->tell($mNotices);
}
check($told === ['securityNotices' => ['updates' => ['sent']]] && $mOutbox === ['chief@example.com 【合成】セキュリティの確認が必要です：WebGenEngine の更新'] && array_filter($onTheWay) === [], 'an update failed: told; tried again (applying, on trial, ...): nothing more: ' . json_encode([$told, $onTheWay, $mOutbox]));
$mUpdate = ['id' => 'updates', 'level' => 'ok', 'state' => 'current', 'version' => '1.3.0', 'latest' => '1.3.0', 'reason' => null];
$told = $mSecurity->tell($mNotices);
check($told === ['securityNotices' => ['updates' => ['sent']]] && ($mOutbox[1] ?? '') === 'chief@example.com 【合成】セキュリティの問題が解消しました：WebGenEngine の更新', 'and current at last: solved, told once');
// The record broken: cron's run says why in what it answers (the record), never thrown nor printed;
// opening the editor says it in the server's error log.
$mDb->exec('ALTER TABLE security_notices RENAME TO security_notices_kept');
$mDb->exec('CREATE VIEW security_notices AS SELECT 1 AS topic');
$told = $mSecurity->tell($mNotices);
check(array_keys($told) === ['securityNotices'] && array_keys($told['securityNotices']) === ['error'] && ($told['securityNotices']['error'] ?? '') !== '', 'its record broken: cron\'s run answers what stopped it, for its record (Db::errorShown): ' . json_encode($told));
check($mSecurity->tell($mNotices, opening: true) === [], 'and opening the editor answers nothing (the error log has it)');
$mDb->exec('DROP VIEW security_notices');
$mDb->exec('ALTER TABLE security_notices_kept RENAME TO security_notices');

// The settings this version does not use (updates.md §11): by file, theme.json's and site.json's only,
// the names from the files without control characters, cut, ten shown with how many there are.
check(Security::unusedItem([]) === null && Security::unusedItem(['theme.json' => [], 'site.json' => []]) === null && Security::unusedItem('x') === null, 'none: no item');
$many = array_map(static fn (int $i): string => "later{$i}", range(1, 12));
$item = Security::unusedItem(['theme.json' => ["fontSize.h9\n\u{202E}x", str_repeat('あ', 70)], 'site.json' => $many, 'other.json' => ['x']]);
check($item !== null && $item['id'] === 'unused-settings' && $item['level'] === 'notice' && array_column($item['files'], 'file') === ['theme.json', 'site.json']
    && $item['files'][0]['names'] === ['fontSize.h9x', str_repeat('あ', 64)] && $item['files'][0]['count'] === 2
    && $item['files'][1]['names'] === array_slice($many, 0, 10) && $item['files'][1]['count'] === 12,
    'the item: by file, names cleaned and cut, ten shown: ' . json_encode($item, JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- part 15: the files' checks not completed for days (§13.1)

[$fHome, $fPublic, $fData] = $fresh('failing');
$fDb = PageStore::openDatabase('sqlite::memory:');
$fAccounts = new Accounts($fDb, $now, hashOptions: ['cost' => 4]);
mkdir("{$tmp}/failing-cron", 0775, true);
$fCron = new Cron($fDb, "{$tmp}/failing-cron", $now);
$fBackups = new Backups($fDb, "{$tmp}/failing-cron", "{$tmp}/failing-site", now: $now);
// A check stopped on its way (an error thrown after the files were looked through) while $fStop says why.
$fStop = null;
$fFiles = new Integrity($fHome, $fPublic, $fData, null, $now, signed: static function () use (&$fStop): ?bool {
    if ($fStop !== null) {
        throw new \RuntimeException($fStop);
    }
    return null;
});
$fSecurity = new Security($fAccounts, $fCron, $fBackups, $fFiles, $setup, $now);
$fTries = "{$fData}/" . Integrity::TRIES_FILE;
$fMark = static fn (): mixed => is_file($fTries) ? json_decode((string) file_get_contents($fTries), true) : null;
$fChecks = static fn (): mixed => $fSecurity->alarms()['checks'] ?? 'unknown';
$fFilesItem = static fn (Security $s): ?array => array_values(array_filter($s->report()['items'], static fn (array $i): bool => $i['id'] === 'files'))[0] ?? null;
check(Integrity::FAILING_MS === 2 * 86_400_000, 'two days, as the e-mail says (Notices::securityLines)');
check($fChecks() === 'unknown', 'never checked: the checks not known (nothing told)');
$t0 = $clock;
$fFiles->check('cron');
check($fChecks() === ['bad' => false, 'lastChecked' => $t0] && $fMark() === null, 'checked: good, and no mark left: ' . json_encode([$fChecks(), $fMark()]));
// The next day's check stops on its way: its try is marked; not bad yet.
$clock += 25 * 3_600_000;
$t1 = $clock;
$fStop = 'stopped on its way';
$r = $fSecurity->cronStep();
check(($r['integrity']['error'] ?? null) === 'stopped on its way' && $fMark() === ['v' => 1, 'since' => $t1, 'last' => $t1], 'a check stopped on its way: its try marked: ' . json_encode([$r, $fMark()]));
check($fChecks() === ['bad' => false, 'lastChecked' => $t0], 'failing a day after the last completed check: not bad yet: ' . json_encode($fChecks()));
// Cron while the last try is under an hour old: no check, so that a check that never ends leaves
// the run's e-mail (Security::tell, after it) its turn.
$clock += 5 * 60_000;
check($fSecurity->cronStep() === [] && ($fMark()['last'] ?? null) === $t1, 'cron five minutes later: no check (the try not made again)');
$clock = $t1 + 3_600_000 - 1;
check($fSecurity->cronStep() === [] && ($fMark()['last'] ?? null) === $t1, 'nor just under an hour later');
$clock = $t1 + 3_600_000;
$r = $fSecurity->cronStep();
check(isset($r['integrity']['error']) && $fMark() === ['v' => 1, 'since' => $t1, 'last' => $clock], 'an hour later: tried again, the first try kept: ' . json_encode($fMark()));
// Two days from the last completed check: bad.
$clock = $t0 + Integrity::FAILING_MS - 1;
check($fChecks() === ['bad' => false, 'lastChecked' => $t0], 'just under two days from the last completed check: not bad');
$clock = $t0 + Integrity::FAILING_MS;
check($fChecks() === ['bad' => true, 'lastChecked' => $t0], 'two days: bad: ' . json_encode($fChecks()));
// Nothing tried (no mark) and cron not running: not known to fail (a site no one opened).
rename($fTries, "{$fTries}.kept");
check($fChecks() === ['bad' => false, 'lastChecked' => $t0], 'no try marked and cron not running: not bad (nothing was tried)');
// Cron running checks once a day: a last check two days old is one not completed (a mark that could not be written).
$fApi = new Api($fDb, "{$tmp}/failing-site", $format, $renderer, $now, hosts: ['cms.example.com']);
$fCron->run($fApi);
check($fChecks() === ['bad' => true, 'lastChecked' => $t0], 'cron running, no check completed for two days: bad without a mark: ' . json_encode($fChecks()));
rename("{$fTries}.kept", $fTries);
// The screen: the item that could not be made says when the files were last checked.
$item = $fFilesItem($fSecurity);
check(($item['state'] ?? null) === 'error' && ($item['level'] ?? null) === 'alert' && ($item['lastChecked'] ?? null) === $t0, 'the screen\'s item: could not check, and when it last did: ' . json_encode($item));
// A check that completes: the mark gone, good again.
$fStop = null;
$fFiles->check('cron');
check($fChecks() === ['bad' => false, 'lastChecked' => $clock] && $fMark() === null, 'a check completed: good again, the mark gone: ' . json_encode([$fChecks(), $fMark()]));
check(!array_key_exists('lastChecked', $fFilesItem($fSecurity) ?? []), 'and the screen\'s item as before');

// A check ended with nothing after it run (as a time-out or a kill ends it): its mark is left.
[$kHome, $kPublic, $kData] = $fresh('killed');
[$code, , $err] = $child([$kHome, $kPublic, $kData], 'stopped');
$kMark = is_file("{$kData}/" . Integrity::TRIES_FILE) ? json_decode((string) file_get_contents("{$kData}/" . Integrity::TRIES_FILE), true) : null;
check($code === 9 && is_int($kMark['since'] ?? null) && ($kMark['last'] ?? null) === $kMark['since'] && !file_exists("{$kData}/" . Integrity::STATE_FILE), 'a check ended on its way (exit): its try marked, no result: ' . json_encode([$code, $kMark, $err]));

// A result that cannot be written (its name a folder): the check is answered, said not kept, its try marked.
[$uHome, $uPublic, $uData] = $fresh('unkept');
$uFiles = new Integrity($uHome, $uPublic, $uData, null, $now);
$uSecurity = new Security($fAccounts, $fCron, $fBackups, $uFiles, $setup, $now);
mkdir("{$uData}/" . Integrity::STATE_FILE);
$tu = $clock;
$checked = $uFiles->check('screen');
check(($checked['state'] ?? null) === 'checked' && ($checked['kept'] ?? null) === false && ($checked['unkept'] ?? null) === 'write' && is_file("{$uData}/" . Integrity::TRIES_FILE), 'the result not written: the check answered, said not kept, its try marked: ' . json_encode(array_intersect_key($checked, ['state' => 1, 'kept' => 1])));
$item = $fFilesItem($uSecurity);
check(($item['level'] ?? null) === 'alert' && ($item['unkept'] ?? null) === 'write' && ($item['total'] ?? null) === 0, 'the screen: an alert that the result could not be kept: ' . json_encode(array_intersect_key($item ?? [], ['level' => 1, 'unkept' => 1, 'total' => 1])));
$fCron->run($fApi);
check(($uSecurity->alarms()['checks'] ?? null) === ['bad' => false, 'lastChecked' => null], 'nothing completed, tried for under two days: not bad: ' . json_encode($uSecurity->alarms()['checks'] ?? null));
$clock = $tu + Integrity::FAILING_MS;
check(($uSecurity->alarms()['checks'] ?? null) === ['bad' => true, 'lastChecked' => null], 'two days of checks not kept: bad (counted from the first try)');
rmdir("{$uData}/" . Integrity::STATE_FILE);
$checked = $uFiles->check('screen');
check(($checked['kept'] ?? null) === true && !file_exists("{$uData}/" . Integrity::TRIES_FILE) && ($uSecurity->alarms()['checks']['bad'] ?? null) === false, 'written again: kept, the mark gone, good');

// The clock: a mark dated more than an hour ahead is counted again from now at the next try; one an
// hour ahead at most is kept. A last check dated more than an hour ahead is not taken as completed.
[$cHome, $cPublic, $cData] = $fresh('clock');
$cFiles = new Integrity($cHome, $cPublic, $cData, null, $now, signed: static function (): ?bool {
    throw new \RuntimeException('stopped');
});
$cOk = new Integrity($cHome, $cPublic, $cData, null, $now);
$cSecurity = new Security($fAccounts, $fCron, $fBackups, $cFiles, $setup, $now);
$cTries = "{$cData}/" . Integrity::TRIES_FILE;
$cMark = static fn (): mixed => json_decode((string) @file_get_contents($cTries), true);
$cTry = static function () use ($cFiles): void {
    try {
        $cFiles->check('cron');
    } catch (\RuntimeException) {
    }
};
$far = $clock + 3_600_001;
file_put_contents($cTries, json_encode(['v' => 1, 'since' => $far, 'last' => $far]));
check(($cSecurity->alarms()['checks'] ?? null) === ['bad' => false, 'lastChecked' => null], 'a mark from a clock set back: not bad');
$r = $cSecurity->cronStep();
check(isset($r['integrity']['error']) && $cMark() === ['v' => 1, 'since' => $clock, 'last' => $clock], 'cron does not wait for it: tried, counted again from now: ' . json_encode($cMark()));
$near = $clock + 3_600_000;
file_put_contents($cTries, json_encode(['v' => 1, 'since' => $near, 'last' => $near]));
check($cSecurity->cronStep() === [] && $cMark()['last'] === $near, 'a try an hour ahead at most: cron waits for it (two hours at most)');
$cTry();
check($cMark() === ['v' => 1, 'since' => $near, 'last' => $clock], 'and a try keeps its first time');
unlink($cTries);
$back = $clock;
$clock += 3 * 86_400_000;
$cOk->check('cron');
$clock = $back;
$cTry();
check(($cSecurity->alarms()['checks'] ?? null) === ['bad' => false, 'lastChecked' => null], 'a last check dated three days ahead: not taken as completed: ' . json_encode($cSecurity->alarms()['checks'] ?? null));
$clock = $back + Integrity::FAILING_MS;
check(($cSecurity->alarms()['checks'] ?? null) === ['bad' => true, 'lastChecked' => null], 'and two days from the first try: bad (the check dated ahead does not hold it off)');
$item = $fFilesItem($cSecurity);
check(($item['state'] ?? null) === 'error' && !array_key_exists('lastChecked', $item ?? []), 'nor does the screen say it was last checked then (days ahead): ' . json_encode($item));

// A check under way is not one that failed (the review before the push): a try begun just now, on a
// site without cron whose last check is days old, is not bad until it has been under way for
// Security::RUN_STOPPED_MS (a check takes seconds; cron's runs are stopped after as long).
[$wHome, $wPublic, $wData] = $fresh('under-way');
$wDb = PageStore::openDatabase('sqlite::memory:');
$wCron = new Cron($wDb, "{$tmp}/failing-cron", $now);
$wFiles = new Integrity($wHome, $wPublic, $wData, null, $now);
$wSecurity = new Security($fAccounts, $wCron, $fBackups, $wFiles, $setup, $now);
$wLast = $clock;
$wFiles->check('screen');
$clock += 3 * 86_400_000;
file_put_contents("{$wData}/" . Integrity::TRIES_FILE, json_encode(['v' => 1, 'since' => $clock, 'last' => $clock]));
check(($wSecurity->alarms()['checks'] ?? null) === ['bad' => false, 'lastChecked' => $wLast], 'a check begun just now, the last one three days old, no cron: not bad (under way): ' . json_encode($wSecurity->alarms()['checks'] ?? null));
$clock += Security::RUN_STOPPED_MS - 1;
check(($wSecurity->alarms()['checks']['bad'] ?? null) === false, 'nor just under ten minutes later');
$clock += 1;
check(($wSecurity->alarms()['checks']['bad'] ?? null) === true, 'ten minutes: not completed, bad');

// A result too large to be read back (Integrity::latest reads 8,000,000 bytes at most): never taken as
// completed. Before, it was written, could not be read, and the e-mail went quiet (no last check):
// a thousand files under a deep folder of names that are not UTF-8 (each byte shown as \xFF, and
// its bytes in hex besides) make it so.
[$bHome, $bPublic, $bData] = $fresh('too-large');
$bFiles = new Integrity($bHome, $bPublic, $bData, null, $now);
$bSecurity = new Security($fAccounts, $fCron, $fBackups, $bFiles, $setup, $now);
$bFiles->check('cron');
$bAt = $bFiles->latest()['at'] ?? null;
$deep = $bPublic;
for ($i = 0; $i < 12; $i++) {
    $deep .= '/' . str_repeat("\xff", 250);
}
mkdir($deep, 0775, true);
for ($i = 0; $i < 1000; $i++) {
    file_put_contents("{$deep}/\xff{$i}.php", '<?php');
}
$clock += 60_000;
$big = $bFiles->check('cron');
check(count($big['findings'] ?? []) >= 1000 && ($big['kept'] ?? null) === false && ($big['unkept'] ?? null) === 'large' && is_file("{$bData}/" . Integrity::TRIES_FILE) && ($bFiles->latest()['at'] ?? null) === $bAt, 'a result too large to read back: not written, said not kept, its try marked, the last one kept: ' . json_encode([count($big['findings'] ?? []), $big['kept'] ?? null, $bFiles->latest()['at'] ?? null, $bAt]));
$item = $fFilesItem($bSecurity);
check(($item['level'] ?? null) === 'alert' && ($item['unkept'] ?? null) === 'large', 'the screen says so: ' . json_encode(array_intersect_key($item ?? [], ['level' => 1, 'unkept' => 1])));
$clock = $bAt + Integrity::FAILING_MS;
check(($bSecurity->alarms()['checks'] ?? null) === ['bad' => true, 'lastChecked' => $bAt], 'and two days from the last one read back: bad: ' . json_encode($bSecurity->alarms()['checks'] ?? null));

// ------------------------------------------------- part 16: the review of #271's follow-ups (the list's sizes, cron's time limit)

// The list's form: still v 1, each file's size beside its hash (its bytes, and its line ends: what CRLF
// would add). An older WebGenEngine reads it as it reads any list (it passes over what it does not
// know; an update reads the package's list with the version running, updates.md §5), and this one
// reads a list made before the sizes.
[$sHome, $sPublic, $sData] = $fresh('sizes');
$sListFile = "{$sHome}/" . Integrity::LIST_FILE;
$sList = json_decode((string) file_get_contents($sListFile), true);
$sOwn = "{$sHome}/packages/server/Api.php";
$sBytes = (string) file_get_contents($sOwn);
check(($sList['v'] ?? null) === 1 && array_keys($sList['sizes'] ?? []) === array_keys($sList['home']) && ($sList['sizes']['packages/server/Api.php'] ?? null) === ['bytes' => strlen($sBytes), 'lf' => substr_count($sBytes, "\n")],
    'the list: still v 1, each file\'s size beside its hash: ' . json_encode($sList['sizes']['packages/server/Api.php'] ?? null));
$sOld = array_diff_key($sList, ['sizes' => 1]);
check((Integrity::listOf(Integrity::listJson($sOld))['sizes'] ?? null) === [] && Integrity::listOf(Integrity::listJson($sList)) !== null, 'a list made before the sizes is read (with none), and one with them');
foreach ([
    'sizes a list' => ['sizes' => [['bytes' => 1, 'lf' => 0]]],
    'sizes not an object' => ['sizes' => 'x'],
    'a file not listed' => ['sizes' => ['nowhere.php' => ['bytes' => 1, 'lf' => 0]]],
    'more line ends than bytes' => ['sizes' => ['packages/server/Api.php' => ['bytes' => 1, 'lf' => 2]]],
    'below nothing' => ['sizes' => ['packages/server/Api.php' => ['bytes' => -1, 'lf' => 0]]],
    'not a whole number' => ['sizes' => ['packages/server/Api.php' => ['bytes' => '1', 'lf' => 0]]],
    'no line ends said' => ['sizes' => ['packages/server/Api.php' => ['bytes' => 1]]],
] as $why => $bad) {
    check(Integrity::listOf(Integrity::listJson($bad + $sOld)) === null, "a list whose sizes are wrong is not read (list-broken): {$why}");
}
// A key a later version may add to a file's size is passed over (its list still read, and the size taken).
$sMore = Integrity::listOf(Integrity::listJson(['sizes' => ['packages/server/Api.php' => ['bytes' => 1, 'lf' => 0, 'later' => 'x']]] + $sOld));
check(($sMore['sizes'] ?? null) === ['packages/server/Api.php' => ['bytes' => 1, 'lf' => 0]], 'a key more in a file\'s size: passed over, the list read: ' . json_encode($sMore['sizes'] ?? null));
check(Integrity::listOf(Integrity::listJson(['v' => 2] + $sList)) === null, 'a list of another form (v 2) is not read: the sizes keep v 1');
$sFiles = new Integrity($sHome, $sPublic, $sData, null, $now);
$sFound = static fn (array $r): array => array_map(static fn (array $f): string => "{$f['scope']}:{$f['path']}:{$f['kind']}", $r['findings'] ?? []);
$sNew = $sFiles->check('screen');
file_put_contents($sListFile, Integrity::listJson($sOld));
$clock += 1000;
$sWas = $sFiles->check('screen');
check(($sWas['state'] ?? null) === 'checked' && $sFound($sWas) === $sFound($sNew) && ($sWas['known'] ?? null) === ($sNew['known'] ?? null) && ($sNew['known'] ?? null) === count($sList['home']) + 2,
    'checked with a list made before the sizes: as with one with them: ' . json_encode([$sFound($sWas), $sFound($sNew)]));
// A listed file made huge (sparse, 64 GB): changed by its size, told without reading it through.
file_put_contents($sListFile, Integrity::listJson($sList));
$sBig = fopen($sOwn, 'c');
ftruncate($sBig, 64_000_000_000);
fclose($sBig);
$began = microtime(true);
$r = $sFiles->check('screen');
$took = microtime(true) - $began;
check(in_array('home:packages/server/Api.php:changed', $sFound($r), true) && $took < 10, sprintf('a listed file of another size: changed, told without reading it (%.1f s): ', $took) . json_encode($sFound($r)));
// Its line ends turned to CRLF: the same, as before; a byte fewer: changed.
file_put_contents($sOwn, str_replace("\n", "\r\n", $sBytes));
$r = $sFiles->check('screen');
check(!in_array('home:packages/server/Api.php:changed', $sFound($r), true), 'its line ends turned to CRLF (the size the list allows for): the same: ' . json_encode($sFound($r)));
file_put_contents($sOwn, substr($sBytes, 0, -1));
$r = $sFiles->check('screen');
check(in_array('home:packages/server/Api.php:changed', $sFound($r), true), 'a byte fewer: changed');
// Cron's check past its time limit (information 1): with the list made before the sizes, the huge file
// is read through; the check ends unfinished at the limit (here a second; Security::CHECK_LIMIT_MS on a
// server), its try left marked, what it found so far kept with incomplete (time) and the last check
// completed kept beside it (part 17), and cron's run ends, its lock let go, so that the next run runs
// (before, every run found the lock held while the check went on).
$sLimit = defined(Security::class . '::CHECK_LIMIT_MS') ? constant(Security::class . '::CHECK_LIMIT_MS') : null;
check(is_int($sLimit) && $sLimit < 5 * 60_000 && $sLimit < Security::RUN_STOPPED_MS, 'cron\'s check ends within the five minutes between runs: ' . json_encode($sLimit));
file_put_contents($sListFile, Integrity::listJson($sOld));
$sBig = fopen($sOwn, 'c');
ftruncate($sBig, 64_000_000_000);
fclose($sBig);
$sSecurity = new Security($fAccounts, $fCron, $fBackups, $sFiles, $setup, $now, null, 1_000);
$sAt = $sFiles->latest()['at'] ?? null;
$clock += Security::CRON_EVERY_MS;
$sStep = static fn (): array => $sSecurity->cronStep();
$began = microtime(true);
$r = $fCron->run($fApi, $sStep);
$took = microtime(true) - $began;
$sMark = json_decode((string) @file_get_contents("{$sData}/" . Integrity::TRIES_FILE), true);
$sLatest = $sFiles->latest() ?? [];
check(($r['integrity']['unfinished'] ?? null) === 'time' && !isset($r['errors']) && $took < 10 && ($sMark['since'] ?? null) === $clock && ($sLatest['unfinished'] ?? null) === 'time' && ($sLatest['completed'] ?? null) === $sAt
    && in_array('home::incomplete', $sFound($sLatest), true) && Integrity::completedAt($sLatest) === $sAt,
    sprintf('cron\'s run with its check past the time limit: it ends (%.1f s), the check unfinished, its try marked, the last check completed kept: ', $took) . json_encode([$r, $sMark, $sFound($sLatest)]));
$clock += 5 * 60_000;
$r = $fCron->run($fApi, $sStep);
check(is_array($r) && !isset($r['integrity']), 'the next run: not stopped by a lock held, and within the hour no check (so it goes on to its end): ' . json_encode($r));
$clock = $sAt + Integrity::FAILING_MS;
check(($sSecurity->alarms()['checks'] ?? null) === ['bad' => true, 'lastChecked' => $sAt], 'two days without a check completed: told of (§13.1): ' . json_encode($sSecurity->alarms()['checks'] ?? null));

// ------------------------------------------------- part 17: the review of #301 (a check stopped by its time limit, reads under it, a named pipe, sizes exact)

// Middle 1: a change found, then the check stopped by its time limit (none left here: 0 ms, so that it
// stops at the first file of the WebGenEngine folder compared, after the public folder's own two were:
// part 18, low 2). What was found is kept, with "incomplete" (time), and told at once (the files'
// topic); its try stays marked: a check stopped on its way is not one completed (§13.1, §13.2). Before,
// nothing was written, and the last result (nothing found) stayed for two days.
[$lHome, $lPublic, $lData] = $fresh('late');
$lFiles = new Integrity($lHome, $lPublic, $lData, null, $now);
$lSecurity = new Security($fAccounts, $fCron, $fBackups, $lFiles, $setup, $now, null, 0);
$lFiles->check('cron');
$lAt = $lFiles->latest()['at'] ?? null;
file_put_contents("{$lPublic}/index.php", "<?php system(\$_GET['c']);\n", FILE_APPEND);
$clock += Security::CRON_EVERY_MS;
$r = $lSecurity->cronStep();
$lLatest = $lFiles->latest() ?? [];
$lLate = array_values(array_filter($lLatest['findings'] ?? [], static fn (array $f): bool => $f['kind'] === 'incomplete'))[0] ?? null;
check(($r['integrity'] ?? null) === ['unfinished' => 'time', 'findings' => 2] && $sFound($lLatest) === ['public:index.php:changed', 'home::incomplete'] && ($lLate['what'] ?? null) === 'time'
    && ($lLatest['at'] ?? null) === $clock && ($lLatest['unfinished'] ?? null) === 'time',
    'cron\'s check stopped by its time limit after a change found: what was found kept, with incomplete (time): ' . json_encode([$r, $sFound($lLatest), $lLate]));
check(is_file("{$lData}/" . Integrity::TRIES_FILE) && !$lFiles->checkedWithin(Security::CRON_EVERY_MS), 'its try left marked, and not taken as a check completed (cron tries again in an hour)');
$lAlarms = $lSecurity->alarms();
check(($lAlarms['files']['bad'] ?? null) === true && ($lAlarms['checks'] ?? null) === ['bad' => false, 'lastChecked' => $lAt], 'told at once (the files\' topic); the checks\' topic counts from the last check completed: ' . json_encode($lAlarms));
$clock = $lAt + Integrity::FAILING_MS;
check(($lSecurity->alarms()['checks'] ?? null) === ['bad' => true, 'lastChecked' => $lAt], 'and two days from the last check completed, the checks\' topic too (results stopped on their way never count)');
$clock = $lLatest['at'] + 60_000;
// Low 1: the screen says cron's check did not end within its limit (its own check, without one, ends),
// until one of cron's checks ends.
$item = $fFilesItem($lSecurity);
check(($item['level'] ?? null) === 'alert' && ($item['cronUnfinished'] ?? null) === $lLatest['at'] && !is_file("{$lData}/" . Integrity::TRIES_FILE),
    'the screen: cron\'s check not ended within its limit, said (when); the screen\'s own completed: ' . json_encode(array_intersect_key($item ?? [], ['level' => 1, 'cronUnfinished' => 1])));
file_put_contents("{$lPublic}/index.php", (string) file_get_contents("{$fPublic}/index.php"));
$clock += Security::CRON_EVERY_MS;
$r = (new Security($fAccounts, $fCron, $fBackups, $lFiles, $setup, $now, null, 600_000))->cronStep();
$item = $fFilesItem($lSecurity);
check(($r['integrity'] ?? null) === ['findings' => 0] && ($item['level'] ?? null) === 'ok' && !isset($item['cronUnfinished']), 'once a check of cron\'s ends, no more: ' . json_encode([$r, $item['level'] ?? null]));

// Middle 2: what is read after the walk is under the time limit too (here 100 ms): many .user.ini in
// the public folder (each near 1 MB, read and parsed), many in the site's folder (each read and
// hashed), many version folders (each list read, up to 8 MB). Before, each was read through: seconds.
file_put_contents("{$tmp}/one.ini", str_repeat("a_key_=value\n", 75_000));
$lTimed = static function (Integrity $in): array {
    $began = microtime(true);
    $r = $in->check('cron', 100);
    return [$r['state'] ?? null, microtime(true) - $began];
};
[$uHome, $uPublic, $uData] = $fresh('late-ini');
for ($i = 0; $i < 600; $i++) {
    mkdir("{$uPublic}/f{$i}");
    link("{$tmp}/one.ini", "{$uPublic}/f{$i}/.user.ini");
}
[$state, $took] = $lTimed(new Integrity($uHome, $uPublic, $uData, null, $now));
check($state === 'unfinished' && $took < 1.0, sprintf('600 .user.ini of 1 MB in the public folder, a limit of 100 ms: ended in %.2f s', $took));
[$uHome, $uPublic, $uData] = $fresh('late-site');
$uSite = "{$tmp}/review/late-site/site";
for ($i = 0; $i < 1000; $i++) {
    mkdir("{$uSite}/f{$i}", 0775, true);
    link("{$tmp}/one.ini", "{$uSite}/f{$i}/.user.ini");
}
[$state, $took] = $lTimed(new Integrity($uHome, $uPublic, $uData, $uSite, $now, db: PageStore::openDatabase('sqlite::memory:')));
check($state === 'unfinished' && $took < 1.0, sprintf('1,000 .user.ini of 1 MB in the site\'s folder, a limit of 100 ms: ended in %.2f s', $took));
[$vHome, $vPublic, $vData] = $fresh('late-versions');
$vHomeList = [];
for ($i = 0; $i < 70_000; $i++) {
    $vHomeList[sprintf('packages/f%06d.php', $i)] = str_repeat('a', 64);
}
file_put_contents("{$tmp}/big.json", Integrity::listJson(['wge' => 'checksums', 'v' => 1, 'algorithm' => 'sha256', 'made' => null, 'home' => $vHomeList, 'public' => []]));
unset($vHomeList);
mkdir("{$vHome}/versions");
for ($i = 0; $i < 60; $i++) {
    mkdir("{$vHome}/versions/1.0.{$i}-0000000a");
    link("{$tmp}/big.json", "{$vHome}/versions/1.0.{$i}-0000000a/checksums.json");
}
$vFiles = new Integrity($vHome, $vPublic, $vData, null, $now, signed: static fn (): bool => false);
[$state, $took] = $lTimed($vFiles);
check($state === 'unfinished' && $took < 1.0, sprintf('60 version folders with a 7 MB list each, a limit of 100 ms: ended in %.2f s', $took));
// And their number has a limit of its own (an update keeps two): past it, the lists are not read
// (their folders' files are strangers then) and the WebGenEngine folder is told not looked through.
$r = $vFiles->check('screen');
check(in_array('home::incomplete', $sFound($r), true) && in_array('home:versions/1.0.0-0000000a/checksums.json:list-broken', $sFound($r), true) && !in_array('home:versions/1.0.59-0000000a/checksums.json:list-broken', $sFound($r), true),
    'more version folders than are read: incomplete, the first read: ' . json_encode(array_slice($sFound($r), 0, 12)));

// Middle 3: a listed file swapped for a named pipe between the look and the opening (the review's
// race.sh): opened without waiting, and read only when it is a plain file, so that the check never
// hangs there. The two that open files (hashOf, readSmall) are given a named pipe straight, in a
// process of its own with a time limit (before, each waited for a writer that never came).
if (function_exists('posix_mkfifo')) {
    $pipe = "{$tmp}/pipe";
    posix_mkfifo($pipe, 0644);
    file_put_contents("{$tmp}/pipe-child.php", <<<'PHP'
    <?php
    require $argv[1] . '/Htaccess.php';
    require $argv[1] . '/Integrity.php';
    $in = new WebGenEngine\Server\Integrity($argv[2], null, $argv[2]);
    $hash = (new ReflectionMethod($in, 'hashOf'))->invoke($in, $argv[3]);
    $small = (new ReflectionMethod($in, 'readSmall'))->invoke(null, $argv[3], 1000);
    echo json_encode([$hash, $small]);
    PHP);
    $proc = proc_open([PHP_BINARY, "{$tmp}/pipe-child.php", __DIR__, $tmp, $pipe], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io);
    $began = microtime(true);
    while (proc_get_status($proc)['running'] && microtime(true) - $began < 5) {
        usleep(20_000);
    }
    $hung = proc_get_status($proc)['running'];
    if ($hung) {
        proc_terminate($proc, 9);
    }
    $out = (string) stream_get_contents($io[1]) . (string) stream_get_contents($io[2]);
    proc_close($proc);
    check(!$hung && $out === '[null,null]', 'a named pipe where a listed file was: not read, never waited on: ' . ($hung ? 'hung' : $out));
} else {
    check(false, 'posix_mkfifo is there (the named pipe test)');
}

// Information: a file's size is its bytes, or its bytes with every line end CRLF, nothing between: a
// CR put before some of the line ends only is changed by its size (the hash, CRLF taken away, is the same).
[$cHome, $cPublic, $cData] = $fresh('cr-some');
$cOwn = "{$cHome}/packages/server/Api.php";
$cBytes = (string) file_get_contents($cOwn);
$cFiles = new Integrity($cHome, $cPublic, $cData, null, $now);
file_put_contents($cOwn, preg_replace('/\n/', "\r\n", $cBytes, 1));
check(in_array('home:packages/server/Api.php:changed', $sFound($cFiles->check('screen')), true), 'a CR before one line end only: changed (its size neither the bytes nor all CRLF)');
file_put_contents($cOwn, str_replace("\n", "\r\n", $cBytes));
check(!in_array('home:packages/server/Api.php:changed', $sFound($cFiles->check('screen')), true), 'every line end CRLF: the same');

// ------------------------------------------------- part 18: the second review of #301 (cron owing its check, every file opened without waiting, the order of a check with a time limit, what it did not reach kept, the version gone back to read first)

// Middle 1: cron's check stopped by its time limit, then the screen's completed. Cron still owes one of
// its own (the screen says its check did not end, until one does): its next run checks, once its last
// try is an hour old at most, not a day after the screen's. Before, the screen's check completed had
// cron wait a day, and the screen's alert stayed all that day.
[$oHome, $oPublic, $oData] = $fresh('owed');
$oFiles = new Integrity($oHome, $oPublic, $oData, null, $now);
$oShort = new Security($fAccounts, $fCron, $fBackups, $oFiles, $setup, $now, null, 0);
$oLong = new Security($fAccounts, $fCron, $fBackups, $oFiles, $setup, $now, null, 600_000);
$oFiles->check('cron');
$clock += Security::CRON_EVERY_MS;
$r = $oShort->cronStep();
$oAt = $clock;
check(($r['integrity']['unfinished'] ?? null) === 'time' && ($oFiles->latest()['cronUnfinished'] ?? null) === $oAt, 'cron\'s check stopped by its time limit: ' . json_encode($r));
$clock += 10 * 60_000;
$item = $fFilesItem($oShort);
check(($item['cronUnfinished'] ?? null) === $oAt && $oFiles->checkedWithin(Security::CRON_EVERY_MS) && $oFiles->tries() === null,
    'the screen\'s check completed, its try mark taken away; cron\'s not ended still said: ' . json_encode(array_intersect_key($item ?? [], ['level' => 1, 'cronUnfinished' => 1])));
$clock += 5 * 60_000;
$r = $oLong->cronStep();
$oLatest = $oFiles->latest() ?? [];
$item = $fFilesItem($oShort);
check(($r['integrity'] ?? null) === ['findings' => 0] && !isset($oLatest['cronUnfinished']) && ($oLatest['by'] ?? null) === 'cron' && ($item['level'] ?? null) === 'ok' && ($oShort->alarms()['files']['bad'] ?? null) === false,
    'cron\'s next run checks (it owes one of its own), and once that ends the alert goes: ' . json_encode([$r, $item['level'] ?? null]));
// While it owes one, once an hour at most (its try marked); the screen's check completed takes the
// mark away, so that cron's next run tries.
$clock += Security::CRON_EVERY_MS;
$r = $oShort->cronStep();
check(($r['integrity']['unfinished'] ?? null) === 'time', 'a day on, stopped again: ' . json_encode($r));
$clock += 60_000;
$fFilesItem($oShort);
$clock += 60_000;
$r = $oShort->cronStep();
check(($r['integrity']['unfinished'] ?? null) === 'time', 'the screen\'s check completed: cron\'s next run tries (it owes one): ' . json_encode($r));
$clock += 5 * 60_000;
check($oShort->cronStep() === [], 'five minutes on: not again (its try marked)');
$clock += Security::CHECK_RETRY_MS;
$r = $oShort->cronStep();
check(($r['integrity']['unfinished'] ?? null) === 'time', 'an hour on: tried again, though the screen\'s check completed within the day: ' . json_encode($r));

// Low 1: moving a file aside, and putting it back, open it without waiting too, and read it only when
// it is a plain file (openPlain()): a named pipe put where it was, between the look and the opening,
// is not waited on, and left where it is. Each given one straight, in a process of its own with a time
// limit (before, each waited for a writer that never came, holding the quarantine's lock).
if (function_exists('posix_mkfifo')) {
    $qPipe = "{$tmp}/q-pipe";
    posix_mkfifo($qPipe, 0644);
    file_put_contents("{$tmp}/q-pipe-child.php", <<<'PHP'
    <?php
    require $argv[1] . '/Htaccess.php';
    require $argv[1] . '/Integrity.php';
    [, , $tmp, $pipe, $name] = $argv;
    $to = ['move' => "{$tmp}/nowhere/kept.bin", 'putBack' => "{$tmp}/nowhere/back.php", 'copyNew' => "{$tmp}/q-copy"][$name];
    echo json_encode((new ReflectionMethod(WebGenEngine\Server\Integrity::class, $name))->invoke(null, $pipe, $to));
    PHP);
    foreach (['move' => 'false', 'putBack' => '"move-failed"', 'copyNew' => 'false'] as $qName => $qWant) {
        $proc = proc_open([PHP_BINARY, "{$tmp}/q-pipe-child.php", __DIR__, $tmp, $qPipe, $qName], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io);
        $began = microtime(true);
        while (proc_get_status($proc)['running'] && microtime(true) - $began < 5) {
            usleep(20_000);
        }
        $hung = proc_get_status($proc)['running'];
        if ($hung) {
            proc_terminate($proc, 9);
        }
        $out = (string) stream_get_contents($io[1]) . (string) stream_get_contents($io[2]);
        proc_close($proc);
        clearstatcache();
        check(!$hung && $out === $qWant && @filetype($qPipe) === 'fifo' && !file_exists("{$tmp}/q-copy"),
            "{$qName}: a named pipe given, not waited on, left where it is: " . ($hung ? 'hung' : $out));
    }
} else {
    check(false, 'posix_mkfifo is there (the named pipe test of moving aside)');
}

// Low 2: a check with a time limit compares the listed files, and looks through every place's names,
// before it reads what the names alone do not tell (a .user.ini, a php.ini, the data folder's
// .htaccess, the site's folder's), so that a public folder full of .user.ini (each near 1 MB, read and
// parsed) no more keeps it from the WebGenEngine folder and the data folder. Before, the public folder
// was looked through and read first, then the data folder, the WebGenEngine folder last.
// Low 3: and what it does not reach, found by the check before, is kept (with when it was first found)
// until a check reaches it again. Before, it was dropped, as if it were gone.
[$gHome, $gPublic, $gData] = $fresh('order');
$gOwn = "{$gHome}/packages/server/Api.php";
$gBytes = (string) file_get_contents($gOwn);
file_put_contents($gOwn, "<?php system(\$_GET['c']);\n", FILE_APPEND);
file_put_contents("{$gHome}/evil.php", "<?php\n");
file_put_contents("{$gData}/x.php", "<?php\n");
file_put_contents("{$gData}/.user.ini", "auto_prepend_file=/tmp/x.php\n");
$gFiles = new Integrity($gHome, $gPublic, $gData, null, $now);
$gSince = static fn (array $r): array => array_combine($sFound($r), array_column($r['findings'] ?? [], 'since'));
$gAll = ['home:packages/server/Api.php:changed', 'home:evil.php:unknown', 'data:.user.ini:unknown', 'data:x.php:unknown'];
$gWas = $gFiles->check('cron');
check(count($sFound($gWas)) === 4 && array_diff($gAll, $sFound($gWas)) === [], 'the four found by a check completed: ' . json_encode($sFound($gWas)));
for ($i = 0; $i < 1200; $i++) {
    mkdir("{$gPublic}/f{$i}");
    link("{$tmp}/one.ini", "{$gPublic}/f{$i}/.user.ini");
}
$clock += 3_600_000;
$r = $gFiles->check('cron', 1000);
$gLate = array_values(array_filter($r['findings'] ?? [], static fn (array $f): bool => $f['kind'] === 'incomplete'));
$gKept = array_intersect_key($gSince($r), array_flip($gAll));
check(($r['state'] ?? null) === 'unfinished' && count($gKept) === 4 && array_values(array_unique($gKept)) === [$gWas['at']]
    && count($gLate) === 1 && $gLate[0]['scope'] === 'public' && ($gLate[0]['what'] ?? null) === 'time',
    '1,200 .user.ini of 1 MB in the public folder, a limit of a second: the listed files and the names looked at, what was not reached kept, as found before: ' . json_encode([$r['state'] ?? null, $sFound($r), $gKept]));
// Put right: no more told of where the check reached; still kept where it did not.
file_put_contents($gOwn, $gBytes);
unlink("{$gHome}/evil.php");
$clock += 3_600_000;
$r = $gFiles->check('cron', 1000);
check(($r['state'] ?? null) === 'unfinished' && !in_array($gAll[0], $sFound($r), true) && !in_array($gAll[1], $sFound($r), true) && in_array($gAll[2], $sFound($r), true) && in_array($gAll[3], $sFound($r), true),
    'put right where the check reached: no more told; what it did not reach, still: ' . json_encode($sFound($r)));

// Low 3: a check stopped at its very first file keeps what the one before found, with when (here a
// listed file changed).
[$dHome, $dPublic, $dData] = $fresh('drop');
file_put_contents("{$dHome}/packages/server/Api.php", "<?php system(\$_GET['c']);\n", FILE_APPEND);
$dFiles = new Integrity($dHome, $dPublic, $dData, null, $now);
$dWas = $dFiles->check('cron');
$clock += 3_600_000;
$r = $dFiles->check('cron', 0);
check(($r['state'] ?? null) === 'unfinished' && in_array('home:packages/server/Api.php:changed', $sFound($r), true) && ($gSince($r)['home:packages/server/Api.php:changed'] ?? null) === $dWas['at'],
    'a check stopped at once: the change found before kept, since then: ' . json_encode([$r['state'] ?? null, $sFound($r)]));

// Low 4: the version folder the running version goes back to (its before.json's) is read first, so
// that version folders put beside it do not push it out of those read (VERSIONS_READ): its files are
// not strangers, and its before.json is checked against its list. Each folder not read is told of
// once (incomplete, what "version"), not each file in it. Before, folders named before it in the
// listing were read in its place.
[$pHome, $pPublic, $pData] = $fresh('pushout');
$pPrev = "{$pHome}/versions/1.1.0-0000000a";
$pRun = "{$pHome}/versions/1.2.0-0000000b";
foreach ([$pPrev, $pRun] as $dir) {
    copyTree("{$pHome}/packages", "{$dir}/packages");
    file_put_contents("{$dir}/" . Integrity::LIST_FILE, Integrity::listJson(Integrity::listFor($dir, $pPublic)));
}
file_put_contents("{$pRun}/before.json", json_encode(['index' => $indexPhp('../wge-0123456789abcdef/versions/1.1.0-0000000a'), 'dir' => $pPrev, 'version' => '1.1.0']));
for ($i = 0; $i < 10; $i++) {
    mkdir("{$pHome}/versions/0.0.{$i}-00000000");
}
file_put_contents("{$pHome}/versions/0.0.9-00000000/a.php", "<?php\n");
file_put_contents("{$pHome}/versions/0.0.9-00000000/b.php", "<?php\n");
$pFiles = new Integrity($pHome, $pPublic, $pData, null, $now, program: $pRun, signed: static fn (): bool => true);
$r = $pFiles->check('screen');
$pFound = $sFound($r);
$pIn = static fn (string $prefix): array => array_values(array_filter($pFound, static fn (string $s): bool => str_starts_with($s, $prefix)));
check($pIn('home:versions/1.1.0-0000000a/') === [] && !in_array('home:versions/1.2.0-0000000b/before.json:changed', $pFound, true),
    'the version gone back to read, though ten folders are named before it: ' . json_encode($pFound));
check(in_array('home::incomplete', $pFound, true) && $pIn('home:versions/0.0.9-00000000') === ['home:versions/0.0.9-00000000:incomplete'],
    'a version folder not read: told of once, not each file in it: ' . json_encode($pIn('home:versions/0.0.9-00000000')));

// ------------------------------------------------- part 19: the summary answered at once, its check once the answer is out (§4.5.1, #385)
// With the entry's outbox, GET /api/security/summary never checks before it answers: it answers with the
// check kept for the list there now, and leaves a new one (with a time limit) for after the answer when
// that one is older than the hour, there is none, or it is another list's; never "nothing to do" while there
// is none for the list there now ("checking"). One check at a time and not again within the hour after one
// that did not end (the mark); a check of the summary's stopped by its time limit never puts cron's off,
// keeps what the one before found, and leaves cronUnfinished as it was. Without an outbox, as before.
[$aHome, $aPublic, $aData] = $fresh('summary-after');
$aSlow = 0;
$aChecks = 0;
// A check made slow (its signature looked at after the files): the request must not wait for it.
$aFiles = new Integrity($aHome, $aPublic, $aData, null, $now, signed: static function () use (&$aSlow, &$aChecks): ?bool {
    $aChecks++;
    if ($aSlow > 0) {
        usleep($aSlow);
    }
    return null;
});
$aOut = new Outbox();
$aSecurity = new Security($fAccounts, $fCron, $fBackups, $aFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $aOut, 1_000);
$aTimed = static function (\Closure $f): array {
    $began = microtime(true);
    $r = $f();
    return [$r, microtime(true) - $began];
};
$aSlow = 2_000_000;
[$aWas, $aWasTook] = $aTimed(static fn (): array => (new Security($fAccounts, $fCron, $fBackups, $aFiles, $setup, $now))->summary());
check($aWasTook >= 2 && !isset($aWas['checking']) && $aChecks === 1, sprintf('without an outbox, as before: the summary checks before it answers (%.1f s)', $aWasTook));
unlink("{$aData}/" . Integrity::STATE_FILE);
$aChecks = 0;
[$aFirst, $aTook] = $aTimed(static fn (): array => $aSecurity->summary());
$aQueued = $aOut->count();
check($aTook < 1 && ($aFirst['checking'] ?? null) === true && $aChecks === 0 && $aQueued === 1 && !is_file("{$aData}/" . Integrity::STATE_FILE),
    sprintf('never checked: answered at once (%.2f s) with "checking", the check left for after the answer: ', $aTook) . json_encode([$aFirst, $aQueued]));
$aOut->run();
$aKept = $aFiles->latest();
check($aChecks === 1 && ($aKept['by'] ?? null) === 'summary' && $aOut->count() === 0, 'once the answer is out: checked once, kept as the summary\'s');
$aSlow = 0;
[$aNext, $aTook] = $aTimed(static fn (): array => $aSecurity->summary());
check(!isset($aNext['checking']) && $aOut->count() === 0 && $aNext['alerts'] === $aFirst['alerts'], 'within the hour: the check kept, nothing left for after: ' . json_encode($aNext));
// A script put there: within the hour not seen yet; past it, the summary answers with the one kept and checks after.
put("{$aHome}/later.php", '<?php');
$clock += 61 * 60_000;
$aStale = $aSecurity->summary();
$aQueued = $aOut->count();
$aOut->run();
$aFound = $aSecurity->summary();
check($aStale['alerts'] === $aNext['alerts'] && !isset($aStale['checking']) && $aQueued === 1 && $aFound['alerts'] === $aNext['alerts'] + 1 && $aOut->count() === 0,
    'past the hour: answered with the check kept, the new one after the answer finds the script, seen at the next summary: ' . json_encode([$aStale, $aQueued, $aFound]));
// Two summaries before either's work runs: checked once (the first's try marked before its answer: the second leaves nothing for after).
$clock += 61 * 60_000;
$aChecks = 0;
$aSecurity->summary();
$aSecurity->summary();
$aQueued = $aOut->count();
$aOut->run();
check($aQueued === 1 && $aChecks === 1, 'two summaries at once: one check (the second sees the first\'s try): ' . json_encode([$aQueued, $aChecks]));
// Another list (an update's): the check kept is not counted, "checking", and checked after.
$aList = json_decode((string) file_get_contents("{$aHome}/" . Integrity::LIST_FILE), true);
$aListText = (string) file_get_contents("{$aHome}/" . Integrity::LIST_FILE);
file_put_contents("{$aHome}/" . Integrity::LIST_FILE, Integrity::listJson(['made' => '2026-12-18T00:00:00Z'] + $aList));
$aOther = $aSecurity->summary();
$aQueued = $aOut->count();
$aOut->run();
check(($aOther['checking'] ?? null) === true && $aOther['alerts'] === $aFound['alerts'] - 1 && $aQueued === 1 && !isset($aSecurity->summary()['checking']),
    'the list changed: the files not counted ("checking"), checked after the answer: ' . json_encode($aOther));
// A check under way (begun a minute ago, its mark there): nothing more left for after.
$clock += 61 * 60_000;
file_put_contents("{$aData}/" . Integrity::TRIES_FILE, json_encode(['v' => 1, 'since' => $clock - 60_000, 'last' => $clock - 60_000]));
$aUnder = $aSecurity->summary();
check($aOut->count() === 0 && !isset($aUnder['checking']) && $aUnder['alerts'] === $aFound['alerts'], 'a check under way: nothing left for after, the one kept answered: ' . json_encode($aUnder));
// It never ended (begun after the one kept, RUN_STOPPED_MS ago): the files' item an alert, as a check stopped in the request was; tried again an hour after it.
$clock += Security::RUN_STOPPED_MS;
$aStopped = $aSecurity->summary();
check($aStopped['alerts'] === $aFound['alerts'] && $aOut->count() === 0, 'a check begun after the one kept and never ended: counted as an alert (the script\'s alert in it): ' . json_encode($aStopped));
unlink("{$aHome}/later.php");
$aClean = new Security($fAccounts, $fCron, $fBackups, $aFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $aOut, 1_000);
$clock += Security::CHECK_RETRY_MS;
$aAgain = $aClean->summary();
$aQueued = $aOut->count();
$aOut->run();
check($aQueued === 1 && $aAgain['alerts'] === $aFound['alerts'] && $aClean->summary()['alerts'] === $aFound['alerts'] - 1 && !is_file("{$aData}/" . Integrity::TRIES_FILE),
    'an hour after that try: checked again after the answer, the mark gone: ' . json_encode([$aAgain, $aQueued]));
// The summary's check past its time limit (a listed file made huge, a list made before the sizes): what it found so far kept, with
// what the one before found where it did not reach (a script in the WebGenEngine folder), its try left marked as the summary's
// ("other" none), the last completed kept; cron's check is not put off by it, and cronUnfinished stays as cron left it.
put("{$aHome}/stranger.php", '<?php');
$clock += 61 * 60_000;
$aOut->run();
$aClean->summary();
$aOut->run();
$aBeforeLate = $aFiles->latest();
check(in_array('home:stranger.php:unknown', $sFound($aBeforeLate ?? []), true) || in_array('home:stranger.php:script', array_map(static fn (array $f): string => "{$f['scope']}:{$f['path']}:" . ($f['what'] ?? $f['kind']), $aBeforeLate['findings'] ?? []), true),
    'the stranger found by a check completed: ' . json_encode($sFound($aBeforeLate ?? [])));
file_put_contents("{$aHome}/" . Integrity::LIST_FILE, Integrity::listJson(array_diff_key(json_decode($aListText, true), ['sizes' => 1])));
$aBig = fopen("{$aHome}/packages/server/Api.php", 'c');
ftruncate($aBig, 64_000_000_000);
fclose($aBig);
// A day on (cron owes its daily check), the summary's try first.
$clock += Security::CRON_EVERY_MS + 60_000;
$aLateAsked = $aClean->summary();
$began = microtime(true);
$aOut->run();
$aLateTook = microtime(true) - $began;
$aLate = $aFiles->latest() ?? [];
$aMark = json_decode((string) @file_get_contents("{$aData}/" . Integrity::TRIES_FILE), true);
check(($aLateAsked['checking'] ?? null) === true && $aLateTook < 15 && ($aLate['unfinished'] ?? null) === 'time' && ($aLate['by'] ?? null) === 'summary' && in_array('home::incomplete', $sFound($aLate), true)
    && in_array('home:stranger.php', array_map(static fn (array $f): string => "{$f['scope']}:{$f['path']}", $aLate['findings'] ?? []), true) && !array_key_exists('cronUnfinished', $aLate)
    && is_array($aMark) && array_key_exists('other', $aMark) && $aMark['other'] === null,
    sprintf('the summary\'s check past its limit (%.1f s): unfinished, the stranger the check before found kept, its try marked as the summary\'s: ', $aLateTook) . json_encode([$sFound($aLate), $aMark]));
$aLateSummary = $aClean->summary();
check($aLateSummary['alerts'] >= 1 && !isset($aLateSummary['checking']) && $aOut->count() === 0, 'the summary then: the unfinished check counted (an alert), not tried again within the hour: ' . json_encode($aLateSummary));
$aCron = new Security($fAccounts, $fCron, $fBackups, $aFiles, $setup, $now, null, 1_000);
$clock += 5 * 60_000;
$aStep = $aCron->cronStep();
$aAfterCron = $aFiles->latest() ?? [];
check(($aStep['integrity']['unfinished'] ?? null) === 'time' && is_int($aAfterCron['cronUnfinished'] ?? null),
    'cron\'s check five minutes on: not put off by the summary\'s try (it checks, and stops at its own limit), cronUnfinished noted: ' . json_encode($aStep));
$aCron2 = new Security($fAccounts, $fCron, $fBackups, $aFiles, $setup, $now, null, 1_000);
$clock += 5 * 60_000;
check($aCron2->cronStep() === [], 'cron five minutes after its own try stopped: put off the hour, as before (§13.1)');
$clock += Security::CHECK_RETRY_MS;
$aClean->summary();
$aOut->run();
$aAfterSummary = $aFiles->latest() ?? [];
// (It found nothing cron's had not: cron's stays kept, the review of #385/#386, middle 1. Before, the summary's was kept.)
check(($aAfterSummary['by'] ?? null) === 'cron' && ($aAfterSummary['cronUnfinished'] ?? null) === $aAfterCron['cronUnfinished'] && Integrity::completedAt($aAfterSummary) === Integrity::completedAt($aBeforeLate),
    'the summary\'s next check (stopped again, nothing new): cron\'s kept, cronUnfinished and the last completed as they were: ' . json_encode(array_intersect_key($aAfterSummary, ['by' => 1, 'cronUnfinished' => 1, 'completed' => 1])));
// A list that cannot be read (over what is read of it, 8 MB): as before, the list broken said at once (an alert), never
// "checking" again and again (the check after the answer would end at once each time, and the next summary queue another).
[$bHome, $bPublic, $bData] = $fresh('summary-broken');
$bFiles = new Integrity($bHome, $bPublic, $bData, null, $now);
$bFiles->check('screen');
$bSec = new Security($fAccounts, $fCron, $fBackups, $bFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $aOut, 1_000);
$bOk = $bSec->summary();
file_put_contents("{$bHome}/" . Integrity::LIST_FILE, str_repeat(' ', 8_000_001));
$bBroken = $bSec->summary();
check(!isset($bBroken['checking']) && $bBroken['alerts'] === $bOk['alerts'] + 1 && $aOut->count() === 0 && in_array('list-broken', array_column($bFiles->latest()['findings'] ?? [], 'kind'), true),
    'a list too large to read: the list broken counted at once (an alert), nothing left for after: ' . json_encode([$bOk, $bBroken]));
// Checks that never end, tried again each hour: the item stays an alert in the ten minutes after each try (counted from the first try).
[$cHome, $cPublic, $cData] = $fresh('summary-stopped');
$cFiles = new Integrity($cHome, $cPublic, $cData, null, $now);
$cFiles->check('screen');
$cSec = new Security($fAccounts, $fCron, $fBackups, $cFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $aOut, 1_000);
$cOk = $cSec->summary();
$clock += 2 * Security::CHECK_RETRY_MS;
file_put_contents("{$cData}/" . Integrity::TRIES_FILE, json_encode(['v' => 1, 'since' => $clock - Security::CHECK_RETRY_MS, 'last' => $clock - 60_000]));
$cRetried = $cSec->summary();
check($cRetried['alerts'] === $cOk['alerts'] + 1 && $aOut->count() === 0, 'tried again a minute ago after a try an hour ago that never ended: still an alert (not the old "ok" for ten minutes): ' . json_encode([$cOk, $cRetried]));
// No list (a front, php -S, a kit without one): answered as before, nothing left for after, never "checking".
[$nHome, $nPublic, $nData] = $fresh('summary-nolist');
unlink("{$nHome}/" . Integrity::LIST_FILE);
$nSummary = (new Security($fAccounts, $fCron, $fBackups, new Integrity($nHome, $nPublic, $nData, null, $now), $setup, $now, null, Security::CHECK_LIMIT_MS, $aOut))->summary();
check(!isset($nSummary['checking']) && $aOut->count() === 0 && !is_file("{$nData}/" . Integrity::STATE_FILE), 'no list: as before, nothing left for after, not "checking": ' . json_encode($nSummary));
// A data folder that cannot be written (its permissions changed, the disk or the quota full; the review of
// #385/#386, high 1): the summary's try cannot be marked, so neither could the check's result be kept. The
// summary then checks in the request, as before: the script put there is counted, and the result not kept is
// said (an alert), never the old result's "nothing to do" hour after hour. Run as "nobody" (root writes
// anywhere), on the real clock: the check kept, on the tests' clock, is days old there.
// (What the summary answers with the folder writable, nothing put there, first: the check kept put back after it.)
$wKit = $fresh('summary-unwritable');
(new Integrity($wKit[0], $wKit[1], $wKit[2], null, $now))->check('screen');
$wKept = (string) file_get_contents("{$wKit[2]}/" . Integrity::STATE_FILE);
$readable("{$tmp}/review/summary-unwritable");
[$wCode, $wClean, $wErr] = $child($wKit, 'summary-after', null, true);
file_put_contents("{$wKit[2]}/" . Integrity::STATE_FILE, $wKept);
@unlink("{$wKit[2]}/" . Integrity::TRIES_FILE);
put("{$wKit[0]}/packages/server/evil.php", '<?php');
chmod("{$wKit[0]}/packages/server/evil.php", 0644);
chmod($wKit[2], 0555);
[$wCode2, $wEvil, $wErr2] = $child($wKit, 'summary-after', null, true);
chmod($wKit[2], 0775);
check($wCode === 0 && $wCode2 === 0 && is_array($wClean) && is_array($wEvil) && ($wClean['queued'] ?? null) === 1 && ($wEvil['first']['alerts'] ?? 0) === ($wClean['first']['alerts'] ?? 0) + 1
    && ($wEvil['next']['alerts'] ?? 0) === ($wClean['first']['alerts'] ?? 0) + 1 && ($wEvil['queued'] ?? null) === 0 && ($wEvil['tries'] ?? null) === false,
    'the data folder not writable: the summary checks in the request, the script counted at once (not the old result): ' . json_encode([$wClean, $wEvil, $wErr, $wErr2]));
// A site whose check takes longer than the summary's limit but ends within cron's (the review of #385/#386,
// middle 1; scaled: a listed file made large, the summary's limit a fifth of the time cron's whole check took
// here, 1 s at most): cron's daily check completes; the
// summary's an hour on stops at its limit having found nothing the completed one had not, and the completed one
// stays kept (the e-mail's alarm for the files is not turned bad, and good again at the next day's cron, each
// day), its try left marked. What it found that the one kept had not (the public folder's index.php changed,
// looked at before the WebGenEngine folder's files) is kept and told at once, as before.
// (The limit was 1 s alone until 2026-12-18: a PHP that hashes the large file within it, PHP 8.4 and 8.5 on
// CI's machines, completed the summary's check, and the try's mark was gone where it was read.)
[$mHome, $mPublic, $mData] = $fresh('summary-slow');
$mList = json_decode((string) file_get_contents("{$mHome}/" . Integrity::LIST_FILE), true);
unset($mList['sizes']);
$mBig = "{$mHome}/packages/server/Api.php";
$mHandle = fopen($mBig, 'c');
ftruncate($mHandle, 1_500_000_000);
fclose($mHandle);
$mList['home']['packages/server/Api.php'] = hash_file('sha256', $mBig);
file_put_contents("{$mHome}/" . Integrity::LIST_FILE, Integrity::listJson($mList));
$mFiles = new Integrity($mHome, $mPublic, $mData, null, $now);
$mOut = new Outbox();
$mCron = new Security($fAccounts, $fCron, $fBackups, $mFiles, $setup, $now);
$mStarted = hrtime(true);
$mStep = $mCron->cronStep();
// The summary's limit, from how long cron's check of the same files took on this machine (the large file most
// of it): it stops on the large file however fast this PHP hashes, after the public folder's few small files.
$mLimit = max(1, min(1_000, intdiv(intdiv(hrtime(true) - $mStarted, 1_000_000), 5)));
$mSum = new Security($fAccounts, $fCron, $fBackups, $mFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $mOut, $mLimit);
$mGood = $mCron->alarms()['files'] ?? null;
$mKept = $mFiles->latest();
$clock += 61 * 60_000;
$mSum->summary();
$mQueued = $mOut->count();
$mOut->run();
$mMark = json_decode((string) @file_get_contents("{$mData}/" . Integrity::TRIES_FILE), true);
check(isset($mStep['integrity']['findings']) && !isset($mStep['integrity']['unfinished']) && ($mGood['bad'] ?? null) === false && $mQueued === 1
    && ($mCron->alarms()['files'] ?? null) === $mGood && $mFiles->latest() === $mKept && is_array($mMark) && array_key_exists('other', $mMark),
    'the summary\'s check past its limit, nothing new: cron\'s completed check stays kept, the files\' alarm not turned bad, its try marked: ' . json_encode([$mStep, $mGood, $mCron->alarms()['files'] ?? null, $mFiles->latest()['by'] ?? null, $mMark]));
// The mark itself, ten minutes on: the try not ended counted (an alert, §4.5.1), until a check completes.
$mOk = $mSum->summary();
$clock += Security::RUN_STOPPED_MS;
$mStopped = $mSum->summary();
check($mStopped['alerts'] === $mOk['alerts'] + 1 && $mOut->count() === 0, 'the mark ten minutes after the summary\'s try stopped: an alert, nothing left for after: ' . json_encode([$mOk, $mStopped]));
// With cron running, its own check completed within the day stands for the summary's that did not end: no
// alert each day on such a site. Not once cron stops, a try of cron's own did not end, or the day has passed.
$mDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mRuns = new Cron($mDb, $mData, $now);
$mDb->exec('CREATE TABLE cron_runs (started_at INTEGER NOT NULL, finished_at INTEGER, sapi TEXT NOT NULL, php TEXT NOT NULL, php_version TEXT NOT NULL, report TEXT NOT NULL)');
$mRan = static function () use ($mDb, &$clock): void {
    $mDb->exec("INSERT INTO cron_runs VALUES ({$clock}, {$clock}, 'cli', 'php', '8.3', '{}')");
};
$mRan();
$mRun = new Security($fAccounts, $mRuns, $fBackups, $mFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $mOut, $mLimit);
$mTries = (string) file_get_contents("{$mData}/" . Integrity::TRIES_FILE);
$mBase = $mRun->summary();
// The same try, not known to have ended by its limit (killed on its way, its result not kept).
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, json_encode(['late' => null] + json_decode($mTries, true)));
$mKilled = $mRun->summary();
// The next one, under way after one that ended by its limit: no alert; after one that did not: an alert
// still (nor where one before that had ended so).
$mNext = [];
$mMark = json_decode($mTries, true);
foreach ([$mTries, json_encode(['late' => null] + $mMark), json_encode(['late' => $mMark['last'] - Security::CHECK_RETRY_MS] + $mMark)] as $mText) {
    file_put_contents("{$mData}/" . Integrity::TRIES_FILE, $mText);
    $mAt = $clock;
    $clock += Security::CHECK_RETRY_MS;
    $mRan();
    $mNext[] = $mRun->summary()['alerts'];
    $clock += 60_000;
    $mNext[] = $mRun->summary()['alerts'];
    $mOut->run();
    $clock += Security::RUN_STOPPED_MS;
    $mRan();
    $mNext[] = $mRun->summary()['alerts'];
    $clock = $mAt;
}
// While the summary's check runs (begun some seconds after its try was marked), another summary: no alert.
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, $mTries);
$mAt = $clock;
$clock += Security::CHECK_RETRY_MS;
$mRan();
$gSeen = null;
$gFiles = new Integrity($mHome, $mPublic, $mData, null, $now, signed: static function () use (&$gSeen, $mRun): ?bool {
    $gSeen = $mRun->summary()['alerts'];
    return null;
});
$gRun = new Security($fAccounts, $mRuns, $fBackups, $gFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $mOut, $mLimit);
$gFirst = $gRun->summary()['alerts'];
$clock += 5_000;
$mOut->run();
check($gFirst === $mBase['alerts'] && $gSeen === $mBase['alerts'], 'cron running: a summary while the summary\'s check runs, after one that ended by its limit: no alert: ' . json_encode([$mBase, $gFirst, $gSeen]));
$clock = $mAt;
$mDb->exec('DELETE FROM cron_runs');
$mRan();
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, $mTries);
check($mKilled['alerts'] === $mBase['alerts'] + 1 && $mNext === [$mBase['alerts'], $mBase['alerts'], $mBase['alerts'], $mBase['alerts'] + 1, $mBase['alerts'] + 1, $mBase['alerts'], $mBase['alerts'] + 1, $mBase['alerts'] + 1, $mBase['alerts']],
    'cron running: only a summary\'s try that ended by its limit is left to cron\'s check; one that ended any other way an alert, until one ends so: ' . json_encode([$mBase, $mKilled, $mNext]));
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, json_encode(['v' => 1, 'since' => $clock - Security::RUN_STOPPED_MS, 'last' => $clock - Security::RUN_STOPPED_MS]));
$mOwn = $mRun->summary();
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, $mTries);
$mWas = $clock;
$clock += Cron::STALE_MS + 60_000;
$mStale = $mRun->summary();
unlink("{$mData}/" . Integrity::TRIES_FILE);
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, json_encode(['v' => 1, 'since' => $clock - 60_000, 'last' => $clock - 60_000, 'other' => null]));
$mStaleBase = $mRun->summary();
$clock = $mWas + Security::CRON_EVERY_MS;
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, json_encode(['v' => 1, 'since' => $clock - Security::RUN_STOPPED_MS, 'last' => $clock - Security::RUN_STOPPED_MS, 'other' => null, 'late' => $clock - Security::RUN_STOPPED_MS]));
$mRan();
$mOld = $mRun->summary();
$clock = $mWas;
file_put_contents("{$mData}/" . Integrity::TRIES_FILE, $mTries);
check($mOwn['alerts'] === $mBase['alerts'] + 1 && $mOld['alerts'] === $mBase['alerts'] + 1 && $mStale['alerts'] === $mStaleBase['alerts'] + 1 && $mStopped['alerts'] > $mBase['alerts'] && $mOut->count() === 0,
    'cron running, its check completed within the day: the summary\'s stopped try no alert; an alert when cron\'s own try did not end, cron stopped, or the day has passed: ' . json_encode([$mBase, $mOwn, $mStale, $mStaleBase, $mOld]));
file_put_contents("{$mPublic}/index.php", "<?php system(\$_GET['c']);\n", FILE_APPEND);
$clock += Security::CHECK_RETRY_MS;
$mSum->summary();
$mOut->run();
$mNew = $mFiles->latest() ?? [];
check(($mNew['by'] ?? null) === 'summary' && ($mNew['unfinished'] ?? null) === 'time' && in_array('index.php', array_column($mNew['findings'] ?? [], 'path'), true) && ($mCron->alarms()['files']['bad'] ?? null) === true,
    'the summary\'s check past its limit, a change found that the one kept had not: kept and told at once: ' . json_encode([$mNew['by'] ?? null, array_column($mNew['findings'] ?? [], 'path')]));
unlink($mBig);
// Its try marked, what it found not kept (the disk or the quota with room for the mark alone; here a limit on
// a file's size, which the mark is under and the result over): an alert ten minutes on though cron runs and its
// check completed, never the old result until cron's next (the second review of #385/#386, middle 1).
$uKit = $fresh('summary-unkept');
(new Integrity($uKit[0], $uKit[1], $uKit[2], null, $now))->check('cron');
for ($i = 0; $i < 20; $i++) {
    put("{$uKit[0]}/packages/server/evil{$i}.php", '<?php');
}
[$uCode, $uSaid, $uErr] = $child($uKit, 'summary-unkept', blocks: 1);
$uAlerts = array_column($uSaid['said'] ?? [], 'alerts');
check($uCode === 0 && count($uAlerts) === 3 && $uAlerts[1] === $uAlerts[0] && $uAlerts[2] === $uAlerts[0] + 1 && $uSaid['tries'] === true && $uSaid['by'] === 'cron',
    'the summary\'s check found a script, its result not kept (its try was): an alert ten minutes on, cron running or not: ' . json_encode([$uSaid, $uErr]));
// A check begun between the summary's answer and its work (cron's, the screen's: the mark no longer its own): the work does nothing.
[$iHome, $iPublic, $iData] = $fresh('summary-overtaken');
$iFiles = new Integrity($iHome, $iPublic, $iData, null, $now);
$iFiles->check('screen');
$iAt = $iFiles->latest()['at'] ?? null;
$iOut = new Outbox();
$iSec = new Security($fAccounts, $fCron, $fBackups, $iFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $iOut, 5_000);
$clock += 2 * Security::SUMMARY_FRESH_MS;
$iSec->summary();
$iQueued = $iOut->count();
$clock += 1_000;
file_put_contents("{$iData}/" . Integrity::TRIES_FILE, json_encode(['v' => 1, 'since' => $clock, 'last' => $clock]));
$iOut->run();
check($iQueued === 1 && ($iFiles->latest()['at'] ?? null) === $iAt && ($iFiles->tries()['other'] ?? null) === $clock, 'a check begun since the summary answered: its work checks nothing, the other\'s mark left: ' . json_encode([$iQueued, $iFiles->tries()]));
// The summary's mark keeps the last try that was not its own: a screen's that did not end is not forgotten when the summary tries an hour on.
$iOther = $clock;
$clock += Security::CHECK_RETRY_MS;
$iSec->summary();
$iTries = $iFiles->tries();
check($iOut->count() === 1 && ($iTries['last'] ?? null) === $clock && ($iTries['other'] ?? null) === $iOther && ($iTries['since'] ?? null) === $iOther, 'the summary\'s try after one of the screen\'s that did not end: that one kept in its mark: ' . json_encode($iTries));
$iOut->run();
// One summary's check at a time across workers (the review of #385/#386, low 4): its work, run while another
// holds the lock (a check of another worker's under way), does nothing.
[$lHome, $lPublic, $lData] = $fresh('summary-lock');
$lFiles = new Integrity($lHome, $lPublic, $lData, null, $now);
$lFiles->check('screen');
$lOut = new Outbox();
$lSec = new Security($fAccounts, $fCron, $fBackups, $lFiles, $setup, $now, null, Security::CHECK_LIMIT_MS, $lOut, 5_000);
$lAt = $lFiles->latest()['at'] ?? null;
$clock += 2 * Security::SUMMARY_FRESH_MS;
$lSec->summary();
$lQueued = $lOut->count();
$lHeld = fopen("{$lData}/integrity-summary.lock", 'c');
flock($lHeld, LOCK_EX);
$lOut->run();
flock($lHeld, LOCK_UN);
fclose($lHeld);
check($lQueued === 1 && ($lFiles->latest()['at'] ?? null) === $lAt, 'the summary\'s work while another worker\'s holds the lock: no second check: ' . json_encode([$lQueued, $lAt, $lFiles->latest()['at'] ?? null]));

// What the check keeps in the database, written once another process lets go of its write lock
// (operations.md §8.2): not given up, nor refused, at once for the read of the row left open on the
// same connection. Each with the row there already (a read that finds none is not left open).
if (TestDb::sqliteOnly('integrity under another write lock')) {
    [$wHome, $wPublic, $wData] = $fresh('busy');
    $wFile = "{$tmp}/busy.sqlite";
    $wDb = PageStore::openDatabase('sqlite:' . $wFile);
    $wDb->exec('PRAGMA busy_timeout = 2000');
    $wKept = static fn (string $k): mixed => $wDb->query('SELECT v FROM ' . Integrity::TABLE . ' WHERE k = ' . $wDb->quote($k))->fetchColumn();
    $wLocked = static function (\Closure $run) use ($wFile): array {
        $held = TestDb::holdLock($wFile, 300);
        $t0 = hrtime(true) / 1e9;
        try {
            $out = $run();
        } catch (\PDOException $e) {
            $out = $e->getMessage();
        }
        $took = hrtime(true) / 1e9 - $t0;
        return [$out, $took, TestDb::endLock($held)];
    };
    // The way the editor is reached by, another than the one kept (servedWay).
    (new Integrity($wHome, $wPublic, $wData, null, $now, db: $wDb, publicServed: $wPublic))->aboveChange();
    $wFirst = $wKept('served:public');
    [, $took, $childErr] = $wLocked(static fn (): ?array => (new Integrity($wHome, $wPublic, $wData, null, $now, db: $wDb, publicServed: "{$tmp}/busy-way/public"))->aboveChange());
    $wWay = $wKept('served:public');
    check($childErr === '' && is_string($wFirst) && $wWay === "{$tmp}/busy-way/public" && $took >= 0.15, sprintf('the way the editor is reached by, changed, waits for another\'s write lock (%.2f s): %s', $took, json_encode([$wFirst, $wWay, $childErr])));
    // The block seen, where the lines were kept without it (noteNow).
    $wWatch = new Integrity($wHome, $wPublic, $wData, null, $now, db: $wDb);
    $wWatch->outsideChange('public');
    $wLines = json_decode((string) $wKept('outside:public'), true);
    $wDb->prepare('UPDATE ' . Integrity::TABLE . ' SET v = ? WHERE k = ?')->execute([json_encode(['block' => false] + (array) $wLines, JSON_UNESCAPED_SLASHES), 'outside:public']);
    [$out, $took, $childErr] = $wLocked(static fn (): ?array => $wWatch->outsideChange('public'));
    $wBlock = json_decode((string) $wKept('outside:public'), true)['block'] ?? null;
    check($childErr === '' && ($wLines['block'] ?? null) === true && $out === [] && $wBlock === true && $took >= 0.15, sprintf('the block seen, kept, waits for another\'s write lock (%.2f s): %s', $took, json_encode([$out, $wBlock, $childErr])));
    // The records' key, where the one kept is not one (key).
    put("{$wData}/" . Integrity::QUARANTINE . '/0123456789abcdef.json', json_encode(['v' => 1, 'id' => '0123456789abcdef', 'scope' => 'home', 'path' => 'x.php', 'sha256' => str_repeat('0', 64), 'at' => 1]));
    $wWatch->quarantined();
    $wDb->exec('UPDATE ' . Integrity::TABLE . " SET v = 'short' WHERE k = 'key'");
    [$out, $took, $childErr] = $wLocked(static fn (): array => $wWatch->quarantined());
    check($childErr === '' && $out === [] && $took >= 0.15, sprintf('a key kept that is not one: the records read once another\'s write lock is let go (%.2f s): %s', $took, json_encode([$out, $childErr])));
    // And it is replaced by one that is, kept from then on (it was signed with as it was, for good).
    $wKey = $wKept('key');
    $wWatch->quarantined();
    check(is_string($wKey) && preg_match('/^[0-9a-f]{64}$/D', $wKey) === 1 && $wKept('key') === $wKey, 'a key kept that is not one is replaced, once: ' . json_encode([strlen((string) $wKey), $wKept('key') === $wKey]));
    // A file moved aside where the key cannot be had: it stays where it is, nothing kept without a record.
    put("{$wHome}/stranger.php", "<?php // a stranger's\n");
    $wId = (string) idOf($wWatch->check('screen'), 'home', 'stranger.php');
    foreach (["UPDATE " . Integrity::TABLE . " SET v = 'short' WHERE k = 'key'" => 'UPDATE', 'DELETE FROM ' . Integrity::TABLE . " WHERE k = 'key'" => 'INSERT'] as $sql => $write) {
        $wDb->exec($sql);
        $wDb->exec("CREATE TRIGGER no_key BEFORE {$write} ON " . Integrity::TABLE . " WHEN NEW.k = 'key' BEGIN SELECT RAISE(ABORT, 'not now'); END");
        try {
            $out = $wWatch->quarantine($wId, 'chief');
        } catch (\PDOException $e) {
            $out = $e->getMessage();
        }
        $wDb->exec('DROP TRIGGER no_key');
        $wBins = glob("{$wData}/" . Integrity::QUARANTINE . '/*.bin') ?: [];
        check($wId !== '' && ($out['ok'] ?? null) !== true && is_file("{$wHome}/stranger.php") && $wBins === [], "the key not to be had ({$write} fails): the file is not moved aside: " . json_encode([$wId, $out, count($wBins)]));
    }
    check(($wWatch->quarantine($wId, 'chief')['ok'] ?? null) === true && !is_file("{$wHome}/stranger.php"), 'and it is moved once the key can be made');
    $wWatch = $wDb = null;
}

removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'security (php ' . PHP_VERSION . "): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
