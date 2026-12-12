<?php
// The database of an older version opened by this one (docs/design/updates.md §11 and §11.1,
// mysql.md §2.4): what the catalog added since is made as a new database of this version has it,
// the older rows are kept, and the main ways through work after. The older version is a commit's
// tree (its packages/ folder, taken out with git archive; fixtures/upgrade-from.txt names the commit),
// in the folder WGE_UPGRADE_FROM names.
//   1  the two catalogs, without a server: the older one (read in a process of its own: its class has
//      this one's name) is all in this one, added to only (updates.md §11); what this one adds; what
//      MysqlSql::catalog makes on a server that has the older one: that, and nothing else
//   2  the older version's entry makes the site: an admin, sign-ins that failed and one that did not,
//      a page published, a plugin turned on, a backup. Then this one's entry opens it. On MySQL
//      (WGE_TEST_MYSQL): before, the server lacks just what the catalog adds and its version is the
//      older one's; after, nothing lacks, the version is this one's, and every table is as a new
//      database of this version has it on the same server (columns: type, NULL, default, extra,
//      collation; indexes; foreign keys)
//   3  the older rows kept, the added columns in them as declared; a row written without the added
//      columns takes their declared defaults (on SQLite, in the tables the main ways made: each class
//      adds its columns when it first opens its table)
//   4  the main ways through this version: signing in (a failure counted with where it came from),
//      saving and publishing the page, another plugin turned on, a backup taken, cron, and the older
//      version's backup put back (the title and the added columns changed before, undone by it)
// Usage: WGE_UPGRADE_FROM=<folder> php packages/server/test-db-upgrade.php (WGE_TEST_MYSQL too for a
// server: settings.php's database as JSON). Without WGE_UPGRADE_FROM nothing is tested, and it says
// so; with it, a folder without the older entry is a failure.

declare(strict_types=1);

require __DIR__ . '/PageStore.php';
require __DIR__ . '/MysqlDb.php';
require __DIR__ . '/Schema.php';
require __DIR__ . '/test-db-open.php';

use WebGenEngine\Server\MysqlSql;
use WebGenEngine\Server\Schema;

set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
    // What @ silences (waiting for the built-in server, a page not written) stays silent.
    if ((error_reporting() & $no) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $no, $file, $line);
});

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
    foreach (scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    rmdir($dir);
}

function finish(): never
{
    global $failures, $passed;
    foreach ($failures as $f) {
        echo "FAIL {$f}\n";
    }
    echo 'php ' . PHP_VERSION . ' (db-upgrade' . (TestDb::onMysql() ? ', mysql' : ', sqlite') . "): {$passed} passed, " . count($failures) . " failed\n";
    exit($failures === [] ? 0 : 1);
}

$from = getenv('WGE_UPGRADE_FROM');
if (!is_string($from) || $from === '') {
    echo "test-db-upgrade: skipped: WGE_UPGRADE_FROM names no older version's folder (docs/design/updates.md §11.1 says how to take one out)\n";
    exit(0);
}
$olderServer = rtrim($from, '/') . '/packages/server';
$olderEntry = $olderServer . '/standalone-entry.php';
$entry = __DIR__ . '/standalone-entry.php';
if (!is_file($olderEntry) || !is_file($olderServer . '/Schema.php')) {
    check(false, "WGE_UPGRADE_FROM ({$from}) has no packages/server/standalone-entry.php and Schema.php: no older version to open");
    finish();
}
$tmp = sys_get_temp_dir() . '/wge-test-upgrade-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

// ------------------------------------------------- part 1: the two catalogs

file_put_contents("{$tmp}/older-catalog.php", "<?php\nrequire " . var_export($olderServer . '/Schema.php', true) . ";\necho json_encode(['tables' => WebGenEngine\\Server\\Schema::TABLES, 'digest' => WebGenEngine\\Server\\Schema::digest()]);\n");
$read = proc_open([PHP_BINARY, "{$tmp}/older-catalog.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$olderJson = (string) stream_get_contents($pipes[1]);
$olderErr = (string) stream_get_contents($pipes[2]);
proc_close($read);
$older = json_decode($olderJson, true);
check(is_array($older['tables'] ?? null) && is_string($older['digest'] ?? null), 'the older catalog read: ' . $olderErr);
$olderTables = is_array($older['tables'] ?? null) ? $older['tables'] : [];
$olderDigest = (string) ($older['digest'] ?? '');
check($olderDigest !== Schema::digest(), 'the older catalog is not this one (its version differs): nothing would be tested otherwise');

/** The columns of a table's statements as SQLite gives them, by name, without their place. */
$columnsOf = static function (array $statements): array {
    $out = [];
    foreach (MysqlSql::sqliteColumns($statements) as $c) {
        unset($c['cid']);
        $out[$c['name']] = $c;
    }
    return $out;
};
/** The names of a table's indexes. @return list<string> */
$indexesOf = static fn (array $statements): array => array_map(static fn (string $sql): string => MysqlSql::createIndex($sql)['name'], array_values(array_filter(array_slice($statements, 1), static fn (string $sql): bool => preg_match('/^\s*CREATE\s/i', $sql) === 1)));

$tablesAdded = array_values(array_diff(array_keys(Schema::TABLES), array_keys($olderTables)));
$columnsAdded = [];
$indexesAdded = [];
$lost = [];
foreach ($olderTables as $table => $statements) {
    if (!isset(Schema::TABLES[$table])) {
        $lost[] = "table {$table}";
        continue;
    }
    $was = $columnsOf($statements);
    $is = $columnsOf(Schema::TABLES[$table]);
    foreach ($was as $name => $column) {
        if (!isset($is[$name])) {
            $lost[] = "column {$table}.{$name}";
        } elseif ($is[$name] !== $column) {
            $lost[] = "column {$table}.{$name} changed: " . json_encode([$column, $is[$name]]);
        }
    }
    foreach (array_diff(array_keys($is), array_keys($was)) as $name) {
        $columnsAdded[] = "{$table}.{$name}";
    }
    foreach (array_diff($indexesOf($statements), $indexesOf(Schema::TABLES[$table])) as $name) {
        $lost[] = "index {$name}";
    }
    foreach (array_diff($indexesOf(Schema::TABLES[$table]), $indexesOf($statements)) as $name) {
        $indexesAdded[] = $name;
    }
}
// Those on the older tables, then the new tables' own.
$indexesOnOlder = $indexesAdded;
foreach ($tablesAdded as $table) {
    array_push($indexesAdded, ...$indexesOf(Schema::TABLES[$table]));
}
sort($tablesAdded);
sort($columnsAdded);
sort($indexesAdded);
check($lost === [], 'the older catalog is all in this one, as it was (tables, columns and indexes only added, updates.md §11): ' . implode('; ', $lost));
check($tablesAdded !== [] || $columnsAdded !== [] || $indexesAdded !== [], 'this catalog adds something to the older one');
echo '  added since ' . basename(rtrim($from, '/')) . ': tables ' . implode(', ', $tablesAdded) . '; columns ' . implode(', ', $columnsAdded) . '; indexes ' . implode(', ', $indexesAdded) . "\n";

// What MysqlSql::catalog makes on a server that has the older catalog (as the older version made it):
// what this one adds, and nothing else.
$addedType = new ReflectionMethod(MysqlSql::class, 'addedType');
$olderServerHas = ['tables' => [], 'columns' => [], 'indexes' => []];
foreach ($olderTables as $table => $statements) {
    [, , $types] = MysqlSql::createTable($statements[0], 'wge_', MysqlSql::COLLATION_MYSQL);
    foreach (array_slice($statements, 1) as $sql) {
        if (preg_match('/^\s*ALTER\s/i', $sql) === 1) {
            [, $column] = MysqlSql::addColumn($sql, 'wge_', MysqlSql::COLLATION_MYSQL);
            $types[$column] = $addedType->invoke(null, $sql);
        } else {
            $olderServerHas['indexes']['wge_' . $table][MysqlSql::createIndex($sql)['name']] = true;
        }
    }
    $olderServerHas['tables']['wge_' . $table] = true;
    $olderServerHas['columns']['wge_' . $table] = $types;
}
$made = ['tables' => [], 'columns' => [], 'indexes' => [], 'other' => []];
foreach (MysqlSql::catalog(Schema::TABLES, 'wge_', MysqlSql::COLLATION_MYSQL, $olderServerHas) as $sql) {
    if (preg_match('/^CREATE TABLE IF NOT EXISTS "wge_([a-z0-9_]+)"/', $sql, $m) === 1) {
        $made['tables'][] = $m[1];
    } elseif (preg_match('/^CREATE (?:UNIQUE )?INDEX "([a-z0-9_]+)"/', $sql, $m) === 1) {
        $made['indexes'][] = $m[1];
    } elseif (preg_match('/^ALTER TABLE "wge_([a-z0-9_]+)" ADD COLUMN "([a-z0-9_]+)" TINYINT AS .* ADD UNIQUE KEY/', $sql, $m) === 1) {
        $made['indexes'][] = $m[2];
    } elseif (preg_match('/^ALTER TABLE "wge_([a-z0-9_]+)" ADD COLUMN "([a-z0-9_]+)"/', $sql, $m) === 1) {
        in_array($m[1], $tablesAdded, true) || $made['columns'][] = "{$m[1]}.{$m[2]}";
    } elseif (preg_match('/^ALTER TABLE "wge_([a-z0-9_]+)" MODIFY COLUMN/', $sql, $m) !== 1) {
        $made['other'][] = $sql;
    }
}
sort($made['tables']);
sort($made['columns']);
sort($made['indexes']);
check($made['tables'] === $tablesAdded && $made['columns'] === $columnsAdded && $made['indexes'] === $indexesAdded && $made['other'] === [], 'MysqlSql::catalog on a server with the older catalog makes what this one adds, and nothing else: ' . json_encode($made));

// No index of the catalog is on a long text column with a declared default: MySQL takes no such
// column in an index, so MysqlSql::indexStatements makes it VARCHAR first with MODIFY, which takes its
// DEFAULT away (#245), on a new database and an opened one alike. Said here without a server (part 3
// sees it with one: a row written without the column is refused).
$defaultsLost = [];
foreach (Schema::TABLES as $table => $statements) {
    [, , $types] = MysqlSql::createTable($statements[0], 'wge_', MysqlSql::COLLATION_MYSQL);
    $defaults = array_column(MysqlSql::sqliteColumns($statements), 'dflt_value', 'name');
    $indexes = [];
    foreach (array_slice($statements, 1) as $sql) {
        if (preg_match('/^\s*ALTER\s/i', $sql) === 1) {
            [, $column] = MysqlSql::addColumn($sql, 'wge_', MysqlSql::COLLATION_MYSQL);
            $types[$column] = $addedType->invoke(null, $sql);
        } else {
            $indexes[] = MysqlSql::createIndex($sql);
        }
    }
    foreach ($indexes as $index) {
        foreach ($index['where'] === null ? $index['columns'] : [] as $column) {
            if (in_array($types[$column]['type'] ?? '', ['longtext', 'mediumtext', 'text'], true) && ($defaults[$column] ?? null) !== null) {
                $defaultsLost[] = "{$index['name']} on {$table}.{$column}";
            }
        }
    }
}
check($defaultsLost === [], 'no index on a long text column with a default (MODIFY to VARCHAR would take the default away on MySQL, #245): ' . implode(', ', $defaultsLost));

// ------------------------------------------------- part 2: the older version's site, opened by this one

$data = "{$tmp}/data";
mkdir("{$data}/site", 0775, true);
// The admin's password, made here and never written down.
$password = 'pw-' . bin2hex(random_bytes(12));
$page = "<Section>\n  <Heading level=\"1\">前の版の記事</Heading>\n</Section>\n";
$envFor = static fn (string $origin): array => ['WGE_DATA' => $data, 'WGE_SITE_DIR' => "{$data}/site", 'WGE_ORIGIN' => $origin, 'WGE_SITE_URL' => 'https://www.example.com/', 'WGE_SITE_NAME' => '上げ直しの店', 'WGE_SECOND_FACTOR' => 'optional']
    + array_diff_key(getenv(), array_flip(['WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR', 'WGE_DATA', 'WGE_HOME', 'WGE_BACKUPS']));
/** The entry run as a command: [exit code, output, errors]. */
$run = static function (string $script, array $args, string $stdin = '') use ($data, $envFor): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data), $script, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $envFor('http://127.0.0.1:8999'));
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
/**
 * PHP's built-in server with $script over the data folder: [stop, request]. On MySQL a router of its
 * own for each entry (TestDb::entryRouter keeps one router by database, the first entry's).
 */
$serve = static function (string $script) use ($data, $tmp, $envFor): array {
    $args = TestDb::entryArgs($data);
    $router = $script;
    if ($args !== []) {
        $router = "{$tmp}/router-" . substr(hash('sha256', $script), 0, 12) . '.php';
        file_put_contents($router, "<?php\nrequire_once " . var_export(substr($args[1], strlen('auto_prepend_file=')), true) . ";\nreturn require " . var_export($script, true) . ";\n");
    }
    $port = random_int(20000, 59999);
    $origin = "http://127.0.0.1:{$port}";
    // What it logs, told on a failure at the end.
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', "127.0.0.1:{$port}", $router], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$tmp}/server.log", 'a']], $pipes, null, $envFor($origin));
    for ($i = 0; $i < 100 && ($sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1)) === false; $i++) {
        usleep(50_000);
    }
    if ($sock !== false) {
        fclose($sock);
    }
    $cookie = '';
    $request = static function (string $method, string $path, ?array $input = null) use ($origin, &$cookie): array {
        $headers = ["Origin: {$origin}", 'Content-Type: application/json', 'X-WGE-Request: 1'];
        if ($cookie !== '') {
            $headers[] = "Cookie: {$cookie}";
        }
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $input === null ? '' : json_encode($input, JSON_UNESCAPED_UNICODE), 'ignore_errors' => true, 'timeout' => 60]]);
        $text = @file_get_contents($origin . $path, false, $context);
        $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        foreach ($head as $line) {
            if (preg_match('/^Set-Cookie: ((?:__Host-)?wge-session=[A-Za-z0-9_-]{43})/i', $line, $m) === 1) {
                $cookie = $m[1];
            }
        }
        return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, json_decode((string) $text, true) ?? $text];
    };
    $stop = static function () use ($proc): void {
        proc_terminate($proc);
        proc_close($proc);
    };
    return [$stop, $request];
};
$backupsNow = static fn (): array => array_values(array_filter(scandir("{$data}/backups") ?: [], static fn (string $n): bool => preg_match('/^\d{8}-\d{6}-/', $n) === 1));

// The older version makes the site.
[$code, , $err] = $run($olderEntry, ['--add-admin', 'chief'], $password . "\n");
check($code === 0, 'the older entry makes the admin: ' . $err);
[$stop, $http] = $serve($olderEntry);
[$s1] = $http('POST', '/api/login', ['name' => 'stranger', 'password' => 'not-the-password-1']);
[$s2] = $http('POST', '/api/login', ['name' => 'stranger', 'password' => 'not-the-password-2']);
[$s3] = $http('POST', '/api/login', ['name' => 'chief', 'password' => $password]);
check([$s1, $s2, $s3] === [401, 401, 200], 'the older version: two sign-ins refused, the admin\'s taken: ' . json_encode([$s1, $s2, $s3]));
[$s1, $loaded] = $http('POST', '/api/pages/upgrade/load', ['initialSource' => $page]);
[$s2] = $http('POST', '/api/pages/upgrade/meta', ['title' => '前の版の記事', 'date' => '2026-12-01']);
[$s3, $published] = $http('POST', '/api/pages/upgrade/publish', ['revision' => (int) ($loaded['draft']['revision'] ?? -1)]);
check([$s1, $s2, $s3] === [200, 200, 200], 'the older version: a page loaded, titled and published: ' . json_encode([$s1, $s2, $s3, $published]));
[$s1, $enabled] = $http('POST', '/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
check($s1 === 200, 'the older version: a plugin turned on: ' . json_encode($enabled));
[$s1, $taken] = $http('POST', '/api/backups', []);
$olderBackups = $backupsNow();
check($s1 === 200 && count($olderBackups) === 1, 'the older version: a backup taken: ' . json_encode([$s1, $taken, $olderBackups]));
$stop();
[$code, , $err] = $run($olderEntry, ['--cron']);
check($code === 0, 'the older version\'s cron runs: ' . $err);

// The database as the older version left it.
$onMysql = TestDb::onMysql();
$raw = null;
$prefix = '';
if ($onMysql) {
    $settings = json_decode((string) getenv('WGE_TEST_MYSQL'), true);
    $raw = new PDO('mysql:host=' . $settings['host'] . ';port=' . (int) ($settings['port'] ?? 3306) . ';dbname=' . $settings['name'] . ';charset=utf8mb4', (string) $settings['user'], (string) $settings['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $prepend = (string) file_get_contents(substr(TestDb::entryArgs($data)[1], strlen('auto_prepend_file=')));
    preg_match("/'prefix' => '([a-z0-9_]+)'/", $prepend, $m);
    $prefix = $m[1] ?? '';
} else {
    $raw = new PDO('sqlite:' . $data . '/wge.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
$q = static fn (string $name): string => $onMysql ? '`' . $prefix . $name . '`' : '"' . $name . '"';
/** The catalog's tables, columns and indexes the database lacks (MySQL: the server's; SQLite: of the tables there). */
$lacking = static function (string $p) use ($raw, $onMysql): array {
    $tables = [];
    $columns = [];
    $indexes = [];
    if ($onMysql) {
        $like = str_replace('_', '!_', $p) . '%';
        foreach ($raw->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$like}' ESCAPE '!'")->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
            $tables[substr((string) $table, strlen($p))] = true;
            $columns[substr((string) $table, strlen($p))][(string) $column] = true;
        }
        foreach ($raw->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$like}' ESCAPE '!'")->fetchAll(PDO::FETCH_COLUMN) as $index) {
            $indexes[(string) $index] = true;
        }
    } else {
        foreach ($raw->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $tables[(string) $table] = true;
            foreach ($raw->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $columns[(string) $table][(string) $c['name']] = true;
            }
        }
        foreach ($raw->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(PDO::FETCH_COLUMN) as $index) {
            $indexes[(string) $index] = true;
        }
    }
    $out = [];
    foreach (Schema::TABLES as $table => $statements) {
        if (!isset($tables[$table])) {
            // On SQLite each class makes its tables when it first needs them: one not made is not lacking.
            $onMysql && $out[] = "table {$table}";
            continue;
        }
        foreach (MysqlSql::sqliteColumns($statements) as $c) {
            isset($columns[$table][$c['name']]) || $out[] = "column {$table}.{$c['name']}";
        }
        foreach (array_slice($statements, 1) as $sql) {
            if (preg_match('/^\s*CREATE\s/i', $sql) === 1 && !isset($indexes[MysqlSql::createIndex($sql)['name']])) {
                $out[] = 'index ' . MysqlSql::createIndex($sql)['name'];
            }
        }
    }
    sort($out);
    return $out;
};
// What a database of the older version lacks of this catalog: the columns and indexes added to its
// tables, and the new tables (on SQLite, none: they are made when first needed).
$expected = [...array_map(static fn (string $c): string => "column {$c}", $columnsAdded), ...array_map(static fn (string $i): string => "index {$i}", $indexesOnOlder), ...array_map(static fn (string $t): string => "table {$t}", $tablesAdded)];
sort($expected);
if ($onMysql) {
    check($prefix !== '' && $raw->query("SELECT `catalog` FROM `{$prefix}_lock` WHERE id = 1")->fetchColumn() === $olderDigest, 'before: the database noted as the older catalog\'s (not one this version opened before)');
    check($lacking($prefix) === $expected, 'before: the server lacks just what this catalog adds: ' . json_encode($lacking($prefix)));
} else {
    $before = $lacking('');
    check(array_intersect($before, $expected) !== [] && array_diff($before, $expected) === [], 'before: the file lacks what this catalog adds to its tables, and nothing else: ' . json_encode($before));
}
$olderAttempts = $raw->query('SELECT COUNT(*) FROM ' . $q('login_attempts') . " WHERE name = 'stranger'")->fetchColumn();
check((int) $olderAttempts === 2, 'before: the older version\'s two failed sign-ins kept: ' . $olderAttempts);

// This version opens it.
[$stop, $http] = $serve($entry);
[$s1] = $http('GET', '/api/ping');
check($s1 === 200 || $s1 === 401, 'this version answers over the older database: ' . $s1);
if ($onMysql) {
    check($raw->query("SELECT `catalog` FROM `{$prefix}_lock` WHERE id = 1")->fetchColumn() === Schema::digest(), 'after: the database noted as this catalog\'s');
    check($lacking($prefix) === [], 'after: the server lacks nothing of the catalog: ' . json_encode($lacking($prefix)));
    // The same server's new database of this version, to compare with.
    $fresh = TestDb::open();
    $freshPrefix = $fresh->prefix();
    /** Every table of the catalog as the server has it: columns (without their place), indexes, foreign keys. */
    $shape = static function (string $p) use ($raw): array {
        $like = str_replace('_', '!_', $p) . '%';
        $where = "TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$like}' ESCAPE '!'";
        $out = [];
        foreach ($raw->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE {$where}")->fetchAll(PDO::FETCH_NUM) as $r) {
            $table = substr((string) $r[0], strlen($p));
            if (isset(Schema::TABLES[$table])) {
                $out["{$table}.{$r[1]}"] = array_slice($r, 2);
            }
        }
        foreach ($raw->query("SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS WHERE {$where}")->fetchAll(PDO::FETCH_NUM) as $r) {
            $table = substr((string) $r[0], strlen($p));
            if (isset(Schema::TABLES[$table])) {
                $out["{$table} index {$r[1]} {$r[2]}"] = [(string) $r[3], (string) $r[4], $r[5] === null ? null : (string) $r[5]];
            }
        }
        $fk = "SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME LIKE '{$like}' ESCAPE '!' AND k.REFERENCED_TABLE_NAME IS NOT NULL";
        foreach ($raw->query($fk)->fetchAll(PDO::FETCH_NUM) as $r) {
            $table = substr((string) $r[0], strlen($p));
            if (isset(Schema::TABLES[$table])) {
                $out["{$table} foreign {$r[1]}"] = [substr((string) $r[2], strlen($p)), (string) $r[3], (string) $r[4]];
            }
        }
        ksort($out);
        return $out;
    };
    $upgraded = $shape($prefix);
    $new = $shape($freshPrefix);
    $differ = [];
    foreach (array_unique([...array_keys($upgraded), ...array_keys($new)]) as $key) {
        if (($upgraded[$key] ?? null) !== ($new[$key] ?? null)) {
            $differ[$key] = ['opened' => $upgraded[$key] ?? null, 'new' => $new[$key] ?? null];
        }
    }
    check($differ === [] && count($upgraded) > 100, 'after: every table as on a new database of this version on the same server (columns, indexes, foreign keys; ' . count($upgraded) . ' things): ' . json_encode($differ, JSON_UNESCAPED_UNICODE));
    $fresh = null;
}

// ------------------------------------------------- part 3: the older rows, and the added columns' defaults

/** A column's declared default as a value read back (null: none, NULL). */
$declared = static function (?string $default): ?string {
    if ($default === null || strtoupper($default) === 'NULL') {
        return null;
    }
    return preg_match("/^'(.*)'$/s", $default, $m) === 1 ? str_replace("''", "'", $m[1]) : $default;
};
$row = $raw->query('SELECT title, featured, seo_title, noindex FROM ' . $q('page_meta') . " WHERE id = 'upgrade'")->fetch(PDO::FETCH_ASSOC);
check($row !== false && $row['title'] === '前の版の記事', 'the older page\'s title kept: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
$olderAttempts = $raw->query('SELECT source FROM ' . $q('login_attempts') . " WHERE name = 'stranger'")->fetchAll(PDO::FETCH_COLUMN);
$olderPlugin = $raw->query('SELECT permissions, approved_at FROM ' . $q('plugin_state') . " WHERE id = 'nav-menu'")->fetch(PDO::FETCH_ASSOC);
check($olderPlugin !== false && str_contains((string) $olderPlugin['permissions'], 'viewer-script') && (int) $olderPlugin['approved_at'] > 0, 'the older approval kept: ' . json_encode($olderPlugin));
// Each added column, in the older rows of its table, and in a row written now without it. Every
// other column with a declared default too, in such a row: an index made on a long text column
// changes its type with MODIFY, which takes its DEFAULT away on MySQL (#245), new databases and
// opened ones alike, so that comparing the two does not see it.
$probed = $columnsAdded;
foreach (Schema::TABLES as $table => $statements) {
    foreach (MysqlSql::sqliteColumns($statements) as $c) {
        if ($c['dflt_value'] !== null && !in_array("{$table}.{$c['name']}", $probed, true)) {
            $probed[] = "{$table}.{$c['name']}";
        }
    }
}
$inRows = [];
$written = [];
$probes = 0;
foreach ($probed as $added) {
    [$table, $column] = explode('.', $added);
    $columns = array_column(MysqlSql::sqliteColumns(Schema::TABLES[$table]), null, 'name');
    $want = $declared($columns[$column]['dflt_value']);
    // On SQLite, the tables and columns the code has made by now.
    $there = $onMysql || in_array($column, array_column($raw->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
    if (!$there) {
        continue;
    }
    $probes++;
    // (The older approval's count of scripts is written by this version's first request: part 4.)
    foreach (in_array($added, $columnsAdded, true) ? $raw->query("SELECT `{$column}` FROM " . $q($table) . ($added === 'plugin_state.scripts' ? " WHERE id <> 'nav-menu'" : ''))->fetchAll(PDO::FETCH_COLUMN) : [] as $value) {
        if (($value === null ? null : (string) $value) !== $want) {
            $inRows[] = "{$added}: " . json_encode($value) . ' (declared ' . json_encode($want) . ')';
        }
    }
    // A row written without it (the other columns given, a CHECK's first value where there is one;
    // foreign keys not held to), taken back.
    preg_match_all('/CHECK \((\w+) (?:IN \(([^)]*)\)|= ([^\s)]+))\)/', Schema::TABLES[$table][0], $checks, PREG_SET_ORDER);
    $allowed = [];
    foreach ($checks as $m) {
        $first = trim(explode(',', ($m[2] ?? '') !== '' ? $m[2] : $m[3])[0]);
        $allowed[$m[1]] = preg_match("/^'(.*)'$/", $first, $s) === 1 ? $s[1] : (int) $first;
    }
    $give = [];
    foreach ($columns as $name => $c) {
        // A key too (SQLite's TEXT PRIMARY KEY says it takes NULL; MySQL's does not).
        if ($name !== $column && (((int) $c['notnull'] === 1 && $c['dflt_value'] === null) || (int) $c['pk'] > 0)) {
            $give[$name] = $allowed[$name] ?? (stripos((string) $c['type'], 'INT') !== false ? 987654321 : 'wge-upgrade-probe');
        }
    }
    $onMysql ? $raw->exec('SET FOREIGN_KEY_CHECKS = 0') : $raw->exec('PRAGMA foreign_keys = OFF');
    $raw->beginTransaction();
    try {
        $raw->prepare('INSERT INTO ' . $q($table) . ' (' . implode(', ', array_map(static fn (string $n): string => "`{$n}`", array_keys($give))) . ') VALUES (' . implode(', ', array_fill(0, count($give), '?')) . ')')->execute(array_values($give));
        $read = $raw->prepare("SELECT `{$column}` FROM " . $q($table) . ' WHERE ' . implode(' AND ', array_map(static fn (string $n): string => "`{$n}` = ?", array_keys($give))));
        $read->execute(array_values($give));
        $value = $read->fetchColumn();
        // A statement left open would hold SQLite's file for the entry's writes after.
        $read->closeCursor();
        if (($value === null ? null : (string) $value) !== $want) {
            $written[] = "{$added}: " . json_encode($value) . ' (declared ' . json_encode($want) . ')';
        }
    } catch (Throwable $e) {
        $written[] = "{$added}: " . $e->getMessage();
    } finally {
        $raw->rollBack();
        $onMysql ? $raw->exec('SET FOREIGN_KEY_CHECKS = 1') : $raw->exec('PRAGMA foreign_keys = ON');
    }
}
check($inRows === [], 'the added columns in the older rows: as declared: ' . implode('; ', $inRows));
check($written === [] && $probes >= count($columnsAdded), "a row written without a column (the added ones, and each with a declared default; {$probes} looked at): it takes its declared default: " . implode('; ', $written));
check($olderAttempts === ['', ''], 'the older failed sign-ins: no place they came from (the column\'s default): ' . json_encode($olderAttempts));

// ------------------------------------------------- part 4: the main ways through this version

[$s1] = $http('POST', '/api/login', ['name' => 'stranger', 'password' => 'not-the-password-3']);
[$s2] = $http('POST', '/api/login', ['name' => 'chief', 'password' => $password]);
$sources = $raw->query('SELECT source FROM ' . $q('login_attempts') . " WHERE name = 'stranger' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
check([$s1, $s2] === [401, 200] && count($sources) === 3 && $sources[2] !== '', 'signing in: one refused, counted with where it came from; the admin\'s taken: ' . json_encode([$s1, $s2, $sources]));
$scripts = $raw->query('SELECT scripts FROM ' . $q('plugin_state') . " WHERE id = 'nav-menu'")->fetchColumn();
check((string) $scripts === '1', 'the older approval counted at the first request that read it (its one script; plugins.md §8.6.1 の 5): ' . json_encode($scripts));
[$s1, $loaded] = $http('POST', '/api/pages/upgrade/load', ['initialSource' => $page]);
$newer = str_replace('前の版の記事', '今の版の記事', $page);
[$s2, $saved] = $http('POST', '/api/pages/upgrade/draft', ['source' => $newer, 'baseRevision' => (int) ($loaded['draft']['revision'] ?? -1)]);
[$s3, $published] = $http('POST', '/api/pages/upgrade/publish', ['revision' => (int) ($saved['revision'] ?? $saved['draft']['revision'] ?? -1)]);
check([$s1, $s2, $s3] === [200, 200, 200], 'the older page loaded, saved and published: ' . json_encode([$s1, $s2, $s3, $saved, $published], JSON_UNESCAPED_UNICODE));
$siteHtml = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$data}/site", FilesystemIterator::SKIP_DOTS)) as $file) {
    if (str_ends_with((string) $file, '.html')) {
        $siteHtml .= (string) file_get_contents((string) $file);
    }
}
check(str_contains($siteHtml, '今の版の記事'), 'and its published page written');
[$s1, $enabled] = $http('POST', '/api/plugins/collection-filter/enable', ['permissions' => ['viewer-script']]);
check($s1 === 200, 'another plugin turned on: ' . json_encode($enabled));
// A backup taken by this version (the older version's cron took the day's: this one's would take none).
$before = $backupsNow();
[$s1, $taken] = $http('POST', '/api/backups', []);
$newerBackups = array_values(array_diff($backupsNow(), $before));
check($s1 === 200 && count($newerBackups) === 1 && ($taken['backup']['id'] ?? null) === ($newerBackups[0] ?? false) && ($taken['backup']['complete'] ?? null) === true, 'a backup taken by this version: ' . json_encode([$s1, $taken, $newerBackups]));
// The page's title and its added columns changed now, for putting the older backup back to undo.
[$s1, $titled] = $http('POST', '/api/pages/upgrade/meta', ['title' => '今の版の題名', 'date' => '2026-12-01', 'seoTitle' => '今の版の検索向けの題名', 'noindex' => true]);
$meta = $raw->query('SELECT title, seo_title, noindex FROM ' . $q('page_meta') . " WHERE id = 'upgrade'")->fetch(PDO::FETCH_NUM);
check($s1 === 200 && is_array($meta) && [(string) $meta[0], (string) $meta[1], (string) $meta[2]] === ['今の版の題名', '今の版の検索向けの題名', '1'], 'the page retitled, its search title and noindex set (the added columns): ' . json_encode([$s1, $titled, $meta], JSON_UNESCAPED_UNICODE));
$stop();
[$code, , $err] = $run($entry, ['--cron']);
check($code === 0, 'cron runs: ' . $err);
[$code, $out, $err] = $run($entry, ['--restore-backup', $olderBackups[0] ?? 'none']);
check($code === 0, 'the older version\'s backup put back: ' . trim($out . $err));
if (!$onMysql) {
    // SQLite's file may be another one now.
    $raw = new PDO('sqlite:' . $data . '/wge.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
try {
    $meta = $raw->query('SELECT title, featured, seo_title, noindex FROM ' . $q('page_meta') . " WHERE id = 'upgrade'")->fetch(PDO::FETCH_NUM);
} catch (Throwable $e) {
    $meta = $e->getMessage();
}
check(is_array($meta) && [(string) $meta[0], (string) $meta[1], (string) $meta[2], (string) $meta[3]] === ['前の版の記事', '', '', '0'], 'and its page back, the columns its backup had not at their defaults: ' . json_encode($meta, JSON_UNESCAPED_UNICODE));
[$stop, $http] = $serve($entry);
[$s1] = $http('POST', '/api/login', ['name' => 'chief', 'password' => $password]);
[$s2, $loaded] = $http('POST', '/api/pages/upgrade/load', ['initialSource' => $page]);
check($s1 === 200 && $s2 === 200 && ($loaded['draft']['source'] ?? null) === $page, 'after putting it back: signing in, and the page\'s draft as the older version had it: ' . json_encode([$s1, $s2, $loaded['draft'] ?? null], JSON_UNESCAPED_UNICODE));
$stop();

$raw = null;
if ($failures !== []) {
    // The built-in servers' errors (requests not, nor the lines of each request's start and end).
    foreach (file("{$tmp}/server.log", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/\] (?:\[\d+\]: )?(?:\d|\S+:\d+ (?:Accepted|Closing))/', $line) !== 1) {
            echo '  server: ' . mb_strimwidth($line, 0, 400) . "\n";
        }
    }
}
removeTree($tmp);
finish();
