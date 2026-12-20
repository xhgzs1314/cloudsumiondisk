<div class="section-head"><span class="section-head__num">07 — 安全</span><h2>修改馆长密码</h2><span class="section-head__note">SECURITY</span></div>
<div class="dossier dossier--accent" style="max-width:520px">
  <div class="dossier-sheet__head"><div><span class="micro-label">CREDENTIAL / 凭证</span><h2 style="font-size:20px;margin-top:6px">更新登录密码</h2></div><div class="seal seal--sm" aria-hidden="true">保密</div></div>
  <form action="callpasswordupdate.php" method="post" class="ui-form ui-stack" style="margin-top:var(--space-5);gap:var(--space-4)">
    <?= csrf_field() ?>
    <div class="ui-field"><label class="ui-field__label" for="pawoxg">新密码（妥善保管）</label><input type="password" class="ui-field__control" id="pawoxg" name="password" placeholder="请输入新的密码（至少 6 位）" required></div>
    <button type="submit" class="ui-btn">确认修改</button>
  </form>
</div>
