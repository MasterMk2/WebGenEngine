<?php
// WebGenEngine's own files on a rental server, checked against the list the kit was made with
// (docs/design/security-status.md §4, requirements R6). tools/build-rental.php writes the list
// (checksums.json, listFor()) into the WebGenEngine folder; check() compares the files with it and
// looks for files that are not WebGenEngine's in its folders: the public folder the editor is opened
// from ("public"), the data folder ("data") and the WebGenEngine folder ("home"). Nothing is moved on
// its own: an admin moves a file found aside (quarantine()) and back (restore()). Where there is no
// list (php -S, the image behind a front, a kit made before the list), nothing is checked, and
// nothing is written.
//
// The check must not be stopped by what it looks at (the security review of 2026-12-10, §4.6):
// file names need not be UTF-8 (they are kept as bytes, shown escaped), a file is read only when it
// is a plain file and only so far, a folder that cannot be listed is told of, and each place has a
// limit of its own, the most exposed looked at first.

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
    /**
     * The program folders an update unpacked, in the WebGenEngine folder (Updates.php, updates.md §4):
     * versions/<version>-<random>/, each with its own list, compared with it.
     */
    public const VERSIONS = 'versions';
    /** A version folder's name: the version, "-", eight random hex digits (Updates::FOLDER). */
    public const VERSION_FOLDER = '/^(?:0|[1-9][0-9]{0,3})\.(?:0|[1-9][0-9]{0,3})\.(?:0|[1-9][0-9]{0,3})-[0-9a-f]{8}$/D';
    /** A version folder's files that are not the program's: its list, its signed manifest, and the update's own. */
    public const VERSION_FILES = ['checksums.json', 'wge-update.json', 'before.json', 'trial.json', 'failed.json'];
    /** Entries looked at, at most, in each place (the public folder first, then the data folder, then the WebGenEngine folder). */
    public const LOOK_AT = 20_000;
    /** Names looked at, at most, in the folders whose every name has a known shape (the backups' pictures, the quarantine). */
    public const LOOK_AT_NAMES = 50_000;
    /** Findings kept, at most, from each place; past it the place is said not to be looked through. */
    public const MAX_FINDINGS = 1_000;
    /** What a finding and a file moved aside are called by. */
    public const ID = '[0-9a-f]{16}';
    /**
     * Beside the files, in the database: that a list was checked with (so that taking away both the
     * list and the last result does not stop the checks), and the key the records of the files moved
     * aside are signed with. Made by the first check with a list only.
     */
    public const TABLE = 'integrity_state';

    /** Names a web server may run, the extension anywhere in the name (Apache's AddHandler runs x.php.jpg). */
    private const SCRIPT = '/\.(?:php[0-9]*|phtml|pht|phps|phar|cgi|pl|py|sh)(?:\.|$)/i';
    /** What a computer puts beside files it uploads: not counted, unless the name is a script's. */
    private const JUNK = ['.DS_Store', 'Thumbs.db', 'desktop.ini'];
    /** index.php's one line that says where the WebGenEngine folder is (README tells to change it). */
    private const HOME_LINE = '/^\$home = (?:__DIR__ \. )?\'[A-Za-z0-9._\/~-]*\';$/m';
    /** The same line, its "__DIR__ . " and its path taken apart (before.json's index.php, beforeProblem()). */
    private const HOME_LINE_PARTS = '/^\$home = (__DIR__ \. )?\'([A-Za-z0-9._\/~-]*)\';$/m';
    /** Files bigger than this are compared by their bytes only (no line ends put right). */
    private const READ_AT_MOST = 8_000_000;
    /** A file whose words are read (a .htaccess, a .user.ini, settings.php, index.php, a record): bigger is not WebGenEngine's. */
    private const READ_TEXT = 1_000_000;
    /** The list and the last check's result may be bigger. */
    private const READ_STATE = 8_000_000;
    /** The names in the quarantine: the lock, its .htaccess, a file and its record (and either being written). */
    private const QUARANTINE_NAME = '/^(?:\.lock|\.htaccess|[0-9a-f]{16}\.(?:bin|json))(?:\.wge-[0-9a-f]{8})?$/D';
    /** The names of the pictures kept for the backups (Backups::MEDIA_NAME). */
    private const MEDIA_NAME = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/D';
    /**
     * Directives that, outside WebGenEngine's block of a .htaccess, change what runs there: a handler
     * for a file of any name, PHP's own settings, CGI and server-side includes.
     */
    private const OUTSIDE_RUN = '/^(AddHandler|SetHandler|AddType|ForceType|Action|AddOutputFilter|AddOutputFilterByType|SetOutputFilter|SetInputFilter|AddInputFilter|ScriptAlias|ScriptAliasMatch|php_value|php_flag|php_admin_value|php_admin_flag)\b/i';
    /** What Apache skips around a line of a .htaccess (apr_isspace: the form feed too, unlike trim()'s). */
    private const SPACE = " \t\n\r\0\x0B\f";
    /** In the editor's public folder, directives that send a request elsewhere than index.php too. */
    private const OUTSIDE_ROUTE = '/^(Rewrite\w*|Redirect\w*|Alias\w*|DirectoryIndex|FallbackResource|AcceptPathInfo)\b/i';

    /** @var \Closure(): int */
    private \Closure $now;
    /** @var array<string, int> entries still to be looked at, by place */
    private array $budget = [];
    private int $names = 0;
    /** @var list<array<string, mixed>> folders that could not be listed in this check */
    private array $unreadable = [];
    /** @var array<string, int> findings given so far in this check, by place */
    private array $told = [];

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
        /** Entries looked at, at most, in each place (LOOK_AT; the tests give fewer) */
        private readonly int $lookAt = self::LOOK_AT,
        /** The database (TABLE); null keeps nothing there (the tests of the files alone) */
        private readonly ?\PDO $db = null,
        /**
         * The program running (WGE_HOME) when an update made it a version folder of the WebGenEngine
         * folder: its list is the one checked with. Null: the WebGenEngine folder itself, as made.
         */
        private readonly ?string $program = null,
        /**
         * Whether a version folder's list is the one its signed manifest names (Updates::listSigned):
         * null when it has none (security-status.md §10 the 2). Null here: not asked.
         *
         * @var (\Closure(string, string): ?bool)|null
         */
        private readonly ?\Closure $signed = null,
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

    /**
     * WebGenEngine's block of a .htaccess, from its first mark to its last (no line end after), or
     * null: the marks alone on their lines, as Htaccess::blockAt() finds them when it writes the block.
     */
    public static function block(string $text): ?string
    {
        $text = str_replace("\r\n", "\n", $text);
        [$begin, $end] = Htaccess::blockAt($text);
        return $begin === null ? null : substr($text, $begin, $end - $begin);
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

    /**
     * What, outside WebGenEngine's block of a .htaccess, changes what runs or is served there (§4.2):
     * a handler or PHP setting for files of any name, CGI or server-side includes switched on, a
     * <Files> or <If> section that grants with any Require but "all denied", the block itself inside
     * a section (<IfModule>, <If>: it may never apply), and with $route, anything that sends a request
     * elsewhere than index.php (the editor's public folder, where every request goes to index.php);
     * without it (the site's own folder, whose redirects are its own), a RewriteRule whose flags give
     * a handler or a type. Each as [what, line]; the first ten. The block is the first pair of marks
     * alone on their lines, as block() takes it: marks after it are outside, and so is what they hold.
     *
     * Each line as Apache reads it: the spaces it skips around it (a form feed too), and the
     * directive's name taken as an argument is ("AddHandler" in quotes is AddHandler). A line ending
     * in "\" is read both ways: going on in the next, as Apache reads it when the "\" is the line's
     * very last character, and not, as a server reading .htaccess its own way may; what either
     * reading finds is told of.
     *
     * @return list<array{what: string, line: int}>
     */
    public static function outsideProblems(string $text, bool $route): array
    {
        $text = str_replace("\r\n", "\n", $text);
        $lines = explode("\n", $text);
        [$begin, $end] = Htaccess::blockAt($text);
        [$from, $to] = $begin === null ? [-1, -2] : [substr_count($text, "\n", 0, $begin), substr_count($text, "\n", 0, $end)];
        $problems = self::outsideRead($lines, $from, $to, $route, true);
        foreach (self::outsideRead($lines, $from, $to, $route, false) as $problem) {
            if (!in_array($problem, $problems, true)) {
                $problems[] = $problem;
            }
        }
        return array_slice($problems, 0, 10);
    }

    /**
     * outsideProblems() in one reading of the lines: $join, a line whose very last character is "\"
     * goes on in the next without it, as Apache's ap_cfg_getline() reads it (a space after the "\"
     * ends the line); else every line is one.
     *
     * @param list<string> $lines
     * @return list<array{what: string, line: int}>
     */
    private static function outsideRead(array $lines, int $from, int $to, bool $route, bool $join): array
    {
        $problems = [];
        $sections = [];
        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            if ($i >= $from && $i <= $to) {
                // The block within a section that may not hold: none of it is sure to apply.
                if ($i === $from) {
                    foreach ($sections as $s) {
                        $problems[] = ['what' => '<' . $s['name'] . '>', 'line' => $s['line']];
                    }
                }
                continue;
            }
            $n = $i + 1;
            $line = $lines[$i];
            while ($join && str_ends_with($line, '\\') && $i + 1 < $count && $i + 1 !== $from) {
                $line = substr($line, 0, -1) . $lines[++$i];
            }
            $line = trim($line, self::SPACE);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            // Apache takes the directive's name as it takes an argument (ap_getword_conf): in quotes
            // too, and the next word right after the closing quote.
            if (($line[0] === '"' || $line[0] === "'") && ($close = strpos($line, $line[0], 1)) !== false) {
                $line = substr($line, 1, $close - 1) . ' ' . ltrim(substr($line, $close + 1), self::SPACE);
            }
            if (preg_match('#^</\s*([A-Za-z]+)#', $line) === 1) {
                $closed = array_pop($sections);
                if (isset($closed['grants'])) {
                    $problems[] = ['what' => '<' . $closed['name'] . '> ' . $closed['grants'], 'line' => $closed['line']];
                }
                continue;
            }
            if (preg_match('#^<\s*([A-Za-z]+)#', $line, $m) === 1) {
                $sections[] = ['name' => $m[1], 'line' => $n, 'grants' => null];
                continue;
            }
            if (preg_match(self::OUTSIDE_RUN, $line, $m) === 1 || ($route && preg_match(self::OUTSIDE_ROUTE, $line, $m) === 1)) {
                $problems[] = ['what' => $m[1], 'line' => $n];
            } elseif (!$route && preg_match('/^RewriteRule\s+(.*)$/i', $line, $m) === 1 && ($gives = self::rewriteGives($m[1])) !== null) {
                $problems[] = ['what' => 'RewriteRule [' . $gives . '=]', 'line' => $n];
            } elseif (preg_match('/^Options\b(.*)$/i', $line, $m) === 1 && preg_match('/(?:^|\s)\+?(?:ExecCGI|Includes|IncludesNOEXEC|All)\b/i', $m[1]) === 1) {
                $problems[] = ['what' => 'Options', 'line' => $n];
            } elseif (($grant = self::grants($line)) !== null) {
                // Apache applies <Files> and <If> sections after a folder's own lines, so what they
                // allow wins over the block's refusals (<FilesMatch> ... Require all denied); a grant
                // at any depth within one (<RequireAny>, <IfModule>) is the nearest one's. Elsewhere
                // (the folder's own lines, <Limit>) the block's sections still refuse after it.
                for ($k = count($sections) - 1; $k >= 0; $k--) {
                    if (in_array(strtolower($sections[$k]['name']), ['files', 'filesmatch', 'if', 'elseif', 'else'], true)) {
                        $sections[$k]['grants'] ??= $grant;
                        break;
                    }
                }
            }
        }
        return $problems;
    }

    /**
     * Whether a line lets a file be served when the block refuses it: any Require but "all denied"
     * (expr, method, ip, valid-user... all grant someone), Allow, Satisfy, AuthMerging; as the
     * directive and its first two words ("Require expr true"), or null. Deny and "Require all denied"
     * refuse.
     */
    private static function grants(string $line): ?string
    {
        if (preg_match('/^(Require|Allow|Satisfy|AuthMerging)\b((?:\s+[A-Za-z][\w-]*){0,2})/i', $line, $m) !== 1 || preg_match('/^Require\s+all\s+denied\s*$/i', $line) === 1) {
            return null;
        }
        return $m[1] . preg_replace('/\s+/', ' ', $m[2]);
    }

    /**
     * What a RewriteRule's flags give that runs a file: "H" (a handler), "T" (a type), or null. Its
     * arguments split as mod_rewrite's parseargline()
     * does: each may be in "" or '', and a "\" before a space keeps the space in it; the flags are
     * the third, between [ and ], split at ",".
     */
    private static function rewriteGives(string $args): ?string
    {
        $words = [];
        $at = 0;
        $length = strlen($args);
        while (count($words) < 3) {
            while ($at < $length && ctype_space($args[$at])) {
                $at++;
            }
            if ($at >= $length) {
                break;
            }
            $quote = $args[$at] === '"' || $args[$at] === "'" ? $args[$at++] : '';
            $start = $at;
            for (; $at < $length; $at++) {
                if (($quote === '' && ctype_space($args[$at])) || $args[$at] === $quote) {
                    break;
                }
                if ($args[$at] === '\\' && $at + 1 < $length && ctype_space($args[$at + 1])) {
                    $at++;
                }
            }
            $words[] = substr($args, $start, $at - $start);
            $at++;
        }
        $flags = $words[2] ?? '';
        if (strlen($flags) < 2 || $flags[0] !== '[' || $flags[-1] !== ']') {
            return null;
        }
        foreach (explode(',', substr($flags, 1, -1)) as $flag) {
            $key = strtolower(trim(explode('=', $flag, 2)[0]));
            if ($key === 'h' || $key === 'handler') {
                return 'H';
            }
            if ($key === 't' || $key === 'type') {
                return 'T';
            }
        }
        return null;
    }

    // ------------------------------------------------------------ checking

    /** Whether this place has a list to check with. */
    public function hasList(): bool
    {
        return is_file($this->listFile());
    }

    /** The list checked with: the program's running (a version folder's, after an update), else the WebGenEngine folder's. */
    private function listFile(): string
    {
        return ($this->program ?? $this->home) . '/' . self::LIST_FILE;
    }

    /** The last check's result as kept, or null (none, or one that cannot be read). */
    public function latest(): ?array
    {
        $text = self::readSmall($this->data . '/' . self::STATE_FILE, self::READ_STATE);
        $state = $text === null ? null : json_decode($text, true);
        return is_array($state) && ($state['v'] ?? null) === 1 && is_int($state['at'] ?? null) && is_array($state['findings'] ?? null) ? $state : null;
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
        $listFile = $this->listFile();
        $listRel = $this->programPrefix() . self::LIST_FILE;
        if (!file_exists($listFile) && !is_link($listFile)) {
            // A list that was checked with before and is gone now: taking it away must not stop the
            // checks, nor taking away the last result with it (the database remembers too).
            $seen = $before['list'] ?? $this->remembered();
            if ($seen === null && !file_exists($this->data . '/' . self::STATE_FILE)) {
                return ['state' => 'none'];
            }
            return $this->keep($by, $before, $seen ?? '', null, 0, [$this->finding('home', $listRel, 'list-missing')]);
        }
        $text = self::readSmall($listFile, self::READ_STATE);
        $list = $text === null ? null : self::readList($text);
        if ($list === null) {
            return $this->keep($by, $before, $text === null ? '' : hash('sha256', $text), null, 0, [$this->finding('home', $listRel, 'list-broken')]);
        }
        $listHash = hash('sha256', (string) $text);
        $this->remember($listHash);
        [$known, $findings] = $this->scan($list);
        // A list an update brought: the one its signed manifest names, or said not to be (updates.md §7).
        // A version folder must have that manifest (taking it away must not stop the check); the folder
        // as made has none to have.
        $signed = $this->signed === null ? null : ($this->signed)($this->program ?? $this->home, (string) $text);
        if ($signed === false || ($signed !== true && $this->programPrefix() !== '')) {
            array_unshift($findings, $this->finding('home', $listRel, 'list-broken', 'signature'));
        }
        return $this->keep($by, $before, $listHash, $list['made'], $known, $findings);
    }

    /**
     * The last check if it is younger than $maxAgeMs and made with the list there now, else a new one.
     * A last check dated after now is not taken (it would hold the next one off).
     *
     * @return array<string, mixed>
     */
    public function recent(int $maxAgeMs, string $by): array
    {
        $latest = $this->latest();
        $text = $this->hasList() ? self::readSmall($this->listFile(), self::READ_STATE) : null;
        $now = ($this->now)();
        if ($latest !== null && $text !== null && ($latest['list'] ?? null) === hash('sha256', $text) && $latest['at'] <= $now && $now - $latest['at'] < $maxAgeMs) {
            return ['state' => 'checked'] + $latest;
        }
        return $this->check($by);
    }

    /** Whether the last check is younger than $ms (and not dated after now). */
    public function checkedWithin(int $ms): bool
    {
        $latest = $this->latest();
        $now = ($this->now)();
        return $latest !== null && $latest['at'] <= $now && $now - $latest['at'] < $ms;
    }

    /**
     * The places looked through with the list: [known files compared, findings with their paths as
     * bytes]. The public folder first, then the data folder, then the WebGenEngine folder, each with
     * its own limit, so that what fills one place does not hide another.
     *
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    private function scan(array $list): array
    {
        $this->budget = ['public' => $this->lookAt, 'data' => $this->lookAt, 'home' => $this->lookAt];
        $this->names = self::LOOK_AT_NAMES;
        $this->unreadable = [];
        $this->told = [];
        $findings = [];
        $known = 0;
        // The editor's public folder: its index.php and .htaccess by their own parts, and what is
        // outside WebGenEngine's block of the .htaccess; scripts and what changes how PHP runs there
        // are strangers (its other files are never served: every request goes to index.php).
        if ($this->public === null || !is_dir($this->public)) {
            $this->add($findings, $this->finding('public', '', 'unchecked'));
        } else {
            foreach ($list['public'] as $rel => $rule) {
                $known++;
                $state = $this->compare($this->public . '/' . $rel, $rule['sha256'], $rule['compare']);
                if ($state !== 'same') {
                    $this->add($findings, $this->finding('public', $rel, $state));
                }
            }
            $text = self::readSmall($this->public . '/.htaccess', self::READ_TEXT);
            $outside = $text === null ? [] : self::outsideProblems($text, true);
            if ($outside !== []) {
                $this->add($findings, $this->finding('public', '.htaccess', 'outside') + ['detail' => $outside]);
            }
            foreach ($this->walk('public', $this->public, array_filter([$this->home, $this->data, $this->site])) as [$rel, $type]) {
                if (isset($list['public'][$rel])) {
                    continue;
                }
                $kind = $type === 'file' ? $this->strangerIn($this->public . '/' . $rel, $rel, false) : 'other';
                if ($kind !== null) {
                    $this->add($findings, $this->entryFinding('public', $rel, $type, $kind));
                }
            }
        }
        // Every program folder of the WebGenEngine folder, each by its own list (updates.md §7).
        [$homeList, $listsBroken, $listsTaken] = $this->homeList($list);
        foreach ($listsBroken as [$rel, $what]) {
            $this->add($findings, $this->finding('home', $rel, 'list-broken', $what));
        }
        // And what each version folder taken would put back as index.php (its before.json): as the
        // folder it names says (the security review of 2026-12-11, updates.md §13.1).
        foreach ($this->public === null ? [] : array_keys($listsTaken) as $rel) {
            $beforeFile = $this->home . '/' . $rel . 'before.json';
            if ($rel === '' || (!file_exists($beforeFile) && !is_link($beforeFile))) {
                continue;
            }
            $text = self::readSmall($beforeFile, self::READ_TEXT);
            $listOf = function (string $dir) use ($listsTaken): ?array {
                $home = realpath($this->home);
                $rel = $dir === $home ? '' : ($home !== false && str_starts_with($dir, $home . '/') ? substr($dir, strlen($home) + 1) . '/' : null);
                return $rel === null ? null : ($listsTaken[$rel] ?? null);
            };
            // Back to the kit as made: one of the index.php this version's own (signed) list names.
            if ($text === null || self::beforeProblem($text, $this->home, $this->public . '/index.php', $listOf, self::indexesOf($listsTaken[$rel])) !== null) {
                $this->add($findings, $this->finding('home', $rel . 'before.json', 'changed', 'before'));
            }
        }
        // The data folder: the people's files are not looked at; only what could run, or change what
        // is refused there. The quarantine and the backups' pictures have names of a known shape.
        $dataListed = $this->inside($this->data, $this->home) && isset($homeList[$this->relative($this->home, $this->data) . '/.htaccess']);
        foreach ($this->walk('data', $this->data, array_filter([$this->site]), [self::QUARANTINE, 'backups/media']) as [$rel, $type]) {
            if ($rel === '.htaccess') {
                // On the list (the data folder in the WebGenEngine folder): compared with it above.
                if (!$dataListed && ($type !== 'file' || !self::denies((string) self::readSmall($this->data . '/.htaccess', self::READ_TEXT)))) {
                    $this->add($findings, $this->finding('data', $rel, 'changed'));
                }
                continue;
            }
            if (str_starts_with($rel, self::QUARANTINE . '/')) {
                $finding = $this->inQuarantine($rel, $type);
                if ($finding !== null) {
                    $this->add($findings, $finding);
                }
                continue;
            }
            if ($type === 'file' && str_starts_with($rel, 'backups/media/') && substr_count($rel, '/') === 2 && preg_match(self::MEDIA_NAME, basename($rel)) === 1) {
                continue;
            }
            // A link is told of when its name could run or change what runs (the people's files may be links).
            $kind = match ($type) {
                'file' => $this->strangerIn($this->data . '/' . $rel, $rel, true),
                'link' => self::riskyName(basename($rel)) ? 'other' : null,
                default => 'other',
            };
            if ($kind !== null) {
                $this->add($findings, $this->entryFinding('data', $rel, $type, $kind));
            }
        }
        // The WebGenEngine folder: every file listed, compared; any other file is a stranger.
        foreach ($homeList as $rel => $sha) {
            $known++;
            $state = $this->compare($this->home . '/' . $rel, $sha, 'file');
            if ($state !== 'same') {
                $this->add($findings, $this->finding('home', $rel, $state));
            }
        }
        foreach ($this->walk('home', $this->home, array_filter([$this->data, $this->site])) as [$rel, $type]) {
            if (isset($homeList[$rel]) || $rel === self::LIST_FILE || in_array($rel, self::OPERATOR, true) || self::versionFile($rel)) {
                continue;
            }
            $name = basename($rel);
            $script = preg_match(self::SCRIPT, $name) === 1;
            if ($type === 'file' && !$script && (in_array($name, self::JUNK, true) || str_starts_with($name, '._'))) {
                continue;
            }
            $this->add($findings, $this->entryFinding('home', $rel, $type, $this->kindOf($rel, $script, true)));
        }
        // settings.php: the operator's, so not compared; but it runs, so it holds values only. (Read with
        // PHP's tokenizer; a server built without it is not told of this, rather than told always.)
        $settings = $this->home . '/settings.php';
        if ((file_exists($settings) || is_link($settings)) && function_exists('token_get_all')) {
            $code = self::readSmall($settings, self::READ_TEXT);
            if ($code === null || !self::settingsAreValues($code)) {
                $this->add($findings, $this->finding('home', 'settings.php', 'settings'));
            }
        }
        foreach ($this->unreadable as $f) {
            $this->add($findings, $f);
        }
        // A place not looked through to its end: past its limit of entries or of findings.
        $incomplete = array_keys(array_filter($this->budget, static fn (int $left): bool => $left < 0));
        if ($this->names < 0) {
            $incomplete[] = 'data';
        }
        foreach (array_unique($incomplete) as $scope) {
            $findings[] = $this->finding($scope, '', 'incomplete');
        }
        return [$known, $findings];
    }

    /** A finding kept, unless its place has given MAX_FINDINGS already: then the place was not looked through. */
    private function add(array &$findings, array $finding): void
    {
        $scope = $finding['scope'];
        $this->told[$scope] = ($this->told[$scope] ?? 0) + 1;
        if ($this->told[$scope] > self::MAX_FINDINGS) {
            $this->budget[$scope] = min($this->budget[$scope] ?? 0, -1);
            return;
        }
        $findings[] = $finding;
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
            $text = self::readSmall($this->listFile(), self::READ_STATE);
            $list = $text === null ? null : self::readList($text);
            $found = null;
            foreach ($list === null ? [] : $this->scan($list)[1] as $f) {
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
            if (!is_readable($file) || hash_file('sha256', $file) === false) {
                // Not read, so not kept for certain, nor put back: left where it is.
                return ['ok' => false, 'reason' => 'unreadable'];
            }
            $dir = $this->quarantineDir();
            if ($dir === null) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            $qid = bin2hex(random_bytes(8));
            $kept = $dir . '/' . $qid . '.bin';
            if (!self::move($file, $kept)) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            clearstatcache();
            // What was moved is what is recorded: a file put in its place since the check is moved as
            // it is; a link put there is not kept.
            $sha = is_link($kept) ? false : hash_file('sha256', $kept);
            if ($sha === false) {
                self::moveBack($kept, $file);
                return ['ok' => false, 'reason' => 'link'];
            }
            $record = [
                'v' => 1,
                'id' => $qid,
                'scope' => $found['scope'],
                'path' => self::shown($found['path']),
                'pathHex' => bin2hex($found['path']),
                'sha256' => $sha,
                'bytes' => (int) filesize($kept),
                'at' => ($this->now)(),
                'by' => $actor,
            ];
            $record += $this->mac($record);
            if (!self::writeFile($dir . '/' . $qid . '.json', self::json($record) . "\n")) {
                self::moveBack($kept, $file);
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            return ['ok' => true, 'quarantined' => self::visible($record), 'files' => $this->check('quarantine')];
        });
    }

    /**
     * Puts a file moved aside back where it was, only while nothing is there (made so, never written
     * over), its folder still is, no link is on the way, its bytes are those moved, and its record is
     * one this server signed.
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
            $record = $this->readRecord($dir . '/' . $qid . '.json');
            $kept = $dir . '/' . $qid . '.bin';
            if ($record === null || isset($record['restored']) || !is_file($kept) || is_link($kept)) {
                return ['ok' => false, 'reason' => 'no-quarantine'];
            }
            if (hash_file('sha256', $kept) !== $record['sha256']) {
                return ['ok' => false, 'reason' => 'changed'];
            }
            $to = $this->inPlace($record['scope'], $record['raw'], true);
            if (!is_string($to)) {
                return ['ok' => false, 'reason' => $to['reason']];
            }
            if (file_exists($to) || is_link($to)) {
                return ['ok' => false, 'reason' => 'occupied'];
            }
            $put = self::putBack($kept, $to);
            if ($put !== 'ok') {
                return ['ok' => false, 'reason' => $put];
            }
            unset($record['raw']);
            $record['restored'] = ['at' => ($this->now)(), 'by' => $actor];
            self::writeFile($dir . '/' . $qid . '.json', self::json($record) . "\n");
            return ['ok' => true, 'restored' => self::visible($record), 'files' => $this->check('restore')];
        });
    }

    /**
     * The files moved aside and not put back, the newest first (records this server signed only).
     *
     * @return list<array<string, mixed>>
     */
    public function quarantined(): array
    {
        $out = [];
        foreach (glob($this->data . '/' . self::QUARANTINE . '/*.json') ?: [] as $file) {
            $record = $this->readRecord($file);
            if ($record !== null && !isset($record['restored']) && basename($file) === $record['id'] . '.json') {
                $out[] = self::visible($record);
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

    /** A .htaccess or another small file of words, read as the check reads them (readSmall), or null. */
    public static function readText(string $file): ?string
    {
        return self::readSmall($file, self::READ_TEXT);
    }

    /** A list's text read as the check reads it (an update checks a package's with it), or null. */
    public static function listOf(string $text): ?array
    {
        return self::readList($text);
    }

    // ------------------------------------------------------------ the program folders an update keeps (updates.md §7)

    /** The running program's path in the WebGenEngine folder, with its "/": "" for the folder itself, else "versions/<name>/". */
    private function programPrefix(): string
    {
        if ($this->program === null || !$this->inside($this->program, $this->home)) {
            return '';
        }
        return $this->relative($this->home, $this->program) . '/';
    }

    /**
     * Every program file of the WebGenEngine folder by its path from it, the lists not taken ([path,
     * why]), and the lists taken by their folders' paths ("" for the folder as made). In this order,
     * the first that names a path being the one it is compared with: the running program's ($list);
     * each other version folder's, only when the folder has a version's name and a signed manifest
     * that names that list (else anyone could put a folder there with a list that names their own
     * files); last the folder as made's own checksums.json. That list is never signed, so it vouches
     * for nothing under versions/ (its lines there are not taken: the security review of 2026-12-11,
     * updates.md §13.1). A list not taken is said so, and the folder's files are strangers.
     *
     * @return array{0: array<string, string>, 1: list<array{0: string, 1: string|null}>, 2: array<string, array<string, mixed>>}
     */
    private function homeList(array $list): array
    {
        $prefix = $this->programPrefix();
        $files = [];
        foreach ($list['home'] as $rel => $sha) {
            if ($prefix === '' && self::underVersions($rel)) {
                continue;
            }
            $files[$prefix . $rel] = $sha;
        }
        $lists = [$prefix => $list];
        $broken = [];
        $others = [];
        $versions = $this->home . '/' . self::VERSIONS;
        foreach (is_dir($versions) && !is_link($versions) ? (scandir($versions) ?: []) : [] as $name) {
            $rel = self::VERSIONS . '/' . $name . '/';
            if (preg_match(self::VERSION_FOLDER, $name) === 1 && $rel !== $prefix && !is_link($versions . '/' . $name) && is_dir($versions . '/' . $name)) {
                $others[$rel] = $versions . '/' . $name . '/' . self::LIST_FILE;
            }
        }
        if ($prefix !== '') {
            $others[''] = $this->home . '/' . self::LIST_FILE;
        }
        foreach ($others as $rel => $file) {
            if ($rel === '' && !file_exists($file) && !is_link($file)) {
                // The folder as made, its list taken away after an update: its files are strangers.
                continue;
            }
            $text = self::readSmall($file, self::READ_STATE);
            $other = $text === null ? null : self::readList($text);
            if ($other === null) {
                $broken[] = [$rel . self::LIST_FILE, null];
                continue;
            }
            if ($rel !== '' && ($this->signed === null || ($this->signed)(dirname($file), (string) $text) !== true)) {
                $broken[] = [$rel . self::LIST_FILE, 'signature'];
                continue;
            }
            $lists[$rel] = $other;
            foreach ($other['home'] as $path => $sha) {
                if ($rel === '' && self::underVersions($path)) {
                    continue;
                }
                $files[$rel . $path] ??= $sha;
            }
        }
        return [$files, $broken, $lists];
    }

    /** Whether a path of the WebGenEngine folder is under versions/. */
    private static function underVersions(string $rel): bool
    {
        return str_starts_with($rel, self::VERSIONS . '/');
    }

    /**
     * What is wrong with a version folder's before.json, or null: the index.php to put back when going
     * back from that version (Updates::rollback, the trial's failure, the guard in index.php). It must
     * name, in its one line, the folder before.json says (WebGenEngine's folder, or a folder of its
     * versions/ by a version's name), and be, but for the line: back to a version folder, that
     * folder's index.php as its list says ($listOf: the list taken for a folder, by its real path; for
     * a version folder only its signed one); back to WebGenEngine's folder (the kit as made, whose own
     * list is never signed), one of the index.php that WebGenEngine's kits have had ($indexes: those
     * the signed list of the version going back names, its "indexes"; the second review of
     * 2026-12-11, updates.md §7). Else going back would write whatever before.json holds as index.php.
     *
     * @param \Closure(string): ?array $listOf
     * @param list<string> $indexes
     */
    public static function beforeProblem(string $text, string $kit, string $index, \Closure $listOf, array $indexes = []): ?string
    {
        $before = json_decode($text, true);
        if (!is_array($before) || !is_string($before['index'] ?? null) || !is_string($before['dir'] ?? null) || !is_string($before['version'] ?? null)) {
            return 'form';
        }
        $content = str_replace("\r\n", "\n", $before['index']);
        if (preg_match_all(self::HOME_LINE_PARTS, $content, $m) !== 1) {
            return 'line';
        }
        $named = realpath(($m[1][0] !== '' ? dirname($index) : '') . $m[2][0]);
        $dir = realpath($before['dir']);
        $kitReal = realpath($kit);
        if ($named === false || $named !== $dir || $kitReal === false
            || ($dir !== $kitReal && (dirname($dir) !== $kitReal . '/' . self::VERSIONS || preg_match(self::VERSION_FOLDER, basename($dir)) !== 1))) {
            return 'dir';
        }
        $sha = hash('sha256', self::homeLine($content));
        if ($dir === $kitReal) {
            return in_array($sha, $indexes, true) ? null : 'index';
        }
        $list = $listOf($dir);
        if (!is_array($list) || !hash_equals((string) ($list['public']['index.php']['sha256'] ?? ''), $sha)) {
            return 'index';
        }
        return null;
    }

    /**
     * The index.php a version's signed list says WebGenEngine's kits have had ("indexes": the SHA-256
     * of each but for its one line, tools/index-templates.txt): those a version may go back to the kit
     * as made with. Only those of the right shape.
     *
     * @return list<string>
     */
    public static function indexesOf(?array $list): array
    {
        return array_values(array_filter(is_array($list['indexes'] ?? null) ? $list['indexes'] : [], static fn (mixed $s): bool => is_string($s) && preg_match('/^[0-9a-f]{64}$/D', $s) === 1));
    }

    /** Whether a path of the WebGenEngine folder is one of a version folder's own files (VERSION_FILES), the folder named as a version's. */
    private static function versionFile(string $rel): bool
    {
        $parts = explode('/', $rel);
        return count($parts) === 3 && $parts[0] === self::VERSIONS && preg_match(self::VERSION_FOLDER, $parts[1]) === 1 && in_array($parts[2], self::VERSION_FILES, true);
    }

    /**
     * A plain file's bytes, at most $max of them, or null: not there, not a plain file (a link, a
     * folder, a named pipe that would never end), not readable, or bigger.
     */
    private static function readSmall(string $file, int $max): ?string
    {
        if (is_link($file) || !is_file($file) || !is_readable($file) || filesize($file) > $max) {
            return null;
        }
        $text = @file_get_contents($file, false, null, 0, $max + 1);
        return is_string($text) && strlen($text) <= $max ? $text : null;
    }

    /** "same", "changed", "missing", "link" or "unreadable", by the rule: the whole file, its block, or index.php without its home line. */
    private function compare(string $file, string $sha, string $rule): string
    {
        if (is_link($file)) {
            return 'link';
        }
        if (!file_exists($file)) {
            return 'missing';
        }
        if (!is_file($file)) {
            return 'changed';
        }
        if (!is_readable($file)) {
            return 'unreadable';
        }
        if ($rule === 'file') {
            $hash = hash_file('sha256', $file);
            if ($hash === false) {
                return 'unreadable';
            }
            if ($hash === $sha) {
                return 'same';
            }
            // A file's line ends turned to CRLF (an FTP client's text mode) are still the file.
            $text = self::readSmall($file, self::READ_AT_MOST);
            return $text !== null && str_contains($text, "\r\n") && hash('sha256', str_replace("\r\n", "\n", $text)) === $sha ? 'same' : 'changed';
        }
        $text = self::readSmall($file, self::READ_TEXT);
        $part = $text === null ? null : ($rule === 'block' ? self::block($text) : self::homeLine($text));
        return $part !== null && hash('sha256', $part) === $sha ? 'same' : 'changed';
    }

    /**
     * What a plain file not in the list is, in the public folder or the data folder, or null when it
     * is nothing to tell: a script, a .htaccess below the top (one that refuses everything, in the data
     * folder, is WebGenEngine's own), or a PHP setting that adds a file to every script. One that
     * cannot be read through is taken for what it could be.
     */
    private function strangerIn(string $file, string $rel, bool $inData): ?string
    {
        $name = basename($rel);
        if (preg_match(self::SCRIPT, $name) === 1) {
            return 'script';
        }
        if ($name === '.htaccess') {
            $text = $inData ? self::readSmall($file, self::READ_TEXT) : null;
            return $text !== null && self::denies($text) ? null : 'config';
        }
        if (in_array(strtolower($name), ['.user.ini', 'php.ini'], true)) {
            return self::addsFiles($file) ? 'config' : null;
        }
        return null;
    }

    /**
     * Whether a .user.ini or php.ini has PHP add a file to every script (auto_prepend_file,
     * auto_append_file not empty), read as PHP reads it; one that cannot be read so is taken as one.
     */
    private static function addsFiles(string $file): bool
    {
        $text = self::readSmall($file, self::READ_TEXT);
        $ini = $text === null ? false : @parse_ini_string($text, true, INI_SCANNER_RAW);
        if (!is_array($ini)) {
            return true;
        }
        $found = false;
        array_walk_recursive($ini, static function (mixed $value, int|string $key) use (&$found): void {
            if (preg_match('/^auto_(?:prepend|append)_file$/i', (string) $key) === 1 && (string) $value !== '') {
                $found = true;
            }
        });
        return $found;
    }

    /** Whether a name could run (a script's) or change what runs (.htaccess, .user.ini, php.ini). */
    private static function riskyName(string $name): bool
    {
        return preg_match(self::SCRIPT, $name) === 1 || in_array(strtolower($name), ['.htaccess', '.user.ini', 'php.ini'], true);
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

    /** A finding for an entry the walk gave: a link, something that is not a plain file, or a stranger. */
    private function entryFinding(string $scope, string $rel, string $type, string $kind): array
    {
        return match ($type) {
            'link' => $this->finding($scope, $rel, 'link'),
            'special' => $this->finding($scope, $rel, 'special'),
            default => $this->finding($scope, $rel, 'unknown', $kind),
        };
    }

    /**
     * In the quarantine, only what WebGenEngine puts there: its .htaccess (WebGenEngine's refusal),
     * its lock, the files moved aside and their records. Anything else is a stranger there, told as one
     * that needs doing.
     */
    private function inQuarantine(string $rel, string $type): ?array
    {
        $name = substr($rel, strlen(self::QUARANTINE) + 1);
        if ($type === 'file' && preg_match(self::QUARANTINE_NAME, $name) === 1) {
            if ($name === '.htaccess' && !self::denies((string) self::readSmall($this->data . '/' . $rel, self::READ_TEXT))) {
                return $this->finding('data', $rel, 'changed');
            }
            return null;
        }
        if ($type !== 'file') {
            return $this->entryFinding('data', $rel, $type, 'quarantine');
        }
        return $this->finding('data', $rel, 'unknown', 'quarantine');
    }

    /** Whether a .htaccess is WebGenEngine's that refuses everything (line ends aside). */
    private static function denies(string $text): bool
    {
        return str_replace("\r\n", "\n", $text) === Htaccess::denyAll();
    }

    /**
     * Files, links and what is neither (named pipes, sockets, devices) under $root, by their paths from
     * it as bytes ([path, "file"|"link"|"special"]), not into $skip nor links. Each entry is counted
     * against the place's limit, but those right in a folder of $cheap (names of a known shape) against
     * the names' limit. A folder that cannot be listed is told of (unreadable), never passed in silence.
     *
     * @param list<string> $skip
     * @param list<string> $cheap paths from $root
     * @return list<array{0: string, 1: string}>
     */
    private function walk(string $scope, string $root, array $skip, array $cheap = []): array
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
            $names = @scandir($real . ($folder === '' ? '' : '/' . $folder));
            if ($names === false) {
                $this->unreadable[] = $this->finding($scope, $folder, 'unreadable');
                continue;
            }
            sort($names, SORT_STRING);
            $isCheap = in_array($folder, $cheap, true);
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if ($isCheap ? --$this->names < 0 : --$this->budget[$scope] < 0) {
                    return $out;
                }
                $rel = $folder === '' ? $name : $folder . '/' . $name;
                $path = $real . '/' . $rel;
                if (is_link($path)) {
                    $out[] = [$rel, 'link'];
                } elseif (is_dir($path)) {
                    if (!in_array($path, $skip, true)) {
                        $stack[] = $rel;
                    }
                } else {
                    $out[] = [$rel, is_file($path) ? 'file' : 'special'];
                }
            }
        }
        return $out;
    }

    /**
     * A finding: its id from the place, the path's bytes and the kind; the path shown in letters
     * (bytes that are not UTF-8, and control characters, as \xNN). Kept with the bytes while the
     * check runs ("path"), shown when it is kept (keep()).
     */
    private function finding(string $scope, string $path, string $kind, ?string $what = null): array
    {
        $root = $this->rootOf($scope);
        $file = $root === null || $path === '' ? null : $root . '/' . $path;
        return [
            'id' => substr(hash('sha256', $scope . ':' . $path . ':' . $kind), 0, 16),
            'scope' => $scope,
            'path' => $path,
            'kind' => $kind,
        ] + ($what === null ? [] : ['what' => $what]) + ($file !== null && !is_link($file) && is_file($file) ? ['bytes' => (int) filesize($file)] : []);
    }

    /** A path's bytes in letters: as they are when UTF-8 without control characters, else with those bytes as \xNN. */
    public static function shown(string $path): string
    {
        $escape = static fn (array $m): string => sprintf('\\x%02X', ord($m[0]));
        if (mb_check_encoding($path, 'UTF-8')) {
            return (string) preg_replace_callback('/[\x00-\x1f\x7f]/', $escape, $path);
        }
        return (string) preg_replace_callback('/[\x00-\x1f\x7f-\xff]/', $escape, $path);
    }

    /** The check kept as the last one, each finding with when it was first found (carried from before). */
    private function keep(string $by, ?array $before, string $listHash, ?string $made, int $known, array $findings): array
    {
        $at = ($this->now)();
        $since = [];
        foreach ($before['findings'] ?? [] as $f) {
            if (is_array($f) && isset($f['id'], $f['since']) && is_string($f['id'])) {
                $since[$f['id']] = (int) $f['since'];
            }
        }
        foreach ($findings as &$f) {
            $f['since'] = $since[$f['id']] ?? $at;
            if (!mb_check_encoding($f['path'], 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $f['path']) === 1) {
                $f['pathHex'] = bin2hex($f['path']);
            }
            $f['path'] = self::shown($f['path']);
        }
        unset($f);
        $state = ['v' => 1, 'at' => $at, 'by' => $by, 'list' => $listHash, 'made' => $made, 'known' => $known, 'incomplete' => in_array('incomplete', array_column($findings, 'kind'), true), 'findings' => $findings];
        self::writeFile($this->data . '/' . self::STATE_FILE, self::json($state) . "\n");
        return ['state' => 'checked'] + $state;
    }

    /** JSON that never fails on what a file system may hold. */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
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

    /**
     * A relative path of plain parts: no "..", ".", empty part or NUL. A backslash is a letter of a
     * name where folders are split by "/" alone (Linux: a file may be called "a\b.php", and is moved
     * aside like any other); where it splits them too (Windows), none.
     */
    private static function plainPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 1024 || (DIRECTORY_SEPARATOR === '\\' && str_contains($path, '\\')) || str_contains($path, "\0") || str_starts_with($path, '/')) {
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

    /**
     * The quarantine folder, with its .htaccess that refuses everything (written again when it says
     * anything else); null when it cannot be.
     */
    private function quarantineDir(): ?string
    {
        $dir = $this->data . '/' . self::QUARANTINE;
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0775, true))) {
            return null;
        }
        if (!self::denies((string) self::readSmall($dir . '/.htaccess', self::READ_TEXT)) && !self::writeFile($dir . '/.htaccess', Htaccess::denyAll())) {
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

    /** rename, else a copy made new (never over a name taken, nor through a link) checked by its hash, and the original taken away. */
    private static function move(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }
        $sha = hash_file('sha256', $from);
        if ($sha === false || !self::copyNew($from, $to) || hash_file('sha256', $to) !== $sha) {
            @unlink($to);
            return false;
        }
        if (!@unlink($from)) {
            @unlink($to);
            return false;
        }
        return true;
    }

    /** Back where it was after a move that went wrong, only where nothing has been put meanwhile. */
    private static function moveBack(string $kept, string $file): void
    {
        if (!file_exists($file) && !is_link($file)) {
            @rename($kept, $file);
        }
    }

    /**
     * A file moved aside, put back at a name nothing holds: a hard link made there (which fails when the
     * name is taken, even by a link put there a moment ago), else a file made new and copied into.
     * "ok", "occupied" or "move-failed".
     */
    private static function putBack(string $kept, string $to): string
    {
        if (@link($kept, $to)) {
            @unlink($kept);
            return 'ok';
        }
        clearstatcache();
        if (file_exists($to) || is_link($to)) {
            return 'occupied';
        }
        $sha = hash_file('sha256', $kept);
        if (!self::copyNew($kept, $to)) {
            return file_exists($to) || is_link($to) ? 'occupied' : 'move-failed';
        }
        if (hash_file('sha256', $to) !== $sha) {
            @unlink($to);
            return 'move-failed';
        }
        @unlink($kept);
        return 'ok';
    }

    /** A copy into a file made new ("x": never over a name taken, nor through a link there). */
    private static function copyNew(string $from, string $to): bool
    {
        $in = @fopen($from, 'rb');
        $out = @fopen($to, 'xb');
        $ok = $in !== false && $out !== false && stream_copy_to_stream($in, $out) !== false;
        if ($in !== false) {
            fclose($in);
        }
        if ($out !== false) {
            fclose($out);
        } else {
            return false;
        }
        if (!$ok) {
            @unlink($to);
        }
        return $ok;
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

    /**
     * A record of a file moved aside, with its path as bytes ("raw"), or null: not one, or (with the
     * database) not signed by this server, so that one written into the data folder by hand is never
     * put back.
     */
    private function readRecord(string $file): ?array
    {
        $text = self::readSmall($file, self::READ_TEXT);
        $record = $text === null ? null : json_decode($text, true);
        if (!is_array($record) || ($record['v'] ?? null) !== 1 || !is_string($record['id'] ?? null) || preg_match('/^' . self::ID . '$/D', $record['id']) !== 1
            || !in_array($record['scope'] ?? null, ['home', 'public', 'data'], true) || !is_string($record['path'] ?? null)
            || !is_string($record['sha256'] ?? null) || !is_int($record['at'] ?? null)) {
            return null;
        }
        $raw = isset($record['pathHex']) && is_string($record['pathHex']) && preg_match('/^(?:[0-9a-f]{2})+$/D', $record['pathHex']) === 1 ? (string) hex2bin($record['pathHex']) : $record['path'];
        if (!self::plainPath($raw)) {
            return null;
        }
        if ($this->db !== null) {
            $mac = $this->mac($record)['mac'] ?? null;
            if ($mac === null || !is_string($record['mac'] ?? null) || !hash_equals($mac, $record['mac'])) {
                return null;
            }
        }
        return $record + ['raw' => $raw];
    }

    /** The signature of a record (its fields but whether it was put back), with the database's key; [] without a database. */
    private function mac(array $record): array
    {
        $key = $this->key();
        if ($key === null) {
            return [];
        }
        $signed = array_intersect_key($record, array_flip(['v', 'id', 'scope', 'path', 'pathHex', 'sha256', 'bytes', 'at', 'by']));
        ksort($signed);
        return ['mac' => hash_hmac('sha256', self::json($signed), $key)];
    }

    /** The key the records are signed with, made once in the database; null without one. */
    private function key(): ?string
    {
        if ($this->db === null) {
            return null;
        }
        $this->makeTable();
        $q = $this->db->prepare('SELECT v FROM ' . self::TABLE . ' WHERE k = ?');
        $q->execute(['key']);
        $key = $q->fetchColumn();
        if (!is_string($key) || strlen($key) !== 64) {
            $this->db->prepare('INSERT OR IGNORE INTO ' . self::TABLE . ' (k, v) VALUES (?, ?)')->execute(['key', bin2hex(random_bytes(32))]);
            $q->execute(['key']);
            $key = $q->fetchColumn();
        }
        return is_string($key) ? $key : null;
    }

    /** That a list was checked with (the list's hash), in the database beside the last result. */
    private function remember(string $listHash): void
    {
        if ($this->db === null) {
            return;
        }
        try {
            $this->makeTable();
            $this->db->prepare('INSERT OR REPLACE INTO ' . self::TABLE . ' (k, v) VALUES (?, ?)')->execute(['seen', $listHash]);
        } catch (\Throwable) {
            // The database busy or read only: the last result still says it.
        }
    }

    /** The hash of the list last checked with, as the database remembers it, or null (never, or no table). */
    private function remembered(): ?string
    {
        if ($this->db === null) {
            return null;
        }
        try {
            $q = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $q->execute([self::TABLE]);
            if ($q->fetchColumn() === false) {
                return null;
            }
            $q = $this->db->prepare('SELECT v FROM ' . self::TABLE . ' WHERE k = ?');
            $q->execute(['seen']);
            $seen = $q->fetchColumn();
            return is_string($seen) ? $seen : null;
        } catch (\Throwable) {
            return null;
        }
    }

    // Written out (not with TABLE) so that the operations' test finds it among the tables (Backups::KEPT).
    private function makeTable(): void
    {
        $this->db?->exec('CREATE TABLE IF NOT EXISTS integrity_state (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    }

    /** What the screen shows of a file moved aside. */
    private static function visible(array $record): array
    {
        return array_intersect_key($record, array_flip(['id', 'scope', 'path', 'bytes', 'at', 'by', 'restored']));
    }
}
