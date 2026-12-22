<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\FileRepository;
use App\Storage\StorageManager;
use App\Support\Crypto;
use App\Support\Validator;

/**
 * 在线预览服务（P3 F-06）
 * - 权限：控制台归属校验 / 分享链接（含密码解锁与范围）/ 分享空间（已解锁）
 * - 类型：图片、文本、视频；类型白名单 + 最大尺寸限制
 */
final class PreviewService
{
    public const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
    public const VIDEO_EXT = ['mp4', 'mov', 'webm', 'm4v', 'ogg'];
    public const TEXT_EXT = [
        'txt', 'md', 'markdown', 'log', 'json', 'csv', 'xml', 'yml', 'yaml', 'ini', 'conf', 'cfg',
        'js', 'mjs', 'cjs', 'ts', 'css', 'scss', 'html', 'htm', 'php', 'py', 'rb', 'java', 'go', 'c', 'h', 'cpp', 'sql', 'sh',
    ];
    public const MAX_IMAGE = 20 * 1024 * 1024;
    public const MAX_VIDEO = 1024 * 1024 * 1024;
    public const MAX_TEXT = 1024 * 1024;
    public const TEXT_PREVIEW_LIMIT = 262144;
    public const VIDEO_RANGE_CHUNK = 8 * 1024 * 1024;

    /**
     * @return array{ok:bool,status:int,error:string,mode?:string,mime?:string,ext?:string,file?:array<string,mixed>,target?:array<string,mixed>,size?:int}
     */
    public static function prepare(string $encId, ?string $viewerUid, string $shareToken = '', string $spaceToken = ''): array
    {
        $fileId = Crypto::decodeId($encId);
        if ($fileId === '' || !Validator::uid($fileId)) {
            return ['ok' => false, 'status' => 400, 'error' => '无效的文件编号'];
        }
        $fileRepo = new FileRepository();
        $file = $fileRepo->findById($fileId);
        if ($file === null) {
            return ['ok' => false, 'status' => 404, 'error' => '文件不存在或已删除'];
        }

        if ($shareToken !== '') {
            $link = ShareService::resolveLink($shareToken);
            if ($link['state'] !== 'active' || !isset($link['row'])) {
                $message = match ($link['state']) {
                    'expired' => '分享链接已过期',
                    'revoked' => '分享链接已撤销',
                    default => '分享链接无效',
                };
                return ['ok' => false, 'status' => ($link['state'] === 'missing' ? 404 : 403), 'error' => $message];
            }
            if (!ShareService::isLinkUnlocked($shareToken, $link['row'])) {
                return ['ok' => false, 'status' => 403, 'error' => '该分享需要访问密码'];
            }
            if (!ShareService::linkAccessAllowed($link['row'], $viewerUid)) {
                return ['ok' => false, 'status' => 403, 'error' => '该分享仅向已登录用户开放'];
            }
            if (!ShareService::linkAllowsFile($link['row'], $file)) {
                return ['ok' => false, 'status' => 403, 'error' => '文件不在该分享范围内'];
            }
        } elseif ($spaceToken !== '') {
            $pageData = ShareService::sharePageData($spaceToken);
            if ($pageData === null) {
                return ['ok' => false, 'status' => 404, 'error' => '分享空间不存在'];
            }
            if (!ShareService::isUnlocked($spaceToken, $pageData)) {
                return ['ok' => false, 'status' => 403, 'error' => '分享空间尚未解锁'];
            }
            if (($pageData['allow_preview'] ?? true) === false) {
                return ['ok' => false, 'status' => 403, 'error' => '分享空间未开放在线预览'];
            }
            if ((string)($file['froms'] ?? '') !== (string)$pageData['uid']) {
                return ['ok' => false, 'status' => 403, 'error' => '无权预览该文件'];
            }
        } else {
            if ($viewerUid === null || $viewerUid === '' || (string)($file['froms'] ?? '') !== $viewerUid) {
                return ['ok' => false, 'status' => ($viewerUid === null ? 401 : 403), 'error' => '无权预览该文件'];
            }
        }

        $ext = strtolower(pathinfo((string)$file['names'], PATHINFO_EXTENSION));
        $size = StorageManager::sizeOfRecord((string)$file['asets']);
        if ($size === null) {
            return ['ok' => false, 'status' => 404, 'error' => '文件内容不存在'];
        }
        if (in_array($ext, self::IMAGE_EXT, true)) {
            if ($size > self::MAX_IMAGE) {
                return ['ok' => false, 'status' => 413, 'error' => '图片超过在线预览上限（20 MB），请下载查看'];
            }
            $mode = 'image';
            $mime = self::imageMime($ext);
        } elseif (in_array($ext, self::VIDEO_EXT, true)) {
            if ($size > self::MAX_VIDEO) {
                return ['ok' => false, 'status' => 413, 'error' => '视频超过在线预览上限（1 GB），请下载查看'];
            }
            $mode = 'video';
            $mime = self::videoMime($ext);
        } elseif (in_array($ext, self::TEXT_EXT, true)) {
            if ($size > self::MAX_TEXT) {
                return ['ok' => false, 'status' => 413, 'error' => '文本文件超过在线预览上限（1 MB），请下载查看'];
            }
            $mode = 'text';
            $mime = 'text/plain; charset=utf-8';
        } else {
            return ['ok' => false, 'status' => 415, 'error' => '该文件类型暂不支持在线预览'];
        }

        return [
            'ok' => true,
            'status' => 200,
            'error' => '',
            'mode' => $mode,
            'mime' => $mime,
            'ext' => $ext,
            'file' => $file,
            'target' => StorageManager::forRecord((string)$file['asets']),
            'size' => (int)$size,
        ];
    }

    private static function imageMime(string $ext): string
    {
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            default => 'application/octet-stream',
        };
    }

    private static function videoMime(string $ext): string
    {
        return match ($ext) {
            'mp4', 'm4v' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            'ogg' => 'video/ogg',
            default => 'application/octet-stream',
        };
    }
}
