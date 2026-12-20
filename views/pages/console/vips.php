<?php
/** @var string $username @var string $vipTime @var bool $vipActive @var string $session_token_enc */
?>
        <div class="section-head"><span class="section-head__num">03 — 会员中心</span><h2>会员中心</h2><span class="section-head__note">MEMBERSHIP / 权益</span></div>
        <div class="ui-stack">
          <section class="dossier dossier--accent">
            <div class="dossier-sheet__head">
              <div>
                <span class="micro-label">MEMBER CARD / 借阅证</span>
                <h2 style="font-size:24px;margin-top:6px;display:flex;align-items:center;gap:12px"><span class="ui-avatar"><?= e(mb_substr($username, 0, 1, 'UTF-8')) ?></span><?= e($username) ?></h2>
              </div>
              <div class="seal seal--sm" aria-hidden="true"><?= $vipActive ? '有效' : '普通' ?></div>
            </div>
            <div class="stat-strip" style="margin-top:var(--space-5)">
              <div class="stat"><div class="stat__value" style="font-size:20px"><?= $vipActive ? 'VIP' : '标准' ?></div><div class="stat__label">当前身份</div></div>
              <div class="stat"><div class="stat__value" style="font-size:18px"><?= e($vipTime) ?></div><div class="stat__label">有效期至</div></div>
              <div class="stat"><div class="stat__value">1.5×</div><div class="stat__label">会员流量系数</div></div>
            </div>
          </section>

          <section class="dossier">
            <div class="dossier-sheet__head"><div><span class="micro-label">PRIVILEGES / 权益</span><h2 style="font-size:20px;margin-top:6px">成为会员的好处</h2></div></div>
            <div class="benefits-container" style="margin-top:var(--space-5)">
              <article class="benefit-card"><span class="micro-label">01 / 取阅</span><h3 style="margin:8px 0">不限速下载</h3><p>更快的取阅速度，配合 1.5 倍下载流量。</p></article>
              <article class="benefit-card"><span class="micro-label">02 / 归档</span><h3 style="margin:8px 0">更大容量</h3><p>大额存储空间，手机与桌面同版互通。</p></article>
              <article class="benefit-card"><span class="micro-label">03 / 值守</span><h3 style="margin:8px 0">全天候协助</h3><p>遇到问题随时求助，人工指导不缺席。</p></article>
            </div>
          </section>

          <section class="ui-grid ui-grid--2">
            <div class="dossier dossier--accent">
              <span class="micro-label">REDEEM / 兑换</span><h2 style="font-size:20px;margin:8px 0 var(--space-4)">兑换码兑取会员</h2>
              <form id="redeem-form">
                <input type="text" id="redeem-code-cdk" placeholder="输入兑换码" required aria-label="兑换码">
                <button id="convertiblecdkgetsvip" type="button">兑换</button>
              </form>
            </div>
            <div class="dossier">
              <span class="micro-label">SUBSCRIBE / 续期</span><h2 style="font-size:20px;margin:8px 0 var(--space-4)">支付获取月会员</h2>
              <form method="post" action="/pay-api/yzf/epayapi.php" id="redeem-form-pay" class="ui-stack" style="gap:var(--space-3)">
                <?= csrf_field() ?>
                <input type="hidden" name="price" id="redeem-code-pay" value="25">
                <div class="ui-field"><label class="ui-field__label" for="redeem-contact">你的联系方式</label><input type="text" name="param" id="redeem-contact" placeholder="用于接收订单通知" required></div>
                <input type="hidden" name="rmoney" value="<?= e(date('YmdHis') . mt_rand(100, 999)) ?>">
                <input type="hidden" name="sname" value="会员天数订单Vx">
                <input type="hidden" name="wherefrompage" value="/console/vips.php">
                <input type="hidden" name="type" value="alipay">
                <input type="hidden" name="ifcheckwrite" value="w">
                <button type="submit" class="ui-btn">前往支付</button>
              </form>
            </div>
          </section>

          <div class="ui-alert ui-alert--warning">
            <div><strong>邀请回馈</strong><div class="ui-muted ui-text-sm" style="margin-top:4px">邀请新用户注册并成为会员，可获得相当于充值额 30% 的会员天数回馈。</div></div>
          </div>
        </div>
        <script>
          var _encok_tokens = <?= json_encode($session_token_enc, JSON_UNESCAPED_SLASHES) ?>;
          document.getElementById('convertiblecdkgetsvip').addEventListener('click', function() {
            const cdk = document.getElementById('redeem-code-cdk').value;
            if (cdk === '' || cdk === null) {
              Swal.fire({ title: '错误', text: '请输入有效的CDK代码。', icon: 'error' });
              return false;
            }
            const data = { cdk: cdk, token: _encok_tokens };
            fetch('/apicommand/cdk/', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify(data)
            }).then(response => response.json()).then(data => {
              if (data.success) {
                Swal.fire({ title: 'Success!', text: data.message, icon: 'success' });
              } else {
                Swal.fire({ title: 'Error', text: data.message, icon: 'error' });
              }
            }).catch(error => {
              Swal.fire({ title: 'Error', text: error.message, icon: 'error' });
            });
          });
        </script>
