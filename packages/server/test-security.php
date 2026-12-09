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
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Forms.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Integrity.php';
require __DIR__ . '/Security.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Security;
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
    } elseif (is_file($dir)) {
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
check(array_keys($list) === ['wge', 'v', 'algorithm', 'made', 'home', 'public', 'operator'] && $list['wge'] === 'checksums' && $list['v'] === 1 && $list['algorithm'] === 'sha256' && $list['made'] === '2026-12-09T08:00:00Z' && $list['operator'] === ['settings.php'], 'the list says what it is, when it was made, and that settings.php is the operator\'s');
$names = array_keys($list['home']);
$sorted = $names;
sort($sorted, SORT_STRING);
check($names === $sorted && in_array('.htaccess', $names, true) && in_array('data/.htaccess', $names, true) && in_array('packages/server/Api.php', $names, true) && !in_array('settings.php', $names, true) && !in_array('checksums.json', $names, true) && count($names) === 8, 'the WebGenEngine folder\'s files, sorted, with both .htaccess and not settings.php nor the list: ' . json_encode($names));
check($list['home']['packages/server/Api.php'] === hash_file('sha256', "{$packages}/server/Api.php"), 'a file\'s SHA-256 is its bytes\'');
check($list['public'] === ['.htaccess' => ['sha256' => hash('sha256', rtrim(Htaccess::editor(), "\n")), 'compare' => 'block'], 'index.php' => ['sha256' => $list['public']['index.php']['sha256'], 'compare' => 'home-line']], 'the public folder\'s two: the .htaccess by its block, index.php without its home line');
// index.php: wherever the operator says the folder is, the same; anything more on the line, not.
$same = hash('sha256', Integrity::homeLine($indexPhp('../wge-0123456789abcdef')));
check($same === $list['public']['index.php']['sha256'] && $same === hash('sha256', Integrity::homeLine($indexPhp('../../private/wge-x'))) && $same === hash('sha256', Integrity::homeLine(str_replace("__DIR__ . '/../wge-0123456789abcdef'", "'/home/someone/wge-x'", $indexPhp('../wge-0123456789abcdef')))), 'index.php\'s home line is the same whatever folder it names (with __DIR__ or not)');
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
file_put_contents("{$public}/.htaccess", "# the server's own\nAddHandler x-httpd-php83 .php\n\n" . Htaccess::editor());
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
check(found($checked) === ['data:.user.ini:unknown:config', 'data:plugins/p/.htaccess:unknown:config', 'data:x.php:unknown:script', 'home:data/.htaccess:changed'], 'the data folder: a script, a .htaccess that is not WebGenEngine\'s refusal, a .user.ini; its own .htaccess changed (on the list); not the backups\' .htaccess, pictures, nor the quarantine: ' . json_encode(found($checked)));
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
file_put_contents("{$siteDir}/.htaccess", str_replace('Require all denied', 'Require all granted', (string) file_get_contents("{$siteDir}/.htaccess")));
check($scripts()['state'] === 'changed' && $scripts()['level'] === 'alert', 'a block changed: an alert');
removeTree($siteDir);
// The editor's and the site's origins.
check($item($security()->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'ok', 'state' => 'apart'], 'apart: fine');
check($item($security(['siteUrl' => 'https://www.cms.example.com/'])->report(), 'same-origin')['state'] === 'same', 'the same origin (but for www.), without the setting: fine');
check($item($security(['siteUrl' => 'https://cms.example.com/', 'sameOriginScripts' => true])->report(), 'same-origin') === ['id' => 'same-origin', 'level' => 'notice', 'state' => 'allowed'], 'the same origin with sameOriginScripts: a notice');
check($item($security(['siteUrl' => null])->report(), 'same-origin')['state'] === 'no-site', 'no site address: nothing to say');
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
$gate = new Standalone($gAccounts, $gApi, $gdb, $packages, $gSite, ['http://127.0.0.1:8770'], null, $now, security: $gSecurity);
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
foreach ([['GET', '/api/security', null], ['GET', '/api/security/summary', null], ['POST', '/api/security/quarantine', ['id' => '0123456789abcdef']], ['POST', '/api/security/quarantine/0123456789abcdef/restore', []]] as [$method, $target, $body]) {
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
    ['POST', '/api/pages/nopage/meta'], ['GET', '/api/pages/nopage/versions'], ['POST', '/api/pages/nopage/publish'], ['GET', '/api/plugins'], ['POST', '/api/plugins/nothing/enable'],
    ['GET', '/api/reviews'], ['POST', '/api/pages/nopage/request'], ['POST', '/api/pages/nopage/reject'], ['GET', '/api/users'], ['POST', '/api/users'],
    ['POST', '/api/users/nobody/role'], ['POST', '/api/forms/nopage/inquiry'], ['GET', '/api/inquiries'], ['POST', '/api/inquiries/1/read'], ['POST', '/api/inquiries/delete'],
    ['GET', '/api/inquiries/notify'], ['POST', '/api/inquiries/notify'], ['GET', '/api/schedules'], ['POST', '/api/pages/nopage/schedule'], ['GET', '/api/cron'],
    ['GET', '/api/backups'], ['POST', '/api/backups'], ['POST', '/api/backups/20261201-000000-auto/restore'], ['GET', '/api/design'], ['POST', '/api/design/draft'],
    ['GET', '/api/settings'], ['POST', '/api/settings'], ['GET', '/api/account'], ['POST', '/api/account/reauth'], ['POST', '/api/account/second-factor/begin'],
    ['POST', '/api/account/sessions/end-others'], ['POST', '/api/users/nobody/second-factor'], ['GET', '/api/security'], ['POST', '/api/security/quarantine'],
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
foreach ($samples as [$method, $target]) {
    foreach ([null, 'writer', 'editor', 'admin'] as $role) {
        // The form's way takes a plain form (no JSON, no cookie); the rest as the editor sends them.
        $more = str_starts_with($target, '/api/forms/') ? ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'http://127.0.0.1:8770'] : [];
        [$status, , $headers] = $as($role, $method, $target, $method === 'POST' ? [] : null, $more);
        $asked++;
        if (($headers['Cache-Control'] ?? null) !== 'no-store, private') {
            $without[] = "{$method} {$target} as " . ($role ?? 'nobody') . " ({$status})";
        }
    }
}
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
check($without === [] && ($headers['Cache-Control'] ?? null) === 'no-store, private' && ($headers2['Cache-Control'] ?? null) === 'no-store, private', "every one of {$asked} answers (each row by four, the ways not in the table, a wrong Host, no CSRF header) is never kept by a cache: missing " . json_encode($without));

// ------------------------------------------------- part 6: the entry (php -S and --cron)

// A kit with the whole program copied (the entry runs from it), and its list.
[$kitHome, $kitPublic, $kitData] = makeKit("{$tmp}/entry", $packages, $indexPhp, $settingsPhp);
copyTree($packages, "{$kitHome}/packages");
mkdir("{$tmp}/entry/site", 0775, true);
file_put_contents("{$kitHome}/settings.php", "<?php\nreturn ['editorUrl' => 'http://127.0.0.1:8925/', 'siteUrl' => 'http://127.0.0.1:8926/', 'siteDir' => " . var_export("{$tmp}/entry/site", true) . ", 'secondFactor' => 'optional'];\n");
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
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$report = json_decode((string) $kdb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && $out === '' && $err === '' && !isset($report['integrity']), 'not again the same day');
unlink("{$kitData}/integrity.json");
[$code, $out, $err] = $run(["{$kitPublic}/index.php", '--cron']);
$report = json_decode((string) $kdb->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true);
check($code === 0 && $out === '' && $err === '' && ($report['integrity'] ?? null) === ['findings' => 1] && !isset($report['errors']), 'a file found: counted in the record, nothing printed, not an error (cron says nothing unless it fails)');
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
removeTree("{$kitHome}/packages/server/dropped.php");

removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'security (php ' . PHP_VERSION . "): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
