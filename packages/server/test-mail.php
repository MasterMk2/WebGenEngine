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
require __DIR__ . '/Notices.php';
require __DIR__ . '/Smtp.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\FormNotices;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\PageStore;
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

// A certificate authority (self-signed), a server's certificate for "localhost" it signed, one for
// another name it signed, and one for "localhost" signed by an authority no one trusts.
function makeCertificates(string $dir): void
{
    $cnf = $dir . '/openssl.cnf';
    file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n"
        . "[ca]\nbasicConstraints = critical, CA:true\nkeyUsage = critical, keyCertSign, cRLSign\n"
        . "[localhost]\nbasicConstraints = critical, CA:false\nextendedKeyUsage = serverAuth\nsubjectAltName = DNS:localhost\n"
        . "[other]\nbasicConstraints = critical, CA:false\nextendedKeyUsage = serverAuth\nsubjectAltName = DNS:mail.example.jp\n");
    $opt = ['config' => $cnf, 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
    $authority = static function (string $name) use ($opt): array {
        $key = openssl_pkey_new($opt);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key, $opt), null, $key, 2, $opt + ['x509_extensions' => 'ca'], random_int(1, PHP_INT_MAX));
        return [$cert, $key];
    };
    $leaf = static function (string $file, string $name, string $section, array $by) use ($opt): void {
        $key = openssl_pkey_new($opt);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key, $opt), $by[0], $by[1], 2, $opt + ['x509_extensions' => $section], random_int(1, PHP_INT_MAX));
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $keyPem, null, $opt);
        file_put_contents($file, $pem . $keyPem);
    };
    $trusted = $authority('WGE test authority');
    openssl_x509_export_to_file($trusted[0], $dir . '/ca.pem');
    $leaf($dir . '/localhost.pem', 'localhost', 'localhost', $trusted);
    $leaf($dir . '/other-name.pem', 'mail.example.jp', 'other', $trusted);
    $leaf($dir . '/untrusted.pem', 'localhost', 'localhost', $authority('Someone else'));
}

// The tests run in a PHP that trusts the authority made here (openssl.cafile is read at start only).
if (getenv('WGE_TEST_MAIL_DIR') === false) {
    if (!extension_loaded('openssl')) {
        fwrite(STDERR, "test-mail.php needs PHP's openssl extension\n");
        exit(1);
    }
    $dir = sys_get_temp_dir() . '/wge-test-mail-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    makeCertificates($dir);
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
    check(in_array($sent, ['smtp-timeout', 'smtp-tls'], true) && ($silent !== 'handshake' || $sent === 'smtp-tls') && ($silent === 'handshake' || $sent === 'smtp-timeout') && $took < 3.5, sprintf('%s: given up after %.1f s (%s)', $what, $took, json_encode($sent)));
    heard($fake, 10);
}
$logged();
// The contact forms' test mail through SMTP says why, in words (mail.md §16.4).
$fake = fakeSmtp($dir, ['cert' => $cert('localhost'), 'auth' => ['noreply@example.jp', 'other']]);
$fnDb = PageStore::openDatabase('sqlite::memory:');
[$fnStatus, $fnReply] = (new FormNotices($fnDb, $mailVia($smtpTo($fake[1])), '合成の祭', 'https://cms.example.com/editor/inquiries.html'))->manage('POST', '/api/inquiries/notify/test', ['to' => ['admin@example.jp']]);
heard($fake);
check($fnStatus === 409 && $fnReply['reason'] === 'mail-failed' && $fnReply['why'] === 'smtp-auth' && str_contains($fnReply['message'], 'SMTP サーバーの認証に失敗しました'), 'the form notices\' test mail through SMTP says the server did not take the password: ' . json_encode($fnReply, JSON_UNESCAPED_UNICODE));
check((new Mail('noreply@example.com', '', static fn (): bool => false))->send(['a@example.jp'], 'x', 'y') === 'mail-failed' && (new Mail('noreply@example.com', '', static fn (): string => 'anything'))->send(['a@example.jp'], 'x', 'y') === 'mail-failed', 'without SMTP, a failure is mail-failed as before (only smtp- reasons pass)');
$logged();

// ------------------------------------------------- end

removeTree($dir . '/unused');
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (mail): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
