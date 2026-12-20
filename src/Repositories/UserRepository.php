<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * user（用户）与 users（管理员）数据访问（P2 A-03）
 */
final class UserRepository
{
    public function findByUsername(string $username): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `user` WHERE `username` = ? LIMIT 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findById(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `user` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findByIdForUpdate(PDO $pdo, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `user` WHERE `id` = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function idExists(string $id): bool
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM `user` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        return (bool)$stmt->fetchColumn();
    }

    public function create(array $data): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `user` (`id`,`username`,`password`,`bdmail`,`capacity`,`rate`,`rated`,`capacityed`,`vip`,`qddate`)'
            . ' VALUES (?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $data['id'],
            $data['username'],
            $data['password'],
            $data['bdmail'] ?? '',
            $data['capacity'] ?? 0,
            $data['rate'] ?? 0,
            $data['rated'] ?? 0,
            $data['capacityed'] ?? 0,
            $data['vip'] ?? '1970-01-01 00:00:00',
            $data['qddate'] ?? '1970-01-01 00:00:00',
        ]);
    }

    public function updatePassword(string $id, string $hash): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `user` SET `password` = ?, `updated_at` = NOW() WHERE `id` = ?');
        $stmt->execute([$hash, $id]);
    }

    public function delete(string $id): void
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `user` WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    /** @param array<int,string> $allowed */
    public function updateProfileField(string $id, string $field, mixed $value, array $allowed): bool
    {
        if (!in_array($field, $allowed, true)) {
            return false;
        }
        $stmt = Database::pdo()->prepare("UPDATE `user` SET `{$field}` = ? WHERE `id` = ?");
        $stmt->execute([$value, $id]);
        return $stmt->rowCount() > 0;
    }

    public function addCapacityUsed(string $id, float $deltaGb): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `user` SET `capacityed` = GREATEST(0, `capacityed` + ?) WHERE `id` = ?');
        $stmt->execute([$deltaGb, $id]);
    }

    public function addRated(string $id, float $deltaGb): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `user` SET `rated` = `rated` + ? WHERE `id` = ?');
        $stmt->execute([$deltaGb, $id]);
    }

    public function updateVip(string $id, string $vip): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `user` SET `vip` = ? WHERE `id` = ?');
        $stmt->execute([$vip, $id]);
    }

    public function updateSignin(string $id, float $rated, string $date): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `user` SET `rated` = ?, `qddate` = ? WHERE `id` = ?');
        $stmt->execute([$rated, $date, $id]);
    }

    /** @return array<int,array<string,mixed>> */
    public function listAdminProfile(): array
    {
        $rows = Database::pdo()->query(
            'SELECT id,username,bdmail,capacity,rate,rated,capacityed,vip,qddate FROM `user`'
        )->fetchAll(PDO::FETCH_ASSOC);
        return $rows ?: [];
    }

    public function count(): int
    {
        return (int)Database::pdo()->query('SELECT COUNT(*) FROM `user`')->fetchColumn();
    }

    // ---------------- 管理员（users 表） ----------------

    public function findAdminByUsername(string $username): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT `username`,`password` FROM `users` WHERE `username` = ? LIMIT 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function firstAdminUsername(): ?string
    {
        $name = Database::pdo()->query('SELECT `username` FROM `users` ORDER BY `username` LIMIT 1')->fetchColumn();
        return $name === false ? null : (string)$name;
    }

    public function updateAdminPassword(string $username, string $hash): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `users` SET `password` = ? WHERE `username` = ?');
        $stmt->execute([$hash, $username]);
    }
}
