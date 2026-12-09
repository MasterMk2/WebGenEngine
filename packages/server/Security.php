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

    private const STATUS = ['no-list' => 404, 'no-finding' => 404, 'no-quarantine' => 404, 'link' => 409, 'occupied' => 409, 'no-folder' => 409, 'changed' => 409, 'busy' => 409, 'move-failed' => 500];

    /** @var \Closure(): int */
    private \Closure $now;

    /**
     * @param array{secondFactorRequired?: bool, editorOrigins?: list<string>, siteUrl?: ?string, sameOriginScripts?: bool,
     *              siteDir?: string, siteHtaccess?: bool|string, siteSkip?: list<string>, passphraseFile?: ?string,
     *              phpVersion?: string, documentRoot?: ?string, home?: ?string, data?: ?string} $setup
     */
    public function __construct(
        private readonly Accounts $accounts,
        private readonly Cron $cron,
        private readonly Backups $backups,
        /** WebGenEngine's own files; null where there is no WebGenEngine folder (php -S) */
        private readonly ?Integrity $integrity,
        private readonly array $setup = [],
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * GET /api/security (and its summary), POST …/quarantine and …/quarantine/{id}/restore.
     * $actor is who asks, for the record of what was moved.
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
    }

    /**
     * Every item, the files checked now, the files moved aside, and the addresses the screen fetches
     * to see that WebGenEngine's own are refused.
     *
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $items = $this->items($this->integrity?->check('screen'));
        foreach ($items as &$item) {
            if ($item['id'] === 'files' && $item['state'] === 'checked' && $this->integrity !== null) {
                $item['quarantined'] = $this->integrity->quarantined();
            }
        }
        unset($item);
        return ['now' => ($this->now)(), 'items' => $items, 'probes' => $this->probes()];
    }

    /**
     * How many items need something done (alerts) and how many to look at (notices): for the mark
     * on the other screens. The files from a check of the last hour, else a new one.
     *
     * @return array{alerts: int, notices: int}
     */
    public function summary(): array
    {
        $items = $this->items($this->integrity?->recent(self::SUMMARY_FRESH_MS, 'summary'));
        $levels = array_count_values(array_column($items, 'level'));
        return ['alerts' => $levels['alert'] ?? 0, 'notices' => $levels['notice'] ?? 0];
    }

    /**
     * Cron's part (operations.md §1): the files checked once a day; how many findings, for cron's
     * record. Nothing where there is nothing to check with (no list, never one).
     *
     * @return array<string, mixed>
     */
    public function cronStep(): array
    {
        if ($this->integrity === null) {
            return [];
        }
        $latest = $this->integrity->latest();
        if ($latest !== null && ($this->now)() - (int) $latest['at'] < self::CRON_EVERY_MS) {
            return [];
        }
        if ($latest === null && !$this->integrity->hasList()) {
            return [];
        }
        $checked = $this->integrity->check('cron');
        return $checked['state'] === 'none' ? [] : ['integrity' => ['findings' => count($checked['findings'])]];
    }

    // ------------------------------------------------------------ the items

    /** @return list<array<string, mixed>> */
    private function items(?array $files): array
    {
        $items = [$this->cronItem(), $this->backupsItem(), $this->secondFactorItem(), self::phpItem((string) ($this->setup['phpVersion'] ?? PHP_VERSION), ($this->now)()), $this->httpsItem(), $this->siteScriptsItem(), $this->sameOriginItem()];
        $passphrase = $this->setup['passphraseFile'] ?? null;
        if (is_string($passphrase) && is_file($passphrase) && $this->accounts->hasUsers()) {
            // Made the first admin, and the file could not be taken away: it says nothing now, but
            // it should not be left where it was.
            $items[] = ['id' => 'passphrase', 'level' => 'alert'];
        }
        $items[] = $files === null ? ['id' => 'files', 'level' => 'notice', 'state' => 'none'] : $this->filesItem($files);
        return $items;
    }

    private function cronItem(): array
    {
        $status = $this->cron->status();
        return ['id' => 'cron', 'level' => $status['state'] === 'ok' ? 'ok' : 'alert', 'state' => $status['state'], 'lastRun' => $status['lastRun']['at'] ?? null, 'now' => $status['now']];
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
    private function secondFactorItem(): array
    {
        $without = [];
        foreach ($this->accounts->users() as $user) {
            if (!$user['disabled'] && !$user['secondFactor']) {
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

    // The site's folder runs no script while WebGenEngine's block is in its .htaccess (standalone.md
    // §8.2). Read only: the block is written when something is published.
    private function siteScriptsItem(): array
    {
        $mode = $this->setup['siteHtaccess'] ?? 'auto';
        $dir = (string) ($this->setup['siteDir'] ?? '');
        $item = ['id' => 'site-scripts', 'mode' => $mode === true ? 'always' : ($mode === false ? 'never' : 'auto')];
        if ($mode === false) {
            return $item + ['level' => 'alert', 'state' => 'off'];
        }
        if ($dir === '' || !is_dir($dir)) {
            return $item + ['level' => 'ok', 'state' => 'no-folder'];
        }
        $block = Integrity::block(is_file($dir . '/.htaccess') ? (string) @file_get_contents($dir . '/.htaccess') : '');
        if ($block !== null) {
            return $item + (self::siteBlockIsOurs($block) ? ['level' => 'ok', 'state' => 'ok'] : ['level' => 'alert', 'state' => 'changed']);
        }
        $scripts = $mode === true ? [] : Htaccess::scriptsIn($dir, $this->setup['siteSkip'] ?? []);
        if ($scripts === []) {
            return $item + ['level' => 'alert', 'state' => 'missing'];
        }
        return $item + ['level' => 'notice', 'state' => 'skipped', 'scripts' => $scripts ?? [], 'many' => $scripts === null];
    }

    /** Whether the site's block is the one WebGenEngine writes, with or without its page for addresses not found. */
    private static function siteBlockIsOurs(string $block): bool
    {
        $notFound = preg_match('/^ErrorDocument 404 (\S+)$/m', $block, $m) === 1 ? $m[1] : null;
        try {
            return $block === Integrity::block(Htaccess::site($notFound));
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    // The editor and the site apart (the advised way), or on one origin; there, whether the operator let
    // other plugins' scripts and Google Analytics run anyway (standalone.md §8.3).
    private function sameOriginItem(): array
    {
        $url = $this->setup['siteUrl'] ?? null;
        $state = match (true) {
            !is_string($url) || Standalone::originOf($url) === null => 'no-site',
            Standalone::siteApart($url, $this->setup['editorOrigins'] ?? []) => 'apart',
            (bool) ($this->setup['sameOriginScripts'] ?? false) => 'allowed',
            default => 'same',
        };
        return ['id' => 'same-origin', 'level' => $state === 'allowed' ? 'notice' : 'ok', 'state' => $state];
    }

    /** The files' item from a check: its level, the findings (the first SHOW_FINDINGS), and when. */
    private function filesItem(array $checked): array
    {
        if (($checked['state'] ?? null) !== 'checked') {
            return ['id' => 'files', 'level' => 'notice', 'state' => 'none'];
        }
        $alert = false;
        $notice = false;
        foreach ($checked['findings'] as $f) {
            if ($f['kind'] === 'incomplete' || ($f['kind'] === 'unknown' && ($f['what'] ?? '') === 'other')) {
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
            'changed', 'missing', 'link', 'settings' => 1,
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
                $out[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen(rtrim($root, '/'))));
            }
        }
        return $out;
    }
}
