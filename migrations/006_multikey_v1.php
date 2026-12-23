<?php
/**
 * 多匙（MultiKey）V1 迁移（K-01）
 * - mk_policies：文件级双公钥策略（仅存 pk_A/pk_B 与状态，绝不存任何私钥）；
 * - mk_revocations：A 半渠道证书撤销记录（按 kid_a + cert_id 或 channel_id 生效）。
 * 全部变更幂等（information_schema 判断），down 可回滚。
 */
return [
    'description' => '多匙 V1：文件级双公钥策略与渠道撤销记录',
    'up' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $hasTable = static function (string $table) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
            $stmt->execute([$db, $table]);
            return (int)$stmt->fetchColumn() > 0;
        };

        if (!$hasTable('mk_policies')) {
            $pdo->exec("CREATE TABLE `mk_policies` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `file_id` VARCHAR(255) NOT NULL,
  `owner_uid` VARCHAR(255) NOT NULL,
  `kid_a` VARCHAR(16) NOT NULL COMMENT 'A 半规则根 kid',
  `kid_b` VARCHAR(16) NOT NULL COMMENT 'B 半见证根 kid',
  `pk_a` CHAR(44) NOT NULL COMMENT 'base64url(Ed25519 32B public key)',
  `pk_b` CHAR(44) NOT NULL COMMENT 'base64url(Ed25519 32B public key)，独立根',
  `family` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'A 半算法族标签，展示用',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1 启用 / 0 停用',
  `created_at` DATETIME NOT NULL,
  `rotated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_policy_file_kids` (`file_id`, `kid_a`, `kid_b`),
  KEY `idx_policy_file_status` (`file_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        if (!$hasTable('mk_revocations')) {
            $pdo->exec("CREATE TABLE `mk_revocations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kid_a` VARCHAR(16) NOT NULL,
  `cert_id` CHAR(64) NOT NULL COMMENT 'hash(sha256, canonical A_attest) 或渠道撤销占位摘要',
  `channel_id` VARCHAR(128) NOT NULL DEFAULT '',
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_revoke_kid_cert` (`kid_a`, `cert_id`),
  KEY `idx_revoke_channel` (`kid_a`, `channel_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    },
    'down' => function (PDO $pdo) {
        $pdo->exec('DROP TABLE IF EXISTS `mk_revocations`');
        $pdo->exec('DROP TABLE IF EXISTS `mk_policies`');
    },
];
