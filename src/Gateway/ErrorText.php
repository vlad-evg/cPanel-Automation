<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/**
 * Turns a Gateway error into a sentence a website owner can read, without naming the seller behind the hosting
 * company (the cPanel side is white-label). Certificate authority names stay: they are the product the customer bought.
 */
final class ErrorText
{
    private const SELLER_NAMES = '/\b(the\s*ssl\s*store|thesslstore|sslstore|gogetssl|go\s*get\s*ssl|ssl\s*center|tss|ggs)\b/i';
    /** a web or e-mail address of a seller, taken out whole: "my.<seller>.com/orders/5" must not leave "my." and ".com" behind */
    private const SELLER_ADDRESSES = '~(?:https?://)?(?:[a-z0-9._%+-]+@)?(?:[a-z0-9-]+\.)*(?:thesslstore|gogetssl|sslcenter)\.[a-z]{2,}(?:/[^\s"\'<>]*)?~i';

    public static function kind(int $httpCode, string $gatewayCode): string
    {
        if ($httpCode === 401 || $httpCode === 403 || $httpCode === 404) {
            return GatewayException::KIND_TOKEN;
        }
        if ($httpCode >= 500 || $httpCode === 429) {
            return GatewayException::KIND_UNAVAILABLE;
        }

        // VAX-n is the Gateway's own check of the request; anything else at 4xx comes from the seller or the CA
        return str_starts_with($gatewayCode, 'VAX') ? GatewayException::KIND_REQUEST : GatewayException::KIND_REFUSED;
    }

    public static function forUser(string $gatewayMessage, int $httpCode, string $kind): string
    {
        if ($kind === GatewayException::KIND_TOKEN) {
            return 'This token was not accepted. Please check that it is complete, or ask your hosting provider for a new one.';
        }
        if ($kind === GatewayException::KIND_UNAVAILABLE) {
            return 'The certificate service is temporarily unavailable. Nothing was lost; it will be tried again automatically.';
        }
        $message = self::clean($gatewayMessage);
        if ($message === '') {
            return 'The certificate service could not process the request (code ' . $httpCode . ').';
        }

        return $message . '.';
    }

    /** "Vendor returns error:ErrorCode:x|ErrorMessage:y" becomes "y"; seller names become "the certificate service" */
    public static function clean(string $message): string
    {
        $message = trim($message);
        if (preg_match('/ErrorMessage[:=]\s*(.+)$/is', $message, $match)) {
            $message = trim($match[1]);
        }
        $message = trim((string)preg_replace('/^Vendor returns error:\s*/i', '', $message));
        $message = (string)preg_replace(self::SELLER_ADDRESSES, 'the certificate service', $message);
        $message = (string)preg_replace(self::SELLER_NAMES, 'the certificate service', $message);
        $message = (string)preg_replace('/\s+/', ' ', $message);

        return rtrim($message, '!. ');
    }
}
