<?php
/**
 * The account's certificates.
 * @var callable $e
 * @var string $self
 * @var array<int,array{id:string,name:string,more:int,status:\SslPlugin\View\Status,problem:string,expires:string,added:string}> $rows
 * @var array{title:string,text:string,tone:string}|null $flash
 * @var bool $moved  the data was written on another server and is not confirmed for this one yet
 * @var \SslPlugin\Web\FormGuard $guard
 */
$addUrl = $self . '?page=add';
?>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Certificates</h1>
        <p class="sp-lead">Certificates keep your websites secure (https). We renew and replace them for you.</p>
    </div>
    <div class="sp-row">
        <a class="sp-btn" href="<?= $e($self . '?page=activity') ?>">Activity</a>
        <a class="sp-btn" href="<?= $e($self . '?page=alerts') ?>">E-mail alerts</a>
<?php if ($rows !== []): ?>
        <a class="sp-btn sp-btn--primary" href="<?= $e($addUrl) ?>">+ Add certificate</a>
<?php endif; ?>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if (($attention ?? []) !== []): ?>
<div class="sp-notice sp-notice--warning" role="alert">
    <p class="sp-notice__title">Needs your attention</p>
    <ul class="sp-bullets">
<?php foreach ($attention as $item): ?>
        <li><a href="<?= $e($self . '?page=view&id=' . rawurlencode($item['id'])) ?>"><?= $e($item['title']) ?></a><?php if ($item['text'] !== ''): ?><br><span class="sp-small"><?= $e($item['text']) ?></span><?php endif; ?></li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if ($moved): ?>
<?= $this->part('notice', [
    'tone'  => 'warning',
    'title' => 'This account was moved from another server',
    'text'  => 'Your certificates are listed, but nothing is checked, replaced or installed until you confirm that this server should look after them. If the old server is still running with this account, leave it to the old one: two servers replacing the same certificate cancel each other out.',
]) ?>
<form method="post" action="<?= $e($self) ?>" class="sp-form__actions">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('claim')) ?>">
    <input type="hidden" name="do" value="claim">
    <button class="sp-btn sp-btn--primary" type="submit">Manage them on this server</button>
</form>
<?php endif; ?>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">Secure your first website</h2>
        <p class="sp-lead">You have no certificates yet. Adding one takes about a minute.</p>
        <ol class="sp-steps">
            <li>
                <span class="sp-steps__n" aria-hidden="true">1</span>
                <div>
                    <p class="sp-steps__t">Paste your token</p>
                    <p class="sp-steps__d">The code you received from your hosting provider after purchase.</p>
                </div>
            </li>
            <li>
                <span class="sp-steps__n" aria-hidden="true">2</span>
                <div>
                    <p class="sp-steps__t">Choose the domain</p>
                    <p class="sp-steps__d">Pick which of your websites the certificate should protect.</p>
                </div>
            </li>
            <li>
                <span class="sp-steps__n" aria-hidden="true">3</span>
                <div>
                    <p class="sp-steps__t">Done</p>
                    <p class="sp-steps__d">We set everything up and keep it renewed. No technical steps for you.</p>
                </div>
            </li>
        </ol>
        <a class="sp-btn sp-btn--primary" href="<?= $e($addUrl) ?>">+ Add certificate</a>
    </div>
</div>
<?php else: ?>
<div class="sp-card">
    <div class="sp-list__head" aria-hidden="true">
        <span>Domain</span>
        <span>Status</span>
        <span>Certificate expires</span>
        <span>Added</span>
    </div>
    <ul>
<?php foreach ($rows as $row): ?>
        <li class="sp-list__row">
            <div class="sp-list__cell">
                <a class="sp-list__name" href="<?= $e($self . '?page=view&id=' . rawurlencode($row['id'])) ?>"><?= $e($row['name'] !== '' ? $row['name'] : 'New certificate') ?></a>
<?php if ($row['more'] > 0): ?>
                <div class="sp-list__sub"><span>+<?= (int)$row['more'] ?> more <?= $row['more'] === 1 ? 'name' : 'names' ?></span></div>
<?php elseif ($row['name'] === ''): ?>
                <div class="sp-list__sub"><span>No website chosen yet</span></div>
<?php endif; ?>
            </div>
            <div class="sp-list__cell"><?= $this->part('badge', ['status' => $row['status']]) ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Expires </span><?= $row['expires'] !== '' ? $e($row['expires']) : '<span class="sp-muted">Not issued yet</span>' ?><?php if (($row['ends'] ?? '') !== ''): ?><div class="sp-list__sub"><span><?= $e($row['ends']) ?></span></div><?php endif; ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Added </span><?= $e($row['added']) ?></div>
<?php if ($row['problem'] !== ''): ?>
            <p class="sp-list__problem"><?= $e($row['problem']) ?></p>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
