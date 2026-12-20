<?php
/** @var string $s @var array<int,array<string,mixed>> $rows @var string $csrfToken */
?>
<div class="section-head"><span class="section-head__num">05 — 兑换码</span><h2>兑换码管理</h2><span class="section-head__note">CDK</span></div>
<div class="dossier dossier--accent">
  <nav class="admin-tabs" aria-label="分区">
    <a href="?s=allcdk" class="<?= $s === 'allcdk' ? 'active' : '' ?>">兑换码列表</a>
    <a href="?s=newcdk" class="<?= $s === 'newcdk' ? 'active' : '' ?>">新增兑换码</a>
  </nav>
<?php if ($s === 'newcdk'): ?>
  <section class="ui-stack" aria-label="新增兑换码">
    <div class="section-head"><span class="section-head__num">NEW CDK</span><h2>新增兑换码</h2></div>
    <div class="dossier dossier--accent" style="max-width:640px">
      <div class="dossier-sheet__head"><div><span class="micro-label">ISSUE / 签发</span><h2 style="font-size:20px;margin-top:6px">签发兑换码</h2></div><div class="seal seal--sm" aria-hidden="true">签发</div></div>
      <form action="cdk/insert/index.php" method="post" class="ui-form ui-form-grid" style="margin-top:var(--space-5)">
        <?= csrf_field() ?>
        <div class="ui-field"><label class="ui-field__label" for="new-cdk">兑换码</label><input class="ui-field__control" type="text" name="cdk" id="new-cdk" placeholder="请输入兑换码" required></div>
        <div class="ui-field"><label class="ui-field__label" for="new-canuse">可用次数</label><input class="ui-field__control" type="number" name="canuse" id="new-canuse" placeholder="可用次数" required></div>
        <div class="ui-field"><label class="ui-field__label" for="new-vips">会员时长（小时）</label><input class="ui-field__control" type="number" name="vips" id="new-vips" placeholder="可兑换时长" required></div>
        <div class="ui-field"><label class="ui-field__label" for="new-words">备注</label><input class="ui-field__control" type="text" name="words" id="new-words" placeholder="备注"></div>
        <div class="ui-row" style="grid-column:1/-1"><button class="ui-btn" type="submit">立即签发</button><button class="ui-btn ui-btn--ghost" type="reset">重置</button></div>
      </form>
    </div>
  </section>
<?php else: ?>
  <section class="ui-stack" aria-label="兑换码列表">
    <div class="section-head"><span class="section-head__num">CDK</span><h2>兑换码列表</h2><span class="section-head__note">共 <?= count($rows) ?> 枚</span></div>
    <div class="dossier dossier--accent">
      <div class="ui-table-wrap">
        <table class="ui-table">
          <thead><tr><th>兑换码</th><th>已用</th><th>可用</th><th>会员时长</th><th>备注</th></tr></thead>
          <tbody>
            <?php if (empty($rows)): ?>
              <tr class="ui-table__empty"><td colspan="5"><div class="ui-state"><div class="ui-state__title">暂无兑换码</div></div></td></tr>
            <?php else: foreach ($rows as $x): ?>
              <tr><td><strong class="ui-text-sm"><?= e($x['cdk']) ?></strong></td><td><?= (int)$x['used'] ?></td><td><?= (int)$x['canuse'] ?></td><td><?= (int)$x['vips'] ?> 小时</td><td class="ui-muted ui-text-sm"><?= e($x['words']) ?></td></tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="dossier">
      <div class="dossier-sheet__head"><div><span class="micro-label">ACTION / 操作</span><h2 style="font-size:20px;margin-top:6px">移除兑换码</h2></div></div>
      <form class="ui-form ui-row" data-admin-action="cdk/delete/index.php" style="margin-top:var(--space-4)">
        <?= csrf_field() ?>
        <label class="ui-field__label" for="remove-cdk">兑换码</label>
        <input class="ui-field__control" style="max-width:260px" id="remove-cdk" name="cdkid" required placeholder="输入兑换码">
        <button class="ui-btn ui-btn--danger" type="submit">移除</button>
      </form>
    </div>
  </section>
<?php endif; ?>
</div>
<script>
  window.__CSRF_TOKEN__ = <?= json_encode($csrfToken) ?>;
  document.querySelectorAll('[data-admin-action]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var data = Object.fromEntries(new FormData(form));
      fetch(form.dataset.adminAction, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(data) })
        .then(function (r) { return r.json(); })
        .then(function (res) { UI.toast(res.message || (res.code === 0 ? '操作成功' : '操作失败'), res.code === 0 ? 'success' : 'error'); if (res.code === 0) setTimeout(function () { location.reload(); }, 600); })
        .catch(function () { UI.toast('请求失败', 'error'); });
    });
  });
</script>
