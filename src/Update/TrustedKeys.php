<?php

declare(strict_types=1);

namespace SslPlugin\Update;

/**
 * The public keys a release must be signed with (base64 of the raw 32 bytes). Empty until the release keys exist
 * (Q-05): with no trusted key every update is refused. Never put a private key into this repository.
 */
final class TrustedKeys
{
    /** @var string[] */
    public const KEYS = [];
}
