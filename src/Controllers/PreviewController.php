<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\PreviewService;
use App\Storage\StorageManager;
use App\Support\Session;

/**
 * 在线预览入口（P3 F-06）
 * 路由：GET /files/preview.php?id=<enc>&share=<linkToken> | &space=<spaceToken>
 */
final class PreviewController
{
    public function show(Request $request): void
    {
        $encId = (string)$request->query('id', '');
        $shareToken = (string)$request->query('share', '');
        $spaceToken = (string)$request->query('space', '');
        $viewerUid = Session::consoleUid();
        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::writeClose();
        }
        $prep = PreviewService::prepare($encId, $viewerUid, $shareToken, $spaceToken);
        if (!$prep['ok']) {
            $this->error((int)$prep['status'], (string)$prep['error']);
        }
        $file = $prep['file'];
        $target = $prep['target'];
        $mode = (string)$prep['mode'];
        $size = (int)$prep['size'];
        $mime = (string)$prep['mime'];
        $asets = (string)$file['asets'];

        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=60');

        if ($mode === 'text') {
            $length = min($size, PreviewService::TEXT_PREVIEW_LIMIT);
            $data = StorageManager::readBytes($asets, 0, $length);
            if ($data === null) {
                $this->error(404, '文件内容不存在');
            }
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . strlen($data));
            header("Content-Security-Policy: default-src 'none'");
            echo $data;
            exit;
        }

        $filename = \App\Support\Security::safeFilename((string)$file['names']);
        if ($mode === 'image') {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . $size);
            header('Content-Disposition: inline; filename="' . str_replace('"', '', $filename) . '"; filename*=UTF-8\'\'' . rawurlencode((string)$file['names']));
            header("Content-Security-Policy: default-src 'none'; img-src 'self' data:");
            header('Accept-Ranges: none');
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $target['storage']->streamToOutput($target['key'], 65536);
            exit;
        }

        // video
        $range = trim($request->header('range', (string)($request->server('HTTP_RANGE', '') ?? '')));
        if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
            $startRaw = $m[1];
            $endRaw = $m[2];
            if ($startRaw === '' && $endRaw === '') {
                $this->error(416, '无效的 Range 请求');
            }
            if ($startRaw === '') {
                $suffix = (int)$endRaw;
                $start = max(0, $size - $suffix);
                $end = $size - 1;
            } else {
                $start = (int)$startRaw;
                $end = $endRaw === '' ? $size - 1 : min((int)$endRaw, $size - 1);
            }
            if ($start < 0 || $start > $end || $start >= $size) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Requested Range Not Satisfiable';
                exit;
            }
            $maxChunk = PreviewService::VIDEO_RANGE_CHUNK;
            if (($end - $start + 1) > $maxChunk) {
                $end = $start + $maxChunk - 1;
            }
            $length = $end - $start + 1;
            $data = StorageManager::readBytes($asets, $start, $length);
            if ($data === null) {
                $this->error(500, '视频读取失败');
            }
            http_response_code(206);
            header('Content-Type: ' . $mime);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
            header('Content-Length: ' . strlen($data));
            header('Accept-Ranges: bytes');
            header("Content-Security-Policy: default-src 'none'; media-src 'self'");
            echo $data;
            exit;
        }

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . $size);
        header('Accept-Ranges: bytes');
        header("Content-Security-Policy: default-src 'none'; media-src 'self'");
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $target['storage']->streamToOutput($target['key'], 65536);
        exit;
    }

    private function error(int $status, string $message): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $message;
        exit;
    }
}
