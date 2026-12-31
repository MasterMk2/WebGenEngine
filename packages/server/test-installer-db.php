<?php
// The installer's database step (docs/design/mysql.md §4.1), through PHP's built-in server, as the
// installer's page would use it (test-installer.php is the rest, under Apache):
//   R  an installer built as for a release: MySQL is offered only where the kit's entry takes it (one
//      switch, Db::NOT_YET), else refused; SQLite through to the switch, settings.php's database null
//   T  one built for the tests (--try-mysql): MySQL chosen, the settings asked for at the step of the
//      settings, each field checked; then the server's own check (MysqlDb::installCheck). With
//      WGE_TEST_MYSQL (the CI's mysql job): a wrong password, no such database, a prefix in use, too
//      few rights, an empty prefix's tables left over (taken), settings.php then with the database,
//      the owner's alone, no table made; and the setting up stops before the switch, as the entry
//      still refuses MySQL there, the settings asked for again, never SQLite in their place. Without
//      it: no pdo_mysql, or a port where nothing listens.
// The password is never in an answer nor in the state file.
//   php packages/server/test-installer-db.php

declare(strict_types=1);

require_once __DIR__ . '/PageStore.php';
require_once __DIR__ . '/MysqlDb.php';

use WebGenEngine\Server\Db;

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

/** Every answer's body, to look for the password in. */
$heard = '';

/** One request: [status, Set-Cookie lines, body]. A JSON body is sent as the installer's page sends it. */
function http(string $method, string $url, ?array $body = null, array $headers = []): array
{
    global $heard;
    $lines = [];
    if ($body !== null) {
        $headers += ['Content-Type' => 'application/json', 'X-WGE-Request' => '1'];
    }
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $lines),
        'content' => $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 30,
    ]]);
    $out = @file_get_contents($url, false, $context);
    $status = 0;
    $cookies = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        } elseif (stripos($line, 'set-cookie:') === 0) {
            $cookies[] = trim(substr($line, 11));
        }
    }
    $heard .= "\n" . implode("\n", $http_response_header ?? []) . "\n" . ($out === false ? '' : $out);
    return [$status, $cookies, $out === false ? '' : $out];
}

/** A step of the installer: [status, the answer]. */
function step(string $url, array $body, array $browser): array
{
    [$status, , $out] = http('POST', $url, $body, $browser);
    $answer = json_decode($out, true);
    return [$status, is_array($answer) ? $answer : ['raw' => $out]];
}

/** PHP's built-in server on a free port of this computer, for $root ($ini: -d settings): [process, origin]. */
function serve(string $root, array $ini = []): array
{
    $port = freePort();
    $args = [PHP_BINARY];
    foreach ($ini as $setting) {
        $args[] = '-d';
        $args[] = $setting;
    }
    $run = proc_open([...$args, '-S', "127.0.0.1:{$port}", '-t', $root], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(100_000);
    }
    return [$run, "http://127.0.0.1:{$port}"];
}

/** A port of this computer nothing listens on (as the moment it was asked). */
function freePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    return $port;
}

function removeTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                removeTree("{$path}/{$name}");
            }
        }
        @chmod($path, 0700);
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

function mode(string $path): string
{
    return sprintf('%04o', (int) @fileperms($path) & 0777);
}

/**
 * An installer of $build put alone in a public folder of its own, its server started, the FTP check
 * passed (the file renamed for this browser): [url, browser, the editor's folder, the place, process].
 */
function begin(string $build, string $what, array $ini = []): array
{
    $place = sys_get_temp_dir() . '/wge-idb-' . bin2hex(random_bytes(6));
    mkdir("{$place}/cms", 0755, true);
    mkdir("{$place}/public_html", 0755);
    copy($build, "{$place}/cms/wge-install.php");
    [$run, $origin] = serve("{$place}/cms", $ini);
    [$status, $cookies, $out] = http('POST', "{$origin}/wge-install.php", ['do' => 'state', 'fresh' => true], ['Origin' => $origin]);
    $cookie = null;
    foreach ($cookies as $c) {
        if (preg_match('/^(wge-install=[A-Za-z0-9_-]{43});/', $c, $m) === 1) {
            $cookie = $m[1];
        }
    }
    $name = (string) (json_decode($out, true)['name'] ?? '');
    check($status === 200 && $cookie !== null && preg_match('/^wge-install-[0-9a-f]{20}\.php$/D', $name) === 1, "{$what}: the installer answers through PHP's built-in server, with a cookie and the name to rename to ({$status})");
    // Before the FTP check, nothing of this server's PHP beyond the checks (not whether it has pdo_mysql).
    check(!array_key_exists('mysql', (array) json_decode($out, true)), "{$what}: before the FTP check, nothing is said of MySQL");
    rename("{$place}/cms/wge-install.php", "{$place}/cms/{$name}");
    return ["{$origin}/{$name}", ['Cookie' => (string) $cookie, 'Origin' => $origin], "{$place}/cms", $place, $run];
}

/** WebGenEngine's folder the installer made: outside the editor's folder, or in it (whose a folder is cannot be told). */
function homeOf(string $place): ?string
{
    $homes = array_merge(glob("{$place}/wge-[0-9a-f]*", GLOB_ONLYDIR) ?: [], glob("{$place}/cms/wge-[0-9a-f]*", GLOB_ONLYDIR) ?: []);
    return count($homes) === 1 ? $homes[0] : null;
}

/** The steps from the site's place to the files put in place: the site's answer. */
function prepare(string $url, array $browser, string $place, array $more, string $what): array
{
    $origin = $browser['Origin'];
    [$status, $site] = step($url, ['do' => 'site', 'editorUrl' => "{$origin}/", 'siteUrl' => 'http://localhost:9/', 'site' => ['path' => 'public_html']] + $more, $browser);
    check($status === 200 && ($site['progress']['stage'] ?? '') === 'check' && homeOf($place) !== null, "{$what}: the site's place taken, WebGenEngine's folder made ({$status} " . json_encode($site, JSON_UNESCAPED_UNICODE) . ')');
    // What the browser would have seen: believed, as only the one through the FTP check reports it.
    [$status] = step($url, ['do' => 'checked', 'control' => true, 'editor' => true, 'deny' => true, 'site' => true, 'siteScript' => true, 'home' => true, 'image' => true], $browser);
    $requests = 0;
    do {
        [$extracted, $got] = step($url, ['do' => 'extract'], $browser);
        $requests++;
    } while ($extracted === 200 && ($got['done'] ?? null) === false && $requests < 30);
    check($status === 200 && $extracted === 200 && ($got['done'] ?? null) === true, "{$what}: the checks taken, the files put in place in {$requests} requests ({$extracted})");
    return $site;
}

function finish(): never
{
    global $passed, $failures;
    fwrite(STDOUT, sprintf("installer-db (php %s, %s): %d passed, %d failed\n", PHP_VERSION, getenv('WGE_TEST_MYSQL') ? 'a MySQL server' : 'no MySQL server', $passed, count($failures)));
    foreach ($failures as $f) {
        fwrite(STDOUT, "  FAIL: {$f}\n");
    }
    exit($failures === [] ? 0 : 1);
}

$tmp = sys_get_temp_dir() . '/wge-idb-build-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
$builds = ['release' => "{$tmp}/release.php", 'try' => "{$tmp}/try.php", 'nosqlite' => "{$tmp}/nosqlite.php"];
foreach ($builds as $kind => $file) {
    $cmd = [PHP_BINARY, __DIR__ . '/../../tools/build-installer.php', $file, '--update-keys=' . __DIR__ . '/fixtures/update-keys-tests.txt'];
    if ($kind === 'try') {
        $cmd[] = '--try-mysql';
    }
    if ($kind === 'nosqlite') {
        $cmd[] = '--try-without-sqlite';
    }
    $run = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $code = proc_close($run);
    check($code === 0 && is_file($file), "build-installer ({$kind}) makes an installer: " . trim($said));
}
$release = (string) @file_get_contents($builds['release']);
$try = (string) @file_get_contents($builds['try']);
// The one switch (mysql.md §4.1): a release's installer offers MySQL only where the entry takes it.
$entryTakes = !defined(Db::class . '::NOT_YET');
// SQLite taken as missing only in the build for the tests that asks for it (--try-without-sqlite).
check(str_contains($release, "define('WGE_TRY_NO_SQLITE', false);") && str_contains($try, "define('WGE_TRY_NO_SQLITE', false);") && str_contains((string) @file_get_contents($builds['nosqlite']), "define('WGE_TRY_NO_SQLITE', true);"), 'a release\'s installer never takes SQLite as missing; only the build that asks for it');
check(str_contains($release, "define('WGE_MYSQL', " . ($entryTakes ? 'true' : 'false') . ');') && str_contains($try, "define('WGE_MYSQL', true);"),'the release\'s installer offers MySQL as the entry takes it (' . ($entryTakes ? 'it does' : 'Db::NOT_YET') . '); the build for the tests always');
check(str_contains((string) file_get_contents(__DIR__ . '/standalone-entry.php'), 'Db::NOT_YET') === !$entryTakes, 'the entry refuses MySQL by Db::NOT_YET while it is there (test-db.php runs that refusal)');
// The switch read as PHP reads it, not as a string: Db::NOT_YET written as a typed constant (PHP 8.3)
// keeps it closed (a copy of packages/ and tools/ with that one line changed, built). The switch is
// kept for a version that would close MySQL again: where Db has no NOT_YET, the copy is given one.
$copyOf = static function (string $from, string $to) use (&$copyOf): void {
    mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name === 'node_modules' || ($name === 'data' && str_ends_with($from, '/server'))) {
            continue;
        }
        is_dir("{$from}/{$name}") ? $copyOf("{$from}/{$name}", "{$to}/{$name}") : copy("{$from}/{$name}", "{$to}/{$name}");
    }
};
$typed = "{$tmp}/typed";
$copyOf(dirname(__DIR__, 2) . '/packages', "{$typed}/packages");
$copyOf(dirname(__DIR__, 2) . '/tools', "{$typed}/tools");
$pageStoreText = (string) file_get_contents("{$typed}/packages/server/PageStore.php");
$typedText = $entryTakes
    ? str_replace("final class Db\n{\n", "final class Db\n{\n    public const string NOT_YET = 'not yet';\n", $pageStoreText)
    : str_replace('public const NOT_YET = ', 'public const string NOT_YET = ', $pageStoreText);
file_put_contents("{$typed}/packages/server/PageStore.php", $typedText);
$run = proc_open([PHP_BINARY, "{$typed}/tools/build-installer.php", "{$tmp}/typed.php", '--update-keys=' . __DIR__ . '/fixtures/update-keys-tests.txt'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $typed);
$said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
$code = proc_close($run);
check(substr_count($typedText, 'public const string NOT_YET = ') === 1 && $code === 0 && str_contains((string) @file_get_contents("{$tmp}/typed.php"), "define('WGE_MYSQL', false);"), 'Db::NOT_YET as a typed constant: the release\'s installer does not offer MySQL: ' . trim($said));
// Whatever has the hidden attribute is not shown, whatever else its CSS says (a label is display:
// block: "フォルダの場所" was shown with nothing to type in).
check(preg_match('/\[hidden\]\s*\{\s*display:\s*none\s*!important;?\s*\}/', $release) === 1, 'the page hides what has the hidden attribute, a label too');
// Where the password is taken, PHP 8.2's traces leave it out (an attribute PHP 7.0 reads as a comment, on a line of its own).
// settings.php's text with the password in it (wgi_write_secret's $content) too.
check(preg_match_all('/^\s*#\[\\\\SensitiveParameter\]\n\s*\$(?:in|value|database|content)\b/m', $try) >= 4,'the functions that take the password mark it #[\SensitiveParameter]');
$runs = [];
$places = [$tmp];

// ------------------------------------------------- R: the release's installer, SQLite
[$urlR, $browserR, $cmsR, $placeR, $runs[]] = begin($builds['release'], 'R');
$places[] = $placeR;
[$status, $got] = step($urlR, ['do' => 'state'], $browserR);
check($status === 200 && ($got['proven'] ?? null) === true && ($got['mysql']['ready'] ?? null) === $entryTakes && is_bool($got['mysql']['driver'] ?? null), "R: through the FTP check; MySQL offered as the entry takes it ({$status} " . json_encode($got['mysql'] ?? null) . ')');
$site = ['do' => 'site', 'editorUrl' => "{$browserR['Origin']}/", 'siteUrl' => 'http://localhost:9/', 'site' => ['path' => 'public_html']];
[$status, $got] = step($urlR, $site + ['database' => 'oracle'], $browserR);
check($status === 400 && ($got['reason'] ?? '') === 'bad-request' && glob("{$placeR}/wge-*") === [], "R: a database the installer does not know is refused, nothing made ({$status})");
if (!$entryTakes) {
    [$status, $got] = step($urlR, $site + ['database' => 'mysql'], $browserR);
    check($status === 409 && ($got['reason'] ?? '') === 'db-not-yet' && str_contains((string) ($got['message'] ?? ''), 'SQLite を選んで') && glob("{$placeR}/wge-*") === [], "R: MySQL is refused while the entry refuses it, saying to choose SQLite, nothing made ({$status} " . ($got['reason'] ?? '') . ')');
}
$siteR = prepare($urlR, $browserR, $placeR, [], 'R');
check(($siteR['progress']['database'] ?? '') === 'sqlite', 'R: SQLite when nothing is chosen');
$homeR = (glob("{$placeR}/wge-*") ?: ['/nowhere'])[0];
[$status, $got] = step($urlR, ['do' => 'configure', 'database' => ['driver' => 'mysql', 'host' => 'localhost', 'name' => 'x', 'user' => 'x', 'password' => 'change-me']], $browserR);
check($status === 400 && ($got['reason'] ?? '') === 'bad-request' && !is_file("{$homeR}/settings.php"), "R: MySQL's settings for a setting up on SQLite are refused, nothing written ({$status} " . ($got['reason'] ?? '') . ')');
[$status, $got] = step($urlR, ['do' => 'configure'], $browserR);
$settingsR = (string) @file_get_contents("{$homeR}/settings.php");
check($status === 200 && ($got['preflight'] ?? '') === 'index.php' && substr_count($settingsR, "'database' => null,") === 1 && mode("{$homeR}/settings.php") === '0600', "R: the settings written, the database null (SQLite), the owner's alone ({$status} " . mode("{$homeR}/settings.php") . ')');
// The database not reached (mysql.md §3.7), on a rental server's files as the installer leaves them:
// MySQL's settings in settings.php, nothing listening on their port. index.php answers 503, the page
// in words and the API in JSON, each with the error's number alone (never the password, the user or
// the host); a PHP without pdo_mysql, "not configured" (the server's setting, before anything is
// opened). The check before the switch takes nothing from 500 up (as T, with a server, sees through).
$mysqlLine = "'database' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => " . freePort() . ", 'name' => 'example_wge', 'user' => 'example_wge_user', 'password' => 'change-me', 'prefix' => 'wge_'],";
file_put_contents("{$homeR}/settings.php", str_replace("'database' => null,", $mysqlLine, $settingsR));
[$pageStatus, , $pageBody] = http('GET', "{$browserR['Origin']}/index.php");
[$apiStatus, , $apiBody] = http('GET', "{$browserR['Origin']}/index.php/api/session");
$apiAnswer = json_decode($apiBody, true);
$secretR = static fn (string $text): bool => str_contains($text, 'change-me') || str_contains($text, 'example_wge_user') || str_contains($text, '127.0.0.1');
if ($entryTakes && in_array('mysql', PDO::getAvailableDrivers(), true)) {
    check($pageStatus === 503 && str_contains($pageBody, '保存先のサーバーに接続できませんでした') && preg_match('/エラー \d+/u', $pageBody) === 1 && !$secretR($pageBody), "R: MySQL not reached: the page answers 503 in words, the error's number alone ({$pageStatus}): " . trim($pageBody));
    check($apiStatus === 503 && is_array($apiAnswer) && ($apiAnswer['ok'] ?? null) === false && ($apiAnswer['reason'] ?? '') === 'database-unreachable' && preg_match('/エラー \d+/u', (string) ($apiAnswer['message'] ?? '')) === 1 && !$secretR($apiBody), "R: MySQL not reached: the API answers 503 in JSON ({$apiStatus}): " . trim($apiBody));
    // In the language of whoever uses the editor; the site's visitors (a form sent, a link to look at a
    // page) in Japanese as before, whatever their browser's (admin-english.md §30.2).
    $said = [];
    foreach (['editor/home.html' => 'GET', 'api/session' => 'GET', 'preview/' . str_repeat('a', 32) => 'GET', 'api/forms/contact/contact' => 'POST'] as $way => $how) {
        [, , $answered] = http($how, "{$browserR['Origin']}/index.php/{$way}", $how === 'POST' ? [] : null, ['Accept-Language' => 'en-US,en;q=0.9']);
        $said[strtok($way, '/') . '/' . strtok('/')] = preg_match('/[ぁ-ん]/u', (string) (json_decode($answered, true)['message'] ?? $answered)) === 1 ? 'ja' : 'en';
    }
    check(array_values($said) === ['en', 'en', 'ja', 'ja'], "R: MySQL not reached, asked by a browser in English: in English in the editor, in Japanese to the site's visitors: " . json_encode($said));
    // An editor in a folder named as a visitor's way is: the way after that folder is what is looked at.
    file_put_contents("{$homeR}/settings.php", str_replace(var_export("{$browserR['Origin']}/", true), var_export("{$browserR['Origin']}/preview/cms/", true), str_replace("'database' => null,", $mysqlLine, $settingsR), $placed));
    $said = [];
    foreach (['api/session', 'e/past/api/session', 'preview/' . str_repeat('a', 32), 'e/past/preview/' . str_repeat('a', 32)] as $way) {
        [, , $answered] = http('GET', "{$browserR['Origin']}/preview/cms/{$way}", null, ['Accept-Language' => 'en-US,en;q=0.9']);
        $said[$way] = preg_match('/[ぁ-ん]/u', (string) (json_decode($answered, true)['message'] ?? $answered)) === 1 ? 'ja' : 'en';
    }
    check($placed === 1 && array_values($said) === ['en', 'en', 'ja', 'ja'], "R: the same with the editor in /preview/cms/ ({$placed}): " . json_encode($said));
} else {
    check($pageStatus === 503 && $apiStatus === 503 && str_contains($pageBody, 'not configured') && !$secretR($pageBody . $apiBody), "R: MySQL's settings where this PHP has no pdo_mysql (or the entry refuses MySQL): 503, not configured ({$pageStatus}, {$apiStatus}), never the password");
}
file_put_contents("{$homeR}/settings.php", $settingsR);
[$seen] = http('GET', "{$browserR['Origin']}/index.php");
[$status, $got] = step($urlR, ['do' => 'activate', 'preflight' => $seen], $browserR);
check($seen >= 200 && $seen < 500 && $status === 200 && ($got['done'] ?? null) === true, "R: index.php answers ({$seen}); switched to the editor ({$status} " . ($got['reason'] ?? '') . ')');

// ------------------------------------------------- N: a server without SQLite (mysql.md §4.1, 1)
// A release's installer with this server's SQLite taken as missing (--try-without-sqlite): where MySQL
// may be chosen (the entry takes it, pdo_mysql), a warning, and on with MySQL alone (SQLite refused);
// else it stops, as before.
[$urlN, $browserN, $cmsN, $placeN, $runs[]] = begin($builds['nosqlite'], 'N');
$places[] = $placeN;
$mysqlN = $entryTakes && in_array('mysql', PDO::getAvailableDrivers(), true);
[$status, $got] = step($urlN, ['do' => 'state'], $browserN);
$sqliteCheck = array_values(array_filter($got['checks'] ?? [], static fn (mixed $c): bool => is_array($c) && ($c['id'] ?? '') === 'sqlite'))[0] ?? [];
check($status === 200 && ($got['sqlite'] ?? null) === false && ($sqliteCheck['state'] ?? '') === ($mysqlN ? 'warn' : 'ng') && ($got['blocking'] ?? null) === !$mysqlN, 'N: no SQLite: ' . ($mysqlN ? 'a warning, on with MySQL' : 'it stops (no pdo_mysql either)') . ': ' . json_encode($sqliteCheck, JSON_UNESCAPED_UNICODE));
$siteN = ['do' => 'site', 'editorUrl' => "{$browserN['Origin']}/", 'siteUrl' => 'http://localhost:9/', 'site' => ['path' => 'public_html']];
[$status, $got] = step($urlN, $siteN, $browserN);
check($status === 409 && ($got['reason'] ?? '') === ($mysqlN ? 'db-no-sqlite' : 'checks') && glob("{$placeN}/wge-*") === [], "N: SQLite (as nothing is chosen) refused, nothing made ({$status} " . ($got['reason'] ?? '') . ')');
if ($mysqlN) {
    [$status] = step($urlN, $siteN + ['database' => 'mysql'], $browserN);
    [, $got] = step($urlN, ['do' => 'state'], $browserN);
    check($status === 200 && ($got['progress']['database'] ?? '') === 'mysql', "N: MySQL chosen: on to the setting up ({$status}): " . json_encode($got['progress'] ?? null));
}

// ------------------------------------------------- T: the build for the tests, MySQL
// On a server where whose a file is cannot be told (fileowner disabled, as N in test-installer.sh):
// the installer then keeps its files as they come, but settings.php with the password is the
// owner's alone all the same.
[$urlT, $browserT, $cmsT, $placeT, $runs[]] = begin($builds['try'], 'T', ['disable_functions=fileowner']);
$places[] = $placeT;
$stateT = "{$cmsT}/" . basename(parse_url($urlT, PHP_URL_PATH), '.php') . '.state.php';
$driver = in_array('mysql', PDO::getAvailableDrivers(), true);
[$status, $got] = step($urlT, ['do' => 'state'], $browserT);
check(($got['mysql'] ?? null) === ['ready' => true, 'driver' => $driver], 'T: MySQL offered, and whether this PHP can connect to it: ' . json_encode($got['mysql'] ?? null));
$siteT = prepare($urlT, $browserT, $placeT, ['database' => 'mysql'], 'T');
$homeT = homeOf($placeT) ?? '/nowhere';
[$status, $got] = step($urlT, ['do' => 'state'], $browserT);
check(($siteT['progress']['database'] ?? '') === 'mysql' && ($got['progress']['stage'] ?? '') === 'configure' && ($got['progress']['database'] ?? '') === 'mysql', 'T: MySQL chosen; the step of the settings next, which asks for it: ' . json_encode($got['progress'] ?? null));
[$status, $got] = step($urlT, ['do' => 'configure'], $browserT);
check($status === 400 && ($got['reason'] ?? '') === 'db-missing' && !is_file("{$homeT}/settings.php"), "T: the settings without the database's are refused, never written for SQLite ({$status} " . ($got['reason'] ?? '') . ')');

// Each field as the server's admin page shows it.
$password = 'change-me-' . bin2hex(random_bytes(6));
$fields = ['host' => '127.0.0.1', 'port' => '3306', 'name' => 'example_wge', 'user' => 'example_wge', 'password' => $password, 'prefix' => 'wge_'];
$wrong = [
    'db-host' => [['host' => ''], ['host' => 'db.example.com:3306'], ['host' => 'a b'], ['host' => 'db;x=1']],
    'db-port' => [['port' => '0'], ['port' => '65536'], ['port' => 'abc'], ['port' => 1e300], ['port' => true], ['port' => ['3306']]],
    'db-name' => [['name' => ''], ['name' => 'a;b'], ['name' => 'a`b']],
    'db-user' => [['user' => ''], ['user' => "a'b"], ['user' => 'a b']],
    'db-password' => [['password' => '']],
    // (wgck…: the update's self-check's throwaway prefixes, never a site's; the review of the layer, low 7)
    'db-prefix' => [['prefix' => 'WGE_'], ['prefix' => 'wge'], ['prefix' => '1wge_'], ['prefix' => 'abcdefghijklm_'], ['prefix' => 'wgck_'], ['prefix' => 'wgck0123abcd_']],
];
foreach ($wrong as $reason => $cases) {
    foreach ($cases as $case) {
        [$status, $got] = step($urlT, ['do' => 'configure', 'database' => $case + $fields], $browserT);
        check($status === 400 && ($got['reason'] ?? '') === $reason && !is_file("{$homeT}/settings.php"), "T: " . json_encode($case) . " is refused as {$reason} ({$status} " . ($got['reason'] ?? '') . ': ' . ($got['message'] ?? '') . ')');
    }
}
// The installer runs alone (PHP 7.0, no MysqlDb loaded before the check): its stem written out, the same as MysqlDb's.
check(str_contains((string) file_get_contents(__DIR__ . '/../../tools/installer.php'), "strncmp(\$prefix, '" . \WebGenEngine\Server\MysqlDb::THROWAWAY_STEM . "', " . strlen(\WebGenEngine\Server\MysqlDb::THROWAWAY_STEM) . ') === 0'), 'the installer refuses the throwaway prefixes\' stem as MysqlDb names it (THROWAWAY_STEM)');
[, $got] = step($urlT, ['do' => 'configure', 'database' => ['host' => 'db.example.com:3306'] + $fields], $browserT);
check(str_contains((string) ($got['message'] ?? ''), '「ポート」'), 'T: a host with a port says where the port goes');
// A server that takes the connection and then says nothing: the check gives up within its own
// bounds (the 5 s of connecting do not cover what is read after), never as long as the other side
// holds on (here 40 s, past this test's 30 s of waiting for an answer).
if ($driver) {
    $silent = freePort();
    $listener = proc_open([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:' . $silent . '"); while ($c = @stream_socket_accept($s, 120)) { sleep(40); fclose($c); }'], [], $pipes);
    usleep(300_000);
    $started = microtime(true);
    [$status, $got] = step($urlT, ['do' => 'configure', 'database' => ['port' => (string) $silent] + $fields], $browserT);
    $took = microtime(true) - $started;
    proc_terminate($listener);
    proc_close($listener);
    check($status === 409 && in_array($got['reason'] ?? '', ['db-unreachable', 'db-connect'], true) && $took < 25 && !is_file("{$homeT}/settings.php"), 'T: a server that says nothing: given up after ' . round($took, 1) . " s ({$status} " . ($got['reason'] ?? '') . ': ' . ($got['message'] ?? '') . ')');
}

$server = getenv('WGE_TEST_MYSQL');
if ($server === false || $server === '') {
    // No server: this PHP cannot connect (no pdo_mysql), or nothing listens where it is told to.
    $closed = freePort();
    [$status, $got] = step($urlT, ['do' => 'configure', 'database' => ['port' => (string) $closed] + $fields], $browserT);
    $expected = $driver ? 'db-unreachable' : 'db-no-driver';
    check($status === 409 && ($got['reason'] ?? '') === $expected && !is_file("{$homeT}/settings.php"), "T: " . ($driver ? 'a port where nothing listens' : 'no pdo_mysql') . " is said ({$expected}), nothing written ({$status} " . ($got['reason'] ?? '') . ': ' . ($got['message'] ?? '') . ')');
} else {
    $s = json_decode($server, true);
    $real = ['host' => (string) $s['host'], 'port' => (string) ($s['port'] ?? 3306), 'name' => (string) $s['name'], 'user' => (string) $s['user'], 'password' => (string) $s['password']];
    $password = $real['password'];
    $prefix = 'wgi' . bin2hex(random_bytes(3)) . '_';
    $real['prefix'] = $prefix;
    $db = new PDO("mysql:host={$s['host']};port=" . (int) ($s['port'] ?? 3306) . ";dbname={$s['name']};charset=utf8mb4", (string) $s['user'], (string) $s['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tables = static function () use ($db, $prefix): array {
        $q = $db->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!' ORDER BY TABLE_NAME");
        $q->execute([str_replace('_', '!_', $prefix) . '%']);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    };
    $refused = [
        'db-auth' => ['password' => $real['password'] . '-wrong'],
        'db-no-database' => ['name' => 'wge_no_such_database'],
    ];
    foreach ($refused as $reason => $case) {
        [$status, $got] = step($urlT, ['do' => 'configure', 'database' => $case + $real], $browserT);
        check($status === 409 && ($got['reason'] ?? '') === $reason && !is_file("{$homeT}/settings.php"), "T: {$reason} said, nothing written ({$status} " . ($got['reason'] ?? '') . ': ' . ($got['message'] ?? '') . ')');
    }
    // The prefix's tables holding people: another WebGenEngine's, maybe.
    $db->exec("CREATE TABLE `{$prefix}users` (id BIGINT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
    $db->exec("INSERT INTO `{$prefix}users` (id) VALUES (1)");
    [$status, $got] = step($urlT, ['do' => 'configure', 'database' => $real], $browserT);
    check($status === 409 && ($got['reason'] ?? '') === 'db-in-use' && str_contains((string) ($got['message'] ?? ''), $prefix) && !is_file("{$homeT}/settings.php"), "T: a prefix whose tables hold people is refused ({$status} " . ($got['reason'] ?? '') . ')');
    $db->exec("DELETE FROM `{$prefix}users`");
    // A user with too few rights (only reading): said, with the first right missing.
    $limited = 'wgeinst' . bin2hex(random_bytes(3));
    $limitedPassword = 'ci-only-limited-' . bin2hex(random_bytes(4));
    try {
        $db->exec("CREATE USER '{$limited}'@'%' IDENTIFIED BY '{$limitedPassword}'");
        $db->exec("GRANT SELECT ON `{$s['name']}`.* TO '{$limited}'@'%'");
        [$status, $got] = step($urlT, ['do' => 'configure', 'database' => ['user' => $limited, 'password' => $limitedPassword] + $real], $browserT);
        // (Its first try is DROP TABLE IF EXISTS, which asks for DROP even where there is nothing to drop.)
        check($status === 409 && ($got['reason'] ?? '') === 'db-privileges' && preg_match('/（詳細: (?:DROP|CREATE)）/u', (string) ($got['message'] ?? '')) === 1 && !is_file("{$homeT}/settings.php"), "T: a user that may only read is told which right is missing ({$status} " . ($got['reason'] ?? '') . ': ' . ($got['message'] ?? '') . ')');
        check(!str_contains($heard, $limitedPassword), 'T: the limited user\'s password is in no answer');
        $db->exec("DROP USER '{$limited}'@'%'");
    } catch (PDOException $e) {
        check(false, 'T: a user with too few rights could not be made here: ' . $e->getCode());
    }
    // The prefix's tables left empty (a setting up started again): taken. The settings written, with
    // the database, the owner's alone; no table made by the check.
    $before = $tables();
    [$status, $got] = step($urlT, ['do' => 'configure', 'database' => $real], $browserT);
    $settingsT = (string) @file_get_contents("{$homeT}/settings.php");
    $file = is_file("{$homeT}/settings.php") ? (static fn (string $f): mixed => require $f)("{$homeT}/settings.php") : [];
    // fileowner disabled here: the installer's other files are as they come, settings.php with the password is not.
    check($status === 200 && ($got['preflight'] ?? '') === 'index.php' && mode("{$homeT}/settings.php") === '0600' && ($got['settingsOpen'] ?? null) === false, "T: the server checked, the settings written, the owner's alone where whose a file is cannot be told ({$status} " . mode("{$homeT}/settings.php") . ' ' . ($got['reason'] ?? '') . ': ' . ($got['message'] ?? '') . ')');
    check(($file['database'] ?? null) === ['driver' => 'mysql', 'host' => $real['host'], 'port' => (int) $real['port'], 'name' => $real['name'], 'user' => $real['user'], 'password' => $real['password'], 'prefix' => $prefix]
        && \WebGenEngine\Server\MysqlDb::problem($file['database']) === null && !str_contains($settingsT, "'database' => null,"), 'T: settings.php has the database as the entry reads it: ' . json_encode(array_keys((array) ($file['database'] ?? []))));
    check($tables() === $before && $before === ["{$prefix}users"], 'T: the check made no table (its own taken away): ' . json_encode($tables()));
    // The switch. Where the entry takes MySQL, index.php opens the database (the catalog's tables made
    // on the prefix; the test's own stand-in for an earlier one's users taken away first) and the
    // switch is made. Where it refuses MySQL (Db::NOT_YET), this build stops there; the settings are
    // then asked for again, never SQLite in their place.
    if ($entryTakes) {
        $db->exec("DROP TABLE IF EXISTS `{$prefix}users`");
    }
    [$seen] = http('GET', "{$browserT['Origin']}/index.php");
    [$status, $got] = step($urlT, ['do' => 'activate', 'preflight' => $seen], $browserT);
    if ($entryTakes) {
        $made = $tables();
        check($seen >= 200 && $seen < 500 && $status === 200 && ($got['done'] ?? null) === true, "T: index.php answers on MySQL ({$seen}); switched to the editor ({$status} " . ($got['reason'] ?? '') . ')');
        check(in_array("{$prefix}pages", $made, true) && in_array("{$prefix}users", $made, true) && in_array("{$prefix}_master", $made, true), 'T: the site\'s tables made on the prefix, as settings.php names it: ' . count($made));
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($made as $table) {
            $db->exec("DROP TABLE IF EXISTS `{$table}`");
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    } else {
        check($seen === 503 && $status === 409 && ($got['reason'] ?? '') === 'preflight', "T: index.php refuses MySQL while the entry does ({$seen}); the switch is not made ({$status} " . ($got['reason'] ?? '') . ')');
        [, $got] = step($urlT, ['do' => 'state'], $browserT);
        check(($got['progress']['stage'] ?? '') === 'configure' && ($got['progress']['database'] ?? '') === 'mysql', 'T: back to the step of the settings, MySQL still chosen: ' . json_encode($got['progress'] ?? null));
        [$status, $got] = step($urlT, ['do' => 'configure'], $browserT);
        check($status === 400 && ($got['reason'] ?? '') === 'db-missing', "T: and the settings without the database's are refused again ({$status} " . ($got['reason'] ?? '') . ')');
    }
    $db->exec("DROP TABLE IF EXISTS `{$prefix}users`");
}
check(!str_contains($heard, $password) && !str_contains((string) @file_get_contents($stateT), $password) && !str_contains((string) @file_get_contents($stateT), 'password'), 'T: the password is in no answer, nor in the state file');
if ($entryTakes && is_string($server) && $server !== '') {
    // Switched (T on CI's server): the installer took itself away, WebGenEngine's folder stays.
    [$status] = step($urlT, ['do' => 'reset'], $browserT);
    check($status !== 200 && homeOf($placeT) !== null, "T: after the switch the installer is gone ({$status}), WebGenEngine's folder kept");
} else {
    [$status] = step($urlT, ['do' => 'reset'], $browserT);
    check($status === 200 && homeOf($placeT) === null && !is_dir($homeT) && !is_file($stateT), "T: starting again takes WebGenEngine's folder away, settings.php with it ({$status})");
}

foreach ($runs as $run) {
    proc_terminate($run);
    proc_close($run);
}
foreach ($places as $place) {
    removeTree($place);
}
finish();
