<?php
// WebGenEngine's installer (docs/design/installer.md). Put this one file by FTP in the public folder
// the editor is to be opened from, open it in a browser and follow the screen. WebGenEngine's files
// are in this file, after __halt_compiler(): tools/build-installer.php puts them there. Nothing is
// fetched from elsewhere. The one call out is the server's check (§16): tools/diagnose.php's, to its
// own fixed address (OUTBOUND_TEST_URL), never to one the browser sends.
//
// Before anything is written, the one at the browser shows they can put files on this server: they
// rename this file by FTP to a name made for their browser alone (§5). Once WebGenEngine is in place
// this file deletes itself; where it cannot, the editor's .htaccess runs no other script here, and
// where WebGenEngine is set up this file does nothing (§11).
//
// Written so that PHP 7.0 reads it, as tools/diagnose.php is (§4): a server still on an old PHP gets a
// page asking for 8.3, not a blank error. So: no match, fn, ?->, nullable or union types, short list
// syntax, trailing commas in calls, typed properties or "??=". PHP 8's functions only after the
// version is checked.

// Filled in by tools/build-installer.php: the SHA-256 of the files packed after __halt_compiler().
define('WGE_PAYLOAD_SHA256', '');
// Filled in by tools/build-installer.php: whether MySQL or MariaDB may be chosen (docs/design/mysql.md
// §4.1). Only where the kit's entry takes it (its class Db has no NOT_YET), or in a build for the tests.
define('WGE_MYSQL', false);
// Filled in by tools/build-installer.php for the tests alone (--try-without-sqlite): this server's
// SQLite taken as missing. Never true in a release.
define('WGE_TRY_NO_SQLITE', false);
define('WGE_MIN_PHP', '8.3.0');
define('WGE_MIN_SQLITE', '3.26.0');
define('WGE_MAX_BODY', 16384);
// Written in one request at most (§8); the screen asks again for the rest.
define('WGE_EXTRACT_FILES', 40);
define('WGE_EXTRACT_SECONDS', 3.0);
// In a WebGenEngine folder the installer is still putting in place: what "start again" may delete.
define('WGE_MARK_FILE', '.wge-installing');
// What a server puts in a new domain's public folder by itself: the editor may go where these are (§7.3).
define('WGE_SERVER_FILES', 'index.html index.htm .htaccess .user.ini php.ini .well-known cgi-bin favicon.ico robots.txt');
// The first line of the state file (§12): fetched over HTTP it answers an empty 404, and PHP reads no
// further (the JSON below it is never parsed as PHP, so no error with the file's path either).
define('WGE_STATE_HEAD', "<?php http_response_code(404); exit; __halt_compiler();\n");
// In WebGenEngine's data folder: what this server's PHP let the installer do with its limits of time
// and memory (§16), read by the rewrites' budget (Rewrites::LIMITS_FILE, the same name).
define('WGE_LIMITS_FILE', 'php-limits.json');
// Before diagnose.php's text below: an old PHP may read some of it otherwise than PHP 8.3 does (an
// attribute is a comment to the end of the line there), and none of it may run before the version is
// checked. The functions here are declared before any line runs.
wgi_headers();
if (PHP_SAPI === 'cli') {
    fwrite(STDERR, "wge: open this file in a browser, on the server it is to set up (docs/design/installer.md)\n");
    exit(1);
}
if (version_compare(PHP_VERSION, WGE_MIN_PHP, '<')) {
    wgi_old_php();
    exit;
}

// Made true by tools/build-installer.php, which puts tools/diagnose.php's text right after this line:
// the server's check (§16) is that one's, never a copy. False here: no check, nothing said of it.
define('WGE_DIAGNOSE', false);

wgi_main();
exit;


/* ---------- Every answer ---------- */

function wgi_headers()
{
    if (function_exists('ini_set')) {
        ini_set('display_errors', '0');
    }
    if (function_exists('header_remove')) {
        header_remove('X-Powered-By');
    }
    // A cache in front of the server must never keep an answer here for someone else (R6).
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
}

function wgi_h($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

// A page of a few lines, for the old PHP and for a server where WebGenEngine is set up already.
function wgi_plain_page($status, $title, $lines)
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");
    echo '<!doctype html><html lang="' . wgi_lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . wgi_h($title) . ' – WebGenEngine</title>'
        . '<style>body{margin:0;font:15px/1.7 system-ui,-apple-system,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;color:#1f2328;background:#f6f7f9}'
        . 'main{max-width:640px;margin:32px auto;padding:20px 24px;background:#fff;border:1px solid #d7dbe0;border-radius:8px}h1{font-size:20px;margin:0 0 8px}</style>'
        . '</head><body><main><h1>' . wgi_h($title) . '</h1>';
    foreach ($lines as $line) {
        echo '<p>' . wgi_h($line) . '</p>';
    }
    echo '</main></body></html>';
}

function wgi_old_php()
{
    $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    wgi_plain_page(200, wgi_t('plain.php.title'), array(
        wgi_t('plain.php.now', array('version' => $version)),
        wgi_t('plain.php.fix'),
    ));
}

function wgi_answer($status, $data)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function wgi_refuse($status, $reason, $message)
{
    wgi_answer($status, array('ok' => false, 'reason' => $reason, 'message' => $message));
}


/* ---------- The server's check (§16) ---------- */

// The notices of tools/diagnose.php's checks for this page: what each would get in the way of, and what
// to do. Never a stop (the installer's own checks decide that, as before).
function wgi_diagnosis()
{
    if (!WGE_DIAGNOSE || !function_exists('wge_check_ini')) {
        return array();
    }
    wge_lang(wgi_lang());
    // Read before the checks: wge_check_ini tries set_time_limit, which changes it.
    $limited = (int)ini_get('max_execution_time') > 0;
    $rows = array();
    foreach (array('wge_check_extensions', 'wge_check_ini', 'wge_check_outbound') as $check) {
        try {
            $check($rows);
        } catch (Throwable $e) {
            wge_add($rows, 'failed', $check, 'warn', get_class($e));
        }
    }
    return wgi_notices($rows, $limited);
}

// The rows of the checks (wge_add's: groupId, itemId, group, item, status, value, ...) as the page's
// notices, each {id, state 'warn', title, fix}: told apart by their ids, whatever language they are said
// in. $limited: this server stops PHP after a time of its own.
function wgi_notices($rows, $limited)
{
    $rows = array_values(array_filter($rows, function ($row) {
        return is_array($row) && isset($row['groupId'], $row['itemId'], $row['group'], $row['item'], $row['status'], $row['value'])
            && is_string($row['groupId']) && is_string($row['itemId']) && is_string($row['group']) && is_string($row['item']) && is_string($row['status']);
    }));
    $by = array();
    foreach ($rows as $row) {
        $by[$row['groupId'] . "\n" . $row['itemId']] = $row;
    }
    $status = function ($group, $item) use ($by) {
        return isset($by[$group . "\n" . $item]) ? $by[$group . "\n" . $item]['status'] : '';
    };
    $value = function ($group, $item) use ($by) {
        return isset($by[$group . "\n" . $item]) ? wgi_cut($by[$group . "\n" . $item]['value']) : '';
    };
    $notices = array();
    $add = function ($id, $title, $fix) use (&$notices) {
        $notices[] = array('id' => $id, 'state' => 'warn', 'title' => $title, 'fix' => $fix);
    };
    // Rows said below, or of no matter to WebGenEngine (it packs and reads its own archives, takes no
    // upload through $_FILES, checks signatures without sodium, and so on).
    $known = array(
        'ext' => array('mbstring', 'json', 'dom', 'xmlreader', 'fileinfo', 'sodium', 'openssl', 'curl', 'zip', 'phar', 'zlib', 'intl', 'exif', 'iconv'),
        'ini' => array('memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size', 'max_file_uploads', 'file_uploads', 'raise-memory', 'extend-time'),
        'out' => array('streams', 'curl'),
    );
    $missing = array();
    foreach (array('xmlreader', 'dom') as $item) {
        if ($status('ext', $item) === 'ng') {
            $missing[] = $item;
        }
    }
    if ($missing !== array()) {
        $names = implode(wgi_t('notice.join'), $missing);
        $add('diag-wxr', wgi_t('notice.wxr'),
            wgi_t('notice.wxr.fix', array('names' => $names)));
    }
    if (in_array($status('ext', 'openssl'), array('warn', 'ng'), true)) {
        $add('diag-openssl', wgi_t('notice.openssl'),
            wgi_t('notice.openssl.fix'));
    }
    if ($status('ini', 'memory_limit') === 'warn') {
        $now = $value('ini', 'memory_limit');
        $add('diag-memory', wgi_t('notice.memory'),
            wgi_t('notice.memory.fix', array('now' => $now)));
    }
    if ($status('ini', 'max_execution_time') === 'warn') {
        $now = $value('ini', 'max_execution_time');
        $add('diag-time', wgi_t('notice.time'),
            wgi_t('notice.time.fix', array('now' => $now)));
    }
    if ($limited && $status('ini', 'extend-time') === 'warn') {
        $add('diag-extend', wgi_t('notice.extend'),
            wgi_t('notice.extend.fix'));
    }
    // WebGenEngine's updates go by curl where there is curl, else by PHP's streams (Updates).
    $curl = $status('out', 'curl');
    $outbound = null;
    if ($curl === 'warn') {
        $outbound = 'curl: ' . $value('out', 'curl');
    } elseif ($curl === 'info' && $status('out', 'streams') === 'warn') {
        $why = $value('out', 'streams');
        $outbound = wgi_t('notice.streams', array('why' => $why));
    }
    if ($outbound !== null) {
        $add('diag-outbound', wgi_t('notice.outbound'),
            wgi_t('notice.outbound.fix', array('outbound' => $outbound)));
    }
    // Whatever else warns: said as it is.
    foreach ($rows as $row) {
        if (($row['status'] !== 'warn' && $row['status'] !== 'ng')
            || (isset($known[$row['groupId']]) && in_array($row['itemId'], $known[$row['groupId']], true))) {
            continue;
        }
        $said = wgi_cut(wgi_t('notice.row', array('group' => $row['group'], 'item' => $row['item'], 'value' => $row['value'])));
        $add('diag-other', wgi_t('notice.other'),
            wgi_t('notice.other.fix', array('said' => $said)));
    }
    return $notices;
}

// At most 160 characters of a check's words (an error may be long), on one line; nothing where they
// are not UTF-8.
function wgi_cut($text)
{
    $text = preg_replace('/\s+/u', ' ', trim((string)$text));
    return is_string($text) && preg_match('/^.{0,160}/us', $text, $m) === 1 ? $m[0] : '';
}

// tools/diagnose.php's measure of the limits of time and memory, once a request (before this
// installer's own set_time_limit); null where the check is not in this build.
function wgi_limits()
{
    static $limits = false;
    if ($limits === false) {
        $limits = WGE_DIAGNOSE && function_exists('wge_measure_limits') ? wge_measure_limits() : null;
    }
    return $limits;
}

// The file the rewrites' budget reads (its version 1), or null with nothing measured.
function wgi_limits_record($limits)
{
    if (!is_array($limits)) {
        return null;
    }
    return json_encode(array(
        'v' => 1,
        'at' => (int)round(microtime(true) * 1000),
        'php' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'time' => array('limit' => (int)$limits['time']['limit'], 'extend' => (bool)$limits['time']['extend']),
        'memory' => array('limit' => (int)$limits['memory']['limit'], 'raise' => $limits['memory']['raise'] === null ? null : (bool)$limits['memory']['raise']),
    ), JSON_UNESCAPED_SLASHES) . "\n";
}


/* ---------- The way in ---------- */

function wgi_main()
{
    $method = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
    if (wgi_installed()) {
        wgi_gone();
        return;
    }
    if ($method === 'GET') {
        wgi_page();
        return;
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        wgi_refuse(405, 'method', wgi_t('request.method'));
        return;
    }
    wgi_post();
}

// WebGenEngine's index.php is here and the editor's block is in this folder's .htaccess: the switch
// was made, and there is nothing left to do (§11). An index.php without the block is what a setting
// up that stopped before the switch left; starting again takes it away.
function wgi_installed()
{
    $htaccess = wgi_dir() . '/.htaccess';
    return wgi_index_is_ours() && is_file($htaccess) && wgi_has_block((string) @file_get_contents($htaccess));
}

// Whether a .htaccess has WebGenEngine's block: its two marks each alone on their line (a CR before the
// line's end at most), the end after the beginning. The rule of Htaccess::blockAt(), copied here as
// this file runs alone; test-security.php gives both the same texts (security-status.md §4.8).
function wgi_has_block($text)
{
    if (preg_match('/^# BEGIN WebGenEngine\r?$/m', $text, $begin, PREG_OFFSET_CAPTURE) !== 1) {
        return false;
    }
    return preg_match('/^# END WebGenEngine\r?$/m', $text, $end, 0, $begin[0][1]) === 1;
}

function wgi_index_is_ours()
{
    $index = wgi_dir() . '/index.php';
    if (!is_file($index)) {
        return false;
    }
    $text = (string) @file_get_contents($index, false, null, 0, 4096);
    return strpos($text, "define('WGE_HOME'") !== false;
}

function wgi_gone()
{
    $deleted = @unlink(__FILE__);
    wgi_plain_page(410, wgi_t('plain.done.title'), array(
        wgi_t('plain.done'),
        $deleted ? wgi_t('plain.done.deleted') : wgi_t('plain.done.left'),
    ));
}

function wgi_dir()
{
    $dir = realpath(__DIR__);
    return $dir === false ? __DIR__ : $dir;
}

// What the installer remembers once the browser is known (§12): PHP that answers nothing if fetched.
function wgi_state_file()
{
    return wgi_dir() . '/' . basename(__FILE__, '.php') . '.state.php';
}


/* ---------- The browser and the FTP check (§5) ---------- */

function wgi_host()
{
    $host = isset($_SERVER['HTTP_HOST']) ? strtolower((string) $_SERVER['HTTP_HOST']) : '';
    return preg_match('/^(?:[a-z0-9.-]+|\[[0-9a-f:.]+\])(?::[0-9]{1,5})?$/D', $host) === 1 ? $host : '';
}

function wgi_host_name($host)
{
    if ($host !== '' && $host[0] === '[') {
        return substr($host, 0, (int) strpos($host, ']') + 1);
    }
    $colon = strpos($host, ':');
    return $colon === false ? $host : substr($host, 0, $colon);
}

// http:// is for these only, as the editor's (standalone.md §2.1).
function wgi_local($host)
{
    return in_array(wgi_host_name($host), array('localhost', '127.0.0.1', '[::1]'), true);
}

function wgi_cookie_name()
{
    return wgi_local(wgi_host()) ? 'wge-install' : '__Host-wge-install';
}

// The browser's cookie, by its exact name read from the header (PHP's $_COOKIE may take other names
// for it, ones a browser would not hold to __Host-'s rules); none when there are two.
function wgi_token()
{
    $name = wgi_cookie_name();
    $found = array();
    foreach (explode(';', isset($_SERVER['HTTP_COOKIE']) ? (string) $_SERVER['HTTP_COOKIE'] : '') as $pair) {
        $equals = strpos($pair, '=');
        if ($equals !== false && trim(substr($pair, 0, $equals)) === $name) {
            $found[] = trim(substr($pair, $equals + 1));
        }
    }
    return count($found) === 1 && preg_match('/^[A-Za-z0-9_-]{43}$/D', $found[0]) === 1 ? $found[0] : '';
}

// A cookie of the installer's own: HttpOnly, so no script can read it or put another in its place.
function wgi_new_token()
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    wgi_set_cookie($token, false);
    return $token;
}

function wgi_set_cookie($value, $clear)
{
    header('Set-Cookie: ' . wgi_cookie_name() . '=' . $value . '; Path=/; HttpOnly; SameSite=Strict'
        . (wgi_local(wgi_host()) ? '' : '; Secure') . ($clear ? '; Max-Age=0' : ''), false);
}

// The name this file is to have for this browser: one way from its cookie, so someone who sees the
// name (a folder's listing) cannot make a cookie for it.
function wgi_expected_name($token)
{
    return 'wge-install-' . substr(hash('sha256', 'wge-install|' . $token), 0, 20) . '.php';
}

function wgi_proven($token)
{
    return $token !== '' && hash_equals(wgi_expected_name($token), basename(__FILE__));
}


/* ---------- The files packed in this file (§3) ---------- */

// The files, checked as a whole; a string says why not: "empty", "broken".
function wgi_kit()
{
    static $kit = null;
    if ($kit !== null) {
        return $kit;
    }
    if (WGE_PAYLOAD_SHA256 === '') {
        return $kit = 'empty';
    }
    $all = @file_get_contents(__FILE__);
    if (!is_string($all)) {
        return $kit = 'broken';
    }
    // Base64 in lines: an FTP program that changed the line ends changed nothing that counts.
    $bytes = base64_decode((string) preg_replace('/\s+/', '', (string) substr($all, __COMPILER_HALT_OFFSET__)), true);
    if (!is_string($bytes) || !hash_equals(WGE_PAYLOAD_SHA256, hash('sha256', $bytes)) || strncmp($bytes, "WGEKIT1\n", 8) !== 0) {
        return $kit = 'broken';
    }
    $end = strpos($bytes, "\n", 8);
    $manifest = $end === false ? null : json_decode(substr($bytes, 8, $end - 8), true);
    if (!is_array($manifest) || !isset($manifest['files'], $manifest['homeMark'], $manifest['siteBlock']) || !is_array($manifest['files'])
        || !is_string($manifest['homeMark']) || preg_match('/^[a-z0-9-]+$/D', $manifest['homeMark']) !== 1 || !is_string($manifest['siteBlock'])) {
        return $kit = 'broken';
    }
    $files = array();
    $blob = $end + 1;
    foreach ($manifest['files'] as $f) {
        if (!is_array($f) || !isset($f['path'], $f['size'], $f['sha256'], $f['offset'], $f['length']) || !wgi_kit_path($f['path'])
            || !is_int($f['size']) || !is_int($f['offset']) || !is_int($f['length']) || $f['offset'] < 0 || $f['length'] < 0
            || $blob + $f['offset'] + $f['length'] > strlen($bytes) || !is_string($f['sha256']) || preg_match('/^[0-9a-f]{64}$/D', $f['sha256']) !== 1) {
            return $kit = 'broken';
        }
        $files[$f['path']] = array('size' => $f['size'], 'sha256' => $f['sha256'], 'at' => $blob + $f['offset'], 'length' => $f['length']);
    }
    foreach (array('home/.htaccess', 'home/data/.htaccess', 'home/settings.php', 'home/packages/server/Htaccess.php', 'home/packages/server/Standalone.php', 'home/packages/server/EditorPlace.php', 'home/packages/server/EditorFiles.php', 'public/index.php', 'public/.htaccess') as $need) {
        if (!isset($files[$need])) {
            return $kit = 'broken';
        }
    }
    ksort($files, SORT_STRING);
    return $kit = array('bytes' => $bytes, 'files' => $files, 'homeMark' => $manifest['homeMark'], 'siteBlock' => $manifest['siteBlock']);
}

// A path in the kit: home/ or public/, then plain names; never "." or "..", never from the root.
function wgi_kit_path($path)
{
    if (!is_string($path) || preg_match('#^(?:home|public)(?:/[A-Za-z0-9._-]+)+$#D', $path) !== 1) {
        return false;
    }
    foreach (explode('/', $path) as $name) {
        if ($name === '.' || $name === '..') {
            return false;
        }
    }
    return true;
}

// One file's bytes, as they were packed, or null.
function wgi_kit_file($kit, $path)
{
    if (!isset($kit['files'][$path]) || !function_exists('gzinflate')) {
        return null;
    }
    $f = $kit['files'][$path];
    $content = @gzinflate(substr($kit['bytes'], $f['at'], $f['length']));
    return is_string($content) && strlen($content) === $f['size'] && hash_equals($f['sha256'], hash('sha256', $content)) ? $content : null;
}

function wgi_kit_message($why)
{
    return $why === 'empty'
        ? wgi_t('kit.empty')
        : wgi_t('kit.broken');
}


/* ---------- The checks of the server (§2, research memo §5) ---------- */

function wgi_check($id, $state, $title, $fix)
{
    return array('id' => $id, 'state' => $state, 'title' => $title, 'fix' => $fix);
}

// This server's SQLite: "ok", "missing" or "old" (older than WGE_MIN_SQLITE).
function wgi_sqlite()
{
    if (WGE_TRY_NO_SQLITE || !class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return 'missing';
    }
    try {
        $version = (string) (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn();
    } catch (Exception $e) {
        return 'missing';
    }
    return version_compare($version, WGE_MIN_SQLITE, '<') ? 'old' : 'ok';
}

// What this server has and lacks, in plain words; names of files and folders only for the one who
// passed the FTP check.
function wgi_checks($proven)
{
    $checks = array(wgi_check('php', 'ok', 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, ''));

    // The database (docs/design/mysql.md §4.1, 1): SQLite, or, where it is missing or too old and
    // MySQL or MariaDB may be chosen (WGE_MYSQL, pdo_mysql), on with that (a warning: the database is
    // made on the server's control panel, the settings' step says how); else the setting up stops.
    $sqlite = wgi_sqlite();
    $mysql = WGE_MYSQL && wgi_mysql_driver();
    if ($sqlite === 'ok') {
        $checks[] = wgi_check('sqlite', 'ok', wgi_t('check.sqlite'), '');
    } elseif ($mysql) {
        $checks[] = wgi_check('sqlite', 'warn', $sqlite === 'old' ? wgi_t('check.sqlite.old-mysql') : wgi_t('check.sqlite.none-mysql'), wgi_t('check.sqlite.mysql-fix'));
    } elseif ($sqlite === 'old') {
        $checks[] = wgi_check('sqlite', 'ng', wgi_t('check.sqlite.old'), wgi_t('check.sqlite.old-fix', array('min' => WGE_MIN_SQLITE)));
    } else {
        $checks[] = wgi_check('sqlite', 'ng', wgi_t('check.sqlite.none'), WGE_MYSQL ? wgi_t('check.sqlite.either') : wgi_t('check.sqlite.only'));
    }
    $checks[] = extension_loaded('mbstring')
        ? wgi_check('mbstring', 'ok', wgi_t('check.mbstring'), '')
        : wgi_check('mbstring', 'ng', wgi_t('check.mbstring.none'), wgi_t('check.mbstring.fix'));
    $checks[] = function_exists('gzinflate')
        ? wgi_check('zlib', 'ok', wgi_t('check.zlib'), '')
        : wgi_check('zlib', 'ng', wgi_t('check.zlib.none'), wgi_t('check.zlib.fix'));
    $missing = array();
    foreach (array('mkdir', 'rename', 'unlink', 'rmdir', 'file_put_contents', 'fopen', 'flock', 'scandir', 'realpath', 'random_bytes', 'hash_file') as $fn) {
        if (!function_exists($fn)) {
            $missing[] = $fn;
        }
    }
    if ($missing !== array()) {
        $names = implode(wgi_t('list.join'), $missing);
        $checks[] = wgi_check('functions', 'ng', wgi_t('check.functions'), wgi_t('check.functions.fix', array('names' => $names)));
    }
    $kit = wgi_kit();
    $files = is_string($kit) ? 0 : count($kit['files']);
    $checks[] = is_string($kit)
        ? wgi_check('kit', 'ng', $kit === 'empty' ? wgi_t('check.kit.empty') : wgi_t('check.kit.broken'), wgi_kit_message($kit))
        : wgi_check('kit', 'ok', wgi_t('check.kit', array('count' => $files)), '');

    $dir = wgi_dir();
    if (!is_writable($dir)) {
        $checks[] = wgi_check('writable', 'ng', wgi_t('check.writable.no'), wgi_t('check.writable.fix'));
    } else {
        $checks[] = wgi_check('writable', 'ok', wgi_t('check.writable'), '');
    }
    // WebGenEngine's index.php before the switch: left by a setting up that stopped; not in the way.
    if (is_file($dir . '/index.php') && !wgi_index_is_ours()) {
        $checks[] = wgi_check('index', 'ng', wgi_t('check.index'), wgi_t('check.index.fix'));
    }
    $others = wgi_others();
    if ($others !== array()) {
        $count = count($others);
        $names = implode(wgi_t('list.join'), array_slice($others, 0, 5));
        $checks[] = wgi_check('others', 'ng', !$proven ? wgi_t('check.others', array('count' => $count))
            : ($count > 5 ? wgi_t('check.others.more', array('count' => $count, 'names' => $names)) : wgi_t('check.others.named', array('count' => $count, 'names' => $names))),
            wgi_t('check.others.fix'));
    }
    if (function_exists('disk_free_space')) {
        $free = @disk_free_space($dir);
        if (is_float($free) && $free < 20 * 1024 * 1024) {
            $checks[] = wgi_check('space', 'warn', wgi_t('check.space'), wgi_t('check.space.fix'));
        }
    }
    if (!wgi_owner_known()) {
        $checks[] = wgi_check('owner', 'warn', wgi_t('check.owner'), wgi_t('check.owner.fix'));
    }
    return $checks;
}

function wgi_blocking($checks)
{
    foreach ($checks as $c) {
        if ($c['state'] === 'ng') {
            return true;
        }
    }
    return false;
}

// What is in the editor's folder besides what a server puts there by itself and the installer's own.
function wgi_others()
{
    $out = array();
    $self = basename(__FILE__);
    $server = explode(' ', WGE_SERVER_FILES);
    foreach (scandir(wgi_dir()) ?: array() as $name) {
        if ($name === '.' || $name === '..' || $name === $self || $name === 'index.php' || in_array($name, $server, true)
            || preg_match('/^wge-install(?:-[0-9a-f]{20})?(?:\.state)?\.php$/D', $name) === 1
            || preg_match('/^wge-install-check-[0-9a-f]{16}$/D', $name) === 1
            || (preg_match('/^wge-[0-9a-f]{16}$/D', $name) === 1 && is_file(wgi_dir() . '/' . $name . '/' . WGE_MARK_FILE))) {
            continue;
        }
        $out[] = $name;
    }
    sort($out, SORT_STRING);
    return $out;
}


/* ---------- Folders (§7) ---------- */

function wgi_inside($path, $base)
{
    $base = rtrim($base, '/');
    return $path === $base || $base === '' || strncmp($path . '/', $base . '/', strlen($base) + 1) === 0;
}

function wgi_depth($path)
{
    return count(array_filter(explode('/', $path), 'strlen'));
}

// The folders above $dir, the nearest first, up to $levels; never the root nor a folder right under it.
function wgi_ancestors($dir, $levels)
{
    $out = array();
    for ($i = 0; $i < $levels; $i++) {
        $up = dirname($dir);
        if ($up === $dir || wgi_depth($up) < 2) {
            break;
        }
        $out[] = $dir = $up;
    }
    return $out;
}

// The folder the installer's address is in on its host ("/cms"), "" at the host's root.
function wgi_url_dir()
{
    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']) : '/';
    $dir = dirname($script);
    return $dir === '/' || $dir === '.' || $dir === '\\' ? '' : rtrim($dir, '/');
}

// The host's public folder: the installer's folder without its address's folders at the end; else
// DOCUMENT_ROOT; else the installer's own (then nothing above it counts as outside).
function wgi_webroot()
{
    $dir = wgi_dir();
    $urlDir = wgi_url_dir();
    if ($urlDir === '') {
        return $dir;
    }
    if (strlen($dir) > strlen($urlDir) && substr($dir, -strlen($urlDir)) === $urlDir) {
        return substr($dir, 0, -strlen($urlDir));
    }
    $doc = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;
    return is_string($doc) && wgi_inside($dir, $doc) ? $doc : $dir;
}

// The folder the choices of the site's folder are shown from, and an other one is given from.
function wgi_base()
{
    $up = wgi_ancestors(wgi_dir(), 3);
    return $up === array() ? wgi_dir() : $up[count($up) - 1];
}

function wgi_label($path)
{
    $base = wgi_base();
    return $path === $base ? wgi_t('site.base') : substr($path, strlen(rtrim($base, '/')) + 1);
}

// Names servers give public folders: the one above the editor's is offered only with one of them
// (a subdomain's folder in the domain's public_html), never an account's own top folder.
function wgi_public_names()
{
    return array('public_html', 'www', 'htdocs', 'html', 'web');
}

// A folder with a public folder's name on its way may be served by some host all the same (Lolipop's
// FTP root, web/, is the first domain's public folder): never taken for outside (§7.2).
function wgi_publicish($path)
{
    foreach (explode('/', $path) as $name) {
        if (in_array($name, wgi_public_names(), true)) {
            return true;
        }
    }
    return false;
}

// The folders the site may be in: the host's public folder (the editor in a folder of it), the one
// above when it is a public folder, and public folders nearby. Never the editor's folder or one in
// it; only those PHP may write.
function wgi_site_choices()
{
    $editor = wgi_dir();
    $webroot = wgi_webroot();
    $public = wgi_public_names();
    $found = array();
    if ($webroot !== $editor) {
        $found[] = $webroot;
    }
    $up = wgi_ancestors($editor, 3);
    if ($up !== array() && in_array(basename($up[0]), $public, true)) {
        $found[] = $up[0];
    }
    foreach ($up as $folder) {
        $seen = 0;
        foreach (scandir($folder) ?: array() as $name) {
            if ($name === '.' || $name === '..' || ++$seen > 200 || !@is_dir($folder . '/' . $name) || is_link($folder . '/' . $name)) {
                continue;
            }
            if (in_array($name, $public, true)) {
                $found[] = $folder . '/' . $name;
            }
            foreach ($public as $inner) {
                if (@is_dir($folder . '/' . $name . '/' . $inner) && !is_link($folder . '/' . $name . '/' . $inner)) {
                    $found[] = $folder . '/' . $name . '/' . $inner;
                }
            }
        }
    }
    $out = array();
    foreach ($found as $path) {
        $real = realpath($path);
        if ($real === false || isset($out[$real]) || wgi_inside($real, $editor) || !is_writable($real) || !wgi_ours($real) || wgi_state_home_of($real)) {
            continue;
        }
        $note = $real === $webroot ? wgi_t('site.top') : ($up !== array() && $real === $up[0] ? wgi_t('site.above') : '');
        $out[$real] = array('id' => substr(hash('sha256', $real), 0, 12), 'path' => $real, 'label' => wgi_label($real), 'note' => $note);
        if (count($out) >= 12) {
            break;
        }
    }
    return array_values($out);
}

// Whether a folder is (in) a WebGenEngine folder the installer is putting in place.
function wgi_state_home_of($path)
{
    for ($dir = $path, $i = 0; $i < 6; $i++, $dir = dirname($dir)) {
        if (is_file($dir . '/' . WGE_MARK_FILE)) {
            return true;
        }
        if (dirname($dir) === $dir) {
            break;
        }
    }
    return false;
}

// Chosen at first: the host's public folder when the editor is in a folder of it (B); else the
// public folder above (a subdomain's folder inside the domain's, standalone.md §8.1 C). Else none.
function wgi_default_site($choices)
{
    $webroot = wgi_webroot();
    $up = wgi_ancestors(wgi_dir(), 1);
    foreach ($choices as $c) {
        if ($webroot !== wgi_dir() ? $c['path'] === $webroot : ($up !== array() && $c['path'] === $up[0] && in_array(basename($up[0]), wgi_public_names(), true))) {
            return $c['id'];
        }
    }
    return null;
}

function wgi_remove_tree($path)
{
    if (is_link($path) || is_file($path)) {
        return @unlink($path);
    }
    if (!is_dir($path)) {
        return true;
    }
    foreach (scandir($path) ?: array() as $name) {
        if ($name !== '.' && $name !== '..') {
            wgi_remove_tree($path . '/' . $name);
        }
    }
    return @rmdir($path);
}

// PHP runs as the one who put the installer (suEXEC, FastCGI, LSAPI: the rental servers' way): then
// what is in WebGenEngine's folder is theirs alone (folders 0700, files 0600). Where PHP is another
// user (mod_php), as before, so the account's own cron and FTP still read it.
function wgi_private()
{
    static $private = null;
    if ($private === null) {
        $private = function_exists('posix_geteuid') && wgi_owner_known() && @fileowner(__FILE__) === posix_geteuid();
    }
    return $private;
}

// Whether this server tells whose a file is (fileowner may be among disable_functions).
function wgi_owner_known()
{
    return function_exists('fileowner') && @fileowner(__FILE__) !== false;
}

// A folder of the one who put the installer (never another account's, nor a shared one of root's).
// Where whose it is cannot be told: the site's folder the owner picks is taken as before (the checks
// say so), WebGenEngine's folder is never put outside (wgi_make_home).
function wgi_ours($path)
{
    return !wgi_owner_known() || @fileowner($path) === @fileowner(__FILE__);
}

// The folders from $base (which must be there) down to $dir, one at a time: never $base itself again,
// nor anything above it, nor through a link.
function wgi_folders_below($base, $dir, $private)
{
    if (!is_dir($base) || is_link($base)) {
        return false;
    }
    if ($dir === $base) {
        return true;
    }
    if (strncmp($dir, $base . '/', strlen($base) + 1) !== 0) {
        return false;
    }
    $at = $base;
    foreach (explode('/', substr($dir, strlen($base) + 1)) as $name) {
        $at .= '/' . $name;
        if (is_link($at) || (!is_dir($at) && !@mkdir($at, $private ? 0700 : 0755))) {
            return false;
        }
    }
    return true;
}

// A file somewhere below $base; $private: its owner's alone where wgi_private() says so.
function wgi_write($base, $file, $content, $private = false)
{
    $private = $private && wgi_private();
    if (!wgi_folders_below($base, dirname($file), $private)) {
        return false;
    }
    if (is_link($file)) {
        @unlink($file);
    }
    if (@file_put_contents($file, $content) !== strlen($content)) {
        return false;
    }
    return !$private || @chmod($file, 0600);
}

// Where a file is written aside before it is renamed in place: under a name starting ".ht", which web
// servers give no one (not "index.php.wge-…", which one would serve as it is).
function wgi_aside($file)
{
    return dirname($file) . '/.ht-wge-' . bin2hex(random_bytes(6));
}

// Written aside and renamed: a reader never finds half of it.
function wgi_write_whole($file, $content, $private = false)
{
    $private = $private && wgi_private();
    $tmp = wgi_aside($file);
    if (@file_put_contents($tmp, $content) !== strlen($content) || ($private && !@chmod($tmp, 0600)) || !@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    return true;
}

// A file with a secret in it (MySQL's password in settings.php, mysql.md §4.1): its owner's alone
// whoever PHP runs as and whether that can be told (not as wgi_private() says), from its first byte:
// written aside under umask 077, then 0600, then renamed. Whether it ended so is wgi_secret_open's.
function wgi_write_secret(
    $file,
    #[\SensitiveParameter]
    $content
) {
    $tmp = wgi_aside($file);
    $mask = function_exists('umask') ? umask(077) : null;
    $written = @file_put_contents($tmp, $content) === strlen($content);
    if ($mask !== null) {
        umask($mask);
    }
    @chmod($tmp, 0600);
    if (!$written || !@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    return true;
}

// Whether others than its owner may read a file (a server where 0600 cannot be made): said on the screen.
function wgi_secret_open($file)
{
    clearstatcache(true, $file);
    $mode = @fileperms($file);
    return !is_int($mode) || ($mode & 0077) !== 0;
}

// WebGenEngine's folder as the installer made it: its .htaccess that refuses everything and the mark
// still there. Nothing is written into it otherwise (a "start again" took it away meanwhile).
function wgi_home_ready($home)
{
    return is_dir($home) && !is_link($home) && is_file($home . '/.htaccess') && is_file($home . '/' . WGE_MARK_FILE);
}

function wgi_same($file, $entry)
{
    return is_file($file) && !is_link($file) && filesize($file) === $entry['size'] && hash_equals($entry['sha256'], (string) hash_file('sha256', $file));
}


/* ---------- Requests from the screen ---------- */

function wgi_post()
{
    $type = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) $_SERVER['CONTENT_TYPE']) : '';
    $marked = isset($_SERVER['HTTP_X_WGE_REQUEST']) && $_SERVER['HTTP_X_WGE_REQUEST'] === '1';
    $origin = isset($_SERVER['HTTP_ORIGIN']) ? strtolower((string) $_SERVER['HTTP_ORIGIN']) : null;
    $fetchSite = isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? (string) $_SERVER['HTTP_SEC_FETCH_SITE'] : null;
    $host = wgi_host();
    // Only this page's own script asks (standalone.md §4.8): never another site's form or page.
    if ($host === '' || !$marked || strpos($type, 'application/json') !== 0
        || ($origin !== null && preg_replace('#^https?://#', '', $origin) !== $host)
        || ($fetchSite !== null && $fetchSite !== 'same-origin')) {
        wgi_refuse(403, 'request', wgi_t('request.elsewhere'));
        return;
    }
    $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    $raw = $length > WGE_MAX_BODY ? false : file_get_contents('php://input', false, null, 0, WGE_MAX_BODY + 1);
    if (!is_string($raw) || strlen($raw) > WGE_MAX_BODY) {
        wgi_refuse(413, 'too-large', wgi_t('request.large'));
        return;
    }
    $in = json_decode($raw, true);
    if (!is_array($in) || !isset($in['do']) || !is_string($in['do'])) {
        wgi_refuse(400, 'bad-request', wgi_t('request.bad'));
        return;
    }
    $token = wgi_token();
    if ($in['do'] === 'state') {
        // The page's first state as it opens: a cookie of the installer's own, unless the one sent proves
        // this file already. One someone else put there (a script of the same origin, with a value it
        // knows) is never taken for the browser's (§5). Not in the page's GET: a cache in front that
        // kept the page would hand one cookie to many.
        // The name to rename this file to is in this answer only: it is made from a cookie the installer
        // gave (or one that proves the file already). A later state may carry a cookie a script of the
        // same origin put in place of that one (it cannot read or overwrite an HttpOnly cookie, but it
        // can crowd it out of the browser's jar), and a name made from that is never shown.
        $fresh = !empty($in['fresh']);
        if ($fresh && !wgi_proven($token)) {
            $token = wgi_new_token();
        }
        wgi_answer(200, wgi_state_answer($token, $fresh));
        return;
    }
    if (!wgi_proven($token)) {
        wgi_refuse(403, 'not-proven', wgi_t('request.not-proven'));
        return;
    }
    // The server's check (§16): only once the FTP check is passed (it reaches out, and says what this
    // PHP has). Nothing written, no lock taken, nothing of the request's body used.
    if ($in['do'] === 'diagnose') {
        wgi_answer(200, array('ok' => true, 'notices' => wgi_diagnosis()));
        return;
    }
    $actions = array('site' => 'wgi_do_site', 'checked' => 'wgi_do_checked', 'extract' => 'wgi_do_extract',
        'configure' => 'wgi_do_configure', 'activate' => 'wgi_do_activate', 'reset' => 'wgi_do_reset');
    if (!isset($actions[$in['do']])) {
        wgi_refuse(400, 'bad-request', wgi_t('request.bad'));
        return;
    }
    $kit = wgi_kit();
    if (is_string($kit)) {
        wgi_refuse(409, 'kit', wgi_kit_message($kit));
        return;
    }
    // One at a time: two tabs never write the same files together.
    $file = wgi_state_file();
    $lock = @fopen($file, 'c+');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        wgi_refuse(500, 'unwritable', wgi_t('request.unwritable'));
        return;
    }
    // While this request waited for the lock, another may have ended the setting up ("start again", the
    // switch): then the file this one holds is no longer the one at that name, or says it is over, and
    // what it read is old. Nothing is done on it.
    clearstatcache();
    $now = @stat($file);
    $held = fstat($lock);
    $state = wgi_read_state($lock);
    if ($now === false || $held === false || $now['ino'] !== $held['ino'] || $now['dev'] !== $held['dev'] || !empty($state['over']) || wgi_installed()) {
        // Ended, but still at its name: the request that ended it could not delete it. Deleted now if
        // it can be (the next request starts afresh); if not, the screen names the file to delete by FTP.
        $left = $now !== false && $held !== false && $now['ino'] === $held['ino'] && !empty($state['over']) && !@unlink($file);
        flock($lock, LOCK_UN);
        fclose($lock);
        $stateFile = basename($file);
        wgi_refuse(409, 'stale', $left
            ? wgi_t('request.stale-file', array('stateFile' => $stateFile))
            : wgi_t('request.stale'));
        return;
    }
    if ($in['do'] === 'configure') {
        // Measured before this request's own set_time_limit below, which would hide the server's limit.
        wgi_limits();
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(60);
    }
    $result = call_user_func($actions[$in['do']], $in, $kit, $state);
    ftruncate($lock, 0);
    rewind($lock);
    if ($result[2] === null) {
        // Over: said in the file, and the file taken away, before the lock is let go.
        fwrite($lock, WGE_STATE_HEAD . json_encode(array('over' => true)) . "\n");
        fflush($lock);
        @unlink($file);
    } else {
        fwrite($lock, WGE_STATE_HEAD . json_encode($result[2], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        fflush($lock);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    wgi_answer($result[0], $result[1]);
}

function wgi_read_state($handle)
{
    $text = stream_get_contents($handle, -1, 0);
    $end = is_string($text) ? strpos($text, "\n") : false;
    $state = $end === false ? null : json_decode(substr($text, $end + 1), true);
    return is_array($state) ? $state : array();
}

function wgi_state_answer($token, $withName)
{
    $proven = wgi_proven($token);
    $state = array();
    if ($proven && is_file(wgi_state_file())) {
        $text = (string) @file_get_contents(wgi_state_file());
        $end = strpos($text, "\n");
        $read = $end === false ? null : json_decode(substr($text, $end + 1), true);
        $state = is_array($read) ? $read : array();
    }
    $checks = wgi_checks($proven);
    $out = array('ok' => true, 'cookie' => $token !== '', 'proven' => $proven, 'checks' => $checks, 'blocking' => wgi_blocking($checks));
    if ($withName && $token !== '') {
        $out['name'] = wgi_expected_name($token);
    }
    if (!$proven) {
        return $out;
    }
    $choices = wgi_site_choices();
    $out['sites'] = array();
    foreach ($choices as $c) {
        $out['sites'][] = array('id' => $c['id'], 'label' => $c['label'], 'note' => $c['note']);
    }
    $out['siteDefault'] = wgi_default_site($choices);
    $out['siteInFolder'] = wgi_webroot() !== wgi_dir();
    $out['base'] = wgi_base();
    $out['mysql'] = array('ready' => WGE_MYSQL, 'driver' => wgi_mysql_driver());
    // Without SQLite (or too old), MySQL is the only choice (mysql.md §4.1, 1).
    $out['sqlite'] = wgi_sqlite() === 'ok';
    $out['progress'] = wgi_progress($state);
    return $out;
}

function wgi_progress($state)
{
    if (empty($state['home'])) {
        return array('stage' => 'site');
    }
    $p = array('siteUrl' => $state['siteUrl'], 'site' => wgi_label($state['siteDir']), 'inside' => $state['home']['inside'], 'database' => wgi_state_database($state));
    if (empty($state['checked'])) {
        $p['stage'] = 'check';
        $p['probes'] = wgi_probes($state);
    } elseif (empty($state['extracted'])) {
        $p['stage'] = 'extract';
    } elseif (empty($state['configured'])) {
        $p['stage'] = 'configure';
    } else {
        $p['stage'] = 'activate';
    }
    return $p;
}

// What the browser fetches (§6), from the installer's folder unless a full address.
function wgi_probes($state)
{
    $c = $state['check'];
    return array(
        'control' => $c['name'] . '/ok.txt', 'controlMark' => 'WGE-CHECK-' . $c['mark'],
        'editor' => $c['name'] . '/editor/probe', 'editorMark' => 'WGE-EDITOR-' . $c['mark'],
        'deny' => $c['name'] . '/deny/probe.txt',
        'site' => $c['name'] . '/site/index.html', 'siteMark' => 'WGE-SITE-' . $c['mark'],
        'siteScript' => $c['name'] . '/site/probe.php',
        'home' => $state['home']['inside'] ? basename($state['home']['dir']) . '/data/probe.txt' : null,
        'image' => $state['siteUrl'] . $c['gif'],
    );
}


/* ---------- The steps ---------- */

// The editor's address as the browser sees it: this host, this folder; https unless a local host.
function wgi_editor_url($value)
{
    if (!is_string($value) || strlen($value) > 300 || preg_match('#^(https?)://([^/?\#]+)(/[^?\#]*)$#D', $value, $m) !== 1) {
        return null;
    }
    $host = strtolower($m[2]);
    if ($host !== wgi_host() || $m[3] !== wgi_url_dir() . '/' || ($m[1] === 'http' && !wgi_local($host))) {
        return null;
    }
    return $m[1] . '://' . $host . $m[3];
}

// The site's address: http(s)://host[:port]/[folders/], plain names; http:// only for a local host.
// Never the editor's own address nor one under it: the editor answers everything there (its
// .htaccess sends every request to index.php), so the site would never be seen. An address, or
// why not: [reason, message], the message saying what is taken here.
function wgi_site_url($value, $editorUrl)
{
    $form = wgi_local(wgi_host())
        ? wgi_t('site.url.form-local')
        : wgi_t('site.url.form');
    if (!is_string($value) || strlen($value) > 300) {
        return array('site-url', $form);
    }
    $value = trim($value);
    if (preg_match('#^(https?)://([a-z0-9.-]+|\[[0-9a-f:.]+\])(:[0-9]{1,5})?(/(?:[A-Za-z0-9._~-]+/?)*)?$#iD', $value, $m) !== 1) {
        return array('site-url', $form);
    }
    $scheme = strtolower($m[1]);
    $host = strtolower($m[2]);
    if ($scheme === 'http' && !wgi_local($host)) {
        return array('site-url-http', wgi_t('site.url.http'));
    }
    $path = isset($m[4]) && $m[4] !== '' ? $m[4] : '/';
    if (substr($path, -1) !== '/') {
        $path .= '/';
    }
    foreach (explode('/', $path) as $name) {
        if ($name === '.' || $name === '..') {
            return array('site-url', $form);
        }
    }
    $url = $scheme . '://' . $host . (isset($m[3]) ? $m[3] : '') . $path;
    $editor = wgi_url_place($editorUrl);
    if (strncmp(wgi_url_place($url), $editor, strlen($editor)) === 0) {
        return array('site-url-editor', wgi_t('site.url.editor', array('editorUrl' => $editorUrl)));
    }
    return $url;
}

// Where an address points, whatever the scheme says: host, a port other than the scheme's own, path.
function wgi_url_place($url)
{
    if (preg_match('#^(https?)://([^/:]+|\[[^\]]+\])(?::([0-9]+))?(/.*)?$#iD', $url, $m) !== 1) {
        return $url;
    }
    $port = isset($m[3]) && $m[3] !== '' && $m[3] !== (strtolower($m[1]) === 'https' ? '443' : '80') ? ':' . $m[3] : '';
    return strtolower($m[2]) . $port . (isset($m[4]) && $m[4] !== '' ? $m[4] : '/');
}

// The site's folder, from the choices or from the base: a path, or why not.
function wgi_site_dir($pick)
{
    $dir = null;
    if (is_array($pick) && isset($pick['id']) && is_string($pick['id'])) {
        foreach (wgi_site_choices() as $c) {
            if (hash_equals($c['id'], $pick['id'])) {
                $dir = $c['path'];
            }
        }
        if ($dir === null) {
            return array('site-choice', wgi_t('site.gone'));
        }
    } elseif (is_array($pick) && isset($pick['path']) && is_string($pick['path'])) {
        $rel = rtrim($pick['path'], '/');
        $plain = strlen($rel) <= 200 && preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#D', $rel) === 1;
        foreach ($plain ? explode('/', $rel) : array() as $name) {
            $plain = $plain && $name !== '.' && $name !== '..';
        }
        if (!$plain) {
            return array('site-path', wgi_t('site.path'));
        }
        $joined = rtrim(wgi_base(), '/') . '/' . $rel;
        $real = realpath($joined);
        if ($real === false || !is_dir($real)) {
            return array('site-missing', wgi_t('site.missing'));
        }
        if ($real !== $joined) {
            return array('site-link', wgi_t('site.link'));
        }
        $dir = $real;
    } else {
        return array('site-choice', wgi_t('page.site.choose'));
    }
    if (wgi_inside($dir, wgi_dir())) {
        return array('site-editor', wgi_t('site.in-editor'));
    }
    if (wgi_state_home_of($dir)) {
        return array('site-editor', wgi_t('site.in-home'));
    }
    if (!is_writable($dir)) {
        return array('site-unwritable', wgi_t('site.unwritable'));
    }
    if (!wgi_ours($dir)) {
        return array('site-owner', wgi_t('site.owner'));
    }
    return $dir;
}

// Nothing the installer made for a setting up that stops here: its WebGenEngine folder (only with
// the mark), the folder of checks, the picture in the site's folder, an index.php not switched to.
function wgi_clean($state)
{
    if (isset($state['home']['dir']) && is_file($state['home']['dir'] . '/' . WGE_MARK_FILE)) {
        wgi_remove_tree($state['home']['dir']);
    }
    if (isset($state['check']['name']) && preg_match('/^wge-install-check-[0-9a-f]{16}$/D', $state['check']['name']) === 1) {
        wgi_remove_tree(wgi_dir() . '/' . $state['check']['name']);
        if (isset($state['siteDir'], $state['check']['gif'])) {
            @unlink($state['siteDir'] . '/' . $state['check']['gif']);
        }
    }
    if (!empty($state['configured']) && wgi_index_is_ours()) {
        @unlink(wgi_dir() . '/index.php');
    }
}

// What another browser's setting up left (another name of this file): only the one who passed the
// FTP check gets here, and the server's files are theirs.
function wgi_clean_others()
{
    $self = basename(wgi_state_file());
    foreach (scandir(wgi_dir()) ?: array() as $name) {
        if ($name === $self || preg_match('/^wge-install-[0-9a-f]{20}\.state\.php$/D', $name) !== 1) {
            continue;
        }
        $text = (string) @file_get_contents(wgi_dir() . '/' . $name);
        $end = strpos($text, "\n");
        $state = $end === false ? null : json_decode(substr($text, $end + 1), true);
        if (is_array($state)) {
            wgi_clean($state);
        }
        @unlink(wgi_dir() . '/' . $name);
    }
}

function wgi_fail($status, $reason, $message, $state)
{
    return array($status, array('ok' => false, 'reason' => $reason, 'message' => $message), $state);
}

// The site's address and folder; then WebGenEngine's folder, outside if it can be, guarded first,
// and the throwaway folder of checks for the browser (§6, §7).
function wgi_do_site($in, $kit, $state)
{
    if (wgi_blocking(wgi_checks(true))) {
        return wgi_fail(409, 'checks', wgi_t('step.checks'), $state);
    }
    $editorUrl = wgi_editor_url(isset($in['editorUrl']) ? $in['editorUrl'] : null);
    if ($editorUrl === null) {
        return wgi_fail(400, 'editor-url', wgi_t('step.https'), $state);
    }
    $siteUrl = wgi_site_url(isset($in['siteUrl']) ? $in['siteUrl'] : null, $editorUrl);
    if (is_array($siteUrl)) {
        return wgi_fail(400, $siteUrl[0], $siteUrl[1], $state);
    }
    $siteDir = wgi_site_dir(isset($in['site']) ? $in['site'] : null);
    if (is_array($siteDir)) {
        return wgi_fail(400, $siteDir[0], $siteDir[1], $state);
    }
    // The database (mysql.md §4.1): only the choice is kept; MySQL's settings come with "configure".
    $database = isset($in['database']) ? $in['database'] : 'sqlite';
    if ($database !== 'sqlite' && $database !== 'mysql') {
        return wgi_fail(400, 'bad-request', wgi_t('request.bad'), $state);
    }
    if ($database === 'mysql' && !WGE_MYSQL) {
        return wgi_fail(409, 'db-not-yet', wgi_db_not_yet(), $state);
    }
    // SQLite where this server has none (or too old): MySQL is the only choice (mysql.md §4.1, 1).
    if ($database === 'sqlite' && wgi_sqlite() !== 'ok') {
        return wgi_fail(409, 'db-no-sqlite', wgi_t('db.no-sqlite'), $state);
    }
    // A choice made again starts again from here.
    wgi_clean($state);
    wgi_clean_others();
    $home = wgi_make_home($siteDir, $kit);
    if ($home === null) {
        return wgi_fail(507, 'unwritable', wgi_t('step.home.failed'), array());
    }
    $state = array(
        'editorUrl' => $editorUrl,
        'siteUrl' => $siteUrl,
        'siteDir' => $siteDir,
        'database' => $database,
        'home' => $home,
        'check' => array('name' => 'wge-install-check-' . bin2hex(random_bytes(8)), 'mark' => bin2hex(random_bytes(8)), 'gif' => ''),
        'checked' => false,
        'extracted' => false,
        'configured' => false,
    );
    $state['check']['gif'] = $state['check']['name'] . '.gif';
    if (!wgi_make_checks($state, $kit)) {
        wgi_clean($state);
        return wgi_fail(507, 'unwritable', wgi_t('step.probes.failed'), array());
    }
    return array(200, array('ok' => true, 'progress' => wgi_progress($state)), $state);
}

// WebGenEngine's folder: outside the host's public folder and the site's if it can be made there,
// else in the editor's folder; its .htaccess that refuses every request comes before anything else.
function wgi_make_home($siteDir, $kit)
{
    $name = 'wge-' . bin2hex(random_bytes(8));
    $editor = wgi_dir();
    $webroot = wgi_webroot();
    $places = array();
    foreach (wgi_ancestors($editor, 3) as $i => $folder) {
        if (!wgi_inside($folder, $webroot) && !wgi_inside($folder, $siteDir) && !wgi_publicish($folder) && wgi_owner_known() && wgi_ours($folder)) {
            $places[] = array($folder, false, $i + 1);
        }
    }
    $places[] = array($editor, true, 0);
    foreach ($places as $place) {
        $dir = $place[0] . '/' . $name;
        if (!@mkdir($dir, wgi_private() ? 0700 : 0755)) {
            continue;
        }
        $data = $dir . '/data';
        if (wgi_write($dir, $dir . '/.htaccess', (string) wgi_kit_file($kit, 'home/.htaccess'), true)
            && wgi_write($dir, $dir . '/' . WGE_MARK_FILE, "WebGenEngine's installer is putting this folder in place; starting again deletes it.\n", true)
            && wgi_write($dir, $data . '/.htaccess', (string) wgi_kit_file($kit, 'home/data/.htaccess'), true)
            && wgi_write($dir, $data . '/probe.txt', "WebGenEngine: this file must not be readable from a browser\n", true)) {
            return array('dir' => $dir, 'inside' => $place[1], 'up' => $place[2]);
        }
        wgi_remove_tree($dir);
    }
    return null;
}

// The throwaway folder: each block as it will be written, tried from the browser before the real one.
function wgi_make_checks($state, $kit)
{
    $dir = wgi_dir() . '/' . $state['check']['name'];
    $mark = $state['check']['mark'];
    // A 1x1 GIF, for the browser to load from the site's address.
    $gif = (string) base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
    return @mkdir($dir, 0755)
        && wgi_write($dir, $dir . '/ok.txt', 'WGE-CHECK-' . $mark . "\n")
        && wgi_write($dir, $dir . '/editor/.htaccess', (string) wgi_kit_file($kit, 'public/.htaccess'))
        // The mark only in the answer, never as it is in the file: a file given out as it is shows no mark.
        && wgi_write($dir, $dir . '/editor/index.php', "<?php\nheader('Cache-Control: no-store, private');\nheader('Content-Type: text/plain; charset=utf-8');\necho 'WGE-EDITOR-' . '" . $mark . "';\n")
        && wgi_write($dir, $dir . '/deny/.htaccess', (string) wgi_kit_file($kit, 'home/.htaccess'))
        && wgi_write($dir, $dir . '/deny/probe.txt', 'WGE-DENY-' . $mark . "\n")
        && wgi_write($dir, $dir . '/site/.htaccess', $kit['siteBlock'])
        && wgi_write($dir, $dir . '/site/index.html', 'WGE-SITE-' . $mark . "\n")
        // A script in the site's folder: the block must keep it from running (requirements §3.3).
        && wgi_write($dir, $dir . '/site/probe.php', "<?php\necho 'WGE-SCRIPT-' . '" . $mark . "';\n")
        && wgi_write($state['siteDir'], $state['siteDir'] . '/' . $state['check']['gif'], $gif);
}

// What the browser saw (§6). It is believed: only the one who passed the FTP check reports.
function wgi_do_checked($in, $kit, $state)
{
    if (empty($state['home'])) {
        return wgi_fail(409, 'no-site', wgi_t('step.no-site'), $state);
    }
    if (!empty($state['checked'])) {
        return array(200, array('ok' => true, 'progress' => wgi_progress($state)), $state);
    }
    $saw = function ($key) use ($in) {
        return isset($in[$key]) && $in[$key] === true;
    };
    if (!$saw('control')) {
        return wgi_fail(409, 'control', wgi_t('step.saw.control'), $state);
    }
    if (!$saw('editor')) {
        return wgi_fail(409, 'editor', wgi_t('step.saw.editor'), $state);
    }
    if (!$saw('deny')) {
        return wgi_fail(409, 'deny', wgi_t('step.saw.deny'), $state);
    }
    if (!$saw('site')) {
        return wgi_fail(409, 'site-block', wgi_t('step.saw.site'), $state);
    }
    if (!$saw('siteScript')) {
        return wgi_fail(409, 'site-script', wgi_t('step.saw.script'), $state);
    }
    if ($state['home']['inside'] && !$saw('home')) {
        return wgi_fail(409, 'home', wgi_t('step.saw.home'), $state);
    }
    if (!$saw('image') && !$saw('siteAnyway')) {
        $siteUrl = $state['siteUrl'];
        return wgi_fail(409, 'site-image', wgi_t('step.saw.image', array('siteUrl' => $siteUrl)), $state);
    }
    wgi_remove_tree(wgi_dir() . '/' . $state['check']['name']);
    @unlink($state['siteDir'] . '/' . $state['check']['gif']);
    $state['checked'] = true;
    return array(200, array('ok' => true, 'progress' => wgi_progress($state)), $state);
}

function wgi_packages($kit)
{
    $out = array();
    foreach ($kit['files'] as $path => $entry) {
        if (strncmp($path, 'home/packages/', 14) === 0) {
            $out[substr($path, 14)] = $entry + array('path' => $path);
        }
    }
    return $out;
}

// The program, a few files a request, into packages.partial/; each file's bytes checked before they
// are written, all of them again at the end, then renamed to packages/ (§8).
function wgi_do_extract($in, $kit, $state)
{
    if (empty($state['checked'])) {
        return wgi_fail(409, 'not-checked', wgi_t('step.not-checked'), $state);
    }
    $home = $state['home']['dir'];
    $partial = $home . '/packages.partial';
    $final = $home . '/packages';
    $files = wgi_packages($kit);
    $total = count($files);
    if (!empty($state['extracted'])) {
        return array(200, array('ok' => true, 'done' => true, 'have' => $total, 'total' => $total), $state);
    }
    if (!wgi_home_ready($home)) {
        return wgi_fail(409, 'home-gone', wgi_t('step.home-gone'), $state);
    }
    // Renamed before the state said so (the request was stopped): kept if every file is right.
    if (is_dir($final)) {
        $right = true;
        foreach ($files as $rel => $entry) {
            $right = $right && wgi_same($final . '/' . $rel, $entry);
        }
        if ($right) {
            $state['extracted'] = true;
            return array(200, array('ok' => true, 'done' => true, 'have' => $total, 'total' => $total), $state);
        }
        wgi_remove_tree($final);
    }
    $deadline = microtime(true) + WGE_EXTRACT_SECONDS;
    $written = 0;
    $have = 0;
    foreach ($files as $rel => $entry) {
        $target = $partial . '/' . $rel;
        if (wgi_same($target, $entry)) {
            $have++;
            continue;
        }
        if ($written >= WGE_EXTRACT_FILES || microtime(true) > $deadline) {
            continue;
        }
        $content = wgi_kit_file($kit, $entry['path']);
        if ($content === null) {
            return wgi_fail(409, 'kit', wgi_kit_message('broken'), $state);
        }
        if (!wgi_write($home, $target, $content, true)) {
            return wgi_fail(507, 'write', wgi_t('step.write.space'), $state);
        }
        $written++;
        $have++;
    }
    if ($have < $total) {
        return array(200, array('ok' => true, 'done' => false, 'have' => $have, 'total' => $total), $state);
    }
    foreach ($files as $rel => $entry) {
        if (!wgi_same($partial . '/' . $rel, $entry)) {
            return array(200, array('ok' => true, 'done' => false, 'have' => $total - 1, 'total' => $total), $state);
        }
    }
    if (!@rename($partial, $final)) {
        return wgi_fail(507, 'write', wgi_t('step.move.failed'), $state);
    }
    $state['extracted'] = true;
    return array(200, array('ok' => true, 'done' => true, 'have' => $total, 'total' => $total), $state);
}

// settings.php with the three addresses and folders, the passphrase for the first admin, and the
// editor's index.php; the browser then fetches index.php before the switch (§9). Where MySQL's
// password comes in, PHP 8.2's traces leave it out (the attribute alone on its line: PHP 7.0 reads it
// as a comment).
function wgi_do_configure(
    #[\SensitiveParameter]
    $in,
    $kit,
    $state
) {
    if (empty($state['extracted'])) {
        return wgi_fail(409, 'not-extracted', wgi_t('step.not-extracted'), $state);
    }
    $home = $state['home']['dir'];
    if (!wgi_home_ready($home)) {
        return wgi_fail(409, 'home-gone', wgi_t('step.home-gone'), $state);
    }
    foreach (wgi_packages($kit) as $rel => $entry) {
        if (!wgi_same($home . '/packages/' . $rel, $entry)) {
            $state['extracted'] = false;
            return wgi_fail(409, 'changed', wgi_t('step.changed'), $state);
        }
    }
    // The editor's own rule for its address (standalone.md §8.5): no second one to drift apart.
    require_once $home . '/packages/server/Standalone.php';
    if (\WebGenEngine\Server\Standalone::editorAt($state['editorUrl']) === null) {
        return wgi_fail(409, 'editor-url', wgi_t('step.editor-url'), $state);
    }
    // The database (mysql.md §4.1): MySQL's settings come with this request, every time (they are
    // never in the state file), are checked on the server before anything is written, and go into
    // settings.php alone. One chosen and not sent is refused: never SQLite instead, unsaid.
    $database = null;
    if (wgi_state_database($state) === 'mysql') {
        $checked = wgi_database(isset($in['database']) ? $in['database'] : null, $home);
        if (isset($checked['reason'])) {
            return wgi_fail($checked['status'], $checked['reason'], $checked['message'], $state);
        }
        $database = $checked['settings'];
    } elseif (isset($in['database'])) {
        return wgi_fail(400, 'bad-request', wgi_t('request.bad'), $state);
    }
    $settings = wgi_settings((string) wgi_kit_file($kit, 'home/settings.php'), array('editorUrl' => $state['editorUrl'], 'siteUrl' => $state['siteUrl'], 'siteDir' => $state['siteDir']), $database);
    $index = wgi_index((string) wgi_kit_file($kit, 'public/index.php'), $kit['homeMark'], str_repeat('../', $state['home']['up']) . basename($home));
    if ($settings === null || $index === null) {
        return wgi_fail(409, 'kit', wgi_kit_message('broken'), $state);
    }
    if (is_file(wgi_dir() . '/index.php') && !wgi_index_is_ours()) {
        return wgi_fail(409, 'index', wgi_t('step.index'), $state);
    }
    // The rest of the kit as it is: in WebGenEngine's folder, and in the editor's (not the block).
    $rest = array();
    foreach ($kit['files'] as $path => $entry) {
        if (strncmp($path, 'home/packages/', 14) !== 0 && !in_array($path, array('home/.htaccess', 'home/data/.htaccess', 'home/settings.php', 'public/index.php', 'public/.htaccess'), true)) {
            $base = strncmp($path, 'home/', 5) === 0 ? $home : wgi_dir();
            $rest[$path] = array($base, $base . '/' . substr($path, strpos($path, '/') + 1));
        }
    }
    foreach ($rest as $path => $where) {
        $content = wgi_kit_file($kit, $path);
        $private = $where[0] === $home;
        if ($content === null || !wgi_folders_below($where[0], dirname($where[1]), $private && wgi_private()) || !wgi_write_whole($where[1], $content, $private)) {
            return wgi_fail(507, 'write', wgi_t('step.write'), $state);
        }
    }
    $passphrase = bin2hex(random_bytes(16));
    // With MySQL's password in it, settings.php is its owner's alone on every server (wgi_write_secret);
    // where 0600 could not be made, the screen says so (settingsOpen).
    $wroteSettings = $database === null ? wgi_write_whole($home . '/settings.php', $settings, true) : wgi_write_secret($home . '/settings.php', $settings);
    if (!$wroteSettings || !wgi_write_whole($home . '/data/first-admin.txt', $passphrase . "\n", true)
        || !wgi_write_whole(wgi_dir() . '/index.php', $index)) {
        return wgi_fail(507, 'write', wgi_t('step.write.settings'), $state);
    }
    // What the limits of time and memory allowed here (§16): kept for the rewrites' budget. Where it
    // cannot be written, nothing is missed: the budget keeps its fixed seconds.
    $limits = wgi_limits_record(wgi_limits());
    if ($limits !== null) {
        wgi_write_whole($home . '/data/' . WGE_LIMITS_FILE, $limits, true);
    }
    $state['configured'] = true;
    $state['settingsOpen'] = $database !== null && wgi_secret_open($home . '/settings.php');
    $answer = array('ok' => true, 'progress' => wgi_progress($state), 'preflight' => 'index.php');
    if ($database !== null) {
        $answer['settingsOpen'] = $state['settingsOpen'];
    }
    return array(200, $answer, $state);
}

// The kit's settings.php with these values in place of its three empty ones, each exactly once; and
// MySQL's settings, when given, in place of its "'database' => null," (exactly once too).
function wgi_settings(
    $template,
    $values,
    #[\SensitiveParameter]
    $database = null
) {
    foreach ($values as $key => $value) {
        $empty = "'" . $key . "' => '',";
        if ($template === '' || substr_count($template, $empty) !== 1) {
            return null;
        }
        $template = str_replace($empty, "'" . $key . "' => " . var_export($value, true) . ',', $template);
    }
    if ($database !== null) {
        $none = "'database' => null,";
        if (substr_count($template, $none) !== 1) {
            return null;
        }
        $lines = array();
        foreach ($database as $key => $value) {
            $lines[] = '        ' . var_export($key, true) . ' => ' . var_export($value, true) . ',';
        }
        $template = str_replace($none, "'database' => array(\n" . implode("\n", $lines) . "\n    ),", $template);
    }
    return $template;
}

// What the state says was chosen for the database: "mysql", or "sqlite" (a setting up begun before
// there was a choice too).
function wgi_state_database($state)
{
    return isset($state['database']) && $state['database'] === 'mysql' ? 'mysql' : 'sqlite';
}

// Whether this PHP can connect to MySQL or MariaDB.
function wgi_mysql_driver()
{
    return class_exists('PDO') && in_array('mysql', PDO::getAvailableDrivers(), true);
}

function wgi_db_not_yet()
{
    return wgi_t('db.not-yet');
}

function wgi_db_no($status, $reason, $message)
{
    return array('status' => $status, 'reason' => $reason, 'message' => $message);
}

// MySQL's settings from the screen (mysql.md §4.1), each field as the server's admin page shows it,
// then the server itself checked by WebGenEngine's own MysqlDb::installCheck (of the files just
// checked): ['settings' => …], or why not ['status', 'reason', 'message']. No message says the
// password; none is the server's own (it names the user and the host).
function wgi_database(
    #[\SensitiveParameter]
    $value,
    $home
) {
    if (!WGE_MYSQL) {
        return wgi_db_no(409, 'db-not-yet', wgi_db_not_yet());
    }
    if (!is_array($value)) {
        return wgi_db_no(400, 'db-missing', wgi_t('db.missing'));
    }
    // The port as a number or its digits: anything else (1e300, true, a list) is refused, never taken for the default.
    if (isset($value['port']) && !is_string($value['port']) && !is_int($value['port'])) {
        return wgi_db_no(400, 'db-port', wgi_t('db.port'));
    }
    $text = array();
    foreach (array('host', 'port', 'name', 'user', 'prefix') as $key) {
        $text[$key] = isset($value[$key]) && (is_string($value[$key]) || is_int($value[$key])) ? trim((string) $value[$key]) : '';
    }
    // The password as it was typed: spaces at its ends may be part of it.
    $password = isset($value['password']) && is_string($value['password']) ? $value['password'] : '';
    $host = $text['host'];
    if ($host === '') {
        return wgi_db_no(400, 'db-host', wgi_t('db.host'));
    }
    if (preg_match('/^[A-Za-z0-9._-]+:[0-9]+$/D', $host) === 1) {
        return wgi_db_no(400, 'db-host', wgi_t('db.host.port'));
    }
    if (strlen($host) > 255 || preg_match('/^[A-Za-z0-9._-]+$/D', $host) !== 1) {
        return wgi_db_no(400, 'db-host', wgi_t('db.host.bad'));
    }
    $port = $text['port'] === '' ? 3306 : (preg_match('/^[0-9]{1,5}$/D', $text['port']) === 1 ? (int) $text['port'] : 0);
    if ($port < 1 || $port > 65535) {
        return wgi_db_no(400, 'db-port', wgi_t('db.port'));
    }
    foreach (array('name', 'user') as $key) {
        if ($text[$key] === '') {
            return wgi_db_no(400, 'db-' . $key, $key === 'name' ? wgi_t('page.db.name.missing') : wgi_t('page.db.user.missing'));
        }
        // As the server's admin page shows them: no spaces, nothing that would end the connection's settings.
        if (strlen($text[$key]) > 80 || preg_match('/[\x00-\x20\x7f;`\'"\\\\]/', $text[$key]) === 1) {
            return wgi_db_no(400, 'db-' . $key, $key === 'name'
                ? wgi_t('db.name.bad')
                : wgi_t('db.user.bad'));
        }
    }
    if ($password === '') {
        return wgi_db_no(400, 'db-password', wgi_t('page.db.password.missing'));
    }
    $prefix = $text['prefix'] === '' ? 'wge_' : $text['prefix'];
    if (preg_match('/^[a-z][a-z0-9]{0,11}_$/D', $prefix) !== 1) {
        return wgi_db_no(400, 'db-prefix', wgi_t('db.prefix'));
    }
    // The stem of the throwaway prefixes an update's self-check makes its tables with (MysqlDb::THROWAWAY_STEM).
    if (strncmp($prefix, 'wgck', 4) === 0) {
        return wgi_db_no(400, 'db-prefix', wgi_t('db.prefix.stem'));
    }
    $settings = array('driver' => 'mysql', 'host' => $host, 'port' => $port, 'name' => $text['name'], 'user' => $text['user'], 'password' => $password, 'prefix' => $prefix);
    // Nothing thrown goes out as it is (a message of PDO's names the user and the host).
    if (!is_file($home . '/packages/server/MysqlDb.php')) {
        return wgi_db_no(409, 'kit', wgi_kit_message('broken'));
    }
    try {
        require_once $home . '/packages/server/MysqlDb.php';
        $result = \WebGenEngine\Server\MysqlDb::installCheck($settings);
    } catch (Throwable $e) {
        $result = array('ok' => false, 'reason' => 'connect');
    }
    if (is_array($result) && isset($result['ok']) && $result['ok'] === true) {
        return array('settings' => $settings);
    }
    return wgi_db_said(is_array($result) ? $result : array(), $prefix);
}

// What the check of the server found, in words of what happened and what to do (mysql.md §4.1).
function wgi_db_said($result, $prefix)
{
    $reason = isset($result['reason']) && is_string($result['reason']) ? $result['reason'] : 'connect';
    $code = isset($result['code']) && is_int($result['code']) && $result['code'] > 0 ? wgi_t('db.code', array('code' => $result['code'])) : '';
    $version = wgi_db_version(isset($result['version']) && is_string($result['version']) ? $result['version'] : '');
    $rights = array('drop' => 'DROP', 'create' => 'CREATE', 'references' => 'REFERENCES', 'alter' => 'ALTER', 'index' => 'INDEX', 'write' => 'INSERT', 'update' => 'UPDATE', 'delete' => 'DELETE');
    switch ($reason) {
        case 'no-driver':
            return wgi_db_no(409, 'db-no-driver', wgi_t('db.no-driver'));
        case 'settings':
            return wgi_db_no(400, 'db-settings', wgi_t('db.settings'));
        case 'auth':
            return wgi_db_no(409, 'db-auth', wgi_t('db.auth'));
        case 'no-database':
            return wgi_db_no(409, 'db-no-database', wgi_t('db.no-database'));
        case 'unreachable':
            return wgi_db_no(409, 'db-unreachable', wgi_t('db.unreachable', array('code' => $code)));
        case 'mysql5':
            return wgi_db_no(409, 'db-mysql5', wgi_t('db.mysql5', array('version' => $version)));
        case 'old':
            return wgi_db_no(409, 'db-old', wgi_t('db.old', array('version' => $version)));
        case 'collation':
            $collation = isset($result['collation']) && is_string($result['collation']) && preg_match('/^[a-z0-9_]{1,64}$/D', $result['collation']) === 1 ? $result['collation'] : 'collation';
            return wgi_db_no(409, 'db-collation', wgi_t('db.collation', array('collation' => $collation)));
        case 'innodb':
            return wgi_db_no(409, 'db-innodb', wgi_t('db.innodb'));
        case 'in-use':
            return wgi_db_no(409, 'db-in-use', wgi_t('db.in-use', array('prefix' => $prefix)));
        case 'privileges':
            $step = isset($result['step']) && is_string($result['step']) && isset($rights[$result['step']]) ? $rights[$result['step']] : 'ALL';
            return wgi_db_no(409, 'db-privileges', wgi_t('db.privileges', array('step' => $step)));
        case 'query':
            return wgi_db_no(409, 'db-query', wgi_t('db.query', array('code' => $code)));
        default:
            return wgi_db_no(409, 'db-connect', wgi_t('db.connect', array('code' => $code)));
    }
}

// A server's version as the screen says it: "MySQL 5.7", "MariaDB 10.4"; never the rest of what it says.
function wgi_db_version($said)
{
    if (preg_match('/([0-9]{1,3})\.([0-9]{1,3})/', $said, $m) !== 1) {
        return wgi_t('db.version.unknown');
    }
    return (stripos($said, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . (int) $m[1] . '.' . (int) $m[2];
}

// The kit's index.php with the way to WebGenEngine's folder in place of the mark, exactly once.
function wgi_index($template, $mark, $rel)
{
    $needle = "'/" . $mark . "'";
    return $template !== '' && substr_count($template, $needle) === 1 ? str_replace($needle, var_export('/' . $rel, true), $template) : null;
}

// The switch: the editor's block in this folder's .htaccess, then the installer goes (§9, §11).
function wgi_do_activate($in, $kit, $state)
{
    if (empty($state['configured'])) {
        return wgi_fail(409, 'not-configured', wgi_t('step.not-configured'), $state);
    }
    $seen = isset($in['preflight']) && is_int($in['preflight']) ? $in['preflight'] : 0;
    if ($seen < 200 || $seen >= 500) {
        @unlink(wgi_dir() . '/index.php');
        $state['configured'] = false;
        return wgi_fail(409, 'preflight', wgi_t('step.preflight', array('seen' => $seen)), $state);
    }
    $home = $state['home']['dir'];
    require_once $home . '/packages/server/Htaccess.php';
    if (\WebGenEngine\Server\Htaccess::write(wgi_dir(), (string) wgi_kit_file($kit, 'public/.htaccess')) === 'failed') {
        return wgi_fail(409, 'htaccess', wgi_t('step.htaccess'), $state);
    }
    @unlink($home . '/' . WGE_MARK_FILE);
    $passphrase = trim((string) @file_get_contents($home . '/data/first-admin.txt'));
    wgi_set_cookie('', true);
    // Other copies of the installer put here: they could do nothing now, and are not needed.
    foreach (scandir(wgi_dir()) ?: array() as $name) {
        $file = wgi_dir() . '/' . $name;
        if ($file !== __FILE__ && preg_match('/^wge-install(?:-[0-9a-f]{20})?\.php$/D', $name) === 1 && strpos((string) @file_get_contents($file, false, null, 0, 4096), "define('WGE_PAYLOAD_SHA256'") !== false) {
            @unlink($file);
        }
    }
    $deleted = @unlink(__FILE__);
    return array(200, array('ok' => true, 'done' => true, 'passphrase' => $passphrase, 'setup' => 'editor/setup.html', 'ping' => 'api/setup',
        'selfDeleted' => $deleted, 'inside' => $state['home']['inside'], 'settingsOpen' => !empty($state['settingsOpen'])), null);
}

function wgi_do_reset($in, $kit, $state)
{
    wgi_clean($state);
    return array(200, array('ok' => true), null);
}


/* ---------- The words, in Japanese and in English (admin-english.md §37) ---------- */

// The language of this request's answer: the header the page sends, else the cookie wge_lang (the
// editor's own, kept by the switch of the page), else the browser's; Japanese where nothing says one.
function wgi_lang()
{
    static $lang = null;
    if ($lang === null) {
        $lang = wgi_lang_of($_SERVER);
    }
    return $lang;
}

// The rule of Words::forServer(), copied here as this file runs alone; test-installer-words.php gives
// both the same requests. Only ever 'ja' or 'en', whatever was sent.
function wgi_lang_of($server)
{
    $langs = array('ja', 'en');
    $get = function ($name) use ($server) {
        return isset($server[$name]) && is_string($server[$name]) ? $server[$name] : '';
    };
    if (in_array($get('HTTP_X_WGE_LANG'), $langs, true)) {
        return $get('HTTP_X_WGE_LANG');
    }
    foreach (explode(';', $get('HTTP_COOKIE')) as $pair) {
        $pair = explode('=', trim($pair), 2);
        if ($pair[0] === 'wge_lang') {
            if (isset($pair[1]) && in_array($pair[1], $langs, true)) {
                return $pair[1];
            }
            break;
        }
    }
    $best = null;
    $named = false;
    foreach (explode(',', $get('HTTP_ACCEPT_LANGUAGE')) as $part) {
        $bits = explode(';', trim($part));
        $q = 1.0;
        foreach (array_slice($bits, 1) as $param) {
            if (preg_match('/^\s*q=([0-9.]+)\s*$/D', $param, $m) === 1) {
                $q = (float) $m[1];
            }
        }
        $base = explode('-', trim($bits[0]));
        $base = strtolower($base[0]);
        $named = $named || ($base !== '' && $base !== '*');
        if ($q > 0 && in_array($base, $langs, true) && ($best === null || $q > $best[0])) {
            $best = array($q, $base);
        }
    }
    return $best !== null ? $best[1] : ($named ? 'en' : 'ja');
}

// One sentence of the table in the language of this request, its {name}s filled with $values as text,
// once (a value's own braces are not read). $values['count'] picks between "one" and "other" where the
// sentence has both.
function wgi_t($key, $values = array())
{
    $table = wgi_table();
    $said = isset($table[$key]) ? $table[$key][wgi_lang() === 'en' ? 1 : 0] : $key;
    if (is_array($said)) {
        $said = $said[isset($values['count']) && (int) $values['count'] === 1 ? 'one' : 'other'];
    }
    return preg_replace_callback('/\{([A-Za-z][A-Za-z0-9]*)\}/', function ($m) use ($values) {
        return array_key_exists($m[1], $values) ? (string) $values[$m[1]] : $m[0];
    }, $said);
}

// Every sentence of the installer, in Japanese and in English: the only place in this file that has
// any. 'page.…' are the page's own (words() there); the others are PHP's (wgi_t). docs/design/wording.md
// and wording-en.md say how they are worded.
function wgi_table()
{
    static $table = null;
    if ($table === null) {
        $table = array(
            'plain.php.title' => array(
                'PHP のバージョンを切り替えてください',
                'Switch the PHP version'),
            'plain.php.now' => array(
                'このサーバーの PHP は {version} です。WebGenEngine には PHP 8.3 以上が必要です。',
                'This server runs PHP {version}. WebGenEngine needs PHP 8.3 or later.'),
            'plain.php.fix' => array(
                'サーバーの管理画面で、このドメインの PHP のバージョンを 8.3 以上に切り替えてから、このページを再読み込みしてください。',
                'In your hosting control panel, switch this domain’s PHP version to 8.3 or later, then reload this page.'),
            'plain.done.title' => array(
                'WebGenEngine は設置済みです',
                'WebGenEngine is already installed'),
            'plain.done' => array(
                'このフォルダには、すでに WebGenEngine が設置されています。インストーラーは何もしません。',
                'WebGenEngine is already installed in this folder. The installer does nothing.'),
            'plain.done.deleted' => array(
                'このインストーラーのファイルは削除しました。',
                'This installer file has been deleted.'),
            'plain.done.left' => array(
                'このインストーラーのファイルは不要です。FTP で削除してください。',
                'This installer file is no longer needed. Delete it by FTP.'),
            'request.method' => array(
                'このページは、ブラウザで開いて使います。',
                'Open this page in a browser to use it.'),
            'request.elsewhere' => array(
                'このページからの操作ではないため、受け付けませんでした。',
                'The request was refused because it did not come from this page.'),
            'request.large' => array(
                '送られた内容が大きすぎます。',
                'The data sent is too large.'),
            'request.bad' => array(
                '操作の形が正しくありません。',
                'The request is not valid.'),
            'request.not-proven' => array(
                'FTP でのファイル名の変更が確認できていないため、続けられません。画面の最初からやり直してください。',
                'The file name change by FTP has not been confirmed, so the installation cannot continue. Start again from the beginning.'),
            'request.unwritable' => array(
                'このフォルダにファイルを書き込めません。FTP でフォルダの権限（パーミッション）を確認してください。',
                'Files cannot be written to this folder. Check the folder’s permissions by FTP.'),
            'request.stale-file' => array(
                '前回の設置の状態を記録したファイル（{stateFile}）を削除できませんでした。FTP でこのファイルを削除してから、画面を再読み込みしてください。',
                'Could not delete the file that keeps the state of the previous installation ({stateFile}). Delete this file by FTP, then reload the page.'),
            'request.stale' => array(
                'ほかの画面での操作で、設置の状態が変わりました。画面を再読み込みしてください。',
                'The state of the installation was changed from another screen. Reload the page.'),
            'kit.empty' => array(
                'このファイルには WebGenEngine の本体が入っていません。配布されたインストーラー（tools/build-installer.php で作ったもの）を使ってください。',
                'This file does not contain WebGenEngine itself. Use the installer that was released (made by tools/build-installer.php).'),
            'kit.broken' => array(
                'インストーラーのファイルが壊れています（アップロードが途中で切れた可能性があります）。もう一度アップロードしてください。',
                'The installer file is damaged (the upload may have been cut off). Upload it again.'),
            'check.sqlite' => array(
                'データベース（SQLite）',
                'Database (SQLite)'),
            'check.sqlite.old-mysql' => array(
                'SQLite のバージョンが古いため、MySQL・MariaDB を使います',
                'SQLite is too old, so MySQL or MariaDB will be used'),
            'check.sqlite.none-mysql' => array(
                'SQLite が使えないため、MySQL・MariaDB を使います',
                'SQLite is not available, so MySQL or MariaDB will be used'),
            'check.sqlite.mysql-fix' => array(
                '設置の途中で、サーバーの管理画面でデータベースを作成してください（手順はその段で案内します）。',
                'During the installation, create a database in your hosting control panel (that step explains how).'),
            'check.sqlite.old' => array(
                'データベース（SQLite）のバージョンが古すぎます',
                'The database (SQLite) is too old'),
            'check.sqlite.old-fix' => array(
                'SQLite {min} 以上が必要です。サーバー会社に確認してください。',
                'SQLite {min} or later is required. Contact your hosting provider.'),
            'check.sqlite.none' => array(
                'データベース（SQLite）が使えません',
                'The database (SQLite) is not available'),
            'check.sqlite.either' => array(
                'SQLite か、MySQL・MariaDB に接続する機能（pdo_mysql）のどちらかが必要です。サーバーの管理画面で PHP のバージョンを切り替えると使える場合があります。',
                'Either SQLite or support for connecting to MySQL or MariaDB (pdo_mysql) is required. Switching the PHP version in your hosting control panel may make one available.'),
            'check.sqlite.only' => array(
                'いまの WebGenEngine は SQLite が必要です。サーバーの管理画面で PHP のバージョンを切り替えると使える場合があります。',
                'This version of WebGenEngine needs SQLite. Switching the PHP version in your hosting control panel may make it available.'),
            'check.mbstring' => array(
                '日本語の処理（mbstring）',
                'Japanese text support (mbstring)'),
            'check.mbstring.none' => array(
                '日本語の処理に必要な機能（mbstring）がありません',
                'The feature needed for Japanese text (mbstring) is missing'),
            'check.mbstring.fix' => array(
                'サーバーの管理画面で PHP の拡張機能を確認するか、サーバー会社に確認してください。',
                'Check the PHP extensions in your hosting control panel or contact your hosting provider.'),
            'check.zlib' => array(
                'ファイルの展開（zlib）',
                'Unpacking files (zlib)'),
            'check.zlib.none' => array(
                'ファイルを展開する機能（zlib）がありません',
                'The feature that unpacks files (zlib) is missing'),
            'check.zlib.fix' => array(
                'このサーバーではインストーラーを使えません。下の「代わりの方法」で設置してください。',
                'The installer cannot be used on this server. Install in “Another way” below.'),
            'check.functions' => array(
                'ファイルを操作する機能が無効にされています',
                'Functions for working with files are disabled'),
            'check.functions.fix' => array(
                'サーバー会社に確認してください（{names}）。',
                'Contact your hosting provider ({names}).'),
            'check.kit.empty' => array(
                'インストーラーに本体が入っていません',
                'The installer does not contain WebGenEngine itself'),
            'check.kit.broken' => array(
                'インストーラーのファイルが壊れています',
                'The installer file is damaged'),
            'check.kit' => array(
                'インストーラーのファイル（{count} 個の照合）',
                array('one' => 'Installer file ({count} file verified)', 'other' => 'Installer file ({count} files verified)')),
            'check.writable.no' => array(
                'このフォルダにファイルを書き込めません',
                'Files cannot be written to this folder'),
            'check.writable.fix' => array(
                'FTP でこのフォルダの権限（パーミッション）を 755 にするか、サーバー会社に確認してください。',
                'Set this folder’s permissions to 755 by FTP, or contact your hosting provider.'),
            'check.writable' => array(
                'このフォルダへの書き込み',
                'Writing to this folder'),
            'check.index' => array(
                'このフォルダには、すでに index.php があります',
                'This folder already has an index.php'),
            'check.index.fix' => array(
                'ほかのソフトが入っているフォルダには設置できません。サブドメインの公開フォルダか、新しく作った空のフォルダ（例: cms）にインストーラーを置き直してください。',
                'WebGenEngine cannot be installed in a folder that has other software. Move the installer to a subdomain’s public folder or a new empty folder (example: cms).'),
            'check.others' => array(
                'このフォルダには、ほかのファイルがあります（{count} 件）',
                array('one' => 'This folder has other files ({count} item)', 'other' => 'This folder has other files ({count} items)')),
            'check.others.more' => array(
                'このフォルダには、ほかのファイルがあります（{count} 件：{names} ほか）',
                'This folder has other files ({count} items: {names}, and more)'),
            'check.others.named' => array(
                'このフォルダには、ほかのファイルがあります（{count} 件：{names}）',
                array('one' => 'This folder has other files ({count} item: {names})', 'other' => 'This folder has other files ({count} items: {names})')),
            'check.others.fix' => array(
                '編集画面はフォルダ全体を使うため、ほかのソフトやページは動かなくなります。サブドメインの公開フォルダか、新しく作った空のフォルダ（例: cms）にインストーラーを置き直してください。',
                'The admin interface uses the whole folder, so other software and pages in it would stop working. Move the installer to a subdomain’s public folder or a new empty folder (example: cms).'),
            'check.space' => array(
                'サーバーの空き容量が少ない可能性があります',
                'The server may be low on free space'),
            'check.space.fix' => array(
                'WebGenEngine の本体だけで約 2MB、サイトの写真などでさらに使います。サーバーの管理画面で容量を確認してください。',
                'WebGenEngine itself uses about 2 MB, and the site’s photos and other files use more. Check the free space in your hosting control panel.'),
            'check.owner' => array(
                'フォルダの持ち主を確かめられません',
                'Folder owners cannot be checked'),
            'check.owner.fix' => array(
                'このサーバーでは、ファイルの持ち主を調べる機能（fileowner）が無効です。安全のため、WebGenEngine のフォルダは編集画面のフォルダの中に置き、ブラウザから読み取れないことを確かめます。公開サイトのフォルダは、自分のアカウントのものを選んでください。',
                'The function that tells who owns a file (fileowner) is disabled on this server. To be safe, WebGenEngine’s folder will be placed inside the admin interface’s folder, and the installer checks that browsers cannot read it. For the published site’s folder, choose one that belongs to your own account.'),
            'notice.wxr' => array(
                'WordPress からのインポートが使えません',
                'Importing from WordPress is not available'),
            'notice.wxr.fix' => array(
                'このサーバーの PHP には、WordPress のエクスポートファイルを読む機能がありません。WordPress から移行する場合は、サーバーの管理画面で PHP の拡張機能を確認するか、サーバー会社に相談してください（詳細: PHP の拡張 {names}）。',
                'This server’s PHP cannot read WordPress export files. If you plan to move from WordPress, check the PHP extensions in your hosting control panel or contact your hosting provider (details: PHP extension {names}).'),
            'notice.openssl' => array(
                'パスキーや外部のアカウントでのログインが使えません',
                'Passkeys and signing in with external accounts are not available'),
            'notice.openssl.fix' => array(
                'このサーバーの PHP には、暗号化の機能がありません。パスキー、外部のアカウントでのログイン、外部のメールサーバー（SMTP）を経由した送信が使えません。使う場合は、サーバーの管理画面で PHP の拡張機能を確認するか、サーバー会社に相談してください（詳細: PHP の拡張 openssl）。',
                'This server’s PHP has no encryption support. Passkeys, signing in with external accounts, and sending through an external mail server (SMTP) are not available. If you need them, check the PHP extensions in your hosting control panel or contact your hosting provider (details: PHP extension openssl).'),
            'notice.memory' => array(
                'PHP のメモリの上限が小さめです',
                'PHP’s memory limit is low'),
            'notice.memory.fix' => array(
                'WordPress からのインポートなど、大きなデータを扱う処理が途中で止まることがあります。サーバーの管理画面で変更できる場合は、128M 以上にしてください（設定名: memory_limit、現在の値: {now}）。',
                'Tasks that handle a lot of data, such as importing from WordPress, may stop partway. If your hosting control panel lets you change it, set it to 128M or more (setting: memory_limit, current value: {now}).'),
            'notice.time' => array(
                'PHP の処理時間の上限が短めです',
                'PHP’s execution time limit is short'),
            'notice.time.fix' => array(
                '大きなインポートなど、時間のかかる処理が途中で止まることがあります。サーバーの管理画面で変更できる場合は、30 秒以上にしてください（設定名: max_execution_time、現在の値: {now}）。',
                'Tasks that take time, such as large imports, may stop partway. If your hosting control panel lets you change it, set it to 30 seconds or more (setting: max_execution_time, current value: {now}).'),
            'notice.extend' => array(
                '処理時間の上限を延ばせません',
                'The execution time limit cannot be extended'),
            'notice.extend.fix' => array(
                '大きなバックアップのダウンロードや大きなインポートが、途中で止まることがあります。止まる場合は、サーバー会社に相談してください（詳細: set_time_limit）。',
                'Downloading large backups and large imports may stop partway. If they do, contact your hosting provider (details: set_time_limit).'),
            'notice.streams' => array(
                'PHP のストリーム: {why}',
                'PHP streams: {why}'),
            'notice.outbound' => array(
                '外部のサーバーに接続できませんでした',
                'Could not connect to an external server'),
            'notice.outbound.fix' => array(
                '自動更新が使えない可能性があります。その場合、新しい版は、リリースの 2 つのファイルをデータのフォルダに FTP で置いて更新します（詳細: wge-update.json と wge-update-<版>.zip を data/updates/inbox/ に置く）。自動更新を使う場合は、外部への接続が許されているかをサーバー会社に確認してください（詳細: {outbound}）。',
                'Automatic updates may not be available. If so, update to a new version by placing the release’s two files in the data folder by FTP (details: place wge-update.json and wge-update-<version>.zip in data/updates/inbox/). To use automatic updates, ask your hosting provider whether outbound connections are allowed (details: {outbound}).'),
            'notice.other' => array(
                'サーバーの診断で注意が見つかりました',
                'The server check gave a warning'),
            'notice.other.fix' => array(
                '設置は続けられます。気になる場合は、サーバー会社に相談してください（詳細: {said}）。',
                'You can continue the installation. If this concerns you, contact your hosting provider (details: {said}).'),
            'notice.join' => array(
                '・',
                ', '),
            'notice.row' => array(
                '{group}・{item}: {value}',
                '{group} · {item}: {value}'),
            'site.base' => array(
                '（基準のフォルダ）',
                '(Base folder)'),
            'site.top' => array(
                'このアドレスのトップのフォルダ',
                'top folder of this URL'),
            'site.above' => array(
                '編集画面のフォルダの 1 つ上',
                'one level above the admin interface’s folder'),
            'site.url.form-local' => array(
                '公開サイトのアドレスは「https://」で始まる形で入力してください（例: https://example.com/）。このパソコンの中で試すときは「http://localhost」なども使えます。',
                'Enter the published site’s URL starting with “https://” (example: https://example.com/). When trying WebGenEngine on this computer, you can also use “http://localhost” and similar.'),
            'site.url.form' => array(
                '公開サイトのアドレスは「https://」で始まる形で入力してください（例: https://example.com/）。',
                'Enter the published site’s URL starting with “https://” (example: https://example.com/).'),
            'site.url.http' => array(
                '公開サイトのアドレスに「http://」は使えません。「https://」で始まるアドレスを入力してください（サーバーの管理画面で、そのドメインの SSL を有効にします）。',
                '“http://” cannot be used for the published site’s URL. Enter a URL that starts with “https://” (enable SSL for that domain in your hosting control panel).'),
            'site.url.editor' => array(
                '公開サイトのアドレスに、編集画面のアドレス（{editorUrl}）やその下は使えません。そこは編集画面が使うため、公開サイトが表示されません。公開サイトのアドレス（例: https://example.com/）を入力してください。',
                'The admin interface’s URL ({editorUrl}) and URLs under it cannot be used for the published site. The admin interface uses them, so the published site would not be shown. Enter the published site’s URL (example: https://example.com/).'),
            'site.gone' => array(
                '選んだフォルダが見つかりません。画面を再読み込みして、選び直してください。',
                'The folder you chose was not found. Reload the page and choose again.'),
            'site.path' => array(
                'フォルダは、基準のフォルダからの場所を、英数字と「.」「_」「-」の名前を「/」でつないで入力してください（「..」や「/」で始まる場所は使えません）。',
                'Enter the folder’s location from the base folder, using names made of letters, digits, “.”, “_” and “-”, joined with “/” (“..” and locations starting with “/” cannot be used).'),
            'site.missing' => array(
                'そのフォルダが見つかりません。',
                'That folder was not found.'),
            'site.link' => array(
                'そのフォルダは、別の場所へのリンクを通っています。実際のフォルダの場所を入力してください。',
                'That folder’s path goes through a link to another location. Enter the actual folder’s location.'),
            'site.in-editor' => array(
                '公開サイトのフォルダに、編集画面のフォルダ（このフォルダ）やその中は使えません。',
                'The admin interface’s folder (this folder) and folders inside it cannot be used for the published site.'),
            'site.in-home' => array(
                '公開サイトのフォルダに、WebGenEngine のフォルダは使えません。',
                'WebGenEngine’s folder cannot be used for the published site.'),
            'site.unwritable' => array(
                'そのフォルダには書き込めません。FTP でフォルダの権限（パーミッション）を確認してください。',
                'Files cannot be written to that folder. Check the folder’s permissions by FTP.'),
            'site.owner' => array(
                'そのフォルダは、このインストーラーを置いたアカウントのものではありません。自分のアカウントの公開フォルダを選んでください。',
                'That folder does not belong to the account that placed this installer. Choose a public folder of your own account.'),
            'step.checks' => array(
                'このサーバーには、まだ足りないものがあります。画面を再読み込みして、確認の結果を見てください。',
                'This server is still missing something. Reload the page and see the results of the check.'),
            'step.https' => array(
                'このページは https:// で始まるアドレスで開いてください（サーバーの管理画面で SSL を有効にします）。',
                'Open this page at a URL that starts with https:// (enable SSL in your hosting control panel).'),
            'step.home.failed' => array(
                'WebGenEngine のフォルダを作れませんでした。容量が足りないか、書き込みが許されていない可能性があります。',
                'Could not create WebGenEngine’s folder. There may not be enough space, or writing may not be allowed.'),
            'step.probes.failed' => array(
                '確認用のファイルを書き込めませんでした。容量が足りないか、書き込みが許されていない可能性があります。',
                'Could not write the files used for checking. There may not be enough space, or writing may not be allowed.'),
            'step.no-site' => array(
                '公開サイトの場所から選び直してください。',
                'Start again from choosing the published site’s location.'),
            'step.saw.control' => array(
                'インストーラーと同じフォルダに置いた確認用のファイルを、ブラウザから表示できませんでした。このアドレスが、インストーラーを置いたフォルダを表示していない可能性があります。サーバーの管理画面で、ドメインと公開フォルダの対応を確認してください。',
                'The browser could not show a test file placed in the same folder as the installer. This URL may not point to the folder that has the installer. In your hosting control panel, check which public folder the domain uses.'),
            'step.saw.editor' => array(
                'このサーバーでは、編集画面に必要な .htaccess の設定（URL の書き換え）が使えないか、エラーになりました。サーバー会社に、.htaccess で mod_rewrite が使えるか確認してください。',
                'The .htaccess settings the admin interface needs (URL rewriting) are not available on this server or cause an error. Ask your hosting provider whether mod_rewrite can be used in .htaccess.'),
            'step.saw.deny' => array(
                '.htaccess でファイルを読み取れないようにする設定が効きませんでした。このサーバーでは、WebGenEngine のデータを安全に置けません。サーバー会社に、.htaccess が使えるか確認してください。',
                'The .htaccess setting that keeps files from being read had no effect. WebGenEngine’s data cannot be stored safely on this server. Ask your hosting provider whether .htaccess can be used.'),
            'step.saw.site' => array(
                '公開サイト用の .htaccess の設定がエラーになりました。サーバー会社に、.htaccess で Options・FilesMatch・Header が使えるか確認してください。',
                'The .htaccess settings for the published site caused an error. Ask your hosting provider whether Options, FilesMatch and Header can be used in .htaccess.'),
            'step.saw.script' => array(
                '公開サイト用の .htaccess で、PHP などのスクリプトを止める設定が効きませんでした。このサーバーでは、公開サイトのフォルダに置かれたスクリプトが動いてしまいます。サーバー会社に、.htaccess で FilesMatch と Require が使えるか確認してください。',
                'The .htaccess setting that stops PHP and other scripts on the published site had no effect. Scripts placed in the published site’s folder would run on this server. Ask your hosting provider whether FilesMatch and Require can be used in .htaccess.'),
            'step.saw.home' => array(
                '公開フォルダの中に置いた WebGenEngine のフォルダが、ブラウザから読み取れる状態です。このサーバーでは、WebGenEngine のデータを安全に置けません。',
                'Browsers can read WebGenEngine’s folder, which is inside the public folder. WebGenEngine’s data cannot be stored safely on this server.'),
            'step.saw.image' => array(
                '公開サイトのアドレス（{siteUrl}）で、選んだフォルダのファイルを表示できませんでした。アドレスかフォルダが違う可能性があります。新しいドメインで、まだ表示の準備ができていない場合は、このまま進めます。',
                'A file in the folder you chose could not be shown at the published site’s URL ({siteUrl}). The URL or the folder may be wrong. If this is a new domain that is not ready to be shown yet, you can continue.'),
            'step.not-checked' => array(
                'サーバーの確認が終わっていません。',
                'The server check has not finished.'),
            'step.home-gone' => array(
                'WebGenEngine のフォルダが見つかりません（ほかの画面で「最初からやり直す」を押した可能性があります）。「最初からやり直す」で始め直してください。',
                'WebGenEngine’s folder was not found (“Start over” may have been clicked on another screen). Click “Start over” to begin again.'),
            'step.write.space' => array(
                'ファイルを書き込めませんでした。容量が足りないか、書き込みが許されていない可能性があります。容量を空けてから「続きから試す」を押してください。',
                'Could not write a file. There may not be enough space, or writing may not be allowed. Free up some space, then click “Resume”.'),
            'step.move.failed' => array(
                '展開したファイルを所定の場所に移せませんでした。「続きから試す」を押してください。',
                'Could not move the unpacked files into place. Click “Resume”.'),
            'step.not-extracted' => array(
                'ファイルの展開が終わっていません。',
                'Unpacking the files has not finished.'),
            'step.changed' => array(
                '展開したファイルが変わっています。もう一度展開します。',
                'The unpacked files have changed. They will be unpacked again.'),
            'step.editor-url' => array(
                '編集画面のアドレスが WebGenEngine の決まりに合いません（https:// で始まるアドレスで開いてください。最後が「e/名前」のフォルダには置けません）。',
                'The admin interface’s URL does not meet WebGenEngine’s rules (open it at a URL that starts with https://; it cannot be placed in a folder whose path ends with “e/name”).'),
            'step.index' => array(
                'このフォルダに、ほかの index.php が置かれました。取り除いてから、もう一度試してください。',
                'Another index.php was placed in this folder. Remove it, then try again.'),
            'step.write' => array(
                'ファイルを書き込めませんでした。「続きから試す」を押してください。',
                'Could not write a file. Click “Resume”.'),
            'step.write.settings' => array(
                '設定のファイルを書き込めませんでした。「続きから試す」を押してください。',
                'Could not write the settings files. Click “Resume”.'),
            'step.not-configured' => array(
                '設定の書き込みが終わっていません。',
                'Writing the settings has not finished.'),
            'step.preflight' => array(
                '編集画面の入口が正しく動くことを確認できませんでした（サーバーの応答: {seen}）。もう一度試しても同じ場合は、最初からやり直してください。',
                'Could not confirm that the entry to the admin interface works (server response: {seen}). If trying again gives the same result, start over.'),
            'step.htaccess' => array(
                'このフォルダの .htaccess に書き込めませんでした。FTP で .htaccess の権限を確認してから、もう一度試してください。',
                'Could not write to this folder’s .htaccess. Check the permissions of .htaccess by FTP, then try again.'),
            'db.no-sqlite' => array(
                'このサーバーでは SQLite が使えません。データベースに MySQL・MariaDB を選んでください。',
                'SQLite is not available on this server. Choose MySQL or MariaDB as the database.'),
            'db.not-yet' => array(
                'このバージョンの WebGenEngine では、MySQL・MariaDB はまだ使えません。データベースは SQLite を選んでください。',
                'This version of WebGenEngine does not support MySQL or MariaDB yet. Choose SQLite as the database.'),
            'db.missing' => array(
                'データベースの情報を入力してください。',
                'Enter the database information.'),
            'db.port' => array(
                'ポートは 1〜65535 の数字で入力してください（通常は 3306 のままで構いません）。',
                'Enter the port as a number from 1 to 65535 (usually 3306 is fine).'),
            'db.host' => array(
                'ホスト名を入力してください（サーバーの管理画面に表示されるホスト名です。例: localhost）。',
                'Enter the host name (the one shown in your hosting control panel; example: localhost).'),
            'db.host.port' => array(
                'ホスト名にはポート番号を付けずに入力し、ポートは「詳細な設定」の「ポート」に入力してください。',
                'Enter the host name without a port number, and enter the port in “Port” under “Advanced settings”.'),
            'db.host.bad' => array(
                'ホスト名に使えない文字が含まれています。サーバーの管理画面に表示されるホスト名を、そのまま入力してください。',
                'The host name contains characters that cannot be used. Enter the host name exactly as shown in your hosting control panel.'),
            'db.name.bad' => array(
                'データベース名に使えない文字が含まれています。サーバーの管理画面に表示されるデータベース名を、そのまま入力してください。',
                'The database name contains characters that cannot be used. Enter the database name exactly as shown in your hosting control panel.'),
            'db.user.bad' => array(
                'ユーザー名に使えない文字が含まれています。サーバーの管理画面に表示されるユーザー名を、そのまま入力してください。',
                'The username contains characters that cannot be used. Enter the username exactly as shown in your hosting control panel.'),
            'db.prefix' => array(
                'テーブル接頭辞は、英小文字で始まる英小文字と数字（12 文字まで）のあとに「_」を付けて入力してください（例: wge_）。',
                'Enter a table prefix made of lowercase letters and digits (up to 12, starting with a letter) followed by “_” (example: wge_).'),
            'db.prefix.stem' => array(
                'テーブル接頭辞は「wgck」で始まらないものにしてください（WebGenEngine の更新の確認が使う名前です）。',
                'The table prefix cannot start with “wgck” (WebGenEngine’s update check uses that name).'),
            'db.no-driver' => array(
                'このサーバーの PHP には、MySQL に接続する機能（pdo_mysql）がありません。「最初からやり直す」で、データベースに SQLite を選んでください。',
                'This server’s PHP cannot connect to MySQL (pdo_mysql is missing). Click “Start over” and choose SQLite as the database.'),
            'db.settings' => array(
                'データベースの情報の形が正しくありません。入力を確認してください。',
                'The database information is not valid. Check what you entered.'),
            'db.auth' => array(
                'ユーザー名かパスワードが違うか、このユーザーにはそのデータベースを使う権限がありません。サーバーの管理画面で確認してください。',
                'The username or password is wrong, or this user is not allowed to use that database. Check them in your hosting control panel.'),
            'db.no-database' => array(
                'そのデータベース名のデータベースが見つかりません。サーバーの管理画面に表示されるデータベース名を確認してください。',
                'No database with that name was found. Check the database name shown in your hosting control panel.'),
            'db.unreachable' => array(
                'データベースのサーバーに接続できませんでした。ホスト名とポートが、サーバーの管理画面に表示されるものと同じか確認してください{code}。',
                'Could not connect to the database server. Check that the host name and port match those shown in your hosting control panel{code}.'),
            'db.mysql5' => array(
                'このデータベースのバージョン（{version}）は使えません。サーバーの管理画面で MySQL 8 のデータベースを作成してください（ConoHa WING では、データベースのマイグレーションで移行できます）。',
                'This database version ({version}) cannot be used. Create a MySQL 8 database in your hosting control panel (on ConoHa WING, you can move to it with database migration).'),
            'db.old' => array(
                'このデータベースのバージョン（{version}）は使えません。MySQL 8.0.17 以上か MariaDB 10.5 以上のデータベースを使ってください。',
                'This database version ({version}) cannot be used. Use a database of MySQL 8.0.17 or later, or MariaDB 10.5 or later.'),
            'db.collation' => array(
                'このデータベースでは、WebGenEngine が使う照合順序が使えません。サーバー会社に確認してください（詳細: {collation}）。',
                'The collation WebGenEngine uses is not available in this database. Contact your hosting provider (details: {collation}).'),
            'db.innodb' => array(
                'このデータベースでは、WebGenEngine が使うストレージエンジン（InnoDB）が使えません。サーバー会社に確認してください。',
                'The storage engine WebGenEngine uses (InnoDB) is not available in this database. Contact your hosting provider.'),
            'db.in-use' => array(
                'このデータベースには、テーブル接頭辞「{prefix}」で、すでに WebGenEngine のデータがあります。「詳細な設定」で別のテーブル接頭辞（例: wge2_）を入力するか、別のデータベースを使ってください。',
                'This database already has WebGenEngine data with the table prefix “{prefix}”. Enter another table prefix (example: wge2_) under “Advanced settings”, or use another database.'),
            'db.privileges' => array(
                'このユーザーには、テーブルの作成・変更・削除などの権限が足りません。サーバーの管理画面で、このユーザーにデータベースのすべての権限を付与してください（詳細: {step}）。',
                'This user does not have enough privileges, such as creating, changing and deleting tables. In your hosting control panel, grant this user all privileges on the database (details: {step}).'),
            'db.query' => array(
                'データベースの確認の途中でエラーになりました。このユーザーの権限を確認してください{code}。',
                'An error occurred while checking the database. Check this user’s privileges{code}.'),
            'db.connect' => array(
                'データベースに接続できませんでした。入力を確認し、続くときはサーバー会社に確認してください{code}。',
                'Could not connect to the database. Check what you entered, and if this continues, contact your hosting provider{code}.'),
            'db.version.unknown' => array(
                '不明',
                'unknown'),
            'db.code' => array(
                '（エラーコード: {code}）',
                ' (error code: {code})'),
            'list.join' => array(
                '、',
                ', '),
            'page.site.choose' => array(
                '公開サイトのフォルダを選んでください。',
                'Choose the published site’s folder.'),
            'page.db.name.missing' => array(
                'データベース名を入力してください。',
                'Enter the database name.'),
            'page.db.user.missing' => array(
                'ユーザー名を入力してください。',
                'Enter the username.'),
            'page.db.password.missing' => array(
                'パスワードを入力してください。',
                'Enter the password.'),
            'page.title' => array(
                'インストール – WebGenEngine',
                'Install – WebGenEngine'),
            'page.name' => array(
                'インストール',
                'Install'),
            'page.steps' => array(
                '設置の手順',
                'Installation steps'),
            'page.check' => array(
                '環境の確認',
                'Server check'),
            'page.steps.ftp' => array(
                'FTP で確認',
                'FTP check'),
            'page.site' => array(
                '公開サイトの場所',
                'Published site’s location'),
            'page.install' => array(
                '設置',
                'Installation'),
            'page.steps.admin' => array(
                '管理者の作成',
                'Create an administrator'),
            'page.checking' => array(
                '確認しています…',
                'Checking…'),
            'page.recheck' => array(
                '再確認',
                'Check again'),
            'page.alt' => array(
                '代わりの方法：一式を FTP で置く',
                'Another way: place the files by FTP'),
            'page.alt.why' => array(
                'インストーラーが使えないサーバーでは、WebGenEngine の一式（フォルダ）を FTP で置いて設置できます。一式はリリースのファイルには含まれていないため、PHP 8.3 以上が入ったパソコンで、WebGenEngine のソースコードから作ります。',
                'On a server where the installer cannot be used, you can install WebGenEngine by placing its files (folders) by FTP. They are not included in the release’s files, so make them from WebGenEngine’s source code on a computer with PHP 8.3 or later.'),
            'page.alt.place' => array(
                '出力先にできた README.txt の手順で、編集画面のフォルダと WebGenEngine のフォルダを FTP で置き、settings.php に編集画面のアドレス・公開サイトのアドレス・公開サイトのフォルダを書きます。',
                'Follow README.txt in the output folder: place the admin interface’s folder and WebGenEngine’s folder by FTP, and write the admin interface’s URL, the published site’s URL and the published site’s folder in settings.php.'),
            'page.alt.first' => array(
                'WebGenEngine のフォルダの data に first-admin.txt（セットアップ用パスフレーズ）を置き、編集画面のアドレスを開きます。',
                'Put first-admin.txt (the setup passphrase) in data inside WebGenEngine’s folder, and open the admin interface’s URL.'),
            'page.ftp' => array(
                'FTP でファイル名を変更',
                'Rename the file by FTP'),
            'page.ftp.why' => array(
                'このサーバーにファイルを置ける人だけが設置を続けられるよう、FTP（またはサーバーの管理画面のファイルマネージャー）で、このインストーラーのファイル名を次の名前に変更してください。',
                'So that only someone who can place files on this server can continue, rename this installer file to the following name by FTP (or with the file manager in your hosting control panel).'),
            'page.ftp.copy' => array(
                '名前をコピー',
                'Copy name'),
            'page.ftp.then' => array(
                '変更したら、次のボタンで新しいアドレスを開きます。',
                'After renaming it, open the new URL with the next button.'),
            'page.ftp.open' => array(
                '変更後のアドレスを開く',
                'Open the renamed URL'),
            'page.ftp.browser' => array(
                'この名前は、このブラウザ専用です。別のブラウザやスマートフォンで開いた場合は、そちらに表示された名前に変更してください。',
                'This name is for this browser only. If you open the installer in another browser or on a phone, rename the file to the name shown there.'),
            'page.site.why' => array(
                'WebGenEngine で作ったページを書き出す、公開サイトのフォルダとアドレスを選びます。',
                'Choose the folder and URL of the published site, where WebGenEngine writes the pages you make.'),
            'page.diagnosing' => array(
                'サーバーの設定を確認しています…',
                'Checking the server’s settings…'),
            'page.site.same-origin' => array(
                '編集画面を、公開サイトと同じアドレスの中（例: /cms）に置いています。できれば、編集画面は別のサブドメイン（例: cms.example.com）に置いてください。公開ページで動くスクリプトが、編集画面に届かなくなります。サブドメインに置き直す場合は、このファイルを削除し、そのサブドメインの公開フォルダに置き直してください。',
                'The admin interface is at the same address as the published site (example: /cms). If you can, put the admin interface on a separate subdomain (example: cms.example.com), so that scripts running on published pages cannot reach it. To move it to a subdomain, delete this file and place it in that subdomain’s public folder.'),
            'page.site.folder' => array(
                '公開サイトのフォルダ',
                'Published site’s folder'),
            'page.site.other' => array(
                'そのほかのフォルダ（場所を入力）',
                'Another folder (enter its location)'),
            'page.site.path' => array(
                'フォルダの場所',
                'Folder location'),
            'page.site.path-hint' => array(
                '基準のフォルダからの場所を入力します（例: example.com/public_html）。',
                'Enter the location from the base folder (example: example.com/public_html).'),
            'page.site.url' => array(
                '公開サイトのアドレス',
                'Published site’s URL'),
            'page.site.url-hint' => array(
                '例: https://example.com/ 。選んだフォルダが表示されるアドレスです。',
                'Example: https://example.com/ . The URL that shows the folder you chose.'),
            'page.db' => array(
                'データベース',
                'Database'),
            'page.db.sqlite' => array(
                'SQLite（このサーバーの中のファイルに保存します。準備は不要です）',
                'SQLite (saved in a file on this server; nothing to prepare)'),
            'page.db.sqlite-no' => array(
                'このサーバーでは SQLite が使えないため選べません。',
                'SQLite is not available on this server, so it cannot be chosen.'),
            'page.db.mysql' => array(
                'MySQL・MariaDB（サーバーの管理画面で作成したデータベースに保存します）',
                'MySQL or MariaDB (saved in a database you create in your hosting control panel)'),
            'page.db.mysql-no' => array(
                'このサーバーの PHP には、MySQL に接続する機能（pdo_mysql）がないため選べません。',
                'This server’s PHP cannot connect to MySQL (pdo_mysql is missing), so it cannot be chosen.'),
            'page.site.go' => array(
                '設置を始める',
                'Start installation'),
            'page.task.check' => array(
                'サーバーの設定を確認',
                'Check the server’s settings'),
            'page.task.configure' => array(
                '設定を書き込み',
                'Write the settings'),
            'page.task.activate' => array(
                '編集画面に切り替え',
                'Switch to the admin interface'),
            'page.db.settings' => array(
                'データベースの設定',
                'Database settings'),
            'page.db.why' => array(
                'サーバーの管理画面で作成した MySQL（または MariaDB）のデータベースに接続します。まだの場合は、先に管理画面でデータベースとユーザーを作成し、ユーザーにそのデータベースのすべての権限を付与してください。',
                'Connect to the MySQL (or MariaDB) database you created in your hosting control panel. If you have not created one yet, create a database and a user there first, and grant the user all privileges on that database.'),
            'page.db.guide' => array(
                'サーバー会社ごとの作成の手順',
                'How to create one, by hosting provider'),
            'page.db.guide.xserver' => array(
                'エックスサーバー・シン・レンタルサーバー',
                'Xserver and Shin Rental Server'),
            'page.db.guide.lolipop' => array(
                'ロリポップ！',
                'LOLIPOP!'),
            'page.db.guide.sakura' => array(
                'さくらのレンタルサーバ',
                'Sakura Rental Server'),
            'page.db.guide.others' => array(
                'そのほかのサーバー',
                'Other servers'),
            'page.db.guide.others-how' => array(
                'MySQL 8.0.17 以上か MariaDB 10.5 以上のデータベースを作成し、ユーザーにそのデータベースのすべての権限を付与してください。',
                'Create a database of MySQL 8.0.17 or later, or MariaDB 10.5 or later, and grant the user all privileges on that database.'),
            'page.db.host' => array(
                'ホスト名',
                'Host name'),
            'page.db.host-hint' => array(
                'サーバーの管理画面に表示されるホスト名です。',
                'The host name shown in your hosting control panel.'),
            'page.db.name' => array(
                'データベース名',
                'Database name'),
            'page.db.user' => array(
                'ユーザー名',
                'Username'),
            'page.db.password' => array(
                'パスワード',
                'Password'),
            'page.db.more' => array(
                '詳細な設定（ポート・テーブル接頭辞）',
                'Advanced settings (port, table prefix)'),
            'page.db.port' => array(
                'ポート',
                'Port'),
            'page.db.port-hint' => array(
                '通常は 3306 のままで構いません。',
                'Usually 3306 is fine.'),
            'page.db.prefix' => array(
                'テーブル接頭辞',
                'Table prefix'),
            'page.db.prefix-hint' => array(
                '1 つのデータベースをほかのソフトと共有するときに、テーブル名が重ならないよう先頭に付けます（例: wge_）。',
                'Added to the start of table names so that they do not clash when other software shares the database (example: wge_).'),
            'page.db.go' => array(
                '接続を確認して続ける',
                'Check the connection and continue'),
            'page.retry' => array(
                '続きから試す',
                'Resume'),
            'page.anyway' => array(
                'このまま進む',
                'Continue anyway'),
            'page.resite' => array(
                '公開サイトの場所を選び直す',
                'Choose the published site’s location again'),
            'page.done' => array(
                '設置しました',
                'Installed'),
            'page.done.next' => array(
                '次に、最初の管理者を作成します。',
                'Next, create the first administrator.'),
            'page.done.setup' => array(
                '管理者を作成する',
                'Create an administrator'),
            'page.done.after' => array(
                'このあと、2 段階認証の設定、サイトの種類と名前、定期実行（cron）の登録を、画面の案内に従って行います。',
                'After that, follow the screens to set up two-step verification, the kind of site and its name, and the scheduled task (cron).'),
            'page.done.elsewhere' => array(
                '別のブラウザや端末で続ける場合',
                'To continue in another browser or on another device'),
            'page.done.passphrase' => array(
                '管理者の作成の画面で、次のセットアップ用パスフレーズを入力します（WebGenEngine のフォルダの data/first-admin.txt にも書かれています）。人に教えないでください。',
                'On the screen for creating the administrator, enter the following setup passphrase (it is also written in data/first-admin.txt in WebGenEngine’s folder). Do not share it with anyone.'),
            'page.restart' => array(
                '最初からやり直す',
                'Start over'),
            'page.no-answer' => array(
                'サーバーから応答がありませんでした（{status}）。',
                'The server did not respond ({status}).'),
            'page.offline' => array(
                'サーバーに接続できません。接続を確認して、もう一度試してください。',
                'Could not connect to the server. Check your connection and try again.'),
            'page.https' => array(
                'https:// で開かれていません',
                'This page is not open over https://'),
            'page.https.fix' => array(
                'サーバーの管理画面で、このドメインの SSL（https）を有効にし、https:// で始まるアドレスで開き直してください。',
                'In your hosting control panel, enable SSL (https) for this domain, then open the page again at a URL that starts with https://.'),
            'page.mark.warn' => array(
                '注意',
                'Warning'),
            'page.mark.ng' => array(
                '要対応',
                'To fix'),
            'page.check.todo' => array(
                '設置を始める前に、{count} 件の対応が必要です。対応したら「再確認」を押してください。',
                array('one' => '{count} item needs to be fixed before the installation can start. Once it is fixed, click “Check again”.', 'other' => '{count} items need to be fixed before the installation can start. Once they are fixed, click “Check again”.')),
            'page.check.ready' => array(
                '設置に必要なものはそろっています。',
                'This server has everything needed for the installation.'),
            'page.check.failed' => array(
                '確認できませんでした。再読み込みしてください。',
                'Could not check the server. Reload the page.'),
            'page.cookies' => array(
                'このブラウザでは Cookie が使えないため、続けられません。Cookie を有効にしてから再読み込みしてください。',
                'Cookies are not available in this browser, so the installation cannot continue. Enable cookies, then reload the page.'),
            'page.ftp.no-name' => array(
                '変更後の名前を受け取れませんでした。このページを再読み込みしてください。',
                'Could not get the new file name. Reload this page.'),
            'page.ftp.copied' => array(
                '名前をコピーしました。',
                'Copied the name.'),
            'page.ftp.selected' => array(
                '名前を選択しました。コピーしてください。',
                'The name is selected. Copy it.'),
            'page.ftp.not-yet' => array(
                'まだ名前が変更されていないようです。FTP でファイル名を「{name}」に変更してから、もう一度押してください。',
                'The file does not seem to be renamed yet. Rename it to “{name}” by FTP, then click the button again.'),
            'page.ftp.other-cookie' => array(
                'このブラウザで受け取った確認用の情報（Cookie）が変わったため、続けられません。別のタブなどでインストーラーを開き直した可能性があります。このページを再読み込みし、表示される名前に変更し直してください。',
                'The information this browser received for the check (a cookie) has changed, so the installation cannot continue. The installer may have been opened again in another tab. Reload this page and rename the file to the name shown.'),
            'page.diagnosing.failed' => array(
                'サーバーの設定を確認できませんでした。設置はこのまま続けられます。',
                'Could not check the server’s settings. You can continue the installation.'),
            'page.site.base' => array(
                '基準のフォルダ: {folder}',
                'Base folder: {folder}'),
            'page.site.noted' => array(
                '{label}（{note}）',
                '{label} ({note})'),
            'page.site.url-missing' => array(
                '公開サイトのアドレスを入力してください。',
                'Enter the published site’s URL.'),
            'page.preparing' => array(
                '準備しています…',
                'Preparing…'),
            'page.site.failed' => array(
                '始められませんでした。',
                'Could not start.'),
            'page.retry.notice' => array(
                'もう一度確認',
                'Check again'),
            'page.where.inside' => array(
                '公開サイト: {url}（{site}）。WebGenEngine のフォルダはこの編集画面のフォルダの中に置き、ブラウザから読み取れないことを確認します。',
                'Published site: {url} ({site}). WebGenEngine’s folder will be placed inside this admin interface’s folder, and the installer checks that browsers cannot read it.'),
            'page.where.outside' => array(
                '公開サイト: {url}（{site}）。WebGenEngine のフォルダは公開フォルダの外に置きます（ほかのサイトの公開フォルダの中に当たる場合も、.htaccess で読み取りを禁止しています）。',
                'Published site: {url} ({site}). WebGenEngine’s folder will be placed outside the public folder (in case that is inside another site’s public folder, .htaccess also forbids reading it).'),
            'page.extracting' => array(
                'ファイルを展開しています…',
                'Unpacking files…'),
            'page.extracting.count' => array(
                '（{have} / {total}）',
                '({have} / {total})'),
            'page.extracting.stuck' => array(
                'ファイルの展開が進みません。書き込んだファイルが、サーバーで書き換えられている可能性があります。「続きから試す」で再開するか、サーバー会社に確認してください。',
                'Unpacking is not progressing. The server may be changing the files after they are written. Click “Resume” to continue, or contact your hosting provider.'),
            'page.configuring' => array(
                '設定を書き込んでいます…',
                'Writing the settings…'),
            'page.db.host.missing' => array(
                'ホスト名を入力してください。',
                'Enter the host name.'),
            'page.db.connecting' => array(
                'データベースに接続して確認しています…',
                'Connecting to the database and checking it…'),
            'page.db.failed' => array(
                '接続できませんでした。',
                'Could not connect.'),
            'page.activating' => array(
                '編集画面に切り替えています…',
                'Switching to the admin interface…'),
            'page.done.deleted' => array(
                'インストーラーのファイルは削除しました。',
                'The installer file has been deleted.'),
            'page.done.left' => array(
                'インストーラーのファイルを削除できませんでした。FTP で削除してください（このままでも、編集画面の設定で動かないようになっています）。',
                'Could not delete the installer file. Delete it by FTP (even if it stays, the admin interface’s settings keep it from running).'),
            'page.done.settings-open' => array(
                'WebGenEngine のフォルダの settings.php（データベースのパスワードが書かれています）を、持ち主だけが読める状態にできませんでした。FTP で settings.php の権限（パーミッション）を 600 に変更してください。',
                'Could not make settings.php in WebGenEngine’s folder (it contains the database password) readable only by its owner. Change the permissions of settings.php to 600 by FTP.'),
            'page.done.silent' => array(
                '編集画面から応答がありませんでした。少し待ってから「管理者を作成する」を押してください。開けない場合は、FTP で index.php と .htaccess の「# BEGIN WebGenEngine」から「# END WebGenEngine」までを削除し、インストーラーを置き直してください。',
                'The admin interface did not respond. Wait a moment, then click “Create an administrator”. If it does not open, delete index.php by FTP, delete the part of .htaccess from “# BEGIN WebGenEngine” to “# END WebGenEngine”, and place the installer again.'),
            'page.restart.ask' => array(
                '途中まで設置したファイルを削除して、最初からやり直しますか？',
                'Delete the files installed so far and start over?'),
            'page.restart.failed' => array(
                'やり直せませんでした。',
                'Could not start over.'),
            'page.alt.make' => array(
                'WebGenEngine の GitHub のリリースのページから、このインストーラーと同じ版のソースコード（Source code）をダウンロードして展開し、そのフォルダで {command} を実行します。',
                'From WebGenEngine’s releases page on GitHub, download the source code (“Source code”) of the same version as this installer, unpack it, and run {command} in that folder.'),
            'page.alt.command' => array(
                'php tools/build-rental.php 出力先のフォルダ',
                'php tools/build-rental.php output-folder'),
            'page.ftp.now' => array(
                'いまの名前: {name}',
                'Current name: {name}'),
            'page.task.extract' => array(
                'ファイルを展開して照合',
                'Unpack and verify the files'),
            'page.db.guide.xserver-how' => array(
                'サーバーパネルの「MySQL設定」で、データベースの追加、ユーザーの追加、ユーザーへのアクセス権の付与を順に行います。ホスト名は localhost です。{xserver}・{shin}',
                'In the server panel’s “MySQL settings” (MySQL設定), add a database, add a user, and give the user access to the database, in that order. The host name is localhost. {xserver} · {shin}'),
            'page.db.guide.xserver-manual' => array(
                'エックスサーバーのマニュアル',
                'Xserver’s manual'),
            'page.db.guide.shin-manual' => array(
                'シン・レンタルサーバーのマニュアル',
                'Shin Rental Server’s manual'),
            'page.db.guide.conoha-how' => array(
                'コントロールパネルの「サイト管理」→「データベース」でデータベースを作成し、ユーザーを作成するときに接続するデータベースを選びます。ホスト名は mysqlXXX.conoha.ne.jp の形です。MySQL 5.7 のデータベースは使えないため、データベースのマイグレーションで MySQL 8 に移行してください。{create}・{user}・{move}',
                'In the control panel, create a database under “Site management” (サイト管理) → “Database” (データベース), and choose the database to connect to when you create the user. The host name looks like mysqlXXX.conoha.ne.jp. MySQL 5.7 databases cannot be used, so move to MySQL 8 with database migration (マイグレーション). {create} · {user} · {move}'),
            'page.db.guide.conoha-database' => array(
                'データベースの作成',
                'Creating a database'),
            'page.db.guide.conoha-user' => array(
                'ユーザーの作成',
                'Creating a user'),
            'page.db.guide.conoha-move' => array(
                'マイグレーション',
                'Migration'),
            'page.db.guide.lolipop-how' => array(
                'ユーザー専用ページの「データベース」で作成します。ユーザーはデータベースと一緒に作成されます。ホスト名は mysqlNNN.phy.lolipop.lan の形です。{manual}',
                'Create one under “Database” (データベース) on the user page (ユーザー専用ページ). The user is created together with the database. The host name looks like mysqlNNN.phy.lolipop.lan. {manual}'),
            'page.db.guide.lolipop-manual' => array(
                '作成の手順（WordPress の設置方法の中）',
                'How to create one (in the guide to installing WordPress)'),
            'page.db.guide.sakura-how' => array(
                'コントロールパネルの「Webサイト/データ」→「データベース」→「新規追加」で作成します。ユーザーはデータベースごとに作成されます。ホスト名は mysql80.（アカウント名）.sakura.ne.jp の形です。{manual}',
                'In the control panel, create one under “Website/Data” (Webサイト/データ) → “Database” (データベース) → “Add new” (新規追加). A user is created for each database. The host name looks like mysql80.(account name).sakura.ne.jp. {manual}'),
            'page.db.guide.sakura-manual' => array(
                'さくらのサポート',
                'Sakura’s support page'),
            'page.db.guide.mixhost-how' => array(
                'cPanel の「MySQLデータベースウィザード」で、データベース、ユーザー、権限の順に設定します。ホスト名は localhost です。{manual}',
                'In cPanel’s “MySQL Database Wizard” (MySQLデータベースウィザード), set up the database, the user and the privileges, in that order. The host name is localhost. {manual}'),
            'page.db.guide.mixhost-manual' => array(
                'データベースの仕様',
                'Database specifications'),
            'page.notice' => array(
                '{title}　{fix}',
                '{title}. {fix}'),
            'page.lang.switch' => array(
                '表示する言語',
                'Display language'),
            'page.no-scripts' => array(
                '設置には JavaScript が必要です。ブラウザの設定で JavaScript を有効にしてから、このページを再読み込みしてください。',
                'The installation needs JavaScript. Turn on JavaScript in your browser’s settings, then reload this page.'),
        );
    }
    return $table;
}

// The page's sentences as JSON, to stand in a <script> (no "<", no ">", no "&" in it), in both
// languages: the page is the same for everyone (R6) and picks its own.
function wgi_page_words()
{
    $words = array();
    foreach (wgi_table() as $key => $said) {
        if (strpos($key, 'page.') === 0) {
            $words[$key] = $said;
        }
    }
    return json_encode($words, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
}


/* ---------- The page ---------- */

// The page: the same for everyone, with no cookie (the page's first "state" gives it, wgi_post), and with
// its words in both languages: which one it is in, the browser finds out (never the server: R6).
function wgi_page()
{
    $nonce = base64_encode(random_bytes(16));
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'nonce-" . $nonce . "'; connect-src 'self'; img-src 'self' https: http://localhost:* http://127.0.0.1:*; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");
    $page = <<<'HTML'
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>WebGenEngine</title>
<style nonce="@NONCE@">
:root { --bg: #f6f7f9; --fg: #1f2328; --muted: #57606a; --line: #d7dbe0; --accent: #0b57d0; --ok: #1a7f37; --warn: #8a5a00; --ng: #c62828; }
* { box-sizing: border-box; }
/* Whatever has the hidden attribute is not shown, whatever its own rule says (label is display: block). */
[hidden] { display: none !important; }
body { margin: 0; background: var(--bg); color: var(--fg); font: 15px/1.7 system-ui, -apple-system, "Segoe UI", "Hiragino Sans", "Noto Sans JP", "Yu Gothic UI", Meiryo, sans-serif; }
header { display: flex; gap: 12px; align-items: baseline; padding: 10px 20px; background: #fff; border-bottom: 1px solid var(--line); }
header span { color: var(--muted); }
/* It takes none of the bar's height, which stays the same in the steps without it. */
.lang-switch { display: flex; gap: 4px 12px; margin: -4px 0 -4px auto; }
.lang-switch button[aria-pressed="true"] { color: var(--fg); font-weight: 600; text-decoration: none; }
main { max-width: 720px; margin: 0 auto; padding: 20px 20px 48px; }
.steps { display: flex; flex-wrap: wrap; gap: 4px 18px; list-style: none; padding: 0; margin: 0 0 14px; font-size: 14px; color: var(--muted); counter-reset: step; }
.steps li { counter-increment: step; }
.steps li::before { content: counter(step) ". "; }
.steps li.done::before { content: "✓ "; color: var(--ok); }
.steps li[aria-current="step"] { color: var(--accent); font-weight: 600; }
section { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 20px 24px; }
h1 { font-size: 20px; margin: 0 0 8px; }
h1:focus { outline: none; }
h2 { font-size: 16px; margin: 20px 0 4px; }
p { margin: 8px 0; }
.status { padding: 8px 12px; border-radius: 6px; background: #eef3fd; margin: 0 0 14px; }
.status:empty { display: none; }
.status.error { background: #fdecec; color: var(--ng); }
.checks { list-style: none; padding: 0; margin: 12px 0; }
.checks li { padding: 8px 0; border-top: 1px solid var(--line); }
.checks li:first-child { border-top: none; }
.checks .mark { display: inline-block; min-width: 4.5em; font-weight: 600; }
.checks .ok .mark { color: var(--ok); }
.checks .warn .mark { color: var(--warn); }
.checks .ng .mark { color: var(--ng); }
.checks .fix { margin: 2px 0 0 4.5em; color: var(--fg); }
.actions { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; margin-top: 18px; }
button, .button { font: inherit; min-height: 44px; padding: 6px 18px; border-radius: 6px; border: 1px solid #8c939c; background: #fff; color: var(--fg); cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; }
button.primary, .button.primary { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 600; }
button:disabled { opacity: .55; cursor: default; }
button.link { border: none; background: none; color: var(--accent); padding: 4px 2px; min-height: 32px; text-decoration: underline; }
:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
.name { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 10px 0; }
.name code { font: 15px/1.4 ui-monospace, "Cascadia Mono", Consolas, monospace; background: #eef1f5; padding: 9px 12px; border-radius: 6px; word-break: break-all; flex: 1 1 18em; }
label { display: block; font-weight: 600; margin-top: 18px; }
fieldset { border: none; padding: 0; margin: 18px 0 0; min-width: 0; }
legend { font-weight: 600; padding: 0; }
.choice { display: flex; gap: 10px; align-items: flex-start; font-weight: normal; margin: 6px 0 0; cursor: pointer; }
.choice input { margin-top: 3px; width: 20px; height: 20px; flex: none; accent-color: var(--accent); }
.choice span { overflow-wrap: anywhere; }
.sub-label { font-weight: 600; margin-top: 10px; }
input[type="text"], input[type="url"], input[type="password"] { font: inherit; width: 100%; padding: 8px 10px; border: 1px solid #8c939c; border-radius: 6px; margin-top: 4px; }
.guide dt { font-weight: 600; margin-top: 10px; }
.guide dd { margin: 2px 0 0; }
.hint { color: var(--muted); font-size: 14px; }
.field-error { color: var(--ng); font-size: 14px; }
.tasks { list-style: none; padding: 0; margin: 12px 0; }
.tasks li { padding: 6px 0 6px 1.8em; position: relative; color: var(--muted); }
.tasks li::before { content: "・"; position: absolute; left: .4em; }
.tasks li[data-state="doing"] { color: var(--fg); font-weight: 600; }
.tasks li[data-state="doing"]::before { content: "…"; }
.tasks li[data-state="done"] { color: var(--fg); }
.tasks li[data-state="done"]::before { content: "✓"; color: var(--ok); }
.tasks li[data-state="failed"] { color: var(--ng); }
.tasks li[data-state="failed"]::before { content: "×"; }
progress { width: 100%; height: 10px; }
.problem { border-left: 4px solid var(--ng); background: #fdf3f3; padding: 10px 14px; margin: 12px 0; }
.problem.notice { border-left-color: var(--warn); background: #fdf7ea; }
.alt { border-top: 1px solid var(--line); margin-top: 18px; }
.next { color: var(--muted); font-size: 14px; }
details { margin-top: 16px; }
summary { cursor: pointer; color: var(--accent); }
.footer { margin-top: 12px; text-align: right; }
@media (max-width: 480px) {
  header { padding: 10px 14px; }
  .lang-switch { margin: -10px 0 -10px auto; }
  main { padding: 12px 12px 40px; }
  section { padding: 16px; }
  .checks .fix { margin-left: 0; }
  .actions .button, .actions button.primary { width: 100%; justify-content: center; }
  .choice { min-height: 44px; align-items: center; margin: 0; }
  .choice input { margin-top: 0; width: 24px; height: 24px; }
  button.link { min-height: 44px; }
}
</style>
</head>
<body>
<header><strong>WebGenEngine</strong><span data-words="page.name"></span>
  <nav class="lang-switch" id="lang" data-words-aria-label="page.lang.switch" hidden>
    <button type="button" class="link" data-lang="ja" lang="ja">日本語</button>
    <button type="button" class="link" data-lang="en" lang="en">English</button>
  </nav>
</header>
<noscript><p lang="ja">@NO-SCRIPTS-JA@</p><p lang="en">@NO-SCRIPTS-EN@</p></noscript>
<main id="main" hidden>
  <ol class="steps" data-words-aria-label="page.steps">
    <li data-step="check" data-words="page.check"></li>
    <li data-step="ftp" data-words="page.steps.ftp"></li>
    <li data-step="site" data-words="page.site"></li>
    <li data-step="install" data-words="page.install"></li>
    <li data-step="done" data-words="page.steps.admin"></li>
  </ol>
  <p class="status" id="status" role="status" aria-live="polite" data-words="page.checking"></p>

  <section id="s-check" hidden aria-labelledby="h-check">
    <h1 id="h-check" tabindex="-1" data-words="page.check"></h1>
    <p id="check-summary"></p>
    <ul class="checks" id="checks"></ul>
    <div class="actions"><button type="button" id="recheck" data-words="page.recheck"></button></div>
    <div class="alt" id="alt" hidden>
      <h2 data-words="page.alt"></h2>
      <p data-words="page.alt.why"></p>
      <ol>
        <li data-words-parts="page.alt.make"><code data-words-slot="command" data-words="page.alt.command"></code></li>
        <li data-words="page.alt.place"></li>
        <li data-words="page.alt.first"></li>
      </ol>
    </div>
  </section>

  <section id="s-ftp" hidden aria-labelledby="h-ftp">
    <h1 id="h-ftp" tabindex="-1" data-words="page.ftp"></h1>
    <p data-words="page.ftp.why"></p>
    <p class="hint" data-words-parts="page.ftp.now"><span id="current-name" data-words-slot="name"></span></p>
    <div class="name"><code id="new-name"></code><button type="button" id="copy-name" data-words="page.ftp.copy"></button></div>
    <p data-words="page.ftp.then"></p>
    <div class="actions"><button type="button" class="primary" id="open-new" data-words="page.ftp.open"></button></div>
    <p class="hint" data-words="page.ftp.browser"></p>
  </section>

  <section id="s-site" hidden aria-labelledby="h-site">
    <h1 id="h-site" tabindex="-1" data-words="page.site"></h1>
    <p data-words="page.site.why"></p>
    <div class="problem notice" id="site-warnings" hidden></div>
    <div id="site-diagnosis-area" aria-live="polite">
      <p class="hint" id="site-diagnosing" hidden data-words="page.diagnosing"></p>
      <div class="problem notice" id="site-diagnosis" hidden></div>
    </div>
    <p class="problem notice" id="same-origin" hidden data-words="page.site.same-origin"></p>
    <form id="site-form" novalidate>
      <fieldset>
        <legend data-words="page.site.folder"></legend>
        <p class="hint" id="site-base"></p>
        <div id="site-choices"></div>
        <label class="choice"><input type="radio" name="site" value="other" id="site-other"><span data-words="page.site.other"></span></label>
        <label for="site-path" class="sub-label" id="site-path-label" hidden data-words="page.site.path"></label>
        <input type="text" id="site-path" aria-describedby="site-path-hint" autocomplete="off" spellcheck="false" hidden>
        <p class="hint" id="site-path-hint" hidden data-words="page.site.path-hint"></p>
      </fieldset>
      <label for="site-url" data-words="page.site.url"></label>
      <input type="url" id="site-url" inputmode="url" autocomplete="off" spellcheck="false" aria-describedby="site-url-hint" required>
      <p class="hint" id="site-url-hint" data-words="page.site.url-hint"></p>
      <fieldset id="db-choice" hidden>
        <legend data-words="page.db"></legend>
        <label class="choice"><input type="radio" name="database" value="sqlite" id="db-sqlite" aria-describedby="db-sqlite-note" checked><span data-words="page.db.sqlite"></span></label>
        <p class="hint" id="db-sqlite-note" hidden data-words="page.db.sqlite-no"></p>
        <label class="choice"><input type="radio" name="database" value="mysql" id="db-mysql" aria-describedby="db-mysql-note"><span data-words="page.db.mysql"></span></label>
        <p class="hint" id="db-mysql-note" hidden data-words="page.db.mysql-no"></p>
      </fieldset>
      <p class="field-error" id="site-error" role="alert"></p>
      <div class="actions"><button type="submit" class="primary" id="site-go" data-words="page.site.go"></button></div>
    </form>
  </section>

  <section id="s-install" hidden aria-labelledby="h-install">
    <h1 id="h-install" tabindex="-1" data-words="page.install"></h1>
    <p id="install-where" class="hint"></p>
    <ol class="tasks">
      <li id="t-check" data-words="page.task.check"></li>
      <li id="t-extract"><span data-words="page.task.extract"></span> <span id="extract-count"></span><progress id="extract-progress" max="1" value="0" hidden></progress></li>
      <li id="t-configure" data-words="page.task.configure"></li>
      <li id="t-activate" data-words="page.task.activate"></li>
    </ol>
    <form id="db-form" novalidate hidden aria-labelledby="h-db">
      <h2 id="h-db" tabindex="-1" data-words="page.db.settings"></h2>
      <p data-words="page.db.why"></p>
      <details>
        <summary data-words="page.db.guide"></summary>
        <dl class="guide">
          <dt data-words="page.db.guide.xserver"></dt>
          <dd data-words-parts="page.db.guide.xserver-how"><a href="https://www.xserver.ne.jp/manual/man_db_setting.php" target="_blank" rel="noopener noreferrer" data-words-slot="xserver" data-words="page.db.guide.xserver-manual"></a><a href="https://www.shin-server.jp/support/manual/man_db_setting.php" target="_blank" rel="noopener noreferrer" data-words-slot="shin" data-words="page.db.guide.shin-manual"></a></dd>
          <dt>ConoHa WING</dt>
          <dd data-words-parts="page.db.guide.conoha-how"><a href="https://support.conoha.jp/w/createdatabase/" target="_blank" rel="noopener noreferrer" data-words-slot="create" data-words="page.db.guide.conoha-database"></a><a href="https://support.conoha.jp/w/createdatabaseuser/" target="_blank" rel="noopener noreferrer" data-words-slot="user" data-words="page.db.guide.conoha-user"></a><a href="https://support.conoha.jp/w/databasemigration/" target="_blank" rel="noopener noreferrer" data-words-slot="move" data-words="page.db.guide.conoha-move"></a></dd>
          <dt data-words="page.db.guide.lolipop"></dt>
          <dd data-words-parts="page.db.guide.lolipop-how"><a href="https://lolipop.jp/manual/blog/wordpress/" target="_blank" rel="noopener noreferrer" data-words-slot="manual" data-words="page.db.guide.lolipop-manual"></a></dd>
          <dt data-words="page.db.guide.sakura"></dt>
          <dd data-words-parts="page.db.guide.sakura-how"><a href="https://help.sakura.ad.jp/rs/2190/" target="_blank" rel="noopener noreferrer" data-words-slot="manual" data-words="page.db.guide.sakura-manual"></a></dd>
          <dt>mixhost</dt>
          <dd data-words-parts="page.db.guide.mixhost-how"><a href="https://help.mixhost.jp/articles/115003742232" target="_blank" rel="noopener noreferrer" data-words-slot="manual" data-words="page.db.guide.mixhost-manual"></a></dd>
          <dt data-words="page.db.guide.others"></dt>
          <dd data-words="page.db.guide.others-how"></dd>
        </dl>
      </details>
      <label for="db-host" data-words="page.db.host"></label>
      <input type="text" id="db-host" value="localhost" autocomplete="off" spellcheck="false" aria-describedby="db-host-hint">
      <p class="hint" id="db-host-hint" data-words="page.db.host-hint"></p>
      <label for="db-name" data-words="page.db.name"></label>
      <input type="text" id="db-name" autocomplete="off" spellcheck="false">
      <label for="db-user" data-words="page.db.user"></label>
      <input type="text" id="db-user" autocomplete="off" spellcheck="false">
      <label for="db-password" data-words="page.db.password"></label>
      <input type="password" id="db-password" autocomplete="off">
      <details id="db-more">
        <summary data-words="page.db.more"></summary>
        <label for="db-port" data-words="page.db.port"></label>
        <input type="text" id="db-port" value="3306" inputmode="numeric" autocomplete="off" aria-describedby="db-port-hint">
        <p class="hint" id="db-port-hint" data-words="page.db.port-hint"></p>
        <label for="db-prefix" data-words="page.db.prefix"></label>
        <input type="text" id="db-prefix" value="wge_" autocomplete="off" spellcheck="false" aria-describedby="db-prefix-hint">
        <p class="hint" id="db-prefix-hint" data-words="page.db.prefix-hint"></p>
      </details>
      <p class="field-error" id="db-error" role="alert"></p>
      <div class="actions"><button type="submit" class="primary" id="db-go" data-words="page.db.go"></button></div>
    </form>
    <div id="install-problem" class="problem" hidden>
      <p id="install-message"></p>
      <div class="actions">
        <button type="button" class="primary" id="install-retry" data-words="page.retry"></button>
        <button type="button" id="install-anyway" hidden data-words="page.anyway"></button>
        <button type="button" id="install-resite" data-words="page.resite"></button>
      </div>
    </div>
  </section>

  <section id="s-done" hidden aria-labelledby="h-done">
    <h1 id="h-done" tabindex="-1" data-words="page.done"></h1>
    <p data-words="page.done.next"></p>
    <div class="actions"><a class="button primary" id="to-setup" href="#" data-words="page.done.setup"></a></div>
    <ul id="done-notes"></ul>
    <p class="next" data-words="page.done.after"></p>
    <details>
      <summary data-words="page.done.elsewhere"></summary>
      <p data-words="page.done.passphrase"></p>
      <div class="name"><code id="passphrase"></code></div>
    </details>
  </section>

  <p class="footer" id="restart-wrap" hidden><button type="button" class="link" id="restart" data-words="page.restart"></button></p>
</main>
<script type="application/json" id="words">@WORDS@</script>
<script nonce="@NONCE@">
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const here = location.pathname;
  const folder = here.replace(/[^/]*$/, '');

  // The words (admin-english.md §37): this page's sentences in both languages, and which one it is in:
  // the cookie's (the editor's own, kept by the switch), else the browser's first of the two, else
  // English, as words.mjs picks the editor's. Every request says it, so the server answers in it too.
  const table = JSON.parse($('words').textContent);
  const langs = ['ja', 'en'];
  const langOf = (value) => (langs.includes(value) ? value : null);
  function firstLang() {
    const kept = document.cookie.split(/;\s*/).find((c) => c.startsWith('wge_lang='));
    if (kept && langOf(kept.slice(9))) return kept.slice(9);
    for (const one of navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language]) {
      const base = langOf(String(one).toLowerCase().split('-')[0]);
      if (base) return base;
    }
    return 'en';
  }
  let lang = firstLang();
  const has = (o, key) => Object.prototype.hasOwnProperty.call(o, key);
  // One sentence in parts: strings, and what fills its {name}s as it is given (a string, an element).
  function wordsParts(key, values = {}) {
    const said = has(table, key) ? table[key][langs.indexOf(lang)] : key;
    const text = typeof said === 'string' ? said : said[values.count === 1 ? 'one' : 'other'];
    return text.split(/(\{[A-Za-z][A-Za-z0-9]*\})/).filter((part) => part !== '')
      .map((part) => (/^\{.*\}$/.test(part) && has(values, part.slice(1, -1)) ? values[part.slice(1, -1)] : part));
  }
  const words = (key, values) => wordsParts(key, values).join('');
  // The page's own text: data-words for an element's whole text, data-words-parts for a sentence with
  // elements in it (each its data-words-slot), data-words-aria-label for its name.
  function applyWords() {
    document.documentElement.lang = lang;
    document.title = words('page.title');
    for (const el of document.querySelectorAll('[data-words-parts]')) {
      const slots = {};
      for (const part of el.children) slots[part.dataset.wordsSlot] = part;
      el.replaceChildren(...wordsParts(el.dataset.wordsParts, slots));
    }
    for (const el of document.querySelectorAll('[data-words]')) el.textContent = words(el.dataset.words);
    for (const el of document.querySelectorAll('[data-words-aria-label]')) el.setAttribute('aria-label', words(el.dataset.wordsAriaLabel));
    for (const b of document.querySelectorAll('[data-lang]')) b.setAttribute('aria-pressed', String(b.dataset.lang === lang));
  }
  applyWords();
  $('main').hidden = false;
  $('lang').hidden = false;

  const local = ['localhost', '127.0.0.1', '[::1]'].includes(location.hostname);
  const secure = location.protocol === 'https:' || local;
  const order = ['check', 'ftp', 'site', 'install', 'done'];
  let state = null;
  // The server's check (§16): asked once, after the FTP check; no step waits for it.
  let diagnosis = null;
  let diagnosing = false;
  let diagnosisFailed = false;
  let siteAnyway = false;
  let busy = false;
  let loading = false;
  let opened = false;
  let issuedName = '';
  let toSetup = false;
  const handOver = 'wge-setup-passphrase';

  // While a step is under way, "start again" waits: it would take away what the step is writing. So does
  // the switch of the language, which asks the server for the state again; and while that is asked, no
  // step starts (its answer would show the place chosen before over the step).
  function setBusy(value) {
    busy = value;
    for (const b of [$('restart'), $('site-go'), ...document.querySelectorAll('[data-lang]')]) b.disabled = busy || loading;
  }

  function status(text, kind) {
    $('status').textContent = text || '';
    $('status').className = 'status' + (kind ? ' ' + kind : '');
  }

  function show(step) {
    for (const id of order) $('s-' + id).hidden = id !== step;
    const at = order.indexOf(step);
    document.querySelectorAll('.steps li').forEach((li, i) => {
      li.classList.toggle('done', i < at);
      if (i === at) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
    });
    $('restart-wrap').hidden = !(state && state.proven) || step === 'done';
    // Chosen before the installation starts: from there on the steps go by themselves.
    $('lang').hidden = step === 'install' || step === 'done';
    $('h-' + step).focus();
  }

  // Nothing goes on from here but reading the page again: no step stays in sight.
  function stop(message) {
    for (const id of order) $('s-' + id).hidden = true;
    $('restart-wrap').hidden = true;
    status(message, 'error');
  }

  // asked: the language to be answered in, where it is not yet the page's (the switch).
  async function post(body, url, asked = lang) {
    try {
      const res = await fetch(url || here, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-WGE-Request': '1', 'X-WGE-Lang': asked }, body: JSON.stringify(body), credentials: 'same-origin', cache: 'no-store' });
      let data = null;
      try { data = await res.json(); } catch (e) { data = null; }
      return Object.assign({ httpStatus: res.status }, data || { ok: false, message: words('page.no-answer', { status: res.status }) });
    } catch (e) {
      return { ok: false, httpStatus: 0, message: words('page.offline') };
    }
  }

  const unique = () => `wge-probe=${Date.now().toString(36)}${Math.random().toString(36).slice(2)}`;
  // Read: the address answers with the mark in it (2xx alone may be a server's page of errors).
  async function readsMark(path, mark) {
    try {
      const res = await fetch(`${folder}${path}?${unique()}`, { cache: 'no-store', credentials: 'omit' });
      return res.ok && (await res.text()).includes(mark);
    } catch (e) { return false; }
  }
  // Refused: no file comes back (as setup.mjs reads it).
  async function refused(path) {
    try {
      const res = await fetch(`${folder}${path}?${unique()}`, { cache: 'no-store', redirect: 'manual', credentials: 'omit' });
      return !res.ok;
    } catch (e) { return true; }
  }
  function loads(url) {
    return new Promise((resolve) => {
      const img = new Image();
      const timer = setTimeout(() => resolve(false), 10000);
      img.onload = () => { clearTimeout(timer); resolve(true); };
      img.onerror = () => { clearTimeout(timer); resolve(false); };
      img.src = `${url}?${unique()}`;
    });
  }

  function renderChecks(checks) {
    const list = $('checks');
    list.replaceChildren();
    const all = checks.slice();
    if (!secure) {
      all.unshift({ id: 'https', state: 'ng', title: words('page.https'), fix: words('page.https.fix') });
    }
    const label = { ok: 'OK', warn: words('page.mark.warn'), ng: words('page.mark.ng') };
    const sorted = all.filter((c) => c.state === 'ng').concat(all.filter((c) => c.state === 'warn'), all.filter((c) => c.state === 'ok'));
    for (const c of sorted) {
      const li = document.createElement('li');
      li.className = c.state;
      const mark = Object.assign(document.createElement('span'), { className: 'mark', textContent: label[c.state] });
      li.append(mark, document.createTextNode(c.title));
      if (c.fix) li.append(Object.assign(document.createElement('p'), { className: 'fix', textContent: c.fix }));
      list.append(li);
    }
    const ng = sorted.filter((c) => c.state === 'ng').length;
    $('check-summary').textContent = ng > 0 ? words('page.check.todo', { count: ng }) : words('page.check.ready');
    $('alt').hidden = !all.some((c) => ['zlib', 'kit', 'writable', 'functions'].includes(c.id) && c.state === 'ng');
    return ng > 0;
  }

  // stay: on the step of the site's place, whatever the state says (chosen again before the steps go on).
  // next: the language to go on in. The page changes to it once the server has answered in it: with no
  // answer, all of the page stays as it is, never half of it in another language. With nothing of the
  // server's on the page yet (its first answers failed), it changes at once: what failed is said in it.
  async function load(stay, next) {
    if (loading) return;
    loading = true;
    setBusy(busy);
    try { await loadState(stay === true, next); } finally { loading = false; setBusy(busy); }
  }

  function speak(next) {
    lang = next;
    document.cookie = `wge_lang=${lang}; path=${folder}; max-age=31536000; samesite=lax${location.protocol === 'https:' ? '; secure' : ''}`;
    applyWords();
    // What the server said in the other language is asked for again.
    diagnosis = null;
    diagnosing = false;
    $('site-error').textContent = '';
  }

  async function loadState(stay, next) {
    if (next && !state) speak(next);
    status(words('page.checking'));
    // The first state as the page opens gives this browser its cookie (or keeps the one that renamed
    // the file); a second one finds whether the browser kept it.
    // The name to rename to comes from that first answer only (made from the installer's own cookie);
    // later answers carry none, whatever cookie the browser holds by then (installer.md §5).
    if (!opened) {
      opened = true;
      issuedName = (await post({ do: 'state', fresh: true })).name || '';
    }
    const got = await post({ do: 'state' }, here, next);
    if (!got.ok) {
      // The server's own refusal came in the language asked for, which the page is not in.
      const other = got.reason && next && next !== lang;
      status((!other && got.message) || words('page.check.failed'), 'error');
      return;
    }
    state = got;
    if (next && next !== lang) speak(next);
    // Over http:// the cookie (Secure) never comes back: the checks say why first.
    if (!state.cookie && secure) { stop(words('page.cookies')); return; }
    status('');
    const blocked = renderChecks(state.checks);
    if (blocked) { show('check'); return; }
    if (!state.proven) {
      if (!issuedName) { stop(words('page.ftp.no-name')); return; }
      $('current-name').textContent = decodeURIComponent(here.split('/').pop());
      $('new-name').textContent = issuedName;
      show('ftp');
      return;
    }
    const p = state.progress;
    if (p.stage === 'site' || stay) { renderSites(); show('site'); return; }
    show('install');
    install(p);
  }

  $('recheck').addEventListener('click', () => load());

  // The switch of the language: kept in the editor's own cookie, for the screens after this one too, and
  // the page said again in it where it is. Never read again from the start: that would make another name
  // to rename the file to (§5).
  for (const b of document.querySelectorAll('[data-lang]')) {
    b.addEventListener('click', async () => {
      if (busy || loading || b.dataset.lang === lang) return;
      // What was chosen stays.
      const picked = document.querySelector('input[name="site"]:checked');
      await load(!$('s-site').hidden, b.dataset.lang);
      const again = picked && [...document.querySelectorAll('input[name="site"]')].find((input) => input.value === picked.value);
      if (again) { again.checked = true; togglePath(); }
      b.focus();
    });
  }

  $('copy-name').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(issuedName); status(words('page.ftp.copied')); }
    catch (e) { const r = document.createRange(); r.selectNodeContents($('new-name')); getSelection().removeAllRanges(); getSelection().addRange(r); status(words('page.ftp.selected')); }
  });

  $('open-new').addEventListener('click', async () => {
    const next = folder + issuedName;
    const res = await post({ do: 'state' }, next);
    if (res.httpStatus === 404 || !res.ok) {
      status(words('page.ftp.not-yet', { name: issuedName }), 'error');
      return;
    }
    if (!res.proven) {
      status(words('page.ftp.other-cookie'), 'error');
      return;
    }
    location.href = next;
  });

  async function diagnose() {
    if (diagnosis !== null || diagnosing) return;
    diagnosing = true;
    diagnosisFailed = false;
    renderDiagnosis();
    const asked = lang;
    const got = await post({ do: 'diagnose' });
    if (asked !== lang) return; // The language was switched meanwhile: it was asked for again.
    diagnosing = false;
    diagnosisFailed = !got.ok || !Array.isArray(got.notices);
    diagnosis = diagnosisFailed ? [] : got.notices;
    renderDiagnosis();
  }

  function renderDiagnosis() {
    $('site-diagnosing').textContent = diagnosisFailed ? words('page.diagnosing.failed') : words('page.diagnosing');
    $('site-diagnosing').hidden = !diagnosing && !diagnosisFailed;
    const notices = diagnosis || [];
    $('site-diagnosis').replaceChildren(...notices.map((c) => {
      const p = document.createElement('p');
      p.append(...wordsParts('page.notice', { title: Object.assign(document.createElement('strong'), { textContent: c.title }), fix: c.fix }));
      return p;
    }));
    $('site-diagnosis').hidden = notices.length === 0;
  }

  function renderSites() {
    diagnose();
    const box = $('site-choices');
    box.replaceChildren();
    $('site-base').textContent = words('page.site.base', { folder: state.base });
    // What the checks had to say without stopping (the step of checks is passed over when nothing stops).
    const warnings = state.checks.filter((c) => c.state === 'warn');
    $('site-warnings').replaceChildren(...warnings.map((c) => {
      const p = document.createElement('p');
      p.append(...wordsParts('page.notice', { title: Object.assign(document.createElement('strong'), { textContent: c.title }), fix: c.fix }));
      return p;
    }));
    $('site-warnings').hidden = warnings.length === 0;
    $('same-origin').hidden = !state.siteInFolder;
    for (const s of state.sites) {
      const label = Object.assign(document.createElement('label'), { className: 'choice' });
      const input = Object.assign(document.createElement('input'), { type: 'radio', name: 'site', value: s.id, checked: s.id === state.siteDefault });
      label.append(input, Object.assign(document.createElement('span'), { textContent: s.note ? words('page.site.noted', { label: s.label, note: s.note }) : s.label }));
      box.append(label);
    }
    if (!state.siteDefault) $('site-other').checked = state.sites.length === 0;
    // MySQL or MariaDB: only where this installer may offer it, and this PHP can connect to one.
    const mysql = state.mysql || {};
    $('db-choice').hidden = !mysql.ready;
    $('db-mysql').disabled = !mysql.driver;
    $('db-mysql-note').hidden = !mysql.ready || !!mysql.driver;
    // Without SQLite (or too old), MySQL is the only choice (the checks said so, as a warning).
    $('db-sqlite').disabled = state.sqlite === false;
    $('db-sqlite-note').hidden = state.sqlite !== false;
    if (state.sqlite === false) $('db-mysql').checked = true;
    else if (!mysql.ready || !mysql.driver) $('db-sqlite').checked = true;
    togglePath();
    if (!$('site-url').value) {
      if (state.siteInFolder) $('site-url').value = `${location.origin}/`;
      else {
        const parts = location.hostname.split('.');
        if (parts.length >= 3 && !/^[0-9.]+$/.test(location.hostname)) $('site-url').value = `${location.protocol}//${parts.slice(1).join('.')}/`;
      }
    }
  }
  function togglePath() {
    const other = $('site-other').checked;
    $('site-path-label').hidden = !other;
    $('site-path').hidden = !other;
    $('site-path-hint').hidden = !other;
  }
  $('site-form').addEventListener('change', togglePath);

  $('site-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (busy || loading) return;
    const picked = document.querySelector('input[name="site"]:checked');
    $('site-error').textContent = '';
    if (!picked) { $('site-error').textContent = words('page.site.choose'); return; }
    if (!$('site-url').value.trim()) { $('site-error').textContent = words('page.site.url-missing'); $('site-url').focus(); return; }
    setBusy(true);
    status(words('page.preparing'));
    const site = picked.value === 'other' ? { path: $('site-path').value.trim() } : { id: picked.value };
    const database = $('db-mysql').checked && !$('db-choice').hidden ? 'mysql' : 'sqlite';
    const res = await post({ do: 'site', editorUrl: location.origin + folder, siteUrl: $('site-url').value.trim(), site, database });
    setBusy(false);
    if (!res.ok) {
      status('');
      $('site-error').textContent = res.message || words('page.site.failed');
      if (String(res.reason || '').startsWith('site-url')) $('site-url').focus();
      return;
    }
    status('');
    siteAnyway = false;
    show('install');
    install(res.progress);
  });

  function task(id, value) { $('t-' + id).dataset.state = value; }
  // A failure: try again from where it stopped. A notice (the site's address): most often a typo,
  // so choosing again comes first; going on anyway is there too.
  function problem(message, kind) {
    const notice = kind === 'notice';
    const first = notice ? $('install-resite') : $('install-retry');
    $('install-message').textContent = message;
    $('install-problem').className = 'problem' + (notice ? ' notice' : '');
    $('install-retry').textContent = notice ? words('page.retry.notice') : words('page.retry');
    $('install-anyway').hidden = !notice;
    for (const b of [$('install-retry'), $('install-resite')]) b.classList.toggle('primary', b === first);
    first.parentElement.prepend(first);
    $('install-problem').hidden = false;
    status('');
    first.focus();
  }

  async function install(p) {
    if (busy) return;
    setBusy(true);
    $('install-problem').hidden = true;
    $('db-form').hidden = true;
    $('install-where').textContent = p.inside
      ? words('page.where.inside', { url: p.siteUrl, site: p.site })
      : words('page.where.outside', { url: p.siteUrl, site: p.site });
    try { await steps(p); } finally { setBusy(false); }
  }

  async function steps(p) {
    const stages = ['check', 'extract', 'configure', 'activate'];
    let at = stages.indexOf(p.stage);
    stages.forEach((s, i) => task(s, i < at ? 'done' : ''));
    if (p.stage === 'check') {
      task('check', 'doing');
      status(words('page.diagnosing'));
      const q = p.probes;
      const seen = {
        control: await readsMark(q.control, q.controlMark),
        editor: await readsMark(q.editor, q.editorMark),
        deny: await refused(q.deny),
        site: await readsMark(q.site, q.siteMark),
        siteScript: await refused(q.siteScript),
        home: q.home ? await refused(q.home) : true,
        image: await loads(q.image),
        siteAnyway,
      };
      const res = await post(Object.assign({ do: 'checked' }, seen));
      if (!res.ok) { task('check', res.reason === 'site-image' ? '' : 'failed'); problem(res.message, res.reason === 'site-image' ? 'notice' : ''); return; }
      task('check', 'done');
    }
    if (['check', 'extract'].includes(p.stage)) {
      task('extract', 'doing');
      status(words('page.extracting'));
      $('extract-progress').hidden = false;
      // Never asking for ever: five answers in a row with no more files in place stop here.
      let last = -1;
      let still = 0;
      for (;;) {
        const res = await post({ do: 'extract' });
        if (!res.ok) { task('extract', 'failed'); problem(res.message); return; }
        $('extract-progress').max = res.total;
        $('extract-progress').value = res.have;
        $('extract-count').textContent = words('page.extracting.count', { have: res.have, total: res.total });
        if (res.done) break;
        still = res.have > last ? 0 : still + 1;
        last = Math.max(last, res.have);
        if (still >= 5) {
          task('extract', 'failed');
          problem(words('page.extracting.stuck'));
          return;
        }
      }
      task('extract', 'done');
    }
    if (p.stage !== 'activate') {
      // MySQL's settings are asked for here every time: they are never kept on the server but in
      // settings.php, written once the server has checked them (mysql.md §4.1).
      if (p.database === 'mysql') { askDatabase(); return; }
      task('configure', 'doing');
      status(words('page.configuring'));
      const res = await post({ do: 'configure' });
      if (!res.ok) { task('configure', 'failed'); problem(res.message); return; }
      task('configure', 'done');
    }
    await activate();
  }

  function askDatabase() {
    task('configure', 'doing');
    status('');
    $('db-error').textContent = '';
    $('db-form').hidden = false;
    $('h-db').focus();
  }

  // The fields a refusal is about, to go back to.
  const dbFields = { 'db-host': 'db-host', 'db-unreachable': 'db-host', 'db-port': 'db-port', 'db-name': 'db-name', 'db-no-database': 'db-name', 'db-user': 'db-user', 'db-auth': 'db-user', 'db-password': 'db-password', 'db-prefix': 'db-prefix', 'db-in-use': 'db-prefix' };
  $('db-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (busy) return;
    $('db-error').textContent = '';
    const missing = { 'db-host': words('page.db.host.missing'), 'db-name': words('page.db.name.missing'), 'db-user': words('page.db.user.missing'), 'db-password': words('page.db.password.missing') };
    for (const [id, said] of Object.entries(missing)) {
      if (!$(id).value.trim()) { $('db-error').textContent = said; $(id).focus(); return; }
    }
    setBusy(true);
    $('db-go').disabled = true;
    status(words('page.db.connecting'));
    const database = { host: $('db-host').value.trim(), port: $('db-port').value.trim(), name: $('db-name').value.trim(), user: $('db-user').value.trim(), password: $('db-password').value, prefix: $('db-prefix').value.trim() };
    const res = await post({ do: 'configure', database });
    $('db-go').disabled = false;
    if (!res.ok) {
      setBusy(false);
      status('');
      if (String(res.reason || '').startsWith('db-')) {
        $('db-error').textContent = res.message || words('page.db.failed');
        const at = dbFields[res.reason];
        if (at === 'db-port' || at === 'db-prefix') $('db-more').open = true;
        if (at) $(at).focus();
        return;
      }
      $('db-form').hidden = true;
      task('configure', 'failed');
      problem(res.message);
      return;
    }
    $('db-password').value = '';
    $('db-form').hidden = true;
    task('configure', 'done');
    try { await activate(); } finally { setBusy(false); }
  });

  async function activate() {
    task('activate', 'doing');
    status(words('page.activating'));
    let seen = 0;
    try { seen = (await fetch(`${folder}index.php?${unique()}`, { cache: 'no-store', credentials: 'omit' })).status; } catch (e) { seen = 0; }
    const res = await post({ do: 'activate', preflight: seen });
    if (!res.ok) { task('activate', 'failed'); problem(res.message); return; }
    task('activate', 'done');
    await done(res);
  }

  async function done(res) {
    // For setup.html in this tab, with the time: it takes it only within minutes, and it goes when this
    // page is left for anything but setup.html (installer.md §10).
    try { sessionStorage.setItem(handOver, JSON.stringify({ passphrase: res.passphrase, at: Date.now() })); } catch (e) { /* shown below instead */ }
    // Only a plain click leaves this tab for setup.html; with Ctrl, Shift, ⌘ or Alt the link opens
    // elsewhere and this tab, left later, keeps nothing.
    $('to-setup').addEventListener('click', (e) => {
      toSetup = e.button === 0 && !e.ctrlKey && !e.shiftKey && !e.metaKey && !e.altKey;
    });
    addEventListener('pagehide', () => {
      if (!toSetup) {
        try { sessionStorage.removeItem(handOver); } catch (e) { /* nothing kept */ }
      }
    });
    $('passphrase').textContent = res.passphrase;
    $('to-setup').href = folder + res.setup;
    const notes = [];
    notes.push(res.selfDeleted ? words('page.done.deleted') : words('page.done.left'));
    if (res.settingsOpen) notes.push(words('page.done.settings-open'));
    let answers = false;
    try {
      const ping = await fetch(folder + res.ping, { cache: 'no-store' });
      const body = await ping.json();
      answers = body.ok === true;
    } catch (e) { answers = false; }
    if (!answers) notes.push(words('page.done.silent'));
    $('done-notes').replaceChildren(...notes.map((t) => Object.assign(document.createElement('li'), { textContent: t })));
    state.proven = false;
    status('');
    show('done');
  }

  $('install-retry').addEventListener('click', async () => {
    const res = await post({ do: 'state' });
    if (!res.ok || !res.proven) { load(); return; }
    state = res;
    // Started again from another tab meanwhile: back to the site's place.
    if (res.progress.stage === 'site') { renderSites(); show('site'); return; }
    install(res.progress);
  });
  $('install-anyway').addEventListener('click', () => { siteAnyway = true; $('install-retry').click(); });
  $('install-resite').addEventListener('click', async () => {
    renderSites();
    show('site');
  });
  $('restart').addEventListener('click', async () => {
    if (busy || loading || !confirm(words('page.restart.ask'))) return;
    const res = await post({ do: 'reset' });
    if (!res.ok) { status(res.message || words('page.restart.failed'), 'error'); return; }
    $('site-url').value = '';
    $('db-password').value = '';
    load();
  });

  load();
})();
</script>
</body>
</html>
HTML;
    $table = wgi_table();
    echo strtr($page, array(
        '@NONCE@' => $nonce,
        '@WORDS@' => wgi_page_words(),
        '@NO-SCRIPTS-JA@' => wgi_h($table['page.no-scripts'][0]),
        '@NO-SCRIPTS-EN@' => wgi_h($table['page.no-scripts'][1]),
    ));
}

__halt_compiler();
