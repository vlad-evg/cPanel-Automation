<?php

declare(strict_types=1);

use SslPlugin\Alert\Alerts;
use SslPlugin\Alert\Mailer;
use SslPlugin\Alert\SendmailMailer;
use SslPlugin\Config;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Whm\Settings;

if (!class_exists('FakeMailer')) {
    final class FakeMailer implements Mailer
    {
        /** @var array<int,array{to:string,subject:string,body:string,copies:string[]}> */
        public array $sent = [];
        public bool $works = true;

        public function send(string $to, string $subject, string $body, array $copies = []): bool
        {
            if ($this->works) {
                $this->sent[] = compact('to', 'subject', 'body', 'copies');
            }

            return $this->works;
        }
    }
}

$token = rtrim(base64_encode(str_repeat('Al4#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-alert-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$day = 86400;
$now = time();

/** an installed certificate: 100 days left, the order runs for 300 more days */
$add = static function (string $dir, ?callable $more = null, string $server = 's') use ($token, $day, $now): string {
    $record              = Record::create();
    $record->token       = $token . bin2hex(random_bytes(2));
    $record->stage       = Snapshot::STAGE_ISSUED;
    $record->names       = ['example.tld', 'www.example.tld'];
    $record->keyId       = 'k1';
    $record->orderEndsAt = $now + 300 * $day;
    $record->installed   = ['not_before' => $now - 100 * $day, 'not_after' => $now + 100 * $day, 'key_id' => 'k1', 'sites' => ['example.tld']];
    if ($more !== null) {
        $more($record);
    }
    (new AccountStore($dir, $server))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};
$alerts = static function (string $dir, FakeMailer $mailer, array $config = [], string $to = 'owner@example.tld', string $server = 's'): Alerts {
    return new Alerts(new AccountStore($dir, $server), $mailer, static fn (): string => $to, new Config($config));
};
$read = static fn (string $dir, string $id): Record => (new AccountStore($dir, 's'))->read()->get($id);

return [
    'alerts: a healthy certificate sends nothing' => static function () use ($home, $add, $alerts, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $add($dir);
        same(0, $alerts($dir, $mailer)->run($now));
        same([], $mailer->sent);
    },
    'alerts: the order ending is told once at 30, 14 and 7 days and once after, with the renewal link' => static function () use ($home, $add, $alerts, $read, $day, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $ends   = $now + 25 * $day + 100;
        $id     = $add($dir, static function (Record $r) use ($ends): void {
            $r->orderEndsAt = $ends;
            $r->installed['not_after'] = $ends;
        });
        $run = $alerts($dir, $mailer, ['brand_name' => 'Host Ltd', 'renewal_url' => 'https://host.tld/renew', 'alert_copy' => 'ssl@host.tld']);
        same(1, $run->run($now));
        same('owner@example.tld', $mailer->sent[0]['to']);
        same(['ssl@host.tld'], $mailer->sent[0]['copies']);
        same('[Host Ltd] Renew the certificate for example.tld: the order ends in 25 days', $mailer->sent[0]['subject']);
        check(str_contains($mailer->sent[0]['body'], 'Renew here: https://host.tld/renew') && str_contains($mailer->sent[0]['body'], 'I have a new token'), 'what to do');
        check(!str_contains($mailer->sent[0]['body'], $read($dir, $id)->token), 'never the token');
        same(0, $run->run($now + 3600), 'not again for the same occasion');
        same(0, $run->run($now + 5 * $day), 'still the same level');
        same(1, $run->run($now + 12 * $day), '14 days');
        same(1, $run->run($now + 20 * $day), '7 days');
        same(0, $run->run($now + 21 * $day));
        same(1, $run->run($now + 26 * $day), 'ended');
        check(str_contains($mailer->sent[3]['subject'], 'has ended'), 'the last one says ended');
        same(4, count($mailer->sent), 'the certificate expiring is not told separately: it is the order\'s last one');
        same(4, count($read($dir, $id)->alerts));
    },
    'alerts: nothing about the order ending once a renewal is on its way or the record is retired' => static function () use ($home, $add, $alerts, $day, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $old    = $add($dir, static function (Record $r) use ($now, $day): void {
            $r->orderEndsAt = $now + 5 * $day;
            $r->installed['not_after'] = $now + 5 * $day;
        });
        $add($dir, static function (Record $r) use ($old): void {
            $r->renews    = $old;
            $r->stage     = Snapshot::STAGE_NEW;
            $r->names     = [];
            $r->installed = null;
        });
        same(0, $alerts($dir, $mailer)->run($now));
    },
    'alerts: a problem is told only after two hours of retries, once, and again for a new problem' => static function () use ($home, $add, $alerts, $read, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $id     = $add($dir, static function (Record $r): void {
            $r->lastError = 'The website did not serve the new certificate.';
        });
        $run = $alerts($dir, $mailer);
        same(0, $run->run($now), 'just happened: the job retries first');
        same($now, $read($dir, $id)->problemSince);
        same(0, $run->run($now + 3600));
        same(1, $run->run($now + 7300));
        check(str_contains($mailer->sent[0]['subject'], 'needs attention') && str_contains($mailer->sent[0]['body'], 'did not serve the new certificate'), 'the reason is in the mail');
        check(str_contains($mailer->sent[0]['body'], 'keeps using its current certificate'), 'and that the website is fine meanwhile');
        same(0, $run->run($now + 9000));

        (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->lastError = '';
            $d->put($r);
        });
        same(0, $run->run($now + 10000));
        same(0, $read($dir, $id)->problemSince, 'solved');
        (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->lastError = 'Another problem.';
            $d->put($r);
        });
        same(0, $run->run($now + 11000));
        same(1, $run->run($now + 11000 + 7300), 'a new problem is a new occasion');
    },
    'alerts: validation that waits for more than a day' => static function () use ($home, $add, $alerts, $read, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $id     = $add($dir, static function (Record $r): void {
            $r->stage     = Snapshot::STAGE_NEW;
            $r->installed = null;
        });
        $record = $read($dir, $id);
        $order  = ['order' => ['id' => 1, 'status' => 'pending'], 'items' => [['type' => 'certificate', 'domains' => [['name' => 'example.tld', 'method' => 'dns']]]]];
        Redeemer::apply($record, Snapshot::fromGateway($order));
        check($record->pendingSince >= $now, 'waiting since now');
        $since = $record->pendingSince;
        Redeemer::apply($record, Snapshot::fromGateway($order));
        same($since, $record->pendingSince, 'a later look does not restart the clock');
        (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record));

        $run = $alerts($dir, $mailer);
        same(0, $run->run($since + 3600));
        same(1, $run->run($since + 90000));
        check(str_contains($mailer->sent[0]['subject'], 'still waiting for validation'), 'subject');
        same(0, $run->run($since + 200000));

        $order['order']['status'] = 'active';
        Redeemer::apply($record, Snapshot::fromGateway($order));
        same(0, $record->pendingSince, 'issued: no longer waiting');
    },
    'alerts: replaced elsewhere, cancelled, and about to expire' => static function () use ($home, $add, $alerts, $day, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $add($dir, static function (Record $r) use ($now): void {
            $r->foreign   = ['seen_at' => $now - 10];
            $r->lastError = 'A newer certificate exists.';
        });
        same(1, $alerts($dir, $mailer)->run($now));
        check(str_contains($mailer->sent[0]['subject'], 'needs your decision'), 'decision');

        $dir2 = $home();
        $add($dir2, static function (Record $r): void {
            $r->stage = Snapshot::STAGE_ENDED;
        });
        same(1, $alerts($dir2, $mailer)->run($now));
        check(str_contains($mailer->sent[1]['subject'], 'was cancelled'), 'cancelled');

        $dir3 = $home();
        $add($dir3, static function (Record $r) use ($now, $day): void {
            $r->installed['not_after'] = $now + 3 * $day;
        });
        $run = $alerts($dir3, $mailer);
        same(1, $run->run($now));
        check(str_contains($mailer->sent[2]['subject'], 'expires on'), 'expiring');
        same(1, $run->run($now + 4 * $day), 'and once more when it has expired');
        check(str_contains($mailer->sent[3]['subject'], 'has expired'), 'expired');
    },
    'alerts: a moved account gets one mail, whatever else is due' => static function () use ($home, $add, $alerts, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $more   = static function (Record $r): void {
            $r->lastError    = 'x';
            $r->problemSince = 1;
        };
        $add($dir, $more, 'old-server');
        $add($dir, $more, 'old-server');
        $run = $alerts($dir, $mailer, [], 'owner@example.tld', 'new-server');
        same(1, $run->run($now));
        check(str_contains($mailer->sent[0]['subject'], 'after the move'), 'the move');
        same(0, $run->run($now + 86400), 'once');
        check((new AccountStore($dir, 'new-server'))->isFromAnotherServer((new AccountStore($dir, 'new-server'))->read()), 'remembering it did not confirm the move');
    },
    'alerts: off in WHM, no contact address or a failing mail system send nothing and forget nothing' => static function () use ($home, $add, $alerts, $read, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        $id     = $add($dir, static function (Record $r) use ($now): void {
            $r->foreign = ['seen_at' => $now];
        });
        same(0, $alerts($dir, $mailer, ['alerts' => 'off'])->run($now));
        same(0, $alerts($dir, $mailer, [], '')->run($now));
        same(0, $alerts($dir, $mailer, [], "owner@example.tld\nBcc: x@evil.tld")->run($now), 'an address with a line break is no address');
        $mailer->works = false;
        same(0, $alerts($dir, $mailer)->run($now));
        same(null, $read($dir, $id)->alerts, 'nothing marked as told');
        $mailer->works = true;
        same(1, $alerts($dir, $mailer)->run($now), 'told on the next run');
    },
    'alerts: the owner can switch them off or send them elsewhere; the provider copy still goes out' => static function () use ($home, $add, $alerts, $day, $now): void {
        $soon = static function (Record $r) use ($now, $day): void {
            $r->orderEndsAt = $now + 25 * $day;
        };
        $own = static function (string $dir, bool $off, string $to): void {
            (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($off, $to): void {
                $d->mailsOff = $off;
                $d->mailTo   = $to;
            });
        };

        $dir = $home();
        $add($dir, $soon);
        $own($dir, false, 'me@other.tld');
        $mailer = new FakeMailer();
        same(1, $alerts($dir, $mailer, ['alert_copy' => 'ssl@host.tld'])->run($now));
        same('me@other.tld', $mailer->sent[0]['to'], 'own address');
        same(['ssl@host.tld'], $mailer->sent[0]['copies']);
        same(['off' => false, 'to' => 'me@other.tld'], (new AccountStore($dir, 's'))->read()->toArray()['alert_mail'], 'kept in the store');

        $dir = $home();
        $add($dir, $soon);
        $own($dir, true, '');
        $mailer = new FakeMailer();
        same(0, $alerts($dir, $mailer)->run($now), 'off and no provider copy: nothing');
        same(1, $alerts($dir, $mailer, ['alert_copy' => 'ssl@host.tld'])->run($now), 'off: the provider copy still goes');
        same('ssl@host.tld', $mailer->sent[0]['to']);
        same([], $mailer->sent[0]['copies']);

        same(['a@x.tld', []], Alerts::recipients(new StoreData(), 'a@x.tld', 'A@X.tld'), 'no copy to the same address');
        same(['c@x.tld', []], Alerts::recipients(new StoreData(), 'not an address', 'c@x.tld'), 'no usable owner address');
        same([], array_diff_key((new StoreData())->toArray(), ['schema' => 1, 'server_id' => 1, 'certificates' => 1, 'released_key_ids' => 1, 'released_csr_ids' => 1]), 'default adds nothing to the store');
    },
    'alerts: never more than five mails from one run' => static function () use ($home, $add, $alerts, $now): void {
        $dir    = $home();
        $mailer = new FakeMailer();
        for ($i = 0; $i < 8; $i++) {
            $add($dir, static function (Record $r) use ($now, $i): void {
                $r->names   = ['site' . $i . '.tld'];
                $r->foreign = ['seen_at' => $now];
            });
        }
        same(5, $alerts($dir, $mailer)->run($now));
        same(3, $alerts($dir, $mailer)->run($now + 600), 'the rest on the next run');
    },
    'alerts: addresses and WHM settings are checked' => static function (): void {
        same('a@b.tld', SendmailMailer::address(' a@b.tld '));
        same('', SendmailMailer::address('a@b.tld, c@d.tld'));
        same('', SendmailMailer::address("a@b.tld\r\nCc: x@y.tld"));
        same('', SendmailMailer::address('Name <a@b.tld>'));
        check((new Config())->alertsOn(), 'on by default');
        check(!(new Config(['alerts' => 'off']))->alertsOn(), 'off when switched off');
        same('', (new Config(['alert_copy' => 'not an address']))->alertCopy());

        $form = Settings::fromForm(['alerts_shown' => '1', 'alert_copy' => 'nope']);
        same('off', $form['values']['alerts'], 'the box was shown and left empty');
        check(isset($form['errors']['alert_copy']), 'a bad copy address is refused');
        same('on', Settings::fromForm(['alerts_shown' => '1', 'alerts' => 'on', 'alert_copy' => 'ssl@host.tld'])['values']['alerts']);
        same('on', Settings::fromForm([])['values']['alerts'], 'a form without the box changes nothing');
    },
];
