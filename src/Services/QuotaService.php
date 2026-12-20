<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;
use App\Support\RedisClient;
use App\Support\Settings;

/**
 * 配额/流量/签到服务（P2 A-06）
 * - 上传前配额预占（Redis 锁 + 预留，失败释放）
 * - 下载流量计费与限速档位
 */
final class QuotaService
{
    private const RESERVE_TTL = 86400;

    /**
     * 校验并预占配额。返回 true 表示已预占（或已存在预占）。
     */
    public static function reserveUpload(string $uid, string $uploadId, int $bytes): bool
    {
        if (!\App\Support\Validator::uid($uid)) {
            return false;
        }
        $bytes = max(0, $bytes);
        $userRepo = new UserRepository();
        $user = $userRepo->findById($uid);
        if ($user === null) {
            return false;
        }
        $capacity = (float)($user['capacity'] ?? 0);
        $used = (float)($user['capacityed'] ?? 0);
        $vipActive = strtotime((string)($user['vip'] ?? '1970-01-01')) > time();
        $limit = $vipActive ? $capacity * 1.5 : $capacity;
        $requiredGb = $bytes / (1024 * 1024 * 1024);

        try {
            $redis = RedisClient::connection();
            $hashKey = 'csd:quota:reserved:' . $uid;
            $lockKey = 'csd:quota:lock:' . $uid;
            $field = hash('sha256', $uploadId);
            $locked = false;
            for ($i = 0; $i < 40; $i++) {
                if ($redis->set($lockKey, '1', ['nx', 'ex' => 5])) {
                    $locked = true;
                    break;
                }
                usleep(50000);
            }
            if (!$locked) {
                return false;
            }
            try {
                $existing = $redis->hGet($hashKey, $field);
                if (is_string($existing) && $existing !== '') {
                    return true; // 同一上传会话重复校验
                }
                $entries = $redis->hGetAll($hashKey);
                $reservedBytes = 0;
                $now = time();
                foreach ($entries as $key => $raw) {
                    $data = json_decode((string)$raw, true);
                    if (!is_array($data) || ($data['expires_at'] ?? 0) < $now) {
                        $redis->hDel($hashKey, (string)$key);
                        continue;
                    }
                    $reservedBytes += (int)($data['bytes'] ?? 0);
                }
                $projectedGb = $used + ($reservedBytes + $bytes) / (1024 * 1024 * 1024);
                if ($projectedGb > $limit + 1e-9) {
                    return false;
                }
                $redis->hSet($hashKey, $field, (string)json_encode([
                    'bytes' => $bytes,
                    'expires_at' => $now + self::RESERVE_TTL,
                    'upload_id' => $uploadId,
                ]));
                $redis->expire($hashKey, self::RESERVE_TTL * 2);
                return true;
            } finally {
                $redis->del($lockKey);
            }
        } catch (\Throwable $e) {
            // Redis 不可用时退化为直接检查当前配额（保持业务可用并写日志）
            \App\Support\Logger::error('quota reserve failed: ' . $e->getMessage());
            return ($used + $requiredGb) <= $limit + 1e-9;
        }
    }

    public static function releaseUpload(string $uid, string $uploadId): void
    {
        try {
            $redis = RedisClient::connection();
            $redis->hDel('csd:quota:reserved:' . $uid, hash('sha256', $uploadId));
        } catch (\Throwable $e) {
            // ignore
        }
    }

    public static function reservedBytes(string $uid): int
    {
        try {
            $redis = RedisClient::connection();
            $entries = $redis->hGetAll('csd:quota:reserved:' . $uid);
            $total = 0;
            $now = time();
            foreach ($entries as $raw) {
                $data = json_decode((string)$raw, true);
                if (is_array($data) && ($data['expires_at'] ?? 0) >= $now) {
                    $total += (int)($data['bytes'] ?? 0);
                }
            }
            return $total;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 长期会员到期判断。
     */
    public static function vipActive(array $user): bool
    {
        return strtotime((string)($user['vip'] ?? '1970-01-01 00:00:00')) > time();
    }

    /**
     * 下载流量计费（P2 A-06 迁移自 files/index.php rate_spendnum）。
     * @return array{0:bool,1:int} [是否允许, 标记：0=VIP 不限速, -1=普通限速, -2=访客限速]
     */
    public static function spendDownload(?string $uid, int $fileSizeBytes): array
    {
        $settings = Settings::get('website_array', []);
        $visitorLimitMb = (int)($settings['notlogined'] ?? 5);
        $fileSizeMb = $fileSizeBytes / (1024 * 1024);
        $fileSizeGb = $fileSizeBytes / (1024 * 1024 * 1024);
        if ($uid === null || $uid === '') {
            if ($fileSizeMb > $visitorLimitMb) {
                return [false, -1];
            }
            return [true, -2];
        }
        $userRepo = new UserRepository();
        $row = $userRepo->findById($uid);
        if ($row === null) {
            return [false, -1];
        }
        $rated = (float)($row['rated'] ?? 0);
        $rate = (float)($row['rate'] ?? 0);
        $vipActive = self::vipActive($row);
        $hasUsed = $rated + $fileSizeGb;
        if ($hasUsed > $rate) {
            if (!$vipActive) {
                return [false, -1];
            }
            if ($hasUsed > $rate * 1.5) {
                return [false, -1];
            }
        }
        $userRepo->addRated($uid, $fileSizeGb);
        return [true, $vipActive ? 0 : -1];
    }

    public static function downloadSpeed(int $fileSizeBytes, bool $isVip): int
    {
        $speeds = Settings::get('speed_download_arr', []);
        if ($isVip) {
            return $fileSizeBytes;
        }
        $mb = 1024 * 1024;
        if ($fileSizeBytes < $mb) {
            return (int)($speeds['a'] ?? 102400);
        }
        if ($fileSizeBytes < $mb * 5) {
            return (int)($speeds['b'] ?? 256000);
        }
        if ($fileSizeBytes < $mb * 10) {
            return (int)($speeds['c'] ?? 512000);
        }
        if ($fileSizeBytes < $mb * 50) {
            return (int)($speeds['d'] ?? 768000);
        }
        if ($fileSizeBytes < $mb * 100) {
            return (int)($speeds['e'] ?? 1224000);
        }
        if ($fileSizeBytes < $mb * 500) {
            return (int)($speeds['f'] ?? 1536000);
        }
        return (int)($speeds['g'] ?? 1836000);
    }

    /**
     * 每日签到（保持现有业务语义，P3 F-08 会单独修正为奖励方向）。
     * @return array{success:bool,message:string}
     */
    public static function dailyCheckin(string $uid): array
    {
        $repo = new UserRepository();
        $row = $repo->findById($uid);
        if ($row === null) {
            return ['success' => false, 'message' => '用户不存在或未登录。'];
        }
        if (date('Y-m-d', strtotime((string)$row['qddate'])) === date('Y-m-d')) {
            return ['success' => false, 'message' => '今日已签到，请明日再来。'];
        }
        $ratedNow = (float)($row['rated'] ?? 0);
        $delta = 0.1 + (0.3 - 0.1) * mt_rand() / mt_getrandmax();
        if ($ratedNow - $delta < 0) {
            $delta = $ratedNow;
        }
        $repo->updateSignin($uid, $ratedNow - $delta, date('Y-m-d'));
        $deltaMb = (string)round($delta * 1024);
        return ['success' => true, 'message' => '签到成功！已奖励下载流量' . $deltaMb . 'MB'];
    }
}
