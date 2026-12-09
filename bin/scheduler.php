#!/usr/local/cpanel/3rdparty/bin/php
<?php

declare(strict_types=1);

/**
 * The server's scheduler, started by cron as root every few minutes:
 *   runs the account job as each cPanel account in turn, and keeps what the jobs report in the
 *   root-owned overview (/var/cpanel/sslplugin/index.json) for the WHM pages.
 *
 * Root does no certificate work and opens nothing inside a home directory. Each job runs with the account's
 * own rights, a clean environment and a time limit.
 *
 *   scheduler.php            normal run (waits a random moment first, so servers do not all call at once)
 *   scheduler.php --now      no waiting
 *   scheduler.php --only=USER   one account (for support, and after a change cPanel reported: bin/hook.php)
 *   scheduler.php --gone=USER   take an account that no longer exists out of the overview
 *   scheduler.php --sites       the jobs also check that the websites of their certificates still exist
 *   scheduler.php --delay=N     wait N seconds first
 */

use SslPlugin\Worker\HookEvent;
use SslPlugin\Worker\Index;
use SslPlugin\Worker\LogBook;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require dirname(__DIR__) . '/src/Autoload.php';

const SP_PHP     = '/usr/local/cpanel/3rdparty/bin/php';
const SP_TIMEOUT = 300;
const SP_STATE   = '/var/cpanel/sslplugin';

$now  = in_array('--now', $argv, true);
$only  = '';
$gone  = '';
$delay = 0;
$sites = in_array('--sites', $argv, true);
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--only=')) {
        $only = HookEvent::name(substr($argument, 7));
        $now  = true;
        if ($only === '') {
            exit(1);
        }
    }
    if (str_starts_with($argument, '--gone=')) {
        $gone = HookEvent::name(substr($argument, 7));
        $now  = true;
    }
    if (str_starts_with($argument, '--delay=')) {
        $delay = max(0, min(300, (int)substr($argument, 8)));
    }
}
// only taking an account out of the overview: no job is run
$jobs = !(in_array('--gone=' . $gone, $argv, true) && $only === '');
if ($delay > 0) {
    sleep($delay);
}

@mkdir(SP_STATE, 0755, true);
$lock = fopen(SP_STATE . '/scheduler.lock', 'c');
// a run for one account waits for its turn, so a change cPanel reported is not lost behind a long run
if ($lock === false || !flock($lock, $only !== '' || $gone !== '' ? LOCK_EX : LOCK_EX | LOCK_NB)) {
    exit(0); // the previous run is still going
}
if (!$now) {
    sleep(random_int(0, 90));
}

$runAs = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
if ($runAs === '') {
    fwrite(STDERR, "runuser was not found on this server.\n");
    exit(1);
}
$job = __DIR__ . '/sslplugin.php';

// the overview so far: an account that could not be run this time keeps its last known rows
$known    = is_readable(Index::FILE) ? json_decode((string)file_get_contents(Index::FILE), true) : null;
$accounts = is_array($known['accounts'] ?? null) ? $known['accounts'] : [];
$seen     = [];

// an account cPanel reported as removed or renamed leaves the overview, unless it exists after all
if ($gone !== '' && !file_exists('/var/cpanel/users/' . $gone)) {
    unset($accounts[$gone]);
    LogBook::forget($gone);
}

foreach ($jobs ? (glob('/var/cpanel/users/*') ?: []) : [] as $file) {
    $user = basename($file);
    if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $user) || $user === 'system' || ($only !== '' && $user !== $only)) {
        continue;
    }
    $account = posix_getpwnam($user);
    if ($account === false || (int)$account['uid'] === 0 || !is_dir((string)$account['dir'])) {
        continue;
    }
    $seen[$user] = true;
    if (file_exists('/var/cpanel/suspended/' . $user)) {
        continue; // a suspended account is left as it is
    }

    $process = proc_open(
        array_merge([$runAs, '-u', $user, '--', SP_PHP, $job, 'job:run'], $sites ? ['--sites'] : []),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        '/',
        ['PATH' => '/usr/local/cpanel/3rdparty/bin:/usr/local/bin:/usr/bin:/bin', 'HOME' => (string)$account['dir'], 'USER' => $user, 'LOGNAME' => $user, 'LANG' => 'C'],
    );
    if (!is_resource($process)) {
        continue;
    }
    stream_set_blocking($pipes[1], false);
    $why      = '';
    $out      = '';
    $deadline = microtime(true) + SP_TIMEOUT;
    while (true) {
        $out .= (string)stream_get_contents($pipes[1]);
        if (strlen($out) > 262144) {
            $out = '';
            $why = 'it printed too much and was stopped';
            proc_terminate($process, 9);
            break;
        }
        if (!proc_get_status($process)['running']) {
            $out .= (string)stream_get_contents($pipes[1]);
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process, 9);
            $out = '';
            $why = 'it did not finish within ' . (SP_TIMEOUT / 60) . ' minutes and was stopped';
            break;
        }
        usleep(50000);
    }
    fclose($pipes[1]);
    proc_close($process);

    $report = json_decode($out, true);
    if (!is_array($report)) {
        // no usable report: keep what was known, and say so in the log
        LogBook::server('error', 'The run for account ' . $user . ' gave no result: ' . ($why !== '' ? $why : 'it ended without a report (see the PHP error log)') . '.');
        continue;
    }
    LogBook::merge($user, LogBook::clean($report['log'] ?? []));
    $rows = Index::clean($report);
    if ($rows === []) {
        unset($accounts[$user]);
    } else {
        $accounts[$user] = $rows;
    }
}

// accounts that no longer exist leave the overview (not when only one account was run)
if ($only === '' && $jobs) {
    $accounts = array_intersect_key($accounts, $seen);
    LogBook::prune($seen);
}
ksort($accounts);
Index::write($accounts);
flock($lock, LOCK_UN);
exit(0);
