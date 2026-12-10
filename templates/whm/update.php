<?php
/**
 * WHM: the module's own version, a newer signed release, and the last update.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array{title:string,text:string,tone:string}|null $flash
 * @var array<string,mixed> $state  Updater::state()
 * @var bool $automatic  WHM > Settings: install new versions by itself
 * @var bool $signing  this PHP can check a release signature
 */
$when   = static fn (mixed $t): string => is_int($t) && $t > 0 ? gmdate('j M Y, H:i', $t) . ' UTC' : 'never';
$last   = is_array($state['last'] ?? null) ? $state['last'] : null;
$button = function (string $do, string $label, string $class = '') use ($e, $guard, $self): string {
    return '<form method="post" action="' . $e($self . '?page=update') . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('update:' . $do)) . '">'
        . '<input type="hidden" name="do" value="' . $e($do) . '">'
        . '<button class="sp-btn' . ($class !== '' ? ' ' . $class : '') . '" type="submit">' . $e($label) . '</button></form>';
};
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Updates</h1>
        <p class="sp-lead">Installed: version <?= $e((string)$state['installed']) ?>. New versions are <?= $automatic ? 'installed automatically' : 'shown here; you install them' ?> (<a href="<?= $e($self . '?page=settings') ?>">Settings</a>).</p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if (!$signing): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Updates cannot be checked on this server', 'text' => 'Checking the publisher\'s signature needs PHP 8.4 or newer with OpenSSL; cPanel\'s PHP here is ' . PHP_VERSION . '. Install new versions by hand.']) ?>
<?php endif; ?>

<?php if ($state['running']): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'An update is running', 'text' => 'Reload this page in a minute.']) ?>
<?php endif; ?>

<div class="sp-card">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $state['available'] ? 'Version ' . $e((string)$state['latest']) . ' is available' : 'You have the newest version' ?></h2></div>
    <div class="sp-card__body sp-stack">
<?php if ($state['available'] && ($state['notes'] ?? '') !== ''): ?>
        <pre class="sp-pre"><?= $e((string)$state['notes']) ?></pre>
<?php endif; ?>
        <p class="sp-help">Last looked: <?= $e($when($state['checked_at'] ?? 0)) ?>.<?= ($state['check_error'] ?? '') !== '' ? ' ' . $e((string)$state['check_error']) : '' ?></p>
        <div class="sp-row">
<?php if ($state['available'] && $signing && !$state['running']): ?>
            <?= $button('install', 'Install version ' . (string)$state['latest'], 'sp-btn--primary') ?>
<?php endif; ?>
<?php if (!$state['running']): ?>
            <?= $button('check', 'Look for a new version now') ?>
<?php endif; ?>
        </div>
        <p class="sp-help">The version is checked against the publisher's signature and every file against the signed list before anything changes. The installed version is kept; if the new one does not start, it is put back by itself.</p>
    </div>
</div>

<?php if ($last !== null): ?>
<div class="sp-card">
    <div class="sp-card__head"><h2 class="sp-subtitle">Last update</h2></div>
    <div class="sp-card__body sp-stack">
        <p><span class="sp-badge sp-badge--<?= $last['ok'] ? 'success' : 'danger' ?>"><?= $last['ok'] ? 'Done' : 'Not done' ?></span> <?= $e($when($last['at'] ?? 0)) ?></p>
        <p><?= $e((string)$last['message']) ?></p>
    </div>
</div>
<?php endif; ?>

<?php if (($state['backup'] ?? '') !== '' && version_compare((string)$state['backup'], (string)$state['installed'], '<') && !$state['running']): ?>
<div class="sp-card">
    <div class="sp-card__head"><h2 class="sp-subtitle">Go back</h2></div>
    <div class="sp-card__body sp-stack">
        <p class="sp-help sp-help--top">Version <?= $e((string)$state['backup']) ?> was kept when this version was installed. Going back installs it again; certificates and settings stay as they are.</p>
        <div class="sp-row"><?= $button('rollback', 'Go back to version ' . (string)$state['backup']) ?></div>
    </div>
</div>
<?php endif; ?>
