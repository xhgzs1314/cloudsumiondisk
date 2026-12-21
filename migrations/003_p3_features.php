<?php
/**
 * P3 功能补齐 schema（F-01/F-02/F-03/F-07/F-10）
 *
 * - files：软删除 deleted_at、标签 tags
 * - dic：软删除 deleted_at、卷宗图标 icon
 * - shares：访问计数 access_count / last_access_at（分享有效期/权限/撤销已有列）
 * - user：session_epoch（改密/重置后强制全端会话失效）、mail_verified_at（邮箱验证通过时间）
 * - 索引：files/dic 软删除、shares 过期、orders user_id
 *
 * 全部幂等（information_schema 判断），down 可完整回滚。
 */
return [
    'description' => 'P3 功能补齐：软删除/标签/图标/分享访问计数/会话纪元',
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

        $columns = [
            ['files', 'deleted_at', 'datetime NULL DEFAULT NULL'],
            ['files', 'tags', "varchar(255) NOT NULL DEFAULT ''"],
            ['dic', 'deleted_at', 'datetime NULL DEFAULT NULL'],
            ['dic', 'icon', "varchar(32) NOT NULL DEFAULT ''"],
            ['shares', 'access_count', 'int unsigned NOT NULL DEFAULT 0'],
            ['shares', 'last_access_at', 'datetime NULL DEFAULT NULL'],
            ['user', 'session_epoch', 'int unsigned NOT NULL DEFAULT 0'],
            ['user', 'mail_verified_at', 'datetime NULL DEFAULT NULL'],
        ];
        foreach ($columns as [$table, $column, $definition]) {
            if (!$hasColumn($table, $column)) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        }

        $indexes = [
            ['files', 'idx_files_deleted', '(`deleted_at`)'],
            ['dic', 'idx_dic_deleted', '(`deleted_at`)'],
            ['shares', 'idx_shares_expires', '(`expires_at`)'],
            ['orders', 'idx_orders_user', '(`user_id`(64))'],
        ];
        foreach ($indexes as [$table, $index, $cols]) {
            if (!$hasIndex($table, $index)) {
                $pdo->exec("CREATE INDEX `{$index}` ON `{$table}` {$cols}");
            }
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

        foreach ([
            ['files', 'idx_files_deleted'],
            ['dic', 'idx_dic_deleted'],
            ['shares', 'idx_shares_expires'],
            ['orders', 'idx_orders_user'],
        ] as [$table, $index]) {
            if ($hasIndex($table, $index)) {
                $pdo->exec("DROP INDEX `{$index}` ON `{$table}`");
            }
        }
        foreach ([
            ['files', 'deleted_at'], ['files', 'tags'],
            ['dic', 'deleted_at'], ['dic', 'icon'],
            ['shares', 'access_count'], ['shares', 'last_access_at'],
            ['user', 'session_epoch'], ['user', 'mail_verified_at'],
        ] as [$table, $column]) {
            if ($hasColumn($table, $column)) {
                $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            }
        }
    },
];
