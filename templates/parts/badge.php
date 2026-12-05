<?php
/**
 * Status pill.
 * @var callable $e
 * @var \SslPlugin\View\Status $status
 */
$tones = ['success', 'warning', 'danger', 'info'];
?>
<span class="sp-badge<?= in_array($status->tone, $tones, true) ? ' sp-badge--' . $status->tone : '' ?>"><?= $e($status->label) ?></span>
