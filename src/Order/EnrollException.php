<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/**
 * The order could not be placed. The message is written for the customer; $reference is what they can
 * quote to support. $unconfirmed means the request left this server and no answer came back, so the
 * order may or may not have been placed: the record keeps its running step and is checked again.
 */
final class EnrollException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reference = '', public readonly bool $unconfirmed = false)
    {
        parent::__construct($message);
    }
}
