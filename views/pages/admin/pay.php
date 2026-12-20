<?php
/** @var string $s @var array<int,array<string,mixed>> $rows @var array{site:string,pid:string,key:string} $paymentConfig @var string $csrfToken */
?>
<div class="section-head"><span class="section-head__num">06 — 支付订单</span><h2>支付订单</h2><span class="section-head__note">ORDERS</span></div>
<div class="dossier dossier--accent">
  <nav class="admin-tabs" aria-label="分区">
    <a href="?s=order" class="<?= $s === 'order' ? 'active' : '' ?>">订单列表</a>
    <a href="?s=yzfpz" class="<?= $s === 'yzfpz' ? 'active' : '' ?>">支付配置</a>
  </nav>
<?php if ($s === 'yzfpz'): ?>
  <section class="ui-stack" aria-label="支付配置">
    <div class="section-head"><span class="section-head__num">PAYMENT</span><h2>支付配置</h2></div>
    <form action="pay/callupdate/yzf.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <div class="ui-field"><label class="ui-field__label" for="yzfym">易支付站点</label><input class="ui-field__control" type="text" id="yzfym" name="title" value="<?= e($paymentConfig['site']) ?>" placeholder="易支付站点(协议+域名+/)"></div>
      <div class="ui-field"><label class="ui-field__label" for="yzfid">易支付ID</label><input class="ui-field__control" type="text" id="yzfid" name="zygg" value="<?= e($paymentConfig['pid']) ?>" placeholder="易支付商户ID"></div>
      <div class="ui-field"><label class="ui-field__label" for="yzfkey">易支付Key</label><input class="ui-field__control" type="text" id="yzfkey" name="copyright" value="<?= e($paymentConfig['key']) ?>" placeholder="易支付商户Key"></div>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
  </section>
<?php else: ?>
  <section class="ui-stack" aria-label="订单列表">
    <div class="section-head"><span class="section-head__num">ORDERS</span><h2>订单列表</h2><span class="section-head__note">共 <?= count($rows) ?> 笔</span></div>
    <div class="dossier dossier--accent">
      <div class="ui-table-wrap">
        <table class="ui-table">
          <thead><tr><th>订单号</th><th>项目</th><th>通道</th><th>状态</th><th>完成时间</th></tr></thead>
          <tbody>
            <?php if (empty($rows)): ?>
              <tr class="ui-table__empty"><td colspan="5"><div class="ui-state"><div class="ui-state__title">暂无订单</div></div></td></tr>
            <?php else: foreach ($rows as $x): ?>
              <tr><td><strong class="ui-text-sm"><?= e($x['orders']) ?></strong></td><td><?= e($x['order_name']) ?></td><td><span class="ui-badge"><?= e($x['callway']) ?></span></td><td><?= e($x['status'] ?? 'paid') ?></td><td class="ui-muted ui-text-sm ui-nowrap"><?= e($x['finishtime']) ?></td></tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
<?php endif; ?>
</div>
