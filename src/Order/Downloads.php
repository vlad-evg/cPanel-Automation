<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Panel\Keys;
use SslPlugin\Panel\PanelException;
use SslPlugin\Panel\PanelName;
use SslPlugin\Panel\Sites;
use SslPlugin\Store\Record;

/**
 * The files of an installed certificate, for use outside this server (another server, a load balancer, a mail
 * gateway, Windows): certificate, intermediate certificates, both together, the private key, or all of it in one
 * password-protected PFX file built here.
 *
 * Everything is read from the panel, where the certificate is installed: nothing is asked of the certificate service
 * and nothing is kept by the plugin. Only the certificate the website really uses is handed out, and the key only
 * when it belongs to that certificate.
 */
final class Downloads
{
    public const FORMATS = ['certificate', 'chain', 'fullchain', 'key', 'pfx'];

    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX = 128;

    public function __construct(private readonly Sites $sites, private readonly Keys $keys)
    {
    }

    /**
     * @return array{name:string,type:string,body:string}
     * @throws DownloadException with a sentence for the page
     */
    public function file(Record $record, string $format, string $password = ''): array
    {
        if (!in_array($format, self::FORMATS, true)) {
            throw new DownloadException('That file is not on offer.');
        }
        if ($record->installed === null) {
            throw new DownloadException('This certificate is not installed on this server yet, so there is nothing to download.');
        }
        if ($format === 'pfx') {
            $length = strlen($password);
            if ($length < self::PASSWORD_MIN || $length > self::PASSWORD_MAX || preg_match('/[\x00-\x1f\x7f]/', $password)) {
                throw new DownloadException('Please choose a password of at least ' . self::PASSWORD_MIN . ' characters for the PFX file. You need it again when you import the file.');
            }
        }

        $pair = $this->served($record);
        $base = self::baseName((string)($record->names[0] ?? ''));

        switch ($format) {
            case 'certificate':
                return ['name' => $base . '.crt', 'type' => 'application/octet-stream', 'body' => $pair['certificate'] . "\n"];

            case 'chain':
                if ($pair['chain'] === '') {
                    throw new DownloadException(PanelName::get() . ' has no intermediate certificates for this website.');
                }

                return ['name' => $base . '.ca-bundle', 'type' => 'application/octet-stream', 'body' => $pair['chain'] . "\n"];

            case 'fullchain':
                return ['name' => $base . '.fullchain.pem', 'type' => 'application/octet-stream', 'body' => $pair['certificate'] . "\n" . ($pair['chain'] !== '' ? $pair['chain'] . "\n" : '')];
        }

        $key = $this->key($record, $pair);
        if ($format === 'key') {
            return ['name' => $base . '.key', 'type' => 'application/octet-stream', 'body' => $key . "\n"];
        }

        preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $pair['chain'], $found);
        $options = ['friendly_name' => (string)($record->names[0] ?? 'certificate')];
        if ($found[0] !== []) {
            $options['extracerts'] = $found[0];
        }
        $pfx = '';
        if (!@openssl_pkcs12_export($pair['certificate'], $pfx, $key, $password, $options) || $pfx === '') {
            throw new DownloadException('The PFX file could not be built on this server.');
        }

        return ['name' => $base . '.pfx', 'type' => 'application/x-pkcs12', 'body' => $pfx];
    }

    /**
     * The certificate of this record as a website of the account serves it now.
     *
     * @return array{fingerprint:string,certificate:string,key:string,chain:string}
     */
    private function served(Record $record): array
    {
        $want = (string)($record->installed['fingerprint'] ?? '');
        foreach ((array)($record->installed['sites'] ?? []) as $site) {
            $now = is_string($site) ? $this->sites->current($site) : null;
            if ($now !== null && $want !== '' && hash_equals($want, $now['fingerprint'])) {
                return $now;
            }
        }

        throw new DownloadException('Your website does not use this certificate at the moment, so it cannot be downloaded here. If it was just replaced, open this page again in a few minutes.');
    }

    /** @param array{fingerprint:string,certificate:string,key:string,chain:string} $pair */
    private function key(Record $record, array $pair): string
    {
        $key = $pair['key'];
        if ($key === '') {
            try {
                $key = $this->keys->keyText((string)($record->installed['key_id'] ?? ''));
            } catch (PanelException $e) {
                $key = '';
            }
        }
        if ($key === '' || !@openssl_x509_check_private_key($pair['certificate'], $key)) {
            throw new DownloadException('The private key of this certificate is not in ' . PanelName::get() . ', so this file cannot be made.');
        }

        return $key;
    }

    /** A safe file name from the certificate's main name: "*.example.tld" becomes "wildcard.example.tld". */
    public static function baseName(string $name): string
    {
        $name = strtolower(trim($name));
        if (str_starts_with($name, '*.')) {
            $name = 'wildcard.' . substr($name, 2);
        }
        $name = trim((string)preg_replace('/[^a-z0-9.-]+/', '', $name), '.-');
        $name = (string)preg_replace('/\.{2,}/', '.', $name);

        return $name !== '' ? substr($name, 0, 100) : 'certificate';
    }
}
