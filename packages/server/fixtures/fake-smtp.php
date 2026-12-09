<?php
// A fake SMTP server, for the tests only (test-mail.php, docs/design/mail.md §16): it listens on
// 127.0.0.1, says on its first line of output the port it took, and speaks enough SMTP to take a
// message (EHLO, STARTTLS, AUTH PLAIN and LOGIN, MAIL, RCPT, DATA, RSET, QUIT), or to fail as asked.
// Nothing leaves this machine: what it is told is written, one JSON line a connection, to <log>.
// Usage: php fake-smtp.php <log> '<options as JSON>'
//   cert         a PEM file with the certificate and its key (for STARTTLS and "tls")
//   tls          "starttls" (offered after EHLO), "tls" (from the start), or "none" (never offered)
//   greeting     the first reply (a string, or several lines)
//   auth         ["name", "password"] taken; anything else is refused (535)
//   mechanisms   what AUTH offers, such as "PLAIN LOGIN"
//   rejectRcpt   addresses refused at RCPT (550)
//   dataReply    the reply after the message (default 250)
//   silent       "greeting" (nothing said at all), "handshake" (STARTTLS taken, then nothing), "data"
//   drip         seconds between the greeting's bytes, sent one at a time (each within a reply's time)
//   inject       true: the reply to STARTTLS carries, in the same write, plaintext replies a man in the
//                middle would want read as if they came encrypted (RFC 3207 §4.2, CVE-2011-0411)
//   connections  how many to take before ending (default 1); wait: seconds to wait for each
// Or: php fake-smtp.php --certificates <folder>, which makes the certificates the tests use there: a
// certificate authority (self-signed, ca.pem, for PHP's openssl.cafile), and server certificates
// with their keys: localhost.pem (by it, for "localhost"), other-name.pem (by it, for another name)
// and untrusted.pem (for "localhost", by an authority no one trusts).

declare(strict_types=1);

if (PHP_SAPI === 'cli' && count($argv) === 3 && $argv[1] === '--certificates') {
    makeCertificates($argv[2]);
    exit(0);
}
if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
    fwrite(STDERR, "usage: php fake-smtp.php <log> '<options as JSON>', or --certificates <folder>\n");
    exit(64);
}
$log = $argv[1];
$o = (json_decode($argv[2], true) ?: []) + [
    'cert' => null, 'tls' => 'starttls', 'greeting' => '220 fake.example.com ESMTP', 'auth' => null, 'mechanisms' => 'PLAIN LOGIN',
    'rejectRcpt' => [], 'dataReply' => '250 2.0.0 queued as FAKE1', 'silent' => null, 'connections' => 1, 'wait' => 30,
    'drip' => null, 'inject' => false,
];
$context = stream_context_create(['ssl' => $o['cert'] === null ? [] : ['local_cert' => $o['cert']]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$errstr}\n");
    exit(1);
}
fwrite(STDOUT, explode(':', (string) stream_socket_get_name($server, false))[1] . "\n");
fflush(STDOUT);

for ($served = 0; $served < $o['connections']; $served++) {
    $c = @stream_socket_accept($server, (float) $o['wait']);
    if ($c === false) {
        break;
    }
    $t = ['lines' => [], 'tls' => false, 'auth' => null, 'data' => null, 'ended' => 'closed'];
    serve($c, $o, $t);
    file_put_contents($log, json_encode($t, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    @fclose($c);
}
exit(0);

function serve($c, array $o, array &$t): void
{
    $say = static function (string ...$lines) use ($c): void {
        foreach ($lines as $line) {
            fwrite($c, $line . "\r\n");
        }
    };
    stream_set_timeout($c, 20);
    if ($o['tls'] === 'tls') {
        if (!@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
            $t['ended'] = 'tls-failed';
            return;
        }
        $t['tls'] = true;
    }
    if ($o['silent'] === 'greeting') {
        sleep(8);
        $t['ended'] = 'silent';
        return;
    }
    if ($o['drip'] !== null) {
        $t0 = microtime(true);
        foreach (str_split(implode("\r\n", (array) $o['greeting']) . "\r\n") as $byte) {
            if (@fwrite($c, $byte) === false) {
                break;
            }
            usleep((int) ($o['drip'] * 1_000_000));
        }
        $t['lines'][] = sprintf('greeting dripped over %.1f s', microtime(true) - $t0);
    } else {
        $say(...(array) $o['greeting']);
    }
    while (($line = fgets($c, 8192)) !== false) {
        $line = rtrim($line, "\r\n");
        // Each line with whether it came encrypted: a password must never come "plain".
        $t['lines'][] = ($t['tls'] ? 'tls ' : 'plain ') . $line;
        $verb = strtoupper((string) strtok($line, ' '));
        if ($verb === 'EHLO' || $verb === 'HELO') {
            $caps = ['fake.example.com hello'];
            if ($o['tls'] === 'starttls' && !$t['tls']) {
                $caps[] = 'STARTTLS';
            }
            // AUTH only once encrypted, as servers do: a client asked to sign in must not do it before.
            if ($t['tls'] || $o['tls'] === 'none') {
                $caps[] = 'AUTH ' . $o['mechanisms'];
            }
            $caps[] = 'SIZE 10485760';
            $last = array_pop($caps);
            $say(...[...array_map(static fn (string $l): string => '250-' . $l, $caps), '250 ' . $last]);
        } elseif ($verb === 'STARTTLS') {
            if ($o['tls'] !== 'starttls' || $t['tls']) {
                $say('502 5.5.1 not here');
                continue;
            }
            // The 220 and, in the same write, the replies to EHLO, AUTH, MAIL, RCPT, DATA and the message.
            fwrite($c, "220 2.0.0 ready to start TLS\r\n" . ($o['inject'] ? "250-injected.example\r\n250 AUTH PLAIN LOGIN\r\n235 injected\r\n250 injected\r\n250 injected\r\n354 injected\r\n250 injected\r\n" : ''));
            if ($o['silent'] === 'handshake') {
                sleep(8);
                $t['ended'] = 'silent';
                return;
            }
            if (!@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                $t['ended'] = 'tls-failed';
                return;
            }
            $t['tls'] = true;
        } elseif ($verb === 'AUTH') {
            $parts = explode(' ', $line);
            $mechanism = strtoupper($parts[1] ?? '');
            if ($mechanism === 'PLAIN') {
                [, $name, $password] = array_pad(explode("\0", (string) base64_decode($parts[2] ?? '', true)), 3, '');
            } elseif ($mechanism === 'LOGIN') {
                $say('334 VXNlcm5hbWU6');
                $name = (string) base64_decode(rtrim((string) fgets($c, 8192), "\r\n"), true);
                $say('334 UGFzc3dvcmQ6');
                $password = (string) base64_decode(rtrim((string) fgets($c, 8192), "\r\n"), true);
            } else {
                $say('504 5.5.4 unknown mechanism');
                continue;
            }
            $t['auth'] = ['mechanism' => $mechanism, 'name' => $name, 'password' => $password, 'tls' => $t['tls']];
            $say($o['auth'] === [$name, $password] ? '235 2.7.0 accepted' : '535 5.7.8 authentication failed');
        } elseif ($verb === 'MAIL') {
            $say('250 2.1.0 ok');
        } elseif ($verb === 'RCPT') {
            preg_match('/<([^>]*)>/', $line, $m);
            $say(in_array($m[1] ?? '', $o['rejectRcpt'], true) ? '550 5.1.1 <' . ($m[1] ?? '') . '>: recipient address rejected' : '250 2.1.5 ok');
        } elseif ($verb === 'DATA') {
            $say('354 end with <CRLF>.<CRLF>');
            $data = '';
            while (($l = fgets($c, 8192)) !== false && $l !== ".\r\n") {
                $data .= $l;
            }
            $t['data'] = $data;
            if ($o['silent'] === 'data') {
                sleep(8);
                $t['ended'] = 'silent';
                return;
            }
            $say($o['dataReply']);
        } elseif ($verb === 'RSET' || $verb === 'NOOP') {
            $say('250 2.0.0 ok');
        } elseif ($verb === 'QUIT') {
            $say('221 2.0.0 bye');
            $t['ended'] = 'quit';
            return;
        } else {
            $say('502 5.5.2 not understood');
        }
    }
}

function makeCertificates(string $dir): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $cnf = $dir . '/openssl.cnf';
    file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n"
        . "[ca]\nbasicConstraints = critical, CA:true\nkeyUsage = critical, keyCertSign, cRLSign\n"
        . "[localhost]\nbasicConstraints = critical, CA:false\nextendedKeyUsage = serverAuth\nsubjectAltName = DNS:localhost\n"
        . "[other]\nbasicConstraints = critical, CA:false\nextendedKeyUsage = serverAuth\nsubjectAltName = DNS:mail.example.jp\n");
    // RSA: PHP 8.3 with OpenSSL 3.5 did not make EC keys from these options.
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
