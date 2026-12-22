<?php
/** @var array<string,mixed> $snapshot @var array<string,mixed> $thresholds @var array<int,int> $windowOptions */
$http = $snapshot['http'] ?? [];
$php = $snapshot['php'] ?? [];
$queue = $snapshot['queue'] ?? [];
$payment = $snapshot['payment'] ?? [];
$alerts = is_array($snapshot['alerts'] ?? null) ? $snapshot['alerts'] : [];
$topRoutes = is_array($snapshot['top_5xx_routes'] ?? null) ? $snapshot['top_5xx_routes'] : [];
$paymentFailures = is_array($payment['recent_failures'] ?? null) ? $payment['recent_failures'] : [];
$deadJobs = is_array($snapshot['queue_recent_dead'] ?? null) ? $snapshot['queue_recent_dead'] : [];
$alertHistory = is_array($snapshot['alert_history'] ?? null) ? $snapshot['alert_history'] : [];
$window = (int)($snapshot['window_minutes'] ?? 5);
$hasUnavailable = !empty($http['unavailable']);
$percent = static fn (float $v): string => number_format($v * 100, 2) . '%';
$severityLabels = ['critical' => '紧急', 'warning' => '注意', 'info' => '提示'];
$jobLabels = [
    'CleanupUploadsJob' => '清理过期上传', 'CleanupTempFilesJob' => '清理临时文件',
    'CleanupTrashJob' => '清理回收站', 'FlushAuditFallbackJob' => '补写审计记录',
    'ReconcileOrdersJob' => '核对订单', 'GenerateThumbnailJob' => '生成缩略图',
    'BuildZipJob' => '打包下载',
];
$alertTitles = [
    'http_5xx_count' => '服务异常请求', 'http_5xx_rate' => '服务异常占比',
    'php_fatal' => '系统严重错误', 'php_warning' => '系统警告', 'php_error_rate' => '系统错误率',
    'queue_backlog' => '待处理任务积压', 'queue_delayed' => '延后任务积压',
    'queue_dead' => '任务执行失败', 'pay_notify_fail' => '支付通知失败',
];
$plainText = static fn (string $text): string => trim(strtr($text, [
    '5xx' => '服务端异常', 'PHP 致命错误/未捕获异常' => '系统严重错误',
    'PHP 致命错误' => '系统严重错误', 'PHP 警告' => '系统警告',
    'PHP 错误率' => '系统错误率', 'PHP' => '系统',
    '队列死信' => '失败任务', '延迟队列积压' => '延后任务积压', '队列积压' => '任务积压',
    'Webhook' => '通知接口', 'JSON' => '数据',
]));
$briefError = static function (string $text): string {
    $text = preg_replace('#(?:[A-Za-z]:\\\\[^\s]+|/[^\s:]+)#u', '', $text) ?? '';
    $text = trim(strtr($text, ['Exception' => '异常', 'Error' => '错误', 'Redis' => '缓存', 'SQL' => '数据库']));
    return $text === '' ? '执行未成功，详情见日志' : mb_substr($text, 0, 80, 'UTF-8');
};
?>
<div class="section-head"><span class="section-head__num">08 — 运行监控</span><h2>运行监控</h2><span class="section-head__note">MONITOR / 近 <?= $window ?> 分钟</span></div>
<div class="ui-stack">
  <section class="dossier <?= empty($alerts) ? 'dossier--accent' : '' ?>">
    <div class="dossier-sheet__head">
      <div>
        <span class="micro-label">STATUS / 运行状态</span>
        <h1 style="font-size:26px;margin-top:8px"><?= empty($alerts) ? '档案局运行平稳' : ('当前有 ' . count($alerts) . ' 项告警需要处理') ?></h1>
        <p class="ui-muted" style="margin-top:8px">窗口：<?= e((string)($snapshot['window_start'] ?? '')) ?> → <?= e((string)($snapshot['generated_at'] ?? '')) ?><?= $hasUnavailable ? '（部分数据暂不可用）' : '' ?></p>
      </div>
      <div class="seal" aria-hidden="true"><?= empty($alerts) ? '正常<br>OK' : '告警<br>ALERT' ?></div>
    </div>
    <div class="ui-row" style="margin-top:var(--space-4)">
      <?php foreach ($windowOptions as $opt): ?>
        <a class="ui-btn ui-btn--sm <?= $opt === $window ? '' : 'ui-btn--ghost' ?>" href="monitor.php?window=<?= (int)$opt ?>">近 <?= (int)$opt ?> 分钟</a>
      <?php endforeach; ?>
      <a class="ui-btn ui-btn--ghost ui-btn--sm" href="monitor.php?window=<?= $window ?>">刷新</a>
      <a class="ui-btn ui-btn--ghost ui-btn--sm" href="monitor.php?window=<?= $window ?>&amp;format=json">数据接口</a>
    </div>
    <?php if (!empty($alerts)): ?>
      <div class="ui-stack" style="margin-top:var(--space-4);gap:var(--space-2)">
        <?php foreach ($alerts as $alert): ?>
          <div class="ui-alert">
            <div>
              <strong><?= e((string)($alert['title'] ?? $alert['key'] ?? '告警')) ?></strong>
              <span class="ui-badge ui-badge--warning" style="margin-left:8px"><?= e($severityLabels[(string)($alert['severity'] ?? 'warning')] ?? '注意') ?></span>
              <div class="ui-muted ui-text-sm" style="margin-top:4px"><?= e($plainText((string)($alert['message'] ?? ''))) ?></div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="stat-strip">
    <div class="stat"><div class="stat__value"><?= (int)($http['total'] ?? 0) ?></div><div class="stat__label">请求总数</div></div>
    <div class="stat"><div class="stat__value"><?= (int)($http['s5xx'] ?? 0) ?></div><div class="stat__label">服务异常请求（<?= $percent((float)($http['5xx_rate'] ?? 0)) ?>）</div></div>
    <div class="stat"><div class="stat__value"><?= (int)($php['warnings'] ?? 0) ?> / <?= (int)($php['fatals'] ?? 0) ?></div><div class="stat__label">系统警告 / 严重错误</div></div>
    <div class="stat"><div class="stat__value"><?= (int)($queue['ready'] ?? 0) ?></div><div class="stat__label">待处理任务（延后 <?= (int)($queue['delayed'] ?? 0) ?> · 失败 <?= (int)($queue['dead'] ?? 0) ?>）</div></div>
    <div class="stat"><div class="stat__value"><?= (int)($payment['notify_fail'] ?? 0) ?></div><div class="stat__label">支付通知失败（成功 <?= (int)($payment['notify_ok'] ?? 0) ?>）</div></div>
  </section>

  <div class="ui-grid ui-grid--2">
    <section class="dossier">
      <div class="dossier-sheet__head">
        <div><span class="micro-label">REQUESTS / 请求分布</span><h2 style="font-size:18px;margin-top:6px">异常请求分布</h2></div>
      </div>
      <div class="ui-table-wrap" style="margin-top:var(--space-3)">
        <table class="ui-table">
          <thead><tr><th>路由</th><th>次数</th></tr></thead>
          <tbody>
            <?php if (empty($topRoutes)): ?>
              <tr class="ui-table__empty"><td colspan="2"><div class="ui-state"><div class="ui-state__title">窗口内无异常请求</div></div></td></tr>
            <?php else: foreach ($topRoutes as $route): ?>
              <tr>
                <td class="ui-text-sm"><code><?= e((string)$route['route']) ?></code></td>
                <td><strong><?= (int)$route['count'] ?></strong></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
      <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)">平均响应 <?= e((string)($http['avg_ms'] ?? 0)) ?> 毫秒 · 响应超过 5 秒 <?= (int)($http['slow'] ?? 0) ?> 次 · 成功 <?= (int)($http['s2xx'] ?? 0) ?> / 跳转 <?= (int)($http['s3xx'] ?? 0) ?> / 请求有误 <?= (int)($http['s4xx'] ?? 0) ?></p>
    </section>

    <section class="dossier">
      <div class="dossier-sheet__head">
        <div><span class="micro-label">ALERTS / 阈值</span><h2 style="font-size:18px;margin-top:6px">告警规则</h2></div>
      </div>
      <div class="ui-table-wrap" style="margin-top:var(--space-3)">
        <table class="ui-table">
          <thead><tr><th>指标</th><th>阈值</th></tr></thead>
          <tbody>
            <tr><td>服务异常请求次数（窗口内）</td><td>≥ <?= (int)$thresholds['http_5xx_min'] ?> 次</td></tr>
            <tr><td>服务异常请求占比</td><td>≥ <?= $percent((float)$thresholds['http_5xx_rate']) ?>（请求数 ≥ <?= (int)$thresholds['http_5xx_min_requests'] ?>）</td></tr>
            <tr><td>系统严重错误</td><td>≥ <?= (int)$thresholds['php_fatal_min'] ?> 次</td></tr>
            <tr><td>系统警告</td><td>≥ <?= (int)$thresholds['php_warning_min'] ?> 次</td></tr>
            <tr><td>系统错误率</td><td>≥ <?= $percent((float)$thresholds['php_error_rate']) ?>（请求数 ≥ <?= (int)$thresholds['php_rate_min_requests'] ?>）</td></tr>
            <tr><td>待处理 / 延后 / 失败任务</td><td>&gt; <?= (int)$thresholds['queue_ready_max'] ?> / &gt; <?= (int)$thresholds['queue_delayed_max'] ?> / &gt; <?= (int)$thresholds['queue_dead_max'] ?></td></tr>
            <tr><td>支付通知失败（窗口内）</td><td>≥ <?= (int)$thresholds['pay_notify_fail_min'] ?> 次</td></tr>
            <tr><td>告警冷却 / 通知推送</td><td><?= (int)$thresholds['alert_cooldown_sec'] ?> 秒 / <?= $thresholds['alert_webhook'] !== '' ? '已配置' : '未配置' ?></td></tr>
          </tbody>
        </table>
      </div>
      <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)">告警阈值由站点配置决定，调整后在下一个统计窗口生效；通知推送地址同样在站点配置中维护。</p>
    </section>
  </div>

  <div class="ui-grid ui-grid--2">
    <section class="dossier">
      <div class="dossier-sheet__head">
        <div><span class="micro-label">TASKS / 任务</span><h2 style="font-size:18px;margin-top:6px">后台任务状态</h2></div>
      </div>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">待处理 <?= (int)($queue['ready'] ?? 0) ?> · 延后 <?= (int)($queue['delayed'] ?? 0) ?> · 失败 <?= (int)($queue['dead'] ?? 0) ?><?= empty($queue['available']) ? ' · 任务统计暂不可用' : '' ?></p>
      <div class="ui-table-wrap" style="margin-top:var(--space-3)">
        <table class="ui-table">
          <thead><tr><th>时间</th><th>任务</th><th>说明</th></tr></thead>
          <tbody>
            <?php if (empty($deadJobs)): ?>
              <tr class="ui-table__empty"><td colspan="3"><div class="ui-state"><div class="ui-state__title">暂无失败任务</div></div></td></tr>
            <?php else: foreach ($deadJobs as $job): ?>
              <tr>
                <td class="ui-muted ui-text-sm ui-nowrap"><?= e((string)($job['at'] ?? '')) ?></td>
                <td class="ui-text-sm"><?= e($jobLabels[(string)($job['class'] ?? '')] ?? '后台任务') ?></td>
                <td class="ui-muted ui-text-sm"><?= e($briefError((string)($job['error'] ?? ''))) ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <section class="dossier">
      <div class="dossier-sheet__head">
        <div><span class="micro-label">PAYMENT / 支付通知</span><h2 style="font-size:18px;margin-top:6px">最近失败通知</h2></div>
      </div>
      <div class="ui-table-wrap" style="margin-top:var(--space-3)">
        <table class="ui-table">
          <thead><tr><th>时间</th><th>订单号</th><th>原因</th></tr></thead>
          <tbody>
            <?php if (empty($paymentFailures)): ?>
              <tr class="ui-table__empty"><td colspan="3"><div class="ui-state"><div class="ui-state__title">暂无支付通知失败记录</div></div></td></tr>
            <?php else: foreach ($paymentFailures as $fail): ?>
              <tr>
                <td class="ui-muted ui-text-sm ui-nowrap"><?= e((string)($fail['at'] ?? '')) ?></td>
                <td class="ui-text-sm"><code><?= e((string)($fail['order'] ?? '')) ?></code></td>
                <td class="ui-muted ui-text-sm"><?= e($briefError((string)($fail['reason'] ?? ''))) ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>

  <section class="dossier">
    <div class="dossier-sheet__head">
      <div><span class="micro-label">HISTORY / 告警记录</span><h2 style="font-size:18px;margin-top:6px">最近已派发告警</h2></div>
    </div>
    <div class="ui-table-wrap" style="margin-top:var(--space-3)">
      <table class="ui-table">
        <thead><tr><th>时间</th><th>级别</th><th>告警</th><th>详情</th></tr></thead>
        <tbody>
          <?php if (empty($alertHistory)): ?>
            <tr class="ui-table__empty"><td colspan="4"><div class="ui-state"><div class="ui-state__title">暂无已派发告警</div></div></td></tr>
          <?php else: foreach ($alertHistory as $item): ?>
            <tr>
              <td class="ui-muted ui-text-sm ui-nowrap"><?= e((string)($item['at'] ?? '')) ?></td>
              <td><span class="ui-badge ui-badge--warning"><?= e($severityLabels[(string)($item['severity'] ?? 'warning')] ?? '注意') ?></span></td>
              <td class="ui-text-sm"><strong><?= e($alertTitles[(string)($item['key'] ?? '')] ?? $plainText((string)($item['title'] ?? ''))) ?></strong></td>
              <td class="ui-muted ui-text-sm"><?= e($plainText((string)($item['message'] ?? ''))) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
