<?php
// The site's backups (docs/design/operations.md §3, requirements R6): taken once a day by cron and
// by hand, kept in WGE_DATA/backups/, and put back from the admins' screen. One backup is a folder:
//   <id>/wge.sqlite      the database, copied by SQLite itself inside one read transaction
//   <id>/data/…          the operator's files of the data folder: theme.json, types.json, plugins/,
//                        and the plugins admins added from the screen, plugins-added/
//   <id>/manifest.json   what is in it, and the pictures it needs
// The pictures (the public folder's media/) are kept once for all backups in backups/media/, by
// their names, which are their contents' hashes: a backup adds only those that are new, so seven
// days of backups do not hold seven copies of each picture (servers count files, requirements R7).
// A backup whose pictures are not all copied yet is <id>.partial/; the next cron run goes on with
// it. No zip: nothing here needs an extension.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Backups
{
    /** A backup's id: when it was taken (UTC) and why ("update": before WebGenEngine switched to a new version, updates.md §5). */
    public const ID = '[0-9]{8}-[0-9]{6}-(?:auto|manual|restore|update)(?:-[2-9])?';
    /** Kept: the newest seven of the daily ones, then one a week for four weeks; the newest three taken by hand, three taken before restores, and three before updates. */
    public const KEEP = ['daily' => 7, 'weekly' => 4, 'manual' => 3, 'restore' => 3, 'update' => 3];
    /**
     * Tables not copied: they last minutes or hours, and hold nothing to put back (session_info: the
     * sessions' own); and the messages the site's forms took, which a restore never puts back
     * either: someone's personal data, so one deleted from the list is not kept on in the backups
     * (forms.md §6); and which of them were told of by e-mail (mail.md §4.5), which goes with them;
     * the browsers people signed in from and the notices sent to them (mail.md §15.1), as the sessions;
     * and the challenges of passkeys, which last minutes, and the key their sign-ins' challenges are
     * made with (passkey.md §4); and what the forms' rules did with those messages (rule_runs,
     * rules.md), which goes with them as form_notices does.
     */
    public const NOT_COPIED = ['sessions', 'session_info', 'login_attempts', 'svc_nonces', 'form_messages', 'view_tickets', 'form_notices', 'integrity_state', 'login_devices', 'mail_notices', 'passkey_challenges', 'passkey_secrets', 'rule_runs'];
    /**
     * Tables a restore puts back: the pages and what goes with them, and the site's design (its
     * fonts, design.md §6), so the site looks as it did. A backup taken before the design was first
     * saved has none of it: the site goes back to the operator's theme as it is. And which pages were
     * taken in from WordPress (wp-import.md §6.3): put back with the pages, so that one taken away by
     * the restore is taken in again next time, not passed over as taken in; and the names given there
     * to Contact Form 7's forms (wp-plugin-data.md §2.5), as the pages put back have them. And the names of the parts
     * people made and of their slots (nocode-plugins.md §2.6): put back with the parts' rows, which
     * are pages, so the two never disagree. And which data the forms' rules made (rules.md §3.3): put
     * back with the pages, so the drafts no one has looked at are counted as the pages put back have them.
     * And which pages are written without a layout, and which posts had their titles moved to the
     * layout's (classic-theme-import.md §3.7): put back with the pages and their versions. The layouts
     * themselves are pages.
     */
    public const RESTORED = ['pages', 'versions', 'page_meta', 'deleted_pages', 'page_lang', 'schedules', 'review_requests', 'design_draft', 'design_versions', 'terms', 'post_terms', 'wp_import_items', 'wp_import_forms', 'part_meta', 'rule_entries', 'page_layout', 'post_titles'];
    /**
     * Tables a restore keeps as they are now. The people and how they sign in (putting them back
     * would bring back someone who was disabled, or a password that was changed because it leaked),
     * what the admins approved (plugins), what this server did (cron, the front's nonces), and the
     * ledger of the site's files, which follows the files on the disk (Api makes it agree with the
     * pages put back), and the messages the site's forms took (someone's personal data: one deleted
     * stays deleted, and those that came after the backup are not lost), and the server's ledger of
     * editions and of its switches (editions.md §3, §9: a restore puts back one edition, never which ones there are),
     * and the pages switches put at the root (§9.2: they follow the files there, as site_files does), and
     * how each edition is shown, the pages put while the live one is private and those kept apart for a
     * private past one (§5.1, §5.2: the same), and the tickets taken to view one (as the nonces), and
     * who is told by e-mail of the forms' messages and which were told of (mail.md §4.5), and the
     * names the uploaded files came with (media.md §2.4: it follows media/, to which a restore only
     * adds), and the record of each import from WordPress and its report (wp-import.md §6.3: what
     * was done, as cron's),
     * and the people's own addresses, the browsers they signed in from and the notices sent
     * to them (mail.md §15.1), and the people's passkeys, their challenges and the challenges' key
     * (passkey.md §4: how they sign in), the old addresses sent on (redirects.md §7: they keep
     * addresses that were out on the web alive, and follow the pages put at them, as site_files does),
     * and what the forms' rules did (rules.md: what was done, as form_notices). Tables not made yet are
     * named too; one that is
     * not in the database is passed over. Every table WebGenEngine makes is in one of the two lists
     * (the tests read the CREATE TABLEs).
     */
    public const KEPT = ['users', 'sessions', 'session_info', 'login_attempts', 'second_factors', 'recovery_codes', 'operator_files', 'plugin_state', 'svc_nonces', 'cron_runs', 'site_files', 'form_messages', 'editions', 'edition_switches', 'moved_pages', 'edition_visibility', 'stopped_pages', 'moved_pages_hidden', 'view_tickets', 'form_notify', 'form_notices', 'media', 'integrity_state', 'user_mail', 'login_devices', 'mail_notices', 'wp_imports', 'passkeys', 'passkey_challenges', 'passkey_secrets', 'redirects', 'rule_runs'];

    private const DIR = 'backups';
    private const LOCK = '.lock';
    private const MANIFEST = 'manifest.json';
    private const PROGRESS = 'progress.json';
    /** The site's files written before a restore that has not settled the site's folder yet. */
    private const SETTLE = '.settle.json';
    private const PARTIAL = '.partial';
    /**
     * The operator's files of the data folder, and its plugins' folder (never first-admin.txt, the
     * audit log, keys); the forms' rules beside them (rules.md), copied and, as these, never put back.
     */
    private const DATA_FILES = ['theme.json', 'types.json', 'rules.json'];
    private const PLUGINS = 'plugins';
    /** The plugins admins added from the screen (Plugins::ADDED): copied as the operator's, never put back. */
    private const ADDED = 'plugins-added';
    /** What a plugin's folder may bring into a backup, at most. */
    private const PLUGIN_FILES = 500;
    private const PLUGIN_FILE_BYTES = 2_000_000;
    /** The names Api gives the files it keeps in media/. */
    private const MEDIA_NAME = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/D';
    /** A backup left unfinished this long (a server stopped it every time) is given up. */
    private const GIVE_UP_MS = 86_400_000;

    /** @var \Closure(): int */
    private \Closure $now;
    private readonly \DateTimeZone $zone;

    public function __construct(
        private readonly PDO $db,
        private readonly string $dataDir,
        private readonly string $siteDir,
        string $timeZone = 'Asia/Tokyo',
        ?\Closure $now = null,
        /** How long one request or run may copy pictures (ms); the rest waits for the next run */
        private readonly int $budgetMs = 20_000,
        /** The .htaccess that refuses everything, put in backups/ too (Htaccess::denyAll()); null puts none */
        private readonly ?string $deny = null,
        /** Whether cron takes one a day (settings: backups); taking one by hand and restoring stay */
        private readonly bool $daily = true,
        /**
         * The site's settings chosen on the screen, copied with theme.json and types.json (the site
         * on its own: site.json, site-settings.md §6). Null: none, as before (an edition's site.json
         * stays out of its backups, as it always did).
         */
        private readonly ?string $settingsFile = null,
    ) {
        $this->zone = new \DateTimeZone($timeZone);
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    public function dir(): string
    {
        return $this->dataDir . '/' . self::DIR;
    }

    public function dailyOn(): bool
    {
        return $this->daily;
    }

    // ------------------------------------------------------------ the lock

    /**
     * The lock for taking a backup or restoring one, or null when another holds it. Let go by
     * unlock(), or when the process ends however it ends.
     *
     * @return resource|null
     */
    public function lock()
    {
        $this->makeDir();
        $handle = @fopen($this->dir() . '/' . self::LOCK, 'c');
        if ($handle === false) {
            throw new \RuntimeException('cannot open the backups\' lock file');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /** @param resource $handle */
    public function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    // ------------------------------------------------------------ the list

    /**
     * Every backup, the newest first, finished ones and those still copying pictures.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $out = [];
        foreach (is_dir($this->dir()) ? (scandir($this->dir()) ?: []) : [] as $name) {
            $partial = str_ends_with($name, self::PARTIAL);
            $id = $partial ? substr($name, 0, -strlen(self::PARTIAL)) : $name;
            if (preg_match('/^' . self::ID . '$/D', $id) !== 1) {
                continue;
            }
            $info = self::readJson($this->dir() . '/' . $name . '/' . ($partial ? self::PROGRESS : self::MANIFEST));
            if ($info === null) {
                // A backup stopped before its database was copied: listed so that it can be seen, never put back.
                $out[] = ['id' => $id, 'kind' => self::kindOf($id), 'at' => self::atOf($id), 'local' => $this->local(self::atOf($id)), 'complete' => false, 'broken' => true];
                continue;
            }
            $out[] = [
                'id' => $id,
                'kind' => (string) $info['kind'],
                'at' => (int) $info['at'],
                'local' => $this->local((int) $info['at']),
                'complete' => !$partial,
                'bytes' => (int) ($info['bytes'] ?? 0),
                'pages' => (int) ($info['pages'] ?? 0),
                'published' => (int) ($info['published'] ?? 0),
                'media' => count($info['media'] ?? []),
                'files' => array_values($info['files'] ?? []),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);
        return $out;
    }

    /** What the backups take on the disk: bytes and files, the shared pictures included. */
    public function usage(): array
    {
        $bytes = 0;
        $files = 0;
        if (is_dir($this->dir())) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir(), \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files++;
                $bytes += (int) $file->getSize();
            }
        }
        return ['bytes' => $bytes, 'files' => $files];
    }

    /** The manifest of a finished backup, or null. */
    public function manifest(string $id): ?array
    {
        if (preg_match('/^' . self::ID . '$/D', $id) !== 1) {
            return null;
        }
        return self::readJson($this->dir() . '/' . $id . '/' . self::MANIFEST);
    }

    // ------------------------------------------------------------ taking one (the caller holds the lock)

    /**
     * Takes a backup now: the database, checked as read back, and the operator's files at once; the
     * pictures as far as the time allows (the rest by the next cron run). Throws when the database
     * cannot be copied, leaving nothing behind.
     *
     * @return array{id: string, complete: bool}
     */
    public function take(string $kind): array
    {
        if (!in_array($kind, ['auto', 'manual', 'restore', 'update'], true)) {
            throw new \InvalidArgumentException('kind: ' . $kind);
        }
        $deadline = microtime(true) + $this->budgetMs / 1000;
        $this->makeDir();
        $at = ($this->now)();
        $id = $this->newId($at, $kind);
        $dir = $this->dir() . '/' . $id . self::PARTIAL;
        mkdir($dir . '/data', 0775, true);
        try {
            [$counts, $journal] = $this->copyDatabase($dir . '/wge.sqlite');
            $pluginMedia = [];
            $files = $this->copyDataFiles($dir . '/data', $pluginMedia);
            $progress = [
                'wge' => 1,
                'id' => $id,
                'kind' => $kind,
                'at' => $at,
                'journalMode' => $journal,
                'sqlite' => (string) $this->db->query('SELECT sqlite_version()')->fetchColumn(),
                'tables' => $counts,
                'pages' => $counts['pages'] ?? 0,
                'published' => $this->publishedCount(),
                'files' => $files,
                'media' => $this->mediaNow(),
            ] + ($pluginMedia === [] ? [] : ['pluginMedia' => $pluginMedia]);
            self::writeJson($dir . '/' . self::PROGRESS, $progress);
        } catch (\Throwable $e) {
            self::removeTree($dir);
            throw $e;
        }
        return ['id' => $id, 'complete' => $this->finish($dir, $deadline)];
    }

    /**
     * What cron does each run (with the lock): goes on with a backup left unfinished, else takes the
     * day's one when there is none yet (in the site's zone), then lets the old ones go.
     *
     * @return array<string, mixed> for cron's record
     */
    public function cronStep(): array
    {
        // Daily backups off, and none taken by hand: nothing to go on with, nothing is made.
        if (!$this->daily && !is_dir($this->dir())) {
            return [];
        }
        $lock = $this->lock();
        if ($lock === null) {
            return ['backup' => ['skipped' => 'busy']];
        }
        try {
            $deadline = microtime(true) + $this->budgetMs / 1000;
            $report = [];
            $partial = $this->goOn($deadline);
            if ($partial !== null) {
                $report['backup'] = $partial;
            } elseif ($this->daily && !$this->hasToday()) {
                $report['backup'] = $this->take('auto');
            }
            $pruned = $this->prune();
            if ($pruned !== []) {
                $report['pruned'] = $pruned;
            }
            return $report;
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Lets go of the backups beyond those kept (KEEP), unfinished ones given up on, and the shared
     * pictures no backup needs any more. Returns the ids let go.
     *
     * @return list<string>
     */
    public function prune(): array
    {
        $now = ($this->now)();
        $keep = [];
        $byKind = ['auto' => [], 'manual' => [], 'restore' => [], 'update' => []];
        $gone = [];
        foreach ($this->list() as $b) {
            if ($b['complete']) {
                $byKind[$b['kind']][] = $b;
            } elseif ($now - $b['at'] > self::GIVE_UP_MS) {
                self::removeTree($this->dir() . '/' . $b['id'] . self::PARTIAL);
                $gone[] = $b['id'];
            }
        }
        foreach (array_slice($byKind['auto'], 0, self::KEEP['daily']) as $b) {
            $keep[$b['id']] = true;
        }
        $weeks = [];
        foreach (array_slice($byKind['auto'], self::KEEP['daily']) as $b) {
            $week = (new \DateTimeImmutable('@' . intdiv($b['at'], 1000)))->setTimezone($this->zone)->format('o-W');
            if (!isset($weeks[$week]) && count($weeks) < self::KEEP['weekly']) {
                $weeks[$week] = true;
                $keep[$b['id']] = true;
            }
        }
        foreach (['manual', 'restore', 'update'] as $kind) {
            foreach (array_slice($byKind[$kind], 0, self::KEEP[$kind]) as $b) {
                $keep[$b['id']] = true;
            }
        }
        foreach ($byKind as $list) {
            foreach ($list as $b) {
                if (!isset($keep[$b['id']])) {
                    self::removeTree($this->dir() . '/' . $b['id']);
                    $gone[] = $b['id'];
                }
            }
        }
        // The shared pictures no backup lists, finished or not.
        $needed = [];
        foreach ($this->list() as $b) {
            $info = self::readJson($this->dir() . '/' . $b['id'] . ($b['complete'] ? '/' . self::MANIFEST : self::PARTIAL . '/' . self::PROGRESS));
            foreach ($info['media'] ?? [] as $name) {
                $needed[(string) $name] = true;
            }
            // And the pictures of the plugins added from the screen, kept there by name (copyDataFiles).
            foreach ($info['pluginMedia'] ?? [] as $path) {
                $needed[basename((string) $path)] = true;
            }
        }
        foreach (is_dir($this->mediaDir()) ? (scandir($this->mediaDir()) ?: []) : [] as $name) {
            if (preg_match(self::MEDIA_NAME, $name) === 1 && !isset($needed[$name])) {
                @unlink($this->mediaDir() . '/' . $name);
            }
        }
        return $gone;
    }

    // ------------------------------------------------------------ putting one back

    /**
     * Puts back the pages' tables (RESTORED) from a finished backup, inside one write transaction:
     * all or nothing. Columns are those both have (a backup from an older version lacks newer ones,
     * which take their defaults). Schedules whose time passed meanwhile are not put back, so that
     * nothing goes out by itself right after a restore; their pages are returned.
     *
     * @return list<string> the pages whose schedule was dropped
     */
    public function restoreDatabase(string $id): array
    {
        $file = $this->dir() . '/' . $id . '/wge.sqlite';
        if ($this->manifest($id) === null || !is_file($file)) {
            throw new \RuntimeException('no finished backup ' . $id);
        }
        $check = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ok = $check->query('PRAGMA quick_check')->fetchColumn();
        $check = null;
        if ($ok !== 'ok') {
            throw new \RuntimeException('the backup\'s database does not read back whole: ' . $ok);
        }
        $keys = (int) $this->db->query('PRAGMA foreign_keys')->fetchColumn();
        $this->db->prepare('ATTACH DATABASE ? AS wgebk')->execute([$file]);
        try {
            $this->db->exec('PRAGMA foreign_keys = OFF');
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                foreach (self::RESTORED as $table) {
                    $inMain = self::tableIn($this->db, 'main', $table);
                    $inCopy = self::tableIn($this->db, 'wgebk', $table);
                    if (!$inMain && !$inCopy) {
                        continue;
                    }
                    if (!$inMain) {
                        // Made as the backup has it (and its indexes), in this database.
                        $q = $this->db->prepare("SELECT sql FROM wgebk.sqlite_master WHERE tbl_name = ? AND sql IS NOT NULL ORDER BY type DESC");
                        $q->execute([$table]);
                        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $sql) {
                            $this->db->exec((string) $sql);
                        }
                    }
                    $this->db->exec('DELETE FROM main.' . self::quote($table));
                    if ($inCopy) {
                        $columns = array_values(array_intersect(self::columnsOf($this->db, 'main', $table), self::columnsOf($this->db, 'wgebk', $table)));
                        $list = implode(', ', array_map(self::quote(...), $columns));
                        $this->db->exec('INSERT INTO main.' . self::quote($table) . " ({$list}) SELECT {$list} FROM wgebk." . self::quote($table));
                    }
                }
                $dropped = [];
                if (self::tableIn($this->db, 'main', Schedules::TABLE)) {
                    $q = $this->db->prepare('SELECT page FROM main.schedules WHERE failed IS NULL AND at <= ? ORDER BY page');
                    $q->execute([($this->now)()]);
                    $dropped = array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
                    $this->db->prepare('DELETE FROM main.schedules WHERE failed IS NULL AND at <= ?')->execute([($this->now)()]);
                }
                $this->db->exec('COMMIT');
                return $dropped;
            } catch (\Throwable $e) {
                $this->db->exec('ROLLBACK');
                throw $e;
            }
        } finally {
            $this->db->exec('DETACH DATABASE wgebk');
            $this->db->exec('PRAGMA foreign_keys = ' . ($keys === 1 ? 'ON' : 'OFF'));
        }
    }

    /**
     * Puts the backup's pictures back where they are not in the public folder's media/. None is
     * removed (another backup's pages, or the drafts, may use it). Returns how many were put back.
     */
    public function restoreMedia(string $id): int
    {
        $put = 0;
        foreach ($this->manifest($id)['media'] ?? [] as $name) {
            $name = (string) $name;
            $from = $this->mediaDir() . '/' . $name;
            $to = $this->siteDir . '/media/' . $name;
            if (preg_match(self::MEDIA_NAME, $name) === 1 && !is_file($to) && is_file($from)) {
                self::copyAtomically($from, $to);
                $put++;
            }
        }
        return $put;
    }

    /**
     * The site's files WGE had written before a restore, kept in a file until the site's folder
     * agrees with what was put back: a server that stops a long request could stop the restore
     * after the tables were replaced, and the files of pages published since would stay on the site.
     * The next restore or cron run settles them (Api::finishRestore).
     *
     * @param list<string> $paths
     */
    public function rememberWritten(array $paths): void
    {
        $this->makeDir();
        self::writeJson($this->dir() . '/' . self::SETTLE, ['wge' => 1, 'paths' => array_values($paths)]);
    }

    /** @return list<string>|null the files noted by a restore not settled yet; null when there is none */
    public function rememberedWritten(): ?array
    {
        $noted = self::readJson($this->dir() . '/' . self::SETTLE);
        return $noted === null ? null : array_values(array_map('strval', $noted['paths'] ?? []));
    }

    public function forgetWritten(): void
    {
        @unlink($this->dir() . '/' . self::SETTLE);
    }

    // ------------------------------------------------------------ helpers

    // The database, copied by SQLite: the tables (but NOT_COPIED) and their indexes are made in a new
    // file as this one has them, then filled inside one read transaction, which sees one moment
    // (writers wait for it, up to their busy timeout). Not a copy of the file under a lock: closing
    // another handle on the database file lets go of SQLite's own locks in this process, and a
    // database in WAL mode has part of its data in another file. VACUUM INTO and the backup API
    // are not there (SQLite 3.26, PDO). The copy is read back and counted before it is kept.
    private function copyDatabase(string $file): array
    {
        $journal = (string) $this->db->query('PRAGMA journal_mode')->fetchColumn();
        $objects = $this->db->query("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY type DESC, rowid")->fetchAll(PDO::FETCH_ASSOC);
        $tables = [];
        $copy = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach ($objects as $o) {
            if (in_array($o['tbl_name'], self::NOT_COPIED, true) || !in_array($o['type'], ['table', 'index'], true)) {
                continue;
            }
            $copy->exec((string) $o['sql']);
            if ($o['type'] === 'table') {
                $tables[] = (string) $o['name'];
            }
        }
        $copy = null;
        $keys = (int) $this->db->query('PRAGMA foreign_keys')->fetchColumn();
        $this->db->prepare('ATTACH DATABASE ? AS wgebk')->execute([$file]);
        $counts = [];
        try {
            $this->db->exec('PRAGMA foreign_keys = OFF');
            $this->db->exec('BEGIN');
            try {
                foreach ($tables as $table) {
                    $columns = array_values(array_intersect(self::columnsOf($this->db, 'main', $table), self::columnsOf($this->db, 'wgebk', $table)));
                    $list = implode(', ', array_map(self::quote(...), $columns));
                    $this->db->exec('INSERT INTO wgebk.' . self::quote($table) . " ({$list}) SELECT {$list} FROM main." . self::quote($table));
                    $counts[$table] = (int) $this->db->query('SELECT COUNT(*) FROM main.' . self::quote($table))->fetchColumn();
                }
                $this->db->exec('COMMIT');
            } catch (\Throwable $e) {
                $this->db->exec('ROLLBACK');
                throw $e;
            }
        } finally {
            $this->db->exec('DETACH DATABASE wgebk');
            $this->db->exec('PRAGMA foreign_keys = ' . ($keys === 1 ? 'ON' : 'OFF'));
        }
        $copy = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ok = $copy->query('PRAGMA quick_check')->fetchColumn();
        foreach ($counts as $table => $n) {
            if ((int) $copy->query('SELECT COUNT(*) FROM ' . self::quote($table))->fetchColumn() !== $n) {
                $ok = 'counts differ in ' . $table;
            }
        }
        $copy = null;
        if ($ok !== 'ok') {
            throw new \RuntimeException('the copy of the database does not read back whole: ' . $ok);
        }
        return [$counts, $journal];
    }

    // theme.json, types.json (site.json, on its own) and the plugins' folder: regular files only, never
    // links, nor names starting with "." (first-admin.txt, the audit log, probe.txt and keys are not among them).
    // The pictures of the plugins added from the screen named by their bytes' hash (as the adding
    // writes them) are kept once for all backups in the shared folder, as the site's pictures, and
    // listed apart ($shared, "pluginMedia"; the review of 2026-12-11): a restore never puts them in the
    // site's media/. One whose name is not its hash is copied where it is (no other may be taken for it).
    private function copyDataFiles(string $to, array &$shared = []): array
    {
        $copied = [];
        $files = $this->settingsFile === null ? self::DATA_FILES : [...self::DATA_FILES, $this->settingsFile];
        foreach ($files as $name) {
            $from = $this->dataDir . '/' . $name;
            if (is_file($from) && !is_link($from)) {
                self::copyAtomically($from, $to . '/' . $name);
                $copied[] = $name;
            }
        }
        // The plugins admins added from the screen too (plugins-added/, nocode-plugins.md §2.6): their
        // pictures may be as large as one sent from the editor.
        foreach ([self::PLUGINS => self::PLUGIN_FILE_BYTES, self::ADDED => Api::MAX_IMAGE] as $folder => $most) {
            $plugins = $this->dataDir . '/' . $folder;
            if (!is_dir($plugins) || is_link($plugins)) {
                continue;
            }
            $stack = [''];
            while ($stack !== [] && count($copied) < self::PLUGIN_FILES + count($files)) {
                $rel = array_pop($stack);
                foreach (scandir($plugins . $rel) ?: [] as $name) {
                    $path = $plugins . $rel . '/' . $name;
                    if ($name === '.' || $name === '..' || str_starts_with($name, '.') || is_link($path)) {
                        continue;
                    }
                    if (is_dir($path)) {
                        if (substr_count($rel, '/') < 4) {
                            $stack[] = $rel . '/' . $name;
                        }
                    } elseif (is_file($path) && filesize($path) <= $most) {
                        if ($folder === self::ADDED && preg_match('#^/[^/]+/media$#D', $rel) === 1 && preg_match(self::MEDIA_NAME, $name) === 1 && substr((string) hash_file('sha256', $path), 0, 16) === substr($name, 0, 16)) {
                            $this->makeDir();
                            if (!is_file($this->mediaDir() . '/' . $name)) {
                                self::copyAtomically($path, $this->mediaDir() . '/' . $name);
                            }
                            $shared[] = $folder . $rel . '/' . $name;
                            continue;
                        }
                        self::copyAtomically($path, $to . '/' . $folder . $rel . '/' . $name);
                        $copied[] = $folder . $rel . '/' . $name;
                    }
                }
            }
        }
        sort($copied);
        sort($shared);
        return $copied;
    }

    // Copies the pictures the backup needs into the shared folder, until the deadline. All there:
    // the manifest is written and the folder takes its finished name.
    private function finish(string $dir, float $deadline): bool
    {
        $progress = self::readJson($dir . '/' . self::PROGRESS);
        if ($progress === null) {
            return false;
        }
        $bytes = 0;
        foreach ($progress['media'] as $name) {
            $to = $this->mediaDir() . '/' . $name;
            $from = $this->siteDir . '/media/' . $name;
            if (!is_file($to) && is_file($from)) {
                if (microtime(true) > $deadline) {
                    return false;
                }
                self::copyAtomically($from, $to);
            }
        }
        // A picture gone from media/ meanwhile is not waited for: it is not listed.
        $progress['media'] = array_values(array_filter($progress['media'], fn (string $n): bool => is_file($this->mediaDir() . '/' . $n)));
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $bytes += (int) $file->getSize();
        }
        foreach ($progress['media'] as $name) {
            $bytes += (int) filesize($this->mediaDir() . '/' . $name);
        }
        foreach ($progress['pluginMedia'] ?? [] as $path) {
            $bytes += (int) @filesize($this->mediaDir() . '/' . basename((string) $path));
        }
        $progress['bytes'] = $bytes;
        self::writeJson($dir . '/' . self::MANIFEST, $progress);
        unlink($dir . '/' . self::PROGRESS);
        rename($dir, substr($dir, 0, -strlen(self::PARTIAL)));
        return true;
    }

    // Goes on with the oldest unfinished backup whose database was copied; null when there is none.
    private function goOn(float $deadline): ?array
    {
        foreach (array_reverse($this->list()) as $b) {
            if (!$b['complete'] && !isset($b['broken'])) {
                return ['id' => $b['id'], 'complete' => $this->finish($this->dir() . '/' . $b['id'] . self::PARTIAL, $deadline)];
            }
        }
        return null;
    }

    private function hasToday(): bool
    {
        $today = substr($this->local(($this->now)()), 0, 10);
        foreach ($this->list() as $b) {
            if ($b['kind'] === 'auto' && substr($b['local'], 0, 10) === $today) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> the pictures in the public folder's media/ now */
    private function mediaNow(): array
    {
        $names = [];
        foreach (is_dir($this->siteDir . '/media') ? (scandir($this->siteDir . '/media') ?: []) : [] as $name) {
            if (preg_match(self::MEDIA_NAME, $name) === 1 && is_file($this->siteDir . '/media/' . $name)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    private function publishedCount(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM pages WHERE published IS NOT NULL')->fetchColumn();
    }

    private function newId(int $at, string $kind): string
    {
        $base = gmdate('Ymd-His', intdiv($at, 1000)) . '-' . $kind;
        foreach (['', '-2', '-3', '-4', '-5', '-6', '-7', '-8', '-9'] as $n) {
            $id = $base . $n;
            if (!file_exists($this->dir() . '/' . $id) && !file_exists($this->dir() . '/' . $id . self::PARTIAL)) {
                return $id;
            }
        }
        throw new \RuntimeException('too many backups in one second');
    }

    private static function kindOf(string $id): string
    {
        return explode('-', $id)[2];
    }

    private static function atOf(string $id): int
    {
        $t = \DateTimeImmutable::createFromFormat('!Ymd-His', substr($id, 0, 15), new \DateTimeZone('UTC'));
        return $t === false ? 0 : $t->getTimestamp() * 1000;
    }

    private function local(int $ms): string
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($this->zone)->format('Y-m-d\TH:i');
    }

    private function mediaDir(): string
    {
        return $this->dir() . '/media';
    }

    // The folder, with the block that refuses every request to it (as the data folder's, §8.2).
    private function makeDir(): void
    {
        if (!is_dir($this->dir())) {
            mkdir($this->dir(), 0775, true);
        }
        if ($this->deny !== null && !is_file($this->dir() . '/.htaccess')) {
            file_put_contents($this->dir() . '/.htaccess', $this->deny);
        }
        if (!is_dir($this->mediaDir())) {
            mkdir($this->mediaDir(), 0775, true);
        }
    }

    private static function tableIn(PDO $db, string $schema, string $table): bool
    {
        $q = $db->prepare("SELECT 1 FROM {$schema}.sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([$table]);
        return $q->fetchColumn() !== false;
    }

    /** @return list<string> */
    private static function columnsOf(PDO $db, string $schema, string $table): array
    {
        return array_map(static fn (array $r): string => (string) $r['name'], $db->query("PRAGMA {$schema}.table_info(" . self::quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private static function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    private static function writeJson(string $file, array $data): void
    {
        file_put_contents($file . '.tmp', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        rename($file . '.tmp', $file);
    }

    private static function copyAtomically(string $from, string $to): void
    {
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0775, true);
        }
        $tmp = dirname($to) . '/.' . basename($to) . '.' . bin2hex(random_bytes(4));
        if (!copy($from, $tmp)) {
            throw new \RuntimeException('cannot copy ' . basename($from));
        }
        rename($tmp, $to);
    }

    private static function removeTree(string $dir): void
    {
        foreach (is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $path = $dir . '/' . $name;
                is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
            }
        }
        if (is_dir($dir)) {
            @rmdir($dir);
        }
    }
}
