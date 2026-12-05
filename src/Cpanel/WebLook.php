<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * Looks at a page of the account's own website the way an outside visitor would, to see whether a
 * validation file is really visible. The answer is advice only: a server that cannot reach its own
 * public address says "cannot tell", never "not there".
 */
final class WebLook
{
    /** @return string|null the content, '' when the address answers without the file, null when it cannot tell */
    public static function fetch(string $url): ?string
    {
        if (!function_exists('curl_init') || !preg_match('#^http://[a-z0-9.-]+/\.well-known/pki-validation/[A-Za-z0-9._-]+$#', $url)) {
            return null;
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP,
            CURLOPT_USERAGENT      => 'validation-self-check',
            CURLOPT_RANGE          => '0-4095',
        ]);
        $body = curl_exec($curl);
        $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($body === false || $code === 0 || $code >= 500) {
            return null;
        }

        return $code === 200 || $code === 206 ? (string)$body : '';
    }
}
