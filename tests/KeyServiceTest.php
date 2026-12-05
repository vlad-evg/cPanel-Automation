<?php

declare(strict_types=1);

use SslPlugin\Cpanel\CsrSubject;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\Uapi;
use SslPlugin\Cpanel\UapiException;

$subject = new CsrSubject('lv', ' Riga ', "Riga\n", 'Example  SIA');

return [
    'key: a new key is asked from cPanel with its type and a readable label' => static function (): void {
        $uapi = new FakeUapi(['SSL::generate_key' => ['id' => 'k1', 'created' => '1796456920', 'text' => '-----BEGIN RSA PRIVATE KEY-----']]);
        $key  = (new KeyService($uapi))->newKey('ecdsa-prime256v1', 'example.tld');
        same(['id' => 'k1', 'type' => 'ecdsa-prime256v1', 'created' => 1796456920], $key);
        $args = $uapi->argumentsOf('SSL::generate_key')[0];
        same('ecdsa-prime256v1', $args['keytype']);
        check(str_starts_with($args['friendly_name'], 'SSL plugin example.tld '), 'label names the plugin and the domain');
        check(!in_array('text', array_keys($key), true), 'the key text is not passed on');
    },
    'key: unknown types and an empty answer are refused' => static function (): void {
        throws(InvalidArgumentException::class, static fn () => (new KeyService(new FakeUapi([])))->newKey('rsa-1024'));
        throws(UapiException::class, static fn () => (new KeyService(new FakeUapi(['SSL::generate_key' => []])))->newKey());
    },
    'csr: names are cleaned, the subject is passed, the request text comes back' => static function () use ($subject): void {
        $uapi = new FakeUapi(['SSL::generate_csr' => ['id' => 'c1', 'text' => "-----BEGIN CERTIFICATE REQUEST-----\nMIIB\n-----END CERTIFICATE REQUEST-----\n"]]);
        $csr  = (new KeyService($uapi))->newCsr('k1', [' Example.TLD', 'www.example.tld', 'example.tld', '*.example.tld', ''], $subject);
        same('c1', $csr['id']);
        same(['example.tld', 'www.example.tld', '*.example.tld'], $csr['names']);
        $args = $uapi->argumentsOf('SSL::generate_csr')[0];
        same('example.tld,www.example.tld,*.example.tld', $args['domains']);
        same('k1', $args['key_id']);
        same(['LV', 'Riga', 'Riga', 'Example SIA'], [$args['countryName'], $args['stateOrProvinceName'], $args['localityName'], $args['organizationName']]);
        check(!isset($args['emailAddress']) && !isset($args['organizationalUnitName']), 'empty fields are left out');
    },
    'csr: bad names and bad subjects are refused before cPanel is asked' => static function () use ($subject): void {
        $uapi = new FakeUapi([]);
        foreach ([['exa mple.tld'], ['example'], ['*.*.example.tld'], ['-bad.example.tld'], ['a.tld; rm -rf /'], []] as $names) {
            throws(InvalidArgumentException::class, static fn () => (new KeyService($uapi))->newCsr('k1', $names, $subject), json_encode($names));
        }
        same([], $uapi->calls);
        throws(InvalidArgumentException::class, static fn () => new CsrSubject('Latvia', 'Riga', 'Riga', 'Org'));
        throws(InvalidArgumentException::class, static fn () => new CsrSubject('LV', '', 'Riga', 'Org'));
        throws(InvalidArgumentException::class, static fn () => new CsrSubject('LV', 'Riga', 'Riga', 'Org', '', 'not-an-address'));
    },
    'csr: cPanel\'s own refusal is passed on' => static function () use ($subject): void {
        $uapi = new FakeUapi(['SSL::generate_csr' => new UapiException('SSL::generate_csr', ['The key was not found.'])]);
        same('The key was not found.', throws(UapiException::class, static fn () => (new KeyService($uapi))->newCsr('gone', ['example.tld'], $subject))->getMessage());
    },
    'cleanup: only own, unused keys go; a key with a certificate in cPanel stays' => static function (): void {
        $uapi = new FakeUapi([
            'SSL::list_keys'  => [
                ['id' => 'own-unused', 'modulus' => 'aa'],
                ['id' => 'own-in-use', 'modulus' => 'bb'],
                ['id' => 'own-has-cert', 'modulus' => 'cc'],
                ['id' => 'own-ec-cert', 'modulus' => null, 'ecdsa_public' => 'ee'],
                ['id' => 'customers-own', 'modulus' => 'dd'],
            ],
            'SSL::list_certs' => [['id' => 'cert1', 'modulus' => 'cc'], ['id' => 'cert2', 'modulus' => null, 'ecdsa_public' => 'ee']],
            'SSL::delete_key' => [],
            'SSL::delete_csr' => static fn (array $a) => $a['id'] === 'csr-gone' ? new UapiException('SSL::delete_csr', ['not found']) : [],
        ]);
        $removed = (new KeyService($uapi))->cleanup(
            ['own-unused', 'own-in-use', 'own-has-cert', 'own-ec-cert', 'own-already-gone'],
            ['csr-old', 'csr-current', 'csr-gone'],
            ['own-in-use'],
            ['csr-current'],
        );
        same(['own-unused', 'own-already-gone'], $removed['keys']);
        same(['csr-old'], $removed['csrs']);
        same([['id' => 'own-unused']], $uapi->argumentsOf('SSL::delete_key'), 'only one key is really deleted');
    },
    'cleanup: nothing to do asks cPanel nothing' => static function (): void {
        $uapi = new FakeUapi([]);
        same(['keys' => [], 'csrs' => []], (new KeyService($uapi))->cleanup(['k1'], [], ['k1']));
        same([], $uapi->calls);
    },
    'uapi: a failed answer becomes an exception with cPanel\'s words' => static function (): void {
        same(['x' => 1], UapiException::unwrap('M::f', ['status' => 1, 'data' => ['x' => 1]]));
        $e = throws(UapiException::class, static fn () => UapiException::unwrap('M::f', ['status' => 0, 'errors' => ['First.', 'Second.']]));
        same('First. Second.', $e->getMessage());
        throws(UapiException::class, static fn () => UapiException::unwrap('M::f', null));
    },
];
