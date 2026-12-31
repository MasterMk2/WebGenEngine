<?php
// Tests for signing in with a passkey (Passkeys.php, docs/design/passkey.md): CBOR, COSE keys and
// authenticatorData read from untrusted bytes; a real registration and sign-in that Chromium's
// virtual authenticator made (fixtures/passkeys-chromium.json); and the ways in through Standalone,
// with keys made here (test-passkey-authenticator.php), each check spoilt one at a time.
// Usage: php packages/server/test-passkeys.php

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
// Its data in SQLite, or in MySQL where WGE_TEST_MYSQL names a server (CI's mysql jobs); the watch of
// SQLite's own lock (LockWatchingPdo, part 9) stays on SQLite.
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/FormRules.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
// The people's e-mail notices, which a passkey's sign-in and a passkey added are told through (mail.md §13, §14.1).
require __DIR__ . '/Notices.php';
require __DIR__ . '/Outbox.php';
require __DIR__ . '/Passkeys.php';
require __DIR__ . '/test-passkey-authenticator.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Cbor;
use WebGenEngine\Server\CborBytes;
use WebGenEngine\Server\CborError;
use WebGenEngine\Server\CborList;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Passkeys;
use WebGenEngine\Server\Schema;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\TestAuthenticator;
use WebGenEngine\Server\Words;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

$failures = [];
$passed = 0;
// A refusal's words as the screen gets them where nothing says a language (Japanese; admin-english.md §4.3).
$said = static fn (string $reason): string => (new Words('ja'))->t(Passkeys::MESSAGES[$reason], Passkeys::MESSAGE_VALUES[$reason] ?? []);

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

// Without openssl there are no passkeys: said here, so a PHP without it shows in the tests.
check(Passkeys::available(), 'this PHP has openssl, which passkeys need');
if (!Passkeys::available()) {
    echo "FAIL this PHP has no openssl: passkeys cannot be checked\n";
    exit(1);
}

// ------------------------------------------------- part 1: CBOR (RFC 8949), as much as WebAuthn needs

$decode = static function (string $hex): mixed {
    $bytes = (string) hex2bin($hex);
    $at = 0;
    $v = Cbor::item($bytes, $at);
    if ($at !== strlen($bytes)) {
        throw new CborError('left over');
    }
    return $v;
};
$refused = static function (string $hex) use ($decode): bool {
    try {
        $decode($hex);
        return false;
    } catch (CborError) {
        return true;
    }
};
check($decode('00') === 0 && $decode('17') === 23 && $decode('1818') === 24 && $decode('190100') === 256 && $decode('1a00010000') === 65536 && $decode('1b0000000100000000') === 4294967296, 'unsigned integers in each length (RFC 8949 appendix A)');
check($decode('20') === -1 && $decode('3863') === -100 && $decode('390100') === -257, 'negative integers');
$b = $decode('4401020304');
check($b instanceof CborBytes && $b->value === "\x01\x02\x03\x04" && $decode('6449455446') === 'IETF' && $decode('62c3bc') === 'ü', 'byte strings (apart from text) and text');
check($decode('a201020304') === [1 => 2, 3 => 4] && $decode('a16161410a')['a'] instanceof CborBytes && $decode('a0') === [], 'maps, keyed by integers or text');
$l = $decode('83010203');
check($l instanceof CborList && $l->items === [1, 2, 3] && $decode('80') instanceof CborList, 'arrays are apart from maps (an empty array is not an empty map)');
check($decode('f4') === false && $decode('f5') === true && $decode('f6') === null, 'false, true and null');
check($decode(str_repeat('81', 6) . '00') instanceof CborList && $refused(str_repeat('81', 7) . '00'), 'nesting up to 6 deep, not 7');
check($decode('98' . '20' . str_repeat('00', 32)) instanceof CborList && $refused('98' . '21' . str_repeat('00', 33)), 'up to 32 items in an array, not 33');
$map32 = 'b8' . '20';
for ($i = 0; $i < 32; $i++) {
    $map32 .= bin2hex(TestAuthenticator::cbor($i)) . '00';
}
$map33 = 'b8' . '21';
for ($i = 0; $i < 33; $i++) {
    $map33 .= bin2hex(TestAuthenticator::cbor($i)) . '00';
}
check(count($decode($map32)) === 32 && $refused($map33), 'up to 32 entries in a map, not 33');
$all = true;
foreach ([
    '5f42010243030405ff' => 'indefinite bytes', '9fff' => 'an indefinite array', 'bf6161ff' => 'an indefinite map',
    'c11a514b67b0' => 'a tag', 'f93c00' => 'a half float', 'fa47c35000' => 'a float', 'fb3ff199999999999a' => 'a double',
    'f7' => 'undefined', 'f0' => 'another simple value', 'f818' => 'a simple value of one byte',
    'a201020103' => 'a key twice', 'a1613101' => 'a text key PHP would take for a number', 'a1410001' => 'a byte-string key', 'a1f401' => 'a key of false',
    '44010202' => 'bytes past the end', '62c328' => 'text that is not UTF-8', '1b8000000000000000' => 'a number past PHP\'s integers',
    '' => 'nothing', '1c' => 'a reserved length', '19' => 'a length past the end', '8201' => 'an array cut short',
] as $hex => $what) {
    if (!$refused((string) $hex)) {
        $all = false;
        check(false, "CBOR refuses {$what}");
    }
}
check($all, 'CBOR refuses indefinite lengths, tags, floats, other simple values, keys twice or of other kinds, lengths past the end, broken UTF-8');
$at = 0;
$pair = (string) hex2bin('a1010218ff');
$first = Cbor::item($pair, $at);
check($first === [1 => 2] && $at === 3, 'the length read is given back: what follows is the caller\'s (an extension after a key)');

// ------------------------------------------------- part 2: base64url, sites, names

check(Passkeys::bytes('AQID', 1, 3) === "\x01\x02\x03" && Passkeys::bytes('AQ', 1, 3) === "\x01" && Passkeys::bytes('-_8', 1, 2) === "\xfb\xff", 'base64url without padding');
check(Passkeys::bytes('AQ==', 1, 3) === null && Passkeys::bytes('A+/8', 1, 3) === null && Passkeys::bytes('A', 1, 3) === null && Passkeys::bytes(5, 1, 3) === null && Passkeys::bytes(null, 1, 3) === null && Passkeys::bytes('AQ ID', 1, 4) === null, 'padding, the other alphabet, a lone character, spaces and what is not text are refused');
check(Passkeys::bytes('AQID', 4, 8) === null && Passkeys::bytes(str_repeat('A', 44), 1, 32) === null && strlen((string) Passkeys::bytes(str_repeat('A', 43), 1, 32)) === 32, 'lengths outside the bounds are refused, the longest before decoding');
check(Passkeys::b64("\xfb\xff") === '-_8' && Passkeys::bytes(Passkeys::b64(random_bytes(1023)), 1, 1023) !== null, 'and back');
check(Passkeys::rpIdOf('localhost:8961') === 'localhost' && Passkeys::rpIdOf('cms.example.com') === 'cms.example.com' && Passkeys::rpIdOf('Example.COM:8443') === 'example.com', 'a passkey\'s site is the host without its port');
check(Passkeys::rpIdOf('127.0.0.1:8770') === null && Passkeys::rpIdOf('127.0.0.1') === null && Passkeys::rpIdOf('[::1]:8770') === null && Passkeys::rpIdOf('[::1]') === null && Passkeys::rpIdOf('') === null, 'never an IP address (WebAuthn takes none)');
check(!Passkeys::nameProblem('仕事のパソコン') && !Passkeys::nameProblem(str_repeat('あ', 40)) && Passkeys::nameProblem(str_repeat('あ', 41)) && Passkeys::nameProblem('') && Passkeys::nameProblem("a\nb") && Passkeys::nameProblem("a\u{202E}b") && Passkeys::nameProblem("\xff"), 'a passkey\'s name: 1 to 40 characters, no control or direction characters, UTF-8');

// ------------------------------------------------- part 3: what Chromium's virtual authenticator really sent

$fx = json_decode((string) file_get_contents(__DIR__ . '/fixtures/passkeys-chromium.json'), true, 16, JSON_THROW_ON_ERROR);
foreach (['-7' => 'ES256', '-257' => 'RS256'] as $alg => $label) {
    $reg = $fx[$alg]['register'];
    $object = (string) Passkeys::bytes($reg['attestationObject'], 1, 8192);
    $at = 0;
    $att = Cbor::item($object, $at);
    $auth = Passkeys::authData($att['authData']->value, 'localhost', true);
    $key = $auth === null ? null : Passkeys::publicKey($auth['key']);
    check($at === strlen($object) && $att['fmt'] === 'none' && $att['attStmt'] === [] && $auth !== null && $auth['credential'] === Passkeys::bytes($reg['id'], 16, 1023) && $auth['count'] === 1, "{$label}: the attestation object is read whole: none, the credential, count 1");
    check($key !== null && $key['alg'] === (int) $alg && $key['der'] === Passkeys::bytes($reg['publicKey'], 1, 1024), "{$label}: the COSE key becomes the same SubjectPublicKeyInfo as the browser's own getPublicKey()");
    check(Passkeys::authData($att['authData']->value, 'example.com', true) === null && Passkeys::authData($att['authData']->value, 'localhost', false) === null, "{$label}: another site's hash, or no key expected, is refused");
    $sig = $fx[$alg]['signIn'];
    $sAuth = (string) Passkeys::bytes($sig['authenticatorData'], 37, 1024);
    $sData = (string) Passkeys::bytes($sig['clientDataJSON'], 1, 4096);
    $read = Passkeys::authData($sAuth, 'localhost', false);
    check($read !== null && $read['count'] === 2 && Passkeys::authData($sAuth, 'localhost', true) === null, "{$label}: the sign-in's authenticatorData: count 2, no key");
    check($key !== null && Passkeys::verify((int) $alg, $key['key'], $sAuth . hash('sha256', $sData, true), (string) Passkeys::bytes($sig['signature'], 1, 1024)), "{$label}: the browser's signature verifies with the key read from COSE");
    check(Passkeys::clientData($sData, 'webauthn.get', $fx['origin']) === $fx['signInChallenge'] && Passkeys::clientData($sData, 'webauthn.create', $fx['origin']) === null && Passkeys::clientData($sData, 'webauthn.get', 'http://localhost:8962') === null, "{$label}: clientDataJSON names its challenge only for its type and origin");
}
// The sign-in's challenge was made apart (in Python) from fixed values: the PHP makes the same one.
check(Passkeys::signInChallenge($fx['signInKey'], $fx['signInRandom'], $fx['signInIssued'], $fx['signInNonce'], 'localhost') === $fx['signInChallenge'] && strlen($fx['signInChallenge']) === 54, 'a sign-in\'s challenge (random, time, HMAC over the cookie and the site) is the one made apart from the same values');
check(Passkeys::signInChallenge($fx['signInKey'], $fx['signInRandom'], $fx['signInIssued'], $fx['signInNonce'] . 'x', 'localhost') !== $fx['signInChallenge'] && Passkeys::signInChallenge($fx['signInKey'], $fx['signInRandom'], $fx['signInIssued'], $fx['signInNonce'], 'example.com') !== $fx['signInChallenge'] && Passkeys::signInChallenge($fx['signInKey'], $fx['signInRandom'], $fx['signInIssued'] + 1, $fx['signInNonce'], 'localhost') !== $fx['signInChallenge'], 'another cookie, site or time makes another challenge');

// COSE keys that are not taken.
$ec = (new TestAuthenticator(-7))->cose();
$rsa = (new TestAuthenticator(-257))->cose();
check(Passkeys::publicKey($ec) !== null && Passkeys::publicKey($rsa) !== null, 'P-256 and RSA 2048 keys made here are read');
$spoilt = [
    'a point off the curve (openssl refuses it)' => [-3, new CborBytes(str_repeat("\x01", 32))],
    'P-384 named as the curve' => [-1, 2],
    'x of 31 bytes' => [-2, new CborBytes(str_repeat("\x01", 31))],
    'x as text' => [-2, str_repeat('a', 32)],
    'EdDSA' => [3, -8],
    'an RSA key type with ES256' => [1, 3],
];
foreach ($spoilt as $what => [$k, $v]) {
    $c = $ec;
    $c[$k] = $v;
    check(Passkeys::publicKey($c) === null, "an ES256 key with {$what} is refused");
}
$c = $ec;
unset($c[-3]);
check(Passkeys::publicKey($c) === null, 'an ES256 key without y is refused');
check(Passkeys::publicKey((new TestAuthenticator(-257, null, 1024))->cose()) === null, 'RSA of 1024 bits is refused (2048 at least)');
$c = $rsa;
$c[-2] = new CborBytes("\x01\x00\x00");
check(Passkeys::publicKey($c) === null, 'an even RSA exponent is refused');
$c = $rsa;
$c[-1] = new CborBytes("\xc1" . random_bytes(512));
check(Passkeys::publicKey($c) === null, 'an RSA modulus past 4096 bits is refused');
check(Passkeys::publicKey([1 => 2]) === null && Passkeys::publicKey([]) === null, 'a key with no algorithm is refused');
// ES384 and ML-DSA's (post-quantum): each way of signing's own keys, sizes and signatures, and no other's.
$sizes = [-50 => [2592, 4627], -49 => [1952, 3309], -48 => [1312, 2420]];
$every = [];
foreach (Passkeys::ALGS as $alg) {
    $every[$alg] = new TestAuthenticator($alg);
}
check(array_keys($every) === [-50, -49, -48, -35, -257, -7], 'the ways of signing, as asked for: ML-DSA-87, -65, -44, ES384, RS256, ES256');
$fits = [];
foreach ($every as $of => $a) {
    foreach ([...Passkeys::ALGS, -8, -51, -36] as $alg) {
        if (Passkeys::publicKey([3 => $alg] + $a->cose()) !== null) {
            $fits[] = "{$of} as {$alg}";
        }
    }
}
check($fits === array_map(static fn (int $a): string => "{$a} as {$a}", Passkeys::ALGS), 'a COSE key is read as its own way of signing alone, whatever number it is given: ' . implode(', ', $fits));
foreach ([-35 => 'ES384', -50 => 'ML-DSA-87', -49 => 'ML-DSA-65', -48 => 'ML-DSA-44'] as $alg => $label) {
    $c = $every[$alg]->cose();
    $short = $c;
    $short[$alg === -35 ? -2 : -1] = new CborBytes(substr($c[$alg === -35 ? -2 : -1]->value, 1));
    $text = $c;
    $text[$alg === -35 ? -2 : -1] = 'text';
    $kty = $c;
    $kty[1] = $alg === -35 ? 7 : 2;
    $none = $c;
    unset($none[-1]);
    check(Passkeys::publicKey($c) !== null && Passkeys::publicKey($short) === null && Passkeys::publicKey($text) === null && Passkeys::publicKey($kty) === null && Passkeys::publicKey($none) === null, "{$label}: a key a byte short, as text, of another key type, or with a part missing is refused");
}
$c = $every[-35]->cose();
$off = $c;
$off[-3] = new CborBytes(str_repeat("\x01", 48));
$named = $c;
$named[-1] = 1;
check(Passkeys::publicKey($off) === null && Passkeys::publicKey($named) === null, 'ES384: a point off the curve, or P-256 named as the curve, is refused');
$signed = 'authenticatorData and the hash of clientDataJSON';
foreach ($every as $of => $a) {
    $sent = $a->signIn('localhost', 'http://localhost', str_repeat('A', 43), 'AA');
    $over = (string) Passkeys::bytes($sent['authenticatorData'], 37, 1024) . hash('sha256', (string) Passkeys::bytes($sent['clientDataJSON'], 1, 4096), true);
    $sig = (string) Passkeys::bytes($sent['signature'], 1, 4627);
    $key = Passkeys::publicKey($a->cose())['key'];
    $bad = $sig;
    $bad[intdiv(strlen($sig), 2)] = chr(ord($bad[intdiv(strlen($sig), 2)]) ^ 1);
    $as = array_values(array_filter([...Passkeys::ALGS, -8, 0], static fn (int $alg): bool => @Passkeys::verify($alg, $key, $over, $sig)));
    // ES256 and RS256 hash alike, and openssl takes the way of signing from the key itself.
    check($as === (in_array($of, [-7, -257], true) ? [-257, -7] : [$of]) && !Passkeys::verify($of, $key, $over . 'x', $sig) && !Passkeys::verify($of, $key, $over, $bad) && !Passkeys::verify($of, $key, $over, substr($sig, 1)) && !Passkeys::verify($of, $key, $over, '')
        && (!isset($sizes[$of]) || (strlen($sig) === $sizes[$of][1] && strlen((string) Passkeys::bytes($key, 1, 4627)) === $sizes[$of][0])), "a signature of {$of} checks out as {$of}'s alone, over its own bytes, unchanged: " . json_encode($as));
}

// The review's finding 3: with e = 1 the "signature" is the padded hash itself, made with no key.
$oddModulus = "\xc1" . random_bytes(254) . "\x01";
foreach (["\x01" => 'e = 1', "\x03" => 'e = 3', "\x00\x01\x00\x01" => 'e = 65537 with a 0 in front', "\x01\x00\x00\x01" => 'e = 16777217'] as $exp => $what) {
    check(Passkeys::publicKey([1 => 3, 3 => -257, -1 => new CborBytes($oddModulus), -2 => new CborBytes($exp)]) === ($what === 'e = 65537 with a 0 in front' ? Passkeys::publicKey([1 => 3, 3 => -257, -1 => new CborBytes($oddModulus), -2 => new CborBytes("\x01\x00\x01")]) : null), "an RSA key with {$what}: only 65537 is taken");
}
$c = $rsa;
$c[-1] = new CborBytes(substr($c[-1]->value, 0, -1) . chr(ord($c[-1]->value[-1]) & 0xfe));
check(Passkeys::publicKey($c) === null, 'an even RSA modulus is refused');
check(Passkeys::publicKey($rsa) !== null && (Passkeys::publicKey($rsa)['der'] ?? '') !== '', 'a real RSA key (65537) is still read');

// ------------------------------------------------- the server, through Standalone

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$clock = 1_800_000_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$cheap = ['cost' => 4];
$tmp = sys_get_temp_dir() . '/wge-test-passkeys-' . bin2hex(random_bytes(4));
mkdir($tmp . '/site', 0775, true);

/**
 * A server on its own, as standalone-entry.php makes one, with passkeys. $origins are the editor's.
 * With $mail, the people's e-mail notices too, wired as the entry wires them (a passkey added told of
 * through Passkeys::noticeBy unless $onAdded is given).
 *
 * @return array{0: Standalone, 1: Accounts, 2: \PDO, 3: string, 4: ?Notices}
 */
// With the notices, they wait for the answer as the entry has them wait (mail.md §22): $req sends what
// waits once it has the answer, and says in $queuedAtAnswer how many waited then.
$laters = [];
$queuedAtAnswer = 0;
// True: what waits is left waiting (sent below by the test itself).
$holdQueue = false;
$serve = static function (array $origins, bool $required = true, string $base = '', ?string $resetFile = null, bool $passkeys = true, ?\Closure $onAdded = null, bool $allowed = true, ?Mail $mail = null) use ($now, $cheap, $tmp, $format, $renderer, $packages, &$laters): array {
    $db = TestDb::open('sqlite::memory:');
    $accounts = new Accounts($db, $now, nameLimit: 5, allLimit: 1000, hashOptions: $cheap);
    $audit = $tmp . '/audit-' . bin2hex(random_bytes(4)) . '.jsonl';
    $api = new Api($db, $tmp . '/site', $format, $renderer, $now, hosts: array_map(Standalone::hostOf(...), $origins));
    $later = $mail === null ? null : new Outbox();
    $notices = $mail === null ? null : new Notices($db, $mail, '合成の祭', $origins[0], 'Asia/Tokyo', $now, outbox: $later);
    $onAdded ??= $notices === null ? null : Passkeys::noticeBy($notices);
    $sa = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', $origins, $audit, $now, copySamples: false, base: $base, secondFactorRequired: $required, secondFactorResetFile: $resetFile, notices: $notices, passkeys: $passkeys ? new Passkeys($db, $accounts, $now, $onAdded, $allowed) : null);
    $laters[spl_object_id($sa)] = $later;
    return [$sa, $accounts, $db, $audit, $notices];
};

// The cookies each browser holds, by name.
$jar = [];
/** One request as a browser on $host sends it; [status, headers, body (decoded JSON)]. */
$req = static function (Standalone $sa, string $host, string $method, string $target, ?array $body = null, ?string $as = null, array $headers = [], string $scheme = 'http') use (&$jar, &$laters, &$queuedAtAnswer, &$holdQueue): array {
    $h = $headers + ['host' => $host] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => $scheme . '://' . $host, 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && ($jar[$as] ?? []) !== []) {
        $h += ['cookie' => implode('; ', array_map(static fn (string $k, string $v): string => "{$k}={$v}", array_keys($jar[$as]), $jar[$as]))];
    }
    [$status, $replyHeaders, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $h);
    $later = $laters[spl_object_id($sa)] ?? null;
    $queuedAtAnswer = $later?->count() ?? 0;
    if (!$holdQueue) {
        $later?->run();
    }
    // One cookie, or the session's and the browser's mark for the sign-in notices (mail.md §13.1).
    foreach ((array) ($replyHeaders['Set-Cookie'] ?? []) as $setCookie) {
        if ($as !== null && preg_match('/^([^=]+)=([^;]*)/', $setCookie, $m) === 1) {
            if ($m[2] === '') {
                unset($jar[$as][$m[1]]);
            } else {
                $jar[$as][$m[1]] = $m[2];
            }
        }
    }
    return [$status, $replyHeaders, str_starts_with($replyHeaders['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
};

// The second step set up for someone (as the page does, with a code from the app); the secret.
$enable = static function (Accounts $accounts, string $name, string $password) use (&$clock): string {
    $secret = $accounts->beginSecondFactor($name)['secret'];
    $accounts->confirmSecondFactor($name, $password, Accounts::totp((string) Accounts::base32Decode($secret), intdiv($clock, 30_000)));
    return $secret;
};
// A code the app shows half a minute later (one already taken is not taken again).
$code = static function (string $secret) use (&$clock): string {
    $clock += 31_000;
    return Accounts::totp((string) Accounts::base32Decode($secret), intdiv($clock, 30_000));
};

// ------------------------------------------------- part 4: the real registration and sign-in, through the server

[$sa, $accounts, $db] = $serve(['http://localhost:8961']);
$host = 'localhost:8961';
$accounts->addUser('chief', 'admin', 'chief-password-1');
$chiefSecret = $enable($accounts, 'chief', 'chief-password-1');
[$status] = $req($sa, $host, 'POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1', 'code' => $code($chiefSecret)], 'chief');
check($status === 200 && isset($jar['chief']['wge-session']), 'chief signs in with a password and a code');
foreach (['-7' => 'ES256', '-257' => 'RS256'] as $alg => $label) {
    [$status, , $begun] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', ['password' => 'chief-password-1', 'current' => $code($chiefSecret)], 'chief');
    check($status === 200 && $begun['publicKey']['rp']['id'] === 'localhost', "{$label}: registration begins");
    // The challenge and handle the fixture was made with, for this session (as begin would keep them).
    $db->exec('DELETE FROM passkey_challenges');
    $db->prepare("INSERT INTO passkey_challenges (challenge_hash, purpose, binding, user, user_handle, rp_id, created_at) VALUES (?, 'register', ?, 'chief', ?, 'localhost', ?)")
        ->execute([hash('sha256', $fx['registerChallenge']), hash('sha256', $jar['chief']['wge-session']), $fx['userHandle'], $clock]);
    $r = $fx[$alg]['register'];
    [$status, , $made] = $req($sa, $host, 'POST', '/api/account/passkeys', ['name' => 'Chromium の仮想の認証器', 'id' => $r['id'], 'clientDataJSON' => $r['clientDataJSON'], 'attestationObject' => $r['attestationObject'], 'transports' => $r['transports']], 'chief');
    check($status === 200 && ($made['passkey']['name'] ?? null) === 'Chromium の仮想の認証器', "{$label}: the browser's registration is taken ({$status} " . json_encode($made, JSON_UNESCAPED_UNICODE) . ')');
    $row = $db->query('SELECT alg, sign_count, rp_id, user_handle, transports FROM passkeys WHERE credential = ' . $db->quote($r['id']))->fetch(PDO::FETCH_ASSOC);
    check($row !== false && (int) $row['alg'] === (int) $alg && (int) $row['sign_count'] === 1 && $row['rp_id'] === 'localhost' && $row['user_handle'] === $fx['userHandle'] && $row['transports'] === 'internal', "{$label}: kept with its algorithm, count, site, handle and transports");
    // Signing in, in a browser with no session: the server's key, the clock and the cookie are those
    // the fixture's challenge was made with, so the server reads that challenge as one it gave. Both
    // fixtures signed the same challenge: the ES256 one's use is forgotten before the RS256 one.
    $db->prepare("UPDATE passkey_secrets SET value = ? WHERE name = 'sign-in'")->execute([bin2hex($fx['signInKey'])]);
    $db->exec("DELETE FROM passkey_challenges WHERE purpose = 'used'");
    // (The clock goes back for this, and forward again after: codes of the app only go forward.)
    $later = $clock;
    $clock = $fx['signInIssued'] + 1000;
    $jar['visitor'] = ['wge-passkey' => $fx['signInNonce']];
    $s = $fx[$alg]['signIn'];
    $signed = ['id' => $s['id'], 'clientDataJSON' => $s['clientDataJSON'], 'authenticatorData' => $s['authenticatorData'], 'signature' => $s['signature'], 'userHandle' => $s['userHandle']];
    [$status, , $in] = $req($sa, $host, 'POST', '/api/login/passkey', $signed, 'visitor');
    check($status === 200 && ($in['account']['name'] ?? null) === 'chief' && isset($jar['visitor']['wge-session']), "{$label}: the browser's sign-in is taken: chief is signed in ({$status} " . json_encode($in, JSON_UNESCAPED_UNICODE) . ')');
    [$status] = $req($sa, $host, 'GET', '/api/ping', null, 'visitor');
    check($status === 200, "{$label}: and the session works ({$status})");
    [$status, , $again] = $req($sa, $host, 'POST', '/api/login/passkey', $signed, 'visitor');
    check($status === 401 && $again['reason'] === 'passkey-failed', "{$label}: the same answer sent again is refused (the challenge was used)");
    $clock = $later + 1000;
}

// ------------------------------------------------- part 5: the ways in, by who asks

[$sa, $accounts, $db, $audit] = $serve(['http://localhost:8961', 'http://127.0.0.1:8961']);
$jar = [];
$people = ['admin' => 'admin', 'editor' => 'editor', 'writer' => 'writer'];
$secrets = [];
foreach ($people as $name => $role) {
    $accounts->addUser($name, $role, "{$name}-password-1");
    $secrets[$name] = $enable($accounts, $name, "{$name}-password-1");
    $req($sa, $host, 'POST', '/api/login', ['name' => $name, 'password' => "{$name}-password-1", 'code' => $code($secrets[$name])], $name);
}
// Someone who must set up the second step first (required, not done).
$accounts->addUser('fresh', 'writer', 'fresh-password-1');
[$status, , $body] = $req($sa, $host, 'POST', '/api/login', ['name' => 'fresh', 'password' => 'fresh-password-1'], 'fresh');
check($status === 200 && ($body['enroll'] ?? null) === true, 'fresh signs in to set up the second step only');
$ways = [
    ['POST', '/api/login/passkey/begin', 'open'],
    ['POST', '/api/login/passkey', 'open'],
    ['GET', '/api/account/passkeys', 'signed-in'],
    ['POST', '/api/account/passkeys/begin', 'signed-in'],
    ['POST', '/api/account/passkeys', 'signed-in'],
    ['POST', '/api/account/passkeys/1/delete', 'signed-in'],
];
foreach ($ways as [$method, $path, $need]) {
    check(Standalone::routeOf($method, $path) !== null && Standalone::routeOf($method, $path)[2] === $need, "{$method} {$path} has a row needing {$need}");
    foreach ([null, 'writer', 'editor', 'admin', 'fresh'] as $who) {
        [$status, , $reply] = $req($sa, $host, $method, $path, $method === 'POST' ? [] : null, $who);
        $gated = in_array($reply['reason'] ?? '', ['unauthenticated', 'forbidden', 'enroll'], true);
        $expected = $need === 'open' || $who !== null;
        check($expected ? !$gated : $status === 401 && $reply['reason'] === 'unauthenticated', "{$method} {$path} as " . ($who ?? 'no one') . ': ' . ($expected ? 'passes the gate' : '401') . " ({$status} " . json_encode($reply, JSON_UNESCAPED_UNICODE) . ')');
    }
}
foreach ([['GET', '/api/account/passkeys/1'], ['POST', '/api/account/passkeys/x/delete'], ['GET', '/api/login/passkey/begin'], ['POST', '/api/login/passkeys'], ['POST', '/api/account/passkeys/1/rename'], ['POST', '/api/account/passkeys/1234567890/delete']] as [$method, $path]) {
    [$status] = $req($sa, $host, $method, $path, $method === 'POST' ? [] : null, 'admin');
    check($status === 403, "{$method} {$path} is not in the table: 403 ({$status})");
}
[$status, , $body] = $req($sa, $host, 'GET', '/api/account/passkeys', null, 'fresh');
check($status === 200 && $body['passkeys'] === [] && $body['secondFactor'] === false && $body['available'] === true && $body['limit'] === 10, 'one\'s list before the second step: empty, and it says the second step is not set up');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', [], 'fresh');
check($status === 409 && $body['reason'] === 'passkey-needs-second-factor' && $body['message'] === $said('passkey-needs-second-factor'), 'no passkey before the second step: it comes first, before being asked who one is');
check($db->query("SELECT 1 FROM sqlite_master WHERE name = 'passkeys'")->fetchColumn() === false, 'no table yet: nothing was registered (passkey.md §7)');

// ------------------------------------------------- part 6: registering

$rpId = 'localhost';
$origin = 'http://localhost:8961';
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', ['name' => str_repeat('名', 41)], 'writer');
[$status2, , $body2] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', ['name' => 5], 'writer');
check($status === 422 && $body['reason'] === 'passkey-name' && $status2 === 422, 'a name sent to begin is checked before the device is asked (and before who one is)');
$reauth = static function (string $who) use ($req, &$sa, $host, $code, &$secrets): int {
    return $req($sa, $host, 'POST', '/api/account/reauth', ['password' => "{$who}-password-1", 'current' => $code($secrets[$who])], $who)[0];
};
// One's password and a code of one's second step, here and now (as begin asks for them). $pw holds
// passwords changed on the way.
$pw = [];
$own = static function (string $who) use ($code, &$secrets, &$pw): array {
    return ['password' => $pw[$who] ?? "{$who}-password-1", 'current' => $code($secrets[$who])];
};
// The review's finding 1: the ten minutes confirming who one is opens (for any change) are not enough.
check($reauth('writer') === 200, 'writer confirms who they are (the ten minutes for weighty changes)');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', [], 'writer');
check($status === 400 && $body['reason'] === 'bad-request', 'yet adding a passkey asks for the password and a code again, here and now (400 without them)');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', ['password' => 'not-the-password', 'current' => $code($secrets['writer'])], 'writer');
check($status === 409 && $body['reason'] === 'wrong-password' && $body['message'] !== '' && (int) $db->query("SELECT COUNT(*) FROM login_attempts WHERE name = 'writer'")->fetchColumn() === 1, 'a wrong password: 409, the shared words, counted as signing in is');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', ['password' => 'writer-password-1', 'current' => '000000'], 'writer');
check($status === 409 && $body['reason'] === 'current-code-failed', 'a wrong code: 409 current-code-failed');
$db->exec('DELETE FROM login_attempts');
$req($sa, $host, 'POST', '/api/login', ['name' => 'writer', 'password' => 'writer-password-1', 'code' => $code($secrets['writer'])], 'writer-new');
[$status] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer-new');
check($status === 200 && !$accounts->identityConfirmed($jar['writer-new']['wge-session']), 'with them it begins, in a session that did not confirm who it is, and opens no window for other changes');
[$status, , $begun] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
$pk = $begun['publicKey'] ?? [];
check($status === 200 && $pk['rp'] === ['id' => 'localhost', 'name' => 'WebGenEngine'] && $pk['user']['name'] === 'writer' && $pk['user']['displayName'] === 'writer' && strlen((string) Passkeys::bytes($pk['user']['id'], 1, 64)) === 32, 'begin: the site, and the person with a random handle of 32 bytes');
check(array_column($pk['pubKeyCredParams'], 'alg') === [-50, -49, -48, -35, -257, -7] && $pk['attestation'] === 'none' && $pk['authenticatorSelection'] === ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'] && $pk['excludeCredentials'] === [] && $pk['timeout'] === 300_000 && preg_match('/^[A-Za-z0-9_-]{43}$/D', $pk['challenge']) === 1, 'begin: ML-DSA-87, -65, -44, ES384, RS256, then ES256, none, a passkey kept on the device, verified, 5 minutes, a challenge of 32 bytes');
check($db->query("SELECT challenge_hash FROM passkey_challenges WHERE purpose = 'register' AND binding = " . $db->quote(hash('sha256', $jar['writer']['wge-session'])))->fetchAll(PDO::FETCH_COLUMN) === [hash('sha256', $pk['challenge'])], 'only the challenge\'s hash is kept, one for the session');
$handles = ['writer' => $pk['user']['id']];
$key1 = new TestAuthenticator(-7);
// Registers $auth for $who: begin, then the answer (spoilt by $o); [status, body].
$register = static function (string $who, TestAuthenticator $auth, string $name = '仕事のパソコン', array $o = [], ?string $as = null) use ($req, &$sa, $host, $rpId, $origin, &$handles, $own): array {
    [$status, , $begun] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own($who), $who);
    if ($status !== 200) {
        return [$status, $begun];
    }
    $handles[$who] = $begun['publicKey']['user']['id'];
    $answer = $auth->register($rpId, $origin, $o['challenge'] ?? $begun['publicKey']['challenge'], $o);
    unset($o['challenge']);
    [$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys', ($o['body'] ?? []) + ['name' => $name] + $answer, $as ?? $who);
    return [$status, $body];
};
[$status, $body] = $register('writer', $key1, '仕事のパソコン', ['body' => ['transports' => ['internal', 'hybrid', 'warp', 'internal']]]);
check($status === 200 && $body['passkey']['name'] === '仕事のパソコン' && $body['passkey']['usedAt'] === null && $body['passkey']['here'] === true && $body['passkey']['synced'] === false, 'a P-256 passkey is registered, with its name ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check($db->query("SELECT transports FROM passkeys WHERE user = 'writer'")->fetchColumn() === 'internal,hybrid', 'transports: known words only, once each');
[$status, , $list] = $req($sa, $host, 'GET', '/api/account/passkeys', null, 'writer');
check($status === 200 && count($list['passkeys']) === 1 && $list['passkeys'][0]['name'] === '仕事のパソコン' && $list['secondFactor'] === true, 'it is in one\'s list');
[$status, , $begun] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
check($begun['publicKey']['user']['id'] === $handles['writer'] && $begun['publicKey']['excludeCredentials'] === [['type' => 'public-key', 'id' => Passkeys::b64($key1->credential), 'transports' => ['internal', 'hybrid']]], 'the next begin: the same handle, and the passkey there is excluded');
[$status, $body] = $register('writer', new TestAuthenticator(-257), 'スマートフォン', ['flags' => TestAuthenticator::UP | TestAuthenticator::UV | TestAuthenticator::AT | TestAuthenticator::BE | TestAuthenticator::BS]);
check($status === 200 && $body['passkey']['synced'] === true, 'an RSA passkey that may be synced (BE, BS) is registered, and says so');
[$status, $body] = $register('writer', new TestAuthenticator(-7), 'セキュリティキー', ['extensions' => ['credProtect' => 2]]);
check($status === 200, 'one with extensions after its key (ED) is registered: they are read past');

// One check spoilt at a time: each is refused, and nothing is kept.
$count = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM passkeys')->fetchColumn();
$before = $count();
$spoilt = [
    'a name that is empty' => [['body' => ['name' => '  ']], 422, 'passkey-name'],
    'a name of 41 characters' => [['body' => ['name' => str_repeat('名', 41)]], 422, 'passkey-name'],
    'a name with a line end' => [['body' => ['name' => "仕事\nのパソコン"]], 422, 'passkey-name'],
    'the type of a sign-in' => [['type' => 'webauthn.get'], 422, 'passkey-invalid'],
    'another origin' => [['origin' => 'http://localhost:8962'], 422, 'passkey-invalid'],
    'the origin of the site\'s pages' => [['origin' => 'http://localhost:8082'], 422, 'passkey-invalid'],
    'crossOrigin true (in another site\'s frame)' => [['crossOrigin' => true], 422, 'passkey-invalid'],
    'crossOrigin as text' => [['crossOrigin' => 'false'], 422, 'passkey-invalid'],
    'a topOrigin' => [['clientData' => '{"type":"webauthn.create","challenge":"%s","origin":"http://localhost:8961","crossOrigin":false,"topOrigin":"http://localhost:8961"}'], 422, 'passkey-invalid'],
    'a challenge never given' => [['challenge' => Passkeys::b64(random_bytes(32))], 409, 'passkey-expired'],
    'a challenge of another length' => [['challenge' => Passkeys::b64(random_bytes(31))], 422, 'passkey-invalid'],
    'attestation "packed"' => [['fmt' => 'packed', 'attStmt' => ['alg' => -7, 'sig' => new CborBytes('x')]], 422, 'passkey-attestation'],
    'none with a statement' => [['attStmt' => ['x' => 1]], 422, 'passkey-attestation'],
    'none with an empty array for a statement' => [['attStmt' => new CborList([])], 422, 'passkey-attestation'],
    'another key in the attestation object' => [['extra' => ['ext' => 1]], 422, 'passkey-invalid'],
    'another site\'s hash' => [['rpId' => 'example.com'], 422, 'passkey-invalid'],
    'the site\'s hash in capitals' => [['rpId' => 'LOCALHOST'], 422, 'passkey-invalid'],
    'no user verification (UV)' => [['flags' => TestAuthenticator::UP | TestAuthenticator::AT], 422, 'passkey-invalid'],
    'no user presence (UP)' => [['flags' => TestAuthenticator::UV | TestAuthenticator::AT], 422, 'passkey-invalid'],
    'no key (AT)' => [['flags' => TestAuthenticator::UP | TestAuthenticator::UV], 422, 'passkey-invalid'],
    'BS without BE' => [['flags' => TestAuthenticator::UP | TestAuthenticator::UV | TestAuthenticator::AT | TestAuthenticator::BS], 422, 'passkey-invalid'],
    'another credential in the data than the one named' => [['credentialInData' => random_bytes(32)], 422, 'passkey-invalid'],
    'bytes after the end' => [['tail' => "\x00"], 422, 'passkey-invalid'],
    'extensions without ED' => [['tail' => TestAuthenticator::cbor(['credProtect' => 2])], 422, 'passkey-invalid'],
    'a key of EdDSA' => [['cose' => [1 => 1, 3 => -8, -1 => 6, -2 => new CborBytes(str_repeat("\x01", 32))]], 422, 'passkey-invalid'],
    'a point off the curve' => [['cose' => [1 => 2, 3 => -7, -1 => 1, -2 => new CborBytes(str_repeat("\x01", 32)), -3 => new CborBytes(str_repeat("\x02", 32))]], 422, 'passkey-invalid'],
    'an RSA key with e = 1 (signed with no key at all)' => [['cose' => [1 => 3, 3 => -257, -1 => new CborBytes("\xc1" . random_bytes(254) . "\x01"), -2 => new CborBytes("\x01")]], 422, 'passkey-invalid'],
    'an id of 8 bytes' => [['body' => ['id' => Passkeys::b64(random_bytes(8))]], 400, 'bad-request'],
    'an attestation object past 8 KiB' => [['body' => ['attestationObject' => Passkeys::b64(random_bytes(8193))]], 400, 'bad-request'],
    'transports that are not a list' => [['body' => ['transports' => 'usb']], 400, 'bad-request'],
    'no name' => [['body' => ['name' => null]], 400, 'bad-request'],
];
foreach ($spoilt as $what => [$o, $wantStatus, $wantReason]) {
    if (isset($o['clientData'])) {
        [, , $b] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
        $o['clientData'] = sprintf($o['clientData'], $b['publicKey']['challenge']);
        $o['challenge'] = $b['publicKey']['challenge'];
        $answer = (new TestAuthenticator(-7))->register($rpId, $origin, $o['challenge'], $o);
        [$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys', ['name' => 'x'] + $answer, 'writer');
    } else {
        [$status, $body] = $register('writer', new TestAuthenticator(-7), 'x', $o);
    }
    check($status === $wantStatus && ($body['reason'] ?? null) === $wantReason && ($body['message'] ?? '') !== '', "registering with {$what}: {$wantStatus} {$wantReason} ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
check($count() === $before, 'none of those was kept');
// The challenge: once, in time, from the session that began.
[, , $b] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
$auth = new TestAuthenticator(-7);
$answer = ['name' => '二度'] + $auth->register($rpId, $origin, $b['publicKey']['challenge']);
[$first] = $req($sa, $host, 'POST', '/api/account/passkeys', $answer, 'writer');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys', $answer, 'writer');
check($first === 200 && $status === 409 && $body['reason'] === 'passkey-expired', 'a registration\'s challenge is taken once');
[, , $b] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
$clock += Passkeys::CHALLENGE_MS;
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys', ['name' => '遅い'] + (new TestAuthenticator(-7))->register($rpId, $origin, $b['publicKey']['challenge']), 'writer');
check($status === 409 && $body['reason'] === 'passkey-expired', 'a registration\'s challenge lasts 5 minutes');
check($reauth('writer') === 200, 'writer confirms who they are again (the 10 minutes went by)');
[, , $b] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
[, , $b2] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys', ['name' => '前の'] + (new TestAuthenticator(-7))->register($rpId, $origin, $b['publicKey']['challenge']), 'writer');
check($status === 409 && $body['reason'] === 'passkey-expired', 'beginning again drops the challenge before (one registration at a time for a session)');
// Another session of the same person: its challenge is its own.
$req($sa, $host, 'POST', '/api/login', ['name' => 'writer', 'password' => 'writer-password-1', 'code' => $code($secrets['writer'])], 'writer-2');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys', ['name' => '別の画面'] + (new TestAuthenticator(-7))->register($rpId, $origin, $b2['publicKey']['challenge']), 'writer-2');
check($status === 409 && $body['reason'] === 'passkey-expired', 'another session cannot finish this session\'s registration');
// Another person: the challenge is bound to the session and the person.
[, , $b] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own('writer'), 'writer');
check($reauth('editor') === 200, 'editor confirms who they are');
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/passkeys', ['name' => '他人の'] + (new TestAuthenticator(-7))->register($rpId, $origin, $b['publicKey']['challenge']), 'editor');
check($status === 409 && $body['reason'] === 'passkey-expired', 'another person cannot finish it either');
// One credential is one person's.
[$status, $body] = $register('editor', $key1, '借り物');
check($status === 409 && $body['reason'] === 'passkey-exists', 'a credential registered to someone is not registered to another (409 passkey-exists)');
[$status, $body] = $register('writer', $key1, 'もう一度');
check($status === 409 && $body['reason'] === 'passkey-exists', 'nor twice to the same person');
// At the address 127.0.0.1 there are no passkeys (WebAuthn takes no IP address for a site).
$req($sa, '127.0.0.1:8961', 'POST', '/api/login', ['name' => 'admin', 'password' => 'admin-password-1', 'code' => $code($secrets['admin'])], 'admin-ip');
[$status, , $body] = $req($sa, '127.0.0.1:8961', 'POST', '/api/account/passkeys/begin', [], 'admin-ip');
check($status === 409 && $body['reason'] === 'passkey-address', 'begin at an IP address: 409 passkey-address');
[$status, , $body] = $req($sa, '127.0.0.1:8961', 'GET', '/api/account/passkeys', null, 'admin-ip');
check($status === 200 && $body['available'] === false && $body['reason'] === 'passkey-address' && $body['message'] === $said('passkey-address'), 'the list at an IP address says passkeys cannot be used here');
[$status, , $body] = $req($sa, '127.0.0.1:8961', 'POST', '/api/login/passkey/begin', [], 'visitor-ip');
check($status === 409 && $body['reason'] === 'passkey-address' && !isset($jar['visitor-ip']), 'nor signing in there');
// Ten at most.
$n = (int) $db->query("SELECT COUNT(*) FROM passkeys WHERE user = 'writer'")->fetchColumn();
for ($i = $n; $i < Passkeys::PER_PERSON; $i++) {
    $register('writer', new TestAuthenticator(-7), "鍵 {$i}");
}
check((int) $db->query("SELECT COUNT(*) FROM passkeys WHERE user = 'writer'")->fetchColumn() === 10, 'up to ten passkeys for one person');
[$status, $body] = $register('writer', new TestAuthenticator(-7), '十一個目');
check($status === 409 && $body['reason'] === 'passkey-limit', 'the eleventh: 409 passkey-limit');

// ------------------------------------------------- part 7: signing in

// Signs in with $auth in the browser $who (begin, then the answer spoilt by $o); [status, body, headers].
$signIn = static function (string $who, TestAuthenticator $auth, string $handle, array $o = [], ?string $finishAs = null) use ($req, &$sa, $host, $rpId, $origin): array {
    [$status, $headers, $begun] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], $who);
    if ($status !== 200) {
        return [$status, $begun, $headers];
    }
    $answer = $auth->signIn($rpId, $origin, $o['challenge'] ?? $begun['publicKey']['challenge'], $handle, $o);
    unset($o['challenge']);
    [$status, $headers, $body] = $req($sa, $host, 'POST', '/api/login/passkey', ($o['body'] ?? []) + $answer, $finishAs ?? $who);
    return [$status, $body, $headers];
};
$jar['phone'] = [];
[$status, $headers, $begun] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'phone');
check($status === 200 && $begun['publicKey'] === ['challenge' => $begun['publicKey']['challenge'], 'rpId' => 'localhost', 'timeout' => 300_000, 'userVerification' => 'required', 'allowCredentials' => []] && strlen($begun['publicKey']['challenge']) === 54, 'sign-in begins: this site, verified, any passkey the device has for it, a challenge of 40 bytes');
check(preg_match('/^wge-passkey=[A-Za-z0-9_-]{43}; Path=\/; HttpOnly; SameSite=Strict; Max-Age=300$/D', $headers['Set-Cookie'] ?? '') === 1, 'and binds its challenge to a cookie of its own: HttpOnly, Strict, 5 minutes');
$jar['phone'] = [];
$clock += 1000;
[$status, $body, $headers] = $signIn('phone', $key1, $handles['writer']);
check($status === 200 && $body['account'] === ['name' => 'writer', 'role' => 'writer', 'can' => ['edit']] && preg_match('/^wge-session=[A-Za-z0-9_-]{43}; Path=\/; HttpOnly; SameSite=Strict$/D', $headers['Set-Cookie'] ?? '') === 1, 'writer signs in with the passkey alone: a session, as with a password and a code');
[$status, , $body] = $req($sa, $host, 'GET', '/api/ping', null, 'phone');
check($status === 200 && $body['account']['name'] === 'writer', 'ping says who');
check($accounts->passedSecond($jar['phone']['wge-session']), 'the session is marked as having passed the second step (passkey.md §2.2)');
$row = $db->query('SELECT sign_count, used_at FROM passkeys WHERE credential = ' . $db->quote(Passkeys::b64($key1->credential)))->fetch(PDO::FETCH_ASSOC);
check((int) $row['sign_count'] === 1 && (int) $row['used_at'] === $clock, 'the passkey\'s count and the time it was used are kept');
[$status, , $body] = $req($sa, $host, 'GET', '/api/account', null, 'phone');
check($status === 200 && array_keys($body) === ['wge', 'ok', 'account', 'secondFactor', 'sessions', 'lang'], 'one\'s account page answers as before (and the language chosen, admin-english.md §4.1), passkeys apart (their own way)');
// A session the browser brought ends, as at signing in.
$old = $jar['phone']['wge-session'];
[$status] = $signIn('phone', $key1, $handles['writer']);
check($status === 200 && $jar['phone']['wge-session'] !== $old && $accounts->session($old) === null, 'signing in again with a passkey ends the session the browser had');

// Every failure answers the same, and nothing is opened.
$failedBody = null;
$same = true;
$cases = [
    'the type of a registration' => ['type' => 'webauthn.create'],
    'another origin' => ['origin' => 'http://localhost:8962'],
    'the other address of the editor' => ['origin' => 'http://127.0.0.1:8961'],
    'crossOrigin true' => ['crossOrigin' => true],
    'another site\'s hash' => ['rpId' => 'example.com'],
    'no user verification (UV)' => ['flags' => TestAuthenticator::UP],
    'no user presence (UP)' => ['flags' => TestAuthenticator::UV],
    'a key (AT) in a sign-in' => ['flags' => TestAuthenticator::UP | TestAuthenticator::UV | TestAuthenticator::AT],
    'BS without BE' => ['flags' => TestAuthenticator::UP | TestAuthenticator::UV | TestAuthenticator::BS],
    'BE and BS set now, not at registration' => ['flags' => TestAuthenticator::UP | TestAuthenticator::UV | TestAuthenticator::BE | TestAuthenticator::BS],
    'bytes after the end' => ['tail' => "\x00"],
    'a signature of another key' => ['key' => (new TestAuthenticator(-7))->key],
    'a signature that is not one' => ['signature' => Passkeys::b64(random_bytes(70))],
    'another person\'s handle' => ['handle' => Passkeys::b64(random_bytes(32))],
    'a count that went back' => ['count' => 0],
    'a challenge never given' => ['challenge' => Passkeys::b64(random_bytes(32))],
];
$jar['thief'] = [];
foreach ($cases as $what => $o) {
    $key1->count = (int) $db->query('SELECT sign_count FROM passkeys WHERE credential = ' . $db->quote(Passkeys::b64($key1->credential)))->fetchColumn();
    [$status, $body] = $signIn('thief', $key1, $handles['writer'], $o);
    $failedBody ??= $body;
    $same = $same && $body === $failedBody;
    check($status === 401 && ($body['reason'] ?? null) === 'passkey-failed' && !isset($jar['thief']['wge-session']), "signing in with {$what}: 401 passkey-failed ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
    // The name's failures are counted: cleared here so the limit is tried apart (below).
    $db->exec('DELETE FROM login_attempts');
}
check($same && $failedBody === ['wge' => 1, 'ok' => false, 'reason' => 'passkey-failed', 'message' => $said('passkey-failed')], 'every failure has the same answer');
// The screens show these as they are, beside their own sentences: each one ends (third review, L4).
check(array_filter(array_keys(Passkeys::MESSAGES), static fn (string $r): bool => !str_ends_with($said($r), '。')) === [] && $failedBody['message'] === 'パスキーでログインできませんでした。もう一度試すか、ユーザー名とパスワードでログインしてください。', 'every refusal of the passkeys ends with 「。」: ' . json_encode(array_filter(array_keys(Passkeys::MESSAGES), static fn (string $r): bool => !str_ends_with($said($r), '。'))));
// The count standing still is refused too (a copy of the authenticator may have signed).
$key1->count = (int) $db->query('SELECT sign_count FROM passkeys WHERE credential = ' . $db->quote(Passkeys::b64($key1->credential)))->fetchColumn();
[$status] = $signIn('thief', $key1, $handles['writer'], ['count' => $key1->count]);
check($status === 401, 'a count that stands still is refused');
$db->exec('DELETE FROM login_attempts');
// The challenge: once, in time, in the browser that began.
[, , $b] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'phone');
$answer = $key1->signIn($rpId, $origin, $b['publicKey']['challenge'], $handles['writer']);
[$first] = $req($sa, $host, 'POST', '/api/login/passkey', $answer, 'phone');
$answer2 = $key1->signIn($rpId, $origin, $b['publicKey']['challenge'], $handles['writer']);
[$status] = $req($sa, $host, 'POST', '/api/login/passkey', $answer2, 'phone');
check($first === 200 && $status === 401, 'a sign-in\'s challenge is taken once, even with a new signature over it');
$jar['other'] = [];
$req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'other');
[$status] = $signIn('phone', $key1, $handles['writer'], [], 'other');
check($status === 401 && isset($jar['other']['wge-passkey']), 'another browser (with a cookie of its own) cannot use this browser\'s challenge');
[, , $b] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'phone');
[$status] = $req($sa, $host, 'POST', '/api/login/passkey', $key1->signIn($rpId, $origin, $b['publicKey']['challenge'], $handles['writer']), null);
check($status === 401, 'nor a request with no cookie');
[, , $b] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'phone');
$clock += Passkeys::CHALLENGE_MS;
[$status] = $req($sa, $host, 'POST', '/api/login/passkey', $key1->signIn($rpId, $origin, $b['publicKey']['challenge'], $handles['writer']), 'phone');
check($status === 401, 'a sign-in\'s challenge lasts 5 minutes');
$db->exec('DELETE FROM login_attempts');
[, , $b] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'phone');
[, , $b2] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'phone');
[$status] = $req($sa, $host, 'POST', '/api/login/passkey', $key1->signIn($rpId, $origin, $b['publicKey']['challenge'], $handles['writer']), 'phone');
[$status2] = $req($sa, $host, 'POST', '/api/login/passkey', $key1->signIn($rpId, $origin, $b2['publicKey']['challenge'], $handles['writer']), 'phone');
check($status === 401 && $status2 === 200, 'the same browser beginning again drops its challenge before');
$db->exec('DELETE FROM login_attempts');
// A passkey that does not count (synced ones): both 0 is fine, again and again.
$zero = new TestAuthenticator(-7);
$reauth('editor');
$register('editor', $zero, '同期のパスキー', ['count' => 0]);
$jar['tablet'] = [];
[$s1] = $signIn('tablet', $zero, $handles['editor'], ['count' => 0]);
[$s2] = $signIn('tablet', $zero, $handles['editor'], ['count' => 0]);
check($s1 === 200 && $s2 === 200, 'a passkey whose count stays 0 signs in each time');
[$s3] = $signIn('tablet', $zero, $handles['editor'], ['count' => 5]);
[$s4] = $signIn('tablet', $zero, $handles['editor'], ['count' => 0]);
check($s3 === 200 && $s4 === 401, 'once it counted, 0 is going back');
$db->exec('DELETE FROM login_attempts');
// The review's finding 5: whether a passkey may be synced (BE) does not change after registration.
$synced = new TestAuthenticator(-7);
$register('editor', $synced, '同期される鍵', ['count' => 0, 'flags' => TestAuthenticator::UP | TestAuthenticator::UV | TestAuthenticator::AT | TestAuthenticator::BE | TestAuthenticator::BS]);
[$withBe] = $signIn('tablet', $synced, $handles['editor'], ['count' => 0, 'flags' => TestAuthenticator::UP | TestAuthenticator::UV | TestAuthenticator::BE]);
[$withoutBe] = $signIn('tablet', $synced, $handles['editor'], ['count' => 0, 'flags' => TestAuthenticator::UP | TestAuthenticator::UV]);
check($withBe === 200 && $withoutBe === 401, 'a passkey registered as one that may be synced (BE) signs in with BE (BS may change), not without it');
$db->exec('DELETE FROM login_attempts');
// A passkey no one has.
[$status, $body] = $signIn('thief', new TestAuthenticator(-7), Passkeys::b64(random_bytes(32)));
check($status === 401 && $body === $failedBody, 'a passkey no one registered: the same answer');
check($db->query("SELECT name FROM login_attempts")->fetchAll(PDO::FETCH_COLUMN) === ['?'], 'and it is counted under "?", as names no one can have are');
$db->exec('DELETE FROM login_attempts');
// The shape is checked before anything is counted.
foreach (['no id' => ['id' => null], 'a handle of 65 bytes' => ['userHandle' => Passkeys::b64(random_bytes(65))], 'no handle' => ['userHandle' => null], 'authenticatorData of 36 bytes' => ['authenticatorData' => Passkeys::b64(random_bytes(36))], 'a signature past ML-DSA-87\'s 4627 bytes' => ['signature' => Passkeys::b64(random_bytes(4628))]] as $what => $spoil) {
    [$status, $body] = $signIn('thief', $key1, $handles['writer'], ['body' => $spoil]);
    check($status === 400 && $body['reason'] === 'bad-request', "signing in with {$what}: 400 bad-request");
}
[$status, , $body] = $req($sa, $host, 'POST', '/api/login/passkey', ['id' => str_repeat('A', 70_000)], 'thief');
check($status === 400 && $body['reason'] === 'bad-request', 'a body past 64 KiB: 400');
check((int) $db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn() === 0, 'none of those was counted');

// ------------------------------------------------- part 8: the limit on tries, as signing in has it

$key1->count = (int) $db->query('SELECT sign_count FROM passkeys WHERE credential = ' . $db->quote(Passkeys::b64($key1->credential)))->fetchColumn();
for ($i = 0; $i < 5; $i++) {
    $signIn('thief', $key1, $handles['writer'], ['origin' => 'http://evil.example']);
}
check((int) $db->query("SELECT COUNT(*) FROM login_attempts WHERE name = 'writer'")->fetchColumn() === 5, 'failures with writer\'s passkey are counted under writer');
[$status, , $body] = $req($sa, $host, 'POST', '/api/login', ['name' => 'writer', 'password' => 'writer-password-1', 'code' => $code($secrets['writer'])], 'phone');
check($status === 429, 'after five, writer\'s password is refused: one count for both ways (passkey.md §2.7)');
[$status, $body] = $signIn('thief', $key1, $handles['writer'], ['origin' => 'http://evil.example']);
check($status === 429 && $body['reason'] === 'throttled' && $body['message'] !== '' && (int) $db->query("SELECT COUNT(*) FROM login_attempts WHERE name = 'writer'")->fetchColumn() === 5, 'a sixth failure: 429 (the shared words), and nothing more is written');
// The review's finding 2: a signature that checks out cannot be guessed, so others' failures do not stop it.
[$status, $body] = $signIn('phone', $key1, $handles['writer']);
check($status === 200 && $body['account']['name'] === 'writer', 'writer\'s right passkey still signs in past the limit (only failures are counted)');
// With 100 failures in all (the whole server's limit), it still does.
$db->exec('DELETE FROM login_attempts');
$insert = $db->prepare("INSERT INTO login_attempts (name, at) VALUES ('?', ?)");
for ($i = 0; $i < 1000; $i++) {
    $insert->execute([$clock]);
}
[$status] = $req($sa, $host, 'POST', '/api/login', ['name' => 'editor', 'password' => 'editor-password-1', 'code' => $code($secrets['editor'])], 'editor-pw');
[$status2] = $signIn('phone', $key1, $handles['writer']);
check($status === 429 && $status2 === 200, 'past the whole server\'s limit: passwords wait, a passkey still signs in');
$db->exec('DELETE FROM login_attempts');
for ($i = 0; $i < 3; $i++) {
    $req($sa, $host, 'POST', '/api/login', ['name' => 'writer', 'password' => 'wrong-password-1'], 'thief');
}
[$status] = $signIn('phone', $key1, $handles['writer']);
check($status === 200 && (int) $db->query("SELECT COUNT(*) FROM login_attempts WHERE name = 'writer'")->fetchColumn() === 0, 'signing in with a passkey clears the name\'s failures, as a password and a code do');

// The record of changes: the sign-in as signing in is recorded.
$lines = array_map(static fn (string $l): array => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($audit))));
$passkeyLines = array_values(array_filter($lines, static fn (array $l): bool => str_starts_with($l['path'], '/api/login/passkey')));
check($passkeyLines !== [] && array_filter($passkeyLines, static fn (array $l): bool => $l['path'] === '/api/login/passkey/begin') === [], 'beginning a sign-in is not recorded (anyone could fill the record)');
$byStatus = static fn (int $s, string $actor): bool => array_filter($passkeyLines, static fn (array $l): bool => $l['status'] === $s && $l['actor'] === $actor) !== [];
check($byStatus(200, 'writer') && $byStatus(401, 'writer') && $byStatus(401, ''), 'a sign-in is recorded under its person; a failure under the passkey\'s owner, or no one when it is no one\'s');
check(array_filter($passkeyLines, static fn (array $l): bool => in_array($l['status'], [400, 429], true)) === [], 'refusals before the check (the shape, the limit) are not recorded');
check(array_filter($lines, static fn (array $l): bool => $l['path'] === '/api/account/passkeys' && $l['actor'] === 'writer' && $l['status'] === 200) !== [], 'registering is recorded under its person');

// ------------------------------------------------- part 9: deleting, and the second step taking passkeys with it

$jar['writer-phone'] = [];
$signIn('writer-phone', $key1, $handles['writer']);
$writerPhone = $jar['writer-phone']['wge-session'];
$clock += 11 * 60_000;
$id1 = (int) $db->query('SELECT id FROM passkeys WHERE credential = ' . $db->quote(Passkeys::b64($key1->credential)))->fetchColumn();
[$status, , $body] = $req($sa, $host, 'POST', "/api/account/passkeys/{$id1}/delete", [], 'writer');
check($status === 403 && $body['reason'] === 'reauth', 'deleting a passkey needs one to confirm who one is');
$reauth('writer');
$editorKey = (int) $db->query("SELECT id FROM passkeys WHERE user = 'editor'")->fetchColumn();
[$status, , $body] = $req($sa, $host, 'POST', "/api/account/passkeys/{$editorKey}/delete", [], 'writer');
check($status === 404 && $body['reason'] === 'no-passkey' && (int) $db->query("SELECT COUNT(*) FROM passkeys WHERE id = {$editorKey}")->fetchColumn() === 1, 'one cannot delete another person\'s passkey (404, and it stays)');
[$status, , $body] = $req($sa, $host, 'POST', "/api/account/passkeys/{$id1}/delete", [], 'writer');
check($status === 200 && $body['ended'] >= 1 && $accounts->session($writerPhone) === null && $accounts->session($jar['writer']['wge-session']) !== null, 'deleting one\'s passkey ends one\'s other sessions (the one opened with it too); this one goes on');
[$status, , $body] = $req($sa, $host, 'POST', "/api/account/passkeys/{$id1}/delete", [], 'writer');
check($status === 404 && $body['reason'] === 'no-passkey', 'a passkey deleted already: 404');
$jar['after'] = [];
[$status] = $signIn('after', $key1, $handles['writer']);
check($status === 401, 'a deleted passkey no longer signs in');

// The second step set up again (another phone): the passkeys stay.
$zeroCount = (int) $db->query("SELECT COUNT(*) FROM passkeys WHERE user = 'editor'")->fetchColumn();
$newSecret = $accounts->beginSecondFactor('editor')['secret'];
$moved = $accounts->confirmSecondFactor('editor', 'editor-password-1', Accounts::totp((string) Accounts::base32Decode($newSecret), intdiv($clock, 30_000)), '', $code($secrets['editor']));
$secrets['editor'] = $newSecret;
check($moved['ok'] && (int) $db->query("SELECT COUNT(*) FROM passkeys WHERE user = 'editor'")->fetchColumn() === $zeroCount && $zeroCount > 0, 'moving the second step to another phone keeps the passkeys');
// Taken off by an admin: the passkeys go with it (a foreign key, passkey.md §2.1).
$accounts->resetSecondFactor('editor');
check((int) $db->query("SELECT COUNT(*) FROM passkeys WHERE user = 'editor'")->fetchColumn() === 0, 'an admin taking someone\'s second step off takes their passkeys too');
$jar['tablet'] = [];
[$status] = $signIn('tablet', $zero, $handles['editor'], ['count' => 6]);
check($status === 401, 'and they no longer sign in');
check(!in_array('editor', Passkeys::holders($db), true) && in_array('writer', Passkeys::holders($db), true), 'holders(): who has a passkey');
check(Passkeys::needsMoreThanPassword($accounts, 'writer') && !Passkeys::needsMoreThanPassword($accounts, 'editor') && !Passkeys::needsMoreThanPassword($accounts, 'fresh'), 'needsMoreThanPassword() is the gate\'s own test: someone with a passkey always has the second step');
// A passkey's owner without the second step is refused at signing in too (were the foreign key not there).
$keyA = new TestAuthenticator(-7);
$reauth('admin');
$register('admin', $keyA, '管理者の鍵');
$db->exec('PRAGMA foreign_keys = OFF');
$db->exec("DELETE FROM second_factors WHERE user = 'admin'");
$db->exec('PRAGMA foreign_keys = ON');
$jar['admin-phone'] = [];
[$status] = $signIn('admin-phone', $keyA, $handles['admin']);
check($status === 401, 'a passkey whose owner has no second step does not sign in (checked at signing in too)');
// Disabled people do not sign in.
$secrets['admin'] = $enable($accounts, 'admin', 'admin-password-1');
$keyB = new TestAuthenticator(-7);
$req($sa, $host, 'POST', '/api/login', ['name' => 'admin', 'password' => 'admin-password-1', 'code' => $code($secrets['admin'])], 'admin');
$reauth('admin');
[$status] = $register('admin', $keyB, '管理者の鍵 2');
$accounts->addUser('chief', 'admin', 'chief-password-1');
$accounts->setDisabled('admin', true);
[$status2] = $signIn('admin-phone', $keyB, $handles['admin']);
check($status === 200 && $status2 === 401, 'a disabled person does not sign in with a passkey');
$accounts->setDisabled('admin', false);

// Taken off by its owner (where it is optional), by the command line and by the operator's file.
$reset = $tmp . '/reset-second-factor.txt';
[$osa, $oaccounts, $odb] = $serve(['http://localhost:8961'], required: false, resetFile: $reset);
$sa = $osa;
$oaccounts->addUser('solo', 'admin', 'solo-password-1');
$oaccounts->addUser('pal', 'editor', 'pal-password-1');
$secrets['solo'] = $enable($oaccounts, 'solo', 'solo-password-1');
$secrets['pal'] = $enable($oaccounts, 'pal', 'pal-password-1');
foreach (['solo', 'pal'] as $who) {
    $req($sa, $host, 'POST', '/api/login', ['name' => $who, 'password' => "{$who}-password-1", 'code' => $code($secrets[$who])], $who);
    $reauth($who);
    $register($who, new TestAuthenticator(-7), "{$who} の鍵");
}
check(Passkeys::holders($odb) === ['pal', 'solo'], 'both have a passkey');
[$status] = $req($sa, $host, 'POST', '/api/account/second-factor/remove', ['password' => 'solo-password-1', 'current' => $code($secrets['solo'])], 'solo');
check($status === 200 && Passkeys::holders($odb) === ['pal'], 'taking off one\'s own second step (optional) takes one\'s passkeys too');
file_put_contents($reset, "pal\n");
touch($reset, time() - 10);
$req($sa, $host, 'GET', '/api/ping', null, null);
check(Passkeys::holders($odb) === [] && !is_file($reset), 'the operator\'s file (reset-second-factor.txt) takes them too');

// ------------------------------------------------- part 9b: a passkey added by someone else does not outlive the clean-up (the review's finding 1)

$told = [];
[$vsa, $vaccounts, $vdb] = $serve(['http://localhost:8961'], onAdded: static function (string $name, array $passkey) use (&$told): void {
    $told[] = [$name, $passkey['name']];
});
$sa = $vsa;
$vaccounts->addUser('boss', 'admin', 'boss-password-1');
$vaccounts->addUser('victim', 'editor', 'victim-password-1');
$secrets['boss'] = $enable($vaccounts, 'boss', 'boss-password-1');
$secrets['victim'] = $enable($vaccounts, 'victim', 'victim-password-1');
$in = static function (string $who, string $as) use ($req, &$sa, $host, $code, &$secrets, &$pw): array {
    return $req($sa, $host, 'POST', '/api/login', ['name' => $who, 'password' => $pw[$who] ?? "{$who}-password-1", 'code' => $code($secrets[$who])], $as);
};
// Adds $a to $who's passkeys from the browser $as (begin and finish there); the finish's status.
$add = static function (string $as, string $who, TestAuthenticator $a, string $name = 'Windows の Chrome') use ($req, &$sa, $host, $rpId, $origin, $own, &$handles): int {
    [, , $b] = $req($sa, $host, 'POST', '/api/account/passkeys/begin', $own($who), $as);
    if (!isset($b['publicKey'])) {
        return 0;
    }
    $handles[$who] = $b['publicKey']['user']['id'];
    return $req($sa, $host, 'POST', '/api/account/passkeys', ['name' => $name] + $a->register($rpId, $origin, $b['publicKey']['challenge']), $as)[0];
};
$evil = new TestAuthenticator(-7);
$evilIn = static function () use ($signIn, $evil, &$handles, &$jar): int {
    $jar['evil-browser'] = [];
    return $signIn('evil-browser', $evil, $handles['victim'])[0];
};
$victimKeys = static fn (): int => (int) $vdb->query("SELECT COUNT(*) FROM passkeys WHERE user = 'victim'")->fetchColumn();
$in('boss', 'boss');
$in('victim', 'victim');
// Whoever has victim's password and two codes (a relaying phishing page) adds a passkey named like a device.
$in('victim', 'attacker');
check($add('attacker', 'victim', $evil) === 200 && $evilIn() === 200, 'with victim\'s password and two codes, someone else adds a passkey and signs in with it');
check($told === [['victim', 'Windows の Chrome']], 'the one place a passkey added is told of (onAdded, for the e-mail notices) heard of it');
// Victim is told: at every sign-in for 7 days, and on the account page.
[$status, , $body] = $in('victim', 'victim');
check($status === 200 && count($body['newPasskeys'] ?? []) === 1 && $body['newPasskeys'][0]['name'] === 'Windows の Chrome' && isset($body['newPasskeys'][0]['id'], $body['newPasskeys'][0]['createdAt']), 'victim\'s next sign-in with the password says a passkey was added lately');
[, , $body] = $req($sa, $host, 'GET', '/api/account/passkeys', null, 'victim');
check(($body['passkeys'][0]['recent'] ?? null) === true, 'and the account page marks it as added lately');
[, , $body] = $in('boss', 'boss');
check(!array_key_exists('newPasskeys', $body), 'someone with no passkey added lately is told nothing (the answer as before)');
// The admins' list says who has passkeys, and how many; the others' rows are as they were.
[, , $body] = $req($sa, $host, 'GET', '/api/users', null, 'boss');
$rows = array_column($body['users'], null, 'name');
check(($rows['victim']['passkeys'] ?? null) === 1 && !array_key_exists('passkeys', $rows['boss']), 'the admins\' list of users: victim has 1 passkey; boss\'s row has no such field (as before)');
// 1. Victim changes the password: the passkeys go unless kept in so many words ("keepPasskeys": true),
// as when moving to another phone (the re-review's N2: a page opened before one was added sends nothing).
$pw['victim'] = 'victim-password-2';
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/password', ['current' => 'victim-password-1', 'password' => 'victim-password-2', 'code' => $code($secrets['victim']), 'keepPasskeys' => true], 'victim');
check($status === 200 && !isset($body['passkeysRemoved']) && $victimKeys() === 1, 'a new password with "keepPasskeys": the passkeys stay');
$pw['victim'] = 'victim-password-3';
[$status, , $body] = $req($sa, $host, 'POST', '/api/account/password', ['current' => 'victim-password-2', 'password' => 'victim-password-3', 'code' => $code($secrets['victim'])], 'victim');
check($status === 200 && ($body['passkeysRemoved'] ?? null) === 1 && $victimKeys() === 0 && $evilIn() === 401, 'a new password alone takes them (it kept them before): the passkey goes, and no longer signs in');
// 2. An admin sets a new password for victim.
$add('victim', 'victim', $evil);
$reauth('boss');
$pw['victim'] = 'victim-password-4';
[$status, , $body] = $req($sa, $host, 'POST', '/api/users/victim/password', ['password' => 'victim-password-4'], 'boss');
check($status === 200 && ($body['passkeysRemoved'] ?? null) === 1 && $victimKeys() === 0 && $evilIn() === 401, 'an admin\'s new password for victim takes the passkeys too');
// 3. An admin disables victim, and enables them again.
$in('victim', 'victim');
$add('victim', 'victim', $evil);
[$status, , $body] = $req($sa, $host, 'POST', '/api/users/victim/disabled', ['disabled' => true], 'boss');
[$status2] = $req($sa, $host, 'POST', '/api/users/victim/disabled', ['disabled' => false], 'boss');
check($status === 200 && $status2 === 200 && ($body['passkeysRemoved'] ?? null) === 1 && $victimKeys() === 0 && $evilIn() === 401, 'disabling victim takes the passkeys; enabling again does not bring them back');
// 4. Victim moves the second step to another phone: the passkeys go unless kept in so many words.
$in('victim', 'victim');
$add('victim', 'victim', $evil);
$moveTo = static function (bool $keep) use ($req, &$sa, $host, $code, &$secrets, &$pw, &$clock): array {
    [, , $begun] = $req($sa, $host, 'POST', '/api/account/second-factor/begin', [], 'victim');
    $new = (string) $begun['secret'];
    $current = $code($secrets['victim']);
    $answer = $req($sa, $host, 'POST', '/api/account/second-factor/confirm', ['password' => $pw['victim'], 'code' => Accounts::totp((string) Accounts::base32Decode($new), intdiv($clock, 30_000)), 'current' => $current] + ($keep ? ['keepPasskeys' => true] : []), 'victim');
    $secrets['victim'] = $new;
    $clock += 31_000;
    return $answer;
};
[$status, , $body] = $moveTo(true);
check($status === 200 && !isset($body['passkeysRemoved']) && $victimKeys() === 1, 'another phone, with "keepPasskeys": the passkeys stay');
[$status, , $body] = $moveTo(false);
check($status === 200 && ($body['passkeysRemoved'] ?? null) === 1 && $victimKeys() === 0 && $evilIn() === 401, 'another phone without it: the passkeys go (before, the update kept them)');
// 5. An admin takes victim's passkeys off, the second step staying.
$add('victim', 'victim', $evil);
$add('victim', 'victim', new TestAuthenticator(-7), 'スマートフォン');
[$status, , $body] = $req($sa, $host, 'POST', '/api/users/victim/passkeys', ['remove' => true], 'victim');
check($status === 403 && $body['reason'] === 'forbidden' && $body['need'] === 'admin', 'only admins take someone\'s passkeys off (403 for an editor)');
$clock += 11 * 60_000;
[$status, , $body] = $req($sa, $host, 'POST', '/api/users/victim/passkeys', ['remove' => true], 'boss');
check($status === 403 && $body['reason'] === 'reauth', 'an admin confirms who they are first (403 reauth)');
$reauth('boss');
[$status] = $req($sa, $host, 'POST', '/api/users/victim/passkeys', [], 'boss');
[$status2, , $body2] = $req($sa, $host, 'POST', '/api/users/boss/passkeys', ['remove' => true], 'boss');
[$status3, , $body3] = $req($sa, $host, 'POST', '/api/users/nobody/passkeys', ['remove' => true], 'boss');
check($status === 400 && $status2 === 409 && $body2['reason'] === 'passkey-self' && $status3 === 404 && $body3['reason'] === 'no-user', 'in so many words ("remove": true), never one\'s own (409), nor no one (404)');
$victimSession = $jar['victim']['wge-session'];
[$status, , $body] = $req($sa, $host, 'POST', '/api/users/victim/passkeys', ['remove' => true], 'boss');
check($status === 200 && $body['removed'] === 2 && $victimKeys() === 0 && $vaccounts->hasSecondFactor('victim') && $vaccounts->session($victimSession) === null && $evilIn() === 401, 'an admin takes both off: the second step stays, victim\'s sessions end, the passkey no longer signs in');
[, , $body] = $req($sa, $host, 'GET', '/api/users', null, 'boss');
check(!array_key_exists('passkeys', array_column($body['users'], null, 'name')['victim']), 'and the list no longer says victim has passkeys');
// After 7 days a passkey is no longer told of at signing in.
$in('victim', 'victim');
$add('victim', 'victim', $evil);
$clock += Passkeys::RECENT_MS;
[, , $body] = $in('victim', 'victim');
[, , $list] = $req($sa, $host, 'GET', '/api/account/passkeys', null, 'victim');
check(!array_key_exists('newPasskeys', $body) && ($list['passkeys'][0]['recent'] ?? null) === false, 'after 7 days it is no longer told of, nor marked as added lately');
$told = [];

// ------------------------------------------------- part 9c: a passkey's number is never given again (the re-review's N1)

// The browser marks the passkeys it has told of by number and time; the table never gives a number
// twice either: the newest passkey deleted, the next one added (by whoever) has a number of its own.
$in('boss', 'boss');
$reauth('boss');
$last = (int) $vdb->query('SELECT MAX(id) FROM passkeys')->fetchColumn();
[$status] = $req($sa, $host, 'POST', '/api/users/victim/passkeys', ['remove' => true], 'boss');
$in('victim', 'attacker');
$add('attacker', 'victim', new TestAuthenticator(-7), 'Mac の Safari');
$again = (int) $vdb->query('SELECT MAX(id) FROM passkeys')->fetchColumn();
[, , $body] = $in('victim', 'victim');
check($status === 200 && $last > 0 && $again > $last && ($body['newPasskeys'][0]['id'] ?? null) === $again, "the newest passkey deleted, the next one added gets a new number ({$last}, then {$again}), told of at signing in");
$told = [];

// ------------------------------------------------- part 9d: a clean-up while a registration is finished (the re-review's I3)

// Wherever the clean-up (removeAll) falls while the answer to a registration is being finished, no
// passkey is left: taking the challenge and writing the passkey are one lock, which the clean-up
// either goes before (the challenge is gone) or waits for (the passkey is deleted with the others).
// $beforeBegin runs before each write lock is taken on this connection.
final class LockWatchingPdo extends PDO
{
    public ?\Closure $beforeBegin = null;

    public function exec(string $statement): int|false
    {
        if ($statement === 'BEGIN IMMEDIATE' && $this->beforeBegin !== null) {
            ($this->beforeBegin)();
        }
        return parent::exec($statement);
    }
}
foreach ([1, 2, 3] as $at) {
    $hdb = new LockWatchingPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $hdb->exec('PRAGMA foreign_keys = ON');
    $haccounts = new Accounts($hdb, $now, hashOptions: $cheap);
    $haccounts->addUser('victim', 'editor', 'victim-password-1');
    $hsecret = $enable($haccounts, 'victim', 'victim-password-1');
    $hp = new Passkeys($hdb, $haccounts, $now);
    $begun = $hp->answer('POST', '/api/account/passkeys/begin', (string) json_encode(['password' => 'victim-password-1', 'current' => $code($hsecret)]), ['name' => 'victim'], 'a-session', $origin, [], '');
    $answer = (new TestAuthenticator(-7))->register($rpId, $origin, (string) ($begun['body']['publicKey']['challenge'] ?? ''));
    // The clean-up, just before the finish's lock number $at (after the finish, where it has fewer).
    $locks = 0;
    $cleaned = false;
    $hdb->beforeBegin = static function () use (&$locks, &$cleaned, $at, $hdb, $hp): void {
        if (++$locks === $at) {
            $hdb->beforeBegin = null;
            $hp->removeAll('victim');
            $cleaned = true;
        }
    };
    $done = $hp->answer('POST', '/api/account/passkeys', (string) json_encode(['name' => 'ノート'] + $answer), ['name' => 'victim'], 'a-session', $origin, [], '');
    $hdb->beforeBegin = null;
    if (!$cleaned) {
        $hp->removeAll('victim');
    }
    $left = (int) $hdb->query('SELECT COUNT(*) FROM passkeys')->fetchColumn();
    check(($begun['status'] ?? null) === 200 && $left === 0, "a clean-up before the finish's write lock {$at} (" . ($cleaned ? 'while it is finished' : 'after it') . ") leaves no passkey ({$done['status']}, {$left} left)");
}

// ------------------------------------------------- part 9e: the people's e-mail notices (mail.md §13, §14.1; passkey.md §6)

// Wired as the entry wires them: a passkey's sign-in from a browser not seen before is told of and
// the browser gets its mark, as the password's sign-in; a passkey added is told of to the person in
// fixed words; taking passkeys off forgets the browsers known, as the other clean-ups do.
$outbox = [];
$mailed = new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject, string $body) use (&$outbox): bool {
    $outbox[] = [
        'to' => $to,
        'subject' => (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?= ?/', static fn (array $m): string => (string) base64_decode($m[1], true), $subject),
        'body' => (string) base64_decode(str_replace("\r\n", '', $body), true),
    ];
    return true;
});
$mail = static function () use (&$outbox): array {
    $got = $outbox;
    $outbox = [];
    return $got;
};
[$sa, $naccounts, $ndb, , $nnotices] = $serve(['http://localhost:8961'], mail: $mailed);
$naccounts->addUser('boss', 'admin', 'boss-password-1');
$naccounts->addUser('victim', 'editor', 'victim-password-1');
unset($pw['boss'], $pw['victim']);
$secrets['boss'] = $enable($naccounts, 'boss', 'boss-password-1');
$secrets['victim'] = $enable($naccounts, 'victim', 'victim-password-1');
// victim confirmed an address and takes the sign-in notices (as mail.md §12 leaves them); boss has none.
$nnotices->manage('POST', '/api/notices/address', ['address' => 'victim@example.jp'], ['name' => 'victim'], true, null, '');
$ndb->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute(['victim', 'victim@example.jp']);
$mail();
$jar['victim'] = $jar['boss'] = [];
[$status] = $in('victim', 'victim');
check($status === 200 && count($mail()) === 1 && isset($jar['victim']['wge-device']), 'victim signs in with the password from a browser not seen before: told of, and it gets its mark (as before)');
// A passkey added: told of, in fixed words, never the name it was given.
$named = '名付け-7Q';
$nkey = new TestAuthenticator(-7);
$status = $add('victim', 'victim', $nkey, $named);
$waited = $queuedAtAnswer;
$sent = $mail();
check($status === 200 && count($sent) === 1 && $sent[0]['to'] === 'victim@example.jp' && str_contains($sent[0]['subject'], 'パスキーが追加されました') && str_contains($sent[0]['body'], 'このアカウントにパスキーが追加されました。パスキーがあると、パスワードと確認コードを入力せずに、その端末の指紋認証・顔認証・PIN だけでログインできます。') && str_contains($sent[0]['body'], 'victim') && !str_contains($sent[0]['body'], $named), 'a passkey added: victim is told by e-mail, in fixed words, never the name it was given: ' . json_encode(array_column($sent, 'subject'), JSON_UNESCAPED_UNICODE));
check($waited === 1, 'and that notice waited for the answer, sent once it was out (mail.md §22)');
check($ndb->query("SELECT kind FROM mail_notices WHERE user = 'victim' ORDER BY id DESC LIMIT 1")->fetchColumn() === 'passkey-added', 'recorded as a notice of kind passkey-added (mail.md §14.1)');
// Signing in with the passkey from a browser not seen before: told of, and the browser gets its mark.
$jar['victim-phone'] = [];
[$status, , $headers] = $signIn('victim-phone', $nkey, $handles['victim']);
$waited = $queuedAtAnswer;
$sent = $mail();
$cookies = (array) ($headers['Set-Cookie'] ?? []);
check($status === 200 && count($sent) === 1 && $sent[0]['to'] === 'victim@example.jp' && str_contains($sent[0]['subject'], '新しい端末') && count($cookies) === 2 && str_starts_with($cookies[1], 'wge-device=') && isset($jar['victim-phone']['wge-device']), 'signing in with the passkey from a browser not seen before: told of as the password\'s sign-in is, and the browser gets its mark: ' . json_encode(array_map(static fn (string $c): string => strstr($c, '=', true), $cookies)));
check($waited === 1 && (int) $ndb->query("SELECT COUNT(*) FROM login_devices WHERE user = 'victim' AND token_hash = '" . hash('sha256', explode('.', (string) ($jar['victim-phone']['wge-device'] ?? ''))[0]) . "'")->fetchColumn() === 1, 'that notice waited for the answer; once sent, the browser is one known (its session still there, mail.md §22.4)');
[$status] = $signIn('victim-phone', $nkey, $handles['victim']);
check($status === 200 && $mail() === [], 'again with the passkey from that browser: known, nothing sent');
// Someone with no address confirmed: nothing is sent, nor is a mark given.
$in('boss', 'boss');
$bossKey = new TestAuthenticator(-7);
$status = $add('boss', 'boss', $bossKey, 'ノート');
$jar['boss-phone'] = [];
[$status2] = $signIn('boss-phone', $bossKey, $handles['boss']);
check($status === 200 && $status2 === 200 && $mail() === [] && !isset($jar['boss-phone']['wge-device']), 'boss, with no address confirmed: a passkey added and its sign-in send nothing, and give no mark');
// An admin takes victim's passkeys off: every browser known for victim is new again, as after an
// admin's new password (mail.md §13.1; passkey.md §6). The next sign-in, from a browser known, is told of.
$reauth('boss');
[$status] = $req($sa, $host, 'POST', '/api/users/victim/passkeys', ['remove' => true], 'boss');
$mail();
[$status2] = $in('victim', 'victim');
check($status === 200 && $status2 === 200 && count($mail()) === 1, 'an admin taking victim\'s passkeys off forgets victim\'s browsers: the next sign-in from one known before is told of');
// victim deletes a passkey: the other browsers are new again, this one stays known (as a new password).
$add('victim', 'victim', new TestAuthenticator(-7), 'スマートフォン');
$jar['victim-tablet'] = [];
$in('victim', 'victim-tablet');
$mail();
$id = (int) $ndb->query("SELECT id FROM passkeys WHERE user = 'victim'")->fetchColumn();
$reauth('victim');
[$status] = $req($sa, $host, 'POST', "/api/account/passkeys/{$id}/delete", [], 'victim');
$jar['victim-tablet'] = array_intersect_key($jar['victim-tablet'], ['wge-device' => true]);
[$status2] = $in('victim', 'victim-tablet');
$there = count($mail());
[$status3] = $in('victim', 'victim');
$here = count($mail());
check($status === 200 && $status2 === 200 && $status3 === 200 && $there === 1 && $here === 0, "victim deleting a passkey forgets the other browsers ({$there} notice from the other), not this one ({$here})");
// The passkey's sign-in from a new browser, its notice still waiting after the answer, and the session
// it opened ended meanwhile (victim signs the others out): the notice goes, and that browser is not
// known after it (mail.md §22.4). In the next hour (victim's five sign-in notices of this one are used).
$clock += 3_600_001;
$in('victim', 'victim');
$laterKey = new TestAuthenticator(-7);
$add('victim', 'victim', $laterKey, 'ノート PC');
$mail();
$holdQueue = true;
$jar['victim-laptop'] = [];
[$status] = $signIn('victim-laptop', $laterKey, $handles['victim']);
$waited = $queuedAtAnswer;
[$status2] = $req($sa, $host, 'POST', '/api/account/sessions/end-others', ['all' => true], 'victim');
$holdQueue = false;
$laters[spl_object_id($sa)]->run();
$laptopMark = explode('.', (string) ($jar['victim-laptop']['wge-device'] ?? ''))[0];
check($status === 200 && $status2 === 200 && $waited === 1 && count($mail()) === 1 && $laptopMark !== '' && (int) $ndb->query("SELECT COUNT(*) FROM login_devices WHERE token_hash = '" . hash('sha256', $laptopMark) . "'")->fetchColumn() === 0, 'a passkey sign-in whose session ended while its notice waited: told of, and that browser is not known after');
// Told of in the language used before the sign-in, not the one of whoever signs in (admin-english.md
// §35.2), with the password and with a passkey alike; theirs from then on, while it is auto.
foreach (['password' => null, 'passkey' => $laterKey] as $way => $key) {
    foreach ([['ja', 'en', '【合成の祭】新しい端末からログインしました'], ['en', 'ja', '[合成の祭] Sign-in from a new device']] as [$used, $now2, $subject]) {
        $clock += 3_600_001;
        $naccounts->noteLang('victim', $used);
        $mail();
        $as = "victim-{$way}-{$now2}";
        $jar[$as] = ['wge_lang' => $now2];
        [$status] = $key === null ? $in('victim', $as) : $signIn($as, $key, $handles['victim']);
        $got = array_column($mail(), 'subject');
        check($status === 200 && $got === [$subject] && $naccounts->lastLangOf('victim') === $now2, "signed in with the {$way} on a screen in {$now2}, {$used} used before: told of in {$used}, {$now2} noted: " . json_encode([$status, $got, $naccounts->lastLangOf('victim')], JSON_UNESCAPED_UNICODE));
    }
}

// ------------------------------------------------- part 10: a site where no one ever registered one

[$fsa, $faccounts, $fdb] = $serve(['http://localhost:8961']);
$sa = $fsa;
$tables = static fn (\PDO $db): array => $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$before = $tables($fdb);
$jar['nobody'] = [];
[$status, $headers, $begun] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'nobody');
check($status === 200 && strlen($begun['publicKey']['challenge'] ?? '') === 54 && isset($jar['nobody']['wge-passkey']) && $tables($fdb) === $before, 'begin answers where no one has a passkey (a challenge of the same length), and makes no table, keeps nothing');
[$status, , $body] = $req($sa, $host, 'POST', '/api/login/passkey', (new TestAuthenticator(-7))->signIn($rpId, $origin, $begun['publicKey']['challenge'], Passkeys::b64(random_bytes(32))), 'nobody');
check($status === 401 && $body['reason'] === 'passkey-failed' && $tables($fdb) === $before, 'and the answer fails as any other, still with no table');
check(!in_array('passkeys', $before, true) && !in_array('passkey_challenges', $before, true), 'a server with passkeys makes no table of theirs at the start');

// The review's finding 2: beginning a sign-in writes nothing, so anyone may ask as often as they
// like and stop no one (before, 200 begins with no cookie stopped every passkey's sign-in).
$faccounts->addUser('only', 'admin', 'only-password-1');
$secrets['only'] = $enable($faccounts, 'only', 'only-password-1');
$req($sa, $host, 'POST', '/api/login', ['name' => 'only', 'password' => 'only-password-1', 'code' => $code($secrets['only'])], 'only');
$reauth('only');
$onlyKey = new TestAuthenticator(-7);
$register('only', $onlyKey, '鍵');
// What was written: SQLite counts it (total_changes()); MySQL has no such count, so every table's
// rows are read (the ledger's tables, through the layer) and their fingerprint compared.
$written = TestDb::onMysql()
    ? static fn (): string => hash('sha256', json_encode(array_map(static fn (string $table): array => $fdb->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_NUM), $fdb->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN)), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))
    : static fn (): int => (int) $fdb->query('SELECT total_changes()')->fetchColumn();
$rows = static fn (): int => (int) $fdb->query('SELECT COUNT(*) FROM passkey_challenges')->fetchColumn();
[$changes, $kept] = [$written(), $rows()];
for ($i = 0; $i < 300; $i++) {
    $req($sa, $host, 'POST', '/api/login/passkey/begin', [], null);
}
check($written() === $changes && $rows() === $kept, '300 begins with no cookie write nothing to the database');
$jar['only-phone'] = [];
[$status, $body] = $signIn('only-phone', $onlyKey, $handles['only']);
check($status === 200 && $body['account']['name'] === 'only', 'and the passkey signs in meanwhile');
check((int) $fdb->query("SELECT COUNT(*) FROM passkey_challenges WHERE purpose = 'used'")->fetchColumn() === 1, 'only the challenge a signature checked out over is written (used)');
$clock += Passkeys::CHALLENGE_MS;
$signIn('only-phone', $onlyKey, $handles['only']);
check((int) $fdb->query("SELECT COUNT(*) FROM passkey_challenges WHERE purpose = 'used'")->fetchColumn() === 1, 'the used marks go once their challenge has run out');
// The review's finding 6: a sibling subdomain may plant a cookie of the same name in front of one's own.
[, , $b] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], 'planter');
$planted = $jar['planter']['wge-passkey'];
[, $h, $b] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], null);
preg_match('/^wge-passkey=([^;]+)/', $h['Set-Cookie'], $m);
$answer = $onlyKey->signIn($rpId, $origin, $b['publicKey']['challenge'], $handles['only']);
[$status] = $req($sa, $host, 'POST', '/api/login/passkey', $answer, null, ['cookie' => "wge-passkey={$planted}; wge-passkey={$m[1]}"]);
check($status === 200, 'a planted cookie in front of one\'s own: every cookie of the name is tried, and one\'s own signs in');
[, $h, $b] = $req($sa, $host, 'POST', '/api/login/passkey/begin', [], null);
preg_match('/^wge-passkey=([^;]+)/', $h['Set-Cookie'], $m);
$answer = $onlyKey->signIn($rpId, $origin, $b['publicKey']['challenge'], $handles['only']);
[$status] = $req($sa, $host, 'POST', '/api/login/passkey', $answer, null, ['cookie' => str_repeat("wge-passkey={$planted}; ", Passkeys::BINDINGS) . "wge-passkey={$m[1]}"]);
check($status === 401, 'but no more than ' . Passkeys::BINDINGS . ' of them');
$fdb->exec('DELETE FROM login_attempts');

// ------------------------------------------------- part 11: https, and an editor in a folder

$hsa = $serve(['https://example.com'], base: '/cms')[0];
[$status, $headers] = $req($hsa, 'example.com', 'POST', '/cms/api/login/passkey/begin', [], 'https', [], 'https');
check($status === 200 && preg_match('/^__Secure-wge-passkey=[A-Za-z0-9_-]{43}; Path=\/cms\/; HttpOnly; SameSite=Strict; Secure; Max-Age=300$/D', $headers['Set-Cookie'] ?? '') === 1, 'in a folder over https, the cookie is __Secure- with the folder\'s path, as the session\'s');
[$rsa2, $raccounts, $rdb] = $serve(['https://cms.example.com']);
[$status, $headers, $body] = $req($rsa2, 'cms.example.com', 'POST', '/api/login/passkey/begin', [], 'root', [], 'https');
check($status === 200 && $body['publicKey']['rpId'] === 'cms.example.com' && preg_match('/^__Host-wge-passkey=[A-Za-z0-9_-]{43}; Path=\/; HttpOnly; SameSite=Strict; Secure; Max-Age=300$/D', $headers['Set-Cookie'] ?? '') === 1, 'at the root over https, __Host-; the site is the editor\'s host itself, not its parent');
// A whole registration and sign-in in the folder: the origin is the host's, whatever the folder.
[$csa, $caccounts, $cdb] = $serve(['https://example.com'], base: '/cms');
$caccounts->addUser('chief', 'admin', 'chief-password-1');
$cs = $enable($caccounts, 'chief', 'chief-password-1');
$creq = static fn (string $method, string $target, ?array $body, ?string $as) => $req($csa, 'example.com', $method, '/cms' . $target, $body, $as, [], 'https');
$creq('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1', 'code' => $code($cs)], 'cms');
$creq('POST', '/api/account/reauth', ['password' => 'chief-password-1', 'current' => $code($cs)], 'cms');
[, , $b] = $creq('POST', '/api/account/passkeys/begin', ['password' => 'chief-password-1', 'current' => $code($cs)], 'cms');
$ck = new TestAuthenticator(-257);
[$status] = $creq('POST', '/api/account/passkeys', ['name' => 'フォルダ'] + $ck->register('example.com', 'https://example.com', $b['publicKey']['challenge']), 'cms');
[, , $b] = $creq('POST', '/api/login/passkey/begin', [], 'cms-phone');
check($b['publicKey']['rpId'] === 'example.com', 'in a folder, the site is the host (example.com)');
[$status2, , $body] = $creq('POST', '/api/login/passkey', $ck->signIn('example.com', 'https://example.com', $b['publicKey']['challenge'], (string) $cdb->query('SELECT user_handle FROM passkeys')->fetchColumn()), 'cms-phone');
check($status === 200 && $status2 === 200 && $body['account']['name'] === 'chief' && isset($jar['cms-phone']['__Secure-wge-session']), 'in a folder (/cms) over https: registered and signed in with RS256, the session cookie as before');

// The review's finding 4: where the site shares the editor's origin (the editor in a folder of the
// site), a script on a page of the site could have an admin's device sign a challenge and take the
// session elsewhere: passkeys are not there unless the operator said so (the entry decides, allowed).
[$xsa, $xaccounts, $xdb] = $serve(['https://example.com'], base: '/cms', allowed: false);
$xaccounts->addUser('chief', 'admin', 'chief-password-1');
$xs = $enable($xaccounts, 'chief', 'chief-password-1');
$xreq = static fn (string $method, string $target, ?array $body, ?string $as) => $req($xsa, 'example.com', $method, '/cms' . $target, $body, $as, [], 'https');
$xreq('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1', 'code' => $code($xs)], 'shared');
[$status, , $body] = $xreq('POST', '/api/account/passkeys/begin', ['password' => 'chief-password-1', 'current' => $code($xs)], 'shared');
[$status2, , $body2] = $xreq('POST', '/api/login/passkey/begin', [], 'shared-phone');
[$status3, , $body3] = $xreq('POST', '/api/login/passkey', (new TestAuthenticator(-7))->signIn('example.com', 'https://example.com', Passkeys::b64(random_bytes(40)), Passkeys::b64(random_bytes(32))), 'shared-phone');
check($status === 409 && $body['reason'] === 'passkey-same-origin' && $body['message'] === $said('passkey-same-origin') && $status2 === 409 && $status3 === 409 && !isset($jar['shared-phone']), 'where the site shares the editor\'s origin: no adding, beginning nor finishing a sign-in (409 passkey-same-origin)');
[$status, , $body] = $xreq('GET', '/api/account/passkeys', null, 'shared');
check($status === 200 && $body['available'] === false && $body['reason'] === 'passkey-same-origin', 'one\'s list says so');
check((int) $xdb->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn() === 0 && $xdb->query("SELECT 1 FROM sqlite_master WHERE name = 'passkeys'")->fetchColumn() === false, 'and nothing was counted or made');

// Without passkeys (none given to Standalone), their ways answer nothing.
$nsa = $serve(['http://localhost:8961'], passkeys: false)[0];
[$status, , $body] = $req($nsa, $host, 'POST', '/api/login/passkey/begin', [], null);
check($status === 404 && $body['reason'] === 'not-found', 'a server given no passkeys: their ways are 404');

// ------------------------------------------------- part 11b: each way of signing, and the passkeys of before

[$sa, $accounts, $db] = $serve(['http://localhost:8961']);
$jar = [];
$accounts->addUser('writer', 'writer', 'writer-password-1');
$secrets = ['writer' => $enable($accounts, 'writer', 'writer-password-1')];
$pw = [];
$req($sa, $host, 'POST', '/api/login', ['name' => 'writer', 'password' => 'writer-password-1', 'code' => $code($secrets['writer'])], 'writer');
// The table as 0.10.0 made it, with a passkey of each of its two ways of signing in it.
$onSqlite = TestDb::sqliteOnly('the passkeys\' table as 0.10.0 made it (test-db-upgrade.php has it on MySQL)');
if ($onSqlite) {
    $db->exec("CREATE TABLE passkeys ( id INTEGER PRIMARY KEY AUTOINCREMENT, user TEXT NOT NULL REFERENCES second_factors(user) ON DELETE CASCADE, credential TEXT NOT NULL UNIQUE, user_handle TEXT NOT NULL, rp_id TEXT NOT NULL, public_key TEXT NOT NULL, alg INTEGER NOT NULL CHECK (alg IN (-7, -257)), sign_count INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL, transports TEXT NOT NULL DEFAULT '', synced INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, used_at INTEGER )");
} else {
    // There the table has every column from the start (MysqlDb), and is one once the code has made it.
    $db->exec(Schema::TABLES['passkeys'][0]);
}
$db->exec('CREATE TABLE IF NOT EXISTS passkey_challenges ( challenge_hash TEXT PRIMARY KEY, purpose TEXT NOT NULL CHECK (purpose IN (\'register\', \'used\')), binding TEXT NOT NULL, user TEXT, user_handle TEXT, rp_id TEXT NOT NULL, created_at INTEGER NOT NULL )');
$db->exec('CREATE TABLE IF NOT EXISTS passkey_secrets ( name TEXT PRIMARY KEY, value TEXT NOT NULL )');
$db->prepare("INSERT OR IGNORE INTO passkey_secrets (name, value) VALUES ('sign-in', ?)")->execute([bin2hex(random_bytes(32))]);
$handles['writer'] = Passkeys::b64(random_bytes(32));
$old = [];
foreach ([-7, -257] as $alg) {
    $old[$alg] = new TestAuthenticator($alg);
    $db->prepare('INSERT INTO passkeys (user, credential, user_handle, rp_id, public_key, alg, name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(['writer', Passkeys::b64($old[$alg]->credential), $handles['writer'], 'localhost', Passkeys::publicKey($old[$alg]->cose())['key'], $alg, "前からの鍵 {$alg}", $clock]);
}
$columns = static fn (): array => array_column($db->query('PRAGMA table_info(passkeys)')->fetchAll(PDO::FETCH_ASSOC), 'name');
check(!$onSqlite || !in_array('cose_alg', $columns(), true), 'a table as 0.10.0 made it');
foreach ($old as $alg => $a) {
    [$status, $body] = $signIn("before {$alg}", $a, $handles['writer']);
    check($status === 200 && ($body['account']['name'] ?? '') === 'writer', "a passkey registered before ({$alg}) signs in, the table as it was ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
$new = [];
foreach (Passkeys::ALGS as $alg) {
    $new[$alg] = new TestAuthenticator($alg);
    // As long as they come: a credential of 1023 bytes and an extension, beside the longest key.
    if ($alg === -50) {
        $new[$alg]->credential = random_bytes(1023);
    }
    [$status, $body] = $register('writer', $new[$alg], "鍵 {$alg}", $alg === -50 ? ['extensions' => ['credProtect' => 2]] : []);
    check($status === 200 && ($body['passkey']['name'] ?? '') === "鍵 {$alg}", "a passkey of {$alg} is registered ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
check(in_array('cose_alg', $columns(), true), 'the column added when registering begins');
$rows = $db->query('SELECT name, alg, cose_alg FROM passkeys ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
check(array_map(static fn (array $r): array => [(int) $r['alg'], $r['cose_alg'] === null ? null : (int) $r['cose_alg']], $rows) === [[-7, null], [-257, null], [-7, -50], [-7, -49], [-7, -48], [-7, -35], [-257, -257], [-7, -7]], 'each kept with its own way of signing, and in alg what a version of before may read: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
foreach (['before' => $old, 'since' => $new] as $when => $keys) {
    foreach ($keys as $alg => $a) {
        [$status, $body] = $signIn("{$when} {$alg}", $a, $handles['writer']);
        check($status === 200 && ($body['account']['name'] ?? '') === 'writer', "{$when}, {$alg}: signs in ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
        foreach ($new as $other => $b) {
            if ($b !== $a) {
                [$status, $body] = $signIn('thief', $a, $handles['writer'], ['key' => $b->key]);
                check($status === 401 && $body['reason'] === 'passkey-failed', "{$when}, {$alg}: signed by a key of {$other}, no one is signed in ({$status})");
                $db->exec('DELETE FROM login_attempts');
            }
        }
    }
}
[$status, $body] = $signIn('thief', $new[-35], $handles['writer'], ['hash' => OPENSSL_ALGO_SHA256]);
check($status === 401, "ES384's key with SHA-256: refused ({$status})");
// Which way of signing is the row's to say: a row whose way is changed takes its own key's signature no more.
foreach ([-49, -48, -35, -257, -7, -8] as $alg) {
    $db->prepare('UPDATE passkeys SET cose_alg = ? WHERE credential = ?')->execute([$alg, Passkeys::b64($new[-50]->credential)]);
    [$status] = @$signIn('thief', $new[-50], $handles['writer']);
    check($status === 401, "an ML-DSA-87 key kept as {$alg}'s signs no one in ({$status})");
    $db->exec('DELETE FROM login_attempts');
}

// ------------------------------------------------- part 12: what a backup and a restore do with them

check(in_array('passkeys', Backups::KEPT, true) && in_array('passkey_challenges', Backups::KEPT, true) && in_array('passkey_challenges', Backups::NOT_COPIED, true) && !in_array('passkeys', Backups::NOT_COPIED, true), 'a restore keeps the passkeys as they are; a backup holds them (as the second step\'s), never the challenges');
check(in_array('passkey_secrets', Backups::KEPT, true) && in_array('passkey_secrets', Backups::NOT_COPIED, true), 'the key of the sign-ins\' challenges is neither copied nor put back');

$sa = $osa = $fsa = $hsa = $csa = $nsa = $rsa2 = null;
$db = $odb = $fdb = $cdb = $rdb = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (passkeys): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
