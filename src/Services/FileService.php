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
 * 文件与目录领域服务（P2 A-06）
 * 所有权校验、配额回收、存储删除统一在此完成；控制器不写 SQL。
 */
final class FileService
{
    public static function listForApi(string $uid): array
    {
        $rows = (new FileRepository())->listByOwner($uid);
        $out = [];
        foreach ($rows as $row) {
            $row['sizes'] = (float)$row['sizes'] * 1024;
            $row['id'] = Crypto::encodeId((string)$row['id']);
            $out[] = $row;
        }
        return $out;
    }

    public static function listDirectory(string $uid, string $pathId): array
    {
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();
        $folders = $dirRepo->listChildren($uid, $pathId);
        $files = $fileRepo->listByOwnerAndDir($uid, $pathId);
        return ['folders' => $folders, 'files' => $files];
    }

    public static function updateFileMeta(string $uid, string $encFileId, string $newName, string $newPwd, ?string $tags = null, ?int $hideInSpace = null, ?string $remark = null, ?int $starred = null): array
    {
        $fileId = Crypto::decodeId($encFileId);
        $newName = trim($newName);
        if ($fileId === '' || !Validator::fileName($newName)) {
            return ['success' => false, 'message' => 'error: invalid file name'];
        }
        $newPwd = trim($newPwd);
        if ($newPwd === '' || $newPwd === 'null') {
            $newPwd = 'null';
        }
        if (mb_strlen($newPwd) > 64) {
            return ['success' => false, 'message' => 'error: invalid extraction code'];
        }
        $normalizedTags = null;
        if ($tags !== null) {
            $tagResult = self::normalizeTags($tags);
            if (!$tagResult['ok']) {
                return ['success' => false, 'message' => 'error: ' . $tagResult['message']];
            }
            $normalizedTags = $tagResult['tags'];
        }
        $normalizedRemark = null;
        if ($remark !== null) {
            $normalizedRemark = self::normalizeRemark($remark);
            if ($normalizedRemark === null) {
                return ['success' => false, 'message' => 'error: invalid remark'];
            }
        }
        $ok = (new FileRepository())->updateMeta($uid, $fileId, $newName, $newPwd, $normalizedTags, $hideInSpace, $normalizedRemark, $starred);
        if ($ok) {
            AuditService::record(
                'file_update',
                'file',
                $fileId,
                $uid,
                'name=' . $newName
                    . ($normalizedTags !== null ? ' tags=' . $normalizedTags : '')
                    . ($hideInSpace !== null ? ' hide_in_space=' . $hideInSpace : '')
                    . ($starred !== null ? ' starred=' . ($starred ? 1 : 0) : '')
                    . ($normalizedRemark !== null ? ' remark=' . mb_substr($normalizedRemark, 0, 40, 'UTF-8') : '')
            );
        }
        return ['success' => $ok, 'message' => $ok ? 'success' : 'error: failed to update'];
    }

    /** 文件备注：单行文本，最多 200 字，去除换行；非法控制字符返回 null。 */
    public static function normalizeRemark(string $remark): ?string
    {
        $remark = trim(preg_replace('/[\r\n\t]+/u', ' ', $remark) ?? '');
        if (mb_strlen($remark) > 200 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $remark)) {
            return null;
        }
        return $remark;
    }

    public static function updateFileStarred(string $uid, string $encFileId, int $starred): array
    {
        $fileId = Crypto::decodeId($encFileId);
        if ($fileId === '') {
            return ['success' => false, 'message' => 'error: file not found'];
        }
        $ok = (new FileRepository())->updateStarred($uid, $fileId, $starred ? 1 : 0);
        if ($ok) {
            AuditService::record('file_star_update', 'file', $fileId, $uid, 'starred=' . ($starred ? 1 : 0));
        }
        return ['success' => $ok, 'message' => $ok ? 'success' : 'error: failed to update'];
    }

    /**
     * 规范化文件标签：逗号/空白分隔，最多 10 个，1-20 字符，去重。
     * @return array{ok:bool,tags:string,message:string}
     */
    public static function normalizeTags(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return ['ok' => true, 'tags' => '', 'message' => ''];
        }
        $parts = preg_split('/[,，;；\s]+/u', $raw) ?: [];
        $tags = [];
        $seen = [];
        foreach ($parts as $part) {
            $part = ltrim(trim((string)$part), '#');
            if ($part === '') {
                continue;
            }
            if (mb_strlen($part) > 20 || !preg_match('/^[\p{L}\p{N}_\-\.]{1,20}$/u', $part)) {
                return ['ok' => false, 'tags' => '', 'message' => '标签需为 1-20 位文字、数字、下划线或连字符'];
            }
            $key = mb_strtolower($part);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tags[] = $part;
            if (count($tags) > 10) {
                return ['ok' => false, 'tags' => '', 'message' => '最多添加 10 个标签'];
            }
        }
        return ['ok' => true, 'tags' => implode(',', $tags), 'message' => ''];
    }

    public static function updateFileTags(string $uid, string $encFileId, string $tags): array
    {
        $fileId = Crypto::decodeId($encFileId);
        if ($fileId === '') {
            return ['success' => false, 'message' => 'error: file not found'];
        }
        $normalized = self::normalizeTags($tags);
        if (!$normalized['ok']) {
            return ['success' => false, 'message' => 'error: ' . $normalized['message']];
        }
        $ok = (new FileRepository())->updateTags($uid, $fileId, $normalized['tags']);
        if ($ok) {
            AuditService::record('file_tags_update', 'file', $fileId, $uid, 'tags=' . $normalized['tags']);
        }
        return ['success' => $ok, 'message' => $ok ? 'success' : 'error: failed to update'];
    }

    public static function normalizeIcon(string $icon): ?string
    {
        $icon = trim($icon);
        $allowed = ['', '◆', '▣', '✦', '◈', '▤', '◧', '✚', '◉', '▦', '❖'];
        if (!in_array($icon, $allowed, true)) {
            return null;
        }
        return $icon;
    }

    public static function updateFileLocate(string $uid, string $opinion, string $id1, string $id2, string $id3): array
    {
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $pdo = Database::pdo();

        $targetFileId = '';
        if ($opinion === 'fi') {
            $targetFileId = Crypto::decodeId($id1);
        }
        $targetDirId = $opinion === 'fo' ? $id1 : '';
        $targetParent = $opinion === 'fl' ? self::resolveParentDir($uid, $id2) : $id2;

        if ($targetParent === null) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        if ($opinion === 'fi' && !$dirRepo->isOwnedOrRoot($uid, $targetParent)) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        if ($opinion === 'fo' && !$dirRepo->isOwnedOrRoot($uid, $targetParent)) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        try {
            return Database::transaction(function () use ($pdo, $uid, $opinion, $id1, $id2, $id3, $fileRepo, $dirRepo, $targetFileId, $targetDirId, $targetParent) {
                if ($opinion === 'fi' || ($opinion === 'fl' && $id3 === 'fi')) {
                    $row = $fileRepo->findOwnedForUpdate($pdo, $uid, $targetFileId);
                    if ($row === null) {
                        return ['success' => false, 'message' => 'error: failed to update'];
                    }
                    $fileRepo->move($uid, $targetFileId, $targetParent);
                    AuditService::record('file_move', 'file', $targetFileId, $uid, 'dir=' . $targetParent);
                    return ['success' => true];
                }
                if ($opinion === 'fo' || ($opinion === 'fl' && $id3 === 'fo')) {
                    $dirId = $opinion === 'fo' ? $targetDirId : $id1;
                    $dir = $dirRepo->findOwnedForUpdate($pdo, $uid, $dirId);
                    if ($dir === null) {
                        return ['success' => false, 'message' => 'error: failed to update'];
                    }
                    if ($targetParent === $dirId || $dirRepo->isDescendantOf($pdo, $uid, $targetParent, $dirId)) {
                        return ['success' => false, 'message' => 'error: cannot move into itself'];
                    }
                    $dirRepo->move($uid, $dirId, $targetParent);
                    AuditService::record('dir_move', 'dic', $dirId, $uid, 'parent=' . $targetParent);
                    return ['success' => true];
                }
                return ['success' => false, 'message' => 'error: failed to update'];
            });
        } catch (\Throwable $e) {
            Logger::error('move failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: failed to update'];
        }
    }

    private static function resolveParentDir(string $uid, string $dirId): ?string
    {
        if ($dirId === '/' || $dirId === '') {
            return '/';
        }
        $dir = (new DirectoryRepository())->findOwned($uid, $dirId);
        if ($dir === null) {
            return null;
        }
        return (string)($dir['dicfrom'] ?? '/');
    }

    public static function createDirectory(string $uid, string $newName, string $fatherId, string $icon = ''): array
    {
        $name = trim($newName);
        if (!Validator::fileName($name)) {
            return ['success' => false, 'message' => 'error: invalid directory name'];
        }
        $safeIcon = self::normalizeIcon($icon);
        if ($safeIcon === null) {
            return ['success' => false, 'message' => 'error: invalid directory icon'];
        }
        $dirRepo = new DirectoryRepository();
        if (!$dirRepo->isOwnedOrRoot($uid, $fatherId)) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        $id = self::generateDirectoryId($dirRepo);
        $dirRepo->insert([
            'id' => $id,
            'names' => $name,
            'timei' => date('Y-m-d H:i:s'),
            'froms' => $uid,
            'dicfrom' => $fatherId,
            'icon' => $safeIcon,
        ]);
        AuditService::record('dir_create', 'dic', $id, $uid, 'name=' . $name . ($safeIcon !== '' ? ' icon=' . $safeIcon : ''));
        return ['success' => true, 'message' => $id];
    }

    public static function generateDirectoryId(DirectoryRepository $repo, int $length = 9): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        do {
            $id = $letters[random_int(0, strlen($letters) - 1)];
            for ($i = 1; $i < $length; $i++) {
                $id .= $chars[random_int(0, strlen($chars) - 1)];
            }
        } while ($repo->idExists($id));
        return $id;
    }

    public static function renameDirectory(string $uid, string $dirId, string $newName, ?string $icon = null): array
    {
        $name = trim($newName);
        if (!Validator::fileName($name)) {
            return ['success' => false, 'message' => 'error: invalid directory name'];
        }
        $safeIcon = null;
        if ($icon !== null) {
            $safeIcon = self::normalizeIcon($icon);
            if ($safeIcon === null) {
                return ['success' => false, 'message' => 'error: invalid directory icon'];
            }
        }
        $repo = new DirectoryRepository();
        $owned = $repo->findOwned($uid, $dirId);
        if ($owned === null) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        $repo->rename($uid, $dirId, $name);
        if ($safeIcon !== null) {
            $repo->updateIcon($uid, $dirId, $safeIcon);
        }
        AuditService::record('dir_rename', 'dic', $dirId, $uid, 'name=' . $name . ($safeIcon !== null ? ' icon=' . $safeIcon : ''));
        return ['success' => true];
    }

    public static function updateDirectoryIcon(string $uid, string $dirId, string $icon): array
    {
        $safeIcon = self::normalizeIcon($icon);
        if ($safeIcon === null) {
            return ['success' => false, 'message' => 'error: invalid directory icon'];
        }
        $repo = new DirectoryRepository();
        if (!$repo->updateIcon($uid, $dirId, $safeIcon)) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        AuditService::record('dir_icon_update', 'dic', $dirId, $uid, 'icon=' . $safeIcon);
        return ['success' => true];
    }

    /**
     * 删除文件（P3 F-07：软删除进入回收站，30 天内可恢复；彻底删除走 RecycleBinService::purge）。
     */
    public static function deleteFile(string $uid, string $encFileId): array
    {
        $fileId = Crypto::decodeId($encFileId);
        if ($fileId === '') {
            return ['success' => false, 'message' => 'error: file not found'];
        }
        $fileRepo = new FileRepository();
        try {
            $deleted = Database::transaction(function () use ($uid, $fileId, $fileRepo) {
                $pdo = Database::pdo();
                $row = $fileRepo->findOwnedForUpdate($pdo, $uid, $fileId);
                if ($row === null) {
                    return null;
                }
                $fileRepo->softDelete($pdo, $uid, [$fileId], date('Y-m-d H:i:s'));
                return $row;
            });
            if ($deleted === null) {
                return ['success' => false, 'message' => 'error: file not found'];
            }
            AuditService::record('file_delete', 'file', $fileId, $uid, 'soft_delete name=' . ($deleted['names'] ?? ''));
            return ['success' => true];
        } catch (\Throwable $e) {
            Logger::error('delete file failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: database error'];
        }
    }

    /**
     * 管理员删除任意用户文件（后台操作，仍按文件归属扣回配额）。
     */
    public static function adminDeleteFile(string $ownerUid, string $fileId): array
    {
        if ($fileId === '' || $ownerUid === '') {
            return ['success' => false, 'message' => 'invalid param'];
        }
        $fileRepo = new FileRepository();
        $userRepo = new UserRepository();
        try {
            $deleted = Database::transaction(function () use ($ownerUid, $fileId, $fileRepo, $userRepo) {
                $pdo = Database::pdo();
                $row = $fileRepo->findOwnedForUpdate($pdo, $ownerUid, $fileId);
                if ($row === null) {
                    return null;
                }
                $bytes = StorageManager::sizeOfRecord((string)$row['asets']);
                if ($bytes === null) {
                    $bytes = (int)round((float)($row['sizes'] ?? 0) * 1024 * 1024);
                }
                $fileRepo->delete($fileId);
                if ($ownerUid !== 'visitor') {
                    $userRepo->addCapacityUsed($ownerUid, -($bytes / (1024 * 1024 * 1024)));
                }
                return $row;
            });
            if ($deleted === null) {
                return ['success' => false, 'message' => 'file not found'];
            }
            StorageManager::deleteRecord((string)$deleted['asets']);
            return ['success' => true];
        } catch (\Throwable $e) {
            Logger::error('admin delete file failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'database error'];
        }
    }

    public static function deleteDirectory(string $uid, string $dirId, string $fatherId = ''): array
    {
        if ($dirId === '' || !Validator::uid($uid)) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();
        try {
            $result = Database::transaction(function () use ($uid, $dirId, $dirRepo, $fileRepo) {
                $pdo = Database::pdo();
                $root = $dirRepo->findOwnedForUpdate($pdo, $uid, $dirId);
                if ($root === null) {
                    return null;
                }
                $now = date('Y-m-d H:i:s');
                $allDirIds = $dirRepo->collectDescendantIds($pdo, $uid, $dirId);
                $files = $fileRepo->listByDirsForUpdate($pdo, $uid, $allDirIds);
                $fileIds = array_map(static fn (array $r): string => (string)$r['id'], $files);
                if ($fileIds) {
                    $fileRepo->softDelete($pdo, $uid, $fileIds, $now);
                }
                $dirRepo->softDelete($pdo, $uid, $allDirIds, $now);
                return ['dirs' => count($allDirIds), 'files' => count($fileIds)];
            });
            if ($result === null) {
                return ['success' => false, 'message' => 'error: directory not found'];
            }
            AuditService::record('dir_delete', 'dic', $dirId, $uid, 'soft_delete dirs=' . $result['dirs'] . ' files=' . $result['files']);
            return ['success' => true, 'message' => 'file deleted'];
        } catch (\Throwable $e) {
            Logger::error('delete dir failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: database error'];
        }
    }

    /**
     * 批量移动文件与目录（P3 F-09）：目标目录必须归属当前用户；事务内执行并跳过不存在的条目。
     * @param array<int,string> $encFileIds
     * @param array<int,string> $dirIds
     * @return array{success:bool,message:string,moved_files:int,moved_dirs:int}
     */
    public static function batchMove(string $uid, array $encFileIds, array $dirIds, string $targetDir): array
    {
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();
        if (!$dirRepo->isOwnedOrRoot($uid, $targetDir)) {
            return ['success' => false, 'message' => 'error: target directory not found', 'moved_files' => 0, 'moved_dirs' => 0];
        }
        $fileIds = [];
        foreach ($encFileIds as $enc) {
            $raw = Crypto::decodeId((string)$enc);
            if ($raw !== '' && Validator::uid($raw)) {
                $fileIds[] = $raw;
            }
        }
        $fileIds = array_values(array_unique($fileIds));
        $dirIds = array_values(array_unique(array_filter(array_map('strval', $dirIds), static fn (string $id): bool => $id !== '' && $id !== '/')));
        if (!$fileIds && !$dirIds) {
            return ['success' => false, 'message' => 'error: no items selected', 'moved_files' => 0, 'moved_dirs' => 0];
        }
        try {
            $result = Database::transaction(function () use ($uid, $fileIds, $dirIds, $targetDir, $fileRepo, $dirRepo) {
                $pdo = Database::pdo();
                $movedFiles = 0;
                $movedDirs = 0;
                if ($fileIds) {
                    $rows = $fileRepo->findOwnedByIdsForUpdate($pdo, $uid, $fileIds);
                    foreach ($rows as $row) {
                        if ($fileRepo->move($uid, (string)$row['id'], $targetDir)) {
                            $movedFiles++;
                        }
                    }
                }
                foreach ($dirIds as $dirId) {
                    if ($dirId === $targetDir) {
                        continue;
                    }
                    $dir = $dirRepo->findOwnedForUpdate($pdo, $uid, $dirId);
                    if ($dir === null) {
                        continue;
                    }
                    if ($targetDir !== '/' && $dirRepo->isDescendantOf($pdo, $uid, $targetDir, $dirId)) {
                        continue;
                    }
                    if ($dirRepo->move($uid, $dirId, $targetDir)) {
                        $movedDirs++;
                    }
                }
                return ['moved_files' => $movedFiles, 'moved_dirs' => $movedDirs];
            });
            if ($result['moved_files'] === 0 && $result['moved_dirs'] === 0) {
                return ['success' => false, 'message' => 'error: no valid items moved', 'moved_files' => 0, 'moved_dirs' => 0];
            }
            AuditService::record('batch_move', 'batch', $targetDir, $uid, json_encode($result));
            return ['success' => true, 'message' => '已移动 ' . $result['moved_files'] . ' 个文件、' . $result['moved_dirs'] . ' 个目录', 'moved_files' => $result['moved_files'], 'moved_dirs' => $result['moved_dirs']];
        } catch (\Throwable $e) {
            Logger::error('batch move failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: database error', 'moved_files' => 0, 'moved_dirs' => 0];
        }
    }

    /**
     * 批量软删除（P3 F-09）：进入回收站，30 天内可恢复。
     * @param array<int,string> $encFileIds
     * @param array<int,string> $dirIds
     * @return array{success:bool,message:string,deleted_files:int,deleted_dirs:int}
     */
    public static function batchDelete(string $uid, array $encFileIds, array $dirIds): array
    {
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();
        $fileIds = [];
        foreach ($encFileIds as $enc) {
            $raw = Crypto::decodeId((string)$enc);
            if ($raw !== '' && Validator::uid($raw)) {
                $fileIds[] = $raw;
            }
        }
        $fileIds = array_values(array_unique($fileIds));
        $dirIds = array_values(array_unique(array_filter(array_map('strval', $dirIds), static fn (string $id): bool => $id !== '' && $id !== '/')));
        if (!$fileIds && !$dirIds) {
            return ['success' => false, 'message' => 'error: no items selected', 'deleted_files' => 0, 'deleted_dirs' => 0];
        }
        try {
            $result = Database::transaction(function () use ($uid, $fileIds, $dirIds, $fileRepo, $dirRepo) {
                $pdo = Database::pdo();
                $now = date('Y-m-d H:i:s');
                $deletedFiles = 0;
                $deletedDirs = 0;
                if ($fileIds) {
                    $rows = $fileRepo->findOwnedByIdsForUpdate($pdo, $uid, $fileIds);
                    if ($rows) {
                        $ids = array_map(static fn (array $r): string => (string)$r['id'], $rows);
                        $deletedFiles += $fileRepo->softDelete($pdo, $uid, $ids, $now);
                    }
                }
                foreach ($dirIds as $dirId) {
                    $dir = $dirRepo->findOwnedForUpdate($pdo, $uid, $dirId);
                    if ($dir === null) {
                        continue;
                    }
                    $allDirIds = $dirRepo->collectDescendantIds($pdo, $uid, $dirId);
                    $files = $fileRepo->listByDirsForUpdate($pdo, $uid, $allDirIds);
                    if ($files) {
                        $ids = array_map(static fn (array $r): string => (string)$r['id'], $files);
                        $deletedFiles += $fileRepo->softDelete($pdo, $uid, $ids, $now);
                    }
                    $deletedDirs += $dirRepo->softDelete($pdo, $uid, $allDirIds, $now);
                }
                return ['deleted_files' => $deletedFiles, 'deleted_dirs' => $deletedDirs];
            });
            if ($result['deleted_files'] === 0 && $result['deleted_dirs'] === 0) {
                return ['success' => false, 'message' => 'error: no valid items deleted', 'deleted_files' => 0, 'deleted_dirs' => 0];
            }
            AuditService::record('batch_delete', 'batch', $uid, $uid, json_encode($result));
            return ['success' => true, 'message' => '已移入回收站：' . $result['deleted_files'] . ' 个文件、' . $result['deleted_dirs'] . ' 个目录', 'deleted_files' => $result['deleted_files'], 'deleted_dirs' => $result['deleted_dirs']];
        } catch (\Throwable $e) {
            Logger::error('batch delete failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: database error', 'deleted_files' => 0, 'deleted_dirs' => 0];
        }
    }

    /**
     * 批量下载/打包：解析选中文件与目录下的全部后代文件（去重，默认最多 200 个文件）。
     * @param array<int,string> $encFileIds
     * @param array<int,string> $dirIds
     * @return array{files:array<int,array<string,mixed>>,missing:int}
     */
    public static function collectFilesForExport(string $uid, array $encFileIds, array $dirIds, int $maxFiles = 200): array
    {
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $filesById = [];
        $missing = 0;
        foreach (array_unique($encFileIds) as $enc) {
            $raw = Crypto::decodeId((string)$enc);
            if ($raw === '') {
                $missing++;
                continue;
            }
            $row = $fileRepo->findOwned($uid, $raw);
            if ($row === null) {
                $missing++;
                continue;
            }
            $filesById[(string)$row['id']] = $row;
        }
        foreach (array_unique($dirIds) as $dirId) {
            $dirId = (string)$dirId;
            if ($dirId === '' || $dirId === '/') {
                continue;
            }
            if ($dirRepo->findOwned($uid, $dirId) === null) {
                $missing++;
                continue;
            }
            $allDirIds = $dirRepo->collectDescendantIds(Database::pdo(), $uid, $dirId);
            $rows = $fileRepo->listByDirsForUpdate(Database::pdo(), $uid, $allDirIds);
            foreach ($rows as $row) {
                $filesById[(string)$row['id']] = $row;
            }
        }
        $files = array_values($filesById);
        if (count($files) > $maxFiles) {
            $files = array_slice($files, 0, $maxFiles);
        }
        return ['files' => $files, 'missing' => $missing];
    }

    /**
     * 分享链接下载预处理（F-03）：校验链接权限、文件归属与范围、流量并返回流式信息。
     * @param array<string,mixed> $linkRow
     * @param array<string,mixed> $fileRow
     * @return array{ok:bool,error:string,status:int,target?:array<string,mixed>,size?:int,speed?:int,name?:string,file?:array<string,mixed>}
     */
    public static function prepareLinkDownload(array $linkRow, array $fileRow, ?string $viewerUid): array
    {
        if (!ShareService::linkAllowsFile($linkRow, $fileRow)) {
            return ['ok' => false, 'error' => '分享范围不允许访问该文件', 'status' => 403];
        }
        if (strtolower((string)($linkRow['permission'] ?? 'view')) !== 'download') {
            return ['ok' => false, 'error' => '该分享仅允许在线查看，未开放下载', 'status' => 403];
        }
        $target = StorageManager::forRecord((string)$fileRow['asets']);
        try {
            $size = $target['storage']->size($target['key']);
        } catch (\Throwable $e) {
            Logger::warning('link download size failed: ' . $e->getMessage());
            $size = null;
        }
        if ($size === null) {
            return ['ok' => false, 'error' => 'File not found.', 'status' => 404];
        }
        [$allowed, $speedFlag] = QuotaService::spendDownload($viewerUid, (int)$size);
        if (!$allowed) {
            return ['ok' => false, 'error' => 'Download speed limit exceeded', 'status' => 429];
        }
        if ($speedFlag === -2) {
            $speed = 25600;
        } elseif ($speedFlag === 0) {
            $speed = (int)$size;
        } else {
            $speed = QuotaService::downloadSpeed((int)$size, false);
        }
        AuditService::record('file_download', 'file', (string)$fileRow['id'], $viewerUid, 'via=share_link:' . (string)$linkRow['id'] . ' size=' . (int)$size);
        return [
            'ok' => true,
            'error' => '',
            'status' => 200,
            'file' => $fileRow,
            'target' => $target,
            'size' => (int)$size,
            'speed' => max(1024, (int)$speed),
            'speed_flag' => (int)$speedFlag,
            'name' => (string)$fileRow['names'],
        ];
    }

    /**
     * 下载预处理：探活文件、校验提取码、访客次数、流量计费。
     * @return array<string,mixed>
     */
    public static function prepareDownload(string $rawQueryString, ?string $viewerUid): array
    {
        $fileRepo = new FileRepository();
        $userRepo = new UserRepository();
        if ($rawQueryString === '') {
            return ['ok' => false, 'error' => 'File not found.', 'status' => 0];
        }
        $pwdGet = null;
        $identifierRaw = $rawQueryString;
        if (str_contains($rawQueryString, '&pwd=')) {
            [$identifierRaw, $pwdGet] = explode('&pwd=', $rawQueryString, 2);
        }
        $fileId = Crypto::decodeId(rawurldecode($identifierRaw));
        if ($fileId === '') {
            return ['ok' => false, 'error' => 'File not found.', 'status' => 0];
        }
        $row = $fileRepo->findById($fileId);
        if ($row === null) {
            return ['ok' => false, 'error' => 'File not found.', 'status' => 0];
        }
        $storedPwd = (string)($row['pwd'] ?? 'null');
        if ($storedPwd !== '' && $storedPwd !== 'null' && !hash_equals($storedPwd, (string)$pwdGet)) {
            return ['ok' => false, 'error' => 'PASSWORD ERROR', 'status' => 0];
        }
        $target = StorageManager::forRecord((string)$row['asets']);
        $size = $target['storage']->size($target['key']);
        if ($size === null) {
            return ['ok' => false, 'error' => 'File not found.', 'status' => 0];
        }
        if (($row['froms'] ?? '') === 'visitor') {
            $numd = (int)($row['numd'] ?? 0);
            if ($numd === 0) {
                $fileRepo->delete($fileId);
                StorageManager::deleteRecord((string)$row['asets']);
                return ['ok' => false, 'error' => 'The number of downloads has been reached', 'status' => 0];
            }
            $fileRepo->decrementNumd($fileId);
        }
        [$allowed, $speedFlag] = QuotaService::spendDownload($viewerUid, (int)$size);
        if (!$allowed) {
            return ['ok' => false, 'error' => 'Download speed limit exceeded', 'status' => 0];
        }
        if ($speedFlag === -2) {
            $speed = 25600;
        } elseif ($speedFlag === 0) {
            $speed = (int)$size;
        } else {
            $speed = QuotaService::downloadSpeed((int)$size, false);
        }
        AuditService::record('file_download', 'file', $fileId, $viewerUid, 'size=' . (int)$size);
        return [
            'ok' => true,
            'file' => $row,
            'target' => $target,
            'size' => (int)$size,
            'speed' => max(1024, (int)$speed),
            'speed_flag' => (int)$speedFlag,
            'name' => (string)$row['names'],
        ];
    }
}
