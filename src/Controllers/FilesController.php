<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\ShareService;
use App\Support\Config;
use App\Support\RateLimiter;
use App\Support\Settings;

/**
 * 分享空间配置保存（POST JSON，token 鉴权）与 ZIP 授权上传（管理员）
 */
final class FilesController extends Controller
{
    public function updatePz(Request $request): void
    {
        if (!$request->isPost()) {
            Response::json(['success' => false, 'message' => 'error: requests are not allowed']);
        }
        $data = $request->json();
        $tokenCipher = (string)($data['token'] ?? '');
        if ($tokenCipher === '') {
            Response::json(['success' => false, 'message' => 'error: invalid token']);
        }
        $plain = AuthService::decryptCipherToken($tokenCipher);
        $uid = AuthService::requireApiUid($plain);
        $payload = $data['settings'] ?? ($data['alists'] ?? '');
        $extra = is_array($data['settings'] ?? null) ? ['settings' => $data['settings']] : $data;
        $result = ShareService::saveFromConsole($uid, $payload, is_array($extra) ? $extra : []);
        Response::json($result);
    }

    /**
     * ZIP 授权文件上传（管理后台，P0 S-10 强化；P2 A-06 收拢）。
     */
    public function zipAuth(Request $request): void
    {
        if (!$request->isPost()) {
            Response::json(['status' => 0, 'message' => 'Only POST requests are allowed'], 405);
        }
        if (!RateLimiter::allow('zip_auth', $request->ip(), 10, 300)) {
            Response::json(['status' => 0, 'message' => 'too many requests'], 429);
        }
        $quascode = (string)Settings::value('website_array', 'quascode', '');
        $token = (string)$request->post('token', '');
        if ($quascode === '' || !hash_equals($quascode, $token)) {
            Response::json(['status' => 0, 'message' => 'Invalid token'], 403);
        }
        $file = $request->file('file');
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Response::json(['status' => 0, 'message' => 'No file uploaded or upload error']);
        }
        if (!class_exists('ZipArchive')) {
            Response::json(['status' => 0, 'message' => 'ZipArchive class is not available']);
        }
        $targetDir = CSD_PRIVATE_PATH . '/authorization/';
        if (!is_dir($targetDir) && !mkdir($targetDir, 0700, true)) {
            Response::json(['status' => 0, 'message' => 'Failed to create target directory']);
        }
        $zip = new \ZipArchive();
        if ($zip->open((string)$file['tmp_name']) !== true) {
            Response::json(['status' => 0, 'message' => 'Failed to open zip file']);
        }
        $allowedExt = ['txt', 'json', 'dat', 'key', 'pem', 'crt', 'conf', 'md'];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || $name === '') {
                continue;
            }
            if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) {
                $zip->close();
                Response::json(['status' => 0, 'message' => 'unsafe path in archive'], 400);
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExt, true)) {
                $zip->close();
                Response::json(['status' => 0, 'message' => 'disallowed file type: ' . $ext], 400);
            }
        }
        if (!$zip->extractTo($targetDir)) {
            $zip->close();
            Response::json(['status' => 0, 'message' => 'Failed to extract zip file']);
        }
        $zip->close();
        @unlink((string)$file['tmp_name']);
        AuditService::record('zip_upload', 'authorization', '', null, 'extracted to private');
        Response::json(['status' => 1, 'message' => 'File uploaded and extracted successfully']);
    }
}
