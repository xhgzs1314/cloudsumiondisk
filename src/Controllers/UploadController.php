<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\UploadService;

/**
 * 分片上传入口（POST /upload/）
 */
final class UploadController
{
    public function handle(Request $request): void
    {
        $headers = $request->headers();
        $server = [
            'REQUEST_METHOD' => $request->method(),
            'HTTP_CONTENT_RANGE' => $request->header('content-range'),
            'REMOTE_ADDR' => $request->ip(),
        ];
        $result = UploadService::handle($server, $headers, $request->rawBody());
        Response::json($result);
    }
}
