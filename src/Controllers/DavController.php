<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\WebDavService;

/**
 * WebDAV 路由控制器（P3 F-11）
 * 路由：任意方法 /dav 与 /dav/...
 */
final class DavController
{
    public function handle(Request $request): void
    {
        $headers = $request->headers();
        $username = '';
        $password = '';
        $authorization = $request->header('authorization');
        if ($authorization === '' && $request->server('HTTP_AUTHORIZATION')) {
            $authorization = (string)$request->server('HTTP_AUTHORIZATION');
        }
        if (preg_match('/^Basic\s+(.+)$/i', trim($authorization), $m)) {
            $decoded = base64_decode($m[1], true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$username, $password] = explode(':', $decoded, 2);
            }
        } elseif ($request->server('PHP_AUTH_USER') !== null) {
            $username = (string)$request->server('PHP_AUTH_USER');
            $password = (string)($request->server('PHP_AUTH_PW') ?? '');
        }

        $auth = WebDavService::authenticate($username, $password, $request->ip());
        if (!$auth['ok']) {
            http_response_code($auth['status']);
            header('WWW-Authenticate: Basic realm="CloudsumionDisk WebDAV", charset="UTF-8"');
            header('DAV: 1, 2');
            header('Content-Type: text/plain; charset=utf-8');
            echo $auth['status'] === 401 ? 'Unauthorized' : $auth['message'];
            exit;
        }

        $method = $request->method();
        $contentLength = (int)$request->header('content-length', '0');
        if ($method === 'PUT' && $contentLength > \App\Services\UploadService::maxUploadBytes()) {
            http_response_code(413);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Payload Too Large';
            exit;
        }
        $body = '';
        if (in_array($method, ['PUT', 'MKCOL', 'PROPFIND', 'PROPPATCH', 'LOCK'], true)) {
            $body = $request->rawBody();
        }
        $result = WebDavService::dispatch($method, $request->path(), $auth['uid'], $headers, $body);
        http_response_code($result['status']);
        foreach ($result['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if (!empty($result['stream']) && is_array($result['stream'])) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $result['stream']['storage']->streamToOutput($result['stream']['key'], 65536);
            exit;
        }
        echo $result['body'];
        exit;
    }
}
