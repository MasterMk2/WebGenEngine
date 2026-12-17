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
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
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
    wgi_plain_page(200, 'PHP のバージョンを切り替えてください', array(
        'このサーバーの PHP は ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' です。WebGenEngine には PHP 8.3 以上が必要です。',
        'サーバーの管理画面で、このドメインの PHP のバージョンを 8.3 以上に切り替えてから、このページを再読み込みしてください。',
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
    // Read before the checks: wge_check_ini tries set_time_limit, which changes it.
    $limited = (int)ini_get('max_execution_time') > 0;
    $rows = array();
    foreach (array('wge_check_extensions', 'wge_check_ini', 'wge_check_outbound') as $check) {
        try {
            $check($rows);
        } catch (Throwable $e) {
            wge_add($rows, '診断の失敗', $check, 'warn', get_class($e));
        }
    }
    return wgi_notices($rows, $limited);
}

// The rows of the checks (wge_add's: group, item, status, value, ...) as the page's notices, each
// {id, state 'warn', title, fix}. $limited: this server stops PHP after a time of its own.
function wgi_notices($rows, $limited)
{
    $rows = array_values(array_filter($rows, function ($row) {
        return is_array($row) && isset($row['group'], $row['item'], $row['status'], $row['value'])
            && is_string($row['group']) && is_string($row['item']) && is_string($row['status']);
    }));
    $by = array();
    foreach ($rows as $row) {
        $by[$row['group'] . "\n" . $row['item']] = $row;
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
    // upload through $_FILES, has its own stand-in for sodium, and so on).
    $known = array(
        '拡張' => array('mbstring', 'json', 'dom', 'xmlreader', 'fileinfo', 'sodium', 'openssl', 'curl', 'zip', 'phar', 'zlib', 'intl', 'exif', 'iconv', 'アーカイブの展開'),
        'PHP の設定' => array('memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size', 'max_file_uploads', 'file_uploads', 'memory_limit を実行中に上げられるか', 'set_time_limit で延ばせるか'),
        '外部通信' => array('HTTPS（PHP のストリーム）', 'HTTPS（curl）'),
    );
    $missing = array();
    foreach (array('xmlreader', 'dom') as $item) {
        if ($status('拡張', $item) === 'ng') {
            $missing[] = $item;
        }
    }
    if ($missing !== array()) {
        $add('diag-wxr', 'WordPress からのインポートが使えません',
            'このサーバーの PHP には、WordPress のエクスポートファイルを読む機能がありません。WordPress から移行する場合は、サーバーの管理画面で PHP の拡張機能を確認するか、サーバー会社に相談してください（詳細: PHP の拡張 ' . implode('・', $missing) . '）。');
    }
    if (in_array($status('拡張', 'openssl'), array('warn', 'ng'), true)) {
        $add('diag-openssl', 'パスキーや外部のアカウントでのログインが使えません',
            'このサーバーの PHP には、暗号化の機能がありません。パスキー、外部のアカウントでのログイン、外部のメールサーバー（SMTP）を経由した送信が使えません。使う場合は、サーバーの管理画面で PHP の拡張機能を確認するか、サーバー会社に相談してください（詳細: PHP の拡張 openssl）。');
    }
    if ($status('PHP の設定', 'memory_limit') === 'warn') {
        $add('diag-memory', 'PHP のメモリの上限が小さめです',
            'WordPress からのインポートなど、大きなデータを扱う処理が途中で止まることがあります。サーバーの管理画面で変更できる場合は、128M 以上にしてください（設定名: memory_limit、現在の値: ' . $value('PHP の設定', 'memory_limit') . '）。');
    }
    if ($status('PHP の設定', 'max_execution_time') === 'warn') {
        $add('diag-time', 'PHP の処理時間の上限が短めです',
            '大きなインポートなど、時間のかかる処理が途中で止まることがあります。サーバーの管理画面で変更できる場合は、30 秒以上にしてください（設定名: max_execution_time、現在の値: ' . $value('PHP の設定', 'max_execution_time') . '）。');
    }
    if ($limited && $status('PHP の設定', 'set_time_limit で延ばせるか') === 'warn') {
        $add('diag-extend', '処理時間の上限を延ばせません',
            '大きなバックアップのダウンロードや大きなインポートが、途中で止まることがあります。止まる場合は、サーバー会社に相談してください（詳細: set_time_limit）。');
    }
    // WebGenEngine's updates go by curl where there is curl, else by PHP's streams (Updates).
    $curl = $status('外部通信', 'HTTPS（curl）');
    $outbound = null;
    if ($curl === 'warn') {
        $outbound = 'curl: ' . $value('外部通信', 'HTTPS（curl）');
    } elseif ($curl === 'info' && $status('外部通信', 'HTTPS（PHP のストリーム）') === 'warn') {
        $outbound = 'PHP のストリーム: ' . $value('外部通信', 'HTTPS（PHP のストリーム）');
    }
    if ($outbound !== null) {
        $add('diag-outbound', '外部のサーバーに接続できませんでした',
            '自動更新が使えない可能性があります。その場合、新しい版は、リリースの 2 つのファイルをデータのフォルダに FTP で置いて更新します（詳細: wge-update.json と wge-update-<版>.zip を data/updates/inbox/ に置く）。自動更新を使う場合は、外部への接続が許されているかをサーバー会社に確認してください（詳細: ' . $outbound . '）。');
    }
    // Whatever else warns: said as it is.
    foreach ($rows as $row) {
        if (($row['status'] !== 'warn' && $row['status'] !== 'ng')
            || (isset($known[$row['group']]) && in_array($row['item'], $known[$row['group']], true))) {
            continue;
        }
        $add('diag-other', 'サーバーの診断で注意が見つかりました',
            '設置は続けられます。気になる場合は、サーバー会社に相談してください（詳細: ' . wgi_cut($row['group'] . '・' . $row['item'] . ': ' . $row['value']) . '）。');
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
        wgi_refuse(405, 'method', 'このページは、ブラウザで開いて使います。');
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
    wgi_plain_page(410, 'WebGenEngine は設置済みです', array(
        'このフォルダには、すでに WebGenEngine が設置されています。インストーラーは何もしません。',
        $deleted ? 'このインストーラーのファイルは削除しました。' : 'このインストーラーのファイルは不要です。FTP で削除してください。',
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
        ? 'このファイルには WebGenEngine の本体が入っていません。配布されたインストーラー（tools/build-installer.php で作ったもの）を使ってください。'
        : 'インストーラーのファイルが壊れています（アップロードが途中で切れた可能性があります）。もう一度アップロードしてください。';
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
        $checks[] = wgi_check('sqlite', 'ok', 'データベース（SQLite）', '');
    } elseif ($mysql) {
        $checks[] = wgi_check('sqlite', 'warn', $sqlite === 'old' ? 'SQLite のバージョンが古いため、MySQL・MariaDB を使います' : 'SQLite が使えないため、MySQL・MariaDB を使います', '設置の途中で、サーバーの管理画面でデータベースを作成してください（手順はその段で案内します）。');
    } elseif ($sqlite === 'old') {
        $checks[] = wgi_check('sqlite', 'ng', 'データベース（SQLite）のバージョンが古すぎます', 'SQLite ' . WGE_MIN_SQLITE . ' 以上が必要です。サーバー会社に確認してください。');
    } else {
        $checks[] = wgi_check('sqlite', 'ng', 'データベース（SQLite）が使えません', WGE_MYSQL ? 'SQLite か、MySQL・MariaDB に接続する機能（pdo_mysql）のどちらかが必要です。サーバーの管理画面で PHP のバージョンを切り替えると使える場合があります。' : 'いまの WebGenEngine は SQLite が必要です。サーバーの管理画面で PHP のバージョンを切り替えると使える場合があります。');
    }
    $checks[] = extension_loaded('mbstring')
        ? wgi_check('mbstring', 'ok', '日本語の処理（mbstring）', '')
        : wgi_check('mbstring', 'ng', '日本語の処理に必要な機能（mbstring）がありません', 'サーバーの管理画面で PHP の拡張機能を確認するか、サーバー会社に確認してください。');
    $checks[] = function_exists('gzinflate')
        ? wgi_check('zlib', 'ok', 'ファイルの展開（zlib）', '')
        : wgi_check('zlib', 'ng', 'ファイルを展開する機能（zlib）がありません', 'このサーバーではインストーラーを使えません。下の「代わりの方法」で設置してください。');
    $missing = array();
    foreach (array('mkdir', 'rename', 'unlink', 'rmdir', 'file_put_contents', 'fopen', 'flock', 'scandir', 'realpath', 'random_bytes', 'hash_file') as $fn) {
        if (!function_exists($fn)) {
            $missing[] = $fn;
        }
    }
    if ($missing !== array()) {
        $checks[] = wgi_check('functions', 'ng', 'ファイルを操作する機能が無効にされています', 'サーバー会社に確認してください（' . implode('、', $missing) . '）。');
    }
    $kit = wgi_kit();
    $checks[] = is_string($kit)
        ? wgi_check('kit', 'ng', $kit === 'empty' ? 'インストーラーに本体が入っていません' : 'インストーラーのファイルが壊れています', wgi_kit_message($kit))
        : wgi_check('kit', 'ok', 'インストーラーのファイル（' . count($kit['files']) . ' 個の照合）', '');

    $dir = wgi_dir();
    if (!is_writable($dir)) {
        $checks[] = wgi_check('writable', 'ng', 'このフォルダにファイルを書き込めません', 'FTP でこのフォルダの権限（パーミッション）を 755 にするか、サーバー会社に確認してください。');
    } else {
        $checks[] = wgi_check('writable', 'ok', 'このフォルダへの書き込み', '');
    }
    // WebGenEngine's index.php before the switch: left by a setting up that stopped; not in the way.
    if (is_file($dir . '/index.php') && !wgi_index_is_ours()) {
        $checks[] = wgi_check('index', 'ng', 'このフォルダには、すでに index.php があります', 'ほかのソフトが入っているフォルダには設置できません。サブドメインの公開フォルダか、新しく作った空のフォルダ（例: cms）にインストーラーを置き直してください。');
    }
    $others = wgi_others();
    if ($others !== array()) {
        $names = $proven ? '：' . implode('、', array_slice($others, 0, 5)) . (count($others) > 5 ? ' ほか' : '') : '';
        $checks[] = wgi_check('others', 'ng', 'このフォルダには、ほかのファイルがあります（' . count($others) . ' 件' . $names . '）',
            '編集画面はフォルダ全体を使うため、ほかのソフトやページは動かなくなります。サブドメインの公開フォルダか、新しく作った空のフォルダ（例: cms）にインストーラーを置き直してください。');
    }
    if (function_exists('disk_free_space')) {
        $free = @disk_free_space($dir);
        if (is_float($free) && $free < 20 * 1024 * 1024) {
            $checks[] = wgi_check('space', 'warn', 'サーバーの空き容量が少ない可能性があります', 'WebGenEngine の本体だけで約 2MB、サイトの写真などでさらに使います。サーバーの管理画面で容量を確認してください。');
        }
    }
    if (!wgi_owner_known()) {
        $checks[] = wgi_check('owner', 'warn', 'フォルダの持ち主を確かめられません', 'このサーバーでは、ファイルの持ち主を調べる機能（fileowner）が無効です。安全のため、WebGenEngine のフォルダは編集画面のフォルダの中に置き、ブラウザから読み取れないことを確かめます。公開サイトのフォルダは、自分のアカウントのものを選んでください。');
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
    return $path === $base ? '（基準のフォルダ）' : substr($path, strlen(rtrim($base, '/')) + 1);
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
        $note = $real === $webroot ? 'このアドレスのトップのフォルダ' : ($up !== array() && $real === $up[0] ? '編集画面のフォルダの 1 つ上' : '');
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
        wgi_refuse(403, 'request', 'このページからの操作ではないため、受け付けませんでした。');
        return;
    }
    $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    $raw = $length > WGE_MAX_BODY ? false : file_get_contents('php://input', false, null, 0, WGE_MAX_BODY + 1);
    if (!is_string($raw) || strlen($raw) > WGE_MAX_BODY) {
        wgi_refuse(413, 'too-large', '送られた内容が大きすぎます。');
        return;
    }
    $in = json_decode($raw, true);
    if (!is_array($in) || !isset($in['do']) || !is_string($in['do'])) {
        wgi_refuse(400, 'bad-request', '操作の形が正しくありません。');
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
        wgi_refuse(403, 'not-proven', 'FTP でのファイル名の変更が確認できていないため、続けられません。画面の最初からやり直してください。');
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
        wgi_refuse(400, 'bad-request', '操作の形が正しくありません。');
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
        wgi_refuse(500, 'unwritable', 'このフォルダにファイルを書き込めません。FTP でフォルダの権限（パーミッション）を確認してください。');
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
        wgi_refuse(409, 'stale', $left
            ? '前回の設置の状態を記録したファイル（' . basename($file) . '）を削除できませんでした。FTP でこのファイルを削除してから、画面を再読み込みしてください。'
            : 'ほかの画面での操作で、設置の状態が変わりました。画面を再読み込みしてください。');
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
    $p = array('siteUrl' => $state['siteUrl'], 'site' => $state['siteLabel'], 'inside' => $state['home']['inside'], 'database' => wgi_state_database($state));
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
    $form = '公開サイトのアドレスは「https://」で始まる形で入力してください（例: https://example.com/）。'
        . (wgi_local(wgi_host()) ? 'このパソコンの中で試すときは「http://localhost」なども使えます。' : '');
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
        return array('site-url-http', '公開サイトのアドレスに「http://」は使えません。「https://」で始まるアドレスを入力してください（サーバーの管理画面で、そのドメインの SSL を有効にします）。');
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
        return array('site-url-editor', '公開サイトのアドレスに、編集画面のアドレス（' . $editorUrl . '）やその下は使えません。そこは編集画面が使うため、公開サイトが表示されません。公開サイトのアドレス（例: https://example.com/）を入力してください。');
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
            return array('site-choice', '選んだフォルダが見つかりません。画面を再読み込みして、選び直してください。');
        }
    } elseif (is_array($pick) && isset($pick['path']) && is_string($pick['path'])) {
        $rel = rtrim($pick['path'], '/');
        $plain = strlen($rel) <= 200 && preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#D', $rel) === 1;
        foreach ($plain ? explode('/', $rel) : array() as $name) {
            $plain = $plain && $name !== '.' && $name !== '..';
        }
        if (!$plain) {
            return array('site-path', 'フォルダは、基準のフォルダからの場所を、英数字と「.」「_」「-」の名前を「/」でつないで入力してください（「..」や「/」で始まる場所は使えません）。');
        }
        $joined = rtrim(wgi_base(), '/') . '/' . $rel;
        $real = realpath($joined);
        if ($real === false || !is_dir($real)) {
            return array('site-missing', 'そのフォルダが見つかりません。');
        }
        if ($real !== $joined) {
            return array('site-link', 'そのフォルダは、別の場所へのリンクを通っています。実際のフォルダの場所を入力してください。');
        }
        $dir = $real;
    } else {
        return array('site-choice', '公開サイトのフォルダを選んでください。');
    }
    if (wgi_inside($dir, wgi_dir())) {
        return array('site-editor', '公開サイトのフォルダに、編集画面のフォルダ（このフォルダ）やその中は使えません。');
    }
    if (wgi_state_home_of($dir)) {
        return array('site-editor', '公開サイトのフォルダに、WebGenEngine のフォルダは使えません。');
    }
    if (!is_writable($dir)) {
        return array('site-unwritable', 'そのフォルダには書き込めません。FTP でフォルダの権限（パーミッション）を確認してください。');
    }
    if (!wgi_ours($dir)) {
        return array('site-owner', 'そのフォルダは、このインストーラーを置いたアカウントのものではありません。自分のアカウントの公開フォルダを選んでください。');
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
        return wgi_fail(409, 'checks', 'このサーバーには、まだ足りないものがあります。画面を再読み込みして、確認の結果を見てください。', $state);
    }
    $editorUrl = wgi_editor_url(isset($in['editorUrl']) ? $in['editorUrl'] : null);
    if ($editorUrl === null) {
        return wgi_fail(400, 'editor-url', 'このページは https:// で始まるアドレスで開いてください（サーバーの管理画面で SSL を有効にします）。', $state);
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
        return wgi_fail(400, 'bad-request', '操作の形が正しくありません。', $state);
    }
    if ($database === 'mysql' && !WGE_MYSQL) {
        return wgi_fail(409, 'db-not-yet', wgi_db_not_yet(), $state);
    }
    // SQLite where this server has none (or too old): MySQL is the only choice (mysql.md §4.1, 1).
    if ($database === 'sqlite' && wgi_sqlite() !== 'ok') {
        return wgi_fail(409, 'db-no-sqlite', 'このサーバーでは SQLite が使えません。データベースに MySQL・MariaDB を選んでください。', $state);
    }
    // A choice made again starts again from here.
    wgi_clean($state);
    wgi_clean_others();
    $home = wgi_make_home($siteDir, $kit);
    if ($home === null) {
        return wgi_fail(507, 'unwritable', 'WebGenEngine のフォルダを作れませんでした。容量が足りないか、書き込みが許されていない可能性があります。', array());
    }
    $state = array(
        'editorUrl' => $editorUrl,
        'siteUrl' => $siteUrl,
        'siteDir' => $siteDir,
        'siteLabel' => wgi_label($siteDir),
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
        return wgi_fail(507, 'unwritable', '確認用のファイルを書き込めませんでした。容量が足りないか、書き込みが許されていない可能性があります。', array());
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
        return wgi_fail(409, 'no-site', '公開サイトの場所から選び直してください。', $state);
    }
    if (!empty($state['checked'])) {
        return array(200, array('ok' => true, 'progress' => wgi_progress($state)), $state);
    }
    $saw = function ($key) use ($in) {
        return isset($in[$key]) && $in[$key] === true;
    };
    if (!$saw('control')) {
        return wgi_fail(409, 'control', 'インストーラーと同じフォルダに置いた確認用のファイルを、ブラウザから表示できませんでした。このアドレスが、インストーラーを置いたフォルダを表示していない可能性があります。サーバーの管理画面で、ドメインと公開フォルダの対応を確認してください。', $state);
    }
    if (!$saw('editor')) {
        return wgi_fail(409, 'editor', 'このサーバーでは、編集画面に必要な .htaccess の設定（URL の書き換え）が使えないか、エラーになりました。サーバー会社に、.htaccess で mod_rewrite が使えるか確認してください。', $state);
    }
    if (!$saw('deny')) {
        return wgi_fail(409, 'deny', '.htaccess でファイルを読み取れないようにする設定が効きませんでした。このサーバーでは、WebGenEngine のデータを安全に置けません。サーバー会社に、.htaccess が使えるか確認してください。', $state);
    }
    if (!$saw('site')) {
        return wgi_fail(409, 'site-block', '公開サイト用の .htaccess の設定がエラーになりました。サーバー会社に、.htaccess で Options・FilesMatch・Header が使えるか確認してください。', $state);
    }
    if (!$saw('siteScript')) {
        return wgi_fail(409, 'site-script', '公開サイト用の .htaccess で、PHP などのスクリプトを止める設定が効きませんでした。このサーバーでは、公開サイトのフォルダに置かれたスクリプトが動いてしまいます。サーバー会社に、.htaccess で FilesMatch と Require が使えるか確認してください。', $state);
    }
    if ($state['home']['inside'] && !$saw('home')) {
        return wgi_fail(409, 'home', '公開フォルダの中に置いた WebGenEngine のフォルダが、ブラウザから読み取れる状態です。このサーバーでは、WebGenEngine のデータを安全に置けません。', $state);
    }
    if (!$saw('image') && !$saw('siteAnyway')) {
        return wgi_fail(409, 'site-image', '公開サイトのアドレス（' . $state['siteUrl'] . '）で、選んだフォルダのファイルを表示できませんでした。アドレスかフォルダが違う可能性があります。新しいドメインで、まだ表示の準備ができていない場合は、このまま進めます。', $state);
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
        return wgi_fail(409, 'not-checked', 'サーバーの確認が終わっていません。', $state);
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
        return wgi_fail(409, 'home-gone', 'WebGenEngine のフォルダが見つかりません（ほかの画面で「最初からやり直す」を押した可能性があります）。「最初からやり直す」で始め直してください。', $state);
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
            return wgi_fail(507, 'write', 'ファイルを書き込めませんでした。容量が足りないか、書き込みが許されていない可能性があります。容量を空けてから「続きから試す」を押してください。', $state);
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
        return wgi_fail(507, 'write', '展開したファイルを所定の場所に移せませんでした。「続きから試す」を押してください。', $state);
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
        return wgi_fail(409, 'not-extracted', 'ファイルの展開が終わっていません。', $state);
    }
    $home = $state['home']['dir'];
    if (!wgi_home_ready($home)) {
        return wgi_fail(409, 'home-gone', 'WebGenEngine のフォルダが見つかりません（ほかの画面で「最初からやり直す」を押した可能性があります）。「最初からやり直す」で始め直してください。', $state);
    }
    foreach (wgi_packages($kit) as $rel => $entry) {
        if (!wgi_same($home . '/packages/' . $rel, $entry)) {
            $state['extracted'] = false;
            return wgi_fail(409, 'changed', '展開したファイルが変わっています。もう一度展開します。', $state);
        }
    }
    // The editor's own rule for its address (standalone.md §8.5): no second one to drift apart.
    require_once $home . '/packages/server/Standalone.php';
    if (\WebGenEngine\Server\Standalone::editorAt($state['editorUrl']) === null) {
        return wgi_fail(409, 'editor-url', '編集画面のアドレスが WebGenEngine の決まりに合いません（https:// で始まるアドレスで開いてください。最後が「e/名前」のフォルダには置けません）。', $state);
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
        return wgi_fail(400, 'bad-request', '操作の形が正しくありません。', $state);
    }
    $settings = wgi_settings((string) wgi_kit_file($kit, 'home/settings.php'), array('editorUrl' => $state['editorUrl'], 'siteUrl' => $state['siteUrl'], 'siteDir' => $state['siteDir']), $database);
    $index = wgi_index((string) wgi_kit_file($kit, 'public/index.php'), $kit['homeMark'], str_repeat('../', $state['home']['up']) . basename($home));
    if ($settings === null || $index === null) {
        return wgi_fail(409, 'kit', wgi_kit_message('broken'), $state);
    }
    if (is_file(wgi_dir() . '/index.php') && !wgi_index_is_ours()) {
        return wgi_fail(409, 'index', 'このフォルダに、ほかの index.php が置かれました。取り除いてから、もう一度試してください。', $state);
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
            return wgi_fail(507, 'write', 'ファイルを書き込めませんでした。「続きから試す」を押してください。', $state);
        }
    }
    $passphrase = bin2hex(random_bytes(16));
    // With MySQL's password in it, settings.php is its owner's alone on every server (wgi_write_secret);
    // where 0600 could not be made, the screen says so (settingsOpen).
    $wroteSettings = $database === null ? wgi_write_whole($home . '/settings.php', $settings, true) : wgi_write_secret($home . '/settings.php', $settings);
    if (!$wroteSettings || !wgi_write_whole($home . '/data/first-admin.txt', $passphrase . "\n", true)
        || !wgi_write_whole(wgi_dir() . '/index.php', $index)) {
        return wgi_fail(507, 'write', '設定のファイルを書き込めませんでした。「続きから試す」を押してください。', $state);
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
    return 'このバージョンの WebGenEngine では、MySQL・MariaDB はまだ使えません。データベースは SQLite を選んでください。';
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
        return wgi_db_no(400, 'db-missing', 'データベースの情報を入力してください。');
    }
    // The port as a number or its digits: anything else (1e300, true, a list) is refused, never taken for the default.
    if (isset($value['port']) && !is_string($value['port']) && !is_int($value['port'])) {
        return wgi_db_no(400, 'db-port', 'ポートは 1〜65535 の数字で入力してください（通常は 3306 のままで構いません）。');
    }
    $text = array();
    foreach (array('host', 'port', 'name', 'user', 'prefix') as $key) {
        $text[$key] = isset($value[$key]) && (is_string($value[$key]) || is_int($value[$key])) ? trim((string) $value[$key]) : '';
    }
    // The password as it was typed: spaces at its ends may be part of it.
    $password = isset($value['password']) && is_string($value['password']) ? $value['password'] : '';
    $host = $text['host'];
    if ($host === '') {
        return wgi_db_no(400, 'db-host', 'ホスト名を入力してください（サーバーの管理画面に表示されるホスト名です。例: localhost）。');
    }
    if (preg_match('/^[A-Za-z0-9._-]+:[0-9]+$/D', $host) === 1) {
        return wgi_db_no(400, 'db-host', 'ホスト名にはポート番号を付けずに入力し、ポートは「詳細な設定」の「ポート」に入力してください。');
    }
    if (strlen($host) > 255 || preg_match('/^[A-Za-z0-9._-]+$/D', $host) !== 1) {
        return wgi_db_no(400, 'db-host', 'ホスト名に使えない文字が含まれています。サーバーの管理画面に表示されるホスト名を、そのまま入力してください。');
    }
    $port = $text['port'] === '' ? 3306 : (preg_match('/^[0-9]{1,5}$/D', $text['port']) === 1 ? (int) $text['port'] : 0);
    if ($port < 1 || $port > 65535) {
        return wgi_db_no(400, 'db-port', 'ポートは 1〜65535 の数字で入力してください（通常は 3306 のままで構いません）。');
    }
    $names = array('name' => 'データベース名', 'user' => 'ユーザー名');
    foreach ($names as $key => $words) {
        if ($text[$key] === '') {
            return wgi_db_no(400, 'db-' . $key, $words . 'を入力してください。');
        }
        // As the server's admin page shows them: no spaces, nothing that would end the connection's settings.
        if (strlen($text[$key]) > 80 || preg_match('/[\x00-\x20\x7f;`\'"\\\\]/', $text[$key]) === 1) {
            return wgi_db_no(400, 'db-' . $key, $words . 'に使えない文字が含まれています。サーバーの管理画面に表示される' . $words . 'を、そのまま入力してください。');
        }
    }
    if ($password === '') {
        return wgi_db_no(400, 'db-password', 'パスワードを入力してください。');
    }
    $prefix = $text['prefix'] === '' ? 'wge_' : $text['prefix'];
    if (preg_match('/^[a-z][a-z0-9]{0,11}_$/D', $prefix) !== 1) {
        return wgi_db_no(400, 'db-prefix', 'テーブル接頭辞は、英小文字で始まる英小文字と数字（12 文字まで）のあとに「_」を付けて入力してください（例: wge_）。');
    }
    // The stem of the throwaway prefixes an update's self-check makes its tables with (MysqlDb::THROWAWAY_STEM).
    if (strncmp($prefix, 'wgck', 4) === 0) {
        return wgi_db_no(400, 'db-prefix', 'テーブル接頭辞は「wgck」で始まらないものにしてください（WebGenEngine の更新の確認が使う名前です）。');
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
    $code = isset($result['code']) && is_int($result['code']) && $result['code'] > 0 ? '（エラーコード: ' . $result['code'] . '）' : '';
    $version = wgi_db_version(isset($result['version']) && is_string($result['version']) ? $result['version'] : '');
    $rights = array('drop' => 'DROP', 'create' => 'CREATE', 'references' => 'REFERENCES', 'alter' => 'ALTER', 'index' => 'INDEX', 'write' => 'INSERT', 'update' => 'UPDATE', 'delete' => 'DELETE');
    switch ($reason) {
        case 'no-driver':
            return wgi_db_no(409, 'db-no-driver', 'このサーバーの PHP には、MySQL に接続する機能（pdo_mysql）がありません。「最初からやり直す」で、データベースに SQLite を選んでください。');
        case 'settings':
            return wgi_db_no(400, 'db-settings', 'データベースの情報の形が正しくありません。入力を確認してください。');
        case 'auth':
            return wgi_db_no(409, 'db-auth', 'ユーザー名かパスワードが違うか、このユーザーにはそのデータベースを使う権限がありません。サーバーの管理画面で確認してください。');
        case 'no-database':
            return wgi_db_no(409, 'db-no-database', 'そのデータベース名のデータベースが見つかりません。サーバーの管理画面に表示されるデータベース名を確認してください。');
        case 'unreachable':
            return wgi_db_no(409, 'db-unreachable', 'データベースのサーバーに接続できませんでした。ホスト名とポートが、サーバーの管理画面に表示されるものと同じか確認してください' . $code . '。');
        case 'mysql5':
            return wgi_db_no(409, 'db-mysql5', 'このデータベースのバージョン（' . $version . '）は使えません。サーバーの管理画面で MySQL 8 のデータベースを作成してください（ConoHa WING では、データベースのマイグレーションで移行できます）。');
        case 'old':
            return wgi_db_no(409, 'db-old', 'このデータベースのバージョン（' . $version . '）は使えません。MySQL 8.0.17 以上か MariaDB 10.5 以上のデータベースを使ってください。');
        case 'collation':
            return wgi_db_no(409, 'db-collation', 'このデータベースでは、WebGenEngine が使う照合順序が使えません。サーバー会社に確認してください（詳細: ' . (isset($result['collation']) && is_string($result['collation']) && preg_match('/^[a-z0-9_]{1,64}$/D', $result['collation']) === 1 ? $result['collation'] : 'collation') . '）。');
        case 'innodb':
            return wgi_db_no(409, 'db-innodb', 'このデータベースでは、WebGenEngine が使うストレージエンジン（InnoDB）が使えません。サーバー会社に確認してください。');
        case 'in-use':
            return wgi_db_no(409, 'db-in-use', 'このデータベースには、テーブル接頭辞「' . $prefix . '」で、すでに WebGenEngine のデータがあります。「詳細な設定」で別のテーブル接頭辞（例: wge2_）を入力するか、別のデータベースを使ってください。');
        case 'privileges':
            $step = isset($result['step']) && is_string($result['step']) && isset($rights[$result['step']]) ? $rights[$result['step']] : 'ALL';
            return wgi_db_no(409, 'db-privileges', 'このユーザーには、テーブルの作成・変更・削除などの権限が足りません。サーバーの管理画面で、このユーザーにデータベースのすべての権限を付与してください（詳細: ' . $step . '）。');
        case 'query':
            return wgi_db_no(409, 'db-query', 'データベースの確認の途中でエラーになりました。このユーザーの権限を確認してください' . $code . '。');
        default:
            return wgi_db_no(409, 'db-connect', 'データベースに接続できませんでした。入力を確認し、続くときはサーバー会社に確認してください' . $code . '。');
    }
}

// A server's version as the screen says it: "MySQL 5.7", "MariaDB 10.4"; never the rest of what it says.
function wgi_db_version($said)
{
    if (preg_match('/([0-9]{1,3})\.([0-9]{1,3})/', $said, $m) !== 1) {
        return '不明';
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
        return wgi_fail(409, 'not-configured', '設定の書き込みが終わっていません。', $state);
    }
    $seen = isset($in['preflight']) && is_int($in['preflight']) ? $in['preflight'] : 0;
    if ($seen < 200 || $seen >= 500) {
        @unlink(wgi_dir() . '/index.php');
        $state['configured'] = false;
        return wgi_fail(409, 'preflight', '編集画面の入口が正しく動くことを確認できませんでした（サーバーの応答: ' . $seen . '）。もう一度試しても同じ場合は、最初からやり直してください。', $state);
    }
    $home = $state['home']['dir'];
    require_once $home . '/packages/server/Htaccess.php';
    if (\WebGenEngine\Server\Htaccess::write(wgi_dir(), (string) wgi_kit_file($kit, 'public/.htaccess')) === 'failed') {
        return wgi_fail(409, 'htaccess', 'このフォルダの .htaccess に書き込めませんでした。FTP で .htaccess の権限を確認してから、もう一度試してください。', $state);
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


/* ---------- The page ---------- */

// The page: the same for everyone, with no cookie (the page's first "state" gives it, wgi_post).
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
<title>インストール – WebGenEngine</title>
<style nonce="@NONCE@">
:root { --bg: #f6f7f9; --fg: #1f2328; --muted: #57606a; --line: #d7dbe0; --accent: #0b57d0; --ok: #1a7f37; --warn: #8a5a00; --ng: #c62828; }
* { box-sizing: border-box; }
/* Whatever has the hidden attribute is not shown, whatever its own rule says (label is display: block). */
[hidden] { display: none !important; }
body { margin: 0; background: var(--bg); color: var(--fg); font: 15px/1.7 system-ui, -apple-system, "Segoe UI", "Hiragino Sans", "Noto Sans JP", "Yu Gothic UI", Meiryo, sans-serif; }
header { display: flex; gap: 12px; align-items: baseline; padding: 10px 20px; background: #fff; border-bottom: 1px solid var(--line); }
header span { color: var(--muted); }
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
.choice span { word-break: break-all; }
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
<header><strong>WebGenEngine</strong><span>インストール</span></header>
<main>
  <ol class="steps" aria-label="設置の手順">
    <li data-step="check">環境の確認</li>
    <li data-step="ftp">FTP で確認</li>
    <li data-step="site">公開サイトの場所</li>
    <li data-step="install">設置</li>
    <li data-step="done">管理者の作成</li>
  </ol>
  <p class="status" id="status" role="status" aria-live="polite">確認しています…</p>

  <section id="s-check" hidden aria-labelledby="h-check">
    <h1 id="h-check" tabindex="-1">環境の確認</h1>
    <p id="check-summary"></p>
    <ul class="checks" id="checks"></ul>
    <div class="actions"><button type="button" id="recheck">再確認</button></div>
    <div class="alt" id="alt" hidden>
      <h2>代わりの方法：一式を FTP で置く</h2>
      <p>インストーラーが使えないサーバーでは、WebGenEngine の一式（フォルダ）を FTP で置いて設置できます。一式はリリースのファイルには含まれていないため、PHP 8.3 以上が入ったパソコンで、WebGenEngine のソースコードから作ります。</p>
      <ol>
        <li>WebGenEngine の GitHub のリリースのページから、このインストーラーと同じ版のソースコード（Source code）をダウンロードして展開し、そのフォルダで <code>php tools/build-rental.php 出力先のフォルダ</code> を実行します。</li>
        <li>出力先にできた README.txt の手順で、編集画面のフォルダと WebGenEngine のフォルダを FTP で置き、settings.php に編集画面のアドレス・公開サイトのアドレス・公開サイトのフォルダを書きます。</li>
        <li>WebGenEngine のフォルダの data に first-admin.txt（セットアップ用パスフレーズ）を置き、編集画面のアドレスを開きます。</li>
      </ol>
    </div>
  </section>

  <section id="s-ftp" hidden aria-labelledby="h-ftp">
    <h1 id="h-ftp" tabindex="-1">FTP でファイル名を変更</h1>
    <p>このサーバーにファイルを置ける人だけが設置を続けられるよう、FTP（またはサーバーの管理画面のファイルマネージャー）で、このインストーラーのファイル名を次の名前に変更してください。</p>
    <p class="hint">いまの名前: <span id="current-name"></span></p>
    <div class="name"><code id="new-name"></code><button type="button" id="copy-name">名前をコピー</button></div>
    <p>変更したら、次のボタンで新しいアドレスを開きます。</p>
    <div class="actions"><button type="button" class="primary" id="open-new">変更後のアドレスを開く</button></div>
    <p class="hint">この名前は、このブラウザ専用です。別のブラウザやスマートフォンで開いた場合は、そちらに表示された名前に変更してください。</p>
  </section>

  <section id="s-site" hidden aria-labelledby="h-site">
    <h1 id="h-site" tabindex="-1">公開サイトの場所</h1>
    <p>WebGenEngine で作ったページを書き出す、公開サイトのフォルダとアドレスを選びます。</p>
    <div class="problem notice" id="site-warnings" hidden></div>
    <div id="site-diagnosis-area" aria-live="polite">
      <p class="hint" id="site-diagnosing" hidden>サーバーの設定を確認しています…</p>
      <div class="problem notice" id="site-diagnosis" hidden></div>
    </div>
    <p class="problem notice" id="same-origin" hidden>編集画面を、公開サイトと同じアドレスの中（例: /cms）に置いています。できれば、編集画面は別のサブドメイン（例: cms.example.com）に置いてください。公開ページで動くスクリプトが、編集画面に届かなくなります。サブドメインに置き直す場合は、このファイルを削除し、そのサブドメインの公開フォルダに置き直してください。</p>
    <form id="site-form" novalidate>
      <fieldset>
        <legend>公開サイトのフォルダ</legend>
        <p class="hint" id="site-base"></p>
        <div id="site-choices"></div>
        <label class="choice"><input type="radio" name="site" value="other" id="site-other"><span>そのほかのフォルダ（場所を入力）</span></label>
        <label for="site-path" class="sub-label" id="site-path-label" hidden>フォルダの場所</label>
        <input type="text" id="site-path" aria-describedby="site-path-hint" autocomplete="off" spellcheck="false" hidden>
        <p class="hint" id="site-path-hint" hidden>基準のフォルダからの場所を入力します（例: example.com/public_html）。</p>
      </fieldset>
      <label for="site-url">公開サイトのアドレス</label>
      <input type="url" id="site-url" inputmode="url" autocomplete="off" spellcheck="false" aria-describedby="site-url-hint" required>
      <p class="hint" id="site-url-hint">例: https://example.com/ 。選んだフォルダが表示されるアドレスです。</p>
      <fieldset id="db-choice" hidden>
        <legend>データベース</legend>
        <label class="choice"><input type="radio" name="database" value="sqlite" id="db-sqlite" aria-describedby="db-sqlite-note" checked><span>SQLite（このサーバーの中のファイルに保存します。準備は不要です）</span></label>
        <p class="hint" id="db-sqlite-note" hidden>このサーバーでは SQLite が使えないため選べません。</p>
        <label class="choice"><input type="radio" name="database" value="mysql" id="db-mysql" aria-describedby="db-mysql-note"><span>MySQL・MariaDB（サーバーの管理画面で作成したデータベースに保存します）</span></label>
        <p class="hint" id="db-mysql-note" hidden>このサーバーの PHP には、MySQL に接続する機能（pdo_mysql）がないため選べません。</p>
      </fieldset>
      <p class="field-error" id="site-error" role="alert"></p>
      <div class="actions"><button type="submit" class="primary" id="site-go">設置を始める</button></div>
    </form>
  </section>

  <section id="s-install" hidden aria-labelledby="h-install">
    <h1 id="h-install" tabindex="-1">設置</h1>
    <p id="install-where" class="hint"></p>
    <ol class="tasks">
      <li id="t-check">サーバーの設定を確認</li>
      <li id="t-extract">ファイルを展開して照合 <span id="extract-count"></span><progress id="extract-progress" max="1" value="0" hidden></progress></li>
      <li id="t-configure">設定を書き込み</li>
      <li id="t-activate">編集画面に切り替え</li>
    </ol>
    <form id="db-form" novalidate hidden aria-labelledby="h-db">
      <h2 id="h-db" tabindex="-1">データベースの設定</h2>
      <p>サーバーの管理画面で作成した MySQL（または MariaDB）のデータベースに接続します。まだの場合は、先に管理画面でデータベースとユーザーを作成し、ユーザーにそのデータベースのすべての権限を付与してください。</p>
      <details>
        <summary>サーバー会社ごとの作成の手順</summary>
        <dl class="guide">
          <dt>エックスサーバー・シン・レンタルサーバー</dt>
          <dd>サーバーパネルの「MySQL設定」で、データベースの追加、ユーザーの追加、ユーザーへのアクセス権の付与を順に行います。ホスト名は localhost です。<a href="https://www.xserver.ne.jp/manual/man_db_setting.php" target="_blank" rel="noopener noreferrer">エックスサーバーのマニュアル</a>・<a href="https://www.shin-server.jp/support/manual/man_db_setting.php" target="_blank" rel="noopener noreferrer">シン・レンタルサーバーのマニュアル</a></dd>
          <dt>ConoHa WING</dt>
          <dd>コントロールパネルの「サイト管理」→「データベース」でデータベースを作成し、ユーザーを作成するときに接続するデータベースを選びます。ホスト名は mysqlXXX.conoha.ne.jp の形です。MySQL 5.7 のデータベースは使えないため、データベースのマイグレーションで MySQL 8 に移行してください。<a href="https://support.conoha.jp/w/createdatabase/" target="_blank" rel="noopener noreferrer">データベースの作成</a>・<a href="https://support.conoha.jp/w/createdatabaseuser/" target="_blank" rel="noopener noreferrer">ユーザーの作成</a>・<a href="https://support.conoha.jp/w/databasemigration/" target="_blank" rel="noopener noreferrer">マイグレーション</a></dd>
          <dt>ロリポップ！</dt>
          <dd>ユーザー専用ページの「データベース」で作成します。ユーザーはデータベースと一緒に作成されます。ホスト名は mysqlNNN.phy.lolipop.lan の形です。<a href="https://lolipop.jp/manual/blog/wordpress/" target="_blank" rel="noopener noreferrer">作成の手順（WordPress の設置方法の中）</a></dd>
          <dt>さくらのレンタルサーバ</dt>
          <dd>コントロールパネルの「Webサイト/データ」→「データベース」→「新規追加」で作成します。ユーザーはデータベースごとに作成されます。ホスト名は mysql80.（アカウント名）.sakura.ne.jp の形です。<a href="https://help.sakura.ad.jp/rs/2190/" target="_blank" rel="noopener noreferrer">さくらのサポート</a></dd>
          <dt>mixhost</dt>
          <dd>cPanel の「MySQLデータベースウィザード」で、データベース、ユーザー、権限の順に設定します。ホスト名は localhost です。<a href="https://help.mixhost.jp/articles/115003742232" target="_blank" rel="noopener noreferrer">データベースの仕様</a></dd>
          <dt>そのほかのサーバー</dt>
          <dd>MySQL 8.0.17 以上か MariaDB 10.5 以上のデータベースを作成し、ユーザーにそのデータベースのすべての権限を付与してください。</dd>
        </dl>
      </details>
      <label for="db-host">ホスト名</label>
      <input type="text" id="db-host" value="localhost" autocomplete="off" spellcheck="false" aria-describedby="db-host-hint">
      <p class="hint" id="db-host-hint">サーバーの管理画面に表示されるホスト名です。</p>
      <label for="db-name">データベース名</label>
      <input type="text" id="db-name" autocomplete="off" spellcheck="false">
      <label for="db-user">ユーザー名</label>
      <input type="text" id="db-user" autocomplete="off" spellcheck="false">
      <label for="db-password">パスワード</label>
      <input type="password" id="db-password" autocomplete="off">
      <details id="db-more">
        <summary>詳細な設定（ポート・テーブル接頭辞）</summary>
        <label for="db-port">ポート</label>
        <input type="text" id="db-port" value="3306" inputmode="numeric" autocomplete="off" aria-describedby="db-port-hint">
        <p class="hint" id="db-port-hint">通常は 3306 のままで構いません。</p>
        <label for="db-prefix">テーブル接頭辞</label>
        <input type="text" id="db-prefix" value="wge_" autocomplete="off" spellcheck="false" aria-describedby="db-prefix-hint">
        <p class="hint" id="db-prefix-hint">1 つのデータベースをほかのソフトと共有するときに、テーブル名が重ならないよう先頭に付けます（例: wge_）。</p>
      </details>
      <p class="field-error" id="db-error" role="alert"></p>
      <div class="actions"><button type="submit" class="primary" id="db-go">接続を確認して続ける</button></div>
    </form>
    <div id="install-problem" class="problem" hidden>
      <p id="install-message"></p>
      <div class="actions">
        <button type="button" class="primary" id="install-retry">続きから試す</button>
        <button type="button" id="install-anyway" hidden>このまま進む</button>
        <button type="button" id="install-resite">公開サイトの場所を選び直す</button>
      </div>
    </div>
  </section>

  <section id="s-done" hidden aria-labelledby="h-done">
    <h1 id="h-done" tabindex="-1">設置しました</h1>
    <p>次に、最初の管理者を作成します。</p>
    <div class="actions"><a class="button primary" id="to-setup" href="#">管理者を作成する</a></div>
    <ul id="done-notes"></ul>
    <p class="next">このあと、2 段階認証の設定、サイトの種類と名前、定期実行（cron）の登録を、画面の案内に従って行います。</p>
    <details>
      <summary>別のブラウザや端末で続ける場合</summary>
      <p>管理者の作成の画面で、次のセットアップ用パスフレーズを入力します（WebGenEngine のフォルダの data/first-admin.txt にも書かれています）。人に教えないでください。</p>
      <div class="name"><code id="passphrase"></code></div>
    </details>
  </section>

  <p class="footer" id="restart-wrap" hidden><button type="button" class="link" id="restart">最初からやり直す</button></p>
</main>
<script nonce="@NONCE@">
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const here = location.pathname;
  const folder = here.replace(/[^/]*$/, '');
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
  let opened = false;
  let issuedName = '';
  let toSetup = false;
  const handOver = 'wge-setup-passphrase';

  // While a step is under way, "start again" waits: it would take away what the step is writing.
  function setBusy(value) {
    busy = value;
    $('restart').disabled = value;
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
    $('h-' + step).focus();
  }

  async function post(body, url) {
    try {
      const res = await fetch(url || here, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-WGE-Request': '1' }, body: JSON.stringify(body), credentials: 'same-origin', cache: 'no-store' });
      let data = null;
      try { data = await res.json(); } catch (e) { data = null; }
      return Object.assign({ httpStatus: res.status }, data || { ok: false, message: `サーバーから応答がありませんでした（${res.status}）。` });
    } catch (e) {
      return { ok: false, httpStatus: 0, message: 'サーバーに接続できません。接続を確認して、もう一度試してください。' };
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
      all.unshift({ id: 'https', state: 'ng', title: 'https:// で開かれていません', fix: 'サーバーの管理画面で、このドメインの SSL（https）を有効にし、https:// で始まるアドレスで開き直してください。' });
    }
    const label = { ok: 'OK', warn: '注意', ng: '要対応' };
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
    $('check-summary').textContent = ng > 0 ? `設置を始める前に、${ng} 件の対応が必要です。対応したら「再確認」を押してください。` : '設置に必要なものはそろっています。';
    $('alt').hidden = !all.some((c) => ['zlib', 'kit', 'writable', 'functions'].includes(c.id) && c.state === 'ng');
    return ng > 0;
  }

  async function load() {
    status('確認しています…');
    // The first state as the page opens gives this browser its cookie (or keeps the one that renamed
    // the file); a second one finds whether the browser kept it.
    // The name to rename to comes from that first answer only (made from the installer's own cookie);
    // later answers carry none, whatever cookie the browser holds by then (installer.md §5).
    if (!opened) {
      opened = true;
      issuedName = (await post({ do: 'state', fresh: true })).name || '';
    }
    state = await post({ do: 'state' });
    if (!state.ok) { status(state.message || '確認できませんでした。再読み込みしてください。', 'error'); return; }
    // Over http:// the cookie (Secure) never comes back: the checks say why first.
    if (!state.cookie && secure) {
      status('このブラウザでは Cookie が使えないため、続けられません。Cookie を有効にしてから再読み込みしてください。', 'error');
      return;
    }
    status('');
    const blocked = renderChecks(state.checks);
    if (blocked) { show('check'); return; }
    if (!state.proven) {
      if (!issuedName) {
        status('変更後の名前を受け取れませんでした。このページを再読み込みしてください。', 'error');
        return;
      }
      $('current-name').textContent = decodeURIComponent(here.split('/').pop());
      $('new-name').textContent = issuedName;
      show('ftp');
      return;
    }
    const p = state.progress;
    if (p.stage === 'site') { renderSites(); show('site'); return; }
    show('install');
    install(p);
  }

  $('recheck').addEventListener('click', load);

  $('copy-name').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(issuedName); status('名前をコピーしました。'); }
    catch (e) { const r = document.createRange(); r.selectNodeContents($('new-name')); getSelection().removeAllRanges(); getSelection().addRange(r); status('名前を選択しました。コピーしてください。'); }
  });

  $('open-new').addEventListener('click', async () => {
    const next = folder + issuedName;
    const res = await post({ do: 'state' }, next);
    if (res.httpStatus === 404 || !res.ok) {
      status(`まだ名前が変更されていないようです。FTP でファイル名を「${issuedName}」に変更してから、もう一度押してください。`, 'error');
      return;
    }
    if (!res.proven) {
      status('このブラウザで受け取った確認用の情報（Cookie）が変わったため、続けられません。別のタブなどでインストーラーを開き直した可能性があります。このページを再読み込みし、表示される名前に変更し直してください。', 'error');
      return;
    }
    location.href = next;
  });

  async function diagnose() {
    if (diagnosis !== null || diagnosing) return;
    diagnosing = true;
    renderDiagnosis();
    const got = await post({ do: 'diagnose' });
    diagnosing = false;
    diagnosisFailed = !got.ok || !Array.isArray(got.notices);
    diagnosis = diagnosisFailed ? [] : got.notices;
    renderDiagnosis();
  }

  function renderDiagnosis() {
    $('site-diagnosing').textContent = diagnosisFailed ? 'サーバーの設定を確認できませんでした。設置はこのまま続けられます。' : 'サーバーの設定を確認しています…';
    $('site-diagnosing').hidden = !diagnosing && !diagnosisFailed;
    const notices = diagnosis || [];
    $('site-diagnosis').replaceChildren(...notices.map((c) => {
      const p = document.createElement('p');
      p.append(Object.assign(document.createElement('strong'), { textContent: c.title }), document.createTextNode(`　${c.fix}`));
      return p;
    }));
    $('site-diagnosis').hidden = notices.length === 0;
  }

  function renderSites() {
    diagnose();
    const box = $('site-choices');
    box.replaceChildren();
    $('site-base').textContent = `基準のフォルダ: ${state.base}`;
    // What the checks had to say without stopping (the step of checks is passed over when nothing stops).
    const warnings = state.checks.filter((c) => c.state === 'warn');
    $('site-warnings').replaceChildren(...warnings.map((c) => {
      const p = document.createElement('p');
      p.append(Object.assign(document.createElement('strong'), { textContent: c.title }), document.createTextNode(`　${c.fix}`));
      return p;
    }));
    $('site-warnings').hidden = warnings.length === 0;
    $('same-origin').hidden = !state.siteInFolder;
    for (const s of state.sites) {
      const label = Object.assign(document.createElement('label'), { className: 'choice' });
      const input = Object.assign(document.createElement('input'), { type: 'radio', name: 'site', value: s.id, checked: s.id === state.siteDefault });
      label.append(input, Object.assign(document.createElement('span'), { textContent: s.note ? `${s.label}（${s.note}）` : s.label }));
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
    if (busy) return;
    const picked = document.querySelector('input[name="site"]:checked');
    $('site-error').textContent = '';
    if (!picked) { $('site-error').textContent = '公開サイトのフォルダを選んでください。'; return; }
    if (!$('site-url').value.trim()) { $('site-error').textContent = '公開サイトのアドレスを入力してください。'; $('site-url').focus(); return; }
    setBusy(true);
    $('site-go').disabled = true;
    status('準備しています…');
    const site = picked.value === 'other' ? { path: $('site-path').value.trim() } : { id: picked.value };
    const database = $('db-mysql').checked && !$('db-choice').hidden ? 'mysql' : 'sqlite';
    const res = await post({ do: 'site', editorUrl: location.origin + folder, siteUrl: $('site-url').value.trim(), site, database });
    setBusy(false);
    $('site-go').disabled = false;
    if (!res.ok) {
      status('');
      $('site-error').textContent = res.message || '始められませんでした。';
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
    $('install-retry').textContent = notice ? 'もう一度確認' : '続きから試す';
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
    $('install-where').textContent = `公開サイト: ${p.siteUrl}（${p.site}）。WebGenEngine のフォルダは${p.inside ? 'この編集画面のフォルダの中に置き、ブラウザから読み取れないことを確認します。' : '公開フォルダの外に置きます（ほかのサイトの公開フォルダの中に当たる場合も、.htaccess で読み取りを禁止しています）。'}`;
    try { await steps(p); } finally { setBusy(false); }
  }

  async function steps(p) {
    const stages = ['check', 'extract', 'configure', 'activate'];
    let at = stages.indexOf(p.stage);
    stages.forEach((s, i) => task(s, i < at ? 'done' : ''));
    if (p.stage === 'check') {
      task('check', 'doing');
      status('サーバーの設定を確認しています…');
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
      status('ファイルを展開しています…');
      $('extract-progress').hidden = false;
      // Never asking for ever: five answers in a row with no more files in place stop here.
      let last = -1;
      let still = 0;
      for (;;) {
        const res = await post({ do: 'extract' });
        if (!res.ok) { task('extract', 'failed'); problem(res.message); return; }
        $('extract-progress').max = res.total;
        $('extract-progress').value = res.have;
        $('extract-count').textContent = `（${res.have} / ${res.total}）`;
        if (res.done) break;
        still = res.have > last ? 0 : still + 1;
        last = Math.max(last, res.have);
        if (still >= 5) {
          task('extract', 'failed');
          problem('ファイルの展開が進みません。書き込んだファイルが、サーバーで書き換えられている可能性があります。「続きから試す」で再開するか、サーバー会社に確認してください。');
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
      status('設定を書き込んでいます…');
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
    for (const [id, words] of [['db-host', 'ホスト名'], ['db-name', 'データベース名'], ['db-user', 'ユーザー名'], ['db-password', 'パスワード']]) {
      if (!$(id).value.trim()) { $('db-error').textContent = `${words}を入力してください。`; $(id).focus(); return; }
    }
    setBusy(true);
    $('db-go').disabled = true;
    status('データベースに接続して確認しています…');
    const database = { host: $('db-host').value.trim(), port: $('db-port').value.trim(), name: $('db-name').value.trim(), user: $('db-user').value.trim(), password: $('db-password').value, prefix: $('db-prefix').value.trim() };
    const res = await post({ do: 'configure', database });
    $('db-go').disabled = false;
    if (!res.ok) {
      setBusy(false);
      status('');
      if (String(res.reason || '').startsWith('db-')) {
        $('db-error').textContent = res.message || '接続できませんでした。';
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
    status('編集画面に切り替えています…');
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
    notes.push(res.selfDeleted ? 'インストーラーのファイルは削除しました。' : 'インストーラーのファイルを削除できませんでした。FTP で削除してください（このままでも、編集画面の設定で動かないようになっています）。');
    if (res.settingsOpen) notes.push('WebGenEngine のフォルダの settings.php（データベースのパスワードが書かれています）を、持ち主だけが読める状態にできませんでした。FTP で settings.php の権限（パーミッション）を 600 に変更してください。');
    let answers = false;
    try {
      const ping = await fetch(folder + res.ping, { cache: 'no-store' });
      const body = await ping.json();
      answers = body.ok === true;
    } catch (e) { answers = false; }
    if (!answers) notes.push('編集画面から応答がありませんでした。少し待ってから「管理者を作成する」を押してください。開けない場合は、FTP で index.php と .htaccess の「# BEGIN WebGenEngine」から「# END WebGenEngine」までを削除し、インストーラーを置き直してください。');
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
    if (busy || !confirm('途中まで設置したファイルを削除して、最初からやり直しますか？')) return;
    const res = await post({ do: 'reset' });
    if (!res.ok) { status(res.message || 'やり直せませんでした。', 'error'); return; }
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
    echo str_replace('@NONCE@', $nonce, $page);
}

__halt_compiler();
