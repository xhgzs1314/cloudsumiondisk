<?php
/**
 * 公共布局：落地页 / 首页 / 认证 / 分享 / 错误页 / 安装 / 结果页
 * @var string $content
 * @var string $pageTitle
 * @var array<int,string> $pageScripts
 */
$pageTitle = $pageTitle ?? '云岚档案局';
$bodyClass = $bodyClass ?? 'ui-page';
$pageScripts = $pageScripts ?? [];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?></title>
  <meta name="description" content="云岚档案局：把文件归档、流转、交付，给重要资料一个不会弄丢的地方。">
  <link rel="icon" href="/ast/logo/logo.ico">
  <link rel="stylesheet" href="/ast/ui/tokens.css">
  <link rel="stylesheet" href="/ast/ui/components.css">
<?php foreach (($pageCss ?? []) as $css): ?>
  <link rel="stylesheet" href="<?= e($css) ?>">
<?php endforeach; ?>
</head>
<body class="<?= e($bodyClass) ?>">
<?php view_partial('header', [
    'brandName' => $brandName ?? '云岚档案局',
    'brandSub' => $brandSub ?? '',
    'navLinks' => $navLinks ?? [],
    'headerHtml' => $headerHtml ?? '',
]); ?>
<?= $content ?>
<?php view_partial('footer', ['footerBrand' => $footerBrand ?? '云岚档案局']); ?>
<script src="/ast/ui/ui.js"></script>
<?php foreach ($pageScripts as $script): ?>
<script src="<?= e($script) ?>"></script>
<?php endforeach; ?>
</body>
</html>
