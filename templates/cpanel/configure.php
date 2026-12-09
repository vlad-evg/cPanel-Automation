<?php
/**
 * Add certificate, step 2: choose what to protect and how to prove ownership.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id
 * @var array<int,array{name:string,type:string,root:string}> $domains
 * @var string[] $extraNames          names offered as extra names only (aliases, mail names); may be missing
 * @var array<string,mixed> $values   what is in the form now
 * @var array<string,string> $errors  field => message
 * @var array{title:string,text:string,code:string}|null $error
 * @var string[] $keyTypes
 * @var string $renewing  main name of the certificate this order renews, '' for a first order
 * @var array<string,int>|null $san  extra names the order includes {single, wildcard}; null = not known
 * @var array<int,array{name:string,text:string}> $warnings  found before sending: the customer confirms or changes the form
 * @var array<int,array{name:string,text:string}> $notes     found before sending, only told
 */
$val     = static fn (string $key): string => is_string($values[$key] ?? null) ? $values[$key] : '';
$chosen  = $val('domain') !== '' ? $val('domain') : ($domains[0]['name'] ?? '');
$more    = is_array($values['more'] ?? null) ? $values['more'] : [];
$bad     = static fn (string $key): string => isset($errors[$key]) ? ' sp-input--bad' : '';
$problem = function (string $key) use ($errors, $e): string {
    return isset($errors[$key]) ? '<p class="sp-error" id="sp-err-' . $e($key) . '">' . $e($errors[$key]) . '</p>' : '';
};
$keyNames = ['rsa-2048' => 'RSA 2048 (works everywhere)', 'rsa-4096' => 'RSA 4096', 'ecdsa-prime256v1' => 'ECDSA P-256 (smaller, faster)', 'ecdsa-secp384r1' => 'ECDSA P-384'];
$action   = $self . '?page=configure&id=' . rawurlencode($id);
$san      = isset($san) && is_array($san) ? $san : null;
// extra names are offered when the order includes some, or when it is not known (then the authority decides)
$extras   = $san === null ? null : (int)($san['single'] ?? 0);
$extraNames = isset($extraNames) && is_array($extraNames) ? array_values(array_filter($extraNames, 'is_string')) : [];
$offerMore = (count($domains) > 1 || $extraNames !== []) && ($extras === null || $extras > 0);
$wwwOn    = $val('www') === '1' || in_array('www.' . $chosen, $more, true);
$tooMany  = $extras !== null && count($more) > $extras && !isset($errors['more']);
?>
<a class="sp-back" href="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>">&larr; Back</a>
<div class="sp-head">
    <div>
<?php if (($renewing ?? '') !== ''): ?>
        <p class="sp-step">Renew certificate &middot; Step 2 of 2</p>
        <h1 class="sp-title">Check the settings</h1>
        <p class="sp-lead">We filled in how <strong><?= $e($renewing) ?></strong> is set up now. Change what you like, then send. The current certificate stays in place until the new one is installed.</p>
<?php else: ?>
        <p class="sp-step">Add certificate &middot; Step 2 of 2</p>
        <h1 class="sp-title">Choose what to protect</h1>
        <p class="sp-lead">Pick the website, tell us who to contact, and we do the rest.</p>
<?php endif; ?>
    </div>
</div>

<?php if ($error !== null): ?>
<?= $this->part('notice', ['tone' => 'danger'] + $error) ?>
<?php endif; ?>

<?php if ($tooMany): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Fewer extra names in this order', 'text' => ($extras === 0 ? 'This order protects one domain' : 'This order includes ' . $extras . ' extra name' . ($extras === 1 ? '' : 's')) . ', the current certificate has ' . count($more) . '. Please untick the names you no longer need under More options.']) ?>
<?php endif; ?>

<?php if (($warnings ?? []) !== []): ?>
<div class="sp-notice sp-notice--warning" role="alert">
        <p class="sp-notice__title">Nothing was sent yet: please check first</p>
        <p class="sp-notice__text">We looked at your domain the way the certificate authority will. The order would probably get stuck:</p>
        <ul class="sp-bullets">
<?php foreach ($warnings as $w): ?>
            <li><?= $e($w['text']) ?></li>
<?php endforeach; ?>
<?php foreach (($notes ?? []) as $n): ?>
            <li class="sp-muted"><?= $e($n['text']) ?></li>
<?php endforeach; ?>
        </ul>
        <p class="sp-notice__text">Fix it and send the form again, or tick &ldquo;Place the order anyway&rdquo; below. A change in DNS made a moment ago can take a while (up to the record's lifetime) to be seen here.</p>
</div>
<?php endif; ?>

<?php if ($domains === []): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'This account has no domains yet', 'text' => 'Add a domain in ' . \SslPlugin\Panel\PanelName::get() . ' first, then come back to this page.']) ?>
<?php else: ?>
<form method="post" action="<?= $e($action) ?>" class="sp-stack sp-narrow" autocomplete="on">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('configure:' . $id)) ?>">

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Domain</h2></div>
        <div class="sp-card__body">
            <p class="sp-help sp-help--top">Pick one of this account's domains.</p>
            <?= $problem('domain') ?>
            <ul class="sp-choices<?= count($domains) > 8 ? ' sp-choices--scroll' : '' ?>">
<?php foreach ($domains as $domain): ?>
                <li>
                    <label class="sp-choice">
                        <input type="radio" name="domain" value="<?= $e($domain['name']) ?>"<?= $domain['name'] === $chosen ? ' checked' : '' ?> required>
                        <span class="sp-choice__main"><?= $e($domain['name']) ?></span>
<?php if ($domain['type'] === 'main_domain'): ?>
                        <span class="sp-tag">Main domain</span>
<?php endif; ?>
                    </label>
                </li>
<?php endforeach; ?>
            </ul>
<?php if ($extras !== null && $extras > 0): ?>
            <label class="sp-check">
                <input type="checkbox" name="www" value="1"<?= $wwwOn ? ' checked' : '' ?>>
                <span>Also protect the <strong>www.</strong> address of the domain</span>
            </label>
            <p class="sp-help">Your order includes <?= $e(\SslPlugin\Order\EnrollRequest::count($extras, 'extra name')) ?> besides the domain; the www. address uses one of them.<?= !$offerMore ? ' This account has no other domains to add.' : '' ?></p>
<?php else: ?>
            <p class="sp-help">The <strong>www.</strong> address of the domain is included automatically.<?= $extras === 0 ? ' Your certificate protects this one domain.' : '' ?></p>
<?php endif; ?>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Contact</h2></div>
        <div class="sp-card__body">
            <p class="sp-help sp-help--top">The certificate authority needs a contact person. We write only if something needs your attention.</p>
            <div class="sp-fields">
                <div>
                    <label class="sp-label" for="sp-first">First name</label>
                    <input class="sp-input<?= $bad('first_name') ?>" id="sp-first" name="first_name" type="text" maxlength="60" autocomplete="given-name" required value="<?= $e($val('first_name')) ?>">
                    <?= $problem('first_name') ?>
                </div>
                <div>
                    <label class="sp-label" for="sp-last">Last name</label>
                    <input class="sp-input<?= $bad('last_name') ?>" id="sp-last" name="last_name" type="text" maxlength="60" autocomplete="family-name" required value="<?= $e($val('last_name')) ?>">
                    <?= $problem('last_name') ?>
                </div>
                <div>
                    <label class="sp-label" for="sp-email">E-mail address</label>
                    <input class="sp-input<?= $bad('email') ?>" id="sp-email" name="email" type="email" maxlength="200" autocomplete="email" required value="<?= $e($val('email')) ?>">
                    <?= $problem('email') ?>
                </div>
                <div>
                    <label class="sp-label" for="sp-phone">Phone</label>
                    <input class="sp-input<?= $bad('phone') ?>" id="sp-phone" name="phone" type="tel" maxlength="20" autocomplete="tel" required placeholder="+37120000000" value="<?= $e($val('phone')) ?>">
                    <?= $problem('phone') ?>
                </div>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">How to prove you own the domain</h2></div>
        <div class="sp-card__body">
            <p class="sp-help sp-help--top">The certificate authority must confirm the domain is yours before issuing. This is called validation.</p>
            <?= $problem('proof') ?>
            <ul class="sp-choices">
                <li>
                    <label class="sp-choice sp-choice--tall">
                        <input type="radio" name="proof" value="auto"<?= $val('proof') === 'auto' || $val('proof') === '' ? ' checked' : '' ?>>
                        <span class="sp-choice__main">Automatic <span class="sp-tag">Recommended</span>
                            <span class="sp-choice__text">We place the proof for you. Works when the domain's website or DNS is on this server.</span></span>
                    </label>
                </li>
                <li>
                    <label class="sp-choice sp-choice--tall">
                        <input type="radio" name="proof" value="http"<?= $val('proof') === 'http' ? ' checked' : '' ?>>
                        <span class="sp-choice__main">File on the website
                            <span class="sp-choice__text">A small text file is placed on your website.</span></span>
                    </label>
                </li>
                <li>
                    <label class="sp-choice sp-choice--tall">
                        <input type="radio" name="proof" value="dns"<?= $val('proof') === 'dns' ? ' checked' : '' ?>>
                        <span class="sp-choice__main">DNS record
                            <span class="sp-choice__text">A record is added to your domain's DNS. If your DNS is hosted elsewhere, you add it yourself.</span></span>
                    </label>
                </li>
            </ul>
        </div>
    </div>

    <details class="sp-card sp-more"<?= ($more !== [] || $val('wildcard') === '1' || isset($errors['more']) || $tooMany || isset($errors['key_type']) || ($val('key_type') !== '' && $val('key_type') !== 'rsa-2048')) ? ' open' : '' ?>>
        <summary class="sp-card__head"><h2 class="sp-subtitle">More options</h2><span class="sp-muted sp-small"><?= $offerMore ? 'Wildcard, extra names, key type' : 'Wildcard, key type' ?></span></summary>
        <div class="sp-card__body sp-stack">
            <div>
                <label class="sp-check">
                    <input type="checkbox" name="wildcard" value="1"<?= $val('wildcard') === '1' ? ' checked' : '' ?>>
                    <span>My certificate is a <strong>wildcard</strong>: protect every subdomain of the chosen domain (*.domain)</span>
                </label>
                <p class="sp-help">Only for wildcard products. A wildcard is always proven with a DNS record.</p>
            </div>
<?php if ($offerMore || $more !== [] || isset($errors['more'])): ?>
            <div>
                <p class="sp-label">Extra names<?= $extras !== null && $extras > 0 ? ' (up to ' . $extras . ')' : '' ?></p>
                <p class="sp-help sp-help--top"><?= $extras !== null && $extras > 0 ? 'Your certificate includes ' . $extras . ' extra name' . ($extras === 1 ? '' : 's') . ' besides the domain above.' : 'Only if your certificate covers more than one name.' ?></p>
                <?= $problem('more') ?>
                <ul class="sp-choices sp-choices--scroll">
<?php foreach ($domains as $domain): ?>
                    <li>
                        <label class="sp-choice">
                            <input type="checkbox" name="more[]" value="<?= $e($domain['name']) ?>"<?= in_array($domain['name'], $more, true) ? ' checked' : '' ?>>
                            <span class="sp-choice__main"><?= $e($domain['name']) ?></span>
                        </label>
                    </li>
<?php endforeach; ?>
<?php foreach ($extraNames as $extraName): ?>
                    <li>
                        <label class="sp-choice">
                            <input type="checkbox" name="more[]" value="<?= $e($extraName) ?>"<?= in_array($extraName, $more, true) ? ' checked' : '' ?>>
                            <span class="sp-choice__main"><?= $e($extraName) ?></span>
                        </label>
                    </li>
<?php endforeach; ?>
                </ul>
            </div>
<?php endif; ?>
            <div>
                <label class="sp-label" for="sp-key">Key type</label>
                <select class="sp-input sp-input--select<?= $bad('key_type') ?>" id="sp-key" name="key_type">
<?php foreach ($keyTypes as $type): ?>
                    <option value="<?= $e($type) ?>"<?= ($val('key_type') ?: 'rsa-2048') === $type ? ' selected' : '' ?>><?= $e($keyNames[$type] ?? $type) ?></option>
<?php endforeach; ?>
                </select>
                <?= $problem('key_type') ?>
                <p class="sp-help">A new private key is created for this certificate and kept in <?= \SslPlugin\View\View::e(\SslPlugin\Panel\PanelName::get()) ?>.</p>
            </div>
        </div>
    </details>

<?php if (($warnings ?? []) !== []): ?>
    <label class="sp-check">
        <input type="checkbox" name="anyway" value="1">
        <span>Place the order anyway: I know about the points above</span>
    </label>
<?php endif; ?>
    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit">Issue certificate</button>
        <a class="sp-btn" href="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>">Back</a>
    </div>
</form>
<?php endif; ?>
