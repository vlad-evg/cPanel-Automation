<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/**
 * A replacement certificate could not be requested. The message is written for the customer.
 */
final class ReissueException extends \RuntimeException
{
    /** @param bool $open true when it is not known whether the request arrived; it is checked before anything is sent again */
    public function __construct(string $message, public readonly string $reference = '', public readonly bool $open = false)
    {
        parent::__construct($message);
    }
}
