<?php
// WebGenEngine's own files on a rental server, checked against the list the kit was made with
// (docs/design/security-status.md §4, requirements R6). tools/build-rental.php writes the list
// (checksums.json, listFor()) into the WebGenEngine folder; check() compares the files with it and
// looks for files that are not WebGenEngine's in its folders: the WebGenEngine folder ("home"),
// the public folder the editor is opened from ("public") and the data folder ("data"). Nothing is
// moved on its own: an admin moves a file found aside (quarantine()) and back (restore()). Where
// there is no list (php -S, the image behind a front, a kit made before the list), nothing is
// checked, and nothing is written.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Integrity
{
    /** The list, in the WebGenEngine folder. */
    public const LIST_FILE = 'checksums.json';
    /** The last check's result, in the data folder. */
    public const STATE_FILE = 'integrity.json';
    /** Files moved aside, in the data folder. */
    public const QUARANTINE = 'quarantine';
    /** Files of the WebGenEngine folder the operator writes: neither compared nor taken for strangers. */
    public const OPERATOR = ['settings.php'];
    /** Entries looked at, at most, in the three places together. */
    public const LOOK_AT = 20_000;
    /** What a finding and a file moved aside are called by. */
    public const ID = '[0-9a-f]{16}';

    /** Names a web server may run, the extension anywhere in the name (Apache's AddHandler runs x.php.jpg). */
    private const SCRIPT = '/\.(?:php[0-9]*|phtml|pht|phps|phar|cgi|pl|py|sh)(?:\.|$)/i';
    /** What a computer puts beside files it uploads: not counted, unless the name is a script's. */
    private const JUNK = ['.DS_Store', 'Thumbs.db', 'desktop.ini'];
    /** index.php's one line that says where the WebGenEngine folder is (README tells to change it). */
    private const HOME_LINE = '/^\$home = (?:__DIR__ \. )?\'[A-Za-z0-9._\/~-]*\';$/m';
    /** Files bigger than this are compared by their bytes only (no line ends put right). */
    private const READ_AT_MOST = 8_000_000;

    /** @var \Closure(): int */
    private \Closure $now;
    private int $budget = 0;

    public function __construct(
        /** The WebGenEngine folder (WGE_HOME) */
        private readonly string $home,
        /** The public folder the editor is opened from (index.php's); null when not known */
        private readonly ?string $public,
        /** The data folder */
        private readonly string $data,
        /** The published site's folder: never looked into here (it may have scripts of its own) */
        private readonly ?string $site = null,
        ?\Closure $now = null,
        /** Entries looked at, at most (LOOK_AT; the tests give fewer) */
        private readonly int $lookAt = self::LOOK_AT,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ the list (tools/build-rental.php)

    /**
     * The list of a kit just written: every file of the WebGenEngine folder by its path from it (not
     * settings.php, which the operator writes), and the public folder's two, compared by the parts
     * of them that are WebGenEngine's (security-status.md §4.1).
     *
     * @return array<string, mixed>
     */
    public static function listFor(string $home, string $public, ?int $at = null): array
    {
        $files = [];
        $stack = [''];
        while ($stack !== []) {
            $folder = array_pop($stack);
            foreach (scandir($home . ($folder === '' ? '' : '/' . $folder)) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $rel = $folder === '' ? $name : $folder . '/' . $name;
                if (is_dir($home . '/' . $rel)) {
                    $stack[] = $rel;
                } elseif ($rel !== self::LIST_FILE && !in_array($rel, self::OPERATOR, true)) {
                    $files[$rel] = (string) hash_file('sha256', $home . '/' . $rel);
                }
            }
        }
        ksort($files, SORT_STRING);
        return [
            'wge' => 'checksums',
            'v' => 1,
            'algorithm' => 'sha256',
            'made' => gmdate('Y-m-d\TH:i:s\Z', $at ?? time()),
            'home' => $files,
            'public' => [
                '.htaccess' => ['sha256' => hash('sha256', (string) self::block((string) file_get_contents($public . '/.htaccess'))), 'compare' => 'block'],
                'index.php' => ['sha256' => hash('sha256', self::homeLine((string) file_get_contents($public . '/index.php'))), 'compare' => 'home-line'],
            ],
            'operator' => self::OPERATOR,
        ];
    }

    /** The list as the kit's file has it. */
    public static function listJson(array $list): string
    {
        return json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** WebGenEngine's block of a .htaccess, from its first mark to its last (no line end after), or null. */
    public static function block(string $text): ?string
    {
        $text = str_replace("\r\n", "\n", $text);
        $begin = strpos($text, Htaccess::BEGIN);
        $end = $begin === false ? false : strpos($text, Htaccess::END, $begin);
        return $begin === false || $end === false ? null : substr($text, $begin, $end + strlen(Htaccess::END) - $begin);
    }

    /** index.php with its one line naming the WebGenEngine folder made "$home = '';" (as it is when not one). */
    public static function homeLine(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        return preg_match_all(self::HOME_LINE, $text) === 1 ? (string) preg_replace(self::HOME_LINE, "\$home = '';", $text) : $text;
    }

    /**
     * Whether settings.php is settings only: an array of plain values (strings, numbers, true, false,
     * null, __DIR__, joined with ".", chosen with "?:" or "??"), with dirname() and getenv() at most. Anything else would run
     * on every request, as it is required (§4.4).
     */
    public static function settingsAreValues(string $code): bool
    {
        try {
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (\Throwable) {
            return false;
        }
        $calls = ['dirname', 'getenv', '\dirname', '\getenv'];
        $words = ['true', 'false', 'null', 'directory_separator', '\directory_separator'];
        $plain = [T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_RETURN, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_DIR, T_DOUBLE_ARROW, T_START_HEREDOC, T_END_HEREDOC, T_ENCAPSED_AND_WHITESPACE, T_COALESCE];
        $before = null;
        foreach ($tokens as $token) {
            if (is_string($token)) {
                if ($token === '(' && !(is_array($before) && (($before[0] === T_ARRAY) || in_array(strtolower($before[1]), $calls, true)))) {
                    return false;
                }
                // "?" and ":" choose between values (getenv('X') ?: 'y'), as "??" does.
                if (!in_array($token, ['[', ']', ',', ';', '.', '-', '(', ')', '?', ':'], true)) {
                    return false;
                }
            } elseif (in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                if (!in_array(strtolower($token[1]), [...$calls, ...$words], true)) {
                    return false;
                }
            } elseif ($token[0] !== T_ARRAY && !in_array($token[0], $plain, true)) {
                return false;
            }
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $before = $token;
            }
        }
        return true;
    }

    // ------------------------------------------------------------ checking

    /** Whether this place has a list to check with. */
    public function hasList(): bool
    {
        return is_file($this->home . '/' . self::LIST_FILE);
    }

    /** The last check's result as kept, or null. */
    public function latest(): ?array
    {
        $file = $this->data . '/' . self::STATE_FILE;
        $state = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($state) && ($state['v'] ?? null) === 1 && is_array($state['findings'] ?? null) ? $state : null;
    }

    /**
     * A check now, kept as the last one ($by says where it came from: "screen", "summary", "cron").
     * "none" when there is no list and none was ever checked with: then nothing is written.
     *
     * @return array<string, mixed>
     */
    public function check(string $by): array
    {
        $before = $this->latest();
        $text = $this->hasList() ? @file_get_contents($this->home . '/' . self::LIST_FILE) : null;
        $list = is_string($text) ? self::readList($text) : null;
        if ($text === null || $text === false) {
            // A list that was checked with before and is gone now: taking it away must not stop the checks.
            if ($before === null || ($before['list'] ?? null) === null) {
                return ['state' => 'none'];
            }
            return $this->keep($by, $before, $before['list'], null, 0, false, [$this->finding('home', self::LIST_FILE, 'list-missing')]);
        }
        $listHash = hash('sha256', $text);
        if ($list === null) {
            return $this->keep($by, $before, $listHash, null, 0, false, [$this->finding('home', self::LIST_FILE, 'list-broken')]);
        }
        $this->budget = $this->lookAt;
        $findings = [];
        $known = 0;
        // The WebGenEngine folder: every file listed, compared; any other file is a stranger.
        foreach ($list['home'] as $rel => $sha) {
            $known++;
            $state = $this->compare($this->home . '/' . $rel, $sha, 'file');
            if ($state !== 'same') {
                $findings[] = $this->finding('home', $rel, $state);
            }
        }
        $homeSkip = array_filter([$this->data, $this->site]);
        foreach ($this->walk($this->home, $homeSkip) as [$rel, $link]) {
            if (isset($list['home'][$rel]) || $rel === self::LIST_FILE || in_array($rel, self::OPERATOR, true)) {
                continue;
            }
            $name = basename($rel);
            $script = preg_match(self::SCRIPT, $name) === 1;
            if (!$script && (in_array($name, self::JUNK, true) || str_starts_with($name, '._'))) {
                continue;
            }
            $findings[] = $link ? $this->finding('home', $rel, 'link') : $this->finding('home', $rel, 'unknown', $this->kindOf($rel, $script, true));
        }
        // settings.php: the operator's, so not compared; but it runs, so it holds values only. (Read with
        // PHP's tokenizer; a server built without it is not told of this, rather than told always.)
        $settings = $this->home . '/settings.php';
        if (is_file($settings) && function_exists('token_get_all') && !self::settingsAreValues((string) @file_get_contents($settings))) {
            $findings[] = $this->finding('home', 'settings.php', 'settings');
        }
        // The editor's public folder: its index.php and .htaccess by their own parts; scripts and
        // what changes how PHP runs there are strangers (its other files are never served).
        if ($this->public !== null && is_dir($this->public)) {
            foreach ($list['public'] as $rel => $rule) {
                $known++;
                $state = $this->compare($this->public . '/' . $rel, $rule['sha256'], $rule['compare']);
                if ($state !== 'same') {
                    $findings[] = $this->finding('public', $rel, $state);
                }
            }
            foreach ($this->walk($this->public, array_filter([$this->home, $this->data, $this->site])) as [$rel, $link]) {
                if (isset($list['public'][$rel])) {
                    continue;
                }
                $kind = $this->strangerIn($this->public . '/' . $rel, $rel, false);
                if ($kind !== null) {
                    $findings[] = $link ? $this->finding('public', $rel, 'link') : $this->finding('public', $rel, 'unknown', $kind);
                }
            }
        }
        // The data folder: the people's files are not looked at; only what could run, or change
        // what is refused there.
        $dataSkip = array_filter([$this->data . '/' . self::QUARANTINE, $this->site]);
        $dataListed = $this->inside($this->data, $this->home) && isset($list['home'][$this->relative($this->home, $this->data) . '/.htaccess']);
        foreach ($this->walk($this->data, $dataSkip) as [$rel, $link]) {
            if ($rel === '.htaccess') {
                if (!$dataListed && !$link && !self::denies((string) @file_get_contents($this->data . '/.htaccess'))) {
                    $findings[] = $this->finding('data', $rel, 'changed');
                }
                continue;
            }
            $kind = $this->strangerIn($this->data . '/' . $rel, $rel, true);
            if ($kind !== null) {
                $findings[] = $link ? $this->finding('data', $rel, 'link') : $this->finding('data', $rel, 'unknown', $kind);
            }
        }
        $incomplete = $this->budget < 0;
        if ($incomplete) {
            $findings[] = $this->finding('home', '', 'incomplete');
        }
        return $this->keep($by, $before, $listHash, $list['made'], $known, $incomplete, $findings);
    }

    /**
     * The last check if it is younger than $maxAgeMs and made with the list there now, else a new one.
     *
     * @return array<string, mixed>
     */
    public function recent(int $maxAgeMs, string $by): array
    {
        $latest = $this->latest();
        $text = $this->hasList() ? @file_get_contents($this->home . '/' . self::LIST_FILE) : false;
        $listHash = is_string($text) ? hash('sha256', $text) : null;
        if ($latest !== null && $listHash !== null && ($latest['list'] ?? null) === $listHash && ($this->now)() - (int) $latest['at'] < $maxAgeMs) {
            return ['state' => 'checked'] + $latest;
        }
        return $this->check($by);
    }

    // ------------------------------------------------------------ moving aside and back (§5)

    /**
     * Moves a stranger the check finds now aside, into the data folder's quarantine under a name of its
     * own, never its own (so no web server runs it). Only an id the check gives now: no path is taken
     * from the request, so no file of the list, nor outside the three places, can be moved.
     *
     * @return array<string, mixed> ok, or reason
     */
    public function quarantine(string $id, string $actor): array
    {
        if (!$this->hasList()) {
            return ['ok' => false, 'reason' => 'no-list'];
        }
        return $this->locked(function () use ($id, $actor): array {
            $now = $this->check('quarantine');
            $found = null;
            foreach ($now['findings'] ?? [] as $f) {
                if ($f['id'] === $id && $f['kind'] === 'unknown') {
                    $found = $f;
                }
            }
            if ($found === null) {
                return ['ok' => false, 'reason' => 'no-finding'];
            }
            $file = $this->inPlace($found['scope'], $found['path']);
            if (!is_string($file)) {
                return ['ok' => false, 'reason' => $file['reason']];
            }
            if (!is_file($file) || is_link($file)) {
                return ['ok' => false, 'reason' => 'link'];
            }
            $dir = $this->quarantineDir();
            if ($dir === null) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            $qid = bin2hex(random_bytes(8));
            $record = [
                'v' => 1,
                'id' => $qid,
                'scope' => $found['scope'],
                'path' => $found['path'],
                'sha256' => (string) hash_file('sha256', $file),
                'bytes' => (int) filesize($file),
                'at' => ($this->now)(),
                'by' => $actor,
            ];
            if (!self::writeFile($dir . '/' . $qid . '.json', json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n")) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            if (!self::move($file, $dir . '/' . $qid . '.bin')) {
                @unlink($dir . '/' . $qid . '.json');
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            return ['ok' => true, 'quarantined' => self::shown($record), 'files' => $this->check('quarantine')];
        });
    }

    /**
     * Puts a file moved aside back where it was, only while nothing is there, its folder still is,
     * no link is on the way, and its bytes are those moved.
     *
     * @return array<string, mixed>
     */
    public function restore(string $qid, string $actor): array
    {
        // Nothing was ever moved aside: nothing to put back, and no folder made for it.
        if (preg_match('/^' . self::ID . '$/D', $qid) !== 1 || !is_file($this->data . '/' . self::QUARANTINE . '/' . $qid . '.json')) {
            return ['ok' => false, 'reason' => 'no-quarantine'];
        }
        return $this->locked(function () use ($qid, $actor): array {
            $dir = $this->data . '/' . self::QUARANTINE;
            $record = self::readRecord($dir . '/' . $qid . '.json');
            $kept = $dir . '/' . $qid . '.bin';
            if ($record === null || isset($record['restored']) || !is_file($kept) || is_link($kept)) {
                return ['ok' => false, 'reason' => 'no-quarantine'];
            }
            if (hash_file('sha256', $kept) !== $record['sha256']) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            $to = $this->inPlace($record['scope'], $record['path'], true);
            if (!is_string($to)) {
                return ['ok' => false, 'reason' => $to['reason']];
            }
            if (file_exists($to) || is_link($to)) {
                return ['ok' => false, 'reason' => 'occupied'];
            }
            if (!self::move($kept, $to)) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            $record['restored'] = ['at' => ($this->now)(), 'by' => $actor];
            self::writeFile($dir . '/' . $qid . '.json', json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            return ['ok' => true, 'restored' => self::shown($record), 'files' => $this->check('restore')];
        });
    }

    /**
     * The files moved aside and not put back, the newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function quarantined(): array
    {
        $out = [];
        foreach (glob($this->data . '/' . self::QUARANTINE . '/*.json') ?: [] as $file) {
            $record = self::readRecord($file);
            if ($record !== null && !isset($record['restored']) && basename($file) === $record['id'] . '.json') {
                $out[] = self::shown($record);
            }
        }
        usort($out, static fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);
        return $out;
    }

    // ------------------------------------------------------------ helpers

    /** The list read, or null when it is not one this version knows. */
    private static function readList(string $text): ?array
    {
        $list = json_decode($text, true);
        if (!is_array($list) || ($list['wge'] ?? null) !== 'checksums' || ($list['v'] ?? null) !== 1 || ($list['algorithm'] ?? null) !== 'sha256' || !is_array($list['home'] ?? null) || !is_array($list['public'] ?? null)) {
            return null;
        }
        foreach ($list['home'] as $rel => $sha) {
            if (!is_string($rel) || !self::plainPath($rel) || !is_string($sha) || preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1) {
                return null;
            }
        }
        foreach ($list['public'] as $rel => $rule) {
            if (!in_array($rel, ['index.php', '.htaccess'], true) || !is_array($rule) || !is_string($rule['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $rule['sha256']) !== 1 || !in_array($rule['compare'] ?? null, ['file', 'block', 'home-line'], true)) {
                return null;
            }
        }
        return $list + ['made' => null];
    }

    /** "same", "changed", "missing" or "link", by the rule: the whole file, its block, or index.php without its home line. */
    private function compare(string $file, string $sha, string $rule): string
    {
        if (is_link($file)) {
            return 'link';
        }
        if (!is_file($file)) {
            return 'missing';
        }
        if ($rule === 'file') {
            if (hash_file('sha256', $file) === $sha) {
                return 'same';
            }
            // A file's line ends turned to CRLF (an FTP client's text mode) are still the file.
            if (filesize($file) > self::READ_AT_MOST) {
                return 'changed';
            }
            $text = (string) @file_get_contents($file);
            return str_contains($text, "\r\n") && hash('sha256', str_replace("\r\n", "\n", $text)) === $sha ? 'same' : 'changed';
        }
        $text = (string) @file_get_contents($file);
        $part = $rule === 'block' ? self::block($text) : self::homeLine($text);
        return $part !== null && hash('sha256', $part) === $sha ? 'same' : 'changed';
    }

    /**
     * What a file not in the list is, in the public folder or the data folder, or null when it is
     * nothing to tell: a script, a .htaccess below the top (one that refuses everything, in the data
     * folder, is WebGenEngine's own), or a PHP setting that adds a file to every script.
     */
    private function strangerIn(string $file, string $rel, bool $inData): ?string
    {
        $name = basename($rel);
        if (preg_match(self::SCRIPT, $name) === 1) {
            return 'script';
        }
        if ($name === '.htaccess') {
            return $inData && !is_link($file) && self::denies((string) @file_get_contents($file)) ? null : 'config';
        }
        if (in_array(strtolower($name), ['.user.ini', 'php.ini'], true) && !is_link($file) && filesize($file) <= self::READ_AT_MOST) {
            return preg_match('/^\s*auto_(?:prepend|append)_file\s*=\s*["\']?[^\s"\';]/mi', (string) @file_get_contents($file)) === 1 ? 'config' : null;
        }
        return null;
    }

    /** A stranger in the WebGenEngine folder: a script, a setting, one served from the editor's address (packages/), or other. */
    private function kindOf(string $rel, bool $script, bool $home): string
    {
        $name = strtolower(basename($rel));
        return match (true) {
            $script => 'script',
            in_array($name, ['.htaccess', '.user.ini', 'php.ini'], true) => 'config',
            $home && str_starts_with($rel, 'packages/') => 'served',
            default => 'other',
        };
    }

    /** Whether a .htaccess is WebGenEngine's that refuses everything (line ends aside). */
    private static function denies(string $text): bool
    {
        return str_replace("\r\n", "\n", $text) === Htaccess::denyAll();
    }

    /**
     * Files and links under $root, by their paths from it ([path, is a link]), not into $skip nor
     * links; counted against the budget, which goes below 0 when there were more.
     *
     * @param list<string> $skip
     * @return list<array{0: string, 1: bool}>
     */
    private function walk(string $root, array $skip): array
    {
        $out = [];
        $real = realpath($root);
        if ($real === false) {
            return $out;
        }
        $skip = array_values(array_filter(array_map(static fn (string $s): string|false => realpath($s), $skip)));
        $stack = [''];
        while ($stack !== []) {
            $folder = array_pop($stack);
            $names = scandir($real . ($folder === '' ? '' : '/' . $folder)) ?: [];
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (--$this->budget < 0) {
                    return $out;
                }
                $rel = $folder === '' ? $name : $folder . '/' . $name;
                $path = $real . '/' . $rel;
                if (is_link($path)) {
                    $out[] = [$rel, true];
                } elseif (is_dir($path)) {
                    if (!in_array($path, $skip, true)) {
                        $stack[] = $rel;
                    }
                } else {
                    $out[] = [$rel, false];
                }
            }
        }
        return $out;
    }

    private function finding(string $scope, string $path, string $kind, ?string $what = null): array
    {
        $root = $this->rootOf($scope);
        $file = $root === null || $path === '' ? null : $root . '/' . $path;
        return [
            'id' => substr(hash('sha256', $scope . ':' . $path . ':' . $kind), 0, 16),
            'scope' => $scope,
            'path' => $path,
            'kind' => $kind,
        ] + ($what === null ? [] : ['what' => $what]) + ($file !== null && is_file($file) && !is_link($file) ? ['bytes' => (int) filesize($file)] : []);
    }

    /** The check kept as the last one, each finding with when it was first found (carried from before). */
    private function keep(string $by, ?array $before, ?string $listHash, ?string $made, int $known, bool $incomplete, array $findings): array
    {
        $at = ($this->now)();
        $since = [];
        foreach ($before['findings'] ?? [] as $f) {
            if (is_array($f) && isset($f['id'], $f['since'])) {
                $since[$f['id']] = (int) $f['since'];
            }
        }
        foreach ($findings as &$f) {
            $f['since'] = $since[$f['id']] ?? $at;
        }
        unset($f);
        $state = ['v' => 1, 'at' => $at, 'by' => $by, 'list' => $listHash, 'made' => $made, 'known' => $known, 'incomplete' => $incomplete, 'findings' => $findings];
        self::writeFile($this->data . '/' . self::STATE_FILE, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        return ['state' => 'checked'] + $state;
    }

    private function rootOf(string $scope): ?string
    {
        return match ($scope) {
            'home' => $this->home,
            'public' => $this->public,
            'data' => $this->data,
            default => null,
        };
    }

    /**
     * Where a path of a place is on the disk, every folder on the way a real one (no link), and
     * inside the place: the path, or why not ("link", "no-folder"). $parentOnly: the file itself may
     * not be there (putting one back).
     *
     * @return string|array{reason: string}
     */
    private function inPlace(string $scope, string $path, bool $parentOnly = false): string|array
    {
        $root = $this->rootOf($scope);
        $real = $root === null ? false : realpath($root);
        if ($real === false || !self::plainPath($path)) {
            return ['reason' => 'no-folder'];
        }
        $parts = explode('/', $path);
        $at = $real;
        foreach (array_slice($parts, 0, -1) as $part) {
            $at .= '/' . $part;
            if (is_link($at)) {
                return ['reason' => 'link'];
            }
            if (!is_dir($at)) {
                return ['reason' => 'no-folder'];
            }
        }
        $file = $at . '/' . end($parts);
        if (is_link($file)) {
            return ['reason' => 'link'];
        }
        $check = $parentOnly ? realpath($at) : realpath($file);
        if ($check === false || ($check !== $real && !str_starts_with($check, $real . '/'))) {
            return ['reason' => $parentOnly ? 'no-folder' : 'link'];
        }
        return $file;
    }

    /** A relative path of plain parts: no "..", ".", empty part, backslash or NUL. */
    private static function plainPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 1024 || str_contains($path, '\\') || str_contains($path, "\0") || str_starts_with($path, '/')) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    private function inside(string $folder, string $root): bool
    {
        $f = realpath($folder);
        $r = realpath($root);
        return $f !== false && $r !== false && str_starts_with($f, $r . '/');
    }

    private function relative(string $root, string $folder): string
    {
        return substr((string) realpath($folder), strlen((string) realpath($root)) + 1);
    }

    /** The quarantine folder, made with its .htaccess that refuses everything; null when it cannot be. */
    private function quarantineDir(): ?string
    {
        $dir = $this->data . '/' . self::QUARANTINE;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return null;
        }
        if (!is_file($dir . '/.htaccess') && !self::writeFile($dir . '/.htaccess', Htaccess::denyAll())) {
            return null;
        }
        return $dir;
    }

    /** One move at a time (the quarantine's lock file); busy when another holds it. */
    private function locked(\Closure $run): array
    {
        if (!is_dir($this->data)) {
            return ['ok' => false, 'reason' => 'move-failed'];
        }
        $dir = $this->quarantineDir();
        $handle = $dir === null ? false : @fopen($dir . '/.lock', 'c');
        if ($handle === false) {
            return ['ok' => false, 'reason' => 'move-failed'];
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

    /** rename, else a copy checked by its hash and the original taken away (another file system). */
    private static function move(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }
        $sha = hash_file('sha256', $from);
        if (!@copy($from, $to) || hash_file('sha256', $to) !== $sha) {
            @unlink($to);
            return false;
        }
        if (!@unlink($from)) {
            @unlink($to);
            return false;
        }
        return true;
    }

    /** Written aside and renamed, so a reader never sees half of it. */
    private static function writeFile(string $file, string $text): bool
    {
        $tmp = $file . '.wge-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $text) !== strlen($text) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    private static function readRecord(string $file): ?array
    {
        $record = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($record) || ($record['v'] ?? null) !== 1 || !is_string($record['id'] ?? null) || preg_match('/^' . self::ID . '$/D', $record['id']) !== 1
            || !in_array($record['scope'] ?? null, ['home', 'public', 'data'], true) || !is_string($record['path'] ?? null) || !self::plainPath($record['path'])
            || !is_string($record['sha256'] ?? null) || !is_int($record['at'] ?? null)) {
            return null;
        }
        return $record;
    }

    /** What the screen shows of a file moved aside. */
    private static function shown(array $record): array
    {
        return array_intersect_key($record, array_flip(['id', 'scope', 'path', 'bytes', 'at', 'by', 'restored']));
    }
}
