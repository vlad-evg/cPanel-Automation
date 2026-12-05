<?php
/**
 * Add certificate, step 1: paste the token.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $pasted
 * @var array{title:string,text:string,code:string}|null $error
 * @var array{id:string,status:\SslPlugin\View\Status,names:string[]}|null $accepted
 * @var array{id:string,name:string}|null $existing
 */
$view = static fn (string $id): string => $self . '?page=view&id=' . rawurlencode($id);
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Certificates</a>
<div class="sp-head">
    <div>
        <p class="sp-step">Add certificate &middot; Step 1 of 2</p>
        <h1 class="sp-title">Paste your token</h1>
        <p class="sp-lead">The token tells us which certificate you bought and what it can cover.</p>
    </div>
</div>

<?php if ($accepted !== null): ?>
<div class="sp-card sp-card--narrow">
    <div class="sp-card__head">
        <h2 class="sp-subtitle">Token accepted</h2>
        <span class="sp-badge sp-badge--success">Valid</span>
    </div>
    <div class="sp-card__body">
<?php if ($accepted['names'] !== []): ?>
        <p>This certificate already covers <strong><?= $e($accepted['names'][0]) ?></strong><?= count($accepted['names']) > 1 ? ' and ' . (count($accepted['names']) - 1) . ' more' : '' ?>. It is now on your list.</p>
<?php else: ?>
        <p>The certificate is now on your list. Next you choose the website it should protect.</p>
<?php endif; ?>
        <div class="sp-form__actions">
            <a class="sp-btn sp-btn--primary" href="<?= $e($accepted['names'] === [] ? $self . '?page=configure&id=' . rawurlencode($accepted['id']) : $view($accepted['id'])) ?>">Continue</a>
        </div>
    </div>
</div>
<?php else: ?>

<?php if ($existing !== null): ?>
<?= $this->part('notice', [
    'tone'   => 'info',
    'title'  => 'This token is already used on this account',
    'text'   => ($existing['name'] !== '' ? 'It already protects ' . $existing['name'] . '. ' : '') . 'Each token can be used for one certificate.',
    'action' => '<a class="sp-btn" href="' . $e($view($existing['id'])) . '">Open ' . $e($existing['name'] !== '' ? $existing['name'] : 'the certificate') . '</a>',
]) ?>
<?php endif; ?>

<?php if ($error !== null): ?>
<?= $this->part('notice', ['tone' => 'danger'] + $error) ?>
<?php endif; ?>

<div class="sp-card sp-card--narrow">
    <div class="sp-card__body">
    <form method="post" action="<?= $e($self . '?page=add') ?>" autocomplete="off">
        <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('add')) ?>">
        <label class="sp-label" for="sp-token">Token</label>
        <textarea class="sp-input sp-input--code<?= $error !== null ? ' sp-input--bad' : '' ?>" id="sp-token" name="token" rows="3" spellcheck="false"
                  autocapitalize="off" autocorrect="off" required aria-describedby="sp-token-help"><?= $e($pasted) ?></textarea>
        <p class="sp-help" id="sp-token-help">You received this code from your hosting provider after purchase.</p>
        <div class="sp-form__actions">
            <button class="sp-btn sp-btn--primary" type="submit">Check token</button>
            <a class="sp-btn" href="<?= $e($self) ?>">Cancel</a>
        </div>
    </form>
    </div>
</div>
<?php endif; ?>
