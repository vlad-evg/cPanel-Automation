<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

use SslPlugin\Support\Redactor;
use SslPlugin\Support\TraceId;
use SslPlugin\Version;

/**
 * The Gateway API as the plugin uses it: every call is made with the certificate token alone. The token stands in
 * the place of the item ID and no Authorization header is sent (proven on both sellers' sandboxes, 2026-12-05).
 * A hosting server therefore never holds a reseller's API credentials.
 *
 * Calls return the decoded JSON answer. Failures throw GatewayException, whose message is safe to show to a
 * cPanel user and whose kind says what the caller may do next (see GatewayException::KIND_*).
 */
final class Client
{
    /** Reads answer quickly or not at all */
    public const READ_TIMEOUT = 30;
    /** Enrol and reissue wait for the certificate authority; the Gateway itself allows up to 4 minutes */
    public const WRITE_TIMEOUT = 250;

    private const CATEGORY = '/certificates/tls';

    /** @var null|callable(array<string,mixed>):void */
    private $logger;

    /** @param null|callable(array<string,mixed>):void $logger receives one entry per request, secrets already masked */
    public function __construct(
        private readonly HttpTransport $transport,
        private readonly Environment $environment,
        ?callable $logger = null
    ) {
        $this->logger = $logger;
    }

    /** The order as it stands: status, names, validation values per name */
    public function details(Token $token): array
    {
        return $this->request('GET', $token, '');
    }

    /**
     * Sends the details of a certificate that was bought without them: csr, common_name {name, validation_method},
     * contacts {administrator, technical}, optional alternative_names [{name, validation_method}].
     * Carries the order to the certificate authority, so a missing answer must not be repeated blindly.
     */
    public function complete(Token $token, array $order): array
    {
        return $this->request('PUT', $token, '', $order, true);
    }

    /**
     * Reissues with a new CSR: csr, common_name {name, validation_method}, existing_alternative_names (on the
     * certificate now) and submitted_alternative_names (the full list afterwards). Validation starts again.
     */
    public function reissue(Token $token, array $request): array
    {
        return $this->request('POST', $token, '', $request, true);
    }

    /**
     * The issued certificate: validity {begin, end} and files [{name, content}]. Refused while the order is pending,
     * and also while a reissue is pending, so the caller keeps its own copy of what is installed.
     */
    public function files(Token $token): array
    {
        return $this->request('GET', $token, '/files');
    }

    /** Switches one name to another validation method (http, https, dns, email); answers the new values to place */
    public function changeValidation(Token $token, string $name, string $method): array
    {
        return $this->request('PATCH', $token, '/validation/change', ['domain' => ['name' => $name, 'validation_method' => $method]]);
    }

    /** Asks the certificate authority to look at the validation of these names again */
    public function recheckValidation(Token $token, array $names): void
    {
        if ($names !== []) {
            $this->request('POST', $token, '/validation/recheck', array_values($names));
        }
    }

    /** Sends the validation e-mails again (e-mail method only) */
    public function resendValidationEmail(Token $token): void
    {
        $this->request('POST', $token, '/validation/resend', null);
    }

    /**
     * @param mixed $body array = JSON body, null = no body
     * @param bool $carriesOrder true when the request changes the order at the certificate authority
     */
    private function request(string $method, Token $token, string $suffix, mixed $body = [], bool $carriesOrder = false): array
    {
        $path    = self::CATEGORY . '/' . rawurlencode($token->value()) . $suffix;
        $url     = $this->environment->baseUrl($token) . $path;
        $payload = is_array($body) && $body !== [] ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null;
        $timeout = $carriesOrder ? self::WRITE_TIMEOUT : self::READ_TIMEOUT;

        $headers = [
            'Accept: application/json',
            'User-Agent: cpanel-plugin/' . Version::current(),
            TraceId::HEADER . ': ' . TraceId::current(),
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        } elseif ($method !== 'GET') {
            // a request without a body (resend): some servers reject it without the length
            $headers[] = 'Content-Length: 0';
        }

        $started = microtime(true);
        try {
            $response = $this->transport->send($method, $url, $headers, $payload, $timeout);
        } catch (TransportException $e) {
            $kind = $carriesOrder && $e->sent ? GatewayException::KIND_NO_ANSWER : GatewayException::KIND_NETWORK;
            $this->log($method, $token, $suffix, $body, 0, $e->getMessage(), $started);

            throw new GatewayException(
                $kind === GatewayException::KIND_NO_ANSWER
                    ? 'The certificate service did not confirm the request. It may still have been carried out, so it will be checked before anything is sent again.'
                    : 'The certificate service could not be reached. It will be tried again automatically.',
                $kind,
                0,
                '',
                $e->getMessage(),
                $e
            );
        }
        $this->log($method, $token, $suffix, $body, $response->status, $response->body, $started);

        $success = $response->status >= 200 && $response->status < 300;
        $decoded = trim($response->body) === '' ? [] : json_decode($response->body, true);

        if ($success) {
            if (!is_array($decoded)) {
                // an order request the service took: it was carried out, only the answer is missing
                throw $carriesOrder
                    ? self::noAnswer($response->status, '', 'unreadable answer')
                    : new GatewayException('The certificate service sent an answer that could not be read.', GatewayException::KIND_UNAVAILABLE, $response->status);
            }

            return $decoded;
        }

        // an error page of a proxy (502, 504) is not JSON: it is reported by its HTTP code
        $code    = is_array($decoded) && is_scalar($decoded['code'] ?? null) ? (string)$decoded['code'] : '';
        $message = is_array($decoded) && is_scalar($decoded['message'] ?? null) ? (string)$decoded['message'] : '';
        $kind    = ErrorText::kind($response->status, $code);
        if ($carriesOrder && $response->status >= 500) {
            // a server error after an order request does not say the order was left alone: the Gateway can fail on
            // the seller's answer after the seller carried the request out (TSS reissue, 502 GEX-4, 2026-12-09)
            throw self::noAnswer($response->status, $code, Redactor::text($message, $token->value()));
        }

        throw new GatewayException(ErrorText::forUser($message, $response->status, $kind), $kind, $response->status, $code, Redactor::text($message, $token->value()));
    }

    private static function noAnswer(int $status, string $code, string $message): GatewayException
    {
        return new GatewayException(
            'The certificate service did not confirm the request. It may still have been carried out, so it will be checked before anything is sent again.',
            GatewayException::KIND_NO_ANSWER,
            $status,
            $code,
            $message
        );
    }

    private function log(string $method, Token $token, string $suffix, mixed $body, int $status, string $answer, float $started): void
    {
        if ($this->logger === null) {
            return;
        }
        try {
            $decoded = json_decode($answer, true);
            ($this->logger)([
                'method'   => $method,
                'path'     => self::CATEGORY . '/' . $token->masked() . $suffix,
                'vendor'   => $token->vendor(),
                'sandbox'  => $this->environment->mode() === Environment::SANDBOX,
                'status'   => $status,
                'seconds'  => round(microtime(true) - $started, 2),
                'trace_id' => TraceId::current(),
                'request'  => Redactor::data($body),
                'response' => is_array($decoded) ? Redactor::data($decoded) : Redactor::text(substr($answer, 0, 2000), $token->value()),
            ]);
        } catch (\Throwable) {
            // the log must never break a request
        }
    }
}
