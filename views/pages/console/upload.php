<?php
/** @var string $pathid @var string $session_token_enc @var array<int,array<string,mixed>> $folders @var array<int,array<string,mixed>> $files */
function gbchangetobytes(mixed $gb): float
{
    return (float)$gb * 1024 * 1024 * 1024;
}
?>
        <div class="section-head"><span class="section-head__num">01 — 卷宗管理</span><h2>文件管理</h2><span class="section-head__note">ARCHIVE / FILES</span></div>
        <div class="ui-row--between" style="margin-bottom:var(--space-6)">
          <p class="ui-muted">上传、重命名、移动与取阅。拖动条目可移入卷宗。</p>
          <div class="ui-row">
            <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="newfolder-backage">新建卷宗</button>
            <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="fileInput">选择文件</button>
            <button class="ui-btn ui-btn--sm" type="button" id="uploadButtons">归档文件</button>
          </div>
        </div>
        <input type="file" id="fileInputElement" hidden multiple aria-label="选择要归档的文件">

        <section class="ui-modal-overlay" id="pop1_updatename_folder" style="display:none">
          <div class="ui-modal" role="dialog" aria-modal="true" aria-labelledby="folder-title">
            <span class="micro-label">FOLDER / 卷宗</span>
            <h2 id="folder-title" style="font-size:20px;margin:8px 0 var(--space-5)">设置卷宗名称</h2>
            <div class="ui-field"><label class="ui-field__label" for="foldernamenew">新名称</label><input class="ui-field__control" type="text" id="foldernamenew" placeholder="请输入卷宗名称"></div>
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
              <div class="ui-field"><label class="ui-field__label" for="filepwdnew">提取码</label><input class="ui-field__control" type="text" id="filepwdnew" placeholder="留空表示不修改"></div>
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
              <span draggable="true" data-name="<?= e($folder['names']) ?>" data-fileid="<?= e($folder['id']) ?>" class="dic-name" style="display:flex;align-items:center;gap:12px">
                <span class="file-mark" aria-hidden="true">DIR</span><span class="ui-truncate"><?= e(mb_substr($folder['names'], 0, 25, 'UTF-8')) ?></span>
              </span>
              <div class="file-toolbar">
                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="edit_ico_one_folder" aria-label="重命名卷宗">重命名</button>
                <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="report_ico_one_folder" aria-label="删除卷宗">删除</button>
              </div>
              <span class="file-date"><?= e($folder['timei']) ?></span>
            </div>
          <?php endforeach; ?>
          <?php foreach ($files as $file): $inum++; ?>
            <div class="file-item">
              <div draggable="true" data-name="<?= e($file['names']) ?>" data-fileid="<?= e($file['enc_id']) ?>" class="file-name-container" style="display:flex;align-items:center;gap:12px;min-width:0">
                <span class="file-mark file-mark--archive" aria-hidden="true">DOC</span>
                <span class="file-name ui-truncate"><?= e(mb_substr($file['names'], 0, 25, 'UTF-8')) ?></span>
              </div>
              <div class="file-toolbar">
                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="download_ico_one_file" aria-label="取阅文件" data-sizes="<?= e((string)gbchangetobytes($file['sizes'])) ?>" data-name="<?= e($file['names']) ?>" data-fileid="<?= e($file['enc_id']) ?>">取阅</button>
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
              <li>拖动档案名称到另一个卷宗即可移动。<div class="announcement-timestamp">档案管理员</div></li>
              <li>未登录用户单次归档限制 5 MB，登录后可使用更大空间。<div class="announcement-timestamp">档案管理员</div></li>
            </ul>
          </div>
        </div>
        <script>
          var _session_token_encdio = <?= json_encode($session_token_enc, JSON_UNESCAPED_SLASHES) ?>;
        </script>
