<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Services\PaymentService;
use App\Support\Session;

/**
 * 支付入口：发起支付（唯一金额来源在服务端）、异步通知（唯一履约入口）、同步返回（只查状态）
 */
final class PaymentController extends Controller
{
    public function checkout(Request $request): void
    {
        if (!$request->isPost()) {
            Response::text('Method Not Allowed', 405);
        }
        $buyerUid = Session::consoleUid();
        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::writeClose();
        }
        $result = PaymentService::checkout($request->allPost(), $buyerUid);
        if (!$result['ok']) {
            $this->notice($result['message'] ?? '支付发起失败', '/console/vips.php', 'error');
        }
        $this->view('payment/redirect', [
            'pageTitle' => '正在跳转到支付页面',
            'brandName' => '云岚档案局',
            'brandSub' => 'PAYMENT',
            'footerBrand' => '云岚档案局 · PAYMENT',
            'formHtml' => $result['html'] ?? '',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public');
    }

    public function notify(Request $request): void
    {
        $result = PaymentService::handleNotify($request->queryAll());
        Response::text($result['ok'] ? 'success' : 'fail');
    }

    public function returnPage(Request $request): void
    {
        $result = PaymentService::handleReturn($request->queryAll());
        $this->notice($result['message'], $result['location'], $result['ok'] ? 'success' : 'error');
    }
}
