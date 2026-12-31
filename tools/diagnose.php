<?php
/*
 * WebGenEngine サーバー診断スクリプト
 *
 * レンタルサーバーが WebGenEngine の動作要件を満たすかを調べる。
 * 調べる項目は docs/research/rental-servers-2026-10.md の §5 に対応する。
 *
 * 使い方
 *   1. 下の ACCESS_KEY を、16 文字以上のランダムな文字列に書き換える
 *   2. 調べたいサイトの公開ディレクトリに、FTP などでアップロードする
 *   3. ブラウザでこのファイルを開き、ACCESS_KEY を入力する
 *   4. cron も確かめる場合は、画面の「cron に登録するコマンド」をサーバーの管理画面で登録し、
 *      10 分ほど待ってから再表示する
 *   MySQL・MariaDB を使う場合は、画面の「MySQL・MariaDB の接続を確かめる」に、管理画面で作成したデータベースの
 *      情報を入れる。入力は保存せず、その場で接続して、バージョン・照合順序・InnoDB・権限などを表に足す
 *   5. 「共有用の結果」をコピーして保存する。パス、ホスト名、IP アドレスは伏せてある
 *   6. 終わったら「後片付け」で、テスト用ファイルとこのスクリプトを削除する
 *   画面は日本語と英語。ブラウザの言語に合わせ、画面の右上で切り替えられる
 *
 * How to use (English)
 *   1. Change ACCESS_KEY below to a random string of 16 characters or more.
 *   2. Upload this file, by FTP for example, to the public folder of the site you want to check.
 *   3. Open this file in a browser and enter the ACCESS_KEY. The screens are in English or Japanese
 *      (your browser's language, or the switch at the top right).
 *   4. To check cron too, register the command shown on the screen in your hosting control panel, wait
 *      about 10 minutes, then show the page again.
 *      To use MySQL or MariaDB, enter the database you created in your hosting control panel under "Check a
 *      MySQL or MariaDB connection" on the screen. What you enter is not saved: the script connects there
 *      and then, and adds the version, collation, InnoDB, privileges and more to the table.
 *   5. Copy and save "Results to share". Paths, host names and IP addresses are hidden in it.
 *   6. When you are done, delete the test files and this script with "Clean up".
 *   The script makes a test folder named "wge-diag-(letters and digits)" in the folder it is in. To check
 *   outbound connections, it connects to OUTBOUND_TEST_URL (www.php.net) at most twice each time the page
 *   is shown. It follows no redirect, and nothing of the other server's answer goes into the results.
 *
 * 置いたディレクトリの下に「wge-diag-（英数字）」というテスト用ディレクトリを作る。
 * 外への通信の確認で、OUTBOUND_TEST_URL に 1 ページの表示につき最大 2 回（PHP のストリームと curl で 1 回ずつ）
 * アクセスする。転送（3xx）は追わず、相手の応答の本文は結果に入れない。
 * 古い PHP が選ばれているサイトでも結果を出せるよう、PHP 7.0 で動く書き方にしてある。
 * インストーラー（tools/installer.php）にも、tools/build-installer.php がこの本文を埋め込む。
 * そのため、名前空間と declare は使わず、ファイルの最後に PHP 以外のデータを置かない。関数名は wge_ で始め、
 * 定数名はインストーラーの定数（WGE_ で始まる）と重ならない名前にする。
 */

// 16 文字以上のランダムな文字列に書き換える。空のままでは動かない。
// Change this to a random string of 16 characters or more. The script does not run while it is empty.
const ACCESS_KEY = '';

// 外への HTTPS 通信の確認先。証明書を確かめて接続し、200 か 3xx（転送先へは行かない）が返れば接続できたとする。
const OUTBOUND_TEST_URL = 'https://www.php.net/releases/index.php?json&version=8';

const TOOL_VERSION = '3';
const MIN_PHP_VERSION = '8.3.0';
const MIN_SQLITE_VERSION = '3.26.0';
// MySQL・MariaDB（docs/design/mysql.md §3.3・§3.6・§7.1）。WebGenEngine の MysqlDb と同じ下限・照合順序・
// テーブル接頭辞の決まり（test-diagnose.php が MysqlDb と比べる）
const MIN_MYSQL_VERSION = '8.0.17';
const MIN_MARIADB_VERSION = '10.5.0';
const MYSQL_COLLATION = 'utf8mb4_0900_bin';
const MARIADB_COLLATION = 'utf8mb4_nopad_bin';
const MYSQL_PREFIX = '/^[a-z][a-z0-9]{0,11}_$/D';
// 版の更新の確かめが使う使い捨ての前置きの頭（MysqlDb::THROWAWAY_STEM）。サイトの前置きには使えない
const MYSQL_THROWAWAY_STEM = 'wgck';
const COOKIE_NAME = 'wge_diag';
// テスト用の PHP ファイルが実行されたときだけ応答に出る文字列。そのファイルのソースには、この形では現れない。
const PROBE_MARKER = 'WGE-PROBE-EXECUTED-42';

// インストーラー（tools/installer.php）は、build-installer.php でこのファイルの本文を埋め込み、
// WGE_DIAGNOSE を先に定義して関数だけを使う（docs/design/installer.md §16）。そのときは下を実行しない
if (!defined('WGE_DIAGNOSE')) {
    error_reporting(E_ALL);
    // PHP 8 では、無効化された関数を呼ぶと止まる。以下でも無効化されうる関数は function_exists で確かめる
    if (function_exists('ini_set')) {
        ini_set('display_errors', '0');
    }

    if (wge_is_command_line()) {
        wge_run_cron_mode();
        exit(0);
    }

    $wge_action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
    if ($wge_action === 'nonce') {
        wge_handle_nonce();
        exit;
    }

    wge_send_security_headers();
    wge_keep_lang();

    if (!wge_key_configured()) {
        wge_render_setup_page();
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wge_handle_post();
        exit;
    }
    if (!wge_is_authed()) {
        wge_render_login_page('');
        exit;
    }
    wge_render_report_page();
    exit;
}


/* ---------- 起動と認証 ---------- */

function wge_is_command_line()
{
    // ロリポップの cron は CGI 版の PHP で動かすので、SAPI 名だけでは判定できない
    return PHP_SAPI === 'cli' || !isset($_SERVER['REQUEST_METHOD']);
}

function wge_key_configured()
{
    return strlen(ACCESS_KEY) >= 16;
}

function wge_id()
{
    return substr(hash('sha256', ACCESS_KEY . '|' . __FILE__), 0, 16);
}

function wge_work_dir_name()
{
    return 'wge-diag-' . wge_id();
}

function wge_work_dir()
{
    return __DIR__ . '/' . wge_work_dir_name();
}

function wge_auth_token($expires)
{
    return $expires . '.' . hash_hmac('sha256', 'auth|' . wge_id() . '|' . $expires, ACCESS_KEY);
}

function wge_csrf_value()
{
    return hash_hmac('sha256', 'csrf|' . wge_id(), ACCESS_KEY);
}

function wge_is_authed()
{
    $v = isset($_COOKIE[COOKIE_NAME]) && is_string($_COOKIE[COOKIE_NAME]) ? $_COOKIE[COOKIE_NAME] : '';
    if (!preg_match('/^([0-9]{1,12})\./', $v, $m) || (int)$m[1] < time()) {
        return false;
    }
    return hash_equals(wge_auth_token((int)$m[1]), $v);
}

function wge_valid_csrf()
{
    $t = isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
    return hash_equals(wge_csrf_value(), $t);
}

function wge_self_path()
{
    $p = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '';
    return preg_match('#^/[A-Za-z0-9/._~-]*$#', $p) ? $p : '';
}

function wge_request_is_https()
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return isset($_SERVER['SERVER_PORT']) && (string)$_SERVER['SERVER_PORT'] === '443';
}

function wge_set_cookie($value, $maxAge)
{
    wge_send_cookie(COOKIE_NAME, $value, $maxAge, array('HttpOnly', 'SameSite=Strict'));
}

function wge_send_cookie($name, $value, $maxAge, $attributes)
{
    // SameSite を付けるため、PHP 7.3 未満でも使える Set-Cookie ヘッダーを直接書く
    $parts = array_merge(array($name . '=' . $value, 'Max-Age=' . (int)$maxAge), $attributes);
    $path = wge_self_path();
    if ($path !== '') {
        $parts[] = 'Path=' . $path;
    }
    if (wge_request_is_https()) {
        $parts[] = 'Secure';
    }
    header('Set-Cookie: ' . implode('; ', $parts), false);
}

function wge_redirect_self()
{
    header('Location: ' . rawurlencode(basename(__FILE__)), true, 303);
}

function wge_send_security_headers()
{
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}

function wge_handle_post()
{
    $op = isset($_POST['op']) && is_string($_POST['op']) ? $_POST['op'] : '';

    if ($op === 'login') {
        $key = isset($_POST['key']) && is_string($_POST['key']) ? $_POST['key'] : '';
        if (hash_equals(ACCESS_KEY, $key)) {
            wge_set_cookie(wge_auth_token(time() + 3600), 3600);
            wge_redirect_self();
            return;
        }
        sleep(1);
        wge_render_login_page(wge_t('page.key.wrong'));
        return;
    }

    if (!wge_is_authed() || !wge_valid_csrf()) {
        http_response_code(403);
        wge_render_login_page(wge_t('page.key.again'));
        return;
    }

    if ($op === 'logout') {
        wge_set_cookie('', 0);
        wge_redirect_self();
        return;
    }
    if ($op === 'cleanup') {
        wge_remove_tree(wge_work_dir());
        wge_render_message_page(wge_t('page.removed'), true);
        return;
    }
    if ($op === 'mysql') {
        // 入力は保存しない。この応答の中で接続して確かめ、結果を診断の表に足す
        wge_render_report_page(wge_mysql_input());
        return;
    }
    if ($op === 'selfdelete') {
        wge_remove_tree(wge_work_dir());
        wge_set_cookie('', 0);
        $deleted = @unlink(__FILE__);
        wge_render_message_page(
            $deleted
                ? wge_t('page.removed.all')
                : wge_t('page.removed.not-self'),
            false
        );
        return;
    }
    wge_redirect_self();
}

// 前段キャッシュの確認用。認証なしで、毎回違う値を返す。
function wge_handle_nonce()
{
    $plain = isset($_GET['mode']) && $_GET['mode'] === 'plain';
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('X-Content-Type-Options: nosniff');
    if (!$plain) {
        header('Cache-Control: no-store, private');
    }
    echo json_encode(array(
        'nonce' => bin2hex(random_bytes(8)),
        'mode' => $plain ? 'plain' : 'nostore',
    ));
}

// cron から呼ばれたときは、動いた記録だけを残して終わる
function wge_run_cron_mode()
{
    if (!wge_key_configured()) {
        return;
    }
    $dir = wge_work_dir() . '/deny';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return;
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    $state = array(
        'time' => time(),
        'php_version' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'binary' => defined('PHP_BINARY') ? PHP_BINARY : '',
    );
    @file_put_contents($dir . '/cron.json', json_encode($state), LOCK_EX);
}


/* ---------- テスト用ファイル ---------- */

function wge_prepare_work_dir()
{
    $probe = "<?php echo 'WGE-PROBE-' . 'EXECUTED-' . (6 * 7);\n";
    $files = array(
        'plain/secret.txt' => "WGE-PLAIN-OK\n",
        'deny/.htaccess' => "Require all denied\n",
        'deny/secret.txt' => "WGE-DENY-LEAKED\n",
        'exec/probe.php' => $probe,
        'nophp/.htaccess' => '<FilesMatch "(?i)\.(php[0-9]*|phtml|phar)$">' . "\n    Require all denied\n</FilesMatch>\n",
        'nophp/probe.php' => $probe,
        'nophp/ok.html' => "<!doctype html><title>ok</title><p>WGE-STATIC-OK</p>\n",
        'rewrite/.htaccess' => "RewriteEngine On\nRewriteRule ^virtual$ target.txt [L]\n",
        'rewrite/target.txt' => "WGE-REWRITE-OK\n",
        'opts/.htaccess' => "Options -Indexes\n",
        'opts/ok.txt' => "WGE-OPTIONS-OK\n",
    );
    $failed = array();
    foreach ($files as $rel => $content) {
        $path = wge_work_dir() . '/' . $rel;
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            $failed[] = $rel;
            continue;
        }
        if (@file_put_contents($path, $content) === false) {
            $failed[] = $rel;
            continue;
        }
        if (function_exists('chmod')) {
            // umask によっては Web サーバーが読めない権限になるので、公開ファイルの標準に揃える
            @chmod($path, 0644);
            @chmod($dir, 0755);
        }
    }
    if (function_exists('chmod')) {
        @chmod(wge_work_dir(), 0755);
    }
    return $failed;
}

function wge_remove_tree($dir)
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    $entries = @scandir($dir);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            wge_remove_tree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}


/* ---------- 小さな道具 ---------- */

function wge_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// 1 行。$group は種類の ID（wge_group_name）。$item は技術名（どの言語でも同じ文字。ID を兼ねる）か、array(ID, 表示する文)。
// どの行かを見分けるときは groupId と itemId を見る（group と item は言語で変わる）
function wge_add(&$rows, $group, $item, $status, $value, $note = '', $sensitive = '')
{
    $rows[] = array(
        'groupId' => $group,
        'itemId' => is_array($item) ? $item[0] : $item,
        'group' => wge_group_name($group),
        'item' => is_array($item) ? $item[1] : $item,
        'status' => $status,
        'value' => (string)$value,
        'note' => (string)$note,
        'sensitive' => $sensitive,
    );
}

function wge_group_name($group)
{
    $names = array(
        'php' => 'PHP',
        'db' => wge_t('group.db'),
        'mysql' => wge_t('group.mysql'),
        'ext' => wge_t('group.ext'),
        'images' => wge_t('group.images'),
        'ini' => wge_t('group.ini'),
        'files' => wge_t('group.files'),
        'out' => wge_t('group.out'),
        'request' => wge_t('group.request'),
        'cron' => 'cron',
        'failed' => wge_t('group.failed'),
    );
    return isset($names[$group]) ? $names[$group] : $group;
}

function wge_bytes($value)
{
    $value = trim((string)$value);
    if ($value === '') {
        return 0;
    }
    if ($value === '-1') {
        return -1;
    }
    $number = (float)$value;
    switch (strtolower(substr($value, -1))) {
        case 'g':
            $number *= 1024;
            // 下の単位の倍率も重ねる
        case 'm':
            $number *= 1024;
        case 'k':
            $number *= 1024;
    }
    return (int)$number;
}

function wge_human_bytes($bytes)
{
    $units = array('B', 'KB', 'MB', 'GB', 'TB');
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return round($bytes, 1) . ' ' . $units[$i];
}

function wge_human_age($seconds)
{
    if ($seconds < 120) {
        return wge_t('age.seconds', array('count' => (int)$seconds));
    }
    if ($seconds < 7200) {
        return wge_t('age.minutes', array('count' => (int)floor($seconds / 60)));
    }
    return wge_t('age.hours', array('count' => (int)floor($seconds / 3600)));
}

function wge_last_error($fallback)
{
    $e = error_get_last();
    return ($e && isset($e['message'])) ? $e['message'] : $fallback;
}

function wge_is_inside($path, $base)
{
    $base = rtrim($base, '/') . '/';
    return strncmp(rtrim($path, '/') . '/', $base, strlen($base)) === 0;
}

function wge_docroot()
{
    $raw = isset($_SERVER['DOCUMENT_ROOT']) ? (string)$_SERVER['DOCUMENT_ROOT'] : '';
    if ($raw === '') {
        return '';
    }
    $real = @realpath($raw);
    return rtrim($real !== false ? $real : $raw, '/');
}

function wge_home_dir()
{
    $home = getenv('HOME');
    if ((!is_string($home) || $home === '') && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (is_array($pw) && !empty($pw['dir'])) {
            $home = $pw['dir'];
        }
    }
    return is_string($home) ? rtrim($home, '/') : '';
}

function wge_process_user_name()
{
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (is_array($pw) && isset($pw['name'])) {
            return (string)$pw['name'];
        }
    }
    return function_exists('get_current_user') ? (string)get_current_user() : '';
}

function wge_shell_quote($s)
{
    return preg_match('#^[A-Za-z0-9/._~-]+$#', $s) ? $s : "'" . str_replace("'", "'\\''", $s) . "'";
}


/* ---------- サーバー側の確認 ---------- */

function wge_collect_server_checks($workFailed)
{
    $rows = array();
    $checks = array(
        'wge_check_php', 'wge_check_database', 'wge_check_extensions', 'wge_check_images',
        'wge_check_ini', 'wge_check_outbound', 'wge_check_request', 'wge_check_cron',
    );
    foreach ($checks as $check) {
        try {
            $check($rows);
        } catch (Throwable $e) {
            wge_add($rows, 'failed', $check, 'ng', get_class($e) . ': ' . $e->getMessage());
        }
    }
    try {
        wge_check_files($rows, $workFailed);
    } catch (Throwable $e) {
        wge_add($rows, 'failed', 'wge_check_files', 'ng', get_class($e) . ': ' . $e->getMessage());
    }
    return $rows;
}

function wge_check_php(&$rows)
{
    $g = 'php';
    $ok = version_compare(PHP_VERSION, MIN_PHP_VERSION, '>=');
    wge_add($rows, $g, array('version', wge_t('item.version')), $ok ? 'ok' : 'ng', PHP_VERSION,
        $ok ? '' : wge_t('php.version.old', array('min' => MIN_PHP_VERSION)));
    wge_add($rows, $g, array('sapi', wge_t('php.sapi')), 'info', PHP_SAPI);

    $os = defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY . ' / ' . PHP_OS : PHP_OS;
    if (function_exists('php_uname')) {
        $os .= ' / ' . php_uname('s') . ' ' . php_uname('r');
    }
    wge_add($rows, $g, 'OS', 'info', $os);
    wge_add($rows, $g, array('web-server', wge_t('php.web-server')), 'info', isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : wge_t('value.unknown'));
    wge_add($rows, $g, array('binary', wge_t('php.binary')), 'info', defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : wge_t('value.unknown'));

    $opcache = ini_get('opcache.enable');
    $opcacheOn = $opcache === '1' || strtolower((string)$opcache) === 'on';
    wge_add($rows, $g, 'OPcache', 'info', $opcache === false ? wge_t('php.opcache.none') : ($opcacheOn ? wge_t('value.on') : wge_t('value.off')));
}

function wge_check_database(&$rows)
{
    $g = 'db';
    $drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : array();
    $hasSqlite = in_array('sqlite', $drivers, true);
    $hasMysql = in_array('mysql', $drivers, true);
    wge_add($rows, $g, array('drivers', wge_t('db.drivers')), 'info', $drivers ? implode(', ', $drivers) : wge_t('value.empty'));

    if ($hasSqlite) {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $version = (string)$pdo->query('SELECT sqlite_version()')->fetchColumn();
        $versionOk = version_compare($version, MIN_SQLITE_VERSION, '>=');
        wge_add($rows, $g, 'pdo_sqlite', 'ok', wge_t('value.usable'));
        wge_add($rows, $g, array('sqlite-version', wge_t('db.sqlite.version')), $versionOk ? 'ok' : ($hasMysql ? 'warn' : 'ng'), $version,
            $versionOk ? '' : wge_t('db.sqlite.old', array('min' => MIN_SQLITE_VERSION)));
        $features = array(
            wge_sqlite_try($pdo, "SELECT json_valid('{}')") ? wge_t('db.sqlite.json') : wge_t('db.sqlite.no-json'),
            wge_sqlite_try($pdo, 'CREATE VIRTUAL TABLE temp.wge_fts USING fts5(x)') ? wge_t('db.sqlite.fts') : wge_t('db.sqlite.no-fts'),
        );
        wge_add($rows, $g, array('sqlite-features', wge_t('db.sqlite.features')), 'info', implode(' / ', $features), wge_t('db.sqlite.features.note'));
    } else {
        wge_add($rows, $g, 'pdo_sqlite', $hasMysql ? 'warn' : 'ng', wge_t('value.unusable'),
            $hasMysql ? wge_t('db.sqlite.none') : '');
    }

    wge_add($rows, $g, 'pdo_mysql', $hasMysql ? 'ok' : ($hasSqlite ? 'info' : 'ng'), $hasMysql ? wge_t('value.usable') : wge_t('value.unusable'),
        (!$hasMysql && !$hasSqlite) ? wge_t('db.neither') : '');

    if (class_exists('SQLite3')) {
        $v = SQLite3::version();
        wge_add($rows, $g, array('sqlite3', wge_t('db.sqlite3')), 'info', isset($v['versionString']) ? wge_t('value.there-detail', array('detail' => $v['versionString'])) : wge_t('value.there'));
    } else {
        wge_add($rows, $g, array('sqlite3', wge_t('db.sqlite3')), 'info', wge_t('value.none'));
    }
}

function wge_sqlite_try($pdo, $sql)
{
    try {
        $pdo->exec($sql);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/* ---------- MySQL・MariaDB の接続（入力があったときだけ） ---------- */

// 画面の入力。どれも保存しない。パスワードは前後の空白も含めてそのまま
function wge_mysql_input()
{
    $in = array();
    foreach (array('host' => 'localhost', 'port' => '3306', 'name' => '', 'user' => '', 'prefix' => 'wge_') as $key => $default) {
        $value = isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
        $in[$key] = $value === '' ? $default : substr($value, 0, 300);
    }
    $in['password'] = isset($_POST['password']) && is_string($_POST['password']) ? substr($_POST['password'], 0, 1000) : '';
    return $in;
}

// 入力の形。インストーラーの欄の確かめと同じ決まり。空の文字列なら問題なし
function wge_mysql_problem(
    #[\SensitiveParameter]
    $in
) {
    if (strlen($in['host']) > 255 || !preg_match('/^[A-Za-z0-9._-]+$/D', $in['host'])) {
        return wge_t('mysql.bad.host');
    }
    if (!preg_match('/^[0-9]{1,5}$/D', $in['port']) || (int)$in['port'] < 1 || (int)$in['port'] > 65535) {
        return wge_t('mysql.bad.port');
    }
    foreach (array('name', 'user') as $key) {
        if ($in[$key] === '' || strlen($in[$key]) > 80 || preg_match('/[\x00-\x20\x7f;`\'"\\\\]/', $in[$key])) {
            return $key === 'name' ? wge_t('mysql.bad.name') : wge_t('mysql.bad.user');
        }
    }
    if ($in['password'] === '') {
        return wge_t('mysql.bad.password');
    }
    if (!preg_match(MYSQL_PREFIX, $in['prefix'])) {
        return wge_t('mysql.bad.prefix');
    }
    if (strpos($in['prefix'], MYSQL_THROWAWAY_STEM) === 0) {
        return wge_t('mysql.bad.stem', array('stem' => MYSQL_THROWAWAY_STEM));
    }
    return '';
}

// 例外のエラー番号。文（ユーザー名やホスト名を含む）は表に出さない。文からの読み方は MysqlDb::errorNumberIn と同じ
// （このファイルは単独で PHP 7.0 で動くので写し。test-diagnose.php が同じことを確かめる）
function wge_mysql_code($e)
{
    if ($e instanceof PDOException && is_array($e->errorInfo) && isset($e->errorInfo[1]) && is_int($e->errorInfo[1]) && $e->errorInfo[1] > 0) {
        return $e->errorInfo[1];
    }
    if (is_int($e->getCode()) && $e->getCode() > 0) {
        return $e->getCode();
    }
    if (!preg_match('/SQLSTATE\[[0-9A-Z]{5}\](?: \[(\d{4,5})\]|: [^:\n]*: (\d{4,5})\b)|database server error (\d{4,5})\b/', (string)$e->getMessage(), $m)) {
        return 0;
    }
    foreach (array(1, 2, 3) as $group) {
        if (isset($m[$group]) && $m[$group] !== '') {
            return (int)$m[$group];
        }
    }
    return 0;
}

// MySQL・MariaDB に接続して、WebGenEngine が使えるかを確かめる（mysql.md §4.1。MysqlDb::installCheck と同じ判定）。
// 行に出すのはバージョン・照合順序・エラー番号・足りない権限・テーブル接頭辞だけで、ホスト名・データベース名・
// ユーザー名・パスワード・サーバーの文は出さない。例外は 1 つも外に出さない
function wge_check_mysql(
    #[\SensitiveParameter]
    $in
) {
    $rows = array();
    $g = 'mysql';
    $drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : array();
    if (!in_array('mysql', $drivers, true)) {
        wge_add($rows, $g, 'pdo_mysql', 'ng', wge_t('value.unusable'), wge_t('mysql.no-driver'));
        return $rows;
    }
    $problem = wge_mysql_problem($in);
    if ($problem !== '') {
        wge_add($rows, $g, array('input', wge_t('mysql.input')), 'ng', wge_t('mysql.input.unchecked'), $problem);
        return $rows;
    }
    // 接続のあとの応答も待ちすぎない（PDO の ATTR_TIMEOUT は接続までの上限。受けて何も言わない相手には
    // mysqlnd の読み込みの上限 86400 秒まで待つ）。この確かめのあいだだけ縛り、終わったら戻す
    $readTimeout = function_exists('ini_get') ? ini_get('mysqlnd.net_read_timeout') : false;
    if ($readTimeout !== false && function_exists('ini_set')) {
        @ini_set('mysqlnd.net_read_timeout', '10');
    }
    $rows = wge_check_mysql_connect($rows, $g, $in);
    if ($readTimeout !== false && function_exists('ini_set')) {
        @ini_set('mysqlnd.net_read_timeout', (string)$readTimeout);
    }
    return $rows;
}

function wge_check_mysql_connect(
    $rows,
    $g,
    #[\SensitiveParameter]
    $in
) {
    try {
        $pdo = new PDO('mysql:host=' . $in['host'] . ';port=' . (int)$in['port'] . ';dbname=' . $in['name'] . ';charset=utf8mb4',
            $in['user'], $in['password'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5));
    } catch (Throwable $e) {
        $code = wge_mysql_code($e);
        if (in_array($code, array(1044, 1045, 1698), true)) {
            $words = array(wge_t('mysql.auth'), wge_t('mysql.auth.note'));
        } elseif ($code === 1049) {
            $words = array(wge_t('mysql.no-database'), wge_t('mysql.no-database.note'));
        } elseif (in_array($code, array(2002, 2003, 2005, 2006, 2013), true)) {
            $words = array(wge_t('mysql.unreachable'), wge_t('mysql.unreachable.note'));
        } else {
            $words = array(wge_t('value.no-connection'), '');
        }
        wge_add($rows, $g, array('connection', wge_t('mysql.connection')), 'ng', $code > 0 ? wge_t('value.error', array('what' => $words[0], 'code' => $code)) : $words[0], $words[1]);
        return $rows;
    }
    wge_add($rows, $g, array('connection', wge_t('mysql.connection')), 'ok', wge_t('mysql.connected'));
    try {
        wge_check_mysql_server($rows, $g, $pdo, $in['prefix']);
    } catch (Throwable $e) {
        $code = wge_mysql_code($e);
        $refused = wge_t('mysql.refused');
        wge_add($rows, $g, array('checking', wge_t('mysql.checking')), 'ng', $code > 0 ? wge_t('value.error', array('what' => $refused, 'code' => $code)) : $refused, wge_t('mysql.refused.note'));
    }
    return $rows;
}

function wge_check_mysql_server(&$rows, $g, $pdo, $prefix)
{
    // バージョン。MySQL 8.0.17 以上（utf8mb4_0900_bin がある）か MariaDB 10.5 以上（§7.1）
    $said = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
    $mariaDb = stripos($said, 'mariadb') !== false;
    $number = preg_match('/(\d+)\.(\d+)\.(\d+)/', $said, $m) ? (int)$m[1] . '.' . (int)$m[2] . '.' . (int)$m[3] : '0.0.0';
    $label = ($mariaDb ? 'MariaDB ' : 'MySQL ') . $number;
    if (version_compare($number, $mariaDb ? MIN_MARIADB_VERSION : MIN_MYSQL_VERSION, '<')) {
        wge_add($rows, $g, array('version', wge_t('item.version')), 'ng', $label, !$mariaDb && strpos($number, '5.') === 0
            ? wge_t('mysql.old5', array('mysql' => MIN_MYSQL_VERSION))
            : wge_t('mysql.old', array('mysql' => MIN_MYSQL_VERSION, 'mariadb' => MIN_MARIADB_VERSION)));
        return;
    }
    wge_add($rows, $g, array('version', wge_t('item.version')), 'ok', $label);

    // 照合順序（§3.3）と InnoDB
    $collation = $mariaDb ? MARIADB_COLLATION : MYSQL_COLLATION;
    $there = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?');
    $there->execute(array($collation));
    $hasCollation = (int)$there->fetchColumn() > 0;
    wge_add($rows, $g, array('collation', wge_t('mysql.collation')), $hasCollation ? 'ok' : 'ng', $collation, $hasCollation ? '' : wge_t('mysql.collation.none'));
    $innodb = strtoupper((string)$pdo->query("SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'")->fetchColumn());
    $hasInnodb = in_array($innodb, array('YES', 'DEFAULT'), true);
    wge_add($rows, $g, 'InnoDB', $hasInnodb ? 'ok' : 'ng', $hasInnodb ? wge_t('value.usable') : wge_t('value.unusable'));
    if (!$hasCollation || !$hasInnodb) {
        return;
    }

    // テーブル接頭辞の表（§3.6）：利用者かページがあれば、ほかの WebGenEngine かもしれない
    $ours = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'");
    $ours->execute(array(str_replace('_', '!_', $prefix) . '%'));
    $tables = array_map('strval', $ours->fetchAll(PDO::FETCH_COLUMN));
    $inUse = false;
    foreach (array('users', 'pages') as $table) {
        if (in_array($prefix . $table, $tables, true) && (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . $table . '`')->fetchColumn() > 0) {
            $inUse = true;
        }
    }
    if ($inUse) {
        wge_add($rows, $g, array('prefix', wge_t('mysql.prefix')), 'warn', $prefix, wge_t('mysql.prefix.used'));
    } else {
        wge_add($rows, $g, array('prefix', wge_t('mysql.prefix')), 'ok', $prefix, $tables ? wge_t('mysql.prefix.empty') : '');
    }

    // 権限：使い捨ての表 2 つで、WebGenEngine の層が使うものを順に試す（MysqlDb::installCheck と同じ手順）
    $one = '`' . $prefix . '_probe`';
    $two = '`' . $prefix . '_probe2`';
    $table = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=' . $collation;
    $steps = array(
        array('DROP', 'DROP TABLE IF EXISTS ' . $two . ', ' . $one),
        array('CREATE', 'CREATE TABLE ' . $one . ' (id BIGINT NOT NULL PRIMARY KEY, note VARCHAR(255)) ' . $table),
        array('REFERENCES', 'CREATE TABLE ' . $two . ' (id BIGINT NOT NULL PRIMARY KEY, up BIGINT, FOREIGN KEY (up) REFERENCES ' . $one . ' (id) ON DELETE CASCADE) ' . $table),
        array('ALTER', 'ALTER TABLE ' . $one . ' ADD COLUMN more LONGTEXT'),
        array('INDEX', 'CREATE INDEX probe_note ON ' . $one . ' (note)'),
        array('INSERT', 'INSERT INTO ' . $one . " (id, note) VALUES (1, 'x')"),
        array('UPDATE', 'UPDATE ' . $one . " SET note = 'y' WHERE id = 1"),
        array('DELETE', 'DELETE FROM ' . $one),
        array('DROP', 'DROP TABLE ' . $two . ', ' . $one),
    );
    foreach ($steps as $step) {
        try {
            $pdo->exec($step[1]);
        } catch (Throwable $e) {
            try {
                $pdo->exec('DROP TABLE IF EXISTS ' . $two . ', ' . $one);
            } catch (Throwable $ignored) {
                // それもできない権限。下の行で知らせる
            }
            wge_add($rows, $g, array('privileges', wge_t('mysql.privileges')), 'ng', wge_t('mysql.privileges.none', array('name' => $step[0])), wge_t('mysql.privileges.none.note'));
            return;
        }
    }
    wge_add($rows, $g, array('privileges', wge_t('mysql.privileges')), 'ok', wge_t('mysql.privileges.all'), wge_t('mysql.privileges.tried', array('table' => $prefix . '_probe')));
}

function wge_check_extensions(&$rows)
{
    $g = 'ext';
    // 名前、ないときの判定、ないときのメモ
    $list = array(
        array('mbstring', 'ng', wge_t('ext.mbstring')),
        array('json', 'ng', ''),
        array('dom', 'ng', wge_t('ext.dom')),
        array('xmlreader', 'ng', wge_t('ext.xmlreader')),
        array('fileinfo', 'warn', wge_t('ext.fileinfo')),
        array('sodium', 'info', wge_t('ext.sodium')),
        array('openssl', 'warn', wge_t('ext.openssl')),
        array('curl', 'info', wge_t('ext.curl')),
        // WebGenEngine reads and writes its zip files itself (packages/server/Zip.php, with zlib): the
        // update's package too (docs/design/updates.md §5).
        array('zip', 'info', wge_t('ext.zip')),
        array('phar', 'info', wge_t('ext.phar')),
        array('zlib', 'warn', wge_t('ext.zlib')),
        array('intl', 'info', wge_t('ext.intl')),
        array('exif', 'info', wge_t('ext.exif')),
        array('iconv', 'info', ''),
    );
    foreach ($list as $ext) {
        $loaded = extension_loaded($ext[0]);
        $detail = '';
        if ($ext[0] === 'intl' && defined('INTL_ICU_VERSION')) {
            $detail = 'ICU ' . INTL_ICU_VERSION;
        }
        if ($ext[0] === 'sodium' && defined('SODIUM_LIBRARY_VERSION')) {
            $detail = 'libsodium ' . SODIUM_LIBRARY_VERSION;
        }
        if ($ext[0] === 'openssl' && defined('OPENSSL_VERSION_TEXT')) {
            $detail = OPENSSL_VERSION_TEXT;
        }
        $there = $detail === '' ? wge_t('value.there') : wge_t('value.there-detail', array('detail' => $detail));
        wge_add($rows, $g, $ext[0], $loaded ? 'ok' : $ext[1], $loaded ? $there : wge_t('value.none'), $loaded ? '' : $ext[2]);
    }
}

// GD and Imagick, said only (docs/design/media.md §10.2 の 6): WebGenEngine makes pictures smaller and
// WebP in the browser before they are sent, and never reads their pixels on the server, so neither is
// needed and none of these rows is a warning.
function wge_check_images(&$rows)
{
    $g = 'images';
    $unused = wge_t('images.unused');
    if (function_exists('gd_info')) {
        $info = gd_info();
        wge_add($rows, $g, 'GD', 'info', isset($info['GD Version']) ? $info['GD Version'] : wge_t('value.there'), $unused);
        $formats = array();
        foreach (array('JPEG' => 'imagejpeg', 'PNG' => 'imagepng', 'WebP' => 'imagewebp', 'AVIF' => 'imageavif') as $name => $fn) {
            $formats[$name] = wge_gd_can_encode($fn);
        }
        wge_add($rows, $g, array('gd-formats', wge_t('images.gd-formats')), 'info', wge_format_flags($formats));
    } else {
        wge_add($rows, $g, 'GD', 'info', wge_t('value.none'), $unused);
    }

    if (class_exists('Imagick')) {
        $version = Imagick::getVersion();
        $formats = array();
        foreach (array('WebP' => 'WEBP', 'AVIF' => 'AVIF') as $name => $pattern) {
            $formats[$name] = count(Imagick::queryFormats($pattern)) > 0;
        }
        wge_add($rows, $g, 'Imagick', 'info',
            (isset($version['versionString']) ? $version['versionString'] : wge_t('value.there')) . ' / ' . wge_format_flags($formats));
    } else {
        wge_add($rows, $g, 'Imagick', 'info', wge_t('value.none'));
    }
}

function wge_gd_can_encode($fn)
{
    if (!function_exists($fn) || !function_exists('imagecreatetruecolor')) {
        return false;
    }
    $image = @imagecreatetruecolor(4, 4);
    if (!$image) {
        return false;
    }
    ob_start();
    $ok = @$fn($image);
    $data = ob_get_clean();
    return $ok && strlen($data) > 0;
}

function wge_format_flags($formats)
{
    $parts = array();
    foreach ($formats as $name => $ok) {
        $parts[] = $ok ? wge_t('value.format', array('name' => $name)) : wge_t('value.no-format', array('name' => $name));
    }
    return implode(' / ', $parts);
}

function wge_check_ini(&$rows)
{
    $g = 'ini';
    $mb = 1024 * 1024;

    $memory = (string)ini_get('memory_limit');
    $memoryBytes = wge_bytes($memory);
    $memoryLow = $memoryBytes >= 0 && $memoryBytes < 128 * $mb;
    wge_add($rows, $g, 'memory_limit', $memoryLow ? 'warn' : 'info', $memory,
        $memoryLow ? wge_t('ini.memory.low') : '');

    $maxTime = (int)ini_get('max_execution_time');
    wge_add($rows, $g, 'max_execution_time', ($maxTime > 0 && $maxTime < 30) ? 'warn' : 'info',
        $maxTime === 0 ? wge_t('ini.time.none') : wge_t('ini.time.seconds', array('count' => $maxTime)), wge_t('ini.time.note'));

    $upload = (string)ini_get('upload_max_filesize');
    $post = (string)ini_get('post_max_size');
    $postSmall = wge_bytes($post) >= 0 && wge_bytes($post) < wge_bytes($upload);
    wge_add($rows, $g, 'upload_max_filesize', 'info', $upload);
    wge_add($rows, $g, 'post_max_size', $postSmall ? 'warn' : 'info', $post,
        $postSmall ? wge_t('ini.post.small') : '');
    wge_add($rows, $g, 'max_file_uploads', 'info', (string)ini_get('max_file_uploads'));

    $uploads = (string)ini_get('file_uploads');
    $uploadsOn = $uploads === '1' || strtolower($uploads) === 'on';
    wge_add($rows, $g, 'file_uploads', $uploadsOn ? 'ok' : 'ng', $uploadsOn ? wge_t('value.on') : wge_t('value.off'), $uploadsOn ? '' : wge_t('ini.uploads.off'));

    $urlFopen = (bool)ini_get('allow_url_fopen');
    wge_add($rows, $g, 'allow_url_fopen', 'info', $urlFopen ? wge_t('value.on') : wge_t('value.off'), $urlFopen ? '' : wge_t('ini.fopen.off'));

    $openBasedir = (string)ini_get('open_basedir');
    wge_add($rows, $g, 'open_basedir', 'info', $openBasedir === '' ? wge_t('ini.basedir.none') : $openBasedir);
    $disabled = trim((string)ini_get('disable_functions'));
    wge_add($rows, $g, 'disable_functions', 'info', $disabled === '' ? wge_t('value.empty') : $disabled);
    $progress = (string)ini_get('session.upload_progress.enabled');
    wge_add($rows, $g, 'session.upload_progress.enabled', 'info', ($progress === '1' || strtolower($progress) === 'on') ? wge_t('value.on') : wge_t('value.off'),
        wge_t('ini.progress.note'));
    $timezone = (string)ini_get('date.timezone');
    wge_add($rows, $g, 'date.timezone', 'info', $timezone === '' ? wge_t('ini.timezone.none') : $timezone);

    // 処理を分けずに済む範囲を知るため、実行中に上限を上げられるかを試す
    $limits = wge_measure_limits();
    if ($limits['memory']['raise'] === null) {
        wge_add($rows, $g, array('raise-memory', wge_t('ini.raise')), 'info', wge_t('ini.raise.unneeded'));
    } elseif (!function_exists('ini_set')) {
        wge_add($rows, $g, array('raise-memory', wge_t('ini.raise')), 'warn', wge_t('ini.raise.no-function'), wge_t('ini.split'));
    } else {
        $raised = $limits['memory']['raise'];
        wge_add($rows, $g, array('raise-memory', wge_t('ini.raise')), $raised ? 'ok' : 'warn',
            $raised ? wge_t('ini.raise.yes') : wge_t('ini.raise.no'), $raised ? '' : wge_t('ini.split'));
    }
    if (function_exists('set_time_limit')) {
        $extended = $limits['time']['extend'];
        wge_add($rows, $g, array('extend-time', wge_t('ini.extend')), $extended ? 'ok' : 'warn',
            $extended ? wge_t('ini.extend.yes') : wge_t('ini.extend.no', array('count' => $limits['time']['after'])), $extended ? '' : wge_t('ini.split'));
    } else {
        wge_add($rows, $g, array('extend-time', wge_t('ini.extend')), 'warn', wge_t('ini.extend.no-function'), wge_t('ini.split'));
    }
}

/*
 * 実行時間とメモリの上限を測る。インストーラーも、この結果をデータのフォルダに残す（installer.md §16）。
 *   time:   limit = 試す前の max_execution_time（秒。0 は無制限）、extend = set_time_limit(60) で 60 秒にできたか、
 *           after = 試した後の max_execution_time
 *   memory: limit = memory_limit（バイト。-1 は無制限）、raise = 256M まで上げられたか（試さないときは null）
 * memory_limit は試した後で元に戻す。max_execution_time は 60 秒のまま残る。
 */
function wge_measure_limits()
{
    $mb = 1024 * 1024;
    $memory = (string)ini_get('memory_limit');
    $memoryBytes = wge_bytes($memory);
    $raise = null;
    if ($memoryBytes >= 0 && $memoryBytes < 256 * $mb) {
        $raise = false;
        if (function_exists('ini_set')) {
            $result = @ini_set('memory_limit', '256M');
            $raise = $result !== false && wge_bytes(ini_get('memory_limit')) >= 256 * $mb;
            @ini_set('memory_limit', $memory);
        }
    }
    $limit = (int)ini_get('max_execution_time');
    $extend = false;
    if (function_exists('set_time_limit')) {
        $result = @set_time_limit(60);
        $extend = $result !== false && (int)ini_get('max_execution_time') === 60;
    }
    return array(
        'time' => array('limit' => $limit, 'extend' => $extend, 'after' => (int)ini_get('max_execution_time')),
        'memory' => array('limit' => $memoryBytes, 'raise' => $raise),
    );
}

function wge_check_files(&$rows, $workFailed)
{
    $g = 'files';
    $docroot = wge_docroot();
    wge_add($rows, $g, array('docroot', wge_t('files.docroot')), 'info', $docroot !== '' ? $docroot : wge_t('value.unknown'));
    $inside = $docroot !== '' && wge_is_inside(__DIR__, $docroot);
    wge_add($rows, $g, array('script', wge_t('files.script')), 'info', __DIR__,
        $inside || $docroot === '' ? '' : wge_t('files.script.outside'));
    wge_add($rows, $g, array('inside', wge_t('files.inside')), $workFailed ? 'ng' : 'ok',
        $workFailed ? wge_t('files.inside.no', array('names' => implode(', ', $workFailed))) : wge_t('files.inside.yes'));

    // 権限を直す前の既定の値を見るため、毎回作り直す
    $modeFile = wge_work_dir() . '/plain/mode.txt';
    $modeDir = wge_work_dir() . '/plain/mode-dir';
    @unlink($modeFile);
    @rmdir($modeDir);
    if (@file_put_contents($modeFile, 'x') !== false && @mkdir($modeDir, 0755)) {
        wge_add($rows, $g, array('modes', wge_t('files.modes')), 'info',
            wge_t('files.modes.are', array('file' => substr(sprintf('%o', fileperms($modeFile)), -4), 'folder' => substr(sprintf('%o', fileperms($modeDir)), -4), 'umask' => sprintf('%04o', umask()))),
            wge_t('files.modes.note'));
        $sameOwner = @fileowner($modeFile) === @fileowner(__FILE__);
        wge_add($rows, $g, array('user', wge_t('files.user')), 'info',
            $sameOwner ? wge_t('files.user.same', array('name' => wge_process_user_name())) : wge_t('files.user.other', array('name' => wge_process_user_name())),
            $sameOwner ? '' : wge_t('files.user.other.note'));
    }
    @unlink($modeFile);
    @rmdir($modeDir);

    $writableOutside = null;
    $candidates = wge_outside_candidates($docroot);
    if (!$candidates) {
        wge_add($rows, $g, array('outside', wge_t('files.outside')), 'warn', wge_t('files.outside.none'));
    }
    foreach ($candidates as $where => $dir) {
        $item = $where === 'parent'
            ? array('outside-parent', wge_t('files.outside.parent'))
            : array('outside-home', wge_t('files.outside.home'));
        $result = wge_try_write_dir($dir);
        if ($result === true) {
            if ($writableOutside === null) {
                $writableOutside = $dir;
            }
            wge_add($rows, $g, $item, 'ok', wge_t('files.outside.yes', array('folder' => $dir)));
        } else {
            wge_add($rows, $g, $item, 'warn', wge_t('files.outside.no', array('folder' => $dir, 'why' => $result)),
                wge_t('files.outside.no.note'));
        }
    }
    wge_add($rows, $g, array('caution', wge_t('files.caution')), 'info', wge_t('files.caution.is'),
        wge_t('files.caution.note'));

    wge_check_sqlite_file($rows, $writableOutside);

    if (function_exists('disk_free_space')) {
        $free = @disk_free_space(__DIR__);
        if ($free !== false) {
            wge_add($rows, $g, array('space', wge_t('files.space')), 'info', wge_human_bytes($free), wge_t('files.space.note'));
        }
    }
}

function wge_outside_candidates($docroot)
{
    $candidates = array();
    if ($docroot !== '') {
        $parent = dirname($docroot);
        if ($parent !== $docroot && $parent !== '/' && $parent !== '.') {
            $candidates['parent'] = $parent;
        }
    }
    $home = wge_home_dir();
    if ($home !== '' && $home !== '/' && !in_array($home, $candidates, true)
        && ($docroot === '' || !wge_is_inside($home, $docroot))) {
        $candidates['home'] = $home;
    }
    return $candidates;
}

function wge_outside_probe_dir($parent)
{
    return rtrim($parent, '/') . '/wge-diag-' . wge_id() . '-outside';
}

function wge_try_write_dir($parent)
{
    $dir = wge_outside_probe_dir($parent);
    error_clear_last();
    if (!@is_dir($dir) && !@mkdir($dir, 0755)) {
        return wge_last_error(wge_t('files.no-folder'));
    }
    $file = $dir . '/probe.txt';
    $ok = @file_put_contents($file, 'ok') === 2 && @file_get_contents($file) === 'ok';
    $error = $ok ? '' : wge_last_error(wge_t('files.no-file'));
    @unlink($file);
    @rmdir($dir);
    return $ok ? true : $error;
}

function wge_check_sqlite_file(&$rows, $outsideParent)
{
    $g = 'db';
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    if ($outsideParent !== null) {
        $dir = wge_outside_probe_dir($outsideParent);
        $where = wge_t('db.file.outside');
    } else {
        $dir = wge_work_dir() . '/deny';
        $where = wge_t('db.file.inside');
    }
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        wge_add($rows, $g, array('sqlite-file', wge_t('db.file')), 'warn', wge_t('db.file.no-folder', array('where' => $where)));
        return;
    }
    $file = $dir . '/test.sqlite';
    try {
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // 製品と同じ既定のジャーナル方式で確かめる（WAL は使わない。operations.md §8.3）
        $mode = strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn());
        $pdo->exec('CREATE TABLE IF NOT EXISTS t (id INTEGER PRIMARY KEY, v TEXT)');
        $pdo->exec("INSERT INTO t (v) VALUES ('ok')");
        $count = (int)$pdo->query('SELECT COUNT(*) FROM t')->fetchColumn();
        $pdo = null;
        wge_add($rows, $g, array('sqlite-file', wge_t('db.file')), $count > 0 ? 'ok' : 'ng',
            wge_t('db.file.works', array('mode' => $mode, 'where' => $where)));
    } catch (Exception $e) {
        wge_add($rows, $g, array('sqlite-file', wge_t('db.file')), 'ng', wge_t('db.file.fails', array('why' => $e->getMessage())));
    }
    foreach (array('', '-wal', '-shm', '-journal') as $suffix) {
        @unlink($file . $suffix);
    }
    if ($outsideParent !== null) {
        @rmdir($dir);
    }
}

function wge_check_outbound(&$rows)
{
    $g = 'out';
    $host = (string)parse_url(OUTBOUND_TEST_URL, PHP_URL_HOST);
    $userAgent = 'WebGenEngine-diagnose/' . TOOL_VERSION;

    // どちらの方法も、確認先へ 1 回だけ接続し、転送（3xx）は追わない（転送先がサーバー自身や内部の宛先でも
    // そこへは接続しない）。証明書を確かめた接続で 200 か 3xx が返れば「接続できた」とする。
    // 相手の応答の本文は結果に入れない
    if (ini_get('allow_url_fopen') && extension_loaded('openssl')) {
        // 6 秒は、接続と 1 回ごとの読みの待ちの上限（全体の上限ではない）。本文は読まず、見出しまでで閉じる
        $context = stream_context_create(array(
            'http' => array('timeout' => 6, 'ignore_errors' => true, 'follow_location' => 0, 'header' => 'User-Agent: ' . $userAgent . "\r\n"),
            'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
        ));
        error_clear_last();
        $start = microtime(true);
        $opened = false;
        $headers = array();
        $fp = @fopen(OUTBOUND_TEST_URL, 'rb', false, $context);
        if ($fp) {
            $opened = true;
            // 応答ヘッダーは wrapper_data から読む（$http_response_header は PHP 8.5 で非推奨）
            $meta = stream_get_meta_data($fp);
            $headers = isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : array();
            fclose($fp);
        }
        $ms = (int)((microtime(true) - $start) * 1000);
        $status = wge_last_status_line($headers);
        $code = preg_match('#^HTTP/\S+\s+(\d{3})#', $status, $match) ? (int)$match[1] : 0;
        if ($opened && wge_outbound_reached($code)) {
            wge_add($rows, $g, array('streams', wge_t('out.streams')), 'ok',
                wge_t('out.streams.reached', array('host' => $host, 'code' => $code, 'ms' => $ms)));
        } else {
            wge_add($rows, $g, array('streams', wge_t('out.streams')), 'warn',
                ($status !== '' ? wge_t('out.failed', array('why' => $status)) : wge_t('value.no-connection')) . ' ' . wge_last_error(''),
                wge_t('out.streams.failed.note'));
        }
    } else {
        wge_add($rows, $g, array('streams', wge_t('out.streams')), 'warn', wge_t('out.streams.none'), wge_t('out.streams.none.note'));
    }

    if (function_exists('curl_init') && function_exists('curl_exec')) {
        $ch = curl_init(OUTBOUND_TEST_URL);
        // 6 秒は全体の上限。本文は受け取るが（画面には出さない）、結果には使わない
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => $userAgent,
        ));
        // https だけで接続する（古い curl で定数が無いときは、確認先の https のまま）
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        unset($ch);
        $reached = $body !== false && wge_outbound_reached($code);
        wge_add($rows, $g, array('curl', wge_t('out.curl')), $reached ? 'ok' : 'warn',
            $reached ? wge_t('out.curl.reached', array('host' => $host, 'code' => $code)) : wge_t('out.failed', array('why' => $error !== '' ? $error : 'HTTP ' . $code)));
    } else {
        wge_add($rows, $g, array('curl', wge_t('out.curl')), 'info', wge_t('out.curl.none'));
    }
}

function wge_last_status_line($headers)
{
    $status = '';
    foreach ($headers as $line) {
        if (strncmp($line, 'HTTP/', 5) === 0) {
            $status = $line;
        }
    }
    return $status;
}

// 確認先が答えたか。200 と、転送（3xx。転送先へは行かない）を「接続できた」とする
function wge_outbound_reached($code)
{
    return $code === 200 || ($code >= 300 && $code <= 399);
}

function wge_check_request(&$rows)
{
    $g = 'request';
    $https = wge_request_is_https();
    wge_add($rows, $g, array('https', wge_t('request.https')), $https ? 'ok' : 'info', $https ? wge_t('request.is-https') : wge_t('request.is-http'),
        wge_t('request.https.note'));
    foreach (array('HTTPS', 'REQUEST_SCHEME', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_SSL', 'HTTP_X_FORWARDED_PORT') as $key) {
        if (isset($_SERVER[$key])) {
            wge_add($rows, $g, '$_SERVER[' . $key . ']', 'info', (string)$_SERVER[$key]);
        }
    }
    $ipKeys = array('REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_X_SAKURA_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP');
    foreach ($ipKeys as $key) {
        if (isset($_SERVER[$key])) {
            wge_add($rows, $g, '$_SERVER[' . $key . ']', 'info', (string)$_SERVER[$key],
                $key === 'REMOTE_ADDR' ? wge_t('request.address.note') : '', 'ip');
        }
    }
}

function wge_check_cron(&$rows)
{
    $g = 'cron';
    $file = wge_work_dir() . '/deny/cron.json';
    $state = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!is_array($state) || !isset($state['time'])) {
        wge_add($rows, $g, array('last', wge_t('cron.last')), 'info', wge_t('cron.never'),
            wge_t('cron.never.note'));
        return;
    }
    $age = time() - (int)$state['time'];
    $version = isset($state['php_version']) ? (string)$state['php_version'] : '';
    $versionOk = $version !== '' && version_compare($version, MIN_PHP_VERSION, '>=');
    $status = $age <= 900 ? ($versionOk ? 'ok' : 'warn') : 'warn';
    $notes = array();
    if ($age > 900) {
        $notes[] = wge_t('cron.stopped');
    }
    if (!$versionOk) {
        $notes[] = wge_t('cron.old', array('min' => MIN_PHP_VERSION));
    }
    wge_add($rows, $g, array('last', wge_t('cron.last')), $status,
        wge_t('cron.last.is', array('at' => date('Y-m-d H:i:s T', (int)$state['time']), 'age' => wge_human_age($age), 'php' => $version, 'sapi' => isset($state['sapi']) ? $state['sapi'] : '?')),
        implode(wge_t('list.notes'), $notes));
    if (!empty($state['binary'])) {
        wge_add($rows, $g, array('binary', wge_t('cron.binary')), 'info', (string)$state['binary']);
    }
}

function wge_cli_candidates()
{
    $mm = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    $mmn = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
    $paths = array();
    // PHP を組み込んだときの bin ディレクトリ。共用サーバーでは版ごとに分かれていることが多い
    $paths[] = PHP_BINDIR . '/php';
    if (defined('PHP_BINARY') && PHP_BINARY !== '') {
        // Web 側の実行ファイル（php-cgi、lsphp、php-fcgi8.3 など）から、同じ場所のコマンドライン版を推測する
        $name = preg_replace(array('#-cgi$#', '#^lsphp$#', '#^php-fcgi#'), array('', 'php', 'php'), basename(PHP_BINARY));
        if (preg_match('#^php[0-9.]*$#', $name)) {
            $paths[] = dirname(PHP_BINARY) . '/' . $name;
        }
    }
    $paths[] = '/usr/bin/php' . $mm;
    $paths[] = '/usr/local/bin/php' . $mm;
    $paths[] = '/usr/local/php/' . $mm . '/bin/php';
    $paths[] = '/opt/alt/php' . $mmn . '/usr/bin/php';
    $paths[] = '/opt/cpanel/ea-php' . $mmn . '/root/usr/bin/php';
    $paths[] = '/usr/local/bin/php';
    $paths[] = '/usr/bin/php';

    $result = array();
    foreach (array_values(array_unique($paths)) as $path) {
        error_clear_last();
        $exists = @is_file($path) && @is_executable($path);
        $error = error_get_last();
        $blocked = !$exists && $error && strpos((string)$error['message'], 'open_basedir') !== false;
        $result[] = array('path' => $path, 'state' => $exists ? wge_t('command.there') : ($blocked ? wge_t('command.blocked') : wge_t('command.none')));
    }
    return $result;
}


/* ---------- 共有用の結果（パスなどを伏せる） ---------- */

function wge_mask_map()
{
    $paths = array();
    $paths[__DIR__] = '<SCRIPT_DIR>';
    $home = wge_home_dir();
    if ($home !== '' && $home !== '/') {
        $paths[$home] = '<HOME>';
    }
    $raw = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') : '';
    foreach (array(wge_docroot(), $raw) as $docroot) {
        if ($docroot !== '') {
            $paths[$docroot] = '<DOCROOT>';
            $parent = dirname($docroot);
            if ($parent !== '/' && $parent !== '.') {
                $paths[$parent] = '<DOCROOT>/..';
            }
        }
    }
    uksort($paths, function ($a, $b) {
        return strlen($b) - strlen($a);
    });

    $words = array();
    $candidates = array(
        isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '',
        isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '',
        wge_process_user_name(),
        function_exists('get_current_user') ? get_current_user() : '',
    );
    foreach ($candidates as $word) {
        $word = (string)$word;
        if (strlen($word) >= 3) {
            $words[$word] = true;
        }
    }
    return array('paths' => $paths, 'words' => array_keys($words));
}

function wge_mask_text($text, $map)
{
    $text = (string)$text;
    foreach ($map['paths'] as $from => $to) {
        $text = str_replace((string)$from, $to, $text);
    }
    // 上で拾えなかったホームディレクトリ（/home/アカウント名、ロリポップの /home/users/0/アカウント名）
    $text = preg_replace('#/home/(?:users/[^/\s]+/)?[^/\s"\'<>]+#', '/home/<USER>', $text);
    foreach ($map['words'] as $word) {
        $text = preg_replace('/(?<![A-Za-z0-9_.-])' . preg_quote($word, '/') . '(?![A-Za-z0-9_-])/', '<MASKED>', $text);
    }
    return preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '<IP>', $text);
}

function wge_mask_rows($rows)
{
    $map = wge_mask_map();
    $masked = array();
    foreach ($rows as $row) {
        $masked[] = array(
            // 言語によらない名前。結果を比べるとき・読み取るときはこちらを使う
            'id' => $row['groupId'] . '/' . $row['itemId'],
            'group' => $row['group'],
            'item' => $row['item'],
            'status' => $row['status'],
            'value' => $row['sensitive'] === 'ip' ? '<IP>' : wge_mask_text($row['value'], $map),
            'note' => wge_mask_text($row['note'], $map),
        );
    }
    return $masked;
}


/* ---------- 言葉（日本語と英語。docs/design/admin-english.md §37） ---------- */

// 画面と結果の言語。$set を渡すとその言語にする（画面の切り替え、またはインストーラー）。渡さなければ要求から決める
function wge_lang($set = null)
{
    static $lang = null;
    if ($set !== null) {
        $lang = $set === 'en' ? 'en' : 'ja';
    }
    if ($lang === null) {
        $lang = wge_lang_of($_SERVER);
    }
    return $lang;
}

// 要求の言語：見出し X-WGE-Lang、Cookie の wge_lang、ブラウザの言語の順。どれも言わなければ日本語。
// Words::forServer と同じ決まり（このファイルは単独で PHP 7.0 で動くので写し。test-installer-words.php が比べる）
function wge_lang_of($server)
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
                $q = (float)$m[1];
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

// 画面の「日本語・English」で選んだ言語を、このファイルだけの Cookie に 1 年残し、この応答から使う
function wge_keep_lang()
{
    $picked = isset($_GET['lang']) && is_string($_GET['lang']) ? $_GET['lang'] : '';
    if ($picked === 'ja' || $picked === 'en') {
        wge_lang($picked);
        wge_send_cookie('wge_lang', $picked, 31536000, array('SameSite=Lax'));
    }
}

// 表の 1 文。{name} に $values を文字として 1 度だけ入れる（値の中の {…} は読まない）。count があれば one・other を選ぶ
function wge_t($key, $values = array())
{
    $table = wge_table();
    $said = isset($table[$key]) ? $table[$key][wge_lang() === 'en' ? 1 : 0] : $key;
    if (is_array($said)) {
        $said = $said[isset($values['count']) && (int)$values['count'] === 1 ? 'one' : 'other'];
    }
    return preg_replace_callback('/\{([A-Za-z][A-Za-z0-9]*)\}/', function ($m) use ($values) {
        return array_key_exists($m[1], $values) ? (string)$values[$m[1]] : $m[0];
    }, $said);
}

// 表の 1 文を HTML にする。文はエスケープし、$html はこのファイルが作った HTML（値はエスケープ済み）なのでそのまま入れる
function wge_html($key, $html)
{
    $out = '';
    foreach (preg_split('/(\{[A-Za-z][A-Za-z0-9]*\})/', wge_t($key), -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
        $name = trim($part, '{}');
        $out .= $part !== $name && isset($html[$name]) ? $html[$name] : wge_h($part);
    }
    return $out;
}

// 報告の画面のスクリプトが使う文（js. で始まる鍵）
function wge_words_for_script()
{
    $words = array();
    foreach (array_keys(wge_table()) as $key) {
        if (strpos($key, 'js.') === 0) {
            $words[$key] = wge_t($key);
        }
    }
    return $words;
}

// このファイルの文のすべて。日本語と英語を並べて置く（このファイルでコメント以外に日本語を書くのは、ここだけ）。
// 言い回しは docs/design/wording.md と wording-en.md
function wge_table()
{
    static $table = null;
    if ($table === null) {
        $table = array(
            'group.db' => array(
                'データベース',
                'Database'),
            'group.mysql' => array(
                'MySQL・MariaDB の接続',
                'MySQL or MariaDB connection'),
            'group.ext' => array(
                '拡張',
                'PHP extensions'),
            'group.images' => array(
                '画像',
                'Images'),
            'group.ini' => array(
                'PHP の設定',
                'PHP settings'),
            'group.files' => array(
                'ファイル',
                'Files'),
            'group.out' => array(
                '外部通信',
                'Outbound connections'),
            'group.request' => array(
                'HTTPS とアクセス元の判定',
                'HTTPS and visitor address'),
            'group.failed' => array(
                '診断の失敗',
                'Checks that failed'),
            'item.version' => array(
                'バージョン',
                'Version'),
            'value.unknown' => array(
                '（不明）',
                '(unknown)'),
            'value.on' => array(
                '有効',
                'On'),
            'value.off' => array(
                '無効',
                'Off'),
            'value.empty' => array(
                '（なし）',
                '(none)'),
            'value.usable' => array(
                '使える',
                'Available'),
            'value.unusable' => array(
                '使えない',
                'Not available'),
            'value.there-detail' => array(
                'あり（{detail}）',
                'Yes ({detail})'),
            'value.there' => array(
                'あり',
                'Yes'),
            'value.none' => array(
                'なし',
                'No'),
            'value.no-connection' => array(
                '接続できない',
                'Could not connect'),
            'value.error' => array(
                '{what}（エラー {code}）',
                '{what} (error {code})'),
            'value.format' => array(
                '{name} ○',
                '{name}: yes'),
            'value.no-format' => array(
                '{name} ×',
                '{name}: no'),
            'age.seconds' => array(
                '{count} 秒前',
                array('one' => '{count} second ago', 'other' => '{count} seconds ago')),
            'age.minutes' => array(
                '{count} 分前',
                array('one' => '{count} minute ago', 'other' => '{count} minutes ago')),
            'age.hours' => array(
                '{count} 時間前',
                array('one' => '{count} hour ago', 'other' => '{count} hours ago')),
            'list.notes' => array(
                '。',
                '. '),
            'php.version.old' => array(
                '最低 {min}（要件 D7）。サーバーの管理画面で、このドメインの PHP を切り替える',
                '{min} or later is required (requirement D7). Switch this domain’s PHP version in your hosting control panel'),
            'php.sapi' => array(
                '実行方式（SAPI）',
                'How PHP runs (SAPI)'),
            'php.web-server' => array(
                'Web サーバー',
                'Web server'),
            'php.binary' => array(
                'PHP の実行ファイル',
                'PHP executable'),
            'php.opcache.none' => array(
                '拡張なし',
                'Extension not installed'),
            'db.drivers' => array(
                'PDO のドライバー',
                'PDO drivers'),
            'db.sqlite.version' => array(
                'SQLite の版',
                'SQLite version'),
            'db.sqlite.old' => array(
                '最低 {min}。MySQL/MariaDB に切り替える',
                '{min} or later is required. Switch to MySQL or MariaDB'),
            'db.sqlite.json' => array(
                'JSON 関数 あり',
                'JSON functions: yes'),
            'db.sqlite.no-json' => array(
                'JSON 関数 なし',
                'JSON functions: no'),
            'db.sqlite.fts' => array(
                'FTS5 あり',
                'FTS5: yes'),
            'db.sqlite.no-fts' => array(
                'FTS5 なし',
                'FTS5: no'),
            'db.sqlite.features' => array(
                'SQLite の機能',
                'SQLite features'),
            'db.sqlite.features.note' => array(
                'サイト内検索（v2）で FTS5 を使えるかの判断材料',
                'Used to decide whether site search (v2) can use FTS5'),
            'db.sqlite.none' => array(
                'MySQL/MariaDB に切り替える。設置時にデータベースの作成が要る',
                'Switch to MySQL or MariaDB. A database has to be created when WebGenEngine is installed'),
            'db.neither' => array(
                'SQLite も MySQL も使えない',
                'Neither SQLite nor MySQL is available'),
            'db.sqlite3' => array(
                'sqlite3 拡張',
                'sqlite3 extension'),
            'db.file.outside' => array(
                '公開ディレクトリの外',
                'outside the public folder'),
            'db.file.inside' => array(
                'テスト用ディレクトリ（アクセス拒否）',
                'the test folder, access refused'),
            'db.file' => array(
                'SQLite のファイル',
                'SQLite file'),
            'db.file.no-folder' => array(
                '{where} にディレクトリを作れない',
                'Could not make a folder ({where})'),
            'db.file.works' => array(
                '読み書きできる / ジャーナル方式: {mode}（{where}）',
                'Can be read and written / journal mode: {mode} ({where})'),
            'db.file.fails' => array(
                '読み書きできない: {why}',
                'Cannot be read and written: {why}'),
            'mysql.bad.host' => array(
                'ホスト名は、管理画面に表示されるものをそのまま入れる（ポート番号は付けない）',
                'Enter the host name exactly as shown in your hosting control panel (without a port number)'),
            'mysql.bad.port' => array(
                'ポートは 1〜65535 の数字',
                'The port is a number from 1 to 65535'),
            'mysql.bad.name' => array(
                'データベース名が空か、使えない文字がある',
                'The database name is empty or has characters that cannot be used'),
            'mysql.bad.user' => array(
                'ユーザー名が空か、使えない文字がある',
                'The username is empty or has characters that cannot be used'),
            'mysql.bad.password' => array(
                'パスワードが空',
                'The password is empty'),
            'mysql.bad.prefix' => array(
                'テーブル接頭辞は、英小文字で始まる英小文字と数字（12 文字まで）のあとに「_」（例: wge_）',
                'The table prefix is lowercase letters and digits (up to 12, starting with a letter) followed by “_” (example: wge_)'),
            'mysql.bad.stem' => array(
                'テーブル接頭辞は「{stem}」で始まらないもの（版の更新の確かめが使う使い捨ての名前）',
                'The table prefix cannot start with “{stem}” (the update check uses that name for temporary tables)'),
            'mysql.no-driver' => array(
                'この PHP からは MySQL・MariaDB に接続できない。サーバーの管理画面で PHP の拡張機能を確かめる',
                'This PHP cannot connect to MySQL or MariaDB. Check the PHP extensions in your hosting control panel'),
            'mysql.input' => array(
                '入力',
                'What was entered'),
            'mysql.input.unchecked' => array(
                '確かめていない',
                'Not checked'),
            'mysql.auth' => array(
                'ユーザー名かパスワードが違う',
                'The username or password is wrong'),
            'mysql.auth.note' => array(
                'そのデータベースを使う権限が無い場合も同じ',
                'Also said when the user is not allowed to use that database'),
            'mysql.no-database' => array(
                'データベースが無い',
                'The database does not exist'),
            'mysql.no-database.note' => array(
                '管理画面に表示されるデータベース名を確かめる',
                'Check the database name shown in your hosting control panel'),
            'mysql.unreachable' => array(
                'サーバーに届かない',
                'The server cannot be reached'),
            'mysql.unreachable.note' => array(
                'ホスト名とポートを確かめる',
                'Check the host name and port'),
            'mysql.connection' => array(
                '接続',
                'Connection'),
            'mysql.connected' => array(
                '接続できた',
                'Connected'),
            'mysql.refused' => array(
                '問い合わせが断られた',
                'A query was refused'),
            'mysql.checking' => array(
                '確認の途中',
                'During the check'),
            'mysql.refused.note' => array(
                'ユーザーの権限を確かめる',
                'Check the user’s privileges'),
            'mysql.old5' => array(
                '最低 MySQL {mysql}。管理画面で MySQL 8 のデータベースを作る（ConoHa WING ではデータベースのマイグレーション）',
                'MySQL {mysql} or later is required. Create a MySQL 8 database in your hosting control panel (on ConoHa WING, use database migration)'),
            'mysql.old' => array(
                '最低 MySQL {mysql} か MariaDB {mariadb}',
                'MySQL {mysql} or later, or MariaDB {mariadb} or later, is required'),
            'mysql.collation' => array(
                '照合順序',
                'Collation'),
            'mysql.collation.none' => array(
                'この照合順序が無い。サーバー会社に確かめる',
                'This collation is missing. Contact your hosting provider'),
            'mysql.prefix' => array(
                'テーブル接頭辞',
                'Table prefix'),
            'mysql.prefix.used' => array(
                'この接頭辞の表に、利用者かページがある（ほかの WebGenEngine かもしれない）。インストーラーは止まる。別の接頭辞を使う',
                'Tables with this prefix have users or pages (perhaps another WebGenEngine). The installer would stop. Use another prefix'),
            'mysql.prefix.empty' => array(
                'この接頭辞の空の表がある（前の設置の残り。インストーラーはそのまま使う）',
                'There are empty tables with this prefix (left from an earlier installation; the installer uses them as they are)'),
            'mysql.privileges' => array(
                '権限',
                'Privileges'),
            'mysql.privileges.none' => array(
                '{name} が無い',
                '{name} is missing'),
            'mysql.privileges.none.note' => array(
                '管理画面で、このユーザーにデータベースのすべての権限を付与する',
                'In your hosting control panel, grant this user all privileges on the database'),
            'mysql.privileges.all' => array(
                '表の作成・変更・削除・参照・索引・書き込み',
                'Creating, changing, deleting, referencing, indexing and writing tables'),
            'mysql.privileges.tried' => array(
                '使い捨ての表（{table}）で試し、消した',
                'Tried with a temporary table ({table}), then deleted'),
            'ext.mbstring' => array(
                '日本語の処理に要る',
                'Needed for Japanese text'),
            'ext.dom' => array(
                'WordPress からの移行（WXR の読み込み）に要る',
                'Needed to move from WordPress (reading WXR)'),
            'ext.xmlreader' => array(
                'WordPress からの移行（大きな WXR の読み込み）に要る',
                'Needed to move from WordPress (reading large WXR files)'),
            'ext.fileinfo' => array(
                'アップロードされたファイルの種類の判定に使う。なければ自前で判定する',
                'Tells the type of uploaded files. Without it, WebGenEngine tells it by itself'),
            'ext.sodium' => array(
                'WebGenEngine は使わない（更新の署名は、同梱の純 PHP の実装で検証する）',
                'WebGenEngine does not use it (it verifies the signatures of updates with the pure PHP implementation that comes with it)'),
            'ext.openssl' => array(
                '外への HTTPS 通信に使う。なければ curl で通信する。どちらでも通信できなければ、更新はリリースの 2 つのファイルを data/updates/inbox/ に置く方法になる',
                'Used for outbound HTTPS connections. Without it, curl is used. If neither can connect, update by placing the release’s two files in data/updates/inbox/'),
            'ext.curl' => array(
                '外への通信に使う。openssl があれば、なくても通信できる',
                'Used for outbound connections. Not needed if openssl is available'),
            'ext.zip' => array(
                'WebGenEngine は使わない（zip ファイルは zlib で読み書きする）',
                'WebGenEngine does not use it (it reads and writes zip files with zlib)'),
            'ext.phar' => array(
                'WebGenEngine は使わない',
                'WebGenEngine does not use it'),
            'ext.zlib' => array(
                'インストーラーと更新のファイルの展開に使う。なければインストーラーは使えず、更新もできない',
                'Unpacks the installer’s and the updates’ files. Without it, neither the installer nor updates can be used'),
            'ext.intl' => array(
                '文字の正規化などに使う（任意）',
                'Used to normalize text and more (optional)'),
            'ext.exif' => array(
                '写真の向きや位置情報の処理に使う（任意）',
                'Used for the orientation and location data of photos (optional)'),
            'images.unused' => array(
                'WebGenEngine はサーバーで画像を処理しないため、無くても困らない（画像はブラウザで縮めて WebP・JPEG・PNG にしてから送る）',
                'Not needed: WebGenEngine does not process images on the server (the browser makes them smaller and turns them into WebP, JPEG or PNG before sending)'),
            'images.gd-formats' => array(
                'GD で書き出せる形式',
                'Formats GD can write'),
            'ini.memory.low' => array(
                '128M 未満。大きな画像の処理や書き出しで足りなくなりうる',
                'Less than 128M. It may run short when handling large images or writing out pages'),
            'ini.time.none' => array(
                '0（無制限）',
                '0 (no limit)'),
            'ini.time.seconds' => array(
                '{count} 秒',
                array('one' => '{count} second', 'other' => '{count} seconds')),
            'ini.time.note' => array(
                'Web サーバー側の時間制限は別にあり、ここでは測れない',
                'The web server has its own time limit, which cannot be measured here'),
            'ini.post.small' => array(
                'upload_max_filesize より小さい。実際の上限はこちらになる',
                'Smaller than upload_max_filesize. This is the actual limit'),
            'ini.uploads.off' => array(
                '画像をアップロードできない',
                'Images cannot be uploaded'),
            'ini.fopen.off' => array(
                '外への通信は curl に頼る',
                'Outbound connections depend on curl'),
            'ini.basedir.none' => array(
                '（設定なし）',
                '(not set)'),
            'ini.progress.note' => array(
                'アップロードの進捗表示はこれに頼らず、ブラウザ側で出す',
                'WebGenEngine shows upload progress in the browser, without this'),
            'ini.timezone.none' => array(
                '（未設定。UTC になる）',
                '(not set; UTC is used)'),
            'ini.raise' => array(
                'memory_limit を実行中に上げられるか',
                'Whether memory_limit can be raised while running'),
            'ini.raise.unneeded' => array(
                '確認不要（すでに 256M 以上か無制限）',
                'No need to check (already 256M or more, or no limit)'),
            'ini.raise.no-function' => array(
                'ini_set が無効',
                'ini_set is disabled'),
            'ini.split' => array(
                '処理を細かく分ける',
                'WebGenEngine splits the work into small parts'),
            'ini.raise.yes' => array(
                '256M まで上げられた',
                'Raised to 256M'),
            'ini.raise.no' => array(
                '上げられない',
                'Cannot be raised'),
            'ini.extend' => array(
                'set_time_limit で延ばせるか',
                'Whether set_time_limit extends the time'),
            'ini.extend.yes' => array(
                '60 秒に延ばせた',
                'Extended to 60 seconds'),
            'ini.extend.no' => array(
                '延ばせない（{count} 秒のまま）',
                array('one' => 'Cannot be extended (still {count} second)', 'other' => 'Cannot be extended (still {count} seconds)')),
            'ini.extend.no-function' => array(
                'set_time_limit が無効',
                'set_time_limit is disabled'),
            'files.docroot' => array(
                '公開ディレクトリ（DOCUMENT_ROOT）',
                'Public folder (DOCUMENT_ROOT)'),
            'files.script' => array(
                'このスクリプトの場所',
                'This script’s location'),
            'files.script.outside' => array(
                'DOCUMENT_ROOT の外にある。公開ディレクトリの判定が当てにならない',
                'Outside DOCUMENT_ROOT. What is said about the public folder cannot be relied on'),
            'files.inside' => array(
                '公開ディレクトリの中に書けるか',
                'Whether files can be written inside the public folder'),
            'files.inside.no' => array(
                '書けない: {names}',
                'No: {names}'),
            'files.inside.yes' => array(
                '書ける（テスト用ディレクトリを作った）',
                'Yes (the test folder was made)'),
            'files.modes' => array(
                '作ったファイルの権限（既定）',
                'Permissions of files made (default)'),
            'files.modes.are' => array(
                'ファイル {file} / ディレクトリ {folder} / umask {umask}',
                'File {file} / folder {folder} / umask {umask}'),
            'files.modes.note' => array(
                'ディレクトリは mkdir(0755) で作った値。Web サーバーが読めない権限なら、本体が 0644/0755 に直す',
                'The folder was made with mkdir(0755). If the web server could not read them, WebGenEngine sets 0644/0755'),
            'files.user' => array(
                'PHP の実行ユーザー',
                'User PHP runs as'),
            'files.user.same' => array(
                '{name}（このスクリプトの所有者と同じ）',
                '{name} (the same as this script’s owner)'),
            'files.user.other' => array(
                '{name}（このスクリプトの所有者と違う）',
                '{name} (not this script’s owner)'),
            'files.user.other.note' => array(
                'PHP が別のユーザーで動いている。PHP が作ったファイルを FTP で消せないことがある',
                'PHP runs as another user. Files PHP makes may not be deletable by FTP'),
            'files.outside' => array(
                '公開ディレクトリの外に書けるか',
                'Whether files can be written outside the public folder'),
            'files.outside.none' => array(
                '試せる場所が見つからない',
                'No place to try was found'),
            'files.outside.parent' => array(
                '外に書けるか（公開ディレクトリの 1 つ上）',
                'Whether files can be written outside (one level above the public folder)'),
            'files.outside.home' => array(
                '外に書けるか（ホームディレクトリ）',
                'Whether files can be written outside (home folder)'),
            'files.outside.yes' => array(
                '{folder} に書ける',
                'Can write to {folder}'),
            'files.outside.no' => array(
                '{folder} に書けない（{why}）',
                'Cannot write to {folder} ({why})'),
            'files.outside.no.note' => array(
                'データは公開ディレクトリの中に置き、アクセス拒否で守る',
                'The data goes inside the public folder, protected by refusing access'),
            'files.caution' => array(
                '注意',
                'Caution'),
            'files.caution.is' => array(
                '外に書けても安全とは限らない',
                'Outside is not always safe, even if files can be written there'),
            'files.caution.note' => array(
                'ロリポップのように、公開ディレクトリの外が別のドメインの公開領域に当たるサーバーがある。アクセス拒否の設定は省かない',
                'On some servers, such as LOLIPOP!, a folder outside the public folder belongs to another domain’s public area. The settings that refuse access are never left out'),
            'files.space' => array(
                '空き容量（参考）',
                'Free space (for reference)'),
            'files.space.note' => array(
                '共用サーバーでは契約の容量と一致しないことがある',
                'On shared hosting, this may differ from your plan’s space'),
            'files.no-folder' => array(
                'ディレクトリを作れない',
                'the folder could not be made'),
            'files.no-file' => array(
                'ファイルを書けない',
                'the file could not be written'),
            'out.streams' => array(
                'HTTPS（PHP のストリーム）',
                'HTTPS (PHP streams)'),
            'out.streams.reached' => array(
                '{host} に接続できた（HTTP {code}、{ms} ms）',
                'Connected to {host} (HTTP {code}, {ms} ms)'),
            'out.failed' => array(
                '接続できない（{why}）',
                'Could not connect ({why})'),
            'out.streams.failed.note' => array(
                'curl で通信できなければ、更新はリリースの 2 つのファイルを data/updates/inbox/ に置く方法になる',
                'If curl cannot connect either, update by placing the release’s two files in data/updates/inbox/'),
            'out.streams.none' => array(
                'allow_url_fopen か openssl がない',
                'allow_url_fopen or openssl is not available'),
            'out.streams.none.note' => array(
                'curl があればそちらを使う',
                'curl is used if it is available'),
            'out.curl' => array(
                'HTTPS（curl）',
                'HTTPS (curl)'),
            'out.curl.reached' => array(
                '{host} に接続できた（HTTP {code}）',
                'Connected to {host} (HTTP {code})'),
            'out.curl.none' => array(
                'curl が使えない',
                'curl is not available'),
            'request.https' => array(
                'PHP から見た HTTPS',
                'HTTPS as PHP sees it'),
            'request.is-https' => array(
                'HTTPS と判定',
                'Seen as HTTPS'),
            'request.is-http' => array(
                'HTTP と判定',
                'Seen as HTTP'),
            'request.https.note' => array(
                '前段のプロキシがあると、ブラウザ側の判定（「ブラウザから確かめる」）と食い違うことがある',
                'Behind a proxy, this may differ from what the browser sees (“Checks from the browser”)'),
            'request.address.note' => array(
                'ログイン試行の制限で、どの値をアクセス元として信じるかの判断材料',
                'Used to decide which value to trust as the visitor’s address when limiting sign-in attempts'),
            'cron.last' => array(
                '最後に動いた記録',
                'Last run'),
            'cron.never' => array(
                'まだない',
                'None yet'),
            'cron.never.note' => array(
                '下の「cron に登録するコマンド」を登録し、10 分ほど待ってから再表示する',
                'Register the command under “Command to register in cron” below, wait about 10 minutes, then show this page again'),
            'cron.stopped' => array(
                '15 分以上動いていない。cron の設定を確かめる',
                'It has not run for 15 minutes or more. Check the cron settings'),
            'cron.old' => array(
                'cron で動いた PHP が {min} 未満。コマンドに版付きのパスを使う',
                'cron ran a PHP older than {min}. Use a path with a version number in the command'),
            'cron.last.is' => array(
                '{at}（{age}）/ PHP {php} / {sapi}',
                '{at} ({age}) / PHP {php} / {sapi}'),
            'cron.binary' => array(
                'cron で動いた PHP の実行ファイル',
                'PHP executable that ran from cron'),
            'command.there' => array(
                'ある',
                'exists'),
            'command.blocked' => array(
                '確かめられない（open_basedir）',
                'cannot be checked: open_basedir'),
            'command.none' => array(
                'ない',
                'does not exist'),
            'page.key.wrong' => array(
                'キーが違います。',
                'The key is wrong.'),
            'page.key.again' => array(
                'もう一度キーを入力してください。',
                'Enter the key again.'),
            'page.removed' => array(
                'テスト用ファイルを削除しました。',
                'The test files have been deleted.'),
            'page.removed.all' => array(
                'テスト用ファイルとこのスクリプトを削除しました。',
                'The test files and this script have been deleted.'),
            'page.removed.not-self' => array(
                'テスト用ファイルは削除しましたが、このスクリプトは削除できませんでした。FTP で削除してください。',
                'The test files have been deleted, but this script could not be deleted. Delete it by FTP.'),
            'page.setup.title' => array(
                'WebGenEngine サーバー診断: 設定が必要です',
                'WebGenEngine server check: setup needed'),
            'page.title' => array(
                'WebGenEngine サーバー診断',
                'WebGenEngine server check'),
            'page.setup' => array(
                '設定が必要です',
                'Setup needed'),
            'page.setup.how' => array(
                'このファイルの先頭にある {key} を、16 文字以上のランダムな文字列に書き換えてから、もう一度アップロードしてください。',
                'Change {key} at the top of this file to a random string of 16 characters or more, then upload the file again.'),
            'page.setup.example' => array(
                '例（この画面を開くたびに変わります）: {key}',
                'Example (a new one each time you open this page): {key}'),
            'page.login' => array(
                'このスクリプトに設定した {key} を入力してください。',
                'Enter the {key} you set in this script.'),
            'page.login.go' => array(
                '診断を始める',
                'Start the check'),
            'page.back' => array(
                '診断に戻る',
                'Back to the check'),
            'page.when' => array(
                '診断日時 {at}・サーバー側の確認 {seconds} 秒・診断スクリプト v{version}',
                'Checked at {at} · server checks took {seconds} s · check script v{version}'),
            'page.banner' => array(
                'このページはサーバーの内部情報を表示します。終わったら、下の「後片付け」でこのスクリプトを削除してください。',
                'This page shows internal information about your server. When you are done, delete this script with “Clean up” below.'),
            'page.http' => array(
                'http で開いています。http から https への転送があると、ブラウザからの確認が正しく行えません。https で開き直してください。',
                'This page is open over http. If http is redirected to https, the checks from the browser cannot be made correctly. Open it again over https.'),
            'page.summary' => array(
                'サーバー側: NG {ng} 件、注意 {warn} 件',
                'Server: failed {ng}, warnings {warn}'),
            'page.summary.browser' => array(
                'ブラウザ側: 確認中…',
                'Browser: checking…'),
            'page.table.item' => array(
                '項目',
                'Item'),
            'page.table.result' => array(
                '結果',
                'Result'),
            'page.table.value' => array(
                '値',
                'Value'),
            'page.table.note' => array(
                'メモ',
                'Note'),
            'page.mysql' => array(
                'MySQL・MariaDB の接続を確かめる',
                'Check a MySQL or MariaDB connection'),
            'page.mysql.about' => array(
                'サーバーの管理画面で作成したデータベースに接続し、WebGenEngine が使えるか（バージョン・照合順序・InnoDB・テーブル接頭辞・権限）を確かめます。権限を確かめるため、テーブル接頭辞の付いた使い捨ての表（例: wge__probe）を作って、すぐに削除します。入力した内容は保存しません。結果の表と共有用の結果には、ホスト名・データベース名・ユーザー名・パスワードを入れません。',
                'Connects to a database you created in your hosting control panel and checks whether WebGenEngine can use it (version, collation, InnoDB, table prefix, privileges). To check the privileges, it makes a temporary table with the table prefix (example: wge__probe) and deletes it right away. What you enter is not saved. The host name, database name, username and password are left out of the table of results and the results to share.'),
            'page.mysql.host' => array(
                'ホスト名',
                'Host name'),
            'page.mysql.port' => array(
                'ポート',
                'Port'),
            'page.mysql.name' => array(
                'データベース名',
                'Database name'),
            'page.mysql.user' => array(
                'ユーザー名',
                'Username'),
            'page.mysql.password' => array(
                'パスワード',
                'Password'),
            'page.mysql.prefix' => array(
                'テーブル接頭辞',
                'Table prefix'),
            'page.mysql.go' => array(
                '接続を確かめる',
                'Check the connection'),
            'page.cron' => array(
                'cron に登録するコマンド',
                'Command to register in cron'),
            'page.cron.how' => array(
                'サーバーの管理画面で、次のどれかを 5 分間隔で 1 件だけ登録します。「ある」と出たパスを使ってください。',
                'In your hosting control panel, register just one of the following, to run every 5 minutes. Use a path marked “exists”.'),
            'page.cron.state' => array(
                '（{state}）',
                '({state})'),
            'page.cron.note' => array(
                'ロリポップは、コマンドではなく実行するファイルを、FTP のトップからのパスで指定します（PHP の版は登録した時点のものに固定されます）。実行結果のメールが不要なら、通知先を空にしてください。',
                'On LOLIPOP!, give the file to run, not a command, as a path from the top folder of FTP (the PHP version stays the one in use when you register it). If you do not need emails with the results, leave the notification address empty.'),
            'page.browser.about' => array(
                'このブラウザから、テスト用ファイルを実際に取得して確かめます。Cookie は送りません。',
                'Fetches the test files from this browser to check them. Cookies are not sent.'),
            'page.checking' => array(
                '確認中…',
                'Checking…'),
            'page.share' => array(
                '共有用の結果',
                'Results to share'),
            'page.share.about' => array(
                'パス、ホスト名、ユーザー名、IP アドレスを伏せた JSON です。伏せ方は機械的なので、保存や共有の前に中身を確かめてください。サーバー会社とプランを書き添えてから、コピーして保存します。',
                'JSON with paths, host names, usernames and IP addresses hidden. They are hidden mechanically, so look through it before you save or share it. Add your hosting provider and plan, then copy and save it.'),
            'page.share.host.example' => array(
                '例: エックスサーバー スタンダード',
                'Example: Xserver Standard'),
            'page.share.host' => array(
                'サーバー会社とプラン',
                'Hosting provider and plan'),
            'page.share.copy' => array(
                'コピー',
                'Copy'),
            'page.actions' => array(
                '操作',
                'Actions'),
            'page.actions.again' => array(
                'もう一度診断する',
                'Check again'),
            'page.actions.clean' => array(
                '後片付け（テスト用ファイルを削除）',
                'Clean up (delete the test files)'),
            'page.actions.clean-all' => array(
                '後片付け（このスクリプトも削除）',
                'Clean up (delete this script too)'),
            'page.actions.logout' => array(
                'ログアウト',
                'Sign out'),
            'js.status.warn' => array(
                '注意',
                'Warning'),
            'js.status.ng' => array(
                'NG',
                'Failed'),
            'js.status.info' => array(
                '参考',
                'Info'),
            'js.group' => array(
                'ブラウザから確かめる',
                'Checks from the browser'),
            'js.no-connection' => array(
                '接続できない',
                'Could not connect'),
            'js.no-connection.why' => array(
                '接続できない（{why}）',
                'Could not connect ({why})'),
            'js.cache.same' => array(
                '同じ値が返った',
                'The same value came back'),
            'js.cache.new' => array(
                '毎回違う値が返った',
                'A different value came back each time'),
            'js.cache.headers' => array(
                '{said}（{headers}）',
                '{said} ({headers})'),
            'js.plain' => array(
                '対照: 保護していないファイル',
                'For comparison: a file that is not protected'),
            'js.deny' => array(
                'データディレクトリの拒否（Require all denied）',
                'Refusing access to the data folder (Require all denied)'),
            'js.exec' => array(
                '対照: サブディレクトリでの PHP の実行',
                'For comparison: running PHP in a subfolder'),
            'js.no-php' => array(
                '書き出し先の .php の拒否',
                'Refusing .php where pages are written'),
            'js.static' => array(
                '書き出し先の静的ファイル',
                'Static files where pages are written'),
            'js.rewrite' => array(
                '.htaccess の書き換え（RewriteRule）',
                'Rewriting in .htaccess (RewriteRule)'),
            'js.options' => array(
                '.htaccess の Options -Indexes',
                'Options -Indexes in .htaccess'),
            'js.cache.no-store' => array(
                '前段キャッシュ（no-store を付けた応答）',
                'Cache in front of the server (responses with no-store)'),
            'js.cache.plain' => array(
                '前段キャッシュ（キャッシュ指定のない応答）',
                'Cache in front of the server (responses that say nothing about caching)'),
            'js.plain.no' => array(
                'テスト用ファイルに届かない。以下の結果は当てにならない',
                'The test files cannot be reached. The results below cannot be relied on'),
            'js.deny.no' => array(
                '拒否が効かない。データを公開ディレクトリの中に置けない',
                'Access is not refused. The data cannot be placed inside the public folder'),
            'js.deny.yes' => array(
                '中身は取得できなかった',
                'The contents could not be fetched'),
            'js.exec.no' => array(
                'サブディレクトリで PHP が動かない。次の項目の判定が当てにならない',
                'PHP does not run in a subfolder. The next result cannot be relied on'),
            'js.no-php.ran' => array(
                '拒否が効かず、PHP が実行された',
                'Access was not refused, and PHP ran'),
            'js.no-php.source' => array(
                'PHP のソースがそのまま見えた',
                'The PHP source was shown as it is'),
            'js.static.no' => array(
                '.php の拒否設定が、静的ファイルまで止めている',
                'The setting that refuses .php stops static files too'),
            'js.rewrite.no' => array(
                'mod_rewrite が使えないか、.htaccess で許可されていない',
                'mod_rewrite is not available, or not allowed in .htaccess'),
            'js.options.ignored' => array(
                '.htaccess が読まれていないようなので、確かめられていない',
                'Not checked, because .htaccess does not seem to be read'),
            'js.options.no' => array(
                'Options の指定が許可されていない',
                'Options is not allowed'),
            'js.https.here' => array(
                'https で表示している',
                'This page is open over https'),
            'js.https.too' => array(
                'https でも接続できる',
                'https can be used too'),
            'js.https.again' => array(
                'https で開き直して、もう一度確かめる',
                'Open this page over https and check again'),
            'js.https.no' => array(
                'HTTPS が使えない。サーバーの管理画面で無料 SSL を有効にする',
                'HTTPS is not available. Enable free SSL in your hosting control panel'),
            'js.cache.no-store.kept' => array(
                'no-store を付けてもキャッシュされた',
                'Cached even with no-store'),
            'js.cache.plain.kept' => array(
                'PHP の応答も既定でキャッシュされる。no-store が必須',
                'PHP’s responses are cached by default too. no-store is required'),
            'js.cache.plain.not' => array(
                'この設定ではキャッシュされなかった。サーバーの高速化設定によって変わる',
                'Not cached with the current settings. This changes with the server’s speed-up settings'),
            'js.selected' => array(
                '選択しました。手動でコピーしてください',
                'Selected. Copy it by hand'),
            'js.clean.ask' => array(
                'テスト用ファイルとこのスクリプトを削除します。よろしいですか？',
                'Delete the test files and this script?'),
            'js.copied' => array(
                'コピーしました',
                'Copied'),
            'js.summary' => array(
                'ブラウザ側: NG {ng} 件、注意 {warn} 件',
                'Browser: failed {ng}, warnings {warn}'),
            'page.lang' => array(
                '表示する言語',
                'Display language'),
        );
    }
    return $table;
}


/* ---------- 画面 ---------- */

function wge_status_label($status)
{
    $labels = array('ok' => 'OK', 'warn' => wge_t('js.status.warn'), 'ng' => wge_t('js.status.ng'), 'info' => wge_t('js.status.info'));
    return isset($labels[$status]) ? $labels[$status] : $status;
}

function wge_page_start($title, $nonce)
{
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'nonce-" . $nonce
        . "'; connect-src 'self' https:; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="<?= wge_h(wge_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= wge_h($title) ?></title>
<style nonce="<?= wge_h($nonce) ?>">
:root { --bg: #fafaf8; --fg: #1d1d1b; --muted: #5f5f5a; --line: #deded8; --card: #ffffff;
  --ok: #1f7a3d; --warn: #9a5b00; --ng: #b3261e; --info: #4a5568; --accent: #2457a6; }
@media (prefers-color-scheme: dark) {
  :root { --bg: #161615; --fg: #ececea; --muted: #a5a59e; --line: #34342f; --card: #1f1f1d;
    --ok: #6fcf8e; --warn: #f0b45a; --ng: #ff8a80; --info: #b8c0cc; --accent: #8ab4f8; }
}
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--fg); font: 15px/1.6 system-ui, -apple-system, "Hiragino Sans", "Yu Gothic UI", sans-serif; }
main { max-width: 1080px; margin: 0 auto; padding: 24px 16px 64px; }
h1 { font-size: 1.5rem; margin: 0 0 8px; }
h2 { font-size: 1.15rem; margin: 32px 0 8px; }
p { margin: 8px 0; }
.muted { color: var(--muted); }
.banner { border: 1px solid var(--warn); border-radius: 8px; padding: 10px 14px; margin: 16px 0; }
.summary { display: flex; flex-wrap: wrap; gap: 8px 24px; margin: 12px 0; }
.table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 8px; background: var(--card); }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; vertical-align: top; padding: 8px 10px; border-bottom: 1px solid var(--line); }
tr:last-child td { border-bottom: 0; }
th { font-size: .85rem; color: var(--muted); font-weight: 600; }
td.value { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: .85rem; word-break: break-all; }
/* English breaks between its words; Japanese has none to keep together. */
td.value:lang(en) { word-break: normal; overflow-wrap: anywhere; }
td.note { color: var(--muted); font-size: .9rem; }
.badge { display: inline-block; min-width: 3.2em; text-align: center; border-radius: 999px; padding: 0 8px; font-size: .8rem; font-weight: 700; border: 1px solid currentColor; }
.badge.ok { color: var(--ok); } .badge.warn { color: var(--warn); } .badge.ng { color: var(--ng); } .badge.info { color: var(--info); }
code, textarea, input[type=text], input[type=password] { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; }
ul.commands { padding-left: 1.2em; }
ul.commands code { word-break: break-all; }
textarea { width: 100%; min-height: 220px; font-size: .8rem; background: var(--card); color: var(--fg); border: 1px solid var(--line); border-radius: 8px; padding: 8px; }
input[type=text], input[type=password] { width: 100%; max-width: 420px; padding: 8px; font-size: 1rem; background: var(--card); color: var(--fg); border: 1px solid var(--line); border-radius: 6px; }
button, .button { font: inherit; padding: 8px 14px; border-radius: 6px; border: 1px solid var(--line); background: var(--card); color: var(--fg); cursor: pointer; text-decoration: none; display: inline-block; }
button.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
button.danger { color: var(--ng); border-color: var(--ng); }
.actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 12px 0; }
.actions form { margin: 0; }
.error { color: var(--ng); }
nav.lang { display: flex; gap: 4px 16px; justify-content: flex-end; margin-bottom: 8px; }
nav.lang a { color: var(--accent); padding: 4px 0; }
nav.lang a[aria-current] { color: var(--fg); font-weight: 600; text-decoration: none; }
[hidden] { display: none !important; }
</style>
</head>
<body>
<main>
<?php
}

// 言語の切り替え。後片付けのあとの画面には出さない（押すと診断し直し、テスト用ファイルをまた作るため）。
// MySQL・MariaDB を確かめた画面にも出さない（押すと、結果と入力した内容が消えるため）
function wge_render_lang_switch()
{
    $self = rawurlencode(basename(__FILE__));
    echo '<nav class="lang" aria-label="' . wge_h(wge_t('page.lang')) . '">';
    foreach (array('ja' => '日本語', 'en' => 'English') as $lang => $name) {
        echo '<a href="' . wge_h($self . '?lang=' . $lang) . '" lang="' . $lang . '" hreflang="' . $lang . '"' . ($lang === wge_lang() ? ' aria-current="true"' : '') . '>' . $name . '</a>';
    }
    echo "</nav>\n";
}

function wge_page_end()
{
    echo "</main>\n</body>\n</html>\n";
}

function wge_render_setup_page()
{
    $nonce = base64_encode(random_bytes(16));
    wge_page_start(wge_t('page.setup.title'), $nonce);
    wge_render_lang_switch();
    ?>
<h1><?= wge_h(wge_t('page.setup')) ?></h1>
<p><?= wge_html('page.setup.how', array('key' => '<code>ACCESS_KEY</code>')) ?></p>
<p class="muted"><?= wge_html('page.setup.example', array('key' => '<code>' . wge_h(bin2hex(random_bytes(16))) . '</code>')) ?></p>
<?php
    wge_page_end();
}

function wge_render_login_page($error)
{
    $nonce = base64_encode(random_bytes(16));
    wge_page_start(wge_t('page.title'), $nonce);
    wge_render_lang_switch();
    ?>
<h1><?= wge_h(wge_t('page.title')) ?></h1>
<p><?= wge_html('page.login', array('key' => '<code>ACCESS_KEY</code>')) ?></p>
<?php if ($error !== '') { ?><p class="error"><?= wge_h($error) ?></p><?php } ?>
<form method="post" action="<?= wge_h(basename(__FILE__)) ?>">
  <input type="hidden" name="op" value="login">
  <p><input type="password" name="key" autocomplete="off" required aria-label="ACCESS_KEY"></p>
  <p><button type="submit" class="primary"><?= wge_h(wge_t('page.login.go')) ?></button></p>
</form>
<?php
    wge_page_end();
}

function wge_render_message_page($message, $linkBack)
{
    $nonce = base64_encode(random_bytes(16));
    wge_page_start(wge_t('page.title'), $nonce);
    ?>
<h1><?= wge_h(wge_t('page.title')) ?></h1>
<p><?= wge_h($message) ?></p>
<?php if ($linkBack) { ?><p><a class="button" href="<?= wge_h(basename(__FILE__)) ?>"><?= wge_h(wge_t('page.back')) ?></a></p><?php } ?>
<?php
    wge_page_end();
}

// $mysql: MySQL・MariaDB の接続の入力（画面のフォームから。null なら確かめない）
function wge_render_report_page($mysql = null)
{
    $started = microtime(true);
    $workFailed = wge_prepare_work_dir();
    $rows = wge_collect_server_checks($workFailed);
    if ($mysql !== null) {
        $rows = array_merge($rows, wge_check_mysql($mysql));
    }
    // フォームに戻す値（パスワードは戻さない）
    $form = $mysql !== null ? $mysql : array('host' => 'localhost', 'port' => '3306', 'name' => '', 'user' => '', 'prefix' => 'wge_');
    $elapsed = round(microtime(true) - $started, 2);

    $counts = array('ng' => 0, 'warn' => 0);
    foreach ($rows as $row) {
        if (isset($counts[$row['status']])) {
            $counts[$row['status']]++;
        }
    }

    $groups = array();
    foreach ($rows as $row) {
        $groups[$row['groupId']][] = $row;
    }

    $config = array(
        'work' => wge_work_dir_name() . '/',
        'marker' => PROBE_MARKER,
        'toolVersion' => TOOL_VERSION,
        'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        'words' => wge_words_for_script(),
        'server' => wge_mask_rows($rows),
    );
    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
    $jsonFlags |= defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : JSON_PARTIAL_OUTPUT_ON_ERROR;

    $nonce = base64_encode(random_bytes(16));
    $csrf = wge_csrf_value();
    $self = basename(__FILE__);
    wge_page_start(wge_t('page.title'), $nonce);
    if ($mysql === null) {
        wge_render_lang_switch();
    }
    ?>
<h1><?= wge_h(wge_t('page.title')) ?></h1>
<p class="muted"><?= wge_html('page.when', array('at' => wge_h(date('Y-m-d H:i:s T')), 'seconds' => wge_h($elapsed), 'version' => wge_h(TOOL_VERSION))) ?></p>
<div class="banner"><?= wge_h(wge_t('page.banner')) ?></div>
<p id="wge-http-warning" class="banner" hidden><?= wge_h(wge_t('page.http')) ?></p>

<div class="summary">
  <div><?= wge_html('page.summary', array('ng' => '<strong>' . (int)$counts['ng'] . '</strong>', 'warn' => '<strong>' . (int)$counts['warn'] . '</strong>')) ?></div>
  <div id="wge-browser-summary"><?= wge_h(wge_t('page.summary.browser')) ?></div>
</div>

<?php foreach ($groups as $groupRows) { ?>
<h2><?= wge_h($groupRows[0]['group']) ?></h2>
<div class="table-wrap"><table>
<thead><tr><th scope="col"><?= wge_h(wge_t('page.table.item')) ?></th><th scope="col"><?= wge_h(wge_t('page.table.result')) ?></th><th scope="col"><?= wge_h(wge_t('page.table.value')) ?></th><th scope="col"><?= wge_h(wge_t('page.table.note')) ?></th></tr></thead>
<tbody>
<?php foreach ($groupRows as $row) { ?>
<tr><td><?= wge_h($row['item']) ?></td><td><span class="badge <?= wge_h($row['status']) ?>"><?= wge_h(wge_status_label($row['status'])) ?></span></td><td class="value"><?= wge_h($row['value']) ?></td><td class="note"><?= wge_h($row['note']) ?></td></tr>
<?php } ?>
</tbody></table></div>
<?php } ?>

<h2 id="wge-mysql"><?= wge_h(wge_t('page.mysql')) ?></h2>
<p class="muted"><?= wge_h(wge_t('page.mysql.about')) ?></p>
<form method="post" action="<?= wge_h($self) ?>#wge-mysql" class="mysql-form">
  <input type="hidden" name="op" value="mysql"><input type="hidden" name="csrf" value="<?= wge_h($csrf) ?>">
  <p><label><?= wge_h(wge_t('page.mysql.host')) ?><br><input type="text" name="host" value="<?= wge_h($form['host']) ?>" autocomplete="off" spellcheck="false"></label></p>
  <p><label><?= wge_h(wge_t('page.mysql.port')) ?><br><input type="text" name="port" value="<?= wge_h($form['port']) ?>" inputmode="numeric" autocomplete="off"></label></p>
  <p><label><?= wge_h(wge_t('page.mysql.name')) ?><br><input type="text" name="name" value="<?= wge_h($form['name']) ?>" autocomplete="off" spellcheck="false"></label></p>
  <p><label><?= wge_h(wge_t('page.mysql.user')) ?><br><input type="text" name="user" value="<?= wge_h($form['user']) ?>" autocomplete="off" spellcheck="false"></label></p>
  <p><label><?= wge_h(wge_t('page.mysql.password')) ?><br><input type="password" name="password" autocomplete="off"></label></p>
  <p><label><?= wge_h(wge_t('page.mysql.prefix')) ?><br><input type="text" name="prefix" value="<?= wge_h($form['prefix']) ?>" autocomplete="off" spellcheck="false"></label></p>
  <p><button type="submit"><?= wge_h(wge_t('page.mysql.go')) ?></button></p>
</form>

<h2><?= wge_h(wge_t('page.cron')) ?></h2>
<p><?= wge_h(wge_t('page.cron.how')) ?></p>
<ul class="commands">
<?php foreach (wge_cli_candidates() as $candidate) { ?>
  <li><code><?= wge_h(wge_shell_quote($candidate['path']) . ' ' . wge_shell_quote(__FILE__)) ?></code> <span class="muted"><?= wge_h(wge_t('page.cron.state', array('state' => $candidate['state']))) ?></span></li>
<?php } ?>
</ul>
<p class="muted"><?= wge_h(wge_t('page.cron.note')) ?></p>

<h2><?= wge_h(wge_t('js.group')) ?></h2>
<p class="muted"><?= wge_h(wge_t('page.browser.about')) ?></p>
<div class="table-wrap"><table>
<thead><tr><th scope="col"><?= wge_h(wge_t('page.table.item')) ?></th><th scope="col"><?= wge_h(wge_t('page.table.result')) ?></th><th scope="col"><?= wge_h(wge_t('page.table.value')) ?></th><th scope="col"><?= wge_h(wge_t('page.table.note')) ?></th></tr></thead>
<tbody id="wge-browser-rows"><tr><td colspan="4"><?= wge_h(wge_t('page.checking')) ?></td></tr></tbody>
</table></div>

<h2><?= wge_h(wge_t('page.share')) ?></h2>
<p class="muted"><?= wge_h(wge_t('page.share.about')) ?></p>
<p><input type="text" id="wge-host-label" placeholder="<?= wge_h(wge_t('page.share.host.example')) ?>" aria-label="<?= wge_h(wge_t('page.share.host')) ?>"></p>
<textarea id="wge-share" readonly aria-label="<?= wge_h(wge_t('page.share')) ?>"></textarea>
<div class="actions"><button type="button" id="wge-copy"><?= wge_h(wge_t('page.share.copy')) ?></button><span id="wge-copy-status" class="muted"></span></div>

<h2><?= wge_h(wge_t('page.actions')) ?></h2>
<div class="actions">
  <a class="button" href="<?= wge_h($self) ?>"><?= wge_h(wge_t('page.actions.again')) ?></a>
  <form method="post" action="<?= wge_h($self) ?>"><input type="hidden" name="op" value="cleanup"><input type="hidden" name="csrf" value="<?= wge_h($csrf) ?>"><button type="submit"><?= wge_h(wge_t('page.actions.clean')) ?></button></form>
  <form method="post" action="<?= wge_h($self) ?>" id="wge-selfdelete"><input type="hidden" name="op" value="selfdelete"><input type="hidden" name="csrf" value="<?= wge_h($csrf) ?>"><button type="submit" class="danger"><?= wge_h(wge_t('page.actions.clean-all')) ?></button></form>
  <form method="post" action="<?= wge_h($self) ?>"><input type="hidden" name="op" value="logout"><input type="hidden" name="csrf" value="<?= wge_h($csrf) ?>"><button type="submit"><?= wge_h(wge_t('page.actions.logout')) ?></button></form>
</div>

<script type="application/json" id="wge-config"><?= json_encode($config, $jsonFlags) ?></script>
<script nonce="<?= wge_h($nonce) ?>">
(function () {
  'use strict';
  var cfg = JSON.parse(document.getElementById('wge-config').textContent);
  var LABELS = { ok: 'OK', warn: t('js.status.warn'), ng: t('js.status.ng'), info: t('js.status.info') };
  var tbody = document.getElementById('wge-browser-rows');
  var results = [];

  // cfg.words の文。{name} に値を 1 度だけ入れる
  function t(key, values) {
    var said = Object.prototype.hasOwnProperty.call(cfg.words, key) ? cfg.words[key] : key;
    return said.replace(/\{([a-z]+)\}/g, function (whole, name) {
      return values && Object.prototype.hasOwnProperty.call(values, name) ? String(values[name]) : whole;
    });
  }

  function rand() { return Math.random().toString(36).slice(2) + Date.now().toString(36); }
  function sleep(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }
  function has(r, text) { return r.text.indexOf(text) !== -1; }

  function cell(tr, text, className) {
    var td = document.createElement('td');
    td.textContent = text;
    if (className) { td.className = className; }
    tr.appendChild(td);
    return td;
  }

  // id は言語によらない名前（サーバー側の行の wge_add と同じ考え）
  function add(id, item, status, value, note) {
    results.push({ id: 'browser/' + id, group: t('js.group'), item: item, status: status, value: value, note: note || '' });
    var tr = document.createElement('tr');
    cell(tr, item);
    var badge = document.createElement('span');
    badge.className = 'badge ' + status;
    badge.textContent = LABELS[status];
    cell(tr, '').appendChild(badge);
    cell(tr, value, 'value');
    cell(tr, note || '', 'note');
    tbody.appendChild(tr);
  }

  async function get(url, options) {
    var opts = Object.assign({ credentials: 'omit', cache: 'no-store' }, options || {});
    try {
      var response = await fetch(url, opts);
      var text = '';
      try { text = await response.text(); } catch (e) { text = ''; }
      return { status: response.status, text: text, headers: response.headers };
    } catch (e) {
      return { status: 0, text: '', headers: null, error: String((e && e.message) || e) };
    }
  }

  function describe(r) {
    if (r.status) { return 'HTTP ' + r.status; }
    return r.error ? t('js.no-connection.why', { why: r.error }) : t('js.no-connection');
  }

  function probe(path) { return cfg.work + path + '?t=' + rand(); }

  function nonceOf(r) {
    if (r.status !== 200) { return null; }
    try { return JSON.parse(r.text).nonce || null; } catch (e) { return null; }
  }

  function cacheHeaders(r) {
    if (!r.headers) { return ''; }
    var names = ['age', 'x-cache', 'x-cache-status', 'x-proxy-cache', 'x-litespeed-cache', 'via', 'server'];
    var found = [];
    names.forEach(function (name) {
      var value = r.headers.get(name);
      if (value) { found.push(name + ': ' + value); }
    });
    return found.join(', ');
  }

  async function samePair(mode) {
    var url = location.pathname + '?action=nonce&mode=' + mode + '&run=' + rand();
    var first = await get(url, { cache: 'default' });
    await sleep(500);
    var second = await get(url, { cache: 'default' });
    var a = nonceOf(first);
    var b = nonceOf(second);
    if (!a || !b) { return { same: null, text: describe(first) + ' / ' + describe(second) }; }
    var headers = cacheHeaders(second);
    var said = a === b ? t('js.cache.same') : t('js.cache.new');
    return { same: a === b, text: headers === '' ? said : t('js.cache.headers', { said: said, headers: headers }) };
  }

  async function run() {
    tbody.textContent = '';
    if (location.protocol !== 'https:') { document.getElementById('wge-http-warning').hidden = false; }

    var r = await get(probe('plain/secret.txt'));
    var reachable = r.status === 200 && has(r, 'WGE-PLAIN-OK');
    add('plain', t('js.plain'), reachable ? 'ok' : 'ng', describe(r),
      reachable ? '' : t('js.plain.no'));

    r = await get(probe('deny/secret.txt'));
    var leaked = has(r, 'WGE-DENY-LEAKED');
    add('deny', t('js.deny'), leaked ? 'ng' : 'ok', describe(r),
      leaked ? t('js.deny.no') : t('js.deny.yes'));

    r = await get(probe('exec/probe.php'));
    var executes = has(r, cfg.marker);
    add('exec', t('js.exec'), executes ? 'ok' : 'warn', describe(r),
      executes ? '' : t('js.exec.no'));

    r = await get(probe('nophp/probe.php'));
    var ran = has(r, cfg.marker);
    // 開始タグを分けて書くのは、このファイル自体が PHP として読まれるため
    var source = has(r, '<' + '?php');
    add('no-php', t('js.no-php'), (ran || source) ? 'ng' : 'ok', describe(r),
      ran ? t('js.no-php.ran') : (source ? t('js.no-php.source') : ''));

    r = await get(probe('nophp/ok.html'));
    var staticOk = r.status === 200 && has(r, 'WGE-STATIC-OK');
    add('static', t('js.static'), staticOk ? 'ok' : 'ng', describe(r),
      staticOk ? '' : t('js.static.no'));

    r = await get(probe('rewrite/virtual'));
    var rewrites = has(r, 'WGE-REWRITE-OK');
    add('rewrite', t('js.rewrite'), rewrites ? 'ok' : 'ng', describe(r),
      rewrites ? '' : t('js.rewrite.no'));

    r = await get(probe('opts/ok.txt'));
    var options = has(r, 'WGE-OPTIONS-OK');
    // 拒否が 2 つとも効かないなら、.htaccess そのものが読まれていない
    var ignored = leaked && ran;
    add('options', t('js.options'), options ? (ignored ? 'warn' : 'ok') : 'ng', describe(r),
      options ? (ignored ? t('js.options.ignored') : '')
        : (r.status === 500 ? t('js.options.no') : ''));

    if (location.protocol === 'https:') {
      add('https', 'HTTPS', 'ok', t('js.https.here'), '');
    } else {
      r = await get('https://' + location.host + location.pathname + '?action=nonce&mode=nostore&run=' + rand(), { mode: 'cors' });
      var httpsOk = r.status === 200;
      add('https', 'HTTPS', httpsOk ? 'warn' : 'ng', httpsOk ? t('js.https.too') : describe(r),
        httpsOk ? t('js.https.again') : t('js.https.no'));
    }

    var noStore = await samePair('nostore');
    add('cache-no-store', t('js.cache.no-store'), noStore.same === null ? 'warn' : (noStore.same ? 'ng' : 'ok'), noStore.text,
      noStore.same ? t('js.cache.no-store.kept') : '');

    var plain = await samePair('plain');
    add('cache-plain', t('js.cache.plain'), plain.same === null ? 'warn' : 'info', plain.text,
      plain.same ? t('js.cache.plain.kept')
        : t('js.cache.plain.not'));

    finish();
  }

  function finish() {
    var ng = 0;
    var warn = 0;
    results.forEach(function (row) {
      if (row.status === 'ng') { ng++; }
      if (row.status === 'warn') { warn++; }
    });
    document.getElementById('wge-browser-summary').textContent = t('js.summary', { ng: ng, warn: warn });
    renderShare();
  }

  function renderShare() {
    document.getElementById('wge-share').value = JSON.stringify({
      tool: 'WebGenEngine diagnose',
      toolVersion: cfg.toolVersion,
      generatedAt: cfg.generatedAt,
      lang: document.documentElement.lang,
      host: document.getElementById('wge-host-label').value,
      server: cfg.server,
      browser: results
    }, null, 2);
  }

  document.getElementById('wge-host-label').addEventListener('input', renderShare);
  document.getElementById('wge-copy').addEventListener('click', function () {
    var area = document.getElementById('wge-share');
    var status = document.getElementById('wge-copy-status');
    function fallback() {
      area.select();
      status.textContent = document.execCommand('copy') ? t('js.copied') : t('js.selected');
    }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(area.value).then(function () { status.textContent = t('js.copied'); }, fallback);
    } else {
      fallback();
    }
  });
  document.getElementById('wge-selfdelete').addEventListener('submit', function (event) {
    if (!window.confirm(t('js.clean.ask'))) { event.preventDefault(); }
  });

  run();
})();
</script>
<?php
    wge_page_end();
}
