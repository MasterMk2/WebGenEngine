<?php
// The installer's check of the server (docs/design/installer.md §16), through PHP's built-in server:
//   S  the build: tools/diagnose.php's text put in once, turned on; the installer's own text has none
//      of it; the one call out is to diagnose.php's fixed address; the limits file named as Rewrites
//      reads it; diagnose.php with a statement outside its functions, a closing tag, or what PHP
//      cannot read stops the build, nothing written
//   U  the notices made of the checks' rows (wgi_notices), case by case, and their words
//   R  the call out follows no redirect (to another port here, then to plain HTTP): a redirect over
//      TLS checked is taken as reached; the answer's text is never in the rows
//   P  before the FTP check, no check (and nothing reached)
//   A  a server with room enough: the notices (each a warning, never a stop), the call out to the fixed
//      address alone (never one sent with the request), nothing written; then the settings: the
//      limits file in the data folder
//   B  a server with little memory and time, set_time_limit disabled: said, and kept so
// The fixed address is the copy's, made to point at a port of this computer that counts who comes.
//   php packages/server/test-installer-diagnose.php

declare(strict_types=1);

$failures = [];
$passed = 0;

function check(bool $ok, string $what): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
    } else {
        $failures[] = $what;
    }
}

/** One request: [status, Set-Cookie lines, body]. A JSON body is sent as the installer's page sends it. */
function http(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $lines = [];
    if ($body !== null) {
        $headers += ['Content-Type' => 'application/json', 'X-WGE-Request' => '1'];
    }
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $lines),
        'content' => $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 60,
    ]]);
    $out = @file_get_contents($url, false, $context);
    $status = 0;
    $cookies = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        } elseif (stripos($line, 'set-cookie:') === 0) {
            $cookies[] = trim(substr($line, 11));
        }
    }
    return [$status, $cookies, $out === false ? '' : $out];
}

/** A step of the installer: [status, the answer]. */
function step(string $url, array $body, array $browser): array
{
    [$status, , $out] = http('POST', $url, $body, $browser);
    $answer = json_decode($out, true);
    return [$status, is_array($answer) ? $answer : ['raw' => $out]];
}

/** PHP's built-in server on a free port of this computer, for $root ($ini: -d settings): [process, origin]. */
function serve(string $root, array $ini = []): array
{
    $port = freePort();
    $args = [PHP_BINARY];
    foreach ($ini as $setting) {
        $args[] = '-d';
        $args[] = $setting;
    }
    $run = proc_open([...$args, '-S', "127.0.0.1:{$port}", '-t', $root], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(100_000);
    }
    return [$run, "http://127.0.0.1:{$port}"];
}

/** A port of this computer nothing listens on (as the moment it was asked). */
function freePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    return $port;
}

/**
 * A port that takes each connection, writes a line to $log for it and closes it at once (so a call
 * out to it fails at once, and is counted): [process, port]. Its first line is this test's own.
 */
function listener(string $log): array
{
    $port = freePort();
    $code = '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '"); while (true) { $c = @stream_socket_accept($s, 600); if ($c === false) { continue; } file_put_contents(' . var_export($log, true) . ', "x\n", FILE_APPEND); fclose($c); }';
    $run = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 50 && heard($log) === 0; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($socket !== false) {
            fclose($socket);
        }
        usleep(100_000);
    }
    return [$run, $port];
}

/**
 * As listener(), but each connection is answered: over TLS with $cert (a PEM of a certificate and its
 * key) where given, the request read, then $reply written as it is: [process, port].
 */
function answerer(string $log, string $reply, ?string $cert = null): array
{
    $port = freePort();
    $code = '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(["ssl" => ' . var_export($cert === null ? [] : ['local_cert' => $cert], true) . '])); '
        . 'while (true) { $c = @stream_socket_accept($s, 600); if ($c === false) { continue; } file_put_contents(' . var_export($log, true) . ', "x\n", FILE_APPEND); stream_set_timeout($c, 5); '
        . ($cert === null ? '' : 'if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) { @fclose($c); continue; } ')
        . '$in = ""; while (!str_contains($in, "\r\n\r\n") && is_string($got = @fread($c, 8192)) && $got !== "") { $in .= $got; } @fwrite($c, ' . var_export($reply, true) . '); @fclose($c); }';
    $run = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 50 && heard($log) === 0; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($socket !== false) {
            fclose($socket);
        }
        usleep(100_000);
    }
    return [$run, $port];
}

/** The connections a listener took (its first, this test's own, among them). */
function heard(string $log): int
{
    clearstatcache();
    return substr_count((string) @file_get_contents($log), "x\n");
}

function removeTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                removeTree("{$path}/{$name}");
            }
        }
        @chmod($path, 0700);
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

/** Every file below $dir with its size and time: what a request changed there. */
function listing(string $dir): array
{
    clearstatcache();
    $all = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $path => $info) {
        $all[substr((string) $path, strlen($dir))] = $info->isDir() ? 'dir' : $info->getSize() . ' ' . md5_file((string) $path);
    }
    ksort($all);
    return $all;
}

/** An installer put alone in a public folder of its own, its server started: [origin, browser, the editor's folder, the place, process, the name to rename to]. */
function openInstaller(string $build, string $what, array $ini): array
{
    $place = sys_get_temp_dir() . '/wge-idg-' . bin2hex(random_bytes(6));
    mkdir("{$place}/cms", 0755, true);
    mkdir("{$place}/public_html", 0755);
    copy($build, "{$place}/cms/wge-install.php");
    [$run, $origin] = serve("{$place}/cms", $ini);
    [$status, $cookies, $out] = http('POST', "{$origin}/wge-install.php", ['do' => 'state', 'fresh' => true], ['Origin' => $origin]);
    $cookie = null;
    foreach ($cookies as $c) {
        if (preg_match('/^(wge-install=[A-Za-z0-9_-]{43});/', $c, $m) === 1) {
            $cookie = $m[1];
        }
    }
    $name = (string) (json_decode($out, true)['name'] ?? '');
    check($status === 200 && $cookie !== null && preg_match('/^wge-install-[0-9a-f]{20}\.php$/D', $name) === 1, "{$what}: the installer answers, with a cookie and the name to rename to ({$status})");
    return [$origin, ['Cookie' => (string) $cookie, 'Origin' => $origin], "{$place}/cms", $place, $run, $name];
}

/** The steps from the site's place to the settings written: WebGenEngine's folder. */
function setUp(string $url, array $browser, string $place, string $what): ?string
{
    [$status, $site] = step($url, ['do' => 'site', 'editorUrl' => "{$browser['Origin']}/", 'siteUrl' => 'http://localhost:9/', 'site' => ['path' => 'public_html']], $browser);
    $homes = glob("{$place}/wge-[0-9a-f]*", GLOB_ONLYDIR) ?: [];
    check($status === 200 && count($homes) === 1, "{$what}: the site's place taken ({$status} " . json_encode($site, JSON_UNESCAPED_UNICODE) . ')');
    [$status] = step($url, ['do' => 'checked', 'control' => true, 'editor' => true, 'deny' => true, 'site' => true, 'siteScript' => true, 'home' => true, 'image' => true], $browser);
    $requests = 0;
    do {
        [$extracted, $got] = step($url, ['do' => 'extract'], $browser);
        $requests++;
    } while ($extracted === 200 && ($got['done'] ?? null) === false && $requests < 30);
    [$configured, $got] = step($url, ['do' => 'configure'], $browser);
    check($status === 200 && $extracted === 200 && $configured === 200 && ($got['preflight'] ?? '') === 'index.php', "{$what}: the files put in place, the settings written ({$configured} " . ($got['reason'] ?? '') . ')');
    return $homes[0] ?? null;
}

function finish(): never
{
    global $passed, $failures;
    fwrite(STDOUT, sprintf("installer-diagnose (php %s): %d passed, %d failed\n", PHP_VERSION, $passed, count($failures)));
    foreach ($failures as $f) {
        fwrite(STDOUT, "  FAIL: {$f}\n");
    }
    exit($failures === [] ? 0 : 1);
}

$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/wge-idg-build-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
$places = [$tmp];
$runs = [];

/** tools/build-installer.php run in $cwd (a copy, or the repository) to write $out: [its exit code, what it said]. */
$building = static function (string $cwd, string $out, array $ini = []): array {
    $run = proc_open([PHP_BINARY, ...$ini, "{$cwd}/tools/build-installer.php", $out, '--update-keys=' . __DIR__ . '/fixtures/update-keys-tests.txt'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($run), trim($said)];
};
/** The same, where it must make an installer: its text, or ''. */
$build = static function (string $cwd, string $out, string $what) use ($building): string {
    [$code, $said] = $building($cwd, $out);
    check($code === 0 && is_file($out), "{$what}: build-installer makes an installer: {$said}");
    return (string) @file_get_contents($out);
};

// ------------------------------------------------- S: the build
$template = (string) file_get_contents("{$root}/tools/installer.php");
$diagnose = (string) file_get_contents("{$root}/tools/diagnose.php");
$release = $build($root, "{$tmp}/release.php", 'S');
$code = substr($release, 0, (int) strpos($release, "__halt_compiler();\n"));
check(substr_count($template, "define('WGE_DIAGNOSE', false);") === 1 && preg_match('/^function wge_/m', $template) === 0 && !str_contains($template, 'const OUTBOUND_TEST_URL'), 'S: the installer\'s own text has the check turned off, and none of its code');
check(substr_count($code, "define('WGE_DIAGNOSE', true);") === 1 && !str_contains($code, "define('WGE_DIAGNOSE', false);"), 'S: the build has the check turned on, once');
// An old PHP may read diagnose.php's text otherwise than the build's check: none of it runs before the version is checked.
$checked = strpos($code, "if (version_compare(PHP_VERSION, WGE_MIN_PHP, '<')) {\n    wgi_old_php();\n    exit;\n}\n");
check($checked !== false && $checked < (int) strpos($code, "define('WGE_DIAGNOSE', true);") && strpos($code, "\nwgi_headers();\n") < $checked, 'S: the installer checks the version before diagnose.php\'s text');
preg_match_all('/^function (wge_\w+)\(/m', $diagnose, $m);
$once = array_filter($m[1], static fn (string $f): bool => substr_count($code, "function {$f}(") === 1);
check(count($m[1]) > 30 && count($once) === count($m[1]), 'S: each of diagnose.php\'s functions is in the build once (' . count($once) . ' of ' . count($m[1]) . ')');
check(str_contains($code, substr($diagnose, 6, 2000)), 'S: diagnose.php\'s text is in the build as it is');
// The one call out: diagnose.php's, to its own fixed address.
check(preg_match('/\b(?:fsockopen|pfsockopen|stream_socket_client|get_headers|socket_connect|curl_multi_init)\s*\(/i', $code) === 0, 'S: no other way out (sockets, get_headers, curl_multi)');
check(substr_count($code, 'curl_init(') === 1 && substr_count($code, 'curl_init(OUTBOUND_TEST_URL)') === 1 && substr_count($code, 'fopen(OUTBOUND_TEST_URL') === 1, 'S: curl and the stream open diagnose.php\'s fixed address alone');
check(preg_match('/\b(?:file_get_contents|fopen|file|readfile|copy)\(\s*[\'"](?:https?|ftps?):/i', $code) === 0 && preg_match('/^const OUTBOUND_TEST_URL = \'https:\/\/[^\']+\';$/m', $code) === 1, 'S: no other address written in to be read, and the fixed one is a constant');
check(preg_match("/define\\('WGE_LIMITS_FILE', '([^']+)'\\);/", $template, $a) === 1 && preg_match("/public const LIMITS_FILE = '([^']+)';/", (string) file_get_contents(__DIR__ . '/Api.php'), $b) === 1 && $a[1] === $b[1], 'S: the installer writes the limits file Rewrites reads (' . ($a[1] ?? '?') . ')');
// What would run in the installer, be sent before its answer, end its code early or not be read, put
// in diagnose.php of a copy of the repository: each stops the build, and nothing is written.
$copyOf = static function (string $from, string $to) use (&$copyOf): void {
    mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name === 'node_modules' || ($name === 'data' && str_ends_with($from, '/server'))) {
            continue;
        }
        is_dir("{$from}/{$name}") ? $copyOf("{$from}/{$name}", "{$to}/{$name}") : copy("{$from}/{$name}", "{$to}/{$name}");
    }
};
$copy = "{$tmp}/copy";
$copyOf("{$root}/packages", "{$copy}/packages");
$copyOf("{$root}/tools", "{$copy}/tools");
$anchor = "\nconst TOOL_VERSION = ";
check(substr_count($diagnose, $anchor) === 1, 'S: diagnose.php has the line the test writes before');
$spoilt = [
    'a statement after the guard' => rtrim($diagnose) . "\n\necho 'DIAG-RAN';\n",
    'a closing tag in a // comment outside the functions' => str_replace($anchor, "\n// the version ?> DIAG-RAN <?php" . $anchor, $diagnose),
    'text after a closing tag at the end' => rtrim($diagnose) . "\n?>\nDIAG-RAN\n",
    'a function PHP cannot read' => rtrim($diagnose) . "\n\nfunction wge_spoilt()\n{\n    return 1 +;\n}\n",
    // Read otherwise by PHP 7 (where an attribute is a comment to the end of the line, and a heredoc's
    // end may not be indented): statements outside the functions there.
    'an attribute that PHP 7 reads as a comment' => rtrim($diagnose) . "\n\nfunction wge_spoilt(#[A] /*\n) {} echo 'DIAG-RAN'; function wge_spoilt2( /*\n*/ \$a) {}\n",
    'an attribute not alone on its line' => str_replace("    #[\\SensitiveParameter]\n", "    #[\\SensitiveParameter] // and so on\n", $diagnose),
    'a heredoc whose end is indented' => rtrim($diagnose) . "\n\nfunction wge_spoilt(\$a = <<<'EOT'\n  EOT, \$b = <<<'X'\nEOT\n) {} echo 'DIAG-RAN'; function wge_spoilt2(\$c = <<<'X'\nX\n) {}\n",
    // Read otherwise where short_open_tag differs (each is built with it on and off, below).
    'a short opening tag in a function' => rtrim($diagnose) . "\n\nfunction wge_spoilt() { ?><? /* ?><?php } echo 'DIAG-RAN'; function wge_spoilt2() { /* */ ?><?php }\n",
    'text with a short opening tag in a function' => rtrim($diagnose) . "\n\nfunction wge_spoilt() { ?><? } echo 'DIAG-RAN'; function wge_spoilt2() { ?><?php }\n",
    // A comment not closed would take in the installer's code after it, to its next */.
    'a comment not closed at the end' => rtrim($diagnose) . "\n/*\n",
    'a doc comment not closed at the end' => rtrim($diagnose) . "\n/**\n",
];
check(substr_count($spoilt['an attribute not alone on its line'], "#[\\SensitiveParameter] // and so on\n") > 0, 'S: diagnose.php has the attributes the test changes');
$shortTags = [['-d', 'short_open_tag=1'], ['-d', 'short_open_tag=0']];
$n = 0;
foreach ($spoilt as $what => $text) {
    file_put_contents("{$copy}/tools/diagnose.php", $text);
    foreach ($shortTags as $ini) {
        $n++;
        [$exit, $said] = $building($copy, "{$tmp}/spoilt-{$n}.php", $ini);
        check($exit !== 0 && glob("{$tmp}/spoilt-{$n}.php*") === [], "S: {$what} in diagnose.php stops the build ({$ini[1]}), nothing written ({$exit}: {$said})");
    }
}
file_put_contents("{$copy}/tools/diagnose.php", $diagnose);
// The real one is taken either way.
foreach ($shortTags as $ini) {
    $n++;
    [$exit, $said] = $building($copy, "{$tmp}/spoilt-{$n}.php", $ini);
    check($exit === 0 && is_file("{$tmp}/spoilt-{$n}.php"), "S: the real diagnose.php is taken with {$ini[1]} ({$exit}: {$said})");
}

// ------------------------------------------------- U: the notices, case by case
/** wgi_notices of the build for each [rows, limited], answered in $lang: run by the installer's code under the CLI (it stops there, its functions declared). */
$notices = static function (array $cases, string $lang = 'ja') use ($release, $tmp): array {
    file_put_contents("{$tmp}/cases.json", json_encode($cases, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    $code = '$_SERVER["HTTP_X_WGE_LANG"] = "' . $lang . '"; register_shutdown_function(static function () { $out = []; foreach (json_decode(file_get_contents(' . var_export("{$tmp}/cases.json", true) . '), true) as $c) { $out[] = wgi_notices($c[0], $c[1]); } echo "\n@@", json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR); }); include ' . var_export("{$tmp}/release.php", true) . ';';
    $run = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($run);
    $got = json_decode(substr($out, (int) strrpos($out, "\n@@") + 3), true);
    return is_array($got) ? $got : [];
};
// A row as wge_add makes it: told apart by its ids (groupId, itemId); its group and item are words, which change with the language.
$groupWords = ['ext' => '拡張', 'ini' => 'PHP の設定', 'out' => '外部通信', 'files' => 'ファイル', 'failed' => '診断の失敗'];
$row = static fn (string $group, string $item, string $status, string $value = ''): array => ['groupId' => $group, 'itemId' => $item, 'group' => $groupWords[$group], 'item' => $item, 'status' => $status, 'value' => $value, 'note' => '', 'sensitive' => ''];
$ok = [$row('ext', 'dom', 'ok'), $row('ext', 'xmlreader', 'ok'), $row('ext', 'openssl', 'ok'), $row('out', 'streams', 'ok'), $row('out', 'curl', 'ok')];
$long = str_repeat('あ', 500);
$cases = [
    'all well' => [array_merge($ok, [$row('ini', 'extend-time', 'ok')]), true],
    'no dom, no xmlreader' => [[$row('ext', 'dom', 'ng'), $row('ext', 'xmlreader', 'ng')], false],
    'no dom' => [[$row('ext', 'dom', 'ng'), $row('ext', 'xmlreader', 'ok')], false],
    'no openssl' => [[$row('ext', 'openssl', 'warn', '無効')], false],
    'curl fails' => [[$row('out', 'streams', 'ok'), $row('out', 'curl', 'warn', '接続できない（timeout）')], false],
    'curl through, streams not' => [[$row('out', 'streams', 'warn', '接続できない'), $row('out', 'curl', 'ok')], false],
    'no curl, streams fail' => [[$row('out', 'streams', 'warn', '接続できない（HTTP/1.1 403）'), $row('out', 'curl', 'info', 'curl が使えない')], false],
    'no curl, streams through' => [[$row('out', 'streams', 'ok'), $row('out', 'curl', 'info', 'curl が使えない')], false],
    'low memory and time' => [[$row('ini', 'memory_limit', 'warn', '64M'), $row('ini', 'max_execution_time', 'warn', '20 秒')], false],
    'not extended, no limit' => [[$row('ini', 'extend-time', 'warn', 'set_time_limit が無効')], false],
    'not extended, a limit' => [[$row('ini', 'extend-time', 'warn', 'set_time_limit が無効')], true],
    'of no matter' => [[$row('ext', 'zip', 'warn'), $row('ext', 'phar', 'warn'), $row('ext', 'fileinfo', 'warn'), $row('ext', 'sodium', 'warn'), $row('ini', 'file_uploads', 'ng', '無効'), $row('ini', 'post_max_size', 'warn'), $row('ini', 'raise-memory', 'warn'), $row('ext', 'intl', 'info')], true],
    'unknown' => [[$row('files', 'something', 'warn', "a\n  b"), $row('files', 'else', 'info', 'x'), $row('failed', 'wge_check_ini', 'warn', 'Error')], false],
    'long' => [[$row('out', 'curl', 'warn', $long)], false],
];
$got = array_combine(array_keys($cases), array_pad($notices(array_values($cases)), count($cases), null));
$ids = static fn (?array $n): array => array_map(static fn (array $x): string => (string) ($x['id'] ?? ''), $n ?? []);
$expect = [
    'all well' => [], 'no dom, no xmlreader' => ['diag-wxr'], 'no dom' => ['diag-wxr'], 'no openssl' => ['diag-openssl'],
    'curl fails' => ['diag-outbound'], 'curl through, streams not' => [], 'no curl, streams fail' => ['diag-outbound'], 'no curl, streams through' => [],
    'low memory and time' => ['diag-memory', 'diag-time'], 'not extended, no limit' => [], 'not extended, a limit' => ['diag-extend'],
    'of no matter' => [], 'unknown' => ['diag-other', 'diag-other'], 'long' => ['diag-outbound'],
];
foreach ($expect as $name => $want) {
    check($ids($got[$name]) === $want, "U: {$name}: " . json_encode($ids($got[$name])) . ' (want ' . json_encode($want) . ')');
}
$fix = static fn (string $name, int $i = 0): string => (string) ($got[$name][$i]['fix'] ?? '');
check(str_contains($fix('no dom, no xmlreader'), '（詳細: PHP の拡張 xmlreader・dom）。') && str_contains($fix('no dom'), '（詳細: PHP の拡張 dom）。'), 'U: the WordPress import\'s notice names what is missing: ' . $fix('no dom'));
check(str_contains($fix('curl fails'), '（詳細: curl: 接続できない（timeout））。') && str_contains($fix('no curl, streams fail'), '（詳細: PHP のストリーム: 接続できない（HTTP/1.1 403））。'), 'U: the call out\'s notice says which way failed and how');
check(str_contains($fix('low memory and time', 0), '現在の値: 64M') && str_contains($fix('low memory and time', 1), '現在の値: 20 秒'), 'U: the limits\' notices give the value now');
check(str_contains($fix('unknown', 0), '（詳細: ファイル・something: a b）。') && str_contains($fix('unknown', 1), '診断の失敗・wge_check_ini'), 'U: another warning is said as it is, on one line: ' . $fix('unknown'));
$cut = (string) preg_replace('/^.*（詳細: curl: (.*)）。$/u', '$1', $fix('long'));
check(mb_strlen($cut) === 160, 'U: a long value is cut to 160 characters (' . mb_strlen($cut) . ')');
$all = array_merge(...array_values(array_map(static fn (?array $n): array => $n ?? [], $got)));
$words = array_filter($all, static function (array $n): bool {
    $plain = (string) preg_replace('/（(?:詳細|設定名): [^（）]*(?:（[^（）]*）[^（）]*)*）/u', '', $n['title'] . $n['fix']);
    return ($n['state'] ?? '') === 'warn' && str_ends_with($n['fix'], '。') && !str_contains($n['title'] . $n['fix'], '確かめ')
        && preg_match('/[A-Za-z]/', (string) preg_replace('/WordPress|PHP|FTP|SMTP|128M/', '', $plain)) === 0;
});
check(count($all) > 10 && count($words) === count($all), 'U: every notice a warning, ending in 。, in the words of wording.md (English names in （詳細: …） or （設定名: …） alone): ' . json_encode(array_values(array_diff_key($all, $words)), JSON_UNESCAPED_UNICODE));

// In English: the same notices of the same rows (nothing is told apart by its words), each in English.
$english = array_combine(array_keys($cases), array_pad($notices(array_values($cases), 'en'), count($cases), null));
check(array_map($ids, $english) === array_map($ids, $got), 'U: the same notices in English: ' . json_encode(array_map($ids, $english)));
$ja = '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ff01}-\x{ff60}]/u';
$left = array_filter(array_merge(...array_values(array_diff_key($english, ['long' => 0, 'unknown' => 0, 'curl fails' => 0, 'no curl, streams fail' => 0, 'low memory and time' => 0]))), static fn (array $n): bool => preg_match($ja, $n['title'] . $n['fix']) === 1 || !str_ends_with($n['fix'], '.'));
check($left === [], 'U: no Japanese in them, each ending in a full stop: ' . json_encode(array_values($left), JSON_UNESCAPED_UNICODE));
check(str_contains((string) ($english['no dom, no xmlreader'][0]['fix'] ?? ''), '(details: PHP extension xmlreader, dom).') && str_contains((string) ($english['curl fails'][0]['fix'] ?? ''), '(details: curl: '), 'U: the details in English: ' . json_encode($english['no dom, no xmlreader'], JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- R: the call out follows no redirect
// diagnose.php's check run on a copy whose fixed address is a port here over TLS, its certificate by
// an authority this PHP is made to trust (openssl.cafile, curl.cainfo; fixtures/fake-smtp.php makes
// them), as a server's own or its cloud's address may sit behind a redirect from outside.
$certs = "{$tmp}/certs";
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/fake-smtp.php') . ' --certificates ' . escapeshellarg($certs), $made, $madeCode);
check($madeCode === 0 && is_file("{$certs}/ca.pem") && is_file("{$certs}/localhost.pem"), 'R: the test certificates made');
$answer = static fn (string $head, string $body = ''): string => "HTTP/1.1 {$head}\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}";
[$runs[], $plainPort] = answerer("{$tmp}/plain.log", $answer('200 OK', '{"version":"FROM-INSIDE"}'));
[$runs[], $nextPort] = answerer("{$tmp}/next.log", $answer("302 Found\r\nLocation: http://127.0.0.1:{$plainPort}/inside"), "{$certs}/localhost.pem");
[$runs[], $sentPort] = answerer("{$tmp}/sent.log", $answer("302 Found\r\nLocation: https://localhost:{$nextPort}/next"), "{$certs}/localhost.pem");
[$runs[], $okPort] = answerer("{$tmp}/ok.log", $answer('200 OK', '{"version":"FROM-THE-ANSWER"}'), "{$certs}/localhost.pem");
[$runs[], $untrustedPort] = answerer("{$tmp}/untrusted.log", $answer("302 Found\r\nLocation: http://127.0.0.1:{$plainPort}/inside"), "{$certs}/untrusted.pem");
/** wge_check_outbound of a copy of diagnose.php whose fixed address is $url: its rows (item => [status, value]), and the connections each log took meanwhile. */
$outbound = static function (string $url, array $logs) use ($root, $tmp, $certs): array {
    $before = array_map('heard', $logs);
    $file = "{$tmp}/outbound.php";
    file_put_contents($file, preg_replace('/^const OUTBOUND_TEST_URL = .*$/m', 'const OUTBOUND_TEST_URL = ' . var_export($url, true) . ';', (string) file_get_contents("{$root}/tools/diagnose.php"), 1));
    $code = 'define("WGE_DIAGNOSE", true); require ' . var_export($file, true) . '; $rows = array(); wge_check_outbound($rows); echo "\n@@", json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);';
    $run = proc_open([PHP_BINARY, '-d', "openssl.cafile={$certs}/ca.pem", '-d', "curl.cainfo={$certs}/ca.pem", '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($run);
    usleep(200_000);
    $rows = [];
    foreach (json_decode(substr($out, (int) strrpos($out, "\n@@") + 3), true) ?: [] as $row) {
        $rows[(string) ($row['item'] ?? '')] = [(string) ($row['status'] ?? ''), (string) ($row['value'] ?? '')];
    }
    return [$rows, array_map(static fn (string $log, int $was): int => heard($log) - $was, $logs, $before)];
};
$streamWay = ini_get('allow_url_fopen') && extension_loaded('openssl');
$curlWay = function_exists('curl_init') && function_exists('curl_exec');
$ways = (int) $streamWay + (int) $curlWay;
/** The rows' statuses, where each way there is says $status. */
$statuses = static fn (string $status): array => ['HTTPS（PHP のストリーム）' => $streamWay ? $status : 'warn', 'HTTPS（curl）' => $curlWay ? $status : 'info'];
$seen = static fn (array $rows): string => json_encode($rows, JSON_UNESCAPED_UNICODE);
[$rows, [$sent, $next, $plain]] = $outbound("https://localhost:{$sentPort}/", ["{$tmp}/sent.log", "{$tmp}/next.log", "{$tmp}/plain.log"]);
check($sent === $ways && $next === 0 && $plain === 0, "R: sent on (302) to another port here, and from there to plain HTTP: the fixed address alone reached ({$sent} of {$ways} ways; {$next} and {$plain} where it was sent on to)");
check(array_map(static fn (array $r): string => $r[0], $rows) === $statuses('ok') && !str_contains($seen($rows), 'FROM-INSIDE'), 'R: a redirect over TLS checked is taken as reached, and nothing from where it points is said: ' . $seen($rows));
[$rows, [$ok]] = $outbound("https://localhost:{$okPort}/", ["{$tmp}/ok.log"]);
check($ok === $ways && array_map(static fn (array $r): string => $r[0], $rows) === $statuses('ok') && !str_contains($seen($rows), 'FROM-THE-ANSWER'), "R: a 200 is reached, and the answer's text is not in the rows ({$ok} of {$ways}): " . $seen($rows));
[$rows, [$untrusted, $plain]] = $outbound("https://localhost:{$untrustedPort}/", ["{$tmp}/untrusted.log", "{$tmp}/plain.log"]);
check($untrusted === $ways && $plain === 0 && array_map(static fn (array $r): string => $r[0], $rows) === $statuses('warn'), "R: a redirect from a certificate not trusted is not reached ({$untrusted} of {$ways}, {$plain} sent on to): " . $seen($rows));

// ------------------------------------------------- the copy (S's) whose fixed address is a port of this computer
[$fixedRun, $fixedPort] = listener("{$tmp}/fixed.log");
[$decoyRun, $decoyPort] = listener("{$tmp}/decoy.log");
$runs[] = $fixedRun;
$runs[] = $decoyRun;
$line = "const OUTBOUND_TEST_URL = 'https://www.php.net/releases/index.php?json&version=8';";
$copied = (string) file_get_contents("{$copy}/tools/diagnose.php");
check(substr_count($copied, $line) === 1, 'the fixed address is where the test changes it');
file_put_contents("{$copy}/tools/diagnose.php", str_replace($line, "const OUTBOUND_TEST_URL = 'https://127.0.0.1:{$fixedPort}/';", $copied));
$build($copy, "{$tmp}/local.php", 'the copy');
$decoyUrl = "https://127.0.0.1:{$decoyPort}/";

/** The installer's check as the page asks for it, with an address of the request's own it must not take. */
$ask = static function (string $url, array $browser, string $cms, string $what) use ($tmp, $decoyUrl): array {
    $fixedBefore = heard("{$tmp}/fixed.log");
    $decoyBefore = heard("{$tmp}/decoy.log");
    $before = listing($cms);
    [$status, $got] = step($url, ['do' => 'diagnose', 'url' => $decoyUrl, 'OUTBOUND_TEST_URL' => $decoyUrl, 'outbound' => $decoyUrl], $browser);
    usleep(200_000);
    check(listing($cms) === $before, "{$what}: the check writes nothing in the installer's folder");
    return [$status, $got, heard("{$tmp}/fixed.log") - $fixedBefore, heard("{$tmp}/decoy.log") - $decoyBefore];
};

// ------------------------------------------------- P: before the FTP check
[$originP, $browserP, $cmsP, $placeP, $runs[], $nameP] = openInstaller("{$tmp}/local.php", 'P', []);
$places[] = $placeP;
[$status, $got, $fixed, $decoy] = $ask("{$originP}/wge-install.php", $browserP, $cmsP, 'P');
check($status === 403 && ($got['reason'] ?? '') === 'not-proven' && $fixed === 0 && $decoy === 0, "P: before the FTP check, no check, nothing reached ({$status} " . ($got['reason'] ?? '') . ", {$fixed}, {$decoy})");

// ------------------------------------------------- A and B
$wxr = !extension_loaded('dom') || !extension_loaded('xmlreader') ? ['diag-wxr'] : [];
$openssl = !extension_loaded('openssl') ? ['diag-openssl'] : [];
$servers = [
    'A' => [['memory_limit=128M', 'max_execution_time=40'], [], ['limit' => 40, 'extend' => true], ['limit' => 128 * 1024 * 1024, 'raise' => true]],
    'B' => [['memory_limit=64M', 'max_execution_time=20', 'disable_functions=set_time_limit'], ['diag-memory', 'diag-time', 'diag-extend'], ['limit' => 20, 'extend' => false], ['limit' => 64 * 1024 * 1024, 'raise' => true]],
];
foreach ($servers as $what => [$ini, $limits, $time, $memory]) {
    [$origin, $browser, $cms, $place, $runs[], $name] = openInstaller("{$tmp}/local.php", $what, $ini);
    $places[] = $place;
    rename("{$cms}/wge-install.php", "{$cms}/{$name}");
    $url = "{$origin}/{$name}";
    [$status, $state] = step($url, ['do' => 'state'], $browser);
    check($status === 200 && ($state['proven'] ?? null) === true && ($state['blocking'] ?? null) === false, "{$what}: through the FTP check, nothing stops ({$status})");
    [$status, $got, $fixed, $decoy] = $ask($url, $browser, $cms, $what);
    $want = array_merge($wxr, $openssl, $limits, ['diag-outbound']);
    $said = is_array($got['notices'] ?? null) ? $got['notices'] : [];
    check($status === 200 && ($got['ok'] ?? null) === true && $ids($said) === $want, "{$what}: the notices: " . json_encode($ids($said)) . ' (want ' . json_encode($want) . "; {$status})");
    check($said !== [] && array_filter($said, static fn (array $n): bool => ($n['state'] ?? '') !== 'warn' || !is_string($n['title'] ?? null) || !is_string($n['fix'] ?? null)) === [], "{$what}: each a warning, with what to do");
    check($fixed === $ways && $decoy === 0, "{$what}: the call out to the fixed address alone ({$fixed} of {$ways} ways; {$decoy} to the address sent)");
    [, $after] = step($url, ['do' => 'state'], $browser);
    check(($after['blocking'] ?? null) === false && !str_contains(json_encode($after['checks'] ?? []), 'diag-'), "{$what}: the installer's own checks as they were, nothing stops");
    $home = setUp($url, $browser, $place, $what);
    $file = "{$home}/data/php-limits.json";
    $record = json_decode((string) @file_get_contents($file), true);
    check(is_array($record) && ($record['v'] ?? null) === 1 && ($record['time'] ?? null) === $time && ($record['memory'] ?? null) === $memory && is_int($record['at'] ?? null) && ($record['php'] ?? '') === PHP_VERSION, "{$what}: the limits kept in the data folder: " . json_encode($record));
    check(sprintf('%04o', (int) @fileperms($file) & 0777) === '0600' && str_ends_with((string) @file_get_contents($file), "}\n"), "{$what}: the limits file is the owner's alone");
    [$status] = step($url, ['do' => 'reset'], $browser);
}

foreach ($runs as $run) {
    proc_terminate($run);
    proc_close($run);
}
foreach ($places as $place) {
    removeTree($place);
}
finish();
