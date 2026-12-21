<?php
/** @var string $readme @var int $userCount @var int $fileCount @var int $dirCount @var int $cdkCount */
?>
<div class="section-head"><span class="section-head__num">01 — 馆长工作台</span><h2>后台首页</h2><span class="section-head__note">CURATOR DESK</span></div>
<div class="ui-stack">
  <section class="dossier dossier--accent">
    <div class="dossier-sheet__head">
      <div><span class="micro-label">OVERVIEW / 概览</span><h1 style="font-size:28px;margin-top:8px">档案局运行正常</h1><p class="ui-muted" style="margin-top:8px">用户、卷宗、兑换码与订单均可从此台面管理。</p></div>
      <div class="seal" aria-hidden="true">在馆<br>ONLINE</div>
    </div>
  </section>
  <section class="stat-strip">
    <div class="stat"><div class="stat__value"><?= str_pad((string)$userCount, 2, '0', STR_PAD_LEFT) ?></div><div class="stat__label">在册用户</div></div>
    <div class="stat"><div class="stat__value"><?= (int)$fileCount ?></div><div class="stat__label">文件条目</div></div>
    <div class="stat"><div class="stat__value"><?= str_pad((string)$dirCount, 2, '0', STR_PAD_LEFT) ?></div><div class="stat__label">卷宗</div></div>
    <div class="stat"><div class="stat__value"><?= str_pad((string)$cdkCount, 2, '0', STR_PAD_LEFT) ?></div><div class="stat__label">兑换码</div></div>
  </section>
  <section class="dossier">
    <div class="dossier-sheet__head"><div><span class="micro-label">CATALOG / 目录</span><h2 style="font-size:20px;margin-top:6px">管理入口</h2></div></div>
    <div class="ui-grid ui-grid--3" style="margin-top:var(--space-5)">
      <a class="entry dossier" data-index="01" href="pzsetting.php?s=mail"><h3>配置文件</h3><p>邮箱、Redis、对象存储与限流。</p></a>
      <a class="entry dossier" data-index="02" href="file.php?s=allfiles"><h3>文件管理</h3><p>条目总览与举报处理。</p></a>
      <a class="entry dossier" data-index="03" href="alluser.php?s=allusers"><h3>用户管理</h3><p>账号、配额与身份。</p></a>
      <a class="entry dossier" data-index="04" href="cdk.php?s=allcdk"><h3>兑换码</h3><p>生成与核销记录。</p></a>
      <a class="entry dossier" data-index="05" href="pay.php?s=order"><h3>支付订单</h3><p>订单与支付通道配置。</p></a>
      <a class="entry dossier" data-index="06" href="cdxl.php"><h3>个人信息</h3><p>馆长署名与联系方式。</p></a>
      <a class="entry dossier" data-index="07" href="monitor.php"><h3>运行监控</h3><p>PHP 错误、5xx、队列积压与支付通知失败告警。</p></a>
    </div>
  </section>
  <section class="dossier">
    <div class="dossier-sheet__head"><div><span class="micro-label">RELEASE NOTES / 版本说明</span><h2 style="font-size:20px;margin-top:6px">程序·公告</h2></div></div>
    <div id="markdown_content" class="panel-body ui-muted ui-text-sm" style="margin-top:var(--space-4)"><?= $readme ?></div>
  </section>
</div>
<script>
  document.addEventListener('DOMContentLoaded', function() {
    if (window.showdown) {
      const converter = new showdown.Converter();
      var el = document.getElementById('markdown_content');
      if (el) el.innerHTML = converter.makeHtml(el.innerHTML);
    }
  });
</script>
