<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Services\AuditService;
use App\Support\Password;
use App\Support\Settings;

/**
 * 安装向导（P0 S-15 / P2 A-01）
 */
final class InstallController extends Controller
{
    public function index(Request $request): void
    {
        $this->view('install/index', [
            'pageTitle' => '建馆向导 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'SETUP',
            'footerBrand' => 'CloudSumionDisk',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public');
    }

    public function form(Request $request): void
    {
        $isValid = version_compare(PHP_VERSION, '8.0', '>=') && extension_loaded('redis');
        $this->view('install/install', [
            'pageTitle' => '安装 · CloudSumionDisk',
            'brandName' => 'CloudSumionDisk',
            'brandSub' => '',
            'footerBrand' => 'CloudSumionDisk',
            'isValid' => $isValid,
            'bodyClass' => 'ui-page',
            'pageScripts' => ['/ast/sweetalert/sweetalert2.all.js'],
        ], 'public');
    }

    public function call(Request $request): void
    {
        if (is_file(CSD_ROOT . '/install.lock')) {
            http_response_code(403);
            exit('installation already completed');
        }
        if (!$request->isPost()) {
            http_response_code(405);
            exit;
        }
        $dbHost = (string)$request->post('dbHost', '');
        $dbName = (string)$request->post('dbName', '');
        $dbUser = (string)$request->post('dbUsername', '');
        $dbPass = (string)$request->post('dbPassword', '');
        $accountName = trim((string)$request->post('accountName', ''));
        $accountPassword = (string)$request->post('accountPassword', '');
        if ($dbHost === '' || $dbName === '' || $accountName === '' || strlen($accountPassword) < 6) {
            exit('invalid parameters');
        }
        if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $dbName)) {
            exit('invalid database name');
        }
        try {
            $pdo = new \PDO(
                'mysql:host=' . $dbHost . ';dbname=' . $dbName . ';charset=utf8mb4',
                $dbUser,
                $dbPass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable $e) {
            exit('conn error');
        }
        $sqlFile = CSD_ROOT . '/migrations/schema.sql';
        $content = (string)file_get_contents($sqlFile);
        $content = preg_replace('/^\s*DROP TABLE IF EXISTS\s+`?\w+`?\s*;\s*$/mi', '', $content);
        $content = preg_replace('/CREATE TABLE\s+`/i', 'CREATE TABLE IF NOT EXISTS `', $content);
        $statement = '';
        foreach (explode("\n", $content) as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^\s*(--|#)/', $line)) {
                continue;
            }
            $statement .= $line . ' ';
            if (preg_match('/;\s*$/', $statement)) {
                $pdo->exec(trim($statement, " \t\n\r\0\x0B;"));
                $statement = '';
            }
        }
        $dbConfig = [
            'host' => $dbHost,
            'user' => $dbUser,
            'pass' => $dbPass,
            'name' => $dbName,
        ];
        $contentPhp = "<?php\n// 数据库连接配置（由安装向导写入）\nreturn " . var_export($dbConfig, true) . ";\n";
        file_put_contents(CSD_PRIVATE_PATH . '/db.php', $contentPhp, LOCK_EX);
        try {
            // 基线表已由 schema.sql 建好，补齐后续迁移并记录版本，保证全新安装与迁移结果一致
            $pdo->exec("CREATE TABLE IF NOT EXISTS `migrations` (
  `version` varchar(64) NOT NULL,
  `applied_at` datetime NOT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $migrationFiles = glob(CSD_ROOT . '/migrations/[0-9]*.php') ?: [];
            sort($migrationFiles);
            foreach ($migrationFiles as $file) {
                $version = basename($file, '.php');
                $stmt = $pdo->prepare('SELECT 1 FROM `migrations` WHERE `version` = ?');
                $stmt->execute([$version]);
                if ($stmt->fetchColumn()) {
                    continue;
                }
                if ($version !== '000_initial_schema') {
                    $migration = require $file;
                    if (is_array($migration) && isset($migration['up']) && is_callable($migration['up'])) {
                        $migration['up']($pdo);
                    }
                }
                $pdo->prepare('INSERT INTO `migrations` (`version`,`applied_at`) VALUES (?, NOW())')->execute([$version]);
            }
            $stmt = $pdo->prepare('INSERT INTO `users` (`username`,`password`) VALUES (?,?)');
            $stmt->execute([$accountName, Password::hash($accountPassword)]);
            AuditService::record('install_db', 'config', 'db', $accountName, 'installed');
            echo 'success';
        } catch (\Throwable $e) {
            echo 'error';
        }
    }

    public function pz(Request $request): void
    {
        if (is_file(CSD_ROOT . '/install.lock')) {
            http_response_code(403);
            exit('installation already completed');
        }
        $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $all = $letters . '0123456789';
        $quacode = $letters[random_int(0, strlen($letters) - 1)];
        for ($i = 1; $i < 12; $i++) {
            $quacode .= $all[random_int(0, strlen($all) - 1)];
        }
        $bklogin = preg_replace('/[^A-Za-z0-9_-]/', '', urldecode((string)$request->query('bklogin', '')));
        if ($bklogin === '') {
            $bklogin = 'admin';
        }
        $redisIp = preg_replace('/[^A-Za-z0-9.:]/', '', (string)$request->query('redis_ip', '127.0.0.1'));
        $redisPort = (int)$request->query('redis_port', 6379);
        $redisPassword = (string)$request->query('redis_password', '');
        Settings::update('website_array', [
            'admin' => $bklogin,
            'quascode' => $quacode,
            'notlogined' => 5,
            'notlogined2' => 5,
        ]);
        Settings::update('redis_pz', ['host' => $redisIp, 'port' => $redisPort, 'password' => $redisPassword]);
        file_put_contents(CSD_ROOT . '/install.lock', 'install lock file ' . date('c'), LOCK_EX);
        header('Location: /', true, 302);
        exit;
    }
}
