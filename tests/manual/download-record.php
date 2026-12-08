<?php

declare(strict_types=1);

/**
 * Manual check of the downloads, run as a cPanel account on the test server: puts one made-up certificate on the
 * account's list that stands for whatever certificate the given website serves right now, so the download card
 * of its page can be tried without placing an order.
 *   php download-record.php add SITE     prints the record ID
 *   php download-record.php remove ID
 * No order is behind the record (its token is not a real one), so its page shows that the order could not be read.
 */

require '/usr/local/cpanel/3rdparty/sslplugin/src/Autoload.php';

use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiCli;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;

$home  = (string)(posix_getpwuid(posix_geteuid())['dir'] ?? '');
$store = new AccountStore($home, ServerId::current());

if (($argv[1] ?? '') === 'add' && isset($argv[2])) {
    $site = strtolower($argv[2]);
    $now  = (new SiteCertificates(new UapiCli()))->current($site);
    if ($now === null) {
        fwrite(STDERR, "No certificate is installed on $site.\n");
        exit(1);
    }
    $record              = Record::create();
    $record->token       = 'manual-test-' . bin2hex(random_bytes(8));
    $record->stage       = Snapshot::STAGE_ISSUED;
    $record->names       = [$site];
    $record->keyId       = 'none';
    $record->checkedAt   = time();
    $record->filesSeenAt = time();
    $record->installed   = ['fingerprint' => $now['fingerprint'], 'not_before' => time() - 86400, 'not_after' => time() + 150 * 86400, 'key_id' => 'none', 'sites' => [$site], 'installed_at' => time()];
    $store->update(static fn (StoreData $data) => $data->put($record));
    echo $record->id, "\n";
} elseif (($argv[1] ?? '') === 'remove' && isset($argv[2])) {
    $store->update(static fn (StoreData $data) => $data->remove($argv[2]));
    echo "removed\n";
} else {
    fwrite(STDERR, "usage: download-record.php add SITE | remove ID\n");
    exit(1);
}
