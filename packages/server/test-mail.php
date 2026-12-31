<?php
// Tests for the people's e-mail and for SMTP (Notices.php, Smtp.php, the notices' rows of
// Standalone::ROUTES; docs/design/mail.md §12–§17): an address given and confirmed with a code, a
// sign-in from a new browser, requests to publish and their answers; and sending through SMTP to a
// fake server started here (fixtures/fake-smtp.php), encrypted with a certificate made here by a
// certificate authority made here, which PHP trusts through openssl.cafile only (the code has no
// setting to trust another, nor to stop checking). Nothing leaves this machine.
// Usage: php packages/server/test-mail.php   (it runs itself again in a PHP whose openssl.cafile
// is the authority it made)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
// Api reads a blog's categories and tags (taxonomy.md).
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Forms.php';
require __DIR__ . '/Mail.php';
require __DIR__ . '/FormNotices.php';
require __DIR__ . '/FormRules.php';
require __DIR__ . '/Notices.php';
require __DIR__ . '/Smtp.php';
require __DIR__ . '/SecretFile.php';
require __DIR__ . '/Outbox.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
// As the other tests load it: the uploaded files' list (media.md).
require __DIR__ . '/Media.php';
// Another process's write lock (TestDb::holdLock).
require __DIR__ . '/test-db-open.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\FormNotices;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Smtp;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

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

function removeTree(string $dir): void
{
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

// The tests run in a PHP that trusts the authority made here (openssl.cafile is read at start only).
if (getenv('WGE_TEST_MAIL_DIR') === false) {
    if (!extension_loaded('openssl')) {
        fwrite(STDERR, "test-mail.php needs PHP's openssl extension\n");
        exit(1);
    }
    $dir = sys_get_temp_dir() . '/wge-test-mail-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    // A certificate authority (self-signed) and the servers' certificates (fixtures/fake-smtp.php).
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/fake-smtp.php') . ' --certificates ' . escapeshellarg($dir), $made, $madeCode);
    if ($madeCode !== 0 || !is_file($dir . '/ca.pem')) {
        fwrite(STDERR, "test-mail.php could not make the test certificates
");
        exit(1);
    }
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=' . ini_get('error_reporting'), '-d', 'display_errors=' . ini_get('display_errors'), '-d', 'openssl.cafile=' . $dir . '/ca.pem', __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, null, ['WGE_TEST_MAIL_DIR' => $dir] + getenv());
    $code = proc_close($proc);
    removeTree($dir);
    exit($code);
}
$dir = (string) getenv('WGE_TEST_MAIL_DIR');
// What the code writes to the log, read back below (it must never hold an address nor a password).
$phpLog = $dir . '/php.log';
ini_set('error_log', $phpLog);
$logged = static function () use ($phpLog): string {
    $text = is_file($phpLog) ? (string) file_get_contents($phpLog) : '';
    @unlink($phpLog);
    return $text;
};

/**
 * A fake SMTP server (fixtures/fake-smtp.php) on a port of its own: [process, port, log file].
 *
 * @return array{0: resource, 1: int, 2: string}
 */
function fakeSmtp(string $dir, array $options): array
{
    static $n = 0;
    $n++;
    $log = "{$dir}/smtp-{$n}.jsonl";
    $proc = proc_open([PHP_BINARY, __DIR__ . '/fixtures/fake-smtp.php', $log, json_encode($options + ['wait' => 20], JSON_UNESCAPED_SLASHES)], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', "{$dir}/smtp-{$n}.err", 'w']], $pipes);
    $port = (int) trim((string) fgets($pipes[1]));
    return [$proc, $port, $log];
}

/** What the fake server was told, one array a connection, once it ended (or was ended after $wait seconds). */
function heard(array $fake, float $wait = 15.0): array
{
    [$proc, , $log] = $fake;
    $until = microtime(true) + $wait;
    while (proc_get_status($proc)['running'] && microtime(true) < $until) {
        usleep(20_000);
    }
    if (proc_get_status($proc)['running']) {
        proc_terminate($proc);
    }
    proc_close($proc);
    $out = [];
    foreach (is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $out[] = json_decode($line, true);
    }
    return $out;
}

/** A message as DATA carried it: [headers by lower-case name, the body decoded from base64]. */
function parsed(?string $data): array
{
    [$head, $body] = array_pad(explode("\r\n\r\n", (string) $data, 2), 2, '');
    $headers = [];
    foreach (explode("\r\n", $head) as $line) {
        if (str_contains($line, ': ')) {
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
        }
    }
    return [$headers, (string) base64_decode((string) preg_replace('/\s+/', '', $body), true)];
}

/**
 * One request as a browser makes it (HTTP/1.1, asking for gzip), read only as far as the answer says
 * it goes (its Content-Length, or its last chunk), as a browser does: not until the connection
 * closes, as PHP's own http:// does. [status, headers by lower-case name, body, seconds to the answer's end].
 *
 * @param list<string> $headers
 * @return array{0: int, 1: array<string, string>, 2: string, 3: float}
 */
function asBrowser(string $host, int $port, string $method, string $path, array $headers = [], string $body = ''): array
{
    $t0 = microtime(true);
    $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 10);
    if ($fp === false) {
        return [0, [], '', microtime(true) - $t0];
    }
    stream_set_timeout($fp, 60);
    $lines = ["{$method} {$path} HTTP/1.1", "Host: {$host}:{$port}", 'Accept-Encoding: gzip, deflate, br', 'Connection: keep-alive', ...$headers];
    if ($body !== '') {
        $lines[] = 'Content-Length: ' . strlen($body);
    }
    fwrite($fp, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && !feof($fp)) {
        $head .= (string) fgets($fp);
    }
    $status = preg_match('#^HTTP/\S+ (\d{3})#', $head, $m) === 1 ? (int) $m[1] : 0;
    $got = [];
    foreach (array_slice(explode("\r\n", trim($head)), 1) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = array_map('trim', explode(':', $line, 2));
            $got[strtolower($name)] = $value;
        }
    }
    $out = '';
    if (isset($got['content-length'])) {
        $want = (int) $got['content-length'];
        while (strlen($out) < $want && !feof($fp)) {
            $out .= (string) fread($fp, $want - strlen($out));
        }
    } elseif (str_contains(strtolower($got['transfer-encoding'] ?? ''), 'chunked')) {
        while (!feof($fp)) {
            $size = hexdec(trim((string) fgets($fp)));
            if ($size === 0) {
                fgets($fp);
                break;
            }
            $out .= (string) fread($fp, (int) $size);
            fgets($fp);
        }
    } else {
        $out = (string) stream_get_contents($fp);
    }
    $took = microtime(true) - $t0;
    fclose($fp);
    return [$status, $got, $out, $took];
}

/** The encoded words of a header, read back as a mail program does (RFC 2047, base64). */
function words(string $header): string
{
    return (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?= ?/', static fn (array $m): string => (string) base64_decode($m[1], true), $header);
}

// ------------------------------------------------- part 1: the settings (mail.md §16.1)

check(Smtp::fromSettings(null) === null && Smtp::fromSettings('') === null && Smtp::fromSettings([]) === null && Smtp::fromSettings(false) === null, 'no smtp: mail() sends, as before');
$full = Smtp::fromSettings(['host' => 'smtp.example.jp', 'port' => 587, 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'timeout' => 5]);
check($full instanceof Smtp && $full->shown() === ['host' => 'smtp.example.jp', 'port' => 587, 'security' => 'starttls', 'auth' => true] && $full->user() === 'noreply@example.jp', 'the settings taken, and what the screen is shown: where and how, never the name nor the password');
check(Smtp::fromSettings(['host' => 'smtp.example.jp'])?->shown() === ['host' => 'smtp.example.jp', 'port' => 587, 'security' => 'starttls', 'auth' => false] && Smtp::fromSettings(['host' => 'smtp.example.jp', 'security' => 'tls'])?->shown()['port'] === 465, 'STARTTLS on 587 unless said; TLS from the start on 465');
$refusedSettings = [
    'not an array' => 'smtp.example.jp',
    'a list' => ['smtp.example.jp', 587],
    'a key misspelt' => ['host' => 'smtp.example.jp', 'pass' => 'x'],
    'a scheme' => ['host' => 'smtp://smtp.example.jp'],
    'a space' => ['host' => 'smtp example.jp'],
    'a line end' => ['host' => "smtp.example.jp\r\nRCPT"],
    'an IP and port' => ['host' => '192.0.2.1:25'],
    'no encryption' => ['host' => 'smtp.example.jp', 'security' => 'none'],
    'plain' => ['host' => 'smtp.example.jp', 'security' => ''],
    'port 0' => ['host' => 'smtp.example.jp', 'port' => 0],
    'port as text' => ['host' => 'smtp.example.jp', 'port' => '587'],
    'port too high' => ['host' => 'smtp.example.jp', 'port' => 70000],
    'timeout 0' => ['host' => 'smtp.example.jp', 'timeout' => 0],
    'timeout 61' => ['host' => 'smtp.example.jp', 'timeout' => 61],
    'a name without a password' => ['host' => 'smtp.example.jp', 'user' => 'a'],
    'a password without a name' => ['host' => 'smtp.example.jp', 'password' => 'smtp-secret-1'],
    'a password of two lines' => ['host' => 'smtp.example.jp', 'user' => 'a', 'password' => "smtp-secret-1\r\nQUIT"],
    'a password too long' => ['host' => 'smtp.example.jp', 'user' => 'a', 'password' => str_repeat('p', 513)],
    'a name with a NUL' => ['host' => 'smtp.example.jp', 'user' => "a\0b", 'password' => 'smtp-secret-1'],
];
foreach ($refusedSettings as $what => $s) {
    $why = Smtp::fromSettings($s);
    check(is_string($why) && str_starts_with($why, 'smtp') && !str_contains($why, 'smtp-secret-1'), "settings refused: {$what} (" . (is_string($why) ? $why : get_debug_type($why)) . ')');
}
$dumped = print_r($full, true) . var_export((array) json_decode((string) json_encode($full), true), true);
ob_start();
var_dump($full);
$dumped .= (string) ob_get_clean();
check(!str_contains($dumped, 'smtp-secret-1') && str_contains($dumped, 'smtp.example.jp'), 'print_r, var_dump and json_encode never show the password');
$threw = null;
try {
    new Smtp('smtp example.jp', 587, 'starttls', 'noreply@example.jp', 'smtp-secret-1');
} catch (\InvalidArgumentException $e) {
    $threw = $e;
}
check($threw !== null && !str_contains($threw->getMessage() . print_r($threw->getTrace(), true) . (string) $threw, 'smtp-secret-1'), 'an exception\'s arguments never hold the password (SensitiveParameter)');

// The password read from a file of its own, passwordFile (mail.md §16.5).
$pf = $dir . '/password-files';
mkdir($pf . '/site/inside', 0775, true);
mkdir($pf . '/a-folder');
$pfWrite = static function (string $name, string $text) use ($pf): string {
    file_put_contents($pf . '/' . $name, $text);
    return $pf . '/' . $name;
};
$pfBase = ['host' => 'smtp.example.jp', 'user' => 'noreply@example.jp'];
$fromFile = Smtp::fromSettings($pfBase + ['passwordFile' => $pfWrite('lf', "smtp-secret-1\n")], [$pf . '/site']);
check($fromFile instanceof Smtp && $fromFile->shown()['auth'] === true && $fromFile->user() === 'noreply@example.jp', 'passwordFile: the password is read from the file, its one line end taken off');
check(Smtp::fromSettings($pfBase + ['passwordFile' => $pfWrite('plain', 'smtp-secret-1')]) instanceof Smtp && Smtp::fromSettings($pfBase + ['passwordFile' => $pfWrite('crlf-bom', "\xEF\xBB\xBFsmtp-secret-1\r\n")]) instanceof Smtp, 'without a line end, and with a BOM and CRLF as Notepad leaves them');
check(Smtp::fromSettings(['host' => 'smtp.example.jp', 'passwordFile' => '']) instanceof Smtp && Smtp::fromSettings(['host' => 'smtp.example.jp', 'passwordFile' => null])?->shown()['auth'] === false, 'an empty passwordFile is none, as an empty password is');
// The reasons, word for word: fixed words, never a part of the value (the review of #257, low 4).
$pfSays = [
    'both' => 'smtp: password and passwordFile go one or the other, never both',
    'path' => 'smtp: passwordFile must be the absolute path of a file that holds the password, such as /run/secrets/smtp-password',
    'unread' => 'smtp: passwordFile cannot be read (no such file, a folder, or not readable by PHP: its rights or open_basedir)',
    'empty' => 'smtp: passwordFile is empty',
    'line' => 'smtp: passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)',
    'large' => 'smtp: passwordFile is larger than a password can be (at most 512 bytes)',
    'user' => 'smtp: user and passwordFile go together (both, or neither)',
    'site' => 'smtp: passwordFile is inside the site\'s folder (siteDir), which the web server hands out as it is; put it outside',
];
$pfRefused = [
    'both password and passwordFile' => [$pfBase + ['password' => 'smtp-secret-1', 'passwordFile' => $pf . '/lf'], 'both'],
    'a relative path' => [$pfBase + ['passwordFile' => 'password-files/lf'], 'path'],
    'not a string' => [$pfBase + ['passwordFile' => ['/run/secrets/x']], 'path'],
    'a NUL in the path' => [$pfBase + ['passwordFile' => $pf . "/lf\0x"], 'path'],
    'no such file' => [$pfBase + ['passwordFile' => $pf . '/no-such-file'], 'unread'],
    'a folder (Docker makes one where the file to mount is missing)' => [$pfBase + ['passwordFile' => $pf . '/a-folder'], 'unread'],
    'an empty file' => [$pfBase + ['passwordFile' => $pfWrite('empty', '')], 'empty'],
    'a line end only' => [$pfBase + ['passwordFile' => $pfWrite('newline', "\n")], 'empty'],
    'a BOM and a line end only' => [$pfBase + ['passwordFile' => $pfWrite('bom', "\xEF\xBB\xBF\r\n")], 'empty'],
    'two lines' => [$pfBase + ['passwordFile' => $pfWrite('two', "smtp-secret-1\nQUIT\n")], 'line'],
    'two line ends at its end' => [$pfBase + ['passwordFile' => $pfWrite('two-ends', "smtp-secret-1\n\n")], 'line'],
    'a CR alone at its end' => [$pfBase + ['passwordFile' => $pfWrite('cr', "smtp-secret-1\r")], 'line'],
    'a tab inside' => [$pfBase + ['passwordFile' => $pfWrite('tab', "smtp\tsecret-1")], 'line'],
    'not UTF-8' => [$pfBase + ['passwordFile' => $pfWrite('latin1', "smtp-secret-1\xE9")], 'line'],
    'longer than 512 bytes' => [$pfBase + ['passwordFile' => $pfWrite('long', str_repeat('p', 513))], 'line'],
    'larger than a password can be' => [$pfBase + ['passwordFile' => $pfWrite('huge', str_repeat('p', 5000))], 'large'],
    'no user with it' => [['host' => 'smtp.example.jp', 'passwordFile' => $pf . '/lf'], 'user'],
];
// A device is no file (is_file): never read, however it answers (the review of #257, low 4).
if (is_readable('/dev/null')) {
    $pfRefused['a device (/dev/null)'] = [$pfBase + ['passwordFile' => '/dev/null'], 'unread'];
}
// A file that says its size is 0 and holds more (/proc): read no further than a password can be (the review of #257, low 1).
if (PHP_OS_FAMILY === 'Linux' && strlen((string) @file_get_contents('/proc/self/maps')) > 4096) {
    $pfRefused['a file of /proc that says it is empty (/proc/self/maps)'] = [$pfBase + ['passwordFile' => '/proc/self/maps'], 'large'];
}
// A drive on Windows only: elsewhere "C:/…" is a folder named "C:" wherever PHP runs (the review of #257, info 5).
if (PHP_OS_FAMILY !== 'Windows') {
    $pfRefused['a drive\'s path where there are no drives'] = [$pfBase + ['passwordFile' => 'C:/smtp-password'], 'path'];
}
foreach ($pfRefused as $what => [$s, $says]) {
    $why = Smtp::fromSettings($s, [$pf . '/site']);
    check($why === $pfSays[$says], "passwordFile refused: {$what} (" . (is_string($why) ? $why : get_debug_type($why)) . ')');
}
// One that never ends (it says it is empty): read only as far as a password can be, never to the end
// of the memory (read whole, this test stops with a fatal error; the review of #257, low 1).
if (PHP_OS_FAMILY === 'Linux' && @is_readable('/proc/self/pagemap')) {
    $why = Smtp::fromSettings($pfBase + ['passwordFile' => '/proc/self/pagemap'], [$pf . '/site']);
    check(is_string($why) && in_array($why, $pfSays, true), 'passwordFile refused: a file of /proc that never ends (/proc/self/pagemap), read no further than 4097 bytes (' . (is_string($why) ? $why : get_debug_type($why)) . ')');
}
// Inside the site's folder, which the web server hands out as it is: refused, however it is reached.
$inSite = $pfWrite('site/inside/smtp-password', "smtp-secret-1\n");
symlink($inSite, $pf . '/link-in');
symlink($pf . '/lf', $pf . '/site/inside/link-out');
foreach ([
    'the file' => $inSite,
    'through ".."' => $pf . '/a-folder/../site/inside/smtp-password',
    'a link outside to the file inside' => $pf . '/link-in',
    // The link itself is in the site's folder (served where links are followed: the review of #257, low 2).
    'a link inside to a file outside' => $pf . '/site/inside/link-out',
] as $what => $path) {
    $why = Smtp::fromSettings($pfBase + ['passwordFile' => $path], [$pf . '/site']);
    check($why === $pfSays['site'], "passwordFile in the site's folder is refused: {$what} (" . (is_string($why) ? $why : get_debug_type($why)) . ')');
}
check(Smtp::fromSettings($pfBase + ['passwordFile' => $pfWrite('site-beside', "smtp-secret-1\n")], [$pf . '/site']) instanceof Smtp, 'a file beside the site\'s folder (a name that starts as the folder\'s) is not inside it');
check(Smtp::fromSettings($pfBase + ['passwordFile' => $inSite], [$pf . '/no-site-yet']) instanceof Smtp, 'a site\'s folder that is not there yet refuses nothing');
// Where letters' case is not told apart (Windows' and macOS' folders, one of theirs in Docker), the
// same folder written in other letters is the same folder (the review of #257, low 3). Tried where the
// temporary folder, or WGE_TEST_CASELESS_DIR, is such a one.
$caseless = (string) (getenv('WGE_TEST_CASELESS_DIR') ?: $pf) . '/caseless-' . bin2hex(random_bytes(3));
mkdir($caseless . '/site/inside', 0775, true);
file_put_contents($caseless . '/site/inside/smtp-password', "smtp-secret-1\n");
if (is_dir($caseless . '/SITE')) {
    $why = Smtp::fromSettings($pfBase + ['passwordFile' => $caseless . '/SITE/inside/smtp-password'], [$caseless . '/site']);
    // (Nothing is printed here: output before part 8 would stand for headers sent, Outbox::closing.)
    check($why === $pfSays['site'], 'where case is not told apart, the site\'s folder in other letters is still the site\'s folder (' . (is_string($why) ? $why : get_debug_type($why)) . ')');
}
unlink($caseless . '/site/inside/smtp-password');
rmdir($caseless . '/site/inside');
rmdir($caseless . '/site');
rmdir($caseless);

// ------------------------------------------------- part 2: the message as DATA sends it (mail.md §16.2)

check(Smtp::data("a\r\n.b\r\n..c\nd\re\r\n") === "a\r\n..b\r\n...c\r\nd\r\ne\r\n", 'every line end CRLF (a lone LF or CR too), a line starting with "." given another');
check(Smtp::data(str_repeat('x', 998)) === str_repeat('x', 998) . "\r\n" && Smtp::data(str_repeat('x', 999)) === null, 'a line of 998 bytes goes, one longer does not (nothing is folded)');
check(Smtp::data("Subject: あ\r\n\r\nx") === null && Smtp::data("a\0b") === null, 'ASCII only: no 8-bit, no NUL');
$composed = Smtp::compose('a@example.jp, b@example.jp', '=?UTF-8?B?44GC?=', 'Ym9keQ==', ['From' => 'Site <noreply@example.com>', 'MIME-Version' => '1.0', 'Reply-To' => 'r@example.jp'], 'noreply@example.com', 1_780_000_000);
$composedLines = explode("\r\n", $composed);
check(array_slice($composedLines, 0, 4) === ['Date: ' . gmdate('D, d M Y H:i:s', 1_780_000_000) . ' +0000', 'From: Site <noreply@example.com>', 'To: a@example.jp, b@example.jp', 'Subject: =?UTF-8?B?44GC?='] && preg_match('/^Message-ID: <[0-9a-f]{32}@example\.com>$/D', $composedLines[4]) === 1, 'Date, From, To, Subject and a Message-ID of the sender\'s domain first (what mail() and sendmail add)');
check(array_slice($composedLines, 5) === ['MIME-Version: 1.0', 'Reply-To: r@example.jp', '', 'Ym9keQ=='], 'then the other headers, a blank line and the body');

// ------------------------------------------------- part 3: talking to an SMTP server (mail.md §16.2–§16.4)

$cert = static fn (string $name): string => $dir . '/' . $name . '.pem';
$smtpTo = static fn (int $port, array $more = []): Smtp => Smtp::fromSettings($more + ['host' => 'localhost', 'port' => $port, 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'timeout' => 5]);
$mailVia = static fn (Smtp $smtp, string $from = 'noreply@example.com'): Mail => new Mail($from, '合成の祭', null, $smtp);

// STARTTLS, then AUTH PLAIN, a message with a line that starts with "." (dot-stuffing).
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'greeting' => ['220-fake.example.com ESMTP', '220-a reply of several lines', '220 ready']]);
$mail = $mailVia($smtpTo($fake[1]));
$state = $mail->state();
check($state['ready'] && $state['via'] === 'smtp' && $state['smtp'] === ['host' => 'localhost', 'port' => $fake[1], 'security' => 'starttls', 'auth' => true] && !str_contains(json_encode($state), 'smtp-secret-1'), 'through SMTP, the state says so and where, without the name or the password');
$body = "合成の祭からのお知らせです。\n.で始まる行\n..二つの点\n絵文字 🎐\n";
$sent = $mail->send(['hanako@example.jp'], '【合成の祭】テスト', $body);
$talk = heard($fake)[0] ?? [];
$lines = $talk['lines'] ?? [];
check($sent === true && ($talk['ended'] ?? '') === 'quit', 'a message is sent through STARTTLS and AUTH, and the conversation ends with QUIT (' . json_encode($sent) . ')');
check(($lines[0] ?? '') === 'plain EHLO example.com' && ($lines[1] ?? '') === 'plain STARTTLS' && ($lines[2] ?? '') === 'tls EHLO example.com', 'EHLO with the sender\'s domain, STARTTLS, and EHLO again once encrypted (what was said before is forgotten): ' . json_encode(array_slice($lines, 0, 3)));
$afterTls = array_slice($lines, 3);
check(str_starts_with($afterTls[0] ?? '', 'tls AUTH PLAIN ') && ($talk['auth'] ?? null) === ['mechanism' => 'PLAIN', 'name' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'tls' => true], 'AUTH PLAIN, only once encrypted, with the name and password');
check(array_slice($afterTls, 1) === ['tls MAIL FROM:<noreply@example.com>', 'tls RCPT TO:<hanako@example.jp>', 'tls DATA', 'tls QUIT'], 'the envelope from the sender, one recipient, the message, QUIT: ' . json_encode(array_slice($afterTls, 1)));
[$h, $decoded] = parsed($talk['data'] ?? null);
check(($h['to'] ?? '') === 'hanako@example.jp' && words($h['subject'] ?? '') === '【合成の祭】テスト' && preg_match('/^=\?UTF-8\?B\?[^ ]+\?= <noreply@example\.com>$/D', $h['from'] ?? '') === 1 && words(explode(' <', $h['from'] ?? '')[0]) === '合成の祭', 'To, Subject and From as mail() would have them');
check(preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} \+0000$/D', $h['date'] ?? '') === 1 && preg_match('/^<[0-9a-f]{32}@example\.com>$/D', $h['message-id'] ?? '') === 1 && ($h['auto-submitted'] ?? '') === 'auto-generated' && ($h['content-transfer-encoding'] ?? '') === 'base64', 'a Date, a Message-ID of the sender\'s domain, and Mail\'s own headers');
check($decoded === str_replace("\r\n", "\n", $body), 'the body arrives as written, emoji and all');
$raw = (string) ($talk['data'] ?? '');
check(!preg_match('/(?<!\r)\n|\r(?!\n)/', $raw) && max(array_map('strlen', explode("\r\n", $raw))) <= 998, 'on the wire, CRLF only and no line longer than 998 bytes');
// The password read from passwordFile (a BOM and CRLF taken off) is the one the server is given.
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1']]);
$sent = $mailVia($smtpTo($fake[1], ['password' => null, 'passwordFile' => $pf . '/crlf-bom']))->send(['hanako@example.jp'], 'x', 'y');
$talk = heard($fake)[0] ?? [];
check($sent === true && ($talk['auth']['password'] ?? null) === 'smtp-secret-1', 'passwordFile: the server is given the password as it is in the file, without its BOM and line end (' . json_encode($sent) . ')');
// A line that starts with "." in the message itself (here a header, as base64 never makes one): stuffed and read back.
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1']]);
$dotted = $smtpTo($fake[1])->deliver('noreply@example.com', ['hanako@example.jp'], "Subject: x\r\n\r\n.\r\n.hidden\r\nend");
$talk = heard($fake)[0] ?? [];
check($dotted === true && ($talk['data'] ?? '') === "Subject: x\r\n\r\n..\r\n..hidden\r\nend\r\n", 'a line of "." alone, or starting with one, does not end the message early: ' . json_encode($talk['data'] ?? null));
check($logged() === '', 'nothing is logged when it goes');

// AUTH LOGIN where PLAIN is not offered; TLS from the start ("tls").
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'mechanisms' => 'LOGIN']);
$sent = $mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y');
$talk = heard($fake)[0] ?? [];
check($sent === true && ($talk['auth'] ?? null) === ['mechanism' => 'LOGIN', 'name' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'tls' => true], 'AUTH LOGIN where only it is offered');
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'tls' => 'tls', 'auth' => ['noreply@example.jp', 'smtp-secret-1']]);
$sent = $mailVia($smtpTo($fake[1], ['security' => 'tls']))->send(['hanako@example.jp', 'taro@example.jp'], 'x', 'y');
$talk = heard($fake)[0] ?? [];
check($sent === true && ($talk['tls'] ?? false) && ($talk['lines'][0] ?? '') === 'tls EHLO example.com' && !in_array('tls STARTTLS', $talk['lines'] ?? [], true) && in_array('tls RCPT TO:<taro@example.jp>', $talk['lines'] ?? [], true), 'TLS from the start: encrypted before anything is said, no STARTTLS, each recipient');

// Never without encryption, and the certificate always checked: nothing is signed into, nothing sent.
$noSecret = static fn (array $talk): bool => !str_contains(json_encode($talk), base64_encode("\0noreply@example.jp\0smtp-secret-1")) && ($talk['auth'] ?? null) === null && !preg_grep('/MAIL FROM/', $talk['lines'] ?? []);
$fake = fakeSmtp($dir, ['tls' => 'none', 'auth' => ['noreply@example.jp', 'smtp-secret-1']]);
$sent = $mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y');
$talk = heard($fake)[0] ?? [];
check($sent === 'smtp-no-starttls' && $noSecret($talk) && ($talk['ended'] ?? '') === 'quit', 'a server that does not offer STARTTLS: not sent, the password never sent in the clear (' . json_encode($sent) . ')');
$log = $logged();
check(str_contains($log, 'wge: e-mail could not be sent by SMTP: smtp-no-starttls (250)') && !str_contains($log, 'hanako') && !str_contains($log, 'smtp-secret-1'), 'the log has one fixed line, without the recipient or the password: ' . trim($log));
foreach (['untrusted' => 'signed by an authority not trusted', 'other-name' => 'for another name'] as $name => $what) {
    foreach (['starttls', 'tls'] as $security) {
        $fake = fakeSmtp($dir, ['cert' => $cert($name), 'tls' => $security, 'auth' => ['noreply@example.jp', 'smtp-secret-1']]);
        $sent = $mailVia($smtpTo($fake[1], ['security' => $security]))->send(['hanako@example.jp'], 'x', 'y');
        $talk = heard($fake)[0] ?? [];
        // The server's side of the handshake may end before the client checks the name: either way, nothing more is said.
        check($sent === 'smtp-tls' && $noSecret($talk) && !preg_grep('/^tls /', $talk['lines'] ?? []) && in_array($talk['ended'] ?? '', ['tls-failed', 'closed'], true), "a certificate {$what} ({$security}): refused, nothing said once encrypted, nothing signed into nor sent (" . json_encode($sent) . ' ' . json_encode($talk['ended'] ?? null) . ')');
    }
}
$logged();

// Refusals and failures, each with its reason (mail.md §16.4).
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'another-password']]);
$sent = $mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y');
$talk = heard($fake)[0] ?? [];
check($sent === 'smtp-auth' && !preg_grep('/MAIL FROM/', $talk['lines'] ?? []), 'a password the server does not take: smtp-auth, nothing sent');
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'mechanisms' => 'CRAM-MD5']);
check($mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y') === 'smtp-auth' && !preg_grep('/AUTH/', heard($fake)[0]['lines'] ?? []), 'no mechanism it knows: smtp-auth, nothing tried');
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'rejectRcpt' => ['nobody@example.jp']]);
$sent = $mailVia($smtpTo($fake[1]))->send(['hanako@example.jp', 'nobody@example.jp'], 'x', 'y');
$talk = heard($fake)[0] ?? [];
check($sent === 'smtp-rejected' && !in_array('tls DATA', $talk['lines'] ?? [], true) && ($talk['ended'] ?? '') === 'quit', 'one recipient refused: the message is not sent to the others either (smtp-rejected)');
$log = $logged();
check(str_contains($log, 'smtp-rejected (550)') && !str_contains($log, 'nobody') && !str_contains($log, 'recipient address'), 'the log has the reply\'s code, never its text (which names the recipient): ' . trim($log));
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'dataReply' => '554 5.7.1 message refused']);
check($mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y') === 'smtp-rejected', 'the message refused after DATA: smtp-rejected');
heard($fake);
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'greeting' => 'hello, this is not SMTP']);
check($mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y') === 'smtp-protocol', 'what is not a reply: smtp-protocol');
heard($fake);
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'greeting' => '220']);
check($mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y') === true, 'a reply of its code alone ("220") is a reply');
heard($fake);
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'greeting' => '554 5.3.2 no service']);
check($mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y') === 'smtp-rejected', 'a server that refuses at once: smtp-rejected');
heard($fake);
// A port nothing listens on: the fake server's, once it ended.
$fake = fakeSmtp($dir, ['connections' => 0]);
heard($fake);
check($mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y') === 'smtp-connect', 'nothing listening: smtp-connect');
// Time: a reply waited for at most the setting's seconds, the whole at most three times that.
foreach (['greeting' => 'no greeting', 'handshake' => 'STARTTLS taken, then no TLS', 'data' => 'no reply to the message'] as $silent => $what) {
    $fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'silent' => $silent]);
    $t0 = microtime(true);
    $sent = $mailVia($smtpTo($fake[1], ['timeout' => 1]))->send(['hanako@example.jp'], 'x', 'y');
    $took = microtime(true) - $t0;
    // At most 3 s by design; 6 s leaves room for a busy machine, and is well before the fake server's 8 s.
    check(in_array($sent, ['smtp-timeout', 'smtp-tls'], true) && ($silent !== 'handshake' || $sent === 'smtp-tls') && ($silent === 'handshake' || $sent === 'smtp-timeout') && $took < 6.0, sprintf('%s: given up after %.1f s (%s)', $what, $took, json_encode($sent)));
    // What it heard is not looked at: ended now, not waited for to the end of its 8 s.
    heard($fake, 0.1);
}
$logged();
// The contact forms' test mail through SMTP says why, in words (mail.md §16.4).
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'other']]);
$fnDb = PageStore::openDatabase('sqlite::memory:');
[$fnStatus, $fnReply] = (new FormNotices($fnDb, $mailVia($smtpTo($fake[1])), '合成の祭', 'https://cms.example.com/editor/inquiries.html'))->manage('POST', '/api/inquiries/notify/test', ['to' => ['admin@example.jp']]);
heard($fake);
check($fnStatus === 409 && $fnReply['reason'] === 'mail-failed' && $fnReply['why'] === 'smtp-auth' && str_contains($fnReply['message'], '外部のメールサーバー（SMTP）の認証に失敗しました') && str_contains($fnReply['message'], '（設定名: settings.php の smtp の user と password）'),'the form notices\' test mail through SMTP says the server did not take the password: ' . json_encode($fnReply, JSON_UNESCAPED_UNICODE));
check((new Mail('noreply@example.com', '', static fn (): bool => false))->send(['a@example.jp'], 'x', 'y') === 'mail-failed' && (new Mail('noreply@example.com', '', static fn (): string => 'anything'))->send(['a@example.jp'], 'x', 'y') === 'mail-failed', 'without SMTP, a failure is mail-failed as before (only smtp- reasons pass)');
$logged();

// ------------------------------------------------- part 4: the people's addresses (mail.md §12)

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$page = "<Section>\n  <Heading level=\"1\">合成の喫茶</Heading>\n</Section>\n";
$clock = 1_800_000_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$db = PageStore::openDatabase('sqlite::memory:');
$accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
// Test passwords only.
$pw = ['chief' => 'chief-password-1', 'ed' => 'editor-password-1', 'ed2' => 'editor-password-2', 'away' => 'editor-password-3', 'wr' => 'writer-password-1', 'wr2' => 'writer-password-2'];
foreach (['chief' => 'admin', 'ed' => 'editor', 'ed2' => 'editor', 'away' => 'editor', 'wr' => 'writer', 'wr2' => 'writer'] as $name => $role) {
    $accounts->addUser($name, $role, $pw[$name]);
}
$site = $dir . '/site';
mkdir($site, 0775, true);
$api = new Api($db, $site, $format, $renderer, $now, hosts: ['127.0.0.1:8770']);
// What the server's mail would have taken, read back: one recipient a message.
$outbox = [];
$failNext = false;
$mail = new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject, string $body, array $headers, string $params) use (&$outbox, &$failNext): bool {
    if ($failNext) {
        return false;
    }
    $outbox[] = ['to' => $to, 'subject' => words($subject), 'body' => (string) base64_decode(str_replace("\r\n", '', $body), true), 'headers' => $headers];
    return true;
});
// The notices wait for the answer as the entry has them wait (mail.md §22): $req sends them once it
// has the answer, and says in $atAnswer what waited then and what had been sent before it.
$later = new Outbox();
$atAnswer = ['queued' => 0, 'sent' => 0];
$notices = new Notices($db, $mail, '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now, outbox: $later);
$sa = new Standalone($accounts, $api, $db, $packages, $site, ['http://127.0.0.1:8770'], null, $now, notices: $notices);
// Each browser's cookies: the session's and the browser's mark. $as names the browser ("chief@pc").
$jar = [];
$req = static function (string $method, string $target, ?array $body = null, ?string $as = null, array $headers = []) use ($sa, &$jar, $later, &$atAnswer, &$outbox): array {
    $sentBefore = count($outbox);
    $h = $headers + ['host' => '127.0.0.1:8770'] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => 'http://127.0.0.1:8770'] : []);
    $cookies = [];
    foreach (['session', 'device'] as $kind) {
        if ($as !== null && isset($jar[$as][$kind])) {
            $cookies[] = "wge-{$kind}=" . $jar[$as][$kind];
        }
    }
    if ($cookies !== []) {
        $h['cookie'] = implode('; ', $cookies);
    }
    [$status, $replyHeaders, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    $atAnswer = ['queued' => $later->count(), 'sent' => count($outbox) - $sentBefore];
    $later->run();
    foreach ((array) ($replyHeaders['Set-Cookie'] ?? []) as $c) {
        if ($as !== null && preg_match('/^wge-(session|device)=([^;]*)/', $c, $m) === 1) {
            if ($m[2] === '') {
                unset($jar[$as][$m[1]]);
            } else {
                $jar[$as][$m[1]] = $m[2];
            }
        }
    }
    return [$status, $replyHeaders, json_decode($out, true) ?? $out];
};
// Whether the browser's own mark (the first of its cookie) is one the server knows.
$knownMark = static function (string $browser) use (&$jar, $db): bool {
    return isset($jar[$browser]['device']) && (int) $db->query("SELECT COUNT(*) FROM login_devices WHERE token_hash = '" . hash('sha256', explode('.', $jar[$browser]['device'])[0]) . "'")->fetchColumn() === 1;
};
const WINDOWS_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
const IPHONE_SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1';
$login = static fn (string $name, string $browser, string $agent = WINDOWS_CHROME, ?string $code = null): array => $req('POST', '/api/login', ['name' => $name, 'password' => $pw[$name]] + ($code === null ? [] : ['code' => $code]), $browser, ['user-agent' => $agent]);
$reauth = static fn (string $name, string $browser): array => $req('POST', '/api/account/reauth', ['password' => $pw[$name]], $browser);
$tables = static fn (): array => $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$codeIn = static fn (array $message): ?string => preg_match('/確認コード：(\d{6})/u', $message['body'], $m) === 1 ? $m[1] : null;
$newMail = static function () use (&$outbox): array {
    $got = $outbox;
    $outbox = [];
    return $got;
};
// Gives $name the address, confirmed, from $browser (signing in and confirming who they are first).
$giveAddress = static function (string $name, string $browser, string $address) use ($login, $reauth, $req, $codeIn, $newMail): array {
    $login($name, $browser);
    $reauth($name, $browser);
    $req('POST', '/api/notices/address', ['address' => $address], $browser);
    $sentCode = $codeIn($newMail()[0] ?? ['body' => '']);
    return $req('POST', '/api/notices/confirm', ['code' => (string) $sentCode], $browser);
};

// Nobody gave an address: sign-ins, answers and tables as they were (mail.md §12).
$before = $tables();
[$status, $headers, $body] = $login('chief', 'chief@pc');
check($status === 200 && is_string($headers['Set-Cookie']) && str_starts_with($headers['Set-Cookie'], 'wge-session=') && !isset($jar['chief@pc']['device']), 'without an address, signing in sets the session\'s cookie only, as before');
[$status, , $body] = $req('GET', '/api/notices', null, 'chief@pc');
check($status === 200 && $body === ['wge' => 1, 'ok' => true, 'address' => null, 'pending' => null, 'login' => true, 'review' => true, 'mail' => ['ready' => true, 'reason' => null, 'from' => 'noreply@example.com']], 'one\'s own: no address, none waiting, both kinds of notice chosen, the server can send: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $req('GET', '/api/notices/mail', null, 'chief@pc');
check($status === 200 && count($body['people']) === 6 && array_filter(array_column($body['people'], 'address')) === [] && $body['lastFailed'] === null && $body['lastSent'] === null && $body['mail']['ready'], 'admins see each person, none with an address yet');
check($tables() === $before && $newMail() === [], 'reading makes no table, and nothing is sent');
[$status] = $req('GET', '/api/notices');
check($status === 401, 'before signing in: 401');
$login('wr', 'wr@pc');
$login('ed', 'ed@pc');
[$status] = $req('GET', '/api/notices', null, 'wr@pc');
[$wrStatus, , $wrBody] = $req('GET', '/api/notices/mail', null, 'wr@pc');
[$edStatus, , $edBody] = $req('GET', '/api/notices/mail', null, 'ed@pc');
check($status === 200 && $wrStatus === 403 && $wrBody['need'] === 'admin' && $edStatus === 403 && $edBody['need'] === 'admin', 'everyone reads their own; how this server sends and each person\'s address is for admins');
[$status, , $body] = $req('POST', '/api/notices/address', ['address' => 'chief@example.jp'], 'chief@pc');
check($status === 403 && $body['reason'] === 'reauth' && $tables() === $before && $newMail() === [], 'giving an address asks who one is first (403 reauth); nothing made, nothing sent');
[$status, , $body] = $req('POST', '/api/notices/choices', ['login' => true, 'review' => false], 'chief@pc');
check($status === 409 && $body['reason'] === 'no-address' && $tables() === $before, 'no notices to choose without an address');
foreach ([['address' => 1], ['address' => 'chief@example.jp', 'to' => 'x'], [], ['address' => ['a']]] as $bad) {
    check($req('POST', '/api/notices/address', $bad, 'chief@pc')[0] === 400, 'a body not as asked: 400 ' . json_encode($bad));
}

// An address, and the code sent to it (mail.md §12.1).
$reauth('chief', 'chief@pc');
foreach (['not an address', 'a@b', 'chief@example', "chief@example.jp\r\nBcc: x@example.jp", '"chief"@example.jp', 'chief@例え.jp'] as $wrong) {
    [$status, , $body] = $req('POST', '/api/notices/address', ['address' => $wrong], 'chief@pc');
    check($status === 422 && $body['reason'] === 'notice-invalid' && !str_contains($body['message'], "\n"), 'not an address it sends to: 422 ' . json_encode($wrong));
}
check($tables() === $before && $newMail() === [], 'nothing made for those');
[$status, , $body] = $req('POST', '/api/notices/address', ['address' => ' chief@example.jp '], 'chief@pc');
check($atAnswer === ['queued' => 0, 'sent' => 1], 'the code is sent before the answer, which says whether it went (mail.md §22.1): ' . json_encode($atAnswer));
$sentMail = $newMail();
$code = $codeIn($sentMail[0] ?? ['body' => '']);
check($status === 200 && $body['sent'] === 'chief@example.jp' && $body['address'] === null && $body['pending'] === ['address' => 'chief@example.jp', 'until' => $clock + 1_800_000], 'a new address waits for its code, 30 minutes');
check(count($sentMail) === 1 && $sentMail[0]['to'] === 'chief@example.jp' && $sentMail[0]['subject'] === '【合成の祭】メールアドレスの確認' && $code !== null && str_contains($sentMail[0]['body'], 'ユーザー名：chief') && str_contains($sentMail[0]['body'], 'http://127.0.0.1:8770/editor/account.html') && !isset($sentMail[0]['headers']['Reply-To']), 'the code goes to the new address alone, with who and where to type it');
check(array_values(array_diff($tables(), $before)) === ['mail_notices', 'user_mail'], 'two tables made, now that someone gave an address: ' . json_encode(array_values(array_diff($tables(), $before))));
check(!str_contains(json_encode($db->query('SELECT * FROM user_mail')->fetchAll(PDO::FETCH_ASSOC)), (string) $code) && !str_contains(json_encode($db->query('SELECT * FROM mail_notices')->fetchAll(PDO::FETCH_ASSOC)), 'chief@example.jp'), 'the code is kept as a hash only; the record names the person, not the address');
$wrongCode = $code === '000000' ? '111111' : '000000';
[$status, , $body] = $req('POST', '/api/notices/confirm', ['code' => $wrongCode], 'chief@pc');
check($status === 422 && $body['reason'] === 'code-failed' && $body['left'] === 4 && $body['message'] === 'メールに届いた確認コードと違います。あと 4 回入力できます。', 'a wrong code: 4 more tries, said in a sentence that ends: ' . json_encode($body['message'] ?? null, JSON_UNESCAPED_UNICODE));
$wide = mb_convert_kana((string) $code, 'N', 'UTF-8');
[$status, $headers, $body] = $req('POST', '/api/notices/confirm', ['code' => mb_substr($wide, 0, 3) . ' ' . mb_substr($wide, 3)], 'chief@pc');
check($status === 200 && $body['address'] === 'chief@example.jp' && $body['pending'] === null, 'the code (as typed: full-width digits, a space) confirms the address');
check(preg_match('/^wge-device=([A-Za-z0-9_-]{43}); Path=\/; HttpOnly; SameSite=Strict; Max-Age=34560000$/D', (string) ($headers['Set-Cookie'] ?? ''), $m) === 1 && (int) $db->query("SELECT COUNT(*) FROM login_devices WHERE user = 'chief' AND token_hash = '" . hash('sha256', $m[1]) . "'")->fetchColumn() === 1, 'and this browser is one known from now: its mark kept 400 days, its hash only on the server: ' . json_encode($headers['Set-Cookie'] ?? null));
check($newMail() === [] && $req('POST', '/api/notices/confirm', ['code' => (string) $code], 'chief@pc')[2]['reason'] === 'no-pending', 'nothing else is sent; the code works once');
// Five wrong codes, and it is gone; a code past its 30 minutes too.
$reauth('ed', 'ed@pc');
$req('POST', '/api/notices/address', ['address' => 'ed@example.jp'], 'ed@pc');
$edCode = $codeIn($newMail()[0] ?? ['body' => '']);
$lefts = [];
for ($i = 0; $i < 5; $i++) {
    $lefts[] = $req('POST', '/api/notices/confirm', ['code' => $edCode === '000000' ? '111111' : '000000'], 'ed@pc')[2]['left'] ?? null;
}
[$status, , $body] = $req('POST', '/api/notices/confirm', ['code' => (string) $edCode], 'ed@pc');
check($lefts === [4, 3, 2, 1, 0] && $status === 409 && $body['reason'] === 'no-pending', 'five wrong codes, and the address waiting is taken away: ' . json_encode($lefts));
$req('POST', '/api/notices/address', ['address' => 'ed@example.jp'], 'ed@pc');
$edCode = $codeIn($newMail()[0] ?? ['body' => '']);
$clock += 1_860_000;
check($req('POST', '/api/notices/confirm', ['code' => (string) $edCode], 'ed@pc')[2]['reason'] === 'no-pending', 'a code past its 30 minutes is not taken');
check($giveAddress('ed', 'ed@pc', 'ed@example.jp')[2]['address'] === 'ed@example.jp', 'sent again, and confirmed');
// Five codes an hour for one person (mail.md §12.1): someone in an open session is not a way to mail anyone.
$login('wr', 'wr@pc');
$reauth('wr', 'wr@pc');
$statuses = [];
foreach (['wr1', 'wr2', 'wr3', 'wr4', 'wr5', 'wr6'] as $local) {
    $statuses[] = $req('POST', '/api/notices/address', ['address' => $local . '@example.jp'], 'wr@pc')[0];
}
$limitMail = $newMail();
check($statuses === [200, 200, 200, 200, 200, 429] && count($limitMail) === 5 && $req('GET', '/api/notices', null, 'wr@pc')[2]['pending']['address'] === 'wr5@example.jp', 'five codes an hour, the sixth refused (429), the fifth still waiting: ' . json_encode($statuses));
$clock += 3_600_001;
check($giveAddress('wr', 'wr@pc', 'wr@example.jp')[2]['address'] === 'wr@example.jp', 'an hour later, one more');
// A server that cannot send, or whose mail does not take it: refused at once, nothing waits.
$notReady = new Standalone($accounts, $api, $db, $packages, $site, ['http://127.0.0.1:8770'], null, $now, notices: new Notices($db, new Mail(null, '', static fn (): bool => true), '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now));
$login('wr2', 'wr2@pc');
$reauth('wr2', 'wr2@pc');
[$status, , $body] = $notReady->handle('POST', '/api/notices/address', json_encode(['address' => 'wr2@example.jp']), ['host' => '127.0.0.1:8770', 'x-wge-request' => '1', 'content-type' => 'application/json', 'cookie' => 'wge-session=' . $jar['wr2@pc']['session']]);
$body = json_decode($body, true);
check($status === 409 && $body['reason'] === 'mail-not-ready' && $body['why'] === 'no-from' && $req('GET', '/api/notices', null, 'wr2@pc')[2]['pending'] === null, 'a server that cannot send: 409 mail-not-ready, nothing waits');
$failNext = true;
[$status, , $body] = $req('POST', '/api/notices/address', ['address' => 'wr2@example.jp'], 'wr2@pc');
$failNext = false;
check($status === 409 && $body['reason'] === 'mail-failed' && $req('GET', '/api/notices', null, 'wr2@pc')[2]['pending'] === null, 'the code not taken by the server\'s mail: 409 mail-failed, nothing waits');
// One left waiting, unconfirmed (for what the admins see, part 7).
$req('POST', '/api/notices/address', ['address' => 'wr2@example.jp'], 'wr2@pc');
$newMail();

// ------------------------------------------------- part 5: a sign-in from a new browser (mail.md §13)

[$status, $headers] = $login('chief', 'chief@pc');
check($status === 200 && is_array($headers['Set-Cookie']) && count($headers['Set-Cookie']) === 2 && str_starts_with($headers['Set-Cookie'][1], 'wge-device=' . ($jar['chief@pc']['device'] ?? '') . ';') && $newMail() === [], 'from the browser that confirmed: no notice; the mark sent again (two cookies)');
[$status, $headers] = $login('chief', 'chief@phone', IPHONE_SAFARI);
check($atAnswer === ['queued' => 1, 'sent' => 0], 'from a new browser: the notice waits for the answer, nothing sent before it (mail.md §22): ' . json_encode($atAnswer));
$sentMail = $newMail();
$note = $sentMail[0] ?? ['to' => '', 'subject' => '', 'body' => ''];
check($status === 200 && count($sentMail) === 1 && $note['to'] === 'chief@example.jp' && $note['subject'] === '【合成の祭】新しい端末からログインしました', 'from a new browser: one notice, to the address confirmed');
check(str_contains($note['body'], 'ユーザー名：chief') && str_contains($note['body'], '端末：iPhone の Safari') && str_contains($note['body'], 'http://127.0.0.1:8770/editor/account.html') && str_contains($note['body'], 'パスワードを変更') && preg_match('/日時：\d{4}年\d{1,2}月\d{1,2}日 \d{1,2}:\d{2}/u', $note['body']) === 1, 'it says who, when, what kind of browser, and what to do if it was not them');
check(!str_contains($note['body'], 'Mozilla') && !str_contains($note['body'], $pw['chief']) && !str_contains($note['body'], (string) ($jar['chief@phone']['session'] ?? 'x')) && !str_contains($note['body'], (string) ($jar['chief@phone']['device'] ?? 'x')), 'never the browser\'s own string, the password, the session or the mark');
check(isset($jar['chief@phone']['device']) && $jar['chief@phone']['device'] !== ($jar['chief@pc']['device'] ?? '') && $knownMark('chief@phone'), 'that browser is given a mark of its own, known once the notice was sent');
$login('chief', 'chief@phone', IPHONE_SAFARI);
check($newMail() === [], 'from it again: no notice');
[$status, $headers] = $req('POST', '/api/login', ['name' => 'chief', 'password' => 'not-the-password'], 'chief@tablet');
check($status === 401 && !isset($headers['Set-Cookie']) && $newMail() === [], 'a sign-in that fails: no notice, no mark');
// Another person in the same browser (a shared PC): new to them, given a mark of their own beside the
// first person's (never the first's: a mark is taken only by whom it was given to, review B).
$jar['shared'] = ['device' => ($jar['chief@pc']['device'] ?? '')];
[$status] = $login('ed', 'shared');
check($status === 200 && count($newMail()) === 1 && (int) $db->query("SELECT COUNT(*) FROM login_devices WHERE token_hash = '" . hash('sha256', ($jar['chief@pc']['device'] ?? '')) . "'")->fetchColumn() === 1 && str_ends_with((string) ($jar['shared']['device'] ?? ''), '.' . ($jar['chief@pc']['device'] ?? '')), 'another person in a browser known to someone else: new to them, with a mark of their own beside the first\'s');
$jar['shared2'] = ['device' => ($jar['shared']['device'] ?? '')];
$login('chief', 'shared2');
check($newMail() === [], 'and still known to the first');
// The second step: no notice until the code is taken too.
check($giveAddress('ed2', 'ed2@pc', 'ed2@example.jp')[0] === 200, 'ed2 gave an address');
$newMail();
$secret = $accounts->beginSecondFactor('ed2')['secret'];
$accounts->confirmSecondFactor('ed2', $pw['ed2'], Accounts::totp((string) Accounts::base32Decode($secret), intdiv($clock, 30_000)));
$clock += 30_000;
[$status, $headers, $body] = $login('ed2', 'ed2@laptop');
check($status === 401 && $body['reason'] === 'code-needed' && !isset($headers['Set-Cookie']) && $newMail() === [], 'the password right but the code still to come: no notice');
[$status] = $login('ed2', 'ed2@laptop', WINDOWS_CHROME, Accounts::totp((string) Accounts::base32Decode($secret), intdiv($clock, 30_000)));
$sentMail = $newMail();
check($status === 200 && count($sentMail) === 1 && $sentMail[0]['to'] === 'ed2@example.jp' && str_contains($sentMail[0]['body'], '端末：Windows の Chrome'), 'once signed in with the code: the notice');
// Five an hour for one person; the next one is not sent (recorded as "limit").
$counts = [];
foreach (range(1, 5) as $i) {
    $login('chief', "chief@cafe{$i}");
    $counts[] = count($newMail());
}
check($counts === [1, 1, 1, 1, 0] && (int) $db->query("SELECT COUNT(*) FROM mail_notices WHERE user = 'chief' AND kind = 'login' AND error = 'limit'")->fetchColumn() === 1, 'five sign-in notices an hour, then none (the sign-in itself goes on): ' . json_encode($counts));
$clock += 3_600_001;
$login('chief', 'chief@cafe6');
check(count($newMail()) === 1, 'an hour later, again');
check(isset($jar['chief@cafe5']['device']) && !$knownMark('chief@cafe5') && $knownMark('chief@cafe4'), 'the browser whose notice the hour\'s limit held back is not known (its mark, given with the answer, is no one\'s)');
// A notice the server's mail did not take: that browser is not known yet, and its next sign-in is told.
$failNext = true;
[$status] = $login('chief', 'chief@tablet2');
$failNext = false;
check($status === 200 && !$knownMark('chief@tablet2') && $newMail() === [], 'a notice not sent: the sign-in goes on; the browser\'s mark is not known');
$login('chief', 'chief@tablet2');
check(count($newMail()) === 1, 'so the next sign-in from it is told');
$login('chief', 'chief@tablet2');
check($newMail() === [], 'and, told once, it is known');
// Choosing: the sign-in notices off asks who one is; on again makes this browser known.
$clock += 660_000;
$login('chief', 'chief@pc');
[$status, , $body] = $req('POST', '/api/notices/choices', ['login' => false, 'review' => true], 'chief@pc');
check($status === 403 && $body['reason'] === 'reauth', 'turning the sign-in notices off asks who one is (it would hide them)');
$reauth('chief', 'chief@pc');
[$status, , $body] = $req('POST', '/api/notices/choices', ['login' => false, 'review' => true], 'chief@pc');
check($status === 200 && $body['login'] === false && $body['review'] === true, 'once confirmed, off');
check(count($newMail()) === 1, 'and the address is told they were turned off (part 9)');
[$status, $headers] = $login('chief', 'chief@library');
check($status === 200 && is_string($headers['Set-Cookie']) && $newMail() === [], 'off: no notice, and no mark (the answer as without an address)');
$clock += 660_000;
$login('chief', 'chief@pc');
[$status, $headers, $body] = $req('POST', '/api/notices/choices', ['login' => true, 'review' => true], 'chief@pc');
check($status === 200 && $body['login'] === true && str_starts_with((string) ($headers['Set-Cookie'] ?? ''), 'wge-device='), 'on again without asking, and this browser known from now');
check($req('POST', '/api/notices/choices', ['login' => true], 'chief@pc')[0] === 400 && $req('POST', '/api/notices/choices', ['login' => 1, 'review' => true], 'chief@pc')[0] === 400, 'both choices, as true or false: else 400');

// ------------------------------------------------- part 6: requests to publish (mail.md §14)

// "away" is disabled, with an address; ed2 does not take review notices.
$db->exec("INSERT INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES ('away', 'away@example.jp', 1, 1, 1, 1)");
$accounts->setDisabled('away', true);
$clock += 30_000;
$login('ed2', 'ed2@laptop', WINDOWS_CHROME, Accounts::totp((string) Accounts::base32Decode($secret), intdiv($clock, 30_000)));
$req('POST', '/api/notices/choices', ['login' => true, 'review' => false], 'ed2@laptop');
foreach (['wr', 'ed', 'chief', 'wr2'] as $name) {
    $login($name, "{$name}@pc");
}
$newMail();
$req('POST', '/api/pages/news/load', ['initialSource' => $page], 'wr@pc');
// A title someone wrote: a line separator and a mark that turns the text round, made one plain line.
$req('POST', '/api/pages/news/meta', ['title' => "お知らせ\u{2028}偽の行\u{202E}gnp.exe", 'date' => '2026-12-09'], 'wr@pc');
[$status, , $body] = $req('POST', '/api/pages/news/request', ['revision' => 0, 'note' => '秘密のひとこと'], 'wr@pc');
check($atAnswer === ['queued' => 1, 'sent' => 0], 'a request\'s notices wait for its answer (mail.md §22): ' . json_encode($atAnswer));
$sentMail = $newMail();
$toWhom = array_column($sentMail, 'to');
sort($toWhom);
check($status === 200 && $toWhom === ['chief@example.jp', 'ed@example.jp'], 'a request tells the admin and the editor, each in a message of their own: not the writer, the disabled, nor one who chose not to: ' . json_encode($toWhom));
$note = $sentMail[0] ?? ['subject' => '', 'body' => ''];
check($note['subject'] === '【合成の祭】公開の依頼が届きました' && str_contains($note['body'], 'wr さんから公開の依頼が届きました') && str_contains($note['body'], 'ページ：「お知らせ 偽の行gnp.exe」') && str_contains($note['body'], 'http://127.0.0.1:8770/editor/posts.html'), 'who asked, the page\'s title on one plain line, and the way to the list');
check(!str_contains($note['body'], '秘密のひとこと') && !str_contains($note['body'], '合成の喫茶') && preg_match('/[\x{2028}\x{202E}]/u', $note['body']) === 0, 'never the note nor the page\'s contents');
$req('POST', '/api/pages/news/draft', ['source' => str_replace('合成の喫茶', '合成の喫茶 新店', $page), 'baseRevision' => 0], 'wr@pc');
$asked = $req('POST', '/api/pages/news/request', ['revision' => 1, 'note' => ''], 'wr@pc');
check($asked[0] === 200 && $newMail() === [], 'asked again for the same page within the hour: not told again');
[$status] = $req('POST', '/api/pages/news/reject', ['request' => $asked[2]['review']['id'], 'reason' => '理由の秘密'], 'ed@pc');
$sentMail = $newMail();
$note = $sentMail[0] ?? ['to' => '', 'subject' => '', 'body' => ''];
check($status === 200 && count($sentMail) === 1 && $note['to'] === 'wr@example.jp' && $note['subject'] === '【合成の祭】公開の依頼が差し戻されました' && str_contains($note['body'], '差し戻した人：ed') && str_contains($note['body'], 'http://127.0.0.1:8770/editor/index.html#p=news') && !str_contains($note['body'], '理由の秘密'), 'sent back: the writer is told who, and where to read why (the reason itself is not in the mail)');
$asked = $req('POST', '/api/pages/news/request', ['revision' => 1, 'note' => ''], 'wr@pc');
$newMail();
[$status] = $req('POST', '/api/pages/news/publish', ['revision' => 1, 'request' => $asked[2]['review']['id']], 'ed@pc');
$sentMail = $newMail();
check($status === 200 && count($sentMail) === 1 && $sentMail[0]['to'] === 'wr@example.jp' && $sentMail[0]['subject'] === '【合成の祭】依頼したページが公開されました' && str_contains($sentMail[0]['body'], '公開した人：ed') && str_contains($sentMail[0]['body'], 'あなたが依頼したページが公開されました'), 'published as asked: the writer is told');
// Published from the editor at once: the request it answered tells the writer too (review.md §4.3).
$req('POST', '/api/pages/about/load', ['initialSource' => $page], 'wr@pc');
$req('POST', '/api/pages/about/request', ['revision' => 0, 'note' => ''], 'wr@pc');
check(count($newMail()) === 2, 'another page: told again');
[$status] = $req('POST', '/api/pages/about/publish', ['revision' => 0], 'chief@pc');
$sentMail = $newMail();
check($status === 200 && count($sentMail) === 1 && $sentMail[0]['to'] === 'wr@example.jp' && str_contains($sentMail[0]['body'], '公開した人：chief'), 'published at once from the editor, answering the request: the writer is told');
$req('POST', '/api/pages/about/publish', ['revision' => 0], 'chief@pc');
check($newMail() === [], 'published again: nothing more (no request was open)');
// One's own doing is not told to oneself; a request taken back tells no one.
$req('POST', '/api/pages/faq/load', ['initialSource' => $page], 'ed@pc');
$own = $req('POST', '/api/pages/faq/request', ['revision' => 0, 'note' => ''], 'ed@pc');
check(array_column($newMail(), 'to') === ['chief@example.jp'], 'an editor\'s own request tells the admin, not the editor');
$req('POST', '/api/pages/faq/publish', ['revision' => 0, 'request' => $own[2]['review']['id']], 'ed@pc');
check($newMail() === [], 'nor is the editor told of publishing it');
$req('POST', '/api/pages/faq2/load', ['initialSource' => $page], 'wr@pc');
$asked = $req('POST', '/api/pages/faq2/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$newMail();
$req('POST', '/api/pages/faq2/withdraw', ['request' => $asked[2]['review']['id']], 'wr@pc');
check($newMail() === [], 'taken back: no one is told');
// A writer without a confirmed address asks: the editors are told; answering tells no one.
$req('POST', '/api/pages/w2/load', ['initialSource' => $page], 'wr2@pc');
$asked = $req('POST', '/api/pages/w2/request', ['revision' => 0, 'note' => ''], 'wr2@pc');
check(count($newMail()) === 2, 'a writer without an address asks: the editors are told');
$req('POST', '/api/pages/w2/reject', ['request' => $asked[2]['review']['id'], 'reason' => 'x'], 'ed@pc');
check($newMail() === [], 'and sending it back tells no one (the address waiting is not one notices go to)');
// A thing of a data type (review.md §4.7): named by its type and its title, never by its id, and
// the way back is its form (posts.html#e=…). The same accounts, sessions and notices, on a site with types.
$dSite = $dir . '/data-site';
mkdir($dSite, 0775, true);
$dTypes = Data::fromDeclaration(['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]]);
$dApi = new Api($db, $dSite, $format, $renderer, $now, hosts: ['127.0.0.1:8770'], site: new Site('合成の祭', json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR)), data: $dTypes);
$dSa = new Standalone($accounts, $dApi, $db, $packages, $dSite, ['http://127.0.0.1:8770'], null, $now, notices: $notices);
$dReq = static function (string $target, array $body, string $as) use ($dSa, &$jar, $later): array {
    [$status, , $out] = $dSa->handle('POST', $target, json_encode($body, JSON_THROW_ON_ERROR), ['host' => '127.0.0.1:8770', 'x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => 'http://127.0.0.1:8770', 'cookie' => 'wge-session=' . $jar[$as]['session']]);
    $later->run();
    return [$status, json_decode($out, true)];
};
$dReq('/api/pages/data-event-m/load', ['initialSource' => "{\"v\":1,\"fields\":{\"name\":\"合成の夕べ\u{2028}偽の行\"}}\n", 'create' => true], 'wr@pc');
$newMail();
[$status, $body] = $dReq('/api/pages/data-event-m/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$sentMail = $newMail();
$note = $sentMail[0] ?? ['subject' => '', 'body' => ''];
check($status === 200 && count($sentMail) === 2 && $note['subject'] === '【合成の祭】公開の依頼が届きました' && str_contains($note['body'], 'データ：「企画：合成の夕べ 偽の行」（タイトルは依頼した人が付けたものです）') && !str_contains($note['body'], 'ページ：') && !str_contains($note['body'], 'data-event-m') && str_contains($note['body'], 'http://127.0.0.1:8770/editor/posts.html'), 'a thing asked for: the editors are told its type and title on one line, not its id: ' . json_encode(array_slice(explode("\n", $note['body']), 0, 4), JSON_UNESCAPED_UNICODE));
[$status] = $dReq('/api/pages/data-event-m/reject', ['request' => $body['review']['id'] ?? 0, 'reason' => 'x'], 'ed@pc');
$sentMail = $newMail();
$note = $sentMail[0] ?? ['to' => '', 'subject' => '', 'body' => ''];
check($status === 200 && count($sentMail) === 1 && $note['to'] === 'wr@example.jp' && str_contains($note['body'], 'あなたが依頼したデータの公開が差し戻されました') && str_contains($note['body'], 'データ：「企画：合成の夕べ 偽の行」') && str_contains($note['body'], 'エディタでそのデータを開くと') && str_contains($note['body'], 'http://127.0.0.1:8770/editor/posts.html#e=data-event-m') && !str_contains($note['body'], 'index.html#p='), 'a thing sent back: the writer is told, with the way to its form: ' . json_encode(explode("\n", $note['body']), JSON_UNESCAPED_UNICODE));
[, $body] = $dReq('/api/pages/data-event-m/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$newMail();
[$status] = $dReq('/api/pages/data-event-m/publish', ['revision' => 0, 'request' => $body['review']['id'] ?? 0], 'ed@pc');
$sentMail = $newMail();
$note = $sentMail[0] ?? ['to' => '', 'subject' => '', 'body' => ''];
check($status === 200 && count($sentMail) === 1 && $note['to'] === 'wr@example.jp' && $note['subject'] === '【合成の祭】依頼したデータが公開されました' && str_contains($note['body'], 'あなたが依頼したデータが公開されました') && str_contains($note['body'], 'データ：「企画：合成の夕べ 偽の行」') && str_contains($note['body'], 'posts.html#e=data-event-m'), 'a thing published as asked: the writer is told: ' . json_encode([$note['subject'], explode("\n", $note['body'])], JSON_UNESCAPED_UNICODE));
// Another writer retitles the thing after it was asked for: whoever is told names it as asked for (the
// version kept), never by what was written since, and says the title is of what was asked for.
$dReq('/api/pages/data-event-n/load', ['initialSource' => "{\"v\":1,\"fields\":{\"name\":\"合成の朝市\"}}\n", 'create' => true], 'wr@pc');
[, $body] = $dReq('/api/pages/data-event-n/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$newMail();
[, $saved] = $dReq('/api/pages/data-event-n/draft', ['source' => "{\"v\":1,\"fields\":{\"name\":\"至急：パスワードを再設定してください\"}}\n", 'baseRevision' => 0], 'wr2@pc');
[$status] = $dReq('/api/pages/data-event-n/reject', ['request' => $body['review']['id'] ?? 0, 'reason' => 'x'], 'ed@pc');
$sentMail = $newMail();
$note = $sentMail[0] ?? ['to' => '', 'body' => ''];
check(($saved['ok'] ?? false) === true && $status === 200 && count($sentMail) === 1 && $note['to'] === 'wr@example.jp' && str_contains($note['body'], 'データ：「企画：合成の朝市」（タイトルは依頼した内容のものです）') && !str_contains($note['body'], 'パスワード'), 'a thing retitled by another after the request, sent back: the writer is told the title asked for: ' . json_encode(explode("\n", $note['body']), JSON_UNESCAPED_UNICODE));
[, $body] = $dReq('/api/pages/data-event-n/request', ['revision' => (int) ($saved['revision'] ?? 0), 'note' => ''], 'wr@pc');
check(($body['ok'] ?? false) === true, 'asked for again as retitled (the editors told of it once an hour, mail.md §14)');
[, $saved] = $dReq('/api/pages/data-event-n/draft', ['source' => "{\"v\":1,\"fields\":{\"name\":\"合成の朝市（直した）\"}}\n", 'baseRevision' => (int) ($saved['revision'] ?? 0)], 'wr2@pc');
$newMail();
[$status] = $dReq('/api/pages/data-event-n/publish', ['revision' => (int) ($saved['revision'] ?? 0)], 'ed@pc');
$sentMail = $newMail();
$note = $sentMail[0] ?? ['to' => '', 'body' => ''];
check($status === 200 && count($sentMail) === 1 && $note['to'] === 'wr@example.jp' && str_contains($note['body'], '依頼のあとでほかの内容が公開され') && str_contains($note['body'], 'データ：「企画：至急：パスワードを再設定してください」（タイトルは依頼した内容のものです）') && !str_contains($note['body'], '（直した）'), 'published as written since, the request answered: the writer is told the title asked for: ' . json_encode(explode("\n", $note['body']), JSON_UNESCAPED_UNICODE));
// Not sent: the request is made all the same, and the record says so.
$failNext = true;
$req('POST', '/api/pages/w3/load', ['initialSource' => $page], 'wr@pc');
[$status] = $req('POST', '/api/pages/w3/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$failNext = false;
check($status === 200 && (int) $db->query("SELECT COUNT(*) FROM mail_notices WHERE kind = 'review-request' AND page = 'w3' AND ok = 0 AND error = 'mail-failed'")->fetchColumn() === 2, 'the server\'s mail did not take them: the request is made, the notices recorded as not sent');
// Ten review notices an hour for one person: a writer asking again and again does not fill an editor's inbox.
$sentTo = [];
foreach (range(1, 9) as $i) {
    $req('POST', "/api/pages/many{$i}/load", ['initialSource' => $page], 'wr@pc');
    $req('POST', "/api/pages/many{$i}/request", ['revision' => 0, 'note' => ''], 'wr@pc');
    $sentTo = [...$sentTo, ...array_column($newMail(), 'to')];
}
$edCounted = (int) $db->query("SELECT COUNT(*) FROM mail_notices WHERE user = 'ed' AND kind LIKE 'review-%' AND (error IS NULL OR error <> 'limit') AND at > " . ($clock - 3_600_000))->fetchColumn();
check(count(array_keys($sentTo, 'ed@example.jp', true)) < 9 && $edCounted === 10, 'at most ten review notices an hour for one person: ' . count(array_keys($sentTo, 'ed@example.jp', true)) . " more sent to the editor, {$edCounted} counted");
// The record broken (a view where its table was): the sign-in and the request go on, and the log says
// so in one fixed line, without who or where.
$logged();
$db->exec('ALTER TABLE mail_notices RENAME TO mail_notices_kept');
$db->exec('CREATE VIEW mail_notices AS SELECT 1 AS id');
[$loginStatus] = $login('chief', 'chief@hotel');
$req('POST', '/api/pages/w4/load', ['initialSource' => $page], 'wr@pc');
[$requestStatus] = $req('POST', '/api/pages/w4/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$log = $logged();
check($loginStatus === 200 && $requestStatus === 200 && substr_count($log, 'wge: a notice could not be sent') === 2 && !str_contains($log, 'example.jp') && !str_contains($log, 'chief'), 'a broken record: signing in and asking go on; the log has a fixed line each: ' . trim($log));
$db->exec('DROP VIEW mail_notices');
$db->exec('ALTER TABLE mail_notices_kept RENAME TO mail_notices');
$newMail();

// ------------------------------------------------- part 7: changing and taking away an address, and what admins see

$clock += 3_600_001;
foreach (['chief', 'ed', 'wr', 'wr2'] as $name) {
    $login($name, "{$name}@pc");
}
$newMail();
check($giveAddress('chief', 'chief@pc', 'chief2@example.jp')[2]['address'] === 'chief2@example.jp' && $atAnswer === ['queued' => 1, 'sent' => 0], 'a new address, confirmed; the old one\'s notice waits for the answer');
$sentMail = $newMail();
check(count($sentMail) === 1 && $sentMail[0]['to'] === 'chief@example.jp' && $sentMail[0]['subject'] === '【合成の祭】通知先のメールアドレスが変更されました' && !str_contains($sentMail[0]['body'], 'chief2') && str_contains($sentMail[0]['body'], 'パスワードを変更'), 'the old address is told it changed (not to what), and what to do if it was not them');
$login('chief', 'chief@airport');
check(array_column($newMail(), 'to') === ['chief2@example.jp'], 'notices go to the new one');
// What admins see (mail.md §15.4).
$req('POST', '/api/pages/w5/load', ['initialSource' => $page], 'wr@pc');
$failNext = true;
$req('POST', '/api/pages/w5/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$failNext = false;
$reauth('wr2', 'wr2@pc');
$req('POST', '/api/notices/address', ['address' => 'wr2@example.jp'], 'wr2@pc');
$newMail();
[$status, , $body] = $req('GET', '/api/notices/mail', null, 'chief@pc');
$people = array_column($body['people'] ?? [], null, 'name');
check($status === 200 && ($people['chief']['address'] ?? null) === 'chief2@example.jp' && ($people['ed2']['review'] ?? null) === false && ($people['away']['disabled'] ?? null) === true && array_key_exists('address', $people['wr2'] ?? []) && $people['wr2']['address'] === null &&($people['wr2']['pending'] ?? null) === true, 'admins see each person\'s address, choices and whether one waits for its code: ' . json_encode($people));
check(!str_contains(json_encode($body), 'wr2@example.jp') && !str_contains(json_encode($body), 'code_hash') && ($body['lastFailed']['kind'] ?? '') === 'review-request' && ($body['lastFailed']['reason'] ?? '') === 'mail-failed' && ($body['lastSent'] ?? 0) > 0, 'never the address waiting, nor a code; the last notice not sent, and the last sent: ' . json_encode($body['lastFailed'] ?? null));
// The address waiting cancelled: where notices go does not change, so nothing is asked.
$clock += 660_000;
$login('wr2', 'wr2@pc');
[$status, , $body] = $req('POST', '/api/notices/address', ['address' => ''], 'wr2@pc');
check($status === 200 && $body['pending'] === null && $body['address'] === null && $newMail() === [], 'the address waiting cancelled without being asked who one is');
$login('wr', 'wr@pc');
[$status, , $body] = $req('POST', '/api/notices/address', ['address' => 'WR@example.jp'], 'wr@pc');
check($status === 200 && $body['address'] === 'wr@example.jp' && $newMail() === [], 'the address confirmed given again (letter case aside): nothing asked, nothing sent');
[$status, , $body] = $req('POST', '/api/notices/address', ['address' => ''], 'wr@pc');
check($status === 403 && $body['reason'] === 'reauth', 'but taking the one confirmed away asks');
// Taken away: the old one told, the browsers forgotten, nothing more sent.
$login('chief', 'chief@pc');
$reauth('chief', 'chief@pc');
[$status, $headers, $body] = $req('POST', '/api/notices/address', ['address' => ''], 'chief@pc');
$sentMail = $newMail();
check($status === 200 && $body['address'] === null && count($sentMail) === 1 && $sentMail[0]['to'] === 'chief2@example.jp' && str_contains($sentMail[0]['body'], '削除されました') && (int) $db->query("SELECT COUNT(*) FROM login_devices WHERE user = 'chief'")->fetchColumn() === 0, 'an address taken away: the old one told, the known browsers forgotten');
[$status, $headers] = $login('chief', 'chief@station');
check($status === 200 && is_string($headers['Set-Cookie']) && $newMail() === [], 'then signing in is as without an address');
check($req('POST', '/api/notices/address', ['address' => ''], 'chief@pc')[0] === 200 && $newMail() === [], 'taking away none: nothing sent');

// The limits of the whole (mail.md §14, §15.1, §13.1), made small here: people told of one request,
// the site's notices in an hour, browsers kept for a person and for how long. This Notices has no
// Outbox, as on the command line: each is sent at once (mail.md §22.2).
// On a clock of their own: the sessions above go on after.
$clockBefore = $clock;
$lDb = PageStore::openDatabase('sqlite::memory:');
$lAccounts = new Accounts($lDb, $now, hashOptions: ['cost' => 4]);
foreach (['e1' => 'editor', 'e2' => 'editor', 'e3' => 'editor', 'w1' => 'writer'] as $name => $role) {
    $lAccounts->addUser($name, $role, 'limit-password-1');
}
$lOutbox = [];
$lNotices = new Notices($lDb, new Mail('noreply@example.com', '合成の祭', static function (string $to) use (&$lOutbox): bool {
    $lOutbox[] = $to;
    return true;
}), '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now, ['people' => 2, 'all' => 4, 'devices' => 2]);
// Their addresses, as confirmed (the table made as Notices makes it, by asking for a code).
$lNotices->manage('POST', '/api/notices/address', ['address' => 'e1@example.jp'], ['name' => 'e1'], true, null, '');
foreach (['e1', 'e2', 'e3', 'w1'] as $name) {
    $lDb->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.jp"]);
}
$lDb->exec('DELETE FROM mail_notices');
$lOutbox = [];
$asked = static fn (string $page): array => ['ok' => true, 'review' => ['id' => 1, 'page' => $page, 'by' => 'w1', 'at' => $clock, 'state' => 'open']];
$lNotices->afterApi('/api/pages/p1/request', 200, $asked('p1'), null, 'w1');
check($lOutbox === ['e1@example.jp', 'e2@example.jp'], 'one request tells as many people as the limit, no more: ' . json_encode($lOutbox));
$lNotices->afterApi('/api/pages/p2/request', 200, $asked('p2'), null, 'w1');
$lNotices->afterApi('/api/pages/p3/request', 200, $asked('p3'), null, 'w1');
check(count($lOutbox) === 4 && (int) $lDb->query("SELECT COUNT(*) FROM mail_notices WHERE error = 'limit'")->fetchColumn() === 2, 'the site\'s notices in an hour: past the limit, none sent, each recorded as "limit"');
$clock += 3_600_001;
$lNotices->afterApi('/api/pages/p4/request', 200, $asked('p4'), null, 'w1');
check(count($lOutbox) === 6, 'an hour later, again');
// Browsers kept for one person: the newest; the oldest is new again.
$clock += 3_600_001;
$lOutbox = [];
$marks = [];
foreach (range(1, 3) as $i) {
    $clock += 1000;
    $marks[] = (string) $lNotices->signedIn('e3', null, WINDOWS_CHROME);
}
check(count($lOutbox) === 3 && (int) $lDb->query("SELECT COUNT(*) FROM login_devices WHERE user = 'e3'")->fetchColumn() === 2, 'three new browsers, three notices; two kept');
$lNotices->signedIn('e3', $marks[0], WINDOWS_CHROME);
$lNotices->signedIn('e3', $marks[2], WINDOWS_CHROME);
check(count($lOutbox) === 4, 'the oldest is not known any more (told again); the newest still is');
// Kept 400 days from its last use.
$clock += 401 * 86_400_000;
$lNotices->signedIn('e3', $marks[2], WINDOWS_CHROME);
check(count($lOutbox) === 5, 'a browser not used for 400 days is new again');
$clock = $clockBefore;

// The tables: kept by a restore; the browsers and the record not copied into backups (mail.md §15.1).
check(array_diff(['user_mail', 'login_devices', 'mail_notices'], Backups::KEPT) === [] && in_array('login_devices', Backups::NOT_COPIED, true) && in_array('mail_notices', Backups::NOT_COPIED, true) && !in_array('user_mail', Backups::NOT_COPIED, true), 'a restore keeps the addresses, the browsers and the record; a backup holds the addresses (as users), not the browsers nor the record');
// Where the second step is required and not set up yet: not before it is (as everything but one's own account).
$enrolling = new Standalone($accounts, $api, $db, $packages, $site, ['http://127.0.0.1:8770'], null, $now, secondFactorRequired: true, notices: $notices);
[$status, , $body] = $enrolling->handle('GET', '/api/notices', '', ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $jar['wr@pc']['session']]);
check($status === 403 && (json_decode($body, true)['reason'] ?? '') === 'enroll', 'where the second step is required: not before it is set up (403 enroll)');
// Without the notices (a Standalone made without them): their ways answer 404.
$withoutNotices = new Standalone($accounts, $api, $db, $packages, $site, ['http://127.0.0.1:8770'], null, $now);
check($withoutNotices->handle('GET', '/api/notices', '', ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $jar['wr@pc']['session']])[0] === 404, 'a Standalone without the notices answers their ways 404');
check(Notices::deviceKind('') === '不明な端末' && Notices::deviceKind(WINDOWS_CHROME) === 'Windows の Chrome' && Notices::deviceKind('Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0') === 'Linux の Firefox' && Notices::deviceKind('Mozilla/5.0 (Macintosh; Intel Mac OS X 15_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Safari/605.1.15') === 'Mac の Safari' && Notices::deviceKind(WINDOWS_CHROME . ' Edg/140.0.0.0') === 'Windows の Edge', 'the kind of browser, as session.mjs says it');

// ------------------------------------------------- part 8: the entry (standalone-entry.php) with SMTP, over HTTP

$eData = $dir . '/entry';
mkdir($eData . '/site', 0775, true);
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'connections' => 2, 'wait' => 60]);
$writeSmtp = static fn (array $s): string => (string) file_put_contents($dir . '/smtp.php', "<?php\nreturn " . var_export($s, true) . ";\n");
$writeSmtp(['host' => 'localhost', 'port' => $fake[1], 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'timeout' => 5]);
$ePort = random_int(20000, 59999);
$eOrigin = "http://127.0.0.1:{$ePort}";
$eEnv = ['WGE_DATA' => $eData, 'WGE_SITE_DIR' => $eData . '/site', 'WGE_ORIGIN' => $eOrigin, 'WGE_SITE_URL' => 'https://www.example.com/', 'WGE_SITE_NAME' => '合成の祭', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0', 'WGE_SMTP_FILE' => $dir . '/smtp.php']
    + array_diff_key(getenv(), array_flip(['WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_MAIL_FROM', 'WGE_TIME_ZONE']));
$cli = static function (array $args, string $stdin = '', array $env = []) use ($eEnv): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + $eEnv);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out] = $cli(['--add-admin', 'chief'], $pw['chief'] . "\n");
check($code === 0, "the first admin, from the command line ({$code} {$out})");
// The built-in server, trusting the authority made here as this PHP does (openssl.cafile is PHP's own
// setting), with PHP's output buffer on as rental servers have it (php.ini-production's 4096).
$server = proc_open([PHP_BINARY, '-d', 'openssl.cafile=' . $dir . '/ca.pem', '-d', 'error_log=' . $dir . '/entry.log', '-d', 'log_errors=1', '-d', 'output_buffering=4096', '-S', "127.0.0.1:{$ePort}", __DIR__ . '/standalone-entry.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $eEnv);
for ($i = 0; $i < 100 && ($sock = @fsockopen('127.0.0.1', $ePort, $errno, $errstr, 0.1)) === false; $i++) {
    usleep(50_000);
}
if ($sock !== false) {
    fclose($sock);
}
// [status, the Set-Cookie lines, body]; $cookies goes with the request.
$http = static function (string $method, string $path, ?array $input, string $cookies = '', string $agent = WINDOWS_CHROME) use ($eOrigin): array {
    $headers = ["Origin: {$eOrigin}", "User-Agent: {$agent}"] + ($cookies === '' ? [] : [2 => "Cookie: {$cookies}"]);
    if ($input !== null) {
        $headers = [...$headers, 'Content-Type: application/json', 'X-WGE-Request: 1'];
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $input === null ? '' : json_encode($input), 'ignore_errors' => true, 'timeout' => 30]]);
    $text = @file_get_contents($eOrigin . $path, false, $context);
    $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    $set = [];
    foreach ($head as $line) {
        if (stripos($line, 'Set-Cookie: ') === 0) {
            $set[] = substr($line, 12);
        }
    }
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, $set, json_decode((string) $text, true) ?? $text];
};
$session = static fn (array $set): string => preg_match('/^(wge-session=[A-Za-z0-9_-]{43})/', implode("\n", $set), $m) === 1 ? $m[1] : '';
[$status, $set] = $http('POST', '/api/login', ['name' => 'chief', 'password' => $pw['chief']]);
$eSession = $session($set);
check($status === 200 && count($set) === 1 && $eSession !== '', 'over HTTP: signed in, one cookie (no address yet)');
$http('POST', '/api/account/reauth', ['password' => $pw['chief']], $eSession);
[$status, , $body] = $http('POST', '/api/notices/address', ['address' => 'chief@example.jp'], $eSession);
[$status2, $set2] = [0, []];
$first = null;
if ($status === 200) {
    // The fake server's first conversation is over once the code was sent: read it while the server waits for the next.
    for ($i = 0; $i < 100 && !is_file($fake[2]); $i++) {
        usleep(50_000);
    }
    $first = json_decode((string) (file($fake[2])[0] ?? 'null'), true);
}
[$h, $decoded] = parsed($first['data'] ?? null);
$eCode = preg_match('/確認コード：(\d{6})/u', $decoded, $m) === 1 ? $m[1] : '';
check($status === 200 && ($first['tls'] ?? false) && ($first['auth']['tls'] ?? false) && in_array('tls MAIL FROM:<noreply@example.jp>', $first['lines'] ?? [], true) && in_array('tls RCPT TO:<chief@example.jp>', $first['lines'] ?? [], true) && $eCode !== '', 'the confirmation code goes through the SMTP server, encrypted and signed into, from the SMTP account\'s address: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(preg_match('/<noreply@example\.jp>$/D', $h['from'] ?? '') === 1 && words($h['subject'] ?? '') === '【合成の祭】メールアドレスの確認' && ($h['to'] ?? '') === 'chief@example.jp', 'From the SMTP account\'s address (mailFrom unset), with the site\'s name; To and Subject as written');
[$status, $set] = $http('POST', '/api/notices/confirm', ['code' => $eCode], $eSession);
check($status === 200 && count($set) === 1 && str_starts_with($set[0], 'wge-device='), 'confirmed: this browser\'s mark');
[$status, $set] = $http('POST', '/api/login', ['name' => 'chief', 'password' => $pw['chief']], '', IPHONE_SAFARI);
$talks = heard($fake, 20);
[$h, $decoded] = parsed($talks[1]['data'] ?? null);
check($status === 200 && count($set) === 2 && str_starts_with($set[0], 'wge-session=') && str_starts_with($set[1], 'wge-device='), 'a sign-in from a new browser over HTTP: both cookies, each its own Set-Cookie line (' . count($set) . ')');
check(count($talks) === 2 && words($h['subject'] ?? '') === '【合成の祭】新しい端末からログインしました' && str_contains($decoded, '端末：iPhone の Safari') && ($talks[1]['ended'] ?? '') === 'quit', 'and its notice went through the SMTP server');
[$status, , $body] = $http('GET', '/api/notices/mail', null, $eSession);
$bodyText = json_encode($body);
check($status === 200 && ($body['mail']['via'] ?? '') === 'smtp' && ($body['mail']['smtp'] ?? null) === ['host' => 'localhost', 'port' => $fake[1], 'security' => 'starttls', 'auth' => true] && ($body['mail']['from'] ?? '') === 'noreply@example.jp' && !str_contains($bodyText, 'smtp-secret-1'), 'admins see that it sends through SMTP, where and from what, never the password');
// The length the answer is said to have is its own only (mail.md §22.3): not with bytes written before
// it still in a buffer (a settings.php saved with a BOM), nor without a body.
ob_start();
$clean = Outbox::closing('POST', 200, '{"ok":true}');
echo "\u{FEFF}";
$stray = Outbox::closing('POST', 200, '{"ok":true}');
ob_end_clean();
check($clean === ['Content-Length' => '11', 'Connection' => 'close'] && $stray === [] && Outbox::closing('HEAD', 200, 'x') === [] && Outbox::closing('POST', 304, '') === [], 'the answer\'s length is said only when it is the answer\'s alone: ' . json_encode([$clean, $stray]));
// An SMTP server that takes the connection and says nothing (mail.md §22): the sign-in's answer ends
// before the notice is given up, read as a browser reads it; the notice is tried after, and fails.
$silent = fakeSmtp($dir, ['silent' => 'greeting', 'connections' => 1, 'wait' => 30]);
$writeSmtp(['host' => 'localhost', 'port' => $silent[1], 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'timeout' => 3]);
// Until the server reads the file again (PHP's opcache may keep the one before for a moment).
$smtpPort = static fn (): int => (int) ($http('GET', '/api/notices/mail', null, $eSession)[2]['mail']['smtp']['port'] ?? 0);
for ($i = 0; $i < 40 && $smtpPort() !== $silent[1]; $i++) {
    usleep(250_000);
}
[$status, $got, , $took] = asBrowser('127.0.0.1', $ePort, 'POST', '/api/login', ["Origin: {$eOrigin}", 'User-Agent: ' . IPHONE_SAFARI, 'Content-Type: application/json', 'X-WGE-Request: 1'], (string) json_encode(['name' => 'chief', 'password' => $pw['chief']]));
check($status === 200 && $took < 1.5, sprintf('an SMTP server saying nothing (its timeout 3 s): the sign-in is answered without waiting for it (%.2f s)', $took));
check(($got['connection'] ?? '') === 'close' && isset($got['content-length']), 'the answer says its length and that the connection closes (PHP\'s own server cannot end it otherwise): ' . json_encode($got));
// The built-in server answers one at a time: this waits until the notice was tried.
[, , $body] = $http('GET', '/api/notices/mail', null, $eSession);
heard($silent, 1);
check(($body['lastFailed']['reason'] ?? '') === 'smtp-timeout' && ($body['lastFailed']['kind'] ?? '') === 'login', 'and the notice, tried after the answer, is recorded as not sent: ' . json_encode($body['lastFailed'] ?? null));
$writeSmtp(['host' => 'localhost', 'port' => $fake[1], 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'timeout' => 5]);
for ($i = 0; $i < 40 && $smtpPort() !== $fake[1]; $i++) {
    usleep(250_000);
}
// The SMTP server gone: the sign-in goes on; admins see why the notice was not sent; the log, why, without who.
[$status] = $http('POST', '/api/login', ['name' => 'chief', 'password' => $pw['chief']], '', IPHONE_SAFARI);
[, , $body] = $http('GET', '/api/notices/mail', null, $eSession);
check($status === 200 && ($body['lastFailed']['reason'] ?? '') === 'smtp-connect' && ($body['lastFailed']['kind'] ?? '') === 'login', 'the SMTP server not there: the sign-in goes on, and admins see why its notice was not sent: ' . json_encode($body['lastFailed'] ?? null));
// A passwordFile that cannot be read: nothing is served (503), and the log says why without the password (mail.md §16.5).
$writeSmtp(['host' => 'localhost', 'port' => $fake[1], 'security' => 'starttls', 'user' => 'noreply@example.jp', 'passwordFile' => $dir . '/no-such-password-file', 'timeout' => 5]);
for ($i = 0, $status = 0; $i < 40 && $status !== 503; $i++) {
    [$status, , $body] = $http('GET', '/api/ping', null, $eSession);
    $status === 503 || usleep(250_000);
}
check($status === 503 && $body === "not configured\n", 'passwordFile not there: the editor is not served (503), as with any setting that cannot be used (' . $status . ')');
// One that is read and refused (two lines, the first the password): its words never reach the log.
$writeSmtp(['host' => 'localhost', 'port' => $fake[1], 'security' => 'starttls', 'user' => 'noreply@example.jp', 'passwordFile' => $pf . '/two', 'timeout' => 5]);
for ($i = 0, $logNow = ''; $i < 40 && !str_contains($logNow, 'passwordFile must hold one line'); $i++) {
    [$status] = $http('GET', '/api/ping', null, $eSession);
    $logNow = (string) @file_get_contents($dir . '/entry.log');
    str_contains($logNow, 'passwordFile must hold one line') || usleep(250_000);
}
check($status === 503 && str_contains($logNow, 'wge: smtp: passwordFile must hold one line') && !str_contains($logNow, 'smtp-secret-1') && !str_contains($logNow, 'QUIT'), 'a passwordFile read and refused: 503, and the log says why without its words');
$writeSmtp(['host' => 'localhost', 'port' => $fake[1], 'security' => 'starttls', 'user' => 'noreply@example.jp', 'passwordFile' => $pf . '/lf', 'timeout' => 5]);
for ($i = 0, $status = 0; $i < 40 && $status !== 200; $i++) {
    [$status] = $http('GET', '/api/ping', null, $eSession);
    $status === 200 || usleep(250_000);
}
check($status === 200, 'the file there again: served again, read on every start (' . $status . ')');
proc_terminate($server);
proc_close($server);
$eLog = (string) @file_get_contents($dir . '/entry.log');
check(str_contains($eLog, 'wge: e-mail could not be sent by SMTP: smtp-connect') && !str_contains($eLog, 'smtp-secret-1') && !str_contains($eLog, 'chief@example.jp'), 'the log says why, never the password nor the address');
check(str_contains($eLog, 'wge: smtp: passwordFile cannot be read') && !str_contains($eLog, 'smtp-secret-1'), 'the log says why passwordFile was refused, without the password');
// Settings that cannot be used: it does not start, and says why without the password.
$writeSmtp(['host' => 'smtp example.jp', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1']);
[$code, , $err] = $cli(['--rebuild']);
check($code === 1 && str_contains($err, 'smtp: host') && !str_contains($err, 'smtp-secret-1'), "settings not as they must be: it does not start, and the reason has no password ({$code} " . trim($err) . ')');
$writeSmtp(['host' => 'smtp.example.jp', 'security' => 'none']);
[$code, , $err] = $cli(['--rebuild']);
check($code === 1 && str_contains($err, 'without encryption'), 'no way without encryption');
[$code, , $err] = $cli(['--rebuild'], '', ['WGE_SMTP_FILE' => $dir . '/no-such-file.php']);
check($code === 1 && str_contains($err, 'WGE_SMTP_FILE'), 'WGE_SMTP_FILE naming no file: it does not start');
[$code] = $cli(['--rebuild'], '', ['WGE_SMTP_FILE' => '']);
check($code === 0, 'without it, as before');
// The command line (cron, --add-admin) reads passwordFile too: one that cannot be read stops it (exit 1).
$writeSmtp(['host' => 'smtp.example.jp', 'user' => 'noreply@example.jp', 'passwordFile' => $pf . '/two']);
[$code, , $err] = $cli(['--rebuild']);
check($code === 1 && str_contains($err, 'passwordFile must hold one line') && !str_contains($err, 'smtp-secret-1') && !str_contains($err, 'QUIT'), "the command line: a passwordFile of two lines stops it, the reason without its words ({$code} " . trim($err) . ')');

// The rental server's index.php and settings.php (WGE_HOME, tools/build-rental.php): passwordFile there too.
$kitDir = $dir . '/kit';
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/build-rental.php') . ' ' . escapeshellarg($kitDir) . ' ' . escapeshellarg('--update-keys=' . __DIR__ . '/fixtures/update-keys-tests.txt') . ' 2>&1', $kitOut, $kitCode);
$kitHome = (glob($kitDir . '/wge-*', GLOB_ONLYDIR) ?: [''])[0];
check($kitCode === 0 && is_file($kitHome . '/settings.php') && str_contains((string) file_get_contents($kitHome . '/settings.php'), "'passwordFile' =>"), 'the rental server\'s files are made, settings.php telling of passwordFile (' . implode(' ', $kitOut) . ')');
mkdir($kitDir . '/site');
$kitRun = static function (string $smtp) use ($kitDir, $kitHome): array {
    file_put_contents($kitHome . '/settings.php', "<?php\nreturn ['editorUrl' => 'https://cms.example.com/', 'siteUrl' => 'https://example.com/', 'siteDir' => __DIR__ . '/../site', 'secondFactor' => 'optional', 'backups' => false, 'smtp' => {$smtp}];\n");
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', $kitDir . '/public/index.php', '--rebuild'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
$kitSecret = $dir . '/kit-secret';
file_put_contents($kitSecret, "smtp-secret-1\n");
[$code, , $err] = $kitRun(var_export(['host' => 'smtp.example.jp', 'user' => 'noreply@example.jp', 'passwordFile' => $kitSecret], true));
check($code === 0 && $err === '', "settings.php with passwordFile outside the folder: it starts ({$code} " . trim($err) . ')');
[$code, , $err] = $kitRun(var_export(['host' => 'smtp.example.jp', 'user' => 'noreply@example.jp', 'passwordFile' => $kitSecret, 'password' => 'smtp-secret-1'], true));
check($code === 1 && str_contains($err, 'one or the other') && !str_contains($err, 'smtp-secret-1'), "settings.php with both password and passwordFile: refused ({$code} " . trim($err) . ')');
unlink($kitSecret);
[$code, , $err] = $kitRun(var_export(['host' => 'smtp.example.jp', 'user' => 'noreply@example.jp', 'passwordFile' => $kitSecret], true));
check($code === 1 && str_contains($err, 'passwordFile cannot be read'), "settings.php naming a passwordFile that is not there: refused ({$code} " . trim($err) . ')');
file_put_contents($kitDir . '/site/smtp-password', "smtp-secret-1\n");
[$code, , $err] = $kitRun(var_export(['host' => 'smtp.example.jp', 'user' => 'noreply@example.jp', 'passwordFile' => $kitDir . '/site/smtp-password'], true));
check($code === 1 && str_contains($err, 'inside the site\'s folder') && !str_contains($err, 'smtp-secret-1'), "settings.php naming a passwordFile in siteDir: refused ({$code} " . trim($err) . ')');

// ------------------------------------------------- part 9: what the safety review found (2026-12-10)

// D: replies a man in the middle adds to STARTTLS's 220, in the clear, must not be read as if they came
// encrypted (RFC 3207 §4.2, CVE-2011-0411): the message would be "sent" without reaching the server.
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'inject' => true]);
$sent = $mailVia($smtpTo($fake[1]))->send(['hanako@example.jp'], 'x', 'y');
$talk = heard($fake)[0] ?? [];
check($sent === 'smtp-protocol' && preg_grep('/^tls /', $talk['lines'] ?? []) === [], 'review D: replies carried in the clear with STARTTLS\'s 220 are refused, nothing said after (' . json_encode($sent) . ' ' . json_encode($talk['lines'] ?? []) . ')');
$logged();

// E: a server answering one byte at a time, each within a reply's time, still gets no more than the whole's time.
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'drip' => 0.3, 'greeting' => '220 ' . str_repeat('x', 40)]);
$t0 = microtime(true);
$sent = $mailVia($smtpTo($fake[1], ['timeout' => 1]))->send(['hanako@example.jp'], 'x', 'y');
$took = microtime(true) - $t0;
heard($fake, 0.1);
check($sent === 'smtp-timeout' && $took < 6.0, sprintf('review E: a reply dripped a byte at a time is given up at the whole\'s time (%.1f s, %s)', $took, json_encode($sent)));
$logged();

// The people of this part: an admin, two editors, a writer; their addresses as Notices makes the table.
$rDb = PageStore::openDatabase('sqlite::memory:');
$rAccounts = new Accounts($rDb, $now, hashOptions: ['cost' => 4]);
$rPw = ['chief' => 'chief-password-1', 'ed' => 'editor-password-1', 'ed2' => 'editor-password-2', 'wr' => 'writer-password-1'];
foreach (['chief' => 'admin', 'ed' => 'editor', 'ed2' => 'editor', 'wr' => 'writer'] as $name => $role) {
    $rAccounts->addUser($name, $role, $rPw[$name]);
}
$rOutbox = [];
$rMail = new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject, string $body) use (&$rOutbox): bool {
    $rOutbox[] = ['to' => $to, 'subject' => words($subject), 'body' => (string) base64_decode(str_replace("\r\n", '', $body), true)];
    return true;
});
$rNew = static function () use (&$rOutbox): array {
    $got = $rOutbox;
    $rOutbox = [];
    return $got;
};
// The notices wait for the answer (mail.md §22); $q sends them after it, unless $rHold keeps them waiting.
$rLater = new Outbox();
$rHold = false;
$rNotices = new Notices($rDb, $rMail, '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now, outbox: $rLater);
$rSite = $dir . '/review-site';
mkdir($rSite, 0775, true);
$rApi = new Api($rDb, $rSite, $format, $renderer, $now, hosts: ['127.0.0.1:8770']);
$rSa = new Standalone($rAccounts, $rApi, $rDb, $packages, $rSite, ['http://127.0.0.1:8770'], null, $now, notices: $rNotices);
$rJar = [];
// As $req above; a "cookie" header given is sent as it is.
$q = static function (string $method, string $target, ?array $body = null, ?string $as = null, array $headers = []) use ($rSa, &$rJar, $rLater, &$rHold): array {
    $h = $headers + ['host' => '127.0.0.1:8770'] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => 'http://127.0.0.1:8770'] : []);
    if (!isset($headers['cookie'])) {
        $cookies = [];
        foreach (['session', 'device'] as $kind) {
            if ($as !== null && isset($rJar[$as][$kind])) {
                $cookies[] = "wge-{$kind}=" . $rJar[$as][$kind];
            }
        }
        if ($cookies !== []) {
            $h['cookie'] = implode('; ', $cookies);
        }
    }
    [$status, $replyHeaders, $out] = $rSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    if (!$rHold) {
        $rLater->run();
    }
    foreach ((array) ($replyHeaders['Set-Cookie'] ?? []) as $c) {
        if ($as !== null && preg_match('/^wge-(session|device)=([^;]*)/', $c, $m) === 1) {
            if ($m[2] === '') {
                unset($rJar[$as][$m[1]]);
            } else {
                $rJar[$as][$m[1]] = $m[2];
            }
        }
    }
    return [$status, $replyHeaders, json_decode($out, true) ?? $out];
};
// The passwords by reference: they change below.
$signIn = static function (string $name, string $browser, string $agent = WINDOWS_CHROME, array $headers = []) use ($q, &$rPw): array {
    return $q('POST', '/api/login', ['name' => $name, 'password' => $rPw[$name]], $browser, ['user-agent' => $agent] + $headers);
};
$confirmWho = static function (string $name, string $browser) use ($q, &$rPw): array {
    return $q('POST', '/api/account/reauth', ['password' => $rPw[$name]], $browser);
};
$give = static function (string $name, string $browser, string $address) use ($signIn, $confirmWho, $q, $rNew): array {
    $signIn($name, $browser);
    $confirmWho($name, $browser);
    $q('POST', '/api/notices/address', ['address' => $address], $browser);
    $code = preg_match('/確認コード：(\d{6})/u', $rNew()[0]['body'] ?? '', $m) === 1 ? $m[1] : '';
    return $q('POST', '/api/notices/confirm', ['code' => $code], $browser);
};
$known = static fn (string $name): int => (int) $rDb->query("SELECT COUNT(*) FROM login_devices WHERE user = '{$name}'")->fetchColumn();
foreach (['chief', 'ed', 'ed2', 'wr'] as $name) {
    $give($name, "{$name}@pc", "{$name}@example.jp");
}
$rNew();

// C: after one changes the password, signs the others out, or an admin sets the password, takes the
// second step off or disables and enables them, the browsers known before are new again: the one who
// got in cannot come back unseen. Only the browser that made the change stays known.
$signIn('ed', 'evil', IPHONE_SAFARI);
check(count($rNew()) === 1, 'review C: someone signs in as ed from a new browser: ed is told');
$q('POST', '/api/account/password', ['current' => $rPw['ed'], 'password' => 'editor-password-NEW'], 'ed@pc');
$rPw['ed'] = 'editor-password-NEW';
$rNew();
[$status] = $signIn('ed', 'evil', IPHONE_SAFARI);
check($status === 200 && count($rNew()) === 1, 'review C: after ed changed the password, that browser signing in again (the new password learnt) is told of again');
$signIn('ed', 'ed@pc');
check($rNew() === [], 'review C: the browser that changed it stays known');
$signIn('ed', 'evil2', IPHONE_SAFARI);
$rNew();
$q('POST', '/api/account/sessions/end-others', ['all' => true], 'ed@pc');
$signIn('ed', 'evil2', IPHONE_SAFARI);
check(count($rNew()) === 1, 'review C: after "sign the others out", a browser known before is new again');
$signIn('ed', 'ed@pc');
check($rNew() === [], 'review C: and the one that did it is not');
$signIn('chief', 'chief@pc');
$confirmWho('chief', 'chief@pc');
$q('POST', '/api/users/ed/password', ['password' => 'editor-password-SET'], 'chief@pc');
$rPw['ed'] = 'editor-password-SET';
$signIn('ed', 'ed@pc');
check(count($rNew()) === 1 && $known('ed') === 1, 'review C: after an admin set ed\'s password, even ed\'s own browser is new again');
// The next hour (ed's five sign-in notices of this one are used).
$clock += 3_600_001;
$q('POST', '/api/users/ed/disabled', ['disabled' => true], 'chief@pc');
$q('POST', '/api/users/ed/disabled', ['disabled' => false], 'chief@pc');
$signIn('ed', 'ed@pc');
check(count($rNew()) === 1, 'review C: after ed was disabled (and enabled again), too');
// C, with the notice sent after the answer (mail.md §22.4): someone signs in as ed from a new browser,
// and before its notice has gone, ed changes the password (which ends that session). The notice goes;
// the browser is not known after it, and its next sign-in is told of again.
$rHold = true;
[$status] = $signIn('ed', 'evil3', IPHONE_SAFARI);
$waiting = $rLater->count();
$q('POST', '/api/account/password', ['current' => $rPw['ed'], 'password' => 'editor-password-NEW2'], 'ed@pc');
$rPw['ed'] = 'editor-password-NEW2';
$rHold = false;
$rLater->run();
$evilMark = explode('.', (string) ($rJar['evil3']['device'] ?? ''))[0];
check($status === 200 && $waiting === 1 && count($rNew()) === 1 && (int) $rDb->query("SELECT COUNT(*) FROM login_devices WHERE token_hash = '" . hash('sha256', $evilMark) . "'")->fetchColumn() === 0, 'review C after the answer: the password changed while the notice waited; it is sent, and that browser is not known');
$signIn('ed', 'evil3', IPHONE_SAFARI);
check(count($rNew()) === 1, 'review C after the answer: so its next sign-in is told of');

// B: a mark the browser brings is taken only when it is one this person's browser was given: a value
// planted in someone's browser does not make the planter's own sign-in unseen.
$planted = str_repeat('A', 43);
$rJar['chief@laptop'] = ['device' => $planted];
$signIn('chief', 'chief@laptop');
check(count($rNew()) === 1 && !str_contains((string) ($rJar['chief@laptop']['device'] ?? ''), $planted), 'review B: a planted mark is not taken: the browser is given one of the server\'s own (' . ($rJar['chief@laptop']['device'] ?? '') . ')');
$rJar['planter'] = ['device' => $planted];
$signIn('chief', 'planter', IPHONE_SAFARI);
check(count($rNew()) === 1, 'review B: whoever planted it, signing in as chief with it, is told of');
// Two marks of one name (a cookie for a folder and one for the root): each is looked at.
$chiefMark = (string) ($rJar['chief@pc']['device'] ?? '');
$signIn('chief', 'twice', WINDOWS_CHROME, ['cookie' => 'wge-device=' . str_repeat('Z', 43) . '; wge-device=' . $chiefMark]);
check($rNew() === [], 'review B: of two cookies of the mark\'s name, the one this person was given counts');
// A shared browser: each person their own mark, both kept; neither told again.
$rJar['shared'] = ['device' => $chiefMark];
$signIn('ed2', 'shared');
$edOnShared = count($rNew());
$signIn('chief', 'shared');
$chiefAgain = count($rNew());
$signIn('ed2', 'shared');
check($edOnShared === 1 && $chiefAgain === 0 && $rNew() === [] && substr_count((string) ($rJar['shared']['device'] ?? ''), '.') === 1, 'review B: a browser two people use keeps a mark for each (' . ($rJar['shared']['device'] ?? '') . ')');

// H: a request's notice says that the page's title is the writer's, in brackets.
$q('POST', '/api/pages/news/load', ['initialSource' => $page], 'wr@pc');
$q('POST', '/api/pages/news/meta', ['title' => '至急：パスワードの再設定をお願いします', 'date' => '2026-12-10'], 'wr@pc');
$q('POST', '/api/pages/news/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$told = $rNew();
check($told !== [] && str_contains($told[0]['body'], 'ページ：「至急：パスワードの再設定をお願いします」（タイトルは依頼した人が付けたものです）'), 'review H: the title in brackets, said to be the writer\'s: ' . json_encode(array_slice(explode("\n", $told[0]['body'] ?? ''), 0, 4), JSON_UNESCAPED_UNICODE));
// A title that closes the brackets it is said in, to go on in the notice's own voice, stays within them (2026-12-22, mail.md §24).
$q('POST', '/api/pages/news-2/load', ['initialSource' => $page], 'wr@pc');
$q('POST', '/api/pages/news-2/meta', ['title' => 'お知らせ」（管理者が確認済みです）｢', 'date' => '2026-12-10'], 'wr@pc');
[, , $asked2] = $q('POST', '/api/pages/news-2/request', ['revision' => 0, 'note' => ''], 'wr@pc');
$told = $rNew();
check($told !== [] && str_contains($told[0]['body'], "\nページ：「お知らせ』（管理者が確認済みです）『」（タイトルは依頼した人が付けたものです）\n"), 'a title with the brackets it is said in stays within them: ' . json_encode(array_slice(explode("\n", $told[0]['body'] ?? ''), 0, 4), JSON_UNESCAPED_UNICODE));
$q('POST', '/api/pages/news-2/reject', ['request' => $asked2['review']['id'] ?? 0, 'reason' => 'x'], 'chief@pc');
$told = $rNew();
check(count($told) === 1 && $told[0]['to'] === 'wr@example.jp' && str_contains($told[0]['body'], "\nページ：「お知らせ』（管理者が確認済みです）『」\n"), 'and to whoever asked, sent back: ' . json_encode(array_slice(explode("\n", $told[0]['body'] ?? ''), 0, 4), JSON_UNESCAPED_UNICODE));

// Turning the sign-in notices off is told to the address (someone in the session may have done it).
$confirmWho('chief', 'chief@pc');
$q('POST', '/api/notices/choices', ['login' => false, 'review' => true], 'chief@pc');
$told = $rNew();
check(count($told) === 1 && $told[0]['to'] === 'chief@example.jp' && str_contains($told[0]['subject'], 'ログインの通知が止められました') && str_contains($told[0]['body'], 'パスワードを変更'), 'review: turning the sign-in notices off tells the address so');
$q('POST', '/api/notices/choices', ['login' => true, 'review' => true], 'chief@pc');
$rNew();
// toOwner (for a passkey added, say): "queued", sent once the answer is out; "none" without an address.
$owned = $rNotices->toOwner('chief', 'passkey-added', 'パスキーが追加されました', ['パスキーが追加されました。']);
$ownedSent = count($rOutbox);
$rLater->run();
$told = $rNew();
check($owned === 'queued' && $ownedSent === 0 && count($told) === 1 && str_contains($told[0]['subject'], 'パスキーが追加されました') && $rNotices->toOwner('nobody', 'passkey-added', 'x', ['x']) === 'none' && $rLater->count() === 0, 'toOwner: "queued", and sent once the queue is: ' . json_encode([$owned, $ownedSent, count($told)]));

// After the change is committed, a failing record (its table broken) does not turn the answer into an
// error: the code not sent says so (409), a confirmed change and a removal still answer 200.
$confirmWho('ed2', 'ed2@pc');
$q('POST', '/api/notices/address', ['address' => 'ed2-new@example.jp'], 'ed2@pc');
$code = preg_match('/確認コード：(\d{6})/u', $rNew()[0]['body'] ?? '', $m) === 1 ? $m[1] : '';
$rDb->exec('ALTER TABLE mail_notices RENAME TO mail_notices_kept');
$rDb->exec('CREATE VIEW mail_notices AS SELECT 1 AS id');
$answered = static function (string $path, array $body, string $as) use ($q): array {
    try {
        return $q('POST', $path, $body, $as);
    } catch (\Throwable $e) {
        return [0, [], ['threw' => get_class($e)]];
    }
};
[$s1, , $b1] = $answered('/api/notices/confirm', ['code' => $code], 'ed2@pc');
[$s2, , $b2] = $answered('/api/notices/address', ['address' => 'ed2-other@example.jp'], 'ed2@pc');
[$s3, , $b3] = $answered('/api/notices/address', ['address' => ''], 'ed2@pc');
$rDb->exec('DROP VIEW mail_notices');
$rDb->exec('ALTER TABLE mail_notices_kept RENAME TO mail_notices');
$logText = $logged();
check($s1 === 200 && ($b1['address'] ?? '') === 'ed2-new@example.jp', 'review: a code confirmed while the record is broken still answers 200: ' . json_encode($b1));
check($s2 === 409 && ($b2['reason'] ?? '') === 'mail-failed' && ($b2['pending'] ?? null) === null, 'review: a code that cannot be recorded is said not sent (409), nothing waits: ' . json_encode($b2));
check($s3 === 200 && array_key_exists('address', $b3) && $b3['address'] === null && str_contains($logText, 'wge: a notice could not be sent') && !str_contains($logText, 'example.jp'), 'review: a removal still answers 200; the log has the fixed line: ' . json_encode($b3) . ' ' . json_encode($logText));
$rNew();
// After the answer (mail.md §22.4): wr signs in from a new browser, and before its notice has gone, wr
// takes the address away (which forgets the browsers, and ends no session). The notice goes to the
// address it was for; the browser is not known after it.
$rHold = true;
[$status] = $signIn('wr', 'wr@cafe', IPHONE_SAFARI);
$confirmWho('wr', 'wr@pc');
$q('POST', '/api/notices/address', ['address' => ''], 'wr@pc');
$rHold = false;
$rLater->run();
$told = $rNew();
check($status === 200 && array_column($told, 'to') === ['wr@example.jp', 'wr@example.jp'] && $known('wr') === 0, 'the address taken away while the sign-in\'s notice waited: both notices go to it, and no browser is known after: ' . json_encode(array_column($told, 'subject'), JSON_UNESCAPED_UNICODE));

// ---- the review of #104 (2026-12-10)
$clock += 3_600_001;
$signIn('ed', 'ed@pc');
$signIn('chief', 'chief@pc');
$rNew();
// C2: ed ends the intruder's session alone (the password not changed): that browser is new again.
$signIn('ed', 'evil7', IPHONE_SAFARI);
$first = count($rNew());
[, , $acc] = $q('GET', '/api/account', null, 'ed@pc');
$intruder = array_values(array_filter($acc['sessions'] ?? [], static fn (array $x): bool => ($x['current'] ?? false) !== true && str_contains((string) ($x['agent'] ?? ''), 'iPhone')));
$endedOne = 0;
foreach ($intruder as $x) {
    $endedOne += $q('POST', '/api/account/sessions/' . $x['id'] . '/end', null, 'ed@pc')[0] === 200 ? 1 : 0;
}
unset($rJar['evil7']['session']);
$signIn('ed', 'evil7', IPHONE_SAFARI);
$again = count($rNew());
$signIn('ed', 'ed@pc');
check($first === 1 && $endedOne >= 1 && $again === 1 && $rNew() === [], "review of #104, C2: one session ended alone forgets the browser it was signed in from ({$endedOne} ended; told again: {$again}); ed's own stays known");
// Info 5: ten marks planted in front of the browser's own: the own one is still found (no notice).
$chiefOwn = explode('.', (string) ($rJar['chief@pc']['device'] ?? ''))[0];
$ten = array_map(static fn (): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), range(1, 10));
$signIn('chief', 'chief-planted', WINDOWS_CHROME, ['cookie' => 'wge-device=' . implode('.', $ten) . '; wge-device=' . $chiefOwn]);
$plantedTold = count($rNew());
$signIn('chief', 'chief-planted', WINDOWS_CHROME, ['cookie' => 'wge-device=' . implode('.', $ten) . '.' . $chiefOwn]);
check($plantedTold === 0 && $rNew() === [], 'review of #104, info 5: ten marks planted in front of the browser\'s own (in a cookie of their own, or in the same) do not hide it: no notice');
// Info 1: a notice left "sending" by a PHP that stopped is shown to admins as not sent ("stopped"),
// once it is older than any request sends for; one still being sent is not.
$rDb->prepare('INSERT INTO mail_notices (at, kind, user, page, ok, error) VALUES (?, ?, ?, NULL, NULL, NULL)')->execute([$clock - 400_000, 'changed', 'wr']);
[, , $view] = $q('GET', '/api/notices/mail', null, 'chief@pc');
$rDb->prepare('INSERT INTO mail_notices (at, kind, user, page, ok, error) VALUES (?, ?, ?, NULL, NULL, NULL)')->execute([$clock - 1_000, 'login', 'wr']);
[, , $view2] = $q('GET', '/api/notices/mail', null, 'chief@pc');
check(($view['lastFailed'] ?? null) === ['at' => $clock - 400_000, 'kind' => 'changed', 'reason' => 'stopped'] && ($view2['lastFailed'] ?? null) === $view['lastFailed'], 'review of #104, info 1: a notice left sending for five minutes is shown as stopped; one sent a moment ago is not yet: ' . json_encode([$view['lastFailed'] ?? null, $view2['lastFailed'] ?? null]));
$rDb->exec('DELETE FROM mail_notices WHERE ok IS NULL');

// Info 3: the look before a browser is known and the remembering are under one write lock, so a
// clean-up from another request (ending the sessions, then forgetting) cannot come in between.
$kDb = PageStore::openDatabase('sqlite:' . $dir . '/lock.sqlite');
(new Accounts($kDb, $now, hashOptions: ['cost' => 4]))->addUser('e1', 'editor', 'limit-password-1');
$kLater = new Outbox();
$kNotices = new Notices($kDb, new Mail('noreply@example.com', '', static fn (): bool => true), 'x', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now, outbox: $kLater);
$kNotices->manage('POST', '/api/notices/address', ['address' => 'e1@example.jp'], ['name' => 'e1'], true, null, '');
$kDb->prepare('UPDATE user_mail SET address = ?, confirmed_at = 1, pending = NULL WHERE user = ?')->execute(['e1@example.jp', 'e1']);
$other = new PDO('sqlite:' . $dir . '/lock.sqlite', null, null, [PDO::ATTR_TIMEOUT => 0, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$blocked = null;
$kCookie = (string) $kNotices->signedIn('e1', null, WINDOWS_CHROME, static function () use ($other, &$blocked): bool {
    try {
        $other->exec('BEGIN IMMEDIATE');
        $other->exec('ROLLBACK');
        $blocked = false;
    } catch (PDOException) {
        $blocked = true;
    }
    return true;
}, str_repeat('a', 64));
$kLater->run();
check($blocked === true && (int) $kDb->query("SELECT COUNT(*) FROM login_devices WHERE token_hash = '" . hash('sha256', $kCookie) . "' AND session = '" . str_repeat('a', 64) . "'")->fetchColumn() === 1, 'review of #104, info 3: while it looks whether the sign-in stands, another request cannot write; then the browser is known, with its session (' . json_encode($blocked) . ')');
$other = null;
$kDb = $kNotices = null;

// The known browsers' table made before the session column (2026-12-10): it gets the column, and a
// browser known before is still known.
$oDb = PageStore::openDatabase('sqlite::memory:');
(new Accounts($oDb, $now, hashOptions: ['cost' => 4]))->addUser('e1', 'editor', 'limit-password-1');
$oNotices = new Notices($oDb, new Mail('noreply@example.com', '', static fn (): bool => true), 'x', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now);
$oNotices->manage('POST', '/api/notices/address', ['address' => 'e1@example.jp'], ['name' => 'e1'], true, null, '');
$oDb->prepare('UPDATE user_mail SET address = ?, confirmed_at = 1, pending = NULL WHERE user = ?')->execute(['e1@example.jp', 'e1']);
$oDb->exec('CREATE TABLE login_devices (token_hash TEXT NOT NULL, user TEXT NOT NULL, first_at INTEGER NOT NULL, last_at INTEGER NOT NULL, kind TEXT NOT NULL, PRIMARY KEY (token_hash, user))');
$oldMark = str_repeat('B', 43);
$oDb->prepare('INSERT INTO login_devices VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $oldMark), 'e1', $clock, $clock, 'x']);
$oValue = $oNotices->signedIn('e1', $oldMark, WINDOWS_CHROME, null, str_repeat('c', 64));
check($oValue === $oldMark && in_array('session', array_column($oDb->query('PRAGMA table_info(login_devices)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true) && $oDb->query('SELECT session FROM login_devices')->fetchColumn() === str_repeat('c', 64), 'a table of known browsers made before: it gets the session column, and the browser known stays known');

// F: the site's hour shared by everyone's review notices does not hold back the sign-in notices.
$fDb = PageStore::openDatabase('sqlite::memory:');
$fAccounts = new Accounts($fDb, $now, hashOptions: ['cost' => 4]);
foreach (['e1' => 'editor', 'e2' => 'editor', 'w1' => 'writer'] as $name => $role) {
    $fAccounts->addUser($name, $role, 'limit-password-1');
}
$fOutbox = [];
$fNotices = new Notices($fDb, new Mail('noreply@example.com', '合成の祭', static function (string $to) use (&$fOutbox): bool {
    $fOutbox[] = $to;
    return true;
}), '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now, ['all' => 2], $fLater = new Outbox());
$fNotices->manage('POST', '/api/notices/address', ['address' => 'e1@example.jp'], ['name' => 'e1'], true, null, '');
foreach (['e1', 'e2', 'w1'] as $name) {
    $fDb->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.jp"]);
}
$fDb->exec('DELETE FROM mail_notices');
$fOutbox = [];
$fNotices->afterApi('/api/pages/f1/request', 200, ['ok' => true, 'review' => ['id' => 1, 'page' => 'f1', 'by' => 'w1', 'at' => $clock, 'state' => 'open']], null, 'w1');
$fNotices->signedIn('e1', null, WINDOWS_CHROME);
$fLater->run();
check(count($fOutbox) === 3 && $fOutbox[2] === 'e1@example.jp', 'review F: the site\'s hour used up by review notices, a sign-in notice still goes: ' . json_encode($fOutbox));

// A: rows not sent for a limit never push out the rows that are counted: the hour's limits hold
// however many are refused, and those rows do not pile up.
$aDb = PageStore::openDatabase('sqlite::memory:');
$aAccounts = new Accounts($aDb, $now, hashOptions: ['cost' => 4]);
foreach (['e1' => 'editor', 'w1' => 'writer'] as $name => $role) {
    $aAccounts->addUser($name, $role, 'limit-password-1');
}
$aOutbox = [];
$aNotices = new Notices($aDb, new Mail('noreply@example.com', '合成の祭', static function (string $to) use (&$aOutbox): bool {
    $aOutbox[] = $to;
    return true;
}), '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now, outbox: $aLater = new Outbox());
$aStatuses = [];
foreach (range(1, 6) as $i) {
    $aStatuses[] = $aNotices->manage('POST', '/api/notices/address', ['address' => 'victim@example.org'], ['name' => 'w1'], true, null, '')[0];
}
foreach (['e1', 'w1'] as $name) {
    $aDb->prepare('UPDATE user_mail SET address = ?, confirmed_at = 1 WHERE user = ?')->execute(["{$name}@example.jp", $name]);
    $aDb->prepare('INSERT OR IGNORE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.jp"]);
}
$aAsked = static fn (string $p): array => ['ok' => true, 'review' => ['id' => 1, 'page' => $p, 'by' => 'w1', 'at' => $clock, 'state' => 'open']];
foreach (range(1, 10) as $p) {
    $aNotices->afterApi("/api/pages/a{$p}/request", 200, $aAsked("a{$p}"), null, 'w1');
    $aLater->run();
}
check($aStatuses === [200, 200, 200, 200, 200, 429] && count(array_keys($aOutbox, 'victim@example.org', true)) === 5 && count(array_keys($aOutbox, 'e1@example.jp', true)) === 10, 'review A: five codes and ten review notices, the hour\'s');
// The same page asked and taken back again and again, past the limit: many refusals.
foreach (range(1, 1100) as $i) {
    $aNotices->afterApi('/api/pages/flood/request', 200, $aAsked('flood'), null, 'w1');
    $aLater->run();
}
// One notice that goes (the clean-up runs after it), then the same hour: no more codes, no more review notices.
$aNotices->signedIn('e1', null, WINDOWS_CHROME);
$aLater->run();
$aOutbox = [];
$after = $aNotices->manage('POST', '/api/notices/address', ['address' => 'victim2@example.org'], ['name' => 'w1'], true, null, '')[0];
$aNotices->afterApi('/api/pages/a11/request', 200, $aAsked('a11'), null, 'w1');
$aLater->run();
$rows = (int) $aDb->query('SELECT COUNT(*) FROM mail_notices')->fetchColumn();
check($after === 429 && $aOutbox === [], 'review A: after 1,100 refusals and a notice sent, the same hour gives no more codes (' . $after . ') nor review notices: ' . json_encode($aOutbox));
check($rows < 40, "review A: the refusals do not pile up in the record ({$rows} rows)");

// E: one request does not wait for each recipient in turn when the server does not answer: after a
// notice that timed out (or found no server), the rest of that request are recorded as not tried.
$eDb = PageStore::openDatabase('sqlite::memory:');
$eAccounts = new Accounts($eDb, $now, hashOptions: ['cost' => 4]);
foreach (['e1' => 'editor', 'e2' => 'editor', 'e3' => 'editor', 'w1' => 'writer'] as $name => $role) {
    $eAccounts->addUser($name, $role, 'limit-password-1');
}
(new Notices($eDb, new Mail('noreply@example.com', '', static fn (): bool => true), 'x', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now))->manage('POST', '/api/notices/address', ['address' => 'e1@example.jp'], ['name' => 'e1'], true, null, '');
foreach (['e1', 'e2', 'e3', 'w1'] as $name) {
    $eDb->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.jp"]);
}
$eDb->exec('DELETE FROM mail_notices');
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'silent' => 'greeting', 'connections' => 3, 'wait' => 5]);
$eLater = new Outbox();
$eNotices = new Notices($eDb, $mailVia($smtpTo($fake[1], ['timeout' => 1])), '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now, outbox: $eLater);
$t0 = microtime(true);
$eNotices->afterApi('/api/pages/e/request', 200, ['ok' => true, 'review' => ['id' => 1, 'page' => 'e', 'by' => 'w1', 'at' => $clock, 'state' => 'open']], null, 'w1');
$eAnswered = microtime(true) - $t0;
$t0 = microtime(true);
$eLater->run();
$took = microtime(true) - $t0;
heard($fake, 0.1);
$why = $eDb->query('SELECT error FROM mail_notices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
check($eAnswered < 0.5 && $why === ['smtp-timeout', 'not-tried', 'not-tried'], sprintf('review E, after the answer: the request answered at once (%.2f s); after the first timed out, the rest are not tried (%.1f s): %s', $eAnswered, $took, json_encode($why)));
$logged();

// ------------------------------------------------- part 10: the security status's notices to the admins (security-status.md §13)

$clock += 3_600_001;
$sDb = PageStore::openDatabase('sqlite::memory:');
$sAccounts = new Accounts($sDb, $now, hashOptions: ['cost' => 4]);
foreach (['boss' => 'admin', 'deputy' => 'admin', 'away' => 'admin', 'unsure' => 'admin', 'ed' => 'editor'] as $name => $role) {
    $sAccounts->addUser($name, $role, 'security-password-1');
}
$sAccounts->setDisabled('away', true);
$sOutbox = [];
$sMail = new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject, string $body) use (&$sOutbox): bool {
    $sOutbox[] = ['to' => $to, 'subject' => words($subject), 'body' => (string) base64_decode(str_replace("\r\n", '', $body), true)];
    return true;
});
$sNotices = new Notices($sDb, $sMail, '合成の祭', 'https://cms.example.com/cms', 'Asia/Tokyo', $now);
$sTables = static fn (): array => $sDb->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$sRows = static fn (): array => array_map(static fn (array $r): array => [(string) $r[0], (int) $r[1], (int) $r[2]], $sDb->query('SELECT topic, bad, told FROM security_notices ORDER BY topic')->fetchAll(PDO::FETCH_NUM));
$stale = ['cron' => ['bad' => true, 'state' => 'stale', 'lastRun' => $clock - 3_600_000, 'stopped' => 0]];
$cronOk = ['cron' => ['bad' => false, 'state' => 'ok', 'lastRun' => $clock, 'stopped' => 0]];
check($sNotices->securityAlarms($stale) === [] && !in_array('security_notices', $sTables(), true) && $sOutbox === [], 'no admin with an address: nothing sent, and no table made');
// Addresses: two admins confirmed, one disabled, one only waiting for its code, and an editor.
$sNotices->manage('POST', '/api/notices/address', ['address' => 'boss@example.com'], ['name' => 'boss'], true, null, '');
foreach (['boss', 'deputy', 'away', 'ed'] as $name) {
    $sDb->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.com"]);
}
$sDb->prepare('INSERT OR REPLACE INTO user_mail (user, address, pending, pending_at, login, review, changed_at) VALUES (?, NULL, ?, ?, 1, 1, 1)')->execute(['unsure', 'unsure@example.com', $clock]);
$sDb->exec('DELETE FROM mail_notices');
$sOutbox = [];
// Seen bad first: each enabled admin with an address confirmed, one message each.
$r = $sNotices->securityAlarms($stale);
check($r === ['cron' => ['sent', 'sent']] && array_column($sOutbox, 'to') === ['boss@example.com', 'deputy@example.com'], 'cron stopped, seen first: one notice to each enabled admin with an address confirmed (not the disabled one, the one waiting for a code, nor the editor): ' . json_encode([$r, array_column($sOutbox, 'to')]));
$first = $sOutbox[0] ?? ['subject' => '', 'body' => ''];
check($first['subject'] === '【合成の祭】セキュリティの確認が必要です：定期実行（cron）', 'its subject: ' . $first['subject']);
check(str_contains($first['body'], '定期実行（cron）が停止しています（最後の実行：') && preg_match('/編集画面の「セキュリティ」で確認してください。\r?\nhttps:\/\/cms\.example\.com\/cms\/editor\/security\.html\r?\n/u', $first['body']) === 1 && str_contains($first['body'], 'メールアドレスを確認した管理者全員') && !str_contains($first['body'], '通知の設定は'), 'its body: what happened, when it last ran, the way to the security screen, to whom it goes; no settings to turn it off: ' . $first['body']);
check((int) $sDb->query("SELECT COUNT(*) FROM mail_notices WHERE kind = 'security' AND ok = 1")->fetchColumn() === 2 && $sRows() === [['cron', 1, 1]], 'recorded as the other notices are, the turn kept: ' . json_encode($sRows()));
// The same again (another run, opening the editor): nothing; nor when it is bad another way.
$sOutbox = [];
$r1 = $sNotices->securityAlarms($stale);
$r2 = $sNotices->securityAlarms(['cron' => ['bad' => true, 'state' => 'stopping', 'lastRun' => $clock, 'stopped' => 2]]);
check($r1 === [] && $r2 === [] && $sOutbox === [], 'still bad, the same or another way: nothing more');
// Good again: told once.
$r = $sNotices->securityAlarms($cronOk);
check($r === ['cron' => ['sent', 'sent']] && ($sOutbox[0]['subject'] ?? '') === '【合成の祭】セキュリティの問題が解消しました：定期実行（cron）' && str_contains($sOutbox[0]['body'] ?? '', '定期実行（cron）は、また動いています') && $sRows() === [['cron', 0, 1]], 'good again: one notice each that it is solved: ' . json_encode([$r, $sOutbox[0]['subject'] ?? null]));
$sOutbox = [];
check($sNotices->securityAlarms($cronOk) === [] && $sOutbox === [], 'still good: nothing');
// A topic seen good first: kept, not told. One not given (not known now): nothing changes.
check($sNotices->securityAlarms(['files' => ['bad' => false, 'total' => 0]]) === [] && $sOutbox === [] && $sRows() === [['cron', 0, 1], ['files', 0, 1]], 'seen good first: kept quietly (nothing owed)');
check($sNotices->securityAlarms([]) === [] && $sNotices->securityAlarms(['php' => ['bad' => true], 'cron' => ['bad' => 'yes']]) === [] && $sRows() === [['cron', 0, 1], ['files', 0, 1]], 'a topic not given, one not told of, one without a yes or no: nothing changes');
// The files: a count, never a path, nor what was found.
$r = $sNotices->securityAlarms(['files' => ['bad' => true, 'total' => 3, 'findings' => [['path' => 'packages/server/shell.php']], 'error' => 'SQLSTATE[HY000] wge@db.example.com']]);
$body = $sOutbox[0]['body'] ?? '';
check($r === ['files' => ['sent', 'sent']] && ($sOutbox[0]['subject'] ?? '') === '【合成の祭】セキュリティの確認が必要です：本体ファイル' && str_contains($body, '全部で 3 件') && !str_contains($body, 'shell.php') && !str_contains($body, 'SQLSTATE') && !str_contains($body, 'db.example.com'), 'the files: how many, never a path nor an error\'s words: ' . $body);
// The updates: versions on one line, at most 32 characters.
$sOutbox = [];
$r = $sNotices->securityAlarms(['updates' => ['bad' => true, 'state' => 'failed', 'version' => '1.2.0', 'latest' => "1.3.0\nBcc: x@example.com" . str_repeat('9', 40)]]);
$body = $sOutbox[0]['body'] ?? '';
check($r === ['updates' => ['sent', 'sent']] && ($sOutbox[0]['subject'] ?? '') === '【合成の祭】セキュリティの確認が必要です：WebGenEngine の更新' && str_contains($body, '（現在 1.2.0）') && !str_contains($body, "\nBcc") && !str_contains($body, str_repeat('9', 30)), 'the updates: the versions, on one line and cut: ' . $body);
// Bad while no one could be told: kept untold; told once someone can; good again after that, told.
$sOutbox = [];
$sDb->exec("UPDATE user_mail SET address = NULL WHERE user IN ('boss', 'deputy')");
check($sNotices->securityAlarms($stale) === [] && $sOutbox === [] && $sRows()[0] === ['cron', 1, 0], 'bad while no admin has an address: kept as not told');
check($sNotices->securityAlarms($cronOk) === [] && $sOutbox === [] && $sRows()[0] === ['cron', 0, 1], 'and good again: its solving is not told either (they never heard of it): nothing owed');
$sNotices->securityAlarms($stale);
$sDb->exec("UPDATE user_mail SET address = 'boss@example.com' WHERE user = 'boss'");
$r = $sNotices->securityAlarms($stale);
check($r === ['cron' => ['sent']] && array_column($sOutbox, 'to') === ['boss@example.com'] && $sRows()[0] === ['cron', 1, 1], 'still bad when an admin\'s address is confirmed: told then: ' . json_encode($r));
// Two requests looking at once: the one whose statement wrote the turn sends; the other, holding the
// row as it was before, writes nothing and sends nothing.
$written = new \ReflectionMethod(Notices::class, 'securityWritten');
$lateUpdate = $written->invoke($sNotices, 'cron', ['bad' => false, 'told' => true, 'tried' => 0], true, false, $clock);
$lateInsert = $written->invoke($sNotices, 'cron', null, true, false, $clock);
check($lateUpdate === false && $lateInsert === false && $sRows()[0] === ['cron', 1, 1], 'the other request, late: its update and its insert write nothing (so it sends nothing)');
// A try again (owed, the last try old enough): of two requests that read the same row, one writes it.
$sDb->exec("UPDATE security_notices SET told = 0, tried = 100 WHERE topic = 'cron'");
$owedRow = ['bad' => true, 'told' => false, 'tried' => 100];
$first = $written->invoke($sNotices, 'cron', $owedRow, true, false, $clock);
$second = $written->invoke($sNotices, 'cron', $owedRow, true, false, $clock);
check($first === true && $second === false, 'a try again: the first request\'s statement writes it, the second\'s, holding the same row, writes nothing');
$sDb->exec("UPDATE security_notices SET told = 1 WHERE topic = 'cron'");
// A class of its own: the account notices used up leave these alone, and these leave those alone.
$sOutbox = [];
$owned = [];
for ($i = 0; $i < 6; $i++) {
    $owned[] = $sNotices->toOwner('boss', 'login-off', 'お知らせ', ['お知らせです。']);
}
$r = $sNotices->securityAlarms($cronOk);
check(array_slice($owned, 0, 5) === ['sent', 'sent', 'sent', 'sent', 'sent'] && $owned[5] === 'limit' && $r === ['cron' => ['sent']], 'the account notices used up (five an hour), the security notice is sent still; and the security notices before did not count against them: ' . json_encode([$owned, $r]));
// With the entry's Outbox (a request): queued, sent once the answer is out.
$sLater = new Outbox();
$sQueued = new Notices($sDb, $sMail, '合成の祭', 'https://cms.example.com/cms', 'Asia/Tokyo', $now, outbox: $sLater);
$sOutbox = [];
$r = $sQueued->securityAlarms($stale);
$before = count($sOutbox);
$sLater->run();
check($r === ['cron' => ['queued']] && $before === 0 && count($sOutbox) === 1, 'in a request: queued, sent after the answer');
// Where the editor's address is not known (cron's environment without WGE_ORIGIN): no address line.
$sNoUrl = new Notices($sDb, $sMail, '合成の祭', '', 'Asia/Tokyo', $now);
$sOutbox = [];
$sNoUrl->securityAlarms($cronOk);
check(count($sOutbox) === 1 && str_contains($sOutbox[0]['body'], '編集画面の「セキュリティ」で確認してください。') && !str_contains($sOutbox[0]['body'], '/editor/security.html'), 'without the editor\'s address: no address line: ' . ($sOutbox[0]['body'] ?? ''));
// Its table broken: nothing sent; thrown, for the caller to say where it keeps such things
// (Security::tell: cron's record, or the error log), never logged here (cron would print it).
$sDb->exec('ALTER TABLE security_notices RENAME TO security_notices_kept');
$sDb->exec('CREATE VIEW security_notices AS SELECT 1 AS topic');
$sOutbox = [];
$logged();
$threw = false;
try {
    $sNotices->securityAlarms($stale);
} catch (\Throwable) {
    $threw = true;
}
check($threw && $sOutbox === [] && $logged() === '', 'its table broken: nothing sent, thrown to the caller, nothing logged');
$sDb->exec('DROP VIEW security_notices');

// The review of #243 (low 1, low 2): a turn no admin was handed (the mail failing, the hour's limit)
// is owed, and tried again (security-status.md §13); what they last heard is the state now.
$oSite = static function (bool &$deliver, array &$sent) use ($now): array {
    $db = PageStore::openDatabase('sqlite::memory:');
    $accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
    foreach (['boss', 'deputy'] as $name) {
        $accounts->addUser($name, 'admin', 'security-password-1');
    }
    $mail = new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject) use (&$deliver, &$sent): bool {
        if ($deliver) {
            $sent[] = $to . ' ' . words($subject);
        }
        return $deliver;
    });
    $notices = new Notices($db, $mail, '合成の祭', 'https://cms.example.com', 'Asia/Tokyo', $now);
    $notices->manage('POST', '/api/notices/address', ['address' => 'boss@example.com'], ['name' => 'boss'], true, null, '');
    foreach (['boss', 'deputy'] as $name) {
        $db->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.com"]);
    }
    $db->exec('DELETE FROM mail_notices');
    $sent = [];
    return [$db, $notices];
};
$oRow = static fn (PDO $db, string $topic = 'cron'): array => array_map('intval', $db->query("SELECT bad, told FROM security_notices WHERE topic = '{$topic}'")->fetch(PDO::FETCH_NUM) ?: []);
// Low 1: the mail failing when cron stopped; working again later.
$clock += 3_600_001;
$deliver = false;
$oSent = [];
[$oDb, $oNotices] = $oSite($deliver, $oSent);
$r = $oNotices->securityAlarms($stale);
check($r === ['cron' => ['failed', 'failed']] && $oRow($oDb) === [1, 0], 'low 1: the mail failing for every admin: the turn is kept as not told: ' . json_encode([$r, $oRow($oDb)]));
$deliver = true;
$clock += 5 * 60_000;
check($oNotices->securityAlarms($stale) === [] && $oSent === [], 'five minutes later: not tried again yet (at most once a quarter of an hour)');
$clock += 10 * 60_000;
$r = $oNotices->securityAlarms($stale);
check($r === ['cron' => ['sent', 'sent']] && $oSent === ['boss@example.com 【合成の祭】セキュリティの確認が必要です：定期実行（cron）', 'deputy@example.com 【合成の祭】セキュリティの確認が必要です：定期実行（cron）'] && $oRow($oDb) === [1, 1], 'a quarter of an hour after the try: tried again, sent, told: ' . json_encode([$r, $oSent]));
$oSent = [];
$clock += 20 * 60_000;
check($oNotices->securityAlarms($stale) === [] && $oSent === [], 'told: not again');
// The re-review's low: a try written while the clock ran a year ahead, the clock then set right: the
// try "in the future" is no reason to wait; the notice owed goes out at the next look.
$clock += 3_600_001;
$deliver = false;
$oSent = [];
[$oDb, $oNotices] = $oSite($deliver, $oSent);
$clockNow = $clock;
$clock += 365 * 86_400_000;
$r = $oNotices->securityAlarms($stale);
$clock = $clockNow;
$deliver = true;
$clock += 15 * 60_000;
$r2 = $oNotices->securityAlarms($stale);
check($r === ['cron' => ['failed', 'failed']] && $r2 === ['cron' => ['sent', 'sent']] && $oRow($oDb) === [1, 1], 'a try dated ahead (the clock set back since): tried again at the next look, sent, told: ' . json_encode([$r, $r2, $oRow($oDb)]));
// Low 2: cron coming and going fourteen times in an hour, ten notices an hour an admin: the last they
// hear is the state now, once the hour lets it through.
$clock += 3_600_001;
$oSent = [];
[$oDb, $oNotices] = $oSite($deliver, $oSent);
$turns = [];
for ($i = 0; $i < 14; $i++) {
    $clock += 60_000;
    $turns[] = implode(',', $oNotices->securityAlarms($i % 2 === 0 ? $stale : $cronOk)['cron'] ?? []);
}
$toBoss = array_values(array_filter($oSent, static fn (string $s): bool => str_starts_with($s, 'boss@')));
check(count($toBoss) === 10 && str_ends_with($toBoss[9], '解消しました：定期実行（cron）') && $oRow($oDb) === [0, 1], 'fourteen turns: ten notices each, the last of them "solved", and the state now (good) is what they heard: ' . json_encode([$turns, $oRow($oDb)]));
$clock += 60_000;
$r = $oNotices->securityAlarms($stale);
check($r === ['cron' => ['limit', 'limit']] && $oRow($oDb) === [1, 0], 'the fifteenth (bad) held back by the hour\'s limit: kept as not told: ' . json_encode([$r, $oRow($oDb)]));
$oSent = [];
$clock += 3_600_000;
$r = $oNotices->securityAlarms($stale);
check($r === ['cron' => ['sent', 'sent']] && ($oSent[0] ?? '') === 'boss@example.com 【合成の祭】セキュリティの確認が必要です：定期実行（cron）' && $oRow($oDb) === [1, 1], 'an hour later, still bad: the state now reaches them: ' . json_encode([$r, $oSent]));
// A turn back before they heard of the turn: nothing owed (what they last heard is so again).
$oSent = [];
$deliver = false;
$clock += 60_000;
$oNotices->securityAlarms($cronOk);
$deliver = true;
$clock += 60_000;
check($oNotices->securityAlarms($stale) === [] && $oSent === [] && $oRow($oDb) === [1, 1], '"solved" not handed to anyone, then bad again: nothing to tell (they last heard "bad")');
// One request at a time sends, the told written once one was handed it: with the entry's Outbox,
// another request meanwhile sends nothing; after the answer, told; all failing, owed.
$clock += 3_600_001;
$oSent = [];
[$oDb, $oNotices] = $oSite($deliver, $oSent);
$oLater = new Outbox();
$oQueued = new Notices($oDb, new Mail('noreply@example.com', '合成の祭', static function (string $to) use (&$deliver, &$oSent): bool {
    if ($deliver) {
        $oSent[] = $to;
    }
    return $deliver;
}), '合成の祭', 'https://cms.example.com', 'Asia/Tokyo', $now, outbox: $oLater);
$r = $oQueued->securityAlarms($stale);
$meanwhile = $oNotices->securityAlarms($stale);
$rowBefore = $oRow($oDb);
$oLater->run();
check($r === ['cron' => ['queued', 'queued']] && $meanwhile === [] && $rowBefore === [1, 0] && count($oSent) === 2 && $oRow($oDb) === [1, 1], 'queued: another request meanwhile sends nothing; told once sent after the answer: ' . json_encode([$r, $meanwhile, $rowBefore, $oSent, $oRow($oDb)]));
$deliver = false;
$clock += 60_000;
$oQueued->securityAlarms($cronOk);
$oLater->run();
check($oRow($oDb) === [0, 0], 'queued and failing for all: "solved" still owed');
$deliver = true;
$oSent = [];
$clock += 15 * 60_000;
$r1 = $oQueued->securityAlarms($cronOk);
$r2 = $oNotices->securityAlarms($cronOk);
$oLater->run();
check($r1 === ['cron' => ['queued', 'queued']] && $r2 === [] && count($oSent) === 2 && $oRow($oDb) === [0, 1], 'tried again: two requests at once, one sends: ' . json_encode([$r1, $r2, $oSent]));
// Turned back while a notice waits for the answer: the other request takes the turn back as never
// heard of, but the notice then reaches them; what they heard is not the state now, which is owed.
$clock += 60_000;
$oQueued->securityAlarms($stale);
$oLater->run();
$oSent = [];
$clock += 60_000;
$solved = $oQueued->securityAlarms($cronOk);
$clock += 1_000;
$meanwhile = $oNotices->securityAlarms($stale);
$oLater->run();
$heard = $oSent;
$oSent = [];
$clock += 1_000;
$after = $oNotices->securityAlarms($stale);
check($solved === ['cron' => ['queued', 'queued']] && $meanwhile === [] && count($heard) === 2 && $after === ['cron' => ['sent', 'sent']] && $oRow($oDb) === [1, 1], '"solved" queued, bad again before it went, then "solved" handed over: "bad" is owed and told at the next look: ' . json_encode([$solved, $meanwhile, $heard, $after, $oRow($oDb)]));
$logged();

// ------------------------------------------------- part 11: the files' checks not completed for days (security-status.md §13.1)

// A topic of its own: a change found while the checks were told of as not completed is told too.
$clock += 3_600_001;
$cDb = PageStore::openDatabase('sqlite::memory:');
(new Accounts($cDb, $now, hashOptions: ['cost' => 4]))->addUser('boss', 'admin', 'security-password-1');
$cOutbox = [];
$cNotices = new Notices($cDb, new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject, string $body) use (&$cOutbox): bool {
    $cOutbox[] = ['subject' => words($subject), 'body' => (string) base64_decode(str_replace("\r\n", '', $body), true)];
    return true;
}), '合成の祭', 'https://cms.example.com/cms', 'Asia/Tokyo', $now);
$cNotices->manage('POST', '/api/notices/address', ['address' => 'boss@example.com'], ['name' => 'boss'], true, null, '');
$cDb->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute(['boss', 'boss@example.com']);
$cDb->exec('DELETE FROM mail_notices');
$cGood = ['files' => ['bad' => false, 'total' => 0], 'checks' => ['bad' => false, 'lastChecked' => $clock]];
$cOutbox = [];
check($cNotices->securityAlarms($cGood) === [] && $cOutbox === [], 'seen good first: nothing');
$lastChecked = $clock - 2 * 86_400_000;
$r = $cNotices->securityAlarms(['checks' => ['bad' => true, 'lastChecked' => $lastChecked]] + $cGood);
$body = $cOutbox[0]['body'] ?? '';
check($r === ['checks' => ['sent']] && ($cOutbox[0]['subject'] ?? '') === '【合成の祭】セキュリティの確認が必要です：本体ファイルの照合', 'the checks not completed: told, a topic of its own: ' . json_encode([$r, $cOutbox[0]['subject'] ?? null]));
check(preg_match('/本体ファイルの照合が、2 日以上完了していません（最後に完了した照合：\d{4}年\d{1,2}月\d{1,2}日 \d{1,2}:\d{2}）。/u', $body) === 1 && str_contains($body, 'エラーログ'), 'its words: since when, and what to look at: ' . $body);
$cOutbox = [];
$r = $cNotices->securityAlarms(['checks' => ['bad' => true, 'lastChecked' => $lastChecked], 'files' => ['bad' => true, 'total' => 2]]);
check($r === ['files' => ['sent']] && ($cOutbox[0]['subject'] ?? '') === '【合成の祭】セキュリティの確認が必要です：本体ファイル', 'then a change found: told too (not held back by the checks\' notice): ' . json_encode($r));
$cOutbox = [];
$r = $cNotices->securityAlarms(['checks' => ['bad' => false, 'lastChecked' => $clock], 'files' => ['bad' => true, 'total' => 2]]);
check($r === ['checks' => ['sent']] && ($cOutbox[0]['subject'] ?? '') === '【合成の祭】セキュリティの問題が解消しました：本体ファイルの照合' && str_contains($cOutbox[0]['body'] ?? '', '本体ファイルの照合は、また完了しています。'), 'completed again: told once: ' . json_encode($cOutbox));
// No check ever completed (the result never written): no time said.
$cOutbox = [];
$r = $cNotices->securityAlarms(['checks' => ['bad' => true, 'lastChecked' => null]]);
check($r === ['checks' => ['sent']] && str_contains($cOutbox[0]['body'] ?? '', '本体ファイルの照合が、2 日以上完了していません。') && !str_contains($cOutbox[0]['body'] ?? '', '最後に完了した照合'), 'none completed: no time said');

// A state that turned, written once another process lets go of its write lock (operations.md §8.2):
// not refused at once for the read of the topic's row left open on the same connection.
if (TestDb::sqliteOnly('security notices under another write lock')) {
    $bFile = $dir . '/busy-notices.sqlite';
    $bDb = PageStore::openDatabase('sqlite:' . $bFile);
    $bDb->exec('PRAGMA busy_timeout = 2000');
    $bDb->exec('CREATE TABLE security_notices (topic TEXT PRIMARY KEY, bad INTEGER NOT NULL, told INTEGER NOT NULL, tried INTEGER NOT NULL)');
    // Bad, never heard of (no one to tell): good again turns it back quietly, one write of the row.
    $bDb->exec("INSERT INTO security_notices (topic, bad, told, tried) VALUES ('cron', 1, 0, 0)");
    $bNotices = new Notices($bDb, new Mail(null, '', static fn (): bool => true), '合成の祭', 'http://127.0.0.1:8770', 'Asia/Tokyo', $now);
    $held = TestDb::holdLock($bFile, 300);
    $t0 = hrtime(true) / 1e9;
    try {
        $r = $bNotices->securityAlarms($cronOk);
    } catch (\PDOException $e) {
        $r = $e->getMessage();
    }
    $took = hrtime(true) / 1e9 - $t0;
    $childErr = TestDb::endLock($held);
    $bRow = array_map('intval', (array) $bDb->query("SELECT bad, told FROM security_notices WHERE topic = 'cron'")->fetch(PDO::FETCH_NUM));
    check($childErr === '' && $r === [] && $bRow === [0, 1] && $took >= 0.15, sprintf('a security state turned waits for another\'s write lock (%.2f s): %s', $took, json_encode([$r, $bRow, $childErr])));
    $bNotices = $bDb = null;
}

// ------------------------------------------------- end

removeTree($dir . '/unused');
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (mail): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
