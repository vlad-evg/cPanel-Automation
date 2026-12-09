<?php

declare(strict_types=1);

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Order\DomainState;
use SslPlugin\Order\RedeemException;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;

$tss = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');

// answers shaped like the real ones of 2026-12-05 (amounts and IDs made up)
$new = ['order' => ['id' => 1001, 'status' => 'pending', 'currency' => 'USD', 'total_amount' => 41.73],
    'items' => [['id' => 1001, 'type' => 'certificate', 'category' => 'tls', 'product_id' => 'sectigossl',
        'vendor' => ['id' => '', 'status' => 'enrollment link is not claim.'], 'domains' => [], 'contacts' => []]]];
$newGgs = ['order' => ['id' => 2002, 'status' => 'incomplete', 'total_amount' => 8.81],
    'items' => [['id' => 3003, 'type' => 'certificate', 'product_id' => 45, 'vendor' => ['id' => null, 'status' => null], 'domains' => []]]];
$pending = $new;
$pending['items'][0]['vendor']['status'] = 'Awaiting Validation';
$pending['items'][0]['domains'] = [
    ['name' => 'Example.TLD', 'method' => 'http', 'approved' => false, 'validation' => ['file_name' => 'ABC123.txt', 'value' => ['line1', 'line2']]],
    ['name' => 'www.example.tld', 'method' => 'dns-cname', 'validation' => ['host' => '_abc.www.example.tld', 'value' => 'xyz.ca.tld']],
    ['name' => 'mail.example.tld', 'method' => 'admin@example.tld'],
];
$issued = $pending;
$issued['order']['status'] = 'active';
$issued['items'][0]['vendor']['status'] = 'valid';

$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-test-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$redeemer = static function (array|HttpResponse $answer, string $dir): Redeemer {
    $response = $answer instanceof HttpResponse ? $answer : new HttpResponse(200, (string)json_encode($answer));
    $env      = new Environment(Environment::SANDBOX);

    return new Redeemer(new Client(new FakeTransport($response), $env), $env, new AccountStore($dir, 'server-a'));
};

return [
    'snapshot: a paid order nobody filled in yet is new, for both sellers' => static function () use ($new, $newGgs): void {
        $tss = Snapshot::fromGateway($new);
        same(Snapshot::STAGE_NEW, $tss->stage);
        same('sectigossl', $tss->productId);
        same('1001', $tss->orderRef);
        $ggs = Snapshot::fromGateway($newGgs);
        same(Snapshot::STAGE_NEW, $ggs->stage);
        same('45', $ggs->productId);
    },
    'snapshot: the seller\'s cost never leaves the Gateway answer' => static function () use ($new): void {
        check(!str_contains(serialize(Snapshot::fromGateway($new)), '41.73'), 'no amount in the snapshot');
    },
    'snapshot: names and their validation are read' => static function () use ($pending): void {
        $s = Snapshot::fromGateway($pending);
        same(Snapshot::STAGE_PENDING, $s->stage);
        same('awaiting validation', $s->vendorStatus);
        same(['example.tld', 'www.example.tld', 'mail.example.tld'], $s->names());

        $http = $s->domain('EXAMPLE.tld');
        same(DomainState::METHOD_HTTP, $http->method);
        same('ABC123.txt', $http->fileName);
        same("line1\nline2", $http->value);
        check($http->isAutomatic() && !$http->isValidated(), 'http is automatic and not yet proven');

        $dns = $s->domain('www.example.tld');
        same(DomainState::METHOD_DNS, $dns->method);
        same('CNAME', $dns->dnsType);
        same('_abc.www.example.tld', $dns->dnsHost);

        $mail = $s->domain('mail.example.tld');
        same(DomainState::METHOD_EMAIL, $mail->method);
        same('admin@example.tld', $mail->email);
        check(!$mail->isAutomatic(), 'e-mail needs the customer');
        same('admin@a.tld', DomainState::fromGateway(['name' => 'a.tld', 'method' => 'email', 'validation' => ['value' => 'Admin@a.tld'], 'approved' => false])->email, 'the address given as the proof value');

        check(DomainState::fromGateway(['name' => 'a.tld', 'method' => 'https', 'approved' => true])->isValidated(), 'approved: true is proven');
        check(DomainState::fromGateway(['name' => 'a.tld', 'status' => 'validated'])->isValidated(), 'a status word works when there is no yes / no');
    },
    'snapshot: a DNS proof given as one zone-file line is taken apart' => static function (): void {
        $one = DomainState::fromGateway(['name' => 'example.tld', 'method' => 'dns', 'validation' => ['value' => '_ABC123.example.tld CNAME DEF456.789.t01.ca-name.tld']]);
        same(['_ABC123.example.tld', 'CNAME', 'DEF456.789.t01.ca-name.tld'], [$one->dnsHost, $one->dnsType, $one->value]);
        $txt = DomainState::fromGateway(['name' => 'example.tld', 'method' => 'dns', 'validation' => ['value' => '_dnsauth.example.tld 300 IN TXT "2024abc def"']]);
        same(['_dnsauth.example.tld', 'TXT', '2024abc def'], [$txt->dnsHost, $txt->dnsType, $txt->value]);
        // fields the seller already gives apart are left alone, and so is a plain value
        $apart = DomainState::fromGateway(['name' => 'example.tld', 'method' => 'dns', 'validation' => ['host' => '_x', 'type' => 'txt', 'value' => 'a CNAME b']]);
        same(['_x', 'TXT', 'a CNAME b'], [$apart->dnsHost, $apart->dnsType, $apart->value]);
        $plain = DomainState::fromGateway(['name' => 'example.tld', 'method' => 'dns_txt', 'validation' => ['value' => 'just-a-value']]);
        same(['', 'TXT', 'just-a-value'], [$plain->dnsHost, $plain->dnsType, $plain->value]);
        $file = DomainState::fromGateway(['name' => 'example.tld', 'method' => 'http', 'validation' => ['file_name' => 'a.txt', 'value' => 'x CNAME y']]);
        same(['', 'x CNAME y'], [$file->dnsHost, $file->value]);
    },
    'snapshot: issued, reissue running, ended' => static function () use ($issued): void {
        same(Snapshot::STAGE_ISSUED, Snapshot::fromGateway($issued)->stage);

        $reissue = $issued;
        $reissue['items'][0]['vendor']['status'] = 'ReissuePending';
        $s = Snapshot::fromGateway($reissue);
        same(Snapshot::STAGE_PENDING, $s->stage);
        check($s->reissuePending(), 'reissue is recognised');

        $cancelled = $issued;
        $cancelled['order']['status'] = 'cancelled';
        same(Snapshot::STAGE_ENDED, Snapshot::fromGateway($cancelled)->stage);

        $odd = $issued;
        $odd['order']['status'] = 'something-new';
        same(Snapshot::STAGE_UNKNOWN, Snapshot::fromGateway($odd)->stage);
    },
    'snapshot: an answer without an order is refused' => static function (): void {
        throws(UnexpectedValueException::class, static fn () => Snapshot::fromGateway(['message' => 'ok']));
    },
    'redeem: a new token becomes a record, a second paste does not duplicate it' => static function () use ($tss, $new, $home, $redeemer): void {
        $dir   = $home();
        $first = $redeemer($new, $dir)->redeem("  $tss \n");
        check($first['added'], 'first paste adds');
        same(Snapshot::STAGE_NEW, $first['record']->stage);
        same('sandbox', $first['record']->environment);
        same('tss', $first['record']->vendor);
        same($tss, $first['record']->token);

        $again = $redeemer($new, $dir)->redeem($tss);
        check(!$again['added'], 'second paste finds the same record');
        same($first['record']->id, $again['record']->id);
        same(1, count((new AccountStore($dir, 'server-a'))->read()->all()));
        check(!str_contains((string)file_get_contents($dir . '/.sslplugin/store.json'), '41.73'), 'no amount in the store file');
    },
    'redeem: an ended order is refused and nothing is saved' => static function () use ($tss, $issued, $home, $redeemer): void {
        $dir = $home();
        $cancelled = $issued;
        $cancelled['order']['status'] = 'cancelled';
        throws(RedeemException::class, static fn () => $redeemer($cancelled, $dir)->redeem($tss));
        check(!file_exists($dir . '/.sslplugin'), 'no folder is created for a refused token');
    },
    'redeem: bad text and a refused token save nothing' => static function () use ($tss, $home, $redeemer, $new): void {
        $dir = $home();
        throws(InvalidTokenException::class, static fn () => $redeemer($new, $dir)->redeem('hello'));
        $e = throws(GatewayException::class, static fn () => $redeemer(new HttpResponse(401, '{"code":"AUX-1","message":"Authentication failed"}'), $dir)->redeem($tss));
        same(GatewayException::KIND_TOKEN, $e->kind);
        check(!file_exists($dir . '/.sslplugin'), 'nothing saved');
    },
];
