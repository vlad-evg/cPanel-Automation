<?php

declare(strict_types=1);

namespace SslPlugin\Update;

/**
 * The public keys a release must be signed with (base64 of the raw 32 bytes). Never put a private key into
 * this repository.
 *
 * Decided 2026-12-10 (Q-05): the panel plugins are signed with the release keys of the WHMCS module, so the
 * release manager keeps one key pair for everything. The product name inside the signed data keeps a release
 * of one product from being installed as another. The reserve key is kept offline: when the primary key is
 * lost or exposed, the next release is signed with the reserve and the primary is taken off this list.
 */
final class TrustedKeys
{
    /** @var string[] */
    public const KEYS = [
        'IN8o112j2/wL92ndHRm9/r2f3YWI3g9x8y3EF+NlDAE=', // primary, created 2026-11-15
        'kihfILXjWcMvNIce+CPa1L8Y+ICrFbfKYkZnLUhrKrs=', // reserve, created 2026-11-15, kept offline
    ];
}
