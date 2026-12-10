<?php

declare(strict_types=1);

namespace SslPlugin\Whm;

use SslPlugin\Version;
use SslPlugin\Worker\LogBook;

/**
 * One text file the hosting provider can send to support: versions, scheduler state, settings, every certificate
 * as the scheduler last saw it with its problem, and the recent problems with their trace IDs.
 *
 * Nothing secret goes in: tokens are never part of the overview or the log, and of the settings only what is set
 * is said for addresses and links, not the values.
 */
final class Diagnostics
{
    /** recent problems from the log, newest first */
    public const PROBLEMS = 200;

    /**
     * @param array<string,string> $settings   Settings::current()
     * @param array<int,array<string,mixed>> $problems LogBook::read(problems only)
     * @param array{cpanel:string,php:string,os:string,scheduled:bool,autossl_replaces:bool} $server
     */
    public static function text(array $server, array $settings, Overview $overview, array $problems, ?int $now = null): string
    {
        $now   = $now ?? time();
        $when  = static fn (int $t): string => $t > 0 ? gmdate('Y-m-d H:i', $t) . ' UTC' : '-';
        $set   = static fn (string $v): string => $v !== '' ? 'set' : 'not set';
        $out   = [];
        $out[] = 'SSL certificates module: diagnostics';
        $out[] = 'Created ' . $when($now);
        $out[] = '';
        $out[] = '== Server';
        $out[] = 'Module version:  ' . Version::current();
        $out[] = 'cPanel version:  ' . ($server['cpanel'] !== '' ? $server['cpanel'] : 'unknown');
        $out[] = 'PHP (cPanel):    ' . $server['php'];
        $out[] = 'System:          ' . ($server['os'] !== '' ? $server['os'] : 'unknown');
        $out[] = 'Scheduler entry: ' . ($server['scheduled'] ? 'in place' : 'MISSING (run the install script again)');
        $age   = $overview->writtenAt > 0 ? (int)floor(($now - $overview->writtenAt) / 60) : -1;
        $out[] = 'Last run ended:  ' . ($age < 0 ? 'never' : $when($overview->writtenAt) . ' (' . $age . ' min ago' . ($age > 60 ? ', LATE: check cron' : '') . ')');
        $out[] = 'AutoSSL may replace other certificates: ' . ($server['autossl_replaces'] ? 'yes' : 'no');
        $out[] = '';
        $out[] = '== Settings';
        $out[] = 'Test mode:       ' . (($settings['environment'] ?? '') === 'sandbox' ? 'ON' : 'off');
        $out[] = 'E-mail alerts:   ' . (($settings['alerts'] ?? 'on') === 'on' ? 'on' : 'off') . ', copy address ' . $set((string)($settings['alert_copy'] ?? ''));
        $out[] = 'DNS to e-mail:   after ' . ($settings['dns_email_hours'] ?? '') . ' h, wildcard after ' . ($settings['wildcard_dns_email_minutes'] ?? '') . ' min (0 = never)';
        $out[] = 'Branding:        name ' . $set((string)($settings['brand_name'] ?? '')) . ', logo ' . $set((string)($settings['logo'] ?? '')) . ', colour ' . $set((string)($settings['accent_colour'] ?? ''));
        $out[] = 'Links:           support ' . $set((string)($settings['support_url'] ?? '')) . ', renewal ' . $set((string)($settings['renewal_url'] ?? ''));
        $out[] = '';
        $c     = $overview->counts;
        $out[] = '== Certificates (' . $c['certificates'] . ' in ' . $c['accounts'] . ' accounts: ' . $c['active'] . ' active, ' . $c['progress'] . ' in progress, ' . $c['problems'] . ' need attention, ' . $c['expiring'] . ' end within ' . Overview::EXPIRING_DAYS . ' days, ' . $c['renewals'] . ' orders to renew)';
        foreach ($overview->rows as $row) {
            $out[] = implode(chr(9), [
                (string)$row['account'],
                (string)$row['name'] . ((int)$row['names'] > 1 ? ' (+' . ((int)$row['names'] - 1) . ')' : ''),
                (string)$row['label'],
                'stage ' . $row['stage'],
                $row['installed'] ? 'installed' : 'not installed',
                'ends ' . ((int)$row['not_after'] > 0 ? gmdate('Y-m-d', (int)$row['not_after']) : '-'),
                'order ends ' . ((int)$row['order_ends'] > 0 ? gmdate('Y-m-d', (int)$row['order_ends']) : '-'),
                'checked ' . $when((int)$row['checked_at']),
                (string)$row['problem'],
            ]);
        }
        $out[] = '';
        $out[] = '== Recent problems (' . count($problems) . ', newest first; give the trace ID to support)';
        foreach ($problems as $entry) {
            $out[] = implode(chr(9), [
                gmdate('Y-m-d H:i:s', (int)$entry['t']) . ' UTC',
                $entry['account'] === LogBook::SERVER ? 'server' : (string)$entry['account'],
                (string)$entry['what'],
                (int)$entry['status'] > 0 ? (string)$entry['status'] : '',
                (string)$entry['trace'],
                (string)$entry['text'],
            ]);
        }

        return implode(PHP_EOL, $out) . PHP_EOL;
    }
}
