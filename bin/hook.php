#!/usr/local/cpanel/3rdparty/bin/php
<?php

declare(strict_types=1);

/**
 * The script cPanel calls (as root) when an account or one of its domains changes: Standardized Hooks.
 *   hook.php --describe   prints the events it wants, for cPanel's manage_hooks
 *   hook.php --run        cPanel passes the event as JSON on standard input
 *
 * It decides nothing about certificates. It starts the scheduler in the background for the account concerned and
 * returns at once, so the action in cPanel or WHM is never held up and never fails because of this plugin.
 */

use SslPlugin\Worker\HookEvent;

const SP_PHP = '/usr/local/cpanel/3rdparty/bin/php';

try {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
    require dirname(__DIR__) . '/src/Autoload.php';

    if (in_array('--describe', $argv, true)) {
        echo json_encode(HookEvent::describe(__FILE__), JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $plan = HookEvent::plan(json_decode((string)stream_get_contents(STDIN, 1048576), true));
        if ($plan !== null) {
            $command = 'exec ' . escapeshellarg(SP_PHP) . ' ' . escapeshellarg(__DIR__ . '/scheduler.php');
            foreach ($plan as $argument) {
                $command .= ' ' . escapeshellarg($argument);
            }
            // its own session, nothing inherited: it outlives this script and the cPanel process that called it
            $shell = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : '';
            exec($shell . '/bin/sh -c ' . escapeshellarg($command) . ' </dev/null >/dev/null 2>&1 &');
        }
    }
} catch (\Throwable $e) {
    // a hook must never get in the way of the action it follows
}
echo "1\n";
exit(0);
