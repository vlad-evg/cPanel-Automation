<?php

declare(strict_types=1);

namespace SslPlugin\Update;

/**
 * Checks an Ed25519 signature over a release file (CP-38), the base of the signed self-update (CP-21).
 *
 * cPanel's own PHP has no sodium extension, so the check goes through OpenSSL, which signs and verifies Ed25519
 * from PHP 8.4 on (cPanel 138 ships 8.4; tested 2026-12-09). A PHP without that but with sodium (DirectAdmin's
 * PHP 8.3 has it built in) checks through sodium instead. With neither the check is not available and the caller
 * must refuse the update: a release is never installed unchecked.
 *
 * Public keys and signatures travel as base64 of their raw bytes (32 and 64), the form the release tools print.
 * Several keys may be trusted at once, so a key can be replaced without breaking installed copies.
 */
final class Signature
{
    /** DER prefix of an Ed25519 SubjectPublicKeyInfo; the 32 key bytes follow */
    private const SPKI_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    public static function available(): bool
    {
        return self::openssl() || self::sodium();
    }

    private static function openssl(): bool
    {
        return PHP_VERSION_ID >= 80400 && defined('OPENSSL_KEYTYPE_ED25519') && function_exists('openssl_verify');
    }

    private static function sodium(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached');
    }

    /**
     * True when one of the trusted keys signed exactly this message.
     *
     * @param string[] $trustedKeys base64 raw public keys
     * @throws SignatureUnavailableException when this PHP cannot check Ed25519
     */
    public static function verify(string $message, string $signature, array $trustedKeys): bool
    {
        if (!self::available()) {
            throw new SignatureUnavailableException('Updates need PHP 8.4 or newer with OpenSSL, or PHP with sodium, to check the signature (this server runs PHP ' . PHP_VERSION . ' without either).');
        }
        $raw = base64_decode(trim($signature), true);
        if ($raw === false || strlen($raw) !== 64) {
            return false;
        }
        $openssl = self::openssl();
        foreach ($trustedKeys as $key) {
            $pem = self::pem((string)$key);
            if ($pem === null) {
                continue;
            }
            if ($openssl ? @openssl_verify($message, $raw, $pem, 0) === 1 : self::sodiumVerify($message, $raw, (string)base64_decode(trim((string)$key), true))) {
                return true;
            }
        }
        while (openssl_error_string() !== false) {
            // clear OpenSSL's error queue so a refused check leaves nothing behind for later calls
        }

        return false;
    }

    private static function sodiumVerify(string $message, string $signature, string $publicKey): bool
    {
        try {
            return sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
        } catch (\SodiumException $e) {
            return false;
        }
    }

    /** The PEM form of a base64 raw Ed25519 public key, null when it is not one */
    public static function pem(string $key): ?string
    {
        $raw = base64_decode(trim($key), true);
        if ($raw === false || strlen($raw) !== 32) {
            return null;
        }

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(self::SPKI_PREFIX . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** The base64 raw form of an Ed25519 public key in PEM (what the release tools print), null when it is not one */
    public static function rawKey(string $pem): ?string
    {
        $der = base64_decode((string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);
        if ($der === false || strlen($der) !== 44 || !str_starts_with($der, self::SPKI_PREFIX)) {
            return null;
        }

        return base64_encode(substr($der, 12));
    }
}
