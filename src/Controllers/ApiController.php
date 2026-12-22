<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Repositories\FileRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\CdkService;
use App\Services\FileService;
use App\Services\QuotaService;
use App\Services\ReportService;
use App\Support\Crypto;

/**
 * apicommand 接口控制器（P2 A-01/A-06）
 * 身份一律来自服务端 token 绑定 uid，请求体 userid 忽略。
 */
final class ApiController
{
    /**
     * @return array{0:array<string,mixed>,1:string}
     */
    private function authBody(Request $request): array
    {
        if (!$request->isPost()) {
            Response::json(['success' => false, 'message' => 'error: requests are not allowed']);
        }
        $data = $request->json();
        $tokenCipher = isset($data['token']) && is_string($data['token']) ? $data['token'] : '';
        if ($tokenCipher === '') {
            Response::json(['success' => false, 'message' => 'error: invalid token']);
        }
        $plain = AuthService::decryptCipherToken($tokenCipher);
        $uid = AuthService::requireApiUid($plain);
        $data['userid'] = $uid;
        return [$data, $uid];
    }

    public function listfiles(Request $request): void
    {
        [, $uid] = $this->authBody($request);
        Response::json(['success' => true, 'message' => 'success', 'data' => FileService::listForApi($uid)]);
    }

    public function getinfo(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $type = (string)($data['types'] ?? '');
        if ($type === 'user') {
            $row = (new UserRepository())->findById($uid);
            if ($row === null) {
                Response::json(['success' => false, 'message' => 'error: user not found']);
            }
            Response::json(['success' => true, 'message' => 'success', 'data' => [
                'bdmail' => $row['bdmail'], 'capacity' => $row['capacity'], 'rate' => $row['rate'],
                'rated' => $row['rated'], 'capacityed' => $row['capacityed'],
            ]]);
        }
        if ($type === 'file') {
            $fileId = Crypto::decodeId((string)($data['fileid'] ?? ''));
            $row = $fileId !== '' ? (new FileRepository())->findOwned($uid, $fileId) : null;
            if ($row === null) {
                Response::json(['success' => false, 'message' => 'error: file not found']);
            }
            Response::json(['success' => true, 'message' => 'success', 'data' => [
                'names' => $row['names'], 'pwd' => $row['pwd'], 'timei' => $row['timei'],
                'asets' => $row['asets'], 'numd' => $row['numd'],
                'sizes' => (float)$row['sizes'] * 1024,
                'tags' => (string)($row['tags'] ?? ''),
                'remark' => (string)($row['remark'] ?? ''),
                'starred' => (int)($row['starred'] ?? 0),
                'hide_in_space' => (int)($row['hide_in_space'] ?? 0),
            ]]);
        }
        Response::json(['success' => false, 'message' => 'error: invalid type']);
    }

    public function delete(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = FileService::deleteFile($uid, (string)($data['fileid'] ?? ''));
        if ($result['success']) {
            Response::json(['success' => true]);
        }
        Response::json(['success' => false, 'message' => $result['message']]);
    }

    public function deletedic(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = FileService::deleteDirectory($uid, (string)($data['myid'] ?? ''), (string)($data['fatherid'] ?? ''));
        if ($result['success']) {
            Response::json(['success' => true, 'message' => 'file deleted']);
        }
        Response::json(['success' => false, 'message' => $result['message']]);
    }

    public function update(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $tags = array_key_exists('tags', $data) ? (string)$data['tags'] : null;
        $hideInSpace = array_key_exists('hide_in_space', $data) ? (((string)$data['hide_in_space'] === '1' || $data['hide_in_space'] === 1 || $data['hide_in_space'] === true) ? 1 : 0) : null;
        $remark = array_key_exists('remark', $data) ? (string)$data['remark'] : null;
        $starred = array_key_exists('starred', $data)
            ? (((string)$data['starred'] === '1' || $data['starred'] === 1 || $data['starred'] === true) ? 1 : 0)
            : null;
        $result = FileService::updateFileMeta(
            $uid,
            (string)($data['fileid'] ?? ''),
            (string)($data['newname'] ?? ''),
            (string)($data['newpwd'] ?? ''),
            $tags,
            $hideInSpace,
            $remark,
            $starred
        );
        Response::json($result);
    }

    public function starFile(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $flag = ((string)($data['starred'] ?? '0') === '1' || ($data['starred'] ?? 0) === 1 || ($data['starred'] ?? false) === true) ? 1 : 0;
        $result = FileService::updateFileStarred($uid, (string)($data['fileid'] ?? ''), $flag);
        Response::json($result);
    }

    public function updatetags(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = FileService::updateFileTags(
            $uid,
            (string)($data['fileid'] ?? ''),
            (string)($data['tags'] ?? '')
        );
        Response::json($result);
    }

    public function updatefolder(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = FileService::updateFileLocate(
            $uid,
            (string)($data['opinion'] ?? ''),
            (string)($data['id1'] ?? ''),
            (string)($data['id2'] ?? ''),
            (string)($data['id3'] ?? '')
        );
        Response::json($result);
    }

    public function updatefoldername(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $icon = array_key_exists('icon', $data) ? (string)$data['icon'] : null;
        $result = FileService::renameDirectory($uid, (string)($data['fileid'] ?? ''), (string)($data['newname'] ?? ''), $icon);
        Response::json($result);
    }

    public function updatefoldericon(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = FileService::updateDirectoryIcon($uid, (string)($data['fileid'] ?? ''), (string)($data['icon'] ?? ''));
        Response::json($result);
    }

    public function extheme(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = FileService::createDirectory($uid, (string)($data['newname'] ?? ''), (string)($data['fatherid'] ?? '/'));
        if ($result['success']) {
            Response::json(['success' => true, 'message' => $result['message']]);
        }
        Response::json(['success' => false, 'message' => $result['message']]);
    }

    public function cdk(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = CdkService::redeem($uid, (string)($data['cdk'] ?? ''));
        $out = ['success' => $result['success'], 'message' => $result['message']];
        if (isset($result['words'])) {
            $out['words'] = $result['words'];
        }
        Response::json($out);
    }

    public function qdlunder(Request $request): void
    {
        [, $uid] = $this->authBody($request);
        Response::json(QuotaService::dailyCheckin($uid));
    }

    public function reportnew(Request $request): void
    {
        [$data, $uid] = $this->authBody($request);
        $result = ReportService::create(
            $uid,
            (string)($data['file_ids'] ?? ''),
            (string)($data['beuserid'] ?? ''),
            (string)($data['file_name'] ?? ''),
            (string)($data['reason'] ?? '')
        );
        Response::json($result);
    }

    public function changepassword(Request $request): void
    {
        if (!$request->isPost()) {
            Response::json(['success' => false, 'message' => 'error: requests are not allowed'], 405);
        }
        $data = $request->json();
        $tokenCipher = (string)($data['token'] ?? '');
        if ($tokenCipher === '') {
            Response::json(['success' => false, 'message' => 'error: invalid token'], 401);
        }
        $plain = AuthService::decryptCipherToken($tokenCipher);
        $uid = AuthService::requireApiUid($plain);
        $result = AuthService::userChangePassword(
            $uid,
            (string)($data['old_password'] ?? ''),
            (string)($data['new_password'] ?? '')
        );
        if ($result['ok']) {
            Response::json($result, 200);
        }
        $status = $result['message'] === '旧密码错误' ? 403 : 400;
        Response::json($result, $status);
    }
}
