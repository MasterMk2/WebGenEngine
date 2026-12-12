<?php
// The security status of a site run on its own (docs/design/security-status.md, requirements R6):
// cron, the backups, the second step of signing in, PHP's version, HTTPS, the site's folder and its
// scripts, the editor's and the site's origins, and WebGenEngine's own files (Integrity.php), each
// with a level (alert, notice, ok) and the facts; the screen (security-core.mjs) words them.
// Settings are shown, never changed here (R6: what lowers safety is not on the usual screens).
// Standalone answers its ways for admins; moving files aside asks the admin to confirm who they are.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Security
{
    /**
     * PHP's branches and the last days of their active support and of their security fixes, as
     * php.net's "Supported Versions" had them when this was written (PHP_AS_OF). Never fetched.
     */
    public const PHP_SUPPORT = [
        '8.1' => ['2023-11-25', '2025-12-31'],
        '8.2' => ['2024-12-31', '2026-12-31'],
        '8.3' => ['2025-12-31', '2027-12-31'],
        '8.4' => ['2026-12-31', '2028-12-31'],
        '8.5' => ['2027-12-31', '2029-12-31'],
    ];
    public const PHP_AS_OF = '2026-12';
    /** A version is said to be ending this many days before its security fixes end. */
    public const ENDING_DAYS = 180;
    /** The newest backup is old after this, while cron takes one a day. */
    public const BACKUP_OLD_MS = 2 * 86_400_000;
    /** The mark on the other screens uses a check this young, else checks again. */
    public const SUMMARY_FRESH_MS = 3_600_000;
    /** Cron checks the files once in this long. */
    public const CRON_EVERY_MS = 86_400_000;
    /** Findings and names listed in an answer, at most. */
    public const SHOW_FINDINGS = 50;
    public const SHOW_NAMES = 5;

    private const STATUS = ['no-list' => 404, 'no-finding' => 404, 'no-quarantine' => 404, 'link' => 409, 'occupied' => 409, 'no-folder' => 409, 'changed' => 409, 'busy' => 409, 'unreadable' => 409, 'stale' => 409, 'not-shown' => 409, 'move-failed' => 500, 'save-failed' => 500];
    /** A cron run that has not finished after this long was stopped on its way (a run takes seconds). */
    public const RUN_STOPPED_MS = 10 * 60_000;

    /** @var \Closure(): int */
    private \Closure $now;

    /**
     * @param array{secondFactorRequired?: bool, editorOrigins?: list<string>, siteUrl?: ?string, sameOriginScripts?: bool, sameOriginPasskeys?: bool,
     *              siteDir?: string, siteHtaccess?: bool|string, siteSkip?: list<string>, passphraseFile?: ?string,
     *              phpVersion?: string, documentRoot?: ?string, home?: ?string, data?: ?string, updates?: ?\Closure, mysql?: bool} $setup
     *              (updates: the updates' item, Updates::item; null or none: no item. mysql: the data is on
     *              MySQL or MariaDB, for the item "database")
     */
    public function __construct(
        private readonly Accounts $accounts,
        private readonly Cron $cron,
        private readonly Backups $backups,
        /** WebGenEngine's own files; null where there is no WebGenEngine folder (php -S) */
        private readonly ?Integrity $integrity,
        private readonly array $setup = [],
        ?\Closure $now = null,
        /** The database, for the cron runs that never finished; null does not look */
        private readonly ?\PDO $db = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * GET /api/security (and its summary), POST …/quarantine and …/quarantine/{id}/restore, and POST
     * …/htaccess/accept (the lines outside a .htaccess's block taken as the admin saw them, §4.8).
     * $actor is who asks, for the record of what was moved or accepted.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $target, string $body, string $actor): array
    {
        if ($method === 'GET' && $target === '/api/security') {
            return [200, ['ok' => true] + $this->report()];
        }
        if ($method === 'GET' && $target === '/api/security/summary') {
            return [200, ['ok' => true] + $this->summary()];
        }
        if ($method !== 'POST' || $this->integrity === null || !$this->integrity->hasList()) {
            return [404, ['ok' => false, 'reason' => $method === 'POST' ? 'no-list' : 'not-found']];
        }
        try {
            if ($target === '/api/security/htaccess/accept') {
                // The hashes of what the screen showed and of what it was compared with, never the
                // lines: the server reads them again, and takes only a change shown whole (§4.8).
                $in = json_decode($body, true);
                $scope = is_array($in) ? ($in['scope'] ?? null) : null;
                $sha = is_array($in) ? ($in['sha256'] ?? null) : null;
                $base = is_array($in) ? ($in['base'] ?? null) : null;
                if (!in_array($scope, ['public', 'site', 'site-configs', 'above'], true) || !is_string($sha) || preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1 || !is_string($base) || preg_match('/^(?:[0-9a-f]{64})?$/D', $base) !== 1) {
                    return [400, ['ok' => false, 'reason' => 'bad-request']];
                }
                $done = $this->integrity->acceptOutside($scope, $sha, $base, $actor);
                return [$done['ok'] ? 200 : (self::STATUS[$done['reason']] ?? 409), $done];
            }
            if ($target === '/api/security/quarantine') {
                $id = json_decode($body, true)['id'] ?? null;
                if (!is_string($id) || preg_match('/^' . Integrity::ID . '$/D', $id) !== 1) {
                    return [400, ['ok' => false, 'reason' => 'bad-request']];
                }
                $done = $this->integrity->quarantine($id, $actor);
            } elseif (preg_match('#^/api/security/quarantine/(' . Integrity::ID . ')/restore$#D', $target, $m) === 1) {
                $done = $this->integrity->restore($m[1], $actor);
            } else {
                return [404, ['ok' => false, 'reason' => 'not-found']];
            }
            if (!$done['ok']) {
                return [self::STATUS[$done['reason']] ?? 409, $done];
            }
            $done['files'] = $this->filesItem($done['files']) + ['quarantined' => $this->integrity->quarantined()];
            return [200, $done];
        } catch (\Throwable $e) {
            error_log('wge: security: ' . $e->getMessage());
            return [500, ['ok' => false, 'reason' => 'move-failed']];
        }
    }

    /**
     * Every item, the files checked now, the files moved aside, and the addresses the screen fetches
     * to see that WebGenEngine's own are refused.
     *
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $items = $this->items(fn (): ?array => $this->integrity?->check('screen'));
        foreach ($items as &$item) {
            if ($item['id'] === 'files' && $item['state'] === 'checked' && $this->integrity !== null) {
                $item['quarantined'] = self::guarded(fn (): array => $this->integrity->quarantined(), []);
            }
        }
        unset($item);
        return ['now' => ($this->now)(), 'items' => $items, 'probes' => self::guarded(fn (): array => $this->probes(), [])];
    }

    /**
     * How many items need something done (alerts) and how many to look at (notices): for the mark
     * on the other screens. The files from a check of the last hour, else a new one.
     *
     * @return array{alerts: int, notices: int}
     */
    public function summary(): array
    {
        $items = $this->items(fn (): ?array => $this->integrity?->recent(self::SUMMARY_FRESH_MS, 'summary'));
        $levels = array_count_values(array_column($items, 'level'));
        return ['alerts' => $levels['alert'] ?? 0, 'notices' => $levels['notice'] ?? 0];
    }

    /**
     * Cron's part (operations.md §1): the files checked once a day; how many findings, for cron's
     * record. Nothing where there is nothing to check with (no list, never one). It never throws: what
     * went wrong is in the record (never in its errors, which cron would print every five minutes), and
     * the run's other work (the backup, the notices) is kept.
     *
     * @return array<string, mixed>
     */
    public function cronStep(): array
    {
        try {
            if ($this->integrity === null || $this->integrity->checkedWithin(self::CRON_EVERY_MS)) {
                return [];
            }
            $checked = $this->integrity->check('cron');
            return $checked['state'] === 'none' ? [] : ['integrity' => ['findings' => count($checked['findings'])]];
        } catch (\Throwable $e) {
            // A database server's error by its number alone in cron's report (Db::errorShown: its words name the user and the host).
            return ['integrity' => ['error' => Db::errorShown($e)]];
        }
    }

    /**
     * The admins told by e-mail of what turned bad or good again (security-status.md §13,
     * Notices::securityAlarms). Cron's runs look each time (after the day's check and the updates);
     * opening the editor ($opening: GET /api/ping, whoever signed in) looks only while cron is not
     * running, since then cron cannot. It never throws: what stopped it is answered for cron's
     * record (never among its errors, which cron would print every five minutes; a database
     * server's error by its number alone, Db::errorShown), or, on opening, in the server's error log.
     *
     * @return array<string, mixed> for cron's record: what each topic told sent, or what stopped it; [] when nothing was told
     */
    public function tell(?Notices $notices, bool $opening = false): array
    {
        if ($notices === null) {
            return [];
        }
        try {
            if ($opening && $this->cron->status()['state'] === 'ok') {
                return [];
            }
            $told = $notices->securityAlarms($this->alarms());
            return $told === [] ? [] : ['securityNotices' => $told];
        } catch (\Throwable $e) {
            if ($opening) {
                error_log('wge: security notices: ' . Db::errorShown($e));
                return [];
            }
            return ['securityNotices' => ['error' => Db::errorShown($e)]];
        }
    }

    /**
     * What the admins are told of by e-mail when it changes (security-status.md §13), as the items
     * have it: cron stopped (stale, or a run stopped on its way), the files' last check with something
     * to do, WebGenEngine's update gone back, stuck or failed (an admin's own going back is not).
     * Only what is known: cron that never ran, no check yet, the updates off, not ready, or on their
     * way (applying, on trial, trying again, not checked for a week: a failure told of is not "solved"
     * while a new version is tried), and an item that cannot be made now are left out, and change
     * nothing. The files are never checked here: the last check's findings are counted (cron checks
     * once a day, the screen and the mark too). Quiet: the screen's own items log the same failures.
     *
     * @return array<string, array<string, mixed>> by topic: "bad", and the facts a notice says
     */
    public function alarms(): array
    {
        $alarms = [];
        $cron = self::known(fn (): array => $this->cronItem());
        if (is_array($cron) && $cron['state'] !== 'never') {
            $alarms['cron'] = ['bad' => $cron['level'] === 'alert', 'state' => $cron['state'], 'lastRun' => $cron['lastRun'], 'stopped' => $cron['stopped'] ?? 0];
        }
        $last = $this->integrity === null ? null : self::known(fn (): ?array => $this->integrity->latest());
        $files = is_array($last) ? self::known(fn (): array => $this->filesItem(['state' => 'checked'] + $last)) : null;
        if (is_array($files) && $files['state'] === 'checked') {
            $alarms['files'] = ['bad' => $files['level'] === 'alert', 'total' => $files['total']];
        }
        $updates = $this->setup['updates'] ?? null;
        $item = $updates instanceof \Closure ? self::known($updates) : null;
        if (is_array($item) && !in_array($item['state'], ['off', 'not-ready', 'applying', 'trial', 'retrying', 'stale'], true)) {
            $bad = in_array($item['state'], ['rolled-back', 'stuck'], true) || ($item['state'] === 'failed' && ($item['reason'] ?? null) !== 'reverted');
            $alarms['updates'] = ['bad' => $bad, 'state' => $item['state'], 'version' => $item['version'], 'latest' => $item['latest']];
        }
        return $alarms;
    }

    /** $make's value, or null when it throws (not known now; nothing logged). */
    private static function known(\Closure $make): mixed
    {
        try {
            return $make();
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------ the items

    /**
     * Every item; one that cannot be made is an alert that says so (state "error"), never the whole
     * answer's failure: a check that stops must not leave the screen and the mark silent.
     *
     * @param \Closure(): ?array $files the files checked, as Integrity gives them (null: none here)
     * @return list<array<string, mixed>>
     */
    private function items(\Closure $files): array
    {
        $now = ($this->now)();
        $items = [];
        // The database (mysql.md §3.7): only where the site's data is on MySQL or MariaDB.
        if (($this->setup['mysql'] ?? false) === true) {
            $items[] = self::guarded(fn (): array => $this->databaseItem(), ['id' => 'database', 'level' => 'alert', 'state' => 'error']);
        }
        foreach ([
            'cron' => fn (): array => $this->cronItem(),
            'backups' => fn (): array => $this->backupsItem(),
            'second-factor' => fn (): array => $this->secondFactorItem(),
            'php' => fn (): array => self::phpItem((string) ($this->setup['phpVersion'] ?? PHP_VERSION), $now),
            'https' => fn (): array => $this->httpsItem(),
            'site-scripts' => fn (): array => $this->siteItem(),
            'same-origin' => fn (): array => $this->sameOriginItem(),
        ] as $id => $make) {
            $items[] = self::guarded($make, ['id' => $id, 'level' => 'alert', 'state' => 'error']);
        }
        // WebGenEngine's own updates (updates.md §8): where the updater is (a rental server's kit).
        if (($this->setup['updates'] ?? null) instanceof \Closure) {
            $items[] = self::guarded($this->setup['updates'], ['id' => 'updates', 'level' => 'alert', 'state' => 'error']);
        }
        $passphrase = $this->setup['passphraseFile'] ?? null;
        if (is_string($passphrase) && is_file($passphrase) && self::guarded(fn (): bool => $this->accounts->hasUsers(), true)) {
            // Made the first admin, and the file could not be taken away: it says nothing now, but
            // it should not be left where it was.
            $items[] = ['id' => 'passphrase', 'level' => 'alert'];
        }
        $items[] = self::guarded(function () use ($files): array {
            $checked = $files();
            return $checked === null ? ['id' => 'files', 'level' => 'notice', 'state' => 'none'] : $this->filesItem($checked);
        }, ['id' => 'files', 'level' => 'alert', 'state' => 'error']);
        return $items;
    }

    /** $make's value, or $instead when it throws (the reason goes to the server's error log). */
    private static function guarded(\Closure $make, mixed $instead): mixed
    {
        try {
            return $make();
        } catch (\Throwable $e) {
            error_log('wge: security: ' . $e->getMessage());
            return $instead;
        }
    }

    /**
     * MySQL or MariaDB (mysql.md §3.7): whether it answers now, and the times it could not be reached
     * as the entry noted them in the data folder (MysqlOutage), for a week after the last; while it
     * was not, nothing answered, this screen neither. The server's error number alone, never its words.
     */
    private function databaseItem(): array
    {
        $now = ($this->now)();
        try {
            $this->db?->query('SELECT 1');
        } catch (\Throwable $e) {
            return ['id' => 'database', 'level' => 'alert', 'state' => 'unreachable', 'code' => MysqlOutage::code($e), 'now' => $now];
        }
        $noted = MysqlOutage::read((string) ($this->setup['data'] ?? ''), $now);
        if ($noted !== null && $now - $noted['last'] < MysqlOutage::SHOWN_MS) {
            return ['id' => 'database', 'level' => 'notice', 'state' => 'was-unreachable', 'last' => $noted['last'], 'count' => $noted['count'], 'code' => $noted['code'], 'now' => $now];
        }
        return ['id' => 'database', 'level' => 'ok', 'state' => 'ok'];
    }

    // A run that started long enough ago and never finished was stopped on its way (killed for memory or
    // time): told of even while later runs start on time, since each may stop the same way.
    private function cronItem(): array
    {
        $status = $this->cron->status();
        $stopped = $this->stoppedRuns((int) $status['now']);
        $state = $status['state'] === 'ok' && $stopped > 0 ? 'stopping' : $status['state'];
        return ['id' => 'cron', 'level' => $state === 'ok' ? 'ok' : 'alert', 'state' => $state, 'lastRun' => $status['lastRun']['at'] ?? null, 'now' => $status['now']] + ($stopped > 0 ? ['stopped' => $stopped] : []);
    }

    /** Cron's runs of the last day that started over RUN_STOPPED_MS ago and never finished. */
    private function stoppedRuns(int $now): int
    {
        if ($this->db === null) {
            return 0;
        }
        $q = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([Cron::TABLE]);
        if ($q->fetchColumn() === false) {
            return 0;
        }
        $q = $this->db->prepare('SELECT COUNT(*) FROM ' . Cron::TABLE . ' WHERE finished_at IS NULL AND started_at BETWEEN ? AND ?');
        $q->execute([$now - 86_400_000, $now - self::RUN_STOPPED_MS]);
        return (int) $q->fetchColumn();
    }

    private function backupsItem(): array
    {
        $latest = null;
        foreach ($this->backups->list() as $b) {
            if ($b['complete']) {
                $latest = ['at' => $b['at'], 'local' => $b['local']];
                break;
            }
        }
        $daily = $this->backups->dailyOn();
        $state = match (true) {
            !$daily => 'off',
            $latest === null => 'none',
            ($this->now)() - $latest['at'] > self::BACKUP_OLD_MS => 'old',
            default => 'ok',
        };
        return ['id' => 'backups', 'level' => match ($state) { 'ok' => 'ok', 'off' => 'notice', default => 'alert' }, 'state' => $state, 'latest' => $latest];
    }

    // Those who sign in with a password alone. Where the second step is required they are asked to
    // set it up when they next sign in, but until then whoever knows the password may (§10.9).
    // Counted by the gate's own test (Passkeys::needsMoreThanPassword): a passkey is had only on top
    // of the second step, and refused at signing in without it, so whoever has one is never counted
    // here, and whoever lost the second step lost the passkeys with it (passkey.md §6).
    private function secondFactorItem(): array
    {
        $without = [];
        foreach ($this->accounts->users() as $user) {
            if (!$user['disabled'] && !Passkeys::needsMoreThanPassword($this->accounts, $user['name'])) {
                $without[] = $user['name'];
            }
        }
        $required = (bool) ($this->setup['secondFactorRequired'] ?? true);
        return [
            'id' => 'second-factor',
            'level' => $required && $without === [] ? 'ok' : 'notice',
            'required' => $required,
            'without' => array_slice($without, 0, self::SHOW_NAMES),
            'withoutCount' => count($without),
        ];
    }

    /** PHP's version against the table: active, security (fixes only), ending, ended, or newer than the table. */
    public static function phpItem(string $version, int $now): array
    {
        $parts = explode('.', $version);
        $branch = (int) ($parts[0] ?? 0) . '.' . (int) ($parts[1] ?? 0);
        $today = gmdate('Y-m-d', intdiv($now, 1000));
        $item = ['id' => 'php', 'version' => $version, 'branch' => $branch, 'asOf' => self::PHP_AS_OF];
        if (isset(self::PHP_SUPPORT[$branch])) {
            [$active, $security] = self::PHP_SUPPORT[$branch];
            $left = intdiv((int) strtotime($security . 'T23:59:59Z') * 1000 - $now, 86_400_000);
            $state = match (true) {
                $today > $security => 'ended',
                $left < self::ENDING_DAYS => 'ending',
                $today > $active => 'security',
                default => 'active',
            };
            $item += ['activeUntil' => $active, 'securityUntil' => $security];
        } else {
            $state = version_compare($branch, (string) array_key_last(self::PHP_SUPPORT), '>') ? 'newer' : 'ended';
        }
        return $item + ['state' => $state, 'level' => match ($state) { 'ended' => 'alert', 'ending' => 'notice', default => 'ok' }];
    }

    // From the settings, not from $_SERVER: a proxy in front may end HTTPS and pass plain HTTP on.
    private function httpsItem(): array
    {
        $editor = null;
        foreach ($this->setup['editorOrigins'] ?? [] as $origin) {
            $editor = str_starts_with($origin, 'https://') ? ($editor ?? 'https') : 'local';
        }
        $url = $this->setup['siteUrl'] ?? null;
        $origin = is_string($url) ? Standalone::originOf($url) : null;
        $site = match (true) {
            $origin === null => 'none',
            str_starts_with($origin, 'https://') => 'https',
            preg_match('#^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::\d+)?$#D', $origin) === 1 => 'local',
            default => 'http',
        };
        return ['id' => 'https', 'level' => $site === 'http' ? 'alert' : 'ok', 'editor' => $editor, 'site' => $site];
    }

    /**
     * The site's folder (siteState()). Its block gone where it was once (the check of the files keeps
     * that), it was taken away: an alert ("removed"), never the site's own scripts that kept it out
     * ("skipped", a notice), and the next publish writes it again (§4.8, the review of 2026-12-11). The
     * lines outside the block are compared by the check of the files, cron's too.
     */
    private function siteItem(): array
    {
        $mode = $this->setup['siteHtaccess'] ?? 'auto';
        $redirects = $this->setup['redirectLines'] ?? null;
        $item = self::siteState((string) ($this->setup['siteDir'] ?? ''), $mode, $this->setup['siteSkip'] ?? [], $redirects instanceof \Closure ? $redirects : null);
        if ($mode !== false && in_array($item['state'], ['skipped', 'missing'], true) && $this->siteHadBlock()) {
            $item['level'] = 'alert';
            $item['state'] = 'removed';
        }
        return $item;
    }

    /**
     * Whether the site's folder had WebGenEngine's block once (Integrity::hadBlock()): a publish then
     * writes it again whatever scripts are there (Htaccess::ensureSite()'s $hadBlock).
     */
    public function siteHadBlock(): bool
    {
        return self::guarded(fn (): bool => $this->integrity?->hadBlock('site') ?? false, false);
    }

    /**
     * What Htaccess::ensureSite() did in the site's folder: the block written there (or there already)
     * is kept at once as seen (Integrity::noteBlock()), never only at the next check.
     *
     * @param array{state: string} $written
     */
    public function siteBlockWritten(array $written): void
    {
        if (in_array($written['state'] ?? null, ['written', 'kept'], true)) {
            self::guarded(function (): bool {
                $this->integrity?->noteBlock('site');
                return true;
            }, false);
        }
    }

    /**
     * The site's folder runs no script while WebGenEngine's block is in its .htaccess (standalone.md
     * §8.2), nothing outside the block hands a file of any name to PHP, and the block is not inside a
     * section that may not hold (Integrity::outsideProblems; the site's redirects are its own). Read
     * only, and only so far: the block is written when something is published.
     *
     * $redirects gives the old addresses' 301 lines as the database has them (Api::redirectLines,
     * redirects.md §4): each line in the block must be one of them (else the block is changed). Asked
     * only when the block has any. Without it, the lines are only read back.
     *
     * @param list<string> $skip
     * @param (\Closure(): list<array{0: string, 1: string}>)|null $redirects
     */
    public static function siteState(string $dir, bool|string $mode, array $skip, ?\Closure $redirects = null): array
    {
        $item = ['id' => 'site-scripts', 'mode' => $mode === true ? 'always' : ($mode === false ? 'never' : 'auto')];
        if ($mode === false) {
            return $item + ['level' => 'alert', 'state' => 'off'];
        }
        if ($dir === '' || !is_dir($dir)) {
            return $item + ['level' => 'ok', 'state' => 'no-folder'];
        }
        $file = $dir . '/.htaccess';
        $there = file_exists($file) || is_link($file);
        $text = $there ? Integrity::readText($file) : '';
        if ($text === null) {
            // Not a plain file, not readable, or bigger than a .htaccess of WebGenEngine's ever is.
            return $item + ['level' => 'alert', 'state' => 'changed'];
        }
        $block = Integrity::block($text);
        if ($block !== null) {
            if (!self::siteBlockIsOurs($block, $redirects)) {
                return $item + ['level' => 'alert', 'state' => 'changed'];
            }
            $outside = Integrity::outsideProblems($text, false);
            return $item + ($outside === [] ? ['level' => 'ok', 'state' => 'ok'] : ['level' => 'alert', 'state' => 'outside', 'detail' => $outside]);
        }
        // The mark, but not alone on its line (a directive before it, which Apache runs) or without
        // its end: a block of WebGenEngine's was here and was changed, whatever scripts are there now.
        // The next publish writes it again (Htaccess::ensureSite).
        if (str_contains($text, Htaccess::BEGIN)) {
            return $item + ['level' => 'alert', 'state' => 'changed'];
        }
        $scripts = $mode === true ? [] : Htaccess::scriptsIn($dir, $skip);
        if ($scripts === []) {
            return $item + ['level' => 'alert', 'state' => 'missing'];
        }
        // The names as letters (a name need not be UTF-8: the answer must still be one).
        return $item + ['level' => 'notice', 'state' => 'skipped', 'scripts' => array_map(Integrity::shown(...), $scripts ?? []), 'many' => $scripts === null];
    }

    /**
     * Whether the site's block is the one WebGenEngine writes, with or without its page for addresses
     * not found, or the one it wrote before nosniff (2026-12-10), which the next publish writes again
     * (standalone.md §8.2): its scripts are refused all the same. With the old addresses it sends on
     * (redirects.md §4), read back and written again: a line not as WebGenEngine writes it (another
     * site's address, a pattern of its own) makes the block another. And with $redirects (the
     * database's), each of those lines must be one the database has: a line of the same form added by
     * whoever can write the .htaccess makes the block another too. A line the database has that the
     * block lacks (added since the block was last written, as an import may) is not a change; the
     * next publish writes it.
     */
    private static function siteBlockIsOurs(string $block, ?\Closure $redirects = null): bool
    {
        $notFound = preg_match('/^ErrorDocument 404 (\S+)$/m', $block, $m) === 1 ? $m[1] : null;
        $lines = Htaccess::redirectsIn($block);
        try {
            $ours = (string) Integrity::block(Htaccess::site($notFound, $lines));
        } catch (\InvalidArgumentException) {
            return false;
        }
        if ($block !== $ours && $block !== str_replace(Htaccess::SITE_NOSNIFF, '', $ours)) {
            return false;
        }
        if ($redirects === null || $lines === []) {
            return true;
        }
        $known = [];
        foreach ($redirects() as $r) {
            $known[$r[0] . "\0" . $r[1]] = true;
        }
        foreach ($lines as [$from, $to]) {
            if (!isset($known[$from . "\0" . $to])) {
                return false;
            }
        }
        return true;
    }

    // The editor and the site apart (the advised way), or on one origin; there, whether the operator let
    // other plugins' scripts, Google Analytics and Google Tag Manager run anyway (standalone.md §8.3), and whether they let
    // people sign in with passkeys anyway ("passkeys", only then: passkey.md §2.4; a site whose address
    // is not given counts as on one origin, as the entry counts it).
    private function sameOriginItem(): array
    {
        $url = $this->setup['siteUrl'] ?? null;
        $state = match (true) {
            !is_string($url) || Standalone::originOf($url) === null => 'no-site',
            Standalone::siteApart($url, $this->setup['editorOrigins'] ?? []) => 'apart',
            (bool) ($this->setup['sameOriginScripts'] ?? false) => 'allowed',
            default => 'same',
        };
        $passkeys = $state !== 'apart' && (bool) ($this->setup['sameOriginPasskeys'] ?? false);
        return ['id' => 'same-origin', 'level' => $state === 'allowed' || $passkeys ? 'notice' : 'ok', 'state' => $state] + ($passkeys ? ['passkeys' => true] : []);
    }

    /** The files' item from a check: its level, the findings (the first SHOW_FINDINGS), and when. */
    private function filesItem(array $checked): array
    {
        if (($checked['state'] ?? null) !== 'checked') {
            return ['id' => 'files', 'level' => 'notice', 'state' => 'none'];
        }
        // Only a file that is neither a script, a setting nor served, a public folder not known, and
        // folders above that PHP may not look at (open_basedir: nothing is known there, either way),
        // are to look at; the rest needs doing (a place not looked through to its end included: what
        // is not seen may be anything).
        $alert = false;
        $notice = false;
        foreach ($checked['findings'] as $f) {
            if ($f['kind'] === 'unchecked' || $f['kind'] === 'above-unseen' || ($f['kind'] === 'unknown' && ($f['what'] ?? '') === 'other')) {
                $notice = true;
            } else {
                $alert = true;
            }
        }
        // Those that need something done first, then by place and path.
        $findings = $checked['findings'];
        usort($findings, static fn (array $a, array $b): int => [self::rank($a), $a['scope'], $a['path']] <=> [self::rank($b), $b['scope'], $b['path']]);
        return [
            'id' => 'files',
            'level' => $alert ? 'alert' : ($notice ? 'notice' : 'ok'),
            'state' => 'checked',
            'checkedAt' => $checked['at'],
            'made' => $checked['made'],
            'known' => $checked['known'],
            'findings' => array_slice($findings, 0, self::SHOW_FINDINGS),
            'total' => count($findings),
        ];
    }

    private static function rank(array $f): int
    {
        return match ($f['kind']) {
            'list-missing', 'list-broken' => 0,
            'changed', 'missing', 'link', 'settings', 'outside', 'outside-changed', 'outside-unchecked', 'configs-changed', 'above-changed', 'site-missing', 'special', 'unreadable', 'incomplete' => 1,
            'unknown' => ($f['what'] ?? '') === 'other' ? 3 : 2,
            default => 4,
        };
    }

    /**
     * Addresses (paths on this host) of WebGenEngine's own files when they are in the public folder
     * (DOCUMENT_ROOT), for the screen to fetch and find refused (requirements R7, standalone.md §8.4).
     * probe.txt only when the setup made it: nothing is written here.
     *
     * @return list<string>
     */
    private function probes(): array
    {
        $root = realpath((string) ($this->setup['documentRoot'] ?? ''));
        $home = $this->setup['home'] ?? null;
        if ($root === false || $root === '' || !is_string($home)) {
            return [];
        }
        $files = [$home . '/settings.php', $home . '/packages/server/Accounts.php', $home . '/' . Integrity::LIST_FILE];
        if (is_string($this->setup['data'] ?? null)) {
            array_unshift($files, $this->setup['data'] . '/probe.txt');
        }
        $out = [];
        foreach ($files as $file) {
            $real = realpath($file);
            if ($real !== false && is_file($real) && str_starts_with($real, rtrim($root, '/') . '/')) {
                // An address the browser can ask for: a folder whose name is not UTF-8 gives none.
                $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen(rtrim($root, '/'))));
                if (mb_check_encoding($path, 'UTF-8')) {
                    $out[] = $path;
                }
            }
        }
        return $out;
    }
}
