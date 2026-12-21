<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\CdkRepository;
use App\Repositories\OrderRepository;
use App\Services\Payment\EpayCore;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Logger;
use App\Support\Metrics;
use App\Support\Settings;
use App\Support\Validator;

/**
 * 支付服务（P2 A-06 + 安全尾项：本地订单状态机 + 第三方订单状态二次查询）
 */
final class PaymentService
{
    private const DEFAULT_ENCRYPTED = 'pQxoxSBRm0s';

    /** @return array<string,array{amount:float,vips:int,words:string,name:string}> */
    public static function catalog(): array
    {
        return [
            'vip_month' => ['amount' => 25.00, 'vips' => 720, 'words' => 'VIP购物', 'name' => '会员天数订单Vx'],
        ];
    }

    /** @return array{apiurl:string,pid:string,key:string} */
    public static function epayConfig(): array
    {
        $settings = Settings::get('payment', []);
        if (!is_array($settings)) {
            $settings = [];
        }
        $payKey = (string)\App\Support\Config::get('pay_key', '');
        $decrypt = static function (string $value) use ($payKey): string {
            if ($value === '') {
                return '';
            }
            $plain = Crypto::encrypt($value, 'D', $payKey);
            return $plain !== '' ? $plain : $value;
        };
        $site = $decrypt((string)($settings['site'] ?? self::DEFAULT_ENCRYPTED));
        $pid = $decrypt((string)($settings['pid'] ?? self::DEFAULT_ENCRYPTED));
        $key = $decrypt((string)($settings['key'] ?? self::DEFAULT_ENCRYPTED));
        return ['apiurl' => $site, 'pid' => $pid, 'key' => $key];
    }

    /** @return array{site:string,pid:string,key:string} 明文配置供后台表单展示 */
    public static function adminConfig(): array
    {
        $cfg = self::epayConfig();
        return ['site' => $cfg['apiurl'], 'pid' => $cfg['pid'], 'key' => $cfg['key']];
    }

    public static function saveAdminConfig(string $site, string $pid, string $key): bool
    {
        $payKey = (string)\App\Support\Config::get('pay_key', '');
        $site = trim($site);
        $pid = trim($pid);
        $key = trim($key);
        if ($site === '' || !filter_var($site, FILTER_VALIDATE_URL)) {
            return false;
        }
        $site = rtrim($site, '/') . '/';
        $ok = Settings::update('payment', [
            'site' => Crypto::encrypt($site, 'E', $payKey),
            'pid' => Crypto::encrypt($pid, 'E', $payKey),
            'key' => Crypto::encrypt($key, 'E', $payKey),
        ]);
        if ($ok) {
            AuditService::record('payment_config_save', 'payment', 'yzf', null, 'site=' . $site);
        }
        return $ok;
    }

    /**
     * 发起支付：金额与商品由服务端决定，写入本地 pending 订单（P3 F-04 绑定登录用户）。
     * @param array<string,mixed> $post
     * @return array{ok:bool,html?:string,message?:string,out_trade_no?:string}
     */
    public static function checkout(array $post, ?string $buyerUid = null): array
    {
        $outTradeNo = trim((string)($post['rmoney'] ?? ''));
        if (!Validator::orderNo($outTradeNo)) {
            return ['ok' => false, 'message' => '订单号格式不正确'];
        }
        $productKey = 'vip_month';
        $catalog = self::catalog();
        $product = $catalog[$productKey];
        $contact = trim((string)($post['param'] ?? ''));
        if (mb_strlen($contact) > 120) {
            $contact = mb_substr($contact, 0, 120);
        }
        $type = trim((string)($post['type'] ?? ''));
        if (!in_array($type, ['alipay', 'qqpay', 'wxpay', 'ustd'], true)) {
            $type = 'alipay';
        }
        $name = trim((string)($post['sname'] ?? ''));
        if ($name === '') {
            $name = $product['name'];
        }
        $whereFrom = trim((string)($post['wherefrompage'] ?? '/console/vips.php'));
        if ($whereFrom === '' || preg_match('/[\r\n]/', $whereFrom)) {
            $whereFrom = '/console/vips.php';
        }
        $ifCheckWrite = trim((string)($post['ifcheckwrite'] ?? 'w'));
        if (!in_array($ifCheckWrite, ['w', 'd'], true)) {
            $ifCheckWrite = 'w';
        }
        $repo = new OrderRepository();
        $existing = $repo->findByNo($outTradeNo);
        if ($existing !== null && ($existing['status'] ?? '') === 'paid') {
            return ['ok' => false, 'message' => '该订单已支付'];
        }
        if ($existing !== null && !empty($existing['user_id']) && $buyerUid !== null && $buyerUid !== ''
            && (string)$existing['user_id'] !== $buyerUid) {
            return ['ok' => false, 'message' => '订单号已被占用，请刷新后重试'];
        }
        if ($existing === null) {
            try {
                $repo->insertPending($outTradeNo, $productKey, (float)$product['amount'], $contact, $buyerUid);
            } catch (\Throwable $e) {
                Logger::warning('pending order insert failed: ' . $e->getMessage());
            }
        } elseif ($buyerUid !== null && $buyerUid !== '' && empty($existing['user_id'])) {
            $repo->updateStatus($outTradeNo, 'pending');
            // 兼容旧 pending 订单无 user_id 时补写归属（保持幂等键不变）
            try {
                \App\Support\Database::pdo()->prepare('UPDATE `orders` SET `user_id` = ? WHERE `orders` = ? AND (`user_id` IS NULL OR `user_id` = \'\')')
                    ->execute([$buyerUid, $outTradeNo]);
            } catch (\Throwable $e) {
                Logger::warning('pending order owner bind failed: ' . $e->getMessage());
            }
        }
        $cfg = self::epayConfig();
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $base = $scheme . '://' . $host . '/';
        $param = urlencode($contact . '|' . $productKey . '|' . $whereFrom . '|' . $ifCheckWrite);
        $epay = new EpayCore($cfg);
        $html = $epay->pagePay([
            'pid' => $cfg['pid'],
            'type' => $type,
            'notify_url' => $base . 'pay-api/yzf/notify_url.php',
            'return_url' => $base . 'pay-api/yzf/return_url.php',
            'out_trade_no' => $outTradeNo,
            'name' => $name,
            'money' => number_format((float)$product['amount'], 2, '.', ''),
            'param' => $param,
        ]);
        AuditService::record('payment_checkout', 'order', $outTradeNo, $buyerUid, 'amount=' . $product['amount']);
        return ['ok' => true, 'html' => $html, 'out_trade_no' => $outTradeNo];
    }

    /**
     * 异步通知处理。
     * @param array<string,mixed> $query
     * @return array{ok:bool,msg:string}
     */
    public static function handleNotify(array $query): array
    {
        $epay = new EpayCore(self::epayConfig());
        $outTradeNo = (string)($query['out_trade_no'] ?? '');
        if (!$epay->verify($query)) {
            AuditService::record('payment', 'notify', $outTradeNo, null, 'verify failed');
            Metrics::recordPaymentNotify(false, $outTradeNo, 'verify failed');
            return ['ok' => false, 'msg' => 'verify failed'];
        }
        $tradeStatus = (string)($query['trade_status'] ?? '');
        $money = isset($query['money']) ? (float)$query['money'] : 0.0;
        $param = isset($query['param']) ? urldecode((string)$query['param']) : '';
        $parts = explode('|', $param);
        $productKey = isset($parts[1]) && $parts[1] !== '' ? (string)$parts[1] : 'vip_month';
        $userParam = isset($parts[0]) ? (string)$parts[0] : '';
        if ($tradeStatus !== 'TRADE_SUCCESS' || $outTradeNo === '') {
            Metrics::recordPaymentNotify(false, $outTradeNo, 'invalid trade status');
            return ['ok' => false, 'msg' => 'invalid trade status'];
        }
        $result = self::fulfill($outTradeNo, $productKey, $userParam, $money);
        Metrics::recordPaymentNotify((bool)$result['ok'], $outTradeNo, (bool)$result['ok'] ? '' : (string)($result['msg'] ?? ''));
        return $result;
    }

    /**
     * 履约：orders 主键幂等，事务内写入 paid 状态与 CDK。
     * @return array{ok:bool,msg:string,cdk:string}
     */
    public static function fulfill(string $outTradeNo, string $productKey, string $userParam, float $paidAmount, ?string $buyerId = null): array
    {
        $catalog = self::catalog();
        if (!isset($catalog[$productKey])) {
            return ['ok' => false, 'msg' => 'unknown product', 'cdk' => ''];
        }
        $product = $catalog[$productKey];
        if (abs($paidAmount - (float)$product['amount']) > 0.01) {
            AuditService::record('payment', 'order', $outTradeNo, $buyerId, 'amount mismatch: ' . $paidAmount);
            return ['ok' => false, 'msg' => 'amount mismatch', 'cdk' => ''];
        }
        if (!Validator::orderNo($outTradeNo)) {
            return ['ok' => false, 'msg' => 'invalid order no', 'cdk' => ''];
        }
        $cdkCode = $outTradeNo . '_' . $productKey;
        $orderRepo = new OrderRepository();
        $cdkRepo = new CdkRepository();
        try {
            $result = Database::transaction(function () use ($outTradeNo, $productKey, $product, $userParam, $paidAmount, $cdkCode, $orderRepo, $cdkRepo, $buyerId) {
                $pdo = Database::pdo();
                $existing = $orderRepo->findByNoForUpdate($pdo, $outTradeNo);
                if ($existing !== null && ($existing['status'] ?? '') === 'paid') {
                    return ['ok' => true, 'msg' => 'already fulfilled', 'cdk' => (string)($existing['callway'] ?? $cdkCode)];
                }
                if (!$cdkRepo->exists($cdkCode)) {
                    $cdkRepo->insert($cdkCode, 0, 1, (int)$product['vips'], (string)$product['words']);
                }
                $orderRepo->markPaid($pdo, $outTradeNo, $productKey, $cdkCode, $paidAmount, $userParam, date('Y-m-d H:i:s'), $buyerId);
                return ['ok' => true, 'msg' => 'fulfilled', 'cdk' => $cdkCode];
            });
            AuditService::record('payment', 'order', $outTradeNo, $buyerId, 'fulfilled amount=' . $product['amount']);
            return $result;
        } catch (\Throwable $e) {
            Logger::error('payment fulfill failed: ' . $e->getMessage());
            AuditService::record('payment', 'order', $outTradeNo, $buyerId, 'failed: ' . $e->getMessage());
            // 并发重放：唯一键冲突后读取已履约订单
            $existing = $orderRepo->findByNo($outTradeNo);
            if ($existing !== null && ($existing['status'] ?? '') === 'paid') {
                return ['ok' => true, 'msg' => 'already fulfilled', 'cdk' => (string)($existing['callway'] ?? $cdkCode)];
            }
            return ['ok' => false, 'msg' => 'fulfill error', 'cdk' => ''];
        }
    }

    /**
     * 同步跳转页：只读状态；若本地仍 pending 则尝试向通道二次查询订单状态并按结果幂等履约。
     * @param array<string,mixed> $query
     * @return array{ok:bool,message:string,location:string}
     */
    public static function handleReturn(array $query): array
    {
        $epay = new EpayCore(self::epayConfig());
        $param = isset($query['param']) ? urldecode((string)$query['param']) : '';
        $parts = explode('|', $param);
        $location = isset($parts[2]) && $parts[2] !== '' ? (string)$parts[2] : '/console/vips.php';
        if (!str_starts_with($location, '/') && !str_starts_with($location, 'http')) {
            $location = '/console/vips.php';
        }
        if (!$epay->verify($query) || (string)($query['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
            return ['ok' => false, 'message' => '支付未完成或签名校验失败', 'location' => $location];
        }
        $outTradeNo = (string)($query['out_trade_no'] ?? '');
        $order = (new OrderRepository())->findByNo($outTradeNo);
        if ($order !== null && ($order['status'] ?? '') === 'paid') {
            return ['ok' => true, 'message' => '支付已确认，CDK 已发放。', 'location' => $location];
        }
        $reconcile = self::reconcile($outTradeNo, true);
        if ($reconcile['fulfilled']) {
            return ['ok' => true, 'message' => '支付已确认，CDK 已发放。', 'location' => $location];
        }
        return ['ok' => true, 'message' => '支付已提交，请稍候；到账后 CDK 将以异步通知结果为准。', 'location' => $location];
    }

    /**
     * 支付订单对账：本地 pending 时向第三方通道二次查单；不可用则明确降级。
     * @return array{fulfilled:bool,status:string,message:string}
     */
    public static function reconcile(string $outTradeNo, bool $forceRemote = true): array
    {
        $orderRepo = new OrderRepository();
        $order = $orderRepo->findByNo($outTradeNo);
        if ($order === null) {
            return ['fulfilled' => false, 'status' => 'unknown', 'message' => 'order not found'];
        }
        if (($order['status'] ?? '') === 'paid') {
            return ['fulfilled' => true, 'status' => 'paid', 'message' => 'already paid'];
        }
        if (!$forceRemote) {
            return ['fulfilled' => false, 'status' => (string)($order['status'] ?? 'pending'), 'message' => 'local pending'];
        }
        $cfg = self::epayConfig();
        if ($cfg['apiurl'] === '' || $cfg['pid'] === '' || $cfg['key'] === '') {
            return ['fulfilled' => false, 'status' => 'degraded', 'message' => 'epay config incomplete'];
        }
        try {
            $remote = (new EpayCore($cfg))->queryByOutTradeNo($outTradeNo);
        } catch (\Throwable $e) {
            return ['fulfilled' => false, 'status' => 'degraded', 'message' => 'remote query unavailable'];
        }
        if (!isset($remote['status']) || (int)$remote['status'] !== 1) {
            return ['fulfilled' => false, 'status' => 'pending', 'message' => 'remote order not paid'];
        }
        $remoteMoney = isset($remote['money']) ? (float)$remote['money'] : 0.0;
        $productKey = (string)($order['order_name'] ?? 'vip_month');
        if ($productKey === '' || $productKey === '会员天数订单Vx') {
            $productKey = 'vip_month';
        }
        $result = self::fulfill($outTradeNo, $productKey, (string)($order['user_id'] ?? ''), $remoteMoney);
        if ($result['ok']) {
            AuditService::record('payment', 'order', $outTradeNo, null, 'reconciled by remote query');
            return ['fulfilled' => true, 'status' => 'paid', 'message' => 'reconciled'];
        }
        return ['fulfilled' => false, 'status' => 'pending', 'message' => $result['msg']];
    }
}
