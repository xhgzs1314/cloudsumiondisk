<?php
/** @var string $s @var array<int,array<string,mixed>> $rows @var string $csrfToken */
?>
<div class="section-head"><span class="section-head__num">03 — 文件管理</span><h2>文件管理</h2><span class="section-head__note">FILES</span></div>
<div class="dossier dossier--accent">
  <nav class="admin-tabs" aria-label="分区">
    <a href="?s=allfiles" class="<?= $s === 'allfiles' ? 'active' : '' ?>">文件总览</a>
    <a href="?s=report" class="<?= $s === 'report' ? 'active' : '' ?>">用户举报</a>
  </nav>
<?php if ($s === 'allfiles'): ?>
  <section class="ui-stack" aria-label="文件总览">
    <div class="section-head"><span class="section-head__num">FILES</span><h2>文件总览</h2><span class="section-head__note">共 <?= count($rows) ?> 条</span></div>
    <div class="dossier dossier--accent">
      <div class="ui-table-wrap">
        <table class="ui-table">
          <thead><tr><th>档案名称</th><th>归属</th><th>提取码</th><th>体积</th><th>调阅</th><th>归档时间</th></tr></thead>
          <tbody>
            <?php if (empty($rows)): ?>
              <tr class="ui-table__empty"><td colspan="6"><div class="ui-state"><div class="ui-state__title">暂无文件</div></div></td></tr>
            <?php else: foreach ($rows as $x): ?>
              <tr>
                <td><strong><?= e($x['names']) ?></strong><div class="file-cell__meta"><?= e($x['id']) ?></div></td>
                <td class="ui-muted ui-text-sm"><?= e($x['froms']) ?></td>
                <td class="ui-text-sm"><?= e($x['pwd'] ?: '—') ?></td>
                <td><?= e(number_format((float)$x['sizes'], 2)) ?> MB</td>
                <td><?= (int)$x['numd'] ?> 次</td>
                <td class="ui-muted ui-text-sm ui-nowrap"><?= e($x['timei']) ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
<?php else: ?>
  <section class="ui-stack" aria-label="用户举报">
    <div class="section-head"><span class="section-head__num">REPORTS</span><h2>用户举报</h2><span class="section-head__note">共 <?= count($rows) ?> 条</span></div>
    <div class="dossier dossier--accent">
      <div class="ui-table-wrap">
        <table class="ui-table">
          <thead><tr><th>编号</th><th>文件</th><th>理由</th><th>举报人</th><th>被举报人</th><th>时间</th></tr></thead>
          <tbody>
            <?php if (empty($rows)): ?>
              <tr class="ui-table__empty"><td colspan="6"><div class="ui-state"><div class="ui-state__title">暂无举报</div></div></td></tr>
            <?php else: foreach ($rows as $x): ?>
              <tr>
                <td class="ui-text-sm"><?= e($x['id']) ?></td>
                <td><?= e($x['filename']) ?></td>
                <td class="ui-muted ui-text-sm"><?= e($x['reason']) ?></td>
                <td><?= e($x['userid']) ?></td>
                <td><?= e($x['beuserid']) ?></td>
                <td class="ui-muted ui-text-sm ui-nowrap"><?= e($x['timei']) ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="dossier">
      <div class="dossier-sheet__head"><div><span class="micro-label">ACTION / 操作</span><h2 style="font-size:20px;margin-top:6px">移除举报</h2></div></div>
      <form class="ui-form ui-row" data-admin-action="files/delete/report.php" style="margin-top:var(--space-4)">
        <?= csrf_field() ?>
        <label class="ui-field__label" for="remove-report-id">举报编号</label>
        <input class="ui-field__control" style="max-width:260px" id="remove-report-id" name="reportid" required placeholder="输入举报编号">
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
