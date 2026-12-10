<?php

declare(strict_types=1);

namespace SslPlugin\Order;

/**
 * An issued certificate as it is installed: the certificate for our key, and the chain that leads to its issuer.
 * Built from whatever files the Gateway hands over, in whatever order and naming.
 */
final class CertBundle
{
    /** reference of the exception when the files hold a certificate, but for another private key */
    public const OTHER_KEY = 'OTHER-KEY';

    /**
     * @param string[] $names every name the certificate covers, lower case
     */
    private function __construct(
        public readonly string $certificate,
        /** the other certificates, nearest issuer first; '' when none came along */
        public readonly string $chain,
        public readonly string $fingerprint,
        public readonly string $serial,
        public readonly int $notBefore,
        public readonly int $notAfter,
        public readonly array $names,
    ) {
    }

    /**
     * Every certificate in the files, in PEM.
     *
     * @param array<int,mixed> $files
     * @return string[]
     */
    public static function certificates(array $files): array
    {
        $all = [];
        foreach ($files as $file) {
            $content = is_array($file) ? (string)($file['content'] ?? '') : '';
            preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $content, $found);
            foreach ($found[0] as $pem) {
                $all[] = trim($pem);
            }
        }

        return $all;
    }

    /**
     * @param array<int,mixed> $files entries {name, content} of the Gateway's files answer
     * @throws InstallException when no certificate in the files belongs to the key
     */
    public static function fromFiles(array $files, string $keyPem): self
    {
        return self::build($files, $keyPem);
    }

    /**
     * The certificate and its chain without a private key at hand (for downloading the public files only): the
     * certificate is the one that is not a CA.
     *
     * @param array<int,mixed> $files
     * @throws InstallException when the files hold no such certificate
     */
    public static function publicFiles(array $files): self
    {
        return self::build($files, null);
    }

    /** @param array<int,mixed> $files @param ?string $keyPem null = no key, pick the certificate that is not a CA */
    private static function build(array $files, ?string $keyPem): self
    {
        $all = [];
        foreach ($files as $file) {
            $content = is_array($file) ? (string)($file['content'] ?? '') : '';
            preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $content, $found);
            foreach ($found[0] as $pem) {
                $info = @openssl_x509_parse($pem);
                if (is_array($info)) {
                    $all[self::fingerprintOf($pem)] = ['pem' => trim($pem), 'info' => $info];
                }
            }
        }
        if ($all === []) {
            throw new InstallException('The certificate files could not be read.');
        }

        $leaf = null;
        foreach ($all as $print => $one) {
            $fits = $keyPem !== null
                ? @openssl_x509_check_private_key($one['pem'], $keyPem)
                : stripos((string)($one['info']['extensions']['basicConstraints'] ?? ''), 'CA:TRUE') === false;
            if ($fits) {
                $leaf = $print;
                break;
            }
        }
        if ($leaf === null) {
            if ($keyPem === null) {
                throw new InstallException('The certificate files could not be read.');
            }
            throw new InstallException('The certificate was issued for another private key than the one kept in ' . \SslPlugin\Panel\PanelName::get() . ', so it cannot be installed here.', self::OTHER_KEY);
        }

        // the chain, walking from the certificate to its issuer and on; anything left over goes last
        $rest    = $all;
        $current = $rest[$leaf];
        unset($rest[$leaf]);
        $chain = [];
        while ($rest !== []) {
            $next = null;
            foreach ($rest as $print => $one) {
                if (($one['info']['subject'] ?? null) == ($current['info']['issuer'] ?? false)) {
                    $next = $print;
                    break;
                }
            }
            if ($next === null) {
                break;
            }
            $current = $rest[$next];
            $chain[] = $current['pem'];
            unset($rest[$next]);
        }
        foreach ($rest as $one) {
            $chain[] = $one['pem'];
        }

        $info  = $all[$leaf]['info'];
        $names = [];
        foreach (explode(',', (string)($info['extensions']['subjectAltName'] ?? '')) as $entry) {
            $entry = trim($entry);
            if (stripos($entry, 'DNS:') === 0) {
                $names[] = strtolower(substr($entry, 4));
            }
        }
        $common = strtolower((string)(is_array($info['subject']['CN'] ?? null) ? ($info['subject']['CN'][0] ?? '') : ($info['subject']['CN'] ?? '')));
        if ($common !== '' && !in_array($common, $names, true)) {
            array_unshift($names, $common);
        }

        return new self(
            $all[$leaf]['pem'],
            implode("\n", $chain),
            $leaf,
            strtoupper((string)($info['serialNumberHex'] ?? '')),
            (int)($info['validFrom_time_t'] ?? 0),
            (int)($info['validTo_time_t'] ?? 0),
            $names,
        );
    }

    /** SHA-256 of the certificate itself, lower-case hex; '' when the text is not a certificate. */
    public static function fingerprintOf(string $pem): string
    {
        $print = @openssl_x509_fingerprint($pem, 'sha256');

        return is_string($print) ? strtolower($print) : '';
    }

    /** True when the certificate covers this website name (exactly, or through a wildcard one level up). */
    public function covers(string $name): bool
    {
        $name = strtolower($name);
        if (in_array($name, $this->names, true)) {
            return true;
        }
        $dot = strpos($name, '.');

        return $dot !== false && in_array('*' . substr($name, $dot), $this->names, true);
    }
}
