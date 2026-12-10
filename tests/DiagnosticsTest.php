<?php

declare(strict_types=1);

use SslPlugin\Version;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;
use SslPlugin\Whm\Settings;
use SslPlugin\Worker\LogBook;

// CP-32: one text file for support from the WHM overview
$guard = new FormGuard('/cpsess1234567890', 'root');
$view  = new View(dirname(__DIR__) . '/templates', ['self' => WhmApp::SELF, 'guard' => $guard]);
$setup = static function (bool $cron = true): array {
    $d = sys_get_temp_dir() . '/sslplugin-diag-' . bin2hex(random_bytes(5));
    mkdir($d, 0700, true);
    file_put_contents($d . '/version', "11.138.0.38\n");
    file_put_contents($d . '/os-release', "NAME=\"AlmaLinux\"\nPRETTY_NAME=\"AlmaLinux 9.9 (Chartreuse Bobcat)\"\n");
    if ($cron) {
        touch($d . '/cron');
    }
    Settings::save(array_merge(Settings::DEFAULTS, ['environment' => 'sandbox', 'alert_copy' => 'ops@host.example', 'support_url' => 'https://host.example/help']), $d . '/config.json');
    $now = time();
    file_put_contents($d . '/index.json', json_encode(['written_at' => $now - 300, 'accounts' => [
        'alice' => [
            ['name' => 'example.tld', 'names' => 2, 'stage' => 'issued', 'installed' => true, 'not_after' => $now + 200 * 86400, 'order_ends' => $now + 300 * 86400, 'sites' => ['example.tld'], 'problem' => '', 'checked_at' => $now - 600],
            ['name' => 'shop.example.tld', 'names' => 1, 'stage' => 'pending', 'installed' => false, 'not_after' => 0, 'order_ends' => 0, 'sites' => [], 'problem' => 'The domain is not valid', 'checked_at' => $now - 600],
        ],
    ]]));
    LogBook::merge('alice', LogBook::clean([
        ['id' => 'aaaaaaaaaaa1', 't' => $now - 100, 'kind' => 'gateway', 'level' => 'warning', 'what' => 'POST /certificates/tls/Q0Q3…gzZA/reissue', 'status' => 422, 'seconds' => 0.8, 'trace' => 'trace-422', 'text' => 'The domain is not valid'],
        ['id' => 'aaaaaaaaaaa2', 't' => $now - 90, 'kind' => 'gateway', 'level' => 'info', 'what' => 'GET /certificates/tls/Q0Q3…gzZA', 'status' => 200, 'seconds' => 0.3, 'trace' => 'trace-ok', 'text' => ''],
    ], $now), $d . '/logs');

    return [$d, $now];
};
$app = static fn (string $d): WhmApp => new WhmApp($guard, $view, static fn (): bool => true, $d . '/config.json', $d . '/index.json', $d . '/cron', $d . '/autossl.json', $d . '/logs', $d . '/version', $d . '/os-release');

return [
    'diagnostics: the overview offers the file and it holds what support needs' => static function () use ($setup, $app): void {
        [$d] = $setup();
        check(str_contains($app($d)->handle('GET', [], []), 'page=diagnostics'), 'button on the overview');
        $file = $app($d)->download('GET', ['page' => 'diagnostics']);
        check($file !== null && str_starts_with($file['name'], 'ssl-diagnostics-') && str_ends_with($file['name'], '.txt'), 'a text file');
        same('text/plain; charset=utf-8', $file['type']);
        $b = $file['body'];
        foreach (['Module version:  ' . Version::current(), 'cPanel version:  11.138.0.38', 'System:          AlmaLinux 9.9 (Chartreuse Bobcat)', 'Scheduler entry: in place', 'Test mode:       ON', '(5 min ago)', '2 in 1 accounts', 'example.tld (+1)', 'shop.example.tld', 'The domain is not valid', 'trace-422'] as $want) {
            check(str_contains($b, $want), 'contains: ' . $want);
        }
        check(!str_contains($b, 'trace-ok'), 'only problems from the log');
    },
    'diagnostics: addresses and links are only said to be set, never shown' => static function () use ($setup, $app): void {
        [$d] = $setup();
        $b = $app($d)->download('GET', ['page' => 'diagnostics'])['body'];
        check(str_contains($b, 'copy address set') && str_contains($b, 'support set') && str_contains($b, 'renewal not set'), 'set / not set');
        check(!str_contains($b, 'ops@host.example') && !str_contains($b, 'host.example/help'), 'no values');
    },
    'diagnostics: a missing scheduler and a late run stand out' => static function () use ($setup, $app): void {
        [$d, $now] = $setup(false);
        $index = json_decode((string)file_get_contents($d . '/index.json'), true);
        $index['written_at'] = $now - 3 * 3600;
        file_put_contents($d . '/index.json', json_encode($index));
        $b = $app($d)->download('GET', ['page' => 'diagnostics'])['body'];
        check(str_contains($b, 'Scheduler entry: MISSING'), 'missing cron');
        check(str_contains($b, 'LATE: check cron'), 'late run');
        same(null, $app($d)->download('POST', ['page' => 'diagnostics']), 'GET only');
    },
];
