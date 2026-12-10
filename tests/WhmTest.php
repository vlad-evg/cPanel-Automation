<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;
use SslPlugin\Worker\Index;

$dir = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-whm-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$guard = new FormGuard('/cpsess1234567890', 'root');
$view  = new View(dirname(__DIR__) . '/templates', ['self' => WhmApp::SELF, 'guard' => $guard]);
$post  = static fn (string $action, array $fields = []): array => $fields + [FormGuard::FIELD => $guard->token($action)];
$now   = time();
$index = static function (string $file) use ($now): void {
    Index::write([
        'alice' => [
            ['name' => 'alice.tld', 'names' => 2, 'stage' => 'issued', 'installed' => true, 'not_after' => $now + 200 * 86400, 'sites' => ['alice.tld'], 'problem' => '', 'checked_at' => $now - 120],
            ['name' => 'shop.alice.tld', 'names' => 1, 'stage' => 'issued', 'installed' => true, 'not_after' => $now + 10 * 86400, 'sites' => ['shop.alice.tld'], 'problem' => '', 'checked_at' => $now - 120],
        ],
        'bob' => [
            ['name' => 'bob.tld', 'names' => 1, 'stage' => 'pending', 'installed' => false, 'not_after' => 0, 'sites' => [], 'problem' => '', 'checked_at' => $now - 60],
            ['name' => 'old.bob.tld', 'names' => 1, 'stage' => 'issued', 'installed' => false, 'not_after' => 0, 'sites' => [], 'problem' => 'The certificate could not be installed. <b>refused</b>', 'checked_at' => $now - 60],
        ],
        'Bad Name' => [['name' => 'x.tld', 'stage' => 'issued']],
    ], $file);
};
$app = static function (string $dir, ?ArrayObject $started = null, bool $cron = true) use ($guard, $view): WhmApp {
    $started ??= new ArrayObject();
    if ($cron) {
        touch($dir . '/cron');
    }

    return new WhmApp($guard, $view, static function () use ($started): bool {
        $started[] = 1;

        return true;
    }, $dir . '/config.json', $dir . '/index.json', $dir . '/cron');
};

return [
    'overview: counts, order and labels come from the scheduler\'s file' => static function () use ($dir, $index, $now): void {
        $d = $dir();
        $index($d . '/index.json');
        $o = Overview::load($d . '/index.json', $now);
        same(['accounts' => 2, 'certificates' => 4, 'active' => 2, 'progress' => 1, 'problems' => 1, 'expiring' => 1, 'renewals' => 0], $o->counts);
        same(['old.bob.tld', 'bob.tld', 'shop.alice.tld', 'alice.tld'], array_column($o->rows, 'name'), 'trouble first, then what ends soonest');
        same(['Needs attention', 'In progress', 'Active', 'Active'], array_column($o->rows, 'label'));
        same(10, $o->rows[2]['days']);

        $none = Overview::load($d . '/missing.json');
        same(0, $none->counts['certificates']);
        same(0, $none->writtenAt);
    },
    'overview page: shows the accounts, escapes what accounts reported, warns about test mode and a missing scheduler' => static function () use ($dir, $index, $app): void {
        $d = $dir();
        $index($d . '/index.json');
        $html = $app($d)->handle('GET', [], []);
        check(str_contains($html, 'alice') && str_contains($html, 'shop.alice.tld') && str_contains($html, '(10 days)'), 'rows');
        check(str_contains($html, '&lt;b&gt;refused&lt;/b&gt;') && !str_contains($html, '<b>refused'), 'a problem text is escaped');
        check(!str_contains($html, 'Test mode is on') && !str_contains($html, 'scheduler is not installed'), 'no warnings by default');

        Settings::save(['environment' => 'sandbox'] + Settings::DEFAULTS, $d . '/config.json');
        check(str_contains($app($d)->handle('GET', [], []), 'Test mode is on'), 'test mode is called out');

        $bare = $dir();
        $html = $app($bare, null, false)->handle('GET', [], []);
        check(str_contains($html, 'scheduler is not installed') && str_contains($html, 'No certificates yet'), 'empty server without cron');
    },
    'overview page: "check now" starts the scheduler only from our own form' => static function () use ($dir, $app, $post): void {
        $d       = $dir();
        $started = new ArrayObject();
        $html    = $app($d, $started)->handle('POST', [], ['do' => 'run']);
        check(count($started) === 0 && str_contains($html, 'Nothing was changed'), 'no form field: not started');
        $app($d, $started)->handle('POST', [], $post('settings', ['do' => 'run']));
        same(0, count($started), 'a form for another action: not started');
        $html = $app($d, $started)->handle('POST', [], $post('run', ['do' => 'run']));
        check(count($started) === 1 && str_contains($html, 'A run was started'), 'started once');
    },
    'settings: checked, saved world-readable, and read back by the account pages' => static function () use ($dir, $app, $post): void {
        $d    = $dir();
        $form = ['brand_name' => ' Example Hosting ', 'accent_colour' => '#0A7D5B', 'support_url' => 'https://support.example.tld/help', 'renewal_url' => 'https://my.example.tld/renew?x=1', 'environment' => 'sandbox'];
        $html = $app($d)->handle('POST', ['page' => 'settings'], $post('settings', $form));
        check(str_contains($html, 'Settings saved'), 'saved');
        same('0644', substr(sprintf('%o', fileperms($d . '/config.json')), -4));

        $config = Config::load($d . '/config.json');
        same('Example Hosting', $config->brandName());
        same('#0a7d5b', $config->accentColour());
        same('https://support.example.tld/help', $config->supportUrl());
        same('sandbox', $config->environment()->mode());

        unset($form['environment']);
        $app($d)->handle('POST', ['page' => 'settings'], $post('settings', $form));
        same('production', Config::load($d . '/config.json')->environment()->mode(), 'an unticked box switches test mode off');
        check(str_contains($app($d)->handle('GET', ['page' => 'settings'], []), 'value="Example Hosting"'), 'the form shows what is saved');
    },
    'settings: bad values are refused and nothing is written; a foreign form saves nothing' => static function () use ($dir, $app, $post): void {
        $d    = $dir();
        $bad  = ['brand_name' => '<script>', 'accent_colour' => 'red', 'support_url' => 'http://plain.example.tld', 'renewal_url' => 'javascript:alert(1)'];
        $html = $app($d)->handle('POST', ['page' => 'settings'], $post('settings', $bad));
        same(4, substr_count($html, 'class="sp-error"'));
        check(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'typed text comes back escaped');
        check(!file_exists($d . '/config.json'), 'nothing written');

        $html = $app($d)->handle('POST', ['page' => 'settings'], ['brand_name' => 'X'] + [FormGuard::FIELD => 'wrong']);
        check(str_contains($html, 'Nothing was saved') && !file_exists($d . '/config.json'), 'no valid form field');

        same(Settings::DEFAULTS, Settings::current($d . '/config.json'));
        file_put_contents($d . '/config.json', '{"environment":"sandbox","brand_name":["x"],"extra":"y"}');
        same(['environment' => 'sandbox'] + Settings::DEFAULTS, Settings::current($d . '/config.json'), 'odd file content is ignored field by field');
    },
    'update page: a newer release is shown on the overview and installed in the background with a valid form' => static function () use ($dir, $guard, $view, $post): void {
        $d = $dir();
        file_put_contents($d . '/update.json', json_encode(['checked_at' => time() - 60, 'latest' => '99.0.0', 'notes' => "## 99.0.0 – later\n- <b>New</b> things", 'check_error' => '',
            'last' => ['ok' => false, 'message' => 'The update server could not be reached.', 'from' => '1.0.0', 'to' => '', 'at' => time() - 3600, 'changed' => false]]));
        $started = new ArrayObject();
        $app     = new WhmApp($guard, $view, static fn (): bool => true, $d . '/config.json', $d . '/index.json', $d . '/cron',
            startUpdate: static function (string $do) use ($started): bool {
                $started[] = $do;

                return true;
            }, updateState: $d . '/update.json', updateWork: $d . '/work');

        $overview = $app->handle('GET', [], []);
        check(str_contains($overview, 'Version 99.0.0 is available') && str_contains($overview, '?page=update'), 'banner on the overview');
        $page = $app->handle('GET', ['page' => 'update'], []);
        check(str_contains($page, 'Install version 99.0.0') && str_contains($page, '&lt;b&gt;New&lt;/b&gt;') && str_contains($page, 'could not be reached'), 'notes escaped, last result shown');
        check(!str_contains($page, 'Go back to version'), 'nothing kept, no way back offered');

        $done = $app->handle('POST', ['page' => 'update'], $post('update:install', ['do' => 'install']));
        check(str_contains($done, 'The update was started'), 'started');
        same(['install'], $started->getArrayCopy());
        $refused = $app->handle('POST', ['page' => 'update'], $post('update:check', ['do' => 'install']));
        check(str_contains($refused, 'Nothing was changed'), 'a form token of another action');
        $refused = $app->handle('POST', ['page' => 'update'], $post('update:shell', ['do' => 'shell']));
        check(str_contains($refused, 'Nothing was changed'), 'an unknown action');
        same(['install'], $started->getArrayCopy());

        $settings = $app->handle('GET', ['page' => 'settings'], []);
        check(str_contains($settings, 'name="updates" value="auto"') && !str_contains($settings, 'name="updates" value="auto" checked'), 'automatic install is off by default');
    },
];
