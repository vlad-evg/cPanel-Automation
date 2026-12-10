<?php
/**
 * One certificate.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id
 * @var string $title
 * @var \SslPlugin\View\Status $status
 * @var string $stage
 * @var array<int,array<string,mixed>> $names  name, proven, method, state (placed|manual|email|waiting|''), note, and file{name,content,url} or dns{host,type,value} or email
 * @var bool $checkable  the order waits for validation, so "Check again" makes sense
 * @var bool $installable  issued and not installed yet: show "Install now"
 * @var bool $installing  an install is running right now
 * @var array<string,mixed>|null $installed
 * @var bool $reissuable  an installed, current certificate: offer "Replace now"
 * @var bool $foreign  the order's newest certificate belongs to a private key that is not on this server
 * @var bool $elsewhere  the customer left replacing to another system
 * @var bool $takeover  a new certificate can be requested from here
 * @var string $renewsFrom  date from which it is replaced automatically, '' when not applicable
 * @var string $orderRef
 * @var string $added
 * @var int $checked
 * @var array{text:string,code:string}|null $stale
 * @var bool $removable
 * @var array<string,string>|null $flash
 * @var string|false $busy  the request still running or unconfirmed (enroll, reissue), false when none
 * @var array{level:string,ends:string,days:int,expires:string,url:string,successor:string}|null $renewal  the order ends soon (or has): what to tell
 * @var string|null $retiredBy  not null when a renewed order took over: its record ID ('' when that was removed)
 * @var array{id:string,name:string}|null $renews  the certificate this order renews, while that is still in place
 * @var string $orderEnds  date the order ends, '' when not known
 * @var string $orderTerm  the period the order was bought for ("2 years"), '' when not known
 * @var bool $lastOne  the installed certificate runs to the end of the order
 * @var bool $downloadable  installed here: its files can be downloaded
 * @var array<string,bool>|null $redirects  the websites it is installed on, with the panel's HTTPS redirect on/off; null: not offered
 */
use SslPlugin\View\View;

$tones = ['success' => 'success', 'warning' => 'warning', 'danger' => 'danger', 'info' => 'info'];
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Certificates</a>
<div class="sp-head">
    <div>
        <div class="sp-row">
            <h1 class="sp-title"><?= $e($title) ?></h1>
            <?= $this->part('badge', ['status' => $status]) ?>
        </div>
        <p class="sp-lead"><?= $e($status->text) ?></p>
    </div>
    <a class="sp-btn" href="<?= $e($self . '?page=activity&id=' . rawurlencode($id)) ?>">Activity</a>
</div>

<?php if (($flash ?? null) !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if (($retiredBy ?? null) !== null): ?>
<?= $this->part('notice', [
    'tone'   => 'info',
    'title'  => 'A newer order has taken over',
    'text'   => 'Your website now uses the certificate of a newer order. This entry does nothing any more and can be removed.',
    'action' => $retiredBy !== '' ? '<a class="sp-btn" href="' . $e($self . '?page=view&id=' . rawurlencode($retiredBy)) . '">Open the current certificate</a>' : '',
]) ?>
<?php elseif (($renewal ?? null) !== null && $renewal['successor'] !== ''): ?>
<?= $this->part('notice', [
    'tone'   => 'info',
    'title'  => 'The renewal is on its way',
    'text'   => 'A new order for this website was added. This certificate stays in place until the new one is installed.',
    'action' => '<a class="sp-btn" href="' . $e($self . '?page=view&id=' . rawurlencode($renewal['successor'])) . '">Open the new order</a>',
]) ?>
<?php elseif (($renewal ?? null) !== null): ?>
<?php
$renewTone  = ['notice' => 'info', 'warning' => 'warning', 'urgent' => 'danger', 'ended' => 'danger'][$renewal['level']] ?? 'info';
$renewTitle = $renewal['level'] === 'ended'
    ? 'This order ended on ' . $renewal['ends']
    : 'This order ends on ' . $renewal['ends'] . ($renewal['days'] === 0 ? ' (today)' : ' (in ' . (int)$renewal['days'] . ($renewal['days'] === 1 ? ' day)' : ' days)'));
$renewText  = ($renewal['level'] === 'ended'
        ? 'The certificate can no longer be replaced' . ($renewal['expires'] !== '' ? ' and expires on ' . $renewal['expires'] : '') . '. After that visitors see a security warning.'
        : 'Until then we replace the certificate for you. After that day it can no longer be replaced, and visitors see a security warning once it expires' . ($renewal['expires'] !== '' ? ' (' . $renewal['expires'] . ')' : '') . '.')
    . ' Renew the order with your hosting provider' . ($renewal['url'] === '' ? '' : ' using the button below') . ', then add the new token here. We set the new certificate up with the same settings; the current one stays in place meanwhile.';
$renewBtns  = ($renewal['url'] !== '' ? '<a class="sp-btn sp-btn--primary" href="' . $e($renewal['url']) . '" target="_blank" rel="noopener noreferrer">Renew</a> ' : '')
    . '<a class="sp-btn' . ($renewal['url'] === '' ? ' sp-btn--primary' : '') . '" href="' . $e($self . '?page=renew&id=' . rawurlencode($id)) . '">I have a new token</a>';
?>
<?= $this->part('notice', ['tone' => $renewTone, 'title' => $renewTitle, 'text' => $renewText, 'action' => $renewBtns]) ?>
<?php endif; ?>
<?php if (($renews ?? null) !== null): ?>
<?= $this->part('notice', [
    'tone'  => 'info',
    'title' => 'This order renews ' . ($renews['name'] !== '' ? $renews['name'] : 'a certificate on your list'),
    'text'  => 'The current certificate stays on your website until this one is issued and installed.',
]) ?>
<?php endif; ?>

<?php if (($busy ?? false) === 'reissue'): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'The replacement is still being confirmed', 'text' => 'We are waiting to hear whether the request for a new certificate arrived. Your website keeps using the current certificate. Reload this page in a few minutes; please do not request another one meanwhile.']) ?>
<?php elseif ($busy ?? false): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'Set-up is still being confirmed', 'text' => 'We are waiting to hear whether the order was placed. Reload this page in a few minutes; please do not start again meanwhile.']) ?>
<?php elseif ($stage === 'new'): ?>
<div class="sp-card">
    <div class="sp-card__body sp-row sp-row--between">
        <div>
            <p><strong>Next: choose the website this certificate protects.</strong></p>
            <p class="sp-small sp-muted">It takes about a minute. We create the key, place the order and prove ownership for you.</p>
        </div>
        <a class="sp-btn sp-btn--primary" href="<?= $e($self . '?page=configure&id=' . rawurlencode($id)) ?>">Choose what to protect</a>
    </div>
</div>
<?php elseif ($installing ?? false): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'The certificate is being installed', 'text' => 'Reload this page in a minute.']) ?>
<?php elseif ($installable ?? false): ?>
<div class="sp-card">
    <div class="sp-card__body sp-row sp-row--between">
        <div>
            <p><strong>The certificate is issued and ready.</strong></p>
            <p class="sp-small sp-muted">Installing puts it on your website. If anything goes wrong, the certificate that is there now is put back.</p>
        </div>
        <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('install:' . $id)) ?>">
            <input type="hidden" name="do" value="install">
            <button class="sp-btn sp-btn--primary" type="submit">Install now</button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($stale !== null): ?>
<?= $this->part('notice', [
    'tone'  => 'warning',
    'title' => 'This page shows what we knew at the last check',
    'text'  => $stale['text'],
    'code'  => $stale['code'],
]) ?>
<?php endif; ?>

<div class="sp-grid sp-grid--2">
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Covered names</h2></div>
        <div class="sp-card__body">
<?php if ($names === []): ?>
            <p class="sp-muted sp-small">No website is chosen yet.</p>
<?php else: ?>
            <ul class="sp-names">
<?php foreach ($names as $name): ?>
                <li>
                    <span class="sp-names__name"><?= $e($name['name']) ?></span>
<?php if ($name['proven'] === true): ?>
                    <span class="sp-badge sp-badge--success">Proven</span>
<?php elseif ($name['state'] === 'placed'): ?>
                    <span class="sp-badge sp-badge--info">Proof in place</span>
<?php elseif ($name['state'] === 'manual'): ?>
                    <span class="sp-badge sp-badge--warning">Needs your action</span>
<?php elseif ($name['state'] === 'email'): ?>
                    <span class="sp-badge sp-badge--warning">Check your e-mail</span>
<?php elseif ($name['proven'] === false && $stage !== 'issued'): ?>
                    <span class="sp-badge sp-badge--info">Waiting for proof</span>
<?php endif; ?>
<?php if ($name['proven'] !== true && $name['state'] === 'placed'): ?>
                    <div class="sp-proof">
                        <p><?= isset($name['dns'])
                            ? 'We added the validation record to the DNS of this domain. The certificate authority reads it within a few minutes.'
                            : 'We placed the validation file on this website. The certificate authority reads it within a few minutes.' ?></p>
<?php if ($name['note'] !== ''): ?>
                        <p class="sp-proof__warn"><?= $e($name['note']) ?></p>
<?php endif; ?>
<?php if (isset($name['file'])): ?>
                        <p class="sp-proof__code"><?= $e($name['file']['url']) ?></p>
<?php endif; ?>
                    </div>
<?php elseif ($name['proven'] !== true && $name['state'] === 'manual'): ?>
                    <div class="sp-proof">
                        <p class="sp-proof__warn"><?= $e($name['note']) ?></p>
<?php if (isset($name['dns'])): ?>
                        <p>Add this record to the DNS of the domain, then press <strong>Check again</strong>:</p>
                        <dl class="sp-facts sp-proof__facts">
                            <dt>Type</dt><dd><?= $e($name['dns']['type']) ?></dd>
                            <dt>Name</dt><dd class="sp-proof__code"><?= $e($name['dns']['host']) ?></dd>
                            <dt>Value</dt><dd class="sp-proof__code"><?= $e($name['dns']['value']) ?></dd>
                        </dl>
<?php elseif (isset($name['file'])): ?>
                        <p>Create this file on the website, then press <strong>Check again</strong>:</p>
                        <dl class="sp-facts sp-proof__facts">
                            <dt>Address</dt><dd class="sp-proof__code"><?= $e($name['file']['url']) ?></dd>
                            <dt>Content</dt><dd class="sp-proof__code"><?= nl2br($e($name['file']['content'])) ?></dd>
                        </dl>
<?php endif; ?>
                    </div>
<?php elseif ($name['proven'] !== true && $name['state'] === 'email'): ?>
                    <div class="sp-proof">
<?php if (($name['note'] ?? '') !== ''): ?>
                        <p class="sp-proof__warn"><?= $e($name['note']) ?></p>
<?php endif; ?>
                        <p>An approval e-mail was sent<?= ($name['email'] ?? '') !== '' ? ' to ' . $e($name['email']) : '' ?>. Open it and follow the link to approve the certificate.</p>
                    </div>
<?php endif; ?>
<?php if (($checkable ?? false) && $name['proven'] !== true): ?>
                    <p class="sp-small"><a href="<?= $e($self . '?page=proof&id=' . rawurlencode($id) . '&name=' . rawurlencode($name['name'])) ?>">Use another way to prove this name</a></p>
<?php endif; ?>
                </li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
<?php if (($checkable ?? false) && $names !== []): ?>
            <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>" class="sp-form__actions">
                <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('check:' . $id)) ?>">
                <input type="hidden" name="do" value="check">
                <button class="sp-btn" type="submit">Check again</button>
                <span class="sp-small sp-muted">Asks the certificate authority to look at the proof now.</span>
            </form>
<?php if (in_array('email', array_column($names, 'state'), true)): ?>
            <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>" class="sp-form__actions">
                <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('resend:' . $id)) ?>">
                <input type="hidden" name="do" value="resend">
                <button class="sp-btn" type="submit">Send the approval e-mail again</button>
            </form>
<?php endif; ?>
<?php endif; ?>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Details</h2></div>
        <div class="sp-card__body">
            <dl class="sp-facts">
<?php if ($installed !== null): ?>
                <dt>Issued</dt>
                <dd><?= $e(View::date($installed['not_before'] ?? null)) ?></dd>
                <dt>Expires</dt>
                <dd><?= $e(View::date($installed['not_after'] ?? null)) ?></dd>
<?php if (($renewsFrom ?? '') !== ''): ?>
                <dt>Replaced automatically</dt>
                <dd>From <?= $e($renewsFrom) ?></dd>
<?php elseif (($lastOne ?? false) && ($retiredBy ?? null) === null): ?>
                <dt>Replaced automatically</dt>
                <dd>No: it is the last one of this order</dd>
<?php endif; ?>
<?php if (is_array($installed['sites'] ?? null) && $installed['sites'] !== []): ?>
                <dt>Installed on</dt>
                <dd><?= $e(implode(', ', array_map('strval', $installed['sites']))) ?></dd>
<?php endif; ?>
<?php endif; ?>
                <dt>Added</dt>
                <dd><?= $e($added) ?></dd>
<?php if ($checked > 0): ?>
                <dt>Last checked</dt>
                <dd><?= $e(gmdate('j M Y, H:i', $checked)) ?> UTC</dd>
<?php endif; ?>
<?php if (($orderTerm ?? '') !== ''): ?>
                <dt>Order period</dt>
                <dd><?= $e($orderTerm) ?></dd>
<?php endif; ?>
<?php if (($orderEnds ?? '') !== ''): ?>
                <dt>Order ends</dt>
                <dd><?= $e($orderEnds) ?></dd>
<?php endif; ?>
<?php if ($orderRef !== ''): ?>
                <dt>Order reference</dt>
                <dd><?= $e($orderRef) ?></dd>
<?php endif; ?>
            </dl>
        </div>
    </div>
</div>

<?php
$here   = $self . '?page=view&id=' . rawurlencode($id);
$button = function (string $do, string $label, string $class = '') use ($e, $guard, $id, $here): string {
    return '<form method="post" action="' . $e($here) . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token($do . ':' . $id)) . '">'
        . '<input type="hidden" name="do" value="' . $e($do) . '">'
        . '<button class="sp-btn' . ($class !== '' ? ' ' . $e($class) : '') . '" type="submit">' . $e($label) . '</button></form>';
};
$redirectForm = function (string $site, bool $on) use ($e, $guard, $id, $here): string {
    return '<form method="post" action="' . $e($here) . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('redirect:' . $id)) . '">'
        . '<input type="hidden" name="do" value="redirect"><input type="hidden" name="site" value="' . $e($site) . '">'
        . '<input type="hidden" name="to" value="' . ($on ? 'on' : 'off') . '">'
        . '<button class="sp-btn' . ($on ? ' sp-btn--primary' : '') . '" type="submit">' . $e($on ? 'Redirect visitors to HTTPS' : 'Switch the redirect off') . '</button></form>';
};
?>
<?php if (($redirects ?? null) !== null && $redirects !== []): ?>
<div class="sp-card" id="sp-https" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">HTTPS for visitors</h2></div>
    <div class="sp-card__body sp-stack">
        <p>The certificate makes HTTPS possible; the redirect makes visitors use it. It is <?= $e(\SslPlugin\Panel\PanelName::get()) ?>&rsquo;s own setting of the website and can also be changed on its Domains page.</p>
<?php foreach ($redirects as $site => $on): ?>
        <div class="sp-row sp-row--between">
            <div>
                <strong><?= $e((string)$site) ?></strong>
                <div class="sp-small sp-muted">Redirect from HTTP to HTTPS: <strong><?= $on ? 'on' : 'off' ?></strong></div>
            </div>
            <?= $redirectForm((string)$site, !$on) ?>
        </div>
<?php endforeach; ?>
        <p class="sp-small sp-muted">A visitor who opens the http:// address is sent to https://. Validation files stay reachable over http://, so future certificates can still be proven. Switch it on when every page of the website works over HTTPS.</p>
    </div>
</div>
<?php endif; ?>
<?php if (($away ?? []) !== []): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">Another certificate is in use</h2></div>
    <div class="sp-card__body sp-stack">
        <ul class="sp-bullets">
<?php foreach ($away as $site => $other): ?>
            <li><strong><?= $e((string)$site) ?></strong> uses another certificate now<?= (string)($other['issuer'] ?? '') !== '' ? ', issued by ' . $e((string)$other['issuer']) : '' ?><?= (int)($other['not_after'] ?? 0) > 0 ? ', valid until ' . $e(View::date((int)$other['not_after'])) : '' ?>.</li>
<?php endforeach; ?>
        </ul>
        <p class="sp-small sp-muted">It was put there in <?= $e(\SslPlugin\Panel\PanelName::get()) ?> after this one, so this certificate is not put back by itself. It stays on this list and is kept up to date.</p>
        <div class="sp-row">
            <?= $button('takeback', 'Put this certificate back', 'sp-btn--primary') ?>
        </div>
    </div>
</div>
<?php endif; ?>
<?php foreach (($hints ?? []) as $hint): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => (string)($hint['title'] ?? ''), 'text' => (string)($hint['text'] ?? '')]) ?>
<?php endforeach; ?>
<?php if (($foreign ?? false) && !($elsewhere ?? false)): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">This certificate was replaced somewhere else</h2></div>
    <div class="sp-card__body sp-stack">
        <p>A newer certificate exists for this order, made with a private key this server does not have, for example in your provider&rsquo;s client area or on another server. Nothing was changed on your website<?= $installed !== null ? ': it keeps the certificate it has' : '' ?>.</p>
        <ul class="sp-bullets">
            <li><strong>Take over here</strong> requests a new certificate with a key of this server. The one made elsewhere may stop working some time later.</li>
            <li><strong>I uploaded the key</strong>: add the private key in <?= \SslPlugin\View\View::e(\SslPlugin\Panel\PanelName::get()) ?> <?= \SslPlugin\View\View::e(\SslPlugin\Panel\PanelName::keyPlace()) ?>, then let us look again.</li>
            <li><strong>Leave it to the other system</strong>: this server stops replacing the certificate and only installs a new version once its key is here.</li>
        </ul>
        <div class="sp-row">
<?php if ($takeover ?? false): ?>
            <a class="sp-btn sp-btn--primary" href="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>">Take over here&hellip;</a>
<?php endif; ?>
            <?= $button('install', 'I uploaded the key, look again') ?>
            <?= $button('elsewhere', 'Leave it to the other system') ?>
        </div>
    </div>
</div>
<?php elseif ($elsewhere ?? false): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">Replaced by another system</h2></div>
    <div class="sp-card__body sp-stack">
        <p class="sp-small sp-muted">This server does not replace this certificate. We look once a day for a new version and install it when its private key is in <?= \SslPlugin\View\View::e(\SslPlugin\Panel\PanelName::get()) ?> (<?= \SslPlugin\View\View::e(\SslPlugin\Panel\PanelName::keyPlace()) ?>).</p>
        <div class="sp-row">
<?php if ($foreign ?? false): ?>
            <?= $button('install', 'I uploaded the key, look again') ?>
<?php endif; ?>
<?php if ($takeover ?? false): ?>
            <a class="sp-btn" href="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>">Manage it here instead&hellip;</a>
<?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($downloadable ?? false): ?>
<?php
$get  = $self . '?page=download&id=' . rawurlencode($id);
$file = function (string $format, string $label) use ($e, $guard, $id, $get): string {
    return '<form method="post" action="' . $e($get) . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('download:' . $id)) . '">'
        . '<input type="hidden" name="format" value="' . $e($format) . '">'
        . '<button class="sp-btn" type="submit">' . $e($label) . '</button></form>';
};
?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">Download</h2></div>
    <div class="sp-card__body sp-stack">
        <p class="sp-small sp-muted">For using this certificate somewhere else as well, for example on another server or a load balancer. Your website here needs none of these files.</p>
        <div class="sp-row">
            <?= $file('certificate', 'Certificate (.crt)') ?>
            <?= $file('chain', 'Intermediate certificates') ?>
            <?= $file('fullchain', 'Certificate with intermediates') ?>
        </div>
        <details class="sp-confirm">
            <summary class="sp-btn">With the private key&hellip;</summary>
            <div class="sp-stack" style="margin-top:12px">
                <p class="sp-small sp-muted">Whoever has the private key can pretend to be your website. Download it only when another system needs it, and keep the file safe.</p>
                <div class="sp-row">
                    <?= $file('key', 'Private key (.key)') ?>
                </div>
                <form method="post" action="<?= $e($get) ?>" class="sp-row" autocomplete="off">
                    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('download:' . $id)) ?>">
                    <input type="hidden" name="format" value="pfx">
                    <label class="sp-small" for="sp-pfx">PFX file (certificate, intermediates and key in one, for Windows), protected with a password you choose:</label>
                    <input class="sp-input sp-input--medium" id="sp-pfx" name="password" type="password" minlength="8" maxlength="128" required autocomplete="new-password" placeholder="At least 8 characters">
                    <button class="sp-btn" type="submit">PFX file (.pfx)</button>
                </form>
            </div>
        </details>
    </div>
</div>
<?php endif; ?>

<?php if ($reissuable ?? false): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">Replace now</h2></div>
    <div class="sp-card__body sp-row sp-row--between">
        <p class="sp-small sp-muted"><?= ($lastOne ?? false) ? 'Use this only when you need a new certificate right away. It will not last longer than the current one: the order has to be renewed for that.' : 'This certificate is replaced automatically before it expires. Use this only when you need a new one right away.' ?></p>
        <a class="sp-btn" href="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>">Replace certificate&hellip;</a>
    </div>
</div>
<?php endif; ?>

<?php if ($removable && !($busy ?? false)): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">Remove from this list</h2></div>
    <div class="sp-card__body">
        <p class="sp-small sp-muted"><?= ($retiredBy ?? null) !== null ? 'A newer order protects the website now, so removing only takes this entry off the list. Nothing changes on your website.' : 'Nothing is installed yet, so removing only takes the certificate off this list. The token stays valid and can be added again.' ?></p>
        <details class="sp-confirm sp-form__actions">
            <summary class="sp-btn sp-btn--danger">Remove</summary>
            <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>" class="sp-row">
                <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('remove:' . $id)) ?>">
                <input type="hidden" name="do" value="remove">
                <span class="sp-small">Remove <?= $e($title) ?> from your list?</span>
                <button class="sp-btn sp-btn--danger" type="submit">Yes, remove</button>
                <a class="sp-btn" href="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>">Keep it</a>
            </form>
        </details>
    </div>
</div>
<?php endif; ?>
