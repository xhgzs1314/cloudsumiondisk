<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * files（文件）数据访问（P2 A-03）
 */
final class FileRepository
{
    /** @return array<int,array<string,mixed>> */
    public function listRecent(int $limit = 200): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`pwd`,`froms`,`timei`,`numd`,`sizes`,`asets`,`isdic` FROM `files` ORDER BY `timei` DESC LIMIT ?'
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function listByOwner(string $uid): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`timei`,`pwd`,`asets`,`numd`,`sizes` FROM `files` WHERE `froms` = ? ORDER BY `timei` DESC'
        );
        $stmt->execute([$uid]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function listByOwnerAndDir(string $uid, string $dir, ?int $limit = null): array
    {
        $sql = 'SELECT `id`,`names`,`timei`,`sizes`,`asets`,`numd` FROM `files` WHERE `froms` = ? AND `isdic` = ? ORDER BY `timei` DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . (int)$limit;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute([$uid, $dir]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function findById(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `files` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwned(string $uid, string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `files` WHERE `id` = ? AND `froms` = ? LIMIT 1');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedForUpdate(PDO $pdo, string $uid, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `files` WHERE `id` = ? AND `froms` = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function idExists(string $id): bool
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM `files` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        return (bool)$stmt->fetchColumn();
    }

    public function insert(array $data): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `files` (`id`,`names`,`pwd`,`froms`,`timei`,`asets`,`numd`,`isdic`,`sizes`) VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $data['id'],
            $data['names'],
            $data['pwd'] ?? 'null',
            $data['froms'],
            $data['timei'],
            $data['asets'],
            $data['numd'] ?? -1,
            $data['isdic'] ?? '/',
            $data['sizes'] ?? 0,
        ]);
    }

    public function updateMeta(string $uid, string $id, string $name, string $pwd): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `files` SET `names` = ?, `pwd` = ? WHERE `id` = ? AND `froms` = ?');
        $stmt->execute([$name, $pwd, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function move(string $uid, string $id, string $dir): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `files` SET `isdic` = ? WHERE `id` = ? AND `froms` = ?');
        $stmt->execute([$dir, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function decrementNumd(string $id): void
    {
        $stmt = Database::pdo()->prepare('UPDATE `files` SET `numd` = `numd` - 1 WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    public function delete(string $id): void
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `files` WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    public function deleteOwned(string $uid, string $id): bool
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `files` WHERE `id` = ? AND `froms` = ?');
        $stmt->execute([$id, $uid]);
        return $stmt->rowCount() > 0;
    }

    /** @param array<int,string> $dirIds */
    public function listByDirsForUpdate(PDO $pdo, string $uid, array $dirIds): array
    {
        if (empty($dirIds)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($dirIds), '?'));
        $sql = "SELECT * FROM `files` WHERE `froms` = ? AND `isdic` IN ($ph) FOR UPDATE";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$uid], $dirIds));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function count(): int
    {
        return (int)Database::pdo()->query('SELECT COUNT(*) FROM `files`')->fetchColumn();
    }
}
