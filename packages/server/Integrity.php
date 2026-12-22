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

// The versions' folder and its names, which the entry reads before this file (standalone.md §7.2).
require_once __DIR__ . '/EditorPlace.php';

/** A check past its time limit (Integrity::check's $limitMs): caught there, never thrown out of it. */
final class IntegrityLate extends \RuntimeException
{
}

final class Integrity
{
    /** The list, in the WebGenEngine folder. */
    public const LIST_FILE = 'checksums.json';
    /** The last check's result, in the data folder. */
    public const STATE_FILE = 'integrity.json';
    /**
     * A check begun and its result not written yet, in the data folder (security-status.md §13.1):
     * written before the files are looked through, taken away once the result is written, so that a
     * check ended any way at all (an error, a time-out, a kill) leaves it.
     */
    public const TRIES_FILE = 'integrity-tries.json';
    /**
     * The lock of the summary's checks after the answer, in the data folder (security-status.md §4.5.1;
     * the review of #385/#386, low 4): one at a time across the server's workers.
     */
    public const SUMMARY_LOCK = 'integrity-summary.lock';
    /** How long since the last check completed before checks being tried and failing is told of (§13.1). */
    public const FAILING_MS = 2 * 86_400_000;
    /** A time further ahead of now than this is from a clock set back since (§13.1): not taken. */
    public const FAILING_AHEAD_MS = 3_600_000;
    /** Files moved aside, in the data folder. */
    public const QUARANTINE = 'quarantine';
    /** Files of the WebGenEngine folder the operator writes: neither compared nor taken for strangers. */
    public const OPERATOR = ['settings.php'];
    /**
     * The program folders an update unpacked, in the WebGenEngine folder (Updates.php, updates.md §4):
     * versions/<version>-<random>/, each with its own list, compared with it.
     */
    public const VERSIONS = EditorPlace::VERSIONS;
    /** A version folder's name: the version, "-", eight random hex digits (Updates::FOLDER). */
    public const VERSION_FOLDER = EditorPlace::VERSION_FOLDER;
    /** A version folder's files that are not the program's: its list, its signed manifest, and the update's own. */
    public const VERSION_FILES = ['checksums.json', 'wge-update.json', 'before.json', 'trial.json', 'failed.json'];
    /** Entries looked at, at most, in each place (the public folder first, then the data folder, then the WebGenEngine folder). */
    public const LOOK_AT = 20_000;
    /** Names looked at, at most, in the folders whose every name has a known shape (the backups' pictures, the quarantine). */
    public const LOOK_AT_NAMES = 50_000;
    /** Findings kept, at most, from each place; past it the place is said not to be looked through. */
    public const MAX_FINDINGS = 1_000;
    /**
     * Version folders whose lists are read, at most (an update keeps two: the one running and the one
     * before; security-status.md §13.2, the review of #301, middle 2). Past it, the others' lists are not
     * read (their files are strangers then) and the WebGenEngine folder is told not looked through.
     */
    public const VERSIONS_READ = 10;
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
    /**
     * WebGenEngine's block among the lines outside it (outsideLines()): one line where the block is,
     * so that a line moved from one side of it to the other is a change. No line of a text file is it.
     */
    private const BLOCK_LINE = "\0WebGenEngine's block";
    /**
     * A change may be accepted from the screen only when every line of it is in the answer, whole: at
     * most this many lines changed (or lines of the files added and changed), each of at most
     * LINE_SHOWN letters (§4.8). Past either, the first SHOW_LINES, cut at SHOW_LETTERS, are shown, and
     * only the operator accepts it (index.php --accept-htaccess).
     */
    public const ACCEPT_LINES = 100;
    public const LINE_SHOWN = 1_000;
    public const SHOW_LINES = 20;
    private const SHOW_LETTERS = 200;
    /**
     * Lines, at most, on either side of a change for the lines added and taken away to be found: past
     * it (a .htaccess of a megabyte of short lines) only that they changed and how many there are, so
     * that what is looked at never holds the check up (§4.6 1-S). And the cells, at most, of the table
     * that finds them where the lines differ (after the lines alike at both ends).
     */
    public const DIFF_LINES = 20_000;
    private const DIFF_CELLS = 250_000;
    /** The files below the site's folder that change what runs there, as their lines are (§4.8, R4). */
    private const CONFIG_NAMES = ['.htaccess', '.user.ini', 'php.ini'];
    /**
     * Folders looked at, at most, above the editor's public folder and the site's for their .htaccess
     * (aboveNow()): Apache reads them up to the root where AllowOverride lets it; a rental server's
     * public folder is a few folders deep (/home/<account>/<domain>/public_html), so this is far past it.
     */
    private const ABOVE_LEVELS = 16;
    /**
     * The steps of a check (scan()), in order, each by the place it looks through: what is compared
     * with the lists first, then every place's names, last what must be read to be told, so that a
     * check stopped by its time limit has looked at every place's names (the second review of #301, low 2).
     */
    private const STEPS = [
        'public' => 'public',
        'home' => 'home',
        'site' => 'site',
        'above' => 'above',
        'public-names' => 'public',
        'data-names' => 'data',
        'home-names' => 'home',
        'public-reads' => 'public',
        'data-reads' => 'data',
        'site-configs' => 'site',
    ];
    /**
     * Letters shown as \uXXXX (shown()): C1 controls, format characters (right to left, zero width,
     * the BOM: Cf), line and paragraph separators (Zl, Zp), combining marks that draw over the letter
     * before them (Mn, Me), every space but the plain one (Zs: no-break, ideographic...), and the
     * fillers that are letters yet look blank (Hangul fillers, the braille blank).
     */
    private const UNSEEN = '/[\x{80}-\x{9F}\p{Cf}\p{Zl}\p{Zp}\p{Mn}\p{Me}\x{A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]/u';

    /** @var \Closure(): int */
    private \Closure $now;
    /** @var array<string, int> entries still to be looked at, by place */
    private array $budget = [];
    private int $names = 0;
    /** @var list<array<string, mixed>> folders that could not be listed in this check */
    private array $unreadable = [];
    /** @var array<string, int> findings given so far in this check, by place */
    private array $told = [];
    /**
     * When this check must end by (hrtime()'s [seconds, nanoseconds], so that a PHP of 32 bits, whose
     * hrtime(true) is a float, works too), or null: no limit (check()'s $limitMs).
     *
     * @var array{0: int, 1: int}|null
     */
    private ?array $deadline = null;
    /** The summary's try markTry() marked, for its own check after the answer (trying()). */
    private ?int $marked = null;
    /** The place being looked through, for a check stopped by its time limit ("incomplete" there). */
    private string $place = 'home';
    /** The step of scan() being done (STEPS), for what a check stopped by its time limit keeps of the one before (carried()). */
    private string $step = 'public';
    /** @var array<string, array<string, mixed>> the paths compared with the lists in this check, by place ("public", "home") */
    private array $listed = [];
    /** @var array<string, true> the folders whose lists were read in this check ("versions/<name>/", "" the folder as made) */
    private array $versionsRead = [];
    /** @var list<array<string, mixed>> the findings so far (scan()'s), kept by a check stopped by its time limit */
    private array $sofar = [];
    /** The known files compared so far (scan()'s) */
    private int $sofarKnown = 0;
    /** Whether there were more version folders than VERSIONS_READ */
    private bool $versionsOver = false;
    /** Whether aboveNow() passed over folders above that PHP may not look at (open_basedir) */
    private bool $aboveUnseen = false;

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
        /** Whether the site's folder's .htaccess files are compared with those accepted (not where the operator keeps WebGenEngine's block out: siteHtaccess false) */
        private readonly bool $siteCompared = true,
        /** The editor's public folder as the request reached it (SCRIPT_FILENAME's folder, not made real): the folders above it as Apache walks them */
        private readonly ?string $publicServed = null,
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
        /**
         * The version folder (versions/<name>) the updater's state names as on trial as a switch wrote
         * it (Updates::switchedTrial), or null: a trial.json in the version folder running is told of
         * when it is not that one. Null here: not asked.
         *
         * @var (\Closure(): ?string)|null
         */
        private readonly ?\Closure $trial = null,
        /**
         * The .htaccess below the site's folder whose block WebGenEngine writes, by their paths from it:
         * the editions' folders' (standalone-editions.md §0.7). Where its block is the one WebGenEngine
         * writes (ownBlockOutside()), the configs the check compares (configsNow()) leave the block out:
         * WebGenEngine's own writing is no change, any other is. None: as before.
         *
         * @var list<string>
         */
        private readonly array $ownBlocks = [],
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
        $sizes = [];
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
                    $bytes = (string) file_get_contents($home . '/' . $rel);
                    $files[$rel] = hash('sha256', $bytes);
                    // Its size, and its line ends (what CRLF adds): a file of another size is changed,
                    // told without reading it (security-status.md §4.1; the review of #271, information 3).
                    $sizes[$rel] = ['bytes' => strlen($bytes), 'lf' => substr_count($bytes, "\n")];
                }
            }
        }
        ksort($files, SORT_STRING);
        ksort($sizes, SORT_STRING);
        return [
            'wge' => 'checksums',
            'v' => 1,
            'algorithm' => 'sha256',
            'made' => gmdate('Y-m-d\TH:i:s\Z', $at ?? time()),
            'home' => $files,
            'sizes' => $sizes,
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
     * WebGenEngine's block of a .htaccess, from its first mark to its last (no line end after), with
     * CRLF as LF, or null. Where it is, Htaccess::blockAt() says, on the bytes as they are: the one
     * rule the lines outside it, the writing of it and the installer go by too (a mark with "\r\r\n"
     * after it is no mark to any of them; the review of 2026-12-11, §4.8).
     */
    public static function block(string $text): ?string
    {
        [$begin, $end] = Htaccess::blockAt($text);
        return $begin === null ? null : str_replace("\r\n", "\n", substr($text, $begin, $end - $begin));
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
        // Where the block is, on the bytes as they are (block()); CRLF made LF after, which leaves
        // every line where it was.
        [$begin, $end] = Htaccess::blockAt($text);
        [$from, $to] = $begin === null ? [-1, -2] : [substr_count($text, "\n", 0, $begin), substr_count($text, "\n", 0, $end)];
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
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
     * The lines of a .htaccess outside WebGenEngine's block, the block as one line in its place (at
     * the end when there is none, where Htaccess::withBlock() puts one), put right only as far as
     * WebGenEngine's own writing of its block changes them: CRLF read as LF, and the line ends next to
     * the block and at the file's two ends not counted. Nothing else is read as Apache would read it,
     * so no way of reading a .htaccess otherwise than the check does hides a change here (§4.8).
     *
     * @return list<string>
     */
    public static function outsideLines(string $text): array
    {
        $parts = self::outsideParts($text);
        return [...self::linesOf($parts['before']), self::BLOCK_LINE, ...self::linesOf($parts['after'])];
    }

    /**
     * What is hashed and kept of the lines outside the block: the part before it and the part after it
     * (outsideParts()), told apart by the first one's length, so that no line written there can pass
     * for the block.
     */
    public static function outsideText(string $text): string
    {
        $parts = self::outsideParts($text);
        return self::keyOf($parts['before'], $parts['after']);
    }

    private static function keyOf(string $before, string $after): string
    {
        return strlen($before) . ':' . $before . $after;
    }

    /** A part's lines ("" has none). */
    private static function linesOf(string $part): array
    {
        return $part === '' ? [] : explode("\n", $part);
    }

    /**
     * The parts of a .htaccess before and after WebGenEngine's block (Htaccess::blockAt(), on the bytes
     * as they are), each with CRLF as LF and without the line ends at its two ends; the whole file is
     * before the block when there is none. With whether there is one, and the line of the file each
     * part starts on.
     *
     * @return array{before: string, after: string, block: bool, beforeFrom: int, afterFrom: int}
     */
    private static function outsideParts(string $text): array
    {
        [$begin, $end] = Htaccess::blockAt($text);
        [$before, $after, $afterAt] = $begin === null ? [$text, '', 0] : [substr($text, 0, $begin), substr($text, (int) $end), (int) $end];
        $lead = static fn (string $part): int => strlen($part) - strlen(ltrim($part, "\r\n"));
        $part = static fn (string $part): string => str_replace("\r\n", "\n", trim($part, "\r\n"));
        return [
            'before' => $part($before),
            'after' => $part($after),
            'block' => $begin !== null,
            'beforeFrom' => substr_count(substr($before, 0, $lead($before)), "\n") + 1,
            'afterFrom' => substr_count(substr($text, 0, $afterAt + $lead($after)), "\n") + 1,
        ];
    }

    /**
     * What changed in the lines outside the block from those accepted, side by side (before the block,
     * after it): each line added, with its line in the file, and each taken away, with where it was
     * among those accepted on its side, as the shortest edit finds them (a line moved is one taken
     * away and one added). Past DIFF_LINES lines on a side, or too many lines that differ to compare,
     * only how many lines there are.
     *
     * @param array{before: string, after: string} $was
     * @param array{before: string, after: string, beforeFrom: int, afterFrom: int} $now
     * @return array<string, mixed>
     */
    private static function lineChanges(array $was, array $now): array
    {
        $count = static fn (string $part): int => $part === '' ? 0 : substr_count($part, "\n") + 1;
        $counts = ['lineCount' => $count($now['before']) + $count($now['after']), 'acceptedLineCount' => $count($was['before']) + $count($was['after'])];
        $added = [];
        $removed = [];
        foreach (['before', 'after'] as $side) {
            $edit = max($count($was[$side]), $count($now[$side])) > self::DIFF_LINES ? null : self::edit(self::linesOf($was[$side]), self::linesOf($now[$side]));
            if ($edit === null) {
                return ['many' => true, 'acceptable' => false] + $counts;
            }
            foreach ($edit[0] as [$at, $line]) {
                $removed[] = ['side' => $side, 'line' => $at + 1, 'text' => $line];
            }
            foreach ($edit[1] as [$at, $line]) {
                $added[] = ['side' => $side, 'line' => $now[$side . 'From'] + $at, 'text' => $line];
            }
        }
        return self::shownLines($added, $removed);
    }

    /**
     * Lines added and taken away as the screen shows them: all, whole, when there are at most
     * ACCEPT_LINES of them of at most LINE_SHOWN letters each ("acceptable": the admin sees every one
     * of them); else the first SHOW_LINES each way, cut. In letters (shown()).
     *
     * @param list<array{side: string, line: int, text: string}> $added
     * @param list<array{side: string, line: int, text: string}> $removed
     * @return array{added: list<array<string, mixed>>, addedCount: int, removed: list<array<string, mixed>>, removedCount: int, acceptable: bool}
     */
    private static function shownLines(array $added, array $removed): array
    {
        $whole = count($added) + count($removed) <= self::ACCEPT_LINES;
        foreach ($whole ? [...$added, ...$removed] : [] as $c) {
            if (mb_strlen(self::shown($c['text'])) > self::LINE_SHOWN) {
                $whole = false;
                break;
            }
        }
        $show = static function (array $list) use ($whole): array {
            $out = [];
            foreach ($whole ? $list : array_slice($list, 0, self::SHOW_LINES) as $c) {
                $out[] = ['side' => $c['side'], 'line' => $c['line'], 'text' => self::cut(self::shown($c['text']), $whole)];
            }
            return $out;
        };
        return ['added' => $show($added), 'addedCount' => count($added), 'removed' => $show($removed), 'removedCount' => count($removed), 'acceptable' => $whole];
    }

    /** A line in letters, whole, or cut at SHOW_LETTERS when not all is shown. */
    private static function cut(string $text, bool $whole): string
    {
        return $whole || mb_strlen($text) <= self::SHOW_LETTERS ? $text : mb_substr($text, 0, self::SHOW_LETTERS) . '…';
    }

    /**
     * The shortest edit from $a to $b: [the lines taken away, by their place in $a; the lines added,
     * by their place in $b], or null when the lines that differ (those alike at both ends left out)
     * are too many to compare.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return array{0: list<array{0: int, 1: string}>, 1: list<array{0: int, 1: string}>}|null
     */
    private static function edit(array $a, array $b): ?array
    {
        $n = count($a);
        $m = count($b);
        $p = 0;
        while ($p < $n && $p < $m && $a[$p] === $b[$p]) {
            $p++;
        }
        $s = 0;
        while ($s < $n - $p && $s < $m - $p && $a[$n - 1 - $s] === $b[$m - 1 - $s]) {
            $s++;
        }
        $x = array_slice($a, $p, $n - $p - $s);
        $y = array_slice($b, $p, $m - $p - $s);
        $nx = count($x);
        $ny = count($y);
        if ($nx * $ny > self::DIFF_CELLS) {
            return null;
        }
        // The most lines in common from each place to the end.
        $l = array_fill(0, $nx + 1, array_fill(0, $ny + 1, 0));
        for ($i = $nx - 1; $i >= 0; $i--) {
            for ($j = $ny - 1; $j >= 0; $j--) {
                $l[$i][$j] = $x[$i] === $y[$j] ? $l[$i + 1][$j + 1] + 1 : max($l[$i + 1][$j], $l[$i][$j + 1]);
            }
        }
        $gone = [];
        $new = [];
        for ($i = 0, $j = 0; $i < $nx || $j < $ny;) {
            if ($i < $nx && $j < $ny && $x[$i] === $y[$j]) {
                $i++;
                $j++;
            } elseif ($j >= $ny || ($i < $nx && $l[$i + 1][$j] >= $l[$i][$j + 1])) {
                $gone[] = [$p + $i, $x[$i]];
                $i++;
            } else {
                $new[] = [$p + $j, $y[$j]];
                $j++;
            }
        }
        return [$gone, $new];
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
     * "unfinished" (reason "time") when it was not through the files within $limitMs (cron's, from the
     * command line, where PHP has no time limit of its own: the review of #271, information 1): what
     * it found so far is kept then, with "incomplete" (what: "time") where it stopped, so that a change
     * found is told at once (the review of #301, middle 1); but it is not a check completed: its try is
     * left marked, as a check ended any other way leaves it, and the time of the last one completed
     * is kept with it ("completed"; §13.1, §13.2). The summary's ($by "summary") stopped so, having found
     * nothing the one kept (of this list) had not, is not written ("unkept": "partial"; §4.5.1).
     *
     * @return array<string, mixed>
     */
    public function check(string $by, ?int $limitMs = null): array
    {
        $this->deadline = $limitMs === null ? null : self::deadlineIn($limitMs);
        try {
            return $this->checkNow($by);
        } finally {
            $this->deadline = null;
            $this->sofar = [];
            $this->sofarKnown = 0;
        }
    }

    /**
     * hrtime() $limitMs from now, as [seconds, nanoseconds]: whole numbers of 32 bits each (hrtime(true)
     * is a float on a PHP of 32 bits, and seconds times 10^9 is past 32 bits).
     *
     * @return array{0: int, 1: int}
     */
    private static function deadlineIn(int $limitMs): array
    {
        [$seconds, $nanoseconds] = hrtime();
        $seconds += intdiv($limitMs, 1000);
        $nanoseconds += ($limitMs % 1000) * 1_000_000;
        if ($nanoseconds < 0) {
            $nanoseconds += 1_000_000_000;
            $seconds--;
        } elseif ($nanoseconds >= 1_000_000_000) {
            $nanoseconds -= 1_000_000_000;
            $seconds++;
        }
        return [$seconds, $nanoseconds];
    }

    /** @return array<string, mixed> */
    private function checkNow(string $by): array
    {
        $before = $this->latest();
        $listFile = $this->listFile();
        $listRel = $this->programPrefix() . self::LIST_FILE;
        if (!file_exists($listFile) && !is_link($listFile)) {
            // A list that was checked with before and is gone now: taking it away must not stop the
            // checks, nor taking away the last result with it (the database remembers too).
            $seen = $before['list'] ?? $this->remembered();
            if ($seen === null && !file_exists($this->data . '/' . self::STATE_FILE) && !file_exists($this->data . '/' . self::TRIES_FILE)) {
                return ['state' => 'none'];
            }
            $this->trying($by);
            return $this->keep($by, $before, $seen ?? '', null, 0, [$this->finding('home', $listRel, 'list-missing')]);
        }
        // Begun: marked before anything that could stop it (§13.1), taken away once its result is written.
        $begun = $this->trying($by);
        $text = self::readSmall($listFile, self::READ_STATE);
        $list = $text === null ? null : self::readList($text);
        if ($list === null) {
            return $this->keep($by, $before, $text === null ? '' : hash('sha256', $text), null, 0, [$this->finding('home', $listRel, 'list-broken')]);
        }
        $listHash = hash('sha256', (string) $text);
        $this->remember($listHash);
        $late = false;
        try {
            [$known, $findings] = $this->scan($list);
        } catch (IntegrityLate) {
            // Past the time limit: what was found so far, and where it stopped (§13.2), with what the
            // check before found where this one did not reach (carried()).
            $late = true;
            $known = $this->sofarKnown;
            $findings = $this->carried($before, $this->ending($this->sofar, $this->place));
        }
        // A list an update brought: the one its signed manifest names, or said not to be (updates.md §7).
        // A version folder must have that manifest (taking it away must not stop the check); the folder
        // as made has none to have.
        $signed = $this->signed === null ? null : ($this->signed)($this->program ?? $this->home, (string) $text);
        if ($signed === false || ($signed !== true && $this->programPrefix() !== '')) {
            array_unshift($findings, $this->finding('home', $listRel, 'list-broken', 'signature'));
        }
        if ($late && $by === 'summary' && $before !== null && ($before['list'] ?? null) === $listHash && !self::foundNew($before, $findings)) {
            // The summary's check stopped by its time limit having found nothing the one kept (of this list)
            // had not: that one stays (§4.5.1; the review of #385/#386, middle 1). Written, it would put a
            // completed check back to "incomplete" on a site whose check takes longer than the summary's
            // limit but ends within cron's: the files' alarm bad an hour after cron's check each day, and
            // good again at the next (the e-mail each time). Its try is left marked, as when it is written.
            $this->endedLate($begun);
            return ['state' => 'unfinished', 'reason' => 'time', 'kept' => false, 'unkept' => 'partial', 'findings' => $findings];
        }
        $kept = $this->keep($by, $before, $listHash, $list['made'], $known, $findings, $late);
        return $late ? ['state' => 'unfinished', 'reason' => 'time'] + $kept : $kept;
    }

    /** Whether $findings hold one that the check kept ($before) did not (by id), where it stopped ("incomplete", "time") aside. */
    private static function foundNew(array $before, array $findings): bool
    {
        $was = [];
        foreach ($before['findings'] ?? [] as $f) {
            if (is_array($f) && is_string($f['id'] ?? null)) {
                $was[$f['id']] = true;
            }
        }
        foreach ($findings as $f) {
            if (!isset($was[$f['id']]) && !($f['kind'] === 'incomplete' && ($f['what'] ?? null) === 'time')) {
                return true;
            }
        }
        return false;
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

    /** Whether the list there is read whole (there, a file, not over what is read of it): else a check says it broken at once. */
    public function listReadable(): bool
    {
        return $this->hasList() && self::readSmall($this->listFile(), self::READ_STATE) !== null;
    }

    /**
     * The last check kept, when it was made with the list there now (its SHA-256 the same): null when
     * there is none, it is another list's, or there is no list to read. Nothing is checked: what the
     * summary answers with at once (Security::summary, security-status.md §4.5.1).
     *
     * @return array<string, mixed>|null
     */
    public function latestForList(): ?array
    {
        $latest = $this->latest();
        $text = $latest !== null && $this->hasList() ? self::readSmall($this->listFile(), self::READ_STATE) : null;
        return $text !== null && ($latest['list'] ?? null) === hash('sha256', $text) ? $latest : null;
    }

    /** Whether the last check completed is younger than $ms (and not dated after now): one stopped by its time limit is not. */
    public function checkedWithin(int $ms): bool
    {
        $at = self::completedAt($this->latest());
        $now = ($this->now)();
        return $at !== null && $at <= $now && $now - $at < $ms;
    }

    /**
     * When the last check completed, from the last one kept ($latest, latest()): its time, or, when it
     * was stopped by its time limit, the time it kept of the last one completed before it (null: none).
     */
    public static function completedAt(?array $latest): ?int
    {
        if ($latest === null) {
            return null;
        }
        $at = array_key_exists('completed', $latest) ? $latest['completed'] : $latest['at'];
        return is_int($at) ? $at : null;
    }

    /**
     * The checks begun and not completed (TRIES_FILE, security-status.md §13.1): when the first of
     * them was begun and the last, and the last that was not the summary's ("other": null when every
     * one since the last completed was the summary's), or null (none, or a mark that cannot be read).
     * "late": the last of the summary's known to have ended by its time limit alone, having found nothing
     * new (endedLate()); null when none is, or a try since ended any other way.
     *
     * @return array{since: int, last: int, other: ?int, late: ?int}|null
     */
    public function tries(): ?array
    {
        $text = self::readSmall($this->data . '/' . self::TRIES_FILE, self::READ_TEXT);
        $mark = $text === null ? null : json_decode($text, true);
        if (!is_array($mark) || ($mark['v'] ?? null) !== 1 || !is_int($mark['since'] ?? null) || !is_int($mark['last'] ?? null)) {
            return null;
        }
        // Written only by the summary's tries (§4.5.1); a mark without it (cron's, the screen's, an
        // older version's) is of tries that were not the summary's alone.
        $other = array_key_exists('other', $mark) ? (is_int($mark['other']) ? $mark['other'] : null) : $mark['last'];
        return ['since' => $mark['since'], 'last' => $mark['last'], 'other' => $other, 'late' => is_int($mark['late'] ?? null) ? $mark['late'] : null];
    }

    /**
     * Whether a check was begun less than $ms ago and not completed. A try dated over
     * FAILING_AHEAD_MS ahead (a clock set back since) is not waited for; one less far ahead is.
     * $others: only a try that was not the summary's (§4.5.1): cron waits an hour after a check of its
     * own or of the screen that did not end, never after the summary's, which has a shorter limit than
     * cron's (Security::SUMMARY_LIMIT_MS): its try stopped says nothing of whether cron's would end.
     */
    public function triedWithin(int $ms, bool $others = false): bool
    {
        $tries = $this->tries();
        $last = $others ? ($tries['other'] ?? null) : ($tries['last'] ?? null);
        $now = ($this->now)();
        return $last !== null && $last <= $now + self::FAILING_AHEAD_MS && $now - $last < $ms;
    }

    /**
     * The summary's try marked before its check is left for after the answer (Security::summary,
     * security-status.md §4.5.1): the time marked, or null when the mark cannot be written (the data
     * folder not writable, the disk or the quota full). Then the check's result could not be kept either,
     * and the summary checks in the request, as before (the review of #385/#386, high 1).
     */
    public function markTry(string $by): ?int
    {
        // (One marked before and never checked after is not this one.)
        $this->marked = null;
        return $this->marked = $this->trying($by);
    }

    /**
     * The summary's try begun at $begun ended by its time limit, having found nothing new: said in its
     * mark ("late"), where no other was begun since. Only such a try may be left to cron's daily check
     * (Security::cronCompletes); one that ended any other way (killed, its result found and not kept) is not.
     */
    private function endedLate(?int $begun): void
    {
        $tries = $this->tries();
        if ($tries !== null && $tries['last'] === $begun) {
            self::writeFile($this->data . '/' . self::TRIES_FILE, self::json(['v' => 1, 'late' => $begun] + $tries) . "\n");
        }
    }

    /**
     * $run under the summary's lock (SUMMARY_LOCK, never waited for): null, $run not run, while another
     * holds it. Where the lock cannot be opened, $run is run (the mark still keeps the checks apart).
     */
    public function summaryLocked(\Closure $run): mixed
    {
        $file = $this->data . '/' . self::SUMMARY_LOCK;
        $handle = is_link($file) ? false : @fopen($file, 'c');
        if ($handle === false) {
            return $run();
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        try {
            return $run();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * A check begun (TRIES_FILE): the first try's time kept, unless it is dated over FAILING_AHEAD_MS
     * ahead (a clock set back since: counted again from now). Nothing when it cannot be written: then
     * the result cannot be either, and cron's runs tell of a last check grown old (Security::alarms).
     * The summary's ($by "summary", §4.5.1) keeps the last try that was not its own ("other"), and
     * writes it; any other's leaves it out (it is its own "last"). It keeps "late" too, but only where the
     * try before ended so: a try that ended any other way is not forgotten at the next. The try markTry()
     * marked is this check's own: not marked again. The time marked, or null when it cannot be written.
     */
    private function trying(string $by): ?int
    {
        $now = ($this->now)();
        $tries = $this->tries();
        $marked = $this->marked;
        $this->marked = null;
        if ($by === 'summary' && $marked !== null && ($tries['last'] ?? null) === $marked) {
            return $marked;
        }
        $since = $tries['since'] ?? $now;
        $mark = ['v' => 1, 'since' => $since > $now + self::FAILING_AHEAD_MS ? $now : $since, 'last' => $now];
        if ($by === 'summary') {
            $mark['other'] = $tries['other'] ?? null;
            $mark['late'] = $tries !== null && $tries['late'] === $tries['last'] ? $tries['late'] : null;
        }
        return self::writeFile($this->data . '/' . self::TRIES_FILE, self::json($mark) . "\n") ? $now : null;
    }

    /**
     * The places looked through with the list: [known files compared, findings with their paths as
     * bytes]. In the order of STEPS: first what is compared with the lists (the public folder's two, the
     * WebGenEngine folder's files) and the .htaccess compared with those accepted, then every place's
     * names (the public folder, the data folder, the WebGenEngine folder), last what must be read to be
     * told (a .user.ini, a php.ini, the data folder's .htaccess, the site's folder's), so that a check
     * stopped by its time limit has compared the files and looked at the names (the second review of
     * #301, low 2). Each place with its own limit, so that what fills one place does not hide another.
     *
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    private function scan(array $list): array
    {
        $this->budget = ['public' => $this->lookAt, 'data' => $this->lookAt, 'home' => $this->lookAt];
        $this->names = self::LOOK_AT_NAMES;
        $this->unreadable = [];
        $this->told = [];
        $this->versionsOver = false;
        $this->versionsRead = [];
        $this->listed = ['public' => $list['public']];
        $findings = [];
        $known = 0;
        // What a check stopped by its time limit keeps (check()).
        $this->sofar = &$findings;
        $this->sofarKnown = &$known;
        $publicThere = $this->public !== null && is_dir($this->public);
        $siteCompared = $this->site !== null && $this->siteCompared && $this->db !== null;
        // The files whose names alone do not tell what they are, read in the last steps, by place.
        $reads = ['public' => [], 'data' => []];

        // The editor's public folder: its index.php and .htaccess by their own parts, and what is
        // outside WebGenEngine's block of the .htaccess.
        $this->stepTo('public');
        if (!$publicThere) {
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
            // And whatever changed outside the block since the admin accepted it (or the first
            // check saw it), whether the directives above know it or not (§4.8).
            $this->addChange($findings, 'public', '.htaccess', 'outside-changed', 'lines', $this->outsideChange('public'));
        }

        // Every program folder of the WebGenEngine folder, each by its own list (updates.md §7): every
        // file listed, compared.
        $this->stepTo('home');
        [$homeList, $listsBroken, $listsTaken, $homeSizes] = $this->homeList($list);
        $this->listed['home'] = $homeList;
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
            // Back to the kit as made: one of the index.php this version's own (signed) list names. One
            // that names a version folder taken away since (the version before this one, once a later
            // one was kept) is no way back, not a before.json changed (namesGone(), 2026-12-17).
            $indexes = self::indexesOf($listsTaken[$rel]);
            if ($text === null || (self::beforeProblem($text, $this->home, $this->public . '/index.php', $listOf, $indexes) !== null
                && !self::namesGone($text, $this->home, $this->public . '/index.php', $indexes))) {
                $this->add($findings, $this->finding('home', $rel . 'before.json', 'changed', 'before'));
            }
        }
        // The version running's trial.json: only the one a switch wrote, as the updater's state says
        // (one put there would have the version taken for one on trial; the third review of 2026-12-11).
        $running = $this->programPrefix();
        if ($running !== '' && $this->trial !== null) {
            $trialFile = $this->home . '/' . $running . 'trial.json';
            if ((file_exists($trialFile) || is_link($trialFile)) && ($this->trial)() !== rtrim($running, '/')) {
                $this->add($findings, $this->finding('home', $running . 'trial.json', 'changed', 'trial'));
            }
        }
        foreach ($homeList as $rel => $sha) {
            $known++;
            $state = $this->compare($this->home . '/' . $rel, $sha, 'file', $homeSizes[$rel] ?? null);
            if ($state !== 'same') {
                $this->add($findings, $this->finding('home', $rel, $state));
            }
            $this->inTime();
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

        // The site's folder: never looked into for strangers (its own scripts), but its .htaccess
        // outside the block, and the .htaccess, .user.ini and php.ini below it (the last step), against
        // those accepted (§4.8; the review of 2026-12-11), so that cron's check keeps and compares them too.
        if ($siteCompared) {
            $this->stepTo('site');
            $this->budget['site'] = self::LOOK_AT_NAMES;
            if (!is_dir($this->site) && $this->keptRoot() !== null) {
                // The lines were kept for a folder that is not where settings.php says now.
                $this->add($findings, $this->finding('site', '', 'site-missing'));
            } elseif (is_dir($this->site)) {
                $this->addChange($findings, 'site', '.htaccess', 'outside-changed', 'lines', $this->outsideChange('site'));
            }
        }
        // The folders above both: their .htaccess (the second review of 2026-12-11).
        if ($this->db !== null) {
            $this->stepTo('above');
            $this->aboveUnseen = false;
            $this->addChange($findings, 'above', '', 'above-changed', 'configs', $this->aboveChange());
            if ($this->aboveUnseen) {
                // Some of them PHP may not look at (open_basedir): said, never silent (a notice: nothing is known to be wrong).
                $this->add($findings, $this->finding('above', '', 'above-unseen'));
            }
        }

        // The public folder's other entries: scripts and what changes how PHP runs there are strangers
        // (its other files are never served: every request goes to index.php).
        if ($publicThere) {
            $this->stepTo('public-names');
            foreach ($this->walk('public', $this->public, array_filter([$this->home, $this->data, $this->site])) as [$rel, $type]) {
                $this->inTime();
                if (isset($list['public'][$rel])) {
                    continue;
                }
                if ($type === 'file' && self::readFor($rel, false)) {
                    $reads['public'][] = $rel;
                    continue;
                }
                $kind = $type === 'file' ? $this->strangerIn($this->public . '/' . $rel, $rel, false) : 'other';
                if ($kind !== null) {
                    $this->add($findings, $this->entryFinding('public', $rel, $type, $kind));
                }
            }
        }
        // The data folder: the people's files are not looked at; only what could run, or change what
        // is refused there. The quarantine and the backups' pictures have names of a known shape.
        $this->stepTo('data-names');
        $dataListed = $this->inside($this->data, $this->home) && isset($homeList[$this->relative($this->home, $this->data) . '/.htaccess']);
        foreach ($this->walk('data', $this->data, array_filter([$this->site]), [self::QUARANTINE, 'backups/media']) as [$rel, $type]) {
            $this->inTime();
            if ($rel === '.htaccess') {
                // On the list (the data folder in the WebGenEngine folder): compared with it above.
                if ($dataListed) {
                    continue;
                }
                if ($type === 'file') {
                    $reads['data'][] = $rel;
                } else {
                    $this->add($findings, $this->finding('data', $rel, 'changed'));
                }
                continue;
            }
            if (str_starts_with($rel, self::QUARANTINE . '/')) {
                if ($type === 'file' && $rel === self::QUARANTINE . '/.htaccess') {
                    $reads['data'][] = $rel;
                    continue;
                }
                $finding = $this->inQuarantine($rel, $type);
                if ($finding !== null) {
                    $this->add($findings, $finding);
                }
                continue;
            }
            if ($type === 'file' && str_starts_with($rel, 'backups/media/') && substr_count($rel, '/') === 2 && preg_match(self::MEDIA_NAME, basename($rel)) === 1) {
                continue;
            }
            if ($type === 'file' && self::readFor($rel, true)) {
                $reads['data'][] = $rel;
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
        // The WebGenEngine folder: any file not listed is a stranger.
        $this->stepTo('home-names');
        $notRead = [];
        foreach ($this->walk('home', $this->home, array_filter([$this->data, $this->site])) as [$rel, $type]) {
            $this->inTime();
            if (isset($homeList[$rel]) || $rel === self::LIST_FILE || in_array($rel, self::OPERATOR, true) || self::versionFile($rel)) {
                continue;
            }
            // In a version folder whose list was not read (more than VERSIONS_READ): that folder told of
            // once, not looked through (the second review of #301, low 4), rather than each file in it.
            $folder = $this->versionsOver ? $this->versionNotRead($rel) : null;
            if ($folder !== null) {
                if (!isset($notRead[$folder])) {
                    $notRead[$folder] = true;
                    $this->add($findings, $this->finding('home', $folder, 'incomplete', 'version'));
                }
                continue;
            }
            $name = basename($rel);
            $script = preg_match(self::SCRIPT, $name) === 1;
            if ($type === 'file' && !$script && (in_array($name, self::JUNK, true) || str_starts_with($name, '._'))) {
                continue;
            }
            $this->add($findings, $this->entryFinding('home', $rel, $type, $this->kindOf($rel, $script, true)));
        }

        // What the names did not tell: a .user.ini or php.ini, read as PHP reads it.
        if ($publicThere) {
            $this->stepTo('public-reads');
            foreach ($reads['public'] as $rel) {
                $this->inTime();
                $kind = $this->strangerIn($this->public . '/' . $rel, $rel, false);
                if ($kind !== null) {
                    $this->add($findings, $this->entryFinding('public', $rel, 'file', $kind));
                }
            }
        }
        // And in the data folder, its .htaccess too (WebGenEngine's own refuses everything).
        $this->stepTo('data-reads');
        foreach ($reads['data'] as $rel) {
            $this->inTime();
            if ($rel === '.htaccess') {
                if (!self::denies((string) self::readSmall($this->data . '/.htaccess', self::READ_TEXT))) {
                    $this->add($findings, $this->finding('data', $rel, 'changed'));
                }
                continue;
            }
            if (str_starts_with($rel, self::QUARANTINE . '/')) {
                $finding = $this->inQuarantine($rel, 'file');
                if ($finding !== null) {
                    $this->add($findings, $finding);
                }
                continue;
            }
            $kind = $this->strangerIn($this->data . '/' . $rel, $rel, true);
            if ($kind !== null) {
                $this->add($findings, $this->entryFinding('data', $rel, 'file', $kind));
            }
        }
        // The site's folder's .htaccess, .user.ini and php.ini below it, each read and hashed.
        if ($siteCompared && is_dir($this->site)) {
            $this->stepTo('site-configs');
            $this->addChange($findings, 'site', '', 'configs-changed', 'configs', $this->configsChange());
        }
        return [$known, $this->ending($findings, null)];
    }

    /** The step of scan() begun, and the place it looks through (STEPS). */
    private function stepTo(string $step): void
    {
        $this->step = $step;
        $this->place = self::STEPS[$step];
    }

    /** Whether what a plain file not in the list is takes reading it (strangerIn()): then it is read in the last steps (scan()). */
    private static function readFor(string $rel, bool $inData): bool
    {
        $name = basename($rel);
        return preg_match(self::SCRIPT, $name) !== 1 && (($inData && $name === '.htaccess') || in_array(strtolower($name), ['.user.ini', 'php.ini'], true));
    }

    /** The version folder ("versions/<name>") a path of the WebGenEngine folder is in when its list was not read this check, or null. */
    private function versionNotRead(string $rel): ?string
    {
        $parts = explode('/', $rel, 3);
        return count($parts) === 3 && $parts[0] === self::VERSIONS && preg_match(self::VERSION_FOLDER, $parts[1]) === 1 && !isset($this->versionsRead[$parts[0] . '/' . $parts[1] . '/'])
            ? $parts[0] . '/' . $parts[1]
            : null;
    }

    /**
     * The findings of a check stopped by its time limit ($findings, ending()'s), with those of the check
     * before in the steps this one did not reach (the one it stopped in too), as they were found (their
     * "since" kept by keep()), unless found now: a change found is told until a check that reaches it
     * no more finds it (the second review of #301, low 3; before, a check stopped early dropped it).
     * Not the time limit's "incomplete" of the check before, nor what is not found in a step (the
     * list's own: list-missing, the running list's list-broken, told before any step), and at most
     * MAX_FINDINGS by place.
     *
     * @param list<array<string, mixed>> $findings
     * @return list<array<string, mixed>>
     */
    private function carried(?array $before, array $findings): array
    {
        $steps = array_keys(self::STEPS);
        $at = (int) array_search($this->step, $steps, true);
        $now = array_fill_keys(array_column($findings, 'id'), true);
        foreach ($before['findings'] ?? [] as $f) {
            if (!is_array($f) || !is_string($f['id'] ?? null) || isset($now[$f['id']]) || !is_string($f['scope'] ?? null) || !is_string($f['path'] ?? null) || !is_string($f['kind'] ?? null)
                || ($f['kind'] === 'incomplete' && ($f['what'] ?? null) === 'time')) {
                continue;
            }
            // The path as bytes again (keep() shows it in letters, with its bytes beside when it is not those).
            $path = is_string($f['pathHex'] ?? null) ? @hex2bin($f['pathHex']) : $f['path'];
            $step = is_string($path) ? $this->stepOf($f['scope'], $path, $f['kind'], is_string($f['what'] ?? null) ? $f['what'] : null) : null;
            if ($step === null || array_search($step, $steps, true) < $at || ($this->told[$f['scope']] ?? 0) >= self::MAX_FINDINGS) {
                continue;
            }
            $this->told[$f['scope']] = ($this->told[$f['scope']] ?? 0) + 1;
            unset($f['since'], $f['pathHex']);
            $f['path'] = $path;
            $findings[] = $f;
            $now[$f['id']] = true;
        }
        return $findings;
    }

    /** The step of scan() (STEPS) that finds a finding of this kind at this path, or null for one found before them (the list's own). */
    private function stepOf(string $scope, string $path, string $kind, ?string $what): ?string
    {
        return match ($scope) {
            'public' => in_array($kind, ['unchecked', 'changed', 'missing', 'outside', 'outside-changed', 'outside-unchecked'], true) || isset($this->listed['public'][$path])
                ? 'public'
                : ($kind === 'unknown' && in_array(strtolower(basename($path)), ['.user.ini', 'php.ini'], true) ? 'public-reads' : 'public-names'),
            'home' => match (true) {
                $kind === 'list-missing', $kind === 'list-broken' && $path === $this->programPrefix() . self::LIST_FILE => null,
                in_array($kind, ['list-broken', 'changed', 'missing', 'settings'], true), isset($this->listed['home'][$path]) => 'home',
                default => 'home-names',
            },
            'data' => $kind === 'changed' || ($kind === 'unknown' && $what === 'config') ? 'data-reads' : 'data-names',
            'site' => $kind === 'site-missing' || ($path === '.htaccess' && in_array($kind, ['outside-changed', 'outside-unchecked'], true)) ? 'site' : 'site-configs',
            'above' => 'above',
            default => null,
        };
    }

    /**
     * The findings of scan() with what it could not look through: the folders that could not be
     * listed, and each place not looked through to its end (past its limit of entries or of findings,
     * more version folders than are read, or, $late, the place where the time limit stopped the check:
     * "incomplete" with what "time").
     *
     * @param list<array<string, mixed>> $findings
     * @return list<array<string, mixed>>
     */
    private function ending(array $findings, ?string $late): array
    {
        foreach ($this->unreadable as $f) {
            $this->add($findings, $f);
        }
        $incomplete = array_keys(array_filter($this->budget, static fn (int $left): bool => $left < 0));
        if ($this->names < 0) {
            $incomplete[] = 'data';
        }
        if ($this->versionsOver) {
            $incomplete[] = 'home';
        }
        foreach (array_unique($incomplete) as $scope) {
            if ($scope !== $late) {
                $findings[] = $this->finding($scope, '', 'incomplete');
            }
        }
        if ($late !== null) {
            $findings[] = $this->finding($late, '', 'incomplete', 'time');
        }
        return $findings;
    }

    // ------------------------------------------------------------ the lines outside the block (§4.8)

    /**
     * How the lines outside WebGenEngine's block of a .htaccess watched here ("public": the editor's
     * public folder's, "site": the published site's) differ from those accepted: null where nothing is
     * kept for that (no list, no database, no such folder, the site's kept out by the operator; and a
     * file that cannot be read through, of which the other checks tell already), [] when they are the
     * same, ['unchecked' => true] when what was accepted can be neither read nor kept (the database
     * read only or busy: said, never silent), else the change (lineChanges(), with the hash of the
     * lines now and of those accepted, to be accepted by; "otherFolder" when the site's folder is
     * another than the one they were kept for; when and by whom they were accepted). The first time,
     * the lines there are taken as accepted (by "": the first check).
     *
     * @return array<string, mixed>|null
     */
    public function outsideChange(string $scope): ?array
    {
        $now = $this->outsideNow($scope);
        if ($now === null) {
            return null;
        }
        try {
            $kept = $this->accepted($scope);
            if ($kept === null) {
                $this->keepAccepted($scope, $now, '', false, $now['block']);
                return [];
            }
            $this->noteNow($scope, $kept, $now);
        } catch (\Throwable $e) {
            error_log('wge: security: the lines outside the block: ' . $e->getMessage());
            return ['unchecked' => true];
        }
        $sha = hash('sha256', self::keyOf($now['before'], $now['after']));
        $other = $kept['root'] !== null && $now['root'] !== null && $kept['root'] !== $now['root'];
        if (hash_equals($kept['sha256'], $sha) && !$other) {
            return [];
        }
        return ['sha256' => $sha, 'base' => $kept['sha256']] + ($other ? ['otherFolder' => true] : []) + self::lineChanges($kept, $now) + ['accepted' => ['at' => $kept['at'], 'by' => $kept['by']]];
    }

    /**
     * The admin accepts what changed as it is now ("public", "site": the lines outside the block;
     * "site-configs": the site's other .htaccess, .user.ini and php.ini): only what they were shown,
     * all of it. $sha256 is the hash of what is there as it was shown, $base that of what it was
     * compared with: either changed since, it is "stale"; a change not all in the answer (too many
     * lines, a line too long, a file whose lines cannot be shown) is "not-shown". $unseen (the operator,
     * from the command line) takes what is there whatever was shown. Else "no-list" (nothing kept
     * here for it), "no-folder" (the site's folder is not there), "unreadable", "save-failed".
     *
     * @return array<string, mixed>
     */
    public function acceptOutside(string $scope, string $sha256, string $base, string $actor, bool $unseen = false): array
    {
        if ($scope === 'site-configs' || $scope === 'above') {
            return $this->acceptSet($scope, $sha256, $base, $actor, $unseen);
        }
        if (!in_array($scope, ['public', 'site'], true) || $this->db === null || !$this->hasList() || ($scope === 'public' ? $this->public : $this->site) === null || ($scope === 'site' && !$this->siteCompared)) {
            return ['ok' => false, 'reason' => 'no-list'];
        }
        if ($scope === 'site' && !is_dir((string) $this->site)) {
            return ['ok' => false, 'reason' => 'no-folder'];
        }
        $now = $this->outsideNow($scope);
        if ($now === null) {
            return ['ok' => false, 'reason' => 'unreadable'];
        }
        try {
            $kept = $this->accepted($scope);
        } catch (\Throwable $e) {
            error_log('wge: security: accepting the lines outside the block: ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'save-failed'];
        }
        if (!hash_equals(hash('sha256', self::keyOf($now['before'], $now['after'])), $sha256) || (!$unseen && ($kept === null || !hash_equals($kept['sha256'], $base)))) {
            return ['ok' => false, 'reason' => 'stale'];
        }
        if (!$unseen && $kept !== null && !self::lineChanges($kept, $now)['acceptable']) {
            return ['ok' => false, 'reason' => 'not-shown'];
        }
        try {
            // The block seen goes on only in the same folder: accepting the site's lines in a folder siteDir
            // was moved to does not make that folder's own scripts a block taken away (L3).
            $same = $kept === null || $kept['root'] === null || $kept['root'] === $now['root'];
            $at = $this->keepAccepted($scope, $now, $actor, true, ($same && ($kept['block'] ?? false)) || $now['block']);
        } catch (\Throwable $e) {
            error_log('wge: security: accepting the lines outside the block: ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'save-failed'];
        }
        return $this->afterAccepting($scope, $at, $actor);
    }

    /** The operator's acceptOutside(): what is there now, whatever was shown (index.php --accept-htaccess). */
    public function acceptAsItIs(string $scope, string $actor): array
    {
        if ($scope === 'site-configs' || $scope === 'above') {
            $now = $this->setNow($scope);
            return $this->acceptSet($scope, $now === null ? '' : self::configsHash($now), '', $actor, true);
        }
        $now = in_array($scope, ['public', 'site'], true) ? $this->outsideNow($scope) : null;
        return $this->acceptOutside($scope, $now === null ? '' : hash('sha256', self::keyOf($now['before'], $now['after'])), '', $actor, true);
    }

    /**
     * Whether WebGenEngine's block was ever seen in the .htaccess watched (outsideChange() keeps it, and
     * accepting never takes it back) or written there by WebGenEngine (noteBlock()), in this folder:
     * the site's folder then has it taken away, not scripts of its own, when it is gone, and the next
     * publish writes it again (§4.8, R3). Seen or written in another folder (siteDir moved since), it
     * is not this one's: a folder with scripts of its own is left running (the short look, L3). A mark
     * from before it named its folder ("1") is taken as this one's while the lines kept are.
     */
    public function hadBlock(string $scope): bool
    {
        if ($this->db === null || !$this->hasList()) {
            return false;
        }
        try {
            $here = $this->blockFolder($scope);
            $kept = $this->accepted($scope);
            if (($kept['block'] ?? false) && ($kept['root'] === null || $kept['root'] === $here)) {
                return true;
            }
            $q = $this->db->prepare('SELECT v FROM ' . self::TABLE . ' WHERE k = ?');
            $q->execute(['block:' . $scope]);
            $mark = $q->fetchColumn();
            if ($mark === '1') {
                // Before it named its folder: this one's while the lines kept are this folder's (or of none).
                return $kept === null || $kept['root'] === null || $kept['root'] === $here;
            }
            return $here !== null && $mark === $here;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The folder of the .htaccess watched, as the lines kept name it (realpath), or as named when it is not there; null when not known. */
    private function blockFolder(string $scope): ?string
    {
        $folder = $scope === 'site' ? $this->site : $this->public;
        if ($folder === null) {
            return null;
        }
        $real = realpath($folder);
        return $real !== false ? $real : (self::asNamed($folder) ?: null);
    }

    /**
     * WebGenEngine wrote its block in the .htaccess watched (Htaccess::ensureSite() "written" or "kept"):
     * kept at once, not at the next check, so that it taken away before that check is told of as
     * taken away (the second review of 2026-12-11), with the folder it was written in (L3). Never
     * taken back; written in another folder, that folder's in its place.
     */
    public function noteBlock(string $scope): void
    {
        if ($this->db === null || !$this->hasList()) {
            return;
        }
        try {
            $this->makeTable();
            $this->db->prepare('INSERT OR REPLACE INTO ' . self::TABLE . ' (k, v) VALUES (?, ?)')->execute(['block:' . $scope, $this->blockFolder($scope) ?? '1']);
        } catch (\Throwable $e) {
            error_log('wge: security: keeping that the block was written: ' . $e->getMessage());
        }
    }

    /** The check again once something is accepted: the mark uses the last check for an hour. */
    private function afterAccepting(string $scope, int $at, string $actor): array
    {
        try {
            $this->check('accept');
        } catch (\Throwable $e) {
            // Accepted all the same; the next check says what it finds.
            error_log('wge: security: the check after accepting: ' . $e->getMessage());
        }
        return ['ok' => true, 'accepted' => ['scope' => $scope, 'at' => $at, 'by' => $actor]];
    }

    /** A change found, as a finding of the check: nothing, one that cannot be compared, or the change under $key. */
    private function addChange(array &$findings, string $scope, string $path, string $kind, string $key, ?array $change): void
    {
        if ($change === null || $change === []) {
            return;
        }
        $this->add($findings, isset($change['unchecked']) ? $this->finding($scope, $path, 'outside-unchecked') : $this->finding($scope, $path, $kind) + [$key => $change]);
    }

    /**
     * The lines outside the block of a watched .htaccess now, as outsideParts() (none there: as an empty
     * one), with the site's folder's real path ("root"; null for the editor's), or null (see
     * outsideChange()).
     */
    private function outsideNow(string $scope): ?array
    {
        $folder = match ($scope) {
            'public' => $this->public,
            'site' => $this->siteCompared ? $this->site : null,
            default => null,
        };
        if ($folder === null || $this->db === null || !$this->hasList()) {
            return null;
        }
        $root = $scope === 'site' && is_dir($folder) ? (realpath($folder) ?: null) : null;
        $file = $folder . '/.htaccess';
        if (!file_exists($file) && !is_link($file)) {
            return self::outsideParts('') + ['root' => $root];
        }
        $text = self::readSmall($file, self::READ_TEXT);
        return $text === null ? null : self::outsideParts($text) + ['root' => $root];
    }

    /**
     * The lines accepted for a .htaccess: [before, after (outsideParts()), sha256, at, by, block (seen
     * there), root (the site's folder they were kept for)], or null when none are kept. Kept lines that
     * do not read (not as this version writes them) are taken as none, with the block: every line there
     * now is told of until the admin accepts them (never taken again unseen).
     */
    private function accepted(string $scope): ?array
    {
        $this->makeTable();
        $q = $this->db->prepare('SELECT v FROM ' . self::TABLE . ' WHERE k = ?');
        $q->execute(['outside:' . $scope]);
        $row = $q->fetchColumn();
        if ($row === false) {
            return null;
        }
        $kept = json_decode((string) $row, true);
        $before = is_array($kept) && is_string($kept['before'] ?? null) ? base64_decode($kept['before'], true) : false;
        $after = is_array($kept) && is_string($kept['after'] ?? null) ? base64_decode($kept['after'], true) : false;
        if (($kept['v'] ?? null) !== 2 || $before === false || $after === false || hash('sha256', self::keyOf($before, $after)) !== ($kept['sha256'] ?? null) || !is_int($kept['at'] ?? null) || !is_string($kept['by'] ?? null)) {
            return ['before' => '', 'after' => '', 'sha256' => '', 'at' => null, 'by' => null, 'block' => true, 'root' => null];
        }
        return ['before' => $before, 'after' => $after, 'sha256' => $kept['sha256'], 'at' => $kept['at'], 'by' => $kept['by'], 'block' => ($kept['block'] ?? false) === true, 'root' => is_string($kept['root'] ?? null) ? $kept['root'] : null];
    }

    /** Keeps the lines as accepted (in place of any before, or only where none is); when. */
    private function keepAccepted(string $scope, array $now, string $by, bool $replace, bool $block): int
    {
        $at = ($this->now)();
        $this->makeTable();
        $this->db->prepare('INSERT OR ' . ($replace ? 'REPLACE' : 'IGNORE') . ' INTO ' . self::TABLE . ' (k, v) VALUES (?, ?)')->execute(['outside:' . $scope, self::json([
            'v' => 2,
            'sha256' => hash('sha256', self::keyOf($now['before'], $now['after'])),
            'before' => base64_encode($now['before']),
            'after' => base64_encode($now['after']),
            'block' => $block,
            'root' => $now['root'],
            'at' => $at,
            'by' => $by,
        ])]);
        return $at;
    }

    /**
     * What the check learns of the .htaccess beside the lines kept, never taking back: that the block
     * was there once seen, and the site's folder once it is there (the lines kept before it was).
     */
    private function noteNow(string $scope, array &$kept, array $now): void
    {
        // The block seen is the folder's the lines were kept for: one seen in another (siteDir moved) is not (L3).
        $block = $kept['block'] || ($now['block'] && ($kept['root'] === null || $kept['root'] === $now['root']));
        $root = $kept['root'] ?? ($scope === 'site' ? $now['root'] : null);
        if ($kept['sha256'] === '' || ($block === $kept['block'] && $root === $kept['root'])) {
            return;
        }
        $q = $this->db->prepare('SELECT v FROM ' . self::TABLE . ' WHERE k = ?');
        $q->execute(['outside:' . $scope]);
        $v = json_decode((string) $q->fetchColumn(), true);
        // Closed before the write: else it fails at once under another's lock (operations.md §8.2).
        $q->closeCursor();
        if (is_array($v)) {
            $this->db->prepare('UPDATE ' . self::TABLE . ' SET v = ? WHERE k = ?')->execute([self::json(['block' => $block, 'root' => $root] + $v), 'outside:' . $scope]);
            $kept['block'] = $block;
            $kept['root'] = $root;
        }
    }

    /** The site's folder the lines were kept for, or null (none kept, or kept before it was there). */
    private function keptRoot(): ?string
    {
        try {
            return $this->db === null || !$this->hasList() ? null : ($this->accepted('site')['root'] ?? null);
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------ the site's other .htaccess, .user.ini and php.ini, and the folders above (§4.8)

    /**
     * How the .htaccess, .user.ini and php.ini in the site's folder and the folders below it (not its own
     * .htaccess, which outsideChange() compares), and every link there, differ from those accepted, by
     * their paths and bytes (a link by where it points): null where nothing is kept for that, or the
     * folder was not looked through to its end (the check tells of that), [] when the same,
     * ['unchecked' => true] when what was accepted can be neither read nor kept, else the files added,
     * changed and taken away (configChanges()), with the hashes to accept them by. The first time,
     * the files there are taken as accepted.
     *
     * @return array<string, mixed>|null
     */
    public function configsChange(): ?array
    {
        return $this->setChange('site-configs');
    }

    /**
     * The same for the .htaccess in the folders above the editor's public folder and the site's folder
     * (aboveNow()): Apache reads them for every folder below, where AllowOverride lets it.
     *
     * @return array<string, mixed>|null
     */
    public function aboveChange(): ?array
    {
        return $this->setChange('above');
    }

    /** configsChange() or aboveChange(). */
    private function setChange(string $which): ?array
    {
        $now = $this->setNow($which);
        if ($now === null) {
            return null;
        }
        try {
            $kept = $this->keptSet($which);
            if ($kept === null) {
                $this->keepSet($which, $now, '', false);
                return [];
            }
        } catch (\Throwable $e) {
            error_log('wge: security: the other .htaccess files: ' . $e->getMessage());
            return ['unchecked' => true];
        }
        $sha = self::configsHash($now);
        if (hash_equals($kept['sha256'], $sha)) {
            return [];
        }
        return ['sha256' => $sha, 'base' => $kept['sha256']] + $this->configChanges($kept['files'], $now, $which) + ['accepted' => ['at' => $kept['at'], 'by' => $kept['by']]];
    }

    /**
     * The lines of a .htaccess outside WebGenEngine's block, where the block is the site's block
     * WebGenEngine writes, with no page for addresses not found and its old addresses' lines (as
     * Htaccess::site(null, …) writes it, to the byte, as Security::siteState compares the site's own;
     * line ends as LF): "" when nothing else is there. Null when it has no such block (another's, one
     * changed, none): then the file counts as it is.
     */
    private static function ownBlockOutside(string $text): ?string
    {
        $block = self::block($text);
        if ($block === null) {
            return null;
        }
        try {
            $ours = (string) self::block(Htaccess::site(null, Htaccess::redirectsIn($block)));
        } catch (\InvalidArgumentException) {
            return null;
        }
        if ($block !== $ours) {
            return null;
        }
        [$begin, $end] = Htaccess::blockAt($text);
        $outside = substr($text, 0, (int) $begin) . "\0" . substr($text, (int) $end);
        return trim(str_replace("\0", '', $outside)) === '' ? '' : str_replace("\r\n", "\n", $outside);
    }

    /** The files of a set now: "site-configs" (configsNow()) or "above" (aboveNow()). */
    private function setNow(string $which): ?array
    {
        return $which === 'above' ? $this->aboveNow() : $this->configsNow();
    }

    /**
     * The files of configsChange() now: their paths from the site's folder (as bytes) to the hash of
     * their bytes, or what they are when not read ("special", "unreadable"); every link, of any name,
     * to "link:" and the hash of where it points (Apache follows it into a folder, and reads the
     * .htaccess there; what is behind it is not looked at). Null when there is nothing to compare here
     * or the folder is past its limit. Names only are looked at, the editor's public folder,
     * WebGenEngine's and the data folder left out (each is looked through on its own).
     *
     * @return array<string, string>|null
     */
    private function configsNow(): ?array
    {
        if ($this->site === null || !$this->siteCompared || $this->db === null || !$this->hasList() || !is_dir($this->site)) {
            return null;
        }
        $this->budget['site'] = self::LOOK_AT_NAMES;
        $files = [];
        foreach ($this->walk('site', $this->site, array_values(array_filter([$this->public, $this->home, $this->data]))) as [$rel, $type]) {
            // Each may be read and hashed: under the time limit (the review of #301, middle 2).
            $this->inTime();
            if ($rel === '.htaccess') {
                continue;
            }
            if ($type === 'link') {
                $files[$rel] = 'link:' . hash('sha256', (string) @readlink($this->site . '/' . $rel));
                continue;
            }
            if (!in_array(strtolower(basename($rel)), self::CONFIG_NAMES, true)) {
                continue;
            }
            $text = $type === 'file' ? self::readSmall($this->site . '/' . $rel, self::READ_TEXT) : null;
            // One whose block WebGenEngine writes: the block left out where it is WebGenEngine's to the
            // byte, the file gone from the set where nothing else is in it (standalone-editions.md §0.7).
            $outside = $text !== null && in_array($rel, $this->ownBlocks, true) ? self::ownBlockOutside($text) : null;
            if ($outside === '') {
                continue;
            }
            $files[$rel] = $type !== 'file' ? $type : ($text === null ? 'unreadable' : ($outside !== null ? 'wge-block:' . hash('sha256', $outside) : hash('sha256', $text)));
        }
        if ($this->budget['site'] < 0) {
            return null;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * The .htaccess in the folders above the editor's public folder and the site's folder, up to the
     * file system's root (at most ABOVE_LEVELS folders up from each), each by the folder it is looked
     * from and its path from there ("public:../.htaccess"), to the hash of its bytes (a link, to where
     * it points; one that cannot be read, "unreadable"). A folder above both is named from the editor's.
     * The folders compared on their own (the public folder, the site's, WebGenEngine's, the data
     * folder) are passed over.
     *
     * Each folder's real way up (realpath), and then the way Apache walks to it when that goes through a
     * link (the 2026-12-11 short look, L1): the editor's as the request reached it (publicServed,
     * SCRIPT_FILENAME's folder; "public-path") and the site's as settings.php names it ("site-path").
     * A folder met on both is taken once. Folders above that PHP may not look at (open_basedir) are
     * passed over, and aboveUnseen says so (L4). Null without a list or a database.
     *
     * @return array<string, string>|null
     */
    private function aboveNow(): ?array
    {
        $this->aboveUnseen = false;
        if ($this->db === null || !$this->hasList()) {
            return null;
        }
        $own = array_values(array_filter(array_map(static fn (?string $f): string|false => $f === null ? false : realpath($f), [$this->public, $this->site, $this->home, $this->data])));
        $site = $this->siteCompared ? $this->site : null;
        $files = [];
        $seen = [];
        foreach ([['public', $this->public, false], ['site', $site, false], ['public-path', $this->servedWay(), true], ['site-path', $site, true]] as [$scope, $folder, $asNamed]) {
            $dir = $folder === null ? false : ($asNamed ? self::asNamed($folder) : realpath($folder));
            $rel = '';
            for ($n = 0; $dir !== false && $n < self::ABOVE_LEVELS; $n++) {
                $up = dirname($dir);
                if ($up === $dir) {
                    break;
                }
                $dir = $up;
                $rel .= '../';
                // Past open_basedir PHP sees nothing there, without a word: said (L4). A folder above one
                // that is there is there too; one not made real is taken as past it when there is one.
                $real = self::mayLook($dir) ? @realpath($dir) : false;
                if ($real === false || !self::mayLook($real)) {
                    $this->aboveUnseen = $this->aboveUnseen || (string) ini_get('open_basedir') !== '';
                    continue;
                }
                if (isset($seen[$real]) || in_array($real, $own, true)) {
                    continue;
                }
                $seen[$real] = true;
                $file = rtrim($dir, '/') . '/.htaccess';
                if (@is_link($file)) {
                    $files[$scope . ':' . $rel . '.htaccess'] = 'link:' . hash('sha256', (string) @readlink($file));
                } elseif (@file_exists($file)) {
                    $text = self::readSmall($file, self::READ_TEXT);
                    $files[$scope . ':' . $rel . '.htaccess'] = $text === null ? 'unreadable' : hash('sha256', $text);
                }
            }
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * A folder's way as it is named, with "." and ".." taken out by the letters (never through a link,
     * as Apache walks it), or false when it is not from the root ("/"); where folders are split by "\"
     * too, its real way.
     */
    private static function asNamed(string $path): string|false
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return realpath($path);
        }
        if (!str_starts_with($path, '/')) {
            // From the folder the process runs in, which is not the same for a request and for cron.
            return false;
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }
        return '/' . implode('/', $parts);
    }

    /**
     * The editor's public folder as requests reach it: the one given (a request's), kept so that the
     * checks from the command line (cron), which have none, walk the same folders above; else the one
     * kept, or null. Only the last kept: a folder reached by two ways takes the last request's.
     */
    private function servedWay(): ?string
    {
        $given = $this->publicServed === null ? false : self::asNamed($this->publicServed);
        if ($this->db === null) {
            return $given === false ? null : $given;
        }
        try {
            $this->makeTable();
            $q = $this->db->prepare('SELECT v FROM ' . self::TABLE . ' WHERE k = ?');
            $q->execute(['served:public']);
            $kept = $q->fetchColumn();
            // Closed before the write: else it fails at once under another's lock (operations.md §8.2).
            $q->closeCursor();
            if ($given === false) {
                return is_string($kept) && str_starts_with($kept, '/') ? $kept : null;
            }
            if ($kept !== $given) {
                $this->db->prepare('INSERT OR REPLACE INTO ' . self::TABLE . ' (k, v) VALUES (?, ?)')->execute(['served:public', $given]);
            }
        } catch (\Throwable $e) {
            error_log('wge: security: keeping the way the editor is reached by: ' . $e->getMessage());
        }
        return $given === false ? null : $given;
    }

    /** Whether PHP may look into a folder, as open_basedir says (each of its folders a beginning of the way). */
    private static function mayLook(string $dir): bool
    {
        $basedir = (string) ini_get('open_basedir');
        if ($basedir === '') {
            return true;
        }
        foreach (explode(PATH_SEPARATOR, $basedir) as $allowed) {
            if ($allowed === '') {
                continue;
            }
            // As PHP takes it: made real, its "/" at the end kept (only the folders in it, not those beginning alike).
            $slash = str_ends_with($allowed, '/') || str_ends_with($allowed, DIRECTORY_SEPARATOR);
            $made = @realpath($allowed === '.' ? (string) getcwd() : $allowed);
            if ($made !== false) {
                $allowed = $slash ? rtrim($made, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : $made;
            }
            if ($slash ? str_starts_with($dir . DIRECTORY_SEPARATOR, $allowed) : str_starts_with($dir, $allowed)) {
                return true;
            }
        }
        return false;
    }

    /** The hash of the files of a set, as kept and accepted. */
    private static function configsHash(array $files): string
    {
        $lines = [];
        foreach ($files as $rel => $tag) {
            $lines[] = bin2hex((string) $rel) . ' ' . $tag;
        }
        return hash('sha256', implode("\n", $lines));
    }

    /** Where a file of a set is on the disk, and how the screen names it. */
    private function setFile(string $which, string $rel): array
    {
        if ($which !== 'above') {
            return [$this->site . '/' . $rel, ['path' => self::shown($rel)]];
        }
        [$scope, $path] = explode(':', $rel, 2) + [1 => ''];
        $base = match ($scope) {
            'site' => realpath((string) $this->site),
            'site-path' => $this->site === null ? false : self::asNamed($this->site),
            'public-path' => $this->servedWay() ?? false,
            default => realpath((string) $this->public),
        };
        $file = $base === false ? '' : $base . '/' . $path;
        if ($file !== '' && str_ends_with($scope, '-path')) {
            // ".." by the letters, as Apache walks it: through the link, the system would go above where it points.
            $file = self::asNamed($file) ?: '';
        }
        return [$file, ['scope' => $scope, 'path' => self::shown($path)]];
    }

    /**
     * Whether a file is this account's (its owner the user PHP runs as). Where that cannot be told (no
     * posix, no owner), it is taken as not: a .htaccess above that is not is never shown (L2).
     */
    private static function ownFile(string $file): bool
    {
        $owner = function_exists('posix_geteuid') ? @fileowner($file) : false;
        return $owner !== false && $owner === posix_geteuid();
    }

    /**
     * The files added, changed and taken away, each by its path in letters; those added and changed
     * with their lines (CRLF as LF), or what they are when their lines cannot be shown (a link, a
     * file not read, or changed again since it was hashed). "acceptable" when every one is shown
     * whole: at most ACCEPT_LINES lines in all, each of at most LINE_SHOWN letters.
     *
     * @param array<string, string> $was
     * @param array<string, string> $now
     * @return array<string, mixed>
     */
    private function configChanges(array $was, array $now, string $which = 'site-configs'): array
    {
        $whole = true;
        $left = self::ACCEPT_LINES;
        $entry = function (string|int $rel) use ($now, $which, &$whole, &$left): array {
            [$file, $e] = $this->setFile($which, (string) $rel);
            $tag = $now[$rel];
            // A .htaccess above that is not this account's (the server company's, another account's) may
            // hold another's secrets: never shown to the site's admins, only its path (L2).
            if ($which === 'above' && preg_match('/^[0-9a-f]{64}$/D', $tag) === 1 && !self::ownFile($file)) {
                $whole = false;
                return $e + ['state' => 'other-owner'];
            }
            $text = preg_match('/^[0-9a-f]{64}$/D', $tag) === 1 ? self::readSmall($file, self::READ_TEXT) : null;
            if ($text === null || !hash_equals($tag, hash('sha256', $text))) {
                $whole = false;
                return $e + ['state' => preg_match('/^[0-9a-f]{64}$/D', $tag) === 1 ? 'unreadable' : (str_starts_with($tag, 'link:') ? 'link' : $tag)];
            }
            $lines = explode("\n", str_replace("\r\n", "\n", $text));
            if (end($lines) === '') {
                array_pop($lines);
            }
            $left -= count($lines);
            $lines = array_map(static fn (string $l): string => self::shown($l), $lines);
            foreach ($lines as $l) {
                $whole = $whole && mb_strlen($l) <= self::LINE_SHOWN;
            }
            $whole = $whole && $left >= 0;
            return $e + ['lines' => $whole ? $lines : array_map(static fn (string $l): string => self::cut($l, false), array_slice($lines, 0, self::SHOW_LINES))];
        };
        $added = array_values(array_filter(array_keys($now), static fn (string|int $rel): bool => !isset($was[$rel])));
        $changed = array_values(array_filter(array_keys($now), static fn (string|int $rel): bool => isset($was[$rel]) && $was[$rel] !== $now[$rel]));
        $removed = array_values(array_filter(array_keys($was), static fn (string|int $rel): bool => !isset($now[$rel])));
        $whole = count($added) + count($changed) + count($removed) <= self::ACCEPT_LINES;
        return [
            'added' => array_map($entry, array_slice($added, 0, self::SHOW_LINES)),
            'addedCount' => count($added),
            'changed' => array_map($entry, array_slice($changed, 0, self::SHOW_LINES)),
            'changedCount' => count($changed),
            'removed' => array_map(fn (string|int $rel): array => $this->setFile($which, (string) $rel)[1], array_slice($removed, 0, self::ACCEPT_LINES)),
            'removedCount' => count($removed),
        ] + ['acceptable' => $whole && count($added) <= self::SHOW_LINES && count($changed) <= self::SHOW_LINES];
    }

    /** The files of a set accepted, as acceptOutside() takes the lines. */
    private function acceptSet(string $which, string $sha256, string $base, string $actor, bool $unseen): array
    {
        if ($this->db === null || !$this->hasList() || ($which !== 'above' && ($this->site === null || !$this->siteCompared))) {
            return ['ok' => false, 'reason' => 'no-list'];
        }
        if ($which !== 'above' && !is_dir((string) $this->site)) {
            return ['ok' => false, 'reason' => 'no-folder'];
        }
        $this->unreadable = [];
        $now = $this->setNow($which);
        if ($now === null) {
            return ['ok' => false, 'reason' => 'unreadable'];
        }
        try {
            $kept = $this->keptSet($which);
        } catch (\Throwable $e) {
            error_log('wge: security: accepting the other .htaccess files: ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'save-failed'];
        }
        if (!hash_equals(self::configsHash($now), $sha256) || (!$unseen && ($kept === null || !hash_equals($kept['sha256'], $base)))) {
            return ['ok' => false, 'reason' => 'stale'];
        }
        if (!$unseen && $kept !== null && !$this->configChanges($kept['files'], $now, $which)['acceptable']) {
            return ['ok' => false, 'reason' => 'not-shown'];
        }
        try {
            $at = $this->keepSet($which, $now, $actor, true);
        } catch (\Throwable $e) {
            error_log('wge: security: accepting the other .htaccess files: ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'save-failed'];
        }
        return $this->afterAccepting($which, $at, $actor);
    }

    /** A set's files accepted: [files (path => tag), sha256, at, by], or null; ones that do not read, as none (every file told of). */
    private function keptSet(string $which): ?array
    {
        $this->makeTable();
        $q = $this->db->prepare('SELECT v FROM ' . self::TABLE . ' WHERE k = ?');
        $q->execute([$which === 'above' ? 'above' : 'configs:site']);
        $row = $q->fetchColumn();
        if ($row === false) {
            return null;
        }
        $kept = json_decode((string) $row, true);
        $files = [];
        foreach (is_array($kept) && is_array($kept['files'] ?? null) ? $kept['files'] : [] as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null) && is_string($pair[1] ?? null) && preg_match('/^(?:[0-9a-f]{2})+$/D', $pair[0]) === 1) {
                $files[(string) hex2bin($pair[0])] = $pair[1];
            }
        }
        ksort($files, SORT_STRING);
        if (($kept['v'] ?? null) !== 1 || self::configsHash($files) !== ($kept['sha256'] ?? null) || !is_int($kept['at'] ?? null) || !is_string($kept['by'] ?? null)) {
            return ['files' => [], 'sha256' => '', 'at' => null, 'by' => null];
        }
        return ['files' => $files, 'sha256' => $kept['sha256'], 'at' => $kept['at'], 'by' => $kept['by']];
    }

    /** Keeps a set's files as accepted; when. */
    private function keepSet(string $which, array $files, string $by, bool $replace): int
    {
        $at = ($this->now)();
        $pairs = [];
        foreach ($files as $rel => $tag) {
            $pairs[] = [bin2hex((string) $rel), $tag];
        }
        $this->makeTable();
        $this->db->prepare('INSERT OR ' . ($replace ? 'REPLACE' : 'IGNORE') . ' INTO ' . self::TABLE . ' (k, v) VALUES (?, ?)')
            ->execute([$which === 'above' ? 'above' : 'configs:site', self::json(['v' => 1, 'sha256' => self::configsHash($files), 'files' => $pairs, 'at' => $at, 'by' => $by])]);
        return $at;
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
            // Read without waiting, and only as a plain file (hashPlain()): what was put there since the
            // look (a named pipe) is not one, and is left where it is.
            $read = is_readable($file) ? self::hashPlain($file) : false;
            if ($read === null) {
                return ['ok' => false, 'reason' => 'link'];
            }
            if ($read === false) {
                // Not read, so not kept for certain, nor put back: left where it is.
                return ['ok' => false, 'reason' => 'unreadable'];
            }
            $dir = $this->quarantineDir();
            if ($dir === null) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            // The key its record is signed with, had before anything is moved: one that cannot be written
            // (the database locked for long, or read only) leaves the file where it is, not moved aside
            // with no record, which no screen would show nor put back.
            if ($this->db !== null && $this->key() === null) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            $qid = bin2hex(random_bytes(8));
            $kept = $dir . '/' . $qid . '.bin';
            if (!self::move($file, $kept)) {
                return ['ok' => false, 'reason' => 'move-failed'];
            }
            clearstatcache();
            // What was moved is what is recorded: a file put in its place since the check is moved as
            // it is; a link put there, or anything else that is not a plain file (a named pipe), is not
            // kept (it is put back).
            $moved = @lstat($kept);
            $sha = $moved !== false && ($moved['mode'] & 0170000) === 0100000 ? self::hashPlain($kept) : null;
            if (!is_string($sha)) {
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
            // Read without waiting, as a plain file only (hashPlain()): anything else is not what was moved.
            if (self::hashPlain($kept) !== $record['sha256']) {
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
        // The files' sizes (2026-12-12): optional, so that a list made before them is read as it was
        // (and an older WebGenEngine reads a newer list, an update's package's: it passes over them).
        // When there, each of a file listed, its bytes and line ends whole numbers; any other key of
        // one is passed over, so that a later version may add one without this one refusing its list.
        $sizes = [];
        if (array_key_exists('sizes', $list)) {
            if (!is_array($list['sizes']) || ($list['sizes'] !== [] && array_is_list($list['sizes']))) {
                return null;
            }
            foreach ($list['sizes'] as $rel => $size) {
                if (!is_string($rel) || !isset($list['home'][$rel]) || !is_array($size)
                    || !is_int($size['bytes'] ?? null) || !is_int($size['lf'] ?? null) || $size['bytes'] < 0 || $size['lf'] < 0 || $size['lf'] > $size['bytes']) {
                    return null;
                }
                $sizes[$rel] = ['bytes' => $size['bytes'], 'lf' => $size['lf']];
            }
        }
        $read = $list + ['made' => null];
        $read['sizes'] = $sizes;
        return $read;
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
     * updates.md §13.1). A list not taken is said so, and the folder's files are strangers. Last, each
     * file's size as the list that names it has it (null where that list has none: one made before them).
     *
     * @return array{0: array<string, string>, 1: list<array{0: string, 1: string|null}>, 2: array<string, array<string, mixed>>, 3: array<string, array{bytes: int, lf: int}|null>}
     */
    private function homeList(array $list): array
    {
        $prefix = $this->programPrefix();
        $files = [];
        $sizes = [];
        foreach ($list['home'] as $rel => $sha) {
            if ($prefix === '' && self::underVersions($rel)) {
                continue;
            }
            $files[$prefix . $rel] = $sha;
            $sizes[$prefix . $rel] = $list['sizes'][$rel] ?? null;
        }
        $lists = [$prefix => $list];
        $broken = [];
        $others = [];
        // The version the running one goes back to (its before.json's) first: folders put beside it
        // must not push it out of those read (the second review of #301, low 4).
        $back = $prefix === '' ? null : $this->goesBackTo($prefix);
        if ($back !== null) {
            $others[$back] = $this->home . '/' . $back . self::LIST_FILE;
        }
        $versions = $this->home . '/' . self::VERSIONS;
        foreach (is_dir($versions) && !is_link($versions) ? (scandir($versions) ?: []) : [] as $name) {
            $rel = self::VERSIONS . '/' . $name . '/';
            if (preg_match(self::VERSION_FOLDER, $name) === 1 && $rel !== $prefix && !isset($others[$rel]) && !is_link($versions . '/' . $name) && is_dir($versions . '/' . $name)) {
                // VERSIONS_READ at most (each list read up to 8 MB, its signature checked): the others'
                // files are strangers, and the folder is told not looked through (§13.2).
                if (count($others) >= self::VERSIONS_READ) {
                    $this->versionsOver = true;
                    break;
                }
                $others[$rel] = $versions . '/' . $name . '/' . self::LIST_FILE;
            }
        }
        if ($prefix !== '') {
            $others[''] = $this->home . '/' . self::LIST_FILE;
        }
        $this->versionsRead = array_fill_keys([$prefix, ...array_keys($others)], true);
        foreach ($others as $rel => $file) {
            $this->inTime();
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
                if (($rel === '' && self::underVersions($path)) || isset($files[$rel . $path])) {
                    continue;
                }
                $files[$rel . $path] = $sha;
                $sizes[$rel . $path] = $other['sizes'][$path] ?? null;
            }
        }
        return [$files, $broken, $lists, $sizes];
    }

    /**
     * The version folder ("versions/<name>/") the running one ($prefix) goes back to, as its
     * before.json's "dir" names it, or null: none, or not a version folder of this WebGenEngine folder.
     * Only which list homeList() reads first: before.json itself is checked after (scan()), as ever.
     */
    private function goesBackTo(string $prefix): ?string
    {
        $text = self::readSmall($this->home . '/' . $prefix . 'before.json', self::READ_TEXT);
        $before = $text === null ? null : json_decode($text, true);
        $dir = is_array($before) && is_string($before['dir'] ?? null) && $before['dir'] !== '' && !str_contains($before['dir'], "\0") ? realpath($before['dir']) : false;
        $home = realpath($this->home);
        if ($dir === false || $home === false || dirname($dir) !== $home . '/' . self::VERSIONS || preg_match(self::VERSION_FOLDER, basename($dir)) !== 1 || !is_dir($dir)) {
            return null;
        }
        $rel = self::VERSIONS . '/' . basename($dir) . '/';
        return $rel === $prefix ? null : $rel;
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
        // A NUL byte in "dir" is no folder's (realpath() throws on one: the review of #377, low 2).
        if (!is_array($before) || !is_string($before['index'] ?? null) || !is_string($before['dir'] ?? null) || !is_string($before['version'] ?? null) || str_contains($before['dir'], "\0")) {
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
     * Whether a version folder's before.json names, in its "dir" and its one line alike, a version folder
     * of this WebGenEngine folder that is no longer there (nothing at that path, not even a link), the
     * rest of its index.php one that WebGenEngine's kits have had ($indexes, as beforeProblem() takes
     * them): the version before, taken away by an update kept since (Updates::prune keeps the version
     * running and the one its before.json names, which still names the one before it). There is no way
     * back from that version, and nothing is written from it: going back, the trial's failure and the
     * guard in index.php all refuse a folder that is not there. So it is not a before.json changed
     * (2026-12-17, updates.md §7). A folder put there later by that name is checked as ever (beforeProblem()).
     *
     * @param list<string> $indexes
     */
    public static function namesGone(string $text, string $kit, string $index, array $indexes): bool
    {
        $before = json_decode($text, true);
        if (!is_array($before) || !is_string($before['index'] ?? null) || !is_string($before['dir'] ?? null) || !is_string($before['version'] ?? null) || str_contains($before['dir'], "\0")) {
            return false;
        }
        $content = str_replace("\r\n", "\n", $before['index']);
        if (preg_match_all(self::HOME_LINE_PARTS, $content, $m) !== 1 || !in_array(hash('sha256', self::homeLine($content)), $indexes, true)) {
            return false;
        }
        $kitReal = realpath($kit);
        if ($kitReal === false || is_link($kit . '/' . self::VERSIONS)) {
            return false;
        }
        $dir = $before['dir'];
        foreach ([($m[1][0] !== '' ? dirname($index) : '') . $m[2][0], $dir] as $path) {
            if ($path === '' || file_exists($path) || is_link($path) || basename($path) !== basename($dir)
                || preg_match(self::VERSION_FOLDER, basename($path)) !== 1 || realpath(dirname($path)) !== $kitReal . '/' . self::VERSIONS) {
                return false;
            }
        }
        return true;
    }

    /**
     * The index.php a version's signed list says WebGenEngine's kits have had ("indexes": the SHA-256
     * of each but for its one line, templatesIn()): those a version may go back to the kit as made
     * with. Only those of the right shape.
     *
     * @return list<string>
     */
    public static function indexesOf(?array $list): array
    {
        return array_values(array_filter(is_array($list['indexes'] ?? null) ? $list['indexes'] : [], static fn (mixed $s): bool => is_string($s) && preg_match('/^[0-9a-f]{64}$/D', $s) === 1));
    }

    /**
     * The index.php WebGenEngine's kits have had, each kept whole in a folder (tools/index-templates/,
     * its one line naming WebGenEngine's folder made "$home = '';"), as the SHA-256 a release's
     * "indexes" names them by (homeLine()), by file name. Kept whole so that a review reads what each
     * is (a hash alone could name any file: the third review of 2026-12-11). Used by the tools only.
     *
     * @return array<string, string>
     */
    public static function templatesIn(string $dir): array
    {
        $out = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            if (is_file($file) && !is_link($file)) {
                $out[basename($file)] = hash('sha256', self::homeLine((string) file_get_contents($file)));
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** Whether a path of the WebGenEngine folder is one of a version folder's own files (VERSION_FILES), the folder named as a version's. */
    private static function versionFile(string $rel): bool
    {
        $parts = explode('/', $rel);
        return count($parts) === 3 && $parts[0] === self::VERSIONS && preg_match(self::VERSION_FOLDER, $parts[1]) === 1 && in_array($parts[2], self::VERSION_FILES, true);
    }

    /**
     * A file's SHA-256, read a part at a time so that a check with a time limit ends on time however
     * big the file (one of a list made before the sizes; the review of #271, information 1); false when
     * it cannot be opened, null when it is not a plain file now (openPlain()).
     */
    private function hashOf(string $file): string|false|null
    {
        return self::hashPlain($file, fn () => $this->inTime());
    }

    /**
     * A plain file's SHA-256, read a part (1 MB) at a time, $each called after each part: false when it
     * cannot be opened or read, null when it is not a plain file as opened (openPlain(): a named pipe
     * put in its place is never waited on). Moving aside and back hash with it too (the second review
     * of #301, low 1: hash_file() waited there for a writer that never came, the quarantine's lock held).
     */
    private static function hashPlain(string $file, ?\Closure $each = null): string|false|null
    {
        $handle = self::openPlain($file);
        if (!is_resource($handle)) {
            return $handle;
        }
        try {
            $context = hash_init('sha256');
            while (!feof($handle)) {
                $part = fread($handle, 1 << 20);
                if ($part === false) {
                    return false;
                }
                hash_update($context, $part);
                if ($each !== null) {
                    $each();
                }
            }
            return hash_final($context);
        } finally {
            fclose($handle);
        }
    }

    /** Throws IntegrityLate once this check is past its time limit (check()'s $limitMs). */
    private function inTime(): void
    {
        if ($this->deadline !== null && hrtime() > $this->deadline) {
            throw new IntegrityLate();
        }
    }

    /**
     * A file opened to be read, only when it is a plain file as opened: false when it cannot be opened,
     * null when it is something else (a named pipe, a device). Opened without waiting (O_NONBLOCK): a
     * named pipe put where a file was, between a look at it and its opening, would have the opening
     * wait for a writer for ever (the review of #301, middle 3); a plain file is read as ever.
     *
     * @return resource|false|null
     */
    private static function openPlain(string $file): mixed
    {
        $handle = @fopen($file, 'rbn');
        if ($handle === false) {
            return false;
        }
        $stat = @fstat($handle);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /**
     * A plain file's bytes, at most $max of them, or null: not there, not a plain file (a link, a
     * folder, a named pipe that would never end: openPlain()), not readable, or bigger.
     */
    private static function readSmall(string $file, int $max): ?string
    {
        if (is_link($file) || !is_file($file)) {
            return null;
        }
        $handle = self::openPlain($file);
        if (!is_resource($handle)) {
            return null;
        }
        try {
            $stat = @fstat($handle);
            if ($stat === false || $stat['size'] > $max) {
                return null;
            }
            $text = @stream_get_contents($handle, $max + 1);
            return is_string($text) && strlen($text) <= $max ? $text : null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * "same", "changed", "missing", "link" or "unreadable", by the rule: the whole file, its block, or
     * index.php without its home line. A whole file whose size the list has ($size) and that is of
     * another size is changed, told without reading it: the same file is its bytes, or its bytes with
     * every line end CRLF, nothing between (the review of #271, information 3: a file made huge is not
     * read through; the review of #301: a CR put before some line ends only is changed). A file that is
     * not a plain one when it is opened (a named pipe put in its place) is changed.
     *
     * @param array{bytes: int, lf: int}|null $size
     */
    private function compare(string $file, string $sha, string $rule, ?array $size = null): string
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
            if ($size !== null) {
                clearstatcache(true, $file);
                $bytes = @filesize($file);
                if ($bytes === false) {
                    return 'unreadable';
                }
                if ($bytes !== $size['bytes'] && $bytes !== $size['bytes'] + $size['lf']) {
                    return 'changed';
                }
            }
            $hash = $this->hashOf($file);
            if ($hash === null) {
                return 'changed';
            }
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
                $this->inTime();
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
            // And the letters that change how a line looks, or look like nothing or like another
            // (UNSEEN), as \uXXXX: what is shown is what is there (the reviews of 2026-12-11).
            $path = (string) preg_replace_callback('/[\x00-\x1f\x7f]/', $escape, $path);
            return (string) preg_replace_callback(self::UNSEEN, static fn (array $m): string => sprintf('\\u%04X', mb_ord($m[0], 'UTF-8')), $path);
        }
        return (string) preg_replace_callback('/[\x00-\x1f\x7f-\xff]/', $escape, $path);
    }

    /**
     * The check kept as the last one, each finding with when it was first found (carried from before).
     * One stopped by its time limit ($late) with "unfinished" and when the last check completed
     * ("completed": the one kept before's; a check completed is completed at its own "at"). And when
     * cron's check last stopped so ("cronUnfinished": carried by the checks of the screen, which have
     * no limit, until one of cron's ends).
     */
    private function keep(string $by, ?array $before, string $listHash, ?string $made, int $known, array $findings, bool $late = false): array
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
        if ($late) {
            $state['unfinished'] = 'time';
            $state['completed'] = self::completedAt($before);
        }
        $cronUnfinished = $by === 'cron' ? ($late ? $at : null) : ($before['cronUnfinished'] ?? null);
        if (is_int($cronUnfinished)) {
            $state['cronUnfinished'] = $cronUnfinished;
        }
        // Completed once its result is written: the mark of checks begun taken away (§13.1). A result
        // that cannot be written leaves it, and is said ("kept": the screen tells of it). So does one
        // too large for latest() to read back (findings with long paths): never written, so that the
        // last one kept stays, and the e-mail is not left without one. One stopped by its time limit
        // is written (what it found is told at once) and leaves it too: it is not completed (§13.2).
        $text = self::json($state) . "\n";
        $unkept = strlen($text) > self::READ_STATE ? 'large' : (self::writeFile($this->data . '/' . self::STATE_FILE, $text) ? null : 'write');
        if ($unkept === null && !$late) {
            @unlink($this->data . '/' . self::TRIES_FILE);
        }
        return ['state' => 'checked', 'kept' => $unkept === null] + ($unkept === null ? [] : ['unkept' => $unkept]) + $state;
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
            // Its findings are only compared (§4.8): nothing is moved aside from there.
            'site' => $this->site,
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

    /**
     * rename, else a copy made new (never over a name taken, nor through a link) checked by its hash, and
     * the original taken away. Only a plain file is copied (hashPlain(), copyNew()): one that is not is
     * left where it is.
     */
    private static function move(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }
        $sha = self::hashPlain($from);
        if (!is_string($sha) || !self::copyNew($from, $to)) {
            return false;
        }
        if (self::hashPlain($to) !== $sha) {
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
        // A plain file only, read without waiting (hashPlain()).
        $sha = self::hashPlain($kept);
        if (!is_string($sha)) {
            return 'move-failed';
        }
        if (!self::copyNew($kept, $to)) {
            return file_exists($to) || is_link($to) ? 'occupied' : 'move-failed';
        }
        if (self::hashPlain($to) !== $sha) {
            @unlink($to);
            return 'move-failed';
        }
        @unlink($kept);
        return 'ok';
    }

    /**
     * A copy into a file made new ("x": never over a name taken, nor through a link there), of a plain
     * file only, opened without waiting (openPlain()): nothing is made when it is not one.
     */
    private static function copyNew(string $from, string $to): bool
    {
        $in = self::openPlain($from);
        if (!is_resource($in)) {
            return false;
        }
        $out = @fopen($to, 'xb');
        $ok = $out !== false && stream_copy_to_stream($in, $out) !== false;
        fclose($in);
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
        // Closed before the write: else it fails at once under another's lock (operations.md §8.2).
        $q->closeCursor();
        if (!self::isKey($key)) {
            $new = bin2hex(random_bytes(32));
            if ($key === false) {
                $this->db->prepare('INSERT OR IGNORE INTO ' . self::TABLE . ' (k, v) VALUES (?, ?)')->execute(['key', $new]);
            } else {
                // One that is not a key is replaced, only while it is still that one: of two requests at
                // once, the second keeps the first's. What was signed with it is read no more.
                $put = $this->db->prepare('UPDATE ' . self::TABLE . ' SET v = ? WHERE k = ? AND v = ?');
                $put->execute([$new, 'key', $key]);
                if ($put->rowCount() > 0) {
                    error_log('wge: the key that signs the records of the files moved aside was not one, and was made again; those signed before are not listed now');
                }
            }
            $q->execute(['key']);
            $key = $q->fetchColumn();
            $q->closeCursor();
        }
        return self::isKey($key) ? $key : null;
    }

    /** Whether $key is one as key() makes them (32 bytes in hexadecimal). */
    private static function isKey(#[\SensitiveParameter] mixed $key): bool
    {
        return is_string($key) && preg_match('/^[0-9a-f]{64}$/D', $key) === 1;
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
