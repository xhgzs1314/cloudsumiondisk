<?php /** @var bool $isValid */ ?>
  <main class="ui-main ui-container ui-stack">
    <div class="section-head"><span class="section-head__num">00 — 建馆</span><h2>安装向导</h2><span class="section-head__note">SETUP / ARCHIVE</span></div>
    <div class="steps dossier" style="display:flex;gap:var(--space-4);flex-wrap:wrap;padding:var(--space-4)">
      <span class="step active ui-badge">01 阅读须知</span>
      <span class="step ui-badge">02 数据库配置</span>
      <span class="step ui-badge">03 建馆完成</span>
    </div>

    <div id="step1" class="step-content active" style="display: block;">
      <section class="dossier dossier--accent">
        <div class="dossier-sheet__head"><div><span class="micro-label">NOTICE / 须知</span><h2 style="font-size:20px;margin-top:6px">开始之前</h2></div><div class="seal seal--sm" aria-hidden="true">须知</div></div>
        <div class="ui-stack" style="margin-top:var(--space-5)">
          <div class="ui-alert ui-alert--warning"><div><strong>环境要求</strong><div class="ui-muted ui-text-sm" style="margin-top:4px">PHP ≥ 8.0 · MySQL ≥ 5.7 · Redis 扩展已启用。</div></div></div>
          <p class="ui-muted">本程序受版权保护，未经授权不得复制或分发。继续安装即表示你同意相关使用条款。</p>
          <p class="ui-text-xs ui-muted">安装目录在完成后应移除，避免被重复访问。</p>
          <?php if ($isValid): ?>
            <button class="ui-btn" type="button" onclick="showStep(2)">我已阅读并同意</button>
          <?php else: ?>
            <div class="ui-alert ui-alert--error"><div><strong>环境检查未通过</strong><div class="ui-muted ui-text-sm" style="margin-top:4px">请满足上述条件后重新访问本页。</div></div></div>
          <?php endif; ?>
        </div>
      </section>
    </div>

    <div id="step2" class="step-content" style="display: none;">
      <section class="dossier dossier--accent">
        <div class="dossier-sheet__head"><div><span class="micro-label">DATABASE / 数据库</span><h2 style="font-size:20px;margin-top:6px">连接设置</h2></div></div>
        <form id="step2Form" class="ui-form" style="margin-top:var(--space-5)">
          <div class="ui-form-grid">
            <div class="ui-field"><label class="ui-field__label" for="dbHost">主机地址</label><input class="ui-field__control" type="text" id="dbHost" name="dbHost" value="localhost" required></div>
            <div class="ui-field"><label class="ui-field__label" for="dbName">数据库名</label><input class="ui-field__control" type="text" id="dbName" name="dbName" required></div>
            <div class="ui-field"><label class="ui-field__label" for="dbUsername">用户名</label><input class="ui-field__control" type="text" id="dbUsername" name="dbUsername" required></div>
            <div class="ui-field"><label class="ui-field__label" for="dbPassword">密码</label><input class="ui-field__control" type="password" id="dbPassword" name="dbPassword" required></div>
          </div>
          <div class="ui-row" style="margin-top:var(--space-6)"><button class="ui-btn" type="button" onclick="nextStep(2)">正式安装</button><span class="ui-muted ui-text-sm">下一步将创建管理员账号。</span></div>
        </form>
      </section>
    </div>

    <div id="step3" class="step-content" style="display: none;">
      <section class="dossier dossier--accent">
        <div class="dossier-sheet__head"><div><span class="micro-label">COMPLETE / 完成</span><h2 style="font-size:20px;margin-top:6px">建馆完成</h2></div><div class="seal seal--sm" aria-hidden="true">已成</div></div>
        <p class="ui-muted" style="margin-top:var(--space-5)">档案局已就绪。请删除 install 目录后开始使用。</p>
        <button class="ui-btn" type="button" id="getstarted_btn" style="margin-top:var(--space-5)">进入档案局</button>
      </section>
    </div>
  </main>
  <script>
    function showStep(step) {
      const steps = document.querySelectorAll('.step-content');
      const stepNavs = document.querySelectorAll('.steps .step');
      steps.forEach(stepEl => stepEl.classList.remove('active'));
      stepNavs.forEach((stepNav, index) => {
        stepNav.classList.remove('active', 'disabled');
        if (index < step) stepNav.classList.add('active');
        else stepNav.classList.add('disabled');
      });
      setTimeout(() => {
        const prev = document.getElementById('step' + (step - 1));
        if (prev) prev.remove();
        const currentStep = document.getElementById('step' + step);
        currentStep.classList.add('active');
        currentStep.style.display = 'block';
      }, 750);
    }

    function nextStep(step) {
      var xhr = new XMLHttpRequest();
      var dbHost = document.getElementById('dbHost').value;
      var dbName = document.getElementById('dbName').value;
      var dbUsername = document.getElementById('dbUsername').value;
      var dbPassword = document.getElementById('dbPassword').value;
      if (dbHost === '' || dbName === '' || dbUsername === '' || dbPassword === '') {
        Swal.fire('Error', 'Please fill in all the fields', 'error');
        return;
      }
      Swal.fire({
        title: 'Create an administrator account',
        html: '<input id="adminAccountName" style="width:90%" class="swal2-input" placeholder="Administrator account name">'
          + '<input id="adminAccountPassword" style="width:90%" class="swal2-input" placeholder="Administrator account password">'
          + '<input id="backgroundloginaddress" style="width:90%" class="swal2-input" placeholder="Bkg login addr(admin)">'
          + '<input id="redis_ip" style="width:90%" class="swal2-input" value="127.0.0.1" placeholder="Redis ip">'
          + '<input id="redis_port" style="width:90%" class="swal2-input" value="6379" placeholder="Redis Port">'
          + '<input id="redis_password" style="width:90%" class="swal2-input" placeholder="Redis password">',
        showCancelButton: true,
        confirmButtonText: 'determine',
        cancelButtonText: 'Cancel',
        preConfirm: () => {
          const accountName = document.getElementById('adminAccountName').value;
          const accountPassword = document.getElementById('adminAccountPassword').value;
          const backgroundloginaddress = document.getElementById('backgroundloginaddress').value;
          const redis_ip = document.getElementById('redis_ip').value;
          const redis_port = document.getElementById('redis_port').value;
          let redis_password = document.getElementById('redis_password').value;
          if (!accountName || !accountPassword || !backgroundloginaddress || !redis_ip || !redis_port) {
            Swal.showValidationMessage('Please fill in both fields');
          }
          if (redis_password === null || redis_password === '') redis_password = 'null';
          return { accountName, accountPassword, backgroundloginaddress, redis_ip, redis_port, redis_password };
        }
      }).then((result) => {
        if (!result.isConfirmed) return;
        const accountName = result.value.accountName;
        const accountPassword = result.value.accountPassword;
        const bkgloginaddress = result.value.backgroundloginaddress;
        const redis_ip = result.value.redis_ip;
        const redis_port = result.value.redis_port;
        const redis_password = result.value.redis_password;
        xhr.open('POST', 'call.php', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.onreadystatechange = function () {
          if (xhr.readyState !== 4) return;
          if (xhr.status === 200) {
            if (xhr.responseText.includes('success')) {
              showStep(3);
              Swal.fire('Success', 'Installation completed successfully!', 'success');
              document.getElementById('getstarted_btn').addEventListener('click', function () {
                location.href = './pz.php?bklogin=' + encodeURIComponent(bkgloginaddress) + '&redis_ip=' + encodeURIComponent(redis_ip) + '&redis_port=' + encodeURIComponent(redis_port) + '&redis_password=' + encodeURIComponent(redis_password);
              });
            } else {
              Swal.fire('Error', 'Installation failed: ' + xhr.responseText, 'error');
            }
          } else {
            Swal.fire('Error', 'An error occurred during installation: ' + xhr.statusText, 'error');
          }
        };
        xhr.send('dbHost=' + encodeURIComponent(dbHost) + '&dbName=' + encodeURIComponent(dbName) + '&dbUsername=' + encodeURIComponent(dbUsername) + '&dbPassword=' + encodeURIComponent(dbPassword) + '&accountName=' + encodeURIComponent(accountName) + '&accountPassword=' + encodeURIComponent(accountPassword));
      });
    }
  </script>
