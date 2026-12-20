<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\MailService;

/**
 * 受控发信入口（保留严格白名单，关闭开放中继）
 */
final class MailController
{
    public function send(Request $request): void
    {
        $to = trim((string)$request->query('to', ''));
        $subject = trim((string)$request->query('subject', ''));
        $message = trim((string)$request->query('message', ''));
        $result = MailService::sendRegistrationMail($to, $subject, $message);
        Response::json(['code' => $result['code']]);
    }
}
