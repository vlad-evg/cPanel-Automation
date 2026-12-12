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
    /**
     * A file or a DNS record is the first way to prove a name. A DNS proof that has not got through after this
     * long is changed to an approval e-mail by the background job, once per name; the owner is told by e-mail.
     */
    public const DNS_TO_EMAIL_AFTER          = 8 * 3600;
    public const WILDCARD_DNS_TO_EMAIL_AFTER = 65 * 60;
    /** a refused change to e-mail is not tried again sooner than this */
    public const EMAIL_RETRY = 3600;
    /**
     * A name that waits this long for a file or record the authority never handed out (seen at one certificate authority for a
     * name added by a replacement) is asked for the same way once more by the background job, which brings it.
     */
    public const DETAILS_AFTER = 600;
    /** the mailbox the approval e-mail goes to when the plugin changes the way by itself */
    public const FALLBACK_BOX = 'admin';
    private const CHANGED_NOTE = 'The DNS record was not confirmed in time, so we changed the way to an approval e-mail.';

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
        /** the hosting provider's waiting times; without it the defaults below apply */
        private readonly ?\SslPlugin\Config $config = null,
    ) {
    }

    /**
     * @param bool $ask the customer pressed "check again": ask the authority even when nothing new was placed
     * @param bool $fallback the background job: a DNS proof that waited too long is changed to an approval e-mail
     * @return array{names:array<int,array<string,mixed>>,asked:bool,note:string}
     */
    public function prove(string $recordId, Snapshot $snapshot, bool $ask = false, bool $fallback = false): array
    {
        $record = $this->store->read()->get($recordId);
        if ($record === null || $snapshot->stage !== Snapshot::STAGE_PENDING) {
            return ['names' => [], 'asked' => false, 'note' => ''];
        }
        $proofs  = $record->proofs ?? [];
        $waits   = $record->waits ?? [];
        $mailed  = $record->mailed ?? [];
        $now     = time();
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
                if (isset($mailed[$domain->name]) && ($domain->email === '' || $domain->email === ($mailed[$domain->name]['to'] ?? ''))) {
                    $row['note'] = self::CHANGED_NOTE;
                }
            } elseif ($domain->method === DomainState::METHOD_DNS && $fallback && ($to = $this->toEmail($record, $domain, $waits, $mailed, $now)) !== '') {
                $row['method'] = DomainState::METHOD_EMAIL;
                $row['state']  = self::STATE_EMAIL;
                $row['email']  = $to;
                $row['note']   = self::CHANGED_NOTE;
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
            // since when this name has been waiting for a file or a DNS proof
            $way = $row['method'] === DomainState::METHOD_DNS ? 'dns' : ($row['method'] === DomainState::METHOD_HTTP || $row['method'] === DomainState::METHOD_HTTPS ? 'http' : '');
            if ($way === '' || $row['state'] === self::STATE_PROVEN || $row['state'] === self::STATE_EMAIL) {
                unset($waits[$domain->name]);
            } elseif (($waits[$domain->name]['method'] ?? '') !== $way) {
                $waits[$domain->name] = ['method' => $way, 'since' => $now];
            }
            if ($fallback && $way !== '' && $row['state'] === self::STATE_WAITING && !$domain->isValidated()
                && ($way === 'http' ? $domain->fileName === '' || $domain->value === '' : $domain->value === '')
                && !isset($waits[$domain->name]['asked'])
                && $now - (int)($waits[$domain->name]['since'] ?? $now) >= self::DETAILS_AFTER) {
                $waits[$domain->name]['asked'] = $now; // once per name and way, refused or not
                try {
                    $this->client->changeValidation(Token::parse($record->token), $domain->name, $domain->method);
                } catch (GatewayException $e) {
                    // the customer can still choose another way on the page
                }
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

        $waits = array_intersect_key($waits, array_flip(array_map(static fn (DomainState $d): string => $d->name, $snapshot->domains)));
        if ($fresh || $last !== $record->recheckedAt || ($record->proofs ?? []) !== $proofs || ($record->waits ?? []) !== $waits || ($record->mailed ?? []) !== $mailed) {
            $this->store->update(static function (StoreData $data) use ($recordId, $proofs, $last, $waits, $mailed): void {
                $current = $data->get($recordId);
                if ($current !== null) {
                    $current->proofs      = $proofs === [] ? null : $proofs;
                    $current->waits       = $waits === [] ? null : $waits;
                    $current->mailed      = $mailed === [] ? null : $mailed;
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
     * Changes a name whose DNS proof has waited too long to an approval e-mail. Once per name: a customer who
     * goes back to a DNS record afterwards is left alone.
     *
     * @param array<string,array<string,mixed>> $waits
     * @param array<string,array<string,mixed>> $mailed
     * @return string the address the approval e-mail goes to, '' when nothing was changed
     */
    private function toEmail(Record $record, DomainState $domain, array &$waits, array &$mailed, int $now): string
    {
        $name  = $domain->name;
        $wait  = $waits[$name] ?? null;
        $limit = str_starts_with($name, '*.')
            ? ($this->config?->wildcardDnsToEmailAfter() ?? self::WILDCARD_DNS_TO_EMAIL_AFTER)
            : ($this->config?->dnsToEmailAfter() ?? self::DNS_TO_EMAIL_AFTER);
        if ($limit <= 0 || isset($mailed[$name]) || !is_array($wait) || ($wait['method'] ?? '') !== 'dns' || $now - (int)($wait['since'] ?? $now) < $limit
            || $now - (int)($wait['tried_at'] ?? 0) < self::EMAIL_RETRY) {
            return '';
        }
        $waits[$name]['tried_at'] = $now;
        try {
            $wildcard = str_starts_with($name, '*.');
            $zone     = $wildcard || $this->domains->owner($name) !== null ? (string)($this->dns->authority($wildcard ? substr($name, 2) : $name)['zone'] ?? '') : '';
            $all      = Approvers::of($name, $zone);
            if ($all === []) {
                return '';
            }
            // the shortest domain on the list: the domain itself, where such a mailbox is most likely to exist
            $to = self::FALLBACK_BOX . substr((string)end($all), (int)strpos((string)end($all), '@'));
            $this->client->changeValidation(Token::parse($record->token), $name, $to);
        } catch (GatewayException | \SslPlugin\Gateway\InvalidTokenException | \SslPlugin\Panel\PanelException $e) {
            return ''; // tried again in an hour; the DNS proof stays as it is meanwhile
        }
        $mailed[$name] = ['to' => $to, 'at' => $now];

        return $to;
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
            if ($authority['zone'] !== '' && ($authority['mirror'] ?? false) === true) {
                // other name servers answer, but the panel keeps a zone they may take their records from
                try {
                    $this->dns->place($authority['zone'], $host, $type, $domain->value);
                } catch (ProofException $e) {
                    return null;
                }
                $row['note'] = 'The record was added to the DNS zone on this server. Other name servers answer for this domain: if they do not take their records from this server, add the record where the DNS is managed too.';

                return ['kind' => 'dns', 'zone' => $authority['zone'], 'host' => $host, 'type' => $type, 'value' => $domain->value];
            }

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
