<?php

declare(strict_types=1);

namespace SslPlugin\Web;

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Order\EnrollException;
use SslPlugin\Order\EnrollInputException;
use SslPlugin\Order\EnrollRequest;
use SslPlugin\Order\Approvers;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\DomainState;
use SslPlugin\Order\DownloadException;
use SslPlugin\Order\Downloads;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\InstallException;
use SslPlugin\Order\Installer;
use SslPlugin\Order\ReissueException;
use SslPlugin\Order\Reissuer;
use SslPlugin\Order\PreFlight;
use SslPlugin\Order\Prover;
use SslPlugin\Order\RedeemException;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Panel\HasRedirects;
use SslPlugin\Panel\Panel;
use SslPlugin\Panel\PanelException;
use SslPlugin\Panel\PanelName;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Store\StoreException;
use SslPlugin\Support\ActivityLog;
use SslPlugin\Support\TraceId;
use SslPlugin\View\Activity;
use SslPlugin\View\Status;
use SslPlugin\View\View;

/**
 * The customer side of the plugin, the same in every panel: turns a request into the HTML of the content area.
 * The panel's page file only wires this up and prints the result inside the panel's frame.
 *
 *   ?page=            the account's certificates
 *   ?page=add         paste a token (POST checks it)
 *   ?page=configure&id=   choose what the certificate protects (POST places the order)
 *   ?page=reissue&id= replace an installed certificate now (GET explains and asks, POST with the ticked box starts it)
 *   ?page=renew&id=   the order was renewed: paste the new token for a website that already has a certificate
 *   ?page=view&id=    one certificate (POST with do=remove takes it off the list, do=check asks for validation again,
 *                     do=resend sends the approval e-mails again)
 *   ?page=proof&id=&name= prove one name another way (file, DNS record, approval e-mail)
 *   ?page=activity    what was done for the account's certificates, newest first (&problems=1, &id= one certificate)
 */
final class App
{
    /** set by a panel whose page file can send a file instead of a page (see download()) */
    public bool $offersDownloads = false;

    /** why the last download() gave no file, shown on the certificate's page @var array<string,string>|null */
    private ?array $downloadProblem = null;

    public function __construct(
        private readonly AccountStore $store,
        private readonly Client $client,
        private readonly Config $config,
        private readonly FormGuard $guard,
        private readonly View $view,
        private readonly Panel $panel,
        /** reads a web address, null when it cannot tell; used to see whether a validation file is visible */
        private readonly ?\Closure $fetch = null,
        /** DNS records of a name (tests); the checks before an order run only where the page can look outside ($fetch) */
        private readonly ?\Closure $lookup = null,
    ) {
    }

    /**
     * A file to send instead of a page, or null when this request is not a download or the file cannot be made
     * (handle() then shows the certificate's page with the reason).
     *
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @return array{name:string,type:string,body:string}|null
     */
    public function download(string $method, array $query, array $post): ?array
    {
        $this->downloadProblem = null;
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        if (!$this->offersDownloads || ($query['page'] ?? '') !== 'download' || !preg_match('/^[0-9a-f]{16}$/', $id)) {
            return null;
        }
        try {
            $data   = $this->store->read();
            $record = $this->store->isFromAnotherServer($data) ? null : $data->get($id);
            if ($record === null) {
                return null;
            }
            // a file with a private key in it is only ever the answer to our own form, never to a link
            if (!$this->guard->accepts('download:' . $id, $method, $post)) {
                $this->downloadProblem = ['title' => 'Nothing was downloaded', 'text' => 'The page was open for too long. Please try again.', 'tone' => 'warning'];

                return null;
            }

            return (new Downloads($this->panel->sites(), $this->panel->keys(), $this->client))->file(
                $record,
                is_string($post['format'] ?? null) ? $post['format'] : '',
                is_string($post['password'] ?? null) ? $post['password'] : '',
            );
        } catch (DownloadException $e) {
            $this->downloadProblem = ['title' => 'The file could not be made', 'text' => $e->getMessage(), 'tone' => 'danger'];
        } catch (PanelException | StoreException $e) {
            $this->downloadProblem = ['title' => 'The file could not be made', 'text' => PanelName::get() . ' did not answer. Please try again in a moment.', 'tone' => 'danger'];
        }

        return null;
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     */
    public function handle(string $method, array $query, array $post): string
    {
        $page = is_string($query['page'] ?? null) ? $query['page'] : '';
        try {
            // an account that came from another server: nothing works until its owner says this server takes over
            if ($this->store->isFromAnotherServer($this->store->read())) {
                if (strtoupper($method) === 'POST' && ($post['do'] ?? '') === 'claim') {
                    if (!$this->guard->accepts('claim', $method, $post)) {
                        return $this->list(['title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.', 'tone' => 'warning']);
                    }
                    $this->store->claim();

                    return $this->list(['title' => 'Your certificates are now managed on this server', 'text' => 'Each one is checked in the next few minutes: whether its private key came along and whether your website uses it.', 'tone' => 'success']);
                }

                return $this->list();
            }
            return match ($page) {
                ''      => $this->list(),
                'add'   => $this->add($method, $post),
                'configure' => $this->configure($method, is_string($query['id'] ?? null) ? $query['id'] : '', $post),
                'reissue' => $this->reissue($method, is_string($query['id'] ?? null) ? $query['id'] : '', $post),
                'renew' => $this->renew($method, is_string($query['id'] ?? null) ? $query['id'] : '', $post),
                'view'  => $this->show($method, is_string($query['id'] ?? null) ? $query['id'] : '', $post),
                'proof' => $this->proof($method, is_string($query['id'] ?? null) ? $query['id'] : '', is_string($query['name'] ?? null) ? strtolower($query['name']) : '', $post),
                'activity' => $this->activity($query),
                'alerts' => $this->alertMails($method, $post),
                'download' => $this->show('GET', is_string($query['id'] ?? null) ? $query['id'] : '', [], $this->downloadProblem),
                default => $this->list(),
            };
        } catch (PanelException $e) {
            return $this->view->render('cpanel/problem', ['title' => PanelName::get() . ' did not answer', 'text' => $e->getMessage(), 'code' => PanelName::tag() . ' · ' . TraceId::current()]);
        } catch (StoreException $e) {
            return $this->view->render('cpanel/problem', ['title' => 'Your certificate data could not be opened', 'text' => $e->getMessage(), 'code' => 'STORE-' . $e->getCode()]);
        }
    }

    /** @param array{title:string,text:string,tone:string}|null $flash */
    private function list(?array $flash = null): string
    {
        $data = $this->store->read();
        $rows = [];
        foreach ($data->all() as $record) {
            $level  = Renewal::renewable($record) ? Renewal::level($record) : '';
            $rows[] = [
                'ends'    => $level !== '' ? ($level === Renewal::LEVEL_ENDED ? 'Order ended ' : 'Order ends ') . View::date($record->orderEndsAt) : '',
                'id'      => $record->id,
                'name'    => $record->names[0] ?? '',
                'more'    => max(0, count($record->names) - 1),
                'status'  => Status::of($record, Renewal::successor($data, $record) !== null),
                'problem' => Renewal::retired($record) ? '' : $record->lastError,
                'expires' => View::date($record->installed['not_after'] ?? null),
                'added'   => View::date($record->createdAt),
            ];
        }

        return $this->view->render('cpanel/list', ['rows' => $rows, 'flash' => $flash, 'moved' => $this->store->isFromAnotherServer($data), 'attention' => $this->attention($data)]);
    }

    /**
     * What needs the owner now: the same occasions the alert e-mails are about, whether a mail went out or not
     * (mails may be off or have no address). Shown at the top of the list, as cPanel's own notification bell
     * takes no messages from plugins.
     *
     * @return array<int,array{id:string,title:string,text:string}>
     */
    private function attention(StoreData $data): array
    {
        if ($this->store->isFromAnotherServer($data)) {
            return []; // the list says it in its own words
        }
        $out = [];
        foreach ($data->all() as $record) {
            $copy         = clone $record;
            $copy->alerts = [];
            foreach (\SslPlugin\Alert\Alerts::due($copy, $data, time()) as $message) {
                $out[] = ['id' => $record->id, 'title' => $message['subject'], 'text' => (string)($message['lines'][1] ?? $message['lines'][0] ?? '')];
            }
        }

        return array_slice($out, 0, 5);
    }

    /**
     * The owner's choice for alert e-mails: on or off for this account, and where they go.
     *
     * @param array<string,mixed> $post
     */
    private function alertMails(string $method, array $post): string
    {
        $contact = \SslPlugin\Alert\SendmailMailer::address($this->panel->domains()->contactEmail());
        $data    = $this->store->read();
        $values  = ['on' => !$data->mailsOff, 'to' => $data->mailTo];
        $error   = '';
        $flash   = null;
        if (strtoupper($method) === 'POST' && $this->config->alertsOn()) {
            if (!$this->guard->accepts('alerts', $method, $post)) {
                $flash = ['title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.', 'tone' => 'warning'];
            } else {
                $values = ['on' => ($post['on'] ?? '') === '1', 'to' => trim(is_string($post['to'] ?? null) ? $post['to'] : '')];
                $to     = $values['to'] === '' ? '' : \SslPlugin\Alert\SendmailMailer::address($values['to']);
                if ($values['to'] !== '' && $to === '') {
                    $error = 'This does not look like an e-mail address.';
                } else {
                    $this->store->update(static function (StoreData $data) use ($values, $to): void {
                        $data->mailsOff = !$values['on'];
                        $data->mailTo   = $to;
                    });
                    $values['to'] = $to;
                    $flash = match (true) {
                        $values['on'] && $to === '' && $contact === '' => ['title' => 'Saved, but no address yet', 'text' => 'Your account has no contact address in ' . PanelName::get() . ', so no alert e-mails can be sent. Enter an address here or set your contact address.', 'tone' => 'warning'],
                        $values['on'] => ['title' => 'Saved', 'text' => 'Alert e-mails go to ' . ($to !== '' ? $to : $contact) . '.', 'tone' => 'success'],
                        default => ['title' => 'Saved', 'text' => 'You get no alert e-mails for this account. Anything that needs you is still shown at the top of the certificates page.', 'tone' => 'success'],
                    };
                }
            }
        }

        return $this->view->render('cpanel/alerts', [
            'hostOff' => !$this->config->alertsOn(),
            'contact' => $contact,
            'values'  => $values,
            'error'   => $error,
            'flash'   => $flash,
        ]);
    }

    /** @param array<string,mixed> $query */
    private function activity(array $query): string
    {
        $data         = $this->store->read();
        $certificates = [];
        foreach ($data->all() as $record) {
            try {
                $certificates[Token::parse($record->token)->masked()] = ['id' => $record->id, 'name' => $record->names[0] ?? ''];
            } catch (\Throwable) {
                // a record without a readable token has no calls to match
            }
        }
        $id       = is_string($query['id'] ?? null) && $data->get($query['id']) !== null ? $query['id'] : '';
        $problems = ($query['problems'] ?? '') === '1';
        $entries  = array_reverse((new ActivityLog($this->store->directory()))->recent(2000));

        return $this->view->render('cpanel/activity', [
            'rows'     => Activity::rows($entries, $certificates, $problems, $id),
            'problems' => $problems,
            'id'       => $id,
            'certName' => $id !== '' ? (string)($data->get($id)->names[0] ?? '') : '',
        ]);
    }

    /** @param array<string,mixed> $post */
    private function add(string $method, array $post): string
    {
        $state = ['pasted' => '', 'error' => null, 'accepted' => null, 'existing' => null];
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('cpanel/add', $state);
        }
        $pasted = is_string($post['token'] ?? null) ? trim($post['token']) : '';
        $state['pasted'] = mb_substr($pasted, 0, 200);

        if (!$this->guard->accepts('add', $method, $post)) {
            $state['error'] = ['title' => 'This page was open for too long', 'text' => 'Please check the token again.', 'code' => ''];

            return $this->view->render('cpanel/add', $state);
        }

        try {
            $result = (new Redeemer($this->client, $this->config->environment(), $this->store))->redeem($pasted);
            $record = $result['record'];
            $state['pasted'] = '';
            if ($result['added']) {
                $state['accepted'] = ['id' => $record->id, 'status' => Status::of($record), 'names' => $record->names];
            } else {
                $state['existing'] = ['id' => $record->id, 'name' => $record->names[0] ?? ''];
            }
        } catch (InvalidTokenException $e) {
            $state['error'] = [
                'title' => 'We couldn\'t recognise this token',
                'text'  => 'Most often a few characters are missing at the start or end. Copy it again from the e-mail or the order page of your hosting provider.',
                'code'  => 'TOKEN_FORMAT',
            ];
        } catch (RedeemException $e) {
            $state['error'] = ['title' => 'This token can no longer be used', 'text' => $e->getMessage(), 'code' => 'ORDER_ENDED'];
        } catch (GatewayException $e) {
            $state['error'] = [
                'title' => $e->kind === GatewayException::KIND_TOKEN ? 'We couldn\'t recognise this token' : 'The token could not be checked right now',
                'text'  => $e->getMessage() . ($e->isTemporary() ? ' Nothing was changed; please try again in a few minutes.' : ''),
                'code'  => strtoupper($e->kind) . ($e->httpCode ? '-' . $e->httpCode : '') . ' · ' . TraceId::current(),
            ];
        }

        return $this->view->render('cpanel/add', $state);
    }

    /** @param array<string,mixed> $post */
    private function configure(string $method, string $id, array $post): string
    {
        $record = preg_match('/^[0-9a-f]{16}$/', $id) ? $this->store->read()->get($id) : null;
        if ($record === null) {
            return $this->list(['title' => 'That certificate is not on your list', 'text' => 'It may have been removed.', 'tone' => 'warning']);
        }
        if ($record->stage !== Snapshot::STAGE_NEW || ($record->operation['name'] ?? '') === Enroller::OPERATION) {
            return $this->show('GET', $id, []);
        }

        $domains = $this->panel->domains();
        $state   = [
            'id'      => $id,
            'domains' => $domains->all(),
            // names that are no website of their own but belong to one (aliases, mail names), where a panel has them
            'extraNames' => method_exists($domains, 'extraNames') ? $domains->extraNames() : [],
            'values'  => ['email' => $domains->contactEmail(), 'proof' => EnrollRequest::PROOF_AUTO, 'key_type' => \SslPlugin\Panel\KeyTypes::DEFAULT],
            'errors'  => [],
            'error'   => null,
            'keyTypes' => \SslPlugin\Panel\KeyTypes::ALL,
            'renewing' => '',
            'san'      => $record->san,
        ];
        // on an order with extra names the www. address is one of them: ticked unless the customer unticks it
        $state['values']['www'] = (int)($record->san['single'] ?? 0) > 0 ? '1' : '';
        // a renewal starts from the settings of the certificate it renews
        $old = $record->renews !== '' ? $this->store->read()->get($record->renews) : null;
        if ($old !== null) {
            $state['values']   = Renewal::prefill($old) + $state['values'];
            $state['renewing'] = (string)($old->names[0] ?? '');
        }
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('cpanel/configure', $state);
        }

        // what was typed comes back into the form if anything is wrong
        foreach (['domain', 'wildcard', 'www', 'key_type', 'proof', 'first_name', 'last_name', 'email', 'phone'] as $field) {
            $state['values'][$field] = is_string($post[$field] ?? null) ? mb_substr(trim($post[$field]), 0, 200) : '';
        }
        $state['values']['more'] = array_values(array_filter((array)($post['more'] ?? []), 'is_string'));

        if (!$this->guard->accepts('configure:' . $id, $method, $post)) {
            $state['error'] = ['title' => 'This page was open for too long', 'text' => 'Nothing was sent. Please check the form and send it again.', 'code' => ''];

            return $this->view->render('cpanel/configure', $state);
        }
        try {
            $request = EnrollRequest::fromForm($post, $domains, $record->san);
            // look at the names the way the certificate authority will, before anything is sent
            $notes = [];
            if ($this->fetch !== null) {
                $check = (new PreFlight($domains, $this->panel->proofFiles(), $this->panel->proofZones(), $this->fetch, $this->lookup))->check($request);
                if ($check['warnings'] !== [] && ($post['anyway'] ?? '') !== '1') {
                    $state['warnings'] = $check['warnings'];
                    $state['notes']    = $check['notes'];

                    return $this->view->render('cpanel/configure', $state);
                }
                $request = $request->withDns($check['dns']);
                $notes   = $check['notes'];
            }
            $this->enroller()->enroll($id, $request);
            // set up for a website that already has a certificate from an earlier order: it renews that one
            Renewal::linkByName($this->store, $id);
        } catch (EnrollInputException $e) {
            $state['errors'] = $e->errors;
            $state['error']  = ['title' => 'Please check the marked fields', 'text' => '', 'code' => ''];

            return $this->view->render('cpanel/configure', $state);
        } catch (EnrollException $e) {
            if ($e->unconfirmed) {
                return $this->show('GET', $id, [], ['title' => 'We are not sure the order was placed', 'text' => $e->getMessage(), 'tone' => 'warning', 'code' => $e->reference]);
            }
            $state['error'] = ['title' => 'The order could not be placed', 'text' => $e->getMessage(), 'code' => $e->reference];

            return $this->view->render('cpanel/configure', $state);
        }

        $told = implode(' ', array_map(static fn (array $n): string => $n['text'], $notes));

        return $this->show('GET', $id, [], ['title' => 'Order placed', 'text' => trim('The certificate authority now checks that the domain is yours. ' . $told), 'tone' => 'success']);
    }

    /**
     * Another way to prove one name while the order waits: a file, a DNS record, or an approval e-mail to one of
     * the domain's standard owner addresses. The Gateway is told; the new proof is placed when the page is shown.
     *
     * @param array<string,mixed> $post
     */
    private function proof(string $method, string $id, string $name, array $post): string
    {
        $record = preg_match('/^[0-9a-f]{16}$/', $id) ? $this->store->read()->get($id) : null;
        if ($record === null) {
            return $this->list(['title' => 'That certificate is not on your list', 'text' => 'It may have been removed.', 'tone' => 'warning']);
        }
        if (!in_array($name, array_map('strtolower', $record->names), true) || $record->stage !== Snapshot::STAGE_PENDING || $record->operation !== null) {
            return $this->show('GET', $id, [], ['title' => 'Nothing to change', 'text' => 'This name is not waiting for a proof.', 'tone' => 'info']);
        }
        try {
            $token    = Token::parse($record->token);
            $snapshot = Snapshot::fromGateway($this->client->details($token));
        } catch (GatewayException | InvalidTokenException | \UnexpectedValueException $e) {
            return $this->show('GET', $id, []);
        }
        $domain = $snapshot->domain($name);
        if ($snapshot->stage !== Snapshot::STAGE_PENDING || $domain === null || $domain->isValidated()) {
            return $this->show('GET', $id, [], ['title' => 'Nothing to change', 'text' => 'This name is already proven or not waiting for a proof.', 'tone' => 'info']);
        }

        $wildcard = str_starts_with($name, '*.');
        $base     = $wildcard ? substr($name, 2) : $name;
        $zone     = $this->panel->domains()->owner($name) !== null || $wildcard ? $this->panel->proofZones()->authority($base) : ['zone' => '', 'local' => false];
        $emails   = Approvers::of($name, (string)($zone['zone'] ?? ''));
        $current  = $domain->method;
        $state    = [
            'id'          => $id,
            'name'        => $name,
            'current'     => $current,
            'fileAllowed' => !$wildcard,
            'dnsHere'     => ($zone['local'] ?? false) === true,
            'emails'      => $emails,
            'chosen'      => $current === DomainState::METHOD_HTTPS ? DomainState::METHOD_HTTP : $current,
            'chosenEmail' => in_array($domain->email, $emails, true) ? $domain->email : (string)($emails[0] ?? ''),
            'error'       => null,
        ];
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('cpanel/proof', $state);
        }
        if (!$this->guard->accepts('proof:' . $id . ':' . $name, $method, $post)) {
            $state['error'] = ['title' => 'This page was open for too long', 'text' => 'Nothing was changed. Please choose again.', 'code' => ''];

            return $this->view->render('cpanel/proof', $state);
        }
        $choice = is_string($post['method'] ?? null) ? $post['method'] : '';
        $email  = is_string($post['email'] ?? null) ? strtolower(trim($post['email'])) : '';
        $state['chosen']      = $choice;
        $state['chosenEmail'] = $email;
        if (!in_array($choice, $wildcard ? [DomainState::METHOD_DNS, DomainState::METHOD_EMAIL] : [DomainState::METHOD_HTTP, DomainState::METHOD_DNS, DomainState::METHOD_EMAIL], true)
            || ($choice === DomainState::METHOD_EMAIL && !in_array($email, $emails, true))) {
            $state['error'] = ['title' => 'Please choose one of the ways', 'text' => $choice === DomainState::METHOD_EMAIL ? 'Choose one of the listed addresses.' : 'Nothing was changed.', 'code' => ''];

            return $this->view->render('cpanel/proof', $state);
        }
        try {
            $this->client->changeValidation($token, $name, $choice === DomainState::METHOD_EMAIL ? $email : $choice);
        } catch (GatewayException $e) {
            $state['error'] = ['title' => 'The way could not be changed', 'text' => $e->getMessage(), 'code' => strtoupper($e->kind) . ($e->httpCode ? '-' . $e->httpCode : '') . ' · ' . TraceId::current()];

            return $this->view->render('cpanel/proof', $state);
        }
        $told = match ($choice) {
            DomainState::METHOD_EMAIL => 'An approval e-mail goes to ' . $email . '. Open it and follow the link.',
            DomainState::METHOD_DNS   => ($zone['local'] ?? false) === true ? 'We add the DNS record for you.' : 'Add the DNS record shown below where the DNS of the domain is managed.',
            default                   => 'We place the validation file on the website.',
        };

        return $this->show('GET', $id, [], ['title' => 'Changed', 'text' => $told, 'tone' => 'success']);
    }

    /**
     * Replace now, asked for by the customer. Nothing starts without the form of this page and its ticked box.
     *
     * @param array<string,mixed> $post
     */
    private function reissue(string $method, string $id, array $post): string
    {
        $record = preg_match('/^[0-9a-f]{16}$/', $id) ? $this->store->read()->get($id) : null;
        if ($record === null) {
            return $this->list(['title' => 'That certificate is not on your list', 'text' => 'It may have been removed.', 'tone' => 'warning']);
        }
        if (!Reissuer::possible($record)) {
            return $this->show('GET', $id, [], strtoupper($method) === 'POST'
                ? ['title' => 'Nothing was started', 'text' => 'This certificate cannot be replaced right now. It may already be on its way.', 'tone' => 'warning']
                : null);
        }
        $from     = Reissuer::dueFrom($record);
        $takeover = $record->foreign !== null || $record->manage === 'elsewhere';
        $names    = array_values(array_map('strval', $record->names));
        $main     = (string)($names[0] ?? '');
        $current  = array_slice(Reissuer::ordered($names, strtolower((string)($record->installed['names'][0] ?? $main))), 1);
        $san      = $record->san;
        // names can change only within what the order includes, so only when that is known
        $offer    = !$takeover && $main !== '' && $san !== null && ((int)($san['single'] ?? 0) > 0 || (int)($san['wildcard'] ?? 0) > 0 || $current !== []);
        $domains  = $offer ? $this->panel->domains() : null;
        $state    = [
            'id'         => $id,
            'title'      => $main,
            'names'      => $names,
            'installed'  => $record->installed,
            'renewsFrom' => $from > time() ? View::date($from) : '',
            'takeover'   => $takeover,
            'error'      => null,
            'offerNames' => $offer,
            'main'       => $main,
            'san'        => $san,
            'current'    => $current,
            'more'       => $current,
            'choices'    => $domains === null ? [] : $this->nameChoices($domains, $main, $current, $san),
            'errors'     => [],
            'warnings'   => [],
            'notes'      => [],
        ];
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('cpanel/reissue', $state);
        }
        if (!$this->guard->accepts('reissue:' . $id, $method, $post)) {
            $state['error'] = ['title' => 'This page was open for too long', 'text' => 'Nothing was started. Please confirm again.', 'code' => ''];

            return $this->view->render('cpanel/reissue', $state);
        }
        // the names the customer wants afterwards; null = no change
        $extra = null;
        $dns   = [];
        $notes = [];
        if ($domains !== null && ($post['names_shown'] ?? '') === '1') {
            $state['more'] = array_values(array_filter(array_map(static fn ($n): string => is_string($n) ? strtolower(trim($n)) : '', (array)($post['more'] ?? [])), static fn (string $n): bool => $n !== ''));
            try {
                $picked = EnrollRequest::pickExtras((array)($post['more'] ?? []), $main,
                    static fn (string $n): bool => in_array($n, $current, true) || $domains->owner($n) !== null, $san);
            } catch (EnrollInputException $e) {
                $state['errors'] = $e->errors;

                return $this->view->render('cpanel/reissue', $state);
            }
            if (array_diff($picked, $current) !== [] || array_diff($current, $picked) !== []) {
                $extra = $picked;
            }
        }
        if (($post['confirm'] ?? '') !== '1') {
            $state['error'] = ['title' => 'Please tick the box to confirm', 'text' => 'Nothing was started.', 'code' => ''];

            return $this->view->render('cpanel/reissue', $state);
        }
        if ($extra !== null) {
            $added = array_values(array_diff($extra, $current));
            $dns   = method_exists($domains, 'provenByDnsOnly') ? array_values(array_filter($added, static fn (string $n): bool => $domains->provenByDnsOnly($n))) : [];
            if ($added !== [] && $this->fetch !== null) {
                // the new names are looked at the way the certificate authority will, before anything is sent
                $check = (new PreFlight($domains, $this->panel->proofFiles(), $this->panel->proofZones(), $this->fetch, $this->lookup))
                    ->check(EnrollRequest::forNames($main, $added, $dns));
                $mine  = static fn (array $list): array => array_values(array_filter($list, static fn (array $w): bool => in_array($w['name'], $added, true)));
                if ($mine($check['warnings']) !== [] && ($post['anyway'] ?? '') !== '1') {
                    $state['warnings'] = $mine($check['warnings']);
                    $state['notes']    = $mine($check['notes']);

                    return $this->view->render('cpanel/reissue', $state);
                }
                $dns   = array_values(array_unique(array_merge($dns, array_intersect($check['dns'], $added))));
                $notes = $mine($check['notes']);
            }
        }
        try {
            $this->reissuer()->reissue($id, $extra, $dns);
        } catch (ReissueException $e) {
            if ($e->open) {
                return $this->show('GET', $id, [], ['title' => 'We are not sure the request arrived', 'text' => $e->getMessage(), 'tone' => 'warning', 'code' => $e->reference]);
            }
            $state['error'] = ['title' => 'The certificate could not be replaced', 'text' => $e->getMessage() . ' Your website keeps using the current certificate.', 'code' => $e->reference];

            return $this->view->render('cpanel/reissue', $state);
        }

        $told = implode(' ', array_map(static fn (array $n): string => $n['text'], $notes));

        return $this->show('GET', $id, [], ['title' => 'A new certificate was requested', 'text' => trim('Your website keeps using the current one until the new one is ready. That usually takes a few minutes. ' . $told), 'tone' => 'success']);
    }

    /**
     * The names a replacement may add or keep: the account's websites and the names that belong to one (where the
     * panel has them), plus the extra names on the certificate now, even when they are no longer on this account.
     *
     * @param string[] $current
     * @return string[]
     */
    private function nameChoices(\SslPlugin\Panel\Domains $domains, string $main, array $current, ?array $san = null): array
    {
        $all = array_map(static fn (array $d): string => strtolower((string)($d['name'] ?? '')), $domains->all());
        // on an order with extra names the www. address is not included on its own: offer it first
        if ((int)($san['single'] ?? 0) > 0 && $main !== '' && !str_starts_with($main, '*.') && !str_starts_with($main, 'www.')) {
            array_unshift($all, 'www.' . $main);
        }
        if (method_exists($domains, 'extraNames')) {
            $all = array_merge($all, array_map('strtolower', array_map('strval', $domains->extraNames())));
        }

        return array_values(array_filter(array_unique(array_merge($current, $all)), static fn (string $n): bool => $n !== '' && $n !== $main));
    }

    /**
     * A new token for a website that already has a certificate: the order was renewed at the hosting provider.
     * The token is checked like any other, tied to the certificate it renews, and its form comes filled in.
     *
     * @param array<string,mixed> $post
     */
    private function renew(string $method, string $id, array $post): string
    {
        $data = $this->store->read();
        $old  = preg_match('/^[0-9a-f]{16}$/', $id) ? $data->get($id) : null;
        if ($old === null) {
            return $this->list(['title' => 'That certificate is not on your list', 'text' => 'It may have been removed.', 'tone' => 'warning']);
        }
        if (!Renewal::renewable($old)) {
            return $this->show('GET', $id, []);
        }
        $next = Renewal::successor($data, $old);
        if ($next !== null) {
            // a new token was already added for it: carry on where that one stands
            return $next->stage === Snapshot::STAGE_NEW ? $this->configure('GET', $next->id, []) : $this->show('GET', $next->id, []);
        }
        $state = [
            'id'         => $id,
            'title'      => (string)($old->names[0] ?? ''),
            'ends'       => View::date($old->orderEndsAt),
            'ended'      => Renewal::level($old) === Renewal::LEVEL_ENDED,
            'renewalUrl' => $this->config->renewalUrl(),
            'pasted'     => '',
            'error'      => null,
        ];
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('cpanel/renew', $state);
        }
        $pasted = is_string($post['token'] ?? null) ? trim($post['token']) : '';
        $state['pasted'] = mb_substr($pasted, 0, 200);
        if (!$this->guard->accepts('renew:' . $id, $method, $post)) {
            $state['error'] = ['title' => 'This page was open for too long', 'text' => 'Please check the token again.', 'code' => ''];

            return $this->view->render('cpanel/renew', $state);
        }
        try {
            $record = (new Redeemer($this->client, $this->config->environment(), $this->store))->redeem($pasted)['record'];
        } catch (InvalidTokenException $e) {
            $state['error'] = ['title' => 'We couldn\'t recognise this token', 'text' => 'Most often a few characters are missing at the start or end. Copy it again from the e-mail or the order page of your hosting provider.', 'code' => 'TOKEN_FORMAT'];

            return $this->view->render('cpanel/renew', $state);
        } catch (RedeemException $e) {
            $state['error'] = ['title' => 'This token can no longer be used', 'text' => $e->getMessage(), 'code' => 'ORDER_ENDED'];

            return $this->view->render('cpanel/renew', $state);
        } catch (GatewayException $e) {
            $state['error'] = [
                'title' => $e->kind === GatewayException::KIND_TOKEN ? 'We couldn\'t recognise this token' : 'The token could not be checked right now',
                'text'  => $e->getMessage() . ($e->isTemporary() ? ' Nothing was changed; please try again in a few minutes.' : ''),
                'code'  => strtoupper($e->kind) . ($e->httpCode ? '-' . $e->httpCode : '') . ' · ' . TraceId::current(),
            ];

            return $this->view->render('cpanel/renew', $state);
        }
        if ($record->id === $old->id) {
            $state['error'] = ['title' => 'This is the token the certificate already uses', 'text' => 'A renewed order comes with a new token. Look for it in the newest e-mail or order page of your hosting provider.', 'code' => ''];

            return $this->view->render('cpanel/renew', $state);
        }
        if (!Renewal::link($this->store, $old->id, $record->id)) {
            $state['error'] = ['title' => 'This token is already used for another certificate', 'text' => 'It is on your list' . (($record->names[0] ?? '') !== '' ? ' for ' . $record->names[0] : '') . '. A renewal needs a token that is not in use yet.', 'code' => ''];

            return $this->view->render('cpanel/renew', $state);
        }
        $state['pasted'] = '';

        return $record->stage === Snapshot::STAGE_NEW
            ? $this->configure('GET', $record->id, [])
            : $this->show('GET', $record->id, [], ['title' => 'New order added', 'text' => 'It takes over from the current certificate as soon as its own certificate is installed.', 'tone' => 'success']);
    }

    /**
     * What the certificate page says about the end of the order; null while there is nothing to say.
     *
     * @return array<string,mixed>|null
     */
    private function renewalOf(Record $record, StoreData $data): ?array
    {
        $level = Renewal::level($record);
        $next  = Renewal::successor($data, $record);
        if (!Renewal::renewable($record) || ($level === '' && $next === null)) {
            return null; // nothing to say yet; a renewal that is under way is shown however far the end is
        }

        return [
            'level'     => $level,
            'ends'      => View::date($record->orderEndsAt),
            'days'      => Renewal::daysLeft($record),
            'expires'   => View::date($record->installed['not_after'] ?? null),
            'url'       => $this->config->renewalUrl(),
            'successor' => $next?->id ?? '',
        ];
    }

    /** @param callable(Record):void $change */
    private function mark(string $id, callable $change): ?Record
    {
        return $this->store->update(static function (StoreData $data) use ($id, $change): ?Record {
            $record = $data->get($id);
            if ($record !== null) {
                $change($record);
                $data->put($record);
            }

            return $record;
        });
    }

    private function reissuer(): Reissuer
    {
        return new Reissuer($this->client, $this->store, $this->panel->keys($this->config->brandName() !== '' ? $this->config->brandName() : 'SSL plugin'));
    }

    private function enroller(): Enroller
    {
        return new Enroller($this->client, $this->store, $this->panel->keys($this->config->brandName() !== '' ? $this->config->brandName() : 'SSL plugin'));
    }

    /**
     * What the panel wants the owner to know about the websites of this certificate (a panel feature that may
     * replace it, for example). A panel that has nothing to say has no such method.
     *
     * @return array<int,array{title:string,text:string}>
     */
    private function hints(Record $record): array
    {
        $sites = $this->panel->sites();
        $names = array_values(array_unique(array_merge(array_map('strval', (array)($record->installed['sites'] ?? [])), array_keys($record->away ?? []))));
        if ($names === [] || !method_exists($sites, 'hints')) {
            return [];
        }
        try {
            return array_values(array_filter((array)$sites->hints($names), 'is_array'));
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function installer(): Installer
    {
        return new Installer($this->client, $this->store, $this->panel->keys(), $this->panel->domains(), $this->panel->sites());
    }

    private function prover(): Prover
    {
        return new Prover($this->client, $this->store, $this->panel->domains(), $this->panel->proofFiles(), $this->panel->proofZones(), $this->fetch, $this->config);
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,string>|null $flash
     */
    private function show(string $method, string $id, array $post, ?array $flash = null): string
    {
        $record = preg_match('/^[0-9a-f]{16}$/', $id) ? $this->store->read()->get($id) : null;
        if ($record === null) {
            return $this->list(['title' => 'That certificate is not on your list', 'text' => 'It may have been removed.', 'tone' => 'warning']);
        }

        $ask      = false;
        $install  = false;
        $takeBack = strtoupper($method) === 'POST' && ($post['do'] ?? '') === 'takeback' && $this->guard->accepts('takeback:' . $id, $method, $post);
        $mode    = is_string($post['do'] ?? null) ? $post['do'] : '';
        if (strtoupper($method) === 'POST' && ($post['do'] ?? '') === 'check' && $this->guard->accepts('check:' . $id, $method, $post)) {
            $ask = true;
        } elseif (strtoupper($method) === 'POST' && ($post['do'] ?? '') === 'resend' && $this->guard->accepts('resend:' . $id, $method, $post)) {
            try {
                $this->client->resendValidationEmail(Token::parse($record->token));
                $flash = ['title' => 'The approval e-mail was sent again', 'text' => 'It may take a few minutes to arrive. Look in the spam folder too.', 'tone' => 'success'];
            } catch (GatewayException | InvalidTokenException $e) {
                $flash = ['title' => 'The e-mail could not be sent again', 'text' => $e->getMessage(), 'tone' => 'danger', 'code' => TraceId::current()];
            }
        } elseif (strtoupper($method) === 'POST' && ($post['do'] ?? '') === 'install' && $this->guard->accepts('install:' . $id, $method, $post)) {
            $install = true;
            if ($record->foreign !== null) {
                // "look again": the private key may have been uploaded to the panel since
                $record = $this->mark($id, static function (Record $r): void {
                    $r->unseenSince = time();
                }) ?? $record;
            }
        } elseif (strtoupper($method) === 'POST' && in_array($mode, ['elsewhere', 'here'], true) && $this->guard->accepts($mode . ':' . $id, $method, $post)) {
            // who replaces this certificate: another system (this server only installs), or the plugin again
            $record = $this->mark($id, static function (Record $r) use ($mode): void {
                $r->manage = $mode === 'elsewhere' ? 'elsewhere' : '';
                if ($mode === 'elsewhere') {
                    $r->lastError = '';
                } elseif ($r->foreign !== null) {
                    $r->unseenSince = time();
                }
            }) ?? $record;
            $flash = $mode === 'elsewhere'
                ? ['title' => 'Left to the other system', 'text' => 'This server no longer replaces this certificate. A new version is installed here once its private key is in ' . PanelName::get() . '.', 'tone' => 'success']
                : ['title' => 'Managed here again', 'text' => 'This server replaces the certificate before it expires.', 'tone' => 'success'];
        } elseif ($takeBack) {
            // the certificate is put back further down, where an install is done
        } elseif (strtoupper($method) === 'POST' && $mode === 'redirect' && $this->guard->accepts('redirect:' . $id, $method, $post)) {
            $flash = $this->switchRedirect($record, is_string($post['site'] ?? null) ? $post['site'] : '', ($post['to'] ?? '') === 'on');
        } elseif (strtoupper($method) === 'POST') {
            $spare = Renewal::retired($record) || ($record->installed === null && $record->stage === Snapshot::STAGE_NEW && $record->operation === null);
            if (($post['do'] ?? '') === 'remove' && $spare && $this->guard->accepts('remove:' . $id, $method, $post)) {
                $this->store->update(static fn (StoreData $data) => $data->remove($id));

                return $this->list(['title' => 'Removed from your list', 'text' => Renewal::retired($record) ? 'The certificate that took its place is not affected.' : 'The token itself is untouched: you can add it again at any time.', 'tone' => 'success']);
            }

            return $this->list(['title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.', 'tone' => 'warning']);
        }

        // a set-up that was interrupted or never confirmed is settled first
        $retired = Renewal::retired($record);
        if ($retired) {
            // a newer order holds the website: this entry is shown as it was left, nothing is asked or changed
        } elseif (($record->operation['name'] ?? '') === Enroller::OPERATION) {
            $record = $this->enroller()->settle($id) ?? $record;
        } elseif (($record->operation['name'] ?? '') === Reissuer::OPERATION) {
            $record = $this->reissuer()->settle($id) ?? $record;
        }

        // what the Gateway says now; if it cannot be reached the page shows what was last known
        $snapshot = null;
        $stale    = null;
        try {
            if ($retired) {
                throw new \UnexpectedValueException('retired');
            }
            $snapshot = Snapshot::fromGateway($this->client->details(Token::parse($record->token)));
            $record   = $this->store->update(static function (StoreData $data) use ($id, $snapshot) {
                $current = $data->get($id);
                if ($current !== null) {
                    Redeemer::apply($current, $snapshot);
                    $data->put($current);
                }

                return $current;
            }) ?? $record;
        } catch (GatewayException | InvalidTokenException | \UnexpectedValueException $e) {
            $stale = $retired ? null : ['text' => $e instanceof GatewayException ? $e->getMessage() : 'The current state could not be read.', 'code' => TraceId::current()];
        }

        // proofs of ownership: placed while the order waits, taken away once it no longer does
        $proving = ['names' => [], 'asked' => false, 'note' => ''];
        $busy    = in_array($record->operation['name'] ?? '', [Enroller::OPERATION, Reissuer::OPERATION], true);
        if ($snapshot !== null && !$busy) {
            if ($snapshot->stage === Snapshot::STAGE_PENDING) {
                $proving = $this->prover()->prove($id, $snapshot, $ask);
            } elseif ($record->proofs !== null && in_array($snapshot->stage, [Snapshot::STAGE_ISSUED, Snapshot::STAGE_ENDED], true)) {
                $this->prover()->cleanup($id);
            }
        }
        if ($ask && $flash === null && $snapshot?->stage === Snapshot::STAGE_PENDING) {
            $flash = $proving['asked']
                ? ['title' => 'We asked the certificate authority to check again', 'text' => 'This usually takes a few minutes. Reload this page to see the result.', 'tone' => 'success']
                : ['title' => 'Nothing new to check yet', 'text' => $proving['note'] !== '' ? $proving['note'] : 'There is no proof waiting for a check.', 'tone' => 'info'];
        }

        // an issued certificate is installed as soon as the page sees it; after a failure only when asked again
        $record = $this->store->read()->get($id) ?? $record;
        $back = $takeBack && $record->away !== null && $record->stage === Snapshot::STAGE_ISSUED && !Renewal::retired($record) && !Installer::running($record);
        if ($snapshot !== null && !$busy && ($back || (Installer::due($record) && ($install || $record->lastError === '')))) {
            try {
                $done   = $this->installer()->install($id, $back);
                $record = $done['record'];
                $flash  = $done['sites'] === []
                    ? ($record->away !== null
                        ? ['title' => 'Another certificate is in use on this website', 'text' => 'It was put there after this one, so this one was not put back. You can put it back below.', 'tone' => 'info']
                        : ['title' => 'Another certificate protects this website', 'text' => 'A newer order of this account is installed there, so this one was not put back.', 'tone' => 'info'])
                    : ($record->lastError === ''
                    ? ['title' => 'Certificate installed', 'text' => 'Your website now uses it: ' . implode(', ', array_keys($done['sites'])) . '.', 'tone' => 'success']
                    : ['title' => 'Certificate installed, with a problem', 'text' => $record->lastError, 'tone' => 'warning']);
            } catch (InstallException $e) {
                $record = $this->store->read()->get($id) ?? $record;
                $flash  = $e->reference === CertBundle::OTHER_KEY
                    ? ($install ? ['title' => 'The private key is still not on this server', 'text' => 'Nothing was changed on your website.', 'tone' => 'warning'] : $flash)
                    : ['title' => 'The certificate could not be installed', 'text' => $e->getMessage(), 'tone' => 'danger', 'code' => $e->reference];
            }
        }

        $proofs = array_column($proving['names'], null, 'name');
        $names  = [];
        foreach ($record->names as $name) {
            $domain  = $snapshot?->domain($name);
            $names[] = ($proofs[$name] ?? []) + ['name' => $name, 'proven' => $domain?->isValidated(), 'method' => $domain?->method ?? '', 'state' => '', 'note' => ''];
        }

        $all     = $this->store->read();
        $renewal = $this->renewalOf($record, $all);
        $renews  = $record->renews !== '' ? $all->get($record->renews) : null;

        return $this->view->render('cpanel/view', [
            'renewal'   => $renewal,
            'retiredBy' => $retired ? ($all->get($record->replacedBy)?->id ?? '') : null,
            'renews'    => $renews !== null && !Renewal::retired($renews) ? ['id' => $renews->id, 'name' => (string)($renews->names[0] ?? '')] : null,
            'orderEnds' => View::date($record->orderEndsAt),
            'orderTerm' => View::term($record->termMonths),
            'id'        => $record->id,
            'title'     => $record->names[0] ?? 'New certificate',
            'status'    => Status::of($record, ($renewal['successor'] ?? '') !== ''),
            'stage'     => $record->stage,
            'names'     => $names,
            'installed' => $record->installed,
            'orderRef'  => $record->orderRef,
            'added'     => View::date($record->createdAt),
            'checked'   => $record->checkedAt,
            'stale'     => $stale,
            'removable' => $retired || ($record->installed === null && $record->stage === Snapshot::STAGE_NEW),
            'flash'     => $flash,
            'busy'      => $busy ? (string)($record->operation['name'] ?? '') : false,
            'checkable' => $snapshot !== null && $snapshot->stage === Snapshot::STAGE_PENDING && !$busy,
            'installable' => $record->stage === Snapshot::STAGE_ISSUED && ($record->installed === null || Installer::replacementWaits($record)) && !$busy,
            'installing'  => Installer::running($record),
            'reissuable'  => Reissuer::possible($record) && $snapshot !== null && $record->foreign === null && $record->manage !== 'elsewhere',
            'lastOne'     => Renewal::lastCertificate($record),
            'downloadable' => $this->offersDownloads && !$retired && ($record->stage === Snapshot::STAGE_ISSUED || ($record->installed !== null && (string)($record->installed['fingerprint'] ?? '') !== '')),
            'foreign'     => $record->foreign !== null && $record->stage === Snapshot::STAGE_ISSUED,
            'away'        => !$retired && $record->stage === Snapshot::STAGE_ISSUED ? ($record->away ?? []) : [],
            'hints'       => $this->hints($record),
            'elsewhere'   => $record->manage === 'elsewhere',
            'takeover'    => Reissuer::possible($record) && $snapshot !== null,
            'redirects'   => $retired ? null : $this->redirectStates($record),
            'renewsFrom'  => Reissuer::dueFrom($record) > 0 && !$retired && !Renewal::lastCertificate($record) && $record->stage === Snapshot::STAGE_ISSUED && $record->foreign === null && $record->manage !== 'elsewhere' ? View::date(max(Reissuer::dueFrom($record), time())) : '',
        ]);
    }

    /**
     * The websites this certificate is installed on, with the panel's HTTP-to-HTTPS redirect switch. Null when the
     * panel has no such switch, the server cannot redirect, or the certificate is not installed anywhere.
     *
     * @return array<string,bool>|null
     */
    private function redirectStates(Record $record): ?array
    {
        $sites = array_values(array_unique(array_map('strtolower', array_map('strval', (array)($record->installed['sites'] ?? [])))));
        if ($sites === [] || !$this->panel instanceof HasRedirects) {
            return null;
        }
        $redirects = $this->panel->redirects();

        return $redirects->available() ? $redirects->states($sites) : null;
    }

    /** @return array<string,string> the message for the page */
    private function switchRedirect(Record $record, string $site, bool $on): array
    {
        $states = $this->redirectStates($record);
        $site   = strtolower(trim($site));
        if ($states === null || !array_key_exists($site, $states) || !$this->panel instanceof HasRedirects) {
            return ['title' => 'Nothing was changed', 'text' => 'That website does not use this certificate.', 'tone' => 'warning'];
        }
        try {
            $this->panel->redirects()->set($site, $on);
        } catch (PanelException $e) {
            return ['title' => 'The redirect could not be changed', 'text' => PanelName::get() . ' refused: ' . $e->getMessage(), 'tone' => 'danger', 'code' => TraceId::current()];
        }

        return $on
            ? ['title' => 'Visitors are sent to HTTPS', 'text' => 'Visitors who open http://' . $site . ' are sent to https://. ' . PanelName::get() . ' applies the change within about a minute.', 'tone' => 'success']
            : ['title' => 'The redirect is off', 'text' => 'http://' . $site . ' opens without HTTPS again. ' . PanelName::get() . ' applies the change within about a minute.', 'tone' => 'success'];
    }
}
