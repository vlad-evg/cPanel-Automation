<?php
/**
 * The plugin cannot work for this account right now.
 * @var callable $e
 * @var string $title
 * @var string $text
 * @var string $code
 */
?>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Certificates</h1>
    </div>
</div>
<?= $this->part('notice', ['tone' => 'danger', 'title' => $title, 'text' => $text . ' Please contact your hosting provider and quote the code below.', 'code' => $code]) ?>
