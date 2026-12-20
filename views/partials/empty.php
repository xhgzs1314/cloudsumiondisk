<?php
/** @var string $title @var string $desc @var string $icon */
?>
<div class="ui-state">
  <div class="ui-state__icon" aria-hidden="true"><?= e($icon ?? '◇') ?></div>
  <div class="ui-state__title"><?= e($title ?? '暂无数据') ?></div>
  <div class="ui-state__desc"><?= e($desc ?? '') ?></div>
</div>
