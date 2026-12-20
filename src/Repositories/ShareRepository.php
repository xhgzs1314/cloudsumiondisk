<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * shares（分享链接，P2 A-03/A-04 建的 schema；功能补齐在 P3 F-03）
 */
final class ShareRepository
{
    public function create(array $data): int
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `shares` (`user_id`,`resource_type`,`resource_id`,`token`,`password_hash`,`expires_at`,`permission`,`created_at`)'
            . ' VALUES (?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $data['user_id'],
            $data['resource_type'],
            $data['resource_id'],
            $data['token'],
            $data['password_hash'] ?? null,
            $data['expires_at'] ?? null,
            $data['permission'] ?? 'view',
            $data['created_at'] ?? date('Y-m-d H:i:s'),
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    public function findByToken(string $token): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `shares` WHERE `token` = ? LIMIT 1');
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<int,array<string,mixed>> */
    public function listByUser(string $userId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `shares` WHERE `user_id` = ? ORDER BY `id` DESC');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function revoke(string $userId, int $id): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `shares` SET `revoked_at` = NOW() WHERE `id` = ? AND `user_id` = ?');
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount() > 0;
    }
}
