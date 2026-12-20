<?php
/**
 * 审计日志 CLI 检索（P2 A-09）
 * 用法：php bin/audit-search.php [--action=] [--actor=] [--from=] [--to=] [--limit=100]
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\AuditService;

$filters = [];
$limit = 100;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(500, (int)substr($arg, 8)));
        continue;
    }
    if (preg_match('/^--(action|actor|from|to)=(.*)$/', $arg, $m)) {
        if ($m[2] !== '') {
            $filters[$m[1]] = $m[2];
        }
    }
}
$rows = AuditService::search($filters, $limit);
echo json_encode(['total' => AuditService::count($filters), 'count' => count($rows), 'data' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
