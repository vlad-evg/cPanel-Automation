<?php

declare(strict_types=1);

namespace SslPlugin\Store;

/**
 * One certificate order the account manages with the plugin: its token, what was last seen at the Gateway,
 * which cPanel key belongs to it and what is installed.
 *
 * The private key itself is never kept here; it stays in cPanel's own SSL storage and is referred to by its ID.
 */
final class Record
{
    public string $id = '';
    /** the whole token; the store file is readable by the account only */
    public string $token = '';
    public string $vendor = '';
    /** production or sandbox, fixed when the token was added */
    public string $environment = '';
    public string $productId = '';
    public string $orderRef = '';
    /** Snapshot::STAGE_* as last seen */
    public string $stage = '';
    public string $vendorStatus = '';
    /** names on the order, the first is the common name @var string[] */
    public array $names = [];

    /** cPanel ID and type of the key the order's latest request or certificate uses (during a replacement: the new one) */
    public string $keyId = '';
    public string $keyType = '';
    public string $csrId = '';
    /** every cPanel key and CSR this record created, so cleanup only ever touches our own @var string[] */
    public array $ownKeyIds = [];
    /** @var string[] */
    public array $ownCsrIds = [];

    /**
     * The step that is running, written BEFORE the call that changes something at the Gateway or in cPanel,
     * so an interrupted run can be continued or rolled back: {name, started_at, trace_id, data}.
     * @var array<string,mixed>|null
     */
    public ?array $operation = null;

    /**
     * The certificate now installed by the plugin: {serial, not_before, not_after, names, key_id, installed_at}.
     * @var array<string,mixed>|null
     */
    public ?array $installed = null;

    /**
     * Proofs of ownership the plugin placed and has to take away again, by name:
     * {kind:file, path} or {kind:dns, zone, host, type, value}, each with placed_at.
     * @var array<string,array<string,mixed>>|null
     */
    public ?array $proofs = null;
    /** when the certificate authority was last asked to check the proofs */
    public int $recheckedAt = 0;
    /** when an install was last tried, so a failing one is not repeated on every run */
    public int $installTriedAt = 0;
    /** when a replacement (reissue) was last started, and how many attempts in a row placed nothing */
    public int $reissueTriedAt = 0;
    public int $reissueFailures = 0;

    /**
     * Since when a certificate may be waiting that the plugin has not looked at: issued without a request
     * from here, or the account was moved. 0 = nothing to look at.
     */
    public int $unseenSince = 0;
    /**
     * Since when the certificate is off every website because its websites left the account (0 = not the case).
     * It was installed before, so when a website returns it comes back like any later install: never over
     * another certificate that took the website in the meantime.
     */
    public int $lostSitesAt = 0;
    /**
     * Set when the order's current certificate was issued for a private key this server does not have
     * (replaced somewhere else): {seen_at}. Nothing automatic happens with it until the owner decides.
     * @var array<string,mixed>|null
     */
    public ?array $foreign = null;
    /** when the order's certificate files were last downloaded and compared with what is installed */
    public int $filesSeenAt = 0;
    /** '' = the plugin replaces the certificate itself; 'elsewhere' = another system does, this server only installs */
    public string $manage = '';

    /** when the order (the paid period) ends, as the Gateway reports it; 0 = not known yet */
    public int $orderEndsAt = 0;
    /** ID of the record this one renews: a new token for a website that already has a certificate from an earlier order */
    public string $renews = '';
    /** ID of the record that renewed this one and is installed: this record is retired, nothing is done for it any more */
    public string $replacedBy = '';

    /**
     * Websites this certificate was on that use another, valid certificate now (put there in the panel after
     * this one). They are left alone until the owner asks to put this certificate back.
     *
     * @var array<string,array{fingerprint:string,issuer:string,not_after:int,seen_at:int}>|null
     */
    public ?array $away = null;
    /**
     * What was chosen when the order was set up, kept to fill in the form of its renewal:
     * {domain, wildcard, more, key_type, proof, contact{first_name, last_name, email, phone}}.
     * @var array<string,mixed>|null
     */
    public ?array $choices = null;
    /** extra names the order includes, as the Gateway last said: {single, wildcard}; null = not known (older records) @var array<string,int>|null */
    public ?array $san = null;
    /** the period the order was bought for, in months, as the Gateway last said; 0 = not known */
    public int $termMonths = 0;

    /** since when the order has been waiting at the certificate authority (0 = it is not waiting) */
    public int $pendingSince = 0;
    /** names still waiting for a file or DNS proof: name => {method, since, tried_at?} @var array<string,array<string,mixed>>|null */
    public ?array $waits = null;
    /** names switched to an approval e-mail because their DNS proof did not get through: name => {to, at} @var array<string,array<string,mixed>>|null */
    public ?array $mailed = null;
    /** since when lastError has been set without a break (0 = no problem); kept by the alerts */
    public int $problemSince = 0;
    /** e-mail alerts already sent, by occasion key => when @var array<string,int>|null */
    public ?array $alerts = null;

    public int $createdAt = 0;
    public int $updatedAt = 0;
    public int $checkedAt = 0;
    /** last failure in customer wording, '' when the last run went well */
    public string $lastError = '';

    /** fields written by a newer plugin version, kept as they are @var array<string,mixed> */
    private array $extra = [];

    private const MAP = [
        'id' => 'id', 'token' => 'token', 'vendor' => 'vendor', 'environment' => 'environment',
        'product_id' => 'productId', 'order_ref' => 'orderRef', 'stage' => 'stage', 'vendor_status' => 'vendorStatus',
        'names' => 'names', 'key_id' => 'keyId', 'key_type' => 'keyType', 'csr_id' => 'csrId',
        'own_key_ids' => 'ownKeyIds', 'own_csr_ids' => 'ownCsrIds', 'operation' => 'operation', 'installed' => 'installed',
        'proofs' => 'proofs', 'rechecked_at' => 'recheckedAt', 'install_tried_at' => 'installTriedAt',
        'reissue_tried_at' => 'reissueTriedAt', 'reissue_failures' => 'reissueFailures',
        'unseen_since' => 'unseenSince', 'lost_sites_at' => 'lostSitesAt', 'files_seen_at' => 'filesSeenAt', 'foreign' => 'foreign', 'manage' => 'manage',
        'order_ends_at' => 'orderEndsAt', 'renews' => 'renews', 'replaced_by' => 'replacedBy', 'away' => 'away', 'choices' => 'choices', 'san' => 'san', 'term_months' => 'termMonths',
        'pending_since' => 'pendingSince', 'waits' => 'waits', 'mailed' => 'mailed', 'problem_since' => 'problemSince', 'alerts' => 'alerts',
        'created_at' => 'createdAt', 'updated_at' => 'updatedAt', 'checked_at' => 'checkedAt', 'last_error' => 'lastError',
    ];

    public static function create(): self
    {
        $record            = new self();
        $record->id        = bin2hex(random_bytes(8));
        $record->createdAt = time();

        return $record;
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $record = new self();
        foreach ($data as $key => $value) {
            $property = self::MAP[$key] ?? null;
            if ($property === null) {
                $record->extra[$key] = $value;
                continue;
            }
            $current = $record->$property;
            if (is_string($current)) {
                $record->$property = is_scalar($value) ? (string)$value : '';
            } elseif (is_int($current)) {
                $record->$property = (int)$value;
            } elseif (is_array($current)) {
                $record->$property = is_array($value) ? array_values(array_map('strval', $value)) : [];
            } else {
                $record->$property = is_array($value) ? $value : null;
            }
        }

        return $record;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $data = $this->extra;
        foreach (self::MAP as $key => $property) {
            $data[$key] = $this->$property;
        }

        return $data;
    }

    /** Short hash of the token: finds a record by token without comparing the secret in the open. */
    public function tokenFingerprint(): string
    {
        return substr(hash('sha256', $this->token), 0, 16);
    }

    public function ownsKey(string $keyId): void
    {
        if ($keyId !== '' && !in_array($keyId, $this->ownKeyIds, true)) {
            $this->ownKeyIds[] = $keyId;
        }
    }

    public function ownsCsr(string $csrId): void
    {
        if ($csrId !== '' && !in_array($csrId, $this->ownCsrIds, true)) {
            $this->ownCsrIds[] = $csrId;
        }
    }

    /** Keys that must be kept: the one in use now and the one of the installed certificate. @return string[] */
    public function keysInUse(): array
    {
        $ids = [$this->keyId, (string)($this->installed['key_id'] ?? ''), (string)($this->operation['data']['key_id'] ?? '')];

        return array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
    }

    /** @param array<string,mixed> $data */
    public function begin(string $name, string $traceId, array $data = []): void
    {
        $this->operation = ['name' => $name, 'started_at' => time(), 'trace_id' => $traceId, 'data' => $data];
    }

    public function finish(): void
    {
        $this->operation = null;
    }
}
