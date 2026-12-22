<?php
// The one job a rental server runs every five minutes (docs/design/operations.md §1, requirements
// R7 and §3.3): publishes the pages whose time has come, then whatever else is given (the backups),
// and records each run in the database so the editor can tell whether cron is running. Two runs
// never overlap: a lock file in the data folder is held for the whole run, and a run that finds it
// held does nothing. The record's table is made by the first run, so a site where cron never ran
// keeps its database as it was.

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/Words.php';

use PDO;

final class Cron
{
    public const TABLE = 'cron_runs';
    /** Cron is said to have stopped when its last run started longer ago than this. */
    public const STALE_MS = 15 * 60_000;
    /** Pages published in one run, at most; the rest wait for the next, five minutes later. */
    public const PUBLISH_LIMIT = 20;
    private const LOCK_FILE = 'cron.lock';
    /** Runs kept in the record (about eight hours every five minutes). */
    private const KEEP_RUNS = 100;

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        private readonly string $dataDir,
        ?\Closure $now = null,
        /** The command to register, as command() makes it; [] when not known (the tests) */
        private readonly array $command = [],
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * One run: the due pages through $api, then $more (the backups), each in its own try so one
     * failing does not stop the other. Null when another run holds the lock (nothing is done).
     *
     * @param (\Closure(): array<string, mixed>)|null $more returns what it did, for the record
     * @return array<string, mixed>|null what was done, as recorded
     */
    public function run(Api $api, ?\Closure $more = null): ?array
    {
        $lock = $this->lock();
        if ($lock === null) {
            return null;
        }
        try {
            $this->make();
            $started = ($this->now)();
            $this->db->prepare('INSERT INTO cron_runs (started_at, finished_at, sapi, php, php_version, report) VALUES (?, NULL, ?, ?, ?, ?)')
                ->execute([$started, PHP_SAPI, PHP_BINARY, PHP_VERSION, '{}']);
            $row = (int) $this->db->lastInsertId();
            $report = [];
            try {
                $report['published'] = $api->publishDue(self::PUBLISH_LIMIT);
            } catch (\Throwable $e) {
                // A database server's error by its number alone (Db::errorShown: its words name the user and the host).
                $report['errors'][] = 'publish: ' . Db::errorShown($e);
            }
            if ($more !== null) {
                try {
                    $extra = $more();
                    // What went wrong in $more (an edition that cannot be opened, editions.md §7) joins the rest.
                    if (isset($extra['errors'])) {
                        $report['errors'] = array_merge($report['errors'] ?? [], $extra['errors']);
                        unset($extra['errors']);
                    }
                    $report += $extra;
                } catch (\Throwable $e) {
                    $report['errors'][] = 'backups: ' . Db::errorShown($e);
                }
            }
            $this->db->prepare('UPDATE cron_runs SET finished_at = ?, report = ? WHERE rowid = ?')
                ->execute([($this->now)(), json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), $row]);
            // The LIMIT in a table of its own: MySQL takes no LIMIT in an IN (docs/design/mysql.md §1.3).
            $this->db->exec('DELETE FROM cron_runs WHERE rowid NOT IN (SELECT k FROM (SELECT rowid AS k FROM cron_runs ORDER BY started_at DESC, rowid DESC LIMIT ' . self::KEEP_RUNS . ') AS keep)');
            return $report;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Why the edition $id could not be opened ($why, in the language of now), as the record keeps it: said
     * in each language the server has words in, by language, as the screen shows it to whoever looks
     * later (shown()); the string alone where they all say the same. $open opens it again, in the other
     * languages: what stops it is said by many places, the renderer's too, and comes as one string, so
     * that no key could be kept for it (Words::keep; admin-english.md §32).
     *
     * @param \Closure(): (array<string, mixed>|string) $open
     * @return array<string, string>|string
     */
    public static function unopened(string $id, string $why, \Closure $open): array|string
    {
        $said = [];
        foreach (Words::LANGS as $lang) {
            $again = $why;
            if ($lang !== Words::now()->lang()) {
                $before = Words::speak(Words::in($lang));
                try {
                    $again = $open();
                } catch (\Throwable) {
                    // (Not as the first time: that is what is kept.)
                } finally {
                    Words::speak($before);
                }
            }
            $said[$lang] = 'edition ' . $id . ': ' . (is_string($again) ? $again : $why);
        }
        return count(array_unique($said)) === 1 ? reset($said) : $said;
    }

    /** What went wrong, as the record kept it, in the language of now; one kept as a string (each before there were two languages), as it is. */
    public static function shown(mixed $kept): string
    {
        if (is_array($kept)) {
            $kept = $kept[Words::now()->lang()] ?? $kept['ja'] ?? '';
        }
        return is_scalar($kept) ? (string) $kept : '';
    }

    /**
     * Whether cron runs: "never" (no run recorded), "stale" (the last one started more than
     * fifteen minutes ago) or "ok". Read without making the table.
     */
    public static function stateOf(PDO $db, int $now): string
    {
        $last = self::lastStart($db);
        if ($last === null) {
            return 'never';
        }
        return $now - $last > self::STALE_MS ? 'stale' : 'ok';
    }

    /**
     * For the admins' screen: the state, the last run and the first, and the command to register.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $now = ($this->now)();
        $last = null;
        $first = null;
        if (self::tableIn($this->db)) {
            $row = $this->db->query('SELECT started_at, finished_at, sapi, php, php_version, report FROM cron_runs ORDER BY started_at DESC, rowid DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                $report = json_decode((string) $row['report'], true);
                $report = is_array($report) ? $report : [];
                $last = [
                    'at' => (int) $row['started_at'],
                    'finishedAt' => $row['finished_at'] === null ? null : (int) $row['finished_at'],
                    'sapi' => (string) $row['sapi'],
                    'php' => (string) $row['php'],
                    'phpVersion' => (string) $row['php_version'],
                    'published' => count($report['published'] ?? []),
                    'backup' => $report['backup']['id'] ?? null,
                    'errors' => array_values(array_map(self::shown(...), $report['errors'] ?? [])),
                ];
            }
            $first = $this->db->query('SELECT MIN(started_at) FROM cron_runs')->fetchColumn();
        }
        return [
            'state' => self::stateOf($this->db, $now),
            'now' => $now,
            'staleMinutes' => intdiv(self::STALE_MS, 60_000),
            'lastRun' => $last,
            'firstRun' => $first === null || $first === false ? null : (int) $first,
            'webPhpVersion' => PHP_VERSION,
        ] + ($this->command === [] ? [] : ['command' => $this->command]);
    }

    /**
     * The command to register, from what the web's PHP knows of itself: the program that runs PHP
     * from the command line (with its version in its name where the server has one, requirements
     * §3.3: a server's plain "php" may be an older one) and the entry with --cron. PHP_BINARY is the
     * web's own program, which is not the command line's under Apache's module (empty), FastCGI
     * (php-cgi), FPM (php-fpm) or LiteSpeed (lsphp): the command line's is looked for beside it and
     * in PHP_BINDIR. "checked" says whether the program was found there; else the screen asks to
     * look it up in the server's manual. "env": the settings are the environment's, which cron
     * must be given too.
     *
     * @param (\Closure(string): bool)|null $runs whether a program is there (the tests give their own)
     * @return array{command: string, php: string, checked: bool, versioned: bool, env: bool}
     */
    public static function command(string $binary, string $bindir, string $version, string $entry, bool $env, ?\Closure $runs = null): array
    {
        $runs ??= static fn (string $path): bool => @is_file($path) && @is_executable($path);
        $parts = explode('.', $version);
        $short = ($parts[0] ?? '8') . '.' . ($parts[1] ?? '3');
        $tight = str_replace('.', '', $short);
        $candidates = [];
        $name = $binary === '' ? '' : basename($binary);
        // The command line's own program (when the web runs on it, or cron asks).
        if (preg_match('/^php(?:\d+(?:\.\d+)?)?$/D', $name) === 1) {
            $candidates[] = $binary;
        }
        // Beside the web's program: php-cgi8.3 → php8.3, sbin/php-fpm8.3 → bin/php8.3, lsphp → php.
        if (preg_match('/^(?:php-cgi|php-fpm|lsphp)(.*)$/D', $name, $m) === 1) {
            $dir = dirname($binary);
            $candidates[] = $dir . '/php' . $m[1];
            if (str_ends_with($dir, '/sbin')) {
                $candidates[] = substr($dir, 0, -4) . 'bin/php' . $m[1];
            }
            $candidates[] = $dir . '/php';
        }
        foreach (array_unique([rtrim($bindir, '/'), '/usr/bin', '/usr/local/bin']) as $dir) {
            if ($dir !== '') {
                $candidates[] = $dir . '/php' . $short;
                $candidates[] = $dir . '/php' . $tight;
            }
        }
        if ($bindir !== '') {
            $candidates[] = rtrim($bindir, '/') . '/php';
        }
        $candidates = array_values(array_unique($candidates));
        $found = null;
        foreach ($candidates as $c) {
            if ($runs($c)) {
                $found = $c;
                break;
            }
        }
        $php = $found ?? ($bindir !== '' ? rtrim($bindir, '/') . '/php' . $short : '/usr/bin/php' . $short);
        $versioned = str_contains($php, $short) || str_contains($php, 'php' . $tight);
        return [
            'command' => self::quote($php) . ' ' . self::quote($entry) . ' --cron',
            'php' => $php,
            'checked' => $found !== null,
            'versioned' => $versioned,
            'env' => $env,
        ];
    }

    // A path as a shell reads it: as it is when plain, else in single quotes.
    private static function quote(string $path): string
    {
        return preg_match('#^[A-Za-z0-9_./-]+$#D', $path) === 1 ? $path : "'" . str_replace("'", "'\\''", $path) . "'";
    }

    // The lock for the whole run, or null when another run holds it. flock is let go when the
    // process ends, however it ends (a server that stops a long run, for one).
    private function lock()
    {
        if (!is_dir($this->dataDir)) {
            mkdir($this->dataDir, 0775, true);
        }
        $handle = @fopen($this->dataDir . '/' . self::LOCK_FILE, 'c');
        if ($handle === false) {
            throw new \RuntimeException('cannot open the lock file in the data folder');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    private static function lastStart(PDO $db): ?int
    {
        if (!self::tableIn($db)) {
            return null;
        }
        $last = $db->query('SELECT MAX(started_at) FROM cron_runs')->fetchColumn();
        return $last === null || $last === false ? null : (int) $last;
    }

    private static function tableIn(PDO $db): bool
    {
        $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([self::TABLE]);
        return $q->fetchColumn() !== false;
    }

    // One row per run: when it started and ended, the PHP that ran it (its SAPI, program and
    // version, to compare with the web's), and what it did (JSON).
    private function make(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS cron_runs (
            started_at INTEGER NOT NULL,
            finished_at INTEGER,
            sapi TEXT NOT NULL,
            php TEXT NOT NULL,
            php_version TEXT NOT NULL,
            report TEXT NOT NULL DEFAULT '{}'
        )");
    }
}
