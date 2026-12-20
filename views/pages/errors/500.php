  <main class="ui-main ui-container">
    <div class="auth-split">
      <aside class="auth-split__aside">
        <span class="eyebrow" style="color:var(--accent)">ERROR 500 / 故障</span>
        <h2>档案室正在<br>整理，请稍候。</h2>
        <p>本馆暂时无法完成你的请求，故障已被记录。请稍后重试；若持续出现，请联系管理员。</p>
      </aside>
      <div class="auth-split__panel">
        <div class="dossier dossier--accent" style="width:min(100%,420px)">
          <span class="micro-label">500 / SERVER ERROR</span>
          <h1 style="font-size:30px;margin:8px 0 10px">暂不可用</h1>
          <p class="ui-muted ui-text-sm" style="margin-bottom:var(--space-6)">我们已记录本次故障，请稍后重试。</p>
          <div class="ui-stack" style="gap:var(--space-3)">
            <a class="ui-btn ui-btn--block" href="/">返回首页</a>
            <button class="ui-btn ui-btn--ghost ui-btn--block" type="button" onclick="location.reload()">重试</button>
          </div>
        </div>
      </div>
    </div>
  </main>
