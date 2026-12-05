<?php

declare(strict_types=1);

namespace SslPlugin\Web;

/**
 * Makes sure a change request was sent by our own form in this cPanel session.
 *
 * cPanel puts a secret session token into every URL (/cpsess1234567890/). The hidden field is derived
 * from it, the account and the action, so a form cannot be replayed in another session, for another
 * account or for another action. Changes are accepted by POST only.
 */
final class FormGuard
{
    public const FIELD = 'sp_form';

    public function __construct(private readonly string $sessionToken, private readonly string $user)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self((string)(getenv('cp_security_token') ?: ''), (string)(getenv('REMOTE_USER') ?: ''));
    }

    public function token(string $action): string
    {
        if ($this->sessionToken === '' || $this->user === '') {
            // without a cPanel session there is nothing to bind to: no token is ever valid
            return '';
        }

        return hash_hmac('sha256', 'sslplugin|' . $this->user . '|' . $action, $this->sessionToken);
    }

    /** @param array<string,mixed> $post */
    public function accepts(string $action, string $method, array $post): bool
    {
        $expected = $this->token($action);
        $given    = $post[self::FIELD] ?? '';

        return strtoupper($method) === 'POST' && $expected !== '' && is_string($given) && hash_equals($expected, $given);
    }
}
