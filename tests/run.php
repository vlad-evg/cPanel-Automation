<?php

declare(strict_types=1);

/**
 * Test runner without dependencies, so the tests run on cPanel's own PHP exactly as the plugin does:
 *   /usr/local/cpanel/3rdparty/bin/php tests/run.php
 * Every tests/*Test.php returns an array of name => closure; a closure fails by throwing.
 */

require dirname(__DIR__) . '/src/Autoload.php';
require __DIR__ . '/Fakes.php';

function check(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException('expected: ' . $what);
    }
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** @param class-string<Throwable> $class */
function throws(string $class, callable $call, string $what = ''): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
    }
    throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . $class . ', nothing was thrown');
}

$failed = 0;
$passed = 0;
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $testFile) {
    $suite = basename($testFile, '.php');
    foreach (require $testFile as $name => $test) {
        try {
            $test();
            $passed++;
        } catch (Throwable $e) {
            $failed++;
            echo 'FAIL ', $suite, ' / ', $name, "\n     ", $e->getMessage(), "\n";
        }
    }
}
echo $failed === 0 ? "OK, $passed tests\n" : "$failed failed, $passed passed\n";
exit($failed === 0 ? 0 : 1);
