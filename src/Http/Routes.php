<?php
declare(strict_types=1);

namespace App\Http;

use App\Controllers\AdminController;
use App\Controllers\ApiController;
use App\Controllers\AuthController;
use App\Controllers\ConsoleController;
use App\Controllers\ConsoleToolController;
use App\Controllers\DavController;
use App\Controllers\DocsController;
use App\Controllers\DownloadController;
use App\Controllers\ErrorController;
use App\Controllers\FilesController;
use App\Controllers\HomeController;
use App\Controllers\InstallController;
use App\Controllers\LeaseController;
use App\Controllers\MailController;
use App\Controllers\MainController;
use App\Controllers\MultiKeyController;
use App\Controllers\PaymentController;
use App\Controllers\PreviewController;
use App\Controllers\ShareController;
use App\Controllers\TestHarnessController;
use App\Controllers\TokenController;
use App\Controllers\UploadController;

/**
 * 显式路由表（P2 A-01）
 * 每条路由声明 methods / path / handler / middleware，禁止根据 URL 动态 include 文件。
 */
final class Routes
{
    /** @return array<int,array<string,mixed>> */
    public static function all(): array
    {
        $r = [];

        // ---------- 前台 ----------
        $r[] = ['methods' => ['GET', 'POST'], 'path' => '/', 'handler' => [HomeController::class, 'index']];
        $r[] = ['methods' => ['GET', 'POST'], 'path' => '/index.php', 'handler' => [HomeController::class, 'index']];
        $r[] = ['methods' => ['GET'], 'path' => '/main/index.php', 'handler' => [MainController::class, 'index']];
        $r[] = ['methods' => ['GET'], 'path' => '/api-docs.php', 'handler' => [DocsController::class, 'api']];
        $r[] = ['methods' => ['GET'], 'path' => '/apidoc.php', 'handler' => [DocsController::class, 'api']];
        $r[] = ['methods' => ['GET'], 'path' => '/multikey-docs.php', 'handler' => [DocsController::class, 'multiKey']];
        $r[] = ['methods' => ['GET'], 'path' => '/multikey-docs/download.php', 'handler' => [DocsController::class, 'downloadExample']];

        // ---------- WebDAV（P3 F-11） ----------
        $r[] = ['methods' => ['OPTIONS', 'GET', 'HEAD', 'PUT', 'DELETE', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'COPY', 'MOVE', 'LOCK', 'UNLOCK'], 'path' => '#^/dav(?:/.*)?$#', 'handler' => [DavController::class, 'handle']];

        // ---------- 认证 ----------
        $r[] = ['methods' => ['GET'], 'path' => '/console/login.php', 'handler' => [AuthController::class, 'consoleLogin']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/emailcode.php', 'handler' => [AuthController::class, 'sendEmailCode'], 'middleware' => ['same-origin']];
        $r[] = ['methods' => ['POST'], 'path' => '/resetpassword.php', 'handler' => [AuthController::class, 'resetPassword']];
        $r[] = ['methods' => ['POST'], 'path' => '/calllog.php', 'handler' => [AuthController::class, 'calllog']];
        $r[] = ['methods' => ['POST'], 'path' => '/callreg.php', 'handler' => [AuthController::class, 'callreg']];
        $r[] = ['methods' => ['GET', 'POST'], 'path' => '/logout.php', 'handler' => [AuthController::class, 'logout']];
        $r[] = ['methods' => ['GET', 'POST'], 'path' => '/admin/login.php', 'handler' => [AuthController::class, 'adminLogin']];
        $r[] = ['methods' => ['GET'], 'path' => '/admin/logout.php', 'handler' => [AuthController::class, 'adminLogout']];

        // ---------- 错误页 ----------
        $r[] = ['methods' => ['GET'], 'path' => '/403.php', 'handler' => [ErrorController::class, 'forbidden']];
        $r[] = ['methods' => ['GET'], 'path' => '/404.php', 'handler' => [ErrorController::class, 'notFound']];
        $r[] = ['methods' => ['GET'], 'path' => '/500.php', 'handler' => [ErrorController::class, 'serverError']];

        // ---------- 下载 / 分享 ----------
        $r[] = ['methods' => ['GET'], 'path' => '/files/', 'handler' => [DownloadController::class, 'index']];
        $r[] = ['methods' => ['GET'], 'path' => '/files/index.php', 'handler' => [DownloadController::class, 'index']];
        $r[] = ['methods' => ['GET'], 'path' => '/files/preview.php', 'handler' => [PreviewController::class, 'show']];
        $r[] = ['methods' => ['GET'], 'path' => '/files/lease.php', 'handler' => [LeaseController::class, 'lease']];
        // ---------- 多匙（MultiKey）V1 ----------
        $r[] = ['methods' => ['GET'], 'path' => '/files/mk-challenge.php', 'handler' => [MultiKeyController::class, 'challenge'], 'middleware' => ['same-origin']];
        $r[] = ['methods' => ['POST'], 'path' => '/files/mk-auth.php', 'handler' => [MultiKeyController::class, 'auth'], 'middleware' => ['same-origin', 'csrf']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/multikey/config.php', 'handler' => [MultiKeyController::class, 'configSave'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/multikey/rotate.php', 'handler' => [MultiKeyController::class, 'rotate'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/multikey/revoke.php', 'handler' => [MultiKeyController::class, 'revoke'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['GET'], 'path' => '/files/export.php', 'handler' => [ConsoleToolController::class, 'exportDownload'], 'middleware' => ['console']];
        $r[] = ['methods' => ['POST'], 'path' => '/files/updatepz.php', 'handler' => [FilesController::class, 'updatePz'], 'middleware' => ['same-origin']];
        $r[] = ['methods' => ['POST'], 'path' => '/files/getauth/index.php', 'handler' => [FilesController::class, 'zipAuth'], 'middleware' => ['admin']];
        $r[] = ['methods' => ['GET'], 'path' => '#^/shared/([A-Za-z0-9_-]+)/download$#', 'handler' => [ShareController::class, 'linkDownload']];
        $r[] = ['methods' => ['GET', 'POST'], 'path' => '#^/shared/([A-Za-z0-9_-]+)$#', 'handler' => [ShareController::class, 'linkShow']];
        $r[] = ['methods' => ['GET', 'POST'], 'path' => '#^/share/([^/]+)$#', 'handler' => [ShareController::class, 'show']];

        // ---------- 控制台 P3 工具页与动作 ----------
        $r[] = ['methods' => ['GET'], 'path' => '/console/search.php', 'handler' => [ConsoleToolController::class, 'search'], 'middleware' => ['console']];
        $r[] = ['methods' => ['GET'], 'path' => '/console/trash.php', 'handler' => [ConsoleToolController::class, 'trash'], 'middleware' => ['console']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/trash.php', 'handler' => [ConsoleToolController::class, 'trashAction'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['GET'], 'path' => '/console/orders.php', 'handler' => [ConsoleToolController::class, 'orders'], 'middleware' => ['console']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/orderstatus.php', 'handler' => [ConsoleToolController::class, 'orderStatus'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/changepassword.php', 'handler' => [ConsoleToolController::class, 'changePassword'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['GET'], 'path' => '/console/batch.php', 'handler' => [ConsoleToolController::class, 'batchStatus'], 'middleware' => ['console']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/batch.php', 'handler' => [ConsoleToolController::class, 'batchAction'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/sharelinks.php', 'handler' => [ConsoleToolController::class, 'shareLinkCreate'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/sharelink/update.php', 'handler' => [ConsoleToolController::class, 'shareLinkUpdate'], 'middleware' => ['console', 'csrf']];
        $r[] = ['methods' => ['POST'], 'path' => '/console/sharelink/revoke.php', 'handler' => [ConsoleToolController::class, 'shareLinkRevoke'], 'middleware' => ['console', 'csrf']];

        // ---------- 控制台 ----------
        $console = [
            'pannel.php' => 'pannel', 'upload.php' => 'upload', 'shares.php' => 'shares',
            'vips.php' => 'vips', 'trafficandmore.php' => 'trafficandmore', 'datechar.php' => 'datechar',
            'set.php' => 'set', 'index.php' => 'legacyIndex', 'run.php' => 'run',
        ];
        foreach ($console as $file => $method) {
            $r[] = ['methods' => ['GET', 'POST'], 'path' => '/console/' . $file, 'handler' => [ConsoleController::class, $method], 'middleware' => ['console']];
        }
        $r[] = ['methods' => ['GET', 'POST'], 'path' => '#^/console/([A-Za-z0-9_-]+)$#', 'handler' => [ConsoleController::class, 'legacyIndex'], 'middleware' => ['console']];

        // ---------- API（apicommand） ----------
        $apiMethods = [
            'listfiles' => 'listfiles', 'getinfo' => 'getinfo', 'delete' => 'delete', 'deletedic' => 'deletedic',
            'update' => 'update', 'updatefolder' => 'updatefolder', 'updatefoldername' => 'updatefoldername',
            'updatefoldericon' => 'updatefoldericon', 'updatetags' => 'updatetags', 'starfile' => 'starFile',
            'extheme' => 'extheme', 'cdk' => 'cdk', 'qdlunder' => 'qdlunder', 'reportnew' => 'reportnew',
            'changepassword' => 'changepassword',
        ];
        foreach ($apiMethods as $name => $method) {
            foreach (['/apicommand/' . $name, '/apicommand/' . $name . '/index.php'] as $path) {
                $r[] = ['methods' => ['POST'], 'path' => $path, 'handler' => [ApiController::class, $method], 'middleware' => ['same-origin']];
            }
        }

        // ---------- 上传 ----------
        foreach (['/upload', '/upload/index.php'] as $path) {
            $r[] = ['methods' => ['POST'], 'path' => $path, 'handler' => [UploadController::class, 'handle'], 'middleware' => ['same-origin']];
        }
        foreach (['/upload/init', '/upload/init.php'] as $path) {
            $r[] = ['methods' => ['POST'], 'path' => $path, 'handler' => [UploadController::class, 'initDirect'], 'middleware' => ['same-origin']];
        }
        foreach (['/upload/complete', '/upload/complete.php'] as $path) {
            $r[] = ['methods' => ['POST'], 'path' => $path, 'handler' => [UploadController::class, 'completeDirect'], 'middleware' => ['same-origin']];
        }
        foreach (['/upload/token', '/upload/token/index.php'] as $path) {
            $r[] = ['methods' => ['GET', 'POST'], 'path' => $path, 'handler' => [TokenController::class, 'issue']];
        }

        // ---------- 支付 ----------
        $r[] = ['methods' => ['POST'], 'path' => '/pay-api/yzf/epayapi.php', 'handler' => [PaymentController::class, 'checkout'], 'middleware' => ['csrf']];
        $r[] = ['methods' => ['GET'], 'path' => '/pay-api/yzf/notify_url.php', 'handler' => [PaymentController::class, 'notify']];
        $r[] = ['methods' => ['GET'], 'path' => '/pay-api/yzf/return_url.php', 'handler' => [PaymentController::class, 'returnPage']];

        // ---------- 发信 ----------
        foreach (['/sendmail', '/sendmail/index.php'] as $path) {
            $r[] = ['methods' => ['GET'], 'path' => $path, 'handler' => [MailController::class, 'send']];
        }

        // ---------- 安装 ----------
        $r[] = ['methods' => ['GET'], 'path' => '/install', 'handler' => [InstallController::class, 'index']];
        $r[] = ['methods' => ['GET'], 'path' => '/install/index.php', 'handler' => [InstallController::class, 'index']];
        $r[] = ['methods' => ['GET'], 'path' => '/install/install.php', 'handler' => [InstallController::class, 'form']];
        $r[] = ['methods' => ['POST'], 'path' => '/install/call.php', 'handler' => [InstallController::class, 'call']];
        $r[] = ['methods' => ['GET'], 'path' => '/install/pz.php', 'handler' => [InstallController::class, 'pz']];

        // ---------- 后台页面（admin 中间件） ----------
        $adminPages = [
            'index.php' => 'index', 'pzsetting.php' => 'pzsetting', 'file.php' => 'file',
            'alluser.php' => 'alluser', 'cdk.php' => 'cdk', 'pay.php' => 'pay',
            'gapwp.php' => 'gapwp', 'cdxl.php' => 'cdxl', 'audit.php' => 'audit',
            'monitor.php' => 'monitor',
        ];
        foreach ($adminPages as $file => $method) {
            $r[] = ['methods' => ['GET'], 'path' => '/admin/' . $file, 'handler' => [AdminController::class, $method], 'middleware' => ['admin']];
        }

        // ---------- 后台读取 JSON（admin） ----------
        $adminReads = [
            'user/select/index.php' => 'userSelect',
            'files/select/index.php' => 'filesSelect',
            'files/select/report.php' => 'reportSelect',
            'cdk/select/index.php' => 'cdkSelect',
            'pay/select/index.php' => 'paySelect',
        ];
        foreach ($adminReads as $file => $method) {
            $r[] = ['methods' => ['GET', 'POST'], 'path' => '/admin/' . $file, 'handler' => [AdminController::class, $method], 'middleware' => ['admin']];
        }

        // ---------- 后台写操作（admin + csrf） ----------
        $adminWrites = [
            'user/insert/index.php' => 'userInsert',
            'user/update/index.php' => 'userUpdate',
            'user/delete/index.php' => 'userDelete',
            'files/delete/index.php' => 'filesDelete',
            'files/delete/report.php' => 'reportDelete',
            'cdk/insert/index.php' => 'cdkInsert',
            'cdk/update/index.php' => 'cdkUpdate',
            'cdk/delete/index.php' => 'cdkDelete',
            'pay/delete/index.php' => 'payDelete',
            'pay/callupdate/yzf.php' => 'payConfigSave',
            'callpasswordupdate.php' => 'adminChangePassword',
            'callbo.php' => 'profileSave',
        ];
        foreach ($adminWrites as $file => $method) {
            $r[] = ['methods' => ['POST'], 'path' => '/admin/' . $file, 'handler' => [AdminController::class, $method], 'middleware' => ['admin', 'csrf']];
        }
        foreach (['smtp' => 'smtp', 'redis' => 'redis', 'oss' => 'oss', 'space' => 'space', 'personal' => 'personal', 'download' => 'download', 'upload' => 'upload', 'storage' => 'storage'] as $file => $section) {
            $r[] = [
                'methods' => ['POST'],
                'path' => '/admin/plugin/call/' . $file . '.php',
                'handler' => static function (Request $request) use ($section): void {
                    (new AdminController())->pluginSave($request, $section);
                },
                'middleware' => ['admin', 'csrf'],
            ];
        }

        // ---------- 测试预览（仅 CSD_TEST_HARNESS=true 时有效，否则 404） ----------
        $r[] = ['methods' => ['GET'], 'path' => '#^/tests/e2e/console-preview\.php$#', 'handler' => [TestHarnessController::class, 'consolePreview']];
        $r[] = ['methods' => ['GET'], 'path' => '#^/tests/e2e/admin-preview\.php$#', 'handler' => [TestHarnessController::class, 'adminPreview']];

        return $r;
    }
}
