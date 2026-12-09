<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

use SslPlugin\Panel\Redirects;

/**
 * cPanel's "Force HTTPS Redirect" (Domains page), through UAPI as the account. cPanel stores the switch per domain
 * and rebuilds the web server set-up about a minute later. Its redirect leaves validation files (pki-validation,
 * acme-challenge) on plain HTTP, so proving a name keeps working.
 */
final class HttpsRedirects implements Redirects
{
    public function __construct(private readonly Uapi $uapi)
    {
    }

    public function available(): bool
    {
        try {
            return (int)$this->uapi->call('SSL', 'can_ssl_redirect') === 1;
        } catch (UapiException) {
            return false;
        }
    }

    public function states(array $domains): array
    {
        $wanted = array_fill_keys(array_map('strtolower', $domains), false);
        try {
            $rows = (array)$this->uapi->call('DomainInfo', 'domains_data', ['format' => 'list']);
        } catch (UapiException) {
            return $wanted;
        }
        foreach ($rows as $row) {
            $name = is_array($row) ? strtolower((string)($row['domain'] ?? '')) : '';
            if (array_key_exists($name, $wanted)) {
                $wanted[$name] = (string)($row['ssl_redirect'] ?? '') === '1';
            }
        }

        return $wanted;
    }

    public function set(string $domain, bool $on): void
    {
        $this->uapi->call('SSL', 'toggle_ssl_redirect_for_domains', ['domains' => strtolower($domain), 'state' => $on ? 1 : 0]);
    }
}
