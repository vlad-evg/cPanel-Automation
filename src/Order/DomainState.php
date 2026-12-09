<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/**
 * One name of the order and how its ownership is being proven, as the Gateway last reported it.
 */
final class DomainState
{
    public const METHOD_HTTP  = 'http';
    public const METHOD_HTTPS = 'https';
    public const METHOD_DNS   = 'dns';
    public const METHOD_EMAIL = 'email';

    public function __construct(
        public readonly string $name,
        /** http, https, dns, email, or '' when the Gateway did not say */
        public readonly string $method,
        /** the Gateway's own wording of the validation state, lower case; '' when absent */
        public readonly string $status,
        /** file name for http / https validation (the file goes to /.well-known/pki-validation/) */
        public readonly string $fileName,
        /** file content, or the value of the DNS record */
        public readonly string $value,
        /** DNS record host and type for dns validation, the approver address for email */
        public readonly string $dnsHost,
        public readonly string $dnsType,
        public readonly string $email,
        /** the Gateway's own yes / no for this name (field "approved"); null when it did not say */
        public readonly ?bool $approved = null,
    ) {
    }

    /** @param array<string,mixed> $row one entry of items[].domains from the Gateway */
    public static function fromGateway(array $row): self
    {
        $validation = is_array($row['validation'] ?? null) ? $row['validation'] : [];
        $raw        = strtolower(trim((string)($row['method'] ?? $row['validation_method'] ?? $validation['method'] ?? '')));
        $value      = $validation['value'] ?? $validation['content'] ?? '';
        if (is_array($value)) {
            $value = implode("\n", array_map('strval', $value));
        }

        $method  = self::method($raw);
        $dnsType = '';
        if ($method === self::METHOD_DNS) {
            $dnsType = strtoupper((string)($validation['type'] ?? $validation['record_type'] ?? ''));
            if ($dnsType === '' && str_contains($raw, 'txt')) {
                $dnsType = 'TXT';
            } elseif ($dnsType === '' && str_contains($raw, 'cname')) {
                $dnsType = 'CNAME';
            }
        }

        $value   = trim((string)$value);
        $dnsHost = (string)($validation['host'] ?? $validation['record'] ?? $validation['name'] ?? '');
        // some sellers give a DNS proof as one line, the way a zone file reads: "_abc.example.com CNAME target.ca.tld"
        if ($method === self::METHOD_DNS && $dnsHost === '' && preg_match('/^(\S+)\s+(?:\d+\s+)?(?:IN\s+)?(CNAME|TXT)\s+"?(\S.*?)"?$/i', $value, $line) === 1) {
            [$dnsHost, $dnsType, $value] = [$line[1], strtoupper($line[2]), $line[3]];
        }

        return new self(
            strtolower(trim((string)($row['name'] ?? ''))),
            $method,
            strtolower(trim((string)($row['status'] ?? $validation['status'] ?? ''))),
            (string)($validation['file_name'] ?? $validation['filename'] ?? ''),
            $value,
            $dnsHost,
            $dnsType,
            $method === self::METHOD_EMAIL ? strtolower((string)($validation['email'] ?? $row['email'] ?? (str_contains($raw, '@') ? $raw : (str_contains($value, '@') && !str_contains($value, ' ') ? $value : '')))) : '',
            is_bool($row['approved'] ?? null) ? $row['approved'] : null,
        );
    }

    /** True when the Gateway reports this name as proven. Unknown wording counts as not proven. */
    public function isValidated(): bool
    {
        if ($this->approved !== null) {
            return $this->approved;
        }

        return in_array($this->status, ['validated', 'valid', 'approved', 'complete', 'completed', 'verified', 'issued', 'active'], true);
    }

    /** The plugin can place the proof itself (a file or a DNS record); e-mail needs the customer. */
    public function isAutomatic(): bool
    {
        return in_array($this->method, [self::METHOD_HTTP, self::METHOD_HTTPS, self::METHOD_DNS], true);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    private static function method(string $raw): string
    {
        return match (true) {
            $raw === 'http', $raw === 'https' => $raw,
            str_starts_with($raw, 'dns')      => self::METHOD_DNS,
            $raw === 'email', str_contains($raw, '@') => self::METHOD_EMAIL,
            default                           => '',
        };
    }
}
