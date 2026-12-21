        <div class="section-head"><span class="section-head__num">10 — 账号设置</span><h2>账号设置</h2><span class="section-head__note">ACCOUNT / SECURITY</span></div>
        <div class="ui-stack">
          <section class="dossier dossier--accent" style="max-width:620px">
            <span class="micro-label">PASSWORD / 凭证</span>
            <h2 style="font-size:20px;margin:8px 0 var(--space-4)">修改登录密码</h2>
            <p class="ui-muted ui-text-sm">修改成功后，当前及所有其他设备的登录会话会立即失效，全部 API 凭证（token）也会被撤销，请使用新密码重新登录。</p>
            <form class="ui-form" method="post" action="/console/changepassword.php" style="margin-top:var(--space-5)">
              <?= csrf_field() ?>
              <div class="ui-stack" style="gap:var(--space-4)">
                <div class="ui-field">
                  <label class="ui-field__label" for="old_password">当前密码<span class="ui-field__required">*</span></label>
                  <input class="ui-field__control" type="password" id="old_password" name="old_password" required autocomplete="current-password" placeholder="请输入当前密码">
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="new_password">新密码<span class="ui-field__required">*</span></label>
                  <input class="ui-field__control" type="password" id="new_password" name="new_password" required minlength="6" maxlength="72" autocomplete="new-password" placeholder="6-72 位，不能与旧密码相同">
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="confirm_password">确认新密码<span class="ui-field__required">*</span></label>
                  <input class="ui-field__control" type="password" id="confirm_password" name="confirm_password" required minlength="6" maxlength="72" autocomplete="new-password" placeholder="再次输入新密码">
                </div>
                <div class="ui-row"><button class="ui-btn" type="submit">保存新密码</button><span class="ui-muted ui-text-sm">保存后需重新登录。</span></div>
              </div>
            </form>
          </section>
        </div>
