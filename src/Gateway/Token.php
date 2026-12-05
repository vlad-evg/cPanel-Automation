<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

use SslPlugin\Support\Redactor;

/**
 * A certificate token as the customer pastes it. The two sellers issue different formats (seen on the Gateway,
 * 2026-12-05), which is how the plugin tells them apart without asking:
 *  - TheSSLStore: 54 base64 characters (the unpadded base64 of its 40-character invite token),
 *  - GoGetSSL:    64 hexadecimal characters.
 * The token is a secret: it is the only credential of every Gateway call. Never log value(); use masked().
 */
final class Token
{
    public const VENDOR_TSS = 'tss';
    public const VENDOR_GGS = 'ggs';

    private function __construct(private readonly string $value, private readonly string $vendor)
    {
    }

    /** @throws InvalidTokenException when the text is not a token of either format */
    public static function parse(string $input): self
    {
        // pasted text often carries spaces, line breaks or quotes around it
        $value = (string)preg_replace('/[\s"\x27`]+/', '', $input);

        if (preg_match('/^[0-9a-f]{64}$/i', $value)) {
            return new self(strtolower($value), self::VENDOR_GGS);
        }
        if (preg_match('/^[A-Za-z0-9+\/_-]{54}={0,2}$/', $value)) {
            $value   = rtrim($value, '=');
            $decoded = base64_decode(strtr($value, '-_', '+/') . '==', true);
            if ($decoded !== false && strlen($decoded) === 40) {
                return new self($value, self::VENDOR_TSS);
            }
        }

        throw new InvalidTokenException('This does not look like a certificate token. Please copy the whole code and try again.');
    }

    public function value(): string
    {
        return $this->value;
    }

    public function vendor(): string
    {
        return $this->vendor;
    }

    public function masked(): string
    {
        return Redactor::maskToken($this->value);
    }

    /** A stable ID of the token for file names and the index: tells tokens apart without revealing them */
    public function fingerprint(): string
    {
        return substr(hash('sha256', $this->value), 0, 16);
    }

    /** Guards against a token slipping into a log or page through string conversion */
    public function __toString(): string
    {
        return $this->masked();
    }

    public function __debugInfo(): array
    {
        return ['vendor' => $this->vendor, 'token' => $this->masked()];
    }
}
