<?php
/**
 * 后台布局（Curator Desk）
 * @var string $content
 * @var string $adminName
 * @var array<int,string> $pageScripts
 */
$adminName = $adminName ?? '管理员';
$pageScripts = $pageScripts ?? [];
$adminProfile = \App\Services\ProfileService::get();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?= e(\App\Support\Csrf::token()) ?>">
<title><?= e($pageTitle ?? '管理后台 · 云岚档案局') ?></title>
<link rel="icon" href="/ast/logo/logo.ico">
<link rel="stylesheet" href="/ast/ui/tokens.css">
<link rel="stylesheet" href="/ast/ui/components.css">
<link rel="stylesheet" href="/ast/ui/admin.css">
<link rel="stylesheet" href="/ast/fontawe/css/all.min.css">
<script src="/ast/js/jquery-3.3.1.min.js"></script>
</head>
<body>
  <div class="lyear-layout-web" data-sidebar-open="false">
    <div class="lyear-layout-container">
      <?php view_partial('sidebar-admin', ['adminProfile' => $adminProfile]); ?>
      <header class="lyear-layout-header">
        <div class="topbar">
          <div class="topbar-left">
            <span class="lyear-aside-toggler" role="button" tabindex="0" aria-label="打开导航" id="admin-menu-toggle"><span></span><span></span><span></span></span>
            <span class="navbar-page-title">馆长工作台</span>
          </div>
          <ul class="topbar-right">
            <li><button class="ui-icon-btn" type="button" data-ui-theme-toggle aria-label="切换明暗主题" title="切换明暗主题">◐</button></li>
            <li class="dropdown-profile">
              <a href="javascript:void(0)" aria-label="账户菜单"><span class="ui-avatar" aria-hidden="true"><?= e(mb_substr($adminName, 0, 1, 'UTF-8')) ?></span><span style="margin-left:8px"><?= e($adminName) ?></span></a>
              <ul class="dropdown-menu">
                <li><a href="cdxl.php">个人信息</a></li>
                <li><a href="gapwp.php">修改密码</a></li>
                <li class="divider"></li>
                <li><a href="logout.php">退出登录</a></li>
              </ul>
            </li>
          </ul>
        </div>
      </header>
      <main class="lyear-layout-content">
<?= $content ?>
      </main>
    </div>
  </div>
  <script>
    (function () {
      var toggle = document.getElementById('admin-menu-toggle');
      var shell = document.querySelector('.lyear-layout-web');
      if (toggle && shell) toggle.addEventListener('click', function () {
        shell.setAttribute('data-sidebar-open', shell.getAttribute('data-sidebar-open') === 'true' ? 'false' : 'true');
      });
    })();
  </script>
  <script src="/ast/ui/ui.js"></script>
<?php foreach ($pageScripts as $script): ?>
<script src="<?= e($script) ?>"></script>
<?php endforeach; ?>
</body>
</html>
