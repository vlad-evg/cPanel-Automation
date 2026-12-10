<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/**
 * What the Gateway says about the order behind a token, reduced to what the plugin uses.
 *
 * The amount the seller paid is in the Gateway's answer too (tracker G15). It is dropped here on purpose:
 * it is the hosting provider's cost and must never reach the account's files or pages.
 */
final class Snapshot
{
    /** the order is paid but nobody has sent the names and the CSR yet */
    public const STAGE_NEW = 'new';
    /** sent to the CA, waiting for validation or issuance (also while a reissue is running) */
    public const STAGE_PENDING = 'pending';
    /** a certificate is issued and can be downloaded */
    public const STAGE_ISSUED = 'issued';
    /** cancelled, refunded, rejected, revoked or expired: nothing more can be done with this token */
    public const STAGE_ENDED = 'ended';
    public const STAGE_UNKNOWN = 'unknown';

    private const ENDED  = ['cancelled', 'canceled', 'refunded', 'rejected', 'revoked', 'expired', 'declined', 'failed'];
    private const ISSUED = ['active', 'issued', 'valid', 'completed'];
    private const OPEN   = ['pending', 'processing', 'incomplete', 'new', 'awaiting', 'unpaid'];

    /** @param DomainState[] $domains */
    public function __construct(
        public readonly string $stage,
        /** the Gateway's order status word, lower case */
        public readonly string $status,
        /** the CA-side status as the Gateway passes it on, lower case (may be a sentence) */
        public readonly string $vendorStatus,
        public readonly string $productId,
        /** order number at the seller, for support talk only */
        public readonly string $orderRef,
        public readonly array $domains,
        /** when the order (the paid period) ends, 0 when the Gateway does not say; known once a certificate is issued */
        public readonly int $orderEnds = 0,
        /**
         * Extra names bought with the order, besides the main name: {single, wildcard}. Both sellers send a "san" block
         * only for multi-name products, so an order item without one includes no extra names (0 / 0). Null when the
         * answer has no order item to tell.
         * @var array{single:int,wildcard:int}|null
         */
        public readonly ?array $san = null,
        /** the period the order was bought for, in months (12, 24...); 0 when the Gateway does not say */
        public readonly int $term = 0,
    ) {
    }

    /** @param array<string,mixed> $answer the decoded answer of GET /certificates/tls/{token} */
    public static function fromGateway(array $answer): self
    {
        $order = is_array($answer['order'] ?? null) ? $answer['order'] : [];
        $item  = [];
        foreach ((array)($answer['items'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['type'] ?? 'certificate') === 'certificate') {
                $item = $candidate;
                break;
            }
        }
        if ($order === [] && $item === []) {
            throw new \UnexpectedValueException('The Gateway answer holds no order.');
        }

        $domains = [];
        foreach ((array)($item['domains'] ?? []) as $row) {
            if (is_array($row) && trim((string)($row['name'] ?? '')) !== '') {
                $domains[] = DomainState::fromGateway($row);
            }
        }

        $status = strtolower(trim((string)($order['status'] ?? '')));
        $vendor = is_array($item['vendor'] ?? null) ? $item['vendor'] : [];
        $vendorStatus = strtolower(trim((string)($vendor['status'] ?? '')));

        return new self(
            self::stage($status, $vendorStatus, $domains !== []),
            $status,
            $vendorStatus,
            (string)($item['product_id'] ?? ''),
            (string)($order['id'] ?? ''),
            $domains,
            self::time($item['subscription']['end'] ?? null),
            $item === [] ? null : self::san($item['san'] ?? null),
            is_int($item['term'] ?? null) && $item['term'] > 0 && $item['term'] <= 120 ? $item['term'] : 0,
        );
    }

    /** @return string[] */
    public function names(): array
    {
        return array_map(static fn (DomainState $d): string => $d->name, $this->domains);
    }

    public function domain(string $name): ?DomainState
    {
        $name = strtolower($name);
        foreach ($this->domains as $domain) {
            if ($domain->name === $name) {
                return $domain;
            }
        }

        return null;
    }

    /** True while a reissue is with the CA: the old certificate stays valid and installed meanwhile. */
    public function reissuePending(): bool
    {
        return str_contains(str_replace([' ', '_', '-'], '', $this->vendorStatus), 'reissuepending');
    }

    /** @return array{single:int,wildcard:int} */
    private static function san(mixed $block): array
    {
        $count = static fn (mixed $n): int => is_numeric($n) ? max(0, min(1000, (int)$n)) : 0;

        return is_array($block) ? ['single' => $count($block['single'] ?? 0), 'wildcard' => $count($block['wildcard'] ?? 0)] : ['single' => 0, 'wildcard' => 0];
    }

    private static function time(mixed $text): int
    {
        $stamp = is_string($text) && $text !== '' ? strtotime($text) : false;

        return $stamp !== false && $stamp > 0 ? $stamp : 0;
    }

    private static function stage(string $status, string $vendorStatus, bool $hasNames): string
    {
        if (in_array($status, self::ENDED, true)) {
            return self::STAGE_ENDED;
        }
        if (in_array($status, self::ISSUED, true)) {
            return str_contains(str_replace([' ', '_', '-'], '', $vendorStatus), 'reissuepending') ? self::STAGE_PENDING : self::STAGE_ISSUED;
        }
        if (in_array($status, self::OPEN, true)) {
            // both sellers report a paid, not yet filled-in order as open with no names on it
            return $hasNames ? self::STAGE_PENDING : self::STAGE_NEW;
        }

        return self::STAGE_UNKNOWN;
    }
}
