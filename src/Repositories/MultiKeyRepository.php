<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * 多匙 V1 仓储（K-03）：文件级双公钥策略与渠道撤销记录。
 * 只存两个公钥与状态，绝不存 sk_A / sk_B / sk_c；所有 SQL 使用 PDO 预处理。
 */
final class MultiKeyRepository
{
    /** @return array<string,mixed>|null */
    public function activePolicy(string $fileId, string $kidA, string $kidB): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `mk_policies` WHERE `file_id` = ? AND `kid_a` = ? AND `kid_b` = ? AND `status` = 1 ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([$fileId, $kidA, $kidB]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,mixed>|null */
    public function activeByFile(string $fileId): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `mk_policies` WHERE `file_id` = ? AND `status` = 1 ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function hasDisabledPolicy(string $fileId): bool
    {
        $stmt = Database::pdo()->prepare(
            'SELECT 1 FROM `mk_policies` WHERE `file_id` = ? AND `status` = 0 LIMIT 1'
        );
        $stmt->execute([$fileId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * @param array<int,string> $fileIds
     * @return array<string,array<string,mixed>> file_id => active policy
     */
    public function activeForFiles(array $fileIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $fileIds), static fn (string $v): bool => $v !== '')));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `mk_policies` WHERE `file_id` IN (' . $placeholders . ') AND `status` = 1 ORDER BY `id` DESC'
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $fid = (string)$row['file_id'];
            if (!isset($map[$fid])) {
                $map[$fid] = $row;
            }
        }
        return $map;
    }

    /**
     * 同一事务内停用旧行并插入新策略行（V1 轮换硬切换，不保留宽限环）。
     * @return int 新策略行 id
     */
    public function savePolicy(
        string $fileId,
        string $ownerUid,
        string $kidA,
        string $kidB,
        string $pkA,
        string $pkB,
        string $family
    ): int {
        return Database::transaction(static function (PDO $pdo) use ($fileId, $ownerUid, $kidA, $kidB, $pkA, $pkB, $family): int {
            $now = date('Y-m-d H:i:s');
            $off = $pdo->prepare(
                'UPDATE `mk_policies` SET `status` = 0, `rotated_at` = ? WHERE `file_id` = ? AND `status` = 1'
            );
            $off->execute([$now, $fileId]);
            $ins = $pdo->prepare(
                'INSERT INTO `mk_policies` (`file_id`,`owner_uid`,`kid_a`,`kid_b`,`pk_a`,`pk_b`,`family`,`status`,`created_at`,`rotated_at`)'
                . ' VALUES (?,?,?,?,?,?,?,1,?,NULL)'
                . ' ON DUPLICATE KEY UPDATE `owner_uid` = VALUES(`owner_uid`), `pk_a` = VALUES(`pk_a`), `pk_b` = VALUES(`pk_b`),'
                . ' `family` = VALUES(`family`), `status` = 1, `created_at` = VALUES(`created_at`), `rotated_at` = NULL'
            );
            $ins->execute([$fileId, $ownerUid, $kidA, $kidB, $pkA, $pkB, $family, $now]);
            $id = (int)$pdo->lastInsertId();
            if ($id <= 0) {
                $find = $pdo->prepare(
                    'SELECT `id` FROM `mk_policies` WHERE `file_id` = ? AND `kid_a` = ? AND `kid_b` = ? LIMIT 1'
                );
                $find->execute([$fileId, $kidA, $kidB]);
                $id = (int)$find->fetchColumn();
            }
            return $id;
        });
    }

    /** 轮换：与 savePolicy 同一事务语义（旧行置 0 + 插新行）。 */
    public function rotate(
        string $fileId,
        string $ownerUid,
        string $kidA,
        string $kidB,
        string $pkA,
        string $pkB,
        string $family
    ): int {
        return $this->savePolicy($fileId, $ownerUid, $kidA, $kidB, $pkA, $pkB, $family);
    }

    public function disable(string $fileId, string $ownerUid): bool
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE `mk_policies` SET `status` = 0, `rotated_at` = ? WHERE `file_id` = ? AND `owner_uid` = ? AND `status` = 1'
        );
        $stmt->execute([date('Y-m-d H:i:s'), $fileId, $ownerUid]);
        return $stmt->rowCount() > 0;
    }

    public function isRevoked(string $kidA, string $certId): bool
    {
        $stmt = Database::pdo()->prepare(
            'SELECT 1 FROM `mk_revocations` WHERE `kid_a` = ? AND `cert_id` = ? LIMIT 1'
        );
        $stmt->execute([$kidA, $certId]);
        return (bool)$stmt->fetchColumn();
    }

    public function isChannelRevoked(string $kidA, string $channelId): bool
    {
        if ($channelId === '') {
            return false;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT 1 FROM `mk_revocations` WHERE `kid_a` = ? AND `channel_id` = ? AND `channel_id` <> \'\' LIMIT 1'
        );
        $stmt->execute([$kidA, $channelId]);
        return (bool)$stmt->fetchColumn();
    }

    public function revoke(string $kidA, string $certId, string $channelId, string $reason): bool
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `mk_revocations` (`kid_a`,`cert_id`,`channel_id`,`reason`,`created_at`) VALUES (?,?,?,?,?)'
            . ' ON DUPLICATE KEY UPDATE `channel_id` = VALUES(`channel_id`), `reason` = VALUES(`reason`)'
        );
        return $stmt->execute([$kidA, $certId, $channelId, mb_substr($reason, 0, 255, 'UTF-8'), date('Y-m-d H:i:s')]);
    }

    /** 该 kid_a 是否属于该用户的某个文件策略（用于撤销归属校验）。 */
    public function ownerHasKidA(string $ownerUid, string $kidA): bool
    {
        $stmt = Database::pdo()->prepare(
            'SELECT 1 FROM `mk_policies` WHERE `owner_uid` = ? AND `kid_a` = ? LIMIT 1'
        );
        $stmt->execute([$ownerUid, $kidA]);
        return (bool)$stmt->fetchColumn();
    }

    /** @return array<int,array<string,mixed>> */
    public function listRevocations(string $kidA, int $limit = 50): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM `mk_revocations` WHERE `kid_a` = ? ORDER BY `id` DESC LIMIT ?'
        );
        $stmt->bindValue(1, $kidA);
        $stmt->bindValue(2, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
