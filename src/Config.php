<?php

declare(strict_types=1);

namespace SslPlugin;

use SslPlugin\Gateway\Environment;

/**
 * Server-wide settings the hosting provider makes in WHM. The file is written by root and only read here:
 *   /var/cpanel/sslplugin/config.json   (0644, no secrets in it)
 * A missing or broken file means defaults, never an error page for the customer.
 */
final class Config
{
    public const FILE = '/var/cpanel/sslplugin/config.json';

    /** @var array<string,mixed> */
    private array $data;

    /**
     * @param array<string,mixed> $data
     * @param string $dir the folder of the settings file; the logo lies next to it
     */
    public function __construct(array $data = [], private readonly string $dir = '')
    {
        $this->data = $data;
    }

    public static function load(string $file = self::FILE): self
    {
        $data = is_readable($file) ? json_decode((string)@file_get_contents($file), true) : null;

        return new self(is_array($data) ? $data : [], dirname($file));
    }

    public function environment(): Environment
    {
        return new Environment(($this->data['environment'] ?? '') === Environment::SANDBOX ? Environment::SANDBOX : Environment::PRODUCTION);
    }

    /** The name the hosting provider shows above the pages; empty = none. */
    public function brandName(): string
    {
        return trim((string)($this->data['brand_name'] ?? ''));
    }

    /** The hosting provider's logo as the src of an img tag (the picture itself, no address); '' = none. */
    public function logo(): string
    {
        return \SslPlugin\Branding\Logo::dataUri($this->dir, (string)($this->data['logo'] ?? ''));
    }

    /** Accent colour as #rrggbb, or '' for the default. Anything else is ignored: it ends up in a style attribute. */
    public function accentColour(): string
    {
        $colour = (string)($this->data['accent_colour'] ?? '');

        return preg_match('/^#[0-9a-fA-F]{6}$/', $colour) ? strtolower($colour) : '';
    }

    /** Where the hosting provider sells the renewal of an order; '' = no link, the customer is told to ask the provider. */
    public function renewalUrl(): string
    {
        $url = (string)($this->data['renewal_url'] ?? '');

        return preg_match('#^https://[^\s"\'<>]+$#', $url) ? $url : '';
    }

    /** E-mail alerts to the account owner; on unless the hosting provider switched them off. */
    public function alertsOn(): bool
    {
        return ($this->data['alerts'] ?? 'on') !== 'off';
    }

    /** True when the daily check installs a newer signed release by itself (WHM > Settings); default: only shown. */
    public function updatesAutomatic(): bool
    {
        return ($this->data['updates'] ?? 'notify') === 'auto';
    }

    /** An address of the hosting provider that gets a copy of every alert, or ''. */
    public function alertCopy(): string
    {
        return \SslPlugin\Alert\SendmailMailer::address((string)($this->data['alert_copy'] ?? ''));
    }

    /**
     * How long a DNS record may wait for the certificate authority before the name is changed to an approval
     * e-mail, in seconds; 0 = never changed by itself. Set in hours, 8 unless the hosting provider chose otherwise.
     */
    public function dnsToEmailAfter(): int
    {
        return self::whole($this->data['dns_email_hours'] ?? null, 8, 72) * 3600;
    }

    /** The same for a wildcard name, which has no other automatic way. Set in minutes, 65 by default; 0 = never. */
    public function wildcardDnsToEmailAfter(): int
    {
        return self::whole($this->data['wildcard_dns_email_minutes'] ?? null, 65, 4320) * 60;
    }

    private static function whole(mixed $value, int $default, int $max): int
    {
        return is_string($value) && preg_match('/^[0-9]{1,4}$/', $value) && (int)$value <= $max ? (int)$value : $default;
    }

    public function supportUrl(): string
    {
        $url = (string)($this->data['support_url'] ?? '');

        return preg_match('#^https://[^\s"\'<>]+$#', $url) ? $url : '';
    }
}
