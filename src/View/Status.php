<?php

declare(strict_types=1);

namespace SslPlugin\View;

use SslPlugin\Order\Installer;
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\Record;

/**
 * The one status a customer sees for a certificate: a short label, a colour and one sentence.
 */
final class Status
{
    private function __construct(public readonly string $label, public readonly string $tone, public readonly string $text)
    {
    }

    /** @param bool $renewing a new token for this website was already added and is on its way */
    public static function of(Record $record, bool $renewing = false): self
    {
        if (Renewal::retired($record)) {
            return new self('Replaced', 'neutral', 'A newer order has taken over this website. This entry is kept for your records and can be removed.');
        }
        if ($record->foreign !== null && $record->manage !== 'elsewhere') {
            return new self('Needs your decision', 'warning', 'A newer certificate was issued for this order somewhere else, with a private key this server does not have.');
        }
        if ($record->away !== null && $record->installed !== null && ($record->installed['sites'] ?? []) === [] && $record->stage === Snapshot::STAGE_ISSUED) {
            return new self('Not in use', 'warning', 'The website uses another certificate now. This one is kept here and is not put back by itself.');
        }
        if ($record->lastError !== '') {
            return new self('Needs attention', 'warning', $record->lastError);
        }
        $installed = $record->installed !== null;

        return match ($record->stage) {
            Snapshot::STAGE_NEW     => new self('Not set up', 'info', 'The token is accepted. Choose the website this certificate should protect.'),
            Snapshot::STAGE_PENDING => $installed
                ? new self('Replacing', 'info', 'A new certificate is being issued. The current one stays in place until it is ready.')
                : new self('In progress', 'info', 'The certificate authority is checking the request.'),
            Snapshot::STAGE_ISSUED  => $record->manage === 'elsewhere'
                ? new self('Managed elsewhere', 'neutral', $record->foreign !== null
                    ? 'Another system replaces this certificate. Its newest version is not installed here, because the private key is not on this server.'
                    : 'Another system replaces this certificate. This server installs each new version once its private key is in ' . \SslPlugin\Panel\PanelName::get() . '.')
                : self::issued($record, $installed, $renewing),
            Snapshot::STAGE_ENDED   => new self('Ended', 'danger', 'This certificate order was cancelled or has ended. Ask your hosting provider for a new token.'),
            default                 => new self('Unknown', 'neutral', 'We could not read the state of this certificate.'),
        };
    }

    private static function issued(Record $record, bool $installed, bool $renewing): self
    {
        $level = $installed && !Installer::replacementWaits($record) ? Renewal::level($record) : '';
        if ($renewing && $installed) {
            return new self('Renewing', 'info', 'A new order for this website is being set up. This certificate stays in place until the new one is installed.');
        }
        if ($level === Renewal::LEVEL_ENDED) {
            return new self('Order ended', 'danger', 'The order behind this certificate has ended. Renew it with your hosting provider to keep your website secure.');
        }
        if ($level !== '') {
            return new self('Renew soon', $level === Renewal::LEVEL_URGENT ? 'danger' : 'warning', 'The order behind this certificate ends on ' . View::date($record->orderEndsAt) . '. Renew it with your hosting provider to keep your website secure.');
        }

        return match (true) {
            default => $installed && Installer::replacementWaits($record)
                ? new self('Replacing', 'info', 'A new certificate is issued and is being installed. The current one stays in place until then.')
                : ($installed
                ? new self('Active', 'success', 'The certificate is installed and protects your website.')
                : new self('Ready to install', 'warning', 'The certificate is issued but not installed yet.')),
        };
    }
}
