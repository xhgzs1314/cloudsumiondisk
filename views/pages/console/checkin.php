<?php /** @var string $session_token_enc */ ?>
        <div class="section-head"><span class="section-head__num">05 — 每日签到</span><h2>每日签到</h2><span class="section-head__note">DAILY / CHECK-IN</span></div>
        <div class="ui-stack">
          <section class="dossier dossier--accent">
            <div class="dossier-sheet__head">
              <div><span class="micro-label">DAILY RECORD / 今日记录</span><h2 style="font-size:22px;margin-top:6px">领取今日额度</h2></div>
              <div class="seal seal--sm" aria-hidden="true">签到</div>
            </div>
            <p class="ui-muted" id="current-time" style="margin-top:var(--space-4)"></p>
            <div class="ui-row" style="margin-top:var(--space-4)"><button class="ui-btn" type="button" onclick="handlesignin()">签到</button><span class="ui-muted ui-text-sm">每日一次，零点重置。</span></div>
          </section>
          <section class="dossier">
            <div class="dossier-sheet__head"><div><span class="micro-label">RULES / 补充说明</span><h2 style="font-size:20px;margin-top:6px">签到规则</h2></div></div>
            <ul class="announcement-list" style="margin-top:var(--space-4)">
              <li>每日仅可签到一次，下一次签到时间为 24:00 后。</li>
              <li>每次签到随机奖励下载流量或存储容量。</li>
              <li>不支持补签与续签。</li>
              <li>需要更多额度可前往会员中心续期或购买套餐。</li>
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
              if (data.success) Swal.fire('签到成功', data.message, 'success');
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
