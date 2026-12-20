<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Support\Database;
use PDO;

/**
 * audit_log（审计日志）数据访问（P2 A-09）
 */
final class AuditRepository
{
    public function insert(array $entry): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO `audit_log` (`actor_id`,`action`,`target_type`,`target_id`,`detail`,`ip`,`user_agent`,`created_at`)'
            . ' VALUES (?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $entry['actor_id'] ?? null,
            $entry['action'],
            $entry['target_type'] ?? '',
            $entry['target_id'] ?? '',
            $entry['detail'] ?? '',
            $entry['ip'] ?? '',
            $entry['user_agent'] ?? '',
            $entry['created_at'] ?? date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array{action?:string,actor?:string,from?:string,to?:string} $filters
     * @return array<int,array<string,mixed>>
     */
    public function search(array $filters = [], int $limit = 100, int $offset = 0): array
    {
        [$where, $params] = $this->buildWhere($filters);
        $sql = 'SELECT * FROM `audit_log` ' . $where . ' ORDER BY `id` DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array{action?:string,actor?:string,from?:string,to?:string} $filters */
    public function count(array $filters = []): int
    {
        [$where, $params] = $this->buildWhere($filters);
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM `audit_log` ' . $where);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /** @return array{0:string,1:array<int,mixed>} */
    private function buildWhere(array $filters): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['action'])) {
            $where[] = '`action` = ?';
            $params[] = $filters['action'];
        }
        if (!empty($filters['actor'])) {
            $where[] = '`actor_id` = ?';
            $params[] = $filters['actor'];
        }
        if (!empty($filters['from'])) {
            $where[] = '`created_at` >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = '`created_at` <= ?';
            $params[] = $filters['to'];
        }
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }
}
