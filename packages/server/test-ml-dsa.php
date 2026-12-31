<?php
// Tests for the ML-DSA check that comes with WebGenEngine (MlDsa.php over packages/pqcrypto-compat;
// docs/design/post-quantum.md §3), and for the signing the release tools do (tools/mldsa-key.php).
//   1  the bundled files are pqcrypto_compat v0.4.2's, byte for byte, and all a check loads
//   2  Wycheproof's vectors: those picked for the repository (fixtures/ml-dsa-wycheproof.json), and
//      every one when WGE_WYCHEPROOF names the folder with mldsa_{44,65,87}_verify_test.json
//   3  signatures made elsewhere: OpenSSL's and RFC 9964's example (fixtures/ml-dsa-openssl.json),
//      their keys made again from the seeds
//   4  keys and signatures made here: good; a bit changed, another length, another key, set or
//      message: not
//   5  OpenSSL's command (3.5 or later, where this computer has it) agrees both ways
// Usage: php packages/server/test-ml-dsa.php

declare(strict_types=1);

require __DIR__ . '/MlDsa.php';

use WebGenEngine\Server\MlDsa;
use WebGenEngine\Tools\MlDsaKey;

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

/** Every file under $dir with its SHA-256, by path. */
function hashesOf(string $dir): array
{
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $out[strtr(substr((string) $file, strlen($dir) + 1), '\\', '/')] = hash_file('sha256', (string) $file);
    }
    ksort($out, SORT_STRING);
    return $out;
}

// ------------------------------------------------- part 1: the bundled files

$compat = dirname(__DIR__) . '/pqcrypto-compat';
$tools = dirname(__DIR__, 2) . '/tools';
$shipped = [
    'LICENSE' => 'ab615ecf94a33be004d02c6fe060ec5c8edbbe613a095272f30f778b35f6fb90',
    'src/Exception/MLDSAInternalException.php' => '5457cec46b301ad273cc54a8f1262f76706060669028c551a30ebd49c37e6cdf',
    'src/Exception/PQCryptoCompatException.php' => '25a32480fef33fa4ee74a35e8ea83abfb8a2a58183cae850835c3b45920aeee9',
    'src/Internal/Keccak.php' => '776eb3c9d0214cf7b20efe15d92326ebaec0a7de580c2056c105de8adce8c2bc',
    'src/Internal/MLDSA/Field.php' => '26a0a7b06291d123b63607b5011ca8c3c30593d3fc0c4796f16ff531e1090b55',
    'src/Internal/MLDSA/InternalSignature.php' => '026cfe342181dba3f0dbd42be4b62d847b5247a68506fd342b5b353ec6f522ab',
    'src/Internal/MLDSA/InternalVerificationKey.php' => 'b857b1fd34d23c730a96488207f7b38886f8957e9a478de3aabdf13f4e9f9d70',
    'src/Internal/MLDSA/Ntt.php' => 'ea98d3a3035897c82898f4e59909b229c40ec98fc6b5e799138c454663dceef0',
    'src/Internal/MLDSA/Operations.php' => '3c052f97491a1fe4b26adc03df52af19735171510890e125c99e5107cfbb617d',
    'src/Internal/MLDSA/Params.php' => '8edf18a21795c7d8c41a97c5ee0bf3ac7fb0beeeaf04c14b2b2441e71a99ebb4',
    'src/Internal/MLDSA/Ring.php' => 'ecfc69b09b11a5fe0120a0315f77ef5b1a6cffeb0b97ae099e2f62579edc8218',
    'src/Internal/Object256.php' => '7b6318c979a8857ae2a5b0ac50f90f642133121554a162d976532e11166c613d',
    'src/MLDSA44/Signature.php' => '3a1c57a8270b05cd2ab9e0319cb49495a6dd4192aca8d47a0930ef0323ecb629',
    'src/MLDSA44/VerificationKey.php' => 'c76ade72f6f91ce88a66a094a09b2362650422d4b95b395c194df29136711cdb',
    'src/MLDSA65/Signature.php' => 'd192bb83c7c1f316d0c440e47488041d4663c364c655ff703e05e97f5cb60842',
    'src/MLDSA65/VerificationKey.php' => '34ffa8b2632517883a3011938f00e2dbc217a198a154e0e2ce40a8c50b8f3a93',
    'src/MLDSA87/Signature.php' => 'fd827a27c68b8f2e4633a5c2f25db83308ae19d6b046e44bc71b278ff2108907',
    'src/MLDSA87/VerificationKey.php' => '7a505c5707512d8c0dee91c4c643f2d0a43d88b2cee79cf6498155323777b485',
    'src/SignatureInterface.php' => '11c5f4f318de3db8ee21c164e0bf80cf7ca31c6d4f6c8ea434b34d1895d5750e',
    'src/Util.php' => 'aab762890afeb5b68bcb2cd4f4a7f1628fea61244b14f3d5066f851ba1926b1a',
    'src/VerificationKeyInterface.php' => 'd9c76660a4eed275d224c46153e6538af60dd364e283705cf4dedb34e08ee9a8',
];
$signing = [
    'LICENSE' => 'ab615ecf94a33be004d02c6fe060ec5c8edbbe613a095272f30f778b35f6fb90',
    'src/Internal/MLDSA/InternalSigningKey.php' => '093dfc2bcf54628c9fdcf9a03b37281be9f306064122abb4c88b4d728b0cb3b1',
    'src/Traits/SensitiveDebugInfoTrait.php' => '7473cae1c1edf590561808aef6430910671027d8b66fcab6ea84a1d226a35cca',
];
check(hashesOf($compat) === $shipped, 'the ' . count($shipped) . ' bundled files are pqcrypto_compat v0.4.2\'s, byte for byte');
check(hashesOf("{$tools}/pqcrypto-compat") === $signing, 'and so are the ' . count($signing) . ' the release tools sign with');

// ------------------------------------------------- part 2: Wycheproof's vectors

$b64 = static fn (string $text): string => (string) base64_decode($text, true);
$picked = json_decode((string) file_get_contents(__DIR__ . '/fixtures/ml-dsa-wycheproof.json'), true);
$byId = [];
foreach ($picked['sets'] as $set => $group) {
    $keys = array_map($b64, $group['keys']);
    $wrong = [];
    $valid = 0;
    foreach ($group['tests'] as $t) {
        if (is_array($t['sig'])) {
            $sig = str_pad(substr($byId[$set][$t['sig']['from']]['sig'], 0, $t['sig']['length']), $t['sig']['length'], "\0");
            foreach ($t['sig']['bytes'] as $at => $hex) {
                $sig = substr_replace($sig, (string) hex2bin($hex), (int) $at, intdiv(strlen($hex), 2));
            }
        } else {
            $sig = $b64($t['sig']);
        }
        $byId[$set][$t['tcId']] = ['key' => $keys[$t['key']], 'msg' => $b64($t['msg']), 'sig' => $sig, 'valid' => $t['valid']];
        $valid += (int) $t['valid'];
        if (MlDsa::verify((int) $set, $keys[$t['key']], $b64($t['msg']), $sig) !== $t['valid']) {
            $wrong[] = $t['tcId'] . ' ' . $t['comment'];
        }
    }
    check($wrong === [] && $valid > 0 && $valid < count($group['tests']), "Wycheproof, ML-DSA-{$set}: " . count($group['tests']) . " picked ({$valid} valid), each as it should be: " . implode('; ', $wrong));
}
// Only the files bundled were read for all of that: none of the rest of pqcrypto_compat, nor sodium_compat.
$loaded = array_values(array_filter(get_included_files(), static fn (string $f): bool => !in_array(basename($f), [basename(__FILE__), 'MlDsa.php'], true)));
$src = array_values(array_filter(array_keys($shipped), static fn (string $f): bool => $f !== 'LICENSE'));
check(count($loaded) === count($src) && array_filter(get_declared_classes(), static fn (string $c): bool => stripos($c, 'ParagonIE_Sodium') === 0) === [], 'a check reads the ' . count($src) . ' bundled files and nothing else: ' . count($loaded));

$whole = (string) getenv('WGE_WYCHEPROOF');
if ($whole !== '') {
    foreach ([44, 65, 87] as $set) {
        $all = json_decode((string) file_get_contents("{$whole}/mldsa_{$set}_verify_test.json"), true);
        $wrong = [];
        $said = ['valid' => 0, 'invalid' => 0];
        $same = 0;
        $withContext = 0;
        foreach ($all['testGroups'] as $g) {
            foreach ($g['tests'] as $t) {
                [$key, $msg, $sig, $context] = array_map(static fn (string $h): string => (string) hex2bin($h), [$g['publicKey'], $t['msg'], $t['sig'], $t['ctx'] ?? '']);
                $said[$t['result']]++;
                if ($context === '') {
                    $good = MlDsa::verify($set, $key, $msg, $sig);
                } else {
                    // MlDsa's context is always empty: these through the library itself.
                    $withContext++;
                    try {
                        $good = ("ParagonIE\\PQCrypto\\MLDSA{$set}\\VerificationKey")::fromBytes($key)->verify(("ParagonIE\\PQCrypto\\MLDSA{$set}\\Signature")::fromBytes($sig), $msg, $context);
                    } catch (Throwable) {
                        $good = false;
                    }
                    if (MlDsa::verify($set, $key, $msg, $sig)) {
                        $wrong[] = $t['tcId'] . ' good without its context';
                    }
                }
                if ($good !== ($t['result'] === 'valid')) {
                    $wrong[] = $t['tcId'] . ' ' . $t['comment'];
                }
                if (isset($byId[$set][$t['tcId']])) {
                    $same += (int) ($byId[$set][$t['tcId']] === ['key' => $key, 'msg' => $msg, 'sig' => $sig, 'valid' => $t['result'] === 'valid']);
                }
            }
        }
        check($wrong === [] && array_sum($said) === $all['numberOfTests'] && $same === count($byId[$set]), "Wycheproof, ML-DSA-{$set}, all: " . implode('; ', $wrong));
        echo "  Wycheproof, ML-DSA-{$set}: all {$all['numberOfTests']} vectors ({$said['valid']} valid, {$said['invalid']} invalid; {$withContext} with a context), " . count($wrong) . " wrong; the {$same} picked are the same\n";
    }
}

// ------------------------------------------------- part 3: signatures made elsewhere

require $tools . '/mldsa-key.php';
$made = json_decode((string) file_get_contents(__DIR__ . '/fixtures/ml-dsa-openssl.json'), true);
foreach ($made['sets'] as $set => $one) {
    $key = $b64($one['public']);
    check(MlDsa::verify((int) $set, $key, $one['message'], $b64($one['signature'])), "ML-DSA-{$set}: OpenSSL {$made['openssl']}'s signature is good");
    check(MlDsaKey::of((int) $set, hash('sha256', $one['seedOf'], true))->publicKey() === $key, "ML-DSA-{$set}: the same public key from the seed as OpenSSL's");
}
$url64 = static fn (string $text): string => (string) base64_decode(strtr($text, '-_', '+/'));
[$head, $payload, $signature] = explode('.', $made['jws']['jws']);
$rfc = $url64($made['jws']['jwk']['pub']);
check(MlDsa::verify(87, $rfc, "{$head}.{$payload}", $url64($signature)) && !MlDsa::verify(87, $rfc, "{$head}.{$payload}x", $url64($signature)), 'RFC 9964\'s ML-DSA-87 JWS is good, and not of another payload');
check(MlDsaKey::of(87, str_repeat("\0", 32))->publicKey() === $rfc, 'and its key is the one of its seed (all zeros)');

// ------------------------------------------------- part 4: signatures made here, and changed

foreach ([44, 65, 87] as $set) {
    $key = MlDsaKey::of($set);
    $other = MlDsaKey::of($set);
    $public = $key->publicKey();
    check(strlen($public) === MlDsa::KEY_BYTES[$set] && strlen($key->seed()) === 32 && $public !== $other->publicKey(), "ML-DSA-{$set}: a key of {$set}'s size, another each time");
    $good = 0;
    $refused = 0;
    foreach ([0, 1, 135, 136, 300] as $length) {
        $message = $length === 0 ? '' : random_bytes($length);
        $sig = $key->sign($message);
        $good += (int) MlDsa::verify($set, $public, $message, $sig);
        $flip = static function (string $bytes, int $at): string {
            $bytes[$at] = chr(ord($bytes[$at]) ^ (1 << random_int(0, 7)));
            return $bytes;
        };
        $last = MlDsa::SIGNATURE_BYTES[$set] - 1;
        foreach ([
            // The challenge, the response, the hints, and the last byte; the key; the message; the lengths.
            [$public, $message, $flip($sig, random_int(0, 31))], [$public, $message, $flip($sig, random_int(64, 2000))], [$public, $message, $flip($sig, random_int($last - 50, $last - 10))], [$public, $message, $flip($sig, $last)],
            [$flip($public, random_int(0, 31)), $message, $sig], [$flip($public, random_int(32, strlen($public) - 1)), $message, $sig], [$other->publicKey(), $message, $sig], [$public, $message . "\0", $sig], [$public, $message, $other->sign($message)],
            [$public, $message, substr($sig, 0, -1)], [$public, $message, $sig . "\0"], [$public, $message, ''], [substr($public, 0, -1), $message, $sig], [$public . "\0", $message, $sig], ['', $message, $sig],
        ] as [$k, $m, $s]) {
            $refused += (int) !MlDsa::verify($set, $k, $m, $s);
        }
    }
    check($good === 5 && $refused === 75, "ML-DSA-{$set}: 5 signatures made here are good, and 75 changed ones not: {$good}, {$refused}");
    $others = array_diff([0, 44, 65, 87, -50], [$set]);
    check(array_filter($others, static fn (int $s): bool => MlDsa::verify($s, $public, 'm', $key->sign('m'))) === [], "ML-DSA-{$set}: not as another set's");
    $at = str_repeat("\1", 32);
    check($key->sign('m', $at) === $key->sign('m', $at) && $key->sign('m') !== $key->sign('m'), "ML-DSA-{$set}: signing takes new randomness each time, but for a test's");
}

// ------------------------------------------------- part 5: OpenSSL's command, where it is there

/** A command's exit code and output. */
function command(array $args): array
{
    $proc = @proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [127, ''];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($proc), $out];
}

[$code, $said] = command(['openssl', 'list', '-signature-algorithms']);
if ($code === 0 && stripos($said, 'ML-DSA-87') !== false) {
    $tmp = sys_get_temp_dir() . '/wge-ml-dsa-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    foreach ([44 => 17, 65 => 18, 87 => 19] as $set => $arc) {
        $key = MlDsaKey::of($set);
        $message = random_bytes(200);
        file_put_contents("{$tmp}/m", $message);
        // The public key as SubjectPublicKeyInfo, and the seed as PKCS #8's seed-only form (RFC 9881).
        $oid = "\x30\x0b\x06\x09\x60\x86\x48\x01\x65\x03\x04\x03" . chr($arc);
        $bits = "\0" . $key->publicKey();
        $inner = $oid . "\x03\x82" . pack('n', strlen($bits)) . $bits;
        file_put_contents("{$tmp}/pub.der", "\x30\x82" . pack('n', strlen($inner)) . $inner);
        file_put_contents("{$tmp}/key.der", "\x30\x34\x02\x01\x00" . $oid . "\x04\x22\x80\x20" . $key->seed());
        file_put_contents("{$tmp}/s", $key->sign($message));
        $verify = ['openssl', 'pkeyutl', '-verify', '-rawin', '-pubin', '-keyform', 'DER', '-inkey', "{$tmp}/pub.der", '-in', "{$tmp}/m", '-sigfile', "{$tmp}/s"];
        [$ours, $out1] = command($verify);
        file_put_contents("{$tmp}/s", $key->sign($message . 'x'));
        [$changed] = command($verify);
        [$signed, $out2] = command(['openssl', 'pkeyutl', '-sign', '-rawin', '-keyform', 'DER', '-inkey', "{$tmp}/key.der", '-in', "{$tmp}/m", '-out', "{$tmp}/theirs"]);
        check($ours === 0 && $changed !== 0, "ML-DSA-{$set}: OpenSSL finds our signature good, and that of another message not: {$out1}");
        check($signed === 0 && MlDsa::verify($set, $key->publicKey(), $message, (string) file_get_contents("{$tmp}/theirs")), "ML-DSA-{$set}: we find the signature OpenSSL makes with our seed good: {$out2}");
    }
    array_map('unlink', glob("{$tmp}/*") ?: []);
    rmdir($tmp);
} else {
    echo "  part 5 (OpenSSL's command) not run: this computer's openssl has no ML-DSA (3.5 or later has)\n";
}

echo 'php ' . PHP_VERSION . ": {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo '  FAIL: ' . $f . "\n";
}
exit($failures === [] ? 0 : 1);
