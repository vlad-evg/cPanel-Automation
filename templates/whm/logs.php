<?php
/**
 * WHM: what the accounts' runs and pages did, newest first. Entries arrive with each scheduler run.
 * @var callable $e
 * @var string $self
 * @var array<int,array<string,mixed>> $entries  account, t, kind (gateway|note), level, what, status, seconds, trace, text
 * @var string[] $accounts  accounts with a log ("_server" = the scheduler's own notes)
 * @var string $account  the chosen account, '' = all
 * @var bool $problems  only warnings and errors
 * @var string $version
 */
$who   = static fn (string $name): string => $name === '_server' ? 'Server' : $name;
$tone  = ['info' => 'info', 'warning' => 'warning', 'error' => 'danger'];
$label = ['info' => 'OK', 'warning' => 'Refused', 'error' => 'Problem'];
$query = ['page' => 'logs'] + ($account !== '' ? ['account' => $account] : []) + ($problems ? ['problems' => '1'] : []);
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Logs</h1>
        <p class="sp-lead">Every call to the certificate service and every problem the accounts ran into, newest first. Tokens are shortened; nothing secret is kept.</p>
    </div>
    <div class="sp-row">
        <a class="sp-btn" href="<?= $e($self . '?' . http_build_query($query + ['download' => '1'])) ?>">Download</a>
    </div>
</div>

<form method="get" action="<?= $e($self) ?>" class="sp-row sp-log-filter">
    <input type="hidden" name="page" value="logs">
    <label class="sp-label" for="sp-log-account">Account</label>
    <select class="sp-input sp-input--select sp-input--medium" id="sp-log-account" name="account">
        <option value="">All accounts</option>
<?php foreach ($accounts as $name): ?>
        <option value="<?= $e($name) ?>"<?= $name === $account ? ' selected' : '' ?>><?= $e($who($name)) ?></option>
<?php endforeach; ?>
    </select>
    <label class="sp-check"><input type="checkbox" name="problems" value="1"<?= $problems ? ' checked' : '' ?>> <span>Only problems</span></label>
    <button class="sp-btn" type="submit">Show</button>
</form>

<?php if ($entries === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle"><?= $problems ? 'No problems logged' : 'Nothing logged yet' ?></h2>
        <p class="sp-lead">The accounts' entries arrive with each scheduler run, every few minutes, and are kept for 30 days. "Check all accounts now" on the overview brings them in at once.</p>
    </div>
</div>
<?php else: ?>
<div class="sp-card sp-log">
    <table>
        <thead>
            <tr><th>Time (UTC)</th><th>Account</th><th>Result</th><th>What</th><th>Took</th><th>Trace ID</th></tr>
        </thead>
        <tbody>
<?php foreach ($entries as $entry): ?>
            <tr>
                <td class="sp-log__time"><?= $e(gmdate('j M H:i:s', (int)$entry['t'])) ?></td>
                <td><?= $e($who($entry['account'])) ?></td>
                <td><span class="sp-badge sp-badge--<?= $e($tone[$entry['level']] ?? 'info') ?>"><?= $e(($entry['status'] ?? 0) > 0 ? (string)$entry['status'] : $label[$entry['level']] ?? 'OK') ?></span></td>
                <td>
<?php if ($entry['kind'] === 'gateway'): ?>
                    <?= $e(\SslPlugin\View\Activity::describe($entry)[0]) ?>
                    <div class="sp-log__call sp-log__times"><?= $e($entry['what']) ?></div>
<?php else: ?>
                    <?= $e($entry['what']) ?>
<?php endif; ?>
<?php if ($entry['text'] !== ''): ?>
                    <div class="sp-log__text"><?= $e($entry['text']) ?></div>
<?php endif; ?>
                </td>
                <td class="sp-log__time"><?= $entry['kind'] === 'gateway' ? $e(number_format((float)$entry['seconds'], 2) . ' s') : '' ?></td>
                <td class="sp-log__trace"><?= $e($entry['trace']) ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if (count($entries) >= 300): ?>
<p class="sp-small sp-muted">The newest 300 entries are shown. Download gives them all.</p>
<?php endif; ?>
<?php endif; ?>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?></p>
