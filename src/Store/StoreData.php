<?php

declare(strict_types=1);

namespace SslPlugin\Store;

/**
 * The content of an account's store file while it is being read or changed.
 */
final class StoreData
{
    public const SCHEMA = 1;

    /** @var array<string,Record> */
    private array $records = [];

    /**
     * Keys and requests of certificates that were removed from the list. They stay known here until
     * cleanup has really deleted them from cPanel, so removing a certificate never strands a private key.
     * @var string[]
     */
    private array $releasedKeyIds = [];
    /** @var string[] */
    private array $releasedCsrIds = [];

    /** @var array<string,mixed> top-level fields of a newer schema-compatible version, kept as they are */
    private array $extra = [];

    /** the owner's choice for alert e-mails: off for this account, and an address other than the cPanel contact one */
    public bool $mailsOff = false;
    public string $mailTo = '';

    public function __construct(
        /** the server this store was last written on (see ServerId) */
        public string $serverId = '',
        public int $schema = self::SCHEMA,
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $schema = (int)($data['schema'] ?? 0);
        if ($schema < 1) {
            throw new StoreException('The certificate data of this account cannot be read (no version).', StoreException::CORRUPT);
        }
        if ($schema > self::SCHEMA) {
            throw new StoreException('The certificate data of this account was written by a newer version of the plugin.', StoreException::NEWER);
        }

        $store = new self((string)($data['server_id'] ?? ''), $schema);
        foreach ((array)($data['certificates'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') {
                $store->records[$row['id']] = Record::fromArray($row);
            }
        }
        $store->releasedKeyIds = array_values(array_map('strval', (array)($data['released_key_ids'] ?? [])));
        $store->releasedCsrIds = array_values(array_map('strval', (array)($data['released_csr_ids'] ?? [])));
        $mail = is_array($data['alert_mail'] ?? null) ? $data['alert_mail'] : [];
        $store->mailsOff = ($mail['off'] ?? false) === true;
        $store->mailTo   = is_string($mail['to'] ?? null) ? $mail['to'] : '';
        unset($data['schema'], $data['server_id'], $data['certificates'], $data['released_key_ids'], $data['released_csr_ids'], $data['alert_mail']);
        $store->extra = $data;

        return $store;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->extra + [
            'schema'       => self::SCHEMA,
            'server_id'    => $this->serverId,
            'certificates' => array_values(array_map(static fn (Record $r): array => $r->toArray(), $this->records)),
            'released_key_ids' => $this->releasedKeyIds,
            'released_csr_ids' => $this->releasedCsrIds,
        ] + ($this->mailsOff || $this->mailTo !== '' ? ['alert_mail' => ['off' => $this->mailsOff, 'to' => $this->mailTo]] : []);
    }

    /** @return Record[] */
    public function all(): array
    {
        return array_values($this->records);
    }

    public function get(string $id): ?Record
    {
        return $this->records[$id] ?? null;
    }

    public function findByFingerprint(string $fingerprint): ?Record
    {
        foreach ($this->records as $record) {
            if (hash_equals($record->tokenFingerprint(), $fingerprint)) {
                return $record;
            }
        }

        return null;
    }

    public function put(Record $record): void
    {
        if ($record->id === '') {
            throw new \InvalidArgumentException('A record needs an ID.');
        }
        $record->updatedAt          = time();
        $this->records[$record->id] = $record;
    }

    /** Takes the certificate off the list. Its keys and requests are handed to cleanup, not forgotten. */
    public function remove(string $id): void
    {
        $record = $this->records[$id] ?? null;
        if ($record === null) {
            return;
        }
        $this->releasedKeyIds = array_values(array_unique(array_merge($this->releasedKeyIds, $record->ownKeyIds)));
        $this->releasedCsrIds = array_values(array_unique(array_merge($this->releasedCsrIds, $record->ownCsrIds)));
        unset($this->records[$id]);
    }

    /** Every cPanel key the plugin created for this account and has not yet deleted. @return string[] */
    public function ownKeyIds(): array
    {
        $ids = $this->releasedKeyIds;
        foreach ($this->records as $record) {
            $ids = array_merge($ids, $record->ownKeyIds);
        }

        return array_values(array_unique($ids));
    }

    /** @return string[] */
    public function ownCsrIds(): array
    {
        $ids = $this->releasedCsrIds;
        foreach ($this->records as $record) {
            $ids = array_merge($ids, $record->ownCsrIds);
        }

        return array_values(array_unique($ids));
    }

    /** Requests a record still refers to. @return string[] */
    public function csrsInUse(): array
    {
        $ids = [];
        foreach ($this->records as $record) {
            if ($record->csrId !== '') {
                $ids[] = $record->csrId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Cleanup deleted these from cPanel: stop tracking them.
     *
     * @param string[] $keyIds
     * @param string[] $csrIds
     */
    public function forget(array $keyIds, array $csrIds): void
    {
        $this->releasedKeyIds = array_values(array_diff($this->releasedKeyIds, $keyIds));
        $this->releasedCsrIds = array_values(array_diff($this->releasedCsrIds, $csrIds));
        foreach ($this->records as $record) {
            $record->ownKeyIds = array_values(array_diff($record->ownKeyIds, $keyIds));
            $record->ownCsrIds = array_values(array_diff($record->ownCsrIds, $csrIds));
        }
    }

    /** Every cPanel key any record still needs. @return string[] */
    public function keysInUse(): array
    {
        $ids = [];
        foreach ($this->records as $record) {
            $ids = array_merge($ids, $record->keysInUse());
        }

        return array_values(array_unique($ids));
    }
}
