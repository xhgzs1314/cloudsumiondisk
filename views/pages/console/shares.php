<?php
/** @var string $spaceUrl @var array<string,string> $config @var string $noticeText @var string $session_token_enc @var array<int,array<string,mixed>> $shareLinks @var array<int,array<string,mixed>> $userFiles @var array<int,array<string,mixed>> $userFolders */
$statusLabel = [
    'active' => ['生效中', 'ui-badge--success'],
    'expired' => ['已过期', 'ui-badge--warning'],
    'revoked' => ['已撤销', 'ui-badge--danger'],
    'invalid' => ['资源失效', 'ui-badge--danger'],
];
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

          <section class="dossier" id="share-links">
            <div class="dossier-sheet__head">
              <div><span class="micro-label">SHARE LINKS / 分享链接</span><h2 style="font-size:20px;margin-top:6px">单文件 / 卷宗分享</h2></div>
              <span class="ui-badge">有效期 · 权限 · 撤销</span>
            </div>
            <form class="ui-form p3-share-form" id="share-link-form" style="margin-top:var(--space-5)">
              <div class="ui-form-grid">
                <div class="ui-field">
                  <label class="ui-field__label" for="link-resource">分享对象<span class="ui-field__required">*</span></label>
                  <select class="ui-field__control" id="link-resource" name="resource" required>
                    <?php if (empty($userFiles) && empty($userFolders)): ?>
                      <option value="">暂无可分享的文件或卷宗</option>
                    <?php endif; ?>
                    <?php foreach ($userFiles as $f): ?>
                      <option value="file:<?= e($f['id']) ?>">[文件] <?= e($f['names']) ?></option>
                    <?php endforeach; ?>
                    <?php foreach ($userFolders as $d): ?>
                      <option value="dir:<?= e($d['id']) ?>">[卷宗] <?= e($d['names']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="link-expires">有效期</label>
                  <select class="ui-field__control" id="link-expires" name="expires_in">
                    <option value="1">1 天</option>
                    <option value="7" selected>7 天</option>
                    <option value="30">30 天</option>
                    <option value="0">永久有效</option>
                  </select>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="link-permission">访问权限</label>
                  <select class="ui-field__control" id="link-permission" name="permission">
                    <option value="download" selected>可查看并下载</option>
                    <option value="view">仅在线查看（不可下载）</option>
                  </select>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="link-password">访问密码（可选）</label>
                  <input class="ui-field__control" type="text" id="link-password" name="password" maxlength="64" placeholder="留空表示无需密码，至少 4 位" autocomplete="off">
                </div>
              </div>
              <div class="ui-row" style="margin-top:var(--space-4)">
                <button class="ui-btn" type="submit">生成分享链接</button>
                <span class="ui-muted ui-text-sm" data-share-link-result role="status"></span>
              </div>
            </form>
            <div style="margin-top:var(--space-6)">
              <div class="dossier-sheet__head"><div><span class="micro-label">ISSUED / 已生成</span><h3 style="font-size:16px;margin-top:6px">分享链接清单</h3></div><span class="ui-badge"><?= count($shareLinks) ?> 条</span></div>
              <?php if (empty($shareLinks)): ?>
                <div class="ui-state" style="margin-top:var(--space-4)"><div class="ui-state__title">还没有分享链接</div><div class="ui-state__desc">在上方选择对象、有效期与权限后生成。</div></div>
              <?php else: ?>
                <div class="ui-table-wrap" style="margin-top:var(--space-4)">
                  <table class="ui-table">
                    <thead><tr><th scope="col">对象</th><th scope="col">权限</th><th scope="col">有效期至</th><th scope="col">状态</th><th scope="col">访问</th><th scope="col">链接</th><th scope="col">操作</th></tr></thead>
                    <tbody>
                      <?php foreach ($shareLinks as $link): [$label, $badge] = $statusLabel[$link['status']] ?? ['未知', '']; ?>
                        <tr data-link-row="<?= (int)$link['id'] ?>">
                          <td>
                            <div class="ui-truncate" title="<?= e($link['resource_name']) ?>"><?= e(mb_substr((string)$link['resource_name'], 0, 24, 'UTF-8')) ?></div>
                            <div class="ui-muted ui-text-xs"><?= $link['resource_type'] === 'dir' ? '卷宗' : '文件' ?><?= !empty($link['requires_password']) ? ' · 需密码' : '' ?></div>
                          </td>
                          <td><?= $link['permission'] === 'download' ? '查看+下载' : '仅查看' ?></td>
                          <td class="ui-nowrap ui-text-sm"><?= e($link['expires_at'] ?: '永久') ?></td>
                          <td><span class="ui-badge <?= e($badge) ?>"><?= e($label) ?></span></td>
                          <td class="ui-text-sm"><?= (int)($link['access_count'] ?? 0) ?> 次</td>
                          <td><input class="ui-field__control p3-link-url" type="text" readonly value="<?= e($link['url']) ?>" aria-label="分享链接地址"></td>
                          <td>
                            <div class="ui-row">
                              <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-copy-link aria-label="复制分享链接">复制</button>
                              <?php if ($link['status'] === 'active'): ?>
                                <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" data-revoke-link="<?= (int)$link['id'] ?>" aria-label="撤销分享链接">撤销</button>
                              <?php endif; ?>
                            </div>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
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
