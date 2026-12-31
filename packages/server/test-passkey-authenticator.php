<?php
// A software authenticator for the tests of passkeys (test-passkeys.php, test-apache.php;
// docs/design/passkey.md): it makes its own key (P-256, P-384 or RSA with openssl; ML-DSA's with
// tools/mldsa-key.php) and answers as browsers do, in the shapes the editor sends (base64url), so the server's checks are tried with keys made
// here. Each answer can be spoiled in one way ($o), to see that check refuse it. Not a test itself.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class TestAuthenticator
{
    public const UP = 0x01;
    public const UV = 0x04;
    public const BE = 0x08;
    public const BS = 0x10;
    public const AT = 0x40;
    public const ED = 0x80;

    /** ML-DSA's sets by their numbers in COSE (RFC 9964). */
    private const ML_DSA = [-48 => 44, -49 => 65, -50 => 87];

    public \OpenSSLAsymmetricKey|\WebGenEngine\Tools\MlDsaKey $key;
    public string $credential;
    public int $count = 0;

    public function __construct(public readonly int $alg = -7, ?string $credential = null, int $bits = 2048)
    {
        if (isset(self::ML_DSA[$alg])) {
            require_once dirname(__DIR__, 2) . '/tools/mldsa-key.php';
        }
        $key = match ($alg) {
            -7 => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']),
            -35 => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']),
            -257 => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]),
            -48, -49, -50 => \WebGenEngine\Tools\MlDsaKey::of(self::ML_DSA[$alg]),
        };
        if ($key === false) {
            throw new \RuntimeException('openssl made no key');
        }
        $this->key = $key;
        $this->credential = $credential ?? random_bytes(32);
    }

    /** The public key as COSE (a CBOR map, as Cbor::item reads one). */
    public function cose(): array
    {
        if (!$this->key instanceof \OpenSSLAsymmetricKey) {
            return [1 => 7, 3 => $this->alg, -1 => new CborBytes($this->key->publicKey())];
        }
        $d = openssl_pkey_get_details($this->key);
        if ($this->alg === -7 || $this->alg === -35) {
            [$curve, $bytes] = $this->alg === -7 ? [1, 32] : [2, 48];
            return [1 => 2, 3 => $this->alg, -1 => $curve, -2 => new CborBytes(str_pad($d['ec']['x'], $bytes, "\0", STR_PAD_LEFT)), -3 => new CborBytes(str_pad($d['ec']['y'], $bytes, "\0", STR_PAD_LEFT))];
        }
        return [1 => 3, 3 => -257, -1 => new CborBytes($d['rsa']['n']), -2 => new CborBytes($d['rsa']['e'])];
    }

    /**
     * What the editor sends to finish a registration (without its name). $o spoils one thing:
     * type, origin, crossOrigin, challenge (as written), rpId (whose hash), flags, count, fmt, attStmt,
     * cose (a map), credentialInData, extensions (a map, with ED), tail (bytes after authData's end),
     * extra (another key in the attestation object), clientData (the JSON as it is).
     */
    public function register(string $rpId, string $origin, string $challenge, array $o = []): array
    {
        $clientData = $o['clientData'] ?? self::clientData($o['type'] ?? 'webauthn.create', $challenge, $o['origin'] ?? $origin, $o['crossOrigin'] ?? false);
        $flags = $o['flags'] ?? (self::UP | self::UV | self::AT);
        if (isset($o['extensions'])) {
            $flags |= self::ED;
        }
        $credential = $o['credentialInData'] ?? $this->credential;
        $this->count = $o['count'] ?? $this->count;
        $authData = hash('sha256', $o['rpId'] ?? $rpId, true) . chr($flags) . pack('N', $this->count)
            . str_repeat("\0", 16) . pack('n', strlen($credential)) . $credential . self::cbor($o['cose'] ?? $this->cose())
            . (isset($o['extensions']) ? self::cbor($o['extensions']) : '') . ($o['tail'] ?? '');
        $object = ['fmt' => $o['fmt'] ?? 'none', 'attStmt' => $o['attStmt'] ?? [], 'authData' => new CborBytes($authData)] + ($o['extra'] ?? []);
        return [
            'id' => Passkeys::b64($this->credential),
            'clientDataJSON' => Passkeys::b64($clientData),
            'attestationObject' => Passkeys::b64(self::cbor($object)),
            'transports' => ['internal'],
        ];
    }

    /**
     * What the editor sends to sign in; the count goes up by one unless $o says. $o spoils one
     * thing: type, origin, crossOrigin, rpId, flags, count, handle (the user handle, base64url),
     * key (another key signs), hash (openssl's, for one of its keys), tail, signature (as sent), clientData.
     */
    public function signIn(string $rpId, string $origin, string $challenge, string $handle, array $o = []): array
    {
        $clientData = $o['clientData'] ?? self::clientData($o['type'] ?? 'webauthn.get', $challenge, $o['origin'] ?? $origin, $o['crossOrigin'] ?? false);
        $this->count = $o['count'] ?? $this->count + 1;
        $authData = hash('sha256', $o['rpId'] ?? $rpId, true) . chr($o['flags'] ?? (self::UP | self::UV)) . pack('N', $this->count) . ($o['tail'] ?? '');
        $key = $o['key'] ?? $this->key;
        $signed = $authData . hash('sha256', $clientData, true);
        if ($key instanceof \OpenSSLAsymmetricKey) {
            openssl_sign($signed, $signature, $key, $o['hash'] ?? ($this->alg === -35 ? OPENSSL_ALGO_SHA384 : OPENSSL_ALGO_SHA256));
        } else {
            $signature = $key->sign($signed);
        }
        return [
            'id' => Passkeys::b64($this->credential),
            'clientDataJSON' => Passkeys::b64($clientData),
            'authenticatorData' => Passkeys::b64($authData),
            'signature' => $o['signature'] ?? Passkeys::b64($signature),
            'userHandle' => $o['handle'] ?? $handle,
        ];
    }

    public static function clientData(string $type, string $challenge, string $origin, mixed $crossOrigin = false): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => $crossOrigin], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** CBOR as authenticators write it: integers, CborBytes, text, CborList, maps (PHP arrays), bools and null. */
    public static function cbor(mixed $v): string
    {
        return match (true) {
            is_int($v) => $v >= 0 ? self::head(0, $v) : self::head(1, -1 - $v),
            $v instanceof CborBytes => self::head(2, strlen($v->value)) . $v->value,
            is_string($v) => self::head(3, strlen($v)) . $v,
            $v instanceof CborList => self::head(4, count($v->items)) . implode('', array_map(self::cbor(...), $v->items)),
            is_array($v) => self::head(5, count($v)) . implode('', array_map(static fn ($k, $x): string => self::cbor($k) . self::cbor($x), array_keys($v), $v)),
            $v === false => "\xf4",
            $v === true => "\xf5",
            $v === null => "\xf6",
            default => throw new \InvalidArgumentException('not written here'),
        };
    }

    public static function head(int $major, int $n): string
    {
        $m = $major << 5;
        return match (true) {
            $n < 24 => chr($m | $n),
            $n < 0x100 => chr($m | 24) . chr($n),
            $n < 0x10000 => chr($m | 25) . pack('n', $n),
            $n < 0x100000000 => chr($m | 26) . pack('N', $n),
            default => chr($m | 27) . pack('J', $n),
        };
    }
}
