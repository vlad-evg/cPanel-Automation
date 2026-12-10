<?php

declare(strict_types=1);

use SslPlugin\Update\Signature;
use SslPlugin\Update\TrustedKeys;

// CP-38: Ed25519 signatures of release files, checked through OpenSSL (cPanel's PHP has no sodium)
$keyPair = static function (): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
    $pem = openssl_pkey_get_details($key)['key'];

    return [$key, (string)Signature::rawKey($pem)];
};
$sign = static function ($key, string $message): string {
    openssl_sign($message, $sig, $key, 0);

    return base64_encode($sig);
};

return [
    'signature: a release signed with a trusted key passes, anything changed fails' => static function () use ($keyPair, $sign): void {
        if (PHP_VERSION_ID < 80400) {
            return; // Ed25519 in OpenSSL needs PHP 8.4 (cPanel's PHP); the DirectAdmin and Plesk plugins run older PHP and sign nothing
        }
        check(Signature::available(), 'cPanel PHP 8.4 can check Ed25519');
        [$key, $public] = $keyPair();
        same(44, strlen($public), 'raw key as base64');
        $message = '{"product":"sslplugin","version":"1.2.3","sha256":"' . hash('sha256', 'package') . '"}';
        $sig     = $sign($key, $message);
        check(Signature::verify($message, $sig, [$public]), 'signed by the trusted key');
        check(!Signature::verify($message . ' ', $sig, [$public]), 'one byte more');
        check(!Signature::verify(str_replace('1.2.3', '1.2.4', $message), $sig, [$public]), 'another version');
        [, $other] = $keyPair();
        check(!Signature::verify($message, $sig, [$other]), 'signed by a key that is not trusted');
        check(Signature::verify($message, $sig, [$other, $public]), 'one of several trusted keys (key replacement)');
        check(!Signature::verify($message, $sig, []), 'no trusted key: nothing passes');
    },
    'signature: broken signatures and keys are refused, never an error' => static function () use ($keyPair, $sign): void {
        if (PHP_VERSION_ID < 80400) {
            if (function_exists('sodium_crypto_sign_keypair')) {
                // checked through sodium: broken signatures and keys are refused just the same
                $pair   = sodium_crypto_sign_keypair();
                $public = base64_encode(sodium_crypto_sign_publickey($pair));
                $sig    = base64_encode(sodium_crypto_sign_detached('x', sodium_crypto_sign_secretkey($pair)));
                check(Signature::verify('x', $sig, [$public]), 'a good signature passes');
                check(!Signature::verify('y', $sig, [$public]), 'another message');
                check(!Signature::verify('x', '', [$public]) && !Signature::verify('x', 'not base64!', [$public]), 'empty, not base64');
                check(!Signature::verify('x', base64_encode(substr((string)base64_decode($sig), 0, 63)), [$public]), 'short');
                check(!Signature::verify('x', $sig, ['', 'abc', base64_encode(str_repeat('a', 31))]), 'keys of the wrong size');

                return;
            }
            try {
                Signature::verify('x', 'eA==', [base64_encode(str_repeat('a', 32))]);
                check(false, 'without OpenSSL Ed25519 or sodium a signature cannot be checked, so nothing may pass');
            } catch (\SslPlugin\Update\SignatureUnavailableException $e) {
                check(str_contains($e->getMessage(), 'PHP 8.4'), 'the reason names the PHP version needed');
            }

            return;
        }
        [$key, $public] = $keyPair();
        $sig = $sign($key, 'x');
        check(!Signature::verify('x', '', [$public]), 'empty');
        check(!Signature::verify('x', 'not base64!', [$public]), 'not base64');
        check(!Signature::verify('x', base64_encode(substr((string)base64_decode($sig), 0, 63)), [$public]), 'short');
        check(!Signature::verify('x', $sig, ['', 'abc', base64_encode(str_repeat('a', 31)), $sig]), 'keys of the wrong size');
        same(null, Signature::pem(base64_encode(str_repeat('a', 33))));
        same(null, Signature::rawKey("-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE\n-----END PUBLIC KEY-----"), 'not an Ed25519 key');
        same($public, Signature::rawKey((string)Signature::pem($public)), 'PEM and raw forms agree');
    },
    'signature: two release keys are trusted, both real Ed25519 public keys, and neither signs a stranger\'s data' => static function () use ($keyPair, $sign): void {
        same(2, count(TrustedKeys::KEYS));
        same(2, count(array_unique(TrustedKeys::KEYS)));
        foreach (TrustedKeys::KEYS as $key) {
            check(Signature::pem($key) !== null, 'a 32-byte key: ' . $key);
        }
        if (PHP_VERSION_ID < 80400) {
            return;
        }
        [$key] = $keyPair();
        check(!Signature::verify('x', $sign($key, 'x'), TrustedKeys::KEYS), 'a signature of another key is refused');
    },
];
