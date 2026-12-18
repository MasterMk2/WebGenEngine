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
    /**
     * The summary's check, once its answer is out (§4.5.1, #385), ends unfinished past this long: under
     * PHP's own 30 seconds (max_execution_time's default, counted from the request's start) where the
     * server does not let set_time_limit() give the time after the answer, and far under cron's
     * (CHECK_LIMIT_MS). A check is seconds (20,000 entries and WebGenEngine's few hundred files).
     */
    public const SUMMARY_LIMIT_MS = 20_000;
    /** Cron checks the files once in this long. */
    public const CRON_EVERY_MS = 86_400_000;
    /** While checks begun are not completed, cron tries again once in this long (§13.1). */
    public const CHECK_RETRY_MS = 3_600_000;
    /**
     * Cron's check ends unfinished past this long (§13.1; the review of #271, information 1): PHP from
     * the command line has no time limit, and a check that never ended held cron's lock, so that every
     * run after it did nothing. Under the five minutes between runs, so that the next one runs.
     */
    public const CHECK_LIMIT_MS = 180_000;
    /**
     * The look that the published site's folder refuses scripts (§3.2): how long its two files may
     * stay before the next report or cron's step takes them away (the screen takes them away at once),
     * the note of their name in the data folder, and the picture (a GIF of one dot) both answer.
     */
    public const SITE_PROBE_MS = 120_000;
    private const SITE_PROBE = 'site-probe.json';
    private const SITE_PROBE_LOCK = 'site-probe.lock';
    /** How far ahead of now the note's time may be and still be waited for (the clock set back since). */
    private const SITE_PROBE_AHEAD_MS = 300_000;
    private const DOT_GIF = 'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==';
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
        /** How long cron's check may take (CHECK_LIMIT_MS; shorter in the tests) */
        private readonly int $checkLimitMs = self::CHECK_LIMIT_MS,
        /**
         * What waits for the answer to be out (the entry's, mail.md §22.3): the summary's check goes
         * there (§4.5.1). Null: the summary checks before it answers, as before (the tests, the command line).
         */
        private readonly ?Outbox $outbox = null,
        /** How long the summary's check after the answer may take (SUMMARY_LIMIT_MS; shorter in the tests) */
        private readonly int $summaryLimitMs = self::SUMMARY_LIMIT_MS,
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
        // The look that the published site refuses scripts (§3.2): its two files put in the site's
        // folder, then taken away once the screen has looked.
        if ($method === 'POST' && $target === '/api/security/site-probe') {
            return $this->siteProbe();
        }
        if ($method === 'POST' && $target === '/api/security/site-probe/done') {
            // Whether the script ran (the mark it leaves, whatever it answered), then all taken away.
            return $this->probeLocked(function (): array {
                $ran = $this->siteProbeRan();
                return [200, ['ok' => true, 'ran' => $ran, 'removed' => $this->sweepSiteProbe(true)]];
            });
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
        // A look at the site's scripts left behind (the screen closed before it ended), first: never
        // found by the files' check below as a script of someone else's.
        self::guarded(fn (): array => ['removed' => $this->probeLocked(fn (): int => $this->sweepSiteProbe(false))], []);
        $items = $this->items(fn (): ?array => $this->integrity?->check('screen'));
        foreach ($items as &$item) {
            if ($item['id'] === 'files' && $item['state'] === 'checked' && $this->integrity !== null) {
                $item['quarantined'] = self::guarded(fn (): array => $this->integrity->quarantined(), []);
            }
        }
        unset($item);
        return ['now' => ($this->now)(), 'items' => $items, 'probes' => self::guarded(fn (): array => $this->probes(), []), 'siteProbe' => $this->siteProbeOpen()];
    }

    /**
     * How many items need something done (alerts) and how many to look at (notices): for the mark
     * on the other screens. The files from a check of the last hour, else a new one.
     * With the entry's outbox (§4.5.1, #385): never checked before the answer. The files as the last
     * check kept them for the list there now (however old), and a new check once the answer is out
     * when that one is older than the hour (or there is none, or it is another list's), with a time
     * limit, not while another is under way or tried within the hour. With none for the list there now,
     * the files are not counted, and "checking" says so (never "nothing to do"). Checks begun after the
     * last one kept, the first of them RUN_STOPPED_MS ago and none ended, are the files' item that
     * could not be made (an alert), as a check that stopped in the request was; not while cron's own
     * check completes each day and only the summary's did not end (cronCompletes). Without a list, or one
     * that cannot be read, as before (nothing long: the check ends before it looks at a file).
     *
     * @return array{alerts: int, notices: int, checking?: true}
     */
    public function summary(): array
    {
        $checking = false;
        $items = $this->items(function () use (&$checking): ?array {
            // No list, or one that cannot be read: as before (the check ends before it looks at a file).
            return $this->outbox === null || $this->integrity === null || !$this->integrity->listReadable()
                ? $this->integrity?->recent(self::SUMMARY_FRESH_MS, 'summary')
                : $this->summaryFiles($checking);
        });
        $levels = array_count_values(array_column($items, 'level'));
        return ['alerts' => $levels['alert'] ?? 0, 'notices' => $levels['notice'] ?? 0] + ($checking ? ['checking' => true] : []);
    }

    /**
     * The summary's files with the outbox (summary()): the last check kept for the list there now, a
     * check that stopped ("stopped"), or none yet ("checking", $checking set); a check left for after
     * the answer when the one kept is not of the hour.
     *
     * @return array<string, mixed>
     */
    private function summaryFiles(bool &$checking): array
    {
        $now = ($this->now)();
        $latest = $this->integrity->latestForList();
        if (!self::fresh($latest, $now) && !$this->checkAfter()) {
            // Its try could not be marked (the data folder not writable, the disk or the quota full): nor
            // could the check's result be kept, and the one kept would be answered hour after hour. Checked
            // in the request, as before: what it finds is counted, and the result not kept is said (the
            // review of #385/#386, high 1).
            return $this->integrity->recent(self::SUMMARY_FRESH_MS, 'summary');
        }
        // Counted from the first try not ended (since): a try again an hour on does not bring the old result back for ten minutes.
        $tries = $this->integrity->tries();
        $since = $tries['since'] ?? null;
        if (is_int($since) && $since <= $now + Integrity::FAILING_AHEAD_MS && $now - $since >= self::RUN_STOPPED_MS && ($latest === null || $since >= $latest['at'])
            && !$this->cronCompletes($latest, $tries, $now)) {
            return ['state' => 'stopped'];
        }
        if ($latest === null) {
            $checking = true;
            return ['state' => 'checking'];
        }
        return ['state' => 'checked'] + $latest;
    }

    /**
     * Whether cron's own daily check stands for the summary's that did not end (§4.5.1): cron runs, the
     * check kept is one completed within its day (and the hour it may wait to try again), every try since
     * was the summary's ("other" null), and the last of them is known to have ended by its time limit alone,
     * having found nothing new ("late"; one just begun after such a one may be under way). A check that
     * takes longer than the summary's limit but ends within cron's would else turn the mark to an alert each
     * day, with nothing to do about it. Once cron stops, its check does not end, a day passes without one,
     * or the summary's ended any other way (killed; what it found not kept, the disk full: the second review
     * of #385/#386, middle 1), the mark is an alert as before.
     *
     * @param array{since: int, last: int, other: ?int, late: ?int} $tries
     */
    private function cronCompletes(?array $latest, array $tries, int $now): bool
    {
        return $latest !== null && $tries['other'] === null && $tries['late'] !== null
            && ($tries['late'] === $tries['last'] || ($tries['last'] <= $now && $now - $tries['last'] < self::RUN_STOPPED_MS)) && Integrity::completedAt($latest) === $latest['at']
            && $latest['at'] <= $now && $now - $latest['at'] < self::CRON_EVERY_MS + self::CHECK_RETRY_MS
            && $this->cron->status()['state'] === 'ok';
    }

    /** Whether a check kept is of the last hour (and not dated after now), as Integrity::recent takes it. */
    private static function fresh(?array $latest, int $now): bool
    {
        return $latest !== null && $latest['at'] <= $now && $now - $latest['at'] < self::SUMMARY_FRESH_MS;
    }

    /**
     * The summary's check, once the answer is out (§4.5.1): not while another check is under way or
     * was tried within the hour and did not end (the mark, Integrity::triedWithin). Its try is marked
     * now, before the answer: false when that cannot be written (then nothing is left for after). The
     * work checks only while the last try is still this one (none begun since: cron's, the screen's)
     * and the one kept not of the hour, under the summary's lock (one at a time across workers:
     * Integrity::summaryLocked), with its time limit (SUMMARY_LIMIT_MS: past it, what it found so far
     * is kept with what the one before found where it did not reach, unless it found nothing new, and
     * its try left marked, as cron's, §13.2). What stops it is said in the server's log.
     */
    private function checkAfter(): bool
    {
        if ($this->integrity->triedWithin(self::CHECK_RETRY_MS)) {
            return true;
        }
        $marked = $this->integrity->markTry('summary');
        if ($marked === null) {
            return false;
        }
        $integrity = $this->integrity;
        $this->outbox->add(function () use ($integrity, $marked): void {
            try {
                $integrity->summaryLocked(function () use ($integrity, $marked): void {
                    if (($integrity->tries()['last'] ?? null) !== $marked || self::fresh($integrity->latestForList(), ($this->now)())) {
                        return;
                    }
                    $integrity->check('summary', $this->summaryLimitMs);
                });
            } catch (\Throwable $e) {
                error_log('wge: security: ' . $e->getMessage());
            }
        }, (int) ceil($this->summaryLimitMs / 1000) + 10);
        return true;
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
        // A look at the site's scripts left behind (§3.2), taken away whatever else is done.
        self::guarded(fn (): array => ['removed' => $this->probeLocked(fn (): int => $this->sweepSiteProbe(false))], []);
        try {
            // While checks begun are not completed (§13.1), once an hour at most: a check that never
            // ends stops the run where it is, and the runs between leave the e-mail (tell, after this) its turn.
            // While cron's own last check stopped by its time limit (the screen says so until one of
            // cron's ends), cron owes one: a check of the screen's completed since does not put it off a
            // day, only its try marked does, an hour (the second review of #301, middle 1).
            if ($this->integrity === null) {
                return [];
            }
            $owed = is_int($this->integrity->latest()['cronUnfinished'] ?? null);
            if ((!$owed && $this->integrity->checkedWithin(self::CRON_EVERY_MS)) || $this->integrity->triedWithin(self::CHECK_RETRY_MS, others: true)) {
                return [];
            }
            // With a time limit: past it, the check ends with what it found so far kept (told of at once)
            // and its try left marked, and this run goes on (the e-mail, the updates); the next try is
            // an hour on, and two days without a check completed are told of (§13.1, §13.2).
            $checked = $this->integrity->check('cron', $this->checkLimitMs);
            return match ($checked['state']) {
                'none' => [],
                // Stopped by its time limit, what it found so far kept and told of (§13.2).
                'unfinished' => ['integrity' => ['unfinished' => $checked['reason'], 'findings' => count($checked['findings'] ?? [])]],
                default => ['integrity' => ['findings' => count($checked['findings'])]],
            };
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
        // The files' checks themselves (§13.1): once one was tried (a result kept, or a try marked).
        // A topic of its own, so that a change found while it is bad is told too.
        $tries = $this->integrity === null ? null : self::known(fn (): ?array => $this->integrity->tries());
        if (is_array($last) || is_array($tries)) {
            $alarms['checks'] = $this->checksAlarm($last, $tries, is_array($cron) ? $cron['state'] : null);
        }
        $updates = $this->setup['updates'] ?? null;
        $item = $updates instanceof \Closure ? self::known($updates) : null;
        if (is_array($item) && !in_array($item['state'], ['off', 'not-ready', 'applying', 'trial', 'retrying', 'stale'], true)) {
            $bad = in_array($item['state'], ['rolled-back', 'stuck'], true) || ($item['state'] === 'failed' && ($item['reason'] ?? null) !== 'reverted');
            $alarms['updates'] = ['bad' => $bad, 'state' => $item['state'], 'version' => $item['version'], 'latest' => $item['latest']];
        }
        return $alarms;
    }

    /**
     * The files' checks (security-status.md §13.1): bad when checks are tried (one begun
     * RUN_STOPPED_MS ago or more and not completed is marked: one begun later may be under way; or
     * cron runs, which checks once a day, before this) and none completed for Integrity::FAILING_MS:
     * counted from the last completed check, else from the first try marked. A time dated over
     * Integrity::FAILING_AHEAD_MS ahead is from a clock set back since: not taken (a check
     * "completed" days ahead must not hold the notice off).
     *
     * @param array<string, mixed>|null $last the last check kept (Integrity::latest)
     * @param array{since: int, last: int}|null $tries the checks begun and not completed (Integrity::tries)
     * @return array{bad: bool, lastChecked: ?int}
     */
    private function checksAlarm(?array $last, ?array $tries, ?string $cron): array
    {
        $now = ($this->now)();
        $taken = static fn (mixed $at): ?int => is_int($at) && $at <= $now + Integrity::FAILING_AHEAD_MS ? $at : null;
        $lastChecked = $taken(Integrity::completedAt($last));
        $from = $lastChecked ?? $taken($tries['since'] ?? null);
        $tried = ($tries !== null && $now - $tries['since'] >= self::RUN_STOPPED_MS) || in_array($cron, ['ok', 'stopping'], true);
        return ['bad' => $tried && $from !== null && $now - $from >= Integrity::FAILING_MS, 'lastChecked' => $lastChecked];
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
        // Settings in the data folder this version does not use (a later version's; updates.md §11): the
        // site is served without them. Only while there are some.
        $unused = self::unusedItem($this->setup['unused'] ?? []);
        if ($unused !== null) {
            $items[] = $unused;
        }
        $item = self::guarded(function () use ($files): array {
            $checked = $files();
            return match ($checked['state'] ?? null) {
                null => ['id' => 'files', 'level' => 'notice', 'state' => 'none'],
                // The summary's (§4.5.1): none kept for the list there now, one under way after the
                // answer; not counted, and never "ok".
                'checking' => ['id' => 'files', 'level' => 'checking', 'state' => 'checking'],
                // The summary's: a check begun after the last one kept never ended.
                'stopped' => ['id' => 'files', 'level' => 'alert', 'state' => 'error'],
                default => $this->filesItem($checked),
            };
        }, ['id' => 'files', 'level' => 'alert', 'state' => 'error']);
        if ($item['state'] === 'error' && $this->integrity !== null) {
            // When the files were last checked (§13.1): how long nothing has been seen. Not one dated
            // days ahead (a clock set back since), as the e-mail does not take it either.
            $at = self::known(fn (): ?int => Integrity::completedAt($this->integrity->latest()));
            if (is_int($at) && $at <= $now + Integrity::FAILING_AHEAD_MS) {
                $item['lastChecked'] = $at;
            }
        }
        $items[] = $item;
        return $items;
    }

    /** The names of an item's unused settings shown at most, by file, and each name's characters at most. */
    public const UNUSED_SHOWN = 10;
    public const UNUSED_NAME = 64;

    /**
     * The item of the settings this version does not use (SiteAdmin::open's "unused": theme.json's and
     * site.json's keys by file), or null when there are none. The names come from the files: each without
     * control characters and cut at UNUSED_NAME, UNUSED_SHOWN of them by file, with how many there are.
     *
     * @return array{id: string, level: string, files: list<array{file: string, names: list<string>, count: int}>}|null
     */
    public static function unusedItem(mixed $unused): ?array
    {
        $files = [];
        foreach (is_array($unused) ? $unused : [] as $file => $names) {
            if (!in_array($file, ['theme.json', 'site.json'], true) || !is_array($names) || $names === []) {
                continue;
            }
            $shown = [];
            foreach (array_slice(array_values($names), 0, self::UNUSED_SHOWN) as $name) {
                $clean = (string) preg_replace('/[\x00-\x1f\x7f]|\p{Cc}|\p{Cf}/u', '', (string) $name);
                $shown[] = mb_substr($clean, 0, self::UNUSED_NAME, 'UTF-8');
            }
            $files[] = ['file' => $file, 'names' => $shown, 'count' => count($names)];
        }
        return $files === [] ? null : ['id' => 'unused-settings', 'level' => 'notice', 'files' => $files];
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
        // The backups on opening the editor given up, the tries cut off day after day (operations.md §3.2).
        $cutOff = $daily ? $this->backups->openedCutOff() : null;
        return ['id' => 'backups', 'level' => match ($state) { 'ok' => 'ok', 'off' => 'notice', default => 'alert' }, 'state' => $state, 'latest' => $latest]
            + ($cutOff !== null ? ['cutOff' => $cutOff] : []);
    }

    // Those who sign in with a password alone. Where the second step is required they are asked to
    // set it up when they next sign in, but until then whoever knows the password may (§10.9).
    // Counted by the gate's own test (Passkeys::needsMoreThanPassword): a passkey is had only on top
    // of the second step, and refused at signing in without it, so whoever has one is never counted
    // here, and whoever lost the second step lost the passkeys with it (passkey.md §6).
    // Accounts of another provider (external-login.md §6.1) have no password here and cannot set up
    // WGE's second step (the provider enforces mfa when required), so they are not counted here.
    private function secondFactorItem(): array
    {
        $without = [];
        foreach ($this->accounts->users() as $user) {
            if (!$user['disabled'] && !($user['external'] ?? false) && !Passkeys::needsMoreThanPassword($this->accounts, $user['name'])) {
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
            // A script's name's line (WebGenEngine wrote them before 2026-12-16): the block refuses that
            // address before it, so it sends nothing on, whoever put it there.
            if (!isset($known[$from . "\0" . $to]) && !Htaccess::refusedName($from)) {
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
            // A result that could not be written, or was too large to be (§13.1): cron and the e-mail
            // go on with the last one kept, so that it needs doing too. So does cron's check stopped by
            // its time limit since its last one that ended (§13.2: what it did not look at may be anything).
            'level' => $alert || isset($checked['unkept']) || is_int($checked['cronUnfinished'] ?? null) ? 'alert' : ($notice ? 'notice' : 'ok'),
            'state' => 'checked',
            'checkedAt' => $checked['at'],
            'made' => $checked['made'],
            'known' => $checked['known'],
            'findings' => array_slice($findings, 0, self::SHOW_FINDINGS),
            'total' => count($findings),
        ] + (isset($checked['unkept']) ? ['unkept' => $checked['unkept']] : [])
            + (is_int($checked['cronUnfinished'] ?? null) ? ['cronUnfinished' => $checked['cronUnfinished']] : []);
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
     * Whether the screen can look that the published site's folder refuses scripts (§3.2): the
     * site's folder there and writable, its address http(s), and a data folder for the note.
     */
    private function siteProbeOpen(): bool
    {
        $dir = $this->setup['siteDir'] ?? null;
        $url = $this->setup['siteUrl'] ?? null;
        $data = $this->setup['data'] ?? null;
        return is_string($dir) && $dir !== '' && is_dir($dir) && is_writable($dir) && is_string($data) && is_dir($data)
            && is_string($url) && preg_match('#^https?://[^/?\#]+#i', $url) === 1;
    }

    /**
     * POST /api/security/site-probe: a picture (a GIF of one dot) and a script beside it, put in the
     * published site's folder by an unguessable name (wge-check-<16 hex>), and their addresses. The
     * script, run, leaves an empty mark beside it (<name>.ran, told by "done": a run that answered
     * what is not a picture is seen too) and answers the same picture: it reads no input, names
     * nothing of the server's, and does nothing more if it is left. The name is noted first (so that
     * it is taken away however this ends); one look at a time (one before taken away), the taking
     * away, noting and putting one step under the look's lock (two at once leave nothing unnoted).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function siteProbe(): array
    {
        if (!$this->siteProbeOpen()) {
            return [404, ['ok' => false, 'reason' => 'no-site']];
        }
        return $this->probeLocked(function (): array {
            $this->sweepSiteProbe(true);
            $dir = rtrim((string) $this->setup['siteDir'], '/');
            $name = 'wge-check-' . bin2hex(random_bytes(8));
            $note = $this->setup['data'] . '/' . self::SITE_PROBE;
            // The note is the data folder's own file: never written through a link.
            if (is_link($note)) {
                return [500, ['ok' => false, 'reason' => 'not-written']];
            }
            $script ="<?php\n// WebGenEngine's look that scripts do not run in the published site's folder (docs/design/security-status.md §3.2),\n// taken away at once. Run, it leaves an empty mark beside it and answers a picture of one dot, nothing else.\n@touch(substr(__FILE__, 0, -4) . '.ran');\nheader('Content-Type: image/gif');\nheader('Cache-Control: no-store');\necho base64_decode('" . self::DOT_GIF . "');\n";
            $put = @file_put_contents($note, json_encode(['name' => $name, 'at' => ($this->now)()]), LOCK_EX) !== false
                && @file_put_contents("{$dir}/{$name}.gif", base64_decode(self::DOT_GIF)) !== false
                && @file_put_contents("{$dir}/{$name}.php", $script) !== false;
            if (!$put) {
                $this->sweepSiteProbe(true);
                return [500, ['ok' => false, 'reason' => 'not-written']];
            }
            $base = rtrim((string) $this->setup['siteUrl'], '/') . '/';
            return [200, ['ok' => true, 'image' => "{$base}{$name}.gif", 'script' => "{$base}{$name}.php", 'seconds' => intdiv(self::SITE_PROBE_MS, 1000)]];
        }, static fn (): array => [500, ['ok' => false, 'reason' => 'not-written']]);
    }

    /**
     * $work under the look's lock (site-probe.lock in the data folder, never through a link): the
     * look's steps from two requests at once, one after the other. The lock not had: $unlocked, or
     * $work as it is (taking away only what the note names needs none).
     */
    private function probeLocked(\Closure $work, ?\Closure $unlocked = null): mixed
    {
        $data = $this->setup['data'] ?? null;
        $file = is_string($data) ? $data . '/' . self::SITE_PROBE_LOCK : null;
        $handle = $file !== null && is_dir($data) && !is_link($file) ? @fopen($file, 'c') : false;
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if ($handle !== false) {
                fclose($handle);
            }
            return ($unlocked ?? $work)();
        }
        try {
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Whether the noted look's script ran: its mark there (a plain file). */
    private function siteProbeRan(): bool
    {
        $name = $this->siteProbeNote()['name'] ?? null;
        $dir = $this->setup['siteDir'] ?? null;
        if (!is_string($name) || !is_string($dir)) {
            return false;
        }
        $mark = rtrim($dir, '/') . "/{$name}.ran";
        return is_file($mark) && !is_link($mark);
    }

    /**
     * The look's note: its name (wge-check-<16 hex>, else none) and when; null for none.
     *
     * @return array{name: ?string, at: int}|null
     */
    private function siteProbeNote(): ?array
    {
        $data = $this->setup['data'] ?? null;
        $file = is_string($data) ? $data . '/' . self::SITE_PROBE : null;
        if ($file === null || !is_file($file) || is_link($file)) {
            return null;
        }
        $note = json_decode((string) @file_get_contents($file), true);
        $name = is_array($note) ? ($note['name'] ?? null) : null;
        return [
            'name' => is_string($name) && preg_match('/^wge-check-[0-9a-f]{16}$/D', $name) === 1 ? $name : null,
            'at' => is_array($note) && is_int($note['at'] ?? null) ? $note['at'] : 0,
        ];
    }

    /**
     * Takes the look's files away (the picture, the script and the script's mark: only those its note
     * names, only plain files) and the note: at once ($now), or once they have stayed SITE_PROBE_MS
     * (a note whose time is ahead of now by more than SITE_PROBE_AHEAD_MS is taken as old: the
     * clock set back since). Answers how many files went.
     */
    private function sweepSiteProbe(bool $now): int
    {
        $data = $this->setup['data'] ?? null;
        $note = $this->siteProbeNote();
        if ($note === null) {
            return 0;
        }
        $name = $note['name'];
        $age = ($this->now)() - $note['at'];
        if (!$now && $age < self::SITE_PROBE_MS && $age >= -self::SITE_PROBE_AHEAD_MS) {
            return 0;
        }
        $gone = 0;
        $left = 0;
        $dir = $this->setup['siteDir'] ?? null;
        if ($name !== null && is_string($dir)) {
            foreach (['gif', 'php', 'ran'] as $ext) {
                $file = rtrim($dir, '/') . "/{$name}.{$ext}";
                if (is_file($file) && !is_link($file)) {
                    @unlink($file) ? $gone++ : $left++;
                }
            }
        }
        // The note stays while a file of the look could not be taken away (tried again next time).
        if ($left === 0) {
            @unlink($data . '/' . self::SITE_PROBE);
        }
        return $gone;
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
