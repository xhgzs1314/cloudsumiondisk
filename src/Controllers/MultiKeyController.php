<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Services\MultiKeyService;
use App\Support\Crypto;
use App\Support\Logger;
use App\Support\MultiKeyCrypto;
use App\Support\Session;

/**
 * 多匙（MultiKey）V1 控制器（K-05，MK-SPEC §5.6）
 * 路由：
 *  - GET  /files/mk-challenge.php      same-origin（客户端取 challenge + B_token）
 *  - POST /files/mk-auth.php           same-origin + csrf（现场合成 proof 认证 → 租约首包）
 *  - POST /console/multikey/config.php console + csrf（配置/停用双公钥策略）
 *  - POST /console/multikey/rotate.php console + csrf（轮换双公钥策略）
 *  - POST /console/multikey/revoke.php console + csrf（撤销渠道证书）
 * 前台写操作归属一律取服务端会话 uid，忽略请求体里的 uid。
 */
final class MultiKeyController extends Controller
{
    /** @return array<string,mixed> */
    private function payload(Request $request): array
    {
        $json = $request->json();
        if ($json !== []) {
            return $json;
        }
        return $request->allPost();
    }

    private function rawFileId(string $f): string
    {
        $f = trim($f);
        if ($f === '') {
            return '';
        }
        return Crypto::decodeId($f);
    }

    private function viewerUid(): ?string
    {
        $uid = Session::consoleUid();
        Session::writeClose();
        return $uid;
    }

    public function challenge(Request $request): void
    {
        header('Cache-Control: no-store');
        $f = (string)$request->query('f', '');
        $ch = trim((string)$request->query('ch', ''));
        $pkCB64 = trim((string)$request->query('pk_c', ''));
        $fileId = $this->rawFileId($f);
        $pkCRaw = MultiKeyCrypto::b64urlDecode($pkCB64);
        $viewerUid = $this->viewerUid();
        if ($fileId === '' || $pkCRaw === null || strlen($pkCRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            Response::json(['success' => false, 'message' => MultiKeyService::MSG_INVALID], 401);
        }
        try {
            $result = MultiKeyService::issueChallenge($fileId, $ch, $pkCRaw, $viewerUid);
        } catch (\Throwable $e) {
            Logger::error('multi-key challenge error: ' . $e->getMessage());
            $result = ['status' => 503, 'json' => ['success' => false, 'message' => MultiKeyService::MSG_SERVICE]];
        }
        Response::json($result['json'], $result['status']);
    }

    public function auth(Request $request): void
    {
        header('Cache-Control: no-store');
        $body = $this->payload($request);
        $viewerUid = $this->viewerUid();
        try {
            $result = MultiKeyService::authenticate($body, $viewerUid);
        } catch (\Throwable $e) {
            Logger::error('multi-key auth error: ' . $e->getMessage());
            $result = ['status' => 503, 'json' => ['success' => false, 'message' => MultiKeyService::MSG_SERVICE]];
        }
        Response::json($result['json'], $result['status']);
    }

    public function configSave(Request $request): void
    {
        $uid = (string)$request->attribute('uid', '');
        $body = $this->payload($request);
        $fileId = $this->rawFileId((string)($body['f'] ?? ''));
        if ($fileId === '') {
            Response::json(['success' => false, 'message' => '文件编号无效'], 400);
        }
        $op = (string)($body['op'] ?? 'save');
        if ($op === 'disable') {
            $result = MultiKeyService::disablePolicy($fileId, $uid);
        } else {
            $result = MultiKeyService::rotatePolicy(
                $fileId,
                $uid,
                (string)($body['pk_a'] ?? ''),
                (string)($body['pk_b'] ?? '')
            );
        }
        Response::json($result['json'], $result['status']);
    }

    public function rotate(Request $request): void
    {
        $uid = (string)$request->attribute('uid', '');
        $body = $this->payload($request);
        $fileId = $this->rawFileId((string)($body['f'] ?? ''));
        if ($fileId === '') {
            Response::json(['success' => false, 'message' => '文件编号无效'], 400);
        }
        $result = MultiKeyService::rotatePolicy(
            $fileId,
            $uid,
            (string)($body['pk_a'] ?? ''),
            (string)($body['pk_b'] ?? '')
        );
        Response::json($result['json'], $result['status']);
    }

    public function revoke(Request $request): void
    {
        $uid = (string)$request->attribute('uid', '');
        $body = $this->payload($request);
        $result = MultiKeyService::revokeCert(
            $uid,
            (string)($body['kid_a'] ?? ''),
            (string)($body['cert_id'] ?? ''),
            (string)($body['channel_id'] ?? ''),
            (string)($body['reason'] ?? '')
        );
        Response::json($result['json'], $result['status']);
    }
}
