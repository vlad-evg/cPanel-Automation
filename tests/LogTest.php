<?php

declare(strict_types=1);

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Support\ActivityLog;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;
use SslPlugin\Worker\LogBook;

// the activity log (CP-20): each account logs its own Gateway calls and problems, the scheduler keeps a copy,
// the WHM logs page shows it
$tokenText = rtrim(base64_encode(str_repeat('Lg7$', 10)), '=');
$dir       = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-log-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);

    return $dir;
};
$entry = static fn (string $id, int $t, string $level = 'info', string $what = 'GET /certificates/tls/Q0Q3…gzZA', int $status = 200): array
    => ['id' => $id, 't' => $t, 'kind' => 'gateway', 'level' => $level, 'what' => $what, 'status' => $status, 'seconds' => 0.4, 'trace' => 'abc-123', 'text' => ''];
$guard = new FormGuard('/cpsess1234567890', 'root');
$view  = new View(dirname(__DIR__) . '/templates', ['self' => WhmApp::SELF, 'guard' => $guard]);
$whm   = static fn (string $d): WhmApp => new WhmApp($guard, $view, static fn (): bool => true, $d . '/config.json', $d . '/index.json', $d . '/cron', $d . '/autossl.json', $d . '/logs');

return [
    'account log: every Gateway call is written with the token shortened, never in full' => static function () use ($dir, $tokenText): void {
        $d   = $dir() . '/.sslplugin';
        $log = new ActivityLog($d);
        $tok = Token::parse($tokenText);
        (new Client(new FakeTransport(new HttpResponse(200, '{"order":{"id":1,"status":"active"},"items":[]}')), new Environment(Environment::SANDBOX), $log->gateway(...)))->details($tok);
        try {
            (new Client(new FakeTransport(new HttpResponse(422, '{"message":"The domain is not valid"}')), new Environment(Environment::SANDBOX), $log->gateway(...)))->details($tok);
        } catch (GatewayException) {
        }
        try {
            (new Client(new FakeTransport(new TransportException('Connection timed out', false)), new Environment(Environment::SANDBOX), $log->gateway(...)))->details($tok);
        } catch (GatewayException) {
        }
        $log->note('error', 'A page could not be shown (RuntimeException in App.php:12)');

        $raw = (string)file_get_contents($log->path());
        check(!str_contains($raw, $tokenText), 'the token is never in the file');
        same(0600, fileperms($log->path()) & 0777);
        $all = $log->recent();
        same(4, count($all));
        same(['info', 'warning', 'error', 'error'], array_column($all, 'level'));
        same([200, 422, 0, 0], array_column($all, 'status'));
        check(str_starts_with($all[0]['what'], 'GET /certificates/tls/') && str_contains($all[0]['what'], '…'), 'the call with a shortened token');
        same('The domain is not valid', $all[1]['text']);
        check(str_contains($all[2]['text'], 'Connection timed out'), 'no answer: what went wrong');
        same('', $all[0]['text'], 'nothing kept from a good answer');
        check(preg_match('/^[0-9a-f]{12}$/', $all[0]['id']) === 1 && $all[0]['trace'] !== '', 'id and trace ID');
        same('note', $all[3]['kind']);
        same(2, count($log->recent(2)), 'only the newest');
        same([], $log->recent(10, time() + 10), 'only newer than asked');
    },
    'account log: it stays small: one older file is kept, older entries go' => static function () use ($dir): void {
        $log = new ActivityLog($dir());
        for ($i = 0; $i < 1800; $i++) {
            $log->note('info', str_repeat('x', 150) . ' ' . $i);
        }
        check(filesize($log->path()) <= ActivityLog::MAX_BYTES && is_file($log->path() . '.1'), 'rotated');
        check(!file_exists($log->path() . '.2'), 'only one older file');
        $last = $log->recent(1);
        check(str_ends_with($last[0]['what'], ' 1799'), 'the newest is kept');
    },
    'account log: never written through a link' => static function () use ($dir): void {
        $d = $dir();
        touch($d . '/elsewhere');
        symlink($d . '/elsewhere', $d . '/' . ActivityLog::FILE);
        (new ActivityLog($d))->note('error', 'x');
        same('', (string)file_get_contents($d . '/elsewhere'));
    },
    'server copy: only known fields, plain values, sane sizes; old and future entries dropped' => static function () use ($entry): void {
        $now  = time();
        $kept = LogBook::clean([
            $entry('aaaaaaaaaaaa', $now - 60),
            ['id' => 'bbbbbbbbbbbb', 't' => $now, 'kind' => 'evil', 'level' => 'root', 'what' => "<b>x</b>\nline", 'status' => 99999, 'seconds' => -5, 'trace' => 'bad trace!', 'text' => str_repeat('y', 900), 'extra' => 'dropped'],
            ['id' => 'not-an-id', 't' => $now],
            $entry('cccccccccccc', $now - 31 * 86400),
            $entry('dddddddddddd', $now + 3600),
            'junk',
        ], $now);
        same(['aaaaaaaaaaaa', 'bbbbbbbbbbbb'], array_column($kept, 'id'));
        same(['id', 't', 'kind', 'level', 'what', 'status', 'seconds', 'trace', 'text'], array_keys($kept[1]));
        same(['note', 'info', '<b>x</b> line', 999, 0.0, '', 300], [$kept[1]['kind'], $kept[1]['level'], $kept[1]['what'], $kept[1]['status'], $kept[1]['seconds'], $kept[1]['trace'], mb_strlen($kept[1]['text'])]);
        same([], LogBook::clean('nope'));
    },
    'server copy: entries are added once, the newest 500 kept, removed accounts forgotten' => static function () use ($dir, $entry): void {
        $d   = $dir();
        $now = time();
        LogBook::merge('alice', LogBook::clean([$entry('aaaaaaaaaaaa', $now - 10), $entry('bbbbbbbbbbbb', $now - 5)]), $d);
        LogBook::merge('alice', LogBook::clean([$entry('bbbbbbbbbbbb', $now - 5), $entry('cccccccccccc', $now)]), $d);
        same(['cccccccccccc', 'bbbbbbbbbbbb', 'aaaaaaaaaaaa'], array_column(LogBook::read($d, 'alice'), 'id'), 'the report repeats entries: each kept once, newest first');
        same(0600, fileperms($d . '/alice.json') & 0777);

        $many = [];
        for ($i = 0; $i < 600; $i++) {
            $many[] = $entry(sprintf('%012x', $i + 4096), $now - 600 + $i);
        }
        foreach (array_chunk($many, 200) as $chunk) {
            LogBook::merge('bob', LogBook::clean($chunk), $d);
        }
        same(500, count(LogBook::read($d, 'bob', false, 1000)));
        same(sprintf('%012x', 599 + 4096), LogBook::read($d, 'bob')[0]['id']);

        check(!LogBook::merge('../etc/passwd', [], $d), 'no file outside the folder');
        LogBook::server('error', 'The run for account bob gave no result: it did not finish within 5 minutes and was stopped.', $d);
        same(['_server', 'alice', 'bob'], LogBook::accounts($d));
        LogBook::prune(['alice' => true], $d);
        same(['_server', 'alice'], LogBook::accounts($d), 'the server notes stay');
        LogBook::forget('alice', $d);
        same(['_server'], LogBook::accounts($d));
    },
    'WHM logs page: newest first, filter by account and problems, all escaped' => static function () use ($dir, $entry, $whm): void {
        $d   = $dir();
        $now = time();
        LogBook::merge('alice', LogBook::clean([$entry('aaaaaaaaaaaa', $now - 100), array_replace($entry('bbbbbbbbbbbb', $now - 50, 'warning', 'PUT /certificates/tls/Q0Q3…gzZA/complete', 422), ['text' => 'The domain <script>x</script> is not valid'])]), $d . '/logs');
        LogBook::merge('bob', LogBook::clean([$entry('cccccccccccc', $now - 10)]), $d . '/logs');
        LogBook::server('error', 'The run for account carol gave no result.', $d . '/logs');

        $html = $whm($d)->handle('GET', ['page' => 'logs'], []);
        check(str_contains($html, '<h1 class="sp-title">Logs</h1>'), 'the page');
        check(strpos($html, 'carol') < strpos($html, '/complete'), 'newest first');
        check(str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>x'), 'escaped');
        check(str_contains($html, '>Server<'), 'the scheduler\'s notes are named Server');
        check(str_contains($html, '<option value="alice">alice</option>'), 'accounts to choose');

        $alice = $whm($d)->handle('GET', ['page' => 'logs', 'account' => 'alice', 'problems' => '1'], []);
        check(str_contains($alice, '/complete'), 'alice\'s problem');
        check(!str_contains($alice, 'carol') && substr_count($alice, '<tr>') === 2, 'one row besides the head');

        $unknown = $whm($d)->handle('GET', ['page' => 'logs', 'account' => '../../etc'], []);
        check(str_contains($unknown, 'carol'), 'an unknown account shows all');

        $empty = $dir();
        check(str_contains($whm($empty)->handle('GET', ['page' => 'logs'], []), 'Nothing logged yet'), 'no log yet');
        check(str_contains($whm($empty)->handle('GET', [], []), '?page=logs'), 'the overview links to it');
    },
    'WHM logs download: the same entries as a text file' => static function () use ($dir, $entry, $whm): void {
        $d   = $dir();
        $now = time();
        LogBook::merge('alice', LogBook::clean([$entry('aaaaaaaaaaaa', $now - 100), $entry('bbbbbbbbbbbb', $now - 50, 'warning', 'PUT x', 422)]), $d . '/logs');
        same(null, $whm($d)->download('GET', ['page' => 'logs']));
        same(null, $whm($d)->download('POST', ['page' => 'logs', 'download' => '1']));
        $file = $whm($d)->download('GET', ['page' => 'logs', 'download' => '1', 'account' => 'alice', 'problems' => '1']);
        check(str_starts_with($file['name'], 'ssl-log-alice-') && str_ends_with($file['name'], '.txt'), 'file name');
        $lines = explode(PHP_EOL, rtrim($file['body'], PHP_EOL));
        same(2, count($lines), 'head line and the one problem');
        same(['alice', 'warning', 'PUT x', '422', '0.4s', 'abc-123', ''], array_slice(explode("\t", $lines[1]), 1));
    },
];
