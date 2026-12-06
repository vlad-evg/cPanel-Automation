<?php
/**
 * The order was renewed at the hosting provider: paste the new token for a website that already has a certificate.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id      the certificate being renewed
 * @var string $title   its main name
 * @var string $ends    date its order ends, '' when not known
 * @var bool $ended     that date has passed
 * @var string $renewalUrl  where the hosting provider sells the renewal, '' when not set
 * @var string $pasted
 * @var array{title:string,text:string,code:string}|null $error
 */
$back = $self . '?page=view&id=' . rawurlencode($id);
?>
<a class="sp-back" href="<?= $e($back) ?>">&larr; Back</a>
<div class="sp-head">
    <div>
        <p class="sp-step">Renew certificate &middot; Step 1 of 2</p>
        <h1 class="sp-title">Paste your new token</h1>
        <p class="sp-lead"><?= $e($title) ?><?= $ends !== '' ? ' &middot; ' . ($ended ? 'order ended ' : 'order ends ') . $e($ends) : '' ?></p>
    </div>
</div>

<?php if ($error !== null): ?>
<?= $this->part('notice', ['tone' => 'danger'] + $error) ?>
<?php endif; ?>

<div class="sp-card sp-card--narrow">
    <div class="sp-card__head"><h2 class="sp-subtitle">How renewing works</h2></div>
    <div class="sp-card__body sp-stack">
        <ul class="sp-bullets">
            <li>You renew the order with your hosting provider and receive a <strong>new token</strong>.</li>
            <li>You paste it here. The form on the next step is filled in the way this certificate is set up now.</li>
            <li>Your website keeps its current certificate until the new one is issued and installed.</li>
        </ul>
<?php if ($renewalUrl !== ''): ?>
        <div class="sp-row">
            <a class="sp-btn" href="<?= $e($renewalUrl) ?>" target="_blank" rel="noopener noreferrer">Renew with your hosting provider</a>
            <span class="sp-small sp-muted">Opens in a new tab.</span>
        </div>
<?php endif; ?>
    </div>
</div>

<div class="sp-card sp-card--narrow" style="margin-top:16px">
    <div class="sp-card__body">
    <form method="post" action="<?= $e($self . '?page=renew&id=' . rawurlencode($id)) ?>" autocomplete="off">
        <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('renew:' . $id)) ?>">
        <label class="sp-label" for="sp-token">New token</label>
        <textarea class="sp-input sp-input--code<?= $error !== null ? ' sp-input--bad' : '' ?>" id="sp-token" name="token" rows="3" spellcheck="false"
                  autocapitalize="off" autocorrect="off" required aria-describedby="sp-token-help"><?= $e($pasted) ?></textarea>
        <p class="sp-help" id="sp-token-help">The code you received from your hosting provider for the renewed order. The token this certificate uses now cannot be used again.</p>
        <div class="sp-form__actions">
            <button class="sp-btn sp-btn--primary" type="submit">Check token</button>
            <a class="sp-btn" href="<?= $e($back) ?>">Cancel</a>
        </div>
    </form>
    </div>
</div>
