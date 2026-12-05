<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

final class CurlTransport implements HttpTransport
{
    private const CONNECT_TIMEOUT = 10;

    public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new TransportException('Could not start the request');
        }
        $options = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
            // the certificate of the Gateway is always checked, and the request never follows a redirect elsewhere
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);

        $answer = curl_exec($curl);
        if ($answer === false) {
            $error = curl_error($curl);
            // connected and then lost: the request may have been carried out on the other side
            $sent = (float)curl_getinfo($curl, CURLINFO_PRETRANSFER_TIME) > 0;
            curl_close($curl);

            throw new TransportException($error !== '' ? $error : 'No answer', $sent);
        }
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return new HttpResponse($status, (string)$answer);
    }
}
