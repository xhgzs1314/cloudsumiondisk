<?php
/** @var array<string,string> $filters @var array<int,array<string,mixed>> $rows @var int $total */
?>
<div class="section-head"><span class="section-head__num">07 — 审计日志</span><h2>审计日志</h2><span class="section-head__note">AUDIT / 共 <?= (int)$total ?> 条</span></div>
<div class="ui-stack">
  <section class="dossier">
    <form method="get" action="audit.php" class="ui-form ui-form-grid">
      <div class="ui-field"><label class="ui-field__label" for="audit_action">动作</label><input class="ui-field__control" id="audit_action" name="action" value="<?= e($filters['action'] ?? '') ?>" placeholder="如 login / file_delete"></div>
      <div class="ui-field"><label class="ui-field__label" for="audit_actor">操作者</label><input class="ui-field__control" id="audit_actor" name="actor" value="<?= e($filters['actor'] ?? '') ?>" placeholder="用户 ID"></div>
      <div class="ui-field"><label class="ui-field__label" for="audit_from">起始时间</label><input class="ui-field__control" id="audit_from" name="from" value="<?= e($filters['from'] ?? '') ?>" placeholder="2026-12-01 00:00:00"></div>
      <div class="ui-field"><label class="ui-field__label" for="audit_to">结束时间</label><input class="ui-field__control" id="audit_to" name="to" value="<?= e($filters['to'] ?? '') ?>" placeholder="2026-12-31 23:59:59"></div>
      <div class="ui-row" style="grid-column:1/-1"><button class="ui-btn" type="submit">检索</button><a class="ui-btn ui-btn--ghost" href="audit.php">重置</a></div>
    </form>
  </section>
  <section class="dossier dossier--accent">
    <div class="ui-table-wrap">
      <table class="ui-table">
        <thead><tr><th>时间</th><th>动作</th><th>操作者</th><th>对象</th><th>详情</th><th>IP</th></tr></thead>
        <tbody>
          <?php if (empty($rows)): ?>
            <tr class="ui-table__empty"><td colspan="6"><div class="ui-state"><div class="ui-state__title">暂无审计记录</div></div></td></tr>
          <?php else: foreach ($rows as $x): ?>
            <tr>
              <td class="ui-muted ui-text-sm ui-nowrap"><?= e($x['created_at']) ?></td>
              <td><strong class="ui-text-sm"><?= e($x['action']) ?></strong></td>
              <td><?= e($x['actor_id'] ?? '—') ?></td>
              <td class="ui-text-sm"><?= e(($x['target_type'] ?? '') . ($x['target_id'] !== '' ? ':' . $x['target_id'] : '')) ?></td>
              <td class="ui-muted ui-text-sm"><?= e(mb_substr((string)($x['detail'] ?? ''), 0, 120, 'UTF-8')) ?></td>
              <td class="ui-text-sm"><?= e($x['ip'] ?? '') ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
