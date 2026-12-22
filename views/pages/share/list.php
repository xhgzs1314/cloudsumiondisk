<?php
/** @var array<string,mixed> $pageData @var string $encToken @var string $sessionTokenEnc */
$pd = $pageData;
$bkg2 = $pd['bkg2'];
$showMeta = ($pd['show_meta'] ?? true) === true;
$showNotice = ($pd['show_notice'] ?? true) === true;
$allowPreview = ($pd['allow_preview'] ?? true) === true;
$spaceSize = static function (mixed $mb): string {
    $mb = (float)$mb;
    if ($mb >= 1024) {
        return number_format($mb / 1024, 2) . ' GB';
    }
    if ($mb >= 1) {
        return number_format($mb, 2) . ' MB';
    }
    return number_format(max($mb * 1024, 0), 0) . ' KB';
};
$tagline = trim((string)($pd['tagline'] ?? ''));
?>
  <main class="ui-main ui-container ui-stack share-space" data-accent="<?= e($pd['accent']) ?>" data-layout="<?= e($pd['layout']) ?>">
    <section class="share-hero ui-cta" style="padding:var(--space-10) var(--space-6);border-radius:var(--radius-m);--share-bkg:url('<?= e($bkg2) ?>')" aria-labelledby="share-title">
      <span class="eyebrow" style="color:var(--accent)">SHARED DOSSIER / 共享卷宗</span>
      <h1 id="share-title" style="font-size:clamp(28px,4vw,40px);margin-top:10px"><?= e($pd['title']) ?></h1>
      <p style="margin-top:var(--space-3)"><?= e($tagline !== '' ? $tagline : '由档案主人交付查阅。清单如下，取阅前请留意公告。') ?></p>
      <div class="ui-row" style="justify-content:center;margin-top:var(--space-5)">
        <span class="micro-label" style="color:rgba(246,242,233,.6)">卷宗编号 <?= e($pd['pathid']) ?></span>
        <div class="barcode" aria-hidden="true" style="filter:invert(1)"></div>
      </div>
    </section>

    <?php if ($showNotice): ?>
    <section class="dossier" aria-labelledby="notice-title">
      <div class="dossier-sheet__head">
        <div><span class="micro-label">NOTICE / 公告</span><h2 id="notice-title" style="font-size:20px;margin-top:6px">档案主人留言</h2></div>
        <div class="seal seal--sm" aria-hidden="true">公告</div>
      </div>
      <?php if (empty($pd['notice'])): ?>
        <p class="ui-muted" style="margin-top:var(--space-4)">这份卷宗暂无公告。</p>
      <?php else: ?>
        <div class="ui-stack" style="margin-top:var(--space-4)">
          <?php foreach ($pd['notice'] as $item): ?>
            <div class="ui-alert">
              <div>
                <strong><?= e(mb_substr($item[0], 0, 30, 'UTF-8')) ?></strong>
                <div class="ui-muted ui-text-sm" style="margin-top:4px"><?= e(mb_substr($item[1], 0, 180, 'UTF-8')) ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="dossier dossier--accent" aria-labelledby="files-title">
      <div class="dossier-sheet__head">
        <div><span class="micro-label">INVENTORY / 清单</span><h2 id="files-title" style="font-size:20px;margin-top:6px">卷宗内容</h2></div>
        <span class="ui-badge">可取阅</span>
      </div>

      <div class="file-list ui-table-wrap" id="file-list-header-andmoreset" data-root="<?= e($pd['pathid']) ?>" style="border:0;margin-top:var(--space-4)">
        <?php if ($pd['pathid'] !== '/'): ?>
          <div class="file-item ui-card__head"><span class="file-back" role="button" tabindex="0" style="color:var(--accent-strong);cursor:pointer">↑ 返回上一级</span></div>
        <?php endif; ?>
        <?php $inum = 0; ?>
        <?php foreach ($pd['folders'] as $folder): $inum++; ?>
          <div class="file-item ui-card__head">
            <span data-name="<?= e($folder['names']) ?>" data-fileid="<?= e($folder['id']) ?>" class="dic-name" role="button" tabindex="0" style="cursor:pointer">
              <span class="file-mark" aria-hidden="true">DIR</span>
              <strong><?= e(mb_substr($folder['names'], 0, 25, 'UTF-8')) ?></strong>
            </span>
            <?php if ($showMeta): ?><span class="file-date ui-muted ui-text-sm"><?= e($folder['timei']) ?></span><?php else: ?><span></span><?php endif; ?>
          </div>
        <?php endforeach; ?>
        <?php foreach ($pd['files'] as $file): $inum++; ?>
          <div class="file-item ui-card__head">
            <div data-name="<?= e($file['names']) ?>" class="file-name-container">
              <span class="file-name" style="display:flex;align-items:center;gap:12px">
                <span class="file-mark file-mark--archive" aria-hidden="true">DOC</span>
                <span class="p3-file-text">
                  <strong><?= e(mb_substr($file['names'], 0, 25, 'UTF-8')) ?></strong>
                  <?php if ($showMeta): ?><span class="ui-muted ui-text-xs"><?= e($spaceSize($file['sizes'] ?? 0)) ?></span><?php endif; ?>
                </span>
              </span>
            </div>
            <div class="file-toolbar ui-row">
              <?php $fileExt = strtolower(pathinfo((string)$file['names'], PATHINFO_EXTENSION)); ?>
              <?php if ($allowPreview): ?>
                <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-preview-file data-preview-url="/files/preview.php?id=<?= e(rawurlencode((string)$file['enc_id'])) ?>&amp;space=<?= rawurlencode((string)($encToken ?? '')) ?>" data-ext="<?= e($fileExt) ?>" data-name="<?= e($file['names']) ?>" aria-label="预览文件" title="预览">预览</button>
              <?php endif; ?>
              <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" id="report_ico_one_file" data-report-file="<?= e($file['enc_id']) ?>" aria-label="举报文件" title="举报">举报</button>
              <button class="ui-btn ui-btn--sm" type="button" id="download_ico_one_file" role="button" tabindex="0" aria-label="下载文件" title="取阅" data-sizes="<?= e((string)($file['sizes'] * 1024 * 1024 * 1024)) ?>" data-name="<?= e($file['names']) ?>" data-fileid="<?= e($file['enc_id']) ?>">取阅</button>
            </div>
            <?php if ($showMeta): ?><span class="file-date ui-muted ui-text-sm"><?= e($file['timei']) ?></span><?php else: ?><span></span><?php endif; ?>
            <div class="progress-container" style="flex-basis:100%"><div id="progressbar_<?= e($file['enc_id']) ?>" class="progress-bar ui-progress"><span style="width:0"></span></div></div>
          </div>
        <?php endforeach; ?>
        <?php if ($inum === 0): ?>
          <div class="ui-state"><div class="ui-state__icon" aria-hidden="true">◇</div><div class="ui-state__title">这卷档案还没有条目</div><div class="ui-state__desc">档案主人尚未在此放入文件。</div></div>
        <?php endif; ?>
      </div>
    </section>
  </main>
  <script>var _session_token_encdio = <?= json_encode($sessionTokenEnc ?? '') ?>; var _session_token_enc = <?= json_encode($sessionTokenEnc ?? '') ?>;</script>
