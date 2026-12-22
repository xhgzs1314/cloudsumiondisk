<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Repositories\CdkRepository;
use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\OrderRepository;
use App\Repositories\ReportRepository;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\FileService;
use App\Services\MonitorService;
use App\Services\PaymentService;
use App\Services\ProfileService;
use App\Services\SettingsService;
use App\Support\Password;
use App\Support\Settings;
use App\Support\Validator;

/**
 * 馆长后台控制器（P2 A-01/A-05/A-06/A-09）
 * 所有写操作由 middleware=admin+csrf 保护（列表 JSON/页面走 admin）。
 */
final class AdminController extends Controller
{
    private function adminName(): string
    {
        return ProfileService::get()['name'];
    }

    // ---------------- 页面 ----------------

    public function index(Request $request): void
    {
        $readme = is_file(CSD_ROOT . '/Readme.md') ? (string)file_get_contents(CSD_ROOT . '/Readme.md') : '';
        $this->view('admin/index', [
            'pageTitle' => '管理后台 · 云岚档案局',
            'adminName' => $this->adminName(),
            'readme' => $readme,
            'userCount' => (new UserRepository())->count(),
            'fileCount' => (new FileRepository())->count(),
            'dirCount' => (new DirectoryRepository())->count(),
            'cdkCount' => count((new CdkRepository())->listAll()),
            'pageScripts' => ['/ast/markdown_show/showdown.min.js'],
            'bodyClass' => '',
        ], 'admin');
    }

    public function pzsetting(Request $request): void
    {
        $s = (string)$request->query('s', 'mail');
        if (!in_array($s, ['mail', 'redis', 'oss', 'space', 'personal', 'download', 'upload', 'storage'], true)) {
            $s = 'mail';
        }
        $data = [
            'mail' => SettingsService::mail(),
            'redis' => SettingsService::redis(),
            'oss' => SettingsService::oss(),
            'space' => SettingsService::space(),
            'personal' => SettingsService::personal(),
            'download' => SettingsService::download(),
            'upload' => SettingsService::upload(),
            'storage' => SettingsService::storage(),
        ];
        $this->view('admin/pzsetting', [
            'pageTitle' => '配置文件 · 云岚档案局',
            'adminName' => $this->adminName(),
            's' => $s,
            'section' => $data[$s],
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    public function file(Request $request): void
    {
        $s = (string)$request->query('s', 'allfiles');
        if (!in_array($s, ['allfiles', 'report'], true)) {
            $s = 'allfiles';
        }
        if ($s === 'report') {
            $rows = (new ReportRepository())->listAll();
        } else {
            $rows = (new FileRepository())->listRecent(200);
        }
        $this->view('admin/file', [
            'pageTitle' => '文件管理 · 云岚档案局',
            'adminName' => $this->adminName(),
            's' => $s,
            'rows' => $rows,
            'csrfToken' => \App\Support\Csrf::token(),
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    public function alluser(Request $request): void
    {
        $s = (string)$request->query('s', 'allusers');
        if (!in_array($s, ['allusers', 'newu'], true)) {
            $s = 'allusers';
        }
        $this->view('admin/alluser', [
            'pageTitle' => '用户管理 · 云岚档案局',
            'adminName' => $this->adminName(),
            's' => $s,
            'rows' => $s === 'allusers' ? (new UserRepository())->listAdminProfile() : [],
            'csrfToken' => \App\Support\Csrf::token(),
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    public function cdk(Request $request): void
    {
        $s = (string)$request->query('s', 'allcdk');
        if (!in_array($s, ['allcdk', 'newcdk'], true)) {
            $s = 'allcdk';
        }
        $this->view('admin/cdk', [
            'pageTitle' => '兑换码管理 · 云岚档案局',
            'adminName' => $this->adminName(),
            's' => $s,
            'rows' => $s === 'allcdk' ? (new CdkRepository())->listAll() : [],
            'csrfToken' => \App\Support\Csrf::token(),
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    public function pay(Request $request): void
    {
        $s = (string)$request->query('s', 'order');
        if (!in_array($s, ['order', 'yzfpz'], true)) {
            $s = 'order';
        }
        $orders = $s === 'order' ? (new OrderRepository())->listAll() : [];
        $this->view('admin/pay', [
            'pageTitle' => '支付订单 · 云岚档案局',
            'adminName' => $this->adminName(),
            's' => $s,
            'rows' => $orders,
            'paymentConfig' => PaymentService::adminConfig(),
            'csrfToken' => \App\Support\Csrf::token(),
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    public function gapwp(Request $request): void
    {
        $this->view('admin/gapwp', [
            'pageTitle' => '修改馆长密码 · 云岚档案局',
            'adminName' => $this->adminName(),
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    public function cdxl(Request $request): void
    {
        $this->view('admin/cdxl', [
            'pageTitle' => '馆长署名 · 云岚档案局',
            'adminName' => $this->adminName(),
            'profile' => ProfileService::get(),
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    public function audit(Request $request): void
    {
        $action = trim((string)$request->query('action', ''));
        $actionAliases = [
            '登录' => 'login', '馆长登录' => 'admin_login', '退出登录' => 'logout',
            '用户注册' => 'register', '重置密码' => 'password_reset', '每日签到' => 'checkin',
            '文件上传' => 'file_upload', '修改文件' => 'file_update', '删除文件' => 'file_delete',
            '移动文件' => 'file_move', '修改标签' => 'file_tags_update',
            '新建目录' => 'dir_create', '重命名目录' => 'dir_rename',
            '删除目录' => 'dir_delete', '移动目录' => 'dir_move',
            '创建分享' => 'share_create', '修改分享' => 'share_update', '删除分享' => 'share_delete',
            '修改配置' => 'config_save', '修改上传限制' => 'config_upload_save', '修改存储优先' => 'config_storage_save',
            '支付通知' => 'pay_notify', '创建订单' => 'order_create', '生成兑换码' => 'cdk_create',
            '下载授权' => 'lease_grant', '下载异常' => 'lease_anomaly',
        ];
        $filters = [
            'action' => $actionAliases[$action] ?? $action,
            'actor' => trim((string)$request->query('actor', '')),
            'from' => trim((string)$request->query('from', '')),
            'to' => trim((string)$request->query('to', '')),
        ];
        $filters = array_filter($filters, static fn ($v) => $v !== '');
        $rows = AuditService::search($filters, 200);
        $total = AuditService::count($filters);
        $this->view('admin/audit', [
            'pageTitle' => '审计日志 · 云岚档案局',
            'adminName' => $this->adminName(),
            'filters' => $filters,
            'rows' => $rows,
            'total' => $total,
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    /**
     * 运行监控页（Q-04）：错误率/5xx/队列积压/支付通知失败与告警阈值；?format=json 供外部探活。
     */
    public function monitor(Request $request): void
    {
        $rawWindow = (int)$request->query('window', 0);
        $allowedWindows = [5, 15, 60, 360];
        $window = in_array($rawWindow, $allowedWindows, true) ? $rawWindow : null;
        $snapshot = MonitorService::snapshot($window);
        $thresholds = MonitorService::thresholds();
        if ((string)$request->query('format', '') === 'json') {
            Response::json([
                'ok' => empty($snapshot['alerts']),
                'checked_at' => date('c'),
                'snapshot' => $snapshot,
                'thresholds' => $thresholds,
            ]);
        }
        $this->view('admin/monitor', [
            'pageTitle' => '运行监控 · 云岚档案局',
            'adminName' => $this->adminName(),
            'snapshot' => $snapshot,
            'thresholds' => $thresholds,
            'windowOptions' => $allowedWindows,
            'pageScripts' => [],
            'bodyClass' => '',
        ], 'admin');
    }

    // ---------------- JSON 列表（管理员只读） ----------------

    public function userSelect(Request $request): void
    {
        $rows = (new UserRepository())->listAdminProfile();
        foreach ($rows as &$row) {
            $row += ['qddate' => $row['qddate'] ?? ''];
        }
        Response::json(['code' => 0, 'msg' => empty($rows) ? '未找到用户数据' : '', 'count' => count($rows), 'data' => $rows]);
    }

    public function filesSelect(Request $request): void
    {
        $rows = (new FileRepository())->listRecent(5000);
        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'fileid' => $row['id'],
                'filename' => $row['names'],
                'filepwd' => $row['pwd'],
                'filefrom' => $row['froms'],
                'filetime' => $row['timei'],
                'filesize' => (float)$row['sizes'] * 1024,
            ];
        }
        Response::json(['code' => 0, 'msg' => empty($data) ? '未找到文件数据' : '', 'count' => count($data), 'data' => $data]);
    }

    public function reportSelect(Request $request): void
    {
        $rows = (new ReportRepository())->listAll();
        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'reportid' => $row['id'],
                'fileid' => $row['fileid'],
                'reason' => $row['reason'],
                'filename' => $row['filename'],
                'reportime' => $row['timei'],
                'userid' => $row['userid'],
                'beuserid' => $row['beuserid'],
            ];
        }
        Response::json(['code' => 0, 'msg' => empty($data) ? '未找到举报数据' : '', 'count' => count($data), 'data' => $data]);
    }

    public function cdkSelect(Request $request): void
    {
        $rows = (new CdkRepository())->listAll();
        Response::json(['code' => 0, 'msg' => empty($rows) ? '未找到CDK数据' : '', 'count' => count($rows), 'data' => $rows]);
    }

    public function paySelect(Request $request): void
    {
        $rows = (new OrderRepository())->listAll();
        Response::json(['code' => 0, 'msg' => empty($rows) ? '未找到订单数据' : '', 'count' => count($rows), 'data' => $rows]);
    }

    // ---------------- 写操作 ----------------

    public function userInsert(Request $request): void
    {
        $username = trim((string)$request->post('username', ''));
        $password = (string)$request->post('password', '');
        $mail = trim((string)$request->post('bdmail', ''));
        $vip = trim((string)$request->post('vip', ''));
        $capacity = $request->post('capacity');
        $rate = $request->post('rate');
        $capacityed = $request->post('capacityed');
        $rated = $request->post('rated');
        if ($username === '' || $password === '' || $mail === '' || $capacity === null || $rate === null
            || $vip === '' || $capacityed === null || $rated === null) {
            $this->notice('register failed', '/admin/alluser.php?s=allusers');
        }
        if (!Validator::fileName($username) || !Validator::email($mail) || !Validator::dateTime($vip)) {
            $this->notice('register failed', '/admin/alluser.php?s=allusers');
        }
        $repo = new UserRepository();
        if ($repo->findByUsername($username) !== null) {
            $this->notice('register failed: This account has already been registered', '/admin/alluser.php?s=allusers');
        }
        $id = AuthService::generateUserId($repo);
        try {
            $repo->create([
                'id' => $id,
                'username' => $username,
                'password' => Password::hash($password),
                'bdmail' => $mail,
                'capacity' => (float)$capacity,
                'rate' => (float)$rate,
                'rated' => (float)$rated,
                'capacityed' => (float)$capacityed,
                'vip' => $vip,
                'qddate' => $vip,
            ]);
        } catch (\Throwable $e) {
            $this->notice('register failed', '/admin/alluser.php?s=allusers');
        }
        AuditService::record('admin_user_create', 'user', $id, null, 'username=' . $username);
        $this->notice('register success', '/admin/alluser.php?s=allusers', 'success');
    }

    public function userUpdate(Request $request): void
    {
        $id = (string)$request->post('id', '');
        $field = trim((string)$request->post('field', ''));
        $value = trim((string)$request->post('value', ''));
        $allowed = ['capacity', 'rate', 'capacityed', 'rated', 'vip'];
        if (!in_array($field, $allowed, true)) {
            Response::json(['code' => 1, 'message' => '不允许更新该字段']);
        }
        if ($field === 'vip') {
            if (!Validator::dateTime($value)) {
                Response::json(['code' => 1, 'message' => '日期格式错误，请使用 Y-M-D H:i:s']);
            }
        } else {
            if (!is_numeric($value)) {
                Response::json(['code' => 1, 'message' => '数值格式错误']);
            }
            $value = (float)$value;
        }
        $ok = (new UserRepository())->updateProfileField($id, $field, $value, $allowed);
        if ($ok) {
            AuditService::record('admin_user_update', 'user', $id, null, $field . '=' . (string)$value);
            Response::json(['code' => 0, 'message' => '更新成功']);
        }
        Response::json(['code' => 1, 'message' => '未找到用户或无更新']);
    }

    public function userDelete(Request $request): void
    {
        $userid = (string)$request->post('userid', '');
        if ($userid !== '') {
            (new UserRepository())->delete($userid);
            AuditService::record('admin_user_delete', 'user', $userid, null, 'deleted');
        }
        Response::json(['code' => 0, 'message' => 'user deleted successfully']);
    }

    public function filesDelete(Request $request): void
    {
        $fileId = (string)$request->post('fileid', '');
        $owner = (string)$request->post('userid', '');
        $result = FileService::adminDeleteFile($owner, $fileId);
        if ($result['success']) {
            AuditService::record('admin_file_delete', 'file', $fileId, null, 'owner=' . $owner);
            Response::json(['code' => 0, 'message' => '']);
        }
        Response::json(['code' => 1, 'message' => $result['message'] ?? 'error']);
    }

    public function reportDelete(Request $request): void
    {
        $reportId = (string)$request->post('reportid', '');
        $ok = $reportId !== '' && (new ReportRepository())->delete($reportId);
        if ($ok) {
            AuditService::record('admin_report_delete', 'report', $reportId, null, 'deleted');
        }
        Response::json(['code' => 0, 'message' => $ok ? 'Report deleted successfully' : 'Error deleting report']);
    }

    public function cdkInsert(Request $request): void
    {
        $cdk = trim((string)$request->post('cdk', ''));
        $canuse = $request->post('canuse');
        $vips = $request->post('vips');
        $words = trim((string)$request->post('words', ''));
        if ($cdk === '' || $canuse === null || $vips === null || !is_numeric($canuse) || !is_numeric($vips)) {
            $this->notice('cdk failed', '/admin/cdk.php?s=allcdk');
        }
        $repo = new CdkRepository();
        if ($repo->exists($cdk)) {
            $this->notice('cdk failed: This cdk has already been registered', '/admin/cdk.php?s=allcdk');
        }
        try {
            $repo->insert($cdk, 0, (int)$canuse, (int)$vips, $words);
        } catch (\Throwable $e) {
            $this->notice('cdk failed', '/admin/cdk.php?s=allcdk');
        }
        AuditService::record('admin_cdk_create', 'cdk', $cdk, null, 'canuse=' . (int)$canuse . ' vips=' . (int)$vips);
        $this->notice('cdk success', '/admin/cdk.php?s=allcdk', 'success');
    }

    public function cdkUpdate(Request $request): void
    {
        $id = (string)$request->post('id', '');
        $field = trim((string)$request->post('field', ''));
        $value = trim((string)$request->post('value', ''));
        $allowed = ['used', 'canuse', 'vips', 'words'];
        if (!in_array($field, $allowed, true)) {
            Response::json(['code' => 1, 'message' => '不允许更新该字段']);
        }
        if (in_array($field, ['used', 'canuse', 'vips'], true)) {
            if (!is_numeric($value)) {
                Response::json(['code' => 1, 'message' => '数值格式错误']);
            }
            $value = (int)$value;
        }
        if ((new CdkRepository())->updateField($id, $field, $value, $allowed)) {
            AuditService::record('admin_cdk_update', 'cdk', $id, null, $field . '=' . (string)$value);
            Response::json(['code' => 0, 'message' => '更新成功']);
        }
        Response::json(['code' => 1, 'message' => '未找到CDK或无更新']);
    }

    public function cdkDelete(Request $request): void
    {
        $cdk = (string)$request->post('cdkid', '');
        $ok = $cdk !== '' && (new CdkRepository())->delete($cdk);
        if ($ok) {
            AuditService::record('admin_cdk_delete', 'cdk', $cdk, null, 'deleted');
        }
        Response::json(['code' => 0, 'message' => 'cdk deleted successfully']);
    }

    public function payDelete(Request $request): void
    {
        $orderId = (string)$request->post('orderid', '');
        $ok = $orderId !== '' && (new OrderRepository())->delete($orderId);
        if ($ok) {
            AuditService::record('admin_order_delete', 'order', $orderId, null, 'deleted');
        }
        Response::json(['code' => 0, 'message' => 'order deleted successfully']);
    }

    public function payConfigSave(Request $request): void
    {
        $ok = PaymentService::saveAdminConfig(
            (string)$request->post('title', ''),
            (string)$request->post('zygg', ''),
            (string)$request->post('copyright', '')
        );
        $this->notice($ok ? '修改成功' : '修改失败：配置不合法或文件不可写', '/admin/pay.php?s=yzfpz', $ok ? 'success' : 'error');
    }

    public function pluginSave(Request $request, string $section): void
    {
        switch ($section) {
            case 'smtp':
                $result = SettingsService::saveMail($request->allPost());
                $redirect = '/admin/pzsetting.php?s=mail';
                break;
            case 'redis':
                $result = SettingsService::saveRedis($request->allPost());
                $redirect = '/admin/pzsetting.php?s=redis';
                break;
            case 'oss':
                $result = SettingsService::saveOss($request->allPost());
                $redirect = '/admin/pzsetting.php?s=oss';
                break;
            case 'space':
                $result = SettingsService::saveSpace($request->allPost());
                $redirect = '/admin/pzsetting.php?s=space';
                break;
            case 'personal':
                $result = SettingsService::savePersonal($request->allPost());
                $redirect = '/admin/pzsetting.php?s=personal';
                break;
            case 'download':
                $result = SettingsService::saveDownload($request->allPost());
                $redirect = '/admin/pzsetting.php?s=download';
                break;
            case 'upload':
                $result = SettingsService::saveUpload($request->allPost());
                $redirect = '/admin/pzsetting.php?s=upload';
                break;
            case 'storage':
                $result = SettingsService::saveStorage($request->allPost());
                $redirect = '/admin/pzsetting.php?s=storage';
                break;
            default:
                $result = ['ok' => false, 'message' => '未知配置段'];
                $redirect = '/admin/pzsetting.php';
        }
        $this->notice($result['message'], $redirect, $result['ok'] ? 'success' : 'error');
    }

    public function adminChangePassword(Request $request): void
    {
        $password = (string)$request->post('password', '');
        if ($password === '' || strlen($password) < 6) {
            $this->notice('Password is empty or too short', '/admin/gapwp.php', 'error');
        }
        if (!AuthService::adminChangePassword($password)) {
            $this->notice('Failed to update password', '/admin/gapwp.php', 'error');
        }
        $this->notice('Password updated successfully', '/admin/login.php', 'success');
    }

    public function profileSave(Request $request): void
    {
        $result = ProfileService::save(
            (string)$request->post('nickname', ''),
            (string)$request->post('qq', ''),
            (string)$request->post('grjj', '')
        );
        $this->notice($result['message'], '/admin/cdxl.php', $result['success'] ? 'success' : 'error');
    }
}
