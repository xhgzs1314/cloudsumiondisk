<?php
/** @var array{expression:string,result:int,sig:string} $challenge @var string $error */
?>
  <main class="ui-main ui-container">
    <section class="ui-hero" id="ledger" aria-labelledby="hero-title">
      <div>
        <span class="eyebrow">ARCHIVE NO. 001 / 云端档案局</span>
        <h1 class="display-title" id="hero-title">重要的东西，<br>值得一个<em>不会弄丢</em>的地方。</h1>
        <p class="lede">我们把上传、归档、流转与交付收进同一间档案室。容量与流量有据可查，提取码交给该拿到的人，分享空间保留你自己的公告与印记。</p>
        <div class="ui-row" style="margin-top:var(--space-8)">
          <button class="ui-btn" type="button" id="startnowuse">领取入馆凭证</button>
          <a class="ui-btn ui-btn--ghost" href="#practice">查看归档方式</a>
        </div>
        <p class="ui-text-xs ui-muted" style="margin-top:var(--space-4)">无需安装客户端 · 浏览器即可入馆 · 手机与桌面同版</p>
      </div>

      <div class="ui-hero__art">
        <div class="dossier-sheet">
          <div class="dossier-sheet__head">
            <div>
              <span class="micro-label">INVENTORY / 在册清单</span>
              <h2 style="font-size:20px;margin-top:6px">云岚档案 · 第 26 卷</h2>
            </div>
            <div class="seal" aria-hidden="true">已归档<br>ARCHIVED</div>
          </div>
          <div class="dossier-sheet__rows">
            <div class="dossier-sheet__row"><span>01</span><span>年度汇编.pdf</span><span>4.8 MB</span></div>
            <div class="dossier-sheet__row"><span>02</span><span>产品界面稿_v12.fig</span><span>26.4 MB</span></div>
            <div class="dossier-sheet__row"><span>03</span><span>需求访谈纪要.docx</span><span>1.2 MB</span></div>
            <div class="dossier-sheet__row"><span>04</span><span>备份_2026Q4.zip</span><span>3.1 GB</span></div>
            <div class="dossier-sheet__row"><span>05</span><span>清晨的海边.JPG</span><span>6.7 MB</span></div>
          </div>
          <div class="dossier-sheet__foot">
            <div><span class="micro-label">REFERENCE</span><div class="barcode" aria-hidden="true"></div></div>
            <span class="micro-label">FILED 2026.12</span>
          </div>
        </div>
      </div>
    </section>

    <section class="stat-strip" aria-label="档案局概览">
      <div class="stat"><div class="stat__value">14</div><div class="stat__label">在册档案</div><div class="stat__sub">持续增补中</div></div>
      <div class="stat"><div class="stat__value">04</div><div class="stat__label">分类卷宗</div><div class="stat__sub">项目 · 设计 · 影音 · 备份</div></div>
      <div class="stat"><div class="stat__value">7×24</div><div class="stat__label">值守时间</div><div class="stat__sub">随时取阅</div></div>
      <div class="stat"><div class="stat__value">1:1</div><div class="stat__label">云端镜像</div><div class="stat__sub">本地与对象存储</div></div>
    </section>

    <section class="ui-section" id="practice" style="margin-top:var(--space-16)" aria-labelledby="practice-title">
      <div class="section-head">
        <span class="section-head__num">01 — 03</span>
        <h2 id="practice-title">归档方式</h2>
        <span class="section-head__note">PROCEDURE / 标准流程</span>
      </div>
      <div class="ui-grid ui-grid--3">
        <article class="entry dossier" data-index="01">
          <div class="ui-feature__icon" aria-hidden="true">↑</div>
          <h3>归档</h3>
          <p>分片上传与断点续传，大文件也能稳稳落下。目录按卷宗整理，名称即索引。</p>
        </article>
        <article class="entry dossier" data-index="02">
          <div class="ui-feature__icon" aria-hidden="true">↔</div>
          <h3>流转</h3>
          <p>容量、流量与下载次数在同一面板里对账。限速档位清楚标明，不做暗账。</p>
        </article>
        <article class="entry dossier" data-index="03">
          <div class="ui-feature__icon" aria-hidden="true">↗</div>
          <h3>交付</h3>
          <p>提取码、访问码与专属分享空间。公告、背景与落款都由你决定。</p>
        </article>
      </div>
    </section>

    <section class="ui-section" aria-labelledby="ledger-title">
      <div class="section-head">
        <span class="section-head__num">02 — 03</span>
        <h2 id="ledger-title">为什么是档案局，而不是又一个网盘</h2>
      </div>
      <div class="ui-grid ui-grid--2">
        <div class="dossier dossier--accent">
          <span class="micro-label">PRINCIPLE / 其一</span>
          <h3 style="margin:8px 0 10px">先有秩序，再有容量</h3>
          <p class="ui-muted">编号、卷宗、清单，让找东西这件事不需要靠记忆。每一个条目都有可追溯的时间与去处。</p>
        </div>
        <div class="dossier dossier--accent">
          <span class="micro-label">PRINCIPLE / 其二</span>
          <h3 style="margin:8px 0 10px">分享是一种交付，不是一条链接</h3>
          <p class="ui-muted">访问凭证、公告、印记与背景共同构成一次完整的交付，对方知道这份东西来自谁。</p>
        </div>
      </div>
    </section>

    <section class="ui-cta ui-section" id="access" aria-labelledby="cta-title">
      <span class="eyebrow" style="color:var(--accent)">ADMISSION / 入馆</span>
      <h2 id="cta-title">档案室已经开门</h2>
      <p>完成一次简单校验即可进入。你的卷宗从第一份文件开始建立。</p>
      <button class="ui-btn" type="button" id="startnowuse2">领取入馆凭证</button>
    </section>

    <section class="dossier ui-section" id="auth-gate" hidden aria-labelledby="gate-title">
      <div class="dossier-sheet__head">
        <div>
          <span class="micro-label">ADMISSION CHECK / 入馆校验</span>
          <h2 id="gate-title" style="font-size:20px;margin-top:6px">计算下列算式的结果</h2>
        </div>
        <div class="seal seal--sm" aria-hidden="true">校验</div>
      </div>
      <form method="POST" class="ui-form" id="auth-form" action="/" style="margin-top:var(--space-5)">
        <div class="ui-field">
          <label class="ui-field__label" for="auth_code_robot_x">计算结果（取整数）<span class="ui-field__required">*</span></label>
          <input class="ui-field__control" type="text" id="auth_code_robot_x" name="auth_code_robot_x" inputmode="numeric" autocomplete="off" required>
          <div class="ui-field__error" id="auth-error" role="alert"><?= e($error ?? '') ?></div>
        </div>
        <p class="dossier" style="font-family:var(--font-display);font-size:22px;text-align:center;padding:var(--space-4);margin-bottom:var(--space-4);background:var(--surface-2)"><?= e($challenge['expression']) ?> = ?</p>
        <input type="hidden" name="auth_code_expression_robot_x" value="<?= e($challenge['expression']) ?>">
        <input type="hidden" name="auth_code_signature" value="<?= e($challenge['sig']) ?>">
        <button class="ui-btn ui-btn--block" type="submit">确认入馆</button>
      </form>
    </section>
  </main>
  <script>
    document.querySelectorAll('#startnowuse, #startnowuse2').forEach(function (button) {
      button.addEventListener('click', function () {
        var gate = document.getElementById('auth-gate');
        gate.hidden = false;
        gate.scrollIntoView({ behavior: 'smooth', block: 'center' });
        document.getElementById('auth_code_robot_x').focus();
      });
    });
    <?php if (!empty($error)): ?>
    document.getElementById('auth-gate').hidden = false;
    <?php endif; ?>
    document.getElementById('auth-form').addEventListener('submit', function (e) {
      var value = document.getElementById('auth_code_robot_x').value.trim();
      if (!/^-?\d+$/.test(value)) {
        e.preventDefault();
        UI.fieldError(document.getElementById('auth_code_robot_x'), '请输入整数结果');
      }
    });
  </script>
