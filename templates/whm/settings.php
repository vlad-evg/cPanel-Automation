<?php
/**
 * WHM: server-wide settings.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array<string,string> $values  environment, brand_name, accent_colour, support_url, renewal_url
 * @var array<string,string> $errors  field => message
 * @var array<string,string>|null $flash
 * @var string $version
 */
$bad     = static fn (string $key): string => isset($errors[$key]) ? ' sp-input--bad' : '';
$problem = static fn (string $key): string => isset($errors[$key]) ? '<p class="sp-error">' . $e($errors[$key]) . '</p>' : '';
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Settings</h1>
        <p class="sp-lead">These apply to every cPanel account on this server.</p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<form method="post" action="<?= $e($self . '?page=settings') ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('settings')) ?>">

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">How your customers see it</h2></div>
        <div class="sp-card__body sp-stack">
            <p class="sp-help sp-help--top">The pages in cPanel carry no seller name. Whatever you set here is all the branding a customer sees.</p>
            <div>
                <label class="sp-label" for="sp-brand">Name shown above the pages</label>
                <input class="sp-input<?= $bad('brand_name') ?>" id="sp-brand" name="brand_name" type="text" maxlength="60" value="<?= $e($values['brand_name']) ?>" placeholder="Your company name">
                <?= $problem('brand_name') ?>
                <p class="sp-help">Optional. Also used in the names of the private keys the module creates.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-accent">Accent colour</label>
                <input class="sp-input sp-input--short<?= $bad('accent_colour') ?>" id="sp-accent" name="accent_colour" type="text" maxlength="7" value="<?= $e($values['accent_colour']) ?>" placeholder="#2563eb">
                <?= $problem('accent_colour') ?>
                <p class="sp-help">Buttons and links. Leave empty for the default blue.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Links</h2></div>
        <div class="sp-card__body sp-stack">
            <div>
                <label class="sp-label" for="sp-support">Support page</label>
                <input class="sp-input<?= $bad('support_url') ?>" id="sp-support" name="support_url" type="url" maxlength="300" value="<?= $e($values['support_url']) ?>" placeholder="https://">
                <?= $problem('support_url') ?>
                <p class="sp-help">Where a customer goes when something needs your help.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-renew">Renewal page</label>
                <input class="sp-input<?= $bad('renewal_url') ?>" id="sp-renew" name="renewal_url" type="url" maxlength="300" value="<?= $e($values['renewal_url']) ?>" placeholder="https://">
                <?= $problem('renewal_url') ?>
                <p class="sp-help">Where a customer buys the next period of a certificate, for example your client area.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Test mode</h2></div>
        <div class="sp-card__body">
            <label class="sp-check">
                <input type="checkbox" name="environment" value="sandbox"<?= $values['environment'] === 'sandbox' ? ' checked' : '' ?>>
                <span>Use the <strong>test environment</strong> for tokens that have one</span>
            </label>
            <p class="sp-help">For trying the module out. Test certificates are not trusted by browsers. Keep it off on a server with real customers.</p>
        </div>
    </div>

    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit">Save settings</button>
        <a class="sp-btn" href="<?= $e($self) ?>">Back</a>
    </div>
</form>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?></p>
