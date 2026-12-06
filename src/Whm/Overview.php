<?php

declare(strict_types=1);

namespace SslPlugin\Whm;

use SslPlugin\Worker\Index;

/**
 * The server-wide picture for the hosting provider: every account's certificates as the scheduler last saw
 * them, with the few numbers worth a glance. Reads only the root-owned overview file; never an account's files.
 */
final class Overview
{
    /** a certificate that ends within this many days counts as expiring */
    public const EXPIRING_DAYS = 30;

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,int> $counts
     */
    private function __construct(public readonly int $writtenAt, public readonly array $rows, public readonly array $counts)
    {
    }

    public static function load(string $file = Index::FILE, ?int $now = null): self
    {
        $now    = $now ?? time();
        $data   = is_readable($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $counts = ['accounts' => 0, 'certificates' => 0, 'active' => 0, 'progress' => 0, 'problems' => 0, 'expiring' => 0, 'renewals' => 0];
        $rows   = [];
        foreach (is_array($data['accounts'] ?? null) ? $data['accounts'] : [] as $account => $certificates) {
            // the file is root's own, but what is in it came from the accounts: clean it again on the way out
            $clean = Index::clean(['certificates' => $certificates]);
            if (!is_string($account) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $account) || $clean === []) {
                continue;
            }
            $counts['accounts']++;
            foreach ($clean as $row) {
                $days = $row['not_after'] > 0 ? (int)floor(($row['not_after'] - $now) / 86400) : null;
                [$label, $tone] = self::status($row, $days);
                $counts['certificates']++;
                $counts[match ($tone) {
                    'success' => 'active',
                    'info'    => 'progress',
                    default   => 'problems',
                }]++;
                if ($row['installed'] && $days !== null && $days <= self::EXPIRING_DAYS) {
                    $counts['expiring']++;
                }
                // the order itself ends soon: the customer has to renew, which is the hosting provider's sale
                $left = $row['order_ends'] > 0 ? (int)floor(($row['order_ends'] - $now) / 86400) : null;
                if ($row['installed'] && $left !== null && $left <= self::EXPIRING_DAYS) {
                    $counts['renewals']++;
                }
                $rows[] = $row + ['account' => $account, 'label' => $label, 'tone' => $tone, 'days' => $days, 'order_days' => $left];
            }
        }
        // what needs a look comes first, then by expiry
        usort($rows, static fn (array $a, array $b): int => [self::rank($a['tone']), $a['days'] ?? PHP_INT_MAX, $a['account'], $a['name']] <=> [self::rank($b['tone']), $b['days'] ?? PHP_INT_MAX, $b['account'], $b['name']]);

        return new self((int)($data['written_at'] ?? 0), $rows, $counts);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{0:string,1:string} label and tone
     */
    private static function status(array $row, ?int $days): array
    {
        if ($row['problem'] !== '') {
            return ['Needs attention', 'warning'];
        }
        if ($row['installed'] && $days !== null && $days < 0) {
            return ['Expired', 'danger'];
        }

        return match ($row['stage']) {
            'new'     => ['Not set up', 'info'],
            'pending' => [$row['installed'] ? 'Replacing' : 'In progress', 'info'],
            'issued'  => $row['installed'] ? ['Active', 'success'] : ['Ready to install', 'warning'],
            'ended'   => ['Ended', 'danger'],
            default   => ['Unknown', 'warning'],
        };
    }

    private static function rank(string $tone): int
    {
        return ['danger' => 0, 'warning' => 1, 'info' => 2, 'success' => 3][$tone] ?? 1;
    }
}
