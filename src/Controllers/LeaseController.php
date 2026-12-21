<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\DownloadLeaseService;
use App\Support\Session;

/**
 * 下载分片租约入口（第五轮）
 * 路由：GET /files/lease.php?id=<encId>&pwd=<code>&ticket=<t>&offset=<n>
 * 只返回短时 Range 绑定预签名 URL 与令牌桶等待时长，不在 PHP 内传输文件字节。
 */
final class LeaseController
{
    public function lease(Request $request): void
    {
        $viewerUid = Session::consoleUid();
        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::writeClose();
        }
        $params = $request->queryAll();
        $result = DownloadLeaseService::handle($params, $viewerUid);
        // 分享链接租约校验可能重新打开会话（isLinkUnlocked），响应前释放会话锁
        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::writeClose();
        }
        Response::json($result['json'], $result['status']);
    }
}
