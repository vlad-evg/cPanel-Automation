<?php
/**
 * Replace a certificate now: says what will happen and asks for a clear yes.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id
 * @var string $title
 * @var string[] $names
 * @var array<string,mixed>|null $installed
 * @var string $renewsFrom  date the plugin would replace it on its own, '' when unknown
 * @var bool $takeover  the order's certificate was replaced somewhere else and this server takes it back
 * @var array{title:string,text:string,code:string}|null $error
 * @var bool $offerNames  the extra names can be changed (the order's limits are known)
 * @var string $main  the main name, never changed by a replacement
 * @var array<string,int>|null $san  extra names the order includes {single, wildcard}
 * @var string[] $current  extra names on the certificate now
 * @var string[] $more  extra names ticked on the form
 * @var string[] $choices  names that can be ticked
 * @var array<string,string> $errors
 * @var array<int,array{name:string,text:string}> $warnings  found before sending: the customer confirms or changes the form
 * @var array<int,array{name:string,text:string}> $notes
 */
use SslPlugin\View\View;

$back = $self . '?page=view&id=' . rawurlencode($id);
?>
<a class="sp-back" href="<?= $e($back) ?>">&larr; Back</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title"><?= ($takeover ?? false) ? 'Take over this certificate' : 'Replace this certificate now' ?></h1>
        <p class="sp-lead"><?= $e($title) ?></p>
    </div>
</div>

<?php if ($error !== null): ?>
<?= $this->part('notice', ['tone' => 'danger'] + $error) ?>
<?php endif; ?>
<?php
$offerNames = $offerNames ?? false;
$more       = $more ?? [];
$current    = $current ?? [];
$errors     = $errors ?? [];
$warnings   = $warnings ?? [];
$single     = (int)(($san ?? [])['single'] ?? 0);
?>
<?php if ($warnings !== []): ?>
<div class="sp-notice sp-notice--warning" role="alert">
    <div>
        <p class="sp-notice__title">Nothing was sent yet: please check first</p>
        <p class="sp-notice__text">We looked at the new names the way the certificate authority will. The new certificate would probably get stuck:</p>
        <ul class="sp-bullets">
<?php foreach ($warnings as $w): ?>
            <li><?= $e($w['text']) ?></li>
<?php endforeach; ?>
<?php foreach (($notes ?? []) as $n): ?>
            <li class="sp-muted"><?= $e($n['text']) ?></li>
<?php endforeach; ?>
        </ul>
        <p class="sp-notice__text">Fix it and send the form again, untick the name, or tick &ldquo;Request it anyway&rdquo; below.</p>
    </div>
</div>
<?php endif; ?>

<form method="post" action="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('reissue:' . $id)) ?>">

<?php if ($takeover ?? false): ?>
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">This server takes the certificate back</h2></div>
        <div class="sp-card__body sp-stack">
            <p>A new certificate is requested with a private key of this server, and from then on this server replaces it before it expires. Do this only if the other system should stop: the certificate it holds may be cancelled once the new one is issued.</p>
            <dl class="sp-facts">
                <dt>Covers</dt>
                <dd><?= $e(implode(', ', $names)) ?></dd>
            </dl>
        </div>
    </div>
<?php else: ?>
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">You usually do not need this</h2></div>
        <div class="sp-card__body sp-stack">
            <p>This certificate is replaced automatically before it expires<?= $renewsFrom !== '' ? ', from <strong>' . $e($renewsFrom) . '</strong>' : '' ?>. Replace it by hand only when you need a new one right away, for example because its private key may have been seen by someone else.</p>
            <dl class="sp-facts">
                <dt>Covers</dt>
                <dd><?= $e(implode(', ', $names)) ?></dd>
                <dt>Current certificate expires</dt>
                <dd><?= $e(View::date($installed['not_after'] ?? null)) ?></dd>
            </dl>
        </div>
    </div>
<?php endif; ?>

<?php if ($offerNames): ?>
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Names on the new certificate</h2></div>
        <div class="sp-card__body sp-stack">
            <input type="hidden" name="names_shown" value="1">
            <p><strong><?= $e($main) ?></strong> stays the main name. <?= $single > 0 ? 'Your order includes ' . $single . ' extra name' . ($single === 1 ? '' : 's') . ': add or remove them here.' : 'Your order includes no extra names: untick the ones you no longer need.' ?></p>
<?php if (isset($errors['more'])): ?>
            <p class="sp-error" role="alert"><?= $e($errors['more']) ?></p>
<?php endif; ?>
<?php if ($choices === []): ?>
            <p class="sp-muted">This account has no other domains to add.</p>
<?php else: ?>
            <ul class="sp-choices sp-choices--scroll">
<?php foreach ($choices as $name): ?>
                <li>
                    <label class="sp-choice">
                        <input type="checkbox" name="more[]" value="<?= $e($name) ?>"<?= in_array($name, $more, true) ? ' checked' : '' ?>>
                        <span class="sp-choice__main"><?= $e($name) ?></span>
<?php if (in_array($name, $current, true)): ?>
                        <span class="sp-muted sp-small">on the certificate now</span>
<?php endif; ?>
                    </label>
                </li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
            <p class="sp-help">A name you add is proven before the new certificate is issued. A website whose name you remove gets a free certificate from cPanel (AutoSSL) once the new one is installed, where your account has it; otherwise it keeps the current certificate until that one ends.</p>
        </div>
    </div>
<?php endif; ?>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">What happens</h2></div>
        <div class="sp-card__body sp-stack">
            <ul class="sp-bullets">
                <li>A new private key is created and a new certificate is requested for <?= $offerNames ? 'the names above' : 'the same names' ?>.</li>
                <li>The certificate authority checks again that the domain is yours. We place the proof for you where we can; this usually takes a few minutes.</li>
                <li>Your website keeps using the current certificate until the new one is ready, then it is swapped in automatically.</li>
                <li>The certificate authority may cancel the current certificate some time after the new one is issued. If you also use it somewhere else, such as on another server, install the new one there too.</li>
            </ul>
<?php if ($warnings !== []): ?>
            <label class="sp-check">
                <input type="checkbox" name="anyway" value="1">
                <span>Request it anyway: I know about the points above</span>
            </label>
<?php endif; ?>
            <label class="sp-check">
                <input type="checkbox" name="confirm" value="1" required>
                <span>I understand, and I want a new certificate now</span>
            </label>
        </div>
    </div>

    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit"><?= ($takeover ?? false) ? 'Take over here' : 'Replace certificate' ?></button>
        <a class="sp-btn" href="<?= $e($back) ?>"><?= ($takeover ?? false) ? 'Not now' : 'Keep the current one' ?></a>
    </div>
</form>
