<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\ProofException;
use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

$token = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-proof-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};
$b64  = static fn (string ...$v): array => array_map('base64_encode', $v);
$zone = static fn (array $more = []): array => array_merge([
    ['type' => 'comment', 'line_index' => 0],
    ['type' => 'record', 'record_type' => 'SOA', 'line_index' => 3, 'dname_b64' => base64_encode('example.tld.'), 'data_b64' => $b64('ns1.host.tld.', 'root.host.tld.', '2026120501', '3600', '1800', '1209600', '86400')],
    ['type' => 'record', 'record_type' => 'A', 'line_index' => 9, 'dname_b64' => base64_encode('example.tld.'), 'data_b64' => $b64('192.0.2.1')],
], $more);
$uapi = static fn (string $dir, array $more = []): FakeUapi => new FakeUapi($more + [
    'DomainInfo::domains_data' => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html']],
    'DNS::has_local_authority' => [['zone' => 'example.tld', 'domain' => 'example.tld', 'local_authority' => 1]],
    'DNS::parse_zone'          => $zone(),
    'DNS::mass_edit_zone'      => ['new_serial' => '2026120502'],
]);
$order = static function (array $domains, string $status = 'pending'): Snapshot {
    return Snapshot::fromGateway(['order' => ['id' => 7, 'status' => $status], 'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => 'awaiting validation'], 'domains' => $domains]]]);
};
$file = ['name' => 'example.tld', 'method' => 'https', 'approved' => false, 'validation' => ['file_name' => 'ABC123.txt', 'value' => "hash-value\nca.example"]];
$dns  = ['name' => 'example.tld', 'method' => 'dns', 'approved' => false, 'validation' => ['host' => '_abc', 'type' => 'CNAME', 'value' => 'xyz.ca-validation.tld']];
$make = static function (string $dir, FakeUapi $uapi, FakeTransport $transport, ?\Closure $fetch = null) use ($token): array {
    $store  = new AccountStore($dir, 'server-a');
    $record = Record::create();
    $record->token = $token;
    $record->stage = Snapshot::STAGE_PENDING;
    $record->names = ['example.tld'];
    $store->update(static fn (StoreData $d) => $d->put($record));

    return [new Prover(new Client($transport, new Environment(Environment::SANDBOX)), $store, new AccountDomains($uapi), new ProofFile($dir), new ProofDns($uapi), $fetch), $store, $record->id];
};
$done = new FakeTransport(new HttpResponse(204, ''));

return [
    'proof file: written into the website folder, readable by the web server, safe to repeat' => static function () use ($home): void {
        $dir  = $home();
        $path = (new ProofFile($dir))->place($dir . '/public_html', 'ABC123.txt', "one\ntwo");
        same($dir . '/public_html/.well-known/pki-validation/ABC123.txt', $path);
        same("one\ntwo", file_get_contents($path));
        same('0644', substr(sprintf('%o', fileperms($path)), -4));
        $before = filemtime($path);
        (new ProofFile($dir))->place($dir . '/public_html', 'ABC123.txt', "one\ntwo");
        same($before, filemtime($path), 'an identical file is not rewritten');
        same([], glob(dirname($path) . '/*.tmp'), 'no temporary file is left');
    },
    'proof file: bad names, folders outside the home directory and links are refused' => static function () use ($home): void {
        $dir   = $home();
        $files = new ProofFile($dir);
        foreach (['../x.txt', 'a/b.txt', '.htaccess', '', 'x..y', "a\nb"] as $bad) {
            throws(ProofException::class, static fn () => $files->place($dir . '/public_html', $bad, 'x'), 'name ' . json_encode($bad));
        }
        throws(ProofException::class, static fn () => $files->place(sys_get_temp_dir(), 'A.txt', 'x'), 'outside home');
        throws(ProofException::class, static fn () => $files->place($dir . '/nowhere', 'A.txt', 'x'), 'missing folder');

        $other = $home();
        symlink($other, $dir . '/public_html/.well-known');
        throws(ProofException::class, static fn () => $files->place($dir . '/public_html', 'A.txt', 'x'), 'linked folder');
        check(!file_exists($other . '/pki-validation'), 'nothing was written through the link');
    },
    'proof file: remove deletes only a validation file of this account' => static function () use ($home): void {
        $dir   = $home();
        $files = new ProofFile($dir);
        $path  = $files->place($dir . '/public_html', 'A.txt', 'x');
        file_put_contents($dir . '/public_html/index.html', 'site');
        $files->remove($dir . '/public_html/index.html');
        check(is_file($dir . '/public_html/index.html'), 'another file stays');
        $files->remove($path);
        check(!file_exists($path), 'the validation file is gone');
        $files->remove($path);
    },
    'proof dns: adds the record with the zone serial, once' => static function () use ($home, $uapi, $zone, $b64): void {
        $fake = $uapi($home());
        (new ProofDns($fake))->place('example.tld', '_abc.example.tld', 'cname', 'XYZ.ca-validation.tld.');
        $sent = $fake->argumentsOf('DNS::mass_edit_zone');
        same(1, count($sent));
        same('2026120501', $sent[0]['serial']);
        same(['dname' => '_abc.example.tld.', 'ttl' => 300, 'record_type' => 'CNAME', 'data' => ['xyz.ca-validation.tld.']], json_decode($sent[0]['add'], true));

        $there = $uapi($home(), ['DNS::parse_zone' => $zone([['type' => 'record', 'record_type' => 'CNAME', 'line_index' => 20, 'dname_b64' => base64_encode('_abc.example.tld.'), 'data_b64' => $b64('xyz.ca-validation.tld.')]])]);
        (new ProofDns($there))->place('example.tld', '_abc.example.tld', 'CNAME', 'xyz.ca-validation.tld');
        same([], $there->argumentsOf('DNS::mass_edit_zone'), 'already there: nothing is sent');

        (new ProofDns($there))->remove('example.tld', '_abc.example.tld', 'CNAME', 'xyz.ca-validation.tld');
        same('20', $there->argumentsOf('DNS::mass_edit_zone')[0]['remove'], 'removed by its line');
    },
    'proof dns: records outside the zone and odd values are refused' => static function () use ($home, $uapi): void {
        $dns = new ProofDns($uapi($home()));
        throws(ProofException::class, static fn () => $dns->place('example.tld', '_abc.other.tld', 'TXT', 'v'), 'other zone');
        throws(ProofException::class, static fn () => $dns->place('example.tld', 'example.tld', 'A', '192.0.2.9'), 'type');
        throws(ProofException::class, static fn () => $dns->place('example.tld', 'example.tld', 'TXT', "a\nb"), 'line break');
        throws(ProofException::class, static fn () => $dns->place('example.tld', 'example.tld', 'TXT', 'a"b'), 'quote');
        same('_abc.example.tld', ProofDns::fullHost('_abc', '*.example.tld'));
        same('_abc.example.tld', ProofDns::fullHost('_ABC.example.tld.', 'example.tld'));
        same('example.tld', ProofDns::fullHost('@', 'example.tld'));
    },
    'prover: places the file, remembers it, asks the authority once' => static function () use ($home, $uapi, $make, $order, $file, $token): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(204, ''));
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport);

        $result = $prover->prove($id, $order([$file]));
        same('placed', $result['names'][0]['state']);
        check($result['asked'], 'the authority is asked right after placing');
        same("hash-value\nca.example", file_get_contents($dir . '/public_html/.well-known/pki-validation/ABC123.txt'));
        same('http://example.tld/.well-known/pki-validation/ABC123.txt', $result['names'][0]['file']['url']);
        same('file', $store->read()->get($id)->proofs['example.tld']['kind']);
        check(str_ends_with($transport->sent[0]['url'], '/validation/recheck') && $transport->sent[0]['body'] === '["example.tld"]', 'recheck call');

        $again = $prover->prove($id, $order([$file]));
        same('placed', $again['names'][0]['state']);
        check(!$again['asked'] && count($transport->sent) === 1, 'a second look does not ask again');

        $pressed = $prover->prove($id, $order([$file]), true);
        check(!$pressed['asked'] && $pressed['note'] !== '', 'pressing the button too soon is answered with a note');
        same(1, count($transport->sent));

        $store->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->recheckedAt = time() - 600;
            $d->put($r);
        });
        check($prover->prove($id, $order([$file]), true)['asked'], 'later the button asks again');
    },
    'prover: a file nobody can see from outside is reported' => static function () use ($home, $uapi, $make, $order, $file, $done): void {
        $dir = $home();
        [$prover, , $id] = $make($dir, $uapi($dir), $done, static fn (string $url): ?string => '<html>redirected</html>');
        check(str_contains($prover->prove($id, $order([$file]))['names'][0]['note'], 'does not show it'), 'looked at right after the file is placed');
        same('', $prover->prove($id, $order([$file]))['names'][0]['note'], 'not again on an ordinary page view');
        check(str_contains($prover->prove($id, $order([$file]), true)['names'][0]['note'], 'Use another way'), 'looked at when asked, and the way out is named');

        [$blind, , $id2] = $make($dir, $uapi($dir), $done, static fn (string $url): ?string => null);
        same('', $blind->prove($id2, $order([$file]), true)['names'][0]['note'], 'cannot tell = no warning');
    },
    'prover: a zone other name servers answer for gets the record too, and the customer still sees it' => static function () use ($home, $uapi, $order, $dns, $token): void {
        $dir   = $home();
        $zones = new class implements \SslPlugin\Panel\ProofZones {
            /** @var array<int,string[]> */
            public array $placed = [];
            /** @var array<int,string[]> */
            public array $removed = [];
            public bool $refuse = false;

            public function authority(string $name): array
            {
                return ['zone' => 'example.tld', 'local' => false, 'mirror' => true];
            }

            public function place(string $zone, string $host, string $type, string $value): void
            {
                if ($this->refuse) {
                    throw new ProofException('refused');
                }
                $this->placed[] = [$zone, $host, $type, $value];
            }

            public function remove(string $zone, string $host, string $type, string $value): void
            {
                $this->removed[] = [$zone, $host, $type, $value];
            }
        };
        $store  = new AccountStore($dir, 'server-a');
        $record = Record::create();
        $record->token = $token;
        $record->stage = Snapshot::STAGE_PENDING;
        $record->names = ['example.tld'];
        $store->update(static fn (StoreData $d) => $d->put($record));
        $transport = new FakeTransport(new HttpResponse(204, ''));
        $prover    = new Prover(new Client($transport, new Environment(Environment::SANDBOX)), $store, new AccountDomains($uapi($dir)), new ProofFile($dir), $zones, null);

        $result = $prover->prove($record->id, $order([$dns]));
        $row    = $result['names'][0];
        same('manual', $row['state'], 'still the customer\'s to check');
        same([['example.tld', '_abc.example.tld', 'CNAME', 'xyz.ca-validation.tld']], $zones->placed);
        check(str_contains($row['note'], 'added to the DNS zone on this server'), 'says what was done');
        same(['host' => '_abc.example.tld', 'type' => 'CNAME', 'value' => 'xyz.ca-validation.tld'], $row['dns']);
        same('dns', $store->read()->get($record->id)->proofs['example.tld']['kind'], 'remembered, so it is removed after the issue');
        check($result['asked'], 'the authority is asked to look');

        $prover->cleanup($record->id);
        same(1, count($zones->removed), 'taken away with the other proofs');

        $zones->refuse = true;
        $zones->placed = [];
        $again = $prover->prove($record->id, $order([$dns]))['names'][0];
        same('manual', $again['state']);
        check(str_contains($again['note'], 'not kept on this server'), 'a zone that refuses falls back to the plain instructions');
    },
    'prover: what cannot be placed comes back as instructions' => static function () use ($home, $uapi, $make, $order, $file, $dns, $done): void {
        $dir = $home();
        [$prover, $store, $id] = $make($dir, $uapi($dir, ['DNS::has_local_authority' => [['zone' => 'example.tld', 'local_authority' => 0]]]), $done);
        $row = $prover->prove($id, $order([$dns]))['names'][0];
        same('manual', $row['state']);
        same(['host' => '_abc.example.tld', 'type' => 'CNAME', 'value' => 'xyz.ca-validation.tld'], $row['dns']);
        check(str_contains($row['note'], 'not kept on this server'), 'says why');
        same(null, $store->read()->get($id)->proofs, 'nothing is remembered as placed');

        $foreign = ['name' => 'elsewhere.tld'] + $file;
        same('manual', $prover->prove($id, $order([$foreign]))['names'][0]['state'], 'a name of another account');

        chmod($dir . '/public_html', 0555);
        $row = $prover->prove($id, $order([$file]))['names'][0];
        chmod($dir . '/public_html', 0755);
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            same('manual', $row['state'], 'read-only website folder');
            same("hash-value\nca.example", $row['file']['content']);
        }
    },
    'prover: DNS on this server gets the record; e-mail and proven names are only reported' => static function () use ($home, $uapi, $make, $order, $dns, $done): void {
        $dir  = $home();
        $fake = $uapi($dir);
        [$prover, $store, $id] = $make($dir, $fake, $done);
        $rows = $prover->prove($id, $order([
            $dns,
            ['name' => 'www.example.tld', 'method' => 'email', 'approved' => false, 'validation' => ['email' => 'admin@example.tld']],
            ['name' => 'done.example.tld', 'method' => 'http', 'approved' => true],
        ]))['names'];
        same(['placed', 'email', 'proven'], array_column($rows, 'state'));
        same('admin@example.tld', $rows[1]['email']);
        same(1, count($fake->argumentsOf('DNS::mass_edit_zone')));
        same('dns', $store->read()->get($id)->proofs['example.tld']['kind']);
    },
    'prover: a failed recheck is not an error, and nothing happens once the order no longer waits' => static function () use ($home, $uapi, $make, $order, $file): void {
        $dir = $home();
        [$prover, , $id] = $make($dir, $uapi($dir), new FakeTransport(new TransportException('down', false)));
        $result = $prover->prove($id, $order([$file]));
        same('placed', $result['names'][0]['state']);
        check(!$result['asked'] && str_contains($result['note'], 'checks on its own'), 'explained');

        same([], $prover->prove($id, $order([$file], 'active'))['names'], 'issued: nothing to prove');
    },
    'prover: cleanup takes the proofs away again' => static function () use ($home, $uapi, $make, $order, $file, $done): void {
        $dir = $home();
        [$prover, $store, $id] = $make($dir, $uapi($dir), $done);
        $prover->prove($id, $order([$file]));
        $path = $dir . '/public_html/.well-known/pki-validation/ABC123.txt';
        check(is_file($path), 'placed');
        $prover->cleanup($id);
        check(!file_exists($path), 'file removed');
        same(null, $store->read()->get($id)->proofs);
        $prover->cleanup($id);
    },
];
