<?php

declare(strict_types=1);

namespace SslPlugin\Update;

/** An update that cannot go on; the message is for the server administrator. */
final class UpdateException extends \RuntimeException
{
}
