<?php
/**
 * 第九轮 UX：文件可配置「取消在公告空间展示」。
 * - files.hide_in_space：TINYINT 0=展示（默认），1=不在分享空间/分享链接目录清单中展示。
 * 全部幂等（information_schema 判断），down 可完整回滚。
 */
return [
    'description' => '上传与档案设置：新增公告空间展示开关',
    'up' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $stmt->execute([$db, 'files', 'hide_in_space']);
        if ((int)$stmt->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE `files` ADD COLUMN `hide_in_space` TINYINT NOT NULL DEFAULT 0');
        }
    },
    'down' => function (PDO $pdo) {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $stmt->execute([$db, 'files', 'hide_in_space']);
        if ((int)$stmt->fetchColumn() > 0) {
            $pdo->exec('ALTER TABLE `files` DROP COLUMN `hide_in_space`');
        }
    },
];
