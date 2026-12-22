<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * share_spaces（分享空间个性化配置）
 */
final class ShareSpaceRepository
{
    public function find(string $userId): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM `share_spaces` WHERE `user_id` = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @param array<string,mixed> $data */
    public function upsert(string $userId, array $data): bool
    {
        $now = date('Y-m-d H:i:s');
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `share_spaces` (`user_id`,`head`,`title`,`password`,`password_hint`,`bkg1`,`bkg2`,`notice`,'
            . '`tagline`,`footer`,`accent`,`layout`,`sort_by`,`show_meta`,`show_notice`,`allow_preview`,`created_at`,`updated_at`)'
            . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            . ' ON DUPLICATE KEY UPDATE `head`=VALUES(`head`),`title`=VALUES(`title`),`password`=VALUES(`password`),'
            . '`password_hint`=VALUES(`password_hint`),`bkg1`=VALUES(`bkg1`),`bkg2`=VALUES(`bkg2`),`notice`=VALUES(`notice`),'
            . '`tagline`=VALUES(`tagline`),`footer`=VALUES(`footer`),`accent`=VALUES(`accent`),`layout`=VALUES(`layout`),'
            . '`sort_by`=VALUES(`sort_by`),`show_meta`=VALUES(`show_meta`),`show_notice`=VALUES(`show_notice`),'
            . '`allow_preview`=VALUES(`allow_preview`),`updated_at`=VALUES(`updated_at`)'
        );
        $stmt->execute([
            $userId,
            (string)$data['head'],
            (string)$data['title'],
            (string)$data['password'],
            (string)($data['password_hint'] ?? ''),
            (string)$data['bkg1'],
            (string)$data['bkg2'],
            (string)$data['notice'],
            (string)($data['tagline'] ?? ''),
            (string)($data['footer'] ?? ''),
            (string)($data['accent'] ?? 'gold'),
            (string)($data['layout'] ?? 'list'),
            (string)($data['sort_by'] ?? 'time'),
            (int)($data['show_meta'] ?? 1),
            (int)($data['show_notice'] ?? 1),
            (int)($data['allow_preview'] ?? 1),
            $now,
            $now,
        ]);
        return true;
    }
}
