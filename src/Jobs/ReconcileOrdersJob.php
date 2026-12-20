<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\OrderRepository;
use App\Services\PaymentService;

/**
 * 待支付订单对账：向支付通道二次查单，已支付则幂等履约。
 */
final class ReconcileOrdersJob implements JobInterface
{
    public function handle(array $payload): array
    {
        $limit = max(1, (int)($payload['limit'] ?? 20));
        $orders = (new OrderRepository())->listPending($limit);
        $fulfilled = 0;
        $checked = 0;
        foreach ($orders as $order) {
            $outTradeNo = (string)$order['orders'];
            if (!\App\Support\Validator::orderNo($outTradeNo)) {
                continue;
            }
            $checked++;
            $result = PaymentService::reconcile($outTradeNo, true);
            if ($result['fulfilled']) {
                $fulfilled++;
            }
        }
        return ['checked' => $checked, 'fulfilled' => $fulfilled];
    }
}
