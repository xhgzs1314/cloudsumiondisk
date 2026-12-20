<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Logger;

/**
 * 馆长署名（private/profile.php，Web 根外）
 */
final class ProfileService
{
    private static function file(): string
    {
        return CSD_PRIVATE_PATH . '/profile.php';
    }

    /** @return array{name:string,contact:string,signature:string} */
    public static function get(): array
    {
        $file = self::file();
        $arr = is_file($file) ? include $file : [];
        if (!is_array($arr)) {
            $arr = [];
        }
        return [
            'name' => (string)($arr[0] ?? '管理员'),
            'contact' => (string)($arr[1] ?? ''),
            'signature' => (string)($arr[2] ?? ''),
        ];
    }

    public static function save(string $name, string $contact, string $signature): array
    {
        $name = trim($name);
        $contact = trim($contact);
        $signature = trim($signature);
        if ($name === '' || $contact === '') {
            return ['success' => false, 'message' => '请输入管理员昵称与联系方式'];
        }
        if (mb_strlen($name) > 60 || mb_strlen($contact) > 120 || mb_strlen($signature) > 200) {
            return ['success' => false, 'message' => '字段长度超出限制'];
        }
        $content = "<?php\n// 馆长署名（private/profile.php，结构化写入）\nreturn "
            . var_export([$name, $contact, $signature], true) . ";\n";
        if (file_put_contents(self::file(), $content, LOCK_EX) === false) {
            Logger::error('profile save failed');
            return ['success' => false, 'message' => '系统错误'];
        }
        @chmod(self::file(), 0600);
        AuditService::record('profile_save', 'admin', 'profile', null, 'name=' . $name);
        return ['success' => true, 'message' => '修改成功'];
    }
}
