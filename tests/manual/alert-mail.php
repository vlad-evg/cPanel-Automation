<?php

declare(strict_types=1);

/**
 * Manual check, run as a cPanel account on the test server: puts one made-up certificate that "needs a decision"
 * on the account's list, so the next job run sends a real alert mail to the account's contact address.
 *   php alert-mail.php add DOMAIN     prints the record ID
 *   php alert-mail.php remove ID
 * No Gateway call is made for the record (its token is not a real one and nothing is due for it).
 */

require '/usr/local/cpanel/3rdparty/sslplugin/src/Autoload.php';

use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;

$home  = (string)(posix_getpwuid(posix_geteuid())['dir'] ?? '');
$store = new AccountStore($home, ServerId::current());

if (($argv[1] ?? '') === 'add' && isset($argv[2])) {
    $record              = Record::create();
    $record->token       = 'manual-test-' . bin2hex(random_bytes(8));
    $record->stage       = Snapshot::STAGE_ISSUED;
    $record->names       = [strtolower($argv[2])];
    $record->keyId       = 'none';
    $record->checkedAt   = time();
    $record->filesSeenAt = time();
    $record->foreign     = ['seen_at' => time()];
    $record->installed   = ['not_before' => time() - 86400, 'not_after' => time() + 150 * 86400, 'key_id' => 'none', 'sites' => [$record->names[0]]];
    $store->update(static fn (StoreData $data) => $data->put($record));
    echo $record->id, "\n";
} elseif (($argv[1] ?? '') === 'remove' && isset($argv[2])) {
    $store->update(static fn (StoreData $data) => $data->remove($argv[2]));
    echo "removed\n";
} else {
    fwrite(STDERR, "usage: alert-mail.php add DOMAIN | remove ID\n");
    exit(1);
}
