<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\CdkRepository;
use App\Repositories\UserRepository;
use App\Support\Database;
use App\Support\Logger;

/**
 * 兑换码服务（P2 A-06）：事务内核销 + 会员时长顺延
 */
final class CdkService
{
    /** @return array{success:bool,message:string,words?:string} */
    public static function redeem(string $uid, string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            return ['success' => false, 'message' => 'error: invalid cdk'];
        }
        $cdkRepo = new CdkRepository();
        $userRepo = new UserRepository();
        try {
            $result = Database::transaction(function () use ($uid, $code, $cdkRepo, $userRepo) {
                $pdo = Database::pdo();
                $cdk = $cdkRepo->findByCodeForUpdate($pdo, $code);
                if ($cdk === null) {
                    return ['success' => false, 'message' => 'error: invalid cdk'];
                }
                $used = (int)($cdk['used'] ?? 0);
                $canuse = (int)($cdk['canuse'] ?? 0);
                if ($used >= $canuse) {
                    return ['success' => false, 'message' => 'error: cdk has been used'];
                }
                $user = $userRepo->findByIdForUpdate($pdo, $uid);
                if ($user === null) {
                    return ['success' => false, 'message' => 'error: invalid cdk'];
                }
                $cdkRepo->incrementUsed($pdo, $code);
                $hours = max(1, (int)($cdk['vips'] ?? 0));
                $now = new \DateTime();
                $current = new \DateTime((string)($user['vip'] ?? '1970-01-01 00:00:00'));
                $base = $current > $now ? clone $current : clone $now;
                $base->modify('+' . $hours . ' hours');
                $userRepo->updateVip($uid, $base->format('Y-m-d H:i:s'));
                return ['success' => true, 'message' => 'success: cdk used successfully', 'words' => (string)($cdk['words'] ?? '')];
            });
            if ($result['success']) {
                AuditService::record('cdk_redeem', 'cdk', $code, $uid, 'success');
            } else {
                AuditService::record('cdk_redeem', 'cdk', $code, $uid, 'failed: ' . $result['message']);
            }
            return $result;
        } catch (\Throwable $e) {
            Logger::error('cdk redeem failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: invalid cdk'];
        }
    }
}
