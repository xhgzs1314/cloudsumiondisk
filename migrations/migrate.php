<?php
/**
 * 轻量迁移框架（P0 / P2 A-04）
 *
 * 用法：
 *   php migrations/migrate.php status
 *   php migrations/migrate.php up                 # 应用全部未执行迁移
 *   php migrations/migrate.php up <version>       # 仅应用指定版本
 *   php migrations/migrate.php down               # 回滚最近一个已应用迁移
 *   php migrations/migrate.php down <version|all> # 回滚指定版本 / 全部
 * 选项：
 *   --database=<name>  临时指向其它库（用于空库/副本库验证，不改配置文件）
 * 每个迁移文件返回 ['up' => callable(PDO), 'down' => callable(PDO), 'description' => string]。
 */
declare(strict_types=1);

$args = array_slice($argv, 1);
$database = null;
$filtered = [];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--database=')) {
        $database = substr($arg, 11);
    } else {
        $filtered[] = $arg;
    }
}
if ($database !== null && $database !== '') {
    putenv('CLOUD_DB_NAME=' . $database);
    $_ENV['CLOUD_DB_NAME'] = $database;
}

require dirname(__DIR__) . '/bootstrap.php';

use App\Support\Database;

$direction = $filtered[0] ?? 'status';
$target = $filtered[1] ?? null;
if (!in_array($direction, ['up', 'down', 'status'], true)) {
    fwrite(STDERR, "usage: php migrations/migrate.php up|down|status [version|all] [--database=name]\n");
    exit(1);
}

try {
    $pdo = Database::pdo();
} catch (Throwable $e) {
    fwrite(STDERR, 'database connection failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$pdo->exec("CREATE TABLE IF NOT EXISTS `migrations` (
  `version` varchar(64) NOT NULL,
  `applied_at` datetime NOT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$files = glob(__DIR__ . '/[0-9]*.php') ?: [];
sort($files);
$migrations = [];
foreach ($files as $file) {
    $version = basename($file, '.php');
    $migrations[$version] = $file;
}

$appliedRows = $pdo->query('SELECT `version`, `applied_at` FROM `migrations` ORDER BY `version`')->fetchAll(PDO::FETCH_KEY_PAIR);
$applied = array_keys($appliedRows);

if ($direction === 'status') {
    foreach ($migrations as $version => $file) {
        $mark = in_array($version, $applied, true) ? '[x]' : '[ ]';
        $when = $appliedRows[$version] ?? '-';
        echo "$mark $version  applied_at=$when\n";
    }
    echo 'database=' . Database::pdo()->query('SELECT DATABASE()')->fetchColumn() . PHP_EOL;
    exit(0);
}

function run_migration(string $file, string $direction, PDO $pdo, string $version): void
{
    $migration = require $file;
    if (!is_array($migration) || !isset($migration[$direction]) || !is_callable($migration[$direction])) {
        throw new RuntimeException('invalid migration: ' . $version);
    }
    $lock = $pdo->query("SELECT GET_LOCK('csd_migrate', 15)")->fetchColumn();
    if ((int)$lock !== 1) {
        throw new RuntimeException('could not acquire migration lock');
    }
    try {
        $migration[$direction]($pdo);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('csd_migrate')");
    }
}

$exit = 0;
try {
    if ($direction === 'up') {
        $pending = [];
        foreach ($migrations as $version => $file) {
            if ($target !== null && $version !== $target) {
                continue;
            }
            if (!in_array($version, $applied, true)) {
                $pending[] = [$version, $file];
            }
        }
        if ($target !== null && empty($pending)) {
            echo (in_array($target, $applied, true) ? "skip $target (applied)" : "migration not found: $target") . PHP_EOL;
        }
        foreach ($pending as [$version, $file]) {
            try {
                run_migration($file, 'up', $pdo, $version);
                $stmt = $pdo->prepare('INSERT INTO `migrations` (`version`, `applied_at`) VALUES (?, NOW())');
                $stmt->execute([$version]);
                echo "up $version ok\n";
            } catch (Throwable $e) {
                fwrite(STDERR, "FAILED up $version: " . $e->getMessage() . "\n");
                $exit = 1;
                break;
            }
        }
    } else {
        $toRevert = [];
        if ($target === 'all') {
            $toRevert = array_reverse($applied);
        } elseif ($target !== null) {
            if (!in_array($target, $applied, true)) {
                fwrite(STDERR, "not applied: $target\n");
                exit(1);
            }
            $toRevert = [$target];
        } elseif (!empty($applied)) {
            $toRevert = [end($applied)];
        }
        foreach ($toRevert as $version) {
            if (!isset($migrations[$version])) {
                fwrite(STDERR, "migration file missing for applied version: $version\n");
                $exit = 1;
                break;
            }
            try {
                run_migration($migrations[$version], 'down', $pdo, $version);
                $stmt = $pdo->prepare('DELETE FROM `migrations` WHERE `version` = ?');
                $stmt->execute([$version]);
                echo "down $version ok\n";
            } catch (Throwable $e) {
                fwrite(STDERR, "FAILED down $version: " . $e->getMessage() . "\n");
                $exit = 1;
                break;
            }
        }
        if ($target === null && empty($toRevert)) {
            echo "nothing to rollback\n";
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\n");
    $exit = 1;
}
echo $exit === 0 ? "done\n" : "failed\n";
exit($exit);
