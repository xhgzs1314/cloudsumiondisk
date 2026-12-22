<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * files（文件）数据访问（P2 A-03；P3：软删除、标签、搜索、WebDAV 辅助）
 * 默认查询均排除已软删除（deleted_at IS NOT NULL）的文件。
 */
final class FileRepository
{
    /** @return array<int,array<string,mixed>> */
    public function listRecent(int $limit = 200): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`pwd`,`froms`,`timei`,`numd`,`sizes`,`asets`,`isdic`,`tags` FROM `files` WHERE `deleted_at` IS NULL ORDER BY `timei` DESC LIMIT ?'
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function listByOwner(string $uid): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`timei`,`pwd`,`asets`,`numd`,`sizes`,`isdic`,`tags`,`hide_in_space`,`remark`,`starred` FROM `files` WHERE `froms` = ? AND `deleted_at` IS NULL ORDER BY `timei` DESC'
        );
        $stmt->execute([$uid]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** 公共档案室清单：排除已勾选「取消在公告空间展示」的文件。 */
    public function listPublicRecent(int $limit = 200): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`pwd`,`froms`,`timei`,`numd`,`sizes`,`asets`,`isdic`,`tags` FROM `files`'
            . ' WHERE `deleted_at` IS NULL AND `hide_in_space` = 0 ORDER BY `timei` DESC LIMIT ?'
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function listByOwnerAndDir(string $uid, string $dir, ?int $limit = null): array
    {
        $sql = 'SELECT `id`,`names`,`pwd`,`timei`,`sizes`,`asets`,`numd`,`tags`,`hide_in_space`,`remark`,`starred` FROM `files` WHERE `froms` = ? AND `isdic` = ? AND `deleted_at` IS NULL ORDER BY `timei` DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . (int)$limit;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute([$uid, $dir]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function findById(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `files` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findByIdIncludingDeleted(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `files` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwned(string $uid, string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `files` WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL LIMIT 1');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedIncludingDeleted(string $uid, string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `files` WHERE `id` = ? AND `froms` = ? LIMIT 1');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedForUpdate(PDO $pdo, string $uid, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `files` WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL LIMIT 1 FOR UPDATE');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findOwnedIncludingDeletedForUpdate(PDO $pdo, string $uid, string $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM `files` WHERE `id` = ? AND `froms` = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findActiveByOwnerDirName(string $uid, string $dir, string $name): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `files` WHERE `froms` = ? AND `isdic` = ? AND `names` = ? AND `deleted_at` IS NULL LIMIT 1'
        );
        $stmt->execute([$uid, $dir, $name]);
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
            'INSERT INTO `files` (`id`,`names`,`pwd`,`froms`,`timei`,`asets`,`numd`,`isdic`,`sizes`,`tags`,`hide_in_space`)'
            . ' VALUES (?,?,?,?,?,?,?,?,?,?,?)'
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
            $data['tags'] ?? '',
            $data['hide_in_space'] ?? 0,
        ]);
    }

    public function updateMeta(string $uid, string $id, string $name, string $pwd, ?string $tags = null, ?int $hideInSpace = null, ?string $remark = null, ?int $starred = null): bool
    {
        // MySQL 在 UPDATE 值未变化时 rowCount() 为 0，不能据此判定失败；
        // 先以归属条件确认目标行存在，再执行幂等更新。
        $owned = Database::pdo()->prepare(
            'SELECT 1 FROM `files` WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL LIMIT 1'
        );
        $owned->execute([$id, $uid]);
        if (!$owned->fetchColumn()) {
            return false;
        }
        $sets = ['`names` = ?', '`pwd` = ?'];
        $params = [$name, $pwd];
        if ($tags !== null) {
            $sets[] = '`tags` = ?';
            $params[] = $tags;
        }
        if ($hideInSpace !== null) {
            $sets[] = '`hide_in_space` = ?';
            $params[] = $hideInSpace;
        }
        if ($remark !== null) {
            $sets[] = '`remark` = ?';
            $params[] = $remark;
        }
        if ($starred !== null) {
            $sets[] = '`starred` = ?';
            $params[] = $starred;
        }
        $params[] = $id;
        $params[] = $uid;
        $stmt = Database::pdo()->prepare(
            'UPDATE `files` SET ' . implode(', ', $sets) . ' WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL'
        );
        $stmt->execute($params);
        return true;
    }

    public function updateStarred(string $uid, string $id, int $starred): bool
    {
        $owned = Database::pdo()->prepare(
            'SELECT 1 FROM `files` WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL LIMIT 1'
        );
        $owned->execute([$id, $uid]);
        if (!$owned->fetchColumn()) {
            return false;
        }
        $stmt = Database::pdo()->prepare(
            'UPDATE `files` SET `starred` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL'
        );
        $stmt->execute([$starred ? 1 : 0, $id, $uid]);
        return true;
    }

    /** 公开空间清单：排除已勾选「取消在公告空间展示」的文件。 */
    public function listPublicByOwnerAndDir(string $uid, string $dir): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`timei`,`sizes`,`asets`,`numd`,`tags` FROM `files`'
            . ' WHERE `froms` = ? AND `isdic` = ? AND `deleted_at` IS NULL AND `hide_in_space` = 0 ORDER BY `timei` DESC'
        );
        $stmt->execute([$uid, $dir]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function updateTags(string $uid, string $id, string $tags): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `files` SET `tags` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL');
        $stmt->execute([$tags, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function move(string $uid, string $id, string $dir): bool
    {
        $stmt = Database::pdo()->prepare('UPDATE `files` SET `isdic` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL');
        $stmt->execute([$dir, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    /** WebDAV PUT 覆盖更新文件内容与元数据。 */
    public function updateContent(string $uid, string $id, string $name, string $dir, string $asets, float $sizesMb, string $time): bool
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE `files` SET `names` = ?, `isdic` = ?, `asets` = ?, `sizes` = ?, `timei` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL'
        );
        $stmt->execute([$name, $dir, $asets, $sizesMb, $time, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function renameAndMove(string $uid, string $id, string $name, string $dir): bool
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE `files` SET `names` = ?, `isdic` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NULL'
        );
        $stmt->execute([$name, $dir, $id, $uid]);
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

    public function softDelete(PDO $pdo, string $uid, array $ids, string $now): int
    {
        if (!$ids) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "UPDATE `files` SET `deleted_at` = ? WHERE `froms` = ? AND `deleted_at` IS NULL AND `id` IN ($ph)"
        );
        $stmt->execute(array_merge([$now, $uid], array_values($ids)));
        return $stmt->rowCount();
    }

    public function restore(PDO $pdo, string $uid, string $id, string $dir): bool
    {
        $stmt = $pdo->prepare(
            'UPDATE `files` SET `deleted_at` = NULL, `isdic` = ? WHERE `id` = ? AND `froms` = ? AND `deleted_at` IS NOT NULL'
        );
        $stmt->execute([$dir, $id, $uid]);
        return $stmt->rowCount() > 0;
    }

    public function purge(PDO $pdo, string $uid, array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM `files` WHERE `froms` = ? AND `id` IN ($ph)");
        $stmt->execute(array_merge([$uid], array_values($ids)));
        return $stmt->rowCount();
    }

    /** @return array<int,array<string,mixed>> */
    public function listDeleted(string $uid): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT `id`,`names`,`pwd`,`froms`,`timei`,`asets`,`numd`,`isdic`,`sizes`,`tags`,`deleted_at`'
            . ' FROM `files` WHERE `froms` = ? AND `deleted_at` IS NOT NULL ORDER BY `deleted_at` DESC'
        );
        $stmt->execute([$uid]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function findOwnedByIdsForUpdate(PDO $pdo, string $uid, array $ids, bool $includeDeleted = false): array
    {
        if (!$ids) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT * FROM `files` WHERE `froms` = ? AND `id` IN ($ph)" . ($includeDeleted ? '' : ' AND `deleted_at` IS NULL') . ' FOR UPDATE';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$uid], array_values($ids)));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array<int,string> $dirIds */
    public function listByDirsForUpdate(PDO $pdo, string $uid, array $dirIds, bool $includeDeleted = false): array
    {
        if (empty($dirIds)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($dirIds), '?'));
        $sql = "SELECT * FROM `files` WHERE `froms` = ? AND `isdic` IN ($ph)" . ($includeDeleted ? '' : ' AND `deleted_at` IS NULL') . ' FOR UPDATE';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$uid], $dirIds));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** 回收站过期记录（跨用户，按 deleted_at 截止）。 @return array<int,array<string,mixed>> */
    public function listExpiredDeleted(string $cutoff, int $limit = 200): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `files` WHERE `deleted_at` IS NOT NULL AND `deleted_at` < ? ORDER BY `deleted_at` ASC LIMIT ?'
        );
        $stmt->bindValue(1, $cutoff);
        $stmt->bindValue(2, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * 服务端搜索（F-05/F-10）：按文件名、类型、标签、时间、大小过滤 + 分页。
     *
     * @param array<string,mixed> $filters
     * @return array<int,array<string,mixed>>
     */
    public function searchOwned(string $uid, array $filters, int $limit = 20, int $offset = 0): array
    {
        [$where, $params] = $this->buildSearchWhere($uid, $filters);
        $sql = 'SELECT `id`,`names`,`timei`,`sizes`,`asets`,`numd`,`isdic`,`tags`,`remark`,`starred` FROM `files`'
            . $where . ' ORDER BY `timei` DESC, `id` DESC LIMIT ? OFFSET ?';
        $stmt = Database::pdo()->prepare($sql);
        $i = 1;
        foreach ($params as $value) {
            $stmt->bindValue($i++, $value);
        }
        $stmt->bindValue($i++, max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue($i, max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array<string,mixed> $filters */
    public function countSearchOwned(string $uid, array $filters): int
    {
        [$where, $params] = $this->buildSearchWhere($uid, $filters);
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM `files`' . $where);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{0:string,1:array<int,mixed>}
     */
    private function buildSearchWhere(string $uid, array $filters): array
    {
        $where = ['`froms` = ?', '`deleted_at` IS NULL'];
        $params = [$uid];

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '`names` LIKE ?';
            $params[] = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
        }

        $typeGroups = [
            'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'ico'],
            'video' => ['mp4', 'mov', 'webm', 'avi', 'mkv', 'm4v'],
            'audio' => ['mp3', 'wav', 'flac', 'm4a', 'ogg', 'aac'],
            'doc' => ['pdf', 'doc', 'docx', 'txt', 'md', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'rtf'],
            'archive' => ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2'],
        ];
        $type = strtolower(trim((string)($filters['type'] ?? '')));
        if ($type !== '' && $type !== 'all') {
            $allKnown = array_merge(...array_values($typeGroups));
            if (isset($typeGroups[$type])) {
                $list = $typeGroups[$type];
                $ph = implode(',', array_fill(0, count($list), '?'));
                $where[] = "LOWER(SUBSTRING_INDEX(`names`, '.', -1)) IN ($ph)";
                $params = array_merge($params, $list);
            } elseif ($type === 'other') {
                $ph = implode(',', array_fill(0, count($allKnown), '?'));
                $where[] = "LOWER(SUBSTRING_INDEX(`names`, '.', -1)) NOT IN ($ph)";
                $params = array_merge($params, $allKnown);
            } elseif (preg_match('/^[a-z0-9]{1,10}$/', $type)) {
                $where[] = "LOWER(SUBSTRING_INDEX(`names`, '.', -1)) = ?";
                $params[] = $type;
            }
        }

        $tag = trim((string)($filters['tag'] ?? ''));
        if ($tag !== '') {
            $where[] = 'FIND_IN_SET(?, `tags`) > 0';
            $params[] = $tag;
        }

        $dateFrom = trim((string)($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = '`timei` >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        $dateTo = trim((string)($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = '`timei` <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $sizeMin = $filters['size_min'] ?? null;
        if ($sizeMin !== null && $sizeMin !== '' && is_numeric($sizeMin)) {
            $where[] = '`sizes` >= ?';
            $params[] = (float)$sizeMin;
        }
        $sizeMax = $filters['size_max'] ?? null;
        if ($sizeMax !== null && $sizeMax !== '' && is_numeric($sizeMax)) {
            $where[] = '`sizes` <= ?';
            $params[] = (float)$sizeMax;
        }

        return [' WHERE ' . implode(' AND ', $where), $params];
    }

    public function count(): int
    {
        return (int)Database::pdo()->query('SELECT COUNT(*) FROM `files` WHERE `deleted_at` IS NULL')->fetchColumn();
    }

    public function countByOwner(string $uid): int
    {
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM `files` WHERE `froms` = ? AND `deleted_at` IS NULL');
        $stmt->execute([$uid]);
        return (int)$stmt->fetchColumn();
    }
}
