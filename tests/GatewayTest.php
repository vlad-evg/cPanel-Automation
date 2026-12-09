<?php

declare(strict_types=1);

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\ErrorText;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\HttpTransport;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Support\Redactor;

// made-up tokens in the two real formats (40 bytes -> 54 base64 characters; 64 hex characters)
$tss = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
$ggs = str_repeat('0123456789abcdef', 4);

$client = static function (FakeTransport $transport, string $mode = Environment::PRODUCTION, ?array &$log = null): Client {
    return new Client($transport, new Environment($mode), static function (array $entry) use (&$log): void {
        $log[] = $entry;
    });
};

return [
    'token: both formats are recognised' => static function () use ($tss, $ggs): void {
        same(54, strlen($tss));
        same(Token::VENDOR_TSS, Token::parse($tss)->vendor());
        same(Token::VENDOR_GGS, Token::parse($ggs)->vendor());
    },
    'token: pasted with spaces, quotes, padding or upper case' => static function () use ($tss, $ggs): void {
        same($tss, Token::parse("  \"$tss==\"\n")->value());
        same($ggs, Token::parse(strtoupper($ggs) . "\r\n")->value());
        same($ggs, Token::parse(substr($ggs, 0, 30) . "\n" . substr($ggs, 30))->value(), 'line break in the middle');
    },
    'token: anything else is refused with a readable sentence' => static function () use ($ggs): void {
        foreach (['', 'hello', substr($ggs, 1), $ggs . 'a', str_repeat('!', 54), str_repeat('A', 53)] as $bad) {
            $e = throws(InvalidTokenException::class, static fn () => Token::parse($bad), var_export($bad, true));
            check(str_contains($e->getMessage(), 'token'), 'a sentence about the token');
        }
    },
    'token: never printed whole' => static function () use ($tss): void {
        $token = Token::parse($tss);
        check(!str_contains((string)$token, $tss), 'string conversion is masked');
        check(!str_contains(print_r($token->__debugInfo(), true), $tss), 'debug output is masked');
        same(16, strlen($token->fingerprint()));
    },
    'request: token in the path, no Authorization header, trace ID sent' => static function () use ($client, $tss): void {
        $transport = new FakeTransport(new HttpResponse(200, '{"order":{"status":"pending"}}'));
        $answer    = $client($transport)->details(Token::parse($tss));
        same('pending', $answer['order']['status']);
        same('GET', $transport->sent[0]['method']);
        same('https://my.gogetssl.com/whmcs/v2/certificates/tls/' . rawurlencode($tss), $transport->sent[0]['url']);
        $headers = implode("\n", $transport->sent[0]['headers']);
        check(stripos($headers, 'Authorization') === false, 'no Authorization header');
        check((bool)preg_match('/^X-Trace-Id: [0-9a-f]{32}$/m', $headers), 'trace ID header');
        same(Client::READ_TIMEOUT, $transport->sent[0]['timeout']);
    },
    'request: sandbox moves only TheSSLStore tokens' => static function () use ($client, $tss, $ggs): void {
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $api       = $client($transport, Environment::SANDBOX);
        $api->details(Token::parse($tss));
        $api->details(Token::parse($ggs));
        check(str_starts_with($transport->sent[0]['url'], 'https://sandbox.gogetssl.com/whmcs/v2/'), 'TSS token on the sandbox host');
        check(str_starts_with($transport->sent[1]['url'], 'https://my.gogetssl.com/whmcs/v2/'), 'GGS token on the main host');
    },
    'request: methods, paths, bodies and timeouts of each call' => static function () use ($client, $ggs): void {
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $api       = $client($transport);
        $token     = Token::parse($ggs);
        $base      = 'https://my.gogetssl.com/whmcs/v2/certificates/tls/' . $ggs;

        $api->complete($token, ['csr' => 'CSR', 'common_name' => ['name' => 'example.com', 'validation_method' => 'http']]);
        $api->reissue($token, ['csr' => 'CSR']);
        $api->files($token);
        $api->changeValidation($token, 'example.com', 'dns');
        $api->recheckValidation($token, ['a' => 'example.com']);
        $api->resendValidationEmail($token);
        $api->recheckValidation($token, []);

        same(6, count($transport->sent), 'an empty recheck sends nothing');
        same(['PUT', $base, Client::WRITE_TIMEOUT], [$transport->sent[0]['method'], $transport->sent[0]['url'], $transport->sent[0]['timeout']]);
        same(['POST', $base, Client::WRITE_TIMEOUT], [$transport->sent[1]['method'], $transport->sent[1]['url'], $transport->sent[1]['timeout']]);
        same(['GET', $base . '/files'], [$transport->sent[2]['method'], $transport->sent[2]['url']]);
        same(['PATCH', $base . '/validation/change'], [$transport->sent[3]['method'], $transport->sent[3]['url']]);
        same('{"domain":{"name":"example.com","validation_method":"dns"}}', $transport->sent[3]['body']);
        same('["example.com"]', $transport->sent[4]['body'], 'recheck sends a plain list');
        same(null, $transport->sent[5]['body']);
        check(in_array('Content-Length: 0', $transport->sent[5]['headers'], true), 'length header on a request without a body');
    },
    'answer: 204 and an empty body are an empty result' => static function () use ($client, $ggs): void {
        $transport = new FakeTransport(new HttpResponse(204, ''));
        $client($transport)->recheckValidation(Token::parse($ggs), ['example.com']);
        same([], $client(new FakeTransport(new HttpResponse(200, '')))->details(Token::parse($ggs)));
    },
    'error: unknown token' => static function () use ($client, $ggs): void {
        $e = throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(401, '{"code":"AUX-1","message":"Authentication failed"}')))->details(Token::parse($ggs)));
        same(GatewayException::KIND_TOKEN, $e->kind);
        same('AUX-1', $e->gatewayCode);
        check(str_contains($e->getMessage(), 'token was not accepted'), 'a sentence the user can act on');
        check(!$e->isTemporary(), 'not retried automatically');
    },
    'error: seller refusal is cleaned and names no seller' => static function () use ($client, $ggs): void {
        $body = '{"code":"TSS-9009","message":"Vendor returns error:ErrorCode:-9009|ErrorMessage:TheSSLStore order is not active for GoGetSSL!"}';
        $e    = throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(400, $body)))->files(Token::parse($ggs)));
        same(GatewayException::KIND_REFUSED, $e->kind);
        same('the certificate service order is not active for the certificate service.', $e->getMessage());
        check(str_contains($e->gatewayMessage, 'TheSSLStore'), 'the raw text stays for the administrator log');
    },
    'error: request check, outage and proxy error page' => static function () use ($client, $ggs): void {
        $token = Token::parse($ggs);
        $e     = throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(400, '{"code":"VAX-1","message":"csr is required."}')))->complete($token, ['x' => 1]));
        same([GatewayException::KIND_REQUEST, 'csr is required.'], [$e->kind, $e->getMessage()]);
        $e = throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(502, '<html>Bad Gateway</html>')))->details($token));
        same(GatewayException::KIND_UNAVAILABLE, $e->kind);
        check($e->isTemporary(), 'retried automatically');
        $e = throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(200, 'not json')))->details($token));
        same(GatewayException::KIND_UNAVAILABLE, $e->kind);
    },
    'error: no answer to an order request is not the same as never sent' => static function () use ($client, $ggs): void {
        $token = Token::parse($ggs);
        $e     = throws(GatewayException::class, static fn () => $client(new FakeTransport(new TransportException('timed out', true)))->complete($token, ['csr' => 'x']));
        same(GatewayException::KIND_NO_ANSWER, $e->kind);
        check(!$e->isTemporary(), 'must be checked before anything is sent again');
        $e = throws(GatewayException::class, static fn () => $client(new FakeTransport(new TransportException('could not resolve host', false)))->complete($token, ['csr' => 'x']));
        same(GatewayException::KIND_NETWORK, $e->kind);
        $e = throws(GatewayException::class, static fn () => $client(new FakeTransport(new TransportException('timed out', true)))->details($token));
        same(GatewayException::KIND_NETWORK, $e->kind, 'a read is always safe to repeat');
    },
    'error: a server error or unreadable success after an order request is an unknown outcome' => static function () use ($client, $ggs): void {
        $token = Token::parse($ggs);
        $gex4  = '{"code":"GEX-4","message":"Unexpected validation method: pre-validated (recent dcv reuse)"}';
        $e     = throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(502, $gex4)))->reissue($token, ['csr' => 'x']));
        same([GatewayException::KIND_NO_ANSWER, 502, 'GEX-4'], [$e->kind, $e->httpCode, $e->gatewayCode]);
        check(str_contains($e->gatewayMessage, 'pre-validated'), 'the raw text stays for the log');
        same(GatewayException::KIND_NO_ANSWER, throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(504, '<html>Gateway Timeout</html>')))->complete($token, ['csr' => 'x']))->kind);
        same(GatewayException::KIND_NO_ANSWER, throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(200, 'not json')))->complete($token, ['csr' => 'x']))->kind);
        same(GatewayException::KIND_UNAVAILABLE, throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(429, '{}')))->reissue($token, ['csr' => 'x']))->kind, 'busy: not taken');
        same(GatewayException::KIND_UNAVAILABLE, throws(GatewayException::class, static fn () => $client(new FakeTransport(new HttpResponse(502, $gex4)))->changeValidation($token, 'example.tld', 'http'))->kind, 'other calls unchanged');
    },
    'log: one entry per request, the token masked everywhere' => static function () use ($client, $tss): void {
        $log       = [];
        $transport = new FakeTransport(new HttpResponse(200, json_encode(['items' => [['token' => $tss, 'domains' => []]]])));
        $client($transport, Environment::SANDBOX, $log)->details(Token::parse($tss));
        same(1, count($log));
        check(!str_contains(json_encode($log), $tss), 'no token in the log entry');
        same(['GET', 200, Token::VENDOR_TSS, true], [$log[0]['method'], $log[0]['status'], $log[0]['vendor'], $log[0]['sandbox']]);
    },
    'log: a failing logger never breaks the request' => static function () use ($ggs): void {
        $api = new Client(new FakeTransport(new HttpResponse(200, '{"ok":true}')), new Environment(), static function (): void {
            throw new RuntimeException('disk full');
        });
        same(['ok' => true], $api->details(Token::parse($ggs)));
    },
    'redactor: private keys and secret fields' => static function () use ($ggs): void {
        $text = "before -----BEGIN PRIVATE KEY-----\nMIIabc\n-----END PRIVATE KEY----- after $ggs";
        $out  = Redactor::text($text, $ggs);
        check(!str_contains($out, 'MIIabc') && !str_contains($out, $ggs), 'key and token removed');
        $data = Redactor::data(['a' => ['token' => $ggs, 'name' => 'example.com'], 'password' => 'p4ssw0rd-long-enough']);
        same('example.com', $data['a']['name']);
        check(!str_contains(json_encode($data), $ggs) && !str_contains(json_encode($data), 'p4ssw0rd'), 'secret fields masked');
    },
    'error text: cleaning' => static function (): void {
        same('The value of the \'orderNumber\' argument is invalid', ErrorText::clean("Vendor returns error:errorMessage=The value of the 'orderNumber' argument is invalid!"));
        same('Unable to download certificates of pending/cancelled orders', ErrorText::clean('Unable to download certificates of pending/cancelled orders.'));
    },
];
