<?php /** @var array{name:string,contact:string,signature:string} $profile */ ?>
<div class="section-head"><span class="section-head__num">08 — 个人信息</span><h2>馆长署名</h2><span class="section-head__note">PROFILE</span></div>
<div class="dossier dossier--accent" style="max-width:640px">
  <div class="dossier-sheet__head">
    <div><span class="micro-label">PROFILE / 署档</span><h2 style="font-size:20px;margin-top:6px">个人信息</h2></div>
    <div class="seal seal--sm" aria-hidden="true">署名</div>
  </div>
  <p class="ui-muted ui-text-sm" style="margin-top:var(--space-4)">署名会出现在馆内公告与提示中。</p>
  <form method="post" action="callbo.php" class="ui-form ui-stack" style="margin-top:var(--space-5);gap:var(--space-4)">
    <?= csrf_field() ?>
    <div class="ui-field"><label class="ui-field__label" for="nickname">馆长署名</label><input type="text" class="ui-field__control" name="nickname" id="nickname" placeholder="输入署名" value="<?= e($profile['name']) ?>"></div>
    <div class="ui-field"><label class="ui-field__label" for="qq">联系方式</label><input type="text" class="ui-field__control" name="qq" id="qq" placeholder="输入联系方式" value="<?= e($profile['contact']) ?>"></div>
    <div class="ui-field"><label class="ui-field__label" for="text">签名档</label><input type="text" class="ui-field__control" name="grjj" id="text" placeholder="一句话签名" value="<?= e($profile['signature']) ?>"></div>
    <button type="submit" class="ui-btn">保存署名</button>
  </form>
</div>
