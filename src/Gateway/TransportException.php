<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/** No HTTP answer arrived. $sent tells a request that may have reached the Gateway from one that never left. */
final class TransportException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $sent = false)
    {
        parent::__construct($message);
    }
}
