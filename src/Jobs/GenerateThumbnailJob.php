<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Services\ThumbnailService;

/**
 * 图片缩略图任务（P2 A-08）：失败可重试，状态可查询。
 */
final class GenerateThumbnailJob implements JobInterface
{
    public function handle(array $payload): array
    {
        $fileId = (string)($payload['file_id'] ?? '');
        return ThumbnailService::generate($fileId);
    }
}
