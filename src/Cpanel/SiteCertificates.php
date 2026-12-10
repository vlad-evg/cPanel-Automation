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
            // with no bundle cPanel answers a sentence ("Sorry, no certificate authority bundle was found…"), not ''
            'chain'       => implode("\n", CertBundle::certificates([['content' => (string)($info['cabundle'] ?? '')]])),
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
     * Gives the website back to cPanel's own free certificates (AutoSSL): only when the account has AutoSSL and the
     * website is not excluded from it. The installed certificate is taken off and an AutoSSL run is started; if that
     * run cannot be started, the certificate is put back at once. True when the website was handed over.
     */
    public function handBack(string $domain): bool
    {
        try {
            $this->uapi->call('Features', 'has_feature', ['name' => 'autossl']);
            $excluded = $this->uapi->call('SSL', 'get_autossl_excluded_domains');
        } catch (UapiException $e) {
            return false; // no AutoSSL for this account: keep what is there
        }
        foreach (is_array($excluded) ? $excluded : [] as $row) {
            if (is_array($row) && strtolower((string)($row['excluded_domain'] ?? '')) === strtolower($domain)) {
                return false;
            }
        }
        $previous = $this->current($domain);
        if ($previous === null) {
            return false;
        }
        try {
            $this->uapi->call('SSL', 'delete_ssl', ['domain' => $domain]);
        } catch (UapiException $e) {
            return false;
        }
        try {
            $this->uapi->call('SSL', 'start_autossl_check');
        } catch (UapiException $e) {
            $this->restore($domain, $previous);

            return false;
        }

        return true;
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
