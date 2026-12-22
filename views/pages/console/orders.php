<?php
/** @var array<int,array<string,mixed>> $rows @var string $message @var bool $messageOk */
$catalog = \App\Services\PaymentService::catalog();
$statusMap = [
    'pending' => ['待支付', 'ui-badge--warning'],
    'paid' => ['已支付', 'ui-badge--success'],
    'failed' => ['失败', 'ui-badge--danger'],
];
?>
        <div class="section-head"><span class="section-head__num">06 — 订单记录</span><h2>订单记录</h2><span class="section-head__note">ORDERS / PAYMENT</span></div>
        <?php if ($message !== ''): ?>
          <div class="ui-alert<?= $messageOk ? '' : ' ui-alert--warning' ?>" role="status" style="margin-bottom:var(--space-5)">
            <div><strong><?= $messageOk ? '订单状态已更新' : '订单状态查询结果' ?></strong><div class="ui-muted ui-text-sm" style="margin-top:4px"><?= e($message) ?></div></div>
          </div>
        <?php endif; ?>
        <section class="dossier dossier--accent">
          <div class="dossier-sheet__head">
            <div><span class="micro-label">HISTORY / 订单流水</span><h2 style="font-size:20px;margin-top:6px">我的订单</h2></div>
            <span class="ui-badge"><?= count($rows) ?> 笔</span>
          </div>
          <?php if (empty($rows)): ?>
            <div class="ui-state" style="margin-top:var(--space-5)">
              <div class="ui-state__title">还没有订单</div>
              <div class="ui-state__desc">前往会员中心可发起支付购买会员。</div>
              <a class="ui-btn ui-btn--sm" href="/console/vips.php">前往会员中心</a>
            </div>
          <?php else: ?>
            <div class="ui-table-wrap" style="margin-top:var(--space-4)">
              <table class="ui-table">
                <thead><tr><th scope="col">订单号</th><th scope="col">商品</th><th scope="col">金额</th><th scope="col">状态</th><th scope="col">兑换码 / 支付方式</th><th scope="col">时间</th><th scope="col">操作</th></tr></thead>
                <tbody>
                  <?php foreach ($rows as $order): $status = (string)($order['status'] ?? 'pending'); [$label, $badge] = $statusMap[$status] ?? [$status, '']; $productName = $catalog[(string)$order['order_name']]['name'] ?? (string)($order['order_name'] ?: '会员订单'); ?>
                    <tr>
                      <td class="ui-nowrap"><span class="ui-text-sm"><?= e((string)$order['orders']) ?></span></td>
                      <td><?= e($productName) ?></td>
                      <td class="ui-nowrap">¥<?= e(number_format((float)($order['amount'] ?? 0), 2, '.', '')) ?></td>
                      <td><span class="ui-badge <?= e($badge) ?>"><?= e($label) ?></span></td>
                      <td class="ui-muted ui-text-xs"><?= e((string)($order['callway'] ?? '')) ?></td>
                      <td class="ui-muted ui-text-sm ui-nowrap"><?= e((string)($order['paid_at'] ?: $order['finishtime'] ?: '—')) ?></td>
                      <td>
                        <?php if ($status === 'pending'): ?>
                          <form method="post" action="/console/orderstatus.php" class="ui-row" style="gap:6px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="order_no" value="<?= e((string)$order['orders']) ?>">
                            <button class="ui-btn ui-btn--soft ui-btn--sm" type="submit">刷新支付状态</button>
                          </form>
                        <?php else: ?>
                          <span class="ui-muted ui-text-xs">—</span>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
        <div class="announcement-board">
          <div class="announcement-board__header">支付说明 / PAYMENT NOTICE</div>
          <div class="announcement-board__content">
            <ul class="announcement-list">
              <li>支付成功后将自动发放兑换码，刷新支付状态不会重复发放。</li>
              <li>支付结果稍后可在订单页查看。</li>
            </ul>
          </div>
        </div>
