<?php
// Tests for signing in with another provider's account (ExternalLogin.php, SecretFile.php, Accounts'
// external accounts and Standalone's ways; docs/design/external-login.md), against a provider made
// here (FakeProvider: its discovery document, keys, authorization and token endpoint, its ID tokens
// signed with keys made here), every check of the ID token spoilt one at a time.
// Usage: php packages/server/test-external-login.php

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
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/FormRules.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Notices.php';
require __DIR__ . '/Outbox.php';
require __DIR__ . '/Passkeys.php';
require __DIR__ . '/SiteSource.php';
require __DIR__ . '/Schema.php';
require __DIR__ . '/SecretFile.php';
require __DIR__ . '/ExternalLogin.php';
require dirname(__DIR__, 2) . '/tools/mldsa-key.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\ExternalLogin;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Passkeys;
use WebGenEngine\Server\Schema;
use WebGenEngine\Server\SecretFile;
use WebGenEngine\Server\SiteSource;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;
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

/** An ECDSA signature as openssl gives it (DER) made the bytes of r and s a JWS has (32 each; 48 for ES384). */
function rawSignature(string $der, int $bytes = 32): string
{
    $at = 2 + ((ord($der[1]) & 0x80) !== 0 ? ord($der[1]) & 0x7f : 0);
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $length = ord($der[$at + 1]);
        $int = ltrim(substr($der, $at + 2, $length), "\0");
        $out .= str_pad($int, $bytes, "\0", STR_PAD_LEFT);
        $at += 2 + $length;
    }
    return $out;
}

/**
 * A provider made here (OpenID Connect): its documents, keys and endpoints answered through the
 * fetcher ExternalLogin is given, its ID tokens signed with keys of its own.
 */
final class FakeProvider
{
    /** @var array<string, array{key: OpenSSLAsymmetricKey|MlDsaKey, jwk: array, alg: string}> */
    public array $keys = [];
    /** @var list<string> the addresses asked, in order */
    public array $asked = [];
    /** @var array<string, array{params: array, token: string, used: bool}> */
    public array $codes = [];
    /** The last token request: its headers and body */
    public ?array $tokenRequest = null;
    /** What the discovery document says, changed by the tests */
    public array $discovery;
    /** Answer nothing (down) */
    public bool $down = false;
    /** @var array<string, array{status: int, body: string}> answers put in place of the ones made */
    public array $override = [];

    public function __construct(public string $issuer, public string $clientId, public string $secret, public \Closure $seconds)
    {
        $this->discovery = [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
            'code_challenge_methods_supported' => ['S256'],
            'id_token_signing_alg_values_supported' => ['ES256', 'RS256', 'ES384', 'ML-DSA-87'],
        ];
        $this->addKey('k1', 'ES256');
    }

    public function addKey(string $kid, string $alg): void
    {
        if ($alg === 'ES256' || $alg === 'ES384') {
            [$curve, $crv, $bytes] = $alg === 'ES256' ? ['prime256v1', 'P-256', 32] : ['secp384r1', 'P-384', 48];
            $key = openssl_pkey_new(['curve_name' => $curve, 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            $d = openssl_pkey_get_details($key)['ec'];
            $jwk = ['kty' => 'EC', 'crv' => $crv, 'x' => ExternalLogin::b64(str_pad($d['x'], $bytes, "\0", STR_PAD_LEFT)), 'y' => ExternalLogin::b64(str_pad($d['y'], $bytes, "\0", STR_PAD_LEFT)), 'kid' => $kid, 'use' => 'sig', 'alg' => $alg];
        } elseif (str_starts_with($alg, 'ML-DSA-')) {
            $key = MlDsaKey::of((int) substr($alg, 7));
            $jwk = ['kty' => 'AKP', 'alg' => $alg, 'pub' => ExternalLogin::b64($key->publicKey()), 'kid' => $kid, 'use' => 'sig'];
        } else {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $d = openssl_pkey_get_details($key)['rsa'];
            $jwk = ['kty' => 'RSA', 'n' => ExternalLogin::b64($d['n']), 'e' => ExternalLogin::b64($d['e']), 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256'];
        }
        $this->keys[$kid] = ['key' => $key, 'jwk' => $jwk, 'alg' => $alg];
    }

    /** A JWT with these header and claims, signed with $kid's key (or $signature as given). */
    public function sign(array $header, array $claims, ?string $kid = 'k1', ?string $signature = null): string
    {
        $input = ExternalLogin::b64(json_encode($header, JSON_UNESCAPED_SLASHES)) . '.' . ExternalLogin::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
        if ($signature === null) {
            $k = $this->keys[$kid];
            if ($k['key'] instanceof MlDsaKey) {
                $signature = $k['key']->sign($input);
            } else {
                openssl_sign($input, $sig, $k['key'], $k['alg'] === 'ES384' ? OPENSSL_ALGO_SHA384 : OPENSSL_ALGO_SHA256);
                $signature = match ($k['alg']) { 'ES256' => rawSignature($sig), 'ES384' => rawSignature($sig, 48), default => $sig };
            }
        }
        return $input . '.' . ExternalLogin::b64($signature);
    }

    /**
     * The provider's side of the browser going to $url (begin's): someone signs in, and is sent back
     * with a code. The query of the way back (code and state); the code's ID token made of the
     * claims given over the usual ones (null takes one away), header likewise, signed by $kid.
     */
    public function authorize(string $url, array $claims = [], array $header = [], ?string $kid = 'k1', ?string $signature = null, ?\Closure $spoil = null): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $now = ($this->seconds)();
        $all = array_merge(['iss' => $this->issuer, 'aud' => $this->clientId, 'sub' => 'person-1', 'exp' => $now + 300, 'iat' => $now, 'nonce' => $params['nonce'] ?? '', 'auth_time' => $now - 30, 'amr' => ['pwd', 'hwk', 'mfa'], 'roles' => ['writer'], 'name' => '山田 花子'], $claims);
        $all = array_filter($all, static fn (mixed $v): bool => $v !== null);
        $head = array_filter(array_merge(['alg' => $kid !== null ? $this->keys[$kid]['alg'] : 'ES256', 'kid' => $kid, 'typ' => 'JWT'], $header), static fn (mixed $v): bool => $v !== null);
        $token = $spoil !== null ? ($spoil)($this, $head, $all) : $this->sign($head, $all, $kid, $signature);
        $code = ExternalLogin::b64(random_bytes(16));
        $this->codes[$code] = ['params' => $params, 'token' => $token, 'used' => false];
        return http_build_query(['code' => $code, 'state' => $params['state'] ?? ''], '', '&', PHP_QUERY_RFC3986);
    }

    /** The fetcher ExternalLogin is given. */
    public function http(): \Closure
    {
        return function (string $method, string $url, array $headers, ?string $body): ?array {
            $this->asked[] = $method . ' ' . $url;
            if ($this->down) {
                return null;
            }
            if (isset($this->override[$url])) {
                return $this->override[$url];
            }
            if ($method === 'GET' && $url === rtrim($this->issuer, '/') . '/.well-known/openid-configuration') {
                return ['status' => 200, 'body' => json_encode($this->discovery, JSON_UNESCAPED_SLASHES)];
            }
            if ($method === 'GET' && $url === $this->discovery['jwks_uri']) {
                return ['status' => 200, 'body' => json_encode(['keys' => array_values(array_map(static fn (array $k): array => $k['jwk'], $this->keys))], JSON_UNESCAPED_SLASHES)];
            }
            if ($method === 'POST' && $url === $this->discovery['token_endpoint']) {
                $this->tokenRequest = ['headers' => $headers, 'body' => $body];
                parse_str((string) $body, $form);
                $basic = 'Basic ' . base64_encode(urlencode($this->clientId) . ':' . urlencode($this->secret));
                $code = $this->codes[$form['code'] ?? ''] ?? null;
                if (($headers['Authorization'] ?? '') !== $basic) {
                    return ['status' => 401, 'body' => '{"error":"invalid_client"}'];
                }
                if ($code === null || $code['used'] || ($form['grant_type'] ?? '') !== 'authorization_code' || ($form['redirect_uri'] ?? '') !== ($code['params']['redirect_uri'] ?? '')
                    || ExternalLogin::b64(hash('sha256', (string) ($form['code_verifier'] ?? ''), true)) !== ($code['params']['code_challenge'] ?? '')) {
                    return ['status' => 400, 'body' => '{"error":"invalid_grant"}'];
                }
                $this->codes[$form['code']]['used'] = true;
                return ['status' => 200, 'body' => json_encode(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $code['token']])];
            }
            return ['status' => 404, 'body' => ''];
        };
    }
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$clock = 1_800_000_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$seconds = static function () use (&$clock): int {
    return intdiv($clock, 1000);
};
$cheap = ['cost' => 4];
$tmp = sys_get_temp_dir() . '/wge-test-external-' . bin2hex(random_bytes(4));
mkdir($tmp . '/site', 0775, true);
$secretFile = $tmp . '/client-secret';
file_put_contents($secretFile, "s3cret:with&odd=chars\n");

// ------------------------------------------------- part 1: the secret read from a file (SecretFile, §2.1)

// Read as smtp's passwordFile is (SecretFile; test-mail.php checks the reader itself, mail.md §16.5):
// here through externalLogin's settings, as the operator meets it, the site's folder refused.
$base = ['issuer' => 'https://id.example.org', 'clientId' => 'wge'];
$read = static function (string $text) use ($tmp, $base): array|string|null {
    $f = $tmp . '/secret-' . bin2hex(random_bytes(4));
    file_put_contents($f, $text);
    return ExternalLogin::settings($base + ['clientSecretFile' => $f], true, [$tmp . '/site']);
};
check(($read("abc\n")['secret'] ?? null) === 'abc' && ($read("abc\r\n")['secret'] ?? null) === 'abc' && ($read('abc')['secret'] ?? null) === 'abc' && ($read("\xEF\xBB\xBFabc\r\n")['secret'] ?? null) === 'abc', 'the client\'s secret: one line, its one line end (and a BOM) taken off');
foreach (["abc\ndef\n" => 'two lines', "\n" => 'nothing', '' => 'an empty file', "abc\n\n" => 'two line ends at its end', "a\x01b" => 'a control character', "a\tb" => 'a tab', "\xff\xfeabc" => 'not UTF-8', str_repeat('a', 1025) => 'more than 1024 bytes', str_repeat('a', 5000) => 'more than a file of a secret'] as $text => $what) {
    $why = $read((string) $text);
    check(is_string($why) && str_starts_with($why, 'externalLogin: clientSecretFile') && !str_contains($why, 'abc') && !str_contains($why, 'aaaa'), "a secret file of {$what} is refused, its value never in the reason ({$why})");
}
foreach (['relative/secret' => 'a relative path', $tmp . '/no-such-file' => 'no file', $tmp => 'a folder'] as $path => $what) {
    $why = ExternalLogin::settings($base + ['clientSecretFile' => $path], true);
    check(is_string($why) && str_starts_with($why, 'externalLogin: clientSecretFile'), "{$what} is refused ({$why})");
}
file_put_contents($tmp . '/site/secret', "abc\n");
$why = ExternalLogin::settings($base + ['clientSecretFile' => $tmp . '/site/secret'], true, [$tmp . '/site']);
check(is_string($why) && str_contains($why, 'inside the site\'s folder'), 'a secret in the site\'s folder (served as it is) is refused');
unlink($tmp . '/site/secret');
if (function_exists('symlink') && @symlink($secretFile, $tmp . '/secret-link')) {
    check((ExternalLogin::settings($base + ['clientSecretFile' => $tmp . '/secret-link'], true)['secret'] ?? null) === 's3cret:with&odd=chars', 'a link is followed (a container\'s secrets)');
}
check(SecretFile::oneLine('abc', 3) && !SecretFile::oneLine('abcd', 3) && !SecretFile::oneLine('', 3), 'one line: within the bytes, not empty');

// ------------------------------------------------- part 2: the settings (§2)

$good = ['issuer' => 'https://id.example.org', 'clientId' => 'wge', 'clientSecretFile' => $secretFile];
$s = ExternalLogin::settings($good, true);
check(is_array($s) && $s['secret'] === 's3cret:with&odd=chars' && $s['config']['idTokenAlg'] === 'ES256' && $s['config']['requireAmr'] === ['mfa'] && $s['config']['maxAge'] === 600 && $s['config']['scopes'] === ['openid', 'profile'] && $s['config']['roleClaim'] === 'roles' && $s['config']['roles'] === ['admin' => 'admin', 'editor' => 'editor', 'writer' => 'writer'] && $s['config']['label'] === ExternalLogin::DEFAULT_LABEL, 'the defaults: ES256, mfa, 600 seconds, openid profile, roles admin/editor/writer');
check(ExternalLogin::settings(null, true) === null, 'none: no sign-in with another provider');
$bad = [
    'an unknown key' => $good + ['clientSecret' => 'x'],
    'an http issuer not on this machine' => ['issuer' => 'http://id.example.org'] + $good,
    'an issuer with a query' => ['issuer' => 'https://id.example.org/?a=1'] + $good,
    'an issuer longer than 255 bytes' => ['issuer' => 'https://id.example.org/' . str_repeat('a', 240)] + $good,
    'no client' => ['clientId' => ''] + $good,
    'a client with a space' => ['clientId' => 'a b'] + $good,
    'no secret file' => ['clientSecretFile' => $tmp . '/missing'] + $good,
    'a secret in place of its file' => ['clientSecretFile' => 's3cret'] + $good,
    'alg none' => ['idTokenAlg' => 'none'] + $good,
    'alg HS256' => ['idTokenAlg' => 'HS256'] + $good,
    'scopes without openid' => ['scopes' => ['profile']] + $good,
    'a scope with a space' => ['scopes' => ['openid', 'a b']] + $good,
    'requireAmr not a list' => ['requireAmr' => 'mfa'] + $good,
    'requireAmr without mfa where the second step is required' => ['requireAmr' => ['pwd']] + $good,
    'a negative maxAge' => ['maxAge' => -1] + $good,
    'a maxAge as a string' => ['maxAge' => '600'] + $good,
    'a role claim that is a registered claim' => ['roleClaim' => 'sub'] + $good,
    'a role claim people change themselves (name)' => ['roleClaim' => 'name'] + $good,
    'a role claim people change themselves (email)' => ['roleClaim' => 'email'] + $good,
    'a role claim people change themselves (preferred_username)' => ['roleClaim' => 'preferred_username'] + $good,
    'roles to an unknown role' => ['roles' => ['boss' => 'owner']] + $good,
    'roles as a list' => ['roles' => ['admin']] + $good,
    'a label of 41 characters' => ['label' => str_repeat('あ', 41)] + $good,
    'a list in place of settings' => ['x'],
];
foreach ($bad as $what => $setting) {
    $r = ExternalLogin::settings($setting, true);
    check(is_string($r) && !str_contains($r, 's3cret'), "settings with {$what} are refused (and the secret never in the reason)");
}
check(is_array(ExternalLogin::settings(['requireAmr' => [], 'maxAge' => null] + $good, false)), 'where the second step is optional, an amr of nothing and no max_age may be set (Google, §10)');
check(is_array(ExternalLogin::settings(['issuer' => 'http://127.0.0.1:9999'] + $good, true)), 'an http issuer on this machine is taken (tests and development)');

// ------------------------------------------------- part 3: keys, signatures and the query

$p = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
$p->addKey('r1', 'RS256');
$ec = $p->keys['k1']['jwk'];
$rsa = $p->keys['r1']['jwk'];
check(ExternalLogin::publicKey($ec, 'ES256') !== null && ExternalLogin::publicKey($rsa, 'RS256') !== null, 'a P-256 JWK for ES256 and an RSA JWK for RS256 are read');
check(ExternalLogin::publicKey($ec, 'RS256') === null && ExternalLogin::publicKey($rsa, 'ES256') === null, 'a key of the other kind is not one for the way of signing set');
check(ExternalLogin::publicKey(['crv' => 'P-384'] + $ec, 'ES256') === null && ExternalLogin::publicKey(['x' => ExternalLogin::b64(random_bytes(31))] + $ec, 'ES256') === null, 'another curve, or x of 31 bytes, is refused');
check(ExternalLogin::publicKey(['x' => ExternalLogin::b64(str_repeat("\x01", 32))] + $ec, 'ES256') === null, 'a point off the curve is refused');
check(ExternalLogin::publicKey(['e' => ExternalLogin::b64("\x01")] + $rsa, 'RS256') === null && ExternalLogin::publicKey(['e' => ExternalLogin::b64("\x03")] + $rsa, 'RS256') === null, 'an RSA exponent other than 65537 is refused (e = 1 signs with no key)');
$small = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]))['rsa'];
check(ExternalLogin::publicKey(['kty' => 'RSA', 'n' => ExternalLogin::b64($small['n']), 'e' => ExternalLogin::b64($small['e'])], 'RS256') === null, 'RSA of 1024 bits is refused');
// ES384 and ML-DSA-87 (RFC 9964: kty AKP, its alg said in the key, pub).
$p->addKey('e1', 'ES384');
$p->addKey('m1', 'ML-DSA-87');
$p->addKey('m2', 'ML-DSA-65');
[$ec384, $akp, $akp65] = [$p->keys['e1']['jwk'], $p->keys['m1']['jwk'], $p->keys['m2']['jwk']];
check(ExternalLogin::publicKey($ec384, 'ES384') instanceof OpenSSLAsymmetricKey && ExternalLogin::publicKey($akp, 'ML-DSA-87') === ExternalLogin::unb64($akp['pub']) && strlen($akp['pub']) === 3456, 'a P-384 JWK for ES384 and an AKP one for ML-DSA-87 are read');
$fits = [];
foreach (['ec' => $ec, 'rsa' => $rsa, 'ec384' => $ec384, 'akp' => $akp, 'akp65' => $akp65, 'unknown' => ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => $ec['x']], 'empty' => []] as $kind => $jwk) {
    foreach ([...ExternalLogin::ALGS, 'ML-DSA-65', 'HS256', 'none', ''] as $alg) {
        if (ExternalLogin::publicKey($jwk, $alg) !== null) {
            $fits[] = "{$kind} {$alg}";
        }
    }
}
check($fits === ['ec ES256', 'rsa RS256', 'ec384 ES384', 'akp ML-DSA-87'], 'each kind of key is one for its own way of signing alone, and a kind not known for none: ' . implode(', ', $fits));
check(ExternalLogin::publicKey(array_diff_key($akp, ['alg' => 1]), 'ML-DSA-87') === null && ExternalLogin::publicKey(['alg' => 'ML-DSA-87'] + $akp65, 'ML-DSA-87') === null && ExternalLogin::publicKey(['kty' => 'EC'] + $akp, 'ML-DSA-87') === null
    && ExternalLogin::publicKey(['pub' => $akp['pub'] . 'AA'] + $akp, 'ML-DSA-87') === null && ExternalLogin::publicKey(['pub' => 1] + $akp, 'ML-DSA-87') === null, 'an AKP key without its alg, of another set\'s size, of another kty, or no text: refused');
check(ExternalLogin::publicKey(['crv' => 'P-256'] + $ec384, 'ES384') === null && ExternalLogin::publicKey(['crv' => 'P-384'] + $ec, 'ES384') === null && ExternalLogin::publicKey(['x' => ExternalLogin::b64(str_repeat("\x01", 48))] + $ec384, 'ES384') === null, 'for ES384, another curve\'s name, a P-256 point, a point off the curve: refused');
foreach (['e1' => [$ec384, 'ES384', 96], 'm1' => [$akp, 'ML-DSA-87', 4627]] as $kid => [$jwk, $alg, $length]) {
    [$h, $c, $sig] = explode('.', $p->sign(['alg' => $alg], ['a' => 1], $kid));
    $key = ExternalLogin::publicKey($jwk, $alg);
    $raw = (string) ExternalLogin::unb64($sig);
    $bad = $raw;
    $bad[40] = chr(ord($bad[40]) ^ 1);
    check(strlen($raw) === $length && ExternalLogin::verify($alg, "{$h}.{$c}", $raw, $key) && !ExternalLogin::verify($alg, "{$h}.{$c}x", $raw, $key) && !ExternalLogin::verify($alg, "{$h}.{$c}", $bad, $key)
        && !ExternalLogin::verify($alg, "{$h}.{$c}", substr($raw, 1), $key) && !ExternalLogin::verify($alg, "{$h}.{$c}", $raw . "\0", $key) && !ExternalLogin::verify($alg, "{$h}.{$c}", '', $key), "an {$alg} signature ({$length} bytes) checks out; over other bytes, a bit changed, of another length: not");
    // r and s of any other length are not r and s, though the same numbers.
    check($alg !== 'ES384' || !ExternalLogin::verify($alg, "{$h}.{$c}", substr($raw, 0, 48) . "\0" . substr($raw, 48), $key), "{$alg}: s with a 0 more in front is refused");
    $as = array_filter([...ExternalLogin::ALGS, 'ML-DSA-65', 'HS256', 'none'], static fn (string $a): bool => ExternalLogin::verify($a, "{$h}.{$c}", $raw, $key));
    check(array_values($as) === [$alg], "{$alg}'s key checks a signature as {$alg}'s alone: " . implode(', ', $as));
}
// RFC 9964's own example (appendix A), as a provider would send it.
$rfc = json_decode((string) file_get_contents(__DIR__ . '/fixtures/ml-dsa-openssl.json'), true)['jws'];
[$h, $c, $sig] = explode('.', $rfc['jws']);
check(ExternalLogin::verify('ML-DSA-87', "{$h}.{$c}", (string) ExternalLogin::unb64($sig), (string) ExternalLogin::publicKey($rfc['jwk'], 'ML-DSA-87')), 'RFC 9964\'s ML-DSA-87 JWK and JWS check out');
$jwt = $p->sign(['alg' => 'ES256'], ['a' => 1]);
[$h, $c, $sig] = explode('.', $jwt);
check(ExternalLogin::verify('ES256', "{$h}.{$c}", (string) ExternalLogin::unb64($sig), ExternalLogin::publicKey($ec, 'ES256')), 'an ES256 signature (r and s) checks out');
check(!ExternalLogin::verify('ES256', "{$h}.{$c}x", (string) ExternalLogin::unb64($sig), ExternalLogin::publicKey($ec, 'ES256')), 'not over other bytes');
check(!ExternalLogin::verify('ES256', "{$h}.{$c}", substr((string) ExternalLogin::unb64($sig), 0, 63), ExternalLogin::publicKey($ec, 'ES256')) && !ExternalLogin::verify('ES256', "{$h}.{$c}", str_repeat("\0", 64), ExternalLogin::publicKey($ec, 'ES256')), 'a signature of 63 bytes, or of zeros, is refused');
openssl_sign("{$h}.{$c}", $der, $p->keys['k1']['key'], OPENSSL_ALGO_SHA256);
check(!ExternalLogin::verify('ES256', "{$h}.{$c}", $der, ExternalLogin::publicKey($ec, 'ES256')), 'a DER signature is not taken for r and s');
$rjwt = $p->sign(['alg' => 'RS256'], ['a' => 1], 'r1');
[$h, $c, $sig] = explode('.', $rjwt);
check(ExternalLogin::verify('RS256', "{$h}.{$c}", (string) ExternalLogin::unb64($sig), ExternalLogin::publicKey($rsa, 'RS256')) && !ExternalLogin::verify('HS256', "{$h}.{$c}", (string) ExternalLogin::unb64($sig), ExternalLogin::publicKey($rsa, 'RS256')), 'an RS256 signature checks out; no other way of signing is ever checked');
check(ExternalLogin::unb64('YWJj') === 'abc' && ExternalLogin::unb64('YWJj=') === null && ExternalLogin::unb64('YW+j') === null && ExternalLogin::unb64('Y') === null, 'base64url is read strictly (no padding, no + or /)');
check(ExternalLogin::query('code=a%2Bb&state=x+y') === ['code' => 'a+b', 'state' => 'x y'] && ExternalLogin::query('state=a&state=b') === null && ExternalLogin::query(str_repeat('a', 4097)) === null, 'the query: decoded; a name twice, or longer than 4096 bytes, is refused');
check(ExternalLogin::page('account.html#passkeys') === 'account.html#passkeys' && ExternalLogin::page('https://evil.example/') === 'home.html' && ExternalLogin::page('//evil.example/') === 'home.html' && ExternalLogin::page('home.html#x"><') === 'home.html' && ExternalLogin::page('index.html') === 'home.html' && ExternalLogin::page(null) === 'home.html', 'the page to come back to is one of the editor\'s, else the home (no open redirect)');
check(ExternalLogin::endpointProblem('https://id.example.org/token', 'https://id.example.org') === null && ExternalLogin::endpointProblem('http://id.example.org/token', 'https://id.example.org') !== null && ExternalLogin::endpointProblem('http://127.0.0.1:1/token', 'https://id.example.org') !== null && ExternalLogin::endpointProblem('http://127.0.0.1:1/token', 'http://127.0.0.1:1') === null, 'endpoints: https, or http on this machine only for an issuer on this machine');
$r = ExternalLogin::fetch('GET', 'http://id.example.org/', [], null);
check($r === null, 'the fetcher asks nothing over http but on this machine');
check(Standalone::EXTERNAL_CALLBACK === ExternalLogin::CALLBACK, 'Standalone and ExternalLogin name the same way back');
check(Accounts::externalName('https://a', 's') !== Accounts::externalName('https://b', 's') && preg_match('/^ext-[a-z2-7]{12}$/D', Accounts::externalName('https://a', 's')) === 1 && Accounts::validName(Accounts::externalName('https://a', 's')), 'the name made from the issuer and sub: ext- and 12 of base32, apart for each issuer');

// ------------------------------------------------- the server, through Standalone

$secondsOf = $seconds;
$jar = [];
/** A server on its own, as standalone-entry.php makes one, with sign-in at $p. */
// The sign-ins begun from one source are not limited here but where the limit itself is tried (part 8):
// every request of a test comes from one source.
$serve = static function (FakeProvider $p, array $settings = [], bool $required = true, string $base = '', array $origins = ['https://cms.example.com'], ?Mail $mail = null, int $perSource = 100_000) use ($now, $cheap, $tmp, $format, $renderer, $packages, $secretFile): array {
    $db = TestDb::open('sqlite::memory:');
    $accounts = new Accounts($db, $now, hashOptions: $cheap, source: '198.51.100.7');
    $audit = $tmp . '/audit-' . bin2hex(random_bytes(4)) . '.jsonl';
    $api = new Api($db, $tmp . '/site', $format, $renderer, $now, hosts: array_map(Standalone::hostOf(...), $origins));
    $s = ExternalLogin::settings($settings + ['issuer' => $p->issuer, 'clientId' => $p->clientId, 'clientSecretFile' => $secretFile, 'label' => '合成の会でログイン'], $required);
    if (!is_array($s)) {
        throw new RuntimeException((string) $s);
    }
    $external = new ExternalLogin($db, $s['config'], $s['secret'], $tmp . '/cache-' . bin2hex(random_bytes(4)) . '.json', $p->http(), $now, beginsPerSource: $perSource);
    $notices = $mail === null ? null : new Notices($db, $mail, '合成の会', $origins[0], 'Asia/Tokyo', $now);
    $sa = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', $origins, $audit, $now, copySamples: false, base: $base, secondFactorRequired: $required, notices: $notices, passkeys: new Passkeys($db, $accounts, $now), externalLogin: $external);
    return [$sa, $accounts, $db, $audit, $external, $notices];
};
/** One request as a browser sends it; [status, headers, body (decoded JSON, or the text)]. */
$req = static function (Standalone $sa, string $method, string $target, ?array $body = null, ?string $as = null, array $headers = [], string $host = 'cms.example.com') use (&$jar): array {
    $h = $headers + ['host' => $host] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => 'https://' . $host, 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && ($jar[$as] ?? []) !== [] && !isset($h['cookie'])) {
        $h['cookie'] = implode('; ', array_map(static fn (string $k, string $v): string => "{$k}={$v}", array_keys($jar[$as]), $jar[$as]));
    }
    [$status, $replyHeaders, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $h);
    foreach ((array) ($replyHeaders['Set-Cookie'] ?? []) as $setCookie) {
        if ($as !== null && preg_match('/^([^=]+)=([^;]*)/', $setCookie, $m) === 1) {
            if ($m[2] === '') {
                unset($jar[$as][$m[1]]);
            } else {
                $jar[$as][$m[1]] = $m[2];
            }
        }
    }
    return [$status, $replyHeaders, str_starts_with($replyHeaders['Content-Type'] ?? '', 'application/json') ? json_decode((string) $out, true) : $out];
};
/** Signing in at $p from browser $as: begin, the provider's page, back. [callback's status, headers, begin's url]. */
$signIn = static function (Standalone $sa, FakeProvider $p, string $as, array $claims = [], array $header = [], ?string $kid = 'k1', ?\Closure $spoil = null, string $next = 'home.html', string $base = '') use ($req): array {
    [, , $begun] = $req($sa, 'POST', $base . '/api/login/external/begin', ['next' => $next], $as);
    $query = $p->authorize((string) ($begun['url'] ?? ''), $claims, $header, $kid, null, $spoil);
    [$status, $headers] = $req($sa, 'GET', $base . '/api/login/external/callback?' . $query, null, $as);
    return [$status, $headers, (string) ($begun['url'] ?? '')];
};
$location = static fn (array $headers): string => (string) ($headers['Location'] ?? '');

// ------------------------------------------------- part 4: signing in, end to end

$p = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
// Keys of other kinds among its keys too (an RSA one; ES384's and ML-DSA's as a provider moving to them
// lists them beside its ES256 one, one of an alg not known here, and one of a kty not known): never
// taken where ES256 is set, nor in the way.
$p->addKey('m1', 'ML-DSA-87');
$p->addKey('m2', 'ML-DSA-65');
$p->addKey('e1', 'ES384');
$p->keys['x1'] = ['key' => $p->keys['k1']['key'], 'jwk' => ['kty' => 'NEW', 'alg' => 'NEW-1', 'kid' => 'x1', 'use' => 'sig', 'pub' => str_repeat('A', 5000)], 'alg' => 'NEW-1'];
$p->addKey('r1', 'RS256');
[$sa, $accounts, $db, $audit, $external] = $serve($p);
$accounts->addUser('chief', 'admin', 'chief-password-1');
[$status, , $body] = $req($sa, 'GET', '/api/ping');
check($status === 401 && $body['login'] === true && $body['external'] === '合成の会でログイン', 'before signing in, ping says there is a provider, with its button\'s words');
[$status, $headers, $body] = $req($sa, 'POST', '/api/login/external/begin', ['next' => 'posts.html'], 'b1');
$url = (string) ($body['url'] ?? '');
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
check($status === 200 && str_starts_with($url, 'https://id.example.org/authorize?'), 'begin answers the provider\'s authorization address');
check(($q['response_type'] ?? '') === 'code' && ($q['client_id'] ?? '') === 'wge' && ($q['redirect_uri'] ?? '') === 'https://cms.example.com/api/login/external/callback' && ($q['scope'] ?? '') === 'openid profile' && ($q['code_challenge_method'] ?? '') === 'S256' && ($q['max_age'] ?? '') === '600' && !isset($q['prompt']), 'with code, the client, the callback, openid profile, PKCE S256 and max_age 600');
check(preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) ($q['state'] ?? '')) === 1 && preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) ($q['nonce'] ?? '')) === 1 && preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) ($q['code_challenge'] ?? '')) === 1 && $q['state'] !== $q['nonce'], 'state, nonce and the challenge: 32 random bytes each');
$set = (string) ((array) ($headers['Set-Cookie'] ?? []))[0];
check(str_starts_with($set, '__Host-wge-external=') && str_contains($set, 'SameSite=Lax') && str_contains($set, 'HttpOnly') && str_contains($set, 'Secure') && str_contains($set, 'Path=/;') && str_contains($set, 'Max-Age=600'), 'the binding\'s cookie: __Host-, HttpOnly, Secure, SameSite=Lax (the provider sends back from another site), 10 minutes');
$row = $db->query('SELECT * FROM external_flows')->fetch(PDO::FETCH_ASSOC);
check($row !== false && $row['state_hash'] === hash('sha256', $q['state']) && !str_contains(json_encode($row), $q['state']) && $row['source'] === '198.51.100.7' && $row['next'] === 'posts.html', 'the sign-in is kept by its state\'s hash only, with where it came from and the page');
[$status] = $req($sa, 'POST', '/api/login/external/begin', ['next' => 'home.html'], 'x', ['x-wge-request' => '']);
[$status2] = $req($sa, 'POST', '/api/login/external/begin', ['next' => 'home.html'], 'x', ['origin' => 'https://evil.example']);
[$status3] = $req($sa, 'GET', '/api/login/external/begin', null, 'x');
check($status === 403 && $status2 === 403 && $status3 === 403, 'begin is a POST from the editor\'s own pages only (no sign-in begun from another site)');

$query = $p->authorize($url);
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $query, null, 'b1');
$cookies = (array) ($headers['Set-Cookie'] ?? []);
check($status === 303 && $location($headers) === '/editor/posts.html', 'the way back: 303 to the page asked for');
check(count(array_filter($cookies, static fn (string $c): bool => str_starts_with($c, '__Host-wge-session=') && str_contains($c, 'SameSite=Strict'))) === 1 && count(array_filter($cookies, static fn (string $c): bool => str_starts_with($c, '__Host-wge-external=;') && str_contains($c, 'Max-Age=0'))) === 1, 'a session\'s cookie (Strict, as always), and the binding\'s taken away');
$tr = $p->tokenRequest;
parse_str((string) $tr['body'], $form);
check(($tr['headers']['Authorization'] ?? '') === 'Basic ' . base64_encode('wge:s3cret%3Awith%26odd%3Dchars') && ($form['grant_type'] ?? '') === 'authorization_code' && ($form['redirect_uri'] ?? '') === 'https://cms.example.com/api/login/external/callback' && !isset($form['client_secret']), 'the code exchanged with client_secret_basic (each part form-encoded, RFC 6749 §2.3.1), the same redirect_uri');
check(ExternalLogin::b64(hash('sha256', (string) ($form['code_verifier'] ?? ''), true)) === $q['code_challenge'], 'with the PKCE verifier of the challenge sent');
[$status, , $body] = $req($sa, 'GET', '/api/ping', null, 'b1');
$name = Accounts::externalName('https://id.example.org', 'person-1');
check($status === 200 && $body['account']['name'] === $name && $body['account']['role'] === 'writer' && $body['account']['external'] === true && $body['account']['display'] === '山田 花子' && !isset($body['account']['secondFactor']), 'signed in as the account made for the issuer and sub, a writer, its display name; not asked to set up the second step here (the provider\'s mfa, §6.1)');
[$status] = $req($sa, 'GET', '/api/pages', null, 'b1');
check($status === 200, 'and may use the editor although this site requires the second step (not "enroll")');
$u = array_values(array_filter($accounts->users(), static fn (array $u): bool => $u['name'] === $name))[0] ?? null;
check($u !== null && ($u['external'] ?? false) === true && $u['display'] === '山田 花子' && $db->query("SELECT password_hash FROM users WHERE name = '{$name}'")->fetchColumn() === Accounts::NO_PASSWORD, 'the user\'s list marks it as another provider\'s; it has no password hash');
check($db->query('SELECT COUNT(*) FROM external_flows')->fetchColumn() == 0, 'the sign-in is gone once taken');
$line = json_decode((string) array_slice(file($audit) ?: [''], -1)[0], true);
check(($line['actor'] ?? null) === $name && ($line['path'] ?? null) === ExternalLogin::CALLBACK && ($line['status'] ?? null) === 200, 'the sign-in is in the record of changes, under the name');

// The same answer again (a replay), or in another browser (login CSRF), or a state not begun here.
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $query, null, 'b1-again');
check($status === 303 && $location($headers) === '/editor/login.html#external=flow', 'an answer used once is not taken again (flow)');
$jar['victim'] = [];
[, , $url2] = [0, 0, ($req($sa, 'POST', '/api/login/external/begin', ['next' => 'home.html'], 'attacker')[2]['url'])];
$attackerQuery = $p->authorize($url2, ['sub' => 'attacker']);
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $attackerQuery, null, 'victim');
check($status === 303 && $location($headers) === '/editor/login.html#external=flow' && !isset($jar['victim']['__Host-wge-session']), 'the attacker\'s answer opened in another browser (no binding cookie) signs no one in (login CSRF)');
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $attackerQuery, null, 'attacker');
check($location($headers) === '/editor/login.html#external=flow', 'and the sign-in is gone after that try: not used by the attacker either');
[, , $u3] = $req($sa, 'POST', '/api/login/external/begin', [], 'b3');
$q3 = $p->authorize($u3['url']);
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $q3, null, 'b3', ['cookie' => '__Host-wge-external=' . ExternalLogin::b64(random_bytes(32))]);
check($location($headers) === '/editor/login.html#external=flow', 'a binding cookie of another value is refused');
[, , $u4] = $req($sa, 'POST', '/api/login/external/begin', [], 'b4');
$q4 = $p->authorize($u4['url']);
$planted = '__Host-wge-external=' . ExternalLogin::b64(random_bytes(32)) . '; ' . implode('; ', array_map(static fn (string $k, string $v): string => "{$k}={$v}", array_keys($jar['b4']), $jar['b4']));
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $q4, null, 'b4', ['cookie' => $planted]);
check($location($headers) === '/editor/home.html', 'one planted in front of the right one does not stop it (passkey.md §2.5)');
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?state=' . ExternalLogin::b64(random_bytes(32)) . '&code=x', null, 'b1');
[$status2, $headers2] = $req($sa, 'GET', '/api/login/external/callback', null, 'b1');
[$status3, $headers3] = $req($sa, 'GET', '/api/login/external/callback?state=a&state=b', null, 'b1');
check($location($headers) === '/editor/login.html#external=flow' && $location($headers2) === '/editor/login.html#external=flow' && $location($headers3) === '/editor/login.html#external=flow', 'a state not begun here, none, or two: flow');
$asked = count($p->asked);
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?state=' . ExternalLogin::b64(random_bytes(32)) . '&code=x', null, 'b1');
check(count($p->asked) === $asked, 'an answer to no sign-in begun here asks nothing of the provider');
[, , $u5] = $req($sa, 'POST', '/api/login/external/begin', [], 'b5');
$q5 = $p->authorize($u5['url']);
$clock += ExternalLogin::FLOW_MS;
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $q5, null, 'b5');
check($location($headers) === '/editor/login.html#external=flow', 'a sign-in that came back after 10 minutes is refused');
[, , $u6] = $req($sa, 'POST', '/api/login/external/begin', [], 'b6');
parse_str((string) parse_url($u6['url'], PHP_URL_QUERY), $q6);
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?error=access_denied&error_description=%3Cb%3Ehi&state=' . $q6['state'], null, 'b6');
check($location($headers) === '/editor/login.html#external=denied' && !str_contains($location($headers), 'hi'), 'the provider\'s refusal: denied, without its description');
[, , $u7] = $req($sa, 'POST', '/api/login/external/begin', [], 'b7');
$q7 = $p->authorize($u7['url']);
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $q7 . '&iss=' . rawurlencode('https://other.example'), null, 'b7');
check($location($headers) === '/editor/login.html#external=provider', 'an iss of another provider with the answer (RFC 9207) is refused');
[, , $u8] = $req($sa, 'POST', '/api/login/external/begin', [], 'b8');
$q8 = $p->authorize($u8['url']);
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $q8 . '&iss=' . rawurlencode('https://id.example.org'), null, 'b8');
check($location($headers) === '/editor/home.html', 'and this provider\'s iss is taken');
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $q8, null, 'b8', [], 'evil.example');
check($status === 403, 'the way back on a host not the editor\'s is refused');

// A browser not seen before is told of by e-mail (mail.md §13); one known is not, though its mark (a
// Strict cookie) does not come with the provider's way back: begin's request brought it.
$outbox = [];
$mailed = new Mail('noreply@example.com', '合成の会', static function (string $to, string $subject) use (&$outbox): bool {
    $outbox[] = (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?= ?/', static fn (array $m): string => (string) base64_decode($m[1], true), $subject);
    return true;
});
$pn = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[$sn, , $dbN, , , $notN] = $serve($pn, mail: $mailed);
// The way back as a browser sends it from the provider's site: the Lax binding only, no Strict cookie.
$backFrom = static function (string $as) use (&$jar): array {
    return ['cookie' => '__Host-wge-external=' . ($jar[$as]['__Host-wge-external'] ?? '')];
};
$noticed = static function (string $as) use ($req, $sn, $pn, $backFrom): void {
    [, , $b] = $req($sn, 'POST', '/api/login/external/begin', [], $as);
    $req($sn, 'GET', '/api/login/external/callback?' . $pn->authorize((string) $b['url'], ['sub' => 'person-n']), null, $as, $backFrom($as));
};
$noticed('phone');
$nn = Accounts::externalName('https://id.example.org', 'person-n');
// An address confirmed, taking the sign-in notices (as passkeys' test sets one).
$notN->manage('POST', '/api/notices/address', ['address' => 'person@example.jp'], ['name' => $nn], true, null, '');
$dbN->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$nn, 'person@example.jp']);
$outbox = [];
$noticed('phone');
check(count($outbox) === 1 && str_contains($outbox[0], '新しい端末') && isset($jar['phone']['__Host-wge-device']), 'signed in at the provider from a browser not seen before: told of, and the browser gets its mark');
$outbox = [];
$noticed('phone');
check($outbox === [], 'again from that browser: known (its mark taken at begin), nothing sent');
$outbox = [];
$noticed('laptop');
check(count($outbox) === 1, 'another browser: told of');
// The language of their screens (the cookie; the way back has no header of WGE's) is kept for their
// mail, after this sign-in is told of in the one used before (admin-english.md §35.2).
$noticedIn = static function (string $as, string $lang) use ($req, $sn, $pn, $backFrom): array {
    [, , $b] = $req($sn, 'POST', '/api/login/external/begin', [], $as);
    $back = $backFrom($as);
    return $req($sn, 'GET', '/api/login/external/callback?' . $pn->authorize((string) $b['url'], ['sub' => 'person-n']), null, $as, ['cookie' => $back['cookie'] . '; wge_lang=' . $lang, 'accept-language' => 'fr']);
};
$outbox = [];
$noticedIn('tablet', 'en');
$first = $outbox;
$outbox = [];
$noticedIn('desktop', 'ja');
check(count($first) === 1 && str_contains($first[0], '新しい端末') && count($outbox) === 1 && str_contains($outbox[0], 'Sign-in from a new device'), 'signed in at the provider with the screens in English: told of in Japanese, used before; the next, in English: ' . json_encode([$first, $outbox], JSON_UNESCAPED_UNICODE));
// The language could not be written (the database locked at that moment): signed in all the same, with
// the cookie, and the language before stays.
if (TestDb::sqliteOnly('a write made to fail by a trigger (the language last used)')) {
    $dbN->exec("CREATE TRIGGER no_lang BEFORE UPDATE OF last_lang ON account_prefs BEGIN SELECT RAISE(ABORT, 'made to fail'); END");
    $errorLog = ini_set('error_log', $logN = (string) tempnam(sys_get_temp_dir(), 'wge'));
    try {
        [$status, $headers] = $noticedIn('kiosk', 'en');
    } catch (Throwable $e) {
        [$status, $headers] = [get_class($e), []];
    }
    ini_set('error_log', (string) $errorLog);
    $dbN->exec('DROP TRIGGER no_lang');
    check($status === 303 && $location($headers) === '/editor/home.html' && isset($jar['kiosk']['__Host-wge-session']) && $dbN->query("SELECT last_lang FROM account_prefs WHERE name = '{$nn}'")->fetchColumn() === 'ja' && str_contains((string) file_get_contents($logN), 'the language last used could not be noted'), 'the language not noted (its write fails): signed in all the same, logged: ' . json_encode([$status, array_keys($jar['kiosk'] ?? [])]));
    unlink($logN);
}
$sn = $dbN = $notN = null;

// ------------------------------------------------- part 5: each check of the ID token, spoilt

$spoilt = [
    'signed with RS256 where ES256 is set' => [[], ['alg' => 'RS256'], 'r1'],
    'signed with the ES256 key but saying RS256 in its header' => [[], ['alg' => 'RS256'], 'k1'],
    'signed with the ES256 key but saying ES384 in its header' => [[], ['alg' => 'ES384'], 'k1'],
    'signed with ES384 where ES256 is set' => [[], [], 'e1'],
    'signed with ML-DSA-87 where ES256 is set' => [[], [], 'm1'],
    'signed with ML-DSA-87 but saying ES256 in its header' => [[], ['alg' => 'ES256'], 'm1'],
    'alg none and no signature' => [[], ['alg' => 'none', 'kid' => null], null, static fn (FakeProvider $p, array $h, array $c): string => ExternalLogin::b64(json_encode(['alg' => 'none'])) . '.' . ExternalLogin::b64(json_encode($c)) . '.'],
    'HS256 keyed with the client\'s secret' => [[], [], null, static fn (FakeProvider $p, array $h, array $c): string => ($in = ExternalLogin::b64(json_encode(['alg' => 'HS256'])) . '.' . ExternalLogin::b64(json_encode($c))) . '.' . ExternalLogin::b64(hash_hmac('sha256', $in, $p->secret, true))],
    'a signature of another key of the same kid' => [[], [], null, static function (FakeProvider $p, array $h, array $c): string {
        $other = new FakeProvider($p->issuer, $p->clientId, $p->secret, static fn (): int => 0);
        return $other->sign($h, $c);
    }],
    'its claims changed after signing' => [[], [], null, static function (FakeProvider $p, array $h, array $c): string {
        [$a, , $s] = explode('.', $p->sign($h, $c));
        return $a . '.' . ExternalLogin::b64(json_encode(['roles' => ['admin']] + $c)) . '.' . $s;
    }],
    'a kid not among the keys' => [[], ['kid' => 'nope']],
    'critical header parameters' => [[], ['crit' => ['exp']]],
    'iss of another provider' => [['iss' => 'https://other.example']],
    'iss with a "/" more' => [['iss' => 'https://id.example.org/']],
    'aud of another client' => [['aud' => 'other']],
    'aud of two clients and no azp' => [['aud' => ['wge', 'other']]],
    'azp of another client' => [['azp' => 'other']],
    'no aud' => [['aud' => null]],
    'run out (exp)' => [['exp' => 'past']],
    'no exp' => [['exp' => null]],
    'exp as a string' => [['exp' => 'string']],
    'made in the future (iat)' => [['iat' => 'future']],
    'made before this sign-in (iat)' => [['iat' => 'old']],
    'not good yet (nbf)' => [['nbf' => 'future']],
    'another nonce' => [['nonce' => 'other']],
    'no nonce' => [['nonce' => null]],
    'no sub' => [['sub' => null]],
    'a sub of 256 bytes' => [['sub' => str_repeat('a', 256)]],
    'no auth_time (max_age was sent)' => [['auth_time' => null]],
    'amr as a string' => [['amr' => 'mfa']],
    'not a JWT' => [[], [], null, static fn (): string => 'not.a.jwt'],
    'four parts' => [[], [], null, static fn (FakeProvider $p, array $h, array $c): string => $p->sign($h, $c) . '.x'],
];
foreach ($spoilt as $what => $how) {
    [$claims, $header, $kid, $spoil] = $how + [1 => [], 2 => 'k1', 3 => null];
    $t = $seconds();
    $claims = array_map(static fn (mixed $v): mixed => match ($v) { 'past' => $t - 120, 'future' => $t + 600, 'old' => $t - 3600, 'string' => (string) ($t + 300), default => $v }, $claims);
    $before = (int) $db->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
    [$status, $headers] = $signIn($sa, $p, 'spoil', $claims, $header, $kid, $spoil);
    $after = (int) $db->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
    check($location($headers) === '/editor/login.html#external=token' && $after === $before, "an ID token {$what} signs no one in (token)");
}
[$status, $headers] = $signIn($sa, $p, 'amr', ['amr' => ['pwd']]);
check($location($headers) === '/editor/login.html#external=mfa', 'without mfa in amr (the second step not passed at the provider): mfa');
[$status, $headers] = $signIn($sa, $p, 'amr', ['amr' => null]);
check($location($headers) === '/editor/login.html#external=mfa', 'with no amr at all: mfa');
[$status, $headers] = $signIn($sa, $p, 'stale', ['auth_time' => $seconds() - 700]);
check($location($headers) === '/editor/login.html#external=stale', 'signed in at the provider longer ago than max_age: stale');
[$status, $headers] = $signIn($sa, $p, 'skew', ['auth_time' => $seconds() - 650, 'exp' => $seconds() - 50, 'iat' => $seconds() + 50]);
check($location($headers) === '/editor/home.html', 'clocks a minute apart are taken (exp, iat, auth_time)');
[$status, $headers] = $signIn($sa, $p, 'azp', ['aud' => ['wge', 'other'], 'azp' => 'wge', 'sub' => 'person-2']);
check($location($headers) === '/editor/home.html', 'aud of two clients with azp of this one is taken');

// ------------------------------------------------- part 6: roles, made at the first sign-in, written again each time (§6)

$count = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$users = $count();
[$status, $headers] = $signIn($sa, $p, 'norole', ['sub' => 'person-9', 'roles' => null]);
check($location($headers) === '/editor/login.html#external=no-role' && $count() === $users, 'no role: refused, and no account made');
[$status, $headers] = $signIn($sa, $p, 'norole', ['sub' => 'person-9', 'roles' => ['visitor', 'guest']]);
check($location($headers) === '/editor/login.html#external=no-role' && $count() === $users, 'roles none of which maps: no-role');
[$status, $headers] = $signIn($sa, $p, 'twoRoles', ['sub' => 'person-9', 'roles' => ['admin', 'editor']]);
check($location($headers) === '/editor/login.html#external=role-ambiguous' && $count() === $users, 'two roles at once: refused (role-ambiguous)');
[$status, $headers] = $signIn($sa, $p, 'oneString', ['sub' => 'person-9', 'roles' => 'editor', 'name' => "名\u{202e}前\n"]);
$n9 = Accounts::externalName('https://id.example.org', 'person-9');
check($location($headers) === '/editor/home.html' && $db->query("SELECT role FROM users WHERE name = '{$n9}'")->fetchColumn() === 'editor', 'a role as one string is taken');
check($accounts->externalOf($n9)['display'] === '名 前', 'a display name has no control or format characters');
[$status, $headers] = $signIn($sa, $p, 'again', ['sub' => 'person-9', 'roles' => ['admin', 'admin']]);
check($location($headers) === '/editor/home.html' && $db->query("SELECT role FROM users WHERE name = '{$n9}'")->fetchColumn() === 'admin' && $count() === $users + 1, 'the role written again at the next sign-in (one account, not two)');
[$status, , $body] = $req($sa, 'POST', "/api/users/{$n9}/role", ['role' => 'writer'], 'again');
check($status === 409 && $body['reason'] === 'external-account', 'its role is not changed here (it comes from the provider)');
$accounts->confirmIdentity('chief', 'x', 'chief-password-1');
$req($sa, 'POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1'], 'chief');
$chiefSecret = $accounts->beginSecondFactor('chief')['secret'];
$accounts->confirmSecondFactor('chief', 'chief-password-1', Accounts::totp((string) Accounts::base32Decode($chiefSecret), intdiv($clock, 30_000)));
$clock += 31_000;
[$status] = $req($sa, 'POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1', 'code' => Accounts::totp((string) Accounts::base32Decode($chiefSecret), intdiv($clock, 30_000))], 'chief');
check($status === 200, 'this site\'s own admin still signs in with the password and the second step (the way out when the provider is down)');
$clock += 31_000;
$req($sa, 'POST', '/api/account/reauth', ['password' => 'chief-password-1', 'current' => Accounts::totp((string) Accounts::base32Decode($chiefSecret), intdiv($clock, 30_000))], 'chief');
[$status, , $body] = $req($sa, 'POST', "/api/users/{$n9}/password", ['password' => 'a-new-password-1'], 'chief');
check($status === 409 && $body['reason'] === 'external-account' && $db->query("SELECT password_hash FROM users WHERE name = '{$n9}'")->fetchColumn() === Accounts::NO_PASSWORD, 'an admin cannot give another provider\'s account a password');
[$status, , $body] = $req($sa, 'POST', "/api/users/{$n9}/role", ['role' => 'writer'], 'chief');
check($status === 409 && $body['reason'] === 'external-account', 'nor change its role');
[$status, , $body] = $req($sa, 'POST', '/api/login', ['name' => $n9, 'password' => Accounts::NO_PASSWORD], 'guess');
check($status === 401 && $body['reason'] === 'login-failed', 'its name and any password never sign in');
foreach (['/api/account/password' => ['current' => 'x', 'password' => 'a-new-password-1'], '/api/account/second-factor/begin' => [], '/api/account/passkeys/begin' => ['name' => 'k', 'password' => 'x'], '/api/account/reauth' => ['password' => 'x']] as $way => $what) {
    [$status, , $body] = $req($sa, 'POST', $way, $what, 'again');
    check($status === 409 && $body['reason'] === 'external-account', "another provider's account: {$way} is refused (no password, second step or passkeys here)");
}
check($accounts->beginSecondFactor($n9)['reason'] === 'external-account', 'Accounts refuses it too');
[$status, , $body] = $req($sa, 'GET', '/api/account', null, 'again');
check($status === 200 && $body['account']['external'] === true, 'one\'s account says it is another provider\'s');

// The role taken away at the provider: refused, and its sessions here end (§10, 2).
$sessionsOf = static fn (string $n): int => (int) $db->query("SELECT COUNT(*) FROM sessions WHERE user = '{$n}'")->fetchColumn();
check($sessionsOf($n9) >= 2, 'it holds sessions');
[$status, $headers] = $signIn($sa, $p, 'later', ['sub' => 'person-9', 'roles' => []]);
check($location($headers) === '/editor/login.html#external=no-role' && $sessionsOf($n9) === 0, 'its role taken away: refused, and every session of it ended');
[$status] = $req($sa, 'GET', '/api/pages', null, 'again');
check($status === 401, 'the browser that was signed in is signed out');

// Disabled here: not made again, not its role written.
[$status, $headers] = $signIn($sa, $p, 'p9', ['sub' => 'person-9', 'roles' => ['writer']]);
$req($sa, 'POST', "/api/users/{$n9}/disabled", ['disabled' => true], 'chief');
check($sessionsOf($n9) === 0, 'disabled: its sessions end at once');
[$status, $headers] = $signIn($sa, $p, 'p9', ['sub' => 'person-9', 'roles' => ['admin']]);
check($location($headers) === '/editor/login.html#external=disabled' && $count() === $users + 1 && $db->query("SELECT role FROM users WHERE name = '{$n9}'")->fetchColumn() === 'writer', 'a disabled account cannot sign in at the provider, is not made again, and its role is not written');

// An account of this site's own with the name made for it: never joined (§6).
// (Made as an older version could: addUser no longer makes such a name.)
$db->prepare("INSERT INTO users (name, password_hash, role, disabled, created_at, password_at) VALUES (?, ?, 'writer', 0, 1, 1)")->execute([Accounts::externalName('https://id.example.org', 'person-7'), password_hash('a-password-of-12', PASSWORD_DEFAULT, $cheap)]);
[$status, $headers] = $signIn($sa, $p, 'p7', ['sub' => 'person-7', 'roles' => ['admin']]);
check($location($headers) === '/editor/login.html#external=name-taken', 'a local account of the made name is not joined (name-taken)');

// The names made for another provider's accounts are never this site's own (the review's low 4).
check($accounts->addUser('ext-abcdefghijkl', 'writer', 'a-password-of-12')['reason'] === 'invalid-name' && $accounts->addUser('ext-x', 'writer', 'a-password-of-12')['reason'] === 'invalid-name', 'no account of this site\'s own is made with a name that starts ext-');
$db0f = TestDb::open('sqlite::memory:');
check((new Accounts($db0f, $now, hashOptions: $cheap))->addFirstAdmin('ext-boss', 'a-password-of-12')['reason'] === 'invalid-name', 'nor as the first admin');
$db0f = null;

// The same sub at another provider is another account; bound by issuer and sub only, never the name.
$other = $accounts->openExternal('https://other.example', ['sub' => 'person-1', 'name' => '山田 花子', 'role' => 'admin']);
check($other['ok'] && $other['account']['name'] !== $name && $other['account']['role'] === 'admin' && $db->query("SELECT role FROM users WHERE name = '{$name}'")->fetchColumn() === 'writer', 'the same sub and name at another provider is another account');

// The last admin: an external admin made editor where no other admin is left (§6).
$p2 = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[$sb, $accountsB, $dbB] = $serve($p2);
$signIn($sb, $p2, 'lastAdmin', ['sub' => 'boss', 'roles' => ['admin']]);
[$status, $headers] = $signIn($sb, $p2, 'lastAdmin2', ['sub' => 'boss', 'roles' => ['editor']]);
check($location($headers) === '/editor/login.html#external=last-admin' && $dbB->query("SELECT role FROM users WHERE role = 'admin'")->fetchColumn() === 'admin', 'the last admin is not made editor: refused (last-admin)');

// ------------------------------------------------- part 7: confirming who one is at the provider (§7)

[$status, $headers] = $signIn($sa, $p, 'writer1', ['sub' => 'person-1']);
$token = $jar['writer1']['__Host-wge-session'];
check(!$accounts->identityConfirmed($token), 'a session not confirmed yet');
[$status, , $body] = $req($sa, 'POST', '/api/account/reauth/external', ['next' => 'account.html#mail'], 'writer1');
parse_str((string) parse_url((string) $body['url'], PHP_URL_QUERY), $rq);
check($status === 200 && ($rq['max_age'] ?? '') === (string) ExternalLogin::REAUTH_MAX_AGE && ($rq['prompt'] ?? '') === 'login', 'confirming who one is sends prompt=login, and a max_age (never 0) so that auth_time comes');
$clock += 5_000;
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $p->authorize($body['url'], ['auth_time' => $seconds()]), null, 'writer1');
check($location($headers) === '/editor/account.html#reauth=done' && $accounts->identityConfirmed($token), 'signed in again just now: back to the page, the session confirmed for 10 minutes');
check(!isset($jar['writer1']['__Host-wge-session']) || $jar['writer1']['__Host-wge-session'] === $token, 'and its session is the same one (no new one)');
[, , $body] = $req($sa, 'POST', '/api/account/reauth/external', ['next' => 'security.html'], 'writer1');
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $p->authorize($body['url'], ['auth_time' => $seconds() - 600]), null, 'writer1');
check($location($headers) === '/editor/security.html#reauth=stale', 'an auth_time before it was begun (not signed in again): stale');
[, , $body] = $req($sa, 'POST', '/api/account/reauth/external', ['next' => 'security.html'], 'writer1');
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $p->authorize($body['url'], ['auth_time' => $seconds() - 59]), null, 'writer1');
check($location($headers) === '/editor/security.html#reauth=stale', 'a sign-in at the provider 59 seconds before it was begun is not one made for it (the review\'s low 5)');
[, , $body] = $req($sa, 'POST', '/api/account/reauth/external', ['next' => 'security.html'], 'writer1');
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $p->authorize($body['url'], ['auth_time' => $seconds() - 3]), null, 'writer1');
check($location($headers) === '/editor/security.html#reauth=done', 'clocks a few seconds apart are taken');
// The password a second after it was begun, the second step 90 seconds later: auth_time is the older
// (as the owner's provider makes it), and it is still one made for it.
[, , $body] = $req($sa, 'POST', '/api/account/reauth/external', ['next' => 'security.html'], 'writer1');
$begunAt = $seconds();
$clock += 100_000;
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $p->authorize($body['url'], ['auth_time' => $begunAt + 1]), null, 'writer1');
check($location($headers) === '/editor/security.html#reauth=done', 'a password and a slow second step (auth_time 99 seconds before it came back) confirm who one is');
[, , $body] = $req($sa, 'POST', '/api/account/reauth/external', [], 'writer1');
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $p->authorize($body['url'], ['sub' => 'person-2', 'auth_time' => $seconds()]), null, 'writer1');
check($location($headers) === '/editor/home.html#reauth=other-person', 'confirmed as someone else: other-person');
[$status, , $body] = $req($sa, 'POST', '/api/account/reauth/external', [], 'chief');
check($status === 409 && $body['reason'] === 'not-external', 'this site\'s own account confirms with its password, not at the provider');
[$status] = $req($sa, 'POST', '/api/account/reauth/external', [], 'nobody');
check($status === 401, 'and no one signed in cannot begin it');
[, , $body] = $req($sa, 'POST', '/api/account/reauth/external', [], 'writer1');
$req($sa, 'POST', '/api/logout', [], 'writer1');
$jar['writer1']['__Host-wge-external'] = $jar['writer1']['__Host-wge-external'] ?? '';
[$status, $headers] = $req($sa, 'GET', '/api/login/external/callback?' . $p->authorize($body['url'], ['auth_time' => $seconds()]), null, 'writer1');
check($location($headers) === '/editor/home.html#reauth=session', 'the session gone meanwhile: nothing confirmed (session)');

// ------------------------------------------------- part 8: the limits (§4, §6.3)

$p3 = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[$sc, $accountsC, $dbC] = $serve($p3, perSource: ExternalLogin::BEGINS_PER_SOURCE);
$statuses = [];
for ($i = 0; $i < ExternalLogin::BEGINS_PER_SOURCE + 1; $i++) {
    $statuses[] = $req($sc, 'POST', '/api/login/external/begin', [], 'many')[0];
}
check(count(array_filter($statuses, static fn (int $s): bool => $s === 200)) === ExternalLogin::BEGINS_PER_SOURCE && end($statuses) === 429, '20 sign-ins begun from one source in 10 minutes, then 429');
check(count(array_filter($p3->asked, static fn (string $a): bool => str_ends_with($a, 'openid-configuration'))) === 1, 'the discovery document asked once, then kept');
$clock += ExternalLogin::FLOW_MS + 1;
check($req($sc, 'POST', '/api/login/external/begin', [], 'many')[0] === 200, 'once the window is past, one begins again');
// Password failures past every limit do not stop another provider's sign-in (nothing guessed there).
for ($i = 0; $i < 101; $i++) {
    $accountsC->signIn('someone', 'wrong-password-' . $i);
}
check($accountsC->signIn('someone', 'x')['reason'] === 'throttled', 'the source is past its limit for passwords');
[$status, $headers] = $signIn($sc, $p3, 'fine', ['sub' => 'person-3']);
check($location($headers) === '/editor/home.html', 'another provider\'s sign-in goes through all the same');

// A sign-in taken (its own way back, with a code made up) still counts (the review's medium 1): the
// token endpoint is asked no more than the limit lets sign-ins begin.
$pT = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[$sT, , $dbT] = $serve($pT, perSource: ExternalLogin::BEGINS_PER_SOURCE);
$begun = 0;
for ($i = 0; $i < ExternalLogin::BEGINS_PER_SOURCE + 5; $i++) {
    [$status, , $body] = $req($sT, 'POST', '/api/login/external/begin', [], 'loop');
    if ($status !== 200) {
        break;
    }
    $begun++;
    parse_str((string) parse_url((string) $body['url'], PHP_URL_QUERY), $ql);
    $req($sT, 'GET', '/api/login/external/callback?code=junk&state=' . $ql['state'], null, 'loop');
}
$posts = count(array_filter($pT->asked, static fn (string $a): bool => str_starts_with($a, 'POST ')));
check($begun === ExternalLogin::BEGINS_PER_SOURCE && $posts === ExternalLogin::BEGINS_PER_SOURCE && $status === 429, "sign-ins begun and taken at once still count: {$begun} begun, {$posts} asked of the token endpoint, then 429");
// Many sources filling what was a limit of all together (the review's medium 2): someone new still begins.
$pM = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[, , , , $extM] = $serve($pM, perSource: ExternalLogin::BEGINS_PER_SOURCE);
for ($s = 1; $s <= 30; $s++) {
    for ($i = 0; $i < ExternalLogin::BEGINS_PER_SOURCE; $i++) {
        $extM->begin('login', 'https://cms.example.com', '', 'home.html', "203.0.113.{$s}");
    }
}
check($extM->begin('login', 'https://cms.example.com', '', 'home.html', '198.51.100.99')['ok'] === true, '30 sources at their limit do not stop someone else beginning');
// Begun by a link (external-login.md §8.1, "link": true): a count of its own, so that another site
// opening the link again and again does not use up the button's (the link's review, medium 1).
$pL = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[$sL] = $serve($pL, perSource: ExternalLogin::BEGINS_PER_SOURCE);
$linkStatuses = [];
for ($i = 0; $i < ExternalLogin::LINK_BEGINS_PER_SOURCE + 2; $i++) {
    [$status, , $body] = $req($sL, 'POST', '/api/login/external/begin', ['next' => 'home.html', 'link' => true], 'link');
    $linkStatuses[] = $status === 200 ? 200 : $status . ':' . ($body['reason'] ?? '');
}
check(ExternalLogin::LINK_BEGINS_PER_SOURCE === 20, 'twenty links in 10 minutes from one source (people behind one address arrive by the link too; the re-review\'s low 1, widened 2026-12-17 with the browser\'s gap of ten seconds)');
check($linkStatuses === array_merge(array_fill(0, ExternalLogin::LINK_BEGINS_PER_SOURCE, 200), ['429:link-limit', '429:link-limit']), 'begun by a link: ' . ExternalLogin::LINK_BEGINS_PER_SOURCE . ' in 10 minutes, then 429 link-limit (' . json_encode($linkStatuses) . ')');
$pressed = 0;
for ($i = 0; $i < ExternalLogin::BEGINS_PER_SOURCE; $i++) {
    $pressed += $req($sL, 'POST', '/api/login/external/begin', ['next' => 'home.html'], 'link')[0] === 200 ? 1 : 0;
}
check($pressed === ExternalLogin::BEGINS_PER_SOURCE, "and the button's own {$pressed} of " . ExternalLogin::BEGINS_PER_SOURCE . ' are all there still');
[$status] = $req($sL, 'POST', '/api/login/external/begin', ['next' => 'home.html', 'link' => 'yes'], 'link2');
check($status === 400, 'link is true or nothing');
$sL = null;

// A provider down with no document kept: asked again no sooner than a minute (the review's low 1), each try counted.
$pD = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
$pD->down = true;
[$sD] = $serve($pD, perSource: ExternalLogin::BEGINS_PER_SOURCE);
$downStatuses = [];
for ($i = 0; $i < 5; $i++) {
    $downStatuses[] = $req($sD, 'POST', '/api/login/external/begin', [], 'd')[0];
}
check($downStatuses === [502, 502, 502, 502, 502] && count($pD->asked) === 1, 'the provider down: 502, its document asked once in the minute (' . count($pD->asked) . ')');
$clock += 61_000;
$pD->down = false;
check($req($sD, 'POST', '/api/login/external/begin', [], 'd')[0] === 200, 'a minute later it is asked again, and begins');
for ($i = 0; $i < ExternalLogin::BEGINS_PER_SOURCE; $i++) {
    $last = $req($sD, 'POST', '/api/login/external/begin', [], 'd')[0];
}
check($last === 429, 'the tries refused while it was down counted too');
$sT = $dbT = $sD = $extM = null;

// The provider down, or its discovery document not its own.
$p3->down = true;
[$status, , $body] = $req($sc, 'POST', '/api/login/external/begin', [], 'down');
check($status === 200, 'its kept discovery document still begins a sign-in');
$clock += 3_600_001;
[$status, , $body] = $req($sc, 'POST', '/api/login/external/begin', [], 'down');
check($status === 502 && $body['reason'] === 'provider', 'down once its document is old: 502 provider');
$p3->down = false;
$clock += 61_000;
$p3->discovery['issuer'] = 'https://id.example.org/';
[$status, , $body] = $req($sc, 'POST', '/api/login/external/begin', [], 'down');
check($status === 502, 'a discovery document naming another issuer (even a "/" more) is refused');
$clock += 61_000;
$p3->discovery['issuer'] = 'https://id.example.org';
$p3->discovery['token_endpoint'] = 'http://id.example.org/token';
check($req($sc, 'POST', '/api/login/external/begin', [], 'down')[0] === 502, 'an http token endpoint is refused');
$clock += 61_000;
$p3->discovery['token_endpoint'] = 'https://id.example.org/token';
$p3->discovery['code_challenge_methods_supported'] = ['plain'];
check($req($sc, 'POST', '/api/login/external/begin', [], 'down')[0] === 502, 'a provider without PKCE S256 is refused');
$clock += 61_000;
$p3->discovery['code_challenge_methods_supported'] = ['S256'];
check($req($sc, 'POST', '/api/login/external/begin', [], 'down')[0] === 200, 'put right, it begins');

// Keys turned over: a new kid fetches the keys again, once a minute at most.
$p3->addKey('k2', 'ES256');
$asked = count(array_filter($p3->asked, static fn (string $a): bool => str_ends_with($a, '/jwks')));
[$status, $headers] = $signIn($sc, $p3, 'rotated', ['sub' => 'person-3'], [], 'k2');
check($location($headers) === '/editor/home.html' && count(array_filter($p3->asked, static fn (string $a): bool => str_ends_with($a, '/jwks'))) === $asked + 1, 'a new key\'s kid: the keys fetched again, and the token taken');
$asked = count(array_filter($p3->asked, static fn (string $a): bool => str_ends_with($a, '/jwks')));
$signIn($sc, $p3, 'unknown', ['sub' => 'person-3'], ['kid' => 'k9']);
$signIn($sc, $p3, 'unknown', ['sub' => 'person-3'], ['kid' => 'k8']);
check(count(array_filter($p3->asked, static fn (string $a): bool => str_ends_with($a, '/jwks'))) <= $asked + 1, 'kids not known do not fetch the keys again and again');
$p3->override[$p3->discovery['token_endpoint']] = ['status' => 400, 'body' => '{"error":"invalid_grant"}'];
[$status, $headers] = $signIn($sc, $p3, 'tokenRefused', ['sub' => 'person-3']);
check($location($headers) === '/editor/login.html#external=provider', 'the token endpoint refusing: provider');
$p3->override = [];

// RS256 where the settings say so; ES256 then refused.
$p4 = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
$p4->addKey('r1', 'RS256');
[$sd] = $serve($p4, ['idTokenAlg' => 'RS256']);
[$status, $headers] = $signIn($sd, $p4, 'rs', [], [], 'r1');
check($location($headers) === '/editor/home.html', 'RS256 where it is set');
[$status, $headers] = $signIn($sd, $p4, 'rs2', [], [], 'k1');
check($location($headers) === '/editor/login.html#external=token', 'and ES256 is then refused');

// ES384, and ML-DSA-87, where the settings say so: the provider's keys of every kind, each token of
// another way refused, a header saying the way set but signed another way too.
$px = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
foreach (['r1' => 'RS256', 'e1' => 'ES384', 'm1' => 'ML-DSA-87', 'm2' => 'ML-DSA-65'] as $kid => $alg) {
    $px->addKey($kid, $alg);
}
foreach (['ES384' => 'e1', 'ML-DSA-87' => 'm1'] as $alg => $own) {
    [$sx, , $dbX] = $serve($px, ['idTokenAlg' => $alg]);
    $sessionsX = static fn (): int => (int) $dbX->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
    [$status, $headers] = $signIn($sx, $px, "x{$own}", ['name' => str_repeat('長', 40), 'more' => str_repeat('x', 2000)], [], $own);
    check($location($headers) === '/editor/home.html' && $sessionsX() === 1, "{$alg} where it is set, its keys beside the others, its token with a long name and 2000 bytes more: " . $location($headers));
    [$status, $headers] = $signIn($sx, $px, "n{$own}", [], ['kid' => null], $own);
    check($location($headers) === '/editor/home.html' && $sessionsX() === 2, "{$alg}: without a kid, the one key that fits");
    foreach (['k1', 'r1', 'e1', 'm1', 'm2'] as $kid) {
        foreach ($kid === $own ? [] : [[], ['alg' => $alg], ['alg' => $alg, 'kid' => $own], ['alg' => $alg, 'kid' => null]] as $n => $header) {
            [$status, $headers] = $signIn($sx, $px, "o{$own}{$kid}{$n}", [], $header, $kid);
            check($location($headers) === '/editor/login.html#external=token' && $sessionsX() === 2, "{$alg} set: a token by {$kid}, " . json_encode($header) . ', signs no one in');
        }
    }
    [$status, $headers] = $signIn($sx, $px, "c{$own}", [], [], null, static function (FakeProvider $p, array $h, array $c) use ($own, $alg): string {
        [$a, , $s] = explode('.', $p->sign(['alg' => $alg, 'kid' => $own], $c, $own));
        return $a . '.' . ExternalLogin::b64(json_encode(['roles' => ['admin'], 'sub' => 'person-9'] + $c)) . '.' . $s;
    });
    check($location($headers) === '/editor/login.html#external=token' && $sessionsX() === 2, "{$alg}: claims changed after signing sign no one in");
}

// Settings without amr nor max_age (the second step optional): taken as they say.
$p5 = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[$se, , $dbE] = $serve($p5, ['requireAmr' => [], 'maxAge' => null, 'roleClaim' => 'hd', 'roles' => ['example.org' => 'writer']], false);
[, , $begunE] = $req($se, 'POST', '/api/login/external/begin', [], 'g');
parse_str((string) parse_url($begunE['url'], PHP_URL_QUERY), $qe);
[$status, $headers] = $req($se, 'GET', '/api/login/external/callback?' . $p5->authorize($begunE['url'], ['amr' => null, 'auth_time' => null, 'roles' => null, 'hd' => 'example.org']), null, 'g');
check(!isset($qe['max_age']) && $location($headers) === '/editor/home.html', 'no max_age sent, no amr nor auth_time asked for, a role from another claim (as Google could be set up)');

// ------------------------------------------------- part 9: in a folder (§3)

$p6 = new FakeProvider('https://id.example.org', 'wge', 's3cret:with&odd=chars', $seconds);
[$sf] = $serve($p6, [], true, '/cms', ['https://example.com']);
[$status, $headers, $body] = $req($sf, 'POST', '/cms/api/login/external/begin', ['next' => 'account.html#passkeys'], 'f', [], 'example.com');
parse_str((string) parse_url((string) $body['url'], PHP_URL_QUERY), $qf);
$set = (string) ((array) ($headers['Set-Cookie'] ?? []))[0];
check(($qf['redirect_uri'] ?? '') === 'https://example.com/cms/api/login/external/callback' && str_starts_with($set, '__Host-wge-external=') && str_contains($set, 'Path=/;'), 'in a folder: the callback under it; the binding\'s cookie __Host- all the same (no sibling subdomain plants one, the review\'s low 2)');
[$status, $headers] = $req($sf, 'GET', '/cms/api/login/external/callback?' . $p6->authorize((string) $body['url']), null, 'f', [], 'example.com');
check($location($headers) === '/cms/editor/account.html#passkeys' && isset($jar['f']['__Secure-wge-session']), 'and back to the folder\'s editor, signed in');
[$status, , $body] = $req($sf, 'POST', '/cms/api/login/external/begin', ['next' => 'https://evil.example/'], 'f2', [], 'example.com');
[$status, $headers] = $req($sf, 'GET', '/cms/api/login/external/callback?' . $p6->authorize((string) $body['url'], ['sub' => 'p-f2']), null, 'f2', [], 'example.com');
check($location($headers) === '/cms/editor/home.html', 'a page of another site asked for comes back to the home (no open redirect)');

// Without externalLogin, its ways answer nothing.
$db0 = TestDb::open('sqlite::memory:');
$acc0 = new Accounts($db0, $now, hashOptions: $cheap);
$sa0 = new Standalone($acc0, new Api($db0, $tmp . '/site', $format, $renderer, $now, hosts: ['cms.example.com']), $db0, $packages, $tmp . '/site', ['https://cms.example.com'], null, $now, copySamples: false);
[$status, , $body] = $req($sa0, 'POST', '/api/login/external/begin', [], 'z');
[$status2] = $req($sa0, 'GET', '/api/login/external/callback?state=a&code=b', null, 'z');
[, , $ping0] = $req($sa0, 'GET', '/api/ping');
check($status === 404 && $status2 === 404 && !isset($ping0['external']), 'a server with no provider: its ways are 404, and ping names none');

// ------------------------------------------------- part 10: the tables' places (backups, the site's source, MySQL's catalog)

check(isset(Schema::TABLES['external_accounts']) && isset(Schema::TABLES['external_flows']) && isset(Schema::TABLES['external_begins']), 'the tables are in MySQL\'s catalog');
// What begin() takes away each time is found by an index, however many sources wrote rows (the re-review's low 1).
// (SQLite's query plan; on MySQL the catalog's indexes are checked above.)
check(in_array('CREATE INDEX IF NOT EXISTS external_flows_created ON external_flows (created_at)', Schema::TABLES['external_flows'], true) && in_array('CREATE INDEX IF NOT EXISTS external_begins_at ON external_begins (at)', Schema::TABLES['external_begins'], true), 'the catalog has the indexes too');
if (TestDb::sqliteOnly('the query plan of what begin() takes away')) {
    $dbI = TestDb::open('sqlite::memory:');
    new ExternalLogin($dbI, ExternalLogin::settings($good, true)['config'], 'x', $tmp . '/cache-index.json', $p->http(), $now);
    foreach (['SELECT * FROM external_flows WHERE created_at <= 1', 'SELECT * FROM external_begins WHERE at <= 1'] as $sql) {
        $plan = implode(' ', array_column($dbI->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC), 'detail'));
        check(str_contains($plan, 'USING INDEX') || str_contains($plan, 'USING COVERING INDEX'), "old rows found by an index: {$sql} ({$plan})");
    }
    $dbI = null;
}
check(in_array('external_accounts', Backups::KEPT, true) && in_array('external_accounts', Backups::WITHHELD, true) && !in_array('external_accounts', Backups::NOT_COPIED, true), 'a restore keeps the accounts as they are; a backup taken out does not hold them (people)');
check(in_array('external_flows', Backups::KEPT, true) && in_array('external_flows', Backups::NOT_COPIED, true) && in_array('external_flows', Backups::EXPORT_SKIPPED, true) && in_array('external_begins', Backups::KEPT, true) && in_array('external_begins', Backups::NOT_COPIED, true) && in_array('external_begins', Backups::EXPORT_SKIPPED, true), 'the sign-ins in flight and their count are neither copied nor put back');
check((SiteSource::TABLES['external_accounts'] ?? null) === 'left' && (SiteSource::TABLES['external_flows'] ?? null) === 'left','the site\'s source leaves them');

$sa = $sb = $sc = $sd = $se = $sf = $sa0 = null;
$db = $dbB = $dbC = $dbE = $db0 = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (external login): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
