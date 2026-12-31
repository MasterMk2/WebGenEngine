<?php
// Makes the installer (docs/design/installer.md): one file to put by FTP in the public folder the
// editor is to be opened from, and open in a browser. It is tools/installer.php with every file
// tools/build-rental.php makes packed after its __halt_compiler() (README.txt aside, which is for
// putting the files by hand). Nothing is listed again here: what build-rental puts in, goes in.
// tools/diagnose.php's text goes in too, after the line that turns it on (WGE_DIAGNOSE): the installer
// uses its checks (installer.md §16), so there is one of them.
//
//   php tools/build-installer.php [<out file>]          (default: wge-install.php)
//       [--update-keys=<file>]   the release keys, as tools/build-rental.php takes them (a kit to try;
//       a release's are Updates::KEYS')
//       [--index-history=<folder>]   the index.php templates (default: tools/index-templates/): the
//       kit's index.php must be one of them, as tools/build-update.php needs (docs/design/updates.md §7)
//       [--try-mysql]   for the tests alone: the database's step lets MySQL be chosen though this
//       version's entry refuses it (Db::NOT_YET; docs/design/mysql.md §4.1), never for a release
//       [--try-without-sqlite]   for the tests alone: the installer takes this server's SQLite as
//       missing (mysql.md §4.1, 1: MySQL then, where it may be chosen), never for a release
//
// The packed bytes: "WGEKIT1\n", a manifest of one JSON line, "\n", then each file gzdeflate'd.
// In the file they are base64 in lines of 76, so an FTP program sending it as text (changing the
// line ends) breaks nothing. Their SHA-256 goes in the code; each file's in the manifest.

declare(strict_types=1);

require __DIR__ . '/../packages/server/Htaccess.php';
require __DIR__ . '/../packages/server/Integrity.php';

use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Integrity;

// What build-rental is given for the way from index.php to WebGenEngine's folder; the installer
// writes the real one in its place on each server (§3: nothing differs from server to server here).
const HOME_MARK = 'wge-installer-home';
const SHA_LINE = "define('WGE_PAYLOAD_SHA256', '');";
const MYSQL_LINE = "define('WGE_MYSQL', false);";
const NO_SQLITE_LINE = "define('WGE_TRY_NO_SQLITE', false);";
const DIAGNOSE_LINE = "define('WGE_DIAGNOSE', false);";
const DIAGNOSE_END = '// ---------- end of tools/diagnose.php ----------';

$out = null;
$tryMysql = false;
$tryNoSqlite = false;
$pass = [];
// The index.php WebGenEngine's kits have had (tools/build-update.php): the kit's must be one of them.
$templates = __DIR__ . '/index-templates';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--index-history=')) {
        $templates = substr($arg, 16);
    } elseif (str_starts_with($arg, '--update-keys=')) {
        $pass[] = $arg;
    } elseif ($arg === '--try-mysql') {
        $tryMysql = true;
    } elseif ($arg === '--try-without-sqlite') {
        $tryNoSqlite = true;
    } elseif ($out === null && !str_starts_with($arg, '--')) {
        $out = $arg;
    } else {
        fail('usage: php tools/build-installer.php [<out file>] [--update-keys=<file>] [--index-history=<folder>] [--try-mysql] [--try-without-sqlite]');
    }
}
$out ??= 'wge-install.php';
if (file_exists($out)) {
    fail("{$out} is there already; nothing was written");
}
$template = read(__DIR__ . '/installer.php');
if (substr_count($template, SHA_LINE) !== 1 || substr_count($template, MYSQL_LINE) !== 1 || substr_count($template, NO_SQLITE_LINE) !== 1 || substr_count($template, DIAGNOSE_LINE) !== 1 || !str_ends_with(rtrim($template), '__halt_compiler();')) {
    fail('tools/installer.php must have one empty WGE_PAYLOAD_SHA256, one WGE_MYSQL false, one WGE_TRY_NO_SQLITE false, one WGE_DIAGNOSE false, and end with __halt_compiler();');
}
// tools/diagnose.php put in as it is, its own way in held back (it runs only where WGE_DIAGNOSE is not
// defined). Nothing in it may run in the installer, end the installer's code early or change how the
// rest is read (and the whole is read by PHP once written, below).
$diagnose = read(__DIR__ . '/diagnose.php');
if (!str_starts_with($diagnose, "<?php\n") || preg_match('/__halt_compiler|^\s*(?:namespace|declare)\b/mi', $diagnose) === 1) {
    fail('tools/diagnose.php must start with <?php, and have no __halt_compiler, namespace nor declare');
}
$outside = outsideDiagnose($diagnose);
if ($outside !== null) {
    fail("tools/diagnose.php: {$outside}; outside its functions there may be only comments, const statements, and the one if (!defined('WGE_DIAGNOSE')) { … } with no else");
}
$misread = misreadDiagnose($diagnose);
if ($misread !== null) {
    fail("tools/diagnose.php: {$misread}; it must be read alike by PHP 7 and 8, with short_open_tag on or off, and leave nothing open");
}
$template = str_replace(DIAGNOSE_LINE, "define('WGE_DIAGNOSE', true);\n// ---------- tools/diagnose.php (put in by tools/build-installer.php) ----------\n"
    . rtrim(substr($diagnose, 6)) . "\n" . DIAGNOSE_END, $template);
// The installer's code after diagnose.php's text is read as in tools/installer.php, token by token:
// none of it was taken into a comment, or anything else left open.
if (tokensAfter($template, DIAGNOSE_END) !== tokensAfter(read(__DIR__ . '/installer.php'), DIAGNOSE_LINE)) {
    fail('tools/diagnose.php changes how the installer\'s code after it is read');
}
if ($tryNoSqlite) {
    $template = str_replace(NO_SQLITE_LINE, "define('WGE_TRY_NO_SQLITE', true);", $template);
}

$tmp = sys_get_temp_dir() . '/wge-build-installer-' . bin2hex(random_bytes(6));
try {
    $files = kit($tmp . '/kit', $pass);
} finally {
    removeTree($tmp);
}

// The rows the installer changes on each server, each exactly once (as it checks again).
if (substr_count($files['public/index.php'] ?? '', "'/" . HOME_MARK . "'") !== 1) {
    fail('public/index.php does not name ' . HOME_MARK . ' exactly once');
}
// A kit whose index.php the releases do not know could never be gone back to by an update (updates.md §7).
$own = hash('sha256', Integrity::homeLine($files['public/index.php']));
if (!in_array($own, Integrity::templatesIn($templates), true)) {
    fail("the kit's index.php ({$own}) is not among the templates in {$templates} (tools/index-templates/): add it there whole as a new file");
}
foreach (['editorUrl', 'siteUrl', 'siteDir'] as $key) {
    if (substr_count($files['home/settings.php'] ?? '', "'{$key}' => '',") !== 1) {
        fail("settings.php does not have '{$key}' => '', exactly once");
    }
}
// The database's line, where the installer writes MySQL's settings (docs/design/mysql.md §4.1).
if (substr_count($files['home/settings.php'] ?? '', "'database' => null,") !== 1) {
    fail("settings.php does not have 'database' => null, exactly once");
}
// One switch for the entry and the installer (docs/design/mysql.md §4.1): MySQL may be chosen in the
// installer only where the kit's entry takes it, that is where its class Db has no NOT_YET; closed
// when that cannot be told. --try-mysql opens it for the tests: the entry still refuses MySQL there,
// so such a build stops before the switch (the check of index.php answers 503).
$entryTakesMysql = entryTakesMysql($files['home/packages/server/PageStore.php'] ?? '');
if ($entryTakesMysql === null) {
    fail('home/packages/server/PageStore.php does not have the class Db that says whether the entry takes MySQL');
}
if ($tryMysql || $entryTakesMysql) {
    $template = str_replace(MYSQL_LINE, "define('WGE_MYSQL', true);", $template);
}
foreach (['home/.htaccess', 'home/data/.htaccess', 'public/.htaccess', 'home/packages/server/Htaccess.php', 'home/packages/server/Standalone.php', 'home/packages/server/EditorPlace.php', 'home/packages/server/EditorFiles.php', 'home/packages/server/MysqlDb.php'] as $need) {
    if (!isset($files[$need])) {
        fail("the kit has no {$need}");
    }
}

ksort($files, SORT_STRING);
$manifest = ['format' => 1, 'homeMark' => HOME_MARK, 'siteBlock' => Htaccess::site(), 'files' => []];
$blob = '';
foreach ($files as $path => $content) {
    $packed = gzdeflate($content, 9);
    $manifest['files'][] = ['path' => $path, 'size' => strlen($content), 'sha256' => hash('sha256', $content), 'offset' => strlen($blob), 'length' => strlen($packed)];
    $blob .= $packed;
}
$bytes = "WGEKIT1\n" . json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n" . $blob;
$code = str_replace(SHA_LINE, "define('WGE_PAYLOAD_SHA256', '" . hash('sha256', $bytes) . "');", rtrim($template));
$installer = $code . "\n" . chunk_split(base64_encode($bytes), 76, "\n");

$part = $out . '.part-' . bin2hex(random_bytes(4));
if (file_put_contents($part, $installer) !== strlen($installer)) {
    @unlink($part);
    fail("cannot write {$out}");
}
// Read by this PHP as a server would read it (diagnose.php's text in it among the rest): where it
// cannot be, nothing is left.
$run = proc_open([PHP_BINARY, '-l', $part], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$said = is_resource($run) ? stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]) : '';
if (!is_resource($run) || proc_close($run) !== 0) {
    @unlink($part);
    fail("the installer made is not read by PHP, so nothing was written: " . trim(str_replace($part, $out, $said)));
}
if (!rename($part, $out)) {
    @unlink($part);
    fail("cannot write {$out}");
}
fwrite(STDOUT, sprintf("wge: wrote %s (%d files, %d bytes)\n", $out, count($files), strlen($installer)));
exit(0);

/**
 * Every file build-rental makes, by its path in the kit: "home/…" in WebGenEngine's folder,
 * "public/…" in the editor's public folder. $pass: what goes to it as given here (--update-keys=).
 *
 * @param list<string> $pass
 * @return array<string, string>
 */
function kit(string $dir, array $pass): array
{
    $run = proc_open([PHP_BINARY, __DIR__ . '/build-rental.php', $dir, '--home=' . HOME_MARK, ...$pass], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($run)) {
        fail('cannot run tools/build-rental.php');
    }
    $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($run) !== 0) {
        fail('tools/build-rental.php failed: ' . trim($said));
    }
    $files = [];
    $home = null;
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name === 'README.txt') {
            continue;
        }
        if ($name === 'public') {
            $where = 'public';
        } elseif ($home === null && preg_match('/^wge-[0-9a-f]{16}$/D', $name) === 1) {
            $where = 'home';
            $home = $name;
        } else {
            fail("tools/build-rental.php made {$name}, which the installer does not know where to put");
        }
        foreach (filesUnder($dir . '/' . $name) as $rel) {
            $path = $where . '/' . $rel;
            if (preg_match('#^(?:home|public)(?:/(?!\.\.?(?:/|$))[A-Za-z0-9._-]+)+$#D', $path) !== 1) {
                fail("{$path}: a name the installer would refuse");
            }
            $files[$path] = read($dir . '/' . $name . '/' . $rel);
        }
    }
    if ($home === null) {
        fail('tools/build-rental.php made no WebGenEngine folder');
    }
    return $files;
}

/** @return list<string> the files under $dir (hidden ones too), by their paths from it */
function filesUnder(string $dir, string $prefix = ''): array
{
    $out = [];
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_link($path)) {
            fail("{$path} is a link");
        }
        if (is_dir($path)) {
            $out = [...$out, ...filesUnder($path, $prefix . $name . '/')];
        } else {
            $out[] = $prefix . $name;
        }
    }
    return $out;
}

function read(string $file): string
{
    $text = file_get_contents($file);
    if ($text === false) {
        fail("cannot read {$file}");
    }
    return $text;
}

/**
 * What in tools/diagnose.php's text is outside its functions and would run in the installer, be sent
 * before its answer or end its code early, or null. There may be only the opening tag, comments,
 * const statements, function declarations, and the one if (!defined('WGE_DIAGNOSE')) { … } (no else)
 * that holds its own way in back; within those, anything. Read as PHP reads it: a closing tag in a //
 * comment ends the code there, so it is a closing tag.
 */
function outsideDiagnose(string $text): ?string
{
    $tokens = array_values(array_filter(token_get_all($text), static fn (array|string $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $count = count($tokens);
    $is = static fn (int $i, int|string ...$what): bool => isset($tokens[$i]) && in_array(is_array($tokens[$i]) ? $tokens[$i][0] : $tokens[$i], $what, true);
    $what = static function (int $i) use ($tokens): string {
        $line = 1;
        for ($k = min($i, count($tokens) - 1); $k >= 0; $k--) {
            if (is_array($tokens[$k])) {
                $line = $tokens[$k][2];
                break;
            }
        }
        $token = $tokens[$i] ?? null;
        return "line {$line}: " . ($token === null ? 'the end' : (is_array($token) ? token_name($token[0]) . ' ' . json_encode(substr($token[1], 0, 40)) : "'{$token}'"));
    };
    // The } that closes the { at $open, or null.
    $closing = static function (int $open) use ($is, $count): ?int {
        $depth = 0;
        for ($i = $open; $i < $count; $i++) {
            if ($is($i, '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES)) {
                $depth++;
            } elseif ($is($i, '}') && --$depth === 0) {
                return $i;
            }
        }
        return null;
    };
    if (!$is(0, T_OPEN_TAG)) {
        return $what(0) . ' before the opening tag';
    }
    $guards = 0;
    for ($i = 1; $i < $count; $i++) {
        if ($is($i, T_CONST)) {
            for ($i++; !$is($i, ';'); $i++) {
                if ($i >= $count || $is($i, T_CLOSE_TAG, T_INLINE_HTML, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_NEW, T_FUNCTION, T_FN, '{', '}', '`')) {
                    return $what($i) . ' in a const statement';
                }
            }
            continue;
        }
        if ($is($i, T_FUNCTION) && $is($i + ($is($i + 1, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) ? 2 : 1), T_STRING)) {
            for ($j = $i + 1; !$is($j, '{'); $j++) {
                if ($j >= $count || $is($j, ';', T_CLOSE_TAG, T_INLINE_HTML)) {
                    return $what($j) . ' in a function declaration';
                }
            }
            $i = $closing($j) ?? $count;
            if ($i >= $count) {
                return $what($j) . ': a function not closed';
            }
            continue;
        }
        if ($is($i, T_IF) && $is($i + 1, '(') && $is($i + 2, '!') && $is($i + 3, T_STRING) && strtolower($tokens[$i + 3][1]) === 'defined' && $is($i + 4, '(')
            && $is($i + 5, T_CONSTANT_ENCAPSED_STRING) && in_array($tokens[$i + 5][1], ["'WGE_DIAGNOSE'", '"WGE_DIAGNOSE"'], true) && $is($i + 6, ')') && $is($i + 7, ')') && $is($i + 8, '{')) {
            if (++$guards > 1) {
                return $what($i) . ': a second one of the if';
            }
            $i = $closing($i + 8) ?? $count;
            if ($i >= $count) {
                return $what($i - 1) . ': the if not closed';
            }
            continue;
        }
        return $what($i);
    }
    return $guards === 1 ? null : 'no if (!defined(\'WGE_DIAGNOSE\')) { … }';
}

/**
 * What in tools/diagnose.php's text (in its functions too) is read otherwise by an old PHP or with
 * short_open_tag set the other way, or would take in the installer's code after it, or null. The
 * installer checks the version before diagnose.php's text, so none of it runs on an old PHP; this keeps
 * the text to what every PHP reads alike, so that this build's checks hold on the server.
 *  - An attribute is a comment to the end of its line in PHP 7: only #[\SensitiveParameter] alone on
 *    its line, which is then nothing.
 *  - A heredoc's end may be indented, and followed on its line, from PHP 7.3 on: no heredoc.
 *  - <? opens PHP's code where short_open_tag is on alone: none in the text outside the code, and each
 *    opening tag <?php and a space or a line end (<?= is read alike either way).
 *  - A comment not closed runs on to the installer's next end of a comment.
 */
function misreadDiagnose(string $text): ?string
{
    $at = 0;
    foreach (token_get_all($text) as $token) {
        [$type, $part, $line] = is_array($token) ? $token : [null, $token, 0];
        $start = $at;
        $at += strlen($part);
        if ($type === null) {
            continue;
        }
        $where = "line {$line}: " . token_name($type) . ' ' . json_encode(substr($part, 0, 40));
        if ($type === T_ATTRIBUTE) {
            $from = strrpos(substr($text, 0, $start), "\n");
            $from = $from === false ? 0 : $from + 1;
            $to = strpos($text, "\n", $start);
            if (preg_match('/^[ \t]*#\[\\\\SensitiveParameter\][ \t]*$/D', substr($text, $from, ($to === false ? strlen($text) : $to) - $from)) !== 1) {
                return "{$where}: an attribute other than #[\\SensitiveParameter] alone on its line";
            }
        } elseif ($type === T_START_HEREDOC) {
            return "{$where}: a heredoc";
        } elseif ($type === T_INLINE_HTML && str_contains($part, '<?')) {
            return "{$where}: <? in the text outside the code";
        } elseif ($type === T_OPEN_TAG && preg_match('/^<\?php\s+$/Di', $part) !== 1) {
            return "{$where}: an opening tag other than <?php and a space or a line end";
        } elseif (in_array($type, [T_COMMENT, T_DOC_COMMENT], true) && str_starts_with($part, '/*') && (strlen($part) < 4 || !str_ends_with($part, '*/'))) {
            return "{$where}: a comment not closed";
        }
    }
    return null;
}

/** @return list<array{0: int|string, 1: string}> $code's tokens after the last $mark (each its kind and text), or none where $mark is not there */
function tokensAfter(string $code, string $mark): array
{
    $from = strrpos($code, $mark);
    if ($from === false) {
        return [];
    }
    $from += strlen($mark);
    $tokens = [];
    $at = 0;
    foreach (token_get_all($code) as $token) {
        $part = is_array($token) ? $token[1] : $token;
        if ($at >= $from) {
            $tokens[] = [is_array($token) ? $token[0] : $part, $part];
        }
        $at += strlen($part);
    }
    return $tokens;
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            removeTree($path . '/' . $name);
        }
    }
    rmdir($path);
}

/**
 * Whether the kit's entry takes MySQL, read as PHP reads it (not as a string: a typed constant, or
 * one written any other way, is still the constant): its PageStore.php loaded by a PHP of its own,
 * and asked whether the class Db has NOT_YET. Null where there is no class Db, or the file cannot be
 * loaded; the caller then closes.
 */
function entryTakesMysql(string $pageStore): ?bool
{
    if ($pageStore === '') {
        return null;
    }
    $file = sys_get_temp_dir() . '/wge-build-pagestore-' . bin2hex(random_bytes(6)) . '.php';
    if (file_put_contents($file, $pageStore) !== strlen($pageStore)) {
        @unlink($file);
        return null;
    }
    $ask = 'require $argv[1]; $db = "WebGenEngine\\\\Server\\\\Db"; echo class_exists($db, false) ? (defined($db . "::NOT_YET") ? "closed" : "open") : "none";';
    $run = proc_open([PHP_BINARY, '-r', $ask, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $said = is_resource($run) ? trim((string) stream_get_contents($pipes[1])) : '';
    $code = is_resource($run) ? proc_close($run) : 1;
    unlink($file);
    return $code !== 0 ? null : match ($said) {
        'closed' => false,
        'open' => true,
        default => null,
    };
}

function fail(string $why): never
{
    fwrite(STDERR, 'wge: ' . $why . "\n");
    exit(1);
}
