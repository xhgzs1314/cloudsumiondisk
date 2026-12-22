<?php
/** @var array<string,mixed> $pageData @var string $encToken @var string $error */
?>
  <main class="ui-main ui-container">
    <div class="auth-split">
      <aside class="auth-split__aside share-gate-aside" style="--share-bkg:url('<?= e($pageData['bkg1']) ?>')">
        <span class="eyebrow" style="color:var(--accent)">DELIVERY / 交付处</span>
        <h2>一份档案，<br>只交给持有凭证的人。</h2>
        <p>这份分享空间由档案主人设置了交付凭证。输入凭证后即可查阅清单、取阅文件与阅读公告。</p>
        <div class="dossier-sheet" style="margin-top:var(--space-6)">
          <div class="dossier-sheet__head">
            <div><span class="micro-label">DELIVERY NOTE</span><h3 style="margin-top:6px;font-size:16px"><?= e($pageData['head']) ?></h3></div>
            <div class="seal seal--sm" aria-hidden="true">待验</div>
          </div>
          <div class="dossier-sheet__foot"><div class="barcode" aria-hidden="true"></div><span class="micro-label">VERIFY TO OPEN</span></div>
        </div>
      </aside>
      <div class="auth-split__panel">
        <div class="dossier dossier--accent" style="width:min(100%,420px)">
          <span class="micro-label">VERIFICATION / 验证</span>
          <h2 style="font-size:22px;margin:8px 0 6px">查验凭证</h2>
          <p class="ui-muted ui-text-sm" style="margin-bottom:var(--space-6)">凭证由分享者提供，区分大小写。<?php if (trim((string)($pageData['password_hint'] ?? '')) !== ''): ?><?= e($pageData['password_hint']) ?><?php endif; ?></p>
          <form method="POST" class="ui-form" id="share-auth-form" action="/share/<?= e($encToken) ?>">
            <?= csrf_field() ?>
            <div class="ui-field">
              <label class="ui-field__label" for="auth_code">交付凭证<span class="ui-field__required">*</span></label>
              <input class="ui-field__control" type="text" id="auth_code" name="auth_code" placeholder="请输入凭证" autocomplete="off" required>
              <div class="ui-field__error" role="alert"><?= e($error ?? '') ?></div>
            </div>
            <input type="hidden" name="auth_account" value="<?= e($encToken) ?>">
            <button class="ui-btn ui-btn--block" type="submit">查验并进入</button>
          </form>
        </div>
      </div>
    </div>
  </main>
  <script>
    document.getElementById('share-auth-form').addEventListener('submit', function (e) {
      var input = document.getElementById('auth_code');
      if (!input.value.trim()) { e.preventDefault(); UI.fieldError(input, '请输入交付凭证'); }
    });
  </script>
