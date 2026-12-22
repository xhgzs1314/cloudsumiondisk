<?php
/** @var array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,pages:int,filters:array<string,mixed>} $result @var array<string,string> $types @var array<string,mixed> $queryParams */
$f = $result['filters'];
$items = $result['items'];
$baseQuery = [
    'q' => $f['q'],
    'type' => $f['type'],
    'tag' => $f['tag'],
    'date_from' => $f['date_from'],
    'date_to' => $f['date_to'],
    'size_min' => $f['size_min'],
    'size_max' => $f['size_max'],
];
$baseQuery = array_filter($baseQuery, static fn ($v): bool => $v !== '' && $v !== null && $v !== 'all');
$previewExts = array_merge(\App\Services\PreviewService::IMAGE_EXT, \App\Services\PreviewService::VIDEO_EXT, \App\Services\PreviewService::TEXT_EXT);
function csd_search_size(mixed $mb): string
{
    $mb = (float)$mb;
    if ($mb >= 1024) {
        return number_format($mb / 1024, 2) . ' GB';
    }
    if ($mb >= 1) {
        return number_format($mb, 2) . ' MB';
    }
    return number_format(max($mb * 1024, 0), 0) . ' KB';
}
$pageLink = static function (int $page) use ($baseQuery): string {
    $q = $baseQuery;
    if ($page > 1) {
        $q['page'] = $page;
    }
    return '/console/search.php' . ($q ? '?' . http_build_query($q) : '');
};
?>
        <div class="section-head"><span class="section-head__num">03 — 全文检索</span><h2>全文检索</h2><span class="section-head__note">SEARCH / FILES</span></div>
        <section class="dossier dossier--accent">
          <form class="ui-form" method="get" action="/console/search.php" role="search" aria-label="文件检索条件">
            <div class="ui-form-grid">
              <div class="ui-field">
                <label class="ui-field__label" for="search-q">文件名</label>
                <input class="ui-field__control" id="search-q" name="q" type="search" value="<?= e($f['q']) ?>" placeholder="输入文件名关键字" data-ui-search aria-label="文件名关键字">
              </div>
              <div class="ui-field">
                <label class="ui-field__label" for="search-type">文件类型</label>
                <select class="ui-field__control" id="search-type" name="type">
                  <?php foreach ($types as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $f['type'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="ui-field">
                <label class="ui-field__label" for="search-tag">标签</label>
                <input class="ui-field__control" id="search-tag" name="tag" type="text" value="<?= e($f['tag']) ?>" placeholder="例如：合同">
              </div>
              <div class="ui-field">
                <label class="ui-field__label" for="search-date-from">归档开始日期</label>
                <input class="ui-field__control" id="search-date-from" name="date_from" type="date" value="<?= e($f['date_from']) ?>">
              </div>
              <div class="ui-field">
                <label class="ui-field__label" for="search-date-to">归档结束日期</label>
                <input class="ui-field__control" id="search-date-to" name="date_to" type="date" value="<?= e($f['date_to']) ?>">
              </div>
              <div class="ui-field">
                <label class="ui-field__label" for="search-size-min">最小大小（MB）</label>
                <input class="ui-field__control" id="search-size-min" name="size_min" type="number" min="0" step="0.01" value="<?= e($f['size_min']) ?>" placeholder="0">
              </div>
              <div class="ui-field">
                <label class="ui-field__label" for="search-size-max">最大大小（MB）</label>
                <input class="ui-field__control" id="search-size-max" name="size_max" type="number" min="0" step="0.01" value="<?= e($f['size_max']) ?>" placeholder="不限">
              </div>
            </div>
            <div class="ui-row" style="margin-top:var(--space-4)">
              <button class="ui-btn" type="submit">检索</button>
              <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/console/search.php">清空条件</a>
              <span class="ui-muted ui-text-sm">按 <kbd>/</kbd> 可快速聚焦检索框，每页显示 <?= (int)$result['per_page'] ?> 项。</span>
            </div>
          </form>
        </section>

        <section class="dossier" style="margin-top:var(--space-6)">
          <div class="ui-row--between">
            <div><span class="micro-label">RESULTS / 检索结果</span><h2 style="font-size:20px;margin-top:6px">命中 <?= (int)$result['total'] ?> 项</h2></div>
            <span class="ui-badge">第 <?= (int)$result['page'] ?> / <?= (int)$result['pages'] ?> 页</span>
          </div>
          <?php if (empty($items)): ?>
            <div class="ui-state" style="margin-top:var(--space-5)">
              <div class="ui-state__icon" aria-hidden="true">?</div>
              <div class="ui-state__title">没有匹配的档案</div>
              <div class="ui-state__desc">尝试缩短关键字、放宽时间或大小范围，或清空标签条件。</div>
              <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/console/upload.php">返回文件管理</a>
            </div>
          <?php else: ?>
            <div class="ui-table-wrap" style="margin-top:var(--space-4)">
              <table class="ui-table">
                <thead><tr><th scope="col">档案名称</th><th scope="col">标签</th><th scope="col">体积</th><th scope="col">归档时间</th><th scope="col">操作</th></tr></thead>
                <tbody>
                  <?php foreach ($items as $item): $ext = strtolower(pathinfo((string)$item['names'], PATHINFO_EXTENSION)); ?>
                    <tr>
                      <td>
                        <div class="file-cell">
                          <span class="file-mark" aria-hidden="true"><?= e(strtoupper(substr($ext !== '' ? $ext : 'FILE', 0, 3))) ?></span>
                          <div class="file-cell__body">
                            <div class="file-cell__name ui-truncate" title="<?= e($item['names']) ?>"><?= (int)($item['starred'] ?? 0) === 1 ? '<span class="p3-star-mark" aria-label="已加星标">★</span> ' : '' ?><?= e($item['names']) ?></div>
                            <div class="file-cell__meta">编号 <?= e($item['enc_id']) ?> · 目录 <?= e($item['isdic'] ?? '/') ?></div>
                            <?php if (($item['remark'] ?? '') !== ''): ?><div class="file-cell__meta p3-remark">备注：<?= e($item['remark']) ?></div><?php endif; ?>
                          </div>
                        </div>
                      </td>
                      <td>
                        <?php if (!empty($item['tag_list'])): ?>
                          <span class="p3-tags"><?php foreach ($item['tag_list'] as $tag): ?><span class="p3-tag"><?= e($tag) ?></span><?php endforeach; ?></span>
                        <?php else: ?>
                          <span class="ui-muted ui-text-xs">—</span>
                        <?php endif; ?>
                      </td>
                      <td class="ui-nowrap"><?= e(csd_search_size($item['sizes'])) ?></td>
                      <td class="ui-muted ui-text-sm ui-nowrap"><?= e($item['timei']) ?></td>
                      <td>
                        <?php if (in_array($ext, $previewExts, true)): ?>
                          <button class="ui-btn ui-btn--soft ui-btn--sm" type="button" data-preview-file data-preview-url="/files/preview.php?id=<?= e(rawurlencode((string)$item['enc_id'])) ?>" data-ext="<?= e($ext) ?>" data-name="<?= e($item['names']) ?>" aria-label="预览文件">预览</button>
                        <?php else: ?>
                          <span class="ui-muted ui-text-xs">仅下载</span>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php if ((int)$result['pages'] > 1): ?>
              <nav class="p3-pagination" aria-label="分页导航">
                <?php if ((int)$result['page'] > 1): ?>
                  <a class="ui-btn ui-btn--ghost ui-btn--sm" href="<?= e($pageLink((int)$result['page'] - 1)) ?>">上一页</a>
                <?php endif; ?>
                <?php for ($p = max(1, (int)$result['page'] - 2); $p <= min((int)$result['pages'], (int)$result['page'] + 2); $p++): ?>
                  <a class="ui-btn ui-btn--sm<?= $p === (int)$result['page'] ? '' : ' ui-btn--ghost' ?>" href="<?= e($pageLink($p)) ?>"<?= $p === (int)$result['page'] ? ' aria-current="page"' : '' ?>><?= $p ?></a>
                <?php endfor; ?>
                <?php if ((int)$result['page'] < (int)$result['pages']): ?>
                  <a class="ui-btn ui-btn--ghost ui-btn--sm" href="<?= e($pageLink((int)$result['page'] + 1)) ?>">下一页</a>
                <?php endif; ?>
              </nav>
            <?php endif; ?>
          <?php endif; ?>
        </section>
