<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * dic（目录/卷宗）数据访问（P2 A-03；P3：软删除、图标、WebDAV 辅助）
 * 默认查询均排除已软删除（deleted_at IS NOT NULL）的卷宗。
 */
final class DirectoryRepository
{
    /** @return array<int,array<string,mixed>> */
    public function listRecent(int $limit = 20): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`timei`,`froms`,`dicfrom`,`icon` FROM `dic` WHERE `deleted_at` IS NULL ORDER BY `timei` DESC LIMIT ?'
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function listChildren(string $uid, string $parentId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`timei`,`dicfrom`,`icon` FROM `dic` WHERE `froms` = ? AND `dicfrom` = ? AND `deleted_at` IS NULL ORDER BY `timei` DESC'
        );
        $stmt->execute([$uid, $parentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> 用户全部未删除卷宗（下拉/批量移动/WebDAV） */
    public function listAllActive(string $uid): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`timei`,`dicfrom`,`icon` FROM `dic` WHERE `froms` = ? AND `deleted_at` IS NULL ORDER BY `timei` ASC'
        );
        $stmt->execute([$uid]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function findOwned(string $uid, string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `dic` WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL LIMIT 1');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedIncludingDeleted(string $uid, string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `dic` WHERE `id` = ? AND `froms` = ? LIMIT 1');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedForUpdate(PDO $pdo, string $uid, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `dic` WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL LIMIT 1 FOR UPDATE');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedIncludingDeletedForUpdate(PDO $pdo, string $uid, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `dic` WHERE `id` = ? AND `froms` = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findActiveChildByName(string $uid, string $parentId, string $name): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `dic` WHERE `froms` = ? AND `dicfrom` = ? AND `names` = ? AND `deleted_at` IS NULL LIMIT 1'
        );
        $stmt->execute([$uid, $parentId, $name]);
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
            'INSERT INTO `dic` (`id`,`names`,`timei`,`froms`,`dicfrom`,`icon`) VALUES (?,?,?,?,?,?)'
        );
        $stmt->execute([
            $data['id'],
            $data['names'],
            $data['timei'],
            $data['froms'],
            $data['dicfrom'] ?? '/',
            $data['icon'] ?? '',
        ]);
    }

    public function rename(string $uid, string $id, string $newName): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `dic` SET `names` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL');
        $stmt->execute([$newName, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function updateIcon(string $uid, string $id, string $icon): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `dic` SET `icon` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL');
        $stmt->execute([$icon, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function move(string $uid, string $id, string $parent): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `dic` SET `dicfrom` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL');
        $stmt->execute([$parent, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function delete(string $id): void
    {
        $stmt = Database::pdo()->prepare('DELETE FROM `dic` WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    /** 软删除单个卷宗（调用方负责递归子树）。 */
    public function softDelete(PDO $pdo, string $uid, array $ids, string $now): int
    {
        if (!$ids) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE `dic` SET `deleted_at` = ? WHERE `froms` = ? AND `deleted_at` IS NULL AND `id` IN ($ph)");
        $stmt->execute(array_merge([$now, $uid], array_values($ids)));
        return $stmt->rowCount();
    }

    public function restore(PDO $pdo, string $uid, string $id, string $newParent): bool
    {
        $stmt = $pdo->prepare(
            'UPDATE `dic` SET `deleted_at` = NULL, `dicfrom` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NOT NULL'
        );
        $stmt->execute([$newParent, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function purge(PDO $pdo, string $uid, array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM `dic` WHERE `froms` = ? AND `id` IN ($ph)");
        $stmt->execute(array_merge([$uid], array_values($ids)));
        return $stmt->rowCount();
    }

    /** @return array<int,array<string,mixed>> */
    public function listDeleted(string $uid): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`timei`,`dicfrom`,`icon`,`deleted_at` FROM `dic` WHERE `froms` = ? AND `deleted_at` IS NOT NULL ORDER BY `deleted_at` DESC'
        );
        $stmt->execute([$uid]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function listExpiredDeleted(string $cutoff, int $limit = 200): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `dic` WHERE `deleted_at` IS NOT NULL AND `deleted_at` < ? ORDER BY `deleted_at` ASC LIMIT ?'
        );
        $stmt->bindValue(1, $cutoff);
        $stmt->bindValue(2, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function findOwnedByIdsIncludingDeleted(PDO $pdo, string $uid, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT * FROM `dic` WHERE `froms` = ? AND `id` IN ($ph)");
        $stmt->execute(array_merge([$uid], array_values($ids)));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * 广度优先收集目录及全部后代目录 id。
     * @return array<int,string>
     */
    public function collectDescendantIds(PDO $pdo, string $uid, string $rootId, bool $includeDeleted = false): array
    {
        $all = [$rootId];
        $queue = [$rootId];
        $sql = 'SELECT `id` FROM `dic` WHERE `dicfrom` = ? AND `froms` = ?' . ($includeDeleted ? '' : ' AND `deleted_at` IS NULL');
        $stmt = $pdo->prepare($sql);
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

    public function isDescendantOf(PDO $pdo, string $uid, string $candidateId, string $ancestorId, bool $includeDeleted = false): bool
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
            $row = $includeDeleted ? $this->findOwnedIncludingDeleted($uid, $cursor) : $this->findOwned($uid, $cursor);
            if ($row === null) {
                return false;
            }
            $cursor = (string)($row['dicfrom'] ?? '/');
        }
        return false;
    }

    public function count(): int
    {
        return (int)Database::pdo()->query('SELECT COUNT(*) FROM `dic` WHERE `deleted_at` IS NULL')->fetchColumn();
    }
}
