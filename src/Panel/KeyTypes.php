<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Private key types an order may ask for, and the clean-up of names typed by a customer. Panel-independent.
 */
final class KeyTypes
{
    public const ALL     = ['rsa-2048', 'rsa-4096', 'ecdsa-prime256v1', 'ecdsa-secp384r1'];
    public const DEFAULT = 'rsa-2048';
}
