<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\Token;
use SslPlugin\Panel\Domains;
use SslPlugin\Panel\ProofException;
use SslPlugin\Panel\ProofFiles;
use SslPlugin\Panel\ProofNames;
use SslPlugin\Panel\ProofZones;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * Proves to the certificate authority that the names belong to this account: puts the validation file on the
 * website or the validation record into DNS, then asks the authority to look. What cannot be placed from here
 * (DNS kept elsewhere, approval by e-mail) is reported with what the customer has to do.
 *
 * Placing is safe to repeat: a proof that is already there is left as it is. Every proof the plugin placed is
 * remembered in the record, so it can be taken away again once the certificate is issued.
 */
final class Prover
{
    /** the authority is not asked more often than this (seconds), unless a new proof was just placed */
    public const RECHECK_EVERY = 120;

    public const STATE_PROVEN  = 'proven';
    /** the proof is in place, the authority has not confirmed it yet */
    public const STATE_PLACED  = 'placed';
    /** the customer has to place the proof: "file" or "dns" in the row says what */
    public const STATE_MANUAL  = 'manual';
    /** an approval e-mail went to the address in the row */
    public const STATE_EMAIL   = 'email';
    /** the authority has not said yet what it wants to see */
    public const STATE_WAITING = 'waiting';

    /** @param (\Closure(string):?string)|null $fetch reads a web address and returns its content, null when it cannot tell */
    public function __construct(
        private readonly Client $client,
        private readonly AccountStore $store,
        private readonly Domains $domains,
        private readonly ProofFiles $files,
        private readonly ProofZones $dns,
        private readonly ?\Closure $fetch = null,
    ) {
    }

    /**
     * @param bool $ask the customer pressed "check again": ask the authority even when nothing new was placed
     * @return array{names:array<int,array<string,mixed>>,asked:bool,note:string}
     */
    public function prove(string $recordId, Snapshot $snapshot, bool $ask = false): array
    {
        $record = $this->store->read()->get($recordId);
        if ($record === null || $snapshot->stage !== Snapshot::STAGE_PENDING) {
            return ['names' => [], 'asked' => false, 'note' => ''];
        }
        $proofs  = $record->proofs ?? [];
        $rows    = [];
        $fresh   = false;
        $open    = [];

        foreach ($snapshot->domains as $domain) {
            $row = ['name' => $domain->name, 'method' => $domain->method, 'state' => self::STATE_WAITING, 'note' => ''];
            if ($domain->isValidated()) {
                $row['state'] = self::STATE_PROVEN;
            } elseif ($domain->method === DomainState::METHOD_EMAIL) {
                $row['state'] = self::STATE_EMAIL;
                $row['email'] = $domain->email;
            } elseif ($domain->method === DomainState::METHOD_DNS) {
                $proof = $this->dnsProof($domain, $row);
                $fresh = $this->remember($proofs, $domain->name, $proof) || $fresh;
            } elseif ($domain->isAutomatic()) {
                $proof = $this->fileProof($domain, $row);
                $new   = $this->remember($proofs, $domain->name, $proof);
                $fresh = $new || $fresh;
                if ($proof !== null && ($new || $ask)) {
                    $this->lookAt($domain, $row); // a new file, or the customer asks: is it visible from outside?
                }
            }
            if ($row['state'] === self::STATE_PLACED || $row['state'] === self::STATE_MANUAL) {
                $open[] = $domain->name;
            }
            $rows[] = $row;
        }

        // ask the authority to look: right after a new proof, or when the customer asks and the last time is a while ago
        $asked = false;
        $note  = '';
        $last  = $record->recheckedAt;
        if ($open !== [] && ($fresh || $ask)) {
            if (!$fresh && time() - $last < self::RECHECK_EVERY) {
                $note = 'The certificate authority was asked a moment ago. Please give it a few minutes.';
            } else {
                try {
                    $this->client->recheckValidation(Token::parse($record->token), $open);
                    $asked = true;
                } catch (GatewayException $e) {
                    $note = 'The certificate authority could not be asked to check right now. It also checks on its own from time to time.';
                }
                $last = time();
            }
        }

        if ($fresh || $last !== $record->recheckedAt || ($record->proofs ?? []) !== $proofs) {
            $this->store->update(static function (StoreData $data) use ($recordId, $proofs, $last): void {
                $current = $data->get($recordId);
                if ($current !== null) {
                    $current->proofs      = $proofs === [] ? null : $proofs;
                    $current->recheckedAt = $last;
                    $data->put($current);
                }
            });
        }

        return ['names' => $rows, 'asked' => $asked, 'note' => $note];
    }

    /** Takes away every proof the plugin placed for this certificate. Called once it is issued or the order has ended. */
    public function cleanup(string $recordId): void
    {
        $record = $this->store->read()->get($recordId);
        if ($record === null || ($record->proofs ?? []) === []) {
            return;
        }
        foreach ($record->proofs as $proof) {
            if (!is_array($proof)) {
                continue;
            }
            if (($proof['kind'] ?? '') === 'file') {
                $this->files->remove((string)($proof['path'] ?? ''));
            } elseif (($proof['kind'] ?? '') === 'dns') {
                $this->dns->remove((string)($proof['zone'] ?? ''), (string)($proof['host'] ?? ''), (string)($proof['type'] ?? ''), (string)($proof['value'] ?? ''));
            }
        }
        $this->store->update(static function (StoreData $data) use ($recordId): void {
            $current = $data->get($recordId);
            if ($current !== null) {
                $current->proofs = null;
                $data->put($current);
            }
        });
    }

    /**
     * @param array<string,mixed> $row filled in for the page
     * @return array<string,mixed>|null what was placed, null when nothing was
     */
    private function fileProof(DomainState $domain, array &$row): ?array
    {
        if ($domain->fileName === '' || $domain->value === '') {
            return null; // the authority has not handed out the file yet
        }
        $row['file'] = ['name' => $domain->fileName, 'content' => $domain->value, 'url' => ProofNames::url($domain->name, $domain->fileName)];
        $owner       = str_starts_with($domain->name, '*.') ? null : $this->domains->owner($domain->name);
        if ($owner === null) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = 'This name is not a website of this account, so the file has to be placed where the website is hosted.';

            return null;
        }
        try {
            $path = $this->files->place($owner['root'], $domain->fileName, $domain->value);
        } catch (ProofException $e) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = $e->getMessage();

            return null;
        }
        $row['state'] = self::STATE_PLACED;

        return ['kind' => 'file', 'path' => $path];
    }

    /** @param array<string,mixed> $row */
    private function lookAt(DomainState $domain, array &$row): void
    {
        if ($this->fetch === null || !isset($row['file']['url'])) {
            return;
        }
        $seen = ($this->fetch)($row['file']['url']);
        if ($seen !== null && trim($seen) !== trim($domain->value)) {
            $row['note'] = 'The file is in place, but the website does not show it at the address below. The domain may point to another server, or a redirect, a proxy or a rule in .htaccess hides the folder. A DNS record may work better: choose "Use another way".';
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function dnsProof(DomainState $domain, array &$row): ?array
    {
        if ($domain->value === '') {
            return null;
        }
        $host = ProofNames::fullHost($domain->dnsHost, $domain->name);
        $type = $domain->dnsType !== '' ? $domain->dnsType : (str_starts_with($host, '_') && preg_match('/^[a-z0-9._-]+\.[a-z]{2,}\.?$/i', $domain->value) ? 'CNAME' : 'TXT');
        $row['dns'] = ['host' => $host, 'type' => $type, 'value' => $domain->value];

        $base      = str_starts_with($domain->name, '*.') ? substr($domain->name, 2) : $domain->name;
        $authority = $this->domains->owner($domain->name) === null ? ['zone' => '', 'local' => false] : $this->dns->authority($base);
        if ($authority['zone'] === '' || !$authority['local']) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = 'The DNS of this domain is not kept on this server, so the record has to be added where the DNS is managed.';

            return null;
        }
        try {
            $this->dns->place($authority['zone'], $host, $type, $domain->value);
        } catch (ProofException $e) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = $e->getMessage();

            return null;
        }
        $row['state'] = self::STATE_PLACED;

        return ['kind' => 'dns', 'zone' => $authority['zone'], 'host' => $host, 'type' => $type, 'value' => $domain->value];
    }

    /**
     * @param array<string,array<string,mixed>> $proofs
     * @param array<string,mixed>|null $proof
     * @return bool true when this proof was not known before
     */
    private function remember(array &$proofs, string $name, ?array $proof): bool
    {
        if ($proof === null) {
            return false;
        }
        $known = $proofs[$name] ?? [];
        unset($known['placed_at']);
        if ($known === $proof) {
            return false;
        }
        $proofs[$name] = $proof + ['placed_at' => time()];

        return true;
    }
}
