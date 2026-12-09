<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Looks at a page of the account's own website the way an outside visitor would, to see whether a
 * validation file is really visible. The answer is advice only: a server that cannot reach its own
 * public address says "cannot tell", never "not there".
 *
 * A website that sends every visitor to HTTPS is followed there once (same host, same path), as the
 * certificate authorities do; the certificate it shows on the way is not judged, it is about to be replaced.
 *
 * The file is read with a Range (the first 4 KB is all it takes). (Open)LiteSpeed answers a Range request for a
 * file changed in the last second with 412 Precondition Failed, and the look comes right after the file is
 * written, so a 412 is asked again once without the Range.
 */
final class WebLook
{
    /** @return string|null the content, '' when the address answers without the file, null when it cannot tell */
    public static function fetch(string $url): ?string
    {
        if (!function_exists('curl_init') || !preg_match('#^http://([a-z0-9.-]+)(/\.well-known/pki-validation/[A-Za-z0-9._-]+)$#', $url, $part)) {
            return null;
        }
        [$code, $body, $next] = self::get($url, false);
        if ($code === 412) {
            [$code, $body, $next] = self::get($url, false, false);
        }
        if ($code >= 301 && $code <= 308 && $next === 'https://' . $part[1] . $part[2]) {
            [$code, $body] = self::get($next, true);
            if ($code === 412) {
                [$code, $body] = self::get($next, true, false);
            }
        }
        if ($body === null || $code === 0 || $code >= 500) {
            return null;
        }

        return $code === 200 || $code === 206 ? $body : '';
    }

    /** @return array{0:int,1:?string,2:string} status, content (null when the call failed), where it points on */
    private static function get(string $url, bool $secure, bool $range = true): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_PROTOCOLS      => $secure ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_USERAGENT      => 'validation-self-check',
        ]);
        // without the Range a validation file is still tiny: a page of more than 64 KB is not read in full
        curl_setopt($curl, $range ? CURLOPT_RANGE : CURLOPT_MAXFILESIZE, $range ? '0-4095' : 65536);
        if ($secure) {
            curl_setopt_array($curl, [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
        }
        $body = curl_exec($curl);
        $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $next = (string)curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        curl_close($curl);

        return [$code, $body === false ? null : (string)$body, $next];
    }
}
