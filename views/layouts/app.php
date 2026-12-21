<?php
/**
 * 控制台布局（Workbench）
 * @var string $content
 * @var string $uiTitle
 * @var string $uiActive
 * @var array<int,string> $pageScripts
 */
$uiTitle = $uiTitle ?? '控制台';
$uiActive = $uiActive ?? '';
$pageScripts = $pageScripts ?? [];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle ?? ($uiTitle . ' · 云岚档案局')) ?></title>
  <meta name="csrf-token" content="<?= e(\App\Support\Csrf::token()) ?>">
  <link rel="icon" href="/ast/logo/logo.ico">
  <link rel="stylesheet" href="/ast/ui/tokens.css">
  <link rel="stylesheet" href="/ast/ui/components.css">
  <link rel="stylesheet" href="/ast/fontawe/css/all.min.css">
  <link rel="stylesheet" href="/ast/ui/console.css">
  <link rel="stylesheet" href="/ast/ui/console-extra.css">
  <script src="/ast/js/jquery-3.3.1.min.js"></script>
</head>
<body class="<?= e($bodyClass ?? 'ui-page') ?>">
  <div class="ui-shell" data-sidebar-open="false">
    <?php view_partial('sidebar-console', ['uiActive' => $uiActive]); ?>
    <div class="ui-shell-backdrop" data-ui-sidebar-backdrop hidden></div>
    <div class="ui-workspace">
      <header class="ui-workspace__head">
        <button class="ui-icon-btn ui-menu-toggle" type="button" data-ui-sidebar-toggle aria-label="打开导航菜单">☰</button>
        <nav class="ui-breadcrumb" aria-label="面包屑" style="margin:0"><li>控制台</li><li><?= e($uiTitle) ?></li></nav>
        <form class="ui-header-search" method="get" action="/console/search.php" role="search">
          <label class="sr-only" for="topbar-search">搜索档案</label>
          <input class="ui-field__control" id="topbar-search" name="q" type="search" placeholder="搜索档案（按 / 聚焦）" data-ui-search aria-label="搜索档案">
        </form>
        <div class="ui-header__actions">
          <button class="ui-icon-btn" type="button" data-ui-theme-toggle aria-label="切换明暗主题" title="切换明暗主题">◐</button>
          <a class="ui-btn ui-btn--sm" href="/console/upload.php">归档文件</a>
        </div>
      </header>
      <main class="ui-workspace__body">
<?= $content ?>
      </main>
    </div>
  </div>
  <footer class="ui-footer">
    <div class="ui-container ui-footer__inner">
      <span class="ui-footer__brand">云岚档案局 · WORKBENCH</span>
      <span>© 2026 · 文件有去处，时间有凭据</span>
    </div>
  </footer>
  <script src="/ast/ui/ui.js"></script>
  <script src="/ast/language.js"></script>
<?php foreach ($pageScripts as $script): ?>
<script src="<?= e($script) ?>"></script>
<?php endforeach; ?>
</body>
</html>
