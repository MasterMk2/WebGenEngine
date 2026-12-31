<?php
// Signing in where 0.10.0 and this version meet (docs/design/post-quantum.md §5): each version's own code
// run in a PHP of its own, over the same provider's keys and the same database. The older version is a
// commit's tree as test-update-older.php has it, in the folder WGE_UPDATE_FROM names.
//   1  a provider that lists its new keys (ML-DSA-87's, AKP, RFC 9964; ES384's; one of a kind no one
//      knows) beside its ES256 one: both versions take its ES256 tokens as before, and none signed
//      otherwise
//   2  passkeys: those 0.10.0 registered sign in to this version; this version's of ML-DSA and ES384 are
//      refused by 0.10.0 gone back to, without an error, where the others still sign in and new ones are
//      registered; and this version, come to again, takes them all
// Usage: WGE_UPDATE_FROM=<folder> php packages/server/test-older-logins.php
// Without WGE_UPDATE_FROM nothing is tested, and it says so.

declare(strict_types=1);

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\ExternalLogin;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Passkeys;
use WebGenEngine\Server\TestAuthenticator;
use WebGenEngine\Tools\MlDsaKey;

$from = getenv('WGE_UPDATE_FROM');
if (!is_string($from) || $from === '') {
    echo "test-older-logins: skipped: WGE_UPDATE_FROM names no older version's folder (docs/design/updates.md §10.1 says how to take one out)\n";
    exit(0);
}

/** The provider's keys and tokens, written once and read by both versions. */
function provider(string $file): void
{
    require_once dirname(__DIR__, 2) . '/tools/mldsa-key.php';
    $b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $ec = static function (string $curve, string $crv, int $bytes, string $kid, string $alg) use ($b64): array {
        $key = openssl_pkey_new(['curve_name' => $curve, 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($key)['ec'];
        return [$key, ['kty' => 'EC', 'crv' => $crv, 'x' => $b64(str_pad($d['x'], $bytes, "\0", STR_PAD_LEFT)), 'y' => $b64(str_pad($d['y'], $bytes, "\0", STR_PAD_LEFT)), 'kid' => $kid, 'use' => 'sig', 'alg' => $alg]];
    };
    [$p256, $es256] = $ec('prime256v1', 'P-256', 32, 'es', 'ES256');
    [, $es384] = $ec('secp384r1', 'P-384', 48, 'es384', 'ES384');
    $mldsa = MlDsaKey::of(87);
    $akp = ['kty' => 'AKP', 'alg' => 'ML-DSA-87', 'pub' => $b64($mldsa->publicKey()), 'kid' => 'pq', 'use' => 'sig'];
    $claims = ['iss' => 'https://id.example.org', 'aud' => 'wge', 'sub' => 'person-1', 'exp' => 1_800_000_300, 'iat' => 1_800_000_000, 'amr' => ['mfa'], 'roles' => ['admin'], 'name' => '合成 花子'];
    // The nonce is each sign-in's: signed when asked, by the private halves kept here.
    openssl_pkey_export($p256, $pem);
    file_put_contents($file, json_encode(['jwks' => ['keys' => [$akp, $es384, ['kty' => 'NEW', 'alg' => 'NEW-1', 'kid' => 'new', 'pub' => str_repeat('A', 4000)], $es256]], 'pem' => $pem, 'seed' => bin2hex($mldsa->seed()), 'claims' => $claims], JSON_THROW_ON_ERROR));
}

/** Part 1, by the version loaded: what came of each token, by what it was signed with. */
function external(string $file, string $tmp): array
{
    require_once dirname(__DIR__, 2) . '/tools/mldsa-key.php';
    $given = json_decode((string) file_get_contents($file), true);
    $secretFile = $tmp . '/secret';
    file_put_contents($secretFile, 'a-secret-of-these-tests');
    $settings = ExternalLogin::settings(['issuer' => 'https://id.example.org', 'clientId' => 'wge', 'clientSecretFile' => $secretFile, 'label' => 'ログイン', 'maxAge' => null, 'roles' => ['admin' => 'admin']], true);
    if (!is_array($settings)) {
        return ['settings' => $settings];
    }
    $token = '';
    $http = static function (string $method, string $url) use (&$token, $given): array {
        return ['status' => 200, 'body' => json_encode(match (true) {
            str_ends_with($url, '/openid-configuration') => ['issuer' => 'https://id.example.org', 'authorization_endpoint' => 'https://id.example.org/authorize', 'token_endpoint' => 'https://id.example.org/token', 'jwks_uri' => 'https://id.example.org/jwks', 'response_types_supported' => ['code'],
                'code_challenge_methods_supported' => ['S256'], 'id_token_signing_alg_values_supported' => ['ES256', 'ML-DSA-87'], 'token_endpoint_auth_methods_supported' => ['client_secret_basic']],
            str_ends_with($url, '/jwks') => $given['jwks'],
            default => ['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $token],
        }, JSON_UNESCAPED_SLASHES)];
    };
    $db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $external = new ExternalLogin($db, $settings['config'], $settings['secret'], $tmp . '/cache-' . bin2hex(random_bytes(4)), $http, static fn (): int => 1_800_000_001_000);
    $out = [];
    foreach (['ES256' => ['alg' => 'ES256', 'kid' => 'es'], 'ES256 without a kid' => ['alg' => 'ES256'], 'ML-DSA-87' => ['alg' => 'ML-DSA-87', 'kid' => 'pq'], 'ML-DSA-87 saying ES256' => ['alg' => 'ES256', 'kid' => 'pq']] as $what => $header) {
        $begun = $external->begin('login', 'https://cms.example.com', '', 'home.html', '198.51.100.7');
        parse_str((string) parse_url($begun['url'], PHP_URL_QUERY), $q);
        $input = ExternalLogin::b64(json_encode($header + ['typ' => 'JWT'])) . '.' . ExternalLogin::b64(json_encode(['nonce' => $q['nonce']] + $given['claims']));
        if (str_starts_with($what, 'ES256')) {
            openssl_sign($input, $der, $given['pem'], OPENSSL_ALGO_SHA256);
            $sig = '';
            for ($at = 2, $i = 0; $i < 2; $i++) {
                $n = ord($der[$at + 1]);
                $sig .= str_pad(ltrim(substr($der, $at + 2, $n), "\0"), 32, "\0", STR_PAD_LEFT);
                $at += 2 + $n;
            }
        } else {
            $sig = MlDsaKey::of(87, (string) hex2bin($given['seed']))->sign($input);
        }
        $token = $input . '.' . ExternalLogin::b64($sig);
        $done = $external->finish(http_build_query(['code' => 'c', 'state' => $q['state']]), [$begun['binding']]);
        $out[$what] = $done['ok'] ? 'signed in: ' . $done['identity']['sub'] : 'refused: ' . $done['reason'];
    }
    return $out;
}

/**
 * Part 2, by the version loaded, over the database and the keys of $dir: $make's ways of signing
 * registered, then each passkey there signed in with, and the list. The keys' private halves are
 * kept in $dir between the versions.
 */
function passkeys(string $dir, array $make): array
{
    $kept = json_decode((string) @file_get_contents("{$dir}/keys.json"), true) ?? ['clock' => 1_800_000_000_000, 'secret' => null, 'handle' => null, 'keys' => []];
    $clock = &$kept['clock'];
    $now = static function () use (&$clock): int {
        return $clock;
    };
    $db = PageStore::openDatabase("sqlite:{$dir}/wge.sqlite");
    $accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
    $code = static function () use (&$clock, &$kept): string {
        $clock += 31_000;
        return Accounts::totp((string) Accounts::base32Decode($kept['secret']), intdiv($clock, 30_000));
    };
    if ($kept['secret'] === null) {
        $accounts->addUser('writer', 'writer', 'writer-password-1');
        $kept['secret'] = $accounts->beginSecondFactor('writer')['secret'];
        $accounts->confirmSecondFactor('writer', 'writer-password-1', $code());
    }
    $passkeys = new Passkeys($db, $accounts, $now);
    $origin = 'http://localhost:8961';
    $account = ['name' => 'writer', 'role' => 'writer'];
    $out = ['registered' => [], 'signIn' => []];
    foreach ($make as $name => $alg) {
        $token = str_repeat('t', 43);
        $begun = $passkeys->answer('POST', '/api/account/passkeys/begin', json_encode(['password' => 'writer-password-1', 'current' => $code()]), $account, $token, $origin, [], 'test');
        $auth = new TestAuthenticator($alg);
        $kept['handle'] = $begun['body']['publicKey']['user']['id'] ?? $kept['handle'];
        $done = $passkeys->answer('POST', '/api/account/passkeys', json_encode(['name' => $name] + $auth->register('localhost', $origin, $begun['body']['publicKey']['challenge'] ?? '')), $account, $token, $origin, [], 'test');
        $out['registered'][$name] = $done['status'] === 200 ? 'ok' : json_encode([$begun['body'], $done['body']], JSON_UNESCAPED_UNICODE);
        if ($auth->key instanceof OpenSSLAsymmetricKey) {
            openssl_pkey_export($auth->key, $private);
        } else {
            $private = bin2hex($auth->key->seed());
        }
        $kept['keys'][$name] = ['alg' => $alg, 'credential' => bin2hex($auth->credential), 'private' => $private, 'count' => 0];
    }
    foreach ($kept['keys'] as $name => &$k) {
        $auth = new TestAuthenticator($k['alg'], (string) hex2bin($k['credential']));
        $auth->key = str_starts_with($k['private'], '-----') ? openssl_pkey_get_private($k['private']) : MlDsaKey::of([-48 => 44, -49 => 65, -50 => 87][$k['alg']], (string) hex2bin($k['private']));
        $auth->count = $k['count'];
        $begun = $passkeys->answer('POST', '/api/login/passkey/begin', '{}', null, null, $origin, [], 'test');
        $done = $passkeys->answer('POST', '/api/login/passkey', json_encode($auth->signIn('localhost', $origin, $begun['body']['publicKey']['challenge'], (string) $kept['handle'])), null, null, $origin, [$begun['binding']], 'test');
        $k['count'] = $auth->count;
        $out['signIn'][$name] = $done['status'] === 200 ? 'ok' : $done['body']['reason'];
    }
    unset($k);
    $db->exec('DELETE FROM login_attempts');
    $out['list'] = count($passkeys->answer('GET', '/api/account/passkeys', '', $account, null, $origin, [], 'test')['body']['passkeys']);
    file_put_contents("{$dir}/keys.json", json_encode($kept));
    return $out;
}

if (($argv[1] ?? '') === 'run') {
    [, , $packages, $what, $dir, $more] = $argv;
    foreach (['source/php/SourceFormat', 'source/php/Renderer', 'server/PageStore', 'server/Api', 'server/Blog', 'server/Site', 'server/Data', 'server/Plugins', 'server/StaticFiles', 'server/Accounts', 'server/Htaccess', 'server/Standalone', 'server/Passkeys', 'server/SecretFile', 'server/ExternalLogin'] as $file) {
        require_once "{$packages}/{$file}.php";
    }
    require_once __DIR__ . '/test-passkey-authenticator.php';
    set_error_handler(static function (int $no, string $text, string $file, int $line): bool {
        // What the program itself keeps quiet with @ stays so.
        if ((error_reporting() & $no) !== 0) {
            throw new ErrorException($text, 0, $no, $file, $line);
        }
        return false;
    });
    echo json_encode($what === 'external' ? external($more, $dir) : passkeys($dir, json_decode($more, true)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit(0);
}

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

$tmp = sys_get_temp_dir() . '/wge-older-logins-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void {
    array_map('unlink', glob("{$tmp}/*") ?: []);
    @rmdir($tmp);
});
$old = rtrim($from, '/') . '/packages';
$run = static function (string $packages, string $what, string $more) use ($tmp): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=1', '-d', 'error_log=/dev/null', __FILE__, 'run', $packages, $what, $tmp, $more], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    proc_close($proc);
    return json_decode($out, true) ?? ['said' => $out];
};
preg_match("/VERSION = '([^']*)'/", (string) file_get_contents("{$old}/server/Updates.php"), $m);
check(($m[1] ?? '') === '0.10.0' && !is_file("{$old}/server/MlDsa.php"), 'the older version is 0.10.0: ' . ($m[1] ?? 'none'));

// ------------------------------------------------- part 1

provider("{$tmp}/provider.json");
$expected = ['ES256' => 'signed in: person-1', 'ES256 without a kid' => 'signed in: person-1', 'ML-DSA-87' => 'refused: token', 'ML-DSA-87 saying ES256' => 'refused: token'];
foreach (['0.10.0' => $old, 'this version' => dirname(__DIR__)] as $version => $packages) {
    $got = $run($packages, 'external', "{$tmp}/provider.json");
    check($got === $expected, "{$version}: a provider's keys of other kinds beside its ES256 one are passed over: " . json_encode($got, JSON_UNESCAPED_UNICODE));
}

// ------------------------------------------------- part 2

$here = dirname(__DIR__);
$make = static fn (array $algs): string => json_encode($algs, JSON_THROW_ON_ERROR);
$got = $run($old, 'passkeys', $make(['old ES256' => -7, 'old RS256' => -257]));
check($got === ['registered' => ['old ES256' => 'ok', 'old RS256' => 'ok'], 'signIn' => ['old ES256' => 'ok', 'old RS256' => 'ok'], 'list' => 2], '0.10.0 registers two and signs in with them: ' . json_encode($got, JSON_UNESCAPED_UNICODE));
$got = $run($here, 'passkeys', $make([]));
check($got === ['registered' => [], 'signIn' => ['old ES256' => 'ok', 'old RS256' => 'ok'], 'list' => 2], 'this version signs in with 0.10.0\'s, before any is registered with it: ' . json_encode($got, JSON_UNESCAPED_UNICODE));
$new = ['ML-DSA-87' => -50, 'ML-DSA-65' => -49, 'ML-DSA-44' => -48, 'ES384' => -35, 'ES256' => -7];
$got = $run($here, 'passkeys', $make($new));
$all = array_fill_keys(['old ES256', 'old RS256', ...array_keys($new)], 'ok');
check($got === ['registered' => array_fill_keys(array_keys($new), 'ok'), 'signIn' => $all, 'list' => 7], 'this version registers one of each kind, and signs in with every one: ' . json_encode($got, JSON_UNESCAPED_UNICODE));
$got = $run($old, 'passkeys', $make(['back RS256' => -257]));
check($got === ['registered' => ['back RS256' => 'ok'], 'signIn' => array_replace($all, ['ML-DSA-87' => 'bad-request', 'ML-DSA-65' => 'bad-request', 'ML-DSA-44' => 'bad-request', 'ES384' => 'passkey-failed'], ['back RS256' => 'ok']), 'list' => 8], '0.10.0, gone back to, refuses this version\'s ML-DSA and ES384 passkeys, takes the others and registers one: ' . json_encode($got, JSON_UNESCAPED_UNICODE));
$got = $run($here, 'passkeys', $make([]));
check($got === ['registered' => [], 'signIn' => $all + ['back RS256' => 'ok'], 'list' => 8], 'this version, come to again, signs in with all of them: ' . json_encode($got, JSON_UNESCAPED_UNICODE));

echo 'php ' . PHP_VERSION . " (older-logins): {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo '  FAIL: ' . $f . "\n";
}
exit($failures === [] ? 0 : 1);
