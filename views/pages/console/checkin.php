<?php
/** @var string $session_token_enc @var float $rateBg @var float $ratedBg */
$remainingGb = max(0.0, (float)($rateBg ?? 0) - (float)($ratedBg ?? 0));
?>
        <div class="section-head"><span class="section-head__num">08 — 每日签到</span><h2>每日签到</h2><span class="section-head__note">DAILY / CHECK-IN</span></div>
        <div class="ui-stack">
          <section class="dossier dossier--accent">
            <div class="dossier-sheet__head">
              <div><span class="micro-label">DAILY RECORD / 今日记录</span><h2 style="font-size:22px;margin-top:6px">领取今日流量额度</h2></div>
              <div class="seal seal--sm" aria-hidden="true">签到</div>
            </div>
            <p class="ui-muted" id="current-time" style="margin-top:var(--space-4)"></p>
            <div class="stat-strip" style="margin-top:var(--space-4)">
              <div class="stat"><div class="stat__value"><?= e(number_format((float)($rateBg ?? 0), 2, '.', '')) ?> GB</div><div class="stat__label">下载流量总额度</div><div class="stat__sub">签到直接增加此额度</div></div>
              <div class="stat"><div class="stat__value"><?= e(number_format((float)($ratedBg ?? 0), 2, '.', '')) ?> GB</div><div class="stat__label">已用下载流量</div></div>
              <div class="stat"><div class="stat__value"><?= e($remainingGb >= 1 ? number_format($remainingGb, 2, '.', '') . ' GB' : number_format($remainingGb * 1024, 0) . ' MB') ?></div><div class="stat__label">剩余可用流量</div></div>
            </div>
            <div class="ui-row" style="margin-top:var(--space-4)"><button class="ui-btn" type="button" onclick="handlesignin()">签到</button><span class="ui-muted ui-text-sm">每日一次，零点重置；奖励 100–307 MB 下载流量额度。</span></div>
          </section>
          <section class="dossier">
            <div class="dossier-sheet__head"><div><span class="micro-label">RULES / 补充说明</span><h2 style="font-size:20px;margin-top:6px">签到规则</h2></div></div>
            <ul class="announcement-list" style="margin-top:var(--space-4)">
              <li>每日仅可签到一次，下一次签到时间为次日 00:00 后。</li>
              <li>每次签到随机奖励下载流量额度 100–307 MB（约 0.10–0.30 GB），直接计入“下载流量总额度”。</li>
              <li>单位统一按 1 GB = 1024 MB 计算并展示，签到结果与容量/流量页数值一致。</li>
              <li>不支持补签与续签；需要更多额度可前往会员中心续期或购买套餐。</li>
            </ul>
          </section>
        </div>
        <script>
          var _encok_tokens = <?= json_encode($session_token_enc, JSON_UNESCAPED_SLASHES) ?>;
          function updateTime() {
            const now = new Date();
            const el = document.getElementById('current-time');
            if (el) el.textContent = `当前时间：${now.toLocaleTimeString()}`;
          }
          setInterval(updateTime, 1000);
          updateTime();
          function handlesignin() { lunder_neworold_getprize(); }
          function qdlunder_api_get_fetch() {
            fetch('/apicommand/qdlunder/', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ token: _encok_tokens })
            }).then(response => {
              if (!response.ok) throw new Error('Network response was not ok');
              return response.json();
            }).then(data => {
              if (data.success) Swal.fire('签到成功', data.message, 'success').then(() => window.location.reload());
              else Swal.fire('签到失败', '签到失败：' + data.message, 'error');
            }).catch(() => {
              Swal.fire('网络错误', '无法连接到服务器，请稍后再试。', 'error');
            });
          }
          function lunder_neworold_getprize() {
            Swal.fire({
              title: '签到', text: '你确定要签到吗?', icon: 'question',
              showCancelButton: true, confirmButtonText: '是的，我要签到!', cancelButtonText: '算了，还是不签了'
            }).then((result) => {
              if (result.isConfirmed) qdlunder_api_get_fetch();
              else if (result.dismiss === Swal.DismissReason.cancel) Swal.fire('已取消', '你没有完成签到。', 'info');
            });
          }
        </script>
