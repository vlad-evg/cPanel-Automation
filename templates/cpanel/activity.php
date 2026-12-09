<?php
/**
 * What was done for the account's certificates, newest first.
 * @var callable $e
 * @var string $self
 * @var array<int,array{t:int,first:int,times:int,level:string,result:string,tone:string,what:string,id:string,name:string,text:string,trace:string}> $rows
 * @var bool $problems  only refusals and problems
 * @var string $id  one certificate ('' = all)
 * @var string $certName
 */
$base = ['page' => 'activity'] + ($id !== '' ? ['id' => $id] : []);
$when = static fn (int $t): string => gmdate('j M Y, H:i', $t) . ' UTC';
?>
<a class="sp-back" href="<?= $e($id !== '' ? $self . '?page=view&id=' . rawurlencode($id) : $self) ?>">&larr; <?= $id !== '' ? 'Back to the certificate' : 'Certificates' ?></a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Activity<?= $id !== '' ? ': ' . $e($certName !== '' ? $certName : 'new certificate') : '' ?></h1>
        <p class="sp-lead">What was done for your certificates, newest first. If something went wrong, the code in the last column helps support find it.</p>
    </div>
</div>

<div class="sp-row sp-log-filter" role="group" aria-label="Show">
    <a class="sp-btn<?= !$problems ? ' sp-btn--primary' : '' ?>" href="<?= $e($self . '?' . http_build_query($base)) ?>"<?= !$problems ? ' aria-current="page"' : '' ?>>Everything</a>
    <a class="sp-btn<?= $problems ? ' sp-btn--primary' : '' ?>" href="<?= $e($self . '?' . http_build_query($base + ['problems' => '1'])) ?>"<?= $problems ? ' aria-current="page"' : '' ?>>Only problems</a>
<?php if ($id !== ''): ?>
    <a class="sp-btn" href="<?= $e($self . '?page=activity') ?>">All certificates</a>
<?php endif; ?>
</div>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle"><?= $problems ? 'No problems' : 'Nothing yet' ?></h2>
        <p class="sp-lead"><?= $problems ? 'Nothing was refused and nothing went wrong.' : 'Steps appear here as soon as a certificate is added or checked.' ?></p>
    </div>
</div>
<?php else: ?>
<div class="sp-card sp-log">
    <table>
        <thead>
            <tr><th>When</th><th>Result</th><th>What</th><?= $id === '' ? '<th>Certificate</th>' : '' ?><th>Code</th></tr>
        </thead>
        <tbody>
<?php foreach ($rows as $row): ?>
            <tr>
                <td class="sp-log__time"><?= $e($when($row['t'])) ?></td>
                <td><span class="sp-badge sp-badge--<?= $e($row['tone']) ?>"><?= $e($row['result']) ?></span></td>
                <td>
                    <?= $e($row['what']) ?>
<?php if ($row['times'] > 1): ?>
                    <div class="sp-log__times"><?= (int)$row['times'] ?> times since <?= $e($when($row['first'])) ?></div>
<?php endif; ?>
<?php if ($row['text'] !== ''): ?>
                    <div class="sp-log__text"><?= $e($row['text']) ?></div>
<?php endif; ?>
                </td>
<?php if ($id === ''): ?>
                <td><?php if ($row['id'] !== ''): ?><a href="<?= $e($self . '?page=view&id=' . rawurlencode($row['id'])) ?>"><?= $e($row['name'] !== '' ? $row['name'] : 'New certificate') ?></a><?php endif; ?></td>
<?php endif; ?>
                <td class="sp-log__trace"><?= $row['level'] !== 'info' ? $e($row['trace']) : '' ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
