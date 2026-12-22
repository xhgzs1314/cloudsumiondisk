/* P3 功能补齐 E2E：邮箱验证码/找回密码/改密全端退出、分享链接、订单页、搜索、预览、回收站、签到、批量与打包、标签图标、WebDAV、API 文档 */
const path = require('path');
const { execFileSync } = require('child_process');
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const BASE = 'http://127.0.0.1:8123';
const ROOT = path.join(__dirname, '..', '..');
const API_TOKEN = 'yhalpomxhys0183';
let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}
function pick(html, re, index = 1) { const m = html.match(re); return m ? m[index] : ''; }
function unescapeHtml(s) { return String(s || '').replace(/&amp;/g, '&').replace(/&#0?39;/g, "'").replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>'); }
function basicAuth(user, pass) { return 'Basic ' + Buffer.from(user + ':' + pass).toString('base64'); }
function formEncode(entries) {
  const p = new URLSearchParams();
  Object.keys(entries).forEach(k => {
    const v = entries[k];
    if (Array.isArray(v)) v.forEach(x => p.append(k + '[]', String(x)));
    else p.append(k, String(v));
  });
  return p.toString();
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  const stamp = Date.now().toString(36);
  const newUser = 'p3' + stamp.slice(-8);
  const newEmail = newUser + '@example.com';
  const file1 = 'p3-e2e-' + stamp + '.txt';
  const file2 = 'p3-e2e-b-' + stamp + '.txt';
  const content1 = 'P3 share preview content ' + stamp;
  const content2 = 'P3 batch second file ' + stamp;
  const folderName = 'P3图标卷宗' + stamp.slice(-4);
  const orderNo = 'P3E2E' + stamp.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 12) + '9';
  const createdLinks = [];

  try {
    // ============ 1. 公共页：API 文档、分享链接状态、WebDAV ============
    const anon = await browser.newContext();
    const docs = await anon.request.get(BASE + '/api-docs.php');
    const docsHtml = await docs.text();
    check('F-12 API 文档可访问且含鉴权/错误码/限流/WebDAV', docs.status() === 200
      && docsHtml.includes('API 文档') && docsHtml.includes('鉴权方式') && docsHtml.includes('错误码')
      && docsHtml.includes('限流规则') && docsHtml.includes('WebDAV'));

    const seedLink = await anon.request.get(BASE + '/shared/aabbccdd11223344aabbccdd11223344');
    check('F-03 种子有效分享链接落地页', seedLink.status() === 200 && (await seedLink.text()).includes('云端归档规范.md'));
    const expiredSeed = await anon.request.get(BASE + '/shared/ffeeddcc55667788ffeeddcc55667788');
    check('F-03 过期分享链接友好提示', expiredSeed.status() === 200 && (await expiredSeed.text()).includes('已过期'));
    const missingSeed = await anon.request.get(BASE + '/shared/00000000000000000000000000000000', { maxRedirects: 0 });
    check('F-03 不存在的分享链接 404', missingSeed.status() === 404, 'status=' + missingSeed.status());

    // WebDAV HTTP 链路
    const davNoAuth = await anon.request.fetch(BASE + '/dav/', { method: 'PROPFIND', headers: { Depth: '1' } });
    check('F-11 WebDAV 未认证 401 且带 WWW-Authenticate', davNoAuth.status() === 401 && /Basic/.test(davNoAuth.headers()['www-authenticate'] || ''), 'status=' + davNoAuth.status());
    const davBadAuth = await anon.request.fetch(BASE + '/dav/', { method: 'OPTIONS', headers: { Authorization: basicAuth('archivist', 'wrong-pass') } });
    check('F-11 WebDAV 错误密码 401', davBadAuth.status() === 401, 'status=' + davBadAuth.status());
    const davHeaders = { Authorization: basicAuth('archivist', 'demo-only') };
    const davOptions = await anon.request.fetch(BASE + '/dav/', { method: 'OPTIONS', headers: davHeaders });
    check('F-11 WebDAV OPTIONS 200 且声明 DAV', davOptions.status() === 200 && String(davOptions.headers()['dav'] || '').includes('1'), 'status=' + davOptions.status());
    const davMkcol = await anon.request.fetch(BASE + '/dav/p3dav', { method: 'MKCOL', headers: davHeaders });
    check('F-11 WebDAV MKCOL 201', davMkcol.status() === 201, 'status=' + davMkcol.status());
    const davPut = await anon.request.fetch(BASE + '/dav/p3dav/hello.txt', { method: 'PUT', headers: { ...davHeaders, 'Content-Type': 'text/plain' }, data: 'dav-content' });
    check('F-11 WebDAV PUT 201', davPut.status() === 201, 'status=' + davPut.status());
    const davGet = await anon.request.fetch(BASE + '/dav/p3dav/hello.txt', { method: 'GET', headers: davHeaders });
    check('F-11 WebDAV GET 内容一致', davGet.status() === 200 && (await davGet.text()) === 'dav-content');
    const davPropfind = await anon.request.fetch(BASE + '/dav/p3dav/', { method: 'PROPFIND', headers: { ...davHeaders, Depth: '1' } });
    const davXml = await davPropfind.text();
    check('F-11 WebDAV PROPFIND 207 列出文件', davPropfind.status() === 207 && davXml.includes('hello.txt') && davXml.includes('multistatus'));
    const davMove = await anon.request.fetch(BASE + '/dav/p3dav/hello.txt', { method: 'MOVE', headers: { ...davHeaders, Destination: BASE + '/dav/p3dav/moved.txt' } });
    check('F-11 WebDAV MOVE 201', davMove.status() === 201, 'status=' + davMove.status());
    const davOld = await anon.request.fetch(BASE + '/dav/p3dav/hello.txt', { method: 'GET', headers: davHeaders });
    check('F-11 WebDAV MOVE 后旧路径 404', davOld.status() === 404, 'status=' + davOld.status());
    const davCopy = await anon.request.fetch(BASE + '/dav/p3dav/moved.txt', { method: 'COPY', headers: { ...davHeaders, Destination: BASE + '/dav/davcopy.txt' } });
    check('F-11 WebDAV COPY 201', davCopy.status() === 201, 'status=' + davCopy.status());
    const davCopyGet = await anon.request.fetch(BASE + '/dav/davcopy.txt', { method: 'GET', headers: davHeaders });
    check('F-11 WebDAV COPY 后可读取', davCopyGet.status() === 200 && (await davCopyGet.text()) === 'dav-content');
    const davDel = await anon.request.fetch(BASE + '/dav/davcopy.txt', { method: 'DELETE', headers: davHeaders });
    check('F-11 WebDAV DELETE 204', davDel.status() === 204, 'status=' + davDel.status());
    const davTraversal = await anon.request.fetch(BASE + '/dav/a%5Cb', { method: 'GET', headers: davHeaders });
    check('F-11 WebDAV 路径穿越拒绝', davTraversal.status() === 400, 'status=' + davTraversal.status());
    const davPhp = await anon.request.fetch(BASE + '/dav/bad.php', { method: 'PUT', headers: { ...davHeaders, 'Content-Type': 'text/plain' }, data: 'x' });
    check('F-11 WebDAV 危险扩展名拒绝', davPhp.status() === 415, 'status=' + davPhp.status());

    // ============ 2. 馆长真实登录、上传文件、预览、检索 ============
    const ctxA = await browser.newContext();
    const pageA = await ctxA.newPage();
    const loginA = await ctxA.request.post(BASE + '/calllog.php', { form: { token: API_TOKEN, account2: 'archivist', password2: 'demo-only' }, maxRedirects: 0 });
    check('馆长上下文真实登录成功', /登录成功/.test(await loginA.text()));
    await pageA.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    let uploadHtml = await pageA.content();
    check('控制台下发 CSRF meta 与 token', /name="csrf-token"/.test(uploadHtml) && /_session_token_encdio\s*=\s*"([^"]+)"/.test(uploadHtml));
    const csrfA = pick(uploadHtml, /name="csrf-token" content="([^"]+)"/);
    const encTokenA = pick(uploadHtml, /_session_token_encdio\s*=\s*"([^"]+)"/);

    async function apiUpload(name, content) {
      const size = Buffer.byteLength(content);
      const resp = await ctxA.request.post(BASE + '/upload/', {
        headers: {
          'Content-Range': `bytes 0-${size - 1}/${size}`,
          'Content-Type': 'application/octet-stream; charset=ISO-8859-1',
          'x-file-token-s': encTokenA,
          'x-file-token-e': 'AC2026',
          'x-file-password': 'null',
          'x-file-chunkindex': '1',
          'x-file-totalchunks': '1',
          'x-file-uploadid': 'p3e2e-' + Date.now() + '-' + Math.random().toString(36).slice(2, 7),
          'x-file-dicid': '/',
          'x-file-name': encodeURIComponent(name),
          'x-file-type': 'text/plain',
          'x-file-sizeall': String(size),
        },
        data: content,
      });
      return resp.json().catch(() => ({}));
    }
    const up1 = await apiUpload(file1, content1);
    check('F-09 真实上传文件成功', up1.success === true, JSON.stringify(up1));

    const list1 = await ctxA.request.post(BASE + '/apicommand/listfiles/', { data: { token: encTokenA, userid: 'FORGED' } });
    const listJson = await list1.json();
    const item1 = (listJson.data || []).find(x => x.names === file1);
    check('API 列表可检索到新上传文件', !!item1);
    const encId1 = item1 ? item1.id : '';

    // 读取原始文件 id（用于分享/批量/标签接口）
    await pageA.goto(BASE + '/console/shares.php', { waitUntil: 'domcontentloaded' });
    const sharesHtml = await pageA.content();
    const rawId1 = pick(sharesHtml, new RegExp('value="file:([^"]+)">\\[文件\\] ' + file1.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
    check('分享页可选到新上传文件（原始 id）', rawId1.length > 0);

    // 预览抽屉交互（F-06）
    await pageA.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    check('上传页渲染新文件与操作按钮', (await pageA.content()).includes(file1) && (await pageA.locator('[data-preview-file]').count()) >= 1);
    const previewBtn = pageA.locator('.file-item', { hasText: file1 }).locator('[data-preview-file]').first();
    await previewBtn.click();
    await pageA.waitForSelector('.ui-drawer .p3-preview-text', { timeout: 8000 });
    const drawerText = await pageA.locator('.ui-drawer .p3-preview-text').textContent();
    check('F-06 在线预览抽屉展示文本内容', (drawerText || '').includes('P3 share preview content'));
    await pageA.keyboard.press('Escape');
    await pageA.waitForTimeout(150);
    check('F-06 Esc 关闭预览抽屉', (await pageA.locator('.ui-drawer').count()) === 0);

    // 预览权限：匿名 401，其他用户 403
    const prevAnon = await anon.request.get(BASE + '/files/preview.php?id=' + encodeURIComponent(encId1));
    check('F-06 预览匿名拒绝 401', prevAnon.status() === 401, 'status=' + prevAnon.status());
    const prevOwner = await ctxA.request.get(BASE + '/files/preview.php?id=' + encodeURIComponent(encId1));
    check('F-06 预览本人 200 内容正确', prevOwner.status() === 200 && (await prevOwner.text()) === content1);

    // 视频预览 Range 支持（F-06）
    const file3 = 'p3-e2e-v-' + stamp + '.mp4';
    const content3 = '0123456789abcdef';
    const up3 = await apiUpload(file3, content3);
    const listV = await (await ctxA.request.post(BASE + '/apicommand/listfiles/', { data: { token: encTokenA } })).json();
    const itemV = (listV.data || []).find(x => x.names === file3);
    check('F-06 视频示例文件上传成功', up3.success === true && !!itemV);
    const encIdV = itemV ? itemV.id : '';
    const rangeResp = await ctxA.request.get(BASE + '/files/preview.php?id=' + encodeURIComponent(encIdV), { headers: { Range: 'bytes=0-3' } });
    check('F-06 视频 Range 返回 206 与正确片段', rangeResp.status() === 206
      && rangeResp.headers()['content-range'] === 'bytes 0-3/16'
      && (await rangeResp.text()) === '0123', 'status=' + rangeResp.status() + ' range=' + (rangeResp.headers()['content-range'] || ''));

    // 标签 + 图标 + 搜索（F-05/F-10）
    const tagResp = await ctxA.request.post(BASE + '/apicommand/updatetags/', { data: { token: encTokenA, fileid: encId1, tags: 'e2e标签, 测试' } });
    check('F-10 更新文件标签成功', (await tagResp.json().catch(() => ({}))).success === true);
    const mkFolder = await ctxA.request.post(BASE + '/apicommand/extheme/', { data: { token: encTokenA, newname: folderName, fatherid: '/' } });
    const mkFolderJson = await mkFolder.json();
    const folderId = mkFolderJson.success ? String(mkFolderJson.message || '') : '';
    check('F-10 新建卷宗成功', mkFolderJson.success === true && folderId.length > 0);
    const iconResp = await ctxA.request.post(BASE + '/apicommand/updatefoldername/', { data: { token: encTokenA, fileid: folderId, newname: folderName, icon: '✦' } });
    check('F-10 更新卷宗图标成功', (await iconResp.json().catch(() => ({}))).success === true);

    await pageA.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const uploadHtml2 = await pageA.content();
    check('F-10 上传页展示标签与卷宗图标', uploadHtml2.includes('e2e标签') && uploadHtml2.includes(folderName) && uploadHtml2.includes('✦'));
    // 设置弹窗回填标签/图标（F-10 UI 交互）
    await pageA.locator('.file-item', { hasText: file1 }).locator('#edit_ico_one_file').first().click();
    await pageA.waitForSelector('#pop1_updatename_file', { state: 'visible', timeout: 5000 });
    check('F-10 文件设置弹窗回填标签', (await pageA.locator('#filetags').inputValue()) === 'e2e标签,测试');
    await pageA.locator('#pop2_updatename_folder_falsebtn').click();
    await pageA.waitForTimeout(350);
    await pageA.locator('.file-item', { hasText: folderName }).locator('#edit_ico_one_folder').first().click();
    await pageA.waitForSelector('#pop1_updatename_folder', { state: 'visible', timeout: 5000 });
    check('F-10 卷宗设置弹窗回填图标', (await pageA.locator('#foldericonnew').inputValue()) === '✦');
    await pageA.locator('#pop1_updatename_folder_falsebtn').click();
    await pageA.waitForTimeout(350);

    await pageA.goto(BASE + '/console/search.php?q=' + encodeURIComponent('p3-e2e-' + stamp), { waitUntil: 'domcontentloaded' });
    let searchHtml = await pageA.content();
    check('F-05 服务端搜索按文件名命中', searchHtml.includes(file1) && searchHtml.includes('命中 1 项'));
    check('F-05 搜索页含类型/时间/大小/标签筛选控件', ['name="type"', 'name="date_from"', 'name="date_to"', 'name="size_min"', 'name="size_max"', 'name="tag"'].every(x => searchHtml.includes(x)));
    await pageA.goto(BASE + '/console/search.php?tag=' + encodeURIComponent('e2e标签'), { waitUntil: 'domcontentloaded' });
    check('F-05/F-10 按标签搜索命中', (await pageA.content()).includes(file1));
    await pageA.goto(BASE + '/console/search.php?q=' + encodeURIComponent(file1) + '&type=image', { waitUntil: 'domcontentloaded' });
    const noMatchHtml = await pageA.content();
    check('F-05 类型过滤排除不匹配文件', noMatchHtml.includes('命中 0 项') && noMatchHtml.includes('没有匹配的档案'));
    await pageA.keyboard.press('/');
    const searchFocused = await pageA.evaluate(() => !!document.activeElement && document.activeElement.hasAttribute('data-ui-search'));
    check('F-05 按 / 唤起搜索框焦点', searchFocused);

    // ============ 3. F-03 分享链接（密码/权限/撤销/预览/下载） ============
    const createLink = async (payload) => {
      const resp = await ctxA.request.post(BASE + '/console/sharelinks.php', {
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfA },
        data: payload,
      });
      return resp.json().catch(() => ({}));
    };
    const noCsrfLink = await ctxA.request.post(BASE + '/console/sharelinks.php', { data: { resource_type: 'file', resource_id: rawId1 } });
    check('F-03 创建分享链接缺 CSRF 403', noCsrfLink.status() === 403, 'status=' + noCsrfLink.status());

    const link1 = await createLink({ resource_type: 'file', resource_id: rawId1, expires_in: 1, permission: 'download', password: 'e2epass' });
    check('F-03 创建带密码可下载分享链接', link1.success === true && /\/shared\/[a-f0-9]{32}/.test(link1.data?.url || ''), JSON.stringify(link1));
    const token1 = (link1.data?.url || '').split('/shared/')[1] || '';
    if (link1.data?.id) createdLinks.push(link1.data.id);

    const gateCtx = await browser.newContext();
    const gatePage = await gateCtx.newPage();
    await gatePage.goto(BASE + '/shared/' + token1, { waitUntil: 'domcontentloaded' });
    let gateHtml = await gatePage.content();
    check('F-03 带密码分享落地页先展示密码门', gateHtml.includes('查验访问密码') && !gateHtml.includes(content1));
    const gateCsrf = pick(gateHtml, /name="csrf_token" value="([^"]+)"/);
    const wrongGate = await gatePage.request.post(BASE + '/shared/' + token1, { form: { link_password: 'wrongpass', csrf_token: gateCsrf }, maxRedirects: 0 });
    check('F-03 分享错误访问密码被拒', wrongGate.status() === 200 && (await wrongGate.text()).includes('访问密码不正确'));
    const lockedPrev = await gateCtx.request.get(BASE + '/files/preview.php?id=' + encodeURIComponent(encId1) + '&share=' + token1);
    check('F-03 未解锁分享预览 403', lockedPrev.status() === 403, 'status=' + lockedPrev.status());
    const okGate = await gatePage.request.post(BASE + '/shared/' + token1, { form: { link_password: 'e2epass', csrf_token: gateCsrf }, maxRedirects: 0 });
    check('F-03 分享正确访问密码通过', okGate.status() === 302, 'status=' + okGate.status());
    await gatePage.goto(BASE + '/shared/' + token1, { waitUntil: 'domcontentloaded' });
    const unlockedHtml = await gatePage.content();
    check('F-03 解锁后落地页展示文件与预览下载入口', unlockedHtml.includes(file1) && unlockedHtml.includes('下载文件') && unlockedHtml.includes('在线预览'));
    const linkPrevUrl = unescapeHtml(pick(unlockedHtml, /data-preview-url="([^"]+)"/));
    const linkPrev = await gateCtx.request.get(BASE + linkPrevUrl);
    check('F-03 分享链接预览可访问', linkPrev.status() === 200 && (await linkPrev.text()) === content1);
    const linkDl = await gateCtx.request.get(BASE + '/shared/' + token1 + '/download');
    check('F-03 分享链接下载内容正确', linkDl.status() === 200 && (await linkDl.text()) === content1);
    await gatePage.locator('[data-preview-file]').first().click();
    await gatePage.waitForSelector('.ui-drawer .p3-preview-text', { timeout: 8000 });
    check('F-03 分享落地页预览抽屉可用', ((await gatePage.locator('.ui-drawer .p3-preview-text').textContent()) || '').includes('P3 share preview content'));

    const link2 = await createLink({ resource_type: 'file', resource_id: rawId1, expires_in: 7, permission: 'view', password: '' });
    check('F-03 创建只读分享链接', link2.success === true);
    const token2 = (link2.data?.url || '').split('/shared/')[1] || '';
    if (link2.data?.id) createdLinks.push(link2.data.id);
    const viewPage = await gateCtx.request.get(BASE + '/shared/' + token2);
    const viewHtml = await viewPage.text();
    check('F-03 只读分享展示仅查看状态', viewHtml.includes('仅在线查看') && !viewHtml.includes('下载文件'));
    const viewDl = await gateCtx.request.get(BASE + '/shared/' + token2 + '/download', { maxRedirects: 0 });
    check('F-03 只读分享禁止下载', viewDl.status() === 200 && (await viewDl.text()).includes('未开放下载'));
    const viewPrev = await gateCtx.request.get(BASE + '/files/preview.php?id=' + encodeURIComponent(encId1) + '&share=' + token2);
    check('F-03 只读分享允许预览', viewPrev.status() === 200 && (await viewPrev.text()) === content1);

    const revoke1 = await ctxA.request.post(BASE + '/console/sharelink/revoke.php', {
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfA }, data: { id: link1.data.id },
    });
    check('F-03 撤销分享链接成功', (await revoke1.json().catch(() => ({}))).success === true);
    await gatePage.goto(BASE + '/shared/' + token1, { waitUntil: 'domcontentloaded' });
    check('F-03 撤销后落地页显示已撤销', (await gatePage.content()).includes('已被分享者撤销'));

    // ============ 4. F-04 订单状态页 ============
    await pageA.goto(BASE + '/console/orders.php', { waitUntil: 'domcontentloaded' });
    const ordersHtml = await pageA.content();
    check('F-04 订单页展示历史已支付订单', ordersHtml.includes('CS20261219001') && ordersHtml.includes('已支付'));
    const checkout = await ctxA.request.post(BASE + '/pay-api/yzf/epayapi.php', {
      form: {
        csrf_token: csrfA, rmoney: orderNo, param: 'e2e-contact', sname: '会员天数订单Vx',
        wherefrompage: '/console/vips.php', type: 'alipay', ifcheckwrite: 'w',
      },
      maxRedirects: 0,
    });
    check('F-04 发起支付写入 pending 订单', checkout.status() === 200 && (await checkout.text()).includes('dopay'));
    await pageA.goto(BASE + '/console/orders.php', { waitUntil: 'domcontentloaded' });
    const pendingHtml = await pageA.content();
    check('F-04 订单页展示新待支付订单', pendingHtml.includes(orderNo) && pendingHtml.includes('待支付'));
    const refreshOrder = await ctxA.request.post(BASE + '/console/orderstatus.php', {
      form: { csrf_token: csrfA, order_no: orderNo }, maxRedirects: 0,
    });
    check('F-04 刷新订单状态重定向回订单页', refreshOrder.status() === 303 && (refreshOrder.headers()['location'] || '').includes('/console/orders.php'), 'status=' + refreshOrder.status());

    // ============ 5. F-09/F-07 批量、回收站与队列打包 ============
    const up2 = await apiUpload(file2, content2);
    check('F-09 上传第二个文件成功', up2.success === true, JSON.stringify(up2));
    const list2 = await (await ctxA.request.post(BASE + '/apicommand/listfiles/', { data: { token: encTokenA } })).json();
    const item2 = (list2.data || []).find(x => x.names === file2);
    check('第二个文件可检索', !!item2);
    const encId2 = item2 ? item2.id : '';

    await pageA.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    check('F-09 批量工具条默认隐藏', await pageA.locator('[data-batch-bar]').isHidden());
    const row2 = pageA.locator('.file-item', { hasText: file2 });
    await row2.locator('input.p3-select[data-kind="file"]').check();
    check('F-09 勾选后批量工具条出现并计数', await pageA.locator('[data-batch-bar]').isVisible()
      && ((await pageA.locator('[data-batch-count]').textContent()) || '').includes('已选 1 项'));

    const batchPost = async (payload) => {
      const resp = await ctxA.request.post(BASE + '/console/batch.php', {
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfA }, data: payload,
      });
      return resp.json().catch(() => ({}));
    };
    const moveRes = await batchPost({ action: 'move', file_ids: [encId2], dir_ids: [], target: folderId });
    check('F-09 批量移动文件成功', moveRes.success === true && moveRes.moved_files === 1, JSON.stringify(moveRes));
    const list3 = await (await ctxA.request.post(BASE + '/apicommand/listfiles/', { data: { token: encTokenA } })).json();
    const item2Moved = (list3.data || []).find(x => x.id === encId2);
    check('F-09 文件已移动到目标卷宗', !!item2Moved && item2Moved.isdic === folderId);

    // F-03 目录分享链接：落地页列目录内容、范围内预览与下载
    const dirLink = await createLink({ resource_type: 'dir', resource_id: folderId, expires_in: 7, permission: 'download', password: '' });
    check('F-03 创建卷宗分享链接', dirLink.success === true && /\/shared\/[a-f0-9]{32}/.test(dirLink.data?.url || ''), JSON.stringify(dirLink));
    const dirToken = (dirLink.data?.url || '').split('/shared/')[1] || '';
    if (dirLink.data?.id) createdLinks.push(dirLink.data.id);
    const dirLanding = await anon.request.get(BASE + '/shared/' + dirToken);
    const dirLandingHtml = await dirLanding.text();
    check('F-03 卷宗分享链接落地页列出文件', dirLanding.status() === 200 && dirLandingHtml.includes(file2) && dirLandingHtml.includes('下载'));
    const dirFileHref = unescapeHtml(pick(dirLandingHtml, /href="(\/shared\/[a-z0-9]+\/download\?file=[^"]+)"/));
    const dirFileDl = await anon.request.get(BASE + dirFileHref);
    check('F-03 卷宗分享链接下载范围内文件', dirFileHref.length > 0 && dirFileDl.status() === 200 && (await dirFileDl.text()) === content2);
    const dirPrevUrl = unescapeHtml(pick(dirLandingHtml, /data-preview-url="([^"]+)"/));
    const dirPrev = await anon.request.get(BASE + dirPrevUrl);
    check('F-03 卷宗分享链接预览范围内文件', dirPrev.status() === 200 && (await dirPrev.text()) === content2);

    const exportRes = await batchPost({ action: 'download', file_ids: [encId1, encId2], dir_ids: [] });
    check('F-09 创建队列打包任务', exportRes.success === true && /^[a-f0-9]{24}$/.test(exportRes.id || ''), JSON.stringify(exportRes));
    check('F-09 打包初始状态 pending', exportRes.status === 'pending');
    execFileSync('php', ['bin/worker.php', '--max=50'], { cwd: ROOT, timeout: 30000 });
    let exportStatus = null;
    for (let i = 0; i < 10; i++) {
      const st = await ctxA.request.get(BASE + '/console/batch.php?status=' + encodeURIComponent(exportRes.id || 'x'));
      exportStatus = await st.json().catch(() => ({}));
      if (exportStatus.status === 'ready' || exportStatus.status === 'failed') break;
      await new Promise(r => setTimeout(r, 300));
    }
    check('F-09 队列 worker 打包完成', exportStatus && exportStatus.status === 'ready' && exportStatus.file_count === 2, JSON.stringify(exportStatus));
    const zipResp = await ctxA.request.get(BASE + (exportStatus?.download || '/files/export.php?id=missing'));
    const zipBuf = await zipResp.body();
    check('F-09 下载 ZIP 且为有效压缩包', zipResp.status() === 200 && zipBuf.length > 4 && zipBuf.slice(0, 2).toString() === 'PK');

    const delBatch = await batchPost({ action: 'delete', file_ids: [encId2], dir_ids: [] });
    check('F-09 批量删除进入回收站', delBatch.success === true && delBatch.deleted_files === 1, JSON.stringify(delBatch));
    await pageA.goto(BASE + '/console/trash.php', { waitUntil: 'domcontentloaded' });
    let trashHtml = await pageA.content();
    check('F-07 回收站展示已删除文件与剩余天数', trashHtml.includes(file2) && trashHtml.includes('天'));
    const trashCsrf = pick(trashHtml, /name="csrf_token" value="([^"]+)"/);
    const restoreResp = await ctxA.request.post(BASE + '/console/trash.php', {
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      data: formEncode({ csrf_token: trashCsrf, action: 'restore', file_ids: [encId2] }),
      maxRedirects: 0,
    });
    check('F-07 回收站恢复文件成功跳转', restoreResp.status() === 303 && (restoreResp.headers()['location'] || '').includes('ok=1'), 'status=' + restoreResp.status());
    await pageA.goto(BASE + '/console/search.php?q=' + encodeURIComponent(file2), { waitUntil: 'domcontentloaded' });
    check('F-07 恢复后文件重新可见', (await pageA.content()).includes(file2));

    // 再次删除并彻底删除
    await batchPost({ action: 'delete', file_ids: [encId2], dir_ids: [] });
    await pageA.goto(BASE + '/console/trash.php', { waitUntil: 'domcontentloaded' });
    trashHtml = await pageA.content();
    const trashCsrf2 = pick(trashHtml, /name="csrf_token" value="([^"]+)"/);
    const purgeResp = await ctxA.request.post(BASE + '/console/trash.php', {
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      data: formEncode({ csrf_token: trashCsrf2, action: 'purge', file_ids: [encId2] }),
      maxRedirects: 0,
    });
    check('F-07 回收站彻底删除成功跳转', purgeResp.status() === 303 && (purgeResp.headers()['location'] || '').includes('ok=1'), 'status=' + purgeResp.status());
    await pageA.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    check('F-07 彻底删除后文件不可见', !(await pageA.content()).includes(file2));

    // ============ 6. F-01/F-02/F-08 注册、签到、改密全端退出、找回密码 ============
    const ctxN = await browser.newContext();
    const pageN = await ctxN.newPage();
    await pageN.goto(BASE + '/console/login.php', { waitUntil: 'domcontentloaded' });
    let loginHtml = await pageN.content();
    check('F-01 登录页移除前端伪图形验证码并含邮箱验证码按钮', !loginHtml.includes('accoutcode') && loginHtml.includes('id="getmail"') && loginHtml.includes('id="reset-form"'));
    let csrfN = pick(loginHtml, /name="csrf_token" value="([^"]+)"/);
    check('F-01 登录/注册页下发 CSRF', csrfN.length > 10);

    const codeNoCsrf = await anon.request.post(BASE + '/console/emailcode.php', { data: { purpose: 'register', email: newEmail, csrf_token: 'bad' } });
    check('F-01 发送验证码缺 CSRF 拒绝', codeNoCsrf.status() === 403, 'status=' + codeNoCsrf.status());
    const sendReg = await ctxN.request.post(BASE + '/console/emailcode.php', {
      headers: { 'Content-Type': 'application/json' }, data: { purpose: 'register', email: newEmail, csrf_token: csrfN },
    });
    const sendRegJson = await sendReg.json().catch(() => ({}));
    check('F-01 服务端发送注册邮箱验证码', sendReg.status() === 200 && sendRegJson.success === true && /^\d{6}$/.test(sendRegJson.debug_code || ''), JSON.stringify(sendRegJson));
    const regCode = sendRegJson.debug_code || '';
    const badReg = await ctxN.request.post(BASE + '/callreg.php', {
      form: { account: newUser, password: 'e2epass123', mail: newEmail, mail_code: regCode === '000000' ? '111111' : '000000', token: API_TOKEN, csrf_token: csrfN },
      maxRedirects: 0,
    });
    check('F-01 错误邮箱验证码注册被拒', (await badReg.text()).includes('验证码'));
    // 错误验证码消耗后需重新发送（邮箱维度 8 次/小时足够）
    const sendReg2 = await ctxN.request.post(BASE + '/console/emailcode.php', {
      headers: { 'Content-Type': 'application/json' }, data: { purpose: 'register', email: newEmail, csrf_token: csrfN },
    });
    const sendRegJson2 = await sendReg2.json().catch(() => ({}));
    const reg = await ctxN.request.post(BASE + '/callreg.php', {
      form: { account: newUser, password: 'e2epass123', mail: newEmail, mail_code: sendRegJson2.debug_code || '', token: API_TOKEN, csrf_token: csrfN },
      maxRedirects: 0,
    });
    const regHtml = await reg.text();
    check('F-01 服务端验证码注册成功', reg.status() === 200 && regHtml.includes('注册成功'), regHtml.slice(0, 120));
    const dupReg = await ctxN.request.post(BASE + '/callreg.php', {
      form: { account: newUser, password: 'e2epass123', mail: newEmail, mail_code: sendRegJson2.debug_code || '', token: API_TOKEN, csrf_token: csrfN },
      maxRedirects: 0,
    });
    check('F-01 重复注册被拒（验证码不可复用）', !(await dupReg.text()).includes('注册成功'));

    const loginN = await ctxN.request.post(BASE + '/calllog.php', {
      form: { token: API_TOKEN, account2: newUser, password2: 'e2epass123' }, maxRedirects: 0,
    });
    check('新注册用户真实登录成功', /登录成功/.test(await loginN.text()));
    await pageN.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const nHtml = await pageN.content();
    const csrfN2 = pick(nHtml, /name="csrf-token" content="([^"]+)"/);
    const encTokenN = pick(nHtml, /_session_token_encdio\s*=\s*"([^"]+)"/);
    check('新用户控制台可访问并下发凭证', csrfN2.length > 10 && encTokenN.length > 10);

    // F-08 签到
    const sign1 = await ctxN.request.post(BASE + '/apicommand/qdlunder/', { data: { token: encTokenN } });
    const sign1Json = await sign1.json().catch(() => ({}));
    check('F-08 签到成功并奖励流量额度（MB 文案）', sign1Json.success === true && /MB/.test(sign1Json.message || '')
      && sign1Json.delta_mb >= 100 && sign1Json.delta_mb <= 307 && sign1Json.rate_gb > 0.5, JSON.stringify(sign1Json));
    const sign2 = await ctxN.request.post(BASE + '/apicommand/qdlunder/', { data: { token: encTokenN } });
    const sign2Json = await sign2.json().catch(() => ({}));
    check('F-08 同日重复签到被拒', sign2Json.success === false && /已签到/.test(sign2Json.message || ''));

    // F-02 控制台改密 + 全端退出
    const chgWrong = await ctxN.request.post(BASE + '/console/changepassword.php', {
      form: { csrf_token: csrfN2, old_password: 'wrong-old', new_password: 'newpass456', confirm_password: 'newpass456' }, maxRedirects: 0,
    });
    check('F-02 改密旧密码错误被拒', (await chgWrong.text()).includes('旧密码错误'));
    const chgMismatch = await ctxN.request.post(BASE + '/console/changepassword.php', {
      form: { csrf_token: csrfN2, old_password: 'e2epass123', new_password: 'newpass456', confirm_password: 'different' },
      maxRedirects: 0,
    });
    check('F-02 改密两次密码不一致被拒', (await chgMismatch.text()).includes('两次输入'));
    const chgOk = await ctxN.request.post(BASE + '/console/changepassword.php', {
      form: { csrf_token: csrfN2, old_password: 'e2epass123', new_password: 'newpass456', confirm_password: 'newpass456' }, maxRedirects: 0,
    });
    const chgOkHtml = await chgOk.text();
    check('F-02 控制台改密成功并提示重新登录', chgOk.status() === 200 && chgOkHtml.includes('密码已更新'));
    const oldToken = await ctxN.request.post(BASE + '/apicommand/listfiles/', { data: { token: encTokenN } });
    check('F-02 改密后旧 API token 立即失效 401', oldToken.status() === 401, 'status=' + oldToken.status());
    await pageN.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    check('F-02 改密后旧会话被强退到登录页', new URL(pageN.url()).pathname === '/console/login.php', 'url=' + pageN.url());
    const oldLogin = await ctxN.request.post(BASE + '/calllog.php', { form: { token: API_TOKEN, account2: newUser, password2: 'e2epass123' }, maxRedirects: 0 });
    check('F-02 旧密码登录失败', !/登录成功/.test(await oldLogin.text()));

    // F-01 找回密码闭环
    await pageN.goto(BASE + '/console/login.php', { waitUntil: 'domcontentloaded' });
    const resetPageHtml = await pageN.content();
    const csrfReset = pick(resetPageHtml, /name="csrf_token" value="([^"]+)"/);
    const sendReset = await ctxN.request.post(BASE + '/console/emailcode.php', {
      headers: { 'Content-Type': 'application/json' }, data: { purpose: 'reset', email: newEmail, csrf_token: csrfReset },
    });
    const sendResetJson = await sendReset.json().catch(() => ({}));
    check('F-01 发送找回密码邮箱验证码', sendReset.status() === 200 && sendResetJson.success === true && /^\d{6}$/.test(sendResetJson.debug_code || ''), JSON.stringify(sendResetJson));
    const resetResp = await ctxN.request.post(BASE + '/resetpassword.php', {
      form: { csrf_token: csrfReset, mail: newEmail, mail_code: sendResetJson.debug_code || '', new_password: 'resetpass789' },
      maxRedirects: 0,
    });
    check('F-01 邮箱验证码重置密码成功', resetResp.status() === 200 && (await resetResp.text()).includes('密码已重置'));
    const loginNew = await ctxN.request.post(BASE + '/calllog.php', { form: { token: API_TOKEN, account2: newUser, password2: 'resetpass789' }, maxRedirects: 0 });
    check('F-01 重置后新密码可登录', /登录成功/.test(await loginNew.text()));

    // ============ 7. 清理：删除文件/卷宗/DAV 资源并彻底清空回收站 ============
    await ctxA.request.post(BASE + '/apicommand/delete/', { data: { token: encTokenA, fileid: encId1 } });
    await ctxA.request.post(BASE + '/apicommand/delete/', { data: { token: encTokenA, fileid: encIdV } });
    await ctxA.request.post(BASE + '/apicommand/deletedic/', { data: { token: encTokenA, myid: folderId, fatherid: '/' } });
    // DAV 资源删除
    const davDelDir = await anon.request.fetch(BASE + '/dav/p3dav', { method: 'DELETE', headers: { Authorization: basicAuth('archivist', 'demo-only') } });
    check('F-11 WebDAV DELETE 目录 204', davDelDir.status() === 204, 'status=' + davDelDir.status());
    // 撤销第二个分享链接
    for (const id of createdLinks) {
      await ctxA.request.post(BASE + '/console/sharelink/revoke.php', { headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfA }, data: { id } });
    }
    await pageA.goto(BASE + '/console/trash.php', { waitUntil: 'domcontentloaded' });
    const cleanupHtml = await pageA.content();
    const cleanupCsrf = pick(cleanupHtml, /name="csrf_token" value="([^"]+)"/);
    const fileVals = [...cleanupHtml.matchAll(/name="file_ids\[\]" value="([^"]+)"/g)].map(m => unescapeHtml(m[1]));
    const dirVals = [...cleanupHtml.matchAll(/name="dir_ids\[\]" value="([^"]+)"/g)].map(m => unescapeHtml(m[1]));
    check('清理前回收站包含测试文件与卷宗', fileVals.length >= 1 && dirVals.length >= 1, 'files=' + fileVals.length + ' dirs=' + dirVals.length);
    if (fileVals.length || dirVals.length) {
      const purgeAll = await ctxA.request.post(BASE + '/console/trash.php', {
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        data: formEncode({ csrf_token: cleanupCsrf, action: 'purge', file_ids: fileVals, dir_ids: dirVals }),
        maxRedirects: 0,
      });
      check('清理回收站彻底删除测试数据', purgeAll.status() === 303, 'status=' + purgeAll.status());
    }
    await pageA.goto(BASE + '/console/trash.php', { waitUntil: 'domcontentloaded' });
    check('清理后回收站为空', (await pageA.content()).includes('暂无已删除条目'));

    await browser.close();
    console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
    process.exit(fail === 0 ? 0 : 1);
  } catch (err) {
    console.error('E2E fatal:', err && err.stack ? err.stack : err);
    await browser.close().catch(() => {});
    process.exit(1);
  }
})();
