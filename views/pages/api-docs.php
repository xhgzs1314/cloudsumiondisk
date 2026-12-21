  <main class="ui-main ui-container ui-stack">
    <section class="ui-hero" style="padding-block:var(--space-8) var(--space-6)" aria-labelledby="api-title">
      <div>
        <span class="eyebrow">REFERENCE / 接口文档</span>
        <h1 class="display-title" id="api-title">CloudSumionDisk API 文档</h1>
        <p class="lede">本页独立说明鉴权方式、接口契约、错误码、限流规则与调用示例，适用于脚本归档、批量处理与 WebDAV 挂载。</p>
      </div>
      <div class="dossier dossier--accent" style="padding:var(--space-5)">
        <span class="micro-label">BASE URL / 基础地址</span>
        <div style="margin-top:8px;font-family:var(--font-mono);font-size:13px;word-break:break-all" id="api-base"><?= e((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?></div>
        <div class="ui-row" style="margin-top:var(--space-3)"><span class="ui-badge">所有接口同源</span><span class="ui-badge">JSON UTF-8</span><span class="ui-badge">WebDAV Basic</span></div>
      </div>
    </section>

    <section class="dossier" id="auth">
      <div class="section-head"><span class="section-head__num">01</span><h2>鉴权方式</h2></div>
      <div class="ui-stack" style="margin-top:var(--space-4)">
        <div>
          <strong>控制台会话 Cookie（页面与工具接口）</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px">登录接口成功后会建立 HttpOnly + SameSite=Lax 会话 Cookie（有效 2 小时）。控制台页面与写操作同时要求 CSRF token（页面 <code>meta[name="csrf-token"]</code> 或表单 <code>csrf_token</code> 字段）。</p>
        </div>
        <div>
          <strong>API Token（<code>/apicommand/*</code> 与上传）</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px">已登录会话可通过 <code>GET /upload/token/</code> 获取加密后的 token（控制台页面也会下发 <code>_session_token_encdio</code>）。请求以 JSON 提交并将 token 放在 <code>token</code> 字段。token 绑定服务端解析出的 <code>user_id</code>，请求体里的 <code>userid</code> 一律忽略；有效期 8 小时，改密或重置密码后立即全部失效。</p>
        </div>
        <div>
          <strong>WebDAV Basic Auth（<code>/dav/</code>）</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px">使用用户名 + 登录密码进行 HTTP Basic 认证；仅能访问自己的目录树，支持 <code>OPTIONS</code> / <code>PROPFIND</code> / <code>GET</code> / <code>HEAD</code> / <code>PUT</code> / <code>DELETE</code> / <code>MKCOL</code> / <code>COPY</code> / <code>MOVE</code> / <code>LOCK</code> / <code>UNLOCK</code>。</p>
        </div>
        <div>
          <strong>分享链接密码</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px">带密码的分享链接（<code>/shared/&lt;token&gt;</code>）需在表单提交访问密码（含 CSRF 字段）解锁后才可查看、预览与按权限下载。</p>
        </div>
      </div>
    </section>

    <section class="dossier" id="errors">
      <div class="section-head"><span class="section-head__num">02</span><h2>响应结构与错误码</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <p class="ui-muted ui-text-sm">JSON 接口统一返回 <code>{ "success": boolean, "message": string, "data"?: any }</code>；失败时 <code>success=false</code> 且 <code>message</code> 给出原因。</p>
          <div class="ui-table-wrap">
            <table class="ui-table">
              <thead><tr><th scope="col">状态码</th><th scope="col">含义</th></tr></thead>
              <tbody>
                <tr><td class="ui-nowrap">200 / 201 / 204</td><td>成功 / 已创建 / 无内容</td></tr>
                <tr><td class="ui-nowrap">207</td><td>WebDAV Multi-Status</td></tr>
                <tr><td class="ui-nowrap">302</td><td>未登录跳转（控制台/后台）</td></tr>
                <tr><td class="ui-nowrap">400</td><td>参数错误或业务校验失败</td></tr>
                <tr><td class="ui-nowrap">401</td><td>token 无效、过期或未认证</td></tr>
                <tr><td class="ui-nowrap">403</td><td>无权限、跨站/CSRF 校验失败、分享密码未解锁</td></tr>
                <tr><td class="ui-nowrap">404</td><td>资源不存在或已软删除</td></tr>
                <tr><td class="ui-nowrap">405</td><td>请求方法不允许</td></tr>
                <tr><td class="ui-nowrap">409</td><td>WebDAV 父目录不存在/冲突</td></tr>
                <tr><td class="ui-nowrap">413 / 415</td><td>超出大小限制 / 不支持的类型</td></tr>
                <tr><td class="ui-nowrap">416</td><td>Range 请求越界</td></tr>
                <tr><td class="ui-nowrap">429</td><td>触发限流，请稍后重试</td></tr>
                <tr><td class="ui-nowrap">500 / 507</td><td>服务器错误 / 配额或存储不足</td></tr>
              </tbody>
            </table>
          </div>
        </div>
        <div>
          <span class="micro-label">ERROR EXAMPLE / 失败示例</span>
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>{
  "success": false,
  "message": "error: invalid token"
}</code></pre>
          <span class="micro-label" style="display:block;margin-top:var(--space-4)">SUCCESS EXAMPLE / 成功示例</span>
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>{
  "success": true,
  "message": "success",
  "data": [
    {
      "id": "加密后的文件编号",
      "names": "年度汇编.pdf",
      "sizes": 4915.2,
      "timei": "2026-12-19 14:32"
    }
  ]
}</code></pre>
        </div>
      </div>
    </section>

    <section class="dossier" id="api-list">
      <div class="section-head"><span class="section-head__num">03</span><h2>POST /apicommand/* 接口</h2></div>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">请求头建议 <code>Content-Type: application/json</code>；所有接口都需要请求体字段 <code>token</code>。以下接口均仅操作 token 绑定的当前用户资源。</p>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">路径</th><th scope="col">说明</th><th scope="col">请求字段</th><th scope="col">返回</th></tr></thead>
          <tbody>
            <tr><td class="ui-nowrap"><code>/apicommand/listfiles/</code></td><td>列出当前用户全部未删除文件</td><td><code>token</code></td><td><code>data</code> 文件数组</td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/getinfo/</code></td><td>获取用户配额或单个文件信息</td><td><code>token, types(user|file), fileid?</code></td><td><code>data</code> 对象</td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/delete/</code></td><td>删除文件（移入回收站，30 天可恢复）</td><td><code>token, fileid</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/deletedic/</code></td><td>删除卷宗（含子树，移入回收站）</td><td><code>token, myid</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/update/</code></td><td>重命名 / 修改提取码 / 标签</td><td><code>token, fileid, newname, newpwd?, tags?</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/updatetags/</code></td><td>只更新标签（最多 10 个，逗号分隔）</td><td><code>token, fileid, tags</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/updatefolder/</code></td><td>移动文件/目录</td><td><code>token, opinion(fi|fo|fl), id1, id2, id3?</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/updatefoldername/</code></td><td>重命名卷宗（可选图标）</td><td><code>token, fileid, newname, icon?</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/updatefoldericon/</code></td><td>只更新卷宗图标</td><td><code>token, fileid, icon</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/extheme/</code></td><td>新建卷宗</td><td><code>token, newname, fatherid</code></td><td><code>message</code> 新目录 ID</td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/cdk/</code></td><td>兑换 CDK 会员时长</td><td><code>token, cdk</code></td><td><code>message, words?</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/qdlunder/</code></td><td>每日签到（增加下载流量总额度）</td><td><code>token</code></td><td><code>message, delta_mb, rate_gb</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/reportnew/</code></td><td>举报文件</td><td><code>token, file_ids, beuserid, file_name, reason</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/changepassword/</code></td><td>修改密码（旧密码校验 + 全端失效）</td><td><code>token, old_password, new_password</code></td><td><code>success</code></td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="dossier" id="upload">
      <div class="section-head"><span class="section-head__num">04</span><h2>分片上传 / 下载 / 预览</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <h3 style="font-size:16px">分片上传 <code>POST /upload/</code>（兼容代理模式）</h3>
          <p class="ui-muted ui-text-sm">请求体为二进制分片，使用请求头传参：</p>
          <ul class="announcement-list">
            <li><code>x-file-token-s</code>：加密 token；<code>x-file-token-e</code>：用户 ID 或 <code>visitor</code></li>
            <li><code>Content-Range: bytes 0-1048575/1048576</code></li>
            <li><code>x-file-name</code>（URL 编码）、<code>x-file-sizeall</code>、<code>x-file-uploadid</code></li>
            <li><code>x-file-chunkindex</code> / <code>x-file-totalchunks</code> / <code>x-file-dicid</code> / <code>x-file-password</code></li>
          </ul>
          <p class="ui-muted ui-text-sm">上传前服务端预占配额并校验扩展名、MIME 与魔数；危险扩展名（php/phtml/exe 等）与 <code>&lt;?php</code>/shebang 内容会被拒绝。会话状态由 Redis Lua 原子状态机维护，同一文件分片可并发/乱序到达，仅由补齐覆盖范围的请求触发一次完成。</p>
        </div>
        <div>
          <h3 style="font-size:16px">直传上传 <code>POST /upload/init</code> + <code>POST /upload/complete</code></h3>
          <p class="ui-muted ui-text-sm">数据面绕过 PHP：控制面只做鉴权/配额预占/签名，客户端直传 S3 分片（5 MB/片，上限 <?= (int)\App\Services\SettingsService::upload()['max_mb'] ?> MB，默认 100 MB，后台「上传限制」可配）。浏览器控制台上传页已默认走此路径（并发 3 片、进度聚合、失败自动 abort）；目标为本地存储时返回 <code>mode=proxy</code>，前端自动回退代理分片上传。</p>
          <ul class="announcement-list">
            <li><code>init</code> JSON：<code>{name,size,type,pwd,dic}</code>，鉴权头同 <code>/upload/</code>；返回 <code>upload_id</code> 与每片 <code>url</code>（预签名 PUT，1 小时有效）</li>
            <li>客户端并发 PUT 各 <code>url</code>（请求体为该片字节，建议 <code>Content-Type: application/octet-stream</code>），无需携带 token</li>
            <li><code>complete</code> JSON：<code>{upload_id}</code>；服务端以 S3 <code>ListParts</code> 校验片号/大小、完成合并、读取真实对象前 64 字节做内容安全校验后落库。缺片时返回 <code>missing/mismatched</code> 可继续补传；传 <code>{upload_id, abort:true}</code> 可主动中止并释放配额</li>
            <li>主动中止或超时会由定时清理任务中止 S3 multipart 并释放配额预占</li>
          </ul>
        </div>
      </div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-5)">
        <div>
          <h3 style="font-size:16px">下载分片租约 <code>GET /files/lease.php</code></h3>
          <p class="ui-muted ui-text-sm">用于 S3 对象的高并发/大文件下载：PHP 只发短时 Range 绑定预签名 URL 与令牌桶等待时间，字节由 S3 直出，不占用 PHP 工作进程等待限速。浏览器控制台下载、分享空间下载与分享链接下载均已接入此路径（本地存储自动回退代理）。</p>
          <ul class="announcement-list">
            <li>首次（控制台/分享空间文件）：<code>id=&lt;加密文件ID&gt;&amp;pwd=&lt;提取码&gt;</code>（复用 <code>/files/</code> 的提取码/访客次数/流量计费校验）；返回 <code>ticket</code></li>
            <li>首次（分享链接）：<code>share=&lt;链接token&gt;</code>（目录链接再传 <code>file=&lt;加密文件ID&gt;</code>），校验有效期/撤销/访问密码/下载权限/文件范围；续租时服务端重新校验链接状态</li>
            <li>续租：<code>ticket=&lt;票据&gt;&amp;offset=&lt;下一字节偏移&gt;</code>；返回 <code>leases[{offset,end,bytes,range,url,expires_at}]</code> 与 <code>wait_ms</code>、<code>eof</code>、滚动新 <code>ticket</code>、<code>hi</code>、<code>granted</code></li>
            <li>票据约束（v3）：绑定签发主体、<code>kid</code> 密钥环、<code>hi</code> 单调锚点与 <code>granted/max_bytes/max_renew</code> 配额；跨主体或篡改签名返回 401，<code>offset</code> 不等于 <code>hi</code> 或旧票据重放返回 409；票据 10 分钟滑动有效、预签名 URL 60 秒</li>
            <li>客户端对 <code>url</code> 发起 GET 并携带完全一致的 <code>Range: &lt;range&gt;</code> 头（该头纳入 SigV4 签名，省略或扩大返回 403），下载完成再以响应中的 <code>leases[0].end+1</code> 为 offset、以响应中的 <code>ticket</code> 续租</li>
            <li>返回 <code>wait_ms&gt;0</code> 时按建议等待后再申请（令牌桶节流）；<code>mode=proxy</code> 时改用对应代理下载地址（本地存储文件）</li>
          </ul>
        </div>
        <div>
          <h3 style="font-size:16px">下载与预览（兼容代理路径）</h3>
          <ul class="announcement-list">
            <li><code>GET /files/?&lt;加密文件ID&gt;&amp;pwd=&lt;提取码&gt;</code>：流式下载，按流量计费与档位限速</li>
            <li><code>GET /files/preview.php?id=&lt;加密ID&gt;</code>：本人登录态预览</li>
            <li><code>GET /files/preview.php?id=&lt;加密ID&gt;&amp;share=&lt;分享token&gt;</code>：分享链接预览</li>
            <li><code>GET /files/preview.php?id=&lt;加密ID&gt;&amp;space=&lt;空间token&gt;</code>：分享空间预览</li>
            <li>支持图片（≤20 MB）、文本（≤1 MB，返回前 256 KB）、视频（≤1 GB，支持 Range）</li>
          </ul>
        </div>
      </div>
    </section>

    <section class="dossier" id="share">
      <div class="section-head"><span class="section-head__num">05</span><h2>分享链接（有效期 / 权限 / 撤销）</h2></div>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">操作 / 路由</th><th scope="col">鉴权</th><th scope="col">说明</th></tr></thead>
          <tbody>
            <tr><td class="ui-nowrap"><code>POST /console/sharelinks.php</code></td><td>控制台会话 + CSRF</td><td>创建链接：<code>resource_type(file|dir), resource_id, expires_in(0|1|7|30 天), permission(view|download), password?</code></td></tr>
            <tr><td class="ui-nowrap"><code>POST /console/sharelink/revoke.php</code></td><td>控制台会话 + CSRF</td><td>撤销链接：<code>id</code>；撤销后立即失效</td></tr>
            <tr><td class="ui-nowrap"><code>GET /shared/&lt;token&gt;</code></td><td>公开 / 访问密码</td><td>落地页：展示有效期、权限与清单；过期/撤销返回友好状态页</td></tr>
            <tr><td class="ui-nowrap"><code>GET /shared/&lt;token&gt;/download</code></td><td>公开 / 访问密码</td><td>仅 <code>permission=download</code> 且已解锁时可用；目录链接需 <code>file=&lt;加密ID&gt;</code></td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="dossier" id="webdav">
      <div class="section-head"><span class="section-head__num">06</span><h2>WebDAV 挂载说明</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <p class="ui-muted ui-text-sm">挂载地址：<code><?= e((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/dav/') ?></code></p>
          <ul class="announcement-list">
            <li>认证：HTTP Basic（用户名 = 注册用户名，密码 = 登录密码）</li>
            <li>根目录对应当前用户全部卷宗与文件，仅能访问本人资源</li>
            <li>PUT 单文件最大 <?= (int)\App\Services\SettingsService::upload()['max_mb'] ?> MB（后台可配，与浏览器上传共用上限），复用上传类型/内容校验与配额校验</li>
            <li>DELETE 为软删除（进入回收站）；MKCOL 新建卷宗；MOVE/COPY 支持文件与目录</li>
          </ul>
        </div>
        <div>
          <span class="micro-label">CURL EXAMPLE / 示例</span>
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>curl -u archivist:demo-only -X PROPFIND \
  -H "Depth: 1" http://127.0.0.1:8123/dav/

curl -u archivist:demo-only -T ./report.txt \
  http://127.0.0.1:8123/dav/report.txt</code></pre>
        </div>
      </div>
    </section>

    <section class="dossier" id="limits">
      <div class="section-head"><span class="section-head__num">07</span><h2>限流规则</h2></div>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">作用域</th><th scope="col">维度</th><th scope="col">阈值</th></tr></thead>
          <tbody>
            <tr><td>入馆算式校验</td><td>IP</td><td>30 次 / 5 分钟</td></tr>
            <tr><td>用户登录</td><td>IP</td><td>10 次 / 5 分钟</td></tr>
            <tr><td>用户注册</td><td>IP</td><td>10 次 / 小时</td></tr>
            <tr><td>邮箱验证码发送</td><td>IP / 邮箱+用途</td><td>30 次/小时 / 8 次/小时</td></tr>
            <tr><td>邮箱验证码校验</td><td>IP+邮箱</td><td>12 次 / 10 分钟（连续错 5 次作废）</td></tr>
            <tr><td>分享密码校验</td><td>IP+分享</td><td>10 次 / 5 分钟</td></tr>
            <tr><td>WebDAV 认证失败</td><td>IP</td><td>20 次 / 5 分钟（成功请求不计数）</td></tr>
            <tr><td>管理员登录</td><td>IP</td><td>10 次 / 5 分钟</td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="dossier dossier--accent" id="examples">
      <div class="section-head"><span class="section-head__num">08</span><h2>调用示例</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <span class="micro-label">HTTP / CURL</span>
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code># 1. 登录后从会话获取加密 token
curl -c cookies.txt -d "token=YOUR_API_TOKEN&amp;account2=archivist&amp;password2=demo-only" \
  http://127.0.0.1:8123/calllog.php
curl -b cookies.txt http://127.0.0.1:8123/upload/token/

# 2. 调用 /apicommand/*
curl -H "Content-Type: application/json" \
  -d '{"token":"ENCRYPTED_TOKEN"}' \
  http://127.0.0.1:8123/apicommand/listfiles/</code></pre>
        </div>
        <div>
          <span class="micro-label">JAVASCRIPT</span>
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>const res = await fetch('/apicommand/listfiles/', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ token: encryptedToken })
});
const data = await res.json();
if (!data.success) console.error(data.message);
else console.log(data.data);</code></pre>
          <span class="micro-label" style="display:block;margin-top:var(--space-4)">DIRECT / LEASE EXAMPLES</span>
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code># 直传初始化 → 依次 PUT parts[i].url → complete
POST /upload/init
{"name":"report.pdf","size":10485760,"type":"application/pdf","pwd":"null","dic":"/"}

POST /upload/complete
{"upload_id":"d0123456789abcdef01234567"}

# 租约下载：拿到 leases[0].range 后直连 S3
GET /files/lease.php?id=ENC_ID&amp;pwd=
GET leases[0].url  (Header: Range: bytes=0-1048575)
GET /files/lease.php?ticket=TICKET&amp;offset=1048576

# 分享链接租约（目录链接再加 &amp;file=ENC_FILE_ID）
GET /files/lease.php?share=TOKEN&amp;offset=0</code></pre>
        </div>
      </div>
    </section>
  </main>
