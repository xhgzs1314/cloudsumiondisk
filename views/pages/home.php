<?php
/** @var array<int,array<string,mixed>> $fileRows @var array<int,array<string,mixed>> $dirRows @var float $usedMb @var float $capacityMb @var float $usedPct */
function csd_size(mixed $mb): string
{
    $mb = (float)$mb;
    if ($mb >= 1024) {
        return number_format($mb / 1024, 1) . ' GB';
    }
    if ($mb >= 1) {
        return number_format($mb, 1) . ' MB';
    }
    return number_format(max($mb * 1024, 0), 0) . ' KB';
}
function csd_mark(string $name): array
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $map = [
        'pdf' => ['DOC', ''], 'doc' => ['DOC', ''], 'docx' => ['DOC', ''], 'txt' => ['TXT', ''], 'md' => ['TXT', ''],
        'xls' => ['XLS', ''], 'xlsx' => ['XLS', ''], 'jpg' => ['IMG', 'file-mark--image'], 'jpeg' => ['IMG', 'file-mark--image'],
        'png' => ['IMG', 'file-mark--image'], 'gif' => ['IMG', 'file-mark--image'], 'mp4' => ['VID', 'file-mark--video'],
        'mov' => ['VID', 'file-mark--video'], 'mp3' => ['AUD', 'file-mark--audio'], 'zip' => ['ARC', 'file-mark--archive'],
        'fig' => ['DSN', 'file-mark--archive'],
    ];
    return $map[$ext] ?? ['FILE', ''];
}
?>
  <main class="ui-main ui-container">
    <section class="ui-hero" style="padding-block:var(--space-8) var(--space-10)" aria-labelledby="hall-title">
      <div>
        <span class="eyebrow">ARCHIVE HALL / 档案室</span>
        <h1 class="display-title" id="hall-title">档案室</h1>
        <p class="lede">在册文件按时间排列，卷宗按名称索引。按 <kbd>/</kbd> 可直接检索清单，按 <kbd>Esc</kbd> 关闭弹窗。</p>
      </div>
      <div class="dossier dossier--accent" style="padding:var(--space-5)">
        <div class="measure__top"><span>本馆容量</span><span class="micro-label">QUOTA</span></div>
        <div style="display:flex;align-items:baseline;gap:12px;margin:8px 0 14px">
          <span class="measure__value" style="font-size:28px"><?= e(csd_size($usedMb)) ?></span>
          <span class="ui-muted ui-text-sm">/ 20 GB</span>
        </div>
        <div class="ui-progress"><span style="width:<?= e((string)$usedPct) ?>%"></span></div>
        <div class="measure__top" style="margin-top:8px"><span>已用 <?= e((string)$usedPct) ?>%</span><span>剩余 <?= e(csd_size($capacityMb - $usedMb)) ?></span></div>
      </div>
    </section>

    <section class="stat-strip" aria-label="档案统计">
      <div class="stat"><div class="stat__value"><?= count($fileRows) ?></div><div class="stat__label">在册文件</div><div class="stat__sub">全部可读</div></div>
      <div class="stat"><div class="stat__value"><?= count($dirRows) ?></div><div class="stat__label">卷宗</div><div class="stat__sub">项目 · 设计 · 影音 · 备份</div></div>
      <div class="stat"><div class="stat__value"><?= e(csd_size($usedMb)) ?></div><div class="stat__label">已归档容量</div><div class="stat__sub">云端镜像</div></div>
      <div class="stat"><div class="stat__value"><?= e($remainingText ?? '登录查看') ?></div><div class="stat__label">剩余流量</div><div class="stat__sub">当前账户额度</div></div>
    </section>

    <div class="ui-tabs" role="tablist" aria-label="档案室分区" style="margin-top:var(--space-10)">
      <button class="ui-tab active" type="button" role="tab" aria-selected="true" aria-controls="filessee" data-target="filessee">在册文件</button>
      <button class="ui-tab" type="button" role="tab" aria-selected="false" aria-controls="document" data-target="document">卷宗索引</button>
      <button class="ui-tab" type="button" role="tab" aria-selected="false" aria-controls="home-list" data-target="home-list">接入说明</button>
    </div>

    <section class="ui-panel" id="filessee" role="tabpanel">
      <div class="ui-row--between" style="margin-bottom:var(--space-4)">
        <div>
          <ol class="ui-breadcrumb"><li>全部文件</li><li>在册清单</li></ol>
          <span class="micro-label">LATEST FIRST / 最近更新在前</span>
        </div>
        <div class="ui-row">
          <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" id="zip-scan-btn">扫描压缩包</button>
          <a class="ui-btn ui-btn--sm" href="/console/upload.php">归档文件</a>
        </div>
      </div>

      <div class="ui-card ui-card--flush">
        <div class="ui-card__head">
          <div class="ui-row">
            <label class="ui-field__label" for="inputs_pwdfile2">检索清单</label>
            <input class="ui-field__control" style="width:min(320px,60vw)" id="inputs_pwdfile2" data-ui-search type="search" placeholder="输入文件名" aria-label="按文件名检索">
          </div>
          <span class="ui-badge" id="file-count">共 <?= count($fileRows) ?> 项</span>
        </div>
        <div class="ui-table-wrap" style="border:0;border-radius:0">
          <table class="ui-table">
            <thead><tr>
              <th scope="col">档案名称</th><th scope="col">归档时间</th><th scope="col">体积</th><th scope="col">调阅</th><th scope="col">操作</th>
            </tr></thead>
            <tbody id="fileInfoBody2">
              <?php if (!empty($dbError)): ?>
                <tr class="ui-table__empty"><td colspan="5"><div class="ui-state">
                  <div class="ui-state__icon" aria-hidden="true">!</div>
                  <div class="ui-state__title">索引暂时不可用</div>
                  <div class="ui-state__desc"><?= e($dbError) ?></div>
                  <button class="ui-btn ui-btn--ghost ui-btn--sm" type="button" onclick="location.reload()">重新读取</button>
                </div></td></tr>
              <?php elseif (empty($fileRows)): ?>
                <tr class="ui-table__empty"><td colspan="5"><div class="ui-state">
                  <div class="ui-state__icon" aria-hidden="true">↑</div>
                  <div class="ui-state__title">档案室还空着</div>
                  <div class="ui-state__desc">归档第一份文件，卷宗从这里开始。</div>
                  <a class="ui-btn ui-btn--sm" href="/console/upload.php">归档第一份文件</a>
                </div></td></tr>
              <?php else: ?>
                <?php foreach ($fileRows as $row): ?>
                  <?php $mark = csd_mark((string)$row['names']); ?>
                  <tr>
                    <td>
                      <div class="file-cell">
                        <span class="file-mark <?= e($mark[1]) ?>" aria-hidden="true"><?= e($mark[0]) ?></span>
                        <div class="file-cell__body">
                          <div class="file-cell__name ui-truncate" title="<?= e($row['names']) ?>"><?= e($row['names']) ?></div>
                          <div class="file-cell__meta">编号 <?= e($row['enc_id']) ?> · <?= e($row['froms'] ?? 'local') ?></div>
                        </div>
                      </div>
                    </td>
                    <td class="ui-muted ui-text-sm ui-nowrap"><?= e($row['timei']) ?></td>
                    <td class="ui-nowrap"><?= e(csd_size($row['sizes'])) ?></td>
                    <td class="ui-muted ui-text-sm"><?= (int)($row['numd'] ?? 0) ?> 次</td>
                    <td><button class="ui-btn ui-btn--soft ui-btn--sm download-btn-tbody" type="button" data-fileid="<?= e($row['enc_id']) ?>" data-name="<?= e($row['names']) ?>">取阅</button></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <section class="ui-panel" id="document" role="tabpanel" hidden>
      <div class="section-head"><span class="section-head__num">02 — 归档结构</span><h2>卷宗索引</h2></div>
      <div class="ui-grid ui-grid--2">
        <?php if (empty($dirRows)): ?>
          <div class="dossier"><div class="ui-state"><div class="ui-state__title">暂无卷宗</div><div class="ui-state__desc">在控制台新建目录后可在此索引。</div></div></div>
        <?php else: ?>
          <?php foreach ($dirRows as $i => $d): ?>
            <article class="entry dossier" data-index="<?= str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) ?>">
              <h3><?= e($d['names']) ?></h3>
              <p>建立于 <?= e($d['timei']) ?> · 根目录 /</p>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="ui-panel" id="home-list" role="tabpanel" hidden>
      <div class="section-head"><span class="section-head__num">03 — 接入说明</span><h2>通过 API 取阅</h2></div>
      <div class="dossier ui-stack">
        <p class="ui-muted">以 GET 请求携带 domain、fileid 与 pwd，即可取回文件数据流。请妥善保管档案编号与提取码。</p>
        <div class="dossier" style="background:var(--surface-2)">
          <pre style="margin:0;overflow:auto"><code id="code-block">import requests

def retrieve(file_id, pwd, save_path):
    url = f"https://your-domain/files/?{file_id}&amp;pwd={pwd}"
    with requests.get(url, stream=True) as response:
        response.raise_for_status()
        with open(save_path, "wb") as f:
            for chunk in response.iter_content(8192):
                f.write(chunk)</code></pre>
        </div>
        <div class="ui-row">
          <button class="ui-btn ui-btn--sm" type="button" data-copy-btn>复制示例</button>
          <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/api-docs.php">完整 API 文档</a>
          <span class="ui-muted ui-text-sm">按 <kbd>/</kbd> 检索清单，<kbd>Esc</kbd> 关闭弹窗。</span>
        </div>
      </div>
    </section>
  </main>
  <script src="/ast/js-zip/jszip.js" defer></script>
  <script src="/ast/clouddex.js" defer></script>
  <script>
    document.getElementById('zip-scan-btn').addEventListener('click', function () {
      var input = document.createElement('input');
      input.type = 'file'; input.accept = '.zip,application/zip'; input.hidden = true;
      input.addEventListener('change', function () {
        var file = input.files[0]; if (!file) return;
        var reader = new FileReader();
        reader.onload = function (e) {
          if (!window.JSZip) { UI.toast('压缩包解析组件未加载', 'error'); return; }
          JSZip.loadAsync(e.target.result).then(function (zip) {
            var names = []; zip.forEach(function (path) { names.push(path); });
            UI.toast(names.length ? ('共 ' + names.length + ' 个条目') : '压缩包为空', 'success');
          }).catch(function () { UI.toast('无法读取该压缩包', 'error'); });
        };
        reader.readAsArrayBuffer(file);
      });
      document.body.appendChild(input); input.click(); input.remove();
    });
    document.querySelectorAll('[data-copy-btn]').forEach(function (button) {
      button.addEventListener('click', function () {
        var code = document.getElementById('code-block').textContent;
        if (navigator.clipboard) navigator.clipboard.writeText(code).then(function () { UI.toast('已复制', 'success'); });
        else UI.toast('当前浏览器不支持自动复制', 'warning');
      });
    });
  </script>
