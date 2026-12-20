<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;

/**
 * report（举报）数据访问
 */
final class ReportRepository
{
    /** @return array<int,array<string,mixed>> */
    public function listAll(): array
    {
        return Database::pdo()->query('SELECT * FROM `report` ORDER BY `timei` DESC')->fetchAll() ?: [];
    }

    public function findById(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `report` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function idExists(string $id): bool
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM `report` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        return (bool)$stmt->fetchColumn();
    }

    public function insert(array $data): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `report` (`id`,`fileid`,`reason`,`filename`,`timei`,`userid`,`beuserid`) VALUES (?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $data['id'], $data['fileid'], $data['reason'], $data['filename'],
            $data['timei'], $data['userid'], $data['beuserid'],
        ]);
    }

    public function delete(string $id): bool
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `report` WHERE `id` = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }
}
