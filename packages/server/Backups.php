<?php
// The site's backups (docs/design/operations.md §3, requirements R6): taken once a day by cron and
// by hand, kept in WGE_DATA/backups/, and put back from the admins' screen. One backup is a folder:
//   <id>/wge.sqlite      the database, copied by SQLite itself inside one read transaction; or, on
//                        MySQL or MariaDB, <id>/tables/<table>.jsonl, its tables' rows, which
//                        either database puts back (docs/design/mysql.md §4.2; writeTables())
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

require_once __DIR__ . '/Words.php';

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
     * rules.md), which goes with them as form_notices does; and what the admins were told of the
     * security status (security-status.md §13), as mail_notices; and what the checker said of the
     * plugins' stylesheets (plugins.md §12.3), worked out again from the files when it is not there;
     * and the key of the marks of the plugins' screens' files (plugin-admin-ui.md §1.3), as the
     * passkeys' key: a site put back or moved makes a new one, and the old marks are just no longer good;
     * and the access keys of AI agents (docs/design/mcp.md §7), as the sessions: rights to sign in with,
     * which a copy should not carry, nor a restore bring back once deleted; and what those agents asked
     * an admin to change (mcp.md §5.2), which goes with their keys.
     */
    public const NOT_COPIED = ['sessions', 'session_info', 'login_attempts', 'svc_nonces', 'form_messages', 'view_tickets', 'form_notices', 'integrity_state', 'login_devices', 'mail_notices', 'passkey_challenges', 'passkey_secrets', 'plugin_ui_secrets', 'rule_runs', 'security_notices', 'page_presence', 'plugin_styles', 'external_flows', 'external_begins', 'access_keys', 'agent_proposals'];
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
     * private past one (§5.1, §5.2: the same), and the old ids sent on to an edition renamed (edition-rename.md
     * §3.3: as the ledger), and the tickets taken to view one (as the nonces), and
     * who is told by e-mail of the forms' messages and which were told of (mail.md §4.5), and the
     * names the uploaded files came with (media.md §2.4: it follows media/, to which a restore only
     * adds), and the record of each import from WordPress and its report (wp-import.md §6.3: what
     * was done, as cron's),
     * and the people's own addresses, the browsers they signed in from and the notices sent
     * to them (mail.md §15.1), and the people's passkeys, their challenges and the challenges' key
     * (passkey.md §4: how they sign in), the old addresses sent on (redirects.md §7: they keep
     * addresses that were out on the web alive, and follow the pages put at them, as site_files does),
     * and what the forms' rules did (rules.md: what was done, as form_notices), and what the last writing
     * of each page found of its parts (nocode-plugins.md §2.5: it follows the files, as site_files does;
     * the pages written again after the restore note theirs), and the plugins' rules the admins turned
     * off one by one (nocode-plugins.md §5.10: what they decided, as plugin_state), and the slots' names
     * each part published once (nocode-plugins.md §3.5: a page of any time may fill one, so none is
     * forgotten by going back), and what the site exported as plugins (nocode-plugins.md §4.9: zips of
     * those may come back after any restore), and what the admins were told of the security status
     * (security-status.md §13: put back, the same turn would be told again), and what the checker said
     * of the plugins' stylesheets (plugins.md §12.3: of the files as they are now), and the Html contents
     * the admins trusted to go out as written (rendering.md §7.23.6: what they decided, as plugin_state;
     * one taken back never comes back by a restore), and the access keys of AI agents (mcp.md §7: how
     * they sign in, as the sessions; one deleted stays deleted), with what those agents asked for. Tables not made yet are
     * named too; one that is
     * not in the database is passed over. Every table WebGenEngine makes is in one of the two lists
     * (the tests read the CREATE TABLEs).
     */
    public const KEPT = ['users', 'sessions', 'session_info', 'login_attempts', 'second_factors', 'recovery_codes', 'operator_files', 'plugin_state', 'plugin_rule_offs', 'svc_nonces', 'cron_runs', 'site_files', 'form_messages', 'editions', 'edition_switches', 'moved_pages', 'edition_visibility', 'stopped_pages', 'moved_pages_hidden', 'edition_folders', 'edition_renames', 'folder_renames', 'top_page', 'view_tickets', 'form_notify', 'form_notices', 'media', 'integrity_state', 'user_mail', 'login_devices', 'mail_notices', 'wp_imports', 'passkeys', 'passkey_challenges', 'passkey_secrets', 'plugin_ui_secrets', 'redirects', 'rule_runs', 'part_problems', 'part_used_slots', 'plugin_exports', 'security_notices', 'page_presence', 'plugin_styles', 'external_accounts', 'external_flows', 'external_begins', 'raw_html', 'account_prefs', 'preview_links', 'access_keys', 'agent_proposals'];
    /**
     * Tables a backup holds that a zip taken out never does (operations.md §3.3; the review of #229):
     * the people and how they sign in (the passwords' hashes, the second step's secrets, the recovery
     * codes' hashes, the passkeys) and the addresses mail goes to (the people's, the forms' notices').
     * Every way of putting a backup back keeps them as they are (KEPT), so the zip never needs them;
     * left in, it would be a copy of every secret to sign in with on someone's computer.
     */
    public const WITHHELD = ['users', 'second_factors', 'recovery_codes', 'passkeys', 'user_mail', 'form_notify', 'external_accounts', 'account_prefs'];
    /**
     * The copy of SQLite's file made for a zip taken out, the tables WITHHELD emptied:
     * .download-<16 hex>.sqlite, and SQLite's files beside it (a journal left by a request cut off
     * while it emptied them or rebuilt the file, as large as the database).
     */
    private const DOWNLOAD_COPY = '/^\.download-[0-9a-f]{16}\.sqlite(?:-journal|-wal|-shm)?$/D';

    private const DIR = 'backups';
    private const LOCK = '.lock';
    private const MANIFEST = 'manifest.json';
    private const PROGRESS = 'progress.json';
    /** The site's files written before a restore that has not settled the site's folder yet. */
    private const SETTLE = '.settle.json';
    private const PARTIAL = '.partial';
    /** A backup's tables as rows (format "jsonl"): <id>/tables/<table>.jsonl. */
    private const TABLES = 'tables';
    /** A row's line in those files, at most (a page's source is 2 MB at most, escaped a few times over). */
    public const MAX_LINE = 16_777_216;
    /** The problems said of such files, at most. */
    private const MAX_PROBLEMS = 100;
    /** The names a web server's public folder goes by: an export is never written below one above the site. */
    public const PUBLIC_FOLDERS = ['public_html', 'www', 'htdocs', 'html', 'httpdocs', 'wwwroot', 'web', 'public'];
    /**
     * Tables --db-export leaves out: those of the moment, which a move does not need (sessions and
     * their own, the attempts at signing in, the nonces and tickets, the passkeys' challenges and
     * their key, the browsers people signed in from, this server's own check of its files, what the
     * checker said of the plugins' stylesheets), and the access keys of AI agents, as the sessions
     * (mcp.md §7: made again after the move). The
     * people, their second step's secrets, recovery codes and passkeys are written: they sign in
     * after the move as before (docs/design/mysql.md §4.2).
     */
    public const EXPORT_SKIPPED = ['sessions', 'session_info', 'login_attempts', 'svc_nonces', 'view_tickets', 'passkey_challenges', 'passkey_secrets', 'plugin_ui_secrets', 'login_devices', 'integrity_state', 'page_presence', 'plugin_styles', 'external_flows', 'external_begins', 'access_keys', 'agent_proposals'];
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
    /**
     * How far ahead of the clock the newest backup's time may be and still be followed (newIdAt): a
     * clock set back by a time service (seconds, WSL2's 0.6 s) is; one that was an hour or more wrong
     * before is not followed, the clock is.
     */
    private const CLOCK_AHEAD_MS = 3_600_000;
    /**
     * Opening the editor while cron has stopped (whenOpened): how long it copies pictures (the
     * request's own time is bounded, 30 s on many servers; the rest for the next time), how often it
     * looks, and where it notes its last look.
     */
    public const OPEN_BUDGET_MS = 5_000;
    public const OPEN_LOOK_MS = 3_600_000;
    private const OPENED = '.opened.json';
    /** Tries on opening cut off in a row (one a day at most) after which none is tried there (the review of #223). */
    public const OPEN_CUTS = 3;
    /** How far ahead of now the note's time may be and still be taken (the clock set back since; as MysqlOutage's). */
    private const OPEN_AHEAD_MS = 300_000;
    /** A backup taken out (downloadTicket): how long its ticket lasts, and where it is kept (its SHA-256 only). */
    public const DOWNLOAD_MS = 60_000;
    private const DOWNLOAD = '.download.json';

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
        /**
         * The database's form in a backup: "sqlite", a copy of SQLite's file (wge.sqlite), or
         * "jsonl", its tables' rows, a file each (tables/<table>.jsonl; docs/design/mysql.md §4.2).
         * Null: SQLite's file on SQLite, as always, the rows on MySQL or MariaDB.
         */
        private readonly ?string $format = null,
    ) {
        if ($format !== null && !in_array($format, ['sqlite', 'jsonl'], true)) {
            throw new \InvalidArgumentException('format: ' . $format);
        }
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

    // ------------------------------------------------------------ taken out (operations.md §3.3)

    /**
     * A ticket to take backup $id out: of one use, for DOWNLOAD_MS, for the session $session of
     * $user. Null where $id is no finished backup. Kept as its SHA-256 and the session's, one at a
     * time (a new one takes the place of the one before), in the backups folder's own file (never
     * written through a link: writeOwn()).
     */
    public function downloadTicket(string $id, string $user, string $session): ?string
    {
        if ($this->manifest($id) === null) {
            return null;
        }
        $this->makeDir();
        $ticket = bin2hex(random_bytes(32));
        $kept = ['ticket' => hash('sha256', $ticket), 'session' => hash('sha256', $session), 'id' => $id, 'user' => $user, 'until' => ($this->now)() + self::DOWNLOAD_MS];
        if (!$this->writeOwn(self::DOWNLOAD, json_encode($kept, JSON_THROW_ON_ERROR))) {
            throw new \RuntimeException('cannot keep the ticket to take a backup out');
        }
        return $ticket;
    }

    /**
     * The backup a ticket was given for (its id and who asked), the ticket used up; null where it is
     * not the one given, or is over (used up then too), or is another session's (left for its own).
     *
     * @return array{id: string, user: string}|null
     */
    public function useDownloadTicket(string $ticket, string $session): ?array
    {
        $file = $this->dir() . '/' . self::DOWNLOAD;
        $kept = is_file($file) && !is_link($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($kept) || !hash_equals((string) ($kept['ticket'] ?? ''), hash('sha256', $ticket)) || !hash_equals((string) ($kept['session'] ?? ''), hash('sha256', $session))) {
            return null;
        }
        @unlink($file);
        if (($this->now)() > (int) ($kept['until'] ?? 0)) {
            return null;
        }
        return ['id' => (string) ($kept['id'] ?? ''), 'user' => (string) ($kept['user'] ?? '')];
    }

    /**
     * What a backup taken out holds, for Zip::stream: its folder (the database's copy or its tables'
     * rows, the operator's files) under <id>/, without the tables WITHHELD: SQLite's file as a copy
     * made for it (DOWNLOAD_COPY, in the backups folder) with those tables emptied and the file
     * rebuilt (VACUUM: no freed page keeps a byte of them), the rows' form without their files; its
     * manifest saying so ("withheld", their counts 0 or gone, so that it agrees with what is there);
     * the pictures it names from the shared folder under media/, and a README saying what it holds
     * and how to put it back. Null where $id is no finished backup. A name a zip cannot hold (not
     * ASCII, say), or one another differs from only in case (one name to a zip, and to the computers
     * it is opened on), is left out, and the README says how many. The caller holds the lock: a copy
     * left by a request cut off goes first, and downloadDone() takes this one away once sent.
     *
     * @return list<array{0: string, 1: ?string, 2?: string}>|null
     */
    public function downloadEntries(string $id): ?array
    {
        $manifest = $this->manifest($id);
        if ($manifest === null) {
            return null;
        }
        $this->downloadDone();
        $root = $this->dir() . '/' . $id;
        $jsonl = ($manifest['format'] ?? 'sqlite') === 'jsonl';
        $entries = [];
        $seen = [strtolower($id . '/' . self::MANIFEST) => true, strtolower($id . '/wge.sqlite') => true];
        $left = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            // Its manifest and SQLite's file as they are made below; the withheld tables' rows never.
            if ($rel === self::MANIFEST || str_starts_with($rel, 'wge.sqlite') || ($jsonl && in_array($rel, array_map(static fn (string $t): string => self::TABLES . "/{$t}.jsonl", self::WITHHELD), true))) {
                continue;
            }
            $name = $id . '/' . $rel;
            if (preg_match('/[^\x20-\x7e]/', $name) === 1 || Zip::nameProblem($name) !== null || isset($seen[strtolower($name)])) {
                $left++;
                continue;
            }
            $seen[strtolower($name)] = true;
            $entries[$name] = [$name, $file->getPathname()];
        }
        if (!$jsonl && is_file($root . '/wge.sqlite') && !is_link($root . '/wge.sqlite')) {
            $entries[$id . '/wge.sqlite'] = [$id . '/wge.sqlite', $this->withheldCopy($root . '/wge.sqlite')];
        }
        $shown = $manifest + ['withheld' => self::WITHHELD];
        foreach (self::WITHHELD as $table) {
            if ($jsonl) {
                unset($shown['tables'][$table], $shown['sha256'][$table]);
            } elseif (isset($shown['tables'][$table])) {
                $shown['tables'][$table] = 0;
            }
        }
        $entries[$id . '/' . self::MANIFEST] = [$id . '/' . self::MANIFEST, null, json_encode($shown, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n"];
        ksort($entries);
        $pictures = [...($manifest['media'] ?? []), ...array_map(static fn (mixed $p): string => basename((string) $p), $manifest['pluginMedia'] ?? [])];
        foreach ($pictures as $picture) {
            $path = $this->mediaDir() . '/' . $picture;
            if (is_string($picture) && preg_match(self::MEDIA_NAME, $picture) === 1 && is_file($path) && !is_link($path)) {
                $entries['media/' . $picture] = ['media/' . $picture, $path];
            }
        }
        return [...array_values($entries), ['README.txt', null, self::downloadReadme($id, $left)]];
    }

    /** Takes away the copies made for zips taken out (DOWNLOAD_COPY): once sent, and any a request cut off left. */
    public function downloadDone(): void
    {
        foreach (is_dir($this->dir()) ? (scandir($this->dir()) ?: []) : [] as $name) {
            $path = $this->dir() . '/' . $name;
            if (preg_match(self::DOWNLOAD_COPY, $name) === 1 && is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * A copy of a backup's SQLite file without the tables WITHHELD: copied into the backups folder,
     * those tables emptied, then the file rebuilt (VACUUM), in the rollback journal's mode so that no
     * -wal is left beside it. Its path.
     */
    private function withheldCopy(string $file): string
    {
        $copy = $this->dir() . '/.download-' . bin2hex(random_bytes(8)) . '.sqlite';
        if (!@copy($file, $copy)) {
            throw new \RuntimeException('cannot copy the backup\'s database to take it out');
        }
        try {
            $db = new PDO('sqlite:' . $copy, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db->exec('PRAGMA journal_mode = DELETE');
            $db->exec('PRAGMA secure_delete = ON');
            foreach (self::WITHHELD as $table) {
                if (self::tableIn($db, 'main', $table)) {
                    $db->exec('DELETE FROM ' . self::quote($table));
                }
            }
            $db->exec('VACUUM');
            $db = null;
        } catch (\Throwable $e) {
            $db = null;
            @unlink($copy);
            throw $e;
        }
        return $copy;
    }

    /** What README.txt in a backup taken out says, in the language of whoever takes it out (words/<language>/backups.json); nothing reads it back. */
    private static function downloadReadme(string $id, int $left): string
    {
        return implode("\r\n", [
            Words::say('backups.readme.title', ['id' => $id]),
            '',
            Words::say('backups.readme.holds'),
            Words::say('backups.readme.left-out', ['tables' => implode(Words::say('backups.readme.left-out.separator'), self::WITHHELD)]),
            Words::say('backups.readme.keep-safe'),
            '',
            Words::say('backups.readme.for'),
            '',
            Words::say('backups.readme.how'),
            Words::say('backups.readme.step-folder', ['id' => $id]),
            Words::say('backups.readme.step-media'),
            Words::say('backups.readme.step-restore', ['id' => $id]),
            ...($left > 0 ? ['', Words::say('backups.readme.not-in', ['count' => $left, 'id' => $id])] : []),
            '',
        ]);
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

    /**
     * A backup's tables as rows (format "jsonl"; mysql.md §4.2), finished or still copying its
     * pictures (<id>.partial/, whose rows are whole): their folder, and what of its manifest says
     * what they are (format, tables, sha256; not the pictures, which finishing it adds). Null for a
     * copy of SQLite's file, or no such backup. The updater's self-check fills a database of its own
     * from them (Updates, updates.md §5), as an import does (import()).
     *
     * @return array{dir: string, manifest: array{format: string, tables: array<string, int>, sha256: array<string, string>}}|null
     */
    public function rowsOf(string $id): ?array
    {
        if (preg_match('/^' . self::ID . '$/D', $id) !== 1) {
            return null;
        }
        $dir = $this->dir() . '/' . $id;
        $info = is_dir($dir) ? self::readJson($dir . '/' . self::MANIFEST) : self::readJson(($dir .= self::PARTIAL) . '/' . self::PROGRESS);
        if ($info === null || ($info['format'] ?? 'sqlite') !== 'jsonl' || !is_array($info['tables'] ?? null) || !is_array($info['sha256'] ?? null) || !is_dir($dir . '/' . self::TABLES) || is_link($dir . '/' . self::TABLES)) {
            return null;
        }
        return ['dir' => $dir . '/' . self::TABLES, 'manifest' => ['format' => 'jsonl', 'tables' => $info['tables'], 'sha256' => $info['sha256']]];
    }

    // ------------------------------------------------------------ taking one (the caller holds the lock)

    /**
     * Takes a backup now: the database, checked as read back, and the operator's files at once; the
     * pictures as far as the time allows (the rest by the next cron run). Throws when the database
     * cannot be copied, leaving nothing behind.
     *
     * $begun, when given, is told the new backup's id once its folder is made and before the database
     * is copied (whenOpened notes it, to take the copy away if the server cuts the request off).
     *
     * @param (\Closure(string): mixed)|null $begun
     * @return array{id: string, complete: bool}
     */
    public function take(string $kind, ?float $deadline = null, ?\Closure $begun = null): array
    {
        if (!in_array($kind, ['auto', 'manual', 'restore', 'update'], true)) {
            throw new \InvalidArgumentException('kind: ' . $kind);
        }
        // Until when it copies pictures (the rest for the next run): the budget, or less (whenOpened).
        $deadline ??= microtime(true) + $this->budgetMs / 1000;
        $this->makeDir();
        [$id, $at] = $this->newIdAt($kind);
        $dir = $this->dir() . '/' . $id . self::PARTIAL;
        mkdir($dir . '/data', 0775, true);
        try {
            if ($begun !== null) {
                $begun($id);
            }
            if ($this->format() === 'jsonl') {
                $rows = self::writeTables($this->db, $dir . '/' . self::TABLES, self::NOT_COPIED);
                $counts = $rows['tables'];
                $form = ['format' => 'jsonl', 'sha256' => $rows['sha256']];
            } else {
                [$counts, $journal] = $this->copyDatabase($dir . '/wge.sqlite');
                $form = ['journalMode' => $journal, 'sqlite' => (string) $this->db->query('SELECT sqlite_version()')->fetchColumn()];
            }
            $pluginMedia = [];
            $files = $this->copyDataFiles($dir . '/data', $pluginMedia);
            $progress = [
                'wge' => 1,
                'id' => $id,
                'kind' => $kind,
                'at' => $at,
                ...$form,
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
            $taken = null;
            if ($partial !== null) {
                $report['backup'] = $partial;
            } elseif ($this->daily && !$this->hasToday()) {
                $report['backup'] = $this->take('auto');
                $taken = $report['backup']['id'];
            }
            // The one just taken is never let go by this pruning (operations.md §3.2.1).
            $pruned = $this->prune($taken);
            if ($pruned !== []) {
                $report['pruned'] = $pruned;
            }
            return $report;
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * While cron has stopped or never ran, opening the editor (Api::catchUp, GET /api/ping) does with
     * the backups what a cron run does (requirements §3.3; operations.md §3.2): the one whose pictures
     * are still being copied goes on, the day's is taken, the old ones go. Bounded for a request: the
     * pictures copied for OPEN_BUDGET_MS at most (the rest for the next time); never two at once (the
     * lock: another taking or restoring one, nothing is done, looked for again at the next opening);
     * looked for at most once an hour (OPEN_LOOK_MS, noted in backups/.opened.json: nothing is tried
     * where the note cannot be written, else that guard would be lost); and after a try the server cut
     * off (the note still says "taking"), none again that day, so that a database too large for one
     * request is not copied at every opening (cron, or one taken by hand, does it). The next try first
     * takes away the copy the cut-off one left (named in the note: a .partial whose database was never
     * all copied) and lets the old ones go; after OPEN_CUTS cut off in a row, none is tried on opening
     * until a backup is made another way (openedCutOff(), said on the security screen). A try that
     * failed is tried again an hour on. Daily backups off: nothing.
     *
     * @return array<string, mixed> what a cron run would report ("backup", "pruned"), or nothing
     */
    public function whenOpened(): array
    {
        if (!$this->openedDue()) {
            return [];
        }
        $now = ($this->now)();
        $today = substr($this->local($now), 0, 10);
        $last = $this->openedNote($now);
        // The tries cut off in a row before this one (a note still "taking" is one more).
        $cut = ($last['state'] ?? null) === 'taking' ? $last['cut'] + 1 : 0;
        $noted = fn (string $state, array $more = []): bool => $this->noteOpened(['at' => $now, 'day' => $today, 'state' => $state, 'cut' => in_array($state, ['taking', 'stopped'], true) ? $cut : 0] + $more);
        try {
            $lock = $this->lock();
        } catch (\Throwable $e) {
            // (Its file cannot be opened: tried again an hour on, not at every opening.)
            $noted('failed');
            throw $e;
        }
        if ($lock === null) {
            return [];
        }
        try {
            // The copy the try cut off left (its database never all copied), whatever comes next.
            $gone = ($last['state'] ?? null) === 'taking' && isset($last['id']) && $this->dropCutOff($last['id']) ? [$last['id']] : [];
            if ($cut >= self::OPEN_CUTS || !$noted('taking')) {
                if ($cut >= self::OPEN_CUTS) {
                    $noted('stopped');
                }
                $gone = [...$gone, ...$this->prune()];
                return $gone === [] ? [] : ['pruned' => $gone];
            }
            // The old ones first too: a try cut off again never reaches the prune after it.
            $gone = [...$gone, ...$this->prune()];
            $deadline = microtime(true) + self::OPEN_BUDGET_MS / 1000;
            $report = [];
            $partial = $this->goOn($deadline);
            $taken = null;
            if ($partial !== null) {
                $report['backup'] = $partial;
            } elseif (!$this->hasToday()) {
                // Its id noted before its database is copied: the copy taken away if this is cut off.
                $report['backup'] = $this->take('auto', $deadline, fn (string $id): bool => $noted('taking', ['id' => $id]));
                $taken = $report['backup']['id'];
            }
            // The one just taken is never let go by this pruning (operations.md §3.2.1).
            $gone = [...$gone, ...$this->prune($taken)];
            if ($gone !== []) {
                $report['pruned'] = $gone;
            }
            $noted('done');
            return $report;
        } catch (\Throwable $e) {
            $noted('failed');
            throw $e;
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Whether opening the editor has something to do with the backups now (whenOpened): daily ones on,
     * none looked for this hour, no try cut off today, and not given up (or a backup made since). Cheap
     * (the note; the list only once given up): Api asks it before it leaves the work for after the answer.
     */
    public function openedDue(): bool
    {
        if (!$this->daily) {
            return false;
        }
        $now = ($this->now)();
        $last = $this->openedNote($now);
        if ($last === null) {
            return true;
        }
        if ($last['state'] === 'taking' && $last['day'] === substr($this->local($now), 0, 10)) {
            return false;
        }
        if ($now - $last['at'] < self::OPEN_LOOK_MS) {
            return false;
        }
        return $last['state'] !== 'stopped' || $this->madeSince($last['at']);
    }

    /**
     * How many tries on opening were cut off in a row when they were given up (whenOpened), while none
     * has been made another way since; null while they are tried (and with daily backups off).
     */
    public function openedCutOff(): ?int
    {
        if (!$this->daily) {
            return null;
        }
        $last = $this->openedNote(($this->now)());
        return $last !== null && $last['state'] === 'stopped' && !$this->madeSince($last['at']) ? $last['cut'] : null;
    }

    /**
     * The note of the last look on opening (backups/.opened.json), or null: none, a link (never read
     * through), or one that cannot be (a time more than OPEN_AHEAD_MS ahead: the clock set back since).
     *
     * @return array{at: int, day: string, state: string, cut: int, id?: string}|null
     */
    private function openedNote(int $now): ?array
    {
        $file = $this->dir() . '/' . self::OPENED;
        if (is_link($file) || !is_file($file)) {
            return null;
        }
        $n = json_decode((string) @file_get_contents($file), true);
        if (!is_array($n) || !is_int($n['at'] ?? null) || $n['at'] > $now + self::OPEN_AHEAD_MS || !is_string($n['day'] ?? null)
            || !in_array($n['state'] ?? null, ['taking', 'done', 'failed', 'stopped'], true)) {
            return null;
        }
        $id = $n['id'] ?? null;
        return ['at' => $n['at'], 'day' => $n['day'], 'state' => $n['state'], 'cut' => is_int($n['cut'] ?? null) && $n['cut'] >= 0 ? $n['cut'] : 0]
            + (is_string($id) && preg_match('/^' . self::ID . '$/D', $id) === 1 ? ['id' => $id] : []);
    }

    /** Writes the note (writeOwn()). Whether it was written. */
    private function noteOpened(array $note): bool
    {
        return $this->writeOwn(self::OPENED, (string) json_encode($note));
    }

    /**
     * Writes a file of the backups folder's own (the note of the last look on opening, the ticket to
     * take one out): never through a link, nor through one put in its place while it is opened (as
     * MysqlOutage::note). Whether it was written.
     */
    private function writeOwn(string $name, string $bytes): bool
    {
        $file = $this->dir() . '/' . $name;
        if (!is_dir($this->dir()) || is_link($file)) {
            return false;
        }
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            return false;
        }
        try {
            $opened = fstat($handle);
            $there = @lstat($file);
            if ($opened === false || $there === false || is_link($file) || $opened['ino'] !== $there['ino'] || $opened['dev'] !== $there['dev'] || !flock($handle, LOCK_EX)) {
                return false;
            }
            $written = ftruncate($handle, 0) && rewind($handle) && fwrite($handle, $bytes) !== false && fflush($handle);
            flock($handle, LOCK_UN);
            return $written;
        } finally {
            fclose($handle);
        }
    }

    /** Takes away the copy a try cut off left: <id>.partial whose database was never all copied (no progress.json). */
    private function dropCutOff(string $id): bool
    {
        $dir = $this->dir() . '/' . $id . self::PARTIAL;
        if (is_link($dir) || !is_dir($dir) || file_exists($dir . '/' . self::PROGRESS)) {
            return false;
        }
        self::removeTree($dir);
        return !file_exists($dir);
    }

    /** Whether a backup was finished (any kind: cron's, one taken by hand) after $at. */
    private function madeSince(int $at): bool
    {
        foreach ($this->list() as $b) {
            if ($b['complete'] && $b['at'] > $at) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lets go of the backups beyond those kept (KEEP), unfinished ones given up on, and the shared
     * pictures no backup needs any more. Returns the ids let go. $spare, the one the request just
     * took, is never let go here, even where it is listed as the oldest (after a clock more than an
     * hour ahead, operations.md §3.2.1): its kind then keeps one over KEEP, until a later pruning.
     *
     * @return list<string>
     */
    public function prune(?string $spare = null): array
    {
        $now = ($this->now)();
        $keep = $spare === null ? [] : [$spare => true];
        $byKind = ['auto' => [], 'manual' => [], 'restore' => [], 'update' => []];
        $gone = [];
        foreach ($this->list() as $b) {
            if ($b['complete']) {
                $byKind[$b['kind']][] = $b;
            } elseif ($now - $b['at'] > self::GIVE_UP_MS && $b['id'] !== $spare) {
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
        $manifest = $this->manifest($id);
        $file = $this->dir() . '/' . $id . '/wge.sqlite';
        // The rows of each table (mysql.md §4.2): checked whole first, then put back as SQLite's are.
        if ($manifest !== null && ($manifest['format'] ?? 'sqlite') === 'jsonl') {
            $dir = $this->dir() . '/' . $id . '/' . self::TABLES;
            $problems = self::checkTables($dir, $manifest, self::onMysql($this->db));
            if ($problems !== []) {
                throw new \RuntimeException('the backup\'s tables do not read back whole: ' . implode('; ', array_slice($problems, 0, 3)));
            }
            return $this->putBack(self::filesSource($dir, $manifest));
        }
        if ($manifest === null || !is_file($file)) {
            throw new \RuntimeException('no finished backup ' . $id);
        }
        $check = Db::connect('sqlite:' . $file);
        $ok = $check->query('PRAGMA quick_check')->fetchColumn();
        if ($ok !== 'ok') {
            throw new \RuntimeException('the backup\'s database does not read back whole: ' . $ok);
        }
        // SQLite's file put back on MySQL: read through a connection of its own (no ATTACH there).
        if (self::onMysql($this->db)) {
            return $this->putBack(self::sqliteSource($check));
        }
        $check = null;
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
                        // Made as this version makes it (its indexes and columns too), in this
                        // database: never by the backup's own statements, which a file put in the
                        // data folder would have run (a trigger, a VACUUM INTO a script).
                        self::makeTable($this->db, $table);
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

    // ------------------------------------------------------------ the tables' rows (docs/design/mysql.md §4.2)

    /**
     * Every table of $db but $skip, written as its rows, one JSON object a line (column => value), in
     * $dir/<table>.jsonl, in the order of its key (cron_runs, which has none, in its rowid's), inside
     * one transaction: one moment, the writers waiting for it as for SQLite's copy. A value that is
     * not UTF-8 (only SQLite holds one) is written {"b64": …}. The columns are those PRAGMA table_info
     * gives: MySQL's own (a rowid, a hash's) are not written. The same rows give the same bytes on
     * SQLite and on MySQL.
     *
     * @param list<string> $skip
     * @return array{tables: array<string, int>, sha256: array<string, string>, ledger: list<array{type: string, name: string, tbl_name: string, sql: string}>}
     */
    public static function writeTables(PDO $db, string $dir, array $skip = []): array
    {
        $ledger = [];
        foreach ($db->query("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY type DESC, name")->fetchAll(PDO::FETCH_ASSOC) as $o) {
            if (in_array($o['type'], ['table', 'index'], true) && !in_array((string) $o['tbl_name'], $skip, true)) {
                $ledger[] = ['type' => (string) $o['type'], 'name' => (string) $o['name'], 'tbl_name' => (string) $o['tbl_name'], 'sql' => (string) $o['sql']];
            }
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $counts = [];
        $sha = [];
        $db->exec('BEGIN');
        try {
            foreach ($ledger as $o) {
                if ($o['type'] !== 'table') {
                    continue;
                }
                $table = $o['name'];
                $info = $db->query('PRAGMA table_info(' . self::quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC);
                $keys = array_values(array_filter($info, static fn (array $c): bool => (int) ($c['pk'] ?? 0) > 0));
                usort($keys, static fn (array $a, array $b): int => (int) $a['pk'] <=> (int) $b['pk']);
                $order = $keys === [] ? 'rowid' : implode(', ', array_map(static fn (array $c): string => self::quote((string) $c['name']), $keys));
                $columns = implode(', ', array_map(static fn (array $c): string => self::quote((string) $c['name']), $info));
                // A file made new ("x": never one put there before, nor a link followed).
                $out = fopen($dir . '/' . $table . '.jsonl', 'xb');
                $hash = hash_init('sha256');
                $n = 0;
                // On MySQL the rows are read as they come, not all held first (pdo_mysql buffers
                // by default): nothing else is sent on the connection until they are all read.
                $buffered = self::onMysql($db) ? self::bufferedAttribute() : null;
                if ($buffered !== null) {
                    $db->setAttribute($buffered, false);
                }
                try {
                    $q = $db->query('SELECT ' . $columns . ' FROM ' . self::quote($table) . ' ORDER BY ' . $order);
                    while (($row = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
                        $line = json_encode(array_map(static fn (mixed $v): mixed => is_string($v) && !mb_check_encoding($v, 'UTF-8') ? ['b64' => base64_encode($v)] : $v, $row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                        fwrite($out, $line);
                        hash_update($hash, $line);
                        $n++;
                    }
                    $q->closeCursor();
                } finally {
                    if ($buffered !== null) {
                        $db->setAttribute($buffered, true);
                    }
                }
                fclose($out);
                $counts[$table] = $n;
                $sha[$table] = hash_final($hash);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
        return ['tables' => $counts, 'sha256' => $sha, 'ledger' => $ledger];
    }

    /**
     * What is wrong with the rows in $dir for what $manifest says of them: a table's file missing, its
     * lines' count or SHA-256 not the one said, a line not a row; and, where MySQL is to take them
     * ($utf8Only: its text takes nothing but UTF-8), each value that is not UTF-8, by table, line and
     * column. [] when all is well. Read line by line, a line $maxLine bytes at most (a longer one is
     * said, not read whole), nothing put anywhere; a hundred problems said at most, and that there
     * are more.
     *
     * @return list<string>
     */
    public static function checkTables(string $dir, array $manifest, bool $utf8Only, int $maxLine = self::MAX_LINE): array
    {
        $problems = [];
        $say = static function (string $problem) use (&$problems): void {
            if (count($problems) < self::MAX_PROBLEMS) {
                $problems[] = $problem;
            } elseif (count($problems) === self::MAX_PROBLEMS) {
                $problems[] = 'and more';
            }
        };
        foreach (is_array($manifest['tables'] ?? null) ? $manifest['tables'] : [] as $table => $count) {
            if (count($problems) > self::MAX_PROBLEMS) {
                break;
            }
            $table = (string) $table;
            $file = $dir . '/' . $table . '.jsonl';
            if (preg_match('/^[a-z_][a-z0-9_]*$/D', $table) !== 1 || !is_file($file) || is_link($file)) {
                $say("{$table}: no file of its rows");
                continue;
            }
            $hash = hash_init('sha256');
            $n = 0;
            $in = fopen($file, 'rb');
            while (($line = fgets($in, $maxLine + 1)) !== false) {
                $n++;
                if (strlen($line) > $maxLine || (!str_ends_with($line, "\n") && !feof($in))) {
                    $say("{$table}: line {$n} is longer than {$maxLine} bytes");
                    $n = -1;
                    break;
                }
                hash_update($hash, $line);
                $row = json_decode($line, true);
                if (!is_array($row) || array_is_list($row)) {
                    $say("{$table}: line {$n} is not a row");
                    continue;
                }
                foreach ($row as $column => $value) {
                    if (is_array($value) && (!is_string($value['b64'] ?? null) || base64_decode($value['b64'], true) === false)) {
                        $say("{$table}: line {$n}, {$column}: not a value");
                    } elseif (is_array($value) && $utf8Only) {
                        $say("{$table}: line {$n}, {$column}: not UTF-8, which MySQL's text does not take");
                    }
                }
            }
            fclose($in);
            if ($n === -1) {
                continue;
            }
            if ($n !== (int) $count) {
                $say("{$table}: {$n} rows, not {$count}");
            } elseif (hash_final($hash) !== ($manifest['sha256'][$table] ?? null)) {
                $say("{$table}: its rows are not those written (SHA-256)");
            }
        }
        return $problems;
    }

    /**
     * The site's tables written for --db-import on another server or into the other database
     * (--db-export): their rows as a backup's (tables/<table>.jsonl) and manifest.json, in a folder
     * of a name no one guesses (wge-export-<20 hex digits>) inside $folder, which is made new
     * (one there already is refused, empty or not, as one that may be another's or a link). Not the
     * tables of the moment (EXPORT_SKIPPED). They hold what signs people in (password hashes, the
     * second step's secrets and recovery codes, passkeys): everything is made for its owner alone
     * (umask 077: 0700, the files 0600 from the start), with $deny, the .htaccess that refuses every
     * request, and never in the published site nor beside it (the site's parent folder, a public
     * folder of other sites too, and any folder above it named as a public folder is, PUBLIC_FOLDERS),
     * but in the data folder ($dataDir), which holds them already.
     * A failure leaves the folder as far as it was written, and says so.
     *
     * @return array{ok: bool, reason?: string, failed?: bool, tables?: array<string, int>, folder?: string}
     */
    public static function export(PDO $db, string $folder, string $siteDir, ?string $deny = null, ?string $dataDir = null): array
    {
        $folder = rtrim($folder, '/');
        $parent = $folder === '' ? false : realpath(dirname($folder));
        if ($parent === false) {
            return ['ok' => false, 'reason' => "no folder {$folder} can be made there (the folder above it is not there)"];
        }
        $where = $parent . '/' . basename($folder);
        $site = realpath($siteDir);
        $data = $dataDir === null ? false : realpath($dataDir);
        $inData = $data !== false && str_starts_with($where . '/', $data . '/');
        $below = static fn (string $base): bool => $where === $base || str_starts_with($where . '/', rtrim($base, '/') . '/');
        // A site further down (public_html/sites/main): the public folder above it, known by its name.
        $public = false;
        for ($up = $site === false ? '' : dirname($site, 2); $up !== '' && $up !== dirname($up); $up = dirname($up)) {
            $public = $public || (in_array(strtolower(basename($up)), self::PUBLIC_FOLDERS, true) && $below($up));
        }
        if ($site !== false && ($below($site) || (!$inData && ($below(dirname($site)) || $public)))) {
            return ['ok' => false, 'reason' => 'not in the published site nor beside it, in its parent folder (a public folder, perhaps of other sites): what signs people in is in an export; write it outside, or in the data folder'];
        }
        if (file_exists($folder) || is_link($folder)) {
            return ['ok' => false, 'reason' => "{$folder} is there already: give a folder to be made new"];
        }
        $umask = umask(077);
        try {
            if (!@mkdir($folder, 0700)) {
                return ['ok' => false, 'reason' => "no folder {$folder} can be made there"];
            }
            $inner = $folder . '/wge-export-' . bin2hex(random_bytes(10));
            mkdir($inner, 0700);
            if ($deny !== null) {
                file_put_contents($folder . '/.htaccess', $deny);
            }
            mkdir($inner . '/' . self::TABLES, 0700);
            $rows = self::writeTables($db, $inner . '/' . self::TABLES, self::EXPORT_SKIPPED);
            self::writeJson($inner . '/' . self::MANIFEST, ['wge' => 1, 'format' => 'jsonl', 'kind' => 'export', 'at' => (int) floor(microtime(true) * 1000), 'tables' => $rows['tables'], 'sha256' => $rows['sha256']]);
            return ['ok' => true, 'tables' => $rows['tables'], 'folder' => $inner];
        } catch (\Throwable $e) {
            return ['ok' => false, 'failed' => true, 'reason' => 'not written whole (' . self::firstLine(Db::errorShown($e)) . '); take away ' . $folder . ' and try again'];
        } finally {
            umask($umask);
        }
    }

    /**
     * The tables of an export (export()) put in $db (--db-import). What it holds is rows, never
     * statements: a table or a column this version does not know is refused (WebGenEngine never
     * takes one away, updates.md §11: one is a later version's, or made by hand), and a table not
     * made here yet is made as this version makes it (Schema.php), never by what the manifest says.
     * Every row is checked first (each table's count and SHA-256; for MySQL, no value that is not
     * UTF-8), then, inside one write transaction, foreign keys off, each table is emptied and
     * filled. A table that has rows here already is refused, unless $replace (which replaces the
     * people and their second step too). On a refusal or a failure nothing is put in.
     *
     * @return array{ok: bool, reason?: string, failed?: bool, tables?: array<string, int>}
     */
    public static function import(PDO $db, string $folder, bool $replace): array
    {
        $folder = rtrim($folder, '/');
        $manifest = self::readJson($folder . '/' . self::MANIFEST);
        if ($manifest === null || ($manifest['format'] ?? null) !== 'jsonl' || !is_array($manifest['tables'] ?? null)) {
            return ['ok' => false, 'reason' => "nothing put in; {$folder} holds no export (its manifest.json)"];
        }
        $tables = array_map('strval', array_keys($manifest['tables']));
        $unknown = array_values(array_filter($tables, static fn (string $t): bool => !isset(self::schema()[$t])));
        if ($unknown !== []) {
            return ['ok' => false, 'reason' => 'nothing put in; tables this version does not know: ' . implode(', ', array_slice($unknown, 0, 10))];
        }
        $problems = self::checkTables($folder . '/' . self::TABLES, $manifest, self::onMysql($db));
        if ($problems !== []) {
            return ['ok' => false, 'reason' => 'nothing put in; the export does not read back whole, or holds what this database does not take: ' . implode('; ', array_slice($problems, 0, 10)) . (count($problems) > 10 ? ' (and more)' : '')];
        }
        try {
            if (!$replace) {
                $full = array_values(array_filter($tables, static fn (string $t): bool => self::hasTable($db, $t) && (int) $db->query('SELECT COUNT(*) FROM ' . self::quote($t))->fetchColumn() > 0));
                if ($full !== []) {
                    return ['ok' => false, 'reason' => 'nothing put in; this database has rows already in ' . implode(', ', $full) . ' (--replace to replace them, the people and their second step among them)'];
                }
            }
            $source = self::filesSource($folder . '/' . self::TABLES, $manifest);
            $counts = [];
            self::withoutForeignKeys($db, static function () use ($db, $source, $tables, $replace, &$counts): void {
                foreach ($tables as $table) {
                    $counts[$table] = self::fillTable($db, $source, $table, true);
                }
                // The people replaced: the access keys of AI agents made here before go with them (an
                // export never holds them, EXPORT_SKIPPED; mcp.md §7, the review's low 4). The sessions
                // stay as they were.
                if ($replace && self::hasTable($db, 'access_keys')) {
                    $db->exec('DELETE FROM ' . self::quote('access_keys'));
                }
            });
            return ['ok' => true, 'tables' => $counts];
        } catch (\DomainException $e) {
            return ['ok' => false, 'reason' => 'nothing put in; ' . $e->getMessage()];
        } catch (\Throwable $e) {
            // A server's error by its number alone (Db::errorShown: its words name the user and the host).
            return ['ok' => false, 'failed' => true, 'reason' => 'nothing put in; the database refused it (' . self::firstLine(Db::errorShown($e)) . ')'];
        }
    }

    /**
     * RESTORED put back from $source (a backup's rows, or SQLite's file read on MySQL), as the copy of
     * SQLite's file is put back: one write transaction, foreign keys off, each table made where it
     * is not, emptied and filled; then the schedules whose time passed meanwhile dropped.
     *
     * @return list<string> the pages whose schedule was dropped
     */
    private function putBack(array $source): array
    {
        $dropped = [];
        self::withoutForeignKeys($this->db, function () use ($source, &$dropped): void {
            foreach (self::RESTORED as $table) {
                if (self::hasTable($this->db, $table) || ($source['has'])($table)) {
                    self::fillTable($this->db, $source, $table, false);
                }
            }
            if (self::hasTable($this->db, Schedules::TABLE)) {
                $q = $this->db->prepare('SELECT page FROM ' . self::quote(Schedules::TABLE) . ' WHERE failed IS NULL AND at <= ? ORDER BY page');
                $q->execute([($this->now)()]);
                $dropped = array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
                $this->db->prepare('DELETE FROM ' . self::quote(Schedules::TABLE) . ' WHERE failed IS NULL AND at <= ?')->execute([($this->now)()]);
            }
        });
        return $dropped;
    }

    /** $run inside one write transaction with foreign keys off (set before it: SQLite takes it only so), then as they were. */
    private static function withoutForeignKeys(PDO $db, \Closure $run): void
    {
        $keys = (int) $db->query('PRAGMA foreign_keys')->fetchColumn();
        $db->exec('PRAGMA foreign_keys = OFF');
        try {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $run();
                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                $db->exec('ROLLBACK');
                throw $e;
            }
        } finally {
            $db->exec('PRAGMA foreign_keys = ' . ($keys === 1 ? 'ON' : 'OFF'));
        }
    }

    /**
     * $table made where $db has it not (makeTable(): as this version makes it, never by what the
     * source says), emptied, and filled from $source when it has the table. A column the table has
     * not: refused where $strict (an export), left out otherwise (a backup of a later version, put
     * back after its update was undone). Returns the rows put in.
     *
     * @param array{has: \Closure(string): bool, rows: \Closure(string): iterable<array<string, mixed>>} $source
     */
    private static function fillTable(PDO $db, array $source, string $table, bool $strict): int
    {
        if (!self::hasTable($db, $table)) {
            self::makeTable($db, $table);
        }
        $db->exec('DELETE FROM ' . self::quote($table));
        if (!($source['has'])($table)) {
            return 0;
        }
        $columns = array_flip(array_map(static fn (array $c): string => (string) $c['name'], $db->query('PRAGMA table_info(' . self::quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC)));
        $inserts = [];
        $n = 0;
        foreach (($source['rows'])($table) as $row) {
            $more = array_diff_key($row, $columns);
            if ($strict && $more !== []) {
                throw new \DomainException('a column this version does not know: ' . $table . '.' . implode(', ' . $table . '.', array_map('strval', array_keys($more))));
            }
            $row = array_intersect_key($row, $columns);
            if ($row === []) {
                continue;
            }
            $key = implode(',', array_keys($row));
            $inserts[$key] ??= $db->prepare('INSERT INTO ' . self::quote($table) . ' (' . implode(', ', array_map(self::quote(...), array_keys($row))) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');
            $inserts[$key]->execute(array_values($row));
            $n++;
        }
        return $n;
    }

    /**
     * Rows read from the files of writeTables() (checked first, checkTables()). The manifest's ledger
     * is never read: what an export or a backup holds is rows, not statements.
     *
     * @return array{has: \Closure(string): bool, rows: \Closure(string): iterable<array<string, mixed>>}
     */
    private static function filesSource(string $dir, array $manifest): array
    {
        $tables = is_array($manifest['tables'] ?? null) ? $manifest['tables'] : [];
        return [
            'has' => static fn (string $table): bool => isset($tables[$table]),
            'rows' => static function (string $table) use ($dir): \Generator {
                $in = fopen($dir . '/' . $table . '.jsonl', 'rb');
                try {
                    while (($line = fgets($in, self::MAX_LINE + 1)) !== false) {
                        yield array_map(static fn (mixed $v): mixed => is_array($v) ? (string) base64_decode((string) $v['b64'], true) : $v, (array) json_decode($line, true, 512, JSON_THROW_ON_ERROR));
                    }
                } finally {
                    fclose($in);
                }
            },
        ];
    }

    /**
     * Rows read from a copy of SQLite's file, on a connection of its own (MySQL has no ATTACH); its
     * own statements are never read.
     *
     * @return array{has: \Closure(string): bool, rows: \Closure(string): iterable<array<string, mixed>>}
     */
    private static function sqliteSource(PDO $copy): array
    {
        $tables = array_map('strval', $copy->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        return [
            'has' => static fn (string $table): bool => in_array($table, $tables, true),
            'rows' => static function (string $table) use ($copy): \Generator {
                $q = $copy->query('SELECT * FROM ' . self::quote($table));
                while (($row = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
                    yield $row;
                }
            },
        ];
    }

    /**
     * $table made as this version makes it: its statements of the catalog (Schema.php, the same as
     * its class's), the table, its indexes, and a column added only where the table has it not
     * (SQLite takes no column twice). Never by a statement an export or a backup brings. A table
     * this version does not know is refused (\DomainException).
     */
    private static function makeTable(PDO $db, string $table): void
    {
        $statements = self::schema()[$table] ?? null;
        if ($statements === null) {
            throw new \DomainException('a table this version does not know: ' . $table);
        }
        foreach ($statements as $sql) {
            if (preg_match('/^\s*ALTER\s+TABLE\s+\S+\s+ADD\s+COLUMN\s+"?([a-z_][a-z0-9_]*)/i', $sql, $m) === 1) {
                $there = array_map(static fn (array $c): string => (string) $c['name'], $db->query('PRAGMA table_info(' . self::quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC));
                if (in_array($m[1], $there, true)) {
                    continue;
                }
            }
            $db->exec($sql);
        }
    }

    /** @return array<string, list<string>> the catalog's tables (Schema.php, read here where no entry read it) */
    private static function schema(): array
    {
        if (!class_exists(Schema::class, false)) {
            require_once __DIR__ . '/Schema.php';
        }
        return Schema::TABLES;
    }

    /** pdo_mysql's attribute for reading a result as it comes (PHP 8.4 named it anew), or null. */
    private static function bufferedAttribute(): ?int
    {
        if (defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')) {
            return (int) constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY');
        }
        return defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') ? (int) constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') : null;
    }

    /**
     * An error's first line as it is shown (Db::errorShown), short, for a refusal said on one line
     * (never a trace nor a path of PHP's own).
     */
    private static function firstLine(string $shown): string
    {
        $line = trim(strtok($shown, "\n") ?: 'an error of no words');
        return mb_strlen($line) > 200 ? mb_substr($line, 0, 200) . '…' : $line;
    }

    private static function hasTable(PDO $db, string $table): bool
    {
        $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([$table]);
        return $q->fetchColumn() !== false;
    }

    private static function onMysql(PDO $db): bool
    {
        return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    private function format(): string
    {
        return $this->format ?? (self::onMysql($this->db) ? 'jsonl' : 'sqlite');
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
        $copy = Db::connect('sqlite:' . $file);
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
        $copy = Db::connect('sqlite:' . $file);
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

    /**
     * Whether the day's backup is there: an auto taken at or after today's 0:00 in the site's zone,
     * one ahead of now too while within CLOCK_AHEAD_MS (one taken after a clock ahead follows it, past
     * midnight even, newIdAt: the day's all the same; the review of #252). One more ahead is a wrong
     * clock's, not the day's.
     */
    private function hasToday(): bool
    {
        $now = ($this->now)();
        $midnight = (new \DateTimeImmutable('@' . intdiv($now, 1000)))->setTimezone($this->zone)->setTime(0, 0)->getTimestamp() * 1000;
        foreach ($this->list() as $b) {
            // (One whose database was never all copied, a try cut off, is not the day's: taken again.)
            if ($b['kind'] === 'auto' && !isset($b['broken']) && $b['at'] >= $midnight && $b['at'] <= $now + self::CLOCK_AHEAD_MS) {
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

    /**
     * A new backup's id and its time (operations.md §3.2.1): never before the newest one there (of any
     * kind, finished or not), so that one taken after the wall clock was set back (a time service
     * correcting it) is still listed first, never the one let go as the oldest, and its id sorts
     * after those of its kind. The clock is followed again where the newest is more than CLOCK_AHEAD_MS ahead of
     * it (that clock was wrong, not this one). In its second, the number after the highest there
     * (the order is the time's, which only goes up); past the ninth, the start of the next second,
     * so that none is refused for want of a name.
     *
     * @return array{0: string, 1: int} [id, at]
     */
    private function newIdAt(string $kind): array
    {
        $at = ($this->now)();
        $newest = null;
        foreach ($this->list() as $b) {
            $newest = max($newest ?? $b['at'], $b['at']);
        }
        if ($newest !== null && $newest >= $at && $newest - $at <= self::CLOCK_AHEAD_MS) {
            $at = $newest + 1;
        }
        for (;;) {
            $base = gmdate('Ymd-His', intdiv($at, 1000)) . '-' . $kind;
            $taken = 0;
            foreach (is_dir($this->dir()) ? (scandir($this->dir()) ?: []) : [] as $name) {
                if (preg_match('/^' . preg_quote($base, '/') . '(?:-([2-9]))?(?:' . preg_quote(self::PARTIAL, '/') . ')?$/D', $name, $m) === 1) {
                    $taken = max($taken, (int) ($m[1] ?? 1));
                }
            }
            if ($taken < 9) {
                return [$base . ($taken === 0 ? '' : '-' . ($taken + 1)), $at];
            }
            // The second's nine used: the start of the next.
            $at = (intdiv($at, 1000) + 1) * 1000;
        }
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
