<?php
/** @var string $pathid @var string $session_token_enc @var array<int,array<string,mixed>> $folders @var array<int,array<string,mixed>> $files @var array<int,array<string,mixed>> $allFolders @var bool $starOnly */
function gbchangetobytes(mixed $gb): float
{
    return (float)$gb * 1024 * 1024 * 1024;
}
$iconOptions = ['', '◆', '▣', '✦', '◈', '▤', '◧', '✚', '◉', '▦', '❖'];
$starOnly = !empty($starOnly);
?>
        <div class="section-head"><span class="section-head__num">01 — 卷宗管理</span><h2>文件管理</h2><span class="section-head__note">ARCHIVE / FILES</span></div>
        <div class="ui-row--between" style="margin-bottom:var(--space-6)">
          <p class="ui-muted">上传、重命名、移动、打标签、备注、星标、在线预览与取阅。删除先进入回收站，可在 30 天内恢复。单文件上限 <strong><?= (int)\App\Services\SettingsService::upload()['max_mb'] ?> MB</strong>。</p>
          <div class="ui-row">
            <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/console/upload.php<?= $starOnly ? '' : '?star=1' ?>"><?= $starOnly ? '查看全部' : '仅看星标' ?></a>
            <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="newfolder-backage">新建卷宗</button>
            <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="fileInput">选择文件</button>
            <button class="ui-btn ui-btn--sm" type="button" id="uploadButtons">上传任务</button>
          </div>
        </div>
        <input type="file" id="fileInputElement" hidden multiple aria-label="选择要归档的文件">

        <section class="p3-batchbar" data-batch-bar hidden aria-label="批量操作">
          <span class="ui-badge" data-batch-count>已选 0 项</span>
          <div class="ui-row">
            <label class="sr-only" for="batch-move-target">移动到卷宗</label>
            <select id="batch-move-target" class="ui-field__control p3-select" aria-label="移动到卷宗">
              <option value="/">根目录 /</option>
              <?php foreach ($allFolders as $folder): ?>
                <option value="<?= e($folder['id']) ?>"><?= e($folder['names']) ?>（<?= e($folder['id']) ?>）</option>
              <?php endforeach; ?>
            </select>
            <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-batch-action="move">移动到</button>
            <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-batch-action="download">打包下载</button>
            <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" data-batch-action="delete">移入回收站</button>
            <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" data-batch-clear>取消选择</button>
          </div>
        </section>

        <section class="ui-modal-overlay" id="pop1_updatename_folder" style="display:none">
          <div class="ui-modal" role="dialog" aria-modal="true" aria-labelledby="folder-title">
            <span class="micro-label">FOLDER / 卷宗</span>
            <h2 id="folder-title" style="font-size:20px;margin:8px 0 var(--space-5)">设置卷宗名称</h2>
            <div class="ui-field"><label class="ui-field__label" for="foldernamenew">新名称</label><input class="ui-field__control" type="text" id="foldernamenew" placeholder="请输入卷宗名称"></div>
            <div class="ui-field" style="margin-top:var(--space-3)">
              <label class="ui-field__label" for="foldericonnew">卷宗图标</label>
              <select class="ui-field__control" id="foldericonnew">
                <?php foreach ($iconOptions as $icon): ?>
                  <option value="<?= e($icon) ?>"><?= $icon === '' ? '默认' : e($icon) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="ui-modal__actions">
              <button class="ui-btn ui-btn--ghost" type="button" id="pop1_updatename_folder_falsebtn">关闭</button>
              <button class="ui-btn" type="button" id="newfoldernamesubmit">确认</button>
            </div>
          </div>
        </section>

        <section class="ui-modal-overlay" id="pop1_updatename_file" style="display:none">
          <div class="ui-modal" role="dialog" aria-modal="true" aria-labelledby="file-title">
            <span class="micro-label">FILE / 档案</span>
            <h2 id="file-title" style="font-size:20px;margin:8px 0 var(--space-5)">档案设置</h2>
            <div class="ui-stack" style="gap:var(--space-4)">
              <div class="ui-field"><label class="ui-field__label" for="filenamenew">新名称</label><input class="ui-field__control" type="text" id="filenamenew" placeholder="请输入档案名称"></div>
              <div class="ui-field"><label class="ui-field__label" for="filepwdnew">提取码</label><input class="ui-field__control" type="text" id="filepwdnew" placeholder="留空表示不设提取码" autocomplete="off"></div>
              <div class="ui-field"><label class="ui-field__label" for="filetags">标签</label><input class="ui-field__control" type="text" id="filetags" placeholder="逗号分隔，最多 10 个，如：年度,合同,待归档"></div>
              <div class="ui-field"><label class="ui-field__label" for="fileremarknew">备注</label><input class="ui-field__control" type="text" id="fileremarknew" maxlength="200" placeholder="仅自己可见的备注，最多 200 字"></div>
              <label class="ui-check"><input type="checkbox" id="filestarnednew"><span>设为星标</span></label>
              <label class="ui-check"><input type="checkbox" id="filehideinspace"><span>取消在公告空间展示</span></label>
              <div class="ui-stack" style="gap:var(--space-3);padding-top:var(--space-3);border-top:1px solid var(--border)">
                <div>
                  <span class="micro-label">接入策略 / MULTIKEY</span>
                  <p class="ui-muted ui-text-xs" style="margin-top:4px">为单个文件配置 A/B 双独立公钥：A 半规则根 pk_A（开发者持有 sk_A 离线预签渠道证书）、B 半见证根 pk_B（独立见证签名服务持有 sk_B 现场签发票据）。本站只存两个公钥，不保存任何私钥。保存后状态栏会显示该文件的接入标识 file_id，供离线签发渠道证书使用。</p>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="mk-pk-a">A 半规则根公钥 pk_A</label>
                  <input class="ui-field__control" type="text" id="mk-pk-a" placeholder="base64url 编码的 32 字节 Ed25519 公钥" autocomplete="off" spellcheck="false">
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="mk-pk-b">B 半见证根公钥 pk_B</label>
                  <input class="ui-field__control" type="text" id="mk-pk-b" placeholder="base64url 编码的 32 字节 Ed25519 公钥" autocomplete="off" spellcheck="false">
                </div>
                <div class="ui-muted ui-text-xs" id="mk-policy-status" role="status">当前未配置接入策略</div>
                <div class="ui-row" style="flex-wrap:wrap;gap:8px">
                  <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="mk-save-btn">保存 / 轮换策略</button>
                  <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="mk-disable-btn">停用策略</button>
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="mk-revoke-cert">撤销渠道证书 cert_id（可选）</label>
                  <input class="ui-field__control" type="text" id="mk-revoke-cert" placeholder="64 位十六进制证书摘要，与下方渠道标识二选一" autocomplete="off" spellcheck="false">
                </div>
                <div class="ui-field">
                  <label class="ui-field__label" for="mk-revoke-channel">或渠道标识 channel_id</label>
                  <input class="ui-field__control" type="text" id="mk-revoke-channel" placeholder="撤销该渠道下全部证书" autocomplete="off" spellcheck="false">
                </div>
                <div class="ui-row" style="flex-wrap:wrap;gap:8px">
                  <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="mk-revoke-btn">撤销该渠道证书</button>
                </div>
                <p class="ui-muted ui-text-xs">sk_A 由开发者保管、sk_B 由独立见证服务保管、sk_c 由下载端持有，本站只存两个公钥；换任一公钥会使全部既有客户端凭证失效，需要重新发布客户端。</p>
              </div>
            </div>
            <div class="ui-modal__actions">
              <button class="ui-btn ui-btn--ghost" type="button" id="pop2_updatename_folder_falsebtn">关闭</button>
              <button class="ui-btn" type="button" id="newfilenamesubmit">确认</button>
            </div>
          </div>
        </section>

        <div class="dossier dossier--accent" style="padding:var(--space-5)">
          <div class="dossier-sheet__head">
            <div><span class="micro-label">INVENTORY / 在册</span><h2 style="font-size:20px;margin-top:6px">卷宗清单</h2></div>
            <span class="ui-badge" id="file-count-badge">当前目录</span>
          </div>
          <div class="file-list" id="file-list-header-andmoreset" data-root="<?= e($pathid) ?>" style="border:0;padding:0;margin-top:var(--space-4)">
          <?php if ($pathid !== '/'): ?>
            <div class="file-item"><span data-fileid="<?= e($pathid) ?>" draggable="true" class="file-back" role="button" tabindex="0" style="color:var(--accent-strong);cursor:pointer">↑ 返回上一级</span></div>
          <?php endif; ?>
          <?php $inum = 0; ?>
          <?php foreach ($folders as $folder): $inum++; ?>
            <div class="file-item">
              <div class="file-entry-main">
                <input type="checkbox" class="p3-select" data-kind="dir" data-id="<?= e($folder['id']) ?>" data-name="<?= e($folder['names']) ?>" aria-label="选择卷宗 <?= e($folder['names']) ?>">
                <span draggable="true" data-name="<?= e($folder['names']) ?>" data-fileid="<?= e($folder['id']) ?>" data-icon="<?= e($folder['icon'] ?? '') ?>" class="dic-name p3-file-name" style="display:flex;align-items:center;gap:12px">
                  <span class="file-mark" aria-hidden="true"><?= e(($folder['icon'] ?? '') !== '' ? $folder['icon'] : 'DIR') ?></span><span class="ui-truncate"><?= e(mb_substr($folder['names'], 0, 25, 'UTF-8')) ?></span>
                </span>
              </div>
              <div class="file-toolbar">
                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="edit_ico_one_folder" aria-label="重命名卷宗">重命名</button>
                <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="report_ico_one_folder" aria-label="删除卷宗">删除</button>
              </div>
              <span class="file-date"><?= e($folder['timei']) ?></span>
            </div>
          <?php endforeach; ?>
          <?php foreach ($files as $file): $inum++; $isStarred = (int)($file['starred'] ?? 0) === 1; ?>
            <div class="file-item<?= $isStarred ? ' is-starred' : '' ?>">
              <div class="file-entry-main">
                <input type="checkbox" class="p3-select" data-kind="file" data-id="<?= e($file['enc_id']) ?>" data-name="<?= e($file['names']) ?>" aria-label="选择文件 <?= e($file['names']) ?>">
                <div draggable="true" data-name="<?= e($file['names']) ?>" data-fileid="<?= e($file['enc_id']) ?>" data-pwd="<?= e((string)($file['pwd'] ?? 'null')) ?>" data-tags="<?= e($file['tags'] ?? '') ?>" data-remark="<?= e($file['remark'] ?? '') ?>" data-starred="<?= $isStarred ? 1 : 0 ?>" data-hide-in-space="<?= (int)($file['hide_in_space'] ?? 0) ?>" class="file-name-container p3-file-name" style="display:flex;align-items:center;gap:12px;min-width:0;flex:1">
                  <span class="file-mark file-mark--archive" aria-hidden="true">DOC</span>
                  <span class="p3-file-text">
                    <span class="file-name ui-truncate"><?= $isStarred ? '<span class="p3-star-mark" aria-label="已加星标">★</span> ' : '' ?><?= e(mb_substr($file['names'], 0, 40, 'UTF-8')) ?></span>
                    <?php if (!empty($file['tag_list'])): ?>
                      <span class="p3-tags">
                        <?php foreach ($file['tag_list'] as $tag): ?><span class="p3-tag"><?= e($tag) ?></span><?php endforeach; ?>
                      </span>
                    <?php endif; ?>
                    <?php if (($file['remark'] ?? '') !== ''): ?>
                      <span class="ui-muted ui-text-xs p3-remark">备注：<?= e($file['remark']) ?></span>
                    <?php endif; ?>
                  </span>
                </div>
              </div>
              <div class="file-toolbar">
                <button class="ui-btn ui-btn--ghost ui-btn--sm p3-star-btn" type="button" data-star-toggle data-fileid="<?= e($file['enc_id']) ?>" data-starred="<?= $isStarred ? 1 : 0 ?>" aria-label="<?= $isStarred ? '取消星标' : '设为星标' ?>" title="<?= $isStarred ? '取消星标' : '设为星标' ?>"><?= $isStarred ? '★' : '☆' ?></button>
                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="download_ico_one_file" aria-label="取阅文件" data-sizes="<?= e((string)gbchangetobytes($file['sizes'])) ?>" data-name="<?= e($file['names']) ?>" data-fileid="<?= e($file['enc_id']) ?>">取阅</button>
                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-preview-file data-preview-url="/files/preview.php?id=<?= e(rawurlencode((string)$file['enc_id'])) ?>" data-ext="<?= e($file['ext']) ?>" data-name="<?= e($file['names']) ?>" aria-label="预览文件">预览</button>
                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="edit_ico_one_file" aria-label="设置文件">设置</button>
                <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="report_ico_one_file" aria-label="删除文件">删除</button>
              </div>
              <div class="progress-container"><div id="progressbar_<?= e($file['enc_id']) ?>" class="progress-bar"></div></div>
            </div>
          <?php endforeach; ?>
          <?php if ($inum === 0): ?>
            <?php view_partial('empty', ['icon' => '↑', 'title' => '这里还没有条目', 'desc' => '选择文件或新建卷宗，开始整理这一层。']); ?>
          <?php endif; ?>
          </div>
        </div>

        <div class="announcement-board">
          <div class="announcement-board__header">馆内提示 / NOTICE</div>
          <div class="announcement-board__content">
            <ul class="announcement-list">
              <li>拖动档案名称到另一个卷宗即可移动；也可以勾选多项后使用上方批量工具条。<div class="announcement-timestamp">档案管理员</div></li>
              <li>删除的文件与卷宗会先进入回收站并保留 30 天，可在回收站中恢复或彻底删除。<div class="announcement-timestamp">档案管理员</div></li>
              <li>图片、文本与视频支持在线预览；超限或敏感类型会提示直接取阅。<div class="announcement-timestamp">档案管理员</div></li>
            </ul>
          </div>
        </div>
        <script>
          var _session_token_encdio = <?= json_encode($session_token_enc, JSON_UNESCAPED_SLASHES) ?>;
          var _csd_uid = <?= json_encode($useridfromphp ?? $uid ?? '', JSON_UNESCAPED_UNICODE) ?>;
          window.__MK_POLICIES__ = <?= json_encode($mkPolicies ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        </script>
