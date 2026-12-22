<?php
/** @var string $spaceUrl @var array<string,string> $config @var string $noticeText @var string $session_token_enc @var array<int,array<string,mixed>> $shareLinks @var array<int,array<string,mixed>> $userFiles @var array<int,array<string,mixed>> $userFolders @var string $enc_uid @var string $useridfromphp */
$statusLabel = [
    'active' => ['生效中', 'ui-badge--success'],
    'expired' => ['已过期', 'ui-badge--warning'],
    'revoked' => ['已撤销', 'ui-badge--danger'],
    'invalid' => ['资源失效', 'ui-badge--danger'],
];
$accentOptions = ['gold' => '鎏金', 'ink' => '墨青', 'jade' => '松绿', 'crimson' => '朱砂'];
$layoutOptions = ['list' => '清单', 'card' => '卡片'];
$sortOptions = ['time' => '最近归档', 'name' => '名称排序', 'size' => '体积从大到小'];
$configAccent = $config['accent'] ?? 'gold';
$configLayout = $config['layout'] ?? 'list';
$configSort = $config['sort_by'] ?? 'time';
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
              <button class="ui-btn ui-btn--sm" type="button" data-copy-space-url>复制地址</button>
            </div>
          </section>

          <section class="dossier" id="share-links">
            <div class="dossier-sheet__head">
              <div><span class="micro-label">SHARE LINKS / 分享链接</span><h2 style="font-size:20px;margin-top:6px">单文件 / 卷宗 / 批量分享</h2></div>
              <span class="ui-badge">有效期 · 权限 · 开放对象 · 密码</span>
            </div>
            <form class="ui-form p3-share-form" id="share-link-form" style="margin-top:var(--space-5)">
              <div class="ui-field">
                <label class="ui-field__label" for="share-object-filter">筛选分享对象</label>
                <input class="ui-field__control" type="search" id="share-object-filter" placeholder="输入文件名或卷宗名筛选，可多选" autocomplete="off">
              </div>
              <div class="ui-row--between" style="margin-top:var(--space-3)">
                <div class="ui-row">
                  <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" data-share-pick-all>全选筛选结果</button>
                  <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" data-share-pick-clear>清空选择</button>
                </div>
                <span class="ui-badge" data-share-pick-count aria-live="polite">已选 0 项</span>
              </div>
              <div class="p3-object-picker" id="share-object-picker" role="group" aria-label="可分享的文件与卷宗">
                <?php if (empty($userFiles) && empty($userFolders)): ?>
                  <div class="p3-object-empty ui-muted ui-text-sm">暂无可分享的文件或卷宗。</div>
                <?php endif; ?>
                <?php foreach ($userFolders as $d): ?>
                  <label class="p3-pick-item" data-pick-name="<?= e($d['names']) ?>">
                    <input class="p3-share-pick" type="checkbox" data-kind="dir" data-id="<?= e($d['id']) ?>" data-name="<?= e($d['names']) ?>">
                    <span class="p3-pick-kind">卷宗</span>
                    <span class="ui-truncate"><?= e($d['names']) ?></span>
                  </label>
                <?php endforeach; ?>
                <?php foreach ($userFiles as $f): ?>
                  <label class="p3-pick-item" data-pick-name="<?= e($f['names']) ?>">
                    <input class="p3-share-pick" type="checkbox" data-kind="file" data-id="<?= e($f['id']) ?>" data-name="<?= e($f['names']) ?>">
                    <span class="p3-pick-kind">文件</span>
                    <span class="ui-truncate"><?= e($f['names']) ?></span>
                    <?php if (!empty($f['tag_list'])): ?>
                      <span class="p3-tags" style="margin-top:0"><?php foreach ($f['tag_list'] as $tag): ?><span class="p3-tag"><?= e($tag) ?></span><?php endforeach; ?></span>
                    <?php endif; ?>
                  </label>
                <?php endforeach; ?>
              </div>
              <select class="sr-only" id="link-resource" name="resource" aria-label="快速选择单个分享对象" tabindex="-1">
                <?php foreach ($userFiles as $f): ?>
                  <option value="file:<?= e($f['id']) ?>">[文件] <?= e($f['names']) ?></option>
                <?php endforeach; ?>
                <?php foreach ($userFolders as $d): ?>
                  <option value="dir:<?= e($d['id']) ?>">[卷宗] <?= e($d['names']) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="ui-form-grid" style="margin-top:var(--space-4)">
                <div class="ui-field">
                  <label class="ui-field__label" for="link-audience">开放对象</label>
                  <select class="ui-field__control" id="link-audience" name="audience">
                    <option value="public" selected>所有人</option>
                    <option value="login">仅登录用户</option>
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
                <div class="ui-state" style="margin-top:var(--space-4)"><div class="ui-state__title">还没有分享链接</div><div class="ui-state__desc">在上方筛选并勾选对象，设置开放对象、有效期与权限后生成。</div></div>
              <?php else: ?>
                <div class="ui-table-wrap" style="margin-top:var(--space-4)">
                  <table class="ui-table">
                    <thead><tr><th scope="col">对象</th><th scope="col">开放对象</th><th scope="col">权限</th><th scope="col">有效期至</th><th scope="col">状态</th><th scope="col">访问</th><th scope="col">链接</th><th scope="col">操作</th></tr></thead>
                    <tbody>
                      <?php foreach ($shareLinks as $link): [$label, $badge] = $statusLabel[$link['status']] ?? ['未知', '']; ?>
                        <tr data-link-row="<?= (int)$link['id'] ?>">
                          <td>
                            <div class="ui-truncate" title="<?= e($link['resource_name']) ?>"><?= e(mb_substr((string)$link['resource_name'], 0, 24, 'UTF-8')) ?></div>
                            <div class="ui-muted ui-text-xs"><?= ($link['item_count'] ?? 1) > 1 ? '共 ' . (int)$link['item_count'] . ' 项' : ($link['resource_type'] === 'dir' ? '卷宗' : '文件') ?><?= !empty($link['requires_password']) ? ' · 需密码' : '' ?></div>
                          </td>
                          <td class="ui-nowrap ui-text-sm"><?= ($link['audience'] ?? 'public') === 'login' ? '仅登录用户' : '所有人' ?></td>
                          <td class="ui-nowrap ui-text-sm"><?= $link['permission'] === 'download' ? '查看+下载' : '仅查看' ?></td>
                          <td class="ui-nowrap ui-text-sm"><?= e($link['expires_at'] ?: '永久') ?></td>
                          <td><span class="ui-badge <?= e($badge) ?>"><?= e($label) ?></span></td>
                          <td class="ui-text-sm"><?= (int)($link['access_count'] ?? 0) ?> 次</td>
                          <td><input class="ui-field__control p3-link-url" type="text" readonly value="<?= e($link['url']) ?>" aria-label="分享链接地址"></td>
                          <td>
                            <div class="ui-row">
                              <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-copy-link aria-label="复制分享链接">复制</button>
                              <?php if ($link['status'] !== 'revoked'): ?>
                                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-edit-link="<?= (int)$link['id'] ?>" data-audience="<?= e($link['audience'] ?? 'public') ?>" data-permission="<?= e($link['permission']) ?>" data-requires-password="<?= !empty($link['requires_password']) ? '1' : '0' ?>" data-expires-at="<?= e((string)($link['expires_at'] ?? '')) ?>" data-resource-name="<?= e($link['resource_name']) ?>" data-status="<?= e($link['status']) ?>" aria-label="设置分享链接">设置</button>
                              <?php endif; ?>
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
            <form class="sharedspace-allform" id="share-space-form" style="margin-top:var(--space-5)" novalidate>
              <div class="ui-form-grid">
                <div class="ui-field"><label class="ui-field__label" for="input-space1">顶部标题</label><input type="text" id="input-space1" class="ui-field__control" value="<?= e($config['head'] ?? '') ?>" maxlength="200"></div>
                <div class="ui-field"><label class="ui-field__label" for="input-space2">文件栏标题</label><input type="text" id="input-space2" class="ui-field__control" value="<?= e($config['title'] ?? '') ?>" maxlength="200"></div>
                <div class="ui-field"><label class="ui-field__label" for="input-space3">交付凭证</label><input type="text" id="input-space3" class="ui-field__control" value="<?= e($config['password'] ?? '') ?>" maxlength="200" placeholder="留空则不设凭证"></div>
                <div class="ui-field"><label class="ui-field__label" for="input-space-hint">凭证提示</label><input type="text" id="input-space-hint" class="ui-field__control" value="<?= e($config['password_hint'] ?? '') ?>" maxlength="120" placeholder="显示在凭证页的提示语，可留空"></div>
                <div class="ui-field"><label class="ui-field__label" for="input-space4">凭证页背景图</label><input type="text" id="input-space4" class="ui-field__control" value="<?= e($config['bkg1'] ?? '') ?>" maxlength="255" placeholder="留空使用默认背景"></div>
                <div class="ui-field"><label class="ui-field__label" for="input-space5">清单页背景图</label><input type="text" id="input-space5" class="ui-field__control" value="<?= e($config['bkg2'] ?? '') ?>" maxlength="255" placeholder="留空使用默认背景"></div>
              </div>
              <div class="ui-field"><label class="ui-field__label" for="input-space-tagline">卷首语</label><input type="text" id="input-space-tagline" class="ui-field__control" value="<?= e($config['tagline'] ?? '') ?>" maxlength="200" placeholder="显示在清单页标题下方，可留空"></div>
              <div class="ui-field"><label class="ui-field__label" for="input-space-footer">页脚落款</label><input type="text" id="input-space-footer" class="ui-field__control" value="<?= e($config['footer'] ?? '') ?>" maxlength="200" placeholder="可留空"></div>
              <div class="ui-form-grid">
                <div class="ui-field">
                  <label class="ui-field__label" for="input-space-accent">主题配色</label>
                  <select class="ui-field__control" id="input-space-accent">
                    <?php foreach ($accentOptions as $value => $labelText): ?>
                      <option value="<?= e($value) ?>"<?= $configAccent === $value ? ' selected' : '' ?>><?= e($labelText) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="input-space-layout">清单布局</label>
                  <select class="ui-field__control" id="input-space-layout">
                    <?php foreach ($layoutOptions as $value => $labelText): ?>
                      <option value="<?= e($value) ?>"<?= $configLayout === $value ? ' selected' : '' ?>><?= e($labelText) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="input-space-sort">清单排序</label>
                  <select class="ui-field__control" id="input-space-sort">
                    <?php foreach ($sortOptions as $value => $labelText): ?>
                      <option value="<?= e($value) ?>"<?= $configSort === $value ? ' selected' : '' ?>><?= e($labelText) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
              <div class="ui-row">
                <label class="ui-check"><input type="checkbox" id="input-space-show-meta"<?= ($config['show_meta'] ?? '1') === '1' ? ' checked' : '' ?>><span>显示文件大小与归档时间</span></label>
                <label class="ui-check"><input type="checkbox" id="input-space-show-notice"<?= ($config['show_notice'] ?? '1') === '1' ? ' checked' : '' ?>><span>展示公告区域</span></label>
                <label class="ui-check"><input type="checkbox" id="input-space-allow-preview"<?= ($config['allow_preview'] ?? '1') === '1' ? ' checked' : '' ?>><span>允许访客在线预览</span></label>
              </div>
              <div class="ui-field"><label class="ui-field__label" for="input-space6">公告（每行一条，标题与内容用两个竖线分隔）</label><textarea id="input-space6" class="ui-field__control"><?= e($noticeText) ?></textarea></div>
              <div class="ui-row">
                <button class="ui-btn" type="submit" data-space-save>保存空间设置</button>
                <span class="ui-muted ui-text-sm" data-space-save-status role="status">设置仅影响你的交付地址。</span>
              </div>
            </form>
          </section>

          <section class="dossier">
            <div class="dossier-sheet__head"><div><span class="micro-label">PREVIEW / 预览</span><h2 style="font-size:20px;margin-top:6px">访客将看到</h2></div></div>
            <div class="sharedspace-allform2" style="margin-top:var(--space-4)">
              <img src="/ast/photo/teach_shared 1.jpg" alt="分享空间预览一">
              <img src="/ast/photo/teach_shared 2.jpg" alt="分享空间预览二">
            </div>
          </section>
        </div>

        <section class="ui-modal-overlay" id="pop1_edit_link" style="display:none">
          <div class="ui-modal" role="dialog" aria-modal="true" aria-labelledby="edit-link-title">
            <span class="micro-label">SHARE LINK / 分享设置</span>
            <h2 id="edit-link-title" style="font-size:20px;margin:8px 0 4px">调整分享链接</h2>
            <p class="ui-muted ui-text-sm" data-edit-link-name style="margin-bottom:var(--space-4)"></p>
            <input type="hidden" id="edit-link-id" value="">
            <div class="ui-stack" style="gap:var(--space-4)">
              <div class="ui-form-grid">
                <div class="ui-field">
                  <label class="ui-field__label" for="edit-link-audience">开放对象</label>
                  <select class="ui-field__control" id="edit-link-audience">
                    <option value="public">所有人</option>
                    <option value="login">仅登录用户</option>
                  </select>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="edit-link-permission">权限模型</label>
                  <select class="ui-field__control" id="edit-link-permission">
                    <option value="download">可查看并下载</option>
                    <option value="view">仅在线查看（不可下载）</option>
                  </select>
                </div>
              </div>
              <div class="ui-form-grid">
                <div class="ui-field">
                  <label class="ui-field__label" for="edit-link-expires">有效期</label>
                  <select class="ui-field__control" id="edit-link-expires">
                    <option value="">保持当前有效期</option>
                    <option value="1">1 天</option>
                    <option value="7">7 天</option>
                    <option value="30">30 天</option>
                    <option value="0">永久有效</option>
                  </select>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="edit-link-password">访问密码</label>
                  <input class="ui-field__control" type="text" id="edit-link-password" maxlength="64" placeholder="留空保持当前密码" autocomplete="off">
                </div>
              </div>
              <label class="ui-check"><input type="checkbox" id="edit-link-clear-pwd"><span>清除访问密码</span></label>
            </div>
            <div class="ui-modal__actions">
              <button class="ui-btn ui-btn--ghost" type="button" id="edit-link-cancel">取消</button>
              <button class="ui-btn" type="button" id="edit-link-save">保存设置</button>
            </div>
          </div>
        </section>
        <script>
          var _session_token_encdio = <?= json_encode($session_token_enc, JSON_UNESCAPED_SLASHES) ?>;
          var _csd_uid = <?= json_encode($useridfromphp ?? ($uid ?? ''), JSON_UNESCAPED_UNICODE) ?>;
        </script>
