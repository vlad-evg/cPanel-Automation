<?php
/**
 * A message box.
 * @var callable $e
 * @var string $tone   success | warning | danger | info | ''
 * @var string $title
 * @var string $text
 * @var string $code   optional reference the customer can quote to support
 * @var string $action optional ready-made HTML of buttons (already escaped by the caller's template)
 */
$tone   = $tone ?? '';
$role   = in_array($tone, ['danger', 'warning'], true) ? 'alert' : 'status';
?>
<div class="sp-notice<?= $tone !== '' ? ' sp-notice--' . $e($tone) : '' ?>" role="<?= $role ?>">
    <p class="sp-notice__title"><?= $e($title ?? '') ?></p>
<?php if (($text ?? '') !== ''): ?>
    <p class="sp-notice__text"><?= $e($text) ?></p>
<?php endif; ?>
<?php if (($code ?? '') !== ''): ?>
    <p class="sp-notice__code">Code: <?= $e($code) ?></p>
<?php endif; ?>
<?php if (($action ?? '') !== ''): ?>
    <div class="sp-notice__actions"><?= $action ?></div>
<?php endif; ?>
</div>
