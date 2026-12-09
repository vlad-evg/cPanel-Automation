<?php
/**
 * Prove one name another way: a file on the website, a DNS record, or an approval e-mail.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id
 * @var string $name
 * @var string $current  the method now: http, https, dns, email or ''
 * @var bool $fileAllowed  false for a wildcard name
 * @var bool $dnsHere  the DNS of the domain is kept on this server, so the record is added for the customer
 * @var string[] $emails
 * @var string $chosen
 * @var string $chosenEmail
 * @var array{title:string,text:string,code:string}|null $error
 */
$back  = $self . '?page=view&id=' . rawurlencode($id);
$label = ['http' => 'a file on the website', 'https' => 'a file on the website', 'dns' => 'a DNS record', 'email' => 'an approval e-mail'];
?>
<a class="sp-back" href="<?= $e($back) ?>">&larr; Back</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Prove this name another way</h1>
        <p class="sp-lead"><?= $e($name) ?><?= isset($label[$current]) ? ' &middot; now proven with ' . $e($label[$current]) : '' ?></p>
    </div>
</div>

<?php if ($error !== null): ?>
<?= $this->part('notice', ['tone' => 'danger'] + $error) ?>
<?php endif; ?>

<form method="post" action="<?= $e($self . '?page=proof&id=' . rawurlencode($id) . '&name=' . rawurlencode($name)) ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('proof:' . $id . ':' . $name)) ?>">
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">How should the certificate authority check it?</h2></div>
        <div class="sp-card__body sp-stack">
<?php if ($fileAllowed): ?>
            <label class="sp-check">
                <input type="radio" name="method" value="http"<?= $chosen === 'http' ? ' checked' : '' ?>>
                <span><strong>A file on the website.</strong> We put it there for you when the website is on this account. Needs the domain to point to this server.</span>
            </label>
<?php endif; ?>
            <label class="sp-check">
                <input type="radio" name="method" value="dns"<?= $chosen === 'dns' ? ' checked' : '' ?>>
                <span><strong>A DNS record.</strong> <?= $dnsHere ? 'We add it for you: the DNS of this domain is kept on this server.' : 'You add it where the DNS of the domain is managed; we show you what to add.' ?> Works when the website is elsewhere or behind a proxy.</span>
            </label>
            <label class="sp-check">
                <input type="radio" name="method" value="email"<?= $chosen === 'email' ? ' checked' : '' ?>>
                <span><strong>An approval e-mail</strong> to one of the owner addresses of the domain. Someone has to open it and click the link.</span>
            </label>
            <div>
                <label class="sp-label" for="sp-approver">Send the approval e-mail to</label>
                <select class="sp-input sp-input--select" id="sp-approver" name="email">
<?php foreach ($emails as $address): ?>
                    <option value="<?= $e($address) ?>"<?= $chosenEmail === $address ? ' selected' : '' ?>><?= $e($address) ?></option>
<?php endforeach; ?>
                </select>
                <p class="sp-help">Only these addresses are accepted by the certificate authority. Make sure the mailbox exists and you can read it.</p>
            </div>
        </div>
    </div>
    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit">Use this way</button>
        <a class="sp-btn" href="<?= $e($back) ?>">Keep it as it is</a>
    </div>
</form>
