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

    public static function updateFileMeta(string $uid, string $encFileId, string $newName, string $newPwd): array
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
        $ok = (new FileRepository())->updateMeta($uid, $fileId, $newName, $newPwd);
        if ($ok) {
            AuditService::record('file_update', 'file', $fileId, $uid, 'name=' . $newName);
        }
        return ['success' => $ok, 'message' => $ok ? 'success' : 'error: failed to update'];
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

    public static function createDirectory(string $uid, string $newName, string $fatherId): array
    {
        $name = trim($newName);
        if (!Validator::fileName($name)) {
            return ['success' => false, 'message' => 'error: invalid directory name'];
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
        ]);
        AuditService::record('dir_create', 'dic', $id, $uid, 'name=' . $name);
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

    public static function renameDirectory(string $uid, string $dirId, string $newName): array
    {
        $name = trim($newName);
        if (!Validator::fileName($name)) {
            return ['success' => false, 'message' => 'error: invalid directory name'];
        }
        $repo = new DirectoryRepository();
        if (!$repo->rename($uid, $dirId, $name)) {
            return ['success' => false, 'message' => 'error: directory not found'];
        }
        AuditService::record('dir_rename', 'dic', $dirId, $uid, 'name=' . $name);
        return ['success' => true];
    }

    public static function deleteFile(string $uid, string $encFileId): array
    {
        $fileId = Crypto::decodeId($encFileId);
        if ($fileId === '') {
            return ['success' => false, 'message' => 'error: file not found'];
        }
        $fileRepo = new FileRepository();
        $userRepo = new UserRepository();
        try {
            $toDelete = Database::transaction(function () use ($uid, $fileId, $fileRepo, $userRepo) {
                $pdo = Database::pdo();
                $row = $fileRepo->findOwnedForUpdate($pdo, $uid, $fileId);
                if ($row === null) {
                    return null;
                }
                $bytes = StorageManager::sizeOfRecord((string)$row['asets']);
                if ($bytes === null) {
                    $bytes = (int)round((float)($row['sizes'] ?? 0) * 1024 * 1024);
                }
                $fileRepo->delete($fileId);
                $userRepo->addCapacityUsed($uid, -($bytes / (1024 * 1024 * 1024)));
                return $row;
            });
            if ($toDelete === null) {
                return ['success' => false, 'message' => 'error: file not found'];
            }
            StorageManager::deleteRecord((string)$toDelete['asets']);
            AuditService::record('file_delete', 'file', $fileId, $uid, 'name=' . ($toDelete['names'] ?? ''));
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
        $userRepo = new UserRepository();
        try {
            $filesToDelete = Database::transaction(function () use ($uid, $dirId, $dirRepo, $fileRepo, $userRepo) {
                $pdo = Database::pdo();
                $root = $dirRepo->findOwnedForUpdate($pdo, $uid, $dirId);
                if ($root === null) {
                    return null;
                }
                $allDirIds = $dirRepo->collectDescendantIds($pdo, $uid, $dirId);
                $files = $fileRepo->listByDirsForUpdate($pdo, $uid, $allDirIds);
                $refundGb = 0.0;
                foreach ($files as $row) {
                    $bytes = StorageManager::sizeOfRecord((string)$row['asets']);
                    if ($bytes === null) {
                        $bytes = (int)round((float)($row['sizes'] ?? 0) * 1024 * 1024);
                    }
                    $refundGb += $bytes / (1024 * 1024 * 1024);
                    $fileRepo->delete((string)$row['id']);
                }
                $placeholders = implode(',', array_fill(0, count($allDirIds), '?'));
                $stmt = $pdo->prepare("DELETE FROM `dic` WHERE `froms` = ? AND `id` IN ($placeholders)");
                $stmt->execute(array_merge([$uid], $allDirIds));
                if ($refundGb > 0) {
                    $userRepo->addCapacityUsed($uid, -$refundGb);
                }
                AuditService::record('dir_delete', 'dic', $dirId, $uid, 'dirs=' . count($allDirIds) . ' files=' . count($files));
                return $files;
            });
            if ($filesToDelete === null) {
                return ['success' => false, 'message' => 'error: directory not found'];
            }
            foreach ($filesToDelete as $row) {
                StorageManager::deleteRecord((string)$row['asets']);
            }
            return ['success' => true, 'message' => 'file deleted'];
        } catch (\Throwable $e) {
            Logger::error('delete dir failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'error: database error'];
        }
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
            'name' => (string)$row['names'],
        ];
    }
}
