<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * shares（分享链接，P2 A-03/A-04 schema；P3 F-03 功能落地）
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
            $data['permission'] ?? 'download',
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

    public function findOwnedById(string $userId, int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `shares` WHERE `id` = ? AND `user_id` = ? LIMIT 1');
        $stmt->execute([$id, $userId]);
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
        $stmt = Database::pdo()->prepare('UPDATE `shares` SET `revoked_at` = NOW() WHERE `id` = ? AND `user_id` = ? AND `revoked_at` IS NULL');
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount() > 0;
    }

    public function incrementAccess(int $id): void
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE `shares` SET `access_count` = `access_count` + 1, `last_access_at` = NOW() WHERE `id` = ?'
        );
        $stmt->execute([$id]);
    }
}
