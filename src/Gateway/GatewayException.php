<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/**
 * A Gateway call that did not succeed. getMessage() is safe to show to a cPanel user: plain words, no seller name.
 * The raw answer (gatewayCode, gatewayMessage) is for the administrator's log only.
 */
final class GatewayException extends \RuntimeException
{
    /** No answer at all and nothing reached the Gateway: safe to repeat */
    public const KIND_NETWORK = 'network';
    /** The request was sent but no answer came back: it MAY have been carried out. Never repeat blindly. */
    public const KIND_NO_ANSWER = 'no_answer';
    /** The token is unknown, cancelled or not accepted */
    public const KIND_TOKEN = 'token';
    /** The request was refused as sent (a field is wrong or missing) */
    public const KIND_REQUEST = 'request';
    /** The certificate authority or the seller refused it (order state, names, validation) */
    public const KIND_REFUSED = 'refused';
    /** The Gateway or the seller is down or overloaded: retry later */
    public const KIND_UNAVAILABLE = 'unavailable';

    public function __construct(
        string $userMessage,
        public readonly string $kind,
        public readonly int $httpCode = 0,
        public readonly string $gatewayCode = '',
        public readonly string $gatewayMessage = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct($userMessage, $httpCode, $previous);
    }

    /** Worth trying again later without the user doing anything */
    public function isTemporary(): bool
    {
        return in_array($this->kind, [self::KIND_NETWORK, self::KIND_UNAVAILABLE], true);
    }
}
