<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Logger;
use App\Support\RateLimiter;
use App\Support\Security;
use App\Support\Settings;

/**
 * 邮件服务（P2 A-06）：注册通知邮件（受控模板）+ 管理员 IMAP 登录挑战
 */
final class MailService
{
    private const ALLOWED_SUBJECTS = ['codetoregister'];

    /**
     * 发送注册相关邮件（沿用 P0 收口后的严格白名单与限流）。
     * @return array{code:int,message:string}
     */
    public static function sendRegistrationMail(string $to, string $subject, string $message): array
    {
        $settings = Settings::get('setting_mail_array', []);
        $validEmail = \App\Support\Validator::email($to);
        if (!in_array($subject, self::ALLOWED_SUBJECTS, true)
            || !$validEmail
            || !preg_match('/^codetoregister:(\S+@\S+\.\S+)$/', $message, $m)
            || $m[1] !== $to) {
            return ['code' => 400, 'message' => 'invalid mail request'];
        }
        $ip = Security::clientIp();
        if (!RateLimiter::allow('mail_ip', $ip, 20, 3600)
            || !RateLimiter::allow('mail_to', $to, 5, 3600)) {
            return ['code' => 429, 'message' => 'too many requests'];
        }
        $root = CSD_ROOT . '/';
        require_once $root . 'phpmailer/src/Exception.php';
        require_once $root . 'phpmailer/src/PHPMailer.php';
        require_once $root . 'phpmailer/src/SMTP.php';
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->CharSet = 'UTF-8';
            $mail->SMTPDebug = 0;
            $mail->isSMTP();
            $mail->Host = (string)($settings['smtp_host'] ?? '');
            $mail->SMTPAuth = true;
            $mail->Username = (string)($settings['smtp_user'] ?? '');
            $mail->Password = (string)($settings['smtp_pass'] ?? '');
            $mail->SMTPSecure = (string)($settings['smtp_secure'] ?? 'ssl');
            $mail->Port = (int)($settings['smtp_port'] ?? 465);
            $mail->setFrom((string)($settings['smtp_user'] ?? ''), '管理员');
            $mail->addAddress($to);
            $mail->isHTML(true);
            $mail->Subject = '注册验证码 ' . date('Y-m-d H:i');
            $mail->Body = '<p>您的注册邮箱为：' . Security::h($m[1]) . '</p><p>验证码由前端生成，请在注册页完成校验。</p>';
            $mail->AltBody = '注册邮箱：' . $m[1];
            $mail->send();
            AuditService::record('mail_send', 'mail', $to, null, 'subject=' . $subject);
            return ['code' => 200, 'message' => 'sent'];
        } catch (\Throwable $e) {
            Logger::error('sendmail error: ' . $e->getMessage());
            return ['code' => 400, 'message' => 'send failed'];
        }
    }

    /** 管理员邮箱登录挑战码（展示在登录页） */
    public static function adminLoginChallenge(): string
    {
        $settings = Settings::get('setting_mail_array', []);
        $website = Settings::get('website_array', []);
        $minute = date('YmdHmi');
        $key = Security::clientIp() . $minute;
        $domain = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return hash_hmac(
            'sha256',
            $domain . (string)($website['admin'] ?? 'admin') . (string)($settings['smtp_user'] ?? '') . $key,
            (string)($website['quascode'] ?? '')
        );
    }

    /**
     * 校验 IMAP 收件箱中的 auth-login 邮件。
     * @return array{status:int,message:string}
     */
    public static function verifyAdminImap(): array
    {
        if (!extension_loaded('imap')) {
            return ['status' => 0, 'message' => 'IMAP extension is not enabled'];
        }
        $settings = Settings::get('setting_mail_array', []);
        $website = Settings::get('website_array', []);
        $imap = Settings::get('mail_imaps', []);
        $host = (string)($imap['imap_host'] ?? '{imap.qq.com:993/imap/ssl}');
        $user = (string)($settings['smtp_user'] ?? '');
        $pass = (string)($settings['smtp_pass'] ?? '');
        $expectedContent = self::adminLoginChallenge();
        $imapStream = @imap_open($host, $user, $pass);
        if (!$imapStream) {
            return ['status' => 0, 'message' => 'Unable to connect to mail server'];
        }
        $since = date('d-M-Y', time() - 300);
        $emails = imap_search($imapStream, 'UNSEEN SINCE ' . $since);
        $result = ['status' => 0, 'message' => 'No eligible messages were found'];
        if ($emails) {
            foreach ($emails as $emailNumber) {
                $header = imap_headerinfo($imapStream, $emailNumber);
                $overview = imap_fetch_overview($imapStream, $emailNumber, 0);
                $body = imap_fetchbody($imapStream, $emailNumber, 1);
                $subject = mb_decode_mimeheader(quoted_printable_decode((string)($overview[0]->subject ?? '')));
                $structure = imap_fetchstructure($imapStream, $emailNumber);
                if ($structure && $structure->encoding === 3) {
                    $body = base64_decode($body);
                } elseif ($structure && $structure->encoding === 4) {
                    $body = quoted_printable_decode($body);
                } elseif ($structure && $structure->encoding === 0) {
                    $body = quoted_printable_decode($body);
                }
                $body = base64_decode($body);
                $from = isset($header->from[0]) ? ($header->from[0]->mailbox . '@' . $header->from[0]->host) : '';
                if (strcasecmp($subject, 'auth-login') === 0 && trim((string)$body) === $expectedContent && $from === $user) {
                    $result = ['status' => 1, 'message' => 'Verification successful'];
                } else {
                    $result = ['status' => 0, 'message' => 'Validation failed'];
                }
                imap_delete($imapStream, $emailNumber);
            }
            imap_expunge($imapStream);
        }
        imap_close($imapStream);
        return $result;
    }
}
