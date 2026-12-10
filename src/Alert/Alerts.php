<?php

declare(strict_types=1);

namespace SslPlugin\Alert;

use SslPlugin\Config;
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;

/**
 * Tells the account owner by e-mail when a certificate needs them: the things the plugin cannot solve alone.
 * Runs at the end of the account's background job.
 *
 *   order ends in 30 / 14 / 7 days, or has ended      -> renew with the hosting provider
 *   order cancelled or revoked while installed        -> ask the hosting provider
 *   validation waiting for more than a day            -> something has to be done by hand
 *   DNS proof changed to an approval e-mail           -> open the e-mail and click the link
 *   file proof not accepted after an hour             -> try a DNS record or an approval e-mail
 *   a problem that outlived two hours of retries      -> install or replacement keeps failing
 *   certificate replaced somewhere else               -> the owner has to decide
 *   certificate ends within 7 days and is not replaced
 *   account moved from another server                 -> confirm in cPanel
 *
 * Every alert is sent once per occasion: what was sent is remembered in the record under a key that names the
 * occasion (the order end, the day the problem began...). A mail that could not be sent is tried again on the
 * next run. Mails carry no token, no key and no seller name.
 */
final class Alerts
{
    /** validation may take this long before the owner is told */
    public const STUCK_AFTER = 86400;
    /** a validation file may wait this long before the owner is advised to use another way */
    public const FILE_SLOW_AFTER = 3600;
    /** a problem must outlive this (the job retries meanwhile) before the owner is told */
    public const PROBLEM_AFTER = 7200;
    /** a certificate that ends within this many days and has no successor is reported */
    public const EXPIRY_DAYS = 7;
    /** never more mails than this from one run of one account */
    public const MAX_PER_RUN = 5;

    /** @param \Closure():string $recipient the account's contact address, '' when there is none */
    public function __construct(
        private readonly AccountStore $store,
        private readonly Mailer $mailer,
        private readonly \Closure $recipient,
        private readonly Config $config,
    ) {
    }

    /** @return int mails sent */
    public function run(?int $now = null): int
    {
        $now  = $now ?? time();
        $data = $this->store->read();
        $this->keepTime($data, $now);
        if (!$this->config->alertsOn()) {
            return 0;
        }
        $data  = $this->store->read();
        $moved = $this->store->isFromAnotherServer($data);
        $due   = [];
        foreach ($data->all() as $record) {
            foreach (self::due($record, $data, $now, $moved) as $key => $message) {
                $due[] = [$record->id, $key, $message];
            }
        }
        if ($moved && $due !== []) {
            $due = [$due[0]]; // one mail for the whole account
        }
        if ($due === []) {
            return 0;
        }
        $copy = $this->config->alertCopy();
        [$to, $cc] = self::recipients($data, ($this->recipient)(), $copy);
        if ($to === '') {
            return 0; // nobody to tell: the pages still show everything
        }
        $sent = [];
        foreach (array_slice($due, 0, self::MAX_PER_RUN) as [$id, $key, $message]) {
            if ($this->mailer->send($to, $this->subject($message['subject']), $this->body($message), $cc)) {
                $sent[] = [$id, $key];
            }
        }
        if ($sent !== []) {
            $this->store->update(static function (StoreData $data) use ($sent, $now, $moved): void {
                foreach ($sent as [$id, $key]) {
                    foreach ($data->all() as $record) {
                        // "moved" is said once for the account, so every record remembers it
                        if ($record->id === $id || ($moved && str_starts_with($key, 'moved:'))) {
                            $record->alerts = ($record->alerts ?? []) + [$key => $now];
                            $data->put($record);
                        }
                    }
                }
            });
        }

        return count($sent);
    }

    /**
     * Who gets the alerts of this account: the owner's own address if they set one, otherwise the cPanel contact
     * address. An owner who switched alerts off gets none; the hosting provider's copy address still gets them.
     *
     * @return array{0:string,1:string[]} to ('' = nobody), copies
     */
    public static function recipients(StoreData $data, string $contact, string $copy): array
    {
        $own = $data->mailsOff ? '' : SendmailMailer::address($data->mailTo !== '' ? $data->mailTo : $contact);
        if ($own === '') {
            return [$copy, []];
        }

        return [$own, $copy !== '' && strcasecmp($copy, $own) !== 0 ? [$copy] : []];
    }

    /**
     * What this record's owner should be told now and has not been told yet.
     *
     * @return array<string,array{subject:string,lines:string[]}> by occasion key
     */
    public static function due(Record $record, StoreData $data, int $now, bool $moved = false): array
    {
        $name = (string)($record->names[0] ?? '');
        $told = is_array($record->alerts) ? $record->alerts : [];
        $out  = [];
        $add  = static function (string $key, string $subject, array $lines) use (&$out, $told): void {
            if (!isset($told[$key])) {
                $out[$key] = ['subject' => $subject, 'lines' => $lines];
            }
        };

        if ($moved) {
            $add('moved:' . substr(hash('sha256', $data->serverId), 0, 12), 'Your certificates are waiting for you after the move', [
                'This hosting account was moved from another server. Your certificates came along, but nothing is checked, replaced or installed for them until you confirm that this server should look after them.',
                'Open the certificates page and press "Manage them on this server". If the old server still runs this account, leave it to the old one.',
            ]);

            return $out;
        }
        if (Renewal::retired($record) || $name === '') {
            return [];
        }
        $installed = $record->installed !== null;
        $expires   = (int)($record->installed['not_after'] ?? 0);

        if ($record->stage === Snapshot::STAGE_ENDED) {
            if ($installed && !($record->orderEndsAt > 0 && $now >= $record->orderEndsAt - Renewal::SLACK)) {
                $add('cancelled', 'The certificate order for ' . $name . ' was cancelled', [
                    'The order behind the certificate of ' . $name . ' was cancelled or revoked. The certificate can no longer be replaced and may stop working; visitors then see a security warning.',
                    'Please contact your hosting provider, or add a new token on the certificates page.',
                ]);
            }
        }

        // the order itself is ending: only the owner can renew it
        $level = $installed && Renewal::successor($data, $record) === null ? Renewal::level($record, $now) : '';
        if ($level !== '') {
            $ends = View::date($record->orderEndsAt);
            $days = max(0, (int)Renewal::daysLeft($record, $now));
            $add('ends:' . $level . ':' . $record->orderEndsAt,
                $level === Renewal::LEVEL_ENDED ? 'The certificate order for ' . $name . ' has ended' : 'Renew the certificate for ' . $name . ': the order ends ' . ($days === 0 ? 'today' : 'in ' . $days . ($days === 1 ? ' day' : ' days')),
                [
                    $level === Renewal::LEVEL_ENDED
                        ? 'The order behind the certificate of ' . $name . ' ended on ' . $ends . '. The certificate can no longer be replaced' . ($expires > 0 ? ' and expires on ' . View::date($expires) : '') . '. After that visitors see a security warning.'
                        : 'The order behind the certificate of ' . $name . ' ends on ' . $ends . '. Until then the certificate is replaced for you. After that day it cannot be replaced any more, and visitors see a security warning once it expires' . ($expires > 0 ? ' (' . View::date($expires) . ')' : '') . '.',
                    'Renew the order with your hosting provider. You receive a new token: add it on the page of this certificate ("I have a new token") and the new certificate is set up with the same settings.',
                    '{renewal}',
                ]);
        }

        if ($record->foreign !== null && $record->manage !== 'elsewhere' && $record->stage === Snapshot::STAGE_ISSUED) {
            $add('decision:' . (int)($record->foreign['seen_at'] ?? 0), 'The certificate for ' . $name . ' needs your decision', [
                'A newer certificate was issued for ' . $name . ' somewhere else, with a private key this server does not have (for example in your provider\'s client area or on another server). Nothing was changed on your website.',
                'Open the page of this certificate and choose: take it over on this server, upload the private key, or leave it to the other system.',
            ]);
        } elseif ($record->lastError !== '' && $record->problemSince > 0 && $now - $record->problemSince >= self::PROBLEM_AFTER) {
            $add('problem:' . $record->problemSince, 'The certificate for ' . $name . ' needs attention', [
                'We could not finish the work on the certificate of ' . $name . ', and trying again has not helped so far:',
                $record->lastError,
                $installed && $expires > $now
                    ? 'Your website keeps using its current certificate (valid until ' . View::date($expires) . '). We keep trying; open the page of this certificate to see the details.'
                    : 'We keep trying; open the page of this certificate to see the details.',
            ]);
        } elseif ($record->stage === Snapshot::STAGE_PENDING && $record->pendingSince > 0 && $now - $record->pendingSince >= self::STUCK_AFTER) {
            $add('stuck:' . $record->pendingSince, 'The certificate for ' . $name . ' is still waiting for validation', [
                'The certificate authority has not yet confirmed that ' . $name . ' is yours. This usually takes minutes; it has now been more than a day, so something probably has to be done by hand: a DNS record to add, a file that cannot be reached from outside, or an approval e-mail to answer.',
                'Open the page of this certificate: it shows for each name what is missing.',
                $installed && $expires > $now ? 'Your website keeps using its current certificate (valid until ' . View::date($expires) . ').' : '',
            ]);
        }

        if ($record->stage === Snapshot::STAGE_PENDING && $record->foreign === null) {
            $mailed = array_filter(is_array($record->mailed) ? $record->mailed : [], 'is_array');
            if ($mailed !== []) {
                $to = array_values(array_unique(array_map(static fn (array $m): string => (string)($m['to'] ?? ''), $mailed)));
                $add('tomail:' . min(array_map(static fn (array $m): int => (int)($m['at'] ?? 0), $mailed)), 'The certificate for ' . $name . ' now waits for an approval e-mail', [
                    'The DNS record that proves ' . (count($mailed) === 1 ? (string)array_key_first($mailed) . ' is' : implode(', ', array_keys($mailed)) . ' are') . ' yours has not been confirmed by the certificate authority in time. To get the certificate issued, the way was changed to an approval e-mail.',
                    'The e-mail went to ' . implode(', ', $to) . '. Open it and click the link in it.',
                    'No such mailbox, or you prefer the DNS record? Open the page of this certificate and choose "Use another way to prove this name": another address, a file or the DNS record again.',
                ]);
            }
            $slow = array_filter(is_array($record->waits) ? $record->waits : [], static fn (mixed $w): bool => is_array($w) && ($w['method'] ?? '') === 'http' && $now - (int)($w['since'] ?? $now) >= self::FILE_SLOW_AFTER);
            if ($slow !== [] && $now - $record->pendingSince < self::STUCK_AFTER) {
                $add('slow:' . min(array_map(static fn (array $w): int => (int)($w['since'] ?? 0), $slow)), 'The certificate for ' . $name . ' is waiting longer than usual', [
                    'The validation file for ' . implode(', ', array_keys($slow)) . ' has not been accepted by the certificate authority yet. This usually takes minutes. The domain may point to another server, or a redirect, a proxy or a firewall keeps the file from being read.',
                    'You can prove the name another way: open the page of this certificate and choose "Use another way to prove this name", then a DNS record or an approval e-mail.',
                ]);
            }
        }

        // about to expire with nothing on the way; the last certificate of an order is covered by the renewal mails
        if ($installed && $record->stage !== Snapshot::STAGE_ENDED && !Renewal::lastCertificate($record) && $expires > 0 && $expires - $now <= self::EXPIRY_DAYS * 86400) {
            $gone = $expires <= $now;
            $add(($gone ? 'expired:' : 'expires:') . $expires, $gone ? 'The certificate for ' . $name . ' has expired' : 'The certificate for ' . $name . ' expires on ' . View::date($expires), [
                $gone
                    ? 'The certificate of ' . $name . ' expired on ' . View::date($expires) . ' and no new one could be installed. Visitors now see a security warning.'
                    : 'The certificate of ' . $name . ' expires on ' . View::date($expires) . ' and its replacement is not installed yet.',
                $record->lastError !== '' ? 'What stands in the way: ' . $record->lastError : ($record->manage === 'elsewhere' ? 'Another system replaces this certificate; a new version is installed here once its private key is in ' . \SslPlugin\Panel\PanelName::get() . '.' : ''),
                'Please open the page of this certificate.',
            ]);
        }

        return $out;
    }

    /** Remembers since when a record has had a problem, so a problem is reported only when retries did not solve it. */
    private function keepTime(StoreData $data, int $now): void
    {
        $changed = false;
        foreach ($data->all() as $record) {
            $want = $record->lastError === '' ? 0 : ($record->problemSince > 0 ? $record->problemSince : $now);
            $old  = array_filter(is_array($record->alerts) ? $record->alerts : [], static fn (mixed $at): bool => is_int($at) && $at < $now - 400 * 86400);
            if ($want !== $record->problemSince || $old !== []) {
                $changed = true;
            }
        }
        if (!$changed) {
            return;
        }
        $this->store->update(static function (StoreData $data) use ($now): void {
            foreach ($data->all() as $record) {
                $record->problemSince = $record->lastError === '' ? 0 : ($record->problemSince > 0 ? $record->problemSince : $now);
                if (is_array($record->alerts)) {
                    $record->alerts = array_filter($record->alerts, static fn (mixed $at): bool => !is_int($at) || $at >= $now - 400 * 86400) ?: null;
                }
                $data->put($record);
            }
        });
    }

    private function subject(string $subject): string
    {
        $brand = $this->config->brandName();

        return ($brand !== '' ? '[' . $brand . '] ' : '') . $subject;
    }

    /** @param array{subject:string,lines:string[]} $message */
    private function body(array $message): string
    {
        $lines = [];
        foreach ($message['lines'] as $line) {
            if ($line === '{renewal}') {
                $line = $this->config->renewalUrl() !== '' ? 'Renew here: ' . $this->config->renewalUrl() : '';
            }
            if ($line !== '') {
                $lines[] = wordwrap($line, 76, "\n", false);
            }
        }
        $lines[] = wordwrap('To see the details, log in to ' . \SslPlugin\Panel\PanelName::get() . ' and open "SSL Certificates".' . ($this->config->supportUrl() !== '' ? ' Need help? ' . $this->config->supportUrl() : ''), 76, "\n", false);
        $brand   = $this->config->brandName();
        $lines[] = wordwrap('This message was sent automatically' . ($brand !== '' ? ' by ' . $brand : '') . ' because a certificate of your hosting account needs your attention.', 76, "\n", false);

        return implode("\n\n", $lines);
    }
}
