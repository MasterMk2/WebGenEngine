<?php
// Checking an ML-DSA signature (FIPS 204), which no quantum computer is known to forge: the release
// keys' (Updates.php, ML-DSA-87), a provider's ID tokens (ExternalLogin.php, ML-DSA-87) and passkeys
// (Passkeys.php, ML-DSA-87, -65 and -44). PHP has no way of its own to check one before the OpenSSL
// extension of some later version, so the files of pqcrypto_compat that check a signature come with
// WebGenEngine as they are, with their licence (packages/pqcrypto-compat; docs/design/post-quantum.md
// §3), and are read only when a signature is checked. Signing is not here: only the tools that make a
// release sign (tools/mldsa-key.php).

declare(strict_types=1);

namespace WebGenEngine\Server;

use ParagonIE\PQCrypto\MLDSA44;
use ParagonIE\PQCrypto\MLDSA65;
use ParagonIE\PQCrypto\MLDSA87;

final class MlDsa
{
    /** A public key's bytes and a signature's, by the parameter set (FIPS 204 table 2; RFC 9964 table 1). */
    public const KEY_BYTES = [44 => 1312, 65 => 1952, 87 => 2592];
    public const SIGNATURE_BYTES = [44 => 2420, 65 => 3309, 87 => 4627];

    /** The files of pqcrypto_compat a check needs, in the order they need each other. */
    private const FILES = ['Exception/PQCryptoCompatException.php', 'Exception/MLDSAInternalException.php', 'SignatureInterface.php', 'VerificationKeyInterface.php',
        'Util.php', 'Internal/Object256.php', 'Internal/Keccak.php', 'Internal/MLDSA/Params.php', 'Internal/MLDSA/Field.php', 'Internal/MLDSA/Ring.php',
        'Internal/MLDSA/Ntt.php', 'Internal/MLDSA/Operations.php', 'Internal/MLDSA/InternalSignature.php', 'Internal/MLDSA/InternalVerificationKey.php'];

    /**
     * Whether $signature is the signature of $message by the key pair whose public key is $key, both
     * the bytes FIPS 204 encodes them as, of the parameter set $set (44, 65 or 87), with an empty
     * context (as RFC 9964 §5 and WebAuthn have it). The set is the caller's to say, never the
     * signature's. A key or signature of another length, or one that does not decode, is not good.
     */
    public static function verify(int $set, string $key, string $message, string $signature): bool
    {
        if (!isset(self::KEY_BYTES[$set]) || strlen($key) !== self::KEY_BYTES[$set] || strlen($signature) !== self::SIGNATURE_BYTES[$set]) {
            return false;
        }
        try {
            self::load($set);
            return match ($set) {
                44 => MLDSA44\VerificationKey::fromBytes($key)->verify(MLDSA44\Signature::fromBytes($signature), $message),
                65 => MLDSA65\VerificationKey::fromBytes($key)->verify(MLDSA65\Signature::fromBytes($signature), $message),
                87 => MLDSA87\VerificationKey::fromBytes($key)->verify(MLDSA87\Signature::fromBytes($signature), $message),
            };
        } catch (\Throwable) {
            // MLDSAInternalException: hints out of order or past their number, z too large, …
            return false;
        }
    }

    /** pqcrypto_compat's files for a check with the set $set, only those it needs. */
    public static function load(int $set): void
    {
        $from = dirname(__DIR__) . '/pqcrypto-compat/src/';
        foreach ([...self::FILES, "MLDSA{$set}/VerificationKey.php", "MLDSA{$set}/Signature.php"] as $file) {
            require_once $from . $file;
        }
    }
}
