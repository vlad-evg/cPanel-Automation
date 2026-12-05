<?php

declare(strict_types=1);

use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;
use SslPlugin\Store\StoreException;

$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-test-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$record = static function (string $token = 'tok-1'): Record {
    $r        = Record::create();
    $r->token = $token;
    $r->names = ['example.tld'];

    return $r;
};

return [
    'store: reading an unused account creates nothing' => static function () use ($home): void {
        $dir   = $home();
        $store = new AccountStore($dir, 'server-a');
        same([], $store->read()->all());
        check(!file_exists($dir . '/.sslplugin'), 'no folder yet');
    },
    'store: folder and file are private' => static function () use ($home, $record): void {
        $dir   = $home();
        $store = new AccountStore($dir, 'server-a');
        $store->update(static fn (StoreData $d) => $d->put($record()));
        same('0700', substr(sprintf('%o', fileperms($dir . '/.sslplugin')), -4));
        same('0600', substr(sprintf('%o', fileperms($dir . '/.sslplugin/store.json')), -4));
        same('0600', substr(sprintf('%o', fileperms($dir . '/.sslplugin/store.lock')), -4));
        same([], glob($dir . '/.sslplugin/*.tmp'), 'no temporary file is left');
    },
    'store: a record survives a round trip, unknown fields included' => static function () use ($home): void {
        $dir   = $home();
        $store = new AccountStore($dir, 'server-a');
        $r     = Record::fromArray(['id' => 'abc', 'token' => 'tok', 'names' => ['a.tld', 'www.a.tld'], 'key_id' => 'k1',
            'installed' => ['serial' => '0A', 'key_id' => 'k0'], 'future_field' => ['x' => 1]]);
        $r->begin('reissue', 'trace-1', ['key_id' => 'k2']);
        $store->update(static fn (StoreData $d) => $d->put($r));

        $back = $store->read()->get('abc');
        same(['a.tld', 'www.a.tld'], $back->names);
        same('reissue', $back->operation['name']);
        same(['k1', 'k0', 'k2'], $back->keysInUse());
        same(['x' => 1], $back->toArray()['future_field']);
        check($back->updatedAt > 0, 'update time is set');
    },
    'store: a failing change saves nothing' => static function () use ($home, $record): void {
        $dir   = $home();
        $store = new AccountStore($dir, 'server-a');
        $store->update(static fn (StoreData $d) => $d->put($record('one')));
        throws(LogicException::class, static fn () => $store->update(static function (StoreData $d) use ($record): void {
            $d->put($record('two'));
            throw new LogicException('stop');
        }));
        same(1, count($store->read()->all()));
    },
    'store: a removed certificate hands its keys to cleanup instead of stranding them' => static function () use ($home, $record): void {
        $store = new AccountStore($home(), 'server-a');
        $gone  = $record('one');
        $gone->ownsKey('k-old');
        $gone->ownsKey('k-new');
        $gone->ownsCsr('c-new');
        $kept = $record('two');
        $kept->keyId = 'k-kept';
        $kept->csrId = 'c-kept';
        $kept->ownsKey('k-kept');
        $kept->ownsCsr('c-kept');
        $store->update(static function (StoreData $d) use ($gone, $kept): void {
            $d->put($gone);
            $d->put($kept);
        });
        $store->update(static fn (StoreData $d) => $d->remove($gone->id));

        $data = $store->read();
        same(['k-old', 'k-new', 'k-kept'], $data->ownKeyIds(), 'released keys stay known after a reload');
        same(['c-new', 'c-kept'], $data->ownCsrIds());
        same(['k-kept'], $data->keysInUse());
        same(['c-kept'], $data->csrsInUse());

        $store->update(static fn (StoreData $d) => $d->forget(['k-old', 'k-new'], ['c-new']));
        same(['k-kept'], $store->read()->ownKeyIds());
        same(['c-kept'], $store->read()->ownCsrIds());
    },
    'store: found by token fingerprint' => static function () use ($home, $record): void {
        $store = new AccountStore($home(), 'server-a');
        $r     = $record('secret-token');
        $store->update(static fn (StoreData $d) => $d->put($r));
        same($r->id, $store->read()->findByFingerprint(substr(hash('sha256', 'secret-token'), 0, 16))->id);
        same(null, $store->read()->findByFingerprint('0000000000000000'));
    },
    'store: data from another server stays marked through changes, until it is claimed' => static function () use ($home, $record): void {
        $dir = $home();
        (new AccountStore($dir, 'server-a'))->update(static fn (StoreData $d) => $d->put($record()));

        $moved = new AccountStore($dir, 'server-b');
        check($moved->isFromAnotherServer($moved->read()), 'the move is noticed');
        $moved->update(static fn (StoreData $d) => null);
        check($moved->isFromAnotherServer($moved->read()), 'a change here does not adopt it');
        $moved->claim();
        check(!$moved->isFromAnotherServer($moved->read()), 'claimed');
        same(1, count($moved->read()->all()), 'nothing is lost');
    },
    'store: damaged data is refused and left as it is' => static function () use ($home): void {
        $dir = $home();
        mkdir($dir . '/.sslplugin', 0700);
        file_put_contents($dir . '/.sslplugin/store.json', '{"schema":1,"certif');
        $store = new AccountStore($dir, 'server-a');
        same(StoreException::CORRUPT, throws(StoreException::class, static fn () => $store->read())->getCode());
        same(StoreException::CORRUPT, throws(StoreException::class, static fn () => $store->update(static fn (StoreData $d) => null))->getCode());
        same('{"schema":1,"certif', file_get_contents($dir . '/.sslplugin/store.json'));
    },
    'store: data of a newer version is refused' => static function () use ($home): void {
        $dir = $home();
        mkdir($dir . '/.sslplugin', 0700);
        file_put_contents($dir . '/.sslplugin/store.json', '{"schema":99,"certificates":[]}');
        same(StoreException::NEWER, throws(StoreException::class, static fn () => (new AccountStore($dir, 's'))->read())->getCode());
    },
    'store: a link in place of the folder or the file is refused' => static function () use ($home): void {
        $dir    = $home();
        $target = $home();
        symlink($target, $dir . '/.sslplugin');
        same(StoreException::UNSAFE, throws(StoreException::class, static fn () => (new AccountStore($dir, 's'))->read())->getCode());
        same(StoreException::UNSAFE, throws(StoreException::class, static fn () => (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => null))->getCode());

        $dir2 = $home();
        mkdir($dir2 . '/.sslplugin', 0700);
        file_put_contents($target . '/elsewhere.json', '{"schema":1}');
        symlink($target . '/elsewhere.json', $dir2 . '/.sslplugin/store.json');
        same(StoreException::UNSAFE, throws(StoreException::class, static fn () => (new AccountStore($dir2, 's'))->read())->getCode());
    },
    'store: a folder open to others is closed again' => static function () use ($home, $record): void {
        $dir = $home();
        mkdir($dir . '/.sslplugin', 0755);
        chmod($dir . '/.sslplugin', 0755);
        (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record()));
        clearstatcache();
        same('0700', substr(sprintf('%o', fileperms($dir . '/.sslplugin')), -4));
    },
    'store: a second run waits for the lock and then gives up politely' => static function () use ($home): void {
        $dir = $home();
        mkdir($dir . '/.sslplugin', 0700);
        $held = fopen($dir . '/.sslplugin/store.lock', 'cb');
        flock($held, LOCK_EX);
        $e = throws(StoreException::class, static fn () => (new AccountStore($dir, 's', 1))->update(static fn (StoreData $d) => null));
        same(StoreException::BUSY, $e->getCode());
        flock($held, LOCK_UN);
        fclose($held);
    },
    'server id: stable, and different for different machines' => static function () use ($home): void {
        $dir = $home();
        file_put_contents($dir . '/a', "aaaa\n");
        file_put_contents($dir . '/b', "bbbb\n");
        same(ServerId::current($dir . '/a'), ServerId::current($dir . '/a'));
        check(ServerId::current($dir . '/a') !== ServerId::current($dir . '/b'), 'two machines, two IDs');
        same(32, strlen(ServerId::current($dir . '/missing')));
    },
];
