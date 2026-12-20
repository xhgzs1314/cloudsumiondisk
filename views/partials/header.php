<?php
/** @var string $brandName @var string $brandSub @var array<int,array<string,mixed>> $navLinks @var string $headerHtml */
$navLinks = $navLinks ?? [];
?>
  <header class="ui-header">
    <div class="ui-container ui-header__inner">
      <a class="ui-brand" href="/" aria-label="返回云岚档案局">
        <span class="ui-brand__mark" aria-hidden="true">岚</span>
        <span><?= e($brandName ?? '云岚档案局') ?><?php if (!empty($brandSub)): ?><small class="micro-label" style="display:block;letter-spacing:.14em"><?= e($brandSub) ?></small><?php endif; ?></span>
      </a>
<?php if (!empty($navLinks)): ?>
      <ul class="ui-nav">
<?php foreach ($navLinks as $link): ?>
        <li><a href="<?= e($link['href'] ?? '#') ?>"<?= !empty($link['current']) ? ' aria-current="page"' : '' ?>><?= e($link['label'] ?? '') ?></a></li>
<?php endforeach; ?>
      </ul>
<?php endif; ?>
      <div class="ui-header__actions">
        <button class="ui-icon-btn" type="button" data-ui-theme-toggle aria-label="切换明暗主题" title="切换明暗主题">◐</button>
<?= $headerHtml ?? '' ?>
      </div>
    </div>
  </header>
