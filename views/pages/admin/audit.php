<?php
/** @var array<string,string> $filters @var array<int,array<string,mixed>> $rows @var int $total */

$actionLabels = [
    'admin_login' => '馆长登录', 'login' => '用户登录', 'logout' => '退出登录',
    'register' => '用户注册', 'password_reset' => '重置密码', 'checkin' => '每日签到',
    'file_upload' => '文件上传', 'file_update' => '修改文件', 'file_delete' => '删除文件',
    'file_move' => '移动文件', 'file_tags_update' => '修改标签', 'dir_create' => '新建目录',
    'dir_rename' => '重命名目录', 'dir_delete' => '删除目录', 'dir_move' => '移动目录',
    'share_create' => '创建分享', 'share_update' => '修改分享', 'share_delete' => '删除分享',
    'config_save' => '修改配置', 'config_upload_save' => '修改上传限制',
    'pay_notify' => '支付通知', 'order_create' => '创建订单', 'cdk_create' => '生成兑换码',
    'lease_grant' => '下载授权', 'lease_anomaly' => '下载异常',
];
$targetLabels = [
    'file' => '文件', 'dic' => '目录', 'user' => '用户', 'admin' => '馆长',
    'share' => '分享', 'config' => '配置', 'order' => '订单', 'cdk' => '兑换码',
    'report' => '举报', 'mail' => '邮件', 'metric' => '运行指标', 'dav' => '同步客户端',
];
$labelOf = static function (array $map, string $key, string $fallback): string {
    return $map[$key] ?? $fallback;
};
?>
<div class="section-head"><span class="section-head__num">07 — 审计日志</span><h2>审计日志</h2><span class="section-head__note">AUDIT / 共 <?= (int)$total ?> 条</span></div>
<div class="ui-stack">
  <section class="dossier">
    <form method="get" action="audit.php" class="ui-form ui-form-grid">
      <div class="ui-field"><label class="ui-field__label" for="audit_action">动作</label><input class="ui-field__control" id="audit_action" name="action" value="<?= e($filters['action'] ?? '') ?>" placeholder="如 登录 / 删除文件"></div>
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
              <td><strong class="ui-text-sm"><?= e($labelOf($actionLabels, (string)($x['action'] ?? ''), '其他操作')) ?></strong></td>
              <td><?= e($x['actor_id'] ?? '—') ?></td>
              <td class="ui-text-sm"><?php
                $targetId = (string)($x['target_id'] ?? '');
                echo e($labelOf($targetLabels, (string)($x['target_type'] ?? ''), '其他对象') . ($targetId !== '' ? ' · ' . $targetId : ''));
              ?></td>
              <td class="ui-muted ui-text-sm"><?= e(mb_substr((string)($x['detail'] ?? ''), 0, 120, 'UTF-8')) ?></td>
              <td class="ui-text-sm"><?= e($x['ip'] ?? '') ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
