<?php

declare(strict_types=1);

/**
 * Manual sandbox check, not part of the unit tests: completes the order of a redeemed record with its CSR
 * (HTTP validation, test contact) and prints how the plugin reads the Gateway's answer afterwards.
 *
 *   SSLPLUGIN_ENV=sandbox php complete-and-read.php RECORD_ID      (run as the cPanel account)
 */

require '/usr/local/cpanel/3rdparty/sslplugin/src/Autoload.php';

use SslPlugin\Cpanel\UapiCli;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\Token;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;
use SslPlugin\Support\TraceId;

$user   = posix_getpwuid(posix_geteuid());
$store  = new AccountStore($user['dir'], ServerId::current());
$record = $store->read()->get((string)($argv[1] ?? ''));
if ($record === null || $record->csrId === '') {
    fwrite(STDERR, "Record not found or it has no CSR yet.\n");
    exit(2);
}
$env    = new Environment(getenv('SSLPLUGIN_ENV') === 'sandbox' ? Environment::SANDBOX : Environment::PRODUCTION);
$client = new Client(new CurlTransport(), $env);
$token  = Token::parse($record->token);
$csr    = (new UapiCli())->call('SSL', 'show_csr', ['id' => $record->csrId]);
$text   = (string)($csr['csr'] ?? $csr['text'] ?? '');
$names  = (array)($csr['details']['domains'] ?? []);
$cn     = (string)($names[0] ?? '');
$person = ['first_name' => 'Test', 'last_name' => 'Sandbox', 'title' => 'IT', 'email' => 'test@ggssl.com', 'phone' => '+37100000000'];

// state first, call second: an interrupted run knows what it was doing
$store->update(static function (StoreData $data) use ($record, $cn): void {
    $r = $data->get($record->id);
    $r->begin('enroll', TraceId::current(), ['key_id' => $r->keyId, 'common_name' => $cn]);
    $data->put($r);
});
$answer = $client->complete($token, [
    'csr'         => $text,
    'common_name' => ['name' => $cn, 'validation_method' => 'http'],
    'contacts'    => ['administrator' => $person, 'technical' => $person],
]);
echo "complete: keys of the answer = ", implode(',', array_keys($answer)), "\n";

$raw      = $client->details($token);
$snapshot = Snapshot::fromGateway($raw);
$store->update(static function (StoreData $data) use ($record, $snapshot): void {
    $r = $data->get($record->id);
    Redeemer::apply($r, $snapshot);
    $r->finish();
    $data->put($r);
});

$shape = $raw['items'][0]['domains'] ?? [];
array_walk_recursive($shape, static function (&$v): void {
    $v = is_string($v) && strlen($v) > 40 ? substr($v, 0, 40) . '…' : $v;
});
echo "raw domains from the Gateway:\n", json_encode($shape, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
echo "as the plugin reads it: stage={$snapshot->stage} status={$snapshot->status} vendor={$snapshot->vendorStatus}\n";
foreach ($snapshot->domains as $d) {
    $row          = $d->toArray();
    $row['value'] = strlen($row['value']) > 40 ? substr($row['value'], 0, 40) . '…' : $row['value'];
    echo '  ', json_encode($row, JSON_UNESCAPED_SLASHES), "\n";
}
