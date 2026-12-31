<?php
// An ML-DSA key that signs (FIPS 204), for the tools that make a release (tools/build-update.php) and
// for the tests; never put in a kit. The rest of pqcrypto_compat that signing needs is beside this file
// (tools/pqcrypto-compat), as it is, over the files that come with WebGenEngine (packages/
// pqcrypto-compat; docs/design/post-quantum.md §3). A private key is its 32-byte seed (as RFC 9964 §4
// and OpenSSL's "seed-only" form have it), and a signature has an empty context.

declare(strict_types=1);

namespace WebGenEngine\Tools;

use ParagonIE\PQCrypto\Internal\MLDSA\InternalSigningKey;
use ParagonIE\PQCrypto\Internal\MLDSA\Operations;
use ParagonIE\PQCrypto\Internal\MLDSA\Params;
use WebGenEngine\Server\MlDsa;

require_once __DIR__ . '/../packages/server/MlDsa.php';

final class MlDsaKey
{
    private function __construct(private readonly InternalSigningKey $key)
    {
    }

    /** The key of the set $set (44, 65 or 87) whose seed is $seed; a new one without it. */
    public static function of(int $set, #[\SensitiveParameter] ?string $seed = null): self
    {
        MlDsa::load($set);
        require_once __DIR__ . '/pqcrypto-compat/src/Traits/SensitiveDebugInfoTrait.php';
        require_once __DIR__ . '/pqcrypto-compat/src/Internal/MLDSA/InternalSigningKey.php';
        $params = match ($set) {
            44 => Params::MLDSA44,
            65 => Params::MLDSA65,
            87 => Params::MLDSA87,
        };
        return new self(InternalSigningKey::keyGenInternal($params, $seed ?? random_bytes(32)));
    }

    public function seed(): string
    {
        return $this->key->bytes();
    }

    public function publicKey(): string
    {
        return $this->key->vk->bytes();
    }

    /** The signature of $message (FIPS 204's hedged way: with 32 random bytes of its own, $random here for a test's). */
    public function sign(string $message, ?string $random = null): string
    {
        return $this->key->signInternal(Operations::prepareMessage($message, ''), $random ?? random_bytes(32))->bytes();
    }
}
