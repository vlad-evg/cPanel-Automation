<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\Token;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * Takes a token the customer pasted and makes it a certificate of this account:
 * checks the format, asks the Gateway what is behind it and saves a record.
 */
final class Redeemer
{
    public function __construct(private readonly Client $client, private readonly Environment $environment, private readonly AccountStore $store)
    {
    }

    /**
     * @return array{record:Record,snapshot:Snapshot,added:bool} added is false when the token was already here
     * @throws \SslPlugin\Gateway\InvalidTokenException the text is not a token
     * @throws \SslPlugin\Gateway\GatewayException      the Gateway refused it or could not be reached
     * @throws RedeemException                          the order behind it can no longer be used
     */
    public function redeem(string $pasted): array
    {
        $token    = Token::parse($pasted);
        $snapshot = Snapshot::fromGateway($this->client->details($token));

        if ($snapshot->stage === Snapshot::STAGE_ENDED) {
            throw new RedeemException('This certificate order was cancelled or has ended. Please ask your hosting provider for a new token.');
        }

        return $this->store->update(function (StoreData $data) use ($token, $snapshot): array {
            $record = $data->findByFingerprint($token->fingerprint());
            $added  = $record === null;
            if ($record === null) {
                $record              = Record::create();
                $record->token       = $token->value();
                $record->vendor      = $token->vendor();
                $record->environment = $this->environment->mode();
            }
            self::apply($record, $snapshot);
            $data->put($record);

            return ['record' => $record, 'snapshot' => $snapshot, 'added' => $added];
        });
    }

    /** Copies what the Gateway reported into the record. Used by every later status check as well. */
    public static function apply(Record $record, Snapshot $snapshot): void
    {
        $record->stage        = $snapshot->stage;
        $record->vendorStatus = $snapshot->vendorStatus;
        $record->checkedAt    = time();
        if ($snapshot->productId !== '') {
            $record->productId = $snapshot->productId;
        }
        if ($snapshot->orderRef !== '') {
            $record->orderRef = $snapshot->orderRef;
        }
        if ($snapshot->domains !== []) {
            $record->names = $snapshot->names();
        }
    }
}
