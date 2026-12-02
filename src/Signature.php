<?php

declare(strict_types=1);

namespace Faveo\LicenseClient;

/**
 * Billing's Ed25519 signature check, shared by the licence record, update lists, archives and
 * offline update files.
 *
 * @internal
 */
final class Signature
{
    /**
     * Signed by $publicKey, or by one of $previousKeys still accepted while billing changes its key.
     * A message naming its key ($kid) is checked against that key only; a kid matching none fails.
     *
     * @param  list<string>  $previousKeys  base64
     */
    public static function valid(string $message, string $signatureB64, ?string $publicKey, array $previousKeys = [], ?string $kid = null): bool
    {
        $sig = base64_decode($signatureB64, true);

        if (! is_string($sig) || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        foreach ([$publicKey, ...$previousKeys] as $keyB64) {
            $key = base64_decode((string) $keyB64, true);

            if (is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                && ($kid === null || hash_equals(self::keyId((string) $keyB64), $kid))
                && sodium_crypto_sign_verify_detached($sig, $message, $key)) {
                return true;
            }
        }

        return false;
    }

    /** Billing's key id: the first 16 hex characters of sha256(base64 public key). */
    public static function keyId(string $keyB64): string
    {
        return substr(hash('sha256', $keyB64), 0, 16);
    }
}
