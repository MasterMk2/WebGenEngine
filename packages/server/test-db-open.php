<?php
// Where the tests keep their data (docs/design/mysql.md §6, 5): in SQLite, as always, or, where
// WGE_TEST_MYSQL names a server (CI's mysql jobs: settings.php's database as JSON, its prefix made
// here), in MySQL or MariaDB through MysqlDb. Read by the tests that run on both (the list in
// .github/workflows/test.yml, job mysql); not a test itself.
//
// On SQLite, TestDb::open is PageStore::openDatabase and TestDb::connect is Db::connect: nothing
// else changes, and nothing is printed. On MySQL a database of SQLite's is a prefix of the server's
// tables:
//   sqlite::memory:   a new, empty database: a prefix of this run whose connections are all gone,
//                     emptied, or else a new prefix (MysqlDb makes the catalog's tables on it)
//   sqlite:<file>     the database of that file: the same prefix while the file is there, or until
//                     it has been there (the file made, empty, where its folder is, as SQLite makes
//                     one); once it was there and is gone, a new empty database
// standalone-entry.php run as a command with WGE_DATA=<folder> takes the database of
// <folder>/wge.sqlite through TestDb::entryArgs: an auto_prepend_file that defines the constant
// WGE_TEST_DATABASE (the tests' server without settings.php, read only without WGE_HOME), which no
// server defines.
// Emptied: the rows of the tables the code made (the ledger's), their numbering back to 1 (as
// SQLite's INTEGER PRIMARY KEY once the rows are gone), the tables not in the catalog dropped, the
// ledger emptied; the catalog's tables and its version kept. Every prefix of the run is dropped at
// the end. A check of SQLite's own (its files, a table of an older version made by hand, a backup,
// which is a copy of SQLite's file) is skipped on MySQL (TestDb::sqliteOnly), counted, and told at
// the end with the prefixes made, emptied and the seconds spent opening.

declare(strict_types=1);

use WebGenEngine\Server\Db;
use WebGenEngine\Server\MysqlDb;
use WebGenEngine\Server\MysqlSql;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Schema;

final class TestDb
{
    /** @var array<string, mixed>|null settings.php's database of the server, without its prefix; null: SQLite */
    private static ?array $settings = null;
    private static bool $read = false;
    private static ?PDO $admin = null;
    private static string $run = '';
    private static int $made = 0;
    private static int $emptied = 0;
    private static float $seconds = 0.0;
    private static string $server = '';
    /** @var array<string, int> the checks skipped on MySQL, by what */
    private static array $skipped = [];
    /** @var array<string, list<WeakReference<PDO>>> the connections made to each prefix of the run */
    private static array $users = [];
    /** @var array<string, array{prefix: string, seen: bool}> each file's database, by the file's path; seen: the file was there */
    private static array $files = [];
    /** @var list<string> the auto_prepend_files of entryArgs(), taken away at the end */
    private static array $prepends = [];

    /** Whether the tests run on MySQL or MariaDB (WGE_TEST_MYSQL). */
    public static function onMysql(): bool
    {
        if (!self::$read) {
            self::$read = true;
            $given = getenv('WGE_TEST_MYSQL');
            if (is_string($given) && $given !== '') {
                if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
                    throw new RuntimeException('WGE_TEST_MYSQL is given, but PHP has no pdo_mysql');
                }
                class_exists(MysqlDb::class, false) || require __DIR__ . '/MysqlDb.php';
                class_exists(Schema::class, false) || require __DIR__ . '/Schema.php';
                $settings = json_decode($given, true, 4, JSON_THROW_ON_ERROR);
                unset($settings['prefix']);
                self::$settings = $settings + ['driver' => 'mysql'];
                self::$run = bin2hex(random_bytes(3));
                register_shutdown_function([self::class, 'end']);
            }
        }
        return self::$settings !== null;
    }

    /** A database with the pages' tables, as PageStore::openDatabase($dsn) gives it on SQLite. */
    public static function open(string $dsn = 'sqlite::memory:'): PDO
    {
        return self::onMysql() ? PageStore::makeTables(self::mysql($dsn)) : PageStore::openDatabase($dsn);
    }

    /** A database as Db::connect($dsn) gives it on SQLite: no table made. */
    public static function connect(string $dsn): PDO
    {
        return self::onMysql() ? self::mysql($dsn) : Db::connect($dsn);
    }

    /**
     * What a command line that runs standalone-entry.php with WGE_DATA=$dataDir adds before the
     * entry's path: nothing on SQLite; on MySQL, an auto_prepend_file that defines WGE_TEST_DATABASE
     * as the server's settings with the prefix of $dataDir/wge.sqlite's database, the one
     * TestDb::open('sqlite:' . $dataDir . '/wge.sqlite') opens (the entry reads it only without
     * WGE_HOME; standalone-entry.php).
     *
     * @return list<string>
     */
    public static function entryArgs(string $dataDir): array
    {
        if (!self::onMysql()) {
            return [];
        }
        $prefix = self::prefixOfFile($dataDir . '/wge.sqlite');
        $file = sys_get_temp_dir() . '/wge-test-db-' . self::$run . '-' . $prefix . 'entry.php';
        if (!is_file($file)) {
            file_put_contents($file, "<?php\ndefine('WGE_TEST_DATABASE', " . var_export(['prefix' => $prefix] + self::$settings, true) . ");\n");
            self::$prepends[] = $file;
        }
        return ['-d', 'auto_prepend_file=' . $file];
    }

    /**
     * The script PHP's built-in server runs standalone-entry.php ($entry) with, over WGE_DATA=$dataDir
     * (php -S <host> <script>): the entry itself on SQLite; on MySQL a router of the run's that reads
     * entryArgs' file, then the entry. PHP 8.3's built-in server takes no auto_prepend_file for its
     * router script (8.4's does): given in -d, the entry would take the data folder's SQLite file, and
     * find no one there (site-settings.md §12).
     */
    public static function entryRouter(string $dataDir, string $entry): string
    {
        $args = self::entryArgs($dataDir);
        if ($args === []) {
            return $entry;
        }
        $prepend = substr($args[1], strlen('auto_prepend_file='));
        $file = substr($prepend, 0, -strlen('.php')) . '-router.php';
        if (!is_file($file)) {
            file_put_contents($file, "<?php\nrequire_once " . var_export($prepend, true) . ";\nreturn require " . var_export($entry, true) . ";\n");
            self::$prepends[] = $file;
        }
        return $file;
    }

    /**
     * A port on 127.0.0.1 no one listens on now, as the system gives one, for PHP's built-in server
     * (php -S). A number drawn at random could be one the runner's own connections hold (the system
     * gives those from 32768 up): the server then never starts, and every request reads 0 (seen on a
     * loaded MariaDB job). Falls back to a drawn one where the system gives none.
     */
    public static function freePort(): int
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($probe === false) {
            return random_int(20000, 32000);
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        return $port > 0 ? $port : random_int(20000, 32000);
    }

    /**
     * Waits until PHP's built-in server ($proc, started on $port) answers, while it runs: at most
     * $seconds (a loaded runner may take seconds to start PHP). Whether it answered.
     *
     * @param resource $proc
     */
    public static function waitForServer($proc, int $port, float $seconds = 10.0): bool
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until && proc_get_status($proc)['running']) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($sock !== false) {
                fclose($sock);
                return true;
            }
            usleep(50_000);
        }
        return false;
    }

    /**
     * Another process holding a lock on SQLite's $file for $ms milliseconds, then letting it go:
     * BEGIN $mode (IMMEDIATE or EXCLUSIVE: the write lock; SHARED: BEGIN and a read, a reader's
     * lock), held from when this returns. For a check that a write waits for the lock (Db::BUSY_MS)
     * rather than failing at once (operations.md §8.2). SQLite's own: call it inside sqliteOnly().
     * Throws when the child is not holding it within 10 s. End it with endLock().
     *
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    public static function holdLock(string $file, int $ms, string $mode = 'IMMEDIATE'): array
    {
        $begin = match ($mode) {
            'IMMEDIATE', 'EXCLUSIVE' => '$p->exec("BEGIN ' . $mode . '");',
            'SHARED' => '$p->exec("BEGIN"); $p->query("SELECT COUNT(*) FROM sqlite_master")->fetchAll();',
            default => throw new InvalidArgumentException('not a lock to hold: ' . $mode),
        };
        // display_errors=stderr: the CLI's errors go to stdout by default, where endLock would not see them.
        $code = '$p = new PDO($argv[1]); ' . $begin . ' echo "ready\n"; usleep((int) $argv[2] * 1000); $p->exec("COMMIT");';
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', 'sqlite:' . $file, (string) $ms], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($proc === false) {
            throw new RuntimeException('holdLock: the child did not start');
        }
        $held = ['proc' => $proc, 'pipes' => $pipes];
        $read = [$pipes[1]];
        $none = null;
        $answered = stream_select($read, $none, $none, 10) === 1;
        $ready = $answered ? trim((string) fgets($pipes[1])) : '';
        if ($ready !== 'ready') {
            proc_terminate($proc);
            $err = self::endLock($held);
            throw new RuntimeException("holdLock({$mode}): " . ($answered ? "not held ({$ready})" : 'no answer within 10 s, stopped') . " {$err}");
        }
        return $held;
    }

    /**
     * Waits for holdLock()'s child to let go and end: what it said on stderr, with its exit code
     * where it is not 0; '' when it held and let go as asked.
     *
     * @param array{proc: resource, pipes: array<int, resource>} $held
     */
    public static function endLock(array $held): string
    {
        $err = (string) stream_get_contents($held['pipes'][2]);
        fclose($held['pipes'][1]);
        fclose($held['pipes'][2]);
        $exit = proc_close($held['proc']);
        return $exit === 0 ? $err : trim($err . " (exit {$exit})");
    }

    /**
     * Whether to run a check of SQLite's own: always on SQLite; never on MySQL, where it is counted
     * as skipped, by $what, and told at the end.
     */
    public static function sqliteOnly(string $what): bool
    {
        if (!self::onMysql()) {
            return true;
        }
        self::$skipped[$what] = (self::$skipped[$what] ?? 0) + 1;
        return false;
    }

    /**
     * The prefixes dropped and the line told at the end of a run on MySQL (a shutdown function). The
     * test's connections may still be open then, one in a transaction if the test stopped inside one:
     * that one is rolled back first (its lock let go), and told; a table still held is left, after a
     * few seconds' wait (admin()), and the line is told all the same.
     */
    public static function end(): void
    {
        $dropped = 0;
        $left = [];
        $open = 0;
        foreach (self::$users as $users) {
            foreach ($users as $user) {
                $db = $user->get();
                try {
                    if ($db instanceof PDO && $db->inTransaction()) {
                        $db->rollBack();
                        $open++;
                    }
                } catch (\Throwable $e) {
                    $left[] = 'a transaction not rolled back: ' . $e->getMessage();
                }
            }
        }
        if ($open > 0) {
            echo "  mysql: transactions the test left open, rolled back: {$open}\n";
        }
        try {
            $admin = self::admin();
            $admin->exec('SET FOREIGN_KEY_CHECKS = 0');
            $q = $admin->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?');
            foreach (array_keys(self::$users) as $prefix) {
                $q->execute([str_replace('_', '\\_', $prefix) . '%']);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $table) {
                    try {
                        $admin->exec('DROP TABLE `' . $table . '`');
                        $dropped++;
                    } catch (\PDOException $e) {
                        $left[] = $table . ' (' . $e->getMessage() . ')';
                    }
                }
            }
        } catch (\Throwable $e) {
            $left[] = $e->getMessage();
        }
        foreach (self::$prepends as $file) {
            @unlink($file);
        }
        $skipped = array_sum(self::$skipped);
        printf("  mysql: %s; prefixes made %d, emptied for reuse %d; tables dropped %d; %.1f s opening; checks of SQLite's own skipped: %d%s\n",
            self::$server, self::$made, self::$emptied, $dropped, self::$seconds, $skipped,
            $skipped === 0 ? '' : ' (' . implode('; ', array_map(static fn (string $what, int $n): string => "{$what} ×{$n}", array_keys(self::$skipped), self::$skipped)) . ')');
        if ($left !== []) {
            echo '  mysql: not dropped: ' . implode('; ', array_slice($left, 0, 3)) . (count($left) > 3 ? ' …' : '') . "\n";
        }
    }

    private static function mysql(string $dsn): MysqlDb
    {
        $started = microtime(true);
        if ($dsn === 'sqlite::memory:') {
            $prefix = self::free() ?? self::newPrefix();
        } elseif (str_starts_with($dsn, 'sqlite:')) {
            $prefix = self::prefixOfFile(substr($dsn, strlen('sqlite:')));
        } else {
            throw new InvalidArgumentException('not a DSN of SQLite: ' . $dsn);
        }
        $db = new MysqlDb(['prefix' => $prefix] + self::$settings);
        self::$server = $db->server();
        self::$users[$prefix][] = WeakReference::create($db);
        self::$seconds += microtime(true) - $started;
        return $db;
    }

    /**
     * The prefix of a file's database: the same while the file is there, and while it has not been
     * there yet (an entry run on MySQL makes none, nor the folder at first); once it was there and is
     * gone, a new empty one. The file is made, empty, where its folder is, as SQLite makes one.
     */
    private static function prefixOfFile(string $path): string
    {
        $known = self::$files[$path] ?? null;
        if ($known !== null && (is_file($path) || !$known['seen'])) {
            $prefix = $known['prefix'];
        } else {
            if ($known === null && is_file($path)) {
                throw new RuntimeException("a SQLite file this run did not make, which MySQL cannot read ({$path}): read it inside TestDb::sqliteOnly");
            }
            $prefix = self::free() ?? self::newPrefix();
        }
        if (!is_file($path) && is_dir(dirname($path))) {
            touch($path);
        }
        self::$files[$path] = ['prefix' => $prefix, 'seen' => is_file($path)];
        return $prefix;
    }

    /** A prefix of the run no connection uses (nor a file's database), emptied; or null. */
    private static function free(): ?string
    {
        gc_collect_cycles();
        foreach (self::$users as $prefix => $users) {
            if (array_filter($users, static fn (WeakReference $u): bool => $u->get() !== null) !== []) {
                continue;
            }
            $path = null;
            foreach (self::$files as $file => $of) {
                if ($of['prefix'] === $prefix) {
                    $path = $file;
                    break;
                }
            }
            if ($path !== null) {
                if (is_file($path) || !self::$files[$path]['seen']) {
                    continue;
                }
                unset(self::$files[$path]);
            }
            self::empty($prefix);
            self::$users[$prefix] = [];
            return $prefix;
        }
        return null;
    }

    private static function newPrefix(): string
    {
        // "t", the run's 6 hex digits, a number: 12 characters at most before the "_" (mysql.md §3.6).
        $prefix = 't' . self::$run . base_convert((string) self::$made, 10, 36) . '_';
        self::$made++;
        self::$users[$prefix] = [];
        return $prefix;
    }

    /**
     * The rows of the tables the code made gone, their numbering from 1, the ledger empty. A prefix
     * never opened (entryArgs() gave it to an entry that did not run) has no tables: nothing to do.
     */
    private static function empty(string $prefix): void
    {
        $admin = self::admin();
        $admin->exec('SET FOREIGN_KEY_CHECKS = 0');
        $ledger = $admin->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $ledger->execute([$prefix . '_master']);
        if ((int) $ledger->fetchColumn() === 0) {
            return;
        }
        foreach ($admin->query("SELECT name FROM `{$prefix}_master` WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (!isset(Schema::TABLES[$table])) {
                $admin->exec("DROP TABLE IF EXISTS `{$prefix}{$table}`");
                continue;
            }
            $admin->exec("DELETE FROM `{$prefix}{$table}`");
            if (isset(self::numbered()[$table])) {
                $admin->exec("ALTER TABLE `{$prefix}{$table}` AUTO_INCREMENT = 1");
            }
        }
        $admin->exec("DELETE FROM `{$prefix}_master`");
        self::$emptied++;
    }

    /** @return array<string, true> the catalog's tables numbered by MySQL (AUTO_INCREMENT) */
    private static function numbered(): array
    {
        static $numbered = null;
        if ($numbered === null) {
            $numbered = [];
            foreach (Schema::TABLES as $table => $statements) {
                if (str_contains(MysqlSql::createTable($statements[0], '', MysqlSql::COLLATION_MYSQL)[1], 'AUTO_INCREMENT')) {
                    $numbered[$table] = true;
                }
            }
        }
        return $numbered;
    }

    /**
     * A connection of the tests' own, to empty and drop the run's tables. It waits for a lock a few
     * seconds at most (the servers' own waits are a day or more): a table a test still holds is
     * then said, not waited for.
     */
    private static function admin(): PDO
    {
        if (self::$admin === null) {
            $s = self::$settings;
            self::$admin = new PDO('mysql:host=' . $s['host'] . ';port=' . (int) ($s['port'] ?? 3306) . ';dbname=' . $s['name'] . ';charset=utf8mb4', (string) $s['user'], (string) $s['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            self::$admin->exec('SET SESSION lock_wait_timeout = 5');
            self::$admin->exec('SET SESSION innodb_lock_wait_timeout = 5');
        }
        return self::$admin;
    }
}
