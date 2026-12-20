<?php
declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * 密码哈希与历史格式兼容迁移（P2 A-06；源 P0 S-07）
 */
final class Password
{
    public static function hash(string $plain): string
    {
        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => 10]);
    }

    public static function verify(string $plain, string $stored): bool
    {
        if ($stored === '') {
            return false;
        }
        if (password_verify($plain, $stored)) {
            return true;
        }
        if (preg_match('/^[a-f0-9]{32}$/i', $stored) && hash_equals(strtolower($stored), md5($plain))) {
            return true;
        }
        return hash_equals($stored, $plain);
    }

    /**
     * 校验并在必要时升级为 bcrypt。
     */
    public static function verifyAndUpgrade(PDO $pdo, string $table, string $idCol, string $idVal, string $plain, string $stored): bool
    {
        if (!self::verify($plain, $stored)) {
            return false;
        }
        if (!password_verify($plain, $stored)) {
            $allowedTables = ['user' => true, 'users' => true];
            $allowedCols = ['id' => true, 'username' => true];
            if (isset($allowedTables[$table]) && isset($allowedCols[$idCol])) {
                $stmt = $pdo->prepare("UPDATE `{$table}` SET `password` = ? WHERE `{$idCol}` = ?");
                $stmt->execute([self::hash($plain), $idVal]);
            }
        }
        return true;
    }
}
