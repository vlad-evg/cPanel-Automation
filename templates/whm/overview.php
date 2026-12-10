<?php
/**
 * WHM: every account's certificates.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array<string,string>|null $flash
 * @var array<int,array<string,mixed>> $rows  account, name, names, label, tone, days, not_after, sites, problem, checked_at
 * @var array<string,int> $counts  accounts, certificates, active, progress, problems, expiring, renewals
 * @var int $writtenAt  when the scheduler last finished, 0 = never
 * @var bool $scheduled  the cron entry is in place
 * @var bool $sandbox
 * @var string $version
 */
use SslPlugin\View\View;

$ago = static function (int $time): string {
    $seconds = max(0, time() - $time);

    return match (true) {
        $seconds < 90    => 'just now',
        $seconds < 5400  => round($seconds / 60) . ' minutes ago',
        $seconds < 86400 => round($seconds / 3600) . ' hours ago',
        default          => round($seconds / 86400) . ' days ago',
    };
};
?>
<div class="sp-head">
    <div>
        <h1 class="sp-title">SSL Certificates</h1>
        <p class="sp-lead">Certificates the accounts on this server manage with the module.</p>
    </div>
    <div class="sp-row">
        <a class="sp-btn" href="<?= $e($self . '?page=logs') ?>">Logs</a>
        <a class="sp-btn" href="<?= $e($self . '?page=settings') ?>">Settings</a>
        <a class="sp-btn" href="<?= $e($self . '?page=update') ?>">Updates</a>
        <a class="sp-btn" href="<?= $e($self . '?page=diagnostics') ?>" title="One text file for support: versions, scheduler, settings, certificates and recent problems with their trace IDs">Download diagnostics</a>
        <form method="post" action="<?= $e($self) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('run')) ?>">
            <input type="hidden" name="do" value="run">
            <button class="sp-btn sp-btn--primary" type="submit">Check all accounts now</button>
        </form>
    </div>
</div>

<?php if (($newVersion ?? '') !== ''): ?>
<div class="sp-notice sp-notice--info" role="status">
    <p class="sp-notice__title">Version <?= $e($newVersion) ?> is available</p>
    <p><a href="<?= $e($self . '?page=update') ?>">See what is new and install it</a></p>
</div>
<?php endif; ?>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>
<?php if ($sandbox): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Test mode is on', 'text' => 'Tokens are checked against the test environment and certificates are not trusted by browsers. Switch it off in Settings before customers use the module.']) ?>
<?php endif; ?>
<?php if (!$scheduled): ?>
<?= $this->part('notice', ['tone' => 'danger', 'title' => 'The scheduler is not installed', 'text' => 'Without it certificates only move on when a customer opens the page. Run the module\'s install script again to put the cron entry back.']) ?>
<?php elseif ($writtenAt > 0 && time() - $writtenAt > 3600): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'The scheduler has not run for over an hour', 'text' => 'Last run: ' . gmdate('j M Y, H:i', $writtenAt) . ' UTC. Check that cron is running on this server.']) ?>
<?php endif; ?>
<?php if ($autosslReplaces ?? false): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'AutoSSL may replace certificates it did not issue', 'text' => 'The AutoSSL option "Allow AutoSSL to replace invalid or expiring non-AutoSSL certificates" is on. This module replaces its certificates well before they end, so AutoSSL only steps in when one is broken or in its last 3 days, for example after an order ended. Nothing to do; switch the option off under Manage AutoSSL, Options, if AutoSSL should leave them alone completely.']) ?>
<?php endif; ?>

<div class="sp-stats">
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['certificates'] ?></span><span class="sp-stat__l"><?= $counts['certificates'] === 1 ? 'Certificate' : 'Certificates' ?> on <?= (int)$counts['accounts'] ?> <?= $counts['accounts'] === 1 ? 'account' : 'accounts' ?></span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['active'] ?></span><span class="sp-stat__l">Active</span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['progress'] ?></span><span class="sp-stat__l">In progress</span></div>
    <div class="sp-stat<?= $counts['problems'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['problems'] ?></span><span class="sp-stat__l">Need attention</span></div>
    <div class="sp-stat<?= $counts['expiring'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['expiring'] ?></span><span class="sp-stat__l">End within 30 days</span></div>
    <div class="sp-stat<?= ($counts['renewals'] ?? 0) > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)($counts['renewals'] ?? 0) ?></span><span class="sp-stat__l">Orders to renew</span></div>
</div>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">No certificates yet</h2>
        <p class="sp-lead">Nothing has been added by an account on this server. A certificate shows up here a few minutes after a customer adds a token in cPanel.</p>
    </div>
</div>
<?php else: ?>
<div class="sp-card sp-list--whm">
    <div class="sp-list__head" aria-hidden="true">
        <span>Account</span>
        <span>Domain</span>
        <span>Status</span>
        <span>Certificate expires</span>
        <span>Last checked</span>
    </div>
    <ul>
<?php foreach ($rows as $row): ?>
        <li class="sp-list__row">
            <div class="sp-list__cell"><span class="sp-list__label">Account </span><strong><?= $e($row['account']) ?></strong></div>
            <div class="sp-list__cell">
                <?= $row['name'] !== '' ? $e($row['name']) : '<span class="sp-muted">No website chosen yet</span>' ?>
<?php if ($row['names'] > 1): ?>
                <span class="sp-muted">+<?= (int)$row['names'] - 1 ?> more</span>
<?php endif; ?>
            </div>
            <div class="sp-list__cell"><span class="sp-badge sp-badge--<?= $e($row['tone']) ?>"><?= $e($row['label']) ?></span></div>
            <div class="sp-list__cell"><span class="sp-list__label">Expires </span><?php if ($row['not_after'] > 0): ?><?= $e(View::date($row['not_after'])) ?><?php if ($row['days'] !== null && $row['days'] <= 30): ?> <span class="sp-muted">(<?= $row['days'] < 0 ? 'ended' : (int)$row['days'] . ' days' ?>)</span><?php endif; ?><?php else: ?><span class="sp-muted">Not installed</span><?php endif; ?><?php if (($row['order_days'] ?? null) !== null && $row['order_days'] <= 30): ?><div class="sp-list__sub"><span><?= $row['order_days'] < 0 ? 'Order ended ' : 'Order ends ' ?><?= $e(View::date($row['order_ends'])) ?>: needs a renewal</span></div><?php endif; ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Checked </span><?= $row['checked_at'] > 0 ? $e($ago($row['checked_at'])) : '<span class="sp-muted">Never</span>' ?></div>
<?php if ($row['problem'] !== ''): ?>
            <p class="sp-list__problem"><?= $e($row['problem']) ?></p>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?> &middot; <?= $writtenAt > 0 ? 'Scheduler last finished ' . $e($ago($writtenAt)) : 'The scheduler has not finished a run yet' ?></p>
