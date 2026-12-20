<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * dic（目录/卷宗）数据访问（P2 A-03）
 */
final class DirectoryRepository
{
    /** @return array<int,array<string,mixed>> */
    public function listRecent(int $limit = 20): array
    {
        $stmt = Database::pdo()->prepare('SELECT `id`,`names`,`timei`,`froms`,`dicfrom` FROM `dic` ORDER BY `timei` DESC LIMIT ?');
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function listChildren(string $uid, string $parentId): array
    {
        $stmt = Database::pdo()->prepare('SELECT `id`,`names`,`timei`,`dicfrom` FROM `dic` WHERE `froms` = ? AND `dicfrom` = ? ORDER BY `timei` DESC');
        $stmt->execute([$uid, $parentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function findOwned(string $uid, string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `dic` WHERE `id` = ? AND `froms` = ? LIMIT 1');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedForUpdate(PDO $pdo, string $uid, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `dic` WHERE `id` = ? AND `froms` = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findById(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `dic` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function idExists(string $id): bool
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM `dic` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        return (bool)$stmt->fetchColumn();
    }

    public function insert(array $data): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `dic` (`id`,`names`,`timei`,`froms`,`dicfrom`) VALUES (?,?,?,?,?)'
        );
        $stmt->execute([
            $data['id'],
            $data['names'],
            $data['timei'],
            $data['froms'],
            $data['dicfrom'] ?? '/',
        ]);
    }

    public function rename(string $uid, string $id, string $newName): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `dic` SET `names` = ? WHERE `id` = ? AND `froms` = ?');
        $stmt->execute([$newName, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function move(string $uid, string $id, string $parent): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `dic` SET `dicfrom` = ? WHERE `id` = ? AND `froms` = ?');
        $stmt->execute([$parent, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function delete(string $id): void
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `dic` WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    /**
     * 广度优先收集目录及全部后代目录 id。
     * @return array<int,string>
     */
    public function collectDescendantIds(PDO $pdo, string $uid, string $rootId): array
    {
        $all = [$rootId];
        $queue = [$rootId];
        $stmt = $pdo->prepare('SELECT `id` FROM `dic` WHERE `dicfrom` = ? AND `froms` = ?');
        while ($queue) {
            $current = array_shift($queue);
            $stmt->execute([$current, $uid]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $childId) {
                $childId = (string)$childId;
                if (!in_array($childId, $all, true)) {
                    $all[] = $childId;
                    $queue[] = $childId;
                }
            }
        }
        return $all;
    }

    /**
     * 确认目录 id 属于该用户（'/' 视为根）。
     */
    public function isOwnedOrRoot(string $uid, string $dirId): bool
    {
        if ($dirId === '/') {
            return true;
        }
        return $this->findOwned($uid, $dirId) !== null;
    }

    public function isDescendantOf(PDO $pdo, string $uid, string $candidateId, string $ancestorId): bool
    {
        if ($candidateId === '/' || $candidateId === $ancestorId) {
            return false;
        }
        $cursor = $candidateId;
        $guard = 0;
        while ($cursor !== '/' && $cursor !== '' && $guard++ < 100) {
            if ($cursor === $ancestorId) {
                return true;
            }
            $row = $this->findOwned($uid, $cursor);
            if ($row === null) {
                return false;
            }
            $cursor = (string)($row['dicfrom'] ?? '/');
        }
        return false;
    }

    public function count(): int
    {
        return (int)Database::pdo()->query('SELECT COUNT(*) FROM `dic`')->fetchColumn();
    }
}
