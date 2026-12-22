<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\FileRepository;
use App\Support\Crypto;

/**
 * 服务端搜索（P3 F-05 / F-10）
 * 支持文件名、类型分组/扩展名、标签、时间区间、大小区间（MB）与分页。
 */
final class SearchService
{
    public const PER_PAGE = 20;
    public const TYPES = [
        'all' => '全部类型',
        'image' => '图片',
        'video' => '视频',
        'audio' => '音频',
        'doc' => '文档',
        'archive' => '压缩包',
        'other' => '其他',
    ];

    /**
     * @param array<string,mixed> $query
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,pages:int,filters:array<string,mixed>}
     */
    public static function searchOwned(string $uid, array $query): array
    {
        $filters = [
            'q' => mb_substr(trim((string)($query['q'] ?? '')), 0, 100),
            'type' => strtolower(trim((string)($query['type'] ?? 'all'))),
            'tag' => trim((string)($query['tag'] ?? '')),
            'date_from' => trim((string)($query['date_from'] ?? '')),
            'date_to' => trim((string)($query['date_to'] ?? '')),
            'size_min' => trim((string)($query['size_min'] ?? '')),
            'size_max' => trim((string)($query['size_max'] ?? '')),
        ];
        if (!isset(self::TYPES[$filters['type']])) {
            $filters['type'] = 'all';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['date_from'])) {
            $filters['date_from'] = '';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['date_to'])) {
            $filters['date_to'] = '';
        }
        if ($filters['size_min'] !== '' && (!is_numeric($filters['size_min']) || (float)$filters['size_min'] < 0)) {
            $filters['size_min'] = '';
        }
        if ($filters['size_max'] !== '' && (!is_numeric($filters['size_max']) || (float)$filters['size_max'] < 0)) {
            $filters['size_max'] = '';
        }
        if ($filters['tag'] !== '') {
            $norm = FileService::normalizeTags($filters['tag']);
            $filters['tag'] = $norm['ok'] ? $norm['tags'] : '';
            if (str_contains($filters['tag'], ',')) {
                $filters['tag'] = explode(',', $filters['tag'])[0];
            }
        }
        if ($filters['date_from'] !== '' && $filters['date_to'] !== '' && $filters['date_from'] > $filters['date_to']) {
            [$filters['date_from'], $filters['date_to']] = [$filters['date_to'], $filters['date_from']];
        }

        $page = max(1, (int)($query['page'] ?? 1));
        $perPage = self::PER_PAGE;
        $repo = new FileRepository();
        $total = $repo->countSearchOwned($uid, $filters);
        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $rows = $repo->searchOwned($uid, $filters, $perPage, ($page - 1) * $perPage);
        foreach ($rows as &$row) {
            $row['enc_id'] = Crypto::encodeId((string)$row['id']);
            $row['tag_list'] = $row['tags'] !== '' && $row['tags'] !== null ? explode(',', (string)$row['tags']) : [];
            $row['remark'] = (string)($row['remark'] ?? '');
            $row['starred'] = (int)($row['starred'] ?? 0);
        }
        unset($row);
        return [
            'items' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
            'filters' => $filters,
        ];
    }
}
