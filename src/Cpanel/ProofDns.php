<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * The validation record in the domain's DNS zone, when that zone is kept on this server.
 * Uses cPanel's own zone editor calls, so the account can only ever touch its own zones.
 */
final class ProofDns implements \SslPlugin\Panel\ProofZones
{
    public const TYPES = ['TXT', 'CNAME'];
    private const TTL  = 300;

    public function __construct(private readonly Uapi $uapi)
    {
    }

    /**
     * Where the DNS of a name lives.
     *
     * @return array{zone:string,local:bool} zone is '' when cPanel knows no zone for the name
     */
    public function authority(string $name): array
    {
        $name = self::plain($name);
        try {
            $rows = (array)$this->uapi->call('DNS', 'has_local_authority', ['domain' => $name]);
        } catch (UapiException $e) {
            return ['zone' => '', 'local' => false];
        }
        $row = is_array($rows[0] ?? null) ? $rows[0] : [];

        return ['zone' => self::plain((string)($row['zone'] ?? '')), 'local' => (int)($row['local_authority'] ?? 0) === 1];
    }

    /**
     * Adds the record unless the very same one is already there.
     *
     * @throws ProofException with a reason the customer can read
     */
    public function place(string $zone, string $host, string $type, string $value): void
    {
        [$zone, $host, $type, $value] = $this->checked($zone, $host, $type, $value);
        try {
            $parsed = $this->parse($zone);
            if ($this->find($parsed['records'], $host, $type, $value) !== []) {
                return;
            }
            $this->uapi->call('DNS', 'mass_edit_zone', [
                'zone'   => $zone,
                'serial' => $parsed['serial'],
                'add'    => (string)json_encode(['dname' => $host . '.', 'ttl' => self::TTL, 'record_type' => $type, 'data' => [$type === 'CNAME' ? $value . '.' : $value]]),
            ]);
        } catch (UapiException $e) {
            throw new ProofException('cPanel could not add the DNS record. ' . $e->getMessage());
        }
    }

    /** Removes a record this class added earlier; a record that is no longer there is fine. */
    public function remove(string $zone, string $host, string $type, string $value): void
    {
        try {
            [$zone, $host, $type, $value] = $this->checked($zone, $host, $type, $value);
            $parsed = $this->parse($zone);
            $lines  = $this->find($parsed['records'], $host, $type, $value);
            if ($lines === []) {
                return;
            }
            $this->uapi->call('DNS', 'mass_edit_zone', ['zone' => $zone, 'serial' => $parsed['serial'], 'remove' => (string)$lines[0]]);
        } catch (UapiException | ProofException $e) {
            // a leftover validation record harms nothing; it is tried again with the next cleanup
        }
    }

    /** The full record name for a host the Gateway reported ("_abc", "_abc.example.com", "@" or ""). */
    public static function fullHost(string $host, string $name): string
    {
        $host = self::plain($host);
        $name = self::plain(str_starts_with($name, '*.') ? substr($name, 2) : $name);
        if ($host === '' || $host === '@') {
            return $name;
        }

        return $host === $name || str_ends_with($host, '.' . $name) ? $host : $host . '.' . $name;
    }

    /** @return array{0:string,1:string,2:string,3:string} */
    private function checked(string $zone, string $host, string $type, string $value): array
    {
        $zone  = self::plain($zone);
        $host  = self::plain($host);
        $type  = strtoupper(trim($type));
        $value = trim($value);
        if ($type === 'CNAME') {
            $value = self::plain($value);
        }
        $label = '/^(?:\*\.)?(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?$/';
        if (!in_array($type, self::TYPES, true) || $zone === '' || !preg_match($label, $host) || ($host !== $zone && !str_ends_with($host, '.' . $zone))) {
            throw new ProofException('The certificate authority gave a DNS record the plugin does not accept.');
        }
        if ($value === '' || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f"\\\\]/', $value) || ($type === 'CNAME' && !preg_match($label, $value))) {
            throw new ProofException('The certificate authority gave a DNS record value the plugin does not accept.');
        }

        return [$zone, $host, $type, $value];
    }

    /** @return array{serial:string,records:array<int,array{line:int,host:string,type:string,data:string[]}>} */
    private function parse(string $zone): array
    {
        $serial  = '';
        $records = [];
        foreach ((array)$this->uapi->call('DNS', 'parse_zone', ['zone' => $zone]) as $row) {
            if (!is_array($row) || ($row['type'] ?? '') !== 'record') {
                continue;
            }
            $data = array_map(static fn ($v): string => (string)base64_decode((string)$v, true), (array)($row['data_b64'] ?? []));
            $type = strtoupper((string)($row['record_type'] ?? ''));
            if ($type === 'SOA') {
                $serial = (string)($data[2] ?? '');
                continue;
            }
            $records[] = ['line' => (int)($row['line_index'] ?? -1), 'host' => self::plain((string)base64_decode((string)($row['dname_b64'] ?? ''), true)), 'type' => $type, 'data' => $data];
        }
        if ($serial === '') {
            throw new UapiException('DNS::parse_zone', [], 'The DNS zone could not be read.');
        }

        return ['serial' => $serial, 'records' => $records];
    }

    /**
     * @param array<int,array{line:int,host:string,type:string,data:string[]}> $records
     * @return int[] line numbers of the matching records
     */
    private function find(array $records, string $host, string $type, string $value): array
    {
        $lines = [];
        foreach ($records as $record) {
            // a zone may list names relative to itself or in full
            $recordHost = $record['host'];
            if ($record['type'] !== $type || ($recordHost !== $host && !str_starts_with($host, $recordHost . '.'))) {
                continue;
            }
            $data = $type === 'CNAME' ? self::plain($record['data'][0] ?? '') : implode('', $record['data']);
            if ($data === $value) {
                $lines[] = $record['line'];
            }
        }

        return $lines;
    }

    private static function plain(string $name): string
    {
        return rtrim(strtolower(trim($name)), '.');
    }
}
