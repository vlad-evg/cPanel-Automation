<?php

declare(strict_types=1);

namespace SslPlugin\Update;

/** This PHP cannot check an Ed25519 signature, so nothing may be installed. */
final class SignatureUnavailableException extends \RuntimeException
{
}
