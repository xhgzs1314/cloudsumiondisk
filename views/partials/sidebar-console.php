<?php
/** @var string $uiActive */
$uiNav = [
  ['key' => 'overview', 'label' => '概览', 'href' => '/console/pannel.php'],
  ['key' => 'upload', 'label' => '文件管理', 'href' => '/console/upload.php'],
  ['key' => 'search', 'label' => '全文检索', 'href' => '/console/search.php'],
  ['key' => 'shares', 'label' => '分享空间', 'href' => '/console/shares.php'],
  ['key' => 'vips', 'label' => '会员中心', 'href' => '/console/vips.php'],
  ['key' => 'orders', 'label' => '订单记录', 'href' => '/console/orders.php'],
  ['key' => 'traffic', 'label' => '容量与流量', 'href' => '/console/trafficandmore.php'],
  ['key' => 'checkin', 'label' => '每日签到', 'href' => '/console/datechar.php'],
  ['key' => 'trash', 'label' => '回收站', 'href' => '/console/trash.php'],
  ['key' => 'set', 'label' => '账号设置', 'href' => '/console/set.php'],
];
$isOverview = in_array($uiActive ?? '', ['', 'overview'], true);
?>
    <aside class="ui-sidebar" aria-label="控制台导航">
      <a class="ui-sidebar__brand" href="/">
        <span class="ui-brand__mark" aria-hidden="true">岚</span>
        <span>云岚档案局<small class="micro-label" style="display:block;letter-spacing:.14em">WORKBENCH</small></span>
      </a>
      <div class="ui-sidebar__label">卷宗管理</div>
      <ul class="ui-sidebar__group">
<?php foreach ($uiNav as $i => $item): ?>
        <li><a href="<?= e($item['href']) ?>"<?= (($item['key'] === 'overview' && $isOverview) || $uiActive === $item['key']) ? ' class="active" aria-current="page"' : '' ?>><span class="micro-label" style="color:var(--accent)"><?= str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) ?></span><?= e($item['label']) ?></a></li>
<?php endforeach; ?>
      </ul>
      <div class="ui-sidebar__label">馆外</div>
      <ul class="ui-sidebar__group">
        <li><a href="/main/index.php"><span class="micro-label" style="color:var(--accent)">11</span>公共档案室</a></li>
        <li><a href="/api-docs.php"><span class="micro-label" style="color:var(--accent)">12</span>API 文档</a></li>
        <li><a href="/logout.php"><span class="micro-label" style="color:var(--accent)">13</span>离馆</a></li>
      </ul>
    </aside>
