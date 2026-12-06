<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

use SslPlugin\Order\CertBundle;

/**
 * The certificate a website of the account serves, through cPanel's own SSL calls:
 * read what is installed, install another one, and put the old one back.
 */
final class SiteCertificates implements \SslPlugin\Panel\Sites
{
    public function __construct(private readonly Uapi $uapi)
    {
    }

    /**
     * What the website serves now, complete enough to install it again.
     *
     * @return array{fingerprint:string,certificate:string,key:string,chain:string}|null null when nothing is installed or it cannot be read
     */
    public function current(string $domain): ?array
    {
        try {
            $host = $this->uapi->call('SSL', 'installed_host', ['domain' => $domain]);
            $id   = is_array($host) ? (string)($host['certificate']['id'] ?? '') : '';
            if ($id === '') {
                return null;
            }
            $info = $this->uapi->call('SSL', 'fetch_cert_info', ['id' => $id]);
        } catch (UapiException $e) {
            return null;
        }
        $certificate = is_array($info) ? trim((string)($info['certificate'] ?? '')) : '';
        if ($certificate === '') {
            return null;
        }

        return [
            'fingerprint' => CertBundle::fingerprintOf($certificate),
            'certificate' => $certificate,
            'key'         => trim((string)($info['key'] ?? '')),
            'chain'       => trim((string)($info['cabundle'] ?? '')),
        ];
    }

    /** SHA-256 of the certificate the website serves now, '' when none or unreadable. */
    public function fingerprint(string $domain): string
    {
        return $this->current($domain)['fingerprint'] ?? '';
    }

    /**
     * Installs the certificate on the website (and with it on the mail and service names cPanel ties to the site).
     *
     * @throws UapiException with cPanel's own reason
     */
    public function install(string $domain, string $certificate, string $key, string $chain): void
    {
        $arguments = ['domain' => $domain, 'cert' => $certificate, 'key' => $key];
        if ($chain !== '') {
            $arguments['cabundle'] = $chain;
        }
        $this->uapi->call('SSL', 'install_ssl', $arguments);
    }

    /**
     * Puts back what current() returned earlier.
     *
     * @param array{fingerprint:string,certificate:string,key:string,chain:string} $previous
     */
    public function restore(string $domain, array $previous): bool
    {
        if ($previous['key'] === '') {
            return false;
        }
        try {
            $this->install($domain, $previous['certificate'], $previous['key'], $previous['chain']);
        } catch (UapiException $e) {
            return false;
        }

        return true;
    }
}
