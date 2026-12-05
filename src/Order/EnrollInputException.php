<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/** The form was filled in wrongly; nothing was started. */
final class EnrollInputException extends \InvalidArgumentException
{
    /** @param array<string,string> $errors field => message for the customer */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
