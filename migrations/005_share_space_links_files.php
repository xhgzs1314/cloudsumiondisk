<?php
/**
 * 分享空间数据库化、分享链接多对象与文件个性化配置：
 * - share_spaces：分享空间配置由文件迁移至数据库（含主题、布局、排序、展示开关等个性化项），
 *   并将旧版 storage/uploads/<uid>/drivenormalpz.afikconfig 配置导入数据库。
 * - share_link_items：分享链接可关联多个文件/卷宗；单对象链接仍保留 shares.resource_type/resource_id。
 * - shares.audience/updated_at：开放对象（所有人/仅登录用户）与设置更新时间。
 * - files.remark/starred：文件备注与星标。
 * 全部变更幂等（information_schema 判断），down 可回滚 schema 与表。
 */
return [
    'description' => '分享空间数据库化、分享链接多对象与文件备注/星标',
    'up' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $hasTable = static function (string $table) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
            $stmt->execute([$db, $table]);
            return (int)$stmt->fetchColumn() > 0;
        };
        $hasColumn = static function (string $table, string $column) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $stmt->execute([$db, $table, $column]);
            return (int)$stmt->fetchColumn() > 0;
        };

        if (!$hasTable('share_spaces')) {
            $pdo->exec("CREATE TABLE `share_spaces` (
  `user_id` varchar(64) NOT NULL,
  `head` varchar(200) NOT NULL DEFAULT '云岚档案局',
  `title` varchar(200) NOT NULL DEFAULT '卷宗清单',
  `password` varchar(255) NOT NULL DEFAULT 'null',
  `password_hint` varchar(120) NOT NULL DEFAULT '',
  `bkg1` varchar(255) NOT NULL DEFAULT 'null',
  `bkg2` varchar(255) NOT NULL DEFAULT 'null',
  `notice` text NULL,
  `tagline` varchar(200) NOT NULL DEFAULT '',
  `footer` varchar(200) NOT NULL DEFAULT '',
  `accent` varchar(20) NOT NULL DEFAULT 'gold',
  `layout` varchar(20) NOT NULL DEFAULT 'list',
  `sort_by` varchar(20) NOT NULL DEFAULT 'time',
  `show_meta` tinyint NOT NULL DEFAULT 1,
  `show_notice` tinyint NOT NULL DEFAULT 1,
  `allow_preview` tinyint NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        if (!$hasTable('share_link_items')) {
            $pdo->exec("CREATE TABLE `share_link_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `share_id` bigint unsigned NOT NULL,
  `resource_type` varchar(16) NOT NULL DEFAULT 'file',
  `resource_id` varchar(255) NOT NULL,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_share_link_item` (`share_id`,`resource_type`,`resource_id`),
  KEY `idx_share_link_items_share` (`share_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        foreach ([
            ['files', 'remark', "varchar(255) NOT NULL DEFAULT ''"],
            ['files', 'starred', 'tinyint NOT NULL DEFAULT 0'],
            ['shares', 'audience', "varchar(16) NOT NULL DEFAULT 'public'"],
            ['shares', 'updated_at', 'datetime NULL DEFAULT NULL'],
        ] as [$table, $column, $definition]) {
            if (!$hasColumn($table, $column)) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        }

        // 旧版分享空间配置文件导入数据库（仅当对应用户尚无数据库记录时）。
        $legacyFiles = glob(CSD_STORAGE_PATH . '/uploads/*/drivenormalpz.afikconfig') ?: [];
        $insert = $pdo->prepare(
            'INSERT IGNORE INTO `share_spaces` (`user_id`,`head`,`title`,`password`,`password_hint`,`bkg1`,`bkg2`,`notice`,'
            . '`tagline`,`footer`,`accent`,`layout`,`sort_by`,`show_meta`,`show_notice`,`allow_preview`,`created_at`,`updated_at`)'
            . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $now = date('Y-m-d H:i:s');
        foreach ($legacyFiles as $file) {
            $uid = basename(dirname($file));
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $uid)) {
                continue;
            }
            $raw = [
                'head' => '云岚档案局', 'title' => '卷宗清单', 'password' => 'null',
                'bkg1' => 'null', 'bkg2' => 'null', 'notice' => '[]',
            ];
            $text = @file_get_contents($file);
            if (is_string($text)) {
                foreach (explode("\n", $text) as $line) {
                    $line = trim($line);
                    if ($line === '' || substr($line, -1) !== ';') {
                        continue;
                    }
                    $line = substr($line, 0, -1);
                    if (preg_match('/^(head|title|password|bkg1|bkg2|notice)\->(.+)$/s', $line, $m)) {
                        $raw[$m[1]] = $m[2];
                    }
                }
            }
            $password = trim($raw['password']);
            if ($password === '' || strtolower($password) === 'null') {
                $password = 'null';
            }
            $notice = $raw['notice'];
            $decoded = json_decode($notice, true);
            if (!is_array($decoded)) {
                $notice = '[]';
            }
            $head = mb_substr(trim($raw['head']) === '' ? '云岚档案局' : trim($raw['head']), 0, 200, 'UTF-8');
            $title = mb_substr(trim($raw['title']) === '' ? '卷宗清单' : trim($raw['title']), 0, 200, 'UTF-8');
            $bkg1 = mb_substr(trim($raw['bkg1']) === '' ? 'null' : trim($raw['bkg1']), 0, 255, 'UTF-8');
            $bkg2 = mb_substr(trim($raw['bkg2']) === '' ? 'null' : trim($raw['bkg2']), 0, 255, 'UTF-8');
            $insert->execute([
                $uid, $head, $title, mb_substr($password, 0, 200, 'UTF-8'), '',
                $bkg1, $bkg2, $notice, '', '', 'gold', 'list', 'time', 1, 1, 1, $now, $now,
            ]);
        }
    },
    'down' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $hasColumn = static function (string $table, string $column) use ($pdo, $db): bool {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $stmt->execute([$db, $table, $column]);
            return (int)$stmt->fetchColumn() > 0;
        };
        $pdo->exec('DROP TABLE IF EXISTS `share_link_items`');
        $pdo->exec('DROP TABLE IF EXISTS `share_spaces`');
        foreach ([
            ['files', 'remark'], ['files', 'starred'],
            ['shares', 'audience'], ['shares', 'updated_at'],
        ] as [$table, $column]) {
            if ($hasColumn($table, $column)) {
                $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            }
        }
    },
];
