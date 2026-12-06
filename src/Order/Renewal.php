<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * The end of an order and what follows it.
 *
 * A certificate is replaced by the plugin for as long as its order runs (Reissuer). When the order itself ends,
 * only the hosting provider can sell the next one: the customer renews there, gets a NEW token and adds it here.
 * The new token becomes a record of its own that "renews" the old one: its form comes filled in with the old
 * settings, and once its certificate is installed the old record is retired and never touches the website again.
 */
final class Renewal
{
    /** the customer is told this many days before the order ends, more urgently each time */
    public const WARN_DAYS = [30, 14, 7];
    /** a certificate that ends this close to the order's end is the order's last one: a reissue cannot give a longer one */
    public const SLACK = 3 * 86400;

    public const LEVEL_NOTICE  = 'notice';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_URGENT  = 'urgent';
    public const LEVEL_ENDED   = 'ended';

    /** True when a newer order has taken this record's place. Nothing is installed, replaced or checked for it any more. */
    public static function retired(Record $record): bool
    {
        return $record->replacedBy !== '';
    }

    /** Whole days until the order ends (negative once it has), null when the end is not known. */
    public static function daysLeft(Record $record, ?int $now = null): ?int
    {
        return $record->orderEndsAt > 0 ? (int)floor(($record->orderEndsAt - ($now ?? time())) / 86400) : null;
    }

    /** How loudly to say that the order ends: '' (not yet, or not known), notice, warning, urgent or ended. */
    public static function level(Record $record, ?int $now = null): string
    {
        $days = self::daysLeft($record, $now);
        if ($days === null || self::retired($record) || $record->stage === Snapshot::STAGE_NEW || $record->stage === '') {
            return '';
        }

        return match (true) {
            $days < 0                    => self::LEVEL_ENDED,
            $days <= self::WARN_DAYS[2]  => self::LEVEL_URGENT,
            $days <= self::WARN_DAYS[1]  => self::LEVEL_WARNING,
            $days <= self::WARN_DAYS[0]  => self::LEVEL_NOTICE,
            default                      => '',
        };
    }

    /** True when the installed certificate runs to the end of the order: replacing it again gains nothing. */
    public static function lastCertificate(Record $record): bool
    {
        $to = (int)($record->installed['not_after'] ?? 0);

        return $record->orderEndsAt > 0 && $to > 0 && $to >= $record->orderEndsAt - self::SLACK;
    }

    /** True when a new token can take this record's place: something is installed and nothing has replaced it yet. */
    public static function renewable(Record $record): bool
    {
        return $record->installed !== null && !self::retired($record);
    }

    /** The record that renews this one, if a new token was already added for it. */
    public static function successor(StoreData $data, Record $old): ?Record
    {
        foreach ($data->all() as $record) {
            if ($record->renews === $old->id && $record->id !== $old->id) {
                return $record;
            }
        }

        return null;
    }

    /** Makes $newId the renewal of $oldId. False when either cannot take that part (already linked, installed, retired). */
    public static function link(AccountStore $store, string $oldId, string $newId): bool
    {
        return $store->update(static function (StoreData $data) use ($oldId, $newId): bool {
            $old = $data->get($oldId);
            $new = $data->get($newId);
            if ($old === null || $new === null || $oldId === $newId || !self::renewable($old) || self::successor($data, $old) !== null
                || $new->renews !== '' || $new->installed !== null || self::retired($new)) {
                return $new !== null && $old !== null && $new->renews === $oldId;
            }
            $new->renews = $oldId;
            $data->put($new);

            return true;
        });
    }

    /**
     * A new order that was set up for the same main name as an installed certificate renews it, also when the
     * customer came through "Add certificate" and not through the renew page. Returns the old record's ID or ''.
     */
    public static function linkByName(AccountStore $store, string $newId): string
    {
        $data = $store->read();
        $new  = $data->get($newId);
        $main = (string)($new?->names[0] ?? '');
        if ($new === null || $new->renews !== '' || $main === '') {
            return (string)($new?->renews ?? '');
        }
        foreach ($data->all() as $old) {
            if ($old->id !== $newId && self::renewable($old) && (string)($old->names[0] ?? '') === $main && self::link($store, $old->id, $newId)) {
                return $old->id;
            }
        }

        return '';
    }

    /** Called once the renewing record's certificate is installed: the record it renews steps back for good. */
    public static function retire(AccountStore $store, Record $new): void
    {
        if ($new->renews === '' || $new->installed === null) {
            return;
        }
        $store->update(static function (StoreData $data) use ($new): void {
            $old = $data->get($new->renews);
            if ($old !== null && $old->id !== $new->id && !self::retired($old)) {
                $old->replacedBy = $new->id;
                $old->lastError  = '';
                $data->put($old);
            }
        });
    }

    /**
     * The configure form filled in the way the old certificate was set up.
     *
     * @return array<string,mixed> form values: domain, wildcard, more, key_type, proof and, when known, the contact
     */
    public static function prefill(Record $old): array
    {
        $main   = (string)($old->names[0] ?? '');
        $domain = str_starts_with($main, '*.') ? substr($main, 2) : $main;
        $values = [
            'domain'   => $domain,
            'wildcard' => str_starts_with($main, '*.') ? '1' : '',
            // the www. twin of a single name is added by the certificate authority, never sent as an extra name
            'more'     => array_values(array_diff(array_slice($old->names, 1), ['www.' . $domain, $domain])),
            'key_type' => $old->keyType,
        ];
        $choices = is_array($old->choices) ? $old->choices : [];
        foreach (['domain', 'key_type', 'proof'] as $field) {
            if (is_string($choices[$field] ?? null) && $choices[$field] !== '') {
                $values[$field] = $choices[$field];
            }
        }
        if (isset($choices['wildcard'])) {
            $values['wildcard'] = $choices['wildcard'] ? '1' : '';
        }
        if (is_array($choices['more'] ?? null)) {
            $values['more'] = array_values(array_filter($choices['more'], 'is_string'));
        }
        foreach (['first_name', 'last_name', 'email', 'phone'] as $field) {
            if (is_string($choices['contact'][$field] ?? null) && $choices['contact'][$field] !== '') {
                $values[$field] = $choices['contact'][$field];
            }
        }

        return array_filter($values, static fn (mixed $v): bool => $v !== '' && $v !== null);
    }
}
