<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

use SslPlugin\Panel\Domains;
use SslPlugin\Panel\HasRedirects;
use SslPlugin\Panel\Keys;
use SslPlugin\Panel\Panel;
use SslPlugin\Panel\ProofFiles;
use SslPlugin\Panel\ProofZones;
use SslPlugin\Panel\Redirects;
use SslPlugin\Panel\Sites;

/**
 * cPanel as the shared core sees it: every service goes through UAPI as the account itself.
 */
final class CpanelPanel implements Panel, HasRedirects
{
    /** @param string $home the account's home directory (validation files are only ever written below it) */
    public function __construct(private readonly Uapi $uapi, private readonly string $home)
    {
    }

    public function keys(string $label = ''): Keys
    {
        return $label !== '' ? new KeyService($this->uapi, $label) : new KeyService($this->uapi);
    }

    public function domains(): Domains
    {
        return new AccountDomains($this->uapi);
    }

    public function sites(): Sites
    {
        return new SiteCertificates($this->uapi);
    }

    public function proofFiles(): ProofFiles
    {
        return new ProofFile($this->home);
    }

    public function proofZones(): ProofZones
    {
        return new ProofDns($this->uapi);
    }

    public function redirects(): Redirects
    {
        return new HttpsRedirects($this->uapi);
    }
}
