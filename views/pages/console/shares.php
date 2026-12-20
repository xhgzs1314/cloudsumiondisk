<?php
/** @var string $spaceUrl @var array<string,string> $config @var string $noticeText @var string $session_token_enc */
?>
        <div class="section-head"><span class="section-head__num">02 — 交付处</span><h2>分享空间</h2><span class="section-head__note">DELIVERY / SHARE</span></div>
        <div class="ui-stack">
          <section class="dossier dossier--accent">
            <div class="dossier-sheet__head">
              <div><span class="micro-label">PUBLIC LINK / 馆外地址</span><h2 style="font-size:20px;margin-top:6px">交付地址</h2></div>
              <div class="seal seal--sm" aria-hidden="true">交付</div>
            </div>
            <div class="sharedspace-allform3" style="margin-top:var(--space-4)">
              <label class="ui-field__label" for="input-space">我的交付地址</label>
              <input id="input-space" class="ui-field__control" value="<?= e($spaceUrl) ?>" disabled type="text" aria-label="分享空间地址">
              <button class="ui-btn ui-btn--sm" type="button" onclick="spaceconfig_copy()">复制地址</button>
            </div>
          </section>

          <section class="dossier">
            <div class="dossier-sheet__head">
              <div><span class="micro-label">SPACE PROFILE / 空间设置</span><h2 style="font-size:20px;margin-top:6px">空间印记</h2></div>
              <span class="ui-badge">即时保存</span>
            </div>
            <div class="sharedspace-allform" style="margin-top:var(--space-5)">
              <div class="ui-field"><label class="ui-field__label" for="input-space1">顶部标题</label><input type="text" id="input-space1" class="ui-field__control" value="<?= e($config['head'] ?? '') ?>"></div>
              <div class="ui-field"><label class="ui-field__label" for="input-space2">文件栏标题</label><input type="text" id="input-space2" class="ui-field__control" value="<?= e($config['title'] ?? '') ?>"></div>
              <div class="ui-field"><label class="ui-field__label" for="input-space3">交付凭证（留空则不设防）</label><input type="text" id="input-space3" class="ui-field__control" value="<?= e($config['password'] ?? '') ?>"></div>
              <div class="ui-form-grid">
                <div class="ui-field"><label class="ui-field__label" for="input-space4">凭证页背景图</label><input type="text" id="input-space4" class="ui-field__control" value="<?= e($config['bkg1'] ?? '') ?>"></div>
                <div class="ui-field"><label class="ui-field__label" for="input-space5">清单页背景图</label><input type="text" id="input-space5" class="ui-field__control" value="<?= e($config['bkg2'] ?? '') ?>"></div>
              </div>
              <div class="ui-field"><label class="ui-field__label" for="input-space6">公告（每行一条，格式：标题||内容）</label><textarea id="input-space6" class="ui-field__control"><?= e($noticeText) ?></textarea></div>
              <div class="ui-row"><button class="ui-btn" type="button" onclick="spaceconfig_update()">保存空间设置</button><span class="ui-muted ui-text-sm">设置仅影响你的交付地址。</span></div>
            </div>
          </section>

          <section class="dossier">
            <div class="dossier-sheet__head"><div><span class="micro-label">PREVIEW / 预览</span><h2 style="font-size:20px;margin-top:6px">访客将看到</h2></div></div>
            <div class="sharedspace-allform2" style="margin-top:var(--space-4)">
              <img src="/ast/photo/teach_shared 1.jpg" alt="分享空间预览一">
              <img src="/ast/photo/teach_shared 2.jpg" alt="分享空间预览二">
            </div>
          </section>
        </div>
        <script>
          var _session_token_encdio = <?= json_encode($session_token_enc, JSON_UNESCAPED_SLASHES) ?>;
          var _encok_tokens = <?= json_encode($session_token_enc, JSON_UNESCAPED_SLASHES) ?>;
          function spaceconfig_update() {
            var alistvalue = [];
            for (let i = 1; i < 7; i++) {
              alistvalue.push(document.getElementById(`input-space${i}`).value);
            }
            if (alistvalue[0] === "") alistvalue[0] = "CloudsumionDisk";
            if (alistvalue[1] === "") alistvalue[1] = "文件分享";
            if (alistvalue[2] === "") alistvalue[2] = "null";
            if (alistvalue[3] === "") alistvalue[3] = "null";
            if (alistvalue[4] === "") alistvalue[4] = "null";
            var data = { alists: JSON.stringify(alistvalue), token: _encok_tokens };
            fetch('/files/updatepz.php', {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify(data)
            }).then(function (response) {
              if (!response.ok) throw new Error("Network response was not ok");
              return response.json();
            }).then(function (data) {
              if (data.success) {
                Swal.fire({ title: 'Success!', text: data.message || 'saved', icon: 'success' });
              } else {
                Swal.fire({ title: 'Error!', text: data.message, icon: 'error' });
              }
            }).catch(function (error) {
              Swal.fire({ title: 'Error!', text: error.message, icon: 'error' });
            });
          }
          function spaceconfig_copy_phone(text) {
            var textarea = document.createElement("textarea");
            textarea.value = text;
            textarea.style.position = "fixed";
            textarea.style.opacity = 0;
            document.body.appendChild(textarea);
            textarea.focus();
            textarea.select();
            try { document.execCommand('copy'); } catch (err) { console.error('copy failed', err); }
            document.body.removeChild(textarea);
          }
          function spaceconfig_copy() {
            const input_value = document.getElementById('input-space').value;
            if (navigator.userAgent.match(/(iPhone|iPod|iPad|Android|Mobile)/i)) {
              spaceconfig_copy_phone(input_value);
            } else if (navigator.clipboard) {
              navigator.clipboard.writeText(input_value);
            }
            Swal.fire({ title: '复制成功！', text: '空间地址已复制到剪贴板。', icon: 'success', timer: 1500, showConfirmButton: false });
          }
        </script>
