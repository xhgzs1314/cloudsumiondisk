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
          <strong>分享链接密码与开放对象</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px">带密码的分享链接（<code>/shared/&lt;token&gt;</code>）需在表单提交访问密码（含 CSRF 字段）解锁后才可查看、预览与按权限下载。开放对象为仅登录用户时，查看、预览、代理下载与租约下载均需已登录控制台会话。</p>
        </div>
      </div>
    </section>

    <section class="dossier" id="errors">
      <div class="section-head"><span class="section-head__num">02</span><h2>响应结构与错误码</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <p class="ui-muted ui-text-sm">JSON 接口统一返回 <code>{ "success": boolean, "message": string, "data"?: any }</code>。<code>success=true</code> 表示业务动作已完成；<code>success=false</code> 时请以 HTTP 状态码区分重试策略：400/401/403/404/409 需修正请求或状态后再试，429/503 可退避后重试，5xx 属于服务端异常。部分兼容接口使用 <code>code=0</code> 表示成功，其语义与 <code>success=true</code> 一致。</p>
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
                <tr><td class="ui-nowrap">503</td><td>服务暂时不可用，请稍后重试</td></tr>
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
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">请求头建议 <code>Content-Type: application/json</code>；所有接口都需要请求体字段 <code>token</code>。以下接口均仅操作 token 绑定的当前用户资源，请求体中携带的 <code>userid</code> 不会作为身份依据。<code>token</code> 在登录后从控制台获取，有效期 8 小时，修改密码后立即失效；失效时应重新登录获取，而不是重试原请求。</p>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">标记 <code>?</code> 的字段可省略。删除操作将资源移入回收站，30 天内可恢复；标签字段为逗号分隔的字符串，最多 10 个。文件编号与卷宗编号均为加密字符串，调用方应原样传回。</p>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">路径</th><th scope="col">说明</th><th scope="col">请求字段</th><th scope="col">返回</th></tr></thead>
          <tbody>
            <tr><td class="ui-nowrap"><code>/apicommand/listfiles/</code></td><td>列出当前用户全部未删除文件</td><td><code>token</code></td><td><code>data</code> 文件数组</td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/getinfo/</code></td><td>获取用户配额或单个文件信息</td><td><code>token, types(user|file), fileid?</code></td><td><code>data</code> 对象</td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/delete/</code></td><td>删除文件（移入回收站，30 天可恢复）</td><td><code>token, fileid</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/deletedic/</code></td><td>删除卷宗（含子树，移入回收站）</td><td><code>token, myid</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/update/</code></td><td>重命名 / 修改提取码 / 标签 / 个人备注 / 星标 / 公告空间展示</td><td><code>token, fileid, newname, newpwd?, tags?, remark?, starred?, hide_in_space?</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/updatetags/</code></td><td>只更新标签（最多 10 个，逗号分隔）</td><td><code>token, fileid, tags</code></td><td><code>success</code></td></tr>
            <tr><td class="ui-nowrap"><code>/apicommand/starfile/</code></td><td>只切换文件星标</td><td><code>token, fileid, starred(0|1)</code></td><td><code>success</code></td></tr>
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
          <p class="ui-muted ui-text-sm">上传前服务端预占配额并校验扩展名、MIME 与内容特征；危险扩展名（php/phtml/exe 等）与脚本标记内容会被拒绝。同一文件的分片可以并发或乱序提交，重复区间不会重复计入；只有所有分片齐全时才完成落库，单个分片失败不影响其余分片。</p>
        </div>
        <div>
          <h3 style="font-size:16px">直传上传 <code>POST /upload/init</code> + <code>POST /upload/complete</code></h3>
          <p class="ui-muted ui-text-sm">控制面负责鉴权、配额预占与地址签发，文件字节由客户端直传对象存储（5 MB/片，单文件上限 <?= (int)\App\Services\SettingsService::upload()['max_mb'] ?> MB，默认 100 MB，可在后台「上传限制」调整）。客户端可并发提交分片；若目标不支持直传，<code>init</code> 返回 <code>mode=proxy</code>，此时改用代理分片上传接口。</p>
          <ul class="announcement-list">
            <li><code>init</code> JSON：<code>{name,size,type,pwd,dic}</code>，鉴权头同 <code>/upload/</code>；返回 <code>upload_id</code> 与每片 <code>url</code>（预签名 PUT，1 小时有效）</li>
            <li>客户端并发 PUT 各 <code>url</code>（请求体为该片字节，建议 <code>Content-Type: application/octet-stream</code>），无需携带 token</li>
            <li><code>complete</code> JSON：<code>{upload_id}</code>；服务端校验已收到的片号与大小，全部齐全后合并、校验内容并落库。缺片时返回 <code>missing/mismatched</code>，可继续补传后再次提交完成</li>
            <li>传 <code>{upload_id, abort:true}</code> 可主动中止并释放配额；未完成的上传在超时后由定时任务清理，配额也会释放</li>
          </ul>
        </div>
      </div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-5)">
        <div>
          <h3 style="font-size:16px">下载分片租约 <code>GET /files/lease.php</code></h3>
          <p class="ui-muted ui-text-sm">用于大文件与限速场景：控制面返回短时有效的分片下载地址和建议等待时间，文件字节由存储服务直接提供；客户端按分片顺序拉取，不在一次请求中等待限速结束。控制台、分享空间与分享链接的下载均可使用该接口；本地存储文件会返回代理地址。</p>
          <ul class="announcement-list">
            <li>首次（控制台/分享空间文件）：<code>id=&lt;加密文件ID&gt;&amp;pwd=&lt;提取码&gt;</code>（复用 <code>/files/</code> 的提取码/访客次数/流量计费校验）；返回 <code>ticket</code></li>
            <li>首次（分享链接）：<code>share=&lt;链接token&gt;</code>（目录或多对象链接再传 <code>file=&lt;加密文件ID&gt;</code>），校验有效期/撤销/访问密码/开放对象/下载权限/文件范围；续租时服务端重新校验链接状态</li>
            <li>续租：<code>ticket=&lt;票据&gt;&amp;offset=&lt;下一字节偏移&gt;</code>；返回 <code>leases[{offset,end,bytes,range,url,expires_at}]</code> 与 <code>wait_ms</code>、<code>eof</code>、滚动新 <code>ticket</code>、<code>hi</code>、<code>granted</code></li>
            <li>票据约束：票据与签发主体绑定，跨主体使用或签名不匹配返回 401；<code>offset</code> 必须等于上一次响应中的 <code>hi</code>，重复或跳跃使用返回 409；<code>granted/max_bytes</code> 限制累计取阅量，<code>max_renew</code> 限制续租次数；票据 10 分钟滑动有效，每次成功后顺延；下载地址 60 秒有效</li>
            <li>客户端对 <code>url</code> 发起 GET 时必须携带与 <code>range</code> 完全一致的 <code>Range</code> 头，省略、扩大或缩小范围均返回 403；下载完成再以响应中的 <code>leases[0].end+1</code> 为 <code>offset</code>、以响应中的 <code>ticket</code> 续租</li>
            <li>返回 <code>wait_ms&gt;0</code> 时按建议毫秒数等待后再申请，此时不要推进 <code>offset</code>；返回 <code>503</code> 表示服务暂时不可用，退避后重新发起首次鉴权；<code>mode=proxy</code> 时改用响应中的代理下载地址</li>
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

    <section class="dossier" id="transfer-contract">
      <div class="section-head"><span class="section-head__num">04A</span><h2>传输失败处理与重试</h2></div>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">场景</th><th scope="col">响应</th><th scope="col">调用方处理</th></tr></thead>
          <tbody>
            <tr><td>文件不存在或已移入回收站</td><td class="ui-nowrap">404</td><td>重新获取文件编号，不要复用原编号重试</td></tr>
            <tr><td>提取码或分享密码不正确</td><td class="ui-nowrap">401 / 403</td><td>提示访问者重新输入，连续失败会触发限流</td></tr>
            <tr><td>票据无效、过期或主体不匹配</td><td class="ui-nowrap">401</td><td>丢弃当前票据，重新发起首次鉴权</td></tr>
            <tr><td>分片偏移与上次授权不衔接</td><td class="ui-nowrap">409</td><td>以响应中的 <code>expected</code> 作为下一次偏移；无法对齐时重新鉴权</td></tr>
            <tr><td>下载地址已过期</td><td class="ui-nowrap">403</td><td>使用当前票据重新申请租约，不要重试原地址</td></tr>
            <tr><td>需要限速等待</td><td class="ui-nowrap">200</td><td>按 <code>wait_ms</code> 等待后，使用同一票据与偏移重试</td></tr>
            <tr><td>服务暂时不可用</td><td class="ui-nowrap">503</td><td>按指数退避重试最多 3 次；仍失败则提示稍后再试</td></tr>
            <tr><td>配额或存储不足</td><td class="ui-nowrap">507</td><td>停止上传，引导用户清理空间或提升配额</td></tr>
          </tbody>
        </table>
      </div>
      <div class="ui-stack" style="margin-top:var(--space-5);gap:var(--space-3)">
        <div>
          <strong>字段约定</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px"><code>sizes</code> 单位为 MB（最多 6 位小数），<code>timei</code> 为本地时间字符串，<code>expires_at</code> 为秒级时间戳，<code>wait_ms</code> 为毫秒，<code>leases[].range</code> 格式为 <code>bytes=起始-结束</code>。加密编号与提取码请作为不透明字符串传递，不要自行拼接语义。</p>
        </div>
        <div>
          <strong>幂等与重复请求</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px">代理上传重复提交同一分片不会重复计入配额；<code>complete</code> 可重复提交，返回当前完成状态。租约请求对同一偏移重复提交会返回 409，这是防止旧票据重放的保护，重试前必须用响应中的 <code>hi</code>、<code>ticket</code> 更新本地状态。分享链接撤销或过期后，已签发的票据在下一次续租时立即失效。</p>
        </div>
        <div>
          <strong>调用顺序</strong>
          <p class="ui-muted ui-text-sm" style="margin-top:4px">上传按 <code>init</code> → 逐片 PUT → <code>complete</code> 顺序执行，任一分片失败可用 <code>abort:true</code> 中止整次上传后重新开始。下载按首次鉴权 → 按 <code>range</code> 拉取分片 → 用新票据续租循环执行，直到 <code>eof=true</code> 或已取字节达到文件大小。</p>
        </div>
      </div>
    </section>

    <section class="dossier" id="share">
      <div class="section-head"><span class="section-head__num">05</span><h2>分享链接（多对象 / 开放对象 / 有效期 / 权限 / 撤销）</h2></div>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">操作 / 路由</th><th scope="col">鉴权</th><th scope="col">说明</th></tr></thead>
          <tbody>
            <tr><td class="ui-nowrap"><code>POST /console/sharelinks.php</code></td><td>控制台会话 + CSRF</td><td>创建链接：单对象传 <code>resource_type(file|dir), resource_id</code>；批量传 <code>items[{resource_type,resource_id}]</code>；参数 <code>audience(public|login), expires_in(0|1|7|30 天), permission(view|download), password?</code></td></tr>
            <tr><td class="ui-nowrap"><code>POST /console/sharelink/update.php</code></td><td>控制台会话 + CSRF</td><td>调整已有链接：<code>id</code> 与 <code>audience, permission, expires_in, password?</code>（留空保持原密码）、<code>clear_password?</code>（清除密码）；未传字段保持不变</td></tr>
            <tr><td class="ui-nowrap"><code>POST /console/sharelink/revoke.php</code></td><td>控制台会话 + CSRF</td><td>撤销链接：<code>id</code>；撤销后立即失效</td></tr>
            <tr><td class="ui-nowrap"><code>GET /shared/&lt;token&gt;</code></td><td>公开或仅登录 / 访问密码</td><td>落地页：展示有效期、开放对象、权限与清单；过期/撤销/需登录返回友好状态页</td></tr>
            <tr><td class="ui-nowrap"><code>GET /shared/&lt;token&gt;/download</code></td><td>公开或仅登录 / 访问密码</td><td>仅 <code>permission=download</code> 且已解锁、满足开放对象时可用；目录或多对象链接需 <code>file=&lt;加密ID&gt;</code></td></tr>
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
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>curl -u 用户名:密码 -X PROPFIND \
  -H "Depth: 1" https://your-domain.example/dav/

curl -u 用户名:密码 -T ./report.txt \
  https://your-domain.example/dav/report.txt</code></pre>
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

    <section class="dossier" id="multikey">
      <div class="section-head"><span class="section-head__num">08</span><h2>多匙接入（MultiKey V1）</h2></div>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">多匙为单个文件提供「双独立公钥 + 互谓不透明 + 下载端现场一次性合成」的接入协议：A 半规则根 <code>pk_A</code> 由开发者在控制台为文件配置（<code>sk_A</code> 仅开发者离线持有，用于预签渠道证书 <code>A_attest</code>）；B 半见证根 <code>pk_B</code> 由独立见证签名服务保管 <code>sk_B</code> 并现场签发票据 <code>B_token</code>；下载端持有渠道私钥 <code>sk_c</code>，现场对互谓 transcript 签名生成一次性 <code>proof</code>。放行当且仅当 <code>P_A ∧ P_B</code> 同时成立；算法族与衍生位码公开可推导，不构成安全边界，阻断离线伪造的是双根分离与现场一次性票据。</p>
      <p class="ui-muted ui-text-sm" style="margin-top:var(--space-3)">完整字段定义、canonical JSON 规则、<code>feat</code> 四种方案、错误与重试策略、轮换撤销说明及 Python / Rust 参考实现见 <a href="/multikey-docs.php">多匙接入开发指南</a>。</p>
      <div class="ui-table-wrap" style="margin-top:var(--space-4)">
        <table class="ui-table">
          <thead><tr><th scope="col">端点</th><th scope="col">鉴权 / 请求</th><th scope="col">说明 / 返回</th></tr></thead>
          <tbody>
            <tr><td class="ui-nowrap"><code>GET /files/mk-challenge.php</code></td><td>同源；query <code>f, ch, pk_c</code></td><td><code>f</code> 为加密文件编号，<code>ch</code> 为渠道标识，<code>pk_c</code> 为 base64url(32B Ed25519 公钥)。返回 <code>{challenge, kid_a, kid_b, pk_a, family, algo{featureScheme,offsetModulus,offsetStride,complexity}, S, B_token, expires_at, server_time, ttl:60}</code>；<code>pk_a</code> 为当前文件公开策略公钥，<code>server_time</code> 供客户端校准 <code>proof.ts</code>；<code>B_token</code> 由独立见证签名服务现场签发，TTL 60 秒。</td></tr>
            <tr><td class="ui-nowrap"><code>POST /files/mk-auth.php</code></td><td>同源 + CSRF；JSON <code>{f, ch, challenge, B_token, cert, proof, pwd?}</code></td><td>一次认证：验证 <code>P_A ∧ P_B</code> 与互谓 proof → 原子核销 challenge/B_token → 进入既有下载校验（提取码、访客次数、流量计费、限速档位均保留）。成功返回与现有租约首次签发同构的 <code>{success, mode, ticket, name, size, offset, leases, wait_ms, eof, ...}</code>，可直接交给 <code>CSDTransfer</code> 续租下载。可选 <code>pwd</code> 透传原有提取码校验。</td></tr>
            <tr><td class="ui-nowrap"><code>POST /console/multikey/config.php</code></td><td>控制台会话 + CSRF；<code>{f, pk_a, pk_b}</code> 或 <code>{f, op:"disable"}</code></td><td>为文件保存/轮换双公钥（同事务旧策略停用、新策略启用，硬切换）或停用当前策略；归属取服务端会话，忽略请求体中的 uid。</td></tr>
            <tr><td class="ui-nowrap"><code>POST /console/multikey/rotate.php</code></td><td>控制台会话 + CSRF；<code>{f, pk_a, pk_b}</code></td><td>显式轮换双公钥；换任一公钥后旧凭证立即失效，需重新发布客户端证书与公钥。</td></tr>
            <tr><td class="ui-nowrap"><code>POST /console/multikey/revoke.php</code></td><td>控制台会话 + CSRF；<code>{kid_a, cert_id?, channel_id?, reason?}</code></td><td>撤销指定渠道证书（按 <code>cert_id</code> 或 <code>channel_id</code> 二选一），只影响该渠道，其余渠道继续可用。</td></tr>
          </tbody>
        </table>
      </div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-5)">
        <div>
          <h3 style="font-size:16px">双根与互谓锚点</h3>
          <ul class="announcement-list">
            <li><code>kid_a = sha256("csd-mk-v1-kidA|" + pk_A) 前 8 位十六进制</code>；<code>kid_b = sha256("csd-mk-v1-kidB|" + pk_B) 前 8 位</code>，与下载租约票据的 kid 域分隔不同。</li>
            <li>A 半算法族（公开）：<code>seed = HMAC-SHA256(key=pk_A, "csd-mk-v1-algo|" + file_id + "|" + kid_a)</code>；<code>featureScheme = seed[0] % 4</code>；<code>offsetModulus = 31 + (u16(seed[1..2]) % 97)</code>；<code>offsetStride = 1 + (u16(seed[1..2]) % 13)</code>；<code>complexity = seed[3] % 4 + 1</code>；<code>family = hex(seed[4..7])</code>；<code>rule_bits = hex(seed[8..15])</code>。</li>
            <li><code>S = sha256(file_id + "|" + ch + "|" + challenge + "|" + pk_c)</code>，由服务端在 challenge 阶段计算并签入 <code>B_token</code>，由下载端签入 <code>proof</code>；<code>file_id</code> 为解密后的文件原始编号（可在 <code>B_token.file_id</code> 读取）。</li>
            <li><code>cert_id = sha256(canonical(A_attest))</code>（canonical 为键按字典序递归排序、不转义 Unicode 与斜杠的 JSON）；<code>proof</code> 必须同时签入本次 <code>challenge</code>、<code>S</code> 与 <code>cert_id</code>，两半经此互谓交叉锁定。</li>
            <li><code>feat = Feature(featureScheme, challenge, pk_A, ch, ts, offsetModulus, offsetStride, complexity)</code>：四种确定性 HMAC-SHA256 与整数偏移方案（含 <code>complexity</code> 轮链式加固），服务端独立重算并比对；公开可推导，不是秘密。</li>
          </ul>
        </div>
        <div>
          <h3 style="font-size:16px">证书与现场证明格式</h3>
          <span class="micro-label">A_ATTEST（离线预签，不含任何会话量）</span>
          <pre style="margin-top:6px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>{
  "v": 1, "pol_a": "&lt;kid_a&gt;", "ch": "&lt;channel_id&gt;",
  "pk_c": "&lt;base64url(32B)&gt;", "cap": ["download"],
  "rule_bits": "&lt;hex&gt;", "nbf": 0, "exp": 0,
  "caveats": {"file_id": "&lt;file_id&gt;", "max_bytes": 0},
  "sig_a": "&lt;base64url(sign(sk_A, canonical))&gt;"
}</code></pre>
          <span class="micro-label" style="display:block;margin-top:var(--space-3)">PROOF（下载端现场一次性合成）</span>
          <pre style="margin-top:6px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>{
  "n": "&lt;challenge&gt;", "kid_a": "...", "kid_b": "...",
  "file_id": "...", "ch": "...", "S": "&lt;hex&gt;",
  "cert_id": "&lt;hex&gt;", "ts": 1730000000, "feat": "&lt;hex64&gt;",
  "sig": "&lt;base64url(sign(sk_c, canonical(proof无sig)))&gt;"
}</code></pre>
          <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)"><code>B_token</code> 由独立见证服务对 <code>{v,pol_b,file_id,ch,n,S,exp}</code> 签名（<code>sig_b</code>），TTL 60 秒、一次性核销；<code>proof.ts</code> 允许 ±300 秒时钟偏差；<code>caveats.weak_ip</code>/<code>weak_ua</code> 为 8 位十六进制弱绑定，仅在不一致时记录异常审计，不硬拒。</p>
        </div>
      </div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-5)">
        <div>
          <h3 style="font-size:16px">接入错误码</h3>
          <div class="ui-table-wrap">
            <table class="ui-table">
              <thead><tr><th scope="col">状态</th><th scope="col">场景</th><th scope="col">受控文案</th></tr></thead>
              <tbody>
                <tr><td class="ui-nowrap">401</td><td>任一半验签失败 / 证书无效 / 算法族或 feat 不匹配 / 无策略配置 / S 或 cert_id 不一致</td><td>接入凭证未通过验证</td></tr>
                <tr><td class="ui-nowrap">403</td><td>证书或渠道已撤销 / 策略已停用 / caveat 约束不满足</td><td>接入凭证已不可用</td></tr>
                <tr><td class="ui-nowrap">409</td><td>challenge 或 B_token 已核销、过期</td><td>接入验证已过期，请重试（SDK 默认自动重取 challenge 重试一次）</td></tr>
                <tr><td class="ui-nowrap">429</td><td>challenge / 见证签发 / 认证请求触发限流</td><td>接入请求过于频繁，请稍后再试</td></tr>
                <tr><td class="ui-nowrap">503</td><td>Redis 或独立见证签名服务不可达（不降级、不本地兜底签发）</td><td>接入服务暂时不可用，请稍后再试</td></tr>
              </tbody>
            </table>
          </div>
        </div>
        <div>
          <h3 style="font-size:16px">浏览器端 SDK</h3>
          <p class="ui-muted ui-text-sm">页面引入 <code>/ast/ui/multikey-client.js</code> 后：</p>
          <pre style="margin-top:8px;padding:var(--space-3);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code>const lease = await MultiKey.authenticate({
  f: "ENCRYPTED_FILE_ID", ch: "channel-1",
  cert: aAttest, sk_c: "base64url sk_c"
});
// 或直接走既有租约下载链路（CSDTransfer）：
await MultiKey.download({ f, ch, cert, sk_c, pwd: "" });

// 认证失败为结构化错误：err.status / err.code / err.retryable / err.message
try { await MultiKey.authenticate({ f, ch, cert, sk_c }); }
catch (err) { console.error(err.code, err.retryable, err.message); }</code></pre>
          <p class="ui-muted ui-text-xs" style="margin-top:var(--space-3)"><code>pk_a</code> 由 challenge 响应公开下发，SDK 默认无需手填；如显式传入则校验与策略一致。409 过期会按 <code>maxAttempts</code>（默认 2，范围 1~3）自动重新取 challenge 重试，<code>proof.ts</code> 以服务端 <code>server_time</code> 为基准校准。控制台文件设置弹窗「接入策略」区块可配置/轮换/停用双公钥并撤销渠道证书，状态栏显示 <code>file_id</code> 供离线签发证书；<code>sk_A</code> 由开发者保管、<code>sk_B</code> 由独立见证服务保管、<code>sk_c</code> 由下载端持有，本站只存两个公钥。换任一公钥会使全部既有客户端凭证失效，需要重新发布客户端。</p>
        </div>
      </div>
    </section>

    <section class="dossier dossier--accent" id="examples">
      <div class="section-head"><span class="section-head__num">09</span><h2>调用示例</h2></div>
      <div class="ui-grid ui-grid--2" style="margin-top:var(--space-4)">
        <div>
          <span class="micro-label">HTTP / CURL</span>
          <pre style="margin-top:8px;padding:var(--space-4);overflow:auto;background:var(--surface-2);border:1px solid var(--border)"><code># 1. 登录后从会话获取加密 token
curl -c cookies.txt -d "token=站点令牌&amp;account2=用户名&amp;password2=密码" \
  https://your-domain.example/calllog.php
curl -b cookies.txt https://your-domain.example/upload/token/

# 2. 调用 /apicommand/*
curl -H "Content-Type: application/json" \
  -d '{"token":"ENCRYPTED_TOKEN"}' \
  https://your-domain.example/apicommand/listfiles/</code></pre>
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

# 分享链接租约（目录或多对象链接再加 &amp;file=ENC_FILE_ID）
GET /files/lease.php?share=TOKEN&amp;offset=0</code></pre>
        </div>
      </div>
    </section>
  </main>
