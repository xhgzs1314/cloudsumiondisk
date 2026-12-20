<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\FileService;
use App\Support\Session;

/**
 * 文件下载（P2 A-01/A-06/A-07）
 * 路由：GET /files/?<encId>&pwd=<code>
 */
final class DownloadController
{
    public function index(Request $request): void
    {
        $viewerUid = Session::consoleUid();
        $sessionStarted = session_status() === PHP_SESSION_ACTIVE;
        if ($sessionStarted) {
            Session::writeClose();
        }
        $prepared = FileService::prepareDownload($request->rawQueryString(), $viewerUid);
        if (!$prepared['ok']) {
            Response::json(['error' => $prepared['error'], 'status' => 0]);
        }
        $size = (int)$prepared['size'];
        $speed = (int)$prepared['speed'];
        Response::fileStreamHeaders((string)$prepared['name'], $size);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $start = microtime(true);
        $sent = 0;
        $throttle = static function (int $chunkBytes, int $totalSent) use ($speed, $start, &$sent): void {
            $sent = $totalSent;
            $elapsed = microtime(true) - $start;
            $expected = $totalSent / max(1, $speed);
            if ($elapsed < $expected) {
                usleep((int)(($expected - $elapsed) * 1e6));
            }
        };
        $target = $prepared['target'];
        $target['storage']->streamToOutput($target['key'], 8192, $throttle);
        exit;
    }
}
