<?php
/** @var string $state @var string $token @var string $error @var string $message @var bool $requires_password @var string $name @var array<string,mixed> $row @var array<string,mixed>|null $file @var array<string,mixed>|null $listing @var bool $canDownload */
$previewExts = array_merge(\App\Services\PreviewService::IMAGE_EXT, \App\Services\PreviewService::VIDEO_EXT, \App\Services\PreviewService::TEXT_EXT);
function csd_link_size(mixed $mb): string
{
    $mb = (float)$mb;
    if ($mb >= 1024) {
        return number_format($mb / 1024, 2) . ' GB';
    }
    if ($mb >= 1) {
        return number_format($mb, 2) . ' MB';
    }
    return number_format(max($mb * 1024, 0), 0) . ' KB';
}
?>
  <main class="ui-main ui-container ui-stack">
<?php if ($state !== 'active'): ?>
    <?php
    $stateHeadline = match ($state) {
        'expired' => '这份交付链接，已经不在有效期内。',
        'revoked' => '这份交付链接，已被分享者撤销。',
        'login_required' => '这份交付链接，仅向已登录用户开放。',
        default => '这份交付链接，当前无法查看。',
    };
    $stateSeal = match ($state) {
        'expired' => '过期',
        'revoked' => '撤销',
        'login_required' => '需登录',
        default => '失效',
    };
    ?>
    <section class="auth-split">
      <aside class="auth-split__aside">
        <span class="eyebrow" style="color:var(--accent)">SHARED LINK / 分享链接</span>
        <h2><?= e($stateHeadline) ?></h2>
        <p><?= e($message ?? '链接不可用') ?></p>
        <div class="dossier-sheet" style="margin-top:var(--space-6)">
          <div class="dossier-sheet__head">
            <div><span class="micro-label">DELIVERY STATUS</span><h3 style="margin-top:6px;font-size:16px">云岚档案局</h3></div>
            <div class="seal seal--sm" aria-hidden="true"><?= e($stateSeal) ?></div>
          </div>
          <div class="dossier-sheet__foot"><div class="barcode" aria-hidden="true"></div><span class="micro-label">LINK UNAVAILABLE</span></div>
        </div>
      </aside>
      <div class="auth-split__panel">
        <div class="dossier dossier--accent" style="width:min(100%,460px)">
          <span class="micro-label">STATUS / 状态</span>
          <h2 style="font-size:22px;margin:8px 0 6px"><?= e($message ?? '链接不可用') ?></h2>
          <p class="ui-muted ui-text-sm" style="margin-bottom:var(--space-6)">请联系分享者确认有效期或重新生成分享链接。</p>
          <div class="ui-row">
            <a class="ui-btn ui-btn--sm" href="/">返回档案局</a>
            <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/console/login.php">登录我的账户</a>
          </div>
        </div>
      </div>
    </section>
<?php elseif ($requires_password): ?>
    <section class="auth-split">
      <aside class="auth-split__aside">
        <span class="eyebrow" style="color:var(--accent)">DELIVERY / 交付处</span>
        <h2>一份档案，<br>只交给持有凭证的人。</h2>
        <p>这份分享链接由档案主人设置了访问密码。输入密码后即可查看清单、在线预览与按权限取阅。</p>
        <div class="dossier-sheet" style="margin-top:var(--space-6)">
          <div class="dossier-sheet__head">
            <div><span class="micro-label">DELIVERY NOTE</span><h3 style="margin-top:6px;font-size:16px"><?= e($name ?? '共享档案') ?></h3></div>
            <div class="seal seal--sm" aria-hidden="true">待验</div>
          </div>
          <div class="dossier-sheet__foot"><div class="barcode" aria-hidden="true"></div><span class="micro-label">VERIFY TO OPEN</span></div>
        </div>
      </aside>
      <div class="auth-split__panel">
        <div class="dossier dossier--accent" style="width:min(100%,420px)">
          <span class="micro-label">ACCESS PASSWORD / 访问密码</span>
          <h2 style="font-size:22px;margin:8px 0 6px">查验访问密码</h2>
          <p class="ui-muted ui-text-sm" style="margin-bottom:var(--space-6)">访问密码由分享者提供，区分大小写。</p>
          <form method="POST" class="ui-form" action="/shared/<?= e($token) ?>">
            <?= csrf_field() ?>
            <div class="ui-field">
              <label class="ui-field__label" for="link_password">访问密码<span class="ui-field__required">*</span></label>
              <input class="ui-field__control" type="password" id="link_password" name="link_password" placeholder="请输入访问密码" autocomplete="off" required>
              <div class="ui-field__error" role="alert"><?= e($error ?? '') ?></div>
            </div>
            <button class="ui-btn ui-btn--block" type="submit">查验并进入</button>
          </form>
        </div>
      </div>
    </section>
<?php else: ?>
    <section class="share-hero ui-cta" style="padding:var(--space-10) var(--space-6);border-radius:var(--radius-m)" aria-labelledby="share-link-title">
      <span class="eyebrow" style="color:var(--accent)">SHARED LINK / 共享链接</span>
      <h1 id="share-link-title" style="font-size:clamp(28px,4vw,40px);margin-top:10px"><?= e($name ?? '共享档案') ?></h1>
      <p style="margin-top:var(--space-3)">由档案主人交付查阅。<?= $canDownload ? '当前权限：在线查看与下载。' : '当前权限：仅在线查看（不开放下载）。' ?></p>
      <div class="ui-row" style="justify-content:center;margin-top:var(--space-5)">
        <span class="micro-label" style="color:rgba(246,242,233,.6)">EXPIRES <?= e($row['expires_at'] ?: '永久有效') ?></span>
        <span class="micro-label" style="color:rgba(246,242,233,.6)"><?= !empty($row['password_hash']) ? '需访问密码' : '无需密码' ?></span>
        <div class="barcode" aria-hidden="true" style="filter:invert(1)"></div>
      </div>
    </section>

    <?php if ($file !== null): ?>
      <?php $fileExt = strtolower(pathinfo((string)$file['names'], PATHINFO_EXTENSION)); $canPreview = in_array($fileExt, $previewExts, true); ?>
      <section class="dossier dossier--accent" aria-labelledby="link-file-title">
        <div class="dossier-sheet__head">
          <div><span class="micro-label">FILE / 单个文件</span><h2 id="link-file-title" style="font-size:20px;margin-top:6px"><?= e($file['names']) ?></h2></div>
          <div class="seal seal--sm" aria-hidden="true"><?= $canDownload ? '可下载' : '仅查看' ?></div>
        </div>
        <div class="stat-strip" style="margin-top:var(--space-4)">
          <div class="stat"><div class="stat__value" style="font-size:18px"><?= e(csd_link_size($file['sizes'] ?? 0)) ?></div><div class="stat__label">文件大小</div></div>
          <div class="stat"><div class="stat__value" style="font-size:18px"><?= e($file['timei'] ?? '—') ?></div><div class="stat__label">归档时间</div></div>
          <div class="stat"><div class="stat__value" style="font-size:18px"><?= e(strtoupper($fileExt !== '' ? $fileExt : 'FILE')) ?></div><div class="stat__label">文件类型</div></div>
        </div>
        <div class="ui-row" style="margin-top:var(--space-5)">
          <?php if ($canPreview): ?>
            <button class="ui-btn ui-btn--soft" type="button" data-preview-file data-preview-url="/files/preview.php?id=<?= e(rawurlencode((string)$file['enc_id'])) ?>&amp;share=<?= e($token) ?>" data-ext="<?= e($fileExt) ?>" data-name="<?= e($file['names']) ?>">在线预览</button>
          <?php endif; ?>
          <?php if ($canDownload): ?>
            <a class="ui-btn" href="/shared/<?= e($token) ?>/download" data-lease-download data-lease-share="<?= e($token) ?>" data-lease-name="<?= e($file['names']) ?>">下载文件</a>
          <?php else: ?>
            <span class="ui-badge ui-badge--warning">该分享未开放下载</span>
          <?php endif; ?>
        </div>
      </section>
    <?php elseif ($listing !== null): ?>
      <section class="dossier dossier--accent" aria-labelledby="link-list-title">
        <div class="dossier-sheet__head">
          <div><span class="micro-label">INVENTORY / 清单</span><h2 id="link-list-title" style="font-size:20px;margin-top:6px"><?= e($name ?? '共享内容') ?></h2></div>
          <span class="ui-badge"><?= $canDownload ? '可查看并下载' : '仅在线查看' ?></span>
        </div>
        <?php if ($listing['current'] !== $listing['root']): ?>
          <div class="ui-row" style="margin-top:var(--space-4)">
            <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/shared/<?= e($token) ?>">↑ 返回分享根目录</a>
          </div>
        <?php endif; ?>
        <div class="file-list" style="border:0;padding:0;margin-top:var(--space-4)">
          <?php $count = 0; ?>
          <?php foreach ($listing['folders'] as $folder): $count++; ?>
            <div class="file-item">
              <a href="/shared/<?= e($token) ?>?dir=<?= e($folder['id']) ?>" style="display:flex;align-items:center;gap:12px;min-width:0">
                <span class="file-mark" aria-hidden="true"><?= e(($folder['icon'] ?? '') !== '' ? $folder['icon'] : 'DIR') ?></span>
                <strong class="ui-truncate"><?= e($folder['names']) ?></strong>
              </a>
              <span class="file-date ui-muted ui-text-sm"><?= e($folder['timei']) ?></span>
              <span></span>
            </div>
          <?php endforeach; ?>
          <?php foreach ($listing['files'] as $item): $count++; $ext = strtolower(pathinfo((string)$item['names'], PATHINFO_EXTENSION)); $canPreview = in_array($ext, $previewExts, true); ?>
            <div class="file-item">
              <div style="display:flex;align-items:center;gap:12px;min-width:0">
                <span class="file-mark file-mark--archive" aria-hidden="true">DOC</span>
                <div class="ui-truncate">
                  <strong class="ui-truncate" title="<?= e($item['names']) ?>"><?= e($item['names']) ?></strong>
                  <div class="ui-muted ui-text-xs"><?= e(csd_link_size($item['sizes'] ?? 0)) ?> · <?= e($item['timei'] ?? '') ?></div>
                </div>
              </div>
              <div class="file-toolbar ui-row">
                <?php if ($canPreview): ?>
                  <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-preview-file data-preview-url="/files/preview.php?id=<?= e(rawurlencode((string)$item['enc_id'])) ?>&amp;share=<?= e($token) ?>" data-ext="<?= e($ext) ?>" data-name="<?= e($item['names']) ?>">预览</button>
                <?php endif; ?>
                <?php if ($canDownload): ?>
                  <a class="ui-btn ui-btn--sm" href="/shared/<?= e($token) ?>/download?file=<?= e(rawurlencode((string)$item['enc_id'])) ?>" data-lease-download data-lease-share="<?= e($token) ?>" data-lease-file="<?= e((string)$item['enc_id']) ?>" data-lease-name="<?= e($item['names']) ?>">下载</a>
                <?php endif; ?>
              </div>
              <span></span>
            </div>
          <?php endforeach; ?>
          <?php if ($count === 0): ?>
            <div class="ui-state"><div class="ui-state__title">这个卷宗里还没有内容</div><div class="ui-state__desc">分享者尚未放入文件。</div></div>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>
<?php endif; ?>
  </main>
