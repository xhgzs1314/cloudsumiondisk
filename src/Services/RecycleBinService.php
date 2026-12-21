<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\UserRepository;
use App\Storage\StorageManager;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Logger;
use App\Support\Validator;

/**
 * 回收站服务（P3 F-07）
 * - 列表：30 天保留期、剩余天数
 * - 恢复 / 彻底删除（彻底删除才释放存储与配额）
 * - 过期清理（由 CleanupTrashJob 队列任务执行）
 */
final class RecycleBinService
{
    public const RETENTION_DAYS = 30;

    /** @return array{files:array<int,array<string,mixed>>,dirs:array<int,array<string,mixed>>} */
    public static function list(string $uid): array
    {
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $decorate = static function (array $rows): array {
            $now = time();
            foreach ($rows as &$row) {
                $deletedTs = strtotime((string)$row['deleted_at']) ?: $now;
                $expireTs = $deletedTs + self::RETENTION_DAYS * 86400;
                $row['days_left'] = max(0, (int)ceil(($expireTs - $now) / 86400));
                $row['expires_at'] = date('Y-m-d H:i:s', $expireTs);
                $row['enc_id'] = isset($row['id']) && $row['id'] !== '' ? Crypto::encodeId((string)$row['id']) : '';
            }
            unset($row);
            return $rows;
        };
        return [
            'files' => $decorate($fileRepo->listDeleted($uid)),
            'dirs' => $decorate($dirRepo->listDeleted($uid)),
        ];
    }

    /**
     * @param array<int,string> $encFileIds
     * @param array<int,string> $dirIds
     * @return array{success:bool,message:string,restored_files:int,restored_dirs:int}
     */
    public static function restore(string $uid, array $encFileIds, array $dirIds): array
    {
        $fileIds = self::decodeFileIds($encFileIds);
        $dirIds = self::filterIds($dirIds);
        if (!$fileIds && !$dirIds) {
            return ['success' => false, 'message' => 'error: no items selected', 'restored_files' => 0, 'restored_dirs' => 0];
        }
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        try {
            $result = Database::transaction(function () use ($uid, $fileIds, $dirIds, $fileRepo, $dirRepo) {
                $pdo = Database::pdo();
                $restoredFiles = 0;
                $restoredDirs = 0;
                $restoredFileIds = [];
                $restoredDirIds = [];

                $restoreFile = static function (string $fileId, ?string $expectedDeletedAt = null) use ($pdo, $uid, $fileRepo, $dirRepo, &$restoredFiles, &$restoredFileIds): void {
                    if (isset($restoredFileIds[$fileId])) {
                        return;
                    }
                    $row = $fileRepo->findOwnedIncludingDeletedForUpdate($pdo, $uid, $fileId);
                    if ($row === null || empty($row['deleted_at'])) {
                        return;
                    }
                    if ($expectedDeletedAt !== null && (string)$row['deleted_at'] !== $expectedDeletedAt) {
                        return;
                    }
                    $parent = (string)($row['isdic'] ?? '/');
                    if ($parent !== '/' && $dirRepo->findOwned($uid, $parent) === null) {
                        $parent = '/';
                    }
                    if ($fileRepo->restore($pdo, $uid, $fileId, $parent)) {
                        $restoredFiles++;
                        $restoredFileIds[$fileId] = true;
                    }
                };

                foreach ($dirIds as $dirId) {
                    $root = $dirRepo->findOwnedIncludingDeletedForUpdate($pdo, $uid, $dirId);
                    if ($root === null || empty($root['deleted_at'])) {
                        continue;
                    }
                    $batchDeletedAt = (string)$root['deleted_at'];
                    $parent = (string)($root['dicfrom'] ?? '/');
                    if ($parent !== '/' && $dirRepo->findOwned($uid, $parent) === null) {
                        $parent = '/';
                    }
                    if ($dirRepo->restore($pdo, $uid, $dirId, $parent)) {
                        $restoredDirs++;
                        $restoredDirIds[$dirId] = true;
                    }
                    $allDirIds = $dirRepo->collectDescendantIds($pdo, $uid, $dirId, true);
                    $rows = $dirRepo->findOwnedByIdsIncludingDeleted($pdo, $uid, array_values(array_diff($allDirIds, [$dirId])));
                    $byId = [];
                    foreach ($rows as $row) {
                        $byId[(string)$row['id']] = $row;
                    }
                    $batchDirs = [$dirId];
                    foreach ($allDirIds as $candidate) {
                        if ($candidate === $dirId || !isset($byId[$candidate])) {
                            continue;
                        }
                        $row = $byId[$candidate];
                        if ((string)$row['deleted_at'] !== $batchDeletedAt) {
                            continue;
                        }
                        $childParent = (string)($row['dicfrom'] ?? '/');
                        if ($childParent !== '/' && $dirRepo->findOwned($uid, $childParent) === null) {
                            $childParent = $dirId;
                        }
                        if ($dirRepo->restore($pdo, $uid, $candidate, $childParent)) {
                            $restoredDirs++;
                            $restoredDirIds[$candidate] = true;
                            $batchDirs[] = $candidate;
                        }
                    }
                    $filesInside = $fileRepo->listByDirsForUpdate($pdo, $uid, $batchDirs, true);
                    foreach ($filesInside as $fileRow) {
                        if ((string)($fileRow['deleted_at'] ?? '') === $batchDeletedAt) {
                            $restoreFile((string)$fileRow['id'], $batchDeletedAt);
                        }
                    }
                }

                foreach ($fileIds as $fileId) {
                    $restoreFile($fileId);
                }

                return ['restored_files' => $restoredFiles, 'restored_dirs' => $restoredDirs];
            });
            if ($result['restored_files'] === 0 && $result['restored_dirs'] === 0) {
                return ['success' => false, 'message' => 'error: no valid items restored', 'restored_files' => 0, 'restored_dirs' => 0];
            }
            AuditService::record('trash_restore', 'batch', $uid, $uid, json_encode($result));
            return [
                'success' => true,
                'message' => '已恢复 ' . $result['restored_files'] . ' 个文件、' . $result['restored_dirs'] . ' 个目录',
                'restored_files' => $result['restored_files'],
                'restored_dirs' => $result['restored_dirs'],
            ];
        } catch (\Throwable $e) {
            Logger::error('trash restore failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: restore failed', 'restored_files' => 0, 'restored_dirs' => 0];
        }
    }

    /**
     * 彻底删除（仅回收站中已软删除的条目）；释放存储与配额。
     * @param array<int,string> $encFileIds
     * @param array<int,string> $dirIds
     * @return array{success:bool,message:string,purged_files:int,purged_dirs:int}
     */
    public static function purge(string $uid, array $encFileIds, array $dirIds): array
    {
        $result = self::purgeRaw($uid, self::decodeFileIds($encFileIds), self::filterIds($dirIds), true);
        if ($result['purged_files'] === 0 && $result['purged_dirs'] === 0) {
            return ['success' => false, 'message' => 'error: no valid items purged', 'purged_files' => 0, 'purged_dirs' => 0];
        }
        AuditService::record('trash_purge', 'batch', $uid, $uid, json_encode([
            'files' => $result['purged_files'],
            'dirs' => $result['purged_dirs'],
            'bytes' => $result['freed_bytes'],
        ]));
        return [
            'success' => true,
            'message' => '已彻底删除 ' . $result['purged_files'] . ' 个文件、' . $result['purged_dirs'] . ' 个目录',
            'purged_files' => $result['purged_files'],
            'purged_dirs' => $result['purged_dirs'],
        ];
    }

    /**
     * 按原始 id 彻底删除（内部/过期任务）；返回释放字节数。
     * @param array<int,string> $fileIds
     * @param array<int,string> $dirIds
     * @return array{purged_files:int,purged_dirs:int,freed_bytes:int}
     */
    public static function purgeRaw(string $uid, array $fileIds, array $dirIds, bool $onlyDeleted = true): array
    {
        $fileIds = self::filterIds($fileIds);
        $dirIds = self::filterIds($dirIds);
        if (!$fileIds && !$dirIds) {
            return ['purged_files' => 0, 'purged_dirs' => 0, 'freed_bytes' => 0];
        }
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $storageRecords = [];
        try {
            $result = Database::transaction(function () use ($uid, $fileIds, $dirIds, $onlyDeleted, $fileRepo, $dirRepo, &$storageRecords) {
                $pdo = Database::pdo();
                $targetFiles = [];
                $targetDirs = [];

                if ($fileIds) {
                    foreach ($fileRepo->findOwnedByIdsForUpdate($pdo, $uid, $fileIds, true) as $row) {
                        if ($onlyDeleted && empty($row['deleted_at'])) {
                            continue;
                        }
                        $targetFiles[(string)$row['id']] = $row;
                    }
                }
                foreach ($dirIds as $dirId) {
                    $root = $dirRepo->findOwnedIncludingDeletedForUpdate($pdo, $uid, $dirId);
                    if ($root === null || ($onlyDeleted && empty($root['deleted_at']))) {
                        continue;
                    }
                    $allDirIds = $dirRepo->collectDescendantIds($pdo, $uid, $dirId, true);
                    foreach ($allDirIds as $id) {
                        $targetDirs[$id] = true;
                    }
                    $rows = $dirRepo->findOwnedByIdsIncludingDeleted($pdo, $uid, $allDirIds);
                    $activeDirs = [];
                    foreach ($rows as $row) {
                        if ($onlyDeleted && empty($row['deleted_at'])) {
                            unset($targetDirs[(string)$row['id']]);
                            continue;
                        }
                        $activeDirs[] = (string)$row['id'];
                    }
                    if ($activeDirs) {
                        foreach ($fileRepo->listByDirsForUpdate($pdo, $uid, $activeDirs, true) as $fileRow) {
                            if ($onlyDeleted && empty($fileRow['deleted_at'])) {
                                continue;
                            }
                            $targetFiles[(string)$fileRow['id']] = $fileRow;
                        }
                    }
                }

                if (!$targetFiles && !$targetDirs) {
                    return ['purged_files' => 0, 'purged_dirs' => 0, 'freed_bytes' => 0];
                }
                $refundBytes = 0;
                $fileIdsToDelete = array_keys($targetFiles);
                foreach ($targetFiles as $row) {
                    $bytes = StorageManager::sizeOfRecord((string)$row['asets']);
                    if ($bytes === null) {
                        $bytes = (int)round((float)($row['sizes'] ?? 0) * 1024 * 1024);
                    }
                    $refundBytes += $bytes;
                    if ((string)($row['asets'] ?? '') !== '') {
                        $storageRecords[] = (string)$row['asets'];
                    }
                }
                $deletedFiles = $fileIdsToDelete ? $fileRepo->purge($pdo, $uid, $fileIdsToDelete) : 0;
                $deletedDirs = $targetDirs ? $dirRepo->purge($pdo, $uid, array_keys($targetDirs)) : 0;
                if ($refundBytes > 0 && $uid !== 'visitor') {
                    (new UserRepository())->addCapacityUsed($uid, -($refundBytes / (1024 * 1024 * 1024)));
                }
                return [
                    'purged_files' => $deletedFiles,
                    'purged_dirs' => $deletedDirs,
                    'freed_bytes' => $refundBytes,
                ];
            });
        } catch (\Throwable $e) {
            Logger::error('trash purge failed: ' . $e->getMessage());
            return ['purged_files' => 0, 'purged_dirs' => 0, 'freed_bytes' => 0];
        }
        foreach ($storageRecords as $record) {
            StorageManager::deleteRecord($record);
        }
        return $result;
    }

    /**
     * 清理超过保留期的回收站内容（供队列 CleanupTrashJob 调用）。
     * @return array{purged_files:int,purged_dirs:int,freed_bytes:int}
     */
    public static function purgeExpired(int $days = self::RETENTION_DAYS, int $limit = 200): array
    {
        $days = max(1, $days);
        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $filesByOwner = [];
        foreach ($fileRepo->listExpiredDeleted($cutoff, $limit) as $row) {
            $owner = (string)$row['froms'];
            if ($owner === '' || $owner === 'visitor') {
                $owner = $owner === '' ? 'visitor' : $owner;
            }
            $filesByOwner[$owner][] = (string)$row['id'];
        }
        $dirsByOwner = [];
        foreach ($dirRepo->listExpiredDeleted($cutoff, $limit) as $row) {
            $dirsByOwner[(string)$row['froms']][] = (string)$row['id'];
        }
        $totals = ['purged_files' => 0, 'purged_dirs' => 0, 'freed_bytes' => 0];
        foreach (array_unique(array_merge(array_keys($filesByOwner), array_keys($dirsByOwner))) as $owner) {
            $res = self::purgeRaw((string)$owner, $filesByOwner[$owner] ?? [], $dirsByOwner[$owner] ?? [], true);
            $totals['purged_files'] += $res['purged_files'];
            $totals['purged_dirs'] += $res['purged_dirs'];
            $totals['freed_bytes'] += $res['freed_bytes'];
        }
        return $totals;
    }

    /** @param array<int,mixed> $encIds @return array<int,string> */
    private static function decodeFileIds(array $encIds): array
    {
        $out = [];
        foreach ($encIds as $enc) {
            $raw = Crypto::decodeId(trim((string)$enc));
            if ($raw !== '' && Validator::uid($raw)) {
                $out[] = $raw;
            }
        }
        return array_values(array_unique($out));
    }

    /** @param array<int,mixed> $ids @return array<int,string> */
    private static function filterIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = trim((string)$id);
            if ($id !== '' && Validator::uid($id)) {
                $out[] = $id;
            }
        }
        return array_values(array_unique($out));
    }
}
