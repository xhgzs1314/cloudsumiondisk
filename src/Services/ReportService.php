<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\ReportRepository;
use App\Support\Crypto;
use App\Support\Logger;
use App\Support\Validator;

/**
 * 举报服务（P2 A-06）
 */
final class ReportService
{
    /** @return array{success:bool,message:string} */
    public static function create(string $uid, string $encFileId, string $encBeUserId, string $fileName, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 200) {
            return ['success' => false, 'message' => 'error: invalid reason'];
        }
        $fileId = Crypto::decodeId($encFileId);
        $beUserId = Crypto::decryptWithKeyRing($encBeUserId);
        if ($fileId === '' || $beUserId === '' || $beUserId === 'null') {
            return ['success' => false, 'message' => 'error: report could not be sent'];
        }
        if (!Validator::fileName($fileName)) {
            $fileName = mb_substr(trim($fileName), 0, 180);
        }
        $repo = new ReportRepository();
        try {
            $id = self::generateId($repo);
            $repo->insert([
                'id' => $id,
                'fileid' => $fileId,
                'reason' => $reason,
                'filename' => $fileName,
                'timei' => date('Y-m-d H:i:s'),
                'userid' => $uid,
                'beuserid' => $beUserId,
            ]);
            AuditService::record('report_create', 'file', $fileId, $uid, 'reason=' . mb_substr($reason, 0, 60));
            return ['success' => true, 'message' => 'report has been sent'];
        } catch (\Throwable $e) {
            Logger::error('report failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: report could not be sent'];
        }
    }

    private static function generateId(ReportRepository $repo, int $length = 10): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        do {
            $id = $letters[random_int(0, strlen($letters) - 1)];
            for ($i = 1; $i < $length; $i++) {
                $id .= $chars[random_int(0, strlen($chars) - 1)];
            }
        } while ($repo->idExists($id));
        return $id;
    }
}
