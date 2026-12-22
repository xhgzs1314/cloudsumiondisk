<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * shares（分享链接，P2 A-03/A-04 schema；P3 F-03 功能落地）
 * P5：链接可关联多个文件/卷宗（share_link_items），旧单对象链接按 shares 列兼容。
 */
final class ShareRepository
{
    public function create(array $data): int
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `shares` (`user_id`,`resource_type`,`resource_id`,`token`,`password_hash`,`expires_at`,`permission`,`created_at`,`audience`)'
            . ' VALUES (?,?,?,?,?,?,?,?,?)'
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
            $data['audience'] ?? 'public',
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    /**
     * 创建分享链接并写入对象清单（事务内完成）。
     * @param array<string,mixed> $data
     * @param array<int,array{resource_type:string,resource_id:string}> $items
     */
    public function createWithItems(array $data, array $items): int
    {
        return Database::transaction(function () use ($data, $items): int {
            $pdo = Database::pdo();
            $now = date('Y-m-d H:i:s');
            $stmt = $pdo->prepare(
                'INSERT INTO `shares` (`user_id`,`resource_type`,`resource_id`,`token`,`password_hash`,`expires_at`,`permission`,`created_at`,`audience`)'
                . ' VALUES (?,?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $data['user_id'],
                $data['resource_type'],
                $data['resource_id'],
                $data['token'],
                $data['password_hash'] ?? null,
                $data['expires_at'] ?? null,
                $data['permission'] ?? 'download',
                $data['created_at'] ?? $now,
                $data['audience'] ?? 'public',
            ]);
            $shareId = (int)$pdo->lastInsertId();
            if ($items) {
                $itemStmt = $pdo->prepare(
                    'INSERT INTO `share_link_items` (`share_id`,`resource_type`,`resource_id`,`sort_order`,`created_at`) VALUES (?,?,?,?,?)'
                );
                $order = 0;
                foreach ($items as $item) {
                    $itemStmt->execute([
                        $shareId,
                        (string)$item['resource_type'],
                        (string)$item['resource_id'],
                        $order++,
                        $now,
                    ]);
                }
            }
            return $shareId;
        });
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

    /** @return array<int,array<string,mixed>> */
    public function itemsByShareId(int $shareId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`share_id`,`resource_type`,`resource_id`,`sort_order` FROM `share_link_items` WHERE `share_id` = ? ORDER BY `sort_order` ASC, `id` ASC'
        );
        $stmt->execute([$shareId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function revoke(string $userId, int $id): bool
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE `shares` SET `revoked_at` = NOW(), `updated_at` = NOW() WHERE `id` = ? AND `user_id` = ? AND `revoked_at` IS NULL'
        );
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * 更新分享链接设置（字段由服务层白名单校验后传入）。
     * @param array<string,mixed> $fields
     */
    public function updateSettings(string $userId, int $id, array $fields): bool
    {
        $allowed = ['audience', 'permission', 'expires_at', 'password_hash'];
        $sets = [];
        $params = [];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $sets[] = "`{$key}` = ?";
            $params[] = $value;
        }
        if (!$sets) {
            return false;
        }
        $sets[] = '`updated_at` = NOW()';
        $params[] = $id;
        $params[] = $userId;
        $stmt = Database::pdo()->prepare(
            'UPDATE `shares` SET ' . implode(', ', $sets) . ' WHERE `id` = ? AND `user_id` = ?'
        );
        $stmt->execute($params);
        return true;
    }

    public function incrementAccess(int $id): void
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE `shares` SET `access_count` = `access_count` + 1, `last_access_at` = NOW() WHERE `id` = ?'
        );
        $stmt->execute([$id]);
    }
}
