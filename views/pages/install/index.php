  <main class="ui-main ui-container">
    <div class="ui-card ui-auth-card" style="text-align:center">
      <div class="seal" style="margin:0 auto var(--space-5)" aria-hidden="true">建馆</div>
      <span class="eyebrow">SETUP / 建馆</span><h1 style="font-size:26px;margin-top:8px">建馆向导</h1>
      <p class="ui-muted" style="margin:12px 0 24px">欢迎使用 CloudSumionDisk，点击下方按钮开始安装。</p>
      <div class="ui-progress" style="margin-bottom:24px"><span id="install-progress" style="width:0"></span></div>
      <button class="ui-btn ui-btn--block" type="button" id="installBtn">开始安装</button>
      <p class="ui-muted ui-text-sm" id="status" role="status" style="margin-top:16px"></p>
    </div>
  </main>
  <script>
    document.getElementById('installBtn').addEventListener('click', function () {
      var btn = this;
      var status = document.getElementById('status');
      var bar = document.getElementById('install-progress');
      btn.disabled = true;
      var progress = 0;
      var steps = ['环境检测中…', '环境正常…', '初始化…', '现在完成预检…'];
      status.textContent = '预检…';
      var timer = setInterval(function () {
        progress += Math.random() * 20;
        if (progress >= 100) {
          clearInterval(timer);
          bar.style.width = '100%';
          status.textContent = '预检完成，正在跳转…';
          setTimeout(function () { location.href = 'install.php'; }, 700);
        } else {
          bar.style.width = progress + '%';
          status.textContent = steps[Math.min(steps.length - 1, Math.floor(progress / 25))];
        }
      }, 260);
    });
  </script>
