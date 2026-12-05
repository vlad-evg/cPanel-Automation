<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * Builds a certificate request for a key cPanel already holds, with the domain name as its only field.
 *
 * Used for domain-validated certificates: cPanel's own generator insists on country, state, city and
 * organisation, which a customer protecting a website should not be asked for and which the certificate
 * authority ignores anyway. Organisation-validated orders use KeyService::newCsr with real details instead.
 *
 * The extra names of an order are not put into the request: the Gateway takes them from the order itself.
 */
final class LocalCsr
{
    /**
     * @param string $keyPem the private key; used here and not kept
     * @return string the request in PEM
     */
    public static function build(string $keyPem, string $commonName): string
    {
        $commonName = KeyService::cleanNames([$commonName])[0];
        if (strlen($commonName) > 64) {
            throw new \InvalidArgumentException('The main domain name is too long for a certificate (64 characters at most).');
        }
        $key = @openssl_pkey_get_private($keyPem);
        if ($key === false) {
            throw new UapiException('LocalCsr', [], 'The private key could not be read.');
        }
        $csr = @openssl_csr_new(['commonName' => $commonName], $key, ['digest_alg' => 'sha256', 'config' => __DIR__ . '/csr.cnf']);
        $pem = '';
        if ($csr === false || $csr === true || !openssl_csr_export($csr, $pem)) {
            throw new UapiException('LocalCsr', [], 'The certificate request could not be created.');
        }
        while (openssl_error_string() !== false) {
            // drain OpenSSL's message queue so later calls do not report these
        }

        return trim($pem);
    }

    /** @return array<string,string> the subject fields of a request, for checks */
    public static function subject(string $csrPem): array
    {
        $subject = @openssl_csr_get_subject($csrPem, false);

        return is_array($subject) ? array_map('strval', $subject) : [];
    }

    /** True when the request was made for this private key. */
    public static function matchesKey(string $csrPem, string $keyPem): bool
    {
        $fromCsr = @openssl_csr_get_public_key($csrPem);
        $fromKey = @openssl_pkey_get_private($keyPem);
        if ($fromCsr === false || $fromKey === false) {
            return false;
        }
        $a = openssl_pkey_get_details($fromCsr);
        $b = openssl_pkey_get_details($fromKey);

        return is_array($a) && is_array($b) && isset($a['key'], $b['key']) && hash_equals($a['key'], $b['key']);
    }
}
