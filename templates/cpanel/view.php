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
 * @var array<int,array{name:string,proven:?bool,method:string}> $names
 * @var array<string,mixed>|null $installed
 * @var string $orderRef
 * @var string $added
 * @var int $checked
 * @var array{text:string,code:string}|null $stale
 * @var bool $removable
 * @var array<string,string>|null $flash
 * @var bool $busy  a set-up is still running or unconfirmed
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
</div>

<?php if (($flash ?? null) !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if ($busy ?? false): ?>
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
<?php elseif ($name['proven'] === false && $stage !== 'issued'): ?>
                    <span class="sp-badge sp-badge--info">Waiting for proof</span>
<?php endif; ?>
                </li>
<?php endforeach; ?>
            </ul>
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
<?php endif; ?>
                <dt>Added</dt>
                <dd><?= $e($added) ?></dd>
<?php if ($checked > 0): ?>
                <dt>Last checked</dt>
                <dd><?= $e(gmdate('j M Y, H:i', $checked)) ?> UTC</dd>
<?php endif; ?>
<?php if ($orderRef !== ''): ?>
                <dt>Order reference</dt>
                <dd><?= $e($orderRef) ?></dd>
<?php endif; ?>
            </dl>
        </div>
    </div>
</div>

<?php if ($removable && !($busy ?? false) && $stage === 'new'): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle">Remove from this list</h2></div>
    <div class="sp-card__body">
        <p class="sp-small sp-muted">Nothing is installed yet, so removing only takes the certificate off this list. The token stays valid and can be added again.</p>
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
