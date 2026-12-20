<?php
/** @var int $fileCount @var int $dirCount @var float $usedGb @var bool $vipActive */
?>
        <div class="section-head"><span class="section-head__num">00 — 概览</span><h2>工作台</h2><span class="section-head__note">WELCOME BACK</span></div>
        <div class="ui-stack">
          <section class="dossier dossier--accent">
            <div class="dossier-sheet__head">
              <div><span class="micro-label">ARCHIVE HALL / 档案室</span><h1 style="font-size:30px;margin-top:8px">欢迎回到档案室</h1><p class="ui-muted" style="margin-top:8px">从左侧选择一项工作，或把第一份文件归档进来。</p></div>
              <div class="seal" aria-hidden="true">在馆<br>OPEN</div>
            </div>
            <div class="ui-row" style="margin-top:var(--space-6)">
              <a class="ui-btn" href="/console/upload.php">归档文件</a>
              <a class="ui-btn ui-btn--ghost" href="/console/shares.php">管理交付</a>
              <a class="ui-btn ui-btn--soft" href="/main/index.php">查看公共档案室</a>
            </div>
          </section>

          <section class="stat-strip" aria-label="工作台统计">
            <div class="stat"><div class="stat__value"><?= (int)$fileCount ?></div><div class="stat__label">在册档案</div></div>
            <div class="stat"><div class="stat__value"><?= str_pad((string)$dirCount, 2, '0', STR_PAD_LEFT) ?></div><div class="stat__label">卷宗</div></div>
            <div class="stat"><div class="stat__value"><?= e(number_format((float)$usedGb, 2)) ?> GB</div><div class="stat__label">已归档容量</div></div>
            <div class="stat"><div class="stat__value"><?= $vipActive ? 'VIP' : '标准' ?></div><div class="stat__label">借阅身份</div></div>
          </section>

          <section class="dossier">
            <div class="dossier-sheet__head"><div><span class="micro-label">SHORTCUTS / 常用</span><h2 style="font-size:20px;margin-top:6px">从这里开始</h2></div></div>
            <div class="ui-grid ui-grid--3" style="margin-top:var(--space-5)">
              <a class="entry dossier" data-index="01" href="/console/upload.php"><h3>归档文件</h3><p>分片上传，目录整理。</p></a>
              <a class="entry dossier" data-index="02" href="/console/shares.php"><h3>设置交付</h3><p>凭证、公告与背景。</p></a>
              <a class="entry dossier" data-index="03" href="/console/trafficandmore.php"><h3>核对用量</h3><p>容量与流量一目了然。</p></a>
            </div>
          </section>

          <div class="ui-alert">
            <div><strong>馆内提示</strong><div class="ui-muted ui-text-sm" style="margin-top:4px">按 <kbd>/</kbd> 可在公共档案室检索清单；主题与语言可在页面右上角切换。</div></div>
          </div>
        </div>
