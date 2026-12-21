<?php
/** @var array<int,array<string,mixed>> $files @var array<int,array<string,mixed>> $dirs @var string $message @var bool $messageOk @var int $retentionDays */
$total = count($files) + count($dirs);
function csd_trash_size(mixed $mb): string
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
        <div class="section-head"><span class="section-head__num">09 — 回收站</span><h2>回收站</h2><span class="section-head__note">TRASH / RESTORE</span></div>
        <?php if ($message !== ''): ?>
          <div class="ui-alert<?= $messageOk ? '' : ' ui-alert--warning' ?>" role="status" style="margin-bottom:var(--space-5)">
            <div><strong><?= $messageOk ? '操作完成' : '操作未完成' ?></strong><div class="ui-muted ui-text-sm" style="margin-top:4px"><?= e($message) ?></div></div>
          </div>
        <?php endif; ?>
        <div class="ui-alert" style="margin-bottom:var(--space-5)">
          <div><strong>保留期 <?= (int)$retentionDays ?> 天</strong><div class="ui-muted ui-text-sm" style="margin-top:4px">软删除的文件与卷宗在此保留 <?= (int)$retentionDays ?> 天，可随时恢复；到期后由队列任务自动彻底删除并释放容量与存储。</div></div>
        </div>

        <?php if ($total === 0): ?>
          <section class="dossier">
            <div class="ui-state">
              <div class="ui-state__icon" aria-hidden="true">◇</div>
              <div class="ui-state__title">回收站是空的</div>
              <div class="ui-state__desc">在文件管理中删除的条目会先出现在这里。</div>
              <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/console/upload.php">返回文件管理</a>
            </div>
          </section>
        <?php else: ?>
          <form method="post" action="/console/trash.php" data-trash-form>
            <?= csrf_field() ?>
            <section class="dossier dossier--accent">
              <div class="ui-row--between">
                <div><span class="micro-label">SELECTION / 选择</span><h2 style="font-size:20px;margin-top:6px">已删除条目（<?= $total ?>）</h2></div>
                <div class="ui-row">
                  <label class="ui-check"><input type="checkbox" data-check-all> 全选当前页</label>
                  <button class="ui-btn ui-btn--soft ui-btn--sm" type="submit" name="action" value="restore">恢复所选</button>
                  <button class="ui-btn ui-btn--ghost ui-btn--sm" type="submit" name="action" value="purge" data-confirm-purge="彻底删除后不可恢复，并会立即释放对应存储与容量。">彻底删除</button>
                </div>
              </div>

              <?php if (!empty($files)): ?>
                <h3 style="font-size:16px;margin-top:var(--space-5)">文件（<?= count($files) ?>）</h3>
                <div class="ui-table-wrap" style="margin-top:var(--space-3)">
                  <table class="ui-table">
                    <thead><tr><th scope="col">选择</th><th scope="col">档案名称</th><th scope="col">体积</th><th scope="col">删除时间</th><th scope="col">剩余</th></tr></thead>
                    <tbody>
                      <?php foreach ($files as $file): ?>
                        <tr>
                          <td><input type="checkbox" name="file_ids[]" value="<?= e($file['enc_id']) ?>" aria-label="选择文件 <?= e($file['names']) ?>" data-check-item></td>
                          <td><div class="ui-truncate" title="<?= e($file['names']) ?>"><?= e($file['names']) ?></div></td>
                          <td class="ui-nowrap"><?= e(csd_trash_size($file['sizes'] ?? 0)) ?></td>
                          <td class="ui-muted ui-text-sm ui-nowrap"><?= e($file['deleted_at']) ?></td>
                          <td><span class="ui-badge ui-badge--warning"><?= (int)$file['days_left'] ?> 天</span></td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>

              <?php if (!empty($dirs)): ?>
                <h3 style="font-size:16px;margin-top:var(--space-6)">卷宗（<?= count($dirs) ?>）</h3>
                <div class="ui-table-wrap" style="margin-top:var(--space-3)">
                  <table class="ui-table">
                    <thead><tr><th scope="col">选择</th><th scope="col">卷宗名称</th><th scope="col">原上级目录</th><th scope="col">删除时间</th><th scope="col">剩余</th></tr></thead>
                    <tbody>
                      <?php foreach ($dirs as $dir): ?>
                        <tr>
                          <td><input type="checkbox" name="dir_ids[]" value="<?= e($dir['id']) ?>" aria-label="选择卷宗 <?= e($dir['names']) ?>" data-check-item></td>
                          <td><span class="file-mark" aria-hidden="true" style="display:inline-grid;margin-right:8px"><?= e(($dir['icon'] ?? '') !== '' ? $dir['icon'] : 'DIR') ?></span><?= e($dir['names']) ?></td>
                          <td class="ui-muted ui-text-sm"><?= e($dir['dicfrom'] ?? '/') ?></td>
                          <td class="ui-muted ui-text-sm ui-nowrap"><?= e($dir['deleted_at']) ?></td>
                          <td><span class="ui-badge ui-badge--warning"><?= (int)$dir['days_left'] ?> 天</span></td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </section>
          </form>
        <?php endif; ?>
