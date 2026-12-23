<?php
/**
 * 迁移框架验证（P2 A-04）
 * 在独立测试库上验证：空库 up → down all → up；已有数据升级/回滚不丢行。
 * 运行：php tests/integration/migration-test.php
 * 测试库：默认 cloudsumion_migration_test（需当前数据库账号对其拥有权限）
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use App\Support\Config;

$testDb = getenv('CLOUD_TEST_DB_NAME') ?: 'cloudsumion_migration_test';
$dbCfg = Config::db();
$dsn = 'mysql:host=' . $dbCfg['host'] . ';dbname=' . $testDb . ';charset=utf8mb4';
try {
    $pdo = new PDO($dsn, (string)$dbCfg['user'], (string)$dbCfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "SKIP migration test: cannot connect to test database $testDb: " . $e->getMessage() . "\n");
    exit(2);
}

$pass = 0;
$fail = 0;
function check(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS $name\n";
    } else {
        $fail++;
        echo "FAIL $name" . ($detail !== '' ? " :: $detail" : '') . "\n";
    }
}

function runMigrate(array $args): array
{
    $cmd = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/migrations/migrate.php'], $args);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return [1, '', 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, (string)$out, (string)$err];
}

function dropAllTables(PDO $pdo, string $db): void
{
    $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?');
    $stmt->execute([$db, 'BASE TABLE']);
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string)$table) . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}

function tableNames(PDO $pdo, string $db): array
{
    $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?');
    $stmt->execute([$db, 'BASE TABLE']);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

$expectedTables = ['cdk', 'dic', 'files', 'orders', 'report', 'user', 'users', 'shares', 'share_spaces', 'share_link_items', 'audit_log', 'migrations', 'mk_policies', 'mk_revocations'];

// 1. 空库升级
dropAllTables($pdo, $testDb);
[$code, $out, $err] = runMigrate(['up', '--database=' . $testDb]);
check('empty db migrate up exit 0', $code === 0, $out . $err);
$tables = tableNames($pdo, $testDb);
$missing = array_values(array_diff($expectedTables, $tables));
check('empty db has full schema', empty($missing), 'missing=' . implode(',', $missing));
$cols = $pdo->query("SHOW COLUMNS FROM `user`")->fetchAll(PDO::FETCH_COLUMN);
check('user has status/role/timestamps', !array_diff(['status', 'role', 'password_algo', 'created_at', 'updated_at', 'session_epoch', 'mail_verified_at'], $cols));
$orderCols = $pdo->query("SHOW COLUMNS FROM `orders`")->fetchAll(PDO::FETCH_COLUMN);
check('orders has payment state columns', !array_diff(['amount', 'status', 'idempotency_key', 'paid_at', 'product_key'], $orderCols));
$fileCols = $pdo->query("SHOW COLUMNS FROM `files`")->fetchAll(PDO::FETCH_COLUMN);
check('files has soft-delete/tags/space/personal columns', !array_diff(['deleted_at', 'tags', 'hide_in_space', 'remark', 'starred'], $fileCols));
$dicCols = $pdo->query("SHOW COLUMNS FROM `dic`")->fetchAll(PDO::FETCH_COLUMN);
check('dic has soft-delete/icon columns', !array_diff(['deleted_at', 'icon'], $dicCols));
$shareCols = $pdo->query("SHOW COLUMNS FROM `shares`")->fetchAll(PDO::FETCH_COLUMN);
check('shares has access count/audience columns', !array_diff(['access_count', 'last_access_at', 'audience', 'updated_at'], $shareCols));
$spaceCols = $pdo->query("SHOW COLUMNS FROM `share_spaces`")->fetchAll(PDO::FETCH_COLUMN);
check('share_spaces has personalization columns', !array_diff(['accent', 'layout', 'sort_by', 'show_meta', 'show_notice', 'allow_preview', 'password_hint'], $spaceCols));
$mkPolicyCols = $pdo->query("SHOW COLUMNS FROM `mk_policies`")->fetchAll(PDO::FETCH_COLUMN);
check('mk_policies has dual public key columns', !array_diff(['file_id', 'owner_uid', 'kid_a', 'kid_b', 'pk_a', 'pk_b', 'family', 'status', 'created_at', 'rotated_at'], $mkPolicyCols));
$mkRevokeCols = $pdo->query("SHOW COLUMNS FROM `mk_revocations`")->fetchAll(PDO::FETCH_COLUMN);
check('mk_revocations has revoke columns', !array_diff(['kid_a', 'cert_id', 'channel_id', 'reason', 'created_at'], $mkRevokeCols));

// 2. 已有数据升级/回滚不丢行
$pdo->exec("INSERT INTO `user` (`id`,`username`,`password`,`bdmail`,`capacity`,`rate`,`rated`,`capacityed`,`vip`,`qddate`) VALUES ('MIGUSER','mig','x','m@example.com',1,1,0,0,'1970-01-01','1970-01-01')");
[$code, $out, $err] = runMigrate(['down', '002_p2_architecture', '--database=' . $testDb]);
check('existing db down 002 exit 0', $code === 0, $out . $err);
$colsAfterDown = $pdo->query("SHOW COLUMNS FROM `user`")->fetchAll(PDO::FETCH_COLUMN);
check('down 002 removes added columns', !in_array('status', $colsAfterDown, true) && !in_array('role', $colsAfterDown, true));
check('down 002 keeps existing rows', (int)$pdo->query("SELECT COUNT(*) FROM `user` WHERE id='MIGUSER'")->fetchColumn() === 1);
[$code, $out, $err] = runMigrate(['up', '002_p2_architecture', '--database=' . $testDb]);
check('existing db re-up 002 exit 0', $code === 0, $out . $err);
check('re-up keeps existing rows', (int)$pdo->query("SELECT COUNT(*) FROM `user` WHERE id='MIGUSER'")->fetchColumn() === 1);

// 2.1 P3 003 迁移可下可上、不丢行
[$code, $out, $err] = runMigrate(['down', '003_p3_features', '--database=' . $testDb]);
check('existing db down 003 exit 0', $code === 0, $out . $err);
$colsDown003 = $pdo->query("SHOW COLUMNS FROM `files`")->fetchAll(PDO::FETCH_COLUMN);
check('down 003 removes files.deleted_at/tags', !in_array('deleted_at', $colsDown003, true) && !in_array('tags', $colsDown003, true));
check('down 003 keeps existing rows', (int)$pdo->query("SELECT COUNT(*) FROM `user` WHERE id='MIGUSER'")->fetchColumn() === 1);
[$code, $out, $err] = runMigrate(['up', '003_p3_features', '--database=' . $testDb]);
check('existing db re-up 003 exit 0', $code === 0, $out . $err);
$colsUp003 = $pdo->query("SHOW COLUMNS FROM `files`")->fetchAll(PDO::FETCH_COLUMN);
check('re-up 003 restores files columns', !array_diff(['deleted_at', 'tags'], $colsUp003));

// 2.2 004 展示开关迁移可下可上、不丢行
[$code, $out, $err] = runMigrate(['down', '004_hide_in_space', '--database=' . $testDb]);
check('existing db down 004 exit 0', $code === 0, $out . $err);
$colsDown004 = $pdo->query("SHOW COLUMNS FROM `files`")->fetchAll(PDO::FETCH_COLUMN);
check('down 004 removes files.hide_in_space', !in_array('hide_in_space', $colsDown004, true));
check('down 004 keeps existing rows', (int)$pdo->query("SELECT COUNT(*) FROM `user` WHERE id='MIGUSER'")->fetchColumn() === 1);
[$code, $out, $err] = runMigrate(['up', '004_hide_in_space', '--database=' . $testDb]);
check('existing db re-up 004 exit 0', $code === 0, $out . $err);
$colsUp004 = $pdo->query("SHOW COLUMNS FROM `files`")->fetchAll(PDO::FETCH_COLUMN);
check('re-up 004 restores files.hide_in_space', in_array('hide_in_space', $colsUp004, true));

// 2.3 005 分享空间数据库化/分享链接多对象/文件备注星标迁移可下可上、不丢行
[$code, $out, $err] = runMigrate(['down', '005_share_space_links_files', '--database=' . $testDb]);
check('existing db down 005 exit 0', $code === 0, $out . $err);
$tablesDown005 = tableNames($pdo, $testDb);
check('down 005 removes share_spaces/share_link_items', !in_array('share_spaces', $tablesDown005, true) && !in_array('share_link_items', $tablesDown005, true));
$colsDown005 = $pdo->query("SHOW COLUMNS FROM `files`")->fetchAll(PDO::FETCH_COLUMN);
check('down 005 removes files.remark/starred', !in_array('remark', $colsDown005, true) && !in_array('starred', $colsDown005, true));
$shareColsDown005 = $pdo->query("SHOW COLUMNS FROM `shares`")->fetchAll(PDO::FETCH_COLUMN);
check('down 005 removes shares.audience', !in_array('audience', $shareColsDown005, true));
check('down 005 keeps existing rows', (int)$pdo->query("SELECT COUNT(*) FROM `user` WHERE id='MIGUSER'")->fetchColumn() === 1);
[$code, $out, $err] = runMigrate(['up', '005_share_space_links_files', '--database=' . $testDb]);
check('existing db re-up 005 exit 0', $code === 0, $out . $err);
$tablesUp005 = tableNames($pdo, $testDb);
check('re-up 005 restores share spaces/items tables', in_array('share_spaces', $tablesUp005, true) && in_array('share_link_items', $tablesUp005, true));
$colsUp005 = $pdo->query("SHOW COLUMNS FROM `files`")->fetchAll(PDO::FETCH_COLUMN);
check('re-up 005 restores files.remark/starred', in_array('remark', $colsUp005, true) && in_array('starred', $colsUp005, true));

// 2.4 006 多匙 V1 双公钥策略/撤销表迁移可下可上、不丢行
[$code, $out, $err] = runMigrate(['down', '006_multikey_v1', '--database=' . $testDb]);
check('existing db down 006 exit 0', $code === 0, $out . $err);
$tablesDown006 = tableNames($pdo, $testDb);
check('down 006 removes mk_policies/mk_revocations', !in_array('mk_policies', $tablesDown006, true) && !in_array('mk_revocations', $tablesDown006, true));
check('down 006 keeps existing rows', (int)$pdo->query("SELECT COUNT(*) FROM `user` WHERE id='MIGUSER'")->fetchColumn() === 1);
[$code, $out, $err] = runMigrate(['up', '006_multikey_v1', '--database=' . $testDb]);
check('existing db re-up 006 exit 0', $code === 0, $out . $err);
$tablesUp006 = tableNames($pdo, $testDb);
check('re-up 006 restores mk tables', in_array('mk_policies', $tablesUp006, true) && in_array('mk_revocations', $tablesUp006, true));
$mkPolicyColsUp = $pdo->query("SHOW COLUMNS FROM `mk_policies`")->fetchAll(PDO::FETCH_COLUMN);
check('re-up 006 restores dual key columns', in_array('pk_a', $mkPolicyColsUp, true) && in_array('pk_b', $mkPolicyColsUp, true) && in_array('kid_b', $mkPolicyColsUp, true));
check('re-up 006 keeps existing rows', (int)$pdo->query("SELECT COUNT(*) FROM `user` WHERE id='MIGUSER'")->fetchColumn() === 1);

// 3. 全量回滚 → 重建
[$code, $out, $err] = runMigrate(['down', 'all', '--database=' . $testDb]);
check('down all exit 0', $code === 0, $out . $err);
$tablesAfterDown = tableNames($pdo, $testDb);
$baseLeft = array_intersect(['user', 'users', 'files', 'dic', 'report', 'cdk', 'orders', 'shares', 'share_spaces', 'share_link_items', 'audit_log', 'mk_policies', 'mk_revocations'], $tablesAfterDown);
check('down all removes schema tables', empty($baseLeft), 'left=' . implode(',', $baseLeft));
[$code, $out, $err] = runMigrate(['up', '--database=' . $testDb]);
check('re-up from empty exit 0', $code === 0, $out . $err);
$tablesFinal = tableNames($pdo, $testDb);
$missingFinal = array_values(array_diff($expectedTables, $tablesFinal));
check('re-up restores full schema', empty($missingFinal), 'missing=' . implode(',', $missingFinal));
[$code, $out, $err] = runMigrate(['status', '--database=' . $testDb]);
check('status lists 7 applied migrations', $code === 0 && substr_count($out, '[x]') === 7, $out);

// 清理测试库表，保持可重复运行
dropAllTables($pdo, $testDb);

echo "\nTOTAL=" . ($pass + $fail) . " PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
