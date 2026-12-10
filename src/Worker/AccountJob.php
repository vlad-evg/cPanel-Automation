<?php

declare(strict_types=1);

namespace SslPlugin\Worker;

use SslPlugin\Panel\Keys;
use SslPlugin\Panel\PanelException;
use SslPlugin\Panel\PanelName;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Order\EnrollException;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\InstallException;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\ReissueException;
use SslPlugin\Order\Reissuer;
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Store\StoreException;

/**
 * The unattended run for one account: moves every certificate of the account one step on without anyone
 * opening a page. Runs as the account (never as root), started by the server's scheduler.
 *
 *   order sent but never confirmed -> ask whether it was placed
 *   waiting for validation         -> keep the proof in place, ask the authority to look
 *   issued                         -> install; a failed install is tried again later, not every run
 *   issued or ended                -> take the validation proofs away
 *   installed, close to its end    -> request a replacement with a new key (then validation and install as above);
 *                                     not when the certificate already runs to the end of the order: then the customer renews
 *   at the end                     -> delete keys of the plugin that nothing uses any more, and e-mail the owner
 *                                     about what needs them (Alert\Alerts)
 *
 * One certificate failing never stops the others. Only one run per account at a time.
 */
final class AccountJob
{
    /** the authority is asked to look at a waiting proof this often (seconds) */
    public const RECHECK_EVERY = 900;
    /** a failed install is tried again after this long */
    public const INSTALL_RETRY = 3600;
    /** an installed certificate is looked at once in this time, to notice a revoked or ended order */
    public const QUIET_CHECK = 86400;

    public function __construct(
        private readonly AccountStore $store,
        private readonly Client $client,
        private readonly Enroller $enroller,
        private readonly Prover $prover,
        private readonly Installer $installer,
        private readonly Keys $keys,
        private readonly Reissuer $reissuer,
        private readonly ?\SslPlugin\Alert\Alerts $alerts = null,
        private readonly ?\SslPlugin\Panel\Domains $domains = null,
    ) {
    }

    /**
     * @return array{ran:bool,certificates:array<int,array<string,mixed>>} the state after the run, without any secret;
     *         ran is false when the account has nothing here or another run is still going
     * @param bool $checkSites cPanel reported a change to the account's domains: see whether the websites the
     *        certificates are installed on still exist
     */
    public function run(bool $checkSites = false): array
    {
        $data    = $this->store->read();
        $records = $data->all();
        if ($records === []) {
            return ['ran' => false, 'certificates' => []];
        }
        if ($this->store->isFromAnotherServer($data)) {
            // moved or restored from another server: nothing is touched until the account owner confirms
            $this->tell();

            return ['ran' => false, 'certificates' => $this->summary('Moved from another server: waiting for the account owner to confirm it in ' . PanelName::get() . '.')];
        }
        $lock = @fopen($this->store->directory() . '/job.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ran' => false, 'certificates' => $this->summary()];
        }
        try {
            if ($checkSites) {
                $this->sitesChanged();
            }
            foreach ($records as $record) {
                $this->step($record->id);
            }
            $this->cleanKeys();
            $this->tell();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return ['ran' => true, 'certificates' => $this->summary()];
    }

    private function step(string $id): void
    {
        try {
            $record = $this->store->read()->get($id);
            if ($record === null || Renewal::retired($record)) {
                return; // gone, or a newer order has taken its place
            }
            if (($record->operation['name'] ?? '') === Enroller::OPERATION) {
                $record = $this->enroller->settle($id) ?? $record;
                if (($record->operation['name'] ?? '') === Enroller::OPERATION) {
                    return; // still unknown whether the order was placed
                }
            }
            if (($record->operation['name'] ?? '') === Reissuer::OPERATION) {
                $record = $this->reissuer->settle($id) ?? $record;
                if (($record->operation['name'] ?? '') === Reissuer::OPERATION) {
                    return; // still unknown whether the replacement was requested
                }
            }
            if (!$this->needsLook($record)) {
                return;
            }

            $snapshot = Snapshot::fromGateway($this->client->details(Token::parse($record->token)));
            $record   = $this->store->update(static function (StoreData $data) use ($id, $snapshot): ?Record {
                $current = $data->get($id);
                if ($current !== null) {
                    Redeemer::apply($current, $snapshot);
                    $data->put($current);
                }

                return $current;
            });
            if ($record === null) {
                return;
            }

            if ($snapshot->stage === Snapshot::STAGE_ISSUED && $record->unseenSince === 0 && ($record->installed !== null || $record->foreign !== null)
                && time() - $record->filesSeenAt >= self::QUIET_CHECK) {
                // Once a day the certificate itself is compared with what is installed. That is how a certificate
                // replaced somewhere else is noticed (the order's status does not show it), how a key uploaded
                // since is picked up, and how a website that lost its certificate gets it back.
                $record = $this->store->update(static function (StoreData $data) use ($id): ?Record {
                    $current = $data->get($id);
                    if ($current !== null) {
                        $current->unseenSince = time();
                        $data->put($current);
                    }

                    return $current;
                }) ?? $record;
            }

            if ($snapshot->stage === Snapshot::STAGE_PENDING) {
                $this->prover->prove($id, $snapshot, time() - $record->recheckedAt >= self::RECHECK_EVERY, true);
            } elseif ($record->proofs !== null && in_array($snapshot->stage, [Snapshot::STAGE_ISSUED, Snapshot::STAGE_ENDED], true)) {
                $this->prover->cleanup($id);
            }

            if (Installer::due($record) && ($record->lastError === '' || $record->unseenSince > 0 || time() - $record->installTriedAt >= self::INSTALL_RETRY)) {
                $record = $this->installer->install($id)['record'];
            }

            // close to its end: ask for the next certificate while the current one keeps working
            if (Reissuer::due($record)) {
                $this->reissuer->reissue($id);
            }
        } catch (InstallException | EnrollException | ReissueException $e) {
            // already written to the record in customer wording
        } catch (GatewayException | InvalidTokenException | PanelException | StoreException | \UnexpectedValueException $e) {
            // a Gateway or cPanel hiccup: the next run tries again; nothing is recorded against the certificate
        }
    }

    /**
     * A domain was removed from the account (or the account's domain was changed): a certificate that was installed
     * on a website that is gone is no longer shown as installed there. With no website left it is not installed at
     * all; the owner sees why, and the hourly install puts it back by itself when the website returns.
     */
    private function sitesChanged(): void
    {
        try {
            $names = $this->domains?->names() ?? [];
            if ($names === []) {
                return; // an account always has its main domain: an empty list is no answer
            }
            $this->store->update(static function (StoreData $data) use ($names): void {
                foreach ($data->all() as $record) {
                    $sites = array_values(array_map('strval', (array)($record->installed['sites'] ?? [])));
                    $left  = array_values(array_intersect($sites, $names));
                    if ($record->installed === null || $sites === [] || $left === $sites || Renewal::retired($record)) {
                        continue;
                    }
                    if ($left !== []) {
                        $record->installed['sites'] = $left;
                    } else {
                        $record->installed      = null;
                        $record->lostSitesAt    = time();
                        $record->installTriedAt = time();
                        $record->lastError      = (count($sites) === 1 ? 'The website ' . $sites[0] . ' is' : 'The websites ' . implode(', ', $sites) . ' are')
                            . ' no longer part of this hosting account, so this certificate is not installed any more.'
                            . ' Add the website again and the certificate is installed again within the hour, or remove the certificate from this list.';
                    }
                    $data->put($record);
                }
            });
        } catch (PanelException | StoreException $e) {
            // the daily look notices it as well
        }
    }

    /** E-mail alerts for what needs the owner. Whatever goes wrong here never fails the run. */
    private function tell(): void
    {
        try {
            $this->alerts?->run();
        } catch (\Throwable $e) {
            // told on a later run
        }
    }

    private function needsLook(Record $record): bool
    {
        return match ($record->stage) {
            // the customer has not chosen a website yet; with a key on record an order was sent, so look
            Snapshot::STAGE_NEW     => $record->keyId !== '' && time() - $record->checkedAt >= self::RECHECK_EVERY,
            Snapshot::STAGE_PENDING => true,
            Snapshot::STAGE_ISSUED  => Installer::due($record) || Reissuer::due($record) || time() - $record->checkedAt >= self::QUIET_CHECK,
            Snapshot::STAGE_ENDED   => $record->proofs !== null,
            default                 => time() - $record->checkedAt >= self::RECHECK_EVERY,
        };
    }

    private function cleanKeys(): void
    {
        try {
            $keys = $this->keys;
            $this->store->update(static function (StoreData $data) use ($keys): void {
                if ($data->ownKeyIds() === [] && $data->ownCsrIds() === []) {
                    return;
                }
                $removed = $keys->cleanup($data->ownKeyIds(), $data->ownCsrIds(), $data->keysInUse(), $data->csrsInUse());
                $data->forget($removed['keys'], $removed['csrs']);
            });
        } catch (PanelException | StoreException $e) {
            // unused keys harm nothing; the next run tries again
        }
    }

    /**
     * @param string $paused when set, why the whole account is waiting; shown instead of each certificate's own state
     * @return array<int,array<string,mixed>>
     */
    private function summary(string $paused = ''): array
    {
        $rows = [];
        foreach ($this->store->read()->all() as $record) {
            if (Renewal::retired($record)) {
                continue; // its successor is on the list
            }
            $rows[] = [
                'name'       => (string)($record->names[0] ?? ''),
                'names'      => count($record->names),
                'stage'      => $record->stage,
                'installed'  => $record->installed !== null,
                'not_after'  => (int)($record->installed['not_after'] ?? 0),
                'order_ends' => $record->orderEndsAt,
                'sites'      => array_values(array_map('strval', (array)($record->installed['sites'] ?? []))),
                'problem'    => $paused !== '' ? $paused : $record->lastError,
                'checked_at' => $record->checkedAt,
            ];
        }

        return $rows;
    }
}
