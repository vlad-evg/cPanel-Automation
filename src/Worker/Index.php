<?php

declare(strict_types=1);

namespace SslPlugin\Worker;

/**
 * The server-wide overview root keeps for the hosting provider's pages in WHM: per account, what its last run
 * reported. Root never opens an account's own files; it only keeps what the account's run printed, and that
 * text comes from the account, so it is cut down to known fields, plain values and sane sizes before it is kept.
 */
final class Index
{
    public const FILE = '/var/cpanel/sslplugin/index.json';

    private const STAGES   = ['new', 'pending', 'issued', 'ended', 'unknown'];
    private const MAX_ROWS = 200;

    /**
     * @param mixed $report what the account's run printed, decoded
     * @return array<int,array<string,mixed>> rows safe to keep and to show
     */
    public static function clean(mixed $report): array
    {
        $rows = [];
        foreach (array_slice(is_array($report) && is_array($report['certificates'] ?? null) ? $report['certificates'] : [], 0, self::MAX_ROWS) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sites = [];
            foreach (array_slice((array)($row['sites'] ?? []), 0, 50) as $site) {
                if (is_string($site) && self::isName($site)) {
                    $sites[] = strtolower($site);
                }
            }
            $name   = is_string($row['name'] ?? null) && self::isName($row['name']) ? strtolower($row['name']) : '';
            $rows[] = [
                'name'       => $name,
                'names'      => max(0, min(1000, (int)($row['names'] ?? 0))),
                'stage'      => in_array($row['stage'] ?? '', self::STAGES, true) ? $row['stage'] : 'unknown',
                'installed'  => ($row['installed'] ?? false) === true,
                'not_after'  => max(0, (int)($row['not_after'] ?? 0)),
                'order_ends' => max(0, (int)($row['order_ends'] ?? 0)),
                'sites'      => $sites,
                'problem'    => is_string($row['problem'] ?? null) ? mb_substr((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $row['problem']), 0, 300) : '',
                'checked_at' => max(0, (int)($row['checked_at'] ?? 0)),
            ];
        }

        return $rows;
    }

    /**
     * Writes the overview so that a half-written file is never read: new file first, then swapped in.
     *
     * @param array<string,array<int,array<string,mixed>>> $accounts cleaned rows by account name
     */
    public static function write(array $accounts, string $file = self::FILE): bool
    {
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode(['written_at' => time(), 'accounts' => (object)$accounts], JSON_UNESCAPED_SLASHES);
        if ($json === false || @file_put_contents($temp, $json, LOCK_EX) === false) {
            return false;
        }
        @chmod($temp, 0600);
        if (!@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    private static function isName(string $text): bool
    {
        return strlen($text) <= 255 && preg_match('/^(\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $text) === 1;
    }
}
