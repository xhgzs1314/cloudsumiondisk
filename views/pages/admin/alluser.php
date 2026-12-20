<?php
/** @var string $s @var array<int,array<string,mixed>> $rows @var string $csrfToken */
?>
<div class="section-head"><span class="section-head__num">04 — 用户管理</span><h2>用户管理</h2><span class="section-head__note">USERS</span></div>
<div class="dossier dossier--accent">
  <nav class="admin-tabs" aria-label="分区">
    <a href="?s=allusers" class="<?= $s === 'allusers' ? 'active' : '' ?>">用户列表</a>
    <a href="?s=newu" class="<?= $s === 'newu' ? 'active' : '' ?>">新增用户</a>
  </nav>
<?php if ($s === 'newu'): ?>
  <section class="ui-stack" aria-label="新增用户">
    <div class="section-head"><span class="section-head__num">NEW USER</span><h2>新增用户</h2></div>
    <div class="dossier dossier--accent" style="max-width:720px">
      <div class="dossier-sheet__head"><div><span class="micro-label">CREATE / 建档</span><h2 style="font-size:20px;margin-top:6px">建立读者档案</h2></div><div class="seal seal--sm" aria-hidden="true">建档</div></div>
      <form action="user/insert/index.php" method="post" class="ui-form ui-form-grid" style="margin-top:var(--space-5)">
        <?= csrf_field() ?>
        <div class="ui-field"><label class="ui-field__label" for="new-username">用户名</label><input class="ui-field__control" type="text" name="username" id="new-username" placeholder="请输入用户名" required></div>
        <div class="ui-field"><label class="ui-field__label" for="new-password">密码</label><input class="ui-field__control" type="password" name="password" id="new-password" placeholder="请输入密码" required></div>
        <div class="ui-field"><label class="ui-field__label" for="new-mail">绑定邮箱</label><input class="ui-field__control" type="email" name="bdmail" id="new-mail" placeholder="请输入邮箱"></div>
        <div class="ui-field"><label class="ui-field__label" for="new-vip">VIP 日期</label><input class="ui-field__control" type="text" name="vip" id="new-vip" placeholder="1970-01-01 00:00:00"></div>
        <div class="ui-field"><label class="ui-field__label" for="new-capacity">容量（GB）</label><input class="ui-field__control" type="number" step="any" name="capacity" id="new-capacity" placeholder="容量"></div>
        <div class="ui-field"><label class="ui-field__label" for="new-rate">流量（GB）</label><input class="ui-field__control" type="number" step="any" name="rate" id="new-rate" placeholder="流量"></div>
        <div class="ui-field"><label class="ui-field__label" for="new-capacityed">已用容量</label><input class="ui-field__control" type="number" step="any" name="capacityed" id="new-capacityed" placeholder="已用容量"></div>
        <div class="ui-field"><label class="ui-field__label" for="new-rated">已用流量</label><input class="ui-field__control" type="number" step="any" name="rated" id="new-rated" placeholder="已用流量"></div>
        <div class="ui-row" style="grid-column:1/-1"><button class="ui-btn" type="submit">建立档案</button><button class="ui-btn ui-btn--ghost" type="reset">重置</button></div>
      </form>
    </div>
  </section>
<?php else: ?>
  <section class="ui-stack" aria-label="用户列表">
    <div class="section-head"><span class="section-head__num">USERS</span><h2>用户列表</h2><span class="section-head__note">共 <?= count($rows) ?> 人</span></div>
    <div class="dossier dossier--accent">
      <div class="ui-table-wrap">
        <table class="ui-table">
          <thead><tr><th>用户 ID</th><th>名称</th><th>邮箱</th><th>容量</th><th>流量</th><th>已用容量</th><th>已用流量</th><th>身份</th></tr></thead>
          <tbody>
            <?php if (empty($rows)): ?>
              <tr class="ui-table__empty"><td colspan="8"><div class="ui-state"><div class="ui-state__title">暂无用户</div><div class="ui-state__desc">新增用户后会在此列出。</div></div></td></tr>
            <?php else: foreach ($rows as $x): $isVip = strtotime((string)$x['vip']) > time(); ?>
              <tr>
                <td class="ui-text-sm"><?= e($x['id']) ?></td>
                <td><strong><?= e($x['username']) ?></strong></td>
                <td class="ui-muted ui-text-sm"><?= e($x['bdmail']) ?></td>
                <td><?= e($x['capacity']) ?> GB</td>
                <td><?= e($x['rate']) ?> GB</td>
                <td><?= e($x['capacityed']) ?> GB</td>
                <td><?= e($x['rated']) ?> GB</td>
                <td><span class="ui-badge <?= $isVip ? 'ui-badge--success' : '' ?>"><?= $isVip ? 'VIP' : '标准' ?></span></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="dossier">
      <div class="dossier-sheet__head"><div><span class="micro-label">ACTION / 操作</span><h2 style="font-size:20px;margin-top:6px">移除用户</h2></div></div>
      <form class="ui-form ui-row" data-admin-action="user/delete/index.php" style="margin-top:var(--space-4)">
        <?= csrf_field() ?>
        <label class="ui-field__label" for="remove-user-id">用户 ID</label>
        <input class="ui-field__control" style="max-width:260px" id="remove-user-id" name="userid" required placeholder="输入要移除的用户 ID">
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
