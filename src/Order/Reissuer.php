<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\Token;
use SslPlugin\Panel\Keys;
use SslPlugin\Panel\KeyTypes;
use SslPlugin\Panel\LocalCsr;
use SslPlugin\Panel\PanelException;
use SslPlugin\Panel\PanelName;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Support\TraceId;

/**
 * Replaces a certificate before it expires: a NEW private key and request every time, the reissue call, and
 * from there the same road as a first order (proof of ownership, then install).
 *
 * The certificate that is installed stays installed, with its own key, until the new one is issued and the
 * installer has seen the website serve it. The record keeps both keys meanwhile: `installed.key_id` is the one
 * in use, `keyId` the one the next certificate is made for.
 *
 * Every step is written to the record BEFORE it runs. An open step is always settled (was the request placed
 * or not?) before anything new is sent, so a crash can never lead to two reissues of one order.
 */
final class Reissuer
{
    public const OPERATION = 'reissue';
    /** a certificate is replaced when a third of its lifetime is left, but never earlier than this many days before it ends */
    public const MAX_DAYS_BEFORE = 30;
    /** an open step younger than this is taken as still running */
    public const RUNNING_FOR = 300;
    /** waiting time after the 1st, 2nd, 3rd... failed attempt in a row (seconds); the last one repeats */
    public const BACKOFF = [3600, 4 * 3600, 12 * 3600, 86400];

    public function __construct(private readonly Client $client, private readonly AccountStore $store, private readonly Keys $keys)
    {
    }

    /** The moment from which the installed certificate should be replaced; 0 when nothing is installed. */
    public static function dueFrom(Record $record): int
    {
        $from = (int)($record->installed['not_before'] ?? 0);
        $to   = (int)($record->installed['not_after'] ?? 0);
        if ($record->installed === null || $to <= 0 || $to <= $from) {
            return 0;
        }

        return $to - min(intdiv($to - $from, 3), self::MAX_DAYS_BEFORE * 86400);
    }

    /**
     * True when the plugin should start a replacement on its own now: the installed certificate is the latest
     * one of the order, it is close to its end, nothing else is running, and the last failure is long enough ago.
     */
    public static function due(Record $record, ?int $now = null): bool
    {
        $now = $now ?? time();
        if ($record->stage !== Snapshot::STAGE_ISSUED || $record->installed === null) {
            return false;
        }
        if ($record->foreign !== null || $record->manage === 'elsewhere' || $record->unseenSince > 0) {
            return false; // replaced somewhere else: never automatic, the owner decides
        }
        if (Renewal::retired($record) || Renewal::lastCertificate($record)) {
            // a newer order took over, or this certificate already runs to the end of the order: a replacement
            // could not last a day longer, so the next step is a renewal by the customer, not a reissue
            return false;
        }
        if ($record->operation !== null && (($record->operation['name'] ?? '') === self::OPERATION || $now - (int)($record->operation['started_at'] ?? 0) < self::RUNNING_FOR)) {
            return false; // an open replacement is settled first; anything else that just started is left alone
        }
        if ($record->keyId === '' || $record->keyId !== (string)($record->installed['key_id'] ?? '')) {
            return false; // a newer certificate is already waiting to be installed
        }
        $from = self::dueFrom($record);

        return $from > 0 && $now >= $from && $now >= self::nextTry($record);
    }

    /** True when a replacement can be started by hand: an installed, current certificate and nothing else going on. */
    public static function possible(Record $record): bool
    {
        if ($record->stage !== Snapshot::STAGE_ISSUED || $record->operation !== null || Renewal::retired($record)) {
            return false;
        }
        if ($record->foreign !== null || $record->manage === 'elsewhere') {
            return true; // taking over a certificate that was replaced somewhere else
        }

        return $record->installed !== null && $record->keyId !== '' && $record->keyId === (string)($record->installed['key_id'] ?? '');
    }

    /** When the next automatic attempt may run after failures; 0 when there were none. */
    public static function nextTry(Record $record): int
    {
        if ($record->reissueFailures <= 0) {
            return 0;
        }

        return $record->reissueTriedAt + self::BACKOFF[min($record->reissueFailures, count(self::BACKOFF)) - 1];
    }

    /**
     * Starts a replacement. Returns the record once the request is with the certificate authority.
     *
     * @param string[]|null $extra the extra names the new certificate gets (the main name stays); null = the same names as now
     * @param string[] $dns names to prove with a DNS record (names new to the certificate; the others keep their method)
     * @throws ReissueException when it could not be started (message for the customer; failures are counted in the record)
     */
    public function reissue(string $recordId, ?array $extra = null, array $dns = []): Record
    {
        $trace  = TraceId::current();
        $record = $this->store->read()->get($recordId);
        if ($record === null) {
            throw new ReissueException('That certificate is no longer on your list.');
        }
        if (($record->operation['name'] ?? '') === self::OPERATION) {
            // never a second request while the first is not accounted for
            $record = $this->settle($recordId) ?? $record;
            if ($record->operation !== null) {
                throw new ReissueException('A replacement was already requested and has not been confirmed yet. It is checked again automatically.', $trace, true);
            }
            if ($record->stage !== Snapshot::STAGE_ISSUED || ($record->installed !== null && $record->keyId !== (string)($record->installed['key_id'] ?? ''))) {
                return $record; // the earlier request turned out to be placed
            }
        }
        $token = Token::parse($record->token);

        // what is on the order now: read before anything is created, so a Gateway that is down costs nothing
        try {
            $before = Snapshot::fromGateway($this->client->details($token));
        } catch (GatewayException $e) {
            throw new ReissueException($e->getMessage(), strtoupper($e->kind) . ' · ' . $trace);
        } catch (\UnexpectedValueException $e) {
            throw new ReissueException('The current state of the order could not be read.', $trace);
        }
        if ($before->stage !== Snapshot::STAGE_ISSUED) {
            $this->change($recordId, static fn (Record $r) => Redeemer::apply($r, $before));
            throw new ReissueException($before->reissuePending()
                ? 'A replacement is already being issued for this order.'
                : 'This order has no issued certificate to replace.');
        }
        $names = $before->names() !== [] ? $before->names() : $record->names;
        if ($names === []) {
            throw new ReissueException('The names of this certificate are not known, so it cannot be replaced from here.');
        }
        $names = self::ordered($names, strtolower((string)($record->installed['names'][0] ?? '')));
        $keyType = in_array($record->keyType, KeyTypes::ALL, true) ? $record->keyType : KeyTypes::DEFAULT;
        // the names afterwards: the main name never changes, the extra names are the customer's new choice
        $current = array_slice($names, 1);
        $wanted  = $extra === null ? $current : array_values(array_diff(array_unique(array_map('strtolower', $extra)), [$names[0]]));
        $changed = $extra !== null && (array_diff($wanted, $current) !== [] || array_diff($current, $wanted) !== []);
        $after   = array_merge([$names[0]], $wanted);

        $this->change($recordId, static function (Record $r) use ($trace, $after, $keyType): void {
            if ($r->operation !== null && time() - (int)($r->operation['started_at'] ?? 0) < self::RUNNING_FOR) {
                throw new ReissueException('This certificate is being worked on right now. Please try again in a few minutes.');
            }
            $r->begin(self::OPERATION, $trace, ['names' => $after, 'key_type' => $keyType]);
            $r->reissueTriedAt = time();
        });

        // 1. a new key and request; the installed certificate keeps its own key
        try {
            $key = $this->keys->newKey($keyType, $names[0]);
            $this->change($recordId, static function (Record $r) use ($key): void {
                $r->ownsKey($key['id']);
                $r->operation['data']['key_id'] = $key['id'];
            });
            $csr = LocalCsr::build($this->keys->keyText($key['id']), $names[0]);
        } catch (PanelException | \InvalidArgumentException $e) {
            throw $this->fail($recordId, new ReissueException(PanelName::get() . ' could not create the private key for the new certificate. ' . $e->getMessage(), PanelName::tag() . ' · ' . $trace));
        }

        // 2. the request. The names: what is on the certificate now and the full list afterwards. A name new to
        //    the certificate is proven with a file, or a DNS record where asked (and always for a wildcard).
        $methodOf = static function (string $name) use ($before, $current, $dns): string {
            if ($name !== '' && !in_array($name, $current, true) && $before->domain($name) === null) {
                return str_starts_with($name, '*.') || in_array($name, $dns, true) ? DomainState::METHOD_DNS : DomainState::METHOD_HTTP;
            }

            return self::method($before->domain($name), $name);
        };
        $existing = $submitted = [];
        foreach ($current as $name) {
            $existing[] = ['name' => $name, 'validation_method' => self::method($before->domain($name), $name)];
        }
        foreach ($wanted as $name) {
            $submitted[] = ['name' => $name, 'validation_method' => $methodOf($name)];
        }
        $body = [
            'csr'                         => $csr,
            'common_name'                 => ['name' => $names[0], 'validation_method' => self::method($before->domain($names[0]), $names[0])],
            'existing_alternative_names'  => $existing,
            'submitted_alternative_names' => $submitted,
        ];
        try {
            $this->client->reissue($token, $body);
        } catch (GatewayException $e) {
            if ($e->kind === GatewayException::KIND_NO_ANSWER) {
                // sent, no answer: the step stays open and is settled before anything else happens
                $settled = $this->settle($recordId);
                if ($settled !== null && $settled->operation === null && $settled->keyId === $key['id']) {
                    return $settled;
                }
                throw new ReissueException('The request for a new certificate was sent, but no confirmation came back. It is checked again automatically; nothing is sent twice.', $trace, true);
            }
            // a clear "no": nothing was placed. The new key is no longer needed and goes with the next cleanup.
            throw $this->fail($recordId, new ReissueException(
                // "tried again automatically" (the general text) is not true for a replacement asked for by hand
                'A new certificate could not be requested. ' . ($e->kind === GatewayException::KIND_UNAVAILABLE
                    ? 'The certificate service did not accept the request right now; nothing was changed. Please try again later.'
                    : $e->getMessage()),
                strtoupper($e->kind) . ($e->httpCode ? '-' . $e->httpCode : '') . ' · ' . $trace,
            ));
        }

        // 3. placed: from now on the new key is the one the order's next certificate belongs to
        $look   = $this->look($token);
        $record = $this->change($recordId, static function (Record $r) use ($key, $look, $changed, $after, $wanted): void {
            self::adopt($r, (string)$key['id'], (string)$key['type']);
            if ($changed) {
                $r->names = $after;
                if (is_array($r->choices)) {
                    $r->choices['more'] = $wanted; // a later renewal form starts from the new names
                }
            }
            // right after the request the Gateway may show the order without its names for a moment
            if ($look !== null && $look->stage !== Snapshot::STAGE_NEW) {
                Redeemer::apply($r, $look);
            } else {
                $r->stage        = Snapshot::STAGE_PENDING;
                $r->vendorStatus = 'reissuepending';
            }
        });

        return $record;
    }

    /**
     * Accounts for a replacement that was sent but never confirmed: placed (the new key takes over) or not
     * (the step is closed and counted as a failure). While that cannot be told, the step stays open.
     * Safe to call at any time.
     */
    public function settle(string $recordId): ?Record
    {
        $record = $this->store->read()->get($recordId);
        if ($record === null || ($record->operation['name'] ?? '') !== self::OPERATION) {
            return $record;
        }
        $newKey  = (string)($record->operation['data']['key_id'] ?? '');
        $keyType = (string)($record->operation['data']['key_type'] ?? $record->keyType);
        $age     = time() - (int)($record->operation['started_at'] ?? 0);
        if ($newKey === '') {
            // it stopped before a key existed, so nothing was sent
            return $age < self::RUNNING_FOR ? $record : $this->change($recordId, static fn (Record $r) => self::close($r));
        }
        $token    = Token::parse($record->token);
        $snapshot = $this->look($token);
        if ($snapshot === null) {
            return $record;
        }

        // an order that had a certificate and is waiting again can only be waiting for its replacement;
        // one seller says so in words ("reissue pending"), the other just reports the order as pending
        $placed = $snapshot->reissuePending() || $snapshot->stage === Snapshot::STAGE_PENDING;
        if (!$placed && $snapshot->stage === Snapshot::STAGE_ISSUED) {
            // a fast authority may have issued already: the certificate then belongs to the new key
            try {
                CertBundle::fromFiles((array)($this->client->files($token)['files'] ?? []), $this->keys->keyText($newKey));
                $placed = true;
            } catch (InstallException $e) {
                // issued for another key: it is still the old certificate
            } catch (GatewayException | PanelException $e) {
                return $record; // cannot tell now
            }
        }

        return $this->change($recordId, static function (Record $r) use ($placed, $snapshot, $newKey, $keyType, $age): void {
            if ($placed) {
                self::adopt($r, $newKey, $keyType);
                Redeemer::apply($r, $snapshot);
            } elseif ($snapshot->stage === Snapshot::STAGE_ENDED || $age >= self::RUNNING_FOR) {
                Redeemer::apply($r, $snapshot);
                self::close($r);
            }
        });
    }

    /**
     * The names as the request needs them: the certificate's main name first (the Gateway may list them in another
     * order), and without the "www." twin a single-name product adds on its own. That twin is not an extra name of
     * the order, and sending it as one makes the request fail ("count of names exceeded").
     *
     * @param string[] $names
     * @return string[]
     */
    public static function ordered(array $names, string $main): array
    {
        $names = array_values(array_unique(array_map('strtolower', $names)));
        if ($main !== '' && in_array($main, $names, true)) {
            $names = array_merge([$main], array_values(array_diff($names, [$main])));
        }
        if (count($names) === 2) {
            $twin = str_starts_with($names[0], 'www.') ? substr($names[0], 4) : 'www.' . $names[0];
            if ($names[1] === $twin) {
                // the shorter one is what was ordered unless the certificate itself says otherwise
                return [$main === $names[0] || $main === $names[1] ? $main : (strlen($names[0]) < strlen($names[1]) ? $names[0] : $names[1])];
            }
        }

        return $names;
    }

    /** The method one name is validated with again: the one it has now, a DNS record for a wildcard, else a file. */
    private static function method(?DomainState $state, string $name): string
    {
        if (str_starts_with($name, '*.')) {
            return DomainState::METHOD_DNS;
        }
        if ($state !== null && $state->method === DomainState::METHOD_EMAIL) {
            return $state->email !== '' ? $state->email : DomainState::METHOD_EMAIL;
        }

        return $state !== null && $state->method !== '' ? $state->method : DomainState::METHOD_HTTP;
    }

    private static function adopt(Record $r, string $keyId, string $keyType): void
    {
        $r->keyId           = $keyId;
        $r->keyType         = $keyType;
        $r->foreign         = null; // from here on the order's certificate is made for a key of this server
        $r->manage          = '';
        $r->unseenSince     = 0;
        $r->reissueFailures = 0;
        $r->recheckedAt     = 0;
        $r->installTriedAt  = 0;
        $r->lastError       = '';
        $r->finish();
    }

    /** Closes a step that placed nothing and counts it, so the next automatic attempt waits longer. */
    private static function close(Record $r, string $why = ''): void
    {
        $r->reissueFailures++;
        $r->reissueTriedAt = time();
        if ($why !== '') {
            $r->lastError = $why;
        }
        $r->finish();
    }

    private function fail(string $recordId, ReissueException $e): ReissueException
    {
        $this->change($recordId, static fn (Record $r) => self::close($r, $e->getMessage()));

        return $e;
    }

    private function look(Token $token): ?Snapshot
    {
        try {
            return Snapshot::fromGateway($this->client->details($token));
        } catch (GatewayException | \UnexpectedValueException $e) {
            return null;
        }
    }

    /** @param callable(Record):void $change */
    private function change(string $recordId, callable $change): Record
    {
        return $this->store->update(static function (StoreData $data) use ($recordId, $change): Record {
            $record = $data->get($recordId);
            if ($record === null) {
                throw new ReissueException('That certificate is no longer on your list.');
            }
            $change($record);
            $data->put($record);

            return $record;
        });
    }
}
