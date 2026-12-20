<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\FileRepository;
use App\Storage\LocalStorage;
use App\Storage\StorageManager;
use RuntimeException;

/**
 * 缩略图生成（P2 A-08 队列任务执行体；基于 GD，输出 storage/thumbnails/<fileid>.jpg）
 */
final class ThumbnailService
{
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    private const MAX_SOURCE_BYTES = 20 * 1024 * 1024;
    private const MAX_EDGE = 240;

    /** @return array{fileid:string,thumb:string,width:int,height:int} */
    public static function generate(string $fileId): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $fileId)) {
            throw new RuntimeException('invalid file id');
        }
        $file = (new FileRepository())->findById($fileId);
        if ($file === null) {
            throw new RuntimeException('file not found');
        }
        $ext = strtolower(pathinfo((string)$file['names'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::IMAGE_EXTENSIONS, true)) {
            throw new RuntimeException('not an image file');
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            throw new RuntimeException('gd extension is not available');
        }
        $target = StorageManager::forRecord((string)$file['asets']);
        if ($target['storage'] instanceof LocalStorage) {
            $path = $target['storage']->pathFor($target['key']);
            if (!is_file($path)) {
                throw new RuntimeException('source image not found');
            }
            $size = filesize($path);
            if ($size !== false && $size > self::MAX_SOURCE_BYTES) {
                throw new RuntimeException('source image too large');
            }
            $data = file_get_contents($path);
        } else {
            $url = $target['storage']->presignedUrl($target['key'], 300);
            $data = $url !== '' ? @file_get_contents($url) : false;
        }
        if (!is_string($data) || $data === '' || strlen($data) > self::MAX_SOURCE_BYTES) {
            throw new RuntimeException('unable to read source image');
        }
        $source = @imagecreatefromstring($data);
        if ($source === false) {
            throw new RuntimeException('unable to decode image');
        }
        $srcW = imagesx($source);
        $srcH = imagesy($source);
        $scale = min(1.0, self::MAX_EDGE / max(1, $srcW), self::MAX_EDGE / max(1, $srcH));
        $dstW = max(1, (int)round($srcW * $scale));
        $dstH = max(1, (int)round($srcH * $scale));
        $dst = imagecreatetruecolor($dstW, $dstH);
        $white = imagecolorallocate($dst, 246, 242, 233);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $source, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
        $dir = CSD_STORAGE_PATH . '/thumbnails';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            imagedestroy($dst);
            imagedestroy($source);
            throw new RuntimeException('unable to create thumbnail directory');
        }
        $thumbName = 'thumbnails/' . $fileId . '.jpg';
        $thumbPath = CSD_STORAGE_PATH . '/' . $thumbName;
        $ok = imagejpeg($dst, $thumbPath, 75);
        imagedestroy($dst);
        imagedestroy($source);
        if (!$ok) {
            throw new RuntimeException('unable to write thumbnail');
        }
        return ['fileid' => $fileId, 'thumb' => $thumbName, 'width' => $dstW, 'height' => $dstH];
    }
}
