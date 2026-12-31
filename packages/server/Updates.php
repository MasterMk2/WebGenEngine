<?php
// WebGenEngine updating itself on a rental server (docs/design/updates.md, requirements R6 and §5).
// A release's signed manifest is fetched (or taken from the data folder's inbox, where a server
// cannot fetch), its ML-DSA-87 signature checked (in pure PHP, MlDsa.php: no quantum computer is known
// to forge one, docs/design/post-quantum.md), and the package it names fetched and checked against it: its SHA-256, then every file against the package's list, which the manifest names by
// its SHA-256 too. The package is unpacked beside the program running, as a folder of its own in
// WebGenEngine's folder (versions/<version>-<random>/); settings.php and the data stay where they
// are, and the program running is never written over. A backup is taken, the new version is tried
// in a PHP process of its own (it loads, opens a copy of the data and writes the site's pages into a
// folder of the check's own), and then index.php's one line naming the program is written again
// (another file, renamed over it). The version before stays: while the new one is on trial, a fatal
// error of its own puts index.php back as it was (the guard in index.php), and so does its trial in
// cron failing. Nothing is fetched while there is no release key (KEYS): the updates are "not ready".

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/MlDsa.php';

// kitOf() is EditorPlace's, which the entry reads before this file (standalone.md §7.2); it comes with
// Integrity.php too, which this file needs read first. (Not read here: test-update.php's mutants of
// this file run from a folder of their own.)

final class Updates
{
    /** This version of WebGenEngine. tools/build-rental.php --version= writes a release's here. */
    public const VERSION = '0.10.0';
    /**
     * The release keys an update must be signed with: their names and ML-DSA-87 public keys (FIPS 204;
     * the 2592 bytes in base64). '' is a key not registered yet, the same as none: tools/build-rental.php
     * makes no kit while every one is '' (updates.md §10 says how to make one and put it here).
     * Keep this constant on one line (Updates::stamp() and tools/build-update.php read it as one).
     * Two or more may be here while one key replaces another, or as a reserve key (updates.md §10).
     */
    public const KEYS = ['release-2027' => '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', 'backup-2027' => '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'];
    /**
     * The lists (checksums.json) of the releases signed with Ed25519 alone, which this version does not
     * check any more: each by its SHA-256, as the release's manifest names it (checked with the Ed25519
     * keys when written here, updates.md §3). A version folder one of them left is known by this, so
     * that a site updated from it may go back to it. A release signed with Ed25519 alone after 0.10.0
     * must be added here before the version that comes after it.
     */
    public const RELEASED = [
        '0.2.0' => '47a409838dcc7b58e1cbd3540c378afdd2ac7b57b087117db7faaf2fbc6cec6f',
        '0.3.0' => 'b0408eae34cc027330b804df8da269cdcb35f779f1e7f2065d586ffa70f3b868',
        '0.4.0' => '820e443bb8b4b3b5db6d4b971fc139161e38e4de4b2242cb45bd738a41d3c2c4',
        '0.4.1' => 'd512d20fef5e6c94c621f27135d3a80ab55abebbfc315d37282594771d43178a',
        '0.5.0' => '7d6ca601de7637a12fc4f1ee7a005ef1a7aa455125aa3151546c80d6401af700',
        '0.5.1' => '1c2cb5e4be75b0b0fbd4fded30385027e84c4515202dec70e667951bab27a2b5',
        '0.6.0' => 'd009d8ae75f10934c72c4c3bf7bc4a9d269956682dd0f5372ec96c5ff757b501',
        '0.7.0' => 'b7ec59cd0f97009432b4f1f79445617fc066197c570ced1f40bccc17db97ea46',
        '0.8.0' => '4a4d97bc20bad888ddd25b3740d1dad82f2d27249c6ccf490fc5872d898bd9d3',
        '0.8.1' => '30272332d673ac6c31f3e70cf399faf0f54d95e547452d336e026800f4b5c807',
        '0.9.0' => '8a8ba6dc1bc498f96e92605d06d07916313fdec096606cc99270d96cfde43549',
        '0.9.1' => '93157cd7dc44f81d52442086e0080d3f7fad50c1f09d92bc1f66312c1e2d4689',
        '0.9.2' => '02ec0a7e556d166d196449034fa9b02444a6c12de881daaef8a7abe98e1f2ecb',
        '0.10.0' => '1b0f56d940ba164db0b2088b956545b4248837fd37ca0d5ee4fe70919c02510f',
    ];
    /** Where the releases are (GitHub's, MasterMk2/WebGenEngine). */
    public const SOURCE = 'https://github.com/MasterMk2/WebGenEngine/releases';
    /** The signed manifest: a release's asset, and its copy in the data folder and in each version folder. */
    public const MANIFEST = 'wge-update.json';
    /** What each signature is of, before the manifest's bytes: no signature made for something else is taken. */
    public const CONTEXT = "WebGenEngine update manifest v1\n";
    /** settings.php's autoUpdate: patch releases by themselves (the default), all, only when an admin says, or never. */
    public const POLICIES = ['patch', 'all', 'manual', 'off'];
    /** The updates' own folder, in the data folder. */
    public const DIR = 'updates';
    /** How often cron looks for a new version. */
    public const CHECK_EVERY_MS = 86_400_000;
    /** How long a new version is on trial at least (its first cron run checks it again). */
    public const TRIAL_MS = 10 * 60_000;
    /** A failure that may pass (the network, a lock) is tried again after this long. */
    public const RETRY_MS = 3_600_000;
    /** The last successful check older than this is said on the security status. */
    public const STALE_MS = 7 * 86_400_000;
    /** The signed manifest's bytes at most. */
    public const MANIFEST_BYTES = 65_536;
    /** Events kept in the history. */
    public const HISTORY = 30;
    /** A self-check stopped after this long. */
    public const SELF_CHECK_SECONDS = 300;
    /** A version folder's name (as Integrity reads them). */
    public const FOLDER = Integrity::VERSION_FOLDER;

    /**
     * The throwaway prefixes of the self-checks on MySQL (mysql.md §4.2), in the updates' folder: each
     * written here before its tables are made, taken out once they are taken away, so that one a run
     * stopped on its way leaves is taken away by the next (sweepChecks()).
     */
    public const CHECK_PREFIXES = 'check-prefixes.json';
    /**
     * What a version's self-check says, and exits with, when its copy of the data could not be made
     * ready (its database not opened, or the server refusing the rows: the server's limit of
     * connections, a full disk; mysql.md §4.2): not the version's failure, as "prepare" (updates.md §5).
     * A version that says it falsely gains nothing: it is not switched to, or its trial goes on unchecked.
     */
    public const NOT_PREPARED = 'wge: self-check not prepared: ';
    public const NOT_PREPARED_CODE = 3;

    private const VERSION_RE = '/^(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})$/D';
    /** index.php's one line naming the program, as Integrity reads it (security-status.md §4.1). */
    private const HOME_LINE = '/^\$home = (__DIR__ \. )?\'([A-Za-z0-9._\/~-]*)\';$/m';
    private const STATE = 'state.json';
    private const LOCK = '.lock';
    private const INBOX = 'inbox';
    /**
     * Why an update stopped, when it may pass by itself: tried again later. Any other reason marks the
     * version failed. "transfer": the package came other than the manifest names it (cut short, a bad
     * mirror); "resources": its self-check was stopped by the server's limits of memory or time.
     */
    private const PASSING = ['network', 'http', 'no-http', 'busy', 'write', 'backup', 'backup-changed', 'disk', 'transfer', 'resources'];
    /** A time in the state later than now by more than this is not one (state.json is the data folder's: anyone who writes there wrote it). */
    private const FUTURE_MS = 5 * 60_000;
    /**
     * A self-check stopped by the server's limits, not the version: PHP's own fatal line for them (with
     * exit code 255), never those words anywhere in what it said (the second review of 2026-12-11).
     */
    private const LIMITS = '/^(?:PHP )?Fatal error:\s+(?:Allowed memory size of|Maximum execution time of|Out of memory)/m';
    /** After this many tries of one version, each failing as may pass, it is said (a notice), and tried less often. */
    public const RETRIES = 3;

    /** @var \Closure(): int */
    private \Closure $now;
    /** @var array<string, string> the release keys that are registered (usable()) */
    private readonly array $keys;

    public function __construct(
        /** WebGenEngine's folder: settings.php, the data by default, and the versions kept */
        private readonly string $kit,
        /** The program running (WGE_HOME): the kit itself as it was made, or one of its versions */
        private readonly string $program,
        /** The index.php that names the program (the editor's public folder's); null when not known */
        private readonly ?string $index,
        /** The data folder */
        private readonly string $data,
        /** One of POLICIES */
        private readonly string $policy = 'patch',
        /** @var array<string, string> the release keys (the tests give their own) */
        array $keys = self::KEYS,
        /** Where the releases are; http:// only for this computer (the tests) */
        private readonly string $source = self::SOURCE,
        ?\Closure $now = null,
        /** The backups: one is taken before a version is switched to, and the self-check opens it */
        private readonly ?Backups $backups = null,
        /** The PHP program a version is tried with (PHP_BINARY from the command line); null: not tried (the web) */
        private readonly ?string $php = null,
        /** The version running: VERSION (the tests give another) */
        private readonly string $version = self::VERSION,
        /** @var array<string, string> the lists of the releases from before ML-DSA (the tests give their own) */
        private readonly array $released = self::RELEASED,
        /** How to fetch: "curl", "stream", or null for cURL when it is there (the tests try both) */
        private readonly ?string $http = null,
        /** The web's PHP version, when known (the screen notes it): a version needing more is not switched to */
        private readonly ?string $webPhp = null,
        /** How long one fetch may take at most, from its start to its last byte (the tests give less) */
        private readonly int $fetchSeconds = 120,
        /**
         * settings.php's database (MySQL or MariaDB, mysql.md §3.1): the self-check fills tables of a
         * throwaway prefix on it, and takes them away after. Null: SQLite, as before.
         */
        #[\SensitiveParameter]
        private readonly ?array $database = null,
    ) {
        if (!in_array($policy, self::POLICIES, true)) {
            throw new \InvalidArgumentException('policy: ' . $policy);
        }
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->keys = self::usable($keys);
    }

    // ------------------------------------------------------------ signatures

    /**
     * Whether $sig is $key's ML-DSA-87 signature of $message (MlDsa.php). A signature or key of a
     * wrong shape is simply not good: an Ed25519 key or signature is one of those.
     */
    public static function verify(string $sig, string $message, string $key): bool
    {
        return MlDsa::verify(87, $key, $message, $sig);
    }

    /**
     * The keys of $keys that are registered: '' is not one yet (KEYS).
     *
     * @param array<string, string> $keys
     * @return array<string, string>
     */
    public static function usable(array $keys): array
    {
        return array_filter($keys, static fn (string $key): bool => $key !== '');
    }

    /**
     * The manifest in a signed file, once one of its signatures is found good with one of $keys:
     * [manifest (with the key's name), null], or [null, why]: "not-ready" (no keys), "manifest-broken",
     * "signature". Only the signed file's outside is read before a signature is found good. A signature
     * by a key that is not one of $keys (the Ed25519 one for the versions up to 0.10.0) is passed over.
     *
     * @param array<string, string> $keys
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function open(string $signed, array $keys): array
    {
        $keys = self::usable($keys);
        if ($keys === []) {
            return [null, 'not-ready'];
        }
        if (strlen($signed) > self::MANIFEST_BYTES) {
            return [null, 'manifest-broken'];
        }
        $outer = json_decode($signed, true);
        if (!is_array($outer) || ($outer['wge'] ?? null) !== 'update-signed' || ($outer['v'] ?? null) !== 1 || !is_string($outer['manifest'] ?? null)
            || !is_array($outer['signatures'] ?? null) || !array_is_list($outer['signatures']) || count($outer['signatures']) > 8) {
            return [null, 'manifest-broken'];
        }
        $good = null;
        foreach ($outer['signatures'] as $s) {
            if (!is_array($s) || !is_string($s['key'] ?? null) || !is_string($s['sig'] ?? null)) {
                return [null, 'manifest-broken'];
            }
            $public = isset($keys[$s['key']]) ? base64_decode($keys[$s['key']], true) : false;
            $sig = base64_decode($s['sig'], true);
            if ($public !== false && $sig !== false && self::verify($sig, self::CONTEXT . $outer['manifest'], $public)) {
                $good = $s['key'];
                break;
            }
        }
        if ($good === null) {
            return [null, 'signature'];
        }
        $manifest = self::manifestOf($outer['manifest']);
        return $manifest === null ? [null, 'manifest-broken'] : [$manifest + ['key' => $good], null];
    }

    /** A manifest's values, each as this version reads it; null when one is missing or of another shape. */
    private static function manifestOf(string $text): ?array
    {
        $m = json_decode($text, true);
        if (!is_array($m) || ($m['wge'] ?? null) !== 'update' || ($m['v'] ?? null) !== 1) {
            return null;
        }
        $version = $m['version'] ?? null;
        if (!is_string($version) || preg_match(self::VERSION_RE, $version) !== 1 || ($m['package'] ?? null) !== self::packageName($version)
            || !is_string($m['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $m['sha256']) !== 1
            || !is_string($m['checksums'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $m['checksums']) !== 1
            || !is_int($m['bytes'] ?? null) || $m['bytes'] < 1 || $m['bytes'] > Zip::LIMITS['bytes']
            || !is_string($m['minPhp'] ?? null) || preg_match('/^[0-9]{1,2}\.[0-9]{1,2}(?:\.[0-9]{1,3})?$/D', $m['minPhp']) !== 1
            || !is_string($m['made'] ?? null) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $m['made']) !== 1
            || !is_bool($m['security'] ?? false)) {
            return null;
        }
        return ['version' => $version, 'package' => $m['package'], 'sha256' => $m['sha256'], 'checksums' => $m['checksums'], 'bytes' => $m['bytes'],
            'minPhp' => $m['minPhp'], 'made' => $m['made'], 'security' => (bool) ($m['security'] ?? false)];
    }

    /** A release's package, by its version. */
    public static function packageName(string $version): string
    {
        return 'wge-update-' . $version . '.zip';
    }

    /**
     * Whether a version folder's list is the one its signed manifest names (security-status.md §10
     * the 2): null where the folder has no manifest (a kit as made, never updated), else true or false.
     * The list of a release from before ML-DSA is one of $released: its manifest's Ed25519 signature is
     * not looked at (RELEASED).
     *
     * @param array<string, string> $keys
     * @param array<string, string> $released
     */
    public static function listSigned(string $folder, string $list, array $keys, array $released = self::RELEASED): ?bool
    {
        $file = $folder . '/' . self::MANIFEST;
        if (!file_exists($file) && !is_link($file)) {
            return null;
        }
        $sha = hash('sha256', $list);
        if (in_array($sha, $released, true)) {
            return true;
        }
        $signed = Integrity::readText($file);
        [$manifest] = $signed === null ? [null] : self::open($signed, $keys);
        return $manifest !== null && hash_equals($manifest['checksums'], $sha);
    }

    /**
     * The constants of this file with a release's (or a test kit's) values: the version, the keys
     * and where the releases are. Each line must be there once, as written above.
     *
     * @param array<string, string>|null $keys
     */
    public static function stamp(string $code, ?string $version, ?array $keys, ?string $source): string
    {
        $lines = [
            '/^    public const VERSION = \'[^\'\n]*\';$/m' => $version === null ? null : '    public const VERSION = ' . var_export($version, true) . ';',
            '/^    public const KEYS = \[[^\n]*\];$/m' => $keys === null ? null : '    public const KEYS = [' . implode(', ', array_map(static fn (string $k, string $v): string => var_export($k, true) . ' => ' . var_export($v, true), array_keys($keys), $keys)) . '];',
            '/^    public const SOURCE = \'[^\'\n]*\';$/m' => $source === null ? null : '    public const SOURCE = ' . var_export($source, true) . ';',
        ];
        foreach ($lines as $pattern => $line) {
            if ($line === null) {
                continue;
            }
            if (preg_match_all($pattern, $code) !== 1) {
                throw new \RuntimeException('Updates.php has not one line of ' . $pattern);
            }
            $code = (string) preg_replace_callback($pattern, static fn (): string => $line, $code);
        }
        return $code;
    }

    /** Whether $text is a version as releases are numbered (1.2.3). */
    public static function validVersion(string $text): bool
    {
        return preg_match(self::VERSION_RE, $text) === 1;
    }

    // ------------------------------------------------------------ where things are

    /**
     * WebGenEngine's folder for the program folder $home (WGE_HOME): the folder whose versions/ it
     * is in, when it is one of those, else itself. settings.php and the data are there.
     */
    public static function kitOf(string $home): string
    {
        return EditorPlace::kitOf($home);
    }

    private function dir(): string
    {
        return $this->data . '/' . self::DIR;
    }

    /** Whether the program running is the kit as it was made (not a version kept in it). */
    private function programIsKit(): bool
    {
        return realpath($this->program) === realpath($this->kit);
    }

    // ------------------------------------------------------------ the state

    /**
     * The state as kept in the data folder, each value of the shape this writes or none: anyone who
     * can write the data folder could have written it (the security review of 2026-12-11). A time
     * after now (beyond FUTURE_MS) is no time; a trial's start after now is now; a trial's backup is
     * a backup's name that is there, and its folder a version folder of WebGenEngine's folder.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $text = Integrity::readText($this->dir() . '/' . self::STATE);
        $s = $text === null ? null : json_decode($text, true);
        $s = (is_array($s) && ($s['v'] ?? null) === 1 ? $s : []) + ['v' => 1, 'checkedAt' => null, 'okAt' => null, 'error' => null, 'latest' => null, 'seen' => null, 'requested' => null, 'trial' => null, 'tried' => null, 'failed' => [], 'history' => [], 'webPhp' => null];
        $now = ($this->now)();
        $time = static fn (mixed $t): ?int => is_int($t) && $t >= 0 && $t <= $now + self::FUTURE_MS ? $t : null;
        $s['checkedAt'] = $time($s['checkedAt']);
        $s['okAt'] = $time($s['okAt']);
        $s['tried'] = is_array($s['tried']) && $time($s['tried']['at'] ?? null) !== null && is_string($s['tried']['version'] ?? null)
            ? ['count' => is_int($s['tried']['count'] ?? null) && $s['tried']['count'] > 0 ? min($s['tried']['count'], 100) : 1] + $s['tried'] : null;
        $s['seen'] = is_string($s['seen']) && self::validVersion($s['seen']) ? $s['seen'] : null;
        $s['latest'] = is_array($s['latest']) && is_string($s['latest']['version'] ?? null) && self::validVersion($s['latest']['version']) ? $s['latest'] + ['security' => false] : null;
        $s['requested'] = is_array($s['requested']) && is_string($s['requested']['version'] ?? null) ? $s['requested'] : null;
        $s['failed'] = is_array($s['failed']) ? array_filter($s['failed'], 'is_array') : [];
        // An event dated after now is none (it would hold the screen's word, an alert, up for good).
        $s['history'] = is_array($s['history']) ? array_values(array_filter($s['history'], static fn (mixed $h): bool => is_array($h) && $time($h['at'] ?? null) !== null && is_string($h['event'] ?? null))) : [];
        if (is_array($s['trial'])) {
            $t = $s['trial'];
            $since = is_int($t['since'] ?? null) && $t['since'] >= 0 ? min($t['since'], $now) : $now;
            $backup = is_string($t['backup'] ?? null) && class_exists(Backups::class, false) && preg_match('/^' . Backups::ID . '$/D', $t['backup']) === 1 && $this->backups !== null
                && (is_dir($this->backups->dir() . '/' . $t['backup']) || is_dir($this->backups->dir() . '/' . $t['backup'] . '.partial')) ? $t['backup'] : null;
            // The trial's folder by its name in WebGenEngine's folder (versions/<name>), as the guard
            // knows it: the whole path may be another where cron and the web see the folder differently.
            $folder = is_string($t['folder'] ?? null) && preg_match('#^' . Integrity::VERSIONS . '/([^/]+)$#D', $t['folder'], $fm) === 1 && preg_match(self::FOLDER, $fm[1]) === 1 ? $t['folder'] : null;
            $dir = $folder !== null ? $this->versionDir($this->kit . '/' . $folder) : $this->versionDir($t['dir'] ?? null);
            $s['trial'] = array_merge($t, ['since' => $since, 'backup' => $backup, 'dir' => $dir, 'folder' => $dir === null ? null : Integrity::VERSIONS . '/' . basename($dir)]);
        } else {
            $s['trial'] = null;
        }
        return $s;
    }

    /**
     * The version folder (versions/<name>) the state names as on trial as a switch wrote it, or null:
     * for the check of the files, which tells of a trial.json in the folder running that no switch
     * wrote (Integrity's "trial", the third review of 2026-12-11). One picked up from trial.json alone
     * ("found") is none. The state is the data folder's: one who writes both can hide it (updates.md §13).
     */
    public function switchedTrial(): ?string
    {
        $trial = $this->state()['trial'];
        return is_array($trial) && empty($trial['found']) && is_string($trial['folder'] ?? null) ? $trial['folder'] : null;
    }

    /**
     * The trial as the running version's own trial.json says it (WebGenEngine's folder: the data
     * folder's state.json is not what a trial is judged by): its version, start (not after now), the
     * backup taken for it and that backup's digest, and whether it may not go back ("stuck"); null
     * when there is none.
     *
     * @return array{version: string, since: int, backup: ?string, digest: ?string, stuck: bool}|null
     */
    private function trialFile(): ?array
    {
        // Only a version folder is ever on trial (one put beside the kit as made is none).
        $file = $this->program . '/trial.json';
        if ($this->programIsKit() || !is_file($file)) {
            return null;
        }
        $t = json_decode((string) Integrity::readText($file), true);
        $t = is_array($t) ? $t : [];
        $now = ($this->now)();
        return [
            'version' => is_string($t['version'] ?? null) ? $t['version'] : $this->version,
            'since' => is_int($t['since'] ?? null) && $t['since'] >= 0 ? min($t['since'], $now) : $now,
            'backup' => is_string($t['backup'] ?? null) && class_exists(Backups::class, false) && preg_match('/^' . Backups::ID . '$/D', $t['backup']) === 1 ? $t['backup'] : null,
            'digest' => is_string($t['digest'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $t['digest']) === 1 ? $t['digest'] : null,
            'stuck' => ($t['stuck'] ?? false) === true,
        ];
    }

    /**
     * Whether the version running is on trial (its own trial.json): the published pages are written
     * again by it only once it is not (Rewrites, site.md §3.2: after the update is a success). Still so
     * once the version before was put back (index.php names what its before.json does): the run whose
     * check did so, and a request that runs this version a moment longer, write no page either.
     */
    public function onTrial(): bool
    {
        if ($this->trialFile() !== null) {
            return true;
        }
        $to = $this->programIsKit() ? null : $this->movedTo();
        if ($to === null) {
            return false;
        }
        $before = json_decode((string) Integrity::readText($this->program . '/before.json'), true);
        return is_array($before) && is_string($before['dir'] ?? null) && !str_contains($before['dir'], "\0") && realpath($before['dir']) === $to;
    }

    /**
     * Told in the history: the published pages written again by $version after it was switched to
     * (Rewrites, site.md §3.2), how many, and those left as they were (their sources cannot be read).
     * Nothing is told when there was no page to write.
     *
     * @param list<string> $failed
     */
    public function rewritten(string $version, int $pages, array $failed): void
    {
        if ($pages === 0 && $failed === []) {
            return;
        }
        $this->locked(function () use ($version, $pages, $failed): array {
            $state = $this->state();
            $this->event($state, 'rewritten', ['version' => $version, 'pages' => $pages] + ($failed === [] ? [] : ['failed' => array_slice($failed, 0, 50)]));
            $this->save($state);
            return ['ok' => true];
        });
    }

    /** trial.json written again with these values changed (the version's own folder). */
    private function writeTrial(array $changes): void
    {
        $t = json_decode((string) Integrity::readText($this->program . '/trial.json'), true);
        self::put($this->program . '/trial.json', json_encode($changes + (is_array($t) ? $t : []), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * What a backup holds for a self-check (its database and the data folder's files), as one SHA-256:
     * written beside the version at the switch, compared before its trial's check, so that a backup
     * changed in the data folder since is not tried on (the second review of 2026-12-11). Its
     * database: SQLite's file, or its tables as rows (format "jsonl", MySQL's; mysql.md §4.2) with
     * what its manifest says of them (not the pictures, which finishing it adds). Null when the
     * backup is not there.
     */
    private function backupDigest(?string $backup): ?string
    {
        if ($backup === null || $this->backups === null) {
            return null;
        }
        $from = $this->backups->dir() . '/' . $backup;
        $from = is_dir($from) ? $from : $from . '.partial';
        $rows = $this->backups->rowsOf($backup);
        if ($rows !== null) {
            $parts = ['rows ' . json_encode($rows['manifest'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
            foreach (scandir($rows['dir']) ?: [] as $name) {
                $path = $rows['dir'] . '/' . $name;
                if ($name !== '.' && $name !== '..') {
                    $parts[] = 'tables/' . $name . ' ' . (is_file($path) && !is_link($path) ? hash_file('sha256', $path) : 'not a file');
                }
            }
        } elseif (!is_file($from . '/wge.sqlite') || is_link($from . '/wge.sqlite')) {
            return null;
        } else {
            $parts = ['wge.sqlite ' . hash_file('sha256', $from . '/wge.sqlite')];
        }
        $stack = [''];
        while ($stack !== []) {
            $rel = array_pop($stack);
            $at = $from . '/data' . ($rel === '' ? '' : '/' . $rel);
            foreach (is_dir($at) && !is_link($at) ? (scandir($at) ?: []) : [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $at . '/' . $name;
                $sub = $rel === '' ? $name : $rel . '/' . $name;
                if (is_dir($path) && !is_link($path)) {
                    $stack[] = $sub;
                } elseif (is_file($path) && !is_link($path)) {
                    $parts[] = 'data/' . $sub . ' ' . hash_file('sha256', $path);
                }
            }
        }
        sort($parts, SORT_STRING);
        return hash('sha256', implode("\n", $parts));
    }

    /** $dir's real path when it is a version folder of WebGenEngine's folder (versions/<a version's name>), else null. */
    private function versionDir(mixed $dir): ?string
    {
        // A NUL byte is no folder's (realpath() throws on one; the state is the data folder's: the review of #377, low 2).
        $real = is_string($dir) && !str_contains($dir, "\0") ? realpath($dir) : false;
        $kit = realpath($this->kit);
        return $real !== false && $kit !== false && dirname($real) === $kit . '/' . Integrity::VERSIONS && preg_match(self::FOLDER, basename($real)) === 1 ? $real : null;
    }

    private function save(array $state): void
    {
        $state['history'] = array_slice($state['history'], -self::HISTORY);
        self::put($this->dir() . '/' . self::STATE, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    }

    private function event(array &$state, string $event, array $more = []): void
    {
        $state['history'][] = ['at' => ($this->now)(), 'event' => $event] + $more;
    }

    /**
     * The lock for changing the state and the versions (one at a time: cron, the screen, the
     * command line), held while $run runs; [ok false, busy] when another holds it.
     */
    private function locked(\Closure $run): array
    {
        if (!is_dir($this->dir()) && !@mkdir($this->dir(), 0775, true) && !is_dir($this->dir())) {
            return ['ok' => false, 'reason' => 'write'];
        }
        $handle = @fopen($this->dir() . '/' . self::LOCK, 'c');
        if ($handle === false) {
            return ['ok' => false, 'reason' => 'write'];
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return ['ok' => false, 'reason' => 'busy'];
        }
        try {
            return $run();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    // ------------------------------------------------------------ what the screen and the security status see

    /**
     * Where the updates stand, for the admins' screen (GET /api/updates).
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $state = $this->state();
        $previous = $this->previous();
        $trialFile = $this->trialFile();
        $trial = $trialFile !== null;
        return [
            'state' => $this->stateWord($state, $trialFile),
            'version' => $this->version,
            'policy' => $this->policy,
            'ready' => $this->keys !== [],
            'latest' => $state['latest'],
            'newer' => is_array($state['latest']) && version_compare((string) $state['latest']['version'], $this->version, '>'),
            'auto' => is_array($state['latest']) && $this->autoFor((string) $state['latest']['version']),
            'checkedAt' => $state['checkedAt'],
            'okAt' => $state['okAt'],
            'error' => $state['error'],
            'requested' => $state['requested'],
            'trial' => $trial ? ['version' => $this->version, 'since' => $trialFile['since'], 'stuck' => $trialFile['stuck']] : null,
            'tried' => $state['tried'],
            'previous' => $previous === null ? null : ['version' => $previous['version']],
            'failed' => (object) $state['failed'],
            'history' => array_reverse($state['history']),
            'now' => ($this->now)(),
            // The published pages not all written again yet by this version (site.md §3.3): how many are left.
            'rewrite' => $this->rewriteProgress(),
        ];
    }

    /** The security status's item (security-status.md §3, updates.md §8). */
    public function item(): array
    {
        $s = $this->status();
        $level = match ($s['state']) {
            'rolled-back', 'stuck' => 'alert',
            'available' => is_array($s['latest']) && $s['latest']['security'] ? 'alert' : 'notice',
            'not-ready', 'off', 'stale', 'failed', 'retrying' => 'notice',
            default => 'ok',
        };
        // The pages not all written again: a notice where all was well (an alert stays one).
        if ($s['rewrite'] !== null && $level === 'ok') {
            $level = 'notice';
        }
        $latest = is_array($s['latest']) ? (string) $s['latest']['version'] : null;
        // Why the newest was not switched to, or was gone back from (an admin's own going back: "reverted"),
        // or why the last tries of it failed.
        $why = match ($s['state']) {
            'failed' => $latest !== null ? ($s['failed']->{$latest}['reason'] ?? null) : null,
            'retrying' => $s['tried']['reason'] ?? null,
            default => $s['error']['reason'] ?? null,
        };
        return ['id' => 'updates', 'level' => $level, 'state' => $s['state'], 'version' => $s['version'], 'policy' => $s['policy'],
            'latest' => $latest, 'okAt' => $s['okAt'], 'reason' => $why, 'now' => $s['now']] + ($s['rewrite'] === null ? [] : ['rewrite' => $s['rewrite']]);
    }

    /**
     * Rewrites::progress() for the version running, from the data folder's rewrite.json: null when the
     * pages are all written again (or on trial). Null too where Rewrites is not loaded (it is in Api.php,
     * which the entry loads first).
     *
     * @return array{left: ?int, stalled: bool}|null
     */
    private function rewriteProgress(): ?array
    {
        if (!class_exists(Rewrites::class, false)) {
            return null;
        }
        return (new Rewrites($this->data . '/' . Rewrites::FILE, version: $this->version, onTrial: fn (): bool => $this->onTrial()))->progress();
    }

    // In one word: not-ready (no release key), off (the operator's setting), trial (a new version on
    // trial), stuck (on trial, failed its check, and may not go back: an admin decides), rolled-back
    // (the last version tried went back), applying (one will be switched to at the next cron run),
    // retrying (it was tried RETRIES times and more, each failing as may pass), available (a newer one
    // waits for an admin), failed (the newest was tried and went back or was refused), stale (no good
    // check for a week), current.
    private function stateWord(array $state, ?array $trial): string
    {
        if ($this->keys === []) {
            return 'not-ready';
        }
        if ($trial !== null) {
            return $trial['stuck'] ? 'stuck' : 'trial';
        }
        // Switched to a moment ago, this request running the version before still: the screen asks again soon.
        $to = is_array($state['trial']) ? $this->movedTo() : null;
        if ($to !== null && ($state['trial']['folder'] ?? null) === Integrity::VERSIONS . '/' . basename($to)) {
            return 'applying';
        }
        $latest = is_array($state['latest']) ? (string) $state['latest']['version'] : null;
        // The last event of the versions (the pages written again after one, Rewrites, is none of them).
        $events = array_filter($state['history'], static fn (array $h): bool => $h['event'] !== 'rewritten');
        $last = end($events);
        if (is_array($last) && ($last['event'] ?? null) === 'rolled-back' && ($this->now)() - (int) $last['at'] < self::STALE_MS) {
            return 'rolled-back';
        }
        if ($this->policy === 'off') {
            return 'off';
        }
        if ($latest !== null && version_compare($latest, $this->version, '>')) {
            if (isset($state['failed'][$latest]) && ($state['requested']['version'] ?? null) !== $latest) {
                return 'failed';
            }
            if (($state['tried']['version'] ?? null) === $latest && (int) ($state['tried']['count'] ?? 0) >= self::RETRIES) {
                return 'retrying';
            }
            return ($state['requested']['version'] ?? null) === $latest || $this->autoFor($latest) ? 'applying' : 'available';
        }
        if ($state['okAt'] === null || ($this->now)() - (int) $state['okAt'] > self::STALE_MS) {
            return $state['checkedAt'] === null && $state['okAt'] === null ? 'current' : 'stale';
        }
        return 'current';
    }

    /** Whether the policy switches to $version by itself. */
    private function autoFor(string $version): bool
    {
        if ($this->policy === 'all') {
            return true;
        }
        if ($this->policy !== 'patch') {
            return false;
        }
        [$a, $b] = [explode('.', $this->version), explode('.', $version)];
        return $a[0] === $b[0] && $a[1] === $b[1];
    }

    /** The version before the one running, while its folder is there and before.json is as it should be: [version, dir, index], or null. */
    private function previous(): ?array
    {
        return $this->previousOr()[0];
    }

    /**
     * [the version before, or null; why it may not be gone back to, or null when there is none]:
     * "previous-changed" when before.json is not one the switch wrote (Integrity::beforeProblem: its
     * index.php is the folder it names' own, by that folder's list, a version's only when signed), or
     * with $files, when the files of that folder are not as its list says.
     *
     * @return array{0: array<string, string>|null, 1: string|null}
     */
    private function previousOr(bool $files = false): array
    {
        if ($this->programIsKit() || $this->index === null) {
            return [null, null];
        }
        $text = Integrity::readText($this->program . '/before.json');
        $before = $text === null ? null : json_decode($text, true);
        if (!is_array($before) || !is_string($before['dir'] ?? null) || !is_file($before['dir'] . '/packages/server/standalone-entry.php')) {
            if ($text === null) {
                return [null, null];
            }
            // The version before taken away by an update kept since (prune(), and this version gone back
            // to): none to go back to, not one changed (Integrity::namesGone, updates.md §6).
            $own = $this->listFor((string) realpath($this->program));
            return [null, $own !== null && Integrity::namesGone($text, $this->kit, $this->index, Integrity::indexesOf($own)) ? null : 'previous-changed'];
        }
        // Back to the kit as made: an index.php the running version's own signed list names ("indexes").
        $own = $this->listFor((string) realpath($this->program));
        if ($own === null || Integrity::beforeProblem((string) $text, $this->kit, $this->index, $this->listFor(...), Integrity::indexesOf($own)) !== null) {
            return [null, 'previous-changed'];
        }
        $dir = (string) realpath($before['dir']);
        if ($files && !$this->asListed($dir)) {
            return [null, 'previous-changed'];
        }
        return [['version' => (string) $before['version'], 'dir' => $dir, 'index' => (string) $before['index']], null];
    }

    /**
     * The list a program folder is checked with, by its real path: WebGenEngine's folder's own (never
     * signed: the kit as made), or a version folder's when its signed manifest names it; else null.
     */
    private function listFor(string $dir): ?array
    {
        $text = Integrity::readText($dir . '/' . Integrity::LIST_FILE);
        $list = $text === null ? null : Integrity::listOf($text);
        if ($list === null) {
            return null;
        }
        if ($dir === realpath($this->kit)) {
            return $list;
        }
        return $this->versionDir($dir) === $dir && self::listSigned($dir, (string) $text, $this->keys, $this->released) === true ? $list : null;
    }

    /** Whether every file a program folder's list names is there as it says (before that folder is run again). */
    private function asListed(string $dir): bool
    {
        $list = $this->listFor($dir);
        if ($list === null) {
            return false;
        }
        foreach ($list['home'] as $rel => $sha) {
            // The kit's own list names the data folder's .htaccess, and (by no one's doing) nothing under versions/ to run.
            if (str_starts_with($rel, Integrity::VERSIONS . '/')) {
                continue;
            }
            $file = $dir . '/' . $rel;
            if (is_link($file) || !is_file($file)) {
                return false;
            }
            // As the check of the files reads them: the bytes, or the bytes with CRLF made LF (FTP's text mode).
            if (hash_file('sha256', $file) !== $sha && hash('sha256', str_replace("\r\n", "\n", (string) @file_get_contents($file))) !== $sha) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------ the admins' screen

    /**
     * GET /api/updates, POST …/check (look now), …/apply (ask cron to switch to the newest version)
     * and …/rollback (back to the version before, now). $actor is who asks.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $target, string $body, string $actor): array
    {
        if ($method === 'GET' && $target === '/api/updates') {
            $this->noteWebPhp();
            $this->settle();
            return [200, ['ok' => true] + $this->status()];
        }
        if ($method !== 'POST') {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $input = json_decode($body === '' ? '{}' : $body, true);
        if (!is_array($input)) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $done = match ($target) {
            '/api/updates/check' => $this->check('screen'),
            '/api/updates/apply' => $this->request($input['version'] ?? null, $actor),
            '/api/updates/rollback' => $this->rollback($input['version'] ?? null, $actor),
            '/api/updates/keep' => $this->keep($input['version'] ?? null, $actor),
            default => null,
        };
        if ($done === null) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        if (!$done['ok']) {
            $status = match ($done['reason']) {
                'bad-request' => 400,
                'busy', 'not-ready', 'off', 'up-to-date', 'changed', 'no-previous', 'previous-changed', 'trial', 'no-trial' => 409,
                default => 502,
            };
            return [$status, $done + $this->status()];
        }
        return [200, $done + $this->status()];
    }

    // The web's PHP version, for the next switch (a version may need a newer PHP than cron's).
    private function noteWebPhp(): void
    {
        if (PHP_SAPI === 'cli' || $this->keys === []) {
            return;
        }
        $this->locked(function (): array {
            $state = $this->state();
            if ($state['webPhp'] !== PHP_VERSION) {
                $state['webPhp'] = PHP_VERSION;
                $this->save($state);
            }
            return ['ok' => true];
        });
    }

    // An admin asks for the newest version: cron switches to it at its next run (it can try it in a
    // process of its own; the web cannot), whatever the policy says, unless the operator turned it off.
    private function request(mixed $version, string $actor): array
    {
        if ($this->keys === []) {
            return ['ok' => false, 'reason' => 'not-ready'];
        }
        if ($this->policy === 'off') {
            return ['ok' => false, 'reason' => 'off'];
        }
        if (!is_string($version)) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        return $this->locked(function () use ($version, $actor): array {
            // Asked of the version of a moment ago (movedTo()): the one asked for may be running already.
            if ($this->movedTo() !== null) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            $state = $this->state();
            $latest = is_array($state['latest']) ? (string) $state['latest']['version'] : null;
            if ($latest === null || version_compare($latest, $this->version, '<=')) {
                return ['ok' => false, 'reason' => 'up-to-date'];
            }
            // The version the admin saw, not another found since.
            if ($latest !== $version) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            $onTrial = $this->trialFile();
            if ($onTrial !== null && !$onTrial['stuck']) {
                return ['ok' => false, 'reason' => 'trial'];
            }
            $state['requested'] = ['version' => $version, 'by' => $actor, 'at' => ($this->now)()];
            $state['tried'] = null;
            $this->event($state, 'requested', ['version' => $version, 'by' => $actor]);
            $this->save($state);
            return ['ok' => true];
        });
    }

    /**
     * Back to the version before, now (an admin, or the command line): index.php as it was before
     * the switch. The version left is not switched to by itself again. $version is the one running,
     * as the admin saw it.
     */
    public function rollback(mixed $version, string $actor): array
    {
        if (!is_string($version)) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        return $this->locked(function () use ($version, $actor): array {
            if ($version !== $this->version) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            // Only to an index.php the switch wrote, and a version before whose files are as its list says.
            [$previous, $problem] = $this->previousOr(true);
            if ($problem !== null) {
                return ['ok' => false, 'reason' => $problem];
            }
            if ($previous === null || $this->index === null) {
                return ['ok' => false, 'reason' => 'no-previous'];
            }
            if (!$this->namesProgram()) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            if (!self::writeIndex($this->index, $previous['index'])) {
                return ['ok' => false, 'reason' => 'write'];
            }
            @unlink($this->program . '/trial.json');
            $state = $this->state();
            $state['trial'] = null;
            $state['requested'] = null;
            $state['failed'][$this->version] = ['at' => ($this->now)(), 'reason' => 'reverted'];
            $this->event($state, 'reverted', ['version' => $previous['version'], 'from' => $this->version, 'by' => $actor]);
            $this->save($state);
            return ['ok' => true, 'to' => $previous['version']];
        });
    }

    /**
     * An admin keeps the version running that is on trial (most of all one "stuck": failed its check
     * and may not go back): its trial ends as if cron kept it, said under the admin's name. $version is
     * the one running, as the admin saw it.
     */
    public function keep(mixed $version, string $actor): array
    {
        if (!is_string($version)) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        return $this->locked(function () use ($version, $actor): array {
            if ($version !== $this->version || $this->movedTo() !== null) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            if ($this->trialFile() === null) {
                return ['ok' => false, 'reason' => 'no-trial'];
            }
            $state = $this->state();
            $from = (string) ($state['trial']['from'] ?? '');
            $state['trial'] = null;
            $this->event($state, 'kept', ['version' => $this->version, 'from' => $from, 'by' => $actor]);
            $this->save($state);
            @unlink($this->program . '/trial.json');
            return ['ok' => true];
        });
    }

    // ------------------------------------------------------------ looking for a new version

    /**
     * Fetches the signed manifest (the inbox's, when the operator put one there), checks it, and
     * keeps what it says. A manifest of a version older than one seen before is not kept (an old
     * release offered again). $evenOff: the operator's own command, which looks whatever the policy.
     *
     * @return array<string, mixed> ok, or reason
     */
    public function check(string $by, bool $evenOff = false): array
    {
        if ($this->keys === []) {
            return ['ok' => false, 'reason' => 'not-ready'];
        }
        if ($this->policy === 'off' && !$evenOff) {
            return ['ok' => false, 'reason' => 'off'];
        }
        return $this->locked(function () use ($by): array {
            $state = $this->state();
            $now = ($this->now)();
            $state['checkedAt'] = $now;
            [$signed, $why, $fromInbox] = $this->manifestBytes();
            [$manifest, $why] = $signed === null ? [null, $why] : self::open($signed, $this->keys);
            // A release left in the inbox that is not one (unreadable, not signed) or not newer than the
            // version running (switched to already, or an old one) does not hold the releases off:
            // taken away, and they are looked at.
            if ($fromInbox && ($manifest === null || version_compare($manifest['version'], $this->version, '<='))) {
                $this->clearInbox($manifest['package'] ?? null);
                [$signed, $why] = $this->get(rtrim($this->source, '/') . '/latest/download/' . self::MANIFEST, self::MANIFEST_BYTES);
                [$manifest, $why] = $signed === null ? [null, $why] : self::open($signed, $this->keys);
            }
            if ($manifest === null) {
                $state['error'] = ['reason' => $why, 'at' => $now, 'by' => $by];
                $this->save($state);
                return ['ok' => false, 'reason' => $why];
            }
            if ($state['seen'] !== null && version_compare($manifest['version'], (string) $state['seen'], '<')) {
                $state['error'] = ['reason' => 'older', 'at' => $now, 'by' => $by, 'version' => $manifest['version']];
                $this->save($state);
                return ['ok' => false, 'reason' => 'older'];
            }
            $before = is_array($state['latest']) ? (string) $state['latest']['version'] : null;
            $state['latest'] = array_diff_key($manifest, ['package' => true]);
            $state['seen'] = $state['seen'] === null || version_compare($manifest['version'], (string) $state['seen'], '>') ? $manifest['version'] : $state['seen'];
            $state['okAt'] = $now;
            $state['error'] = null;
            if ($before !== $manifest['version'] && version_compare($manifest['version'], $this->version, '>')) {
                $this->event($state, 'found', ['version' => $manifest['version'], 'by' => $by]);
            }
            // The signed file as checked, for the switch to check again.
            self::put($this->dir() . '/' . self::MANIFEST, $signed);
            $this->save($state);
            return ['ok' => true];
        });
    }

    /** @return array{0: string|null, 1: string|null, 2: bool} the signed manifest's bytes (the inbox's first), or why not; whether from the inbox */
    private function manifestBytes(): array
    {
        $inbox = $this->dir() . '/' . self::INBOX . '/' . self::MANIFEST;
        if (file_exists($inbox) || is_link($inbox)) {
            $text = Integrity::readText($inbox);
            return $text === null || strlen($text) > self::MANIFEST_BYTES ? [null, 'manifest-broken', true] : [$text, null, true];
        }
        return [...$this->get(rtrim($this->source, '/') . '/latest/download/' . self::MANIFEST, self::MANIFEST_BYTES), false];
    }

    /** The inbox's release taken away: its manifest, and its package (by its name, when known). */
    private function clearInbox(?string $package): void
    {
        foreach (array_filter([self::MANIFEST, $package]) as $name) {
            $file = $this->dir() . '/' . self::INBOX . '/' . $name;
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * The package's bytes, or why not: the inbox's first, when it is the one the manifest names (else
     * it is taken away and the releases used: a file left there must not stop the updates for good).
     * Bytes other than the manifest's (more, fewer, others: a transfer cut short, a bad mirror) are
     * "transfer", tried again later (the security review of 2026-12-11).
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function packageBytes(array $manifest): array
    {
        $inbox = $this->dir() . '/' . self::INBOX . '/' . $manifest['package'];
        if (file_exists($inbox) || is_link($inbox)) {
            $bytes = !is_link($inbox) && is_file($inbox) && filesize($inbox) === $manifest['bytes'] ? @file_get_contents($inbox) : false;
            if (is_string($bytes) && hash_equals($manifest['sha256'], hash('sha256', $bytes))) {
                return [$bytes, null];
            }
            @unlink($inbox);
        }
        [$bytes, $why] = $this->get(rtrim($this->source, '/') . '/download/v' . $manifest['version'] . '/' . $manifest['package'], $manifest['bytes']);
        return [$bytes, $why === 'too-large' ? 'transfer' : $why];
    }

    /**
     * The bytes at $url, at most $max of them, following GitHub's redirects (https only, but for this
     * computer's http in the tests); or why not: "no-http" (neither cURL nor allow_url_fopen),
     * "network", "http" (an answer other than 200), "too-large".
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function get(string $url, int $max): array
    {
        $local = preg_match('#^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?/#', $url) === 1;
        if (!$local && !str_starts_with($url, 'https://')) {
            return [null, 'network'];
        }
        $agent = 'WebGenEngine/' . $this->version;
        $how = $this->http ?? (function_exists('curl_init') ? 'curl' : 'stream');
        if ($how === 'curl' && function_exists('curl_init')) {
            $body = '';
            $over = false;
            $h = curl_init($url);
            $protocols = $local ? CURLPROTO_HTTP : CURLPROTO_HTTPS;
            curl_setopt_array($h, [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_PROTOCOLS => $protocols,
                CURLOPT_REDIR_PROTOCOLS => $protocols,
                CURLOPT_CONNECTTIMEOUT => min(15, $this->fetchSeconds),
                CURLOPT_TIMEOUT => $this->fetchSeconds,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => $agent,
                CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$body, &$over, $max): int {
                    if (strlen($body) + strlen($chunk) > $max) {
                        $over = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $done = curl_exec($h);
            $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            if (PHP_VERSION_ID < 80500) {
                curl_close($h);
            }
            if ($over) {
                return [null, 'too-large'];
            }
            if ($done === false) {
                return [null, 'network'];
            }
            return $status === 200 ? [$body, null] : [null, 'http'];
        }
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            return [null, 'no-http'];
        }
        // The whole fetch has fetchSeconds (the stream's own timeout is for each read only): read in
        // pieces, given up once the time is past (the security review of 2026-12-11).
        $until = microtime(true) + $this->fetchSeconds;
        $context = stream_context_create([
            'http' => ['follow_location' => 1, 'max_redirects' => 6, 'timeout' => min(60, $this->fetchSeconds), 'user_agent' => $agent, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            return [null, 'network'];
        }
        $body = '';
        while (!feof($stream) && strlen($body) <= $max) {
            $left = $until - microtime(true);
            if ($left <= 0) {
                fclose($stream);
                return [null, 'network'];
            }
            stream_set_timeout($stream, max(1, (int) ceil($left)));
            $piece = fread($stream, 65_536);
            if ($piece === false || ($piece === '' && (stream_get_meta_data($stream)['timed_out'] ?? false))) {
                fclose($stream);
                return [null, 'network'];
            }
            $body .= $piece;
        }
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        // The last answer's status line (each redirect adds its own).
        $status = 0;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+([0-9]{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        if (strlen($body) > $max) {
            return [null, 'too-large'];
        }
        return $status === 200 ? [$body, null] : [null, 'http'];
    }

    // ------------------------------------------------------------ cron

    /**
     * Cron's part (operations.md §1): a new version on trial checked and kept, or the one before put
     * back; a trial that ended with the version before running again settled; once a day a look for
     * a new version, and the switch to it when the policy says so or an admin asked. It never throws:
     * what went wrong is in the record (never in cron's errors, printed every five minutes).
     *
     * @return array<string, mixed>
     */
    public function cronStep(): array
    {
        try {
            $report = [];
            if ($this->trialFile() !== null) {
                $report = $this->trialStep();
                // A trial that failed its check and may not go back ("stuck") holds no newer version
                // off: what follows looks and switches as ever (the third review of 2026-12-11).
                if (!isset($report['stuck'])) {
                    // A trial does not hold the daily look off (a trial that never ends must not stop the
                    // updates being looked for: the security review of 2026-12-11); nothing is switched to meanwhile.
                    $state = $this->state();
                    if ($this->keys !== [] && $this->policy !== 'off' && ($state['checkedAt'] === null || ($this->now)() - (int) $state['checkedAt'] >= self::CHECK_EVERY_MS)) {
                        $checked = $this->check('cron');
                        $report['checked'] = $checked['ok'] ? 'ok' : $checked['reason'];
                    }
                    return ['update' => $report];
                }
            }
            $settled = $this->settle();
            if ($settled !== null) {
                $report['settled'] = $settled;
            }
            // The version folders neither running nor kept to go back to (after a rollback, say), and
            // the copies of a self-check left by a run that was stopped (none runs while the lock is
            // held), with the tables of its throwaway prefix on MySQL.
            if (is_dir($this->kit . '/' . Integrity::VERSIONS) || glob($this->dir() . '/check-*', GLOB_ONLYDIR) !== [] || is_file($this->dir() . '/' . self::CHECK_PREFIXES)) {
                $pruned = $this->locked(function (): array {
                    foreach (glob($this->dir() . '/check-*', GLOB_ONLYDIR) ?: [] as $left) {
                        self::removeTree($left);
                    }
                    $this->sweepChecks();
                    return ['ok' => true, 'pruned' => $this->prune()];
                });
                if (($pruned['pruned'] ?? []) !== []) {
                    $report['pruned'] = $pruned['pruned'];
                }
            }
            if ($this->keys === [] || $this->policy === 'off') {
                return $report === [] ? [] : ['update' => $report];
            }
            $state = $this->state();
            $now = ($this->now)();
            // An admin's request looks again (the manifest kept may be old), but not more than once an hour.
            $requested = is_array($state['requested']);
            $since = $state['checkedAt'] === null ? null : $now - (int) $state['checkedAt'];
            if ($since === null || $since >= self::CHECK_EVERY_MS || ($requested && $since >= self::RETRY_MS)) {
                $checked = $this->check('cron');
                $report['checked'] = $checked['ok'] ? 'ok' : $checked['reason'];
                $state = $this->state();
            }
            if ($this->wanted($state)) {
                $report['applied'] = $this->apply();
            }
            return $report === [] ? [] : ['update' => $report];
        } catch (\Throwable $e) {
            // A server's error by its number alone in cron's report (Db::errorShown: its words name the user and the host).
            return ['update' => ['error' => Db::errorShown($e)]];
        }
    }

    // Whether cron switches now: a newer version, asked for by an admin, or one the policy takes by
    // itself that has not gone back before. A failure that may pass is tried again an hour later, then
    // two, four, … hours (a day at most) after each that failed in a row (the second review of 2026-12-11).
    private function wanted(array $state): bool
    {
        $latest = is_array($state['latest']) ? (string) $state['latest']['version'] : null;
        if ($latest === null || version_compare($latest, $this->version, '<=')) {
            return false;
        }
        $asked = ($state['requested']['version'] ?? null) === $latest;
        if (!$asked && (isset($state['failed'][$latest]) || !$this->autoFor($latest))) {
            return false;
        }
        $tried = $state['tried'];
        if (!is_array($tried) || ($tried['version'] ?? null) !== $latest) {
            return true;
        }
        $wait = min(self::CHECK_EVERY_MS, self::RETRY_MS * 2 ** (min(10, max(1, (int) ($tried['count'] ?? 1))) - 1));
        return ($this->now)() - (int) ($tried['at'] ?? 0) >= $wait;
    }

    /**
     * The command line's "--update": looks now and switches to the newest version, whatever the
     * policy (the operator asked), but for one that is not ready.
     *
     * @return array<string, mixed>
     */
    public function now(): array
    {
        if ($this->keys === []) {
            return ['ok' => false, 'reason' => 'not-ready'];
        }
        $this->settle();
        $checked = $this->check('command-line', true);
        if (!$checked['ok']) {
            return $checked;
        }
        $this->locked(function (): array {
            // Switched by cron since this run began (movedTo()): not asked for once more; apply() says "changed".
            if ($this->movedTo() !== null) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            $state = $this->state();
            if (is_array($state['latest'])) {
                $state['requested'] = ['version' => (string) $state['latest']['version'], 'by' => '#command-line', 'at' => ($this->now)()];
                $state['tried'] = null;
                $this->save($state);
            }
            return ['ok' => true];
        });
        return $this->apply();
    }

    // ------------------------------------------------------------ switching

    /**
     * Switches to the newest version found: fetched, checked, unpacked, backed up, tried, and named
     * in index.php. On the way, nothing the program running uses is touched; a version that cannot
     * be switched to is taken away again.
     *
     * @return array<string, mixed> ok and the version, or reason
     */
    public function apply(): array
    {
        return $this->locked(fn (): array => $this->applyLocked());
    }

    private function applyLocked(): array
    {
        $state = $this->state();
        $refuse = function (string $why, ?string $version, array $more = []) use (&$state): array {
            $now = ($this->now)();
            if ($version !== null) {
                // How many tries of this version in a row have failed (each failing as may pass): tried less often after.
                $count = ($state['tried']['version'] ?? null) === $version ? (int) ($state['tried']['count'] ?? 1) + 1 : 1;
                $state['tried'] = ['version' => $version, 'at' => $now, 'reason' => $why, 'count' => $count];
                if (!in_array($why, self::PASSING, true)) {
                    $state['failed'][$version] = ['at' => $now, 'reason' => $why];
                    $state['requested'] = null;
                }
                $this->event($state, 'refused', ['version' => $version, 'reason' => $why] + $more);
            }
            $this->save($state);
            return ['ok' => false, 'reason' => $why] + $more;
        };
        // Not while a version is on trial, but for one stuck (failed its check, may not go back): a newer one may end that.
        $onTrial = $this->trialFile();
        if ($onTrial !== null && !$onTrial['stuck']) {
            return ['ok' => false, 'reason' => 'trial'];
        }
        // Switched by another since this run began (the operator's --update while cron ran): nothing of
        // that version's failed here, and nothing is said of it.
        if ($this->movedTo() !== null) {
            return ['ok' => false, 'reason' => 'changed'];
        }
        // The signed manifest checked again, as kept by the last look.
        $signed = Integrity::readText($this->dir() . '/' . self::MANIFEST);
        [$manifest, $why] = $signed === null ? [null, 'manifest-broken'] : self::open($signed, $this->keys);
        if ($manifest === null) {
            return $refuse($why, null);
        }
        $version = $manifest['version'];
        if (version_compare($version, $this->version, '<=')) {
            return ['ok' => false, 'reason' => 'up-to-date'];
        }
        foreach ([PHP_VERSION, $this->webPhp ?? $state['webPhp']] as $php) {
            if (is_string($php) && version_compare($php, $manifest['minPhp'], '<')) {
                return $refuse('php', $version, ['minPhp' => $manifest['minPhp']]);
            }
        }
        $index = $this->index === null ? null : Integrity::readText($this->index);
        if ($index === null || !$this->namesProgram()) {
            return $refuse('index', $version);
        }
        [$bytes, $why] = $this->packageBytes($manifest);
        if ($bytes === null) {
            return $refuse($why, $version);
        }
        // Other bytes than the manifest names: a transfer cut short or a bad mirror, tried again later.
        if (strlen($bytes) !== $manifest['bytes'] || !hash_equals($manifest['sha256'], hash('sha256', $bytes))) {
            return $refuse('transfer', $version);
        }
        [$files, $template, $why] = self::unpackable($bytes, $manifest);
        if ($files === null) {
            return $refuse($why, $version);
        }
        // The editor's block of the public folder's .htaccess must be the new version's already: this
        // switch writes index.php only (another block is an update to make by hand, updates.md §5).
        $public = dirname($this->index);
        if (Integrity::block((string) Integrity::readText($public . '/.htaccess')) !== Integrity::block($template['.htaccess'])) {
            return $refuse('htaccess', $version);
        }
        $folder = $this->kit . '/' . Integrity::VERSIONS . '/' . $version . '-' . bin2hex(random_bytes(4));
        $wrote = $this->unpack($folder, $files, $signed);
        if ($wrote !== null) {
            self::removeTree($folder);
            return $refuse($wrote, $version);
        }
        $line = $this->newHomeLine($index, $folder);
        $next = $line === null ? null : self::withHomeLine($template['index.php'], $line);
        if ($next === null) {
            self::removeTree($folder);
            return $refuse('index', $version);
        }
        // A backup of the data as it is, which the self-check opens a copy of (and an admin may put back).
        $backup = $this->takeBackup();
        if (is_string($backup) && !str_starts_with($backup, 'id:')) {
            self::removeTree($folder);
            return $refuse($backup, $version);
        }
        $backupId = is_string($backup) ? substr($backup, 3) : null;
        // The backup's digest as it was taken, before the self-check copies it (the trial is tried on
        // it later as this digest says), and again after: a backup changed in the data folder meanwhile
        // is no ground to switch on, nor to judge the version by (the third review of 2026-12-11).
        $digest = $this->backupDigest($backupId);
        $tried = $this->selfCheck(self::withHomeLine($template['index.php'], '$home = ' . var_export((string) realpath($folder), true) . ';'), $backupId, $version);
        if ($this->backupDigest($backupId) !== $digest) {
            self::removeTree($folder);
            return $refuse('backup-changed', $version);
        }
        if ($tried['ok'] === false) {
            self::removeTree($folder);
            return $refuse('self-check', $version, ['output' => $tried['output']]);
        }
        // A check that should be possible here but could not be made ready, or that the server's limits
        // stopped: not switched to untried; again later.
        if ($tried['ok'] === null && in_array($tried['why'] ?? null, ['prepare', 'resources'], true) && $backupId !== null) {
            self::removeTree($folder);
            return $refuse($tried['why'] === 'resources' ? 'resources' : 'write', $version);
        }
        // The switch: what to put back first (index.php as it is now, only when it is the running
        // program's own as its list says: what is put back is checked the same way), the trial, then index.php.
        $now = ($this->now)();
        $beforeJson = json_encode(['index' => $index, 'dir' => (string) realpath($this->program), 'version' => $this->version, 'at' => $now], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        // Checked as the new version will check it: back to the kit as made, an index.php its signed list names.
        if (Integrity::beforeProblem($beforeJson, $this->kit, $this->index, $this->listFor(...), Integrity::indexesOf(Integrity::listOf($files[Integrity::LIST_FILE]))) !== null) {
            self::removeTree($folder);
            // The kit as made with its index.php as its own list says, which the new version does not
            // know ("template": the release lacks it, no one changed it), or an index.php changed ("index").
            $asMade = $this->programIsKit() && hash_equals((string) ($this->listFor((string) realpath($this->kit))['public']['index.php']['sha256'] ?? '-'), hash('sha256', Integrity::homeLine($index)));
            return $refuse($asMade ? 'template' : 'index', $version);
        }
        // The trial beside the version (WebGenEngine's folder): its start, and the backup it is tried on
        // with that backup's digest (a backup changed in the data folder since is not tried on).
        $trialJson = json_encode(['version' => $version, 'since' => $now, 'backup' => $backupId, 'digest' => $digest], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (!self::put($folder . '/before.json', $beforeJson)
            || !self::put($folder . '/trial.json', $trialJson)
            || !self::writeIndex($this->index, $next)) {
            self::removeTree($folder);
            return $refuse('write', $version);
        }
        // The trial of the version left (one stuck) is over: a trial.json is only ever the one the
        // state's switch names (the check of the files tells of any other).
        if (!$this->programIsKit()) {
            @unlink($this->program . '/trial.json');
        }
        $state['trial'] = ['version' => $version, 'dir' => (string) realpath($folder), 'folder' => Integrity::VERSIONS . '/' . basename($folder), 'from' => $this->version, 'since' => $now, 'backup' => $backupId, 'checked' => $tried['ok'] === true ? 'before' : 'skipped'];
        $state['requested'] = null;
        $state['tried'] = null;
        // A release put in the inbox, used now: taken away, so it does not hold the next ones off.
        $this->clearInbox($manifest['package']);
        $this->event($state, 'applied', ['version' => $version, 'from' => $this->version] + ($tried['ok'] === null ? ['selfCheck' => 'skipped'] : []));
        $this->save($state);
        return ['ok' => true, 'version' => $version] + ($tried['ok'] === null ? ['selfCheck' => 'skipped'] : []);
    }

    /**
     * The package's files, once all of it is found as its signed list says: [files by their paths in
     * the version folder, the public folder's two templates, null], or [null, null, why].
     *
     * @return array{0: array<string, string>|null, 1: array<string, string>|null, 2: string|null}
     */
    private static function unpackable(string $bytes, array $manifest): array
    {
        try {
            $entries = Zip::read($bytes);
            $files = [];
            $template = [];
            foreach ($entries as $e) {
                if ($e['dir']) {
                    continue;
                }
                $name = $e['name'];
                if ($name === null) {
                    return [null, null, 'package-broken'];
                }
                $rel = str_starts_with($name, 'program/') ? substr($name, 8) : null;
                // Never the update's own files (but the list), the operator's settings.php, nor the data's.
                $notOurs = $rel !== null && $rel !== Integrity::LIST_FILE
                    && (in_array($rel, [...Integrity::VERSION_FILES, ...Integrity::OPERATOR], true) || str_starts_with($rel, 'data/'));
                if (in_array($name, ['public/index.php', 'public/.htaccess'], true)) {
                    $template[substr($name, 7)] = Zip::extract($bytes, $e);
                } elseif ($rel !== null && !$notOurs) {
                    $files[$rel] = Zip::extract($bytes, $e);
                } else {
                    return [null, null, 'package-broken'];
                }
            }
        } catch (ZipError) {
            return [null, null, 'package-broken'];
        }
        $listText = $files[Integrity::LIST_FILE] ?? null;
        if ($listText === null || count($template) !== 2 || !hash_equals($manifest['checksums'], hash('sha256', $listText))) {
            return [null, null, 'package-hash'];
        }
        $list = Integrity::listOf($listText);
        if ($list === null || count($list['home']) !== count($files) - 1) {
            return [null, null, 'package-hash'];
        }
        foreach ($list['home'] as $rel => $sha) {
            if (!isset($files[$rel]) || !hash_equals($sha, hash('sha256', $files[$rel]))) {
                return [null, null, 'package-hash'];
            }
        }
        // The two templates as the list names them: index.php but for its one line, the block.
        if (preg_match_all(self::HOME_LINE, $template['index.php']) !== 1
            || !hash_equals((string) ($list['public']['index.php']['sha256'] ?? ''), hash('sha256', Integrity::homeLine($template['index.php'])))
            || !hash_equals((string) ($list['public']['.htaccess']['sha256'] ?? ''), hash('sha256', (string) Integrity::block($template['.htaccess'])))) {
            return [null, null, 'package-hash'];
        }
        return [$files, $template, null];
    }

    // Writes a version's files into its new folder, each read back; null, or why not.
    private function unpack(string $folder, array $files, string $signed): ?string
    {
        $versions = dirname($folder);
        if ((is_link($versions) || (!is_dir($versions) && !@mkdir($versions, 0775, true))) || file_exists($folder) || !@mkdir($folder, 0775)) {
            return 'write';
        }
        $need = array_sum(array_map('strlen', $files));
        $free = @disk_free_space($versions);
        if (is_float($free) && $free < 2 * $need) {
            return 'disk';
        }
        foreach ($files as $rel => $content) {
            $path = $folder . '/' . $rel;
            if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0775, true)) {
                return 'write';
            }
            if (@file_put_contents($path, $content) !== strlen($content) || hash_file('sha256', $path) !== hash('sha256', $content)) {
                return 'write';
            }
        }
        return self::put($folder . '/' . self::MANIFEST, $signed) ? null : 'write';
    }

    /**
     * Whether index.php's one line names the program running (else it is not WebGenEngine's to
     * write: the operator changed it, or another kit runs).
     */
    private function namesProgram(): bool
    {
        $named = $this->named();
        return $named !== false && $named === realpath($this->program);
    }

    /**
     * The folder index.php's one line names, read from the file as it is now; false for none. It is
     * not always the program running: PHP's opcode cache may go on running index.php as it was for a
     * while after a switch (opcache.revalidate_freq, 2 seconds unless the server says otherwise), so a
     * request then still runs the version before.
     */
    private function named(): string|false
    {
        $text = $this->index === null ? null : Integrity::readText($this->index);
        if ($text === null || preg_match_all(self::HOME_LINE, str_replace("\r\n", "\n", $text), $m) !== 1) {
            return false;
        }
        $path = $m[1][0] !== '' ? dirname($this->index) . $m[2][0] : $m[2][0];
        return realpath($path);
    }

    /**
     * The other program of this kit (WebGenEngine's folder as made, or a version's) index.php names now,
     * when it is not the one running: switched, or put back, since this run or request began (named()).
     * Null when it names the one running, or anything else (changed by hand, not found).
     */
    private function movedTo(): ?string
    {
        $named = $this->named();
        if ($named === false || $named === realpath($this->program)) {
            return null;
        }
        return $named === realpath($this->kit) ? $named : $this->versionDir($named);
    }

    // The line that names $folder, in the form index.php names the program now: from beside index.php
    // (__DIR__ . '/../wge-…/versions/…'), or the whole path.
    private function newHomeLine(string $index, string $folder): ?string
    {
        if (preg_match_all(self::HOME_LINE, str_replace("\r\n", "\n", $index), $m) !== 1) {
            return null;
        }
        $kitPath = $this->programIsKit() ? $m[2][0] : (string) preg_replace('#/' . Integrity::VERSIONS . '/[^/]+$#D', '', $m[2][0]);
        $path = $kitPath . '/' . Integrity::VERSIONS . '/' . basename($folder);
        $line = '$home = ' . $m[1][0] . "'" . $path . "';";
        $resolved = $m[1][0] !== '' ? dirname((string) $this->index) . $path : $path;
        return preg_match(self::HOME_LINE, $line) === 1 && realpath($resolved) === realpath($folder) ? $line : null;
    }

    /** $template with its one line naming the program made $line; null when it has not one. */
    private static function withHomeLine(string $template, string $line): ?string
    {
        $template = str_replace("\r\n", "\n", $template);
        return preg_match_all(self::HOME_LINE, $template) === 1 ? (string) preg_replace_callback(self::HOME_LINE, static fn (): string => $line, $template) : null;
    }

    /** index.php written whole: another file beside it, renamed over it. */
    private static function writeIndex(string $index, string $content): bool
    {
        // A name the editor's block refuses (it starts with "."), and no script's.
        $part = dirname($index) . '/.wge-index-' . bin2hex(random_bytes(6));
        if (@file_put_contents($part, $content) !== strlen($content) || !@rename($part, $index)) {
            @unlink($part);
            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($index, true);
        }
        return true;
    }

    // A backup for the switch: "id:<id>", or why not ("busy", "backup"); null when there are no backups here.
    private function takeBackup(): ?string
    {
        if ($this->backups === null) {
            return null;
        }
        $lock = $this->backups->lock();
        if ($lock === null) {
            return 'busy';
        }
        try {
            return 'id:' . $this->backups->take('update')['id'];
        } catch (\Throwable $e) {
            error_log('wge: update: the backup before the switch: ' . $e->getMessage());
            return 'backup';
        } finally {
            $this->backups->unlock($lock);
        }
    }

    /**
     * Tries a version in a PHP process of its own, through $index (index.php naming it): it loads,
     * opens a copy of the backup's data and writes the site's pages into a folder of the check's own
     * ("--self-check"). ok null: not tried, and why: "unavailable" (no PHP program to run, proc_open
     * turned off, no backups here) or "prepare" (the copy could not be made: not the version's fault).
     *
     * @return array{ok: bool|null, output: string, why?: string}
     */
    private function selfCheck(?string $index, ?string $backup, string $version): array
    {
        if ($this->php === null || $this->backups === null || !function_exists('proc_open')) {
            return ['ok' => null, 'output' => '', 'why' => 'unavailable'];
        }
        if ($index === null || $backup === null) {
            return ['ok' => null, 'output' => '', 'why' => 'prepare'];
        }
        // Tables of a throwaway prefix a self-check stopped on its way left on MySQL: taken away first.
        $this->sweepChecks();
        $dir = $this->dir() . '/check-' . bin2hex(random_bytes(6));
        $prefix = null;
        try {
            // A backup whose pictures are still being copied is <id>.partial/ (its database is whole).
            $from = $this->backups->dir() . '/' . $backup;
            $from = is_dir($from) ? $from : $from . '.partial';
            // Its database: SQLite's file copied, or its tables as rows (MySQL's backups; mysql.md
            // §4.2), which the version fills a database of its own with (--rows): SQLite's file made
            // new in the check's data folder, or on MySQL tables of a throwaway prefix (--db-prefix),
            // noted before they are made and taken away after, whatever the check did.
            $rows = $this->backups->rowsOf($backup);
            $more = [];
            if (!@mkdir($dir . '/data', 0775, true) || !@mkdir($dir . '/site', 0775, true)
                || ($rows === null ? !@copy($from . '/wge.sqlite', $dir . '/data/wge.sqlite') : !@mkdir($dir . '/rows/tables', 0775, true) || !self::copyTree($rows['dir'], $dir . '/rows/tables') || !self::put($dir . '/rows/manifest.json', json_encode($rows['manifest'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"))
                || !self::copyTree($from . '/data', $dir . '/data') || @file_put_contents($dir . '/index.php', $index) !== strlen($index)) {
                return ['ok' => null, 'output' => 'the copy of the data could not be made', 'why' => 'prepare'];
            }
            if ($rows !== null) {
                $more[] = '--rows=' . $dir . '/rows';
                if ($this->database !== null) {
                    $prefix = MysqlDb::throwawayPrefix();
                    if (!$this->noteCheckPrefix($prefix, true)) {
                        $prefix = null;
                        return ['ok' => null, 'output' => 'the throwaway prefix could not be noted', 'why' => 'prepare'];
                    }
                    $more[] = '--db-prefix=' . $prefix;
                }
            }
            // What stops it is logged to its standard error (index.php turns the display off), its
            // traces without their arguments (a connection's host and user would be among them).
            return $this->run([$this->php, '-d', 'log_errors=1', '-d', 'error_log=', '-d', 'zend.exception_ignore_args=1', $dir . '/index.php', '--self-check', $dir . '/data', $dir . '/site', ...$more], $version);
        } finally {
            self::removeTree($dir);
            if ($prefix !== null && MysqlDb::dropThrowaway($this->database, $prefix)) {
                $this->noteCheckPrefix($prefix, false);
            }
        }
    }

    /**
     * The throwaway prefixes noted (CHECK_PREFIXES): $prefix added ($add) or taken out. False when the
     * note could not be written (then no table of it is made).
     */
    private function noteCheckPrefix(string $prefix, bool $add): bool
    {
        $noted = array_values(array_filter($this->checkPrefixes(), static fn (string $p): bool => $p !== $prefix));
        if ($add) {
            $noted[] = $prefix;
        }
        $file = $this->dir() . '/' . self::CHECK_PREFIXES;
        if ($noted === []) {
            return !is_file($file) || @unlink($file);
        }
        return self::put($file, json_encode($noted, JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return list<string> the throwaway prefixes noted, each of their form (MysqlDb::THROWAWAY) */
    private function checkPrefixes(): array
    {
        $noted = json_decode((string) Integrity::readText($this->dir() . '/' . self::CHECK_PREFIXES), true);
        return is_array($noted) ? array_values(array_filter($noted, static fn (mixed $p): bool => is_string($p) && preg_match(MysqlDb::THROWAWAY, $p) === 1)) : [];
    }

    /**
     * The tables of the throwaway prefixes noted, taken away (a self-check stopped on its way, the
     * server down while it was taken away): each prefix taken out of the note once none is left. Only
     * the prefixes noted, never another table: the site's own prefix and any other are refused by
     * MysqlDb::dropThrowaway too. Never throws. The caller holds the updates' lock.
     */
    private function sweepChecks(): void
    {
        if ($this->database === null) {
            return;
        }
        foreach ($this->checkPrefixes() as $prefix) {
            if (MysqlDb::dropThrowaway($this->database, $prefix)) {
                $this->noteCheckPrefix($prefix, false);
            }
        }
    }

    /**
     * The self-check's own database filled from a backup's rows (--rows; mysql.md §4.2): $db is the
     * new version's, empty (SQLite's file made new, or MySQL's tables of a throwaway prefix), and
     * the rows go in as an import puts them (Backups::import: checked whole first, every table the
     * version knows). Null when they are in; else why not, and whether it is the version's
     * failure: rows it cannot read back or does not know fail it ("prepared" true); the server
     * refusing them (its limits, a full disk) does not ("prepared" false, NOT_PREPARED).
     *
     * @return array{prepared: bool, reason: string}|null
     */
    public static function fillCheck(\PDO $db, string $rows): ?array
    {
        $done = Backups::import($db, $rows, false);
        return $done['ok'] ? null : ['prepared' => empty($done['failed']) || !self::serverWouldNot((string) ($done['reason'] ?? '')), 'reason' => 'the backup\'s rows could not be put in: ' . (string) ($done['reason'] ?? '')];
    }

    /**
     * Whether a database's error (its words, as PDO gives them) is the server's own condition, not
     * what a version did: MySQL's or MariaDB's limits of connections (1040, 1203, 1226), not reached
     * or gone (2002, 2003, 2005, 2006, 2013), a lock waited for too long (1205), out of room or
     * memory (1021, 1037, 1038, 1041, 1114); SQLite's full disk (13). Only those make a self-check
     * "not prepared" (NOT_PREPARED); anything else a version's open or rows run into fails it.
     */
    public static function serverWouldNot(string $words): bool
    {
        // The number read as the layer reads it, one way (mysql.md §6.3).
        return in_array(MysqlDb::errorNumberIn($words), [1040, 1203, 1226, 2002, 2003, 2005, 2006, 2013, 1205, 1021, 1037, 1038, 1041, 1114], true)
            || preg_match('/General error: 13 database or disk is full/', $words) === 1;
    }

    // Runs the self-check (no shell: the command as a list), at most SELF_CHECK_SECONDS.
    private function run(array $command, string $version): array
    {
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return ['ok' => null, 'output' => ''];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $until = microtime(true) + self::SELF_CHECK_SECONDS;
        $tooLong = false;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) > 0) {
                foreach ($read as $pipe) {
                    $out .= (string) fread($pipe, 65_536);
                }
                $out = substr($out, -20_000);
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
            if (microtime(true) > $until) {
                proc_terminate($process, 9);
                $out .= "\nwge: the self-check took too long and was stopped";
                $tooLong = true;
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $ok = $code === 0 && str_contains($out, 'wge: self-check ok ' . $version . ' ');
        $shown = self::shown(substr($out, -2000));
        // Stopped by the server's limits of memory or time: not the version's failure (tried again later).
        // Only this check's own time, or PHP's fatal line for them with its exit code 255.
        if (!$ok && ($tooLong || ($code === 255 && preg_match(self::LIMITS, $out) === 1))) {
            return ['ok' => null, 'output' => $shown, 'why' => 'resources'];
        }
        // Its copy of the data could not be made ready (its database, mysql.md §4.2): not the version's failure either.
        if (!$ok && $code === self::NOT_PREPARED_CODE && str_contains($out, self::NOT_PREPARED)) {
            return ['ok' => null, 'output' => $shown, 'why' => 'prepare'];
        }
        return ['ok' => $ok, 'output' => $shown];
    }

    // ------------------------------------------------------------ the trial

    // A cron run of the new version on trial: its self-check again, through index.php as it is now
    // (once), then kept after TRIAL_MS; a self-check that fails puts the version before back. What the
    // trial is (its start, its backup and that backup's digest, whether it is stuck) is the version's
    // own trial.json's, in WebGenEngine's folder, not the data folder's state (the second review of 2026-12-11).
    private function trialStep(): array
    {
        $done = $this->locked(function (): array {
            $state = $this->state();
            $file = $this->trialFile() ?? ['version' => $this->version, 'since' => ($this->now)(), 'backup' => null, 'digest' => null, 'stuck' => false];
            $folder = Integrity::VERSIONS . '/' . basename((string) realpath($this->program));
            // A trial.json the state does not name as the switch wrote it is a trial all the same (the
            // data folder's state does not end one), marked "found": the check of the files tells of
            // it (switchedTrial(), the third review of 2026-12-11).
            $trial = is_array($state['trial']) && ($state['trial']['folder'] ?? null) === $folder
                ? $state['trial']
                : ['version' => $this->version, 'dir' => (string) realpath($this->program), 'folder' => $folder, 'checked' => 'skipped', 'found' => true];
            // Its start: trial.json's (the state's only when earlier: a trial may end, never last on).
            $trial['since'] = min($file['since'], is_int($trial['since'] ?? null) ? $trial['since'] : $file['since']);
            // Failed its check and may not go back: an admin decides (keep(), or going back once it may); never kept by itself.
            // Only trial.json says so (the data folder's state could hold any version up by it).
            if ($file['stuck']) {
                $state['trial'] = ['stuck' => true] + $trial;
                $this->save($state);
                return ['ok' => true, 'stuck' => $this->version];
            }
            if (empty($trial['tried']) && $this->index !== null) {
                // index.php as it is now, naming this program by its whole path (the check runs it from elsewhere).
                $live = Integrity::readText($this->index);
                $index = $live === null ? null : self::withHomeLine($live, '$home = ' . var_export((string) realpath($this->program), true) . ';');
                // The backup the switch took, only as it was then (one changed in the data folder since is not tried on).
                $backup = $file['backup'] !== null && $file['digest'] !== null && $this->backupDigest($file['backup']) === $file['digest'] ? $file['backup'] : null;
                $tried = $this->selfCheck($index, $backup, $this->version);
                // Changed while it was copied (or after): not tried on as the switch took it, so not the version's failure.
                if ($backup !== null && $this->backupDigest($backup) !== $file['digest']) {
                    $tried = ['ok' => null, 'output' => '', 'why' => 'backup-changed'];
                }
                if ($tried['ok'] === false) {
                    return $this->wentBack($state, 'self-check', ['output' => $tried['output']]);
                }
                // Not tried (no copy to try it on, the server's limits): not the version's failure; its trial goes on without.
                $trial['checked'] = $tried['ok'] === true ? 'after' : 'skipped';
                $trial['tried'] = true;
            }
            $state['trial'] = $trial;
            if (($this->now)() - (int) $trial['since'] < self::TRIAL_MS) {
                $this->save($state);
                return ['ok' => true, 'trial' => $this->version];
            }
            // Kept: said in the state first, then trial.json taken away, so the guard in index.php (which
            // acts only while the state names this trial) never puts the version before back after it.
            $state['trial'] = null;
            $this->event($state, 'kept', ['version' => $this->version, 'from' => (string) ($trial['from'] ?? '')]);
            $this->save($state);
            @unlink($this->program . '/trial.json');
            return ['ok' => true, 'kept' => $this->version, 'pruned' => $this->prune()];
        });
        return $done;
    }

    // The version on trial gives way: index.php as it was before the switch, checked as an admin's
    // going back is (before.json the switch's own, the version before as its list says). When it may
    // not be gone back to, it stays, said in the history.
    private function wentBack(array $state, string $why, array $more): array
    {
        [$previous, $problem] = $this->previousOr(true);
        if ($previous === null || $this->index === null) {
            // Stuck: said beside the version (trial.json), so no later run keeps it by itself (an admin decides).
            $this->writeTrial(['stuck' => true]);
            $state['trial'] = array_merge(is_array($state['trial']) ? $state['trial'] : [], ['tried' => true, 'checked' => 'failed', 'stuck' => true]);
            $this->event($state, 'stuck', ['version' => $this->version, 'reason' => $problem ?? 'no-previous'] + $more);
            $this->save($state);
            return ['ok' => false, 'reason' => $problem ?? 'no-previous'];
        }
        if ($this->namesProgram() && !self::writeIndex($this->index, $previous['index'])) {
            return ['ok' => false, 'reason' => 'write'];
        }
        @unlink($this->program . '/trial.json');
        $state['trial'] = null;
        $state['failed'][$this->version] = ['at' => ($this->now)(), 'reason' => $why];
        $this->event($state, 'rolled-back', ['version' => $previous['version'], 'from' => $this->version, 'reason' => $why] + $more);
        $this->save($state);
        return ['ok' => true, 'rolledBack' => $this->version, 'reason' => $why];
    }

    /**
     * A trial that ended while the version before runs again (the guard in index.php put it back
     * after a fatal error, an admin, or the operator by hand): told in the history once, the version
     * marked so that it is not switched to by itself again, and its folder taken away. Null when
     * there is none, and unless index.php is seen to name the program running: the trial has not
     * ended when this request only runs the version before still (named()).
     */
    public function settle(): ?array
    {
        $state = $this->state();
        if (!is_array($state['trial']) || $this->trialFile() !== null) {
            return null;
        }
        $done = $this->locked(function (): array {
            $state = $this->state();
            $trial = $state['trial'];
            // By the folder's name in WebGenEngine's folder (the whole path may be another, the guard's way).
            if (!is_array($trial) || (!$this->programIsKit() && ($trial['folder'] ?? null) === Integrity::VERSIONS . '/' . basename((string) realpath($this->program)))) {
                return ['ok' => true];
            }
            if (!$this->namesProgram()) {
                return ['ok' => true];
            }
            $text = is_string($trial['folder'] ?? null) ? Integrity::readText($this->kit . '/' . $trial['folder'] . '/failed.json') : null;
            $failed = $text === null ? null : json_decode($text, true);
            $state['trial'] = null;
            $version = (string) ($trial['version'] ?? '');
            if (is_array($failed)) {
                $state['failed'][$version] = ['at' => ($this->now)(), 'reason' => 'error'];
                $this->event($state, 'rolled-back', ['version' => $this->version, 'from' => $version, 'reason' => 'error', 'error' => self::shown(sprintf('%s (%s, line %d)', (string) ($failed['message'] ?? ''), (string) ($failed['file'] ?? ''), (int) ($failed['line'] ?? 0)))]);
            } else {
                // index.php changed by hand (the operator put the version before back).
                $state['failed'][$version] ??= ['at' => ($this->now)(), 'reason' => 'reverted'];
                $this->event($state, 'reverted', ['version' => $this->version, 'from' => $version, 'by' => '#operator']);
            }
            $this->save($state);
            return ['ok' => true, 'settled' => $version, 'pruned' => $this->prune()];
        });
        return isset($done['settled']) ? $done : null;
    }

    /**
     * The version folders that are neither the program running nor the one its before.json names (as
     * it names it: one found changed is kept all the same, for an admin to look at), taken away. The one
     * kept still names in its own before.json the one before it, taken away here: no way back from it
     * any further, which the checks do not take for a change (Integrity::namesGone). None unless
     * index.php is seen to name the program running: without the folder it names, nothing would run at
     * all, and a request may still run the version before (named()). The next cron run tidies them.
     */
    private function prune(): array
    {
        if (!$this->namesProgram()) {
            return [];
        }
        $text = $this->programIsKit() ? null : Integrity::readText($this->program . '/before.json');
        $named = $text === null ? null : (json_decode($text, true)['dir'] ?? null);
        $keep = array_filter([realpath($this->program), is_string($named) && !str_contains($named, "\0") ? realpath($named) : false]);
        $versions = $this->kit . '/' . Integrity::VERSIONS;
        $gone = [];
        foreach (is_dir($versions) && !is_link($versions) ? (scandir($versions) ?: []) : [] as $name) {
            $path = $versions . '/' . $name;
            if (preg_match(self::FOLDER, $name) === 1 && !is_link($path) && is_dir($path) && !in_array(realpath($path), $keep, true)) {
                self::removeTree($path);
                $gone[] = $name;
            }
        }
        return $gone;
    }

    // ------------------------------------------------------------ files

    /** A file written whole: another beside it, renamed over it. */
    private static function put(string $file, string $content): bool
    {
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
            return false;
        }
        $part = $file . '.wge-' . bin2hex(random_bytes(4));
        if (@file_put_contents($part, $content) !== strlen($content) || !@rename($part, $file)) {
            @unlink($part);
            return false;
        }
        return true;
    }

    private static function copyTree(string $from, string $to): bool
    {
        if (!is_dir($from)) {
            return true;
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..' || is_link($from . '/' . $name)) {
                continue;
            }
            if (is_dir($from . '/' . $name)) {
                if ((!is_dir($to . '/' . $name) && !@mkdir($to . '/' . $name, 0775, true)) || !self::copyTree($from . '/' . $name, $to . '/' . $name)) {
                    return false;
                }
            } elseif (!@copy($from . '/' . $name, $to . '/' . $name)) {
                return false;
            }
        }
        return true;
    }

    /** A folder and all in it, links taken away as links (never followed). */
    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }

    // What a process said, for the history: the server's own paths left out (the screen shows it), and
    // a database server's error by its number alone, never its words (they name the user and the
    // host; Db::errorShown, line by line).
    private static function shown(string $text): string
    {
        $text = implode("\n", array_map(Db::errorShown(...), explode("\n", mb_scrub($text, 'UTF-8'))));
        $text = (string) preg_replace('#(?:[A-Za-z]:)?(?:/[^\s/\'"():]+)+/#', '…/', $text);
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    }
}
