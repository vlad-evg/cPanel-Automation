<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/**
 * The certificate could not be installed. The message is written for the customer.
 */
final class InstallException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reference = '')
    {
        parent::__construct($message);
    }
}
