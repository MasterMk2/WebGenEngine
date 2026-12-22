<?php
// Tests for the MySQL layer (MysqlDb.php; docs/design/mysql.md §2, §3, §6 PR 4) and the table
// catalog (Schema.php; §2.4, §6 3):
//   1  SQLite does not go through it: Db::open gives a plain PDO, as before
//   2  settings.php's database: what is refused and why, never saying its password; the entry
//      takes one written right (settings.php's, never the tests' constant with WGE_HOME)
//   3  the reading, as strings: the tables' names prefixed where they stand as tables (not "terms"
//      the column, not in strings), sqlite_master as the ledger, INSERT OR IGNORE and OR REPLACE,
//      ON CONFLICT … DO UPDATE, RELEASE, the PRAGMAs, what is refused (ATTACH, DROP, …); and every
//      SQL string of WebGenEngine's PHP that starts a statement is read without an error
//   4  the tables: every CREATE TABLE, CREATE INDEX and ADD COLUMN of WebGenEngine's PHP is read,
//      and the rules of §3.3 and §3.4 on some. The catalog: each of those statements is in it as
//      the class writes it, and nothing else is (what to put where, said on a failure); none is put
//      together where the test cannot read it, but those named; its tables those of Backups and
//      SiteSource; what it makes on a server that has none, some or all of it (strings); its
//      columns as SQLite's PRAGMA table_info gives them (on SQLite)
//   5  with a server (WGE_TEST_MYSQL: settings.php's database as JSON, the prefix made here; CI's
//      MariaDB and MySQL): the version and its collation; every table of the catalog made at the
//      first opening, with its columns and indexes, the pages' tables alone noted in the ledger;
//      PRAGMA table_info from the catalog; a new version's tables, columns and indexes added at the
//      next opening, the rows kept; a page saved, published and its autosaves pruned through
//      PageStore; keys, order and counts the same as SQLite's (the same statements run on both); a
//      write outside a transaction waits for another's lock; a second transaction refused; a table
//      of the catalog made inside a transaction that had read and written pages, then read and
//      written in it (no 1205, no 1412) and taken back from the ledger by its rollback; a table not
//      in the catalog refused inside a transaction, the transaction kept; a column added; an index
//      on a long text column; one live edition
// Usage: php packages/server/test-db.php [--sql]
//   --sql prints the catalog as MySQL makes it on an empty database (prefix wge_, MariaDB's
//   collation), for a server's client; nothing is tested.

declare(strict_types=1);

require __DIR__ . '/PageStore.php';
require __DIR__ . '/MysqlDb.php';
// The password may be read from a file of its own, as every secret's (mysql.md §3.1).
require __DIR__ . '/SecretFile.php';
require __DIR__ . '/Schema.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/SiteSource.php';
// The updater's self-check on MySQL (part 2 and 5): its throwaway prefix, swept by cron.
require __DIR__ . '/Integrity.php';
require __DIR__ . '/Updates.php';

use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Db;
use WebGenEngine\Server\MysqlDb;
use WebGenEngine\Server\MysqlSql;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Schema;
use WebGenEngine\Server\SiteSource;

set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $no, $file, $line);
});

$failures = [];
$passed = 0;
$info = [];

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

/** The message of what $run throws, or null when it throws nothing. */
function thrown(\Closure $run): ?string
{
    try {
        $run();
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    return null;
}

/**
 * The SQL strings of WebGenEngine's PHP (not its tests, nor the catalog, Schema.php, which repeats
 * the classes' DDL), as written: [file, line, text]. Strings with "$" in double quotes are left out
 * (they are put together at run time).
 *
 * @return list<array{0: string, 1: int, 2: string}>
 */
function sqlStrings(): array
{
    $out = [];
    foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
        if (str_starts_with(basename($file), 'test') || basename($file) === 'Schema.php') {
            continue;
        }
        foreach (token_get_all((string) file_get_contents($file)) as $t) {
            if (!is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $raw = $t[1];
            $text = $raw[0] === "'"
                ? strtr(substr($raw, 1, -1), ['\\\\' => '\\', "\\'" => "'"])
                : stripcslashes(substr($raw, 1, -1));
            $out[] = [basename($file), $t[2], $text];
        }
    }
    return $out;
}

/**
 * The pieces of string of WebGenEngine's PHP (not its tests, the layer's own MysqlDb.php nor the
 * catalog) that begin a statement making or changing a table: [file, line, text, whole]. whole: a
 * string of its own, not put together with "." nor with a "$" in double quotes.
 *
 * @return list<array{0: string, 1: int, 2: string, 3: bool}>
 */
function ddlPieces(): array
{
    $out = [];
    foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
        $base = basename($file);
        if (str_starts_with($base, 'test') || in_array($base, ['MysqlDb.php', 'Schema.php'], true)) {
            continue;
        }
        $tokens = array_values(array_filter(token_get_all((string) file_get_contents($file)), static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $i => $t) {
            if (!is_array($t) || !in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                continue;
            }
            $whole = $t[0] === T_CONSTANT_ENCAPSED_STRING;
            $text = $whole
                ? ($t[1][0] === "'" ? strtr(substr($t[1], 1, -1), ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes(substr($t[1], 1, -1)))
                : $t[1];
            if (preg_match('/^\s*(CREATE\s+(TEMP\w*\s+)?(TABLE|INDEX|UNIQUE\s+INDEX|VIEW|TRIGGER)|ALTER\s+TABLE|DROP\s+(TABLE|INDEX|VIEW|TRIGGER))\b/i', $text) !== 1) {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            $whole = $whole && $before !== '.' && !(is_array($before) && $before[0] === T_CONCAT_EQUAL) && ($tokens[$i + 1] ?? null) !== '.';
            $out[] = [$base, $t[2], $text, $whole];
        }
    }
    return $out;
}

/** @return list<string> the statements of WebGenEngine's PHP that $pattern begins */
function statementsLike(string $pattern): array
{
    return array_values(array_map(static fn (array $s): string => $s[2], array_filter(sqlStrings(), static fn (array $s): bool => preg_match($pattern, $s[2]) === 1)));
}

$squash = static fn (string $s): string => trim((string) preg_replace('/\s+/', ' ', $s));

// ------------------------------------------------- --sql: the tables as MySQL makes them

if (($argv[1] ?? '') === '--sql') {
    echo "SET SESSION sql_mode = '" . MysqlSql::SQL_MODE . "';\nSET FOREIGN_KEY_CHECKS = 0;\n";
    foreach (MysqlSql::catalog(Schema::TABLES, 'wge_', MysqlSql::COLLATION_MARIADB, []) as $statement) {
        echo $statement, ";\n";
    }
    exit(0);
}

// ------------------------------------------------- part 1: SQLite does not go through the layer

$tmp = sys_get_temp_dir() . '/wge-test-db-' . bin2hex(random_bytes(4));
mkdir($tmp);
$sqlite = Db::open($tmp);
check(get_class($sqlite) === PDO::class && is_file($tmp . '/wge.sqlite'), 'SQLite: Db::open gives a plain PDO on wge.sqlite, as before (' . get_class($sqlite) . ')');
check((int) $sqlite->query('PRAGMA busy_timeout')->fetchColumn() === Db::BUSY_MS && (int) $sqlite->query('PRAGMA foreign_keys')->fetchColumn() === 1, 'SQLite: the busy timeout and the foreign keys as before');
check(Db::databaseProblem(null) === null && !defined(Db::class . '::NOT_YET'), 'settings.php without a database: SQLite; with one written right, MySQL (no longer refused, Db::NOT_YET gone)');
$sqlite = null;

// ------------------------------------------------- part 2: settings.php's database

$good = ['driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'name' => 'example_wge', 'user' => 'example_wge', 'password' => 'change-me', 'prefix' => 'wge_'];
check(MysqlDb::problem($good) === null && Db::databaseProblem($good) === null, 'MySQL\'s settings as mysql.md §3.1 has them are taken');
check(MysqlDb::problem(array_diff_key($good, ['port' => 1, 'prefix' => 1])) === null, 'the port and the prefix may be left out');
// The password read from a file of its own, passwordFile (mysql.md §3.1; as smtp's, mail.md §16.5).
$pwDir = $tmp . '-password-files';
mkdir($pwDir . '/site/inside', 0777, true);
$pwWrite = static function (string $name, string $text) use ($pwDir): string {
    file_put_contents($pwDir . '/' . $name, $text);
    return $pwDir . '/' . $name;
};
$noPassword = array_diff_key($good, ['password' => 1]);
[$read, $why] = MysqlDb::passwordFromFile($noPassword + ['passwordFile' => $pwWrite('crlf-bom', "\xEF\xBB\xBFfile-secret-1\r\n")], [$pwDir . '/site']);
check($why === null && is_array($read) && ($read['password'] ?? null) === 'file-secret-1' && !array_key_exists('passwordFile', $read) && MysqlDb::problem($read) === null, 'passwordFile: the password is the file\'s (its BOM and line end taken off), passwordFile gone, the settings as problem() takes them');
check(MysqlDb::passwordFromFile($good) === [$good, null] && MysqlDb::passwordFromFile(null) === [null, null] && MysqlDb::passwordFromFile('x') === ['x', null], 'without passwordFile, the settings come back as they are (problem() says what is wrong with them)');
check(MysqlDb::passwordFromFile($good + ['passwordFile' => '']) === [$good, null] && MysqlDb::passwordFromFile($good + ['passwordFile' => null]) === [$good, null], 'an empty passwordFile, or null, is none');
check(MysqlDb::problem($good + ['passwordFile' => '/x']) !== null && str_contains((string) MysqlDb::problem(['x' => 1] + $good), 'and passwordFile in place of password'), 'passwordFile never reaches problem() (the entry reads it first); a key it does not know names it as taken');
$pwRefused = [
    'both password and passwordFile' => [$good + ['passwordFile' => $pwDir . '/crlf-bom'], 'settings.php: database.password and database.passwordFile go one or the other, never both'],
    'a relative path' => [$noPassword + ['passwordFile' => 'db-password'], 'settings.php: database.passwordFile must be the absolute path of a file that holds the password, such as /run/secrets/db-password'],
    'no such file' => [$noPassword + ['passwordFile' => $pwDir . '/no-such-file'], 'settings.php: database.passwordFile cannot be read (no such file, a folder, or not readable by PHP: its rights or open_basedir)'],
    'a folder' => [$noPassword + ['passwordFile' => $pwDir . '/site'], 'settings.php: database.passwordFile cannot be read (no such file, a folder, or not readable by PHP: its rights or open_basedir)'],
    'empty' => [$noPassword + ['passwordFile' => $pwWrite('empty', "\n")], 'settings.php: database.passwordFile is empty'],
    'two lines' => [$noPassword + ['passwordFile' => $pwWrite('two', "file-secret-1\nfile-secret-2\n")], 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'],
    'longer than 512 bytes' => [$noPassword + ['passwordFile' => $pwWrite('long', str_repeat('p', 513))], 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'],
    'larger than a password can be' => [$noPassword + ['passwordFile' => $pwWrite('huge', str_repeat('p', 5000))], 'settings.php: database.passwordFile is larger than a password can be (at most 512 bytes)'],
    // One line of UTF-8 with no control character, as one written in settings.php (the review, low 2).
    'a tab inside' => [$noPassword + ['passwordFile' => $pwWrite('tab', "file\tsecret-1")], 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'],
    'a CR alone at its end' => [$noPassword + ['passwordFile' => $pwWrite('cr', "file-secret-1\r")], 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'],
    'a DEL inside' => [$noPassword + ['passwordFile' => $pwWrite('del', "file\x7Fsecret-1")], 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'],
    'a NUL inside' => [$noPassword + ['passwordFile' => $pwWrite('nul', "file\0secret-1")], 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'],
    'not UTF-8' => [$noPassword + ['passwordFile' => $pwWrite('latin1', "file-secret-1\xE9")], 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'],
    // A password that is empty is a password too (MySQL takes one): with a passwordFile, both (the review, info 1).
    'an empty password with a passwordFile' => [$noPassword + ['password' => '', 'passwordFile' => $pwDir . '/crlf-bom'], 'settings.php: database.password and database.passwordFile go one or the other, never both'],
    'inside the site\'s folder' => [$noPassword + ['passwordFile' => $pwWrite('site/inside/db-password', "file-secret-1\n")], 'settings.php: database.passwordFile is inside the site\'s folder (siteDir), which the web server hands out as it is; put it outside'],
];
foreach ($pwRefused as $what => [$settingsWithFile, $says]) {
    [$read, $why] = MysqlDb::passwordFromFile($settingsWithFile, [$pwDir . '/site']);
    check($read === null && $why === $says, "passwordFile refused: {$what} (" . json_encode($why) . ')');
}
// The updater's self-check (updates.md §5, mysql.md §4.2): a throwaway prefix of its own form, one
// the layer takes; only one of that form, never the site's own, is ever taken away, refused before
// anything is asked of a server (none listens here).
$throwaway = MysqlDb::throwawayPrefix();
check(preg_match(MysqlDb::THROWAWAY, $throwaway) === 1 && preg_match(MysqlSql::PREFIX, $throwaway) === 1 && $throwaway !== MysqlDb::throwawayPrefix(), "a throwaway prefix ({$throwaway}): of its form, one the layer takes, new each time");
$closedPort = ['host' => '127.0.0.1', 'port' => 9] + $good;
check(!MysqlDb::dropThrowaway($closedPort, 'wge_') && !MysqlDb::dropThrowaway($closedPort, 'wgck0123abc_') && !MysqlDb::dropThrowaway(['prefix' => 'wgck0123abcd_'] + $closedPort, 'wgck0123abcd_')
    && !MysqlDb::dropThrowaway(['x' => 1] + $closedPort, $throwaway) && !MysqlDb::dropThrowaway($closedPort, $throwaway), 'tables taken away only for a throwaway prefix, never the site\'s own; false where the server is not there (never an exception)');
// Cron's sweep of a throwaway prefix noted, the server not there: nothing thrown, the note kept for the next run.
$kitSweep = $tmp . '-kit-sweep';
mkdir($kitSweep . '/data/updates', 0777, true);
file_put_contents($kitSweep . '/data/updates/' . \WebGenEngine\Server\Updates::CHECK_PREFIXES, json_encode([$throwaway]));
$swept = thrown(static fn () => (new \WebGenEngine\Server\Updates($kitSweep, $kitSweep, null, $kitSweep . '/data', 'off', database: $closedPort))->cronStep());
check($swept === null && json_decode((string) file_get_contents($kitSweep . '/data/updates/' . \WebGenEngine\Server\Updates::CHECK_PREFIXES), true) === [$throwaway], 'cron\'s sweep, the server not there: nothing thrown, the throwaway prefix still noted for the next run');
removeTree($kitSweep);
// A server's error number, taken one way wherever it is wanted (the installer's check, the outages
// noted, a self-check's database): the driver's, else the one in its words, "[2002]" as a
// connection says it or "error: 2006" as a statement does; 0 for none. Never the words themselves.
$withInfo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
$withInfo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
$errors = [
    'a connection\'s' => [new \PDOException('SQLSTATE[HY000] [2002] Connection refused (wge_user@db.example.com)'), 2002],
    'the driver\'s' => [$withInfo, 1205],
    'a statement\'s' => [new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'), 2006],
    'none' => [new \RuntimeException('nothing of a server\'s'), 0],
];
$numbers = [];
foreach ($errors as $what => [$error, $number]) {
    try {
        $numbers[$what] = [MysqlDb::errorNumber($error), \WebGenEngine\Server\MysqlOutage::code($error), MysqlDb::errorNumberIn($error->getMessage())];
    } catch (\Error $e) {
        $numbers[$what] = 'not there: ' . $e->getMessage();
    }
}
check($numbers === ['a connection\'s' => [2002, 2002, 2002], 'the driver\'s' => [1205, 1205, 1205], 'a statement\'s' => [2006, 2006, 2006], 'none' => [0, 0, 0]], 'the error\'s number, one way: ' . json_encode($numbers));
$numberSource = (string) file_get_contents(__DIR__ . '/MysqlDb.php');
check(substr_count($numberSource, '\d{4') === 3 && substr_count($numberSource, 'preg_match(\'/SQLSTATE\[') === 1, 'MysqlDb.php reads an error\'s number out of its words in one place (errorNumberIn: after SQLSTATE[…] as PDO writes it, or the records\' own form)');

// The independent review of the layer (2026-12-12; low 1 to 7, its PoC rewrite-cases.php): the layer's
// edges, without a server.
$edge = static function (string $sql): string {
    try {
        return MysqlSql::statement($sql, 'pfx_')[0];
    } catch (\Throwable) {
        return 'refused';
    }
};
// 1. Every table of a FROM's list prefixed, the second after a comma too (it was left: page_meta).
check($edge('SELECT pages.id FROM pages, page_meta WHERE pages.id = page_meta.id') === 'SELECT pfx_pages.id FROM pfx_pages, pfx_page_meta WHERE pfx_pages.id = pfx_page_meta.id'
    && $edge('SELECT p.id FROM pages p, page_meta AS m, terms WHERE p.id = m.id') === 'SELECT p.id FROM pfx_pages p, pfx_page_meta AS m, pfx_terms WHERE p.id = m.id'
    && $edge('SELECT id FROM pages WHERE id IN (1, 2) ORDER BY id, at') === 'SELECT id FROM pfx_pages WHERE id IN (1, 2) ORDER BY id, at', 'low 1: a FROM of tables by commas: each prefixed (and no list after it taken for tables): ' . $edge('SELECT pages.id FROM pages, page_meta WHERE pages.id = page_meta.id'));
// … and a comma of a FROM's list the reading does not follow (after a subquery, a schema's name, a
// join) refused, never sent with the table after it unprefixed.
$notFollowed = array_filter([
    'SELECT x.id FROM (SELECT id FROM pages) AS x, page_meta',
    'SELECT 1 FROM information_schema.TABLES, pages',
    'SELECT 1 FROM pages JOIN page_meta ON pages.id = page_meta.id, terms',
    'SELECT 1 FROM pages p JOIN page_meta m USING (id), terms t',
], static fn (string $sql): bool => $edge($sql) !== 'refused');
check($notFollowed === [] && $edge('SELECT 1 FROM pages LEFT JOIN page_meta ON (pages.id = page_meta.id AND page_meta.k IN (1, 2)) WHERE pages.a IN (3, 4) GROUP BY a, b ORDER BY a, b LIMIT 1, 2') !== 'refused'
    && $edge('UPDATE pages, page_meta SET pages.a = 1, page_meta.b = 2') === 'UPDATE pfx_pages, pfx_page_meta SET pfx_pages.a = 1, pfx_page_meta.b = 2', 'low 1: a comma the reading does not follow is refused; the lists of IN, GROUP, ORDER, LIMIT and SET are not FROM\'s: ' . json_encode(array_map($edge, array_values($notFollowed))));
// 2. Strings read as MySQL will read them: a backslash is a character there too (NO_BACKSLASH_ESCAPES),
//    as in SQLite and in the layer's own reading ('' alone escapes a quote).
check(str_contains(MysqlSql::SQL_MODE, 'NO_BACKSLASH_ESCAPES') && $edge("SELECT id FROM pages WHERE id = 'x\\' AND id IN (SELECT id FROM deleted_pages)") === "SELECT id FROM pfx_pages WHERE id = 'x\\' AND id IN (SELECT id FROM pfx_deleted_pages)", 'low 2: MySQL reads a backslash in a string as SQLite and the layer do (NO_BACKSLASH_ESCAPES in the session\'s sql_mode)');
// 3. One statement to a string: a ";" before another statement is refused (one at the end, or in a string, is not).
check($edge('DELETE FROM pages; DROP TABLE users') === 'refused' && $edge('SAVEPOINT a; DROP TABLE users') === 'refused' && $edge('SELECT 1 FROM pages; ') !== 'refused' && $edge("SELECT 1 FROM pages WHERE id = 'a;b'") !== 'refused', 'low 3: a second statement in the same string is refused, before anything is sent');
// 4, 5. What every connection is opened with (MysqlDb::connectOptions, by name; options() as PDO's
//    attributes): connecting bounded, each read bounded, one statement a string; TLS where settings.php asks.
$connect = static fn (array $settings): mixed => method_exists(MysqlDb::class, 'connectOptions') ? MysqlDb::connectOptions($settings) : null;
$plain = $connect($good);
check(is_array($plain) && defined(MysqlDb::class . '::CONNECT_SECONDS') && defined(MysqlDb::class . '::READ_SECONDS') && $plain['timeout'] === constant(MysqlDb::class . '::CONNECT_SECONDS') && constant(MysqlDb::class . '::READ_SECONDS') >= 60
    && $plain['multiStatements'] === false && array_key_exists('sslCa', $plain) && $plain['sslCa'] === null, 'low 4: connecting and each read bounded, one statement a string: ' . json_encode($plain));
$tls = ['ssl' => ['ca' => '/etc/ssl/certs/ca-certificates.crt', 'verify' => true]] + $good;
$withTls = $connect($tls);
check(MysqlDb::problem($tls) === null && is_array($withTls) && $withTls['sslCa'] === '/etc/ssl/certs/ca-certificates.crt' && $withTls['sslVerify'] === true, 'low 5: TLS: settings.php\'s database may name a CA, the server\'s certificate checked against it');
foreach (['not a list' => 'yes', 'a key it does not know' => ['ca' => '/x.pem', 'cert' => '/y.pem'], 'no CA' => ['verify' => true], 'a CA not a path' => ['ca' => ''], 'verify not true or false' => ['ca' => '/x.pem', 'verify' => 'yes']] as $what => $ssl) {
    check(is_string(MysqlDb::problem(['ssl' => $ssl] + $good)), "low 5: TLS settings refused: {$what}");
}
// 6. What goes into a record (cron's report, the update's history, an import's reason): a server's
//    error by its number alone, never its words (they name the user and the host); SQLite's as they are.
$shown = static fn (string $words): string => method_exists(Db::class, 'errorShown') ? Db::errorShown($words) : $words;
check($shown("SQLSTATE[HY000] [1045] Access denied for user 'wge_user'@'db.example.com' (using password: YES)") === 'database server error 1045'
    && $shown("SQLSTATE[42000]: Syntax error or access violation: 1142 SELECT command denied to user 'wge_user'@'web.example.com' for table 'wge_pages'") === 'database server error 1142'
    && $shown('SQLSTATE[HY000]: General error: 5 database is locked') === 'SQLSTATE[HY000]: General error: 5 database is locked', 'low 6: a server\'s error said by its number alone, never the user nor the host; SQLite\'s words kept');
// An import's reason, as an update's self-check reads it (Backups::importRows → Updates::fillCheck →
// serverWouldNot): said once, its number still read.
$reason = 'nothing put in; the database refused it (' . $shown('SQLSTATE[HY000] [1040] Too many connections') . ')';
check($reason === 'nothing put in; the database refused it (database server error 1040)' && MysqlDb::errorNumberIn($reason) === 1040, 'low 6: an import\'s reason says the server\'s error once, and its number is still read: ' . $reason);
// A line of no number that names the host (PHP's warning as mysqlnd connects, in a self-check's output): the host left out.
$warning = $shown('PHP Warning:  PDO::__construct(): php_network_getaddresses: getaddrinfo for db.example.com failed: Name or service not known in …/MysqlDb.php on line 9');
check(!str_contains($warning, 'db.example.com') && str_contains($warning, 'getaddrinfo'), 'low 6: a warning naming the host as it is looked up says it no more: ' . $warning);
// The second review (2026-12-12, its low; PoC rewrite-cases2.php): a number read only for an error of
// the database's (a PDOException, or words of PDO's own form, SQLSTATE[…], or of the records'), never
// "[1024]" elsewhere; lines of no number leave out the hosts mysqlnd names as it connects.
$shownAny = static function (\Throwable|string $error): string {
    try {
        return Db::errorShown($error);
    } catch (\TypeError) {
        return 'takes no Throwable';
    }
};
$hostWords = [
    "PDO::__construct(): Peer certificate CN=`db.example.com' did not match expected CN=`web.example.com'",
    'PDO::__construct(): Unable to connect to tcp://db.example.com:3306',
    "Host 'db.example.com' is blocked because of many connection errors",
];
$hostsLeft = array_values(array_filter(array_map($shownAny, $hostWords), static fn (string $s): bool => str_contains($s, 'example.com')));
check($shownAny('the WXR file: its item[1024] has no title') === 'the WXR file: its item[1024] has no title'
    && $shownAny(new \RuntimeException('the WXR file: its item[1024] has no title')) === 'the WXR file: its item[1024] has no title'
    && $shownAny(new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'wge_user'@'db.example.com' (using password: YES)")) === 'database server error 1045'
    && $shownAny($withInfo) === 'database server error 1205'
    && $shownAny(new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked')) === 'SQLSTATE[HY000]: General error: 5 database is locked', 'second review, low: a number read for a database\'s error alone: ' . json_encode([$shownAny('the WXR file: its item[1024] has no title'), $shownAny($withInfo)]));
check($hostsLeft === [], 'second review, low: a certificate\'s CN, tcp://…, Host \'…\' left out of lines of no number: ' . json_encode($hostsLeft));
// … and every record an error goes into takes it so: cron's report (the update's, the rewrite's,
// publishing's, the backups', the integrity check's), an import's or export's reason, an edition not made.
$recorded = [
    'Updates.php' => "'error' => Db::errorShown(\$e)",
    'standalone-entry.php' => "'error' => Db::errorShown(\$e)",
    'Cron.php' => "'publish: ' . Db::errorShown(\$e)",
    'Backups.php' => 'self::firstLine(Db::errorShown($e))',
    'Security.php' => "'error' => Db::errorShown(\$e)",
    'Editions.php' => "Words::say('editions.create.failed', ['detail' => Db::errorShown(\$e)])",
    'EditionRename.php' => "Words::say('editions.rename.failed', ['detail' => Db::errorShown(\$e)])",
];
$notSo = array_keys(array_filter($recorded, static fn (string $line, string $file): bool => !str_contains((string) file_get_contents(__DIR__ . '/' . $file), $line), ARRAY_FILTER_USE_BOTH));
check($notSo === [] && !str_contains((string) file_get_contents(__DIR__ . '/Cron.php'), "'backups: ' . \$e->getMessage()") && !str_contains((string) file_get_contents(__DIR__ . '/Backups.php'), "' . self::firstLine(\$e) . '"), 'low 6: the records take an error through Db::errorShown: ' . json_encode($notSo));
// Every connection MysqlDb makes drops PHP's warnings as it connects (the site's, installCheck's, dropThrowaway's).
check(substr_count($numberSource, 'set_error_handler(static fn (): bool => true, E_WARNING)') === 3, 'second review, low: the installer\'s check and the throwaway tables\' sweep connect without PHP\'s warnings too');
// MariaDB reads "\" in a LIKE's pattern as its escape where no ESCAPE is written, NO_BACKSLASH_ESCAPES
// or not (MySQL then has none, SQLite never): a pattern given as a value, or written with "\", has its ESCAPE.
$likeLeft = array_values(array_filter([
    'SELECT id FROM pages WHERE id LIKE ?',
    'SELECT id FROM pages WHERE id NOT LIKE ? AND id <> ?',
    "SELECT id FROM pages WHERE id LIKE 'a\\_b'",
    "SELECT id FROM pages WHERE id LIKE 'data-' || ?",
    'SELECT COUNT(*) FROM pages WHERE (id LIKE ?)',
], static fn (string $sql): bool => $edge($sql) !== 'refused'));
$likeRefused = array_values(array_filter([
    "SELECT id FROM pages WHERE id LIKE 'part-%' AND id NOT IN (SELECT id FROM deleted_pages) ORDER BY id",
    "SELECT id FROM pages WHERE id LIKE ? ESCAPE '!' AND id <> ?",
    "SELECT COUNT(*), COALESCE(SUM(rule LIKE '%:%'), 0) FROM rule_entries",
    "SELECT id FROM pages WHERE id LIKE 'data-' || ? ESCAPE '!'",
    "SELECT id FROM pages WHERE id LIKE 'a\\_b' ESCAPE '!'",
    "SELECT CASE WHEN id LIKE 'a%' THEN 1 ELSE 0 END FROM pages",
    "SELECT type, name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY name",
], static fn (string $sql): bool => $edge($sql) === 'refused'));
check($likeLeft === [] && $likeRefused === [], 'MariaDB\'s LIKE: one of a value\'s pattern, or of "\", without ESCAPE refused; a fixed pattern of no "\", or one with ESCAPE, taken: ' . json_encode([$likeLeft, $likeRefused]));
// Every SQL of the server's code (its string literals, joined where they are joined with ".", anything
// else between them standing as "__x__"; the reviews' scan-sql.php), as MysqlDb reads it: none
// refused (LIKE's ESCAPE, a comma of a FROM's list, two statements), no table left unprefixed.
$scan = ['statements' => 0, 'refused' => [], 'unprefixed' => []];
$names = implode('|', array_map('preg_quote', [...array_keys(Schema::TABLES), 'sqlite_master']));
$literal = static function (mixed $t): ?string {
    if (!is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }
    $s = substr($t[1], 1, -1);
    return $t[1][0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $s) : stripcslashes($s);
};
foreach (glob(__DIR__ . '/*.php') as $file) {
    $base = basename($file);
    if (str_starts_with($base, 'test') || $base === 'MysqlDb.php') {
        continue;
    }
    $tokens = array_values(array_filter(token_get_all((string) file_get_contents($file)), static fn ($t): bool => !(is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))));
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if ($tokens[$i] === '"') {
            $sql = '';
            for ($j = $i + 1; $j < $n && $tokens[$j] !== '"'; $j++) {
                $sql .= is_array($tokens[$j]) && $tokens[$j][0] === T_ENCAPSED_AND_WHITESPACE ? stripcslashes($tokens[$j][1]) : (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_VARIABLE, T_STRING, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) ? '"__x__"' : '');
            }
        } else {
            $sql = $literal($tokens[$i]);
            if ($sql === null) {
                continue;
            }
            $j = $i;
        }
        if (preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) !== 1) {
            continue;
        }
        // The chain: . operand . operand …, an operand a literal, or anything else up to the next "."
        $j++;
        while ($j < $n && $tokens[$j] === '.') {
            $j++;
            $piece = $j < $n ? $literal($tokens[$j]) : null;
            if ($piece !== null) {
                $sql .= $piece;
                $j++;
                continue;
            }
            $sql .= '"__x__"';
            for ($depth = 0; $j < $n; $j++) {
                $tk = $tokens[$j];
                if ($tk === '(' || $tk === '[') {
                    $depth++;
                } elseif ($tk === ')' || $tk === ']') {
                    if ($depth-- === 0) {
                        break;
                    }
                } elseif ($depth === 0 && in_array($tk, ['.', ',', ';'], true)) {
                    break;
                }
            }
        }
        $i = max($i, $j - 1);
        $scan['statements']++;
        try {
            [$mysql] = MysqlSql::statement($sql, 'pfx_');
        } catch (\Throwable $e) {
            $scan['refused'][] = $base . ': ' . MysqlSql::shown($sql) . ' — ' . strtok($e->getMessage(), ':');
            continue;
        }
        $flat = (string) preg_replace('/\s+/', ' ', $mysql);
        if (preg_match('/\b(?:FROM|JOIN|INTO|UPDATE)\s+"?(' . $names . ')"?(?![A-Za-z0-9_])/i', $flat, $m) === 1
            || preg_match('/(?<![A-Za-z0-9_."])(' . $names . ')\s*\.\s*"?[a-z_]/i', $flat, $m) === 1) {
            $scan['unprefixed'][] = $base . ': ' . MysqlSql::shown($flat) . ' [' . $m[1] . ']';
        }
    }
}
check($scan['statements'] > 500 && $scan['refused'] === [] && $scan['unprefixed'] === [], "every SQL of the server's code ({$scan['statements']}) read for MySQL: none refused, no table left unprefixed: " . json_encode(array_slice([...$scan['refused'], ...$scan['unprefixed']], 0, 5), JSON_UNESCAPED_UNICODE));
// 7. A prefix of the throwaway ones' form (wgck…, an update's self-check) is never the site's own.
check(is_string(MysqlDb::problem(['prefix' => 'wgck_'] + $good)) && is_string(MysqlDb::problem(['prefix' => 'wgck0123abcd_'] + $good)) && MysqlDb::problem(['prefix' => 'wgc_'] + $good) === null, 'low 7: a site\'s prefix starting as the self-check\'s throwaway ones (wgck) is refused');
// settings.php's, as the entry checks it (before a self-check puts its throwaway prefix in): one of the
// throwaway form refused too; that form taken only when the self-check opens its own (MysqlDb, Db::open).
check(is_string(Db::databaseProblem(['prefix' => 'wgck0123abcd_'] + $good)) && MysqlDb::problem(['prefix' => 'wgck0123abcd_'] + $good, true) === null && is_string(MysqlDb::problem(['prefix' => 'wgck_'] + $good, true))
    && str_contains((string) file_get_contents(__DIR__ . '/standalone-entry.php'), '$databaseProblem = Db::databaseProblem($siteDatabase)'), 'low 7: settings.php\'s prefix of the throwaway form refused as the entry checks it; that form only for the self-check\'s own');
foreach ([
    'not an array' => 'mysql://example',
    'a key it does not know' => $good + ['charset' => 'utf8'],
    'another driver' => ['driver' => 'pgsql'] + $good,
    'no host' => array_diff_key($good, ['host' => 1]),
    'a name with ";"' => ['name' => 'a;b'] + $good,
    'no user' => ['user' => ''] + $good,
    'a password not a string' => ['password' => 12] + $good,
    'a port out of range' => ['port' => 70000] + $good,
    'a port as a string' => ['port' => '3306'] + $good,
    'a prefix with a capital' => ['prefix' => 'Wge_'] + $good,
    'a prefix without "_"' => ['prefix' => 'wge'] + $good,
    'a prefix too long' => ['prefix' => 'abcdefghijklm_'] + $good,
] as $what => $settings) {
    $problem = Db::databaseProblem($settings);
    check(is_string($problem) && str_starts_with($problem, 'settings.php: database') && !str_contains($problem, 'change-me'), "refused, saying why and not the password: {$what} (" . ($problem ?? 'taken') . ')');
}
check(str_contains((string) thrown(static fn () => Db::open($tmp, ['driver' => 'mysql'] + $good + ['x' => 1])), 'does not know'), 'Db::open refuses settings refused');
// The entry reads settings.php's database (a server's, WGE_HOME), never the tests' constant there
// (WGE_TEST_DATABASE, test-db-open.php): settings.php's written wrong is refused, though the constant
// names one written right; settings.php's written right is taken (nothing listens on its port here:
// not reached, or, without pdo_mysql, the server's setting), the password never said.
$kit = $tmp . '-kit';
mkdir($kit . '/site', 0777, true);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$nobody = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$rightHere = ['host' => '127.0.0.1', 'port' => $nobody] + $good;
$fileHere = array_diff_key($rightHere, ['password' => 1]) + ['passwordFile' => $pwDir . '/crlf-bom'];
foreach ([
    'settings.php\'s written wrong, the tests\' constant right' => [['charset' => 'utf8'] + $rightHere, 'define("WGE_TEST_DATABASE", ' . var_export($rightHere, true) . '); ', 'does not know'],
    'settings.php\'s written right' => [$rightHere, '', in_array('mysql', PDO::getAvailableDrivers(), true) ? 'could not be reached' : 'this PHP has no pdo_mysql'],
    // The password in a file of its own (mysql.md §3.1): taken, as one written in settings.php is.
    'settings.php\'s with passwordFile' => [$fileHere, '', in_array('mysql', PDO::getAvailableDrivers(), true) ? 'could not be reached' : 'this PHP has no pdo_mysql'],
    'settings.php\'s with both password and passwordFile' => [$fileHere + ['password' => 'change-me'], '', 'go one or the other'],
    'settings.php\'s with a passwordFile not there' => [['passwordFile' => $pwDir . '/no-such-file'] + $fileHere, '', 'passwordFile cannot be read'],
    'settings.php\'s with a passwordFile in siteDir' => [['passwordFile' => $kit . '/site/db-password'] + $fileHere, '', 'inside the site\'s folder'],
] as $what => [$database, $before, $expected]) {
    file_put_contents($kit . '/site/db-password', "file-secret-1\n");
    file_put_contents($kit . '/settings.php', "<?php\nreturn ['siteDir' => __DIR__ . '/site', 'data' => 'data', 'database' => " . var_export($database, true) . "];\n");
    $entry = $before . 'define("WGE_HOME", ' . var_export($kit, true) . '); require ' . var_export(__DIR__ . '/standalone-entry.php', true) . ';';
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-r', $entry, '--', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_diff_key(getenv(), ['WGE_DATA' => 1, 'WGE_SITE_DIR' => 1]));
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    $said = (string) stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    check($code === 1 && str_contains($said, $expected) && !str_contains($said, 'change-me') && !str_contains($said, 'file-secret') && !is_file($kit . '/data/wge.sqlite'), "the entry and {$what}: " . trim($said));
}
// The updater's self-check (updates.md §5) reads settings.php through the entry again: its passwordFile
// too (the review, low 1). Nothing listens here: past the settings, it stops at the database, never at
// a key it does not know.
$checkDirs = [$tmp . '-check-data', $tmp . '-check-site', $tmp . '-check-rows'];
foreach ($checkDirs as $folder) {
    mkdir($folder, 0777, true);
}
file_put_contents($kit . '/settings.php', "<?php\nreturn ['siteDir' => __DIR__ . '/site', 'data' => 'data', 'database' => " . var_export($fileHere, true) . "];\n");
$entry = 'define("WGE_HOME", ' . var_export($kit, true) . '); require ' . var_export(__DIR__ . '/standalone-entry.php', true) . ';';
$proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-r', $entry, '--', '--self-check', $checkDirs[0], $checkDirs[1], '--rows=' . $checkDirs[2], '--db-prefix=' . MysqlDb::throwawayPrefix()], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_diff_key(getenv(), ['WGE_DATA' => 1, 'WGE_SITE_DIR' => 1]));
fclose($pipes[0]);
$said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
$code = proc_close($proc);
check($code !== 0 && !str_contains($said, 'does not know') && (str_contains($said, 'no pdo_mysql') || str_contains($said, 'its database')) && !str_contains($said, 'file-secret'), 'the updater\'s self-check reads passwordFile too: past the settings, stopped at the database not here (' . $code . ' ' . trim($said) . ')');
foreach ($checkDirs as $folder) {
    removeTree($folder);
}
removeTree($kit);
removeTree($pwDir);
check(str_contains((string) file_get_contents(__DIR__ . '/standalone-entry.php'), "\$testDatabase = \$home === null && defined('WGE_TEST_DATABASE')"), 'the entry reads the tests\' constant only without WGE_HOME (a server\'s index.php defines WGE_HOME)');
// The layer needs its catalog: the entry reads both, and a rental server's files have both (the
// entry's refusal above comes first, so nothing else would show one missing).
$entryText = (string) file_get_contents(__DIR__ . '/standalone-entry.php');
$rentalText = (string) file_get_contents(dirname(__DIR__, 2) . '/tools/build-rental.php');
check(str_contains($entryText, "require __DIR__ . '/MysqlDb.php';\nrequire __DIR__ . '/Schema.php';") && str_contains($rentalText, "'MysqlDb.php', 'Schema.php'"), 'the entry reads MysqlDb.php and its catalog, Schema.php; tools/build-rental.php puts both in a rental server\'s files');
// A server not reached (mysql.md §3.7), through the tests' constant (as the tests' kits run the
// entry; settings.php's above, and the Web's 503 in test-installer-db.php): nothing listens on its port. The entry ends with an error and the server's
// error number alone (cron does so), and notes it in the data folder for the security status screen
// (MysqlOutage); never the password, the user or the host. A PHP without pdo_mysql is refused as a
// setting of the server's, before anything is made, noting nothing.
$driver = in_array('mysql', PDO::getAvailableDrivers(), true);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$closed = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$unreached = ['host' => '127.0.0.1', 'port' => $closed, 'user' => 'wge_unreached_user', 'password' => 'change-me-unreached', 'prefix' => 'wgu_'] + $good;
$unreachedData = $tmp . '-unreached';
$prepend = $tmp . '-unreached.php';
file_put_contents($prepend, "<?php\ndefine('WGE_TEST_DATABASE', " . var_export($unreached, true) . ");\n");
for ($run = 1; $run <= 2; $run++) {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'auto_prepend_file=' . $prepend, __DIR__ . '/standalone-entry.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $unreachedData] + array_diff_key(getenv(), ['WGE_DATA' => 1, 'WGE_SITE_DIR' => 1]));
    fclose($pipes[0]);
    $said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    $noted = \WebGenEngine\Server\MysqlOutage::read($unreachedData);
    $kept = is_file($unreachedData . '/' . \WebGenEngine\Server\MysqlOutage::FILE) ? (string) file_get_contents($unreachedData . '/' . \WebGenEngine\Server\MysqlOutage::FILE) : '';
    $secret = static fn (string $text): bool => str_contains($text, 'change-me') || str_contains($text, 'wge_unreached_user') || str_contains($text, '127.0.0.1');
    if ($driver) {
        check($code === 1 && preg_match('/^wge: the database \(MySQL or MariaDB\) could not be reached \(error \d+\); nothing was done$/m', $said) === 1 && !$secret($said)
            && ($noted['count'] ?? null) === $run && !$secret($kept) && !is_file($unreachedData . '/wge.sqlite'), "not reached (run {$run}): an error with the number alone, noted in the data folder, nothing else made: " . trim($said) . ' ' . trim($kept));
    } else {
        check($code === 1 && str_contains($said, 'this PHP has no pdo_mysql') && !$secret($said) && $noted === null && !is_dir($unreachedData), "no pdo_mysql (run {$run}): refused as the server's setting, nothing made nor noted: " . trim($said));
    }
}
unlink($prepend);
if (is_dir($unreachedData)) {
    removeTree($unreachedData);
}
// An exception's trace never holds the password (#[\SensitiveParameter], as smtp's in test-mail.php):
// the server not reached (nothing listens on $closed; without pdo_mysql, refused before it), the
// settings refused by Db::open, an updater refused for its policy. Caught here, not in a closure (a
// closure in the trace shows what it holds). Where PHP keeps the arguments, each stands in their place.
$leaky = ['host' => '127.0.0.1', 'port' => $closed, 'password' => 's3cret-must-not-leak'] + $good;
$leaks = [];
try {
    new MysqlDb($leaky, 3);
} catch (\Throwable $e) {
    $leaks['new MysqlDb, not reached'] = $e;
}
try {
    Db::open($tmp . '-leaky', $leaky, null);
} catch (\Throwable $e) {
    $leaks['Db::open, not reached'] = $e;
}
try {
    Db::open($tmp . '-leaky', ['x' => 1] + $leaky, null);
} catch (\Throwable $e) {
    $leaks['Db::open, settings refused'] = $e;
}
try {
    new \WebGenEngine\Server\Updates($tmp, $tmp, null, $tmp . '-leaky', 'no-such-policy', database: $leaky);
} catch (\Throwable $e) {
    $leaks['new Updates, refused'] = $e;
}
unset($e);
foreach (['new MysqlDb, not reached', 'Db::open, not reached', 'Db::open, settings refused', 'new Updates, refused'] as $what) {
    $threw = $leaks[$what] ?? null;
    $said = $threw === null ? '' : $threw->getMessage() . print_r($threw->getTrace(), true) . (string) $threw;
    check($threw !== null && !str_contains($said, 's3cret-must-not-leak') && (ini_get('zend.exception_ignore_args') === '1' || str_contains($said, 'SensitiveParameterValue')), "{$what}: an exception's arguments never hold the password (SensitiveParameter)" . ($threw === null ? ': nothing thrown' : ''));
}
// Every function and constructor of the layer's that takes settings.php's database, the password in
// it, marks it so, though not all of them throw.
$unmarked = [];
foreach ([
    [MysqlDb::class, '__construct', 'settings'], [MysqlDb::class, 'passwordFromFile', 'settings'], [MysqlDb::class, 'problem', 'settings'],
    [MysqlDb::class, 'connectOptions', 'settings'], [MysqlDb::class, 'installCheck', 'settings'], [MysqlDb::class, 'dropThrowaway', 'settings'],
    [MysqlDb::class, 'dsn', 'settings'], [MysqlDb::class, 'options', 'settings'],
    [Db::class, 'open', 'database'], [Db::class, 'databaseProblem', 'database'], [\WebGenEngine\Server\Updates::class, '__construct', 'database'],
] as [$class, $method, $name]) {
    $marked = false;
    foreach ((new \ReflectionMethod($class, $method))->getParameters() as $parameter) {
        if ($parameter->getName() === $name) {
            $marked = $parameter->getAttributes(\SensitiveParameter::class) !== [];
        }
    }
    if (!$marked) {
        $unmarked[] = "{$class}::{$method}(\${$name})";
    }
}
check($unmarked === [], 'every parameter that takes settings.php\'s database is #[\SensitiveParameter]: ' . json_encode($unmarked));

// ------------------------------------------------- part 3: the reading, as strings

$cases = [
    // [what, SQLite's SQL, MySQL's, kind]
    ['tables after FROM and JOIN, aliases kept, a subquery\'s table', "SELECT p.id, v.source FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published WHERE p.id LIKE ? ESCAPE '!' AND p.id NOT IN (SELECT id FROM deleted_pages)",
        "SELECT p.id, v.source FROM wge_pages p JOIN wge_versions v ON v.page = p.id AND v.id = p.published WHERE p.id LIKE ? ESCAPE '!' AND p.id NOT IN (SELECT id FROM wge_deleted_pages)", 'read'],
    ['sqlite_master is the ledger; a table\'s name in a string is not touched', "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schedules'",
        "SELECT 1 FROM wge__master WHERE type = 'table' AND name = 'schedules'", 'read'],
    ['the ledger asked for two tables in strings', "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('terms', 'post_terms')",
        "SELECT COUNT(*) FROM wge__master WHERE type = 'table' AND name IN ('terms', 'post_terms')", 'read'],
    ['INSERT OR REPLACE: REPLACE; the column terms (also a table) not touched', 'INSERT OR REPLACE INTO wp_import_items (source, page, run, wp_id, kind, terms, sha256) VALUES (?, ?, ?, ?, ?, ?, ?)',
        'REPLACE INTO wge_wp_import_items (source, page, run, wp_id, kind, terms, sha256) VALUES (?, ?, ?, ?, ?, ?, ?)', 'write'],
    ['the column terms read from its table', 'SELECT terms FROM wp_import_items WHERE source = ?', 'SELECT terms FROM wge_wp_import_items WHERE source = ?', 'read'],
    ['the table terms', 'SELECT id, kind, name, slug FROM terms WHERE kind = ? ORDER BY name', 'SELECT id, kind, name, slug FROM wge_terms WHERE kind = ? ORDER BY name', 'read'],
    ['INSERT OR IGNORE: an INSERT, a duplicate key being nothing inserted', 'INSERT OR IGNORE INTO svc_nonces (nonce, at) VALUES (?, ?)', 'INSERT INTO wge_svc_nonces (nonce, at) VALUES (?, ?)', 'ignore'],
    ['ON CONFLICT … DO UPDATE: excluded as VALUES(), the table as a qualifier', "INSERT INTO page_meta (id, title, date, description, path) VALUES (?, ?, ?, COALESCE(?, ''), ?) ON CONFLICT(id) DO UPDATE SET title = excluded.title, date = excluded.date, description = COALESCE(?, page_meta.description), path = COALESCE(?, page_meta.path)",
        "INSERT INTO wge_page_meta (id, title, date, description, path) VALUES (?, ?, ?, COALESCE(?, ''), ?) ON DUPLICATE KEY UPDATE title = VALUES(title), date = VALUES(date), description = COALESCE(?, wge_page_meta.description), path = COALESCE(?, wge_page_meta.path)", 'write'],
    ['ON CONFLICT of two columns, a column kept', 'INSERT INTO login_devices (token_hash, user, first_at, last_at, kind, session) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(token_hash, user) DO UPDATE SET last_at = excluded.last_at, kind = excluded.kind, session = COALESCE(excluded.session, session)',
        'INSERT INTO wge_login_devices (token_hash, user, first_at, last_at, kind, session) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE last_at = VALUES(last_at), kind = VALUES(kind), session = COALESCE(VALUES(session), session)', 'write'],
    ['UPDATE … SET … (SELECT … FROM …)', 'UPDATE page_lang SET based_on = (SELECT published FROM pages WHERE id = ?) WHERE id = ?', 'UPDATE wge_page_lang SET based_on = (SELECT published FROM wge_pages WHERE id = ?) WHERE id = ?', 'write'],
    ['a derived table of the same table (mysql.md §1.3)', 'DELETE FROM cron_runs WHERE rowid NOT IN (SELECT k FROM (SELECT rowid AS k FROM cron_runs ORDER BY started_at DESC, rowid DESC LIMIT 100) AS keep)',
        'DELETE FROM wge_cron_runs WHERE rowid NOT IN (SELECT k FROM (SELECT rowid AS k FROM wge_cron_runs ORDER BY started_at DESC, rowid DESC LIMIT 100) AS keep)', 'write'],
    ['"of", a name in double quotes, not a table', 'SELECT lang, "of", based_on FROM page_lang WHERE "of" = ? AND lang = ?', 'SELECT lang, "of", based_on FROM wge_page_lang WHERE "of" = ? AND lang = ?', 'read'],
    ['LEFT JOIN, NOT LIKE, a string with a table\'s name', "SELECT COUNT(*) FROM pages p LEFT JOIN page_meta m ON m.id = p.id WHERE p.id != 'top' AND p.id NOT LIKE 'part-%' AND m.title <> 'pages'",
        "SELECT COUNT(*) FROM wge_pages p LEFT JOIN wge_page_meta m ON m.id = p.id WHERE p.id != 'top' AND p.id NOT LIKE 'part-%' AND m.title <> 'pages'", 'read'],
    ['a table named in double quotes', 'DELETE FROM "pages" WHERE id = ?', 'DELETE FROM wge_pages WHERE id = ?', 'write'],
    // A name with its schema (schema.table) is not WebGenEngine's table: not prefixed, either part.
    ['information_schema.TABLES, as it is (its LIKE with ESCAPE, §2.3)', "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'x!_%' ESCAPE '!'",
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'x!_%' ESCAPE '!'", 'read'],
    ['information_schema.COLUMNS, as it is', 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', 'read'],
    ['information_schema.STATISTICS, its name in double quotes', 'SELECT 1 FROM information_schema."STATISTICS" WHERE "INDEX_NAME" = ?',
        'SELECT 1 FROM information_schema."STATISTICS" WHERE "INDEX_NAME" = ?', 'read'],
    ['a JOIN of a table with its schema, beside WebGenEngine\'s', 'SELECT p.id, t.TABLE_ROWS FROM pages p JOIN information_schema.TABLES t ON t.TABLE_NAME = p.id LEFT JOIN performance_schema.threads h ON h.NAME = p.id',
        'SELECT p.id, t.TABLE_ROWS FROM wge_pages p JOIN information_schema.TABLES t ON t.TABLE_NAME = p.id LEFT JOIN performance_schema.threads h ON h.NAME = p.id', 'read'],
    ['a column qualified by its table, after SELECT, in WHERE and in SET', 'UPDATE pages SET draft_revision = pages.draft_revision + 1 WHERE pages.id = ? AND pages.published IS NOT NULL',
        'UPDATE wge_pages SET draft_revision = wge_pages.draft_revision + 1 WHERE wge_pages.id = ? AND wge_pages.published IS NOT NULL', 'write'],
    ['a column qualified by its table, in the select list', 'SELECT pages.id, page_meta.title FROM pages LEFT JOIN page_meta ON page_meta.id = pages.id',
        'SELECT wge_pages.id, wge_page_meta.title FROM wge_pages LEFT JOIN wge_page_meta ON wge_page_meta.id = wge_pages.id', 'read'],
    ['BEGIN IMMEDIATE', 'BEGIN IMMEDIATE', 'BEGIN IMMEDIATE', 'begin'],
    ['COMMIT', 'COMMIT', 'COMMIT', 'commit'],
    ['ROLLBACK', 'ROLLBACK', 'ROLLBACK', 'rollback'],
    ['ROLLBACK TO a savepoint, as it is', 'ROLLBACK TO taxonomy', 'ROLLBACK TO taxonomy', 'savepoint'],
    ['RELEASE alone: RELEASE SAVEPOINT (MySQL needs it)', 'RELEASE taxonomy', 'RELEASE SAVEPOINT taxonomy', 'savepoint'],
    ['RELEASE SAVEPOINT, as it is', 'RELEASE SAVEPOINT wp_terms', 'RELEASE SAVEPOINT wp_terms', 'savepoint'],
    ['the ledger\'s column sql, a word MySQL keeps for itself, quoted; "sql" in a string not', "SELECT type, name, tbl_name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sql%' ORDER BY type DESC",
        "SELECT type, name, tbl_name, \"sql\" FROM wge__master WHERE \"sql\" IS NOT NULL AND name NOT LIKE 'sql%' ORDER BY type DESC", 'read'],
    ['sql of another table, as it is', 'SELECT sql FROM t_notes', 'SELECT sql FROM wge_t_notes', 'read'],
];
foreach ($cases as [$what, $sql, $mysql, $kind]) {
    [$got, $gotKind] = MysqlSql::statement($sql, 'wge_');
    check($got === $mysql && $gotKind === $kind, "{$what}: {$gotKind} {$got}");
}
foreach ([
    'ATTACH DATABASE ? AS wgebk', 'DETACH DATABASE wgebk', 'VACUUM', 'DROP TABLE pages', 'WITH x AS (SELECT 1) SELECT * FROM x',
    'INSERT INTO pages (id) VALUES (?) ON CONFLICT(id) DO NOTHING', 'PRAGMA journal_mode', 'PRAGMA quick_check',
] as $sql) {
    check(thrown(static fn () => MysqlSql::statement($sql, 'wge_') && MysqlSql::pragma($sql, 'wge_')) !== null, "refused for MySQL: {$sql}");
}
foreach ([
    ['PRAGMA foreign_keys = ON', ['exec', 'SET FOREIGN_KEY_CHECKS = 1']],
    ['PRAGMA foreign_keys = OFF', ['exec', 'SET FOREIGN_KEY_CHECKS = 0']],
    ['PRAGMA foreign_keys', ['query', 'SELECT @@FOREIGN_KEY_CHECKS AS foreign_keys']],
    ['PRAGMA busy_timeout = 5000', ['exec', 'SET SESSION innodb_lock_wait_timeout = 5']],
    ['PRAGMA busy_timeout = 300', ['exec', 'SET SESSION innodb_lock_wait_timeout = 1']],
    ['PRAGMA busy_timeout', ['query', 'SELECT @@SESSION.innodb_lock_wait_timeout * 1000 AS timeout']],
] as [$sql, $expected]) {
    check(MysqlSql::pragma($sql, 'wge_') === $expected, "{$sql}: " . implode(' ', MysqlSql::pragma($sql, 'wge_')));
}
[$form, $columns] = MysqlSql::pragma('PRAGMA table_info("page_meta")', 'wge_');
check($form === 'query' && str_contains($columns, "\"TABLE_NAME\" = 'wge_page_meta'") && str_contains($columns, '"COLUMN_NAME" AS "name"') && str_contains($columns, 'FROM information_schema."COLUMNS"'), 'PRAGMA table_info: the columns\' names from information_schema, as "name": ' . $columns);
// What the layer sends of its own goes as it is written: not read again (information_schema not prefixed).
check(MysqlSql::statement($columns, 'wge_')[0] === $columns, 'PRAGMA table_info\'s query, read again, is the same');
check(MysqlSql::statement('SELECT * FROM pages', 'site2_')[0] === 'SELECT * FROM site2_pages', 'another prefix');
$read = 0;
$refused = [];
foreach (sqlStrings() as [$file, $line, $text]) {
    if (preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE)\b/i', $text) !== 1) {
        continue;
    }
    if (str_starts_with(basename($file), 'Backups') && preg_match('/\b(main|wgebk)\./', $text) === 1) {
        continue; // SQLite's copies of a backup (mysql.md §4.2: another form on MySQL)
    }
    $problem = thrown(static fn () => MysqlSql::statement($text, 'wge_'));
    $problem === null ? $read++ : $refused[] = "{$file}:{$line} {$problem}";
}
check($read > 600 && $refused === [], "every statement of WebGenEngine's PHP is read ({$read}): " . implode('; ', array_slice($refused, 0, 5)));
$info[] = "statements of WebGenEngine's PHP read: {$read}";

// ------------------------------------------------- part 4: the tables

$tables = [];
foreach (statementsLike('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+[a-z_]+\s*\(/i') as $sql) {
    $problem = thrown(static function () use ($sql, &$tables): void {
        [$name, $create, $types] = MysqlSql::createTable($sql, 'wge_', MysqlSql::COLLATION_MYSQL);
        $tables[$name] ??= [$create, $types];
    });
    check($problem === null, 'a CREATE TABLE read: ' . ($problem ?? substr($squash($sql), 0, 60)));
}
$listed = [...Backups::KEPT, ...Backups::RESTORED];
sort($listed);
$readTables = array_keys($tables);
sort($readTables);
check($readTables === $listed, 'every table WebGenEngine makes is read, as Backups::KEPT and RESTORED name them (' . count($readTables) . '): ' . implode(', ', array_diff($listed, $readTables)) . ' / ' . implode(', ', array_diff($readTables, $listed)));
$info[] = 'tables read: ' . count($readTables);
$indexes = [];
foreach (statementsLike('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\s/i') as $sql) {
    $problem = thrown(static function () use ($sql, &$indexes, $tables): void {
        $index = MysqlSql::createIndex($sql);
        $indexes[$index['name']] = MysqlSql::indexStatements($index, 'wge_', $tables[$index['table']][1] ?? []);
    });
    check($problem === null, 'a CREATE INDEX read: ' . ($problem ?? substr($squash($sql), 0, 60)));
}
check(count($indexes) >= 9, 'the indexes: ' . count($indexes) . ' (9 when this was written)');
$added = 0;
foreach (statementsLike('/^\s*ALTER\s+TABLE\s+[a-z_]+\s+ADD\s+COLUMN\s/i') as $sql) {
    $problem = thrown(static fn () => MysqlSql::addColumn($sql, 'wge_', MysqlSql::COLLATION_MYSQL));
    check($problem === null, 'an ADD COLUMN read: ' . ($problem ?? substr($squash($sql), 0, 60)));
    $added++;
}
check($added >= 4, "the columns added when a table is opened: {$added}");
$table = static fn (string $name): string => $squash($tables[$name][0] ?? '');
check(str_contains($table('pages'), '"id" VARCHAR(255) PRIMARY KEY') && str_contains($table('pages'), '"draft_source" LONGTEXT NOT NULL') && str_contains($table('pages'), '"draft_revision" BIGINT NOT NULL') && str_ends_with($table('pages'), 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin'), 'pages: a text key VARCHAR(255), text LONGTEXT, INTEGER BIGINT, utf8mb4 and the binary NO PAD collation: ' . $table('pages'));
check(str_contains($table('versions'), 'PRIMARY KEY ("page", "id")') && str_contains($table('versions'), 'FOREIGN KEY ("page") REFERENCES "wge_pages" ("id")'), 'versions: the composite key, REFERENCES as the table\'s foreign key');
check(str_contains($table('sessions'), 'FOREIGN KEY ("user") REFERENCES "wge_users" ("name") ON DELETE CASCADE'), 'sessions: ON DELETE CASCADE kept');
check(str_contains($table('users'), "CHECK (role IN ('admin', 'editor', 'writer'))") && str_contains($table('users'), '"disabled" BIGINT NOT NULL DEFAULT 0'), 'users: CHECK kept, an INTEGER default as it is');
check(str_contains($table('design_draft'), '"id" BIGINT NOT NULL PRIMARY KEY CHECK (id = 1)') && !str_contains($table('design_draft'), 'AUTO_INCREMENT'), 'design_draft: a row of its own, no AUTO_INCREMENT beside its CHECK (error 1901)');
check(str_contains($table('form_notices'), '"id" BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY') && !str_contains($table('form_notices'), 'AUTOINCREMENT '), 'form_notices: AUTOINCREMENT as AUTO_INCREMENT');
check(str_contains($table('cron_runs'), '"rowid" BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY'), 'cron_runs, the one table with no key: a rowid, as SQLite\'s');
check(str_contains($table('page_meta'), "\"description\" LONGTEXT NOT NULL DEFAULT ('')"), 'a text default as an expression (MySQL 8.0.13 and later)');
check(str_contains($table('site_files'), '"path" VARCHAR(768) PRIMARY KEY'), 'site_files: a path of 768 characters (3,072 bytes, §3.4)');
check(str_contains($table('redirects'), '"from_path" VARCHAR(1000) NOT NULL') && str_contains($table('redirects'), '"from_path_key" BINARY(32) AS (UNHEX(SHA2("from_path", 256))) STORED') && str_contains($table('redirects'), 'UNIQUE KEY "from_path_key" ("from_path_key")'), 'redirects: an old address of 1,000 bytes, unique by its SHA-256');
check(str_contains($table('wp_import_items'), '"source" LONGTEXT NOT NULL') && str_contains($table('wp_import_items'), 'UNIQUE KEY "source_key"') && !str_contains($table('wp_import_items'), 'PRIMARY KEY'), 'wp_import_items: a guid of 2,048 characters, unique by its SHA-256 (no generated primary key, error 1903)');
check(str_contains($table('passkeys'), '"credential" VARCHAR(1400) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE'), 'passkeys: a credential\'s id in ASCII');
check(str_contains($table('page_lang'), '"of" VARCHAR(255) NOT NULL') && str_contains($table('page_lang'), 'FOREIGN KEY ("of") REFERENCES "wge_pages" ("id")'), 'page_lang: "of" a key, referring to pages');
check(($indexes['editions_one_live'] ?? []) === ['ALTER TABLE "wge_editions" ADD COLUMN "editions_one_live" TINYINT AS (CASE WHEN "state" = \'live\' THEN 1 END) STORED, ADD UNIQUE KEY "editions_one_live" ("editions_one_live")'], 'one live edition: a generated column and a unique key in place of the partial index');
check(($indexes['login_attempts_name'] ?? []) === ['ALTER TABLE "wge_login_attempts" MODIFY COLUMN "name" VARCHAR(255) NOT NULL', 'CREATE INDEX "login_attempts_name" ON "wge_login_attempts" ("name", "at")'], 'an index on a text column: VARCHAR first (no index on LONGTEXT)');
check(($indexes['sessions_user'] ?? []) === ['CREATE INDEX "sessions_user" ON "wge_sessions" ("user")'], 'an index on a key column as it is');
[$t, $c, $alter] = MysqlSql::addColumn("ALTER TABLE page_meta ADD COLUMN description TEXT NOT NULL DEFAULT ''", 'wge_', MysqlSql::COLLATION_MYSQL);
check([$t, $c, $alter] === ['page_meta', 'description', 'ALTER TABLE "wge_page_meta" ADD COLUMN "description" LONGTEXT NOT NULL DEFAULT (\'\')'], 'ADD COLUMN: ' . $alter);
check(thrown(static fn () => MysqlSql::createTable('CREATE TABLE t (x REAL)', 'wge_', MysqlSql::COLLATION_MYSQL)) !== null, 'a column of a type the code does not use is refused');
check(MysqlDb::serverOf('11.8.3-MariaDB-ubu2404') === [true, MysqlSql::COLLATION_MARIADB] && MysqlDb::serverOf('10.5.27-MariaDB') === [true, MysqlSql::COLLATION_MARIADB] && MysqlDb::serverOf('8.0.17') === [false, MysqlSql::COLLATION_MYSQL] && MysqlDb::serverOf('8.4.3') === [false, MysqlSql::COLLATION_MYSQL], 'the collation by the server (§7.1)');
foreach (['8.0.16', '5.7.44-log', '10.4.34-MariaDB', '10.3.39-MariaDB'] as $old) {
    check(str_contains((string) thrown(static fn () => MysqlDb::serverOf($old)), 'MySQL 8.0.17 or later, or MariaDB 10.5 or later'), "a server too old is refused: {$old}");
}

// The catalog (Schema.php, mysql.md §2.4): every table, index and column the classes make, as they
// write them, and nothing else. A class that makes a new one fails here until its statement is put
// in the catalog under its table; the failure says which and where.
$where = 'packages/server/Schema.php, Schema::TABLES';
// Statements put together where this test cannot read them whole: named, with why MySQL needs
// nothing of them. Any other fails (written whole, it is read and held to the catalog).
$together = [
    'Editions.php' => ['ALTER TABLE ' => 'edition_visibility\'s since and written, added to a table of an older version: in its CREATE TABLE, in the catalog'],
];
$source = [];
$apart = [];
foreach (ddlPieces() as [$file, $line, $text, $whole]) {
    if (!$whole) {
        if (!isset($together[$file][$text])) {
            $apart[] = "{$file}:{$line} '" . $squash($text) . "'";
        }
        continue;
    }
    $source[Schema::squash($text)] ??= "{$file}:{$line}";
}
check($apart === [], 'no statement making or changing a table is put together where this test cannot read it (write it whole, as one string, and put it in ' . $where . '; or name it in test-db.php\'s $together, saying why MySQL needs nothing of it): ' . implode('; ', $apart));
$tableOf = static function (string $sql): string {
    preg_match('/^\s*(?:CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"?([a-z_][a-z0-9_]*)|CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?"?[a-z_][a-z0-9_]*"?\s+ON\s+"?([a-z_][a-z0-9_]*)|ALTER\s+TABLE\s+"?([a-z_][a-z0-9_]*))/i', $sql, $m);
    return array_values(array_filter(array_slice($m, 1)))[0] ?? '?';
};
$missing = [];
foreach ($source as $sql => $at) {
    $table = $tableOf($sql);
    if (!in_array($sql, array_map(Schema::squash(...), Schema::TABLES[$table] ?? []), true)) {
        $missing[] = isset(Schema::TABLES[$table])
            ? "{$at}: put in {$where}['{$table}'] the line " . var_export($sql, true) . ', as the class writes it'
            : "{$at}: put in {$where} the table '{$table}' => [" . var_export($sql, true) . '], under its file (its CREATE TABLE first, then its CREATE INDEXes and ADD COLUMNs)';
    }
}
check($missing === [], 'every table, index and column WebGenEngine\'s PHP makes is in the catalog, as the class writes it: ' . implode('; ', $missing));
$stale = [];
foreach (Schema::TABLES as $table => $statements) {
    foreach ($statements as $sql) {
        if (!isset($source[Schema::squash($sql)])) {
            $stale[] = "{$table}: " . var_export(Schema::squash($sql), true);
        }
    }
}
check($stale === [], 'nothing in the catalog that no class writes (take it out of ' . $where . ', or write it as the class now does; MySQL never takes a table, an index or a column away, updates.md §11): ' . implode('; ', $stale));
check(count($source) >= 60, 'the statements of the classes read: ' . count($source));
// Schema::has, by which MysqlDb only notes a table of the catalog (no DDL): each statement of the
// classes as written (lines and spaces as they are), and nothing else.
$notHad = array_values(array_filter(ddlPieces(), static fn (array $piece): bool => $piece[3] && !Schema::has($piece[2])));
check($notHad === [] && !Schema::has('CREATE TABLE IF NOT EXISTS t_late (id INTEGER PRIMARY KEY, note TEXT)') && !Schema::has('CREATE TABLE IF NOT EXISTS pages (id TEXT PRIMARY KEY)'), 'Schema::has: every statement of the classes as written, no other: ' . json_encode(array_map(static fn (array $piece): string => "{$piece[0]}:{$piece[1]}", $notHad)));
check(strlen(Schema::digest()) === 64, 'the catalog\'s version fits its column ({prefix}_lock.catalog, VARCHAR(64))');
$info[] = 'the catalog: ' . count(Schema::TABLES) . ' tables, ' . count($source) . ' statements';
check(thrown(static fn () => MysqlSql::catalog(Schema::TABLES, 'wge_', MysqlSql::COLLATION_MYSQL, [])) === null, 'each table of the catalog begins with its CREATE TABLE, then its own indexes and columns, each read for MySQL');
$catalogTables = array_keys(Schema::TABLES);
sort($catalogTables);
$exported = array_keys(SiteSource::TABLES);
sort($exported);
check($catalogTables === $listed, 'the catalog\'s tables are those Backups::KEPT and RESTORED name: ' . implode(', ', array_diff($listed, $catalogTables)) . ' / ' . implode(', ', array_diff($catalogTables, $listed)));
check($catalogTables === $exported, 'the catalog\'s tables are those SiteSource::TABLES names: ' . implode(', ', array_diff($exported, $catalogTables)) . ' / ' . implode(', ', array_diff($catalogTables, $exported)));
check(array_diff(Backups::NOT_COPIED, $catalogTables) === [], 'those Backups::NOT_COPIED names are in it');

// What the catalog makes on a server, as strings: all of it on an empty database; on one that has
// it all, nothing; on one of an older version, what that version had not (a column, a table, an index).
$all = MysqlSql::catalog(Schema::TABLES, 'wge_', MysqlSql::COLLATION_MYSQL, []);
$creates = array_values(array_filter($all, static fn (string $s): bool => str_starts_with($s, 'CREATE TABLE IF NOT EXISTS "wge_')));
check(count($creates) === count(Schema::TABLES), 'an empty database: every table of the catalog made (' . count($creates) . ')');
$alters = array_values(array_filter($all, static fn (string $s): bool => preg_match('/^ALTER TABLE "[a-z_]+" ADD COLUMN "(?!editions_one_live")/', $s) === 1));
// (page_meta.featured, a post's featured picture: blog.md §15, 2026-12-12; seo_title and noindex, a page's title
// for search results and whether it is kept out of them: wp-import.md §12.9, 2026-12-12.)
check($alters === ['ALTER TABLE "wge_page_meta" ADD COLUMN "path" LONGTEXT', 'ALTER TABLE "wge_page_meta" ADD COLUMN "featured" LONGTEXT NOT NULL DEFAULT (\'\')', 'ALTER TABLE "wge_page_meta" ADD COLUMN "seo_title" LONGTEXT NOT NULL DEFAULT (\'\')', 'ALTER TABLE "wge_page_meta" ADD COLUMN "noindex" BIGINT NOT NULL DEFAULT 0'], 'an empty database: the columns no CREATE TABLE has, added after it (page_meta.path, featured, seo_title and noindex): ' . json_encode($alters));
$indexNames = [];
foreach (Schema::TABLES as $statements) {
    foreach ($statements as $sql) {
        if (preg_match('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\s/i', $sql) === 1) {
            $indexNames[] = MysqlSql::createIndex($sql)['name'];
        }
    }
}
check(count($indexNames) >= 9 && array_filter($indexNames, static fn (string $n): bool => array_filter($all, static fn (string $s): bool => str_contains($s, 'KEY "' . $n . '"') || str_contains($s, 'INDEX "' . $n . '"')) === []) === [], 'an empty database: every index made (' . implode(', ', $indexNames) . ')');
check(array_search('ALTER TABLE "wge_login_attempts" MODIFY COLUMN "name" VARCHAR(255) NOT NULL', $all, true) < array_search('CREATE INDEX "login_attempts_name" ON "wge_login_attempts" ("name", "at")', $all, true), 'an index on a text column: VARCHAR first');
$have = ['tables' => [], 'columns' => [], 'indexes' => []];
foreach (Schema::TABLES as $table => $statements) {
    $have['tables']['wge_' . $table] = true;
    $have['columns']['wge_' . $table] = MysqlSql::createTable($statements[0], 'wge_', MysqlSql::COLLATION_MYSQL)[2];
    foreach (array_slice($statements, 1) as $sql) {
        if (preg_match('/^\s*ALTER\s/i', $sql) === 1) {
            $have['columns']['wge_' . $table][MysqlSql::addColumn($sql, 'wge_', MysqlSql::COLLATION_MYSQL)[1]] ??= ['type' => 'longtext', 'null' => true];
        } else {
            $have['indexes']['wge_' . $table][MysqlSql::createIndex($sql)['name']] = true;
        }
    }
}
$on = static fn (array $server): array => MysqlSql::catalog(Schema::TABLES, 'wge_', MysqlSql::COLLATION_MYSQL, $server);
check($on($have) === [], 'a database that has it all: nothing made');
$older = $have;
unset($older['columns']['wge_page_meta']['path']);
check($on($older) === ['ALTER TABLE "wge_page_meta" ADD COLUMN "path" LONGTEXT'], 'a database of a version before page_meta.path: that column alone added: ' . json_encode($on($older)));
$older = $have;
unset($older['tables']['wge_media'], $older['columns']['wge_media']);
$made = $on($older);
check(count($made) === 1 && str_starts_with($made[0], 'CREATE TABLE IF NOT EXISTS "wge_media"'), 'a database of a version before media: that table alone made: ' . json_encode($made));
$older = $have;
unset($older['indexes']['wge_form_messages']['form_messages_at']);
check($on($older) === ['CREATE INDEX "form_messages_at" ON "wge_form_messages" ("at")'], 'a database without an index of the catalog: that index alone made: ' . json_encode($on($older)));

// PRAGMA table_info, which MySQL answers from the catalog: the columns of each table as SQLite gives
// them, the catalog's statements run on SQLite as the code runs them (a column added where missing).
$lite = Db::connect('sqlite::memory:');
$differ = [];
foreach (Schema::TABLES as $table => $statements) {
    $pragma = static fn (): array => $lite->query("PRAGMA table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($statements as $sql) {
        $column = preg_match('/^\s*ALTER\s/i', $sql) === 1 ? MysqlSql::addColumn($sql, '', MysqlSql::COLLATION_MYSQL)[1] : null;
        if ($column === null || !in_array($column, array_column($pragma(), 'name'), true)) {
            $lite->exec($sql);
        }
    }
    $sqlite = array_map(static fn (array $r): array => [(int) $r['cid'], (string) $r['name'], (string) $r['type'], (int) $r['notnull'], $r['dflt_value'] === null ? null : (string) $r['dflt_value'], (int) $r['pk']], $pragma());
    $mine = array_map(static fn (array $c): array => [$c['cid'], $c['name'], $c['type'], $c['notnull'], $c['dflt_value'], $c['pk']], MysqlSql::sqliteColumns($statements));
    if ($sqlite !== $mine) {
        $differ[] = "{$table}: " . json_encode(['sqlite' => $sqlite, 'catalog' => $mine]);
    }
}
check($differ === [], 'every table\'s columns from the catalog as SQLite\'s PRAGMA table_info gives them (cid, name, type, notnull, dflt_value, pk): ' . implode('; ', array_slice($differ, 0, 3)));
check(array_column(MysqlSql::sqliteColumns(Schema::TABLES['page_meta']), 'name') === ['id', 'title', 'date', 'description', 'path', 'featured', 'seo_title', 'noindex'] && !in_array('rowid', array_column(MysqlSql::sqliteColumns(Schema::TABLES['cron_runs']), 'name'), true), 'page_meta with path, featured, seo_title and noindex, added after; cron_runs without MySQL\'s rowid');
$lite = null;

// ------------------------------------------------- part 5: with a server

$given = getenv('WGE_TEST_MYSQL');
if (!is_string($given) || $given === '') {
    $info[] = 'part 5 not run: no server (WGE_TEST_MYSQL)';
} elseif (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    check(false, 'part 5: WGE_TEST_MYSQL is given, but PHP has no pdo_mysql');
} else {
    $settings = json_decode($given, true, 4, JSON_THROW_ON_ERROR) + ['driver' => 'mysql'];
    $settings['prefix'] = 't' . bin2hex(random_bytes(3)) . '_';
    $p = $settings['prefix'];
    // The prefix in a LIKE, its "_" not a wildcard.
    $like = str_replace('_', '\\_', $p) . '%';
    // The service may still be starting.
    $db = null;
    for ($try = 0; $db === null; $try++) {
        try {
            $db = Db::open($tmp, $settings);
        } catch (\PDOException $e) {
            if ($try >= 30) {
                throw $e;
            }
            usleep(1_000_000);
        }
    }
    check($db instanceof MysqlDb, 'Db::open with MySQL\'s settings: MysqlDb');
    $info[] = 'server: ' . $db->server() . ', collation ' . $db->collation() . ', prefix ' . $p;
    check($db->collation() === (str_contains(strtolower($db->server()), 'mariadb') ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin'), 'the collation for the server');
    // A connection of the layer's own, to see the server as it is and to make an older version.
    $raw = new PDO('mysql:host=' . $settings['host'] . ';port=' . (int) ($settings['port'] ?? 3306) . ';dbname=' . $settings['name'], (string) $settings['user'], (string) $settings['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $serverTables = static fn (): array => $raw->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$like}' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $serverColumns = static function () use ($raw, $like): array {
        $out = [];
        foreach ($raw->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$like}'")->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
            $out[$table][$column] = true;
        }
        return $out;
    };
    $serverIndexes = static fn (): array => array_fill_keys($raw->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$like}'")->fetchAll(PDO::FETCH_COLUMN), true);
    $noted = static fn (PDO $on, string $table): int => (int) $on->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '{$table}'")->fetchColumn();
    // The catalog's columns missing on the server, and indexes: none, once it is made.
    $catalogMissing = static function () use ($serverTables, $serverColumns, $serverIndexes, $p): array {
        $tables = array_fill_keys($serverTables(), true);
        $columns = $serverColumns();
        $indexes = $serverIndexes();
        $out = [];
        foreach (Schema::TABLES as $table => $statements) {
            if (!isset($tables[$p . $table])) {
                $out[] = $table;
                continue;
            }
            foreach (MysqlSql::sqliteColumns($statements) as $c) {
                isset($columns[$p . $table][$c['name']]) || $out[] = "{$table}.{$c['name']}";
            }
            foreach (array_slice($statements, 1) as $sql) {
                if (preg_match('/^\s*CREATE\s/i', $sql) === 1 && !isset($indexes[MysqlSql::createIndex($sql)['name']])) {
                    $out[] = MysqlSql::createIndex($sql)['name'];
                }
            }
        }
        return $out;
    };

    // The first opening: the catalog made, all of it, its version noted; the ledger has only what the
    // code has made (the pages' tables, PageStore::makeTables), as sqlite_master on SQLite.
    $made = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    check($made === ['deleted_pages', 'page_meta', 'pages', 'site_files', 'versions'], 'the ledger, read as sqlite_master: the pages\' tables alone, those the code has made: ' . implode(', ', $made));
    check(count($serverTables()) === count(Schema::TABLES) + 2, 'the tables on the server: every one of the catalog (' . count(Schema::TABLES) . '), the ledger and the lock (' . count($serverTables()) . ')');
    check($catalogMissing() === [], 'every column and index of the catalog on the server: ' . implode(', ', $catalogMissing()));
    check($raw->query("SELECT `catalog` FROM {$p}_lock WHERE id = 1")->fetchColumn() === Schema::digest(), 'the catalog\'s version noted');
    $columns = array_column($db->query('PRAGMA table_info(page_meta)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    check($columns === ['id', 'title', 'date', 'description', 'path', 'featured', 'seo_title', 'noindex'], 'PRAGMA table_info(page_meta), from the catalog: path, featured (blog.md §15), seo_title and noindex (wp-import.md §12.9), added after, among them: ' . implode(', ', $columns));
    check($db->query('PRAGMA table_info(cron_runs)')->fetchAll() === [], 'PRAGMA table_info of a table the code has not made yet: no columns, as on SQLite');
    $db->exec(Schema::TABLES['cron_runs'][0]);
    $columns = array_column($db->query('PRAGMA table_info(cron_runs)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    check($noted($db, 'cron_runs') === 1 && $columns === ['started_at', 'finished_at', 'sapi', 'php', 'php_version', 'report'], 'made by the code: noted, its columns as SQLite\'s (no rowid): ' . implode(', ', $columns));
    check((int) $db->query('PRAGMA foreign_keys')->fetchColumn() === 1, 'foreign keys on');
    $again = Db::open($tmp, $settings);
    check($again->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn() == 6 && count($serverTables()) === count(Schema::TABLES) + 2, 'opened again: nothing made twice');
    $again = null;

    // A new version: what an older one had not (a table, a column, an index) is added at the next
    // opening, the rows kept. The older version made here by taking them away.
    $db->exec("INSERT INTO site_files (path, page) VALUES ('index.html', 'top')");
    $raw->exec('SET FOREIGN_KEY_CHECKS = 0');
    $raw->exec("DROP TABLE {$p}media");
    $raw->exec("ALTER TABLE {$p}page_meta DROP COLUMN path");
    $raw->exec("DROP INDEX form_messages_at ON {$p}form_messages");
    $raw->exec("UPDATE {$p}_lock SET `catalog` = 'an older version' WHERE id = 1");
    check(count($catalogMissing()) === 3, 'an older version made: ' . implode(', ', $catalogMissing()));
    $newer = new MysqlDb($settings);
    check($catalogMissing() === [] && $raw->query("SELECT `catalog` FROM {$p}_lock WHERE id = 1")->fetchColumn() === Schema::digest(), 'the next opening adds what the older version had not (media, page_meta.path, form_messages_at), and notes the version: ' . implode(', ', $catalogMissing()));
    check($newer->query("SELECT page FROM site_files WHERE path = 'index.html'")->fetchColumn() === 'top', 'the rows kept');
    $newer = null;

    // A page through PageStore: saved, autosaves pruned (keepAuto 2), published, a stale save refused.
    $clock = 1_765_400_000_000;
    $store = new PageStore($db, 'top', static function () use (&$clock): int {
        return $clock += 1000;
    }, 0, 2);
    $store->load('<p>a</p>');
    $revision = 0;
    foreach (['b', 'c', 'd', 'e'] as $letter) {
        $saved = $store->saveDraft("<p>{$letter}</p>", $revision);
        $revision = $saved['revision'] ?? -1;
    }
    $published = $store->publish($revision);
    $kinds = array_count_values(array_column($store->listVersions(), 'kind'));
    check(($published['ok'] ?? false) && $store->publishedSource() === '<p>e</p>' && ($kinds['auto'] ?? 0) === 2 && ($kinds['publish'] ?? 0) === 1, 'PageStore on MySQL: saved, the newest 2 autosaves kept, published (' . json_encode($kinds) . ')');
    check(($store->saveDraft('<p>x</p>', 1)['reason'] ?? null) === 'conflict', 'a save from an old revision is a conflict');

    // The same statements on SQLite and on MySQL: the same answers.
    $both = static function (PDO $on): array {
        $out = [];
        $on->exec('CREATE TABLE IF NOT EXISTS t_keys (k TEXT PRIMARY KEY, v TEXT, n INTEGER NOT NULL DEFAULT 0)');
        foreach (['a', 'a ', 'A', 'b', 'あ', '😀'] as $k) {
            $on->prepare('INSERT INTO t_keys (k, v) VALUES (?, ?)')->execute([$k, $k]);
        }
        $out['order'] = array_map('bin2hex', $on->query('SELECT k FROM t_keys ORDER BY k')->fetchAll(PDO::FETCH_COLUMN));
        $out['a'] = $on->query("SELECT COUNT(*) FROM t_keys WHERE v = 'a'")->fetchColumn();
        // A lower-case mark on lower-case keys, as the code's LIKEs are (mysql.md §1.2: SQLite's LIKE
        // is blind to ASCII case, a binary collation's is not).
        $out['like'] = $on->query("SELECT COUNT(*) FROM t_keys WHERE k LIKE 'b%'")->fetchColumn();
        // "||" joins strings (MySQL's PIPES_AS_CONCAT; its own meaning is OR).
        $out['concat'] = $on->query("SELECT k || ' ' || v FROM t_keys WHERE k = 'b'")->fetchColumn();
        $ignore = $on->prepare('INSERT OR IGNORE INTO t_keys (k, v) VALUES (?, ?)');
        $ignore->execute(['a', 'again']);
        $out['ignored'] = $ignore->rowCount();
        $ignore->execute(['c', 'c']);
        $out['inserted'] = $ignore->rowCount();
        $out['exec ignored'] = $on->exec("INSERT OR IGNORE INTO t_keys (k, v) VALUES ('b', 'again')");
        $same = $on->prepare('UPDATE t_keys SET v = ? WHERE k = ?');
        $same->execute(['b', 'b']);
        $out['update same'] = $same->rowCount();
        $on->prepare('INSERT INTO t_keys (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v, n = t_keys.n + 1')->execute(['b', 'upserted']);
        $on->prepare('INSERT OR REPLACE INTO t_keys (k, v) VALUES (?, ?)')->execute(['c', 'replaced']);
        $out['rows'] = $on->query('SELECT k, v, n FROM t_keys ORDER BY k')->fetchAll(PDO::FETCH_NUM);
        $out['rows'] = array_map(static fn (array $r): array => [bin2hex((string) $r[0]), (string) $r[1], (int) $r[2]], $out['rows']);
        $out['counts'] = [(int) $out['a'], (int) $out['like'], (int) $out['ignored'], (int) $out['inserted'], (int) $out['exec ignored'], (int) $out['update same']];
        unset($out['a'], $out['like'], $out['ignored'], $out['inserted'], $out['exec ignored'], $out['update same']);
        return $out;
    };
    $lite = $both(Db::connect('sqlite::memory:'));
    $mine = $both($db);
    check($lite === $mine, 'the same statements, the same answers as SQLite (keys with trailing spaces and case apart, byte order, LIKE, OR IGNORE and its counts, the count of an UPDATE that changes nothing, ON CONFLICT, OR REPLACE): ' . json_encode(['sqlite' => $lite, 'mysql' => $mine], JSON_UNESCAPED_UNICODE));
    check(str_contains((string) thrown(static fn () => $db->prepare('INSERT OR IGNORE INTO t_keys (k, v) VALUES (?, ?)')->execute([str_repeat('x', 300), 'long'])), '1406'), 'INSERT OR IGNORE of a key too long: an error, not a value cut (MySQL\'s INSERT IGNORE would cut it)');
    check(thrown(static fn () => $db->prepare('INSERT OR IGNORE INTO t_keys (k, v, n) VALUES (?, ?, ?)')->execute(['z', 'z', null])) !== null, 'INSERT OR IGNORE of a NULL where it is not taken: an error, not 0');

    // One writer at a time: a write outside a transaction waits for another's lock.
    $other = new MysqlDb($settings);
    $other->exec('PRAGMA busy_timeout = 1000');
    $db->exec('BEGIN IMMEDIATE');
    // How long, by the clock that never goes back (the wall clock is set back now and then: in WSL2 by about 0.6 s).
    $started = hrtime(true);
    $waited = thrown(static fn () => $other->exec("INSERT INTO t_keys (k, v) VALUES ('w', 'w')"));
    $ms = intdiv(hrtime(true) - $started, 1_000_000);
    check($waited !== null && str_contains($waited, '1205') && $ms >= 800, "a write outside a transaction waits for the lock another holds, then gives up ({$ms} ms): " . ($waited ?? 'it did not wait'));
    check((int) $other->query("SELECT COUNT(*) FROM t_keys WHERE k = 'a'")->fetchColumn() === 1, 'reading does not wait');
    // Refused in SQLite's words, which the code reads as "inside the caller's transaction"
    // (Api::inOneWrite, Taxonomy::locked); the open one goes on.
    $db->exec("INSERT INTO t_keys (k, v) VALUES ('before', 'before')");
    check(str_contains((string) thrown(static fn () => $db->exec('BEGIN IMMEDIATE')), 'within a transaction') && $db->inTransaction(), 'a second transaction on one connection is refused, as SQLite refuses it (MySQL would commit the first), the first still open');
    $db->exec('COMMIT');
    check((int) $db->query("SELECT COUNT(*) FROM t_keys WHERE k = 'before'")->fetchColumn() === 1, 'its write committed with it');
    $lite = Db::connect('sqlite::memory:');
    $lite->exec('BEGIN IMMEDIATE');
    check(str_contains((string) thrown(static fn () => $lite->exec('BEGIN IMMEDIATE')), 'within a transaction'), 'SQLite\'s own words, the same');
    $lite = null;
    check($other->exec("INSERT INTO t_keys (k, v) VALUES ('w', 'w')") === 1, 'after the commit, the write goes through');

    // A table of the catalog made by the code inside a transaction that has read pages (its snapshot
    // taken) and written them, as Reviews::request does with review_requests: before the catalog, on
    // a second connection, MySQL 8 waited for this transaction (1205) and all four could not read
    // the table in it (1412; mysql.md §2.4, §8.6). Now the table is there before the transaction:
    // the code's CREATE TABLE notes it in the ledger alone, it is read and written at once, and a
    // rollback takes it back from the ledger, as on SQLite. The same on all four.
    check($noted($db, 'review_requests') === 0, 'review_requests not made by the code yet');
    $db->exec('BEGIN IMMEDIATE');
    $db->query("SELECT COUNT(*) FROM pages WHERE id = 'top'")->fetchColumn();
    $db->exec("UPDATE pages SET draft_saved_at = draft_saved_at WHERE id = 'top'");
    $started = microtime(true);
    $madeIn = thrown(static fn () => $db->exec(Schema::TABLES['review_requests'][0]));
    $readIn = thrown(static fn () => $db->query('SELECT COUNT(*) FROM review_requests')->fetchColumn());
    $wroteIn = thrown(static fn () => $db->prepare('INSERT INTO review_requests (page, version, note, requested_by, at, state) VALUES (?, ?, ?, ?, ?, ?)')->execute(['top', 1, '', 'a', 1, 'pending']));
    $ms = (int) ((microtime(true) - $started) * 1000);
    $notedIn = $noted($db, 'review_requests');
    $rowsIn = (int) $db->query('SELECT COUNT(*) FROM review_requests')->fetchColumn();
    $db->exec('ROLLBACK');
    check($madeIn === null && $readIn === null && $wroteIn === null && $notedIn === 1 && $rowsIn === 1 && $ms < 2000, "a table of the catalog made inside a transaction that read and wrote pages, then read and written in it: no wait, no 1205, no 1412 ({$ms} ms): " . json_encode([$madeIn, $readIn, $wroteIn, $notedIn, $rowsIn]));
    check($noted($db, 'review_requests') === 0 && $noted($other, 'review_requests') === 0 && (int) $raw->query("SELECT COUNT(*) FROM {$p}review_requests")->fetchColumn() === 0, 'rolled back: not in the ledger, for this connection and another, and its row gone');
    check($db->query('PRAGMA table_info(review_requests)')->fetchAll() === [], 'rolled back: PRAGMA table_info has no columns, as on SQLite');
    $db->exec(Schema::TABLES['review_requests'][0]);
    $db->exec(Schema::TABLES['review_requests'][1]);
    check($noted($db, 'review_requests') === 1 && (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'review_requests_page'")->fetchColumn() === 1, 'made again outside: noted, its index too');
    check(thrown(static fn () => $db->prepare('INSERT INTO review_requests (page, version, note, requested_by, at, state) VALUES (?, ?, ?, ?, ?, ?)')->execute(['nobody', 1, '', 'a', 1, 'pending'])) !== null, 'its foreign key holds');
    // A table not in the catalog cannot be made inside a transaction: refused, saying where it goes,
    // the transaction kept (MySQL would have committed it).
    $db->exec('BEGIN IMMEDIATE');
    $db->exec("INSERT INTO t_keys (k, v) VALUES ('in', 'in')");
    $refused = thrown(static fn () => $db->exec('CREATE TABLE IF NOT EXISTS t_late (id INTEGER PRIMARY KEY, note TEXT)'));
    $db->exec('ROLLBACK');
    check(str_contains((string) $refused, 'inside a transaction') && str_contains((string) $refused, 'Schema.php'), 'a table not in the catalog, inside a transaction: refused, saying where to put it: ' . ($refused ?? 'made'));
    check((int) $db->query("SELECT COUNT(*) FROM t_keys WHERE k = 'in'")->fetchColumn() === 0 && !in_array($p . 't_late', $serverTables(), true), 'the transaction kept, then rolled back; the table not made');

    // A column added, an index on a text column, one live edition.
    $db->exec('ALTER TABLE t_keys ADD COLUMN note TEXT');
    $db->exec('ALTER TABLE t_keys ADD COLUMN note TEXT');
    check(in_array('note', array_column($db->query('PRAGMA table_info(t_keys)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true), 'ADD COLUMN, twice as the code may: once');
    $db->exec('CREATE TABLE IF NOT EXISTS t_attempts (id INTEGER PRIMARY KEY, name TEXT NOT NULL, at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS t_attempts_name ON t_attempts (name, at)');
    $db->exec('CREATE INDEX IF NOT EXISTS t_attempts_name ON t_attempts (name, at)');
    check((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 't_attempts_name'")->fetchColumn() === 1, 'an index on a text column made (VARCHAR first), noted once');
    $db->exec("CREATE TABLE IF NOT EXISTS t_editions (id TEXT PRIMARY KEY, state TEXT NOT NULL CHECK (state IN ('live', 'preparing', 'past')))");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS t_editions_one_live ON t_editions (state) WHERE state = 'live'");
    $db->exec("INSERT INTO t_editions (id, state) VALUES ('a', 'live'), ('b', 'preparing'), ('c', 'preparing')");
    check(thrown(static fn () => $db->exec("UPDATE t_editions SET state = 'live' WHERE id = 'b'")) !== null, 'one live edition: a second one is refused');
    check(thrown(static fn () => $db->exec("UPDATE t_editions SET state = 'bad' WHERE id = 'b'")) !== null, 'CHECK holds');

    // The entry on this server, as the tests run it (TestDb::entryArgs): the constant
    // WGE_TEST_DATABASE defined before it is read, in the environment's mode. On a prefix of its
    // own, empty: it makes the catalog and the pages' tables there, and no wge.sqlite.
    $entryData = $tmp . '-entry';
    mkdir($entryData, 0777, true);
    $prepend = $tmp . '-entry.php';
    $entryPrefix = 't' . bin2hex(random_bytes(3)) . 'e_';
    file_put_contents($prepend, "<?php\ndefine('WGE_TEST_DATABASE', " . var_export(['prefix' => $entryPrefix] + $settings, true) . ");\n");
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'auto_prepend_file=' . $prepend, __DIR__ . '/standalone-entry.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $entryData] + array_diff_key(getenv(), ['WGE_DATA' => 1, 'WGE_SITE_DIR' => 1]));
    fclose($pipes[0]);
    $said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    try {
        $entryLedger = (int) $raw->query("SELECT COUNT(*) FROM `{$entryPrefix}_master` WHERE type = 'table'")->fetchColumn();
    } catch (\PDOException) {
        $entryLedger = -1;
    }
    check($code === 0 && str_contains($said, 'wrote') && !is_file($entryData . '/wge.sqlite') && $entryLedger >= 5, 'the entry with the tests\' constant: on this server, its pages\' tables noted, no wge.sqlite made: ' . trim($said));
    // The same, its password read from a file of its own (passwordFile, mysql.md §3.1): it connects.
    $passwordFile = $tmp . '-db-password';
    file_put_contents($passwordFile, (string) $settings['password'] . "\n");
    file_put_contents($prepend, "<?php\ndefine('WGE_TEST_DATABASE', " . var_export(['prefix' => $entryPrefix, 'passwordFile' => $passwordFile] + array_diff_key($settings, ['password' => 1]), true) . ");\n");
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'auto_prepend_file=' . $prepend, __DIR__ . '/standalone-entry.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $entryData] + array_diff_key(getenv(), ['WGE_DATA' => 1, 'WGE_SITE_DIR' => 1]));
    fclose($pipes[0]);
    $said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    check($code === 0 && str_contains($said, 'wrote') && !is_file($entryData . '/wge.sqlite') && ((string) $settings['password'] === '' || !str_contains($said, (string) $settings['password'])), 'the entry with the password in a file of its own (passwordFile): on this server as before: ' . trim($said));
    unlink($passwordFile);
    unlink($prepend);
    removeTree($entryData);
    $raw->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($raw->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . str_replace('_', '\\_', $entryPrefix) . "%'")->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $raw->exec('DROP TABLE `' . $name . '`');
    }

    // The updater's self-check on this server (updates.md §5, mysql.md §4.2): the version checked
    // fills tables of a throwaway prefix from a backup's rows (Updates::fillCheck), the updater takes
    // them away after (MysqlDb::dropThrowaway), the site's own left as they were; and the tables of
    // one noted by a run that was stopped are taken away by the next cron run (Updates::cronStep),
    // only those of a noted throwaway prefix.
    $prefixTables = static function (string $prefix) use ($raw): array {
        $q = $raw->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!' ORDER BY TABLE_NAME");
        $q->execute([str_replace('_', '!_', $prefix) . '%']);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    };
    $siteBefore = $serverTables();
    // The rows of a site of the catalog's tables alone (this run's prefix has tables of the test's
    // own, which an import refuses as unknown): a prefix of their own, one page saved.
    $sourcePrefix = 't' . bin2hex(random_bytes(3)) . 's_';
    $sourceDb = Db::open($tmp, ['prefix' => $sourcePrefix] + $settings);
    (new PageStore($sourceDb, 'top'))->load("<Section>\n  <Heading level=\"1\">行</Heading>\n</Section>\n");
    $rowsDir = $tmp . '-rows';
    $written = Backups::writeTables($sourceDb, $rowsDir . '/tables', Backups::NOT_COPIED);
    $sourceDb = null;
    file_put_contents($rowsDir . '/manifest.json', json_encode(['format' => 'jsonl', 'tables' => $written['tables'], 'sha256' => $written['sha256']]));
    $checkPrefix = MysqlDb::throwawayPrefix();
    $checkDb = Db::open($tmp, ['prefix' => $checkPrefix] + $settings);
    $filled = thrown(static fn () => \WebGenEngine\Server\Updates::fillCheck($checkDb, $rowsDir));
    $pagesThere = (int) $raw->query('SELECT COUNT(*) FROM `' . $checkPrefix . 'pages`')->fetchColumn();
    check($filled === null && ($written['tables']['pages'] ?? 0) > 0 && $pagesThere === $written['tables']['pages'], 'the self-check\'s tables of a throwaway prefix filled from the rows: ' . json_encode([$filled === null ? null : $filled->getMessage(), $written['tables']['pages'] ?? null, $pagesThere]));
    $checkDb = null;
    check(!MysqlDb::dropThrowaway($settings, $p) && $serverTables() === $siteBefore, 'the site\'s own prefix is never taken away as a throwaway one');
    check(MysqlDb::dropThrowaway($settings, $checkPrefix) && $prefixTables($checkPrefix) === [] && $serverTables() === $siteBefore, 'the throwaway prefix\'s tables taken away, the site\'s left as they were');
    $leftPrefix = MysqlDb::throwawayPrefix();
    $leftDb = Db::open($tmp, ['prefix' => $leftPrefix] + $settings);
    $leftDb = null;
    $kitU = $tmp . '-kit-updates';
    mkdir($kitU . '/data/updates', 0777, true);
    file_put_contents($kitU . '/data/updates/' . \WebGenEngine\Server\Updates::CHECK_PREFIXES, json_encode([$leftPrefix, $p, 'wge_']));
    $leftBefore = count($prefixTables($leftPrefix));
    (new \WebGenEngine\Server\Updates($kitU, $kitU, null, $kitU . '/data', 'off', database: $settings))->cronStep();
    check($leftBefore > 0 && $prefixTables($leftPrefix) === [] && !is_file($kitU . '/data/updates/' . \WebGenEngine\Server\Updates::CHECK_PREFIXES) && $serverTables() === $siteBefore, "a throwaway prefix noted by a run that was stopped: its {$leftBefore} tables taken away by cron, the note with them; the site's own prefix in the note not touched");
    removeTree($rowsDir);
    removeTree($kitU);
    $raw->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($prefixTables($sourcePrefix) as $name) {
        $raw->exec('DROP TABLE `' . $name . '`');
    }

    // The review of the layer (low 2 to 4) on this server: a backslash is a character in a string
    // (NO_BACKSLASH_ESCAPES), and PDO::quote writes a quote as SQLite does; one statement a string;
    // each read of the site's connection bounded (a server that takes the connection and says nothing).
    $backslash = thrown(static fn () => $db->query("SELECT 'x\\' AS v")->fetchColumn());
    $odd = "a'b\\c\\";
    check($backslash === null && $db->query("SELECT 'x\\' AS v")->fetchColumn() === 'x\\' && $db->quote($odd) === "'a''b\\c\\'" && $db->query('SELECT ' . $db->quote($odd) . ' AS v')->fetchColumn() === $odd, 'low 2: a backslash is a character in a string, as in SQLite; quote() doubles the quote: ' . json_encode([$backslash, $db->quote($odd)]));
    // LIKE. With ESCAPE written, the same answers on MySQL and MariaDB as on SQLite: "!" the escape,
    // "\" a character like any other.
    $escaped = ["SELECT 'a_b' LIKE 'a!_b' ESCAPE '!' AS v", "SELECT 'axb' LIKE 'a!_b' ESCAPE '!' AS v", "SELECT 'a\\_b' LIKE 'a\\_b' ESCAPE '!' AS v", "SELECT 'a_b' LIKE 'a\\_b' ESCAPE '!' AS v"];
    $lite = new PDO('sqlite::memory:');
    $onServer = array_map(static fn (string $sql): int => (int) $db->query($sql)->fetchColumn(), $escaped);
    $onLite = array_map(static fn (string $sql): int => (int) $lite->query($sql)->fetchColumn(), $escaped);
    check($onServer === [1, 0, 1, 0] && $onServer === $onLite, 'low 2: LIKE with ESCAPE answers as SQLite does: ' . json_encode([$onServer, $onLite]));
    // Without ESCAPE they part, with sql_mode as the layer sets it: MySQL then has no escape
    // (NO_BACKSLASH_ESCAPES), MariaDB keeps "\" as one ("\_" the "_"). The layer refuses those whose
    // pattern is a value's or has "\" (CI's MariaDB, 2026-12-12; mysql.md §2.3).
    $mariaDb = MysqlDb::serverOf($db->server())[0];
    $mode = (string) $raw->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    $raw->exec("SET SESSION sql_mode = '" . MysqlSql::SQL_MODE . "'");
    $noEscape = [(int) $raw->query("SELECT 'a_b' LIKE 'a\\_b'")->fetchColumn(), (int) $raw->query("SELECT 'a\\_b' LIKE 'a\\_b'")->fetchColumn()];
    $raw->exec("SET SESSION sql_mode = '" . $mode . "'");
    check($noEscape === ($mariaDb ? [1, 0] : [0, 1]) && thrown(static fn () => $db->query("SELECT 'a_b' LIKE 'a\\_b' AS v")) !== null, 'LIKE without ESCAPE: ' . ($mariaDb ? 'MariaDB keeps "\\" as its escape' : 'MySQL has none') . ' ' . json_encode($noEscape) . '; the layer refuses a pattern of "\\" without ESCAPE');
    // Connecting to a host that cannot be looked up: no PHP warning (mysqlnd's names the host); the
    // error's number in what is thrown (low 6).
    $warned = [];
    set_error_handler(static function (int $level, string $message) use (&$warned): bool {
        $warned[] = $message;
        return true;
    });
    $unknownSaid = thrown(static fn () => new MysqlDb(['host' => 'wge-no-such-host.invalid'] + $settings, 3));
    restore_error_handler();
    check($unknownSaid !== null && $warned === [] && MysqlDb::errorNumberIn($unknownSaid) >= 2000 && !str_contains(Db::errorShown($unknownSaid), 'wge-no-such-host'), 'low 6: a host that cannot be looked up: no warning naming it, the number thrown: ' . json_encode([$warned, Db::errorShown((string) $unknownSaid)]));
    // … nor from the installer's check, nor the sweep of an update's throwaway tables (the second review's low).
    $warned = [];
    set_error_handler(static function (int $level, string $message) use (&$warned): bool {
        $warned[] = $message;
        return true;
    });
    $checked = MysqlDb::installCheck(['host' => 'wge-no-such-host.invalid'] + $settings, 3);
    $swept = MysqlDb::dropThrowaway(['host' => 'wge-no-such-host.invalid'] + $settings, 'wgck0123abcd_');
    restore_error_handler();
    check(($checked['ok'] ?? null) === false && $swept === false && $warned === [], 'second review, low: the installer\'s check and the sweep, to a host that cannot be looked up: no warning naming it: ' . json_encode([$checked, $warned]));
    $opened = (new \ReflectionMethod(MysqlDb::class, 'options'))->invoke(null, $settings);
    // (Pdo\Mysql's constant from PHP 8.4, PDO's before it: 8.5 deprecates PDO's.)
    $multiStatements = defined('Pdo\Mysql::ATTR_MULTI_STATEMENTS') ? constant('Pdo\Mysql::ATTR_MULTI_STATEMENTS') : constant('PDO::MYSQL_ATTR_MULTI_STATEMENTS');
    check(($opened[$multiStatements] ?? null) === false &&($opened[PDO::ATTR_TIMEOUT] ?? null) === MysqlDb::CONNECT_SECONDS, 'low 3, 4: the connection takes one statement a string, and connecting is bounded');
    $silentPort = (static function (): int {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    })();
    $silent = proc_open([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:' . $silentPort . '"); while ($c = @stream_socket_accept($s, 120)) { sleep(60); fclose($c); }'], [], $pipes);
    usleep(300_000);
    $started = microtime(true);
    $silentSaid = thrown(static fn () => new MysqlDb(['host' => '127.0.0.1', 'port' => $silentPort] + $settings, 3));
    $took = microtime(true) - $started;
    proc_terminate($silent);
    proc_close($silent);
    check($silentSaid !== null && $took < 20 && ini_get('mysqlnd.net_read_timeout') !== '3', 'low 4: a server that says nothing: the site\'s connection gives up within its bound (' . round($took, 1) . ' s), and the bound is put back after');

    // Away with this run's tables.
    $other = null;
    $db = null;
    $raw->exec('SET FOREIGN_KEY_CHECKS = 0');
    $names = $serverTables();
    foreach ($names as $name) {
        $raw->exec('DROP TABLE `' . $name . '`');
    }
    $info[] = 'tables of this run dropped: ' . count($names);
}

removeTree($tmp);

foreach ($info as $line) {
    echo "  {$line}\n";
}
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (db): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
