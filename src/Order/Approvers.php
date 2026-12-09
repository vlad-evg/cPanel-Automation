<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/**
 * The addresses a certificate authority accepts for approval by e-mail without looking anything up: the five
 * standard owner addresses (admin, administrator, hostmaster, postmaster, webmaster) at the name itself and at
 * every parent domain down to the registered domain.
 */
final class Approvers
{
    public const BOXES = ['admin', 'administrator', 'hostmaster', 'postmaster', 'webmaster'];

    /** second-level labels under a two-letter country code that are not domains of their own (co.uk, com.au, ...) */
    private const SHARED = ['ac', 'co', 'com', 'edu', 'gov', 'net', 'org', 'ltd', 'plc', 'or', 'ne', 'go', 'gob', 'nic', 'mil', 'nom', 'sch'];

    /**
     * @param string $zone the DNS zone of the name when the panel knows it: the parents stop there
     * @return string[]
     */
    public static function of(string $name, string $zone = ''): array
    {
        $host   = strtolower(trim(str_starts_with($name, '*.') ? substr($name, 2) : $name, '.'));
        $labels = explode('.', $host);
        if ($host === '' || count($labels) < 2) {
            return [];
        }
        $zone  = strtolower(trim($zone, '.'));
        $floor = $zone !== '' && ($host === $zone || str_ends_with($host, '.' . $zone)) ? count(explode('.', $zone)) : self::floor($labels);

        $out = [];
        for ($n = count($labels); $n >= $floor; $n--) {
            $domain = implode('.', array_slice($labels, -$n));
            foreach (self::BOXES as $box) {
                $out[] = $box . '@' . $domain;
            }
        }

        return $out;
    }

    /** How many labels the registered domain has, guessed without a public suffix list: 3 for example.co.uk, else 2. */
    private static function floor(array $labels): int
    {
        $count = count($labels);
        if ($count >= 3 && strlen($labels[$count - 1]) === 2 && in_array($labels[$count - 2], self::SHARED, true)) {
            return 3;
        }

        return 2;
    }
}
