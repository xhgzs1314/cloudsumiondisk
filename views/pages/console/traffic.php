<?php
/** @var float $capacity @var float $capacityed @var float $rate @var float $rated @var float $pctCapacity @var float $pctRate */
?>
        <div class="section-head"><span class="section-head__num">04 — 容量与流量</span><h2>容量与流量</h2><span class="section-head__note">LEDGER / 用量</span></div>
        <div class="ui-stack">
          <section class="stat-strip">
            <div class="stat"><div class="stat__value"><?= e((string)$capacityed) ?> GB</div><div class="stat__label">已用容量</div><div class="stat__sub">总额 <?= e((string)$capacity) ?> GB</div></div>
            <div class="stat"><div class="stat__value"><?= e((string)$rated) ?> GB</div><div class="stat__label">已用流量</div><div class="stat__sub">总额 <?= e((string)$rate) ?> GB</div></div>
            <div class="stat"><div class="stat__value"><?= e((string)$pctCapacity) ?>%</div><div class="stat__label">容量占用</div></div>
            <div class="stat"><div class="stat__value"><?= e((string)$pctRate) ?>%</div><div class="stat__label">流量占用</div></div>
          </section>
          <section class="dossier dossier--accent ui-stack">
            <div class="measure">
              <div class="measure__item">
                <div class="measure__top"><span>存储容量</span><span class="micro-label">CAPACITY</span></div>
                <div class="measure__value" style="margin:6px 0 12px"><?= e((string)$capacityed) ?> / <?= e((string)$capacity) ?> GB</div>
                <div class="ui-progress"><span id="progressBar_haveused" style="width:<?= e((string)$pctCapacity) ?>%"></span></div>
              </div>
              <div class="measure__item">
                <div class="measure__top"><span>下载流量</span><span class="micro-label">TRAFFIC</span></div>
                <div class="measure__value" style="margin:6px 0 12px"><?= e((string)$rated) ?> / <?= e((string)$rate) ?> GB</div>
                <div class="ui-progress"><span style="width:<?= e((string)$pctRate) ?>%"></span></div>
              </div>
            </div>
          </section>
          <section class="announcement-board">
            <div class="announcement-board__header">计费与安全说明 / NOTES</div>
            <div class="announcement-board__content">
              <ul class="announcement-list">
                <li><strong>存储容量</strong><div class="ui-muted ui-text-sm">指馆内文件的总大小。剩余容量小于待归档文件时无法上传。</div></li>
                <li><strong>下载流量</strong><div class="ui-muted ui-text-sm">每次取阅按文件大小计费，额度不足时无法下载。</div></li>
                <li><strong>安全提示</strong><div class="ui-muted ui-text-sm">建议定期更新密码，避免共用借阅凭证。</div></li>
              </ul>
            </div>
          </section>
        </div>
