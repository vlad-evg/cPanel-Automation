<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/**
 * Where the Gateway lives. Production serves both sellers from one host. TheSSLStore sandbox tokens are served by
 * a separate host; a token does not say which it belongs to, so the sandbox is a server-wide switch for testing.
 */
final class Environment
{
    public const PRODUCTION = 'production';
    public const SANDBOX    = 'sandbox';

    private const BASE = [
        self::PRODUCTION => [Token::VENDOR_TSS => 'https://my.gogetssl.com/whmcs/v2', Token::VENDOR_GGS => 'https://my.gogetssl.com/whmcs/v2'],
        self::SANDBOX    => [Token::VENDOR_TSS => 'https://sandbox.gogetssl.com/whmcs/v2', Token::VENDOR_GGS => 'https://my.gogetssl.com/whmcs/v2'],
    ];

    public function __construct(private readonly string $mode = self::PRODUCTION)
    {
        if (!isset(self::BASE[$mode])) {
            throw new \InvalidArgumentException('Unknown Gateway environment: ' . $mode);
        }
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function baseUrl(Token $token): string
    {
        return self::BASE[$this->mode][$token->vendor()];
    }
}
