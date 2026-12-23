<?php
// tools/diagnose.php's check of MySQL or MariaDB (docs/design/mysql.md §6, 7), through PHP's built-in
// server as a browser uses it: signed in with its key, the form sent with its token. Its thresholds,
// collations and rule for the prefix are MysqlDb's (one table of versions judged by both). Without a
// server: the fields checked, then no pdo_mysql or a port where nothing listens. With WGE_TEST_MYSQL
// (the CI's mysql job): a server that passes (its collation the one MysqlDb picks, no table left), a
// wrong password, no such database, a prefix in use, a user who may only read. Never the password in
// the page; never the host, the database's name, the user or the password in the rows (they go into
// the result for sharing).
// In English (its words' own test is test-installer-words.php): the same rows, by their ids.
//   php packages/server/test-diagnose.php

declare(strict_types=1);

require_once __DIR__ . '/MysqlDb.php';

use WebGenEngine\Server\MysqlDb;
use WebGenEngine\Server\MysqlSql;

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

/** One request, a form sent as a browser sends one: [status, Set-Cookie lines, body]. */
function http(string $method, string $url, ?array $form = null, string $cookie = ''): array
{
    $headers = [];
    if ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $form === null ? '' : http_build_query($form),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 60,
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
    return [$status, $cookies, $out === false ? '' : $out];
}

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
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

/** The rows of the group "MySQL・MariaDB の接続", as the result for sharing has them: item => [status, value, note]. */
function mysqlRows(string $page, string $group = 'MySQL・MariaDB の接続'): array
{
    $config = preg_match('#<script type="application/json" id="wge-config">(.*?)</script>#s', $page, $m) === 1 ? json_decode($m[1], true) : null;
    $rows = [];
    foreach (is_array($config) ? ($config['server'] ?? []) : [] as $row) {
        if (($row['group'] ?? '') === $group) {
            $rows[$row['item']] = [$row['status'], $row['value'], $row['note']];
        }
    }
    return $rows;
}

// ------------------------------------------------- its thresholds are the layer's
$source = (string) file_get_contents(__DIR__ . '/../../tools/diagnose.php');
$const = static fn (string $name): ?string => preg_match("/^const {$name} = '([^']*)';$/m", $source, $m) === 1 ? $m[1] : null;
check($const('MYSQL_COLLATION') === MysqlSql::COLLATION_MYSQL && $const('MARIADB_COLLATION') === MysqlSql::COLLATION_MARIADB && $const('MYSQL_PREFIX') === MysqlSql::PREFIX, 'diagnose.php\'s collations and rule for the prefix are MysqlDb\'s');
// The throwaway prefixes' stem (an update's self-check), never a site's: refused as MysqlDb refuses it (the review of the layer, low 7).
check(defined(MysqlDb::class . '::THROWAWAY_STEM') && $const('MYSQL_THROWAWAY_STEM') === constant(MysqlDb::class . '::THROWAWAY_STEM') && str_contains($source, 'strpos($in[\'prefix\'], MYSQL_THROWAWAY_STEM) === 0'), 'diagnose.php refuses a prefix of the throwaway ones\' stem, as MysqlDb does');
$judged = [];
foreach (['8.0.16', '8.0.17', '8.0.46-log', '8.4.3', '5.7.44', '10.4.34-MariaDB', '10.5.0-MariaDB', '10.11.6-MariaDB-0+deb12u1', '11.8.2-MariaDB'] as $version) {
    $mariaDb = stripos($version, 'mariadb') !== false;
    preg_match('/(\d+)\.(\d+)\.(\d+)/', $version, $m);
    $diagnose = version_compare("{$m[1]}.{$m[2]}.{$m[3]}", (string) $const($mariaDb ? 'MIN_MARIADB_VERSION' : 'MIN_MYSQL_VERSION'), '>=');
    try {
        $layer = MysqlDb::serverOf($version)[1] === $const($mariaDb ? 'MARIADB_COLLATION' : 'MYSQL_COLLATION');
    } catch (\RuntimeException) {
        $layer = false;
    }
    if ($diagnose !== $layer) {
        $judged[] = $version;
    }
}
check($judged === [], 'diagnose.php takes the versions MysqlDb takes, and no other: ' . json_encode($judged));
// An error's number read out of its words as MysqlDb reads it (diagnose.php stands alone, PHP 7.0: a copy of the pattern).
$layerNumber = preg_match("/function errorNumberIn.*?preg_match\\('([^']+)'/s", (string) file_get_contents(__DIR__ . '/MysqlDb.php'), $m) === 1 ? $m[1] : '';
check($layerNumber !== '' && str_contains($source, "preg_match('{$layerNumber}'"), 'diagnose.php reads an error\'s number out of its words as MysqlDb::errorNumberIn does: ' . $layerNumber);
// Where the password typed is taken ($in), PHP 8.2's traces leave it out (an attribute PHP 7.0 reads as a comment, on a line of its own).
$unmarked = [];
foreach (['wge_mysql_problem', 'wge_check_mysql', 'wge_check_mysql_connect'] as $function) {
    if (preg_match('/^function ' . $function . '\(\n(?:\s*\$\w+,\n)*\s*#\[\\\\SensitiveParameter\]\n\s*\$in\n\)/m', $source) !== 1) {
        $unmarked[] = $function;
    }
}
check($unmarked === [], 'diagnose.php\'s functions that take the password mark it #[\SensitiveParameter]: ' . json_encode($unmarked));

// ------------------------------------------------- the page, signed in
$tmp = sys_get_temp_dir() . '/wge-diag-test-' . bin2hex(random_bytes(6));
mkdir($tmp . '/pub', 0755, true);
$key = 'test-key-' . bin2hex(random_bytes(12));
$copy = $source;
foreach (["const ACCESS_KEY = '';" => "const ACCESS_KEY = '{$key}';", "const OUTBOUND_TEST_URL = 'https://www.php.net/releases/index.php?json&version=8';" => "const OUTBOUND_TEST_URL = 'https://127.0.0.1:1/';"] as $from => $to) {
    check(substr_count($copy, $from) === 1, "diagnose.php has {$from} once, for the test's copy");
    $copy = str_replace($from, $to, $copy);
}
file_put_contents($tmp . '/pub/diagnose.php', $copy);
$port = freePort();
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $tmp . '/pub'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100_000);
}
$url = "http://127.0.0.1:{$port}/diagnose.php";
[$status, $cookies] = http('POST', $url, ['op' => 'login', 'key' => $key]);
$cookie = '';
foreach ($cookies as $c) {
    if (preg_match('/^(wge_diag=[0-9]+\.[0-9a-f]{64});/', $c, $m) === 1) {
        $cookie = $m[1];
    }
}
check($status === 303 && $cookie !== '', "signed in with the key ({$status})");
[$status, , $page] = http('GET', $url, null, $cookie);
$csrf = preg_match('/name="csrf" value="([0-9a-f]{64})"/', $page, $m) === 1 ? $m[1] : '';
check($status === 200 && str_contains($page, 'MySQL・MariaDB の接続を確かめる') && str_contains($page, 'name="password"') && $csrf !== '' && mysqlRows($page) === [], "the report has the form, and no rows of MySQL before it is sent ({$status})");
[$status] = http('POST', $url, ['op' => 'mysql', 'host' => '127.0.0.1', 'name' => 'x', 'user' => 'x', 'password' => 'x'], $cookie);
check($status === 403, "the form without its token is refused ({$status})");
// GD and Imagick (media.md §10.2 の 6): said, never a warning, with GD or without it (this PHP's).
$images = mysqlRows($page, '画像');
check(isset($images['GD'], $images['Imagick']) && array_filter($images, static fn (array $r): bool => $r[0] !== 'info') === []
    && str_contains($images['GD'][2], 'サーバーで画像を処理しないため、無くても困らない') && ($images['GD'][1] === 'なし') === !function_exists('gd_info'),
    'the rows of GD and Imagick are information only (' . (function_exists('gd_info') ? 'with GD' : 'without GD') . '): ' . json_encode($images, JSON_UNESCAPED_UNICODE));
// The SQLite file is tried in SQLite's default journal, as the product keeps it (operations.md §8.3):
// no WAL is tried, and its lack is no warning.
$sqlite = mysqlRows($page, 'データベース')['SQLite のファイル'] ?? null;
check(is_array($sqlite) && $sqlite[0] === 'ok' && str_contains($sqlite[1], 'ジャーナル方式: delete') && $sqlite[2] === ''
    && preg_match('/journal_mode\s*=\s*wal/i', $source) !== 1 && !str_contains($source, 'WAL が使えない'),
    'the SQLite file is read and written in the default journal, with no try of WAL: ' . json_encode($sqlite, JSON_UNESCAPED_UNICODE));
// The limits of time and memory, as measured by wge_measure_limits (the installer keeps the same
// measure, installer.md §16): the time limit read before set_time_limit is tried, then 60 s made.
$limits = mysqlRows($page, 'PHP の設定');
// (PHP's built-in server's own limit, 30 s, not 60: read before.)
check(preg_match('/^(?:0（無制限）|[1-9][0-9]* 秒)$/uD', $limits['max_execution_time'][1] ?? '') === 1 && ($limits['max_execution_time'][1] ?? '') !== '60 秒'
    && ($limits['set_time_limit で延ばせるか'] ?? [])[0] === 'ok' && ($limits['set_time_limit で延ばせるか'] ?? [])[1] === '60 秒に延ばせた'
    && in_array(($limits['memory_limit を実行中に上げられるか'] ?? [''])[0], ['ok', 'info'], true),
    'the limits of time and memory said as before: ' . json_encode(array_intersect_key($limits, array_flip(['max_execution_time', 'set_time_limit で延ばせるか', 'memory_limit を実行中に上げられるか'])), JSON_UNESCAPED_UNICODE));
// Put in the installer, its own way in is not run (only its functions are used).
check(substr_count($source, "if (!defined('WGE_DIAGNOSE')) {") === 1 && preg_match('/^function wge_measure_limits\(\)$/m', $source) === 1, 'diagnose.php runs its page only where the installer has not put it in');

$send = static function (array $fields) use ($url, $cookie, $csrf): array {
    [$status, , $page] = http('POST', $url, ['op' => 'mysql', 'csrf' => $csrf] + $fields, $cookie);
    return [$status, $page, mysqlRows($page)];
};
$driver = in_array('mysql', PDO::getAvailableDrivers(), true);
$password = 'change-me-' . bin2hex(random_bytes(6));
$fields = ['host' => '127.0.0.1', 'port' => (string) freePort(), 'name' => 'diag_example_db', 'user' => 'diag_example_user', 'password' => $password, 'prefix' => 'wge_'];
$secretIn = static function (array $rows, array $fields): bool {
    $text = json_encode($rows, JSON_UNESCAPED_UNICODE);
    foreach (['host', 'name', 'user', 'password'] as $key) {
        if ($fields[$key] !== '' && str_contains((string) $text, $fields[$key])) {
            return true;
        }
    }
    return false;
};
if ($driver) {
    // The fields are checked as the installer checks them, before anything is tried.
    [$status, $page, $rows] = $send(['prefix' => 'WGE_'] + $fields);
    check($status === 200 && ($rows['入力'][0] ?? '') === 'ng' && str_contains($rows['入力'][2] ?? '', 'テーブル接頭辞'), 'a prefix out of the rule is said, nothing tried: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
    [$status, $page, $rows] = $send(['host' => 'db.example.com:3306'] + $fields);
    check(($rows['入力'][0] ?? '') === 'ng' && str_contains($rows['入力'][2] ?? '', 'ポート'), 'a host with a port is said: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
    [$status, $page, $rows] = $send(['prefix' => 'wgck_'] + $fields);
    check(($rows['入力'][0] ?? '') === 'ng' && str_contains($rows['入力'][2] ?? '', 'wgck'), 'a prefix of the throwaway ones\' stem is said: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
}
$server2 = getenv('WGE_TEST_MYSQL');
if ($server2 === false || $server2 === '') {
    [$status, $page, $rows] = $send($fields);
    if ($driver) {
        check($status === 200 && ($rows['接続'][0] ?? '') === 'ng' && str_starts_with($rows['接続'][1] ?? '', 'サーバーに届かない（エラー 20'), 'a port where nothing listens: not reached, with the error number: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
    } else {
        check($status === 200 && ($rows['pdo_mysql'] ?? null) === ['ng', '使えない', 'この PHP からは MySQL・MariaDB に接続できない。サーバーの管理画面で PHP の拡張機能を確かめる'] && count($rows) === 1, 'no pdo_mysql: said, nothing tried: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
    }
    check(!str_contains($page, $password) && !$secretIn($rows, $fields), 'the password is not in the page; the rows have no host, database, user or password');
} else {
    $s = json_decode($server2, true);
    $real = ['host' => (string) $s['host'], 'port' => (string) ($s['port'] ?? 3306), 'name' => (string) $s['name'], 'user' => (string) $s['user'], 'password' => (string) $s['password']];
    $prefix = 'wgd' . bin2hex(random_bytes(3)) . '_';
    $real['prefix'] = $prefix;
    $db = new PDO("mysql:host={$s['host']};port=" . (int) ($s['port'] ?? 3306) . ";dbname={$s['name']};charset=utf8mb4", (string) $s['user'], (string) $s['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tables = static function () use ($db, $prefix): array {
        $q = $db->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'");
        $q->execute([str_replace('_', '!_', $prefix) . '%']);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    };
    $version = (string) $db->query('SELECT VERSION()')->fetchColumn();
    [$status, $page, $rows] = $send($real);
    $statuses = array_map(static fn (array $row): string => $row[0], $rows);
    check($status === 200 && $statuses === ['接続' => 'ok', 'バージョン' => 'ok', '照合順序' => 'ok', 'InnoDB' => 'ok', 'テーブル接頭辞' => 'ok', '権限' => 'ok'], "a server that passes ({$version}): " . json_encode($rows, JSON_UNESCAPED_UNICODE));
    check(($rows['照合順序'][1] ?? '') === MysqlDb::serverOf($version)[1] && $tables() === [], 'its collation the one MysqlDb picks; no table left');
    check(!str_contains($page, $real['password']) && !$secretIn($rows, $real), 'the password is not in the page; the rows have no host, database, user or password');
    [, , $rows] = $send(['password' => $real['password'] . '-wrong'] + $real);
    check(str_starts_with($rows['接続'][1] ?? '', 'ユーザー名かパスワードが違う（エラー 1045）'), 'a wrong password: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
    [, , $rows] = $send(['name' => 'wge_no_such_database'] + $real);
    check(str_starts_with($rows['接続'][1] ?? '', 'データベースが無い（エラー 1049）'), 'no such database: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
    $db->exec("CREATE TABLE `{$prefix}users` (id BIGINT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
    $db->exec("INSERT INTO `{$prefix}users` (id) VALUES (1)");
    [, , $rows] = $send($real);
    check(($rows['テーブル接頭辞'][0] ?? '') === 'warn' && ($rows['権限'][0] ?? '') === 'ok', 'a prefix whose tables hold people: a warning (the rights still seen): ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
    $db->exec("DROP TABLE `{$prefix}users`");
    $limited = 'wgediag' . bin2hex(random_bytes(3));
    $limitedPassword = 'ci-only-limited-' . bin2hex(random_bytes(4));
    try {
        $db->exec("CREATE USER '{$limited}'@'%' IDENTIFIED BY '{$limitedPassword}'");
        $db->exec("GRANT SELECT ON `{$s['name']}`.* TO '{$limited}'@'%'");
        [, $page, $rows] = $send(['user' => $limited, 'password' => $limitedPassword] + $real);
        check(($rows['権限'][0] ?? '') === 'ng' && in_array($rows['権限'][1] ?? '', ['DROP が無い', 'CREATE が無い'], true) && !str_contains($page, $limitedPassword), 'a user who may only read: the right missing named: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
        $db->exec("DROP USER '{$limited}'@'%'");
    } catch (PDOException $e) {
        check(false, 'a user who may only read could not be made here: ' . $e->getCode());
    }
    check($tables() === [], 'no table of the prefix left');
}

// ------------------------------------------------- in English: the same rows and results, no Japanese in them
$byId = static function (array $fields, string $lang) use ($url, $cookie, $csrf): array {
    [, , $page] = http('POST', $url, ['op' => 'mysql', 'csrf' => $csrf] + $fields, "{$cookie}; wge_lang={$lang}");
    $config = preg_match('#<script type="application/json" id="wge-config">(.*?)</script>#s', $page, $m) === 1 ? json_decode($m[1], true) : null;
    return [$page, array_column(array_filter((array) ($config['server'] ?? []), static fn (array $row): bool => str_starts_with((string) ($row['id'] ?? ''), 'mysql/')), null, 'id')];
};
$tried = ['the fields' => $fields, 'a wrong prefix' => ['prefix' => 'WGE_'] + $fields, 'no host' => ['host' => ''] + $fields];
if (isset($real)) {
    $tried += ['a server that passes' => $real, 'a wrong password' => ['password' => $real['password'] . '-wrong'] + $real, 'no such database' => ['name' => 'wge_no_such_database'] + $real];
}
foreach ($tried as $what => $given) {
    [, $ja] = $byId($given, 'ja');
    [$page, $en] = $byId($given, 'en');
    $japanese = array_filter($en, static fn (array $row): bool => preg_match('/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ff01}-\x{ff60}]/u', $row['group'] . $row['item'] . $row['value'] . $row['note']) === 1);
    check($en !== [] && array_column($en, 'status', 'id') === array_column($ja, 'status', 'id') && $japanese === [], "in English, {$what}: the same rows, in English: " . json_encode([$ja, $en], JSON_UNESCAPED_UNICODE));
    check(!str_contains($page, '?lang='), "in English, {$what}: no switch of the language there: it would take the result and what was typed away");
    check(str_contains($page, 'Check a MySQL or MariaDB connection') && ($given['password'] === '' || !str_contains($page, $given['password'])) && !$secretIn($en, $given), "in English, {$what}: the form in English, no secret in the page or the rows");
}
check(!isset($tables) || $tables() === [], 'in English: no table of the prefix left');

proc_terminate($server);
proc_close($server);
removeTree($tmp);
fwrite(STDOUT, sprintf("diagnose (php %s, %s): %d passed, %d failed\n", PHP_VERSION, $server2 ? 'a MySQL server' : ($driver ? 'pdo_mysql, no server' : 'no pdo_mysql'), $passed, count($failures)));
foreach ($failures as $f) {
    fwrite(STDOUT, "  FAIL: {$f}\n");
}
exit($failures === [] ? 0 : 1);
