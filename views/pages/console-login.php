  <main class="ui-main ui-container">
    <div class="auth-split">
      <aside class="auth-split__aside">
        <span class="eyebrow" style="color:var(--accent)">ADMISSION / 入馆凭证</span>
        <h2>每一份档案，<br>都有自己的借阅人。</h2>
        <p>登录后可归档文件、设置交付凭证、核对容量与流量。你的卷宗从第一份文件开始建立。</p>
        <div class="dossier-sheet" style="margin-top:var(--space-6)">
          <div class="dossier-sheet__head">
            <div><span class="micro-label">READER CARD / 借阅证</span><h3 style="margin-top:6px;font-size:16px">云岚档案局</h3></div>
            <div class="seal seal--sm" aria-hidden="true">入馆</div>
          </div>
          <div class="dossier-sheet__foot"><div class="barcode" aria-hidden="true"></div><span class="micro-label">MEMBER ACCESS</span></div>
        </div>
      </aside>

      <div class="auth-split__panel">
        <div class="dossier dossier--accent">
          <span class="micro-label">IDENTITY / 身份</span>
          <h1 id="headery" style="font-size:26px;margin:8px 0 4px">登录</h1>
          <p class="ui-muted ui-text-sm" style="margin-bottom:var(--space-6)">选择入馆方式，凭证仅用于本次会话。</p>

          <div class="ui-tabs" role="tablist" aria-label="身份操作">
            <button class="ui-tab active" type="button" role="tab" aria-selected="true" data-target="login">登录</button>
            <button class="ui-tab" type="button" role="tab" aria-selected="false" data-target="register">注册</button>
            <button class="ui-tab" type="button" role="tab" aria-selected="false" data-target="reset">找回密码</button>
          </div>

          <form class="ui-form" id="login-form">
            <input type="hidden" name="sa_token" value="<?= e($silentToken) ?>">
            <input class="sa-hp" type="text" name="sa_hp" value="" autocomplete="off" tabindex="-1" aria-hidden="true" aria-label="请勿填写此字段">
            <input type="hidden" name="sa_dwell" value="0">
            <input type="hidden" name="sa_act" value="0">
            <div class="ui-stack" style="gap:var(--space-4)">
              <div class="ui-field"><label class="ui-field__label" for="louser">用户名</label><input class="ui-field__control" type="text" id="louser" placeholder="请输入用户名" autocomplete="username"></div>
              <div class="ui-field"><label class="ui-field__label" for="lopass">密码</label><input class="ui-field__control" type="password" id="lopass" placeholder="请输入密码" autocomplete="current-password"></div>
              <button class="ui-btn ui-btn--block" type="button" onclick="logzc()">入馆</button>
            </div>
          </form>

          <form class="ui-form" id="register-form" hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="sa_token" value="<?= e($silentToken) ?>">
            <input class="sa-hp" type="text" name="sa_hp" value="" autocomplete="off" tabindex="-1" aria-hidden="true" aria-label="请勿填写此字段">
            <input type="hidden" name="sa_dwell" value="0">
            <input type="hidden" name="sa_act" value="0">
            <div class="ui-stack" style="gap:var(--space-4)">
              <div class="ui-field"><label class="ui-field__label" for="zcuser">用户名</label><input class="ui-field__control" type="text" id="zcuser" placeholder="4-32 位字母、数字、下划线或连字符" autocomplete="username"></div>
              <div class="ui-field"><label class="ui-field__label" for="zcpass">密码</label><input class="ui-field__control" type="password" id="zcpass" placeholder="6-72 位，建议字母+数字混合" autocomplete="new-password"></div>
              <div class="ui-field"><label class="ui-field__label" for="mail">邮箱</label><input class="ui-field__control" type="email" id="mail" placeholder="用于接收验证码" autocomplete="email"></div>
              <div class="ui-field">
                <label class="ui-field__label" for="mail_code">邮箱验证码</label>
                <div class="ui-row">
                  <input class="ui-field__control" type="text" id="mail_code" inputmode="numeric" maxlength="6" placeholder="6 位邮箱验证码" style="flex:1;min-width:120px">
                  <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="getmail" onclick="createmailCode()">获取验证码</button>
                </div>
                <div class="ui-field__hint">验证码由服务端生成并发送到邮箱，10 分钟内有效，仅用于本次注册。</div>
              </div>
              <button class="ui-btn ui-btn--block" type="button" onclick="regzc()">建立借阅证</button>
            </div>
          </form>

          <form class="ui-form" id="reset-form" hidden method="post" action="/resetpassword.php">
            <?= csrf_field() ?>
            <input type="hidden" name="sa_token" value="<?= e($silentToken) ?>">
            <input class="sa-hp" type="text" name="sa_hp" value="" autocomplete="off" tabindex="-1" aria-hidden="true" aria-label="请勿填写此字段">
            <input type="hidden" name="sa_dwell" value="0">
            <input type="hidden" name="sa_act" value="0">
            <div class="ui-stack" style="gap:var(--space-4)">
              <div class="ui-field"><label class="ui-field__label" for="reset_mail">注册邮箱</label><input class="ui-field__control" type="email" id="reset_mail" name="mail" placeholder="请输入注册时使用的邮箱" autocomplete="email"></div>
              <div class="ui-field">
                <label class="ui-field__label" for="reset_code">邮箱验证码</label>
                <div class="ui-row">
                  <input class="ui-field__control" type="text" id="reset_code" name="mail_code" inputmode="numeric" maxlength="6" placeholder="6 位邮箱验证码" style="flex:1;min-width:120px">
                  <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="reset_code_btn" onclick="createresetCode()">获取验证码</button>
                </div>
              </div>
              <div class="ui-field"><label class="ui-field__label" for="reset_pass">新密码</label><input class="ui-field__control" type="password" id="reset_pass" name="new_password" placeholder="6-72 位新密码" autocomplete="new-password"></div>
              <button class="ui-btn ui-btn--block" type="button" onclick="resetzc()">重置密码</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </main>
  <script>var CSD_API_TOKEN = <?= json_encode($apiToken ?? '') ?>;</script>
