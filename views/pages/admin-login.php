<?php
/** @var bool $imapPlugin @var string $xFeaks @var string $smtpUser */
?>
  <main class="ui-main ui-container">
    <div class="auth-split">
      <aside class="auth-split__aside">
        <span class="eyebrow" style="color:var(--accent)">CURATOR / 馆长通道</span>
        <h2>管理一座档案局，<br>先出示馆长凭证。</h2>
        <p>此处管理用户、卷宗、兑换码与支付配置。所有操作留痕，请谨慎使用。</p>
        <div class="dossier-sheet" style="margin-top:var(--space-6)">
          <div class="dossier-sheet__head"><div><span class="micro-label">AUTHORITY / 权限</span><h3 style="margin-top:6px;font-size:16px">馆长席位</h3></div><div class="seal seal--sm" aria-hidden="true">馆长</div></div>
          <div class="dossier-sheet__foot"><div class="barcode" aria-hidden="true"></div><span class="micro-label">ADMIN ONLY</span></div>
        </div>
      </aside>
      <div class="auth-split__panel">
        <div class="dossier dossier--accent" style="width:min(100%,420px)">
          <span class="micro-label">AUTHENTICATION / 验证</span>
          <h1 style="font-size:26px;margin:8px 0 4px">馆长登录</h1>
          <p class="ui-muted ui-text-sm" style="margin-bottom:var(--space-5)">请使用管理账号登录。</p>
          <div class="ui-tabs" role="tablist" aria-label="登录方式">
            <button class="ui-tab active tab-item" type="button" role="tab" aria-selected="true" data-tab="password">账号登录</button>
            <?php if (!empty($imapPlugin)): ?>
            <button class="ui-tab tab-item" type="button" role="tab" aria-selected="false" data-tab="phone">邮箱验证</button>
            <?php endif; ?>
          </div>
          <div class="login-form">
            <div class="form-group password active ui-stack" style="gap:var(--space-4)">
              <div class="ui-field"><label class="ui-field__label" for="username">用户名</label><input class="ui-field__control" type="text" id="username" placeholder="请输入管理员用户名" autocomplete="username"></div>
              <div class="ui-field"><label class="ui-field__label" for="password">密码</label><input class="ui-field__control" type="password" id="password" placeholder="请输入密码" autocomplete="current-password"></div>
              <button class="ui-btn ui-btn--block" type="button" id="check-passauth">登录</button>
            </div>
            <div class="form-group email ui-stack" style="gap:var(--space-4)">
              <div class="ui-alert ui-alert--warning">
                <div>
                  <strong>邮箱验证 · <span id="expirationdate">30s</span></strong>
                  <p class="ui-text-sm" style="margin-top:6px">验证口令每分钟更新，请在有效期内完成验证。</p>
                  <p class="ui-text-sm" style="margin-top:6px">验证口令：<code id="feaksnewcon"><?= e($xFeaks ?? '') ?></code></p>
                </div>
              </div>
              <button class="ui-btn ui-btn--block" type="button" id="check-mailauth">验证</button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </main>
  <script src="/ast/sweetalert/sweetalert2.all.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const url = new URL(window.location.href);
      const messages = {
        'ok': '验证成功，请使用账号登录。',
        'too many attempts': '尝试次数过多，请稍后再试。',
        'Username or password is empty.': '请输入账号和密码。',
        'Username or password is incorrect.': '账号或密码不正确。',
        'IMAP extension is not enabled': '邮箱验证暂不可用，请使用账号登录。',
        'Unable to connect to mail server': '邮箱验证暂不可用，请稍后重试。',
        'No eligible messages were found': '未收到验证邮件，请稍后重试。',
        'Validation failed': '验证未通过，请重新获取口令。',
        'Verification successful': '验证成功，请使用账号登录。'
      };
      if (url.searchParams.has('message')) {
        const message = url.searchParams.get('message');
        if (message === 'ok') {
          Swal.fire('提示', messages['ok'], 'success');
        } else {
          Swal.fire('提示', messages[message] || '登录未完成，请重试。', 'error');
        }
      } else if (!<?= !empty($imapPlugin) ? 'true' : 'false' ?>) {
        Swal.fire('提示', '邮箱验证暂不可用，请使用账号登录。', 'info');
      }
      const tabs = document.querySelectorAll('.tab-item');
      const passwordForm = document.querySelector('.password');
      const emailForm = document.querySelector('.email');
      if (emailForm) emailForm.style.display = 'none';
      tabs.forEach(tab => {
        tab.addEventListener('click', () => {
          tabs.forEach(t => t.classList.remove('active'));
          tab.classList.add('active');
          if (tab.dataset.tab === 'password') {
            passwordForm.classList.add('active');
            passwordForm.style.display = '';
            emailForm.classList.remove('active');
            emailForm.style.display = 'none';
          } else {
            passwordForm.classList.remove('active');
            passwordForm.style.display = 'none';
            emailForm.classList.add('active');
            emailForm.style.display = '';
          }
        });
      });
    });
  </script>
  <script>
    function subimt_request(url, data) {
      const form = document.createElement('form');
      form.setAttribute('method', 'POST');
      form.setAttribute('action', url);
      form.setAttribute('style', 'display:none;');
      for (const key in data) {
        const input = document.createElement('input');
        input.setAttribute('type', 'hidden');
        input.setAttribute('name', key);
        input.setAttribute('value', data[key]);
        form.appendChild(input);
      }
      document.body.appendChild(form);
      form.submit();
    }
    document.getElementById('check-mailauth').addEventListener('click', function() {
      subimt_request('login.php', { 'type': 'mail' });
    });
    document.getElementById('check-passauth').addEventListener('click', function() {
      subimt_request('login.php', {
        'type': 'pass',
        'username': document.getElementById('username').value,
        'password': document.getElementById('password').value
      });
    });
  </script>
  <script>
    let lastMinute = -1;
    function updatetimeexpr() {
      const now = new Date();
      const currentMinute = now.getMinutes();
      const currentSeconds = now.getSeconds();
      const remainingSeconds = 60 - currentSeconds;
      const el = document.getElementById('expirationdate');
      if (el) el.textContent = `${remainingSeconds}`;
      if (currentMinute !== lastMinute && currentSeconds === 0) {
        lastMinute = currentMinute;
        const codeEl = document.getElementById('feaksnewcon');
        if (codeEl) codeEl.textContent = '口令已更新，请刷新页面';
      }
    }
    setInterval(updatetimeexpr, 1000);
    updatetimeexpr();
  </script>
