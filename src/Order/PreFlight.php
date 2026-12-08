<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Panel\Domains;
use SslPlugin\Panel\ProofException;
use SslPlugin\Panel\ProofFiles;
use SslPlugin\Panel\ProofZones;

/**
 * Looks at the chosen names before the order is sent, the way the certificate authority will:
 *  - does the name point to this server: a short-lived test file is put on the website and read from outside;
 *  - do the domain's CAA records let a commercial certificate authority issue for it;
 *  - is a proxy (Cloudflare) in front of the website.
 *
 * Nothing here stops an order on its own. Problems come back as warnings the customer can confirm; where the
 * proof method is the plugin's choice and the DNS zone is kept on this server, a name that cannot be proven with a
 * file is switched to a DNS record instead. A look that cannot tell (no outside connection) says nothing.
 */
final class PreFlight
{
    /** CAA issuer domains of the authorities the sellers' products come from */
    public const KNOWN_CAS = [
        'sectigo.com', 'comodoca.com', 'comodo.com', 'usertrust.com', 'trust-provider.com',
        'digicert.com', 'symantec.com', 'thawte.com', 'geotrust.com', 'rapidssl.com', 'digicert.ne.jp', 'quovadisglobal.com',
    ];

    /** Cloudflare's published address ranges (cloudflare.com/ips) */
    private const PROXY_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** @var \Closure(string,int):array<int,array<string,mixed>> */
    private readonly \Closure $lookup;

    /**
     * @param \Closure(string):?string $fetch reads a web address: its content, '' when it answers without it, null when it cannot tell
     * @param (\Closure(string,int):array<int,array<string,mixed>>)|null $lookup DNS records of a name (dns_get_record by default)
     */
    public function __construct(
        private readonly Domains $domains,
        private readonly ProofFiles $files,
        private readonly ProofZones $zones,
        private readonly \Closure $fetch,
        ?\Closure $lookup = null,
    ) {
        $this->lookup = $lookup ?? static function (string $name, int $type): array {
            $rows = @dns_get_record($name, $type);

            return is_array($rows) ? $rows : [];
        };
    }

    /**
     * @return array{warnings:array<int,array{name:string,text:string}>,notes:array<int,array{name:string,text:string}>,dns:string[]}
     *         warnings need the customer's confirmation; notes are only told; dns = names to prove with a DNS record instead
     */
    public function check(EnrollRequest $request): array
    {
        $warnings = $notes = $dns = [];
        $caaSeen  = [];
        foreach ($request->names() as $name) {
            $wildcard = str_starts_with($name, '*.');
            $host     = $wildcard ? substr($name, 2) : $name;

            // CAA: the closest set of records up the name decides (RFC 8659), checked once per set
            [$at, $allowed] = $this->caa($host, $wildcard);
            if ($allowed !== null && !isset($caaSeen[$at . ($wildcard ? '*' : '')]) && !self::allowsKnown($allowed)) {
                $caaSeen[$at . ($wildcard ? '*' : '')] = true;
                $list       = array_values(array_filter($allowed, static fn (string $d): bool => $d !== ''));
                $warnings[] = ['name' => $name, 'text' => $list === []
                    ? 'The CAA record of ' . $at . ' allows no certificate authority to issue certificates, so the order will be refused. Remove that record or add the authority of your certificate to it.'
                    : 'The CAA record of ' . $at . ' allows only ' . implode(', ', $list) . '. The authority of your certificate is not on that list, so the order will be refused. Add it to the CAA record (for example "sectigo.com" or "digicert.com") or remove the record.'];
            }

            if ($request->methodFor($name) !== EnrollRequest::PROOF_FILE) {
                continue;
            }
            // the plugin may switch a name to a DNS record only when the customer left the method to it
            $canSwitch = $request->proof === EnrollRequest::PROOF_AUTO && ($this->zones->authority($host)['local'] ?? false) === true;

            $addresses = $this->addresses($host);
            if ($addresses === []) {
                if ($canSwitch) {
                    $dns[]   = $name;
                    $notes[] = ['name' => $name, 'text' => $name . ' does not point to any server yet, so it is proven with a DNS record instead of a file.'];
                } else {
                    $warnings[] = ['name' => $name, 'text' => $name . ' does not point to any server yet. The certificate authority cannot see a validation file on it. Point the domain to this server first, or choose a DNS record as the proof.'];
                }
                continue;
            }
            if (array_filter($addresses, self::isProxy(...)) !== []) {
                $notes[] = ['name' => $name, 'text' => $name . ' is served through Cloudflare. Visitors see the certificate Cloudflare shows them; this certificate protects the connection between Cloudflare and this server.'];
            }

            $seen = $this->look($name);
            if ($seen === false) {
                if ($canSwitch) {
                    $dns[]   = $name;
                    $notes[] = ['name' => $name, 'text' => 'A test file placed on ' . $name . ' could not be seen from outside, so it is proven with a DNS record instead.'];
                } else {
                    $warnings[] = ['name' => $name, 'text' => 'A test file placed on ' . $name . ' could not be seen from outside. The domain may point to another server, or something in front of the website (a redirect, a firewall, a proxy) hides the file. The certificate authority would not see it either.'];
                }
            }
        }

        return ['warnings' => $warnings, 'notes' => $notes, 'dns' => array_values(array_unique($dns))];
    }

    /** True when the CAA list names one of the authorities the sellers use (or the list is empty: nothing restricts). */
    public static function allowsKnown(array $allowed): bool
    {
        foreach ($allowed as $issuer) {
            if (in_array($issuer, self::KNOWN_CAS, true)) {
                return true;
            }
        }

        return false;
    }

    public static function isProxy(string $address): bool
    {
        $binary = @inet_pton($address);
        if ($binary === false) {
            return false;
        }
        foreach (self::PROXY_RANGES as $range) {
            [$net, $bits] = explode('/', $range);
            $netBinary    = inet_pton($net);
            if ($netBinary === false || strlen($netBinary) !== strlen($binary)) {
                continue;
            }
            $bits  = (int)$bits;
            $bytes = intdiv($bits, 8);
            if (substr($binary, 0, $bytes) !== substr($netBinary, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($binary[$bytes]) ^ ord($netBinary[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The issuers the closest CAA record set allows for this name, and where that set sits.
     * Null when no CAA record is found up to the domain itself (anything may issue).
     *
     * @return array{0:string,1:string[]|null}
     */
    private function caa(string $host, bool $wildcard): array
    {
        $labels = explode('.', $host);
        while (count($labels) >= 2) {
            $at   = implode('.', $labels);
            $rows = array_values(array_filter(($this->lookup)($at, DNS_CAA), static fn (array $r): bool => in_array(strtolower((string)($r['tag'] ?? '')), ['issue', 'issuewild'], true)));
            if ($rows !== []) {
                $tags = array_map(static fn (array $r): string => strtolower((string)$r['tag']), $rows);
                // a wildcard is governed by issuewild when there is one, else by issue
                $use     = $wildcard && in_array('issuewild', $tags, true) ? 'issuewild' : 'issue';
                $allowed = [];
                foreach ($rows as $row) {
                    if (strtolower((string)$row['tag']) === $use) {
                        $allowed[] = strtolower(trim(explode(';', (string)($row['value'] ?? ''))[0]));
                    }
                }
                if ($allowed === [] && $use === 'issue') {
                    // only issuewild records: plain names are not restricted
                    return [$at, null];
                }

                return [$at, array_values(array_unique($allowed))];
            }
            array_shift($labels);
        }

        return ['', null];
    }

    /** @return string[] */
    private function addresses(string $host): array
    {
        $found = [];
        foreach ([[DNS_A, 'ip'], [DNS_AAAA, 'ipv6']] as [$type, $field]) {
            foreach (($this->lookup)($host, $type) as $row) {
                if (is_string($row[$field] ?? null) && $row[$field] !== '') {
                    $found[] = $row[$field];
                }
            }
        }

        return $found;
    }

    /** True: the test file was seen; false: the address answered without it; null: cannot tell. */
    private function look(string $name): ?bool
    {
        $owner = $this->domains->owner($name);
        if ($owner === null || !is_string($owner['root'] ?? null) || $owner['root'] === '') {
            return null;
        }
        $file    = 'check-' . bin2hex(random_bytes(8)) . '.txt';
        $content = bin2hex(random_bytes(16));
        try {
            $path = $this->files->place($owner['root'], $file, $content);
        } catch (ProofException) {
            return null;
        }
        try {
            $seen = ($this->fetch)('http://' . $name . '/.well-known/pki-validation/' . $file);
        } finally {
            $this->files->remove($path);
        }
        if ($seen === null) {
            return null;
        }

        return trim($seen) === $content;
    }
}
