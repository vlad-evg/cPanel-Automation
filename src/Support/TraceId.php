<?php

declare(strict_types=1);

namespace SslPlugin\Support;

/**
 * One ID for every Gateway request of the same action (a page request or one account job), sent as X-Trace-Id and
 * written to the log, so support can follow an action through the Gateway's own logs.
 */
final class TraceId
{
    public const HEADER = 'X-Trace-Id';

    private static ?string $current = null;

    public static function current(): string
    {
        return self::$current ??= bin2hex(random_bytes(16));
    }

    /** Starts a new action (the scheduler calls it between two accounts' jobs) */
    public static function renew(): string
    {
        self::$current = null;

        return self::current();
    }
}
