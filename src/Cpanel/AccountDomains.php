<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * The websites of the account, as cPanel knows them: name, kind and the folder the site is served from.
 * A certificate can only be requested for names that belong here.
 */
final class AccountDomains implements \SslPlugin\Panel\Domains
{
    /** @var array<int,array{name:string,type:string,root:string}>|null */
    private ?array $cache = null;

    public function __construct(private readonly Uapi $uapi)
    {
    }

    /**
     * Main domain first, then the rest by name.
     *
     * @return array<int,array{name:string,type:string,root:string}>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $rows = [];
        foreach ((array)$this->uapi->call('DomainInfo', 'domains_data', ['format' => 'list']) as $row) {
            $name = is_array($row) ? strtolower(trim((string)($row['domain'] ?? ''))) : '';
            if ($name === '' || isset($rows[$name])) {
                continue;
            }
            $rows[$name] = ['name' => $name, 'type' => (string)($row['type'] ?? ''), 'root' => (string)($row['documentroot'] ?? '')];
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$a['type'] !== 'main_domain', $a['name']] <=> [$b['type'] !== 'main_domain', $b['name']]);

        return $this->cache = $rows;
    }

    /** @return string[] */
    public function names(): array
    {
        return array_column($this->all(), 'name');
    }

    /**
     * The account domain a certificate name belongs to: the name itself, or the domain behind "www." or "*.".
     * Null when the name is not one of this account's.
     *
     * @return array{name:string,type:string,root:string}|null
     */
    public function owner(string $certificateName): ?array
    {
        $name = strtolower(trim($certificateName));
        $base = str_starts_with($name, '*.') ? substr($name, 2) : $name;
        foreach ($this->all() as $domain) {
            if ($domain['name'] === $base) {
                return $domain;
            }
        }
        if (!str_starts_with($name, '*.') && str_starts_with($name, 'www.')) {
            foreach ($this->all() as $domain) {
                if ($domain['name'] === substr($name, 4)) {
                    return $domain;
                }
            }
        }

        return null;
    }

    /** The contact e-mail the account has set in cPanel, '' when none. */
    public function contactEmail(): string
    {
        try {
            $data  = $this->uapi->call('Variables', 'get_user_information', ['name' => 'contact_email']);
            $email = is_array($data) ? trim((string)($data['contact_email'] ?? '')) : '';

            return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
        } catch (UapiException $e) {
            return '';
        }
    }
}
