<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * orders（支付订单）数据访问
 */
final class OrderRepository
{
    /** @return array<int,array<string,mixed>> */
    public function listAll(): array
    {
        return Database::pdo()->query('SELECT * FROM `orders` ORDER BY `finishtime` DESC')->fetchAll() ?: [];
    }

    public function findByNo(string $orderNo): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `orders` WHERE `orders` = ? LIMIT 1');
        $stmt->execute([$orderNo]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findByNoForUpdate(PDO $pdo, string $orderNo): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `orders` WHERE `orders` = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$orderNo]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function insertPending(string $orderNo, string $productKey, float $amount, string $userParam = '', ?string $buyerId = null): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `orders` (`orders`,`order_name`,`callway`,`finishtime`,`amount`,`status`,`idempotency_key`,`user_id`,`paid_at`)'
            . ' VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $orderNo,
            $productKey,
            'yzf',
            date('Y-m-d H:i:s'),
            $amount,
            'pending',
            $orderNo,
            ($buyerId !== null && $buyerId !== '') ? $buyerId : $userParam,
            null,
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    public function listByUser(string $userId, int $limit = 100): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `orders` WHERE `user_id` = ? ORDER BY `finishtime` DESC LIMIT ' . (int)$limit
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function findOwnedByNo(string $orderNo, string $userId): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `orders` WHERE `orders` = ? AND `user_id` = ? LIMIT 1');
        $stmt->execute([$orderNo, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function markPaid(PDO $pdo, string $orderNo, string $productKey, string $cdk, float $amount, string $userParam, string $now, ?string $buyerId = null): void
    {
        $existing = $this->findByNoForUpdate($pdo, $orderNo);
        $existingUserId = $existing !== null ? (string)($existing['user_id'] ?? '') : '';
        $userId = ($buyerId !== null && $buyerId !== '')
            ? $buyerId
            : ($existingUserId !== '' ? $existingUserId : $userParam);
        if ($existing === null) {
            $stmt = $pdo->prepare(
                'INSERT INTO `orders` (`orders`,`order_name`,`callway`,`finishtime`,`amount`,`status`,`idempotency_key`,`user_id`,`paid_at`)'
                . ' VALUES (?,?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([$orderNo, $productKey, $cdk, $now, $amount, 'paid', $orderNo, $userId, $now]);
            return;
        }
        $stmt = $pdo->prepare(
            'UPDATE `orders` SET `order_name` = ?, `callway` = ?, `finishtime` = ?, `amount` = ?, `status` = ?, `idempotency_key` = COALESCE(`idempotency_key`, ?), `user_id` = ?, `paid_at` = ? WHERE `orders` = ?'
        );
        $stmt->execute([$productKey, $cdk, $now, $amount, 'paid', $orderNo, $userId, $now, $orderNo]);
    }

    public function markFailed(string $orderNo): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `orders` SET `status` = ? WHERE `orders` = ? AND `status` = ?');
        $stmt->execute(['failed', $orderNo, 'pending']);
    }

    public function delete(string $orderNo): bool
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `orders` WHERE `orders` = ?');
        $stmt->execute([$orderNo]);
        return $stmt->rowCount() > 0;
    }

    /** @return array<int,array<string,mixed>> */
    public function listPending(int $limit = 50): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `orders` WHERE `status` = ? ORDER BY `finishtime` ASC LIMIT ' . (int)$limit);
        $stmt->execute(['pending']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function updateStatus(string $orderNo, string $status): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `orders` SET `status` = ? WHERE `orders` = ?');
        $stmt->execute([$status, $orderNo]);
    }
}
