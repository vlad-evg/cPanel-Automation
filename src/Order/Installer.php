<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\Token;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Support\TraceId;

/**
 * Installs an issued certificate on the websites it covers.
 *
 * Before anything changes the record says "installing". Each website is done on its own: the certificate that
 * was there is read first, the new one goes in, cPanel is asked what the site serves now, and if that is not
 * the new certificate the old one is put back. One website failing does not undo the others.
 */
final class Installer
{
    public const OPERATION = 'install';
    /** an install started less than this many seconds ago is taken as still running */
    public const RUNNING_FOR = 120;

    public function __construct(
        private readonly Client $client,
        private readonly AccountStore $store,
        private readonly KeyService $keys,
        private readonly AccountDomains $domains,
        private readonly SiteCertificates $sites,
    ) {
    }

    /** True when the record holds an issued certificate that is not installed yet: a first one, or a replacement. */
    public static function due(Record $record): bool
    {
        return $record->stage === Snapshot::STAGE_ISSUED && $record->keyId !== '' && !self::running($record)
            && ($record->operation['name'] ?? '') !== Reissuer::OPERATION
            && ($record->installed === null || self::replacementWaits($record));
    }

    /** True when a certificate is installed and the order has moved on to a newer key since. */
    public static function replacementWaits(Record $record): bool
    {
        return $record->installed !== null && $record->keyId !== '' && (string)($record->installed['key_id'] ?? '') !== $record->keyId;
    }

    public static function running(Record $record): bool
    {
        return ($record->operation['name'] ?? '') === self::OPERATION && time() - (int)($record->operation['started_at'] ?? 0) < self::RUNNING_FOR;
    }

    /**
     * @return array{record:Record,sites:array<string,string>} per website '' when installed, otherwise why not
     * @throws InstallException when nothing could be installed (message for the customer; also saved in the record)
     */
    public function install(string $recordId): array
    {
        $trace  = TraceId::current();
        $record = $this->change($recordId, static function (Record $r) use ($trace): void {
            if ($r->stage !== Snapshot::STAGE_ISSUED) {
                throw new InstallException('This certificate is not issued yet.');
            }
            if (self::running($r)) {
                throw new InstallException('This certificate is being installed right now. Please reload the page in a minute.');
            }
            if ($r->keyId === '') {
                throw new InstallException('The private key of this certificate is not known to the plugin, so it cannot be installed from here.');
            }
            $r->begin(self::OPERATION, $trace);
            $r->installTriedAt = time();
        });

        try {
            $key    = $this->keys->keyText($record->keyId);
            $bundle = $this->fetch($record, $key);
            $sites  = $this->targets($bundle);
        } catch (InstallException $e) {
            throw $this->fail($recordId, $e);
        } catch (UapiException $e) {
            throw $this->fail($recordId, new InstallException($e->getMessage(), 'CPANEL · ' . $trace));
        }

        $results = [];
        foreach ($sites as $site) {
            $results[$site] = $this->installOn($site, $bundle, $key);
        }
        unset($key);

        $done   = array_keys(array_filter($results, static fn (string $why): bool => $why === ''));
        $failed = array_filter($results, static fn (string $why): bool => $why !== '');
        if ($done === []) {
            throw $this->fail($recordId, new InstallException('The certificate could not be installed. ' . reset($failed), 'INSTALL · ' . $trace));
        }

        $record = $this->change($recordId, static function (Record $r) use ($bundle, $done, $failed): void {
            $r->installed = [
                'fingerprint'  => $bundle->fingerprint,
                'serial'       => $bundle->serial,
                'not_before'   => $bundle->notBefore,
                'not_after'    => $bundle->notAfter,
                'names'        => $bundle->names,
                'sites'        => $done,
                'key_id'       => $r->keyId,
                'installed_at' => time(),
            ];
            $r->lastError = $failed === [] ? '' : 'Installed, but not on every website: ' . implode('; ', array_map(static fn (string $s, string $why): string => $s . ' (' . $why . ')', array_keys($failed), $failed));
            $r->finish();
        });

        return ['record' => $record, 'sites' => $results];
    }

    private function fetch(Record $record, string $key): CertBundle
    {
        try {
            $answer = $this->client->files(Token::parse($record->token));
        } catch (GatewayException $e) {
            throw new InstallException('The certificate could not be downloaded. ' . $e->getMessage(), strtoupper($e->kind) . ($e->httpCode ? '-' . $e->httpCode : '') . ' · ' . TraceId::current());
        }

        return CertBundle::fromFiles((array)($answer['files'] ?? []), $key);
    }

    /**
     * The websites of this account the certificate belongs on.
     *
     * @return string[]
     */
    private function targets(CertBundle $bundle): array
    {
        $sites = [];
        foreach ($bundle->names as $name) {
            $owner = $this->domains->owner($name);
            if ($owner !== null && !in_array($owner['name'], $sites, true)) {
                $sites[] = $owner['name'];
            }
        }
        if ($sites === []) {
            throw new InstallException('None of the names on this certificate is a website of this account.');
        }

        return $sites;
    }

    /** @return string '' when the website now serves the new certificate, otherwise the reason */
    private function installOn(string $site, CertBundle $bundle, string $key): string
    {
        $previous = $this->sites->current($site);
        if ($previous !== null && $previous['fingerprint'] === $bundle->fingerprint) {
            return ''; // already there
        }
        try {
            $this->sites->install($site, $bundle->certificate, $key, $bundle->chain);
        } catch (UapiException $e) {
            // cPanel refused: by its own rules nothing was changed, but make sure
            if ($previous !== null && $this->sites->fingerprint($site) !== $previous['fingerprint']) {
                $this->sites->restore($site, $previous);
            }

            return rtrim($e->getMessage(), '.') . '.';
        }
        if ($this->sites->fingerprint($site) === $bundle->fingerprint) {
            return '';
        }
        // cPanel said yes, but the site does not serve it: go back to what worked
        $back = $previous !== null && $this->sites->restore($site, $previous);

        return 'cPanel accepted the certificate but the website does not use it' . ($back ? '; the previous certificate was put back.' : '.');
    }

    private function fail(string $recordId, InstallException $e): InstallException
    {
        $this->change($recordId, static function (Record $r) use ($e): void {
            $r->lastError = $e->getMessage();
            $r->finish();
        });

        return $e;
    }

    /** @param callable(Record):void $change */
    private function change(string $recordId, callable $change): Record
    {
        return $this->store->update(static function (StoreData $data) use ($recordId, $change): Record {
            $record = $data->get($recordId);
            if ($record === null) {
                throw new InstallException('That certificate is no longer on your list.');
            }
            $change($record);
            $data->put($record);

            return $record;
        });
    }
}
