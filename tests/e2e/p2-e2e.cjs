/* P2 架构收敛 E2E：单入口路由、鉴权、CSRF、审计检索、分享密码、支付负向与上传负向 */
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const BASE = 'http://127.0.0.1:8123';
let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}

(async () => {
  const browser = await chromium.launch({ headless: true });

  // ---------- 1. 路由与旧裸文件 ----------
  const anon = await browser.newContext();
  const anonPage = await anon.newPage();
  for (const oldPath of ['/config.php', '/setting.php', '/cofd/common.php', '/admin/set.php']) {
    const resp = await anon.request.get(BASE + oldPath, { maxRedirects: 0 });
    const body = await resp.text();
    check('旧裸文件不可执行 ' + oldPath, resp.status() === 404 && !body.includes('555555'), 'status=' + resp.status());
  }
  const notFound = await anon.request.get(BASE + '/no-such-dossier-xyz', { maxRedirects: 0 });
  const notFoundBody = await notFound.text();
  check('未知路由 404 错误页', notFound.status() === 404 && notFoundBody.includes('卷宗未找到'), 'status=' + notFound.status());

  for (const guarded of ['/console/upload.php', '/admin/index.php']) {
    const resp = await anon.request.get(BASE + guarded, { maxRedirects: 0 });
    check('未登录访问后台/控制台 302 ' + guarded, resp.status() === 302 && (resp.headers()['location'] || '').includes('login'), 'status=' + resp.status());
  }
  const anonSmtp = await anon.request.post(BASE + '/admin/plugin/call/smtp.php', { form: { title: 'x' }, maxRedirects: 0 });
  check('匿名写后台配置被拦截', anonSmtp.status() === 302, 'status=' + anonSmtp.status());
  const anonUserInsert = await anon.request.post(BASE + '/admin/user/insert/index.php', {
    form: { username: 'hacker', password: 'x', bdmail: 'h@e.com', vip: '2030-01-01 00:00:00', capacity: '1', rate: '1', capacityed: '0', rated: '0' },
    maxRedirects: 0,
  });
  check('匿名新增用户被拦截', anonUserInsert.status() === 302, 'status=' + anonUserInsert.status());
  const legacyZipGet = await anon.request.get(BASE + '/files/getauth/index.php', { maxRedirects: 0 });
  check('ZIP 授权端点不可匿名 GET', legacyZipGet.status() !== 200 && legacyZipGet.status() !== 302, 'status=' + legacyZipGet.status());

  // ---------- 2. 上传/下载/支付负向 ----------
  const noTokenUpload = await anon.request.post(BASE + '/upload/', {
    headers: { 'Content-Range': 'bytes 0-1/2', 'X-File-Name': 'a.txt' },
    data: 'ab',
  });
  const noTokenJson = await noTokenUpload.json().catch(() => ({}));
  check('上传缺 token 被拒', noTokenJson.success === false && /token/i.test(noTokenJson.message || ''), JSON.stringify(noTokenJson));

  const badDownload = await anon.request.get(BASE + '/files/?badid&pwd=x');
  const badDownloadJson = await badDownload.json().catch(() => ({}));
  check('下载非法 id 返回 JSON 错误', badDownloadJson.status === 0 && /File not found/i.test(badDownloadJson.error || ''), JSON.stringify(badDownloadJson));

  const badNotify = await anon.request.get(BASE + '/pay-api/yzf/notify_url.php?out_trade_no=X1&trade_status=TRADE_SUCCESS&money=25&sign=bad');
  check('支付伪签名通知返回 fail', (await badNotify.text()).trim() === 'fail');
  const badReturn = await anon.request.get(BASE + '/pay-api/yzf/return_url.php?out_trade_no=X1&trade_status=TRADE_SUCCESS&sign=bad&param=' + encodeURIComponent('c|vip_month|/console/vips.php|w'));
  check('支付伪签名同步页提示失败', (await badReturn.text()).includes('支付未完成或签名校验失败'));
  const payNoCsrf = await anon.request.post(BASE + '/pay-api/yzf/epayapi.php', { form: { rmoney: 'E2ENOCSRF1' }, maxRedirects: 0 });
  check('发起支付缺 CSRF 被拒', payNoCsrf.status() === 403, 'status=' + payNoCsrf.status());

  // ---------- 3. 真实控制台登录 + API token 绑定 ----------
  const userCtx = await browser.newContext();
  const loginResp = await userCtx.request.post(BASE + '/calllog.php', {
    form: { token: 'yhalpomxhys0183', account2: 'archivist', password2: 'demo-only' },
    maxRedirects: 0,
  });
  check('真实用户登录成功', (await loginResp.text()).includes('登录成功'), 'status=' + loginResp.status());
  const userPage = await userCtx.newPage();
  const consoleResp = await userPage.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
  check('登录后控制台可访问', consoleResp.status() === 200 && (await userPage.content()).includes('卷宗清单'));

  const uploadHtml = await userPage.content();
  const tokenMatch = uploadHtml.match(/_session_token_encdio\s*=\s*"([^"]+)"/);
  const encToken = tokenMatch ? tokenMatch[1] : '';
  check('控制台下发加密 token', encToken.length > 10);

  const apiResp = await userCtx.request.post(BASE + '/apicommand/listfiles/', {
    data: { token: encToken, userid: 'FORGED_OTHER_USER' },
  });
  const apiJson = await apiResp.json().catch(() => ({}));
  check('API 身份取 token 绑定并忽略请求体 userid', apiJson.success === true && Array.isArray(apiJson.data) && apiJson.data.length >= 14, JSON.stringify(apiJson).slice(0, 160));

  const apiBad = await userCtx.request.post(BASE + '/apicommand/listfiles/', { data: { token: encToken + 'x', userid: 'X' } });
  check('API 无效 token 被拒', apiBad.status() === 401, 'status=' + apiBad.status());

  // 分享空间设置：设置密码 → 访客校验 → 清除密码
  const shareSave1 = await userCtx.request.post(BASE + '/files/updatepz.php', {
    data: {
      token: encToken,
      alists: JSON.stringify(['E2E档案局', '卷宗清单', 'e2e-pass', '/ast/photo/background1.jpeg', 'null', '公告标题||公告内容']),
    },
  });
  const shareSave1Json = await shareSave1.json().catch(() => ({}));
  check('分享空间保存密码成功', shareSave1Json.success === true, JSON.stringify(shareSave1Json));

  const shareCtx = await browser.newContext();
  const sharePage = await shareCtx.newPage();
  await sharePage.goto(BASE + '/share/73tdI4MTBO7eBHuiHP0', { waitUntil: 'domcontentloaded' });
  const gateHtml = await sharePage.content();
  check('带密码分享展示交付凭证页', gateHtml.includes('查验凭证'));
  const gateCsrf = (gateHtml.match(/name="csrf_token" value="([^"]+)"/) || [])[1] || '';
  const wrongGate = await shareCtx.request.post(BASE + '/share/73tdI4MTBO7eBHuiHP0', {
    form: { auth_code: 'bad-pass', csrf_token: gateCsrf },
    maxRedirects: 0,
  });
  check('分享错误凭证被拒', wrongGate.status() === 200 && (await wrongGate.text()).includes('交付凭证不正确'));
  const okGate = await shareCtx.request.post(BASE + '/share/73tdI4MTBO7eBHuiHP0', {
    form: { auth_code: 'e2e-pass', csrf_token: gateCsrf },
    maxRedirects: 0,
  });
  check('分享正确凭证通过', okGate.status() === 302, 'status=' + okGate.status());
  await sharePage.goto(BASE + '/share/73tdI4MTBO7eBHuiHP0', { waitUntil: 'domcontentloaded' });
  check('解锁后可见卷宗内容', (await sharePage.content()).includes('卷宗内容'));

  const shareSave2 = await userCtx.request.post(BASE + '/files/updatepz.php', {
    data: { token: encToken, alists: JSON.stringify(['云岚档案局', '卷宗清单', '', '', '', '']) },
  });
  check('分享空间清除密码成功', (await shareSave2.json().catch(() => ({}))).success === true);

  // ---------- 4. 馆长后台：登录、CSRF、审计 ----------
  const adminCtx = await browser.newContext();
  const adminLogin = await adminCtx.request.post(BASE + '/admin/login.php', {
    form: { type: 'pass', username: 'admin', password: 'demo-admin' },
    maxRedirects: 0,
  });
  check('馆长真实登录成功跳转', adminLogin.status() === 302 && (adminLogin.headers()['location'] || '').includes('message=ok'), 'status=' + adminLogin.status());
  const adminPage = await adminCtx.newPage();
  const adminPages = ['/admin/index.php', '/admin/pzsetting.php?s=mail', '/admin/file.php?s=allfiles', '/admin/alluser.php?s=allusers', '/admin/cdk.php?s=allcdk', '/admin/pay.php?s=order', '/admin/gapwp.php', '/admin/cdxl.php', '/admin/audit.php'];
  let adminErrors = [];
  adminPage.on('console', msg => { if (msg.type() === 'error') adminErrors.push(msg.text()); });
  for (const p of adminPages) {
    const resp = await adminPage.goto(BASE + p, { waitUntil: 'domcontentloaded' });
    check('后台页面可访问 ' + p, resp.status() === 200, 'status=' + resp.status());
  }
  check('后台页面无控制台错误', adminErrors.length === 0, adminErrors.join(' | '));

  const cdkAdminPage = await adminCtx.newPage();
  await cdkAdminPage.goto(BASE + '/admin/cdk.php?s=newcdk', { waitUntil: 'domcontentloaded' });
  const adminHtml = await cdkAdminPage.content();
  const csrf = (adminHtml.match(/name="csrf-token" content="([^"]+)"/) || [])[1] || '';
  check('后台页面下发 CSRF token', csrf.length > 10);

  const cdkCode = 'E2ECDK-' + Math.random().toString(36).slice(2, 8).toUpperCase();
  const noCsrf = await adminCtx.request.post(BASE + '/admin/cdk/insert/index.php', {
    form: { cdk: cdkCode, canuse: '1', vips: '1', words: 'no-csrf' },
    maxRedirects: 0,
  });
  check('后台写操作缺 CSRF 返回 403', noCsrf.status() === 403, 'status=' + noCsrf.status());

  const withCsrf = await adminCtx.request.post(BASE + '/admin/cdk/insert/index.php', {
    form: { cdk: cdkCode, canuse: '1', vips: '1', words: 'e2e', csrf_token: csrf },
    maxRedirects: 0,
  });
  check('后台签发兑换码成功', withCsrf.status() === 200 && (await withCsrf.text()).includes('cdk success'), 'status=' + withCsrf.status());

  await cdkAdminPage.goto(BASE + '/admin/cdk.php?s=allcdk', { waitUntil: 'domcontentloaded' });
  check('新兑换码可见', (await cdkAdminPage.content()).includes(cdkCode));

  const delResp = await adminCtx.request.post(BASE + '/admin/cdk/delete/index.php', {
    form: { cdkid: cdkCode, csrf_token: csrf },
  });
  const delJson = await delResp.json().catch(() => ({}));
  check('后台移除兑换码成功', delJson.code === 0, JSON.stringify(delJson));

  const auditResp = await adminCtx.request.get(BASE + '/admin/audit.php?action=admin_cdk_create');
  const auditText = await auditResp.text();
  check('审计日志可检索到操作', auditText.includes(cdkCode) && auditText.includes('admin_cdk_create'));
  const auditLogin = await adminCtx.request.get(BASE + '/admin/audit.php?action=admin_login');
  check('审计日志记录馆长登录', (await auditLogin.text()).includes('admin_login'));
  const auditDenied = await adminCtx.request.get(BASE + '/admin/audit.php?action=permission_denied');
  check('审计日志记录鉴权失败', (await auditDenied.text()).includes('/admin/index.php'));

  // ---------- 5. 退出后会话失效 ----------
  await adminCtx.request.get(BASE + '/admin/logout.php', { maxRedirects: 0 });
  const afterLogout = await adminCtx.request.get(BASE + '/admin/index.php', { maxRedirects: 0 });
  check('馆长退出后后台需重新登录', afterLogout.status() === 302, 'status=' + afterLogout.status());

  await browser.close();
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
