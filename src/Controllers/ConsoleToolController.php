<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Repositories\OrderRepository;
use App\Services\AuthService;
use App\Services\ExportService;
use App\Services\FileService;
use App\Services\PaymentService;
use App\Services\RecycleBinService;
use App\Services\SearchService;
use App\Services\ShareService;
use App\Support\Session;

/**
 * 控制台 P3 工具页/动作：搜索、回收站、订单状态、改密、批量操作、分享链接管理。
 * 所有方法均在 middleware=console（写操作 + csrf）下执行，身份取会话上下文。
 */
final class ConsoleToolController extends Controller
{
    private function uid(Request $request): string
    {
        $uid = (string)$request->attribute('uid', '');
        if ($uid === '') {
            throw new \App\Http\HttpException(302, '', ['Location' => '/console/login.php']);
        }
        return $uid;
    }

    public function search(Request $request): void
    {
        $uid = $this->uid($request);
        $result = SearchService::searchOwned($uid, $request->queryAll());
        $this->view('console/search', [
            'pageTitle' => '全文检索 · 云岚档案局',
            'uiTitle' => '全文检索',
            'uiActive' => 'search',
            'bodyClass' => 'ui-page',
            'result' => $result,
            'types' => SearchService::TYPES,
            'queryParams' => $request->queryAll(),
            'pageScripts' => ['/ast/ui/preview.js'],
        ], 'app');
    }

    public function trash(Request $request): void
    {
        $uid = $this->uid($request);
        $data = RecycleBinService::list($uid);
        $this->view('console/trash', [
            'pageTitle' => '回收站 · 云岚档案局',
            'uiTitle' => '回收站',
            'uiActive' => 'trash',
            'bodyClass' => 'ui-page',
            'files' => $data['files'],
            'dirs' => $data['dirs'],
            'message' => (string)$request->query('msg', ''),
            'messageOk' => (string)$request->query('ok', '1') === '1',
            'retentionDays' => RecycleBinService::RETENTION_DAYS,
            'pageScripts' => ['/ast/ui/console-p3.js'],
        ], 'app');
    }

    public function trashAction(Request $request): void
    {
        $uid = $this->uid($request);
        $action = (string)$request->post('action', '');
        $fileIds = $this->postArray($request, 'file_ids');
        $dirIds = $this->postArray($request, 'dir_ids');
        if ($action === 'restore') {
            $result = RecycleBinService::restore($uid, $fileIds, $dirIds);
        } elseif ($action === 'purge') {
            $result = RecycleBinService::purge($uid, $fileIds, $dirIds);
        } else {
            $result = ['success' => false, 'message' => '无效的操作'];
        }
        $this->redirect('/console/trash.php?ok=' . ($result['success'] ? '1' : '0') . '&msg=' . rawurlencode((string)$result['message']));
    }

    public function orders(Request $request): void
    {
        $uid = $this->uid($request);
        $rows = (new OrderRepository())->listByUser($uid);
        $this->view('console/orders', [
            'pageTitle' => '订单记录 · 云岚档案局',
            'uiTitle' => '订单记录',
            'uiActive' => 'orders',
            'bodyClass' => 'ui-page',
            'rows' => $rows,
            'message' => (string)$request->query('msg', ''),
            'messageOk' => (string)$request->query('ok', '1') === '1',
            'pageScripts' => [],
        ], 'app');
    }

    public function orderStatus(Request $request): void
    {
        $uid = $this->uid($request);
        $orderNo = trim((string)$request->post('order_no', ''));
        if ($orderNo === '' || (new OrderRepository())->findOwnedByNo($orderNo, $uid) === null) {
            $this->redirect('/console/orders.php?ok=0&msg=' . rawurlencode('订单不存在或无权查看'));
        }
        $result = PaymentService::reconcile($orderNo, true);
        $message = $result['fulfilled'] ? '支付已确认，CDK 已发放。' : ('当前状态：' . $result['status'] . '（' . $result['message'] . '）');
        $this->redirect('/console/orders.php?ok=' . ($result['fulfilled'] ? '1' : '0') . '&msg=' . rawurlencode($message));
    }

    public function changePassword(Request $request): void
    {
        $uid = $this->uid($request);
        $old = (string)$request->post('old_password', '');
        $new = (string)$request->post('new_password', '');
        $confirm = (string)$request->post('confirm_password', '');
        if ($new !== $confirm) {
            $this->notice('两次输入的新密码不一致。', '/console/set.php', 'error');
        }
        $result = AuthService::userChangePassword($uid, $old, $new);
        if (!$result['ok']) {
            $this->notice($result['message'], '/console/set.php', 'error');
        }
        Session::logoutConsole();
        $this->notice('密码已更新，其他设备会话与 API 凭证已全部失效，请使用新密码重新登录。', '/console/login.php', 'success');
    }

    public function batchStatus(Request $request): void
    {
        $uid = $this->uid($request);
        $id = trim((string)$request->query('id', $request->query('status', '')));
        $status = ExportService::status($uid, $id);
        $code = $status['status'] === 'forbidden' ? 403 : ($status['status'] === 'expired' ? 404 : 200);
        Response::json($status, $code);
    }

    public function batchAction(Request $request): void
    {
        $uid = $this->uid($request);
        $payload = $request->json();
        if (!$payload) {
            $payload = $request->allPost();
        }
        $action = trim((string)($payload['action'] ?? ''));
        $fileIds = $this->arrayOfStrings($payload['file_ids'] ?? []);
        $dirIds = $this->arrayOfStrings($payload['dir_ids'] ?? []);
        if (count($fileIds) > 200 || count($dirIds) > 200) {
            Response::json(['success' => false, 'message' => '单次批量操作最多选择 200 项'], 400);
        }
        if ($action === 'move') {
            $target = trim((string)($payload['target'] ?? '/'));
            $result = FileService::batchMove($uid, $fileIds, $dirIds, $target);
        } elseif ($action === 'delete') {
            $result = FileService::batchDelete($uid, $fileIds, $dirIds);
        } elseif ($action === 'download') {
            $result = ExportService::requestZip($uid, $fileIds, $dirIds);
        } else {
            Response::json(['success' => false, 'message' => '无效的批量操作'], 400);
        }
        $status = empty($result['success']) ? 400 : 200;
        Response::json($result, $status);
    }

    public function exportDownload(Request $request): void
    {
        $uid = $this->uid($request);
        $id = trim((string)$request->query('id', ''));
        $result = ExportService::download($uid, $id);
        if (!$result['ok']) {
            $this->notice($result['error'], '/console/upload.php', 'error');
        }
        $path = (string)$result['path'];
        $size = (int)$result['size'];
        header('Content-Type: application/zip');
        header('Content-Disposition: ' . \App\Support\Security::contentDisposition((string)$result['name']));
        header('Content-Length: ' . $size);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
        exit;
    }

    public function shareLinkCreate(Request $request): void
    {
        $uid = $this->uid($request);
        $payload = $request->json();
        if (!$payload) {
            $payload = $request->allPost();
        }
        $options = [
            'expires_in' => $payload['expires_in'] ?? 7,
            'password' => (string)($payload['password'] ?? ''),
            'permission' => (string)($payload['permission'] ?? 'download'),
            'audience' => (string)($payload['audience'] ?? 'public'),
        ];
        $items = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : [];
        if (!$items && isset($payload['resource_ids']) && is_array($payload['resource_ids'])) {
            foreach ($payload['resource_ids'] as $resource) {
                if (is_string($resource) && str_contains($resource, ':')) {
                    $items[] = $resource;
                }
            }
        }
        if ($items) {
            $result = ShareService::createBundle($uid, $items, $options);
        } else {
            $result = ShareService::createLink(
                $uid,
                (string)($payload['resource_type'] ?? ''),
                (string)($payload['resource_id'] ?? ''),
                $options
            );
        }
        if ($result['ok']) {
            Response::json([
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'id' => $result['id'],
                    'token' => $result['token'],
                    'url' => $result['url'],
                    'items_count' => $result['items_count'] ?? 1,
                ],
            ]);
        }
        Response::json(['success' => false, 'message' => $result['message']], 400);
    }

    public function shareLinkUpdate(Request $request): void
    {
        $uid = $this->uid($request);
        $payload = $request->json();
        if (!$payload) {
            $payload = $request->allPost();
        }
        $id = (int)($payload['id'] ?? 0);
        $options = [];
        foreach (['audience', 'permission', 'expires_in', 'expires_at', 'password', 'clear_password'] as $key) {
            if (array_key_exists($key, $payload)) {
                $options[$key] = $payload[$key];
            }
        }
        $result = ShareService::updateLink($uid, $id, $options);
        if ($result['ok']) {
            Response::json(['success' => true, 'message' => $result['message']]);
        }
        Response::json(['success' => false, 'message' => $result['message']], 400);
    }

    public function shareLinkRevoke(Request $request): void
    {
        $uid = $this->uid($request);
        $payload = $request->json();
        if (!$payload) {
            $payload = $request->allPost();
        }
        $id = (int)($payload['id'] ?? 0);
        $result = ShareService::revokeLink($uid, $id);
        if ($result['ok']) {
            Response::json(['success' => true, 'message' => $result['message']]);
        }
        Response::json(['success' => false, 'message' => $result['message']], 400);
    }

    private function redirect(string $location): never
    {
        header('Location: ' . $location, true, 303);
        exit;
    }

    /** @return array<int,string> */
    private function postArray(Request $request, string $key): array
    {
        $value = $request->post($key, []);
        return $this->arrayOfStrings($value);
    }

    /** @return array<int,string> */
    private function arrayOfStrings(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $str = trim((string)$item);
                if ($str !== '') {
                    $out[] = $str;
                }
            }
        }
        return array_values(array_unique($out));
    }
}
