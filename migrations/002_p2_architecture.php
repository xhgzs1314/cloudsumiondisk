<?php
/**
 * P2 架构收敛 schema（P2 A-04）
 * - user：status/role/password_algo/timestamps/索引
 * - users：updated_at
 * - orders：product_key/status 索引
 * - shares：分享链接（P3 F-03 底层）
 * - audit_log：集中审计日志（P2 A-09）
 * - files/dic/report 查询索引
 * 全部变更幂等（information_schema 判断），down 可完整回滚。
 */
return [
    'description' => 'P2 架构：用户状态/角色、shares、audit_log、索引',
    'up' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $hasColumn = static function (string $table, string $column) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $stmt->execute([$db, $table, $column]);
            return (int)$stmt->fetchColumn() > 0;
        };
        $hasIndex = static function (string $table, string $index) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?');
            $stmt->execute([$db, $table, $index]);
            return (int)$stmt->fetchColumn() > 0;
        };

        // user 字段
        $userCols = [
            'status' => "varchar(16) NOT NULL DEFAULT 'active'",
            'role' => "varchar(16) NOT NULL DEFAULT 'user'",
            'password_algo' => "varchar(16) NOT NULL DEFAULT 'bcrypt'",
            'created_at' => 'datetime NULL DEFAULT NULL',
            'updated_at' => 'datetime NULL DEFAULT NULL',
        ];
        foreach ($userCols as $column => $definition) {
            if (!$hasColumn('user', $column)) {
                $pdo->exec("ALTER TABLE `user` ADD COLUMN `$column` $definition");
            }
        }
        $pdo->exec("UPDATE `user` SET `created_at` = COALESCE(`created_at`, NOW()), `updated_at` = COALESCE(`updated_at`, NOW()) WHERE `created_at` IS NULL OR `updated_at` IS NULL");
        if (!$hasIndex('user', 'idx_user_username')) {
            $pdo->exec('CREATE INDEX `idx_user_username` ON `user` (`username`)');
        }

        if (!$hasColumn('users', 'created_at')) {
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `created_at` datetime NULL DEFAULT NULL');
        }
        if (!$hasColumn('users', 'updated_at')) {
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `updated_at` datetime NULL DEFAULT NULL');
        }

        if (!$hasColumn('orders', 'product_key')) {
            $pdo->exec('ALTER TABLE `orders` ADD COLUMN `product_key` varchar(64) NULL DEFAULT NULL');
        }
        if (!$hasIndex('orders', 'idx_orders_status')) {
            $pdo->exec('CREATE INDEX `idx_orders_status` ON `orders` (`status`)');
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS `shares` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` varchar(64) NOT NULL,
  `resource_type` varchar(16) NOT NULL DEFAULT 'file',
  `resource_id` varchar(255) NOT NULL,
  `token` varchar(64) NOT NULL,
  `password_hash` varchar(255) NULL DEFAULT NULL,
  `expires_at` datetime NULL DEFAULT NULL,
  `permission` varchar(32) NOT NULL DEFAULT 'view',
  `created_at` datetime NOT NULL,
  `revoked_at` datetime NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shares_token` (`token`),
  KEY `idx_shares_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` varchar(64) NULL DEFAULT NULL,
  `action` varchar(64) NOT NULL,
  `target_type` varchar(32) NOT NULL DEFAULT '',
  `target_id` varchar(128) NOT NULL DEFAULT '',
  `detail` text NULL,
  `ip` varchar(64) NOT NULL DEFAULT '',
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_action` (`action`),
  KEY `idx_audit_actor` (`actor_id`),
  KEY `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        if (!$hasIndex('files', 'idx_files_froms_isdic')) {
            $pdo->exec('CREATE INDEX `idx_files_froms_isdic` ON `files` (`froms`(64), `isdic`(191))');
        }
        if (!$hasIndex('dic', 'idx_dic_froms_dicfrom')) {
            $pdo->exec('CREATE INDEX `idx_dic_froms_dicfrom` ON `dic` (`froms`(64), `dicfrom`(191))');
        }
        if (!$hasIndex('report', 'idx_report_timei')) {
            $pdo->exec('CREATE INDEX `idx_report_timei` ON `report` (`timei`(32))');
        }
    },
    'down' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $hasColumn = static function (string $table, string $column) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $stmt->execute([$db, $table, $column]);
            return (int)$stmt->fetchColumn() > 0;
        };
        $hasIndex = static function (string $table, string $index) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?');
            $stmt->execute([$db, $table, $index]);
            return (int)$stmt->fetchColumn() > 0;
        };
        $pdo->exec('DROP TABLE IF EXISTS `audit_log`');
        $pdo->exec('DROP TABLE IF EXISTS `shares`');
        foreach ([['files', 'idx_files_froms_isdic'], ['dic', 'idx_dic_froms_dicfrom'], ['report', 'idx_report_timei'],
                     ['orders', 'idx_orders_status'], ['user', 'idx_user_username']] as [$table, $index]) {
            if ($hasIndex($table, $index)) {
                $pdo->exec("DROP INDEX `$index` ON `$table`");
            }
        }
        foreach ([
            ['orders', 'product_key'],
            ['users', 'created_at'], ['users', 'updated_at'],
            ['user', 'status'], ['user', 'role'], ['user', 'password_algo'], ['user', 'created_at'], ['user', 'updated_at'],
        ] as [$table, $column]) {
            if ($hasColumn($table, $column)) {
                $pdo->exec("ALTER TABLE `$table` DROP COLUMN `$column`");
            }
        }
    },
];
