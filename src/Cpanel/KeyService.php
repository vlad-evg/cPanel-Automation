<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * Private keys and certificate requests, made and kept by cPanel itself (SSL/TLS > Private Keys).
 *
 * Every enrolment and every reissue gets a NEW key. The key text is only read when a certificate is
 * installed or exported; this class otherwise passes IDs around. Cleanup removes only keys the plugin
 * created and nothing still needs.
 */
final class KeyService
{
    public const TYPES = ['rsa-2048', 'rsa-4096', 'ecdsa-prime256v1', 'ecdsa-secp384r1'];
    public const DEFAULT_TYPE = 'rsa-2048';

    public function __construct(private readonly Uapi $uapi, private readonly string $label = 'SSL plugin')
    {
    }

    /**
     * @return array{id:string,type:string,created:int}
     */
    public function newKey(string $type = self::DEFAULT_TYPE, string $forName = ''): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Unsupported key type: ' . $type);
        }
        $data = $this->uapi->call('SSL', 'generate_key', [
            'keytype'       => $type,
            'friendly_name' => $this->friendlyName($forName),
        ]);
        $id = is_array($data) ? (string)($data['id'] ?? '') : '';
        if ($id === '') {
            throw new UapiException('SSL::generate_key', [], 'cPanel created no private key.');
        }

        return ['id' => $id, 'type' => $type, 'created' => (int)($data['created'] ?? time())];
    }

    /**
     * @param string[] $names the first is the common name
     * @return array{id:string,text:string,names:string[]}
     */
    public function newCsr(string $keyId, array $names, CsrSubject $subject): array
    {
        $names = self::cleanNames($names);
        $data  = $this->uapi->call('SSL', 'generate_csr', [
            'key_id'        => $keyId,
            'domains'       => implode(',', $names),
            'friendly_name' => $this->friendlyName($names[0]),
        ] + $subject->toUapi());

        $id   = is_array($data) ? (string)($data['id'] ?? '') : '';
        $text = is_array($data) ? trim((string)($data['text'] ?? '')) : '';
        if ($id === '' || !str_contains($text, 'BEGIN CERTIFICATE REQUEST')) {
            throw new UapiException('SSL::generate_csr', [], 'cPanel created no certificate request.');
        }

        return ['id' => $id, 'text' => $text, 'names' => $names];
    }

    /** The private key in PEM. Sensitive: use it, pass it on, never log or store it. */
    public function keyText(string $keyId): string
    {
        $data = $this->uapi->call('SSL', 'show_key', ['id' => $keyId]);
        $text = is_array($data) ? trim((string)($data['key'] ?? '')) : '';
        if (!str_contains($text, 'PRIVATE KEY')) {
            throw new UapiException('SSL::show_key', [], 'cPanel no longer has the private key of this certificate.');
        }

        return $text;
    }

    public function keyExists(string $keyId): bool
    {
        foreach ($this->listKeys() as $key) {
            if ($key['id'] === $keyId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Looks through the private keys kept in cPanel for the one a certificate was issued for, whoever put it
     * there (uploaded by the customer, moved with the account). Null when cPanel has no such key.
     *
     * @param string[] $certificates PEM; the first one that has a key wins
     * @return array{id:string,text:string}|null
     */
    public function findKeyFor(array $certificates, int $limit = 60): ?array
    {
        $found = null;
        foreach (array_slice($this->listKeys(), 0, $limit) as $key) {
            try {
                $text = $this->keyText($key['id']);
            } catch (UapiException $e) {
                continue;
            }
            foreach ($certificates as $certificate) {
                if (@openssl_x509_check_private_key($certificate, $text)) {
                    $found = ['id' => $key['id'], 'text' => $text];
                    break 2;
                }
            }
        }
        while (openssl_error_string() !== false) {
            // drain OpenSSL's message queue so later calls do not report these
        }

        return $found;
    }

    /**
     * Removes the plugin's own keys and requests that nothing needs any more.
     *
     * A key is kept when a record still refers to it ($keep) or when ANY certificate stored in cPanel
     * was issued for it, whoever installed that certificate.
     *
     * @param string[] $ownKeyIds keys the plugin created
     * @param string[] $ownCsrIds requests the plugin created
     * @param string[] $keep      keys still referred to by a record
     * @param string[] $keepCsrs  requests still referred to by a record
     * @return array{keys:string[],csrs:string[]} what was removed
     */
    public function cleanup(array $ownKeyIds, array $ownCsrIds, array $keep, array $keepCsrs = []): array
    {
        $removed = ['keys' => [], 'csrs' => []];

        foreach (array_diff(array_unique($ownCsrIds), $keepCsrs) as $csrId) {
            if ($this->delete('delete_csr', (string)$csrId)) {
                $removed['csrs'][] = (string)$csrId;
            }
        }

        $candidates = array_diff(array_unique($ownKeyIds), $keep);
        if ($candidates === []) {
            return $removed;
        }
        $certificateKeys = $this->publicPartsOfCertificates();
        $existing        = [];
        foreach ($this->listKeys() as $key) {
            $existing[$key['id']] = $key['public'];
        }
        foreach ($candidates as $keyId) {
            $keyId = (string)$keyId;
            if (!isset($existing[$keyId])) {
                $removed['keys'][] = $keyId; // already gone: forget it
                continue;
            }
            if ($existing[$keyId] !== '' && isset($certificateKeys[$existing[$keyId]])) {
                continue;
            }
            if ($this->delete('delete_key', $keyId)) {
                $removed['keys'][] = $keyId;
            }
        }

        return $removed;
    }

    /** @return array<int,array{id:string,public:string,name:string}> */
    public function listKeys(): array
    {
        $keys = [];
        foreach ((array)$this->uapi->call('SSL', 'list_keys') as $row) {
            if (is_array($row) && isset($row['id'])) {
                $keys[] = ['id' => (string)$row['id'], 'public' => self::publicPart($row), 'name' => (string)($row['friendly_name'] ?? '')];
            }
        }

        return $keys;
    }

    /**
     * Lower-cased, checked list of names for a request: host names and wildcards only.
     *
     * @param string[] $names
     * @return string[]
     */
    public static function cleanNames(array $names): array
    {
        $clean = [];
        foreach ($names as $name) {
            $name = strtolower(trim((string)$name));
            if ($name === '') {
                continue;
            }
            $host = str_starts_with($name, '*.') ? substr($name, 2) : $name;
            if (strlen($name) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/', $host)) {
                throw new \InvalidArgumentException('This is not a valid domain name: ' . $name);
            }
            $clean[$name] = $name;
        }
        if ($clean === []) {
            throw new \InvalidArgumentException('Please enter at least one domain name.');
        }

        return array_values($clean);
    }

    /** @return array<string,true> */
    private function publicPartsOfCertificates(): array
    {
        $parts = [];
        foreach ((array)$this->uapi->call('SSL', 'list_certs') as $row) {
            if (is_array($row) && ($part = self::publicPart($row)) !== '') {
                $parts[$part] = true;
            }
        }

        return $parts;
    }

    /** @param array<string,mixed> $row */
    private static function publicPart(array $row): string
    {
        $part = (string)($row['modulus'] ?? '');

        return $part !== '' ? $part : (string)($row['ecdsa_public'] ?? '');
    }

    private function delete(string $function, string $id): bool
    {
        try {
            $this->uapi->call('SSL', $function, ['id' => $id]);

            return true;
        } catch (UapiException $e) {
            return false;
        }
    }

    private function friendlyName(string $forName): string
    {
        return trim($this->label . ' ' . $forName . ' ' . gmdate('Y-m-d H:i'));
    }
}
