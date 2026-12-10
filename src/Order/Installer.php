<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\Token;
use SslPlugin\Panel\Domains;
use SslPlugin\Panel\Keys;
use SslPlugin\Panel\PanelException;
use SslPlugin\Panel\PanelName;
use SslPlugin\Panel\Sites;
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
        private readonly Keys $keys,
        private readonly Domains $domains,
        private readonly Sites $sites,
    ) {
    }

    /** True when the record holds an issued certificate that is not installed yet: a first one, or a replacement. */
    public static function due(Record $record): bool
    {
        if ($record->stage !== Snapshot::STAGE_ISSUED || self::running($record) || ($record->operation['name'] ?? '') === Reissuer::OPERATION) {
            return false;
        }
        if (Renewal::retired($record)) {
            return false; // a newer order holds the website now; this one must never be put back over it
        }
        if ($record->unseenSince > 0) {
            return true; // a certificate nobody here asked for may be waiting: look at it
        }

        // one that turned out to belong to another key is left alone until the owner decides or asks to look again
        return $record->foreign === null && ($record->installed === null || self::replacementWaits($record));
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
    public function install(string $recordId, bool $takeBack = false): array
    {
        $trace  = TraceId::current();
        $record = $this->change($recordId, static function (Record $r) use ($trace): void {
            if ($r->stage !== Snapshot::STAGE_ISSUED) {
                throw new InstallException('This certificate is not issued yet.');
            }
            if (self::running($r)) {
                throw new InstallException('This certificate is being installed right now. Please reload the page in a minute.');
            }
            $r->begin(self::OPERATION, $trace);
            $r->installTriedAt = time();
        });

        try {
            [$bundle, $key, $keyId] = $this->fetch($record);
            if ($bundle === null) {
                throw $this->foreign($recordId);
            }
            $sites = $this->targets($bundle, $record);
        } catch (InstallException $e) {
            throw $e->reference === CertBundle::OTHER_KEY ? $e : $this->fail($recordId, $e);
        } catch (PanelException $e) {
            throw $this->fail($recordId, new InstallException($e->getMessage(), PanelName::tag() . ' · ' . $trace));
        }

        $before  = $record->installed;
        $targets = $sites;

        // A website that another certificate of this account took over stays with that one: an order that was
        // installed before never puts itself back over it. Only an order's very first install takes a website over.
        // An order whose websites left the account was installed before too: a wildcard that lost its subdomain
        // does not take the main domain away from the certificate that is on it now.
        $again = $record->installed !== null || $record->lostSitesAt > 0;
        $held  = $again ? $this->heldByOthers($record, $sites, $bundle->fingerprint) : [];
        $sites = array_values(array_diff($sites, array_keys($held)));
        if ($sites === []) {
            unset($key);

            return ['record' => $this->stepBack($recordId, (string)reset($held)), 'sites' => []];
        }

        // A website that uses another valid certificate now (the owner, or the panel for them, put it there after
        // this one) keeps it: this one comes back only when the owner asks for it.
        $away = $again && !$takeBack ? $this->away($record, $sites, $bundle->fingerprint) : [];
        $sites = array_values(array_diff($sites, array_keys($away)));
        if ($sites === []) {
            unset($key);

            return ['record' => $this->change($recordId, static function (Record $r) use ($away): void {
                $r->away        = $away;
                $r->unseenSince = 0;
                $r->filesSeenAt = time();
                $r->lastError   = '';
                if ($r->installed !== null) {
                    $r->installed['sites'] = [];
                }
                $r->finish();
            }), 'sites' => []];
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

        $record = $this->change($recordId, static function (Record $r) use ($bundle, $done, $failed, $keyId, $away): void {
            $r->away        = $away === [] ? null : $away;
            $r->lostSitesAt = 0;
            $r->keyId       = $keyId; // the key the certificate really belongs to (it may have been found in cPanel)
            $r->unseenSince = 0;
            $r->filesSeenAt = time();
            $r->foreign     = null;
            if ($r->names === []) {
                // a token added for an order that already had its certificate: the Gateway does not name the
                // names of an issued order, the certificate does
                $r->names = $bundle->names;
            }
            $since          = ($r->installed['fingerprint'] ?? '') === $bundle->fingerprint ? (int)($r->installed['installed_at'] ?? 0) : 0;
            $r->installed   = [
                'fingerprint'  => $bundle->fingerprint,
                'serial'       => $bundle->serial,
                'not_before'   => $bundle->notBefore,
                'not_after'    => $bundle->notAfter,
                'names'        => $bundle->names,
                'sites'        => $done,
                'key_id'       => $r->keyId,
                'installed_at' => $since > 0 ? $since : time(), // a daily look at the same certificate is not a new install
            ];
            $r->lastError = $failed === [] ? '' : 'Installed, but not on every website: ' . implode('; ', array_map(static fn (string $s, string $why): string => $s . ' (' . $why . ')', array_keys($failed), $failed));
            $r->finish();
        });

        // whatever this account had on these websites before is no longer in use there
        $this->displace($record, $done);
        // a website the new certificate no longer names (a name was removed on a replacement) is given back
        $this->handBack($before, $targets, $bundle->fingerprint);
        // the first certificate of a renewal is in place: the order it renews steps back
        Renewal::retire($this->store, $record);

        return ['record' => $record, 'sites' => $results];
    }

    /**
     * The order's current certificate with the private key it belongs to: the record's own key, or failing that
     * any key in cPanel that fits (uploaded by the customer, or moved here with the account).
     *
     * @return array{0:?CertBundle,1:string,2:string} bundle (null when no key here fits), key text, key ID
     */
    private function fetch(Record $record): array
    {
        try {
            $answer = $this->client->files(Token::parse($record->token));
        } catch (GatewayException $e) {
            throw new InstallException('The certificate could not be downloaded. ' . $e->getMessage(), strtoupper($e->kind) . ($e->httpCode ? '-' . $e->httpCode : '') . ' · ' . TraceId::current());
        }
        $files = (array)($answer['files'] ?? []);

        if ($record->keyId !== '') {
            try {
                $key = $this->keys->keyText($record->keyId);

                return [CertBundle::fromFiles($files, $key), $key, $record->keyId];
            } catch (PanelException $e) {
                // the key is gone from cPanel: look for another that fits
            } catch (InstallException $e) {
                if ($e->reference !== CertBundle::OTHER_KEY) {
                    throw $e;
                }
            }
        }
        $certificates = CertBundle::certificates($files);
        if ($certificates === []) {
            throw new InstallException('The certificate files could not be read.');
        }
        $found = $this->keys->findKeyFor($certificates);
        if ($found === null) {
            if (!$this->anyWebsiteHere($record, $certificates)) {
                // Not "replaced somewhere else": the website itself is no longer in this account (removed, or
                // given to another customer, where the panel keeps keys with the website). Nothing to decide;
                // the regular run tries again and installs it once the website is here.
                $this->change($record->id, static function (Record $r): void {
                    $r->foreign = null;
                });
                throw new InstallException('The website of this certificate is not part of this account, so the certificate is not installed here. It is installed by itself once the website is here again.');
            }

            return [null, '', ''];
        }

        return [CertBundle::fromFiles($files, $found['text']), $found['text'], $found['id']];
    }

    /**
     * Does any name of the order or of its certificate belong to a website of this account. True when no name
     * is known at all, so nothing changes for such an order.
     *
     * @param string[] $certificates PEM
     */
    private function anyWebsiteHere(Record $record, array $certificates): bool
    {
        $names = array_map('strtolower', array_map('strval', $record->names));
        foreach ($certificates as $pem) {
            $data = @openssl_x509_parse($pem);
            if (!is_array($data) || str_contains((string)($data['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')) {
                continue;
            }
            foreach (explode(',', (string)($data['extensions']['subjectAltName'] ?? '')) as $entry) {
                $entry = trim($entry);
                if (stripos($entry, 'DNS:') === 0) {
                    $names[] = strtolower(substr($entry, 4));
                }
            }
        }
        $names = array_values(array_unique(array_filter($names)));
        if ($names === []) {
            return true;
        }
        foreach ($names as $name) {
            if ($this->domains->owner($name) !== null) {
                return true;
            }
        }

        return false;
    }

    /** The order's certificate belongs to a key that is not on this server: note it and leave the decision to the owner. */
    private function foreign(string $recordId): InstallException
    {
        $e = new InstallException(
            'A newer certificate was issued for this order somewhere else, with a private key this server does not have. Nothing was changed on your website.',
            CertBundle::OTHER_KEY,
        );
        $this->change($recordId, static function (Record $r) use ($e): void {
            $r->foreign     = ['seen_at' => time()];
            $r->unseenSince = 0;
            $r->filesSeenAt = time();
            // a certificate that is managed elsewhere on purpose is not a problem to report
            $r->lastError   = $r->manage === 'elsewhere' ? '' : $e->getMessage();
            $r->finish();
        });

        return $e;
    }

    /**
     * The websites of this account the certificate belongs on.
     *
     * @return string[]
     */
    /** @param string[] $names the names on a certificate */
    private static function covers(array $names, string $host): bool
    {
        $dot = strpos($host, '.');

        return in_array($host, $names, true) || ($dot !== false && in_array('*' . substr($host, $dot), $names, true));
    }

    private function targets(CertBundle $bundle, Record $record): array
    {
        $sites = [];
        foreach ($bundle->names as $name) {
            $owner = $this->domains->owner($name);
            if ($owner === null || in_array($owner['name'], $sites, true)) {
                continue;
            }
            // A name that only belongs to a website (an alias, a mail name) does not put the certificate on that
            // website: the certificate must also carry the website's own name, or visitors would get a warning.
            $site = $owner['name'];
            if (!in_array($name, [$site, 'www.' . $site, '*.' . $site], true) && !self::covers($bundle->names, $site)) {
                continue;
            }
            $sites[] = $site;
        }
        if ($sites === []) {
            throw new InstallException('None of the names on this certificate is a website of this account.');
        }

        // A wildcard also covers the account's websites one level below it (shop.example.com for *.example.com).
        // Such a website gets the certificate when it has none of its own, or already has this order's; a
        // certificate somebody put there on purpose is never replaced just because a wildcard would fit.
        $mine = array_merge((array)($record->installed['sites'] ?? []), array_keys($record->away ?? []));
        foreach ($bundle->names as $name) {
            if (!str_starts_with($name, '*.')) {
                continue;
            }
            $below = '.' . substr($name, 2);
            foreach ($this->domains->names() as $site) {
                if (in_array($site, $sites, true) || !str_ends_with($site, $below) || str_contains(substr($site, 0, -strlen($below)), '.')) {
                    continue;
                }
                if (in_array($site, $mine, true) || $this->sites->current($site) === null) {
                    $sites[] = $site;
                }
            }
        }

        return $sites;
    }

    /** @return string '' when the website now serves the new certificate, otherwise the reason */
    private function installOn(string $site, CertBundle $bundle, string $key): string
    {
        $previous = $this->sites->current($site);
        if ($previous !== null && $previous['fingerprint'] === $bundle->fingerprint && ($bundle->chain === '' || trim((string)($previous['chain'] ?? '')) !== '')) {
            return ''; // already there (a copy pasted by hand without its chain is installed again, with the chain)
        }
        try {
            $this->sites->install($site, $bundle->certificate, $key, $bundle->chain);
        } catch (PanelException $e) {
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

        return PanelName::get() . ' accepted the certificate but the website does not use it' . ($back ? '; the previous certificate was put back.' : '.');
    }

    /**
     * The websites that use another valid certificate now, when the panel leaves such a choice alone. "Valid" is
     * what a visitor's browser would take at first sight: in date, naming the website, not self-signed. Anything
     * else (nothing, the panel's own default, one that has run out) is a website that lost its certificate.
     *
     * @param string[] $sites
     * @return array<string,array{fingerprint:string,issuer:string,not_after:int,seen_at:int}>
     */
    private function away(Record $record, array $sites, string $fingerprint): array
    {
        if (!method_exists($this->sites, 'leavesOtherCertificates') || !$this->sites->leavesOtherCertificates()) {
            return [];
        }
        $away = [];
        foreach ($sites as $site) {
            $now = $this->sites->current($site);
            if ($now === null || in_array($now['fingerprint'], ['', $fingerprint, (string)($record->installed['fingerprint'] ?? '')], true)) {
                continue;
            }
            $data = @openssl_x509_parse((string)$now['certificate']);
            if (!is_array($data) || (int)($data['validTo_time_t'] ?? 0) <= time() || (int)($data['validFrom_time_t'] ?? 0) > time()
                || ($data['subject'] ?? null) == ($data['issuer'] ?? null)) {
                continue;
            }
            $names = [];
            foreach (explode(',', (string)($data['extensions']['subjectAltName'] ?? '')) as $part) {
                if (stripos(trim($part), 'DNS:') === 0) {
                    $names[] = strtolower(substr(trim($part), 4));
                }
            }
            if (!self::covers($names, $site)) {
                continue;
            }
            $issuer = $data['issuer']['O'] ?? ($data['issuer']['CN'] ?? '');
            $away[$site] = [
                'fingerprint' => (string)$now['fingerprint'],
                'issuer'      => is_string($issuer) ? mb_substr($issuer, 0, 80) : '',
                'not_after'   => (int)$data['validTo_time_t'],
                'seen_at'     => (int)($record->away[$site]['seen_at'] ?? time()),
            ];
        }

        return $away;
    }

    /**
     * The websites that serve the certificate of another order of this account right now.
     *
     * @param string[] $sites
     * @return array<string,string> website => ID of the record that holds it
     */
    private function heldByOthers(Record $record, array $sites, string $fingerprint): array
    {
        $others = [];
        foreach ($this->store->read()->all() as $other) {
            $theirs = (string)($other->installed['fingerprint'] ?? '');
            if ($other->id !== $record->id && !Renewal::retired($other) && $theirs !== '' && $theirs !== $fingerprint) {
                $others[] = $other;
            }
        }
        $held = [];
        foreach ($others === [] ? [] : $sites as $site) {
            $served = $this->sites->fingerprint($site);
            foreach ($others as $other) {
                if ($served === $other->installed['fingerprint'] && in_array($site, (array)($other->installed['sites'] ?? []), true)) {
                    $held[$site] = $other->id;
                    break;
                }
            }
        }

        return $held;
    }

    /** Every website of this certificate is protected by another order now: the record steps back for good. */
    private function stepBack(string $recordId, string $by): Record
    {
        return $this->change($recordId, static function (Record $r) use ($by): void {
            $r->replacedBy  = $by;
            $r->lastError   = '';
            $r->unseenSince = 0;
            $r->filesSeenAt = time();
            $r->finish();
        });
    }

    /**
     * Other orders of this account that were installed on these websites lose them: the website is taken off
     * their list, and an order left without any website steps back (it is shown as replaced and never installed again).
     *
     * @param string[] $sites
     */
    private function displace(Record $new, array $sites): void
    {
        $this->store->update(static function (StoreData $data) use ($new, $sites): void {
            foreach ($data->all() as $other) {
                $theirs = (array)($other->installed['sites'] ?? []);
                if ($other->id === $new->id || Renewal::retired($other) || $other->installed === null
                    || ($other->installed['fingerprint'] ?? '') === ($new->installed['fingerprint'] ?? '') || array_intersect($theirs, $sites) === []) {
                    continue;
                }
                $left = array_values(array_diff($theirs, $sites));
                if ($left === []) {
                    $other->replacedBy  = $new->id;
                    $other->lastError   = '';
                    $other->unseenSince = 0;
                } else {
                    $other->installed['sites'] = $left;
                }
                $data->put($other);
            }
        });
    }

    /**
     * The websites the previous certificate of this order was on and the new one does not name: where the panel can
     * give a website its own free certificate (cPanel's AutoSSL), the previous certificate is taken off and that is
     * asked for. Otherwise, or when the website serves something else by now, it is left as it is.
     *
     * @param array<string,mixed>|null $before what was installed before
     * @param string[] $targets the websites the new certificate belongs on
     */
    private function handBack(?array $before, array $targets, string $fingerprint): void
    {
        $old = (string)($before['fingerprint'] ?? '');
        if ($old === '' || $old === $fingerprint || !method_exists($this->sites, 'handBack')) {
            return;
        }
        foreach (array_diff((array)($before['sites'] ?? []), $targets) as $site) {
            if (is_string($site) && $site !== '' && $this->sites->fingerprint($site) === $old) {
                $this->sites->handBack($site);
            }
        }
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
