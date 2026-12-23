  <main class="ui-main ui-container ui-stack">
    <section class="ui-hero" style="padding-block:var(--space-8) var(--space-6)" aria-labelledby="mk-doc-title">
      <div>
        <span class="eyebrow">REFERENCE / 多匙接入</span>
        <h1 class="display-title" id="mk-doc-title">多匙（MultiKey V1）开发者接入指南</h1>
        <p class="lede">本指南面向需要在自身客户端中接入文件级「多匙」认证的开发者，完整说明双独立公钥模型、数据编码、公开派生规则、接口契约、证书格式、错误与重试、轮换撤销以及参考实现。接入成功后返回与现有下载租约首次签发一致的首包，后续下载、限速、流量计费、提取码与配额校验沿用平台既有链路。</p>
      </div>
      <div class="dossier dossier--accent" style="padding:var(--space-5)">
        <span class="micro-label">BASE URL / 基础地址</span>
        <div style="margin-top:8px;font-family:var(--font-mono);font-size:13px;word-break:break-all"><?= e((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?></div>
        <div class="ui-row" style="margin-top:var(--space-3);flex-wrap:wrap"><span class="ui-badge">A/B 双独立根</span><span class="ui-badge">Ed25519</span><span class="ui-badge">canonical JSON</span><span class="ui-badge">TTL 60s</span></div>
        <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)"><a href="/api-docs.php">返回 API 文档总览</a></p>
      </div>
    </section>

    <section class="dossier" id="mk-overview">
      <div class="section-head"><span class="section-head__num">01</span><h2>模型与职责</h2></div>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">多匙为单个文件定义一条由两半互不背书的公开谓词共同约束的接入关系 <code>P_A ∧ P_B</code>。A 半规则根由开发者在控制台为文件配置；B 半见证根由平台独立见证机制保管并现场签发票据；客户端持有渠道私钥并在每次认证时现场合成一次性证明。服务端仅公开验证两半关系并交付现有下载租约，不持有任何完整签发私钥。</p>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">元素</th><th scope="col">保管方</th><th scope="col">用途</th><th scope="col">是否公开</th></tr></thead>
          <tbody>
            <tr><td><code>pk_A</code>（A 半规则根公钥）</td><td>开发者配置到平台</td><td>验证 <code>A_attest</code>；派生公开算法族与 <code>rule_bits</code></td><td>公开（32 字节 Ed25519 公钥）</td></tr>
            <tr><td><code>sk_A</code>（A 半规则根私钥）</td><td>开发者离线保管</td><td>离线预签渠道证书 <code>A_attest</code>，不参与在线认证、不上传平台</td><td>永不公开</td></tr>
            <tr><td><code>pk_B</code>（B 半见证根公钥）</td><td>开发者配置到平台</td><td>验证现场签发票据 <code>B_token</code></td><td>公开（32 字节 Ed25519 公钥）</td></tr>
            <tr><td><code>sk_B</code>（B 半见证根私钥）</td><td>平台独立见证机制</td><td>现场签发一次性 <code>B_token</code></td><td>永不公开、不进入客户端</td></tr>
            <tr><td><code>pk_c</code> / <code>sk_c</code>（渠道密钥对）</td><td><code>sk_c</code> 随客户端分发；<code>pk_c</code> 写入证书</td><td>下载端现场签名 <code>proof</code>，证明持有渠道私钥</td><td><code>pk_c</code> 公开；<code>sk_c</code> 视作客户端秘密</td></tr>
          </tbody>
        </table>
      </div>
      <ul class="announcement-list" style="margin-top:var(--space-4)">
        <li>同一个 <code>pk_A</code> 可以对应多把独立渠道钥匙：每个渠道拥有独立的 <code>pk_c</code>/<code>sk_c</code> 与独立的 <code>A_attest</code>，可单独撤销且互不影响。</li>
        <li><code>pk_A</code> 与 <code>pk_B</code> 必须是两个不同的 Ed25519 公钥；它们不互相派生、不互相背书，分别验证各自谓词。</li>
        <li>A 半算法族、衍生位码、特征 <code>feat</code> 均为公开可推导规则，用于定义算法族结构与轮换后的可检验差异，不构成认证强度，不得作为安全边界。</li>
        <li>认证只解决「是否放行取得下载租约」。文件字节交付、内容机密性、限速、计费与配额仍由既有下载链路负责。</li>
      </ul>
    </section>

    <section class="dossier" id="mk-encoding">
      <div class="section-head"><span class="section-head__num">02</span><h2>编码与 canonical JSON</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <h3 style="font-size:16px">字节编码</h3>
          <ul class="announcement-list">
            <li><code>base64url</code>：使用 URL 安全字母表 <code>A-Z a-z 0-9 - _</code>，<strong>不带填充字符</strong>，不接受空白与 <code>=</code>。</li>
            <li>Ed25519 公钥：32 字节原始公钥，base64url 编码后为 43 个字符。</li>
            <li>Ed25519 私钥：64 字节（前 32 字节种子、后 32 字节公钥）或 32 字节种子，base64url 编码；公钥必须与私钥匹配。</li>
            <li>Ed25519 签名：64 字节原始签名，base64url 编码后为 86 个字符。</li>
            <li>十六进制字段（<code>kid_a</code>、<code>kid_b</code>、<code>family</code>、<code>rule_bits</code>、<code>S</code>、<code>cert_id</code>、<code>feat</code>）均为小写十六进制。</li>
            <li>时间字段均为 Unix 秒级整数。渠道标识 <code>ch</code> 为 UTF-8 字符串，长度不超过 128 个字符；文件标识 <code>f</code> 为平台提供的加密文件编号，<code>file_id</code> 为平台内部原始文件标识。</li>
          </ul>
        </div>
        <div>
          <h3 style="font-size:16px">canonical JSON</h3>
          <p class="ui-muted ui-text-sm">所有需要签名的对象在序列化时使用下述确定性规则，签名与验签均基于 UTF-8 字节序列：</p>
          <ul class="announcement-list">
            <li>对象键按 Unicode 码点升序递归排序（ASCII 键区分大小写，大写字符排在小写字符之前，例如 <code>S</code> 排在 <code>ch</code> 之前）。</li>
            <li>数组保持原有顺序；字符串使用 JSON 标准转义，非 ASCII 字符与斜杠 <code>/</code> 不做额外转义。</li>
            <li>键与值之间使用 <code>:</code>，成员之间使用 <code>,</code>，不包含任何多余空白。</li>
            <li>整数按十进制数字输出，不添加小数点或前导零；不出现浮点数。</li>
          </ul>
          <pre style="margin-top:8px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>canonical({"b":1,"a":{"z":2,"y":3}}) = {"a":{"y":3,"z":2},"b":1}</code></pre>
        </div>
      </div>
    </section>

    <section class="dossier" id="mk-prepare">
      <div class="section-head"><span class="section-head__num">03</span><h2>接入准备</h2></div>
      <ol class="announcement-list" style="margin-top:var(--space-3)">
        <li>开发者离线生成 A 半规则根密钥对 <code>sk_A</code>/<code>pk_A</code>，并取得由平台提供的 B 半见证根公钥 <code>pk_B</code>。两半密钥必须分属不同保管域，<code>sk_A</code> 不得进入客户端或平台。</li>
        <li>在控制台「文件管理」的文件设置弹窗「接入策略」区块中填写 <code>pk_A</code> 与 <code>pk_B</code> 并保存。保存成功后状态栏显示 <code>file_id=...</code>、<code>kid_a=...</code>、<code>kid_b=...</code> 与 <code>family=...</code>，其中 <code>file_id</code> 是签发 <code>A_attest</code> 与计算算法族所需的原始文件标识；控制台列表或 <code>/apicommand/*</code> 返回的文件编号为加密编号 <code>f</code>，用于发起 challenge 与认证请求。</li>
        <li>为每个渠道生成一对独立的 Ed25519 密钥 <code>pk_c</code>/<code>sk_c</code>，并使用 <code>sk_A</code> 离线预签该渠道的 <code>A_attest</code>。证书不含任何会话量，可在有效期内重复使用，可随客户端发布。</li>
        <li>将 <code>A_attest</code>、<code>sk_c</code>、渠道标识 <code>ch</code> 与加密文件编号 <code>f</code> 配置到客户端。客户端运行时现场执行一次认证，取得租约首包后按既有租约协议下载。</li>
      </ol>
      <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)">部署提示：<code>sk_A</code>、<code>sk_B</code> 与渠道 <code>sk_c</code> 不得写入同一份产物、同一密钥库或同一进程；<code>pk_A</code>、<code>pk_B</code> 与客户端公钥材料不包含秘密。</p>
    </section>

    <section class="dossier" id="mk-derivation">
      <div class="section-head"><span class="section-head__num">04</span><h2>公开派生规则</h2></div>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">以下规则均为公开确定性算法，服务端与客户端必须逐字节一致。记号说明：<code>UTF8(x)</code> 表示字符串的 UTF-8 字节；<code>||</code> 表示字节拼接；<code>HEX(x)</code> 表示小写十六进制；<code>SHA256(x)</code> 与 <code>HMAC-SHA256(K,M)</code> 为标准算法；<code>u16be</code>/<code>u32be</code> 为大端无符号整数；字节下标从 0 开始。</p>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <h3 style="font-size:16px">双根标识与算法族</h3>
          <pre style="margin-top:8px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>kid_a = HEX(SHA256(UTF8("csd-mk-v1-kidA|") || pk_A_raw))[0..8)
kid_b = HEX(SHA256(UTF8("csd-mk-v1-kidB|") || pk_B_raw))[0..8)

algoSeed = HMAC-SHA256(pk_A_raw, UTF8("csd-mk-v1-algo|" + file_id + "|" + kid_a))
u16      = u16be(algoSeed[1..2])

featureScheme = algoSeed[0] % 4
offsetModulus = 31 + (u16 % 97)
offsetStride  = 1 + (u16 % 13)
complexity    = (algoSeed[3] % 4) + 1
family        = HEX(algoSeed[4..7])
rule_bits     = HEX(algoSeed[8..15])

S      = HEX(SHA256(UTF8(file_id + "|" + ch + "|" + challenge + "|" + pk_c)))
cert_id = HEX(SHA256(UTF8(canonical(A_attest))))</code></pre>
          <p class="ui-muted ui-text-xs" style="margin-top:var(--space-2)">上式中 <code>pk_A_raw</code> 为 32 字节原始公钥；<code>pk_c</code> 为证书中 canonical base64url 字符串；<code>challenge</code> 为 challenge 接口返回的 <code>challenge</code> 字段；<code>A_attest</code> 为包含 <code>sig_a</code> 的完整证书对象。<code>kid_a</code>/<code>kid_b</code> 取摘要十六进制字符串的前 8 个字符（即前 4 字节）。</p>
        </div>
        <div>
          <h3 style="font-size:16px">特征函数 feat</h3>
          <p class="ui-muted ui-text-sm">输入 <code>scheme</code>、<code>challenge</code>、<code>pk_A_raw</code>、<code>ch</code>、<code>ts</code> 与 challenge 返回的 <code>algo</code> 参数。先构造基础串：</p>
          <pre style="margin-top:8px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>base = UTF8(
  "csd-mk-v1-feat|" + scheme + "|" + ch + "|" + challenge + "|" +
  ts + "|" + offsetModulus + "|" + offsetStride + "|" + complexity
)</code></pre>
          <ul class="announcement-list" style="margin-top:var(--space-3)">
            <li><code>scheme = 0</code>：<code>state = HMAC-SHA256(pk_A_raw, base)</code></li>
            <li><code>scheme = 1</code>：<code>h = HMAC-SHA256(pk_A_raw, base)</code>；<code>off = u32be(h[0..3]) % offsetModulus</code>；<code>state = HMAC-SHA256(pk_A_raw, base + UTF8("|off=" + off))</code></li>
            <li><code>scheme = 2</code>：<code>h = HMAC-SHA256(pk_A_raw, UTF8(challenge) + UTF8("|") + base)</code>；<code>off = u16be(h[0..1]) % offsetModulus</code>；<code>state = HMAC-SHA256(h, UTF8("stride=" + offsetStride + "|off=" + off))</code></li>
            <li><code>scheme = 3</code>：<code>h = HMAC-SHA256(pk_A_raw, base + UTF8("|s=" + offsetStride))</code>；<code>off = u32be(h[0..3]) % offsetModulus</code>；<code>state = HMAC-SHA256(pk_A_raw, base + UTF8("|off=" + off))</code></li>
            <li>链式加固：对 <code>state</code> 重复执行 <code>complexity</code> 次 <code>state = HMAC-SHA256(pk_A_raw, state)</code>（<code>state</code> 作为 32 字节原始消息）。</li>
            <li>最终 <code>feat = HEX(state)</code>（64 位小写十六进制字符串）。</li>
          </ul>
        </div>
      </div>
    </section>

    <section class="dossier" id="mk-cert">
      <div class="section-head"><span class="section-head__num">05</span><h2>证书、票据与现场证明</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <span class="micro-label">A_ATTEST（A 半渠道证书，离线预签）</span>
          <pre style="margin-top:6px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>{
  "v": 1,
  "pol_a": "&lt;kid_a&gt;",
  "ch": "&lt;channel_id&gt;",
  "pk_c": "&lt;base64url(32B)&gt;",
  "cap": ["download"],
  "rule_bits": "&lt;hex 16&gt;",
  "nbf": 1730000000,
  "exp": 1730086400,
  "caveats": {
    "file_id": "&lt;原始 file_id&gt;",
    "max_bytes": 0,
    "weak_ip": "&lt;8 hex，可选&gt;",
    "weak_ua": "&lt;8 hex，可选&gt;"
  },
  "sig_a": "&lt;base64url(64B)&gt;"
}</code></pre>
          <ul class="announcement-list" style="margin-top:var(--space-3)">
            <li><code>cap</code> 必须严格等于 <code>["download"]</code>；<code>pol_a</code> 必须等于 <code>kid_a</code>；<code>ch</code>、<code>pk_c</code> 必须与请求渠道及渠道公钥一致。</li>
            <li><code>rule_bits</code> 必须等于由 <code>pk_A</code> 与 <code>file_id</code> 公开派生的值；<code>nbf ≤ 当前时间 ≤ exp</code>。</li>
            <li><code>caveats.file_id</code> 必填且必须等于目标原始文件标识；<code>max_bytes</code> 为非负整数，<code>0</code> 表示不限，正值表示文件字节数上限；<code>weak_ip</code>/<code>weak_ua</code> 为 8 位小写十六进制，不一致时仅记录异常审计并放行。</li>
            <li><code>caveats</code> 仅允许上述四个键；未知键或类型不符将导致验证失败。</li>
            <li>签名：<code>sig_a = base64url(Ed25519Sign(sk_A, UTF8(canonical(去掉 sig_a 的证书对象))))</code>。<code>cert_id = HEX(SHA256(UTF8(canonical(含 sig_a 的证书对象))))</code>。</li>
          </ul>
        </div>
        <div>
          <span class="micro-label">B_TOKEN（B 半现场票据，平台签发）</span>
          <pre style="margin-top:6px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>{
  "v": 1,
  "pol_b": "&lt;kid_b&gt;",
  "file_id": "&lt;原始 file_id&gt;",
  "ch": "&lt;channel_id&gt;",
  "n": "&lt;base64url(32B challenge)&gt;",
  "S": "&lt;64 hex&gt;",
  "exp": 1730000060,
  "sig_b": "&lt;base64url(64B)&gt;"
}</code></pre>
          <p class="ui-muted ui-text-xs" style="margin-top:var(--space-2)"><code>B_token</code> 由平台独立见证机制在 challenge 阶段现场签发，对去掉 <code>sig_b</code> 的 canonical JSON 使用 <code>sk_B</code> 签名；有效期 60 秒，一次性核销，必须原样提交，不得修改任何字段。</p>
          <span class="micro-label" style="display:block;margin-top:var(--space-4)">PROOF（下载端现场一次性合成）</span>
          <pre style="margin-top:6px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>{
  "n": "&lt;challenge&gt;",
  "kid_a": "&lt;kid_a&gt;",
  "kid_b": "&lt;kid_b&gt;",
  "file_id": "&lt;原始 file_id&gt;",
  "ch": "&lt;channel_id&gt;",
  "S": "&lt;与 B_token.S 相同&gt;",
  "cert_id": "&lt;证书摘要&gt;",
  "ts": 1730000000,
  "feat": "&lt;feat 结果&gt;",
  "sig": "&lt;base64url(64B)&gt;"
}</code></pre>
          <ul class="announcement-list" style="margin-top:var(--space-3)">
            <li><code>sig = base64url(Ed25519Sign(sk_c, UTF8(canonical(去掉 sig 的 proof 对象))))</code>。</li>
            <li><code>file_id</code> 取自 <code>B_token.file_id</code>（即平台原始文件标识，而非加密编号 <code>f</code>）；<code>ts</code> 与 <code>S</code>、<code>cert_id</code> 必须与本次 challenge 和证书一致。</li>
            <li><code>ts</code> 允许与服务端时间偏差不超过 ±300 秒；客户端应使用 challenge 返回的 <code>server_time</code> 校准本地时钟，避免设备时钟偏差导致验签失败。</li>
          </ul>
        </div>
      </div>
    </section>

    <section class="dossier" id="mk-api">
      <div class="section-head"><span class="section-head__num">06</span><h2>HTTP 接口契约</h2></div>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">方法 / 路径</th><th scope="col">会话与校验</th><th scope="col">请求</th><th scope="col">响应</th></tr></thead>
          <tbody>
            <tr>
              <td class="ui-nowrap"><code>GET /files/mk-challenge.php</code></td>
              <td>同源请求；不要求控制台登录会话</td>
              <td>Query：<code>f</code>（加密文件编号）、<code>ch</code>（渠道标识）、<code>pk_c</code>（base64url 32B 公钥）</td>
              <td><code>{success, challenge, kid_a, kid_b, pk_a, family, algo{featureScheme, offsetModulus, offsetStride, complexity}, S, B_token, expires_at, server_time, ttl:60}</code></td>
            </tr>
            <tr>
              <td class="ui-nowrap"><code>POST /files/mk-auth.php</code></td>
              <td>同源请求 + 会话关联的 <code>X-CSRF-Token</code> 请求头</td>
              <td><code>Content-Type: application/json</code>；<code>{f, ch, challenge, B_token, cert, proof, pwd?}</code></td>
              <td>成功返回与现有租约首包同构的对象，可直接交给既有租约下载流程</td>
            </tr>
            <tr>
              <td class="ui-nowrap"><code>POST /console/multikey/config.php</code></td>
              <td>控制台会话 + CSRF</td>
              <td><code>{f, pk_a, pk_b}</code> 保存或轮换；<code>{f, op:"disable"}</code> 停用</td>
              <td><code>{success, message, policy{file_id, kid_a, kid_b, pk_a, pk_b, family, status, created_at, rotated_at}}</code></td>
            </tr>
            <tr>
              <td class="ui-nowrap"><code>POST /console/multikey/rotate.php</code></td>
              <td>控制台会话 + CSRF</td>
              <td><code>{f, pk_a, pk_b}</code></td>
              <td>与保存接口相同的策略视图</td>
            </tr>
            <tr>
              <td class="ui-nowrap"><code>POST /console/multikey/revoke.php</code></td>
              <td>控制台会话 + CSRF</td>
              <td><code>{kid_a, cert_id? , channel_id?, reason?}</code>（<code>cert_id</code> 与 <code>channel_id</code> 至少一个；<code>cert_id</code> 为 64 位十六进制）</td>
              <td><code>{success, message}</code></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-5)">
        <div>
          <h3 style="font-size:16px">challenge 字段说明</h3>
          <ul class="announcement-list">
            <li><code>challenge</code>：32 字节随机数的 base64url 编码（base64url 无填充时为 43 个字符），一次性、TTL 60 秒。</li>
            <li><code>pk_a</code>：当前生效策略的 A 半规则根公钥（base64url 32 字节），客户端据此计算 <code>feat</code>，无需另行配置；若客户端额外传入 <code>pk_a</code>，必须与该值一致。</li>
            <li><code>algo</code>：由 <code>pk_A</code> 与 <code>file_id</code> 派生的公开算法参数；<code>family</code> 为 8 位十六进制展示标签。</li>
            <li><code>S</code>：64 位十六进制互谓锚点摘要，等于 <code>HEX(SHA256(UTF8(file_id + "|" + ch + "|" + challenge + "|" + pk_c)))</code>。</li>
            <li><code>B_token</code>：平台现场签发的 B 半票据对象；<code>expires_at</code> 为过期 Unix 秒；<code>server_time</code> 为服务端当前 Unix 秒；<code>ttl</code> 固定为 60。</li>
          </ul>
        </div>
        <div>
          <h3 style="font-size:16px">mk-auth 请求与返回</h3>
          <ul class="announcement-list">
            <li><code>challenge</code> 必须与 <code>B_token.n</code>、<code>proof.n</code> 相同；<code>ch</code> 必须与证书及票据一致；<code>B_token</code>、<code>cert</code>、<code>proof</code> 必须为原始 JSON 对象。</li>
            <li><code>pwd</code> 为可选字符串，提取码校验存在时原样交给既有下载校验，不绕过提取码、访客次数、流量计费、配额与限速档位。</li>
            <li>成功返回字段与现有租约首包一致，典型字段包括 <code>{success, mode, ticket, name, size, offset, leases, wait_ms, eof, hi, granted}</code>；<code>mode=range-lease</code> 时 <code>leases</code> 元素包含 <code>{offset, end, bytes, range, url, expires_at}</code>，按 <code>Range</code> 头直连 <code>url</code> 取字节；<code>mode=proxy</code> 时按 <code>download_url</code> 走代理下载。</li>
            <li>后续租约续租沿用既有协议：携带首包返回的 <code>ticket</code> 与下一 <code>offset</code> 请求 <code>GET /files/lease.php</code>，直至 <code>eof=true</code> 或达到 <code>size</code>。</li>
            <li>challenge 与 B_token 在成功认证时被一次性核销；重复提交、过期或已核销的凭证返回 409。</li>
          </ul>
        </div>
      </div>
    </section>

    <section class="dossier" id="mk-flow">
      <div class="section-head"><span class="section-head__num">07</span><h2>一次认证流程</h2></div>
      <ol class="announcement-list" style="margin-top:var(--space-3)">
        <li>客户端以 <code>f</code>、<code>ch</code>、<code>pk_c</code> 调用 <code>GET /files/mk-challenge.php</code>，取得 <code>challenge</code>、<code>algo</code>、<code>pk_a</code>、<code>S</code>、<code>server_time</code> 与 <code>B_token</code>。</li>
        <li>客户端读取 <code>file_id = B_token.file_id</code>，使用服务端返回的 <code>S</code> 与本地重算的 <code>S</code> 做一致性校验。</li>
        <li>客户端计算 <code>cert_id = HEX(SHA256(UTF8(canonical(A_attest))))</code>；以 <code>server_time + 本地经过秒数</code> 生成 <code>ts</code>；按公开算法计算 <code>feat</code>；组装 <code>proof</code> 并用 <code>sk_c</code> 对 <code>canonical(proof 去掉 sig)</code> 签名。</li>
        <li>客户端向 <code>POST /files/mk-auth.php</code> 提交 <code>{f, ch, challenge, B_token, cert, proof, pwd?}</code>，附带同源会话 Cookie 与 <code>X-CSRF-Token</code>。</li>
        <li>服务端校验策略与 <code>P_B</code>、<code>P_A</code>、现场 <code>proof</code>、<code>feat</code>、<code>S</code>/<code>cert_id</code> 互谓一致性，并原子核销 challenge 与 <code>B_token</code>；全部通过后进入既有下载预处理并返回租约首包。</li>
        <li>客户端按首包与后续续租的 <code>leases</code> 直连对象存储取字节；遇 <code>mode=proxy</code> 时改走 <code>download_url</code>。</li>
      </ol>
    </section>

    <section class="dossier" id="mk-errors">
      <div class="section-head"><span class="section-head__num">08</span><h2>错误码、失败提示与重试</h2></div>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">错误响应统一为 JSON <code>{success:false, message:"&lt;受控中文文案&gt;"}</code>，不返回内部堆栈、状态说明或原始上游响应。客户端展示信息时应优先使用 <code>message</code>，程序化判断使用 HTTP 状态码与结构化错误码。</p>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">HTTP 状态</th><th scope="col">场景</th><th scope="col">受控文案</th><th scope="col">建议处理</th></tr></thead>
          <tbody>
            <tr><td class="ui-nowrap">401</td><td>任一半验签失败、证书无效、算法族/feat/S/cert_id 不一致、无策略、参数格式错误</td><td>接入凭证未通过验证</td><td>不可重试；核对公钥、证书、渠道密钥与派生实现</td></tr>
            <tr><td class="ui-nowrap">403</td><td>证书或渠道已撤销、策略已停用、<code>max_bytes</code> 等 caveat 不满足、归属无权操作</td><td>接入凭证已不可用（管理接口另行返回具体校验提示）</td><td>不可重试；更新策略或重新签发证书</td></tr>
            <tr><td class="ui-nowrap">409</td><td>challenge 或 B_token 已过期、已核销、重放</td><td>接入验证已过期，请重试</td><td>重新获取 challenge 并重新合成 proof；浏览器 SDK 默认自动重试一次</td></tr>
            <tr><td class="ui-nowrap">429</td><td>challenge、票据签发或认证请求触发限流</td><td>接入请求过于频繁，请稍后再试</td><td>可退避后重试；SDK 不自动循环重试，返回 <code>retryable=true</code></td></tr>
            <tr><td class="ui-nowrap">503</td><td>接入服务或平台依赖暂时不可用</td><td>接入服务暂时不可用，请稍后再试</td><td>可退避后重试；不得假定验证通过，也不存在本地兜底签发</td></tr>
            <tr><td class="ui-nowrap">400 / 404</td><td>管理接口参数校验失败 / 文件不存在或无权操作 / 认证通过后的既有下载校验失败</td><td>按接口返回受控提示</td><td>修正参数或按既有下载错误语义处理</td></tr>
          </tbody>
        </table>
      </div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-5)">
        <div>
          <h3 style="font-size:16px">浏览器 SDK 结构化错误</h3>
          <p class="ui-muted ui-text-sm"><code>MultiKey.authenticate</code> / <code>MultiKey.download</code> 抛出的 <code>Error</code> 对象附带以下字段：</p>
          <ul class="announcement-list">
            <li><code>message</code>：受控中文文案，可直接展示。</li>
            <li><code>status</code>：HTTP 状态码；本地参数或网络错误为 <code>0</code>。</li>
            <li><code>code</code>：<code>invalid</code> / <code>unavailable</code> / <code>expired</code> / <code>rate_limited</code> / <code>service_unavailable</code> / <code>config</code> / <code>pk_mismatch</code> / <code>network</code> / <code>invalid_response</code> / <code>server_error</code> / <code>failed</code>。</li>
            <li><code>retryable</code>：是否适合退避重试；仅 <code>expired</code> 且 <code>maxAttempts &gt; 1</code> 时 SDK 自动重取 challenge 重试，默认总尝试次数 2，可传 <code>maxAttempts</code>（1~3）。</li>
          </ul>
          <p class="ui-muted ui-text-xs" style="margin-top:var(--space-2)">若客户端显式传入 <code>pk_a</code> 且与服务端 <code>challenge.pk_a</code> 不一致，SDK 抛出 <code>code=pk_mismatch</code> 的配置错误且不提交认证，提示开发者刷新接入配置。</p>
        </div>
        <div>
          <h3 style="font-size:16px">时间与重试要点</h3>
          <ul class="announcement-list">
            <li>challenge 与 B_token 生命期均为 60 秒；<code>proof.ts</code> 允许 ±300 秒偏差。SDK 与示例均以 <code>server_time</code> 为基准计算 <code>ts</code>，因此设备本地时钟偏差不导致认证失败。</li>
            <li>推荐网络请求超时 30 秒；对 <code>429</code>/<code>503</code> 使用指数退避（例如 1s、2s、4s）并限制最大次数；对 <code>401</code>/<code>403</code> 不应自动重试。</li>
            <li><code>409</code> 重试必须重新获取 challenge 并重新计算 <code>S</code>、<code>feat</code>、<code>proof</code>，不能复用旧 <code>challenge</code> 或旧 <code>B_token</code>。</li>
            <li>生产环境必须通过 HTTPS 访问站点与下载链接，避免凭证在传输中被截获；浏览器端 <code>WebCrypto</code> 需在 HTTPS 或 <code>localhost</code> 安全上下文运行。</li>
          </ul>
        </div>
      </div>
    </section>

    <section class="dossier" id="mk-lifecycle">
      <div class="section-head"><span class="section-head__num">09</span><h2>轮换、停用与撤销</h2></div>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">操作</th><th scope="col">生效范围</th><th scope="col">客户端影响</th></tr></thead>
          <tbody>
            <tr><td>保存 / 轮换双公钥（新 <code>pk_A</code> 或 <code>pk_B</code>）</td><td>同事务停用旧策略并启用新策略，硬切换，无宽限期</td><td>旧 <code>kid_a</code>/<code>kid_b</code> 下全部既有凭证立即失效；需用新 <code>sk_A</code> 重新签发证书并更新客户端配置与 <code>pk_B</code></td></tr>
            <tr><td>停用策略（<code>op:"disable"</code>）</td><td>该文件不再有启用策略</td><td>所有渠道认证返回 403「接入凭证已不可用」；重新保存策略后恢复</td></tr>
            <tr><td>按 <code>cert_id</code> 撤销</td><td>仅撤销该张 <code>A_attest</code> 对应渠道</td><td>该渠道返回 403，其他渠道不受影响</td></tr>
            <tr><td>按 <code>channel_id</code> 撤销</td><td>撤销该渠道标识下全部证书</td><td>该渠道所有实例返回 403，其他渠道不受影响</td></tr>
          </tbody>
        </table>
      </div>
      <ul class="announcement-list" style="margin-top:var(--space-4)">
        <li>配置双公钥时 <code>pk_a</code> 与 <code>pk_b</code> 必须为 base64url 编码的 32 字节 Ed25519 公钥且互不相同，否则返回 400 与受控提示；归属始终取服务端会话用户，请求体中的用户字段被忽略。</li>
        <li>撤销需要提供 <code>kid_a</code> 且当前用户拥有该规则根下至少一个文件策略；撤销记录按 <code>(kid_a, cert_id)</code> 或 <code>(kid_a, channel_id)</code> 生效。</li>
        <li>渠道证书可在有效期内多次认证；<code>cert_id</code> 由完整证书内容决定，证书任一字段改动都会导致验签失败或产生不同的 <code>cert_id</code>。</li>
        <li>更换 <code>pk_A</code> 会同时改变 <code>kid_a</code>、<code>family</code>、<code>rule_bits</code> 与 <code>feat</code> 的计算输入；更换 <code>pk_B</code> 会使旧 <code>B_token</code> 无法通过 B 半验签。</li>
      </ul>
    </section>

    <section class="dossier" id="mk-sdk">
      <div class="section-head"><span class="section-head__num">10</span><h2>浏览器端 SDK</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <p class="ui-muted ui-text-sm">在站点同源页面引入 <code>/ast/ui/multikey-client.js</code> 后，全局对象 <code>MultiKey</code> 提供以下方法：</p>
          <ul class="announcement-list">
            <li><code>MultiKey.authenticate(options)</code>：执行 challenge → 现场合成 proof → <code>mk-auth</code>，返回租约首包对象。</li>
            <li><code>MultiKey.download(options)</code>：先执行 <code>authenticate</code>，再把租约首包交给既有 <code>CSDTransfer</code> 完成下载并触发浏览器保存文件，返回 <code>{mode, bytes, size}</code>。</li>
            <li><code>MultiKey.feature(scheme, algo, challenge, pkARaw, ch, ts)</code>：暴露公开特征函数，参数与第 04 节一致，可用于自检。</li>
          </ul>
          <p class="ui-muted ui-text-xs" style="margin-top:var(--space-2)">SDK 不包含 <code>sk_A</code> 或 <code>sk_B</code>，只在内存中使用传入的渠道 <code>sk_c</code> 完成一次现场签名；不缓存 challenge 或票据，不提供本地兜底签发。</p>
        </div>
        <div>
          <span class="micro-label">AUTHENTICATE OPTIONS</span>
          <div class="ui-table-wrap" style="margin-top:6px">
            <table class="ui-table">
              <thead><tr><th scope="col">字段</th><th scope="col">必填</th><th scope="col">说明</th></tr></thead>
              <tbody>
                <tr><td><code>f</code></td><td>是</td><td>加密文件编号</td></tr>
                <tr><td><code>ch</code></td><td>是</td><td>渠道标识</td></tr>
                <tr><td><code>cert</code></td><td>是</td><td><code>A_attest</code> 对象或其 JSON 字符串</td></tr>
                <tr><td><code>sk_c</code></td><td>是</td><td>渠道私钥 base64url（64 或 32 字节）</td></tr>
                <tr><td><code>pk_a</code></td><td>否</td><td>省略时使用 challenge 返回的公开 <code>pk_a</code>；传入时校验一致性</td></tr>
                <tr><td><code>pwd</code></td><td>否</td><td>提取码；透传既有下载校验</td></tr>
                <tr><td><code>csrfToken</code></td><td>否</td><td>缺省从页面 <code>meta[name="csrf-token"]</code> 读取</td></tr>
                <tr><td><code>maxAttempts</code></td><td>否</td><td>遇 409 时总尝试次数，默认 2，范围 1~3</td></tr>
                <tr><td><code>baseUrl</code></td><td>否</td><td>站点基础地址，默认同源</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <span class="micro-label">使用示例</span>
          <pre style="margin-top:8px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>// 仅取得租约首包
const lease = await MultiKey.authenticate({
  f: "ENCRYPTED_FILE_ID",
  ch: "channel-1",
  cert: aAttest,
  sk_c: "base64url sk_c"
});

// 一次认证并完成下载（复用既有 CSDTransfer）
const result = await MultiKey.download({
  f: "ENCRYPTED_FILE_ID",
  ch: "channel-1",
  cert: aAttest,
  sk_c: "base64url sk_c",
  pwd: "",             // 可选提取码
  name: "update.zip"
});

try {
  await MultiKey.authenticate({ f, ch, cert, sk_c });
} catch (err) {
  if (err.code === "expired" || err.code === "rate_limited" || err.code === "service_unavailable") {
    // 按 err.retryable 与业务策略退避重试
  } else {
    // 展示 err.message（受控中文文案）
  }
}</code></pre>
        </div>
        <div>
          <span class="micro-label">非浏览器客户端会话要求</span>
          <p class="ui-muted ui-text-sm">非浏览器客户端（服务端脚本、原生应用等）调用认证接口时需满足：</p>
          <ul class="announcement-list">
            <li>保持同源请求语义：不要发送跨站的 <code>Origin</code> 或 <code>Referer</code>；跨站来源会被拒绝。</li>
            <li>携带站点会话 Cookie，并在 <code>POST /files/mk-auth.php</code> 请求头中附带会话关联的 <code>X-CSRF-Token</code>。</li>
            <li>可获得匿名同源会话与 CSRF 令牌：使用 Cookie 容器访问站点任一含令牌的页面（例如登录页）并读取页面中的 CSRF 令牌，或复用已登录会话的令牌。</li>
            <li>challenge 为 GET 请求，认证为 POST 请求；请求体与响应体均为 UTF-8 JSON。</li>
          </ul>
          <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)">仓库内提供两份完整参考实现：<code>multikey_client.py</code>（Python 3 + <code>cryptography</code>）与 <code>examples/multikey/rust/</code>（Rust + <code>ed25519-dalek</code>、<code>sha2</code>、<code>hmac</code>、<code>ureq</code>）。两者均实现 <code>channel</code>、<code>cert</code> 与 <code>auth</code> 三个子命令，覆盖密钥生成、证书离线签发、一次认证、409 重试、服务端时间校准、结构化错误与按租约下载。</p>
        </div>
      </div>
    </section>

    <section class="dossier" id="mk-examples">
      <div class="section-head"><span class="section-head__num">11</span><h2>参考实现与验证</h2></div>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">下载并在对应示例目录执行下列命令（Python 直接运行单文件；Rust 在解压后的目录执行 <code>cargo build --release</code>），也可在项目根目录按第 10 节所列路径运行；示例默认连接本地或测试环境，生产接入应使用具备 TLS 校验的正式 HTTP 客户端并遵循密钥保管规范。</p>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <span class="micro-label">PYTHON</span>
          <pre style="margin-top:8px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code># 生成渠道密钥对（输出 pk_c / sk_c）
python multikey_client.py channel

# 用 sk_A 离线签发渠道证书
python multikey_client.py cert \
  --sk-a "&lt;sk_A&gt;" --pk-a "&lt;pk_A&gt;" --pk-c "&lt;pk_c&gt;" \
  --channel "channel-1" --file "&lt;file_id&gt;" --days 30 --out cert.json

# 一次认证并按租约下载
python multikey_client.py auth \
  --base "https://your-domain.example" \
  --f "&lt;加密文件编号&gt;" --channel "channel-1" \
  --cert cert.json --sk-c "&lt;sk_c&gt;" --out update.bin</code></pre>
        </div>
        <div>
          <span class="micro-label">RUST</span>
          <pre style="margin-top:8px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>cargo build --release --manifest-path Cargo.toml

multikey-example channel

multikey-example cert \
  --sk-a="&lt;sk_A&gt;" --pk-a="&lt;pk_A&gt;" --pk-c="&lt;pk_c&gt;" \
  --channel="channel-2" --file="&lt;file_id&gt;" --days=30 --out=cert.json

multikey-example auth \
  --base="https://your-domain.example" \
  --f="&lt;加密文件编号&gt;" --channel="channel-2" \
  --cert=cert.json --sk-c="&lt;sk_c&gt;" --out=update.bin</code></pre>
        </div>
      </div>
      <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)">两份参考实现使用与第 04 节完全一致的公开派生规则与 canonical JSON 规则，可作为跨语言实现基准；示例均实现 409 重试、服务端时间校准、结构化错误与按租约下载，生产接入时请按自身密钥管理与网络策略替换存储和传输实现。</p>
      <div style="margin-top:var(--space-4);padding-top:var(--space-4);border-top:1px solid var(--border)">
        <span class="micro-label">DOWNLOAD / 下载参考实现</span>
        <div class="ui-row" style="flex-wrap:wrap;gap:8px;margin-top:var(--space-3)">
          <a class="ui-btn ui-btn--soft ui-btn--sm" href="/multikey-docs/download.php?type=python" download="multikey_client.py">下载 Python 示例（.py）</a>
          <a class="ui-btn ui-btn--soft ui-btn--sm" href="/multikey-docs/download.php?type=rust" download="multikey-example-rust.zip">下载 Rust 示例（.zip）</a>
          <a class="ui-btn ui-btn--ghost ui-btn--sm" href="/multikey-docs/download.php?type=all" download="multikey-examples.zip">下载全部示例（.zip）</a>
        </div>
        <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)">Python 示例为单文件 <code>multikey_client.py</code>；Rust 压缩包包含 <code>Cargo.toml</code>、<code>Cargo.lock</code> 与 <code>src/main.rs</code>，解压后执行 <code>cargo build --release</code> 即可生成可执行程序。下载内容仅为公开参考源码，不包含任何私钥、证书或站点配置。</p>
      </div>
    </section>

    <section class="dossier dossier--accent" id="mk-security">
      <div class="section-head"><span class="section-head__num">12</span><h2>安全边界与注意事项</h2></div>
      <ul class="announcement-list" style="margin-top:var(--space-3)">
        <li><strong>公开规则不是秘密</strong>：<code>pk_A</code>、<code>pk_B</code>、算法族、位码、<code>feat</code>、证书内容与 <code>B_token</code> 均可公开推导或读取；安全性来自双独立根分离与 B 半现场一次性票据，不来自算法保密。</li>
        <li><strong>私钥隔离</strong>：<code>sk_A</code> 仅在开发者离线环境使用；<code>sk_B</code> 仅在平台独立见证域使用；<code>sk_c</code> 仅在客户端使用。任何一方不得把两半私钥放入同一产物、同一密钥库或同一进程。</li>
        <li><strong>不采集隐私</strong>：<code>feat</code> 是公开确定性输出，不是行为生物特征、设备指纹或用户画像；<code>weak_ip</code>/<code>weak_ua</code> 为可选弱绑定，不一致只记录异常审计，不会阻断移动网络正常访问。</li>
        <li><strong>凭证一次性</strong>：challenge 与 <code>B_token</code> TTL 60 秒且成功认证后立即核销；重放、篡改、跨文件或跨渠道使用均会被拒绝。客户端不得缓存或持久化 challenge、<code>B_token</code> 与 <code>proof</code>。</li>
        <li><strong>不绕过既有校验</strong>：认证成功仅代表取得下载租约资格，不替代提取码、访客次数、流量计费、配额、限速档位与存储 Range 签名校验；分享链接与多匙是两条独立入口，不能互相绕过校验。</li>
        <li><strong>轮换即失效</strong>：更换 <code>pk_A</code> 或 <code>pk_B</code> 会对该文件全部既有客户端凭证立即生效，发布前应准备好新证书与客户端更新方案；单个渠道泄露时优先按渠道撤销，不影响其他渠道。</li>
        <li><strong>传输安全</strong>：生产环境必须通过 HTTPS 提供站点、认证接口与下载链接，并正确校验证书；不要把真实密钥、证书私钥或会话 Cookie 写入日志、前端源码或错误上报。</li>
      </ul>
    </section>
  </main>
