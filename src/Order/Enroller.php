<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\Token;
use SslPlugin\Panel\Keys;
use SslPlugin\Panel\LocalCsr;
use SslPlugin\Panel\PanelException;
use SslPlugin\Panel\PanelName;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Support\TraceId;

/**
 * Places the order behind a redeemed token: a new private key in cPanel, a request for it, and the
 * "complete order" call to the Gateway with the names, the proof method and the contact.
 *
 * Every step is written to the record BEFORE it runs. If the page dies half-way, the record says what was
 * being done and which key belongs to it, so nothing is repeated blindly and no key is left without an owner.
 */
final class Enroller
{
    public const OPERATION = 'enroll';

    public function __construct(private readonly Client $client, private readonly AccountStore $store, private readonly Keys $keys)
    {
    }

    /**
     * @throws EnrollException when the order could not be placed (message for the customer)
     */
    public function enroll(string $recordId, EnrollRequest $request): Record
    {
        $trace  = TraceId::current();
        $record = $this->change($recordId, static function (Record $r) use ($request, $trace): void {
            if ($r->stage !== Snapshot::STAGE_NEW) {
                throw new EnrollException('This certificate is already set up.');
            }
            if ($r->operation !== null && ($r->operation['name'] ?? '') === self::OPERATION && time() - (int)($r->operation['started_at'] ?? 0) < 300) {
                throw new EnrollException('This certificate is being set up right now. Please wait a few minutes before trying again.');
            }
            $r->begin(self::OPERATION, $trace, ['names' => $request->names(), 'key_type' => $request->keyType]);
            $r->lastError = '';
        });
        $token = Token::parse($record->token);

        // 1. key and request
        try {
            $key = $this->keys->newKey($request->keyType, $request->commonName);
            $this->change($recordId, static function (Record $r) use ($key): void {
                $r->ownsKey($key['id']);
                $r->operation['data']['key_id'] = $key['id'];
            });
            $csr = LocalCsr::build($this->keys->keyText($key['id']), $request->commonName);
        } catch (PanelException $e) {
            $this->change($recordId, static fn (Record $r) => $r->finish());
            throw new EnrollException(PanelName::get() . ' could not create the private key for this certificate. ' . $e->getMessage(), $trace);
        }

        // 2. the order
        try {
            $snapshot = Snapshot::fromGateway($this->client->complete($token, ['csr' => $csr] + $request->toGateway()));
        } catch (GatewayException $e) {
            $snapshot = $e->kind === GatewayException::KIND_NO_ANSWER ? $this->lookAgain($token) : null;
            if ($snapshot === null) {
                if ($e->kind === GatewayException::KIND_NO_ANSWER) {
                    // sent, no answer, and a second look could not tell: the step stays open and is checked later
                    throw new EnrollException(
                        'The order was sent, but no confirmation came back. Please do not send it again: open this certificate in a few minutes to see whether it was placed.',
                        $trace,
                        true,
                    );
                }
                // a clear "no": nothing was placed. The key is no longer needed and goes with the next cleanup.
                $this->change($recordId, static fn (Record $r) => $r->finish());
                throw new EnrollException($e->getMessage(), strtoupper($e->kind) . ($e->httpCode ? '-' . $e->httpCode : '') . ' · ' . $trace);
            }
        } catch (\UnexpectedValueException $e) {
            $snapshot = $this->lookAgain($token);
            if ($snapshot === null) {
                throw new EnrollException('The order was sent, but the answer could not be read. Open this certificate in a few minutes to see whether it was placed.', $trace, true);
            }
        }

        // 3. done: the record now carries the key, the names and what the Gateway reported
        return $this->change($recordId, static function (Record $r) use ($key, $request, $snapshot): void {
            $r->keyId   = $key['id'];
            $r->keyType = $key['type'];
            $r->names   = $request->names();
            $r->choices = $request->choices();
            Redeemer::apply($r, $snapshot);
            if ($r->stage === Snapshot::STAGE_NEW) {
                // accepted, but the answer does not list the names yet: it is with the authority all the same
                $r->stage = Snapshot::STAGE_PENDING;
                $r->names = $request->names();
            }
            $r->finish();
        });
    }

    /**
     * Settles a set-up that was interrupted or never confirmed: asks the Gateway whether the order was placed.
     * Returns the record as it stands afterwards. Safe to call at any time.
     */
    public function settle(string $recordId): ?Record
    {
        $record = $this->store->read()->get($recordId);
        if ($record === null || ($record->operation['name'] ?? '') !== self::OPERATION) {
            return $record;
        }
        $snapshot = $this->lookAgain(Token::parse($record->token), false);
        if ($snapshot === null) {
            return $record; // still unknown: leave the step open
        }

        return $this->change($recordId, static function (Record $r) use ($snapshot): void {
            if ($snapshot->stage !== Snapshot::STAGE_NEW) {
                $r->keyId   = (string)($r->operation['data']['key_id'] ?? $r->keyId);
                $r->keyType = (string)($r->operation['data']['key_type'] ?? $r->keyType);
                Redeemer::apply($r, $snapshot);
                $r->finish();
            } elseif (time() - (int)($r->operation['started_at'] ?? 0) >= 300) {
                // five minutes on and the order is still empty: it was not placed
                Redeemer::apply($r, $snapshot);
                $r->finish();
            }
        });
    }

    /** The order as the Gateway shows it now, or null when it is not placed (or, with $onlyPlaced off, not readable). */
    private function lookAgain(Token $token, bool $onlyPlaced = true): ?Snapshot
    {
        try {
            $snapshot = Snapshot::fromGateway($this->client->details($token));
        } catch (GatewayException | \UnexpectedValueException $e) {
            return null;
        }

        return $onlyPlaced && $snapshot->stage === Snapshot::STAGE_NEW ? null : $snapshot;
    }

    /** @param callable(Record):void $change */
    private function change(string $recordId, callable $change): Record
    {
        return $this->store->update(static function (StoreData $data) use ($recordId, $change): Record {
            $record = $data->get($recordId);
            if ($record === null) {
                throw new EnrollException('That certificate is no longer on your list.');
            }
            $change($record);
            $data->put($record);

            return $record;
        });
    }
}
