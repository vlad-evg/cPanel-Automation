<?php

declare(strict_types=1);

/**
 * Manual check of the hooks, run as a cPanel account on the test server: puts one made-up certificate on the
 * account's list that counts as installed on the given website, so removing that website (or the account) in
 * cPanel shows what the hooks do.
 *   php hook-record.php add SITE      prints the record ID
 *   php hook-record.php show          the list: id, websites it is installed on, problem
 *   php hook-record.php remove ID
 * No Gateway call is made for the record (its token is not a real one and nothing is due for it for a day).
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
    $site                   = strtolower($argv[2]);
    $record                 = Record::create();
    $record->token          = 'manual-test-' . bin2hex(random_bytes(8));
    $record->stage          = Snapshot::STAGE_ISSUED;
    $record->names          = [$site];
    $record->keyId          = 'none';
    $record->checkedAt      = time();
    $record->filesSeenAt    = time();
    $record->installed      = ['fingerprint' => 'none', 'not_before' => time() - 86400, 'not_after' => time() + 150 * 86400, 'key_id' => 'none', 'sites' => [$site], 'installed_at' => time()];
    $store->update(static fn (StoreData $data) => $data->put($record));
    echo $record->id, "\n";
} elseif (($argv[1] ?? '') === 'show') {
    foreach ($store->read()->all() as $record) {
        echo $record->id, ' | ', $record->installed === null ? 'not installed' : implode(',', (array)($record->installed['sites'] ?? [])), ' | ', $record->lastError, "\n";
    }
} elseif (($argv[1] ?? '') === 'remove' && isset($argv[2])) {
    $store->update(static fn (StoreData $data) => $data->remove($argv[2]));
    echo "removed\n";
} else {
    fwrite(STDERR, "usage: hook-record.php add SITE | show | remove ID\n");
    exit(1);
}
