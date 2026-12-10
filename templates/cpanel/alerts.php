<?php
/**
 * The owner's choice for alert e-mails of this account.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var bool $hostOff  the hosting provider switched alert e-mails off for the whole server
 * @var string $contact  the account's contact address in the panel ('' = none)
 * @var array{on:bool,to:string} $values
 * @var string $error
 * @var array{title:string,text:string,tone:string}|null $flash
 */
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Certificates</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">E-mail alerts</h1>
        <p class="sp-lead">We write when a certificate needs you: an order that ends soon, a validation that waits too long, a problem we could not solve alone.</p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if ($hostOff): ?>
<div class="sp-card">
    <div class="sp-card__body">
        <p>Your hosting provider has switched alert e-mails off on this server. Anything that needs you is shown at the top of the certificates page.</p>
    </div>
</div>
<?php else: ?>
<form method="post" action="<?= $e($self . '?page=alerts') ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('alerts')) ?>">
    <div class="sp-card">
        <div class="sp-card__body sp-stack">
            <label class="sp-check">
                <input type="checkbox" name="on" value="1"<?= $values['on'] ? ' checked' : '' ?>>
                <span>Send me alert e-mails about my certificates</span>
            </label>
            <div>
                <label class="sp-label" for="sp-to">Send them to</label>
                <input class="sp-input<?= $error !== '' ? ' sp-input--bad' : '' ?>" id="sp-to" name="to" type="email" maxlength="200" autocomplete="email" value="<?= $e($values['to']) ?>" placeholder="<?= $e($contact) ?>"<?= $error !== '' ? ' aria-describedby="sp-err-to"' : '' ?>>
<?php if ($error !== ''): ?>
                <p class="sp-error" id="sp-err-to" role="alert"><?= $e($error) ?></p>
<?php endif; ?>
                <p class="sp-help"><?= $contact !== ''
                    ? 'Leave it empty to use your contact address (' . $e($contact) . ').'
                    : 'Your account has no contact address yet; enter the address the e-mails should go to.' ?></p>
            </div>
        </div>
    </div>
    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit">Save</button>
        <a class="sp-btn" href="<?= $e($self) ?>">Back</a>
    </div>
</form>
<?php endif; ?>
