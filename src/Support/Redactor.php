<?php

declare(strict_types=1);

namespace SslPlugin\Support;

/**
 * Keeps secrets out of logs and error texts. The certificate token is the only thing that protects an order (the
 * Gateway asks for nothing else), and private keys must never leave the account, so both are masked everywhere.
 */
final class Redactor
{
    private const SECRET_KEYS = ['token', 'private_key', 'key', 'password', 'pfx_password', 'authorization'];

    /** "Q0Q3…gzZA": enough to recognise a token in a log, useless to an attacker */
    public static function maskToken(string $token): string
    {
        return strlen($token) <= 12 ? '***' : substr($token, 0, 4) . '…' . substr($token, -4);
    }

    /** Masks the given secrets wherever they appear in a text (URLs carry the token in the path) */
    public static function text(string $text, string ...$secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace([$secret, rawurlencode($secret)], self::maskToken($secret), $text);
            }
        }

        return (string)preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s', '[private key removed]', $text);
    }

    /** Masks secret fields of a request or answer body, at any depth */
    public static function data(mixed $data): mixed
    {
        if (!is_array($data)) {
            return is_string($data) ? self::text($data) : $data;
        }
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true) && is_scalar($value)) {
                $data[$key] = self::maskToken((string)$value);
                continue;
            }
            $data[$key] = self::data($value);
        }

        return $data;
    }
}
