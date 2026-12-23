<?php
/* 本地演示数据种子（幂等，P2 A-10 改用 PDO + 显式列名）。 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use App\Support\Database;

$pdo = Database::pdo();
$pdo->exec('SET NAMES utf8mb4');

$tables = ['orders', 'report', 'cdk', 'files', 'dic', 'share_link_items', 'share_spaces', 'shares', 'audit_log', 'mk_revocations', 'mk_policies', 'user', 'users'];
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($tables as $table) {
    $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $exists->execute([$table]);
    if ((int)$exists->fetchColumn() > 0) {
        $pdo->exec("DELETE FROM `{$table}`");
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
// 清理测试相关 Redis 状态（限流窗口、验证码、打包记录、队列、WebDAV 鉴权缓存），保证 E2E 可重复运行
try {
    $redis = \App\Support\RedisClient::connection();
    foreach (['sec:rl:*', 'csd:emailcode:*', 'csd:export:*', 'csd:dav_auth:*', 'csd:q:*', 'csd:sched:*', 'csd:mon:*', 'csd:dl:lease:*', 'csd:mk:*'] as $pattern) {
        foreach ((array)$redis->keys($pattern) as $key) {
            $redis->del((string)$key);
        }
    }
} catch (\Throwable $e) {
    // Redis 不可用时不影响种子数据写入
}
foreach (glob(CSD_STORAGE_PATH . '/exports/*') ?: [] as $exportFile) {
    if (is_file($exportFile)) {
        @unlink($exportFile);
    }
}

$uid = 'AC2026';
$stmt = $pdo->prepare('INSERT INTO `user` (`id`,`username`,`password`,`bdmail`,`capacity`,`rate`,`rated`,`capacityed`,`vip`,`qddate`) VALUES (?,?,?,?,?,?,?,?,?,?)');
$stmt->execute([$uid, 'archivist', 'demo-only', 'archivist@example.com', 20480, 1024, 786, 4382, '2027-12-31 00:00:00', '2026-12-20']);
$stmt = $pdo->prepare('INSERT INTO `users` (`username`,`password`) VALUES (?,?)');
$stmt->execute(['admin', 'demo-admin']);

$files = [
  ['F2601', '云岚档案·年度汇编.pdf', '7K9M2P', '2026-12-19 14:32', 'local', 128, 4.8],
  ['F2602', '产品界面稿_v12.fig', '8D4N1Q', '2026-12-18 09:15', 'local', 31, 26.4],
  ['F2603', '发布会.recorded.mp4', '3W7R6T', '2026-12-17 20:41', 's3::>cn-archive', 12, 842.6],
  ['F2604', '需求访谈纪要.docx', '5C2H8X', '2026-12-16 11:08', 'local', 57, 1.2],
  ['F2605', '清晨的海边.JPG', '9F6J3L', '2026-12-15 07:52', 'local', 203, 6.7],
  ['F2606', '备份_2026Q4.zip', '2A8V5B', '2026-12-14 22:17', 's3::>cn-archive', 18, 3180.0],
  ['F2607', '云端归档规范.md', '6P1K9W', '2026-12-13 16:03', 'local', 89, 0.1],
  ['F2608', '品牌字体授权.pdf', '4M3T7Y', '2026-12-12 10:26', 'local', 22, 12.5],
  ['F2609', '团队协作手册.docx', '1Q5N8C', '2026-12-11 15:44', 'local', 46, 2.3],
  ['F2610', '城市夜景_延时.mov', '7B9X2Z', '2026-12-10 19:39', 's3::>cn-archive', 9, 1240.0],
  ['F2611', '季度账单.pdf', '8H4L6S', '2026-12-09 08:11', 'local', 34, 0.6],
  ['F2612', '旧版界面存档.zip', '3D7G1F', '2026-12-08 13:55', 'local', 6, 920.0],
  ['F2613', '产品说明.txt', '5J2R9M', '2026-12-07 17:20', 'local', 71, 0.02],
  ['F2614', '成员名单.xlsx', '9K6W4E', '2026-12-06 12:04', 'local', 28, 0.4],
];
$stmt = $pdo->prepare('INSERT INTO `files` (`id`,`names`,`pwd`,`froms`,`timei`,`asets`,`numd`,`isdic`,`sizes`) VALUES (?,?,?,?,?,?,?,?,?)');
foreach ($files as $f) {
    $stmt->execute([$f[0], $f[1], $f[2], $uid, $f[3], $f[4], $f[5], '/', $f[6]]);
}

$dirs = [
  ['D01', '项目档案', '2026-12-01 10:00', '/'],
  ['D02', '设计素材', '2026-12-02 11:00', '/'],
  ['D03', '影音资料', '2026-12-03 12:00', '/'],
  ['D04', '历史备份', '2026-12-04 13:00', '/'],
];
$stmt = $pdo->prepare('INSERT INTO `dic` (`id`,`names`,`timei`,`froms`,`dicfrom`) VALUES (?,?,?,?,?)');
foreach ($dirs as $d) {
    $stmt->execute([$d[0], $d[1], $d[2], $uid, $d[3]]);
}

$stmt = $pdo->prepare('INSERT INTO `report` (`id`,`fileid`,`reason`,`filename`,`timei`,`userid`,`beuserid`) VALUES (?,?,?,?,?,?,?)');
$stmt->execute(['R001', 'F2603', '疑似受版权保护内容', '发布会.recorded.mp4', '2026-12-18 10:00', 'U1002', $uid]);
$stmt->execute(['R002', 'F2605', '重复举报', '清晨的海边.JPG', '2026-12-16 09:20', 'U1005', $uid]);

$stmt = $pdo->prepare('INSERT INTO `cdk` (`cdk`,`used`,`canuse`,`vips`,`words`) VALUES (?,?,?,?,?)');
$stmt->execute(['ARCHIVE-2026-001', 1, 1, 30, '年度会员']);
$stmt->execute(['ARCHIVE-2026-002', 0, 1, 7, '体验周卡']);
$stmt->execute(['ARCHIVE-2026-003', 0, 0, 30, '已停用']);

$stmt = $pdo->prepare('INSERT INTO `orders` (`orders`,`order_name`,`callway`,`finishtime`,`amount`,`status`,`idempotency_key`,`user_id`,`paid_at`) VALUES (?,?,?,?,?,?,?,?,?)');
$stmt->execute(['CS20261219001', '年度会员', 'yzf', '2026-12-19 16:22', 25.00, 'paid', 'CS20261219001', $uid, '2026-12-19 16:22:00']);
$stmt->execute(['CS20261210002', '容量扩展包', 'yzf', '2026-12-10 08:41', 12.00, 'paid', 'CS20261210002', $uid, '2026-12-10 08:41:00']);

// P3 种子：标签 / 卷宗图标 / 分享链接（生效中 + 已过期）用于视觉审计与 E2E
$pdo->exec("UPDATE `files` SET `tags` = '年度,合同' WHERE `id` = 'F2601'");
$pdo->exec("UPDATE `files` SET `tags` = '照片,精选' WHERE `id` = 'F2605'");
$pdo->exec("UPDATE `files` SET `tags` = '备份' WHERE `id` = 'F2606'");
$pdo->exec("UPDATE `dic` SET `icon` = '◆' WHERE `id` = 'D01'");
$pdo->exec("UPDATE `dic` SET `icon` = '✦' WHERE `id` = 'D02'");
$pdo->exec("UPDATE `dic` SET `icon` = '◈' WHERE `id` = 'D03'");
$pdo->exec("UPDATE `dic` SET `icon` = '▤' WHERE `id` = 'D04'");
$now = date('Y-m-d H:i:s');
$shareStmt = $pdo->prepare('INSERT INTO `shares` (`user_id`,`resource_type`,`resource_id`,`token`,`password_hash`,`expires_at`,`permission`,`created_at`,`access_count`) VALUES (?,?,?,?,?,?,?,?,?)');
$shareStmt->execute([$uid, 'file', 'F2607', 'aabbccdd11223344aabbccdd11223344', null, date('Y-m-d H:i:s', time() + 7 * 86400), 'download', $now, 3]);
$shareStmt->execute([$uid, 'dir', 'D01', 'ffeeddcc55667788ffeeddcc55667788', null, date('Y-m-d H:i:s', time() - 86400), 'view', $now, 1]);

echo 'seeded: files=' . $pdo->query('SELECT COUNT(*) FROM files')->fetchColumn()
    . ' dirs=' . $pdo->query('SELECT COUNT(*) FROM dic')->fetchColumn()
    . ' users=' . $pdo->query('SELECT COUNT(*) FROM user')->fetchColumn() . "\n";
