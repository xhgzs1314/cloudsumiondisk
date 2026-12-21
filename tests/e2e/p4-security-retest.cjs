/* Q-08 安全复测（自动化探针 + 静态/供应链复测），运行在 run-all 主测试服务 127.0.0.1:8123 上。
 * 输出机器可读报告：docs/qa/security-retest.json
 * 注意：测试服务通过 tests/e2e/router.php 启动，会定义 CSD_TEST_HARNESS（仅测试目录可用），生产不定义。
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const ROOT = path.join(__dirname, '..', '..');
const BASE = 'http://127.0.0.1:8123';
const API_TOKEN = 'yhalpomxhys0183';
const REPORT = path.join(ROOT, 'docs', 'qa', 'security-retest.json');
const results = [];
let pass = 0, fail = 0;
function check(id, category, name, cond, detail) {
  const ok = !!cond;
  results.push({ id, category, name, ok, detail: detail || '' });
  if (ok) { pass++; console.log('PASS [' + id + '] ' + name); }
  else { fail++; console.log('FAIL [' + id + '] ' + name + (detail ? ' :: ' + detail : '')); }
}
function pick(html, re, index = 1) { const m = String(html || '').match(re); return m ? m[index] : ''; }
function scanFirstParty(exts, dirs) {
  const files = [];
  const walk = (p) => {
    if (!fs.existsSync(p)) return;
    const st = fs.statSync(p);
    if (st.isFile()) {
      if (exts.includes(path.extname(p).slice(1).toLowerCase())) files.push(p);
      return;
    }
    for (const entry of fs.readdirSync(p, { withFileTypes: true })) {
      if (entry.name.startsWith('.') || entry.name === 'node_modules') continue;
      walk(path.join(p, entry.name));
    }
  };
  dirs.forEach(d => walk(path.join(ROOT, d)));
  return files;
}
function formEncode(entries) {
  const p = new URLSearchParams();
  Object.keys(entries).forEach(k => p.append(k, String(entries[k])));
  return p.toString();
}

(async () => {
  // 清理前序 E2E 累积的限流窗口，避免多脚本连续登录触发本机 IP 登录限流（仅测试环境）
  try {
    execFileSync('php', ['tests/tools/p4-cleanup.php', '--prefix=sec-none-', '--clear-rl', '--quiet'], { cwd: ROOT, encoding: 'utf8', timeout: 60000 });
  } catch (e) { /* ignore */ }
  const browser = await chromium.launch({ headless: true });
  const stamp = Date.now().toString(36);
  const userName = 'sec' + stamp.slice(-7);
  const userPass = 'SecPass#2026';
  let userId = '';
  let adminCtx = null;
  let adminPage = null;
  let adminCsrf = '';
  try {
    // ================= 1. 静态 / 供应链复测 =================
    const appFiles = scanFirstParty(['php', 'js'], ['src', 'views', 'public/ast/ui', 'bin']).concat([path.join(ROOT, 'bootstrap.php'), path.join(ROOT, 'public/index.php')].filter(fs.existsSync));
    const appText = appFiles.map(f => fs.readFileSync(f, 'utf8')).join('\n');
    check('S-01', 'static', '首方代码无 eval / new Function', !/(?<![>:\w])eval\s*\(|new\s+Function\s*\(/.test(appText), appFiles.length + ' files');
    check('S-02', 'static', '首方代码无硬编码历史密钥', !/yhsdylpo9342|yhalpomxhys0183|xhpayencrypt|yhredis1/.test(appText));
    check('S-03', 'static', '首方代码未关闭 TLS 校验', !/SSL_VERIFYPEER[^,\n]*,\s*false|['"]verify['"]\s*=>\s*false/i.test(appText));
    const composer = JSON.parse(fs.readFileSync(path.join(ROOT, 'composer.json'), 'utf8'));
    check('S-04', 'supply', 'composer 移除 PayPal SDK 并锁定 aws/phpmailer 版本',
      !composer.require['paypal/rest-api-sdk-php'] && !composer.require['paypal/paypal-checkout-sdk']
      && composer.require['aws/aws-sdk-php'] === '3.337.3' && composer.require['phpmailer/phpmailer'] === '6.9.3',
      JSON.stringify(composer.require));
    check('S-05', 'supply', 'vendor 中 PayPal 已移除且 PHPMailer 由 Composer 托管',
      !fs.existsSync(path.join(ROOT, 'vendor', 'paypal'))
      && fs.existsSync(path.join(ROOT, 'vendor', 'phpmailer', 'phpmailer', 'src', 'PHPMailer.php'))
      && !fs.existsSync(path.join(ROOT, 'phpmailer')));
    check('S-06', 'cleanup', 'appstarter 残留已删除', !fs.existsSync(path.join(ROOT, 'appstarter')));
    const gitignore = fs.existsSync(path.join(ROOT, '.gitignore')) ? fs.readFileSync(path.join(ROOT, '.gitignore'), 'utf8') : '';
    check('S-07', 'config', '.gitignore 忽略本机 S3 凭据与 CA 目录', gitignore.includes('private/s3.local.php') && gitignore.includes('private/certs/'));
    check('S-08', 'cleanup', '死资源已清理（tailwind.min.css / authrobot.png / 旧 jQuery 版本目录）',
      !fs.existsSync(path.join(ROOT, 'public', 'ast', 'tailwind.min.css'))
      && !fs.existsSync(path.join(ROOT, 'public', 'ast', 'photo', 'authrobot.png'))
      && !fs.existsSync(path.join(ROOT, 'public', 'ast', 'admin-xt'))
      && fs.existsSync(path.join(ROOT, 'public', 'ast', 'js', 'jquery-3.3.1.min.js')));
    check('S-09', 'static', 'DPTL 浏览器客户端已落盘且不含动态代码执行',
      fs.existsSync(path.join(ROOT, 'public', 'ast', 'ui', 'transfer.js'))
      && !/new\s+Function|eval\s*\(/.test(fs.readFileSync(path.join(ROOT, 'public', 'ast', 'ui', 'transfer.js'), 'utf8')));

    // 管理端登录（用于后续 IDOR 对照与清理测试用户）
    adminCtx = await browser.newContext();
    const adminLogin = await adminCtx.request.post(BASE + '/admin/login.php', {
      form: { type: 'pass', username: 'admin', password: 'demo-admin' }, maxRedirects: 0
    });
    check('S-10', 'auth', '馆长真实登录成功', adminLogin.status() === 302 && (adminLogin.headers()['location'] || '').includes('message=ok'), 'status=' + adminLogin.status());
    adminPage = await adminCtx.newPage();
    await adminPage.goto(BASE + '/admin/cdk.php?s=newcdk', { waitUntil: 'domcontentloaded' });
    adminCsrf = pick(await adminPage.content(), /name="csrf-token" content="([^"]+)"/);
    check('S-11', 'auth', '后台下发 CSRF token', adminCsrf.length > 10);

    // ================= 2. 匿名访问与残留文件 =================
    const anon = await browser.newContext();
    const api = anon.request;
    const oldPaths = [
      '/config.php', '/setting.php', '/cofd/common.php', '/admin/set.php',
      '/appstarter/public/index.php', '/phpmailer/src/PHPMailer.php', '/vendor/autoload.php',
      '/ast/tailwind.min.css', '/ast/photo/authrobot.png'
    ];
    let oldAll404 = true;
    const oldDetail = [];
    for (const p of oldPaths) {
      const r = await api.get(BASE + p, { maxRedirects: 0 });
      const body = await r.text();
      oldDetail.push(p + '=' + r.status());
      if (r.status() !== 404 || body.includes('555555')) oldAll404 = false;
    }
    check('H-01', 'exposure', '旧裸文件/残留资源全部 404 且不泄露配置', oldAll404, oldDetail.join(', '));

    const evalPayload = await api.post(BASE + '/', {
      form: { auth_code_robot_x: '1', auth_code_expression_robot_x: '1;system(id)', auth_code_signature: 'deadbeef' },
      maxRedirects: 0
    });
    check('H-02', 'rce', '首页算式 eval 注入 payload 未放行（非 302 且无 system 输出）',
      evalPayload.status() !== 302 && !/uid=|www-data|root/.test(await evalPayload.text()), 'status=' + evalPayload.status());

    const anonGets = ['/admin/index.php', '/admin/monitor.php', '/admin/audit.php', '/admin/file.php', '/admin/user/select/index.php'];
    let adminGetOk = true;
    const adminGetDetail = [];
    for (const p of anonGets) {
      const r = await api.get(BASE + p, { maxRedirects: 0 });
      adminGetDetail.push(p + '=' + r.status());
      if (![302, 401, 403].includes(r.status())) adminGetOk = false;
    }
    check('H-03', 'authz', '匿名访问后台页面/接口均被拦截', adminGetOk, adminGetDetail.join(', '));

    const anonWrites = [
      ['/admin/plugin/call/smtp.php', { title: 'x' }],
      ['/admin/user/insert/index.php', { username: 'hacker', password: 'x', bdmail: 'h@e.com', vip: '2030-01-01 00:00:00', capacity: '1', rate: '1', capacityed: '0', rated: '0' }],
      ['/admin/cdk/insert/index.php', { cdk: 'HACK', canuse: '1', vips: '1', words: 'x' }],
      ['/admin/pay/callupdate/yzf.php', { site: 'http://evil.example', pid: 'x', key: 'x' }],
      ['/admin/files/delete/index.php', { fileid: 'F2601', userid: 'AC2026' }],
      ['/admin/callpasswordupdate.php', { password: 'x' }]
    ];
    let anonWriteOk = true;
    const anonWriteDetail = [];
    for (const [p, form] of anonWrites) {
      const r = await api.post(BASE + p, { form, maxRedirects: 0 });
      const body = await r.text();
      anonWriteDetail.push(p + '=' + r.status());
      if (![302, 401, 403].includes(r.status()) || /success|cdk success|user deleted/.test(body)) anonWriteOk = false;
    }
    check('H-04', 'authz', '匿名写后台配置/用户/CDK/支付/文件全部被拦截', anonWriteOk, anonWriteDetail.join(', '));

    const noCsrf = await adminCtx.request.post(BASE + '/admin/cdk/insert/index.php', {
      form: { cdk: 'SEC-NOCSRF-' + stamp, canuse: '1', vips: '1', words: 'x' }, maxRedirects: 0
    });
    check('H-05', 'csrf', '后台写操作缺 CSRF 返回 403', noCsrf.status() === 403, 'status=' + noCsrf.status());
    const payNoCsrf = await api.post(BASE + '/pay-api/yzf/epayapi.php', { form: { rmoney: 'SECNOCSRF' + stamp }, maxRedirects: 0 });
    check('H-06', 'csrf', '发起支付缺 CSRF 返回 403', payNoCsrf.status() === 403, 'status=' + payNoCsrf.status());

    const lfi = await api.post(BASE + '/console/login.php', { form: { redirect: '../../config.php' }, maxRedirects: 0 });
    const lfiBody = await lfi.text();
    check('H-07', 'lfi', '控制台 redirect 路径穿越未泄露配置', !lfiBody.includes('555555') && !lfiBody.includes('db_user'), 'status=' + lfi.status());

    const anonConsole = ['/console/pannel.php', '/console/upload.php', '/console/shares.php', '/console/vips.php', '/console/trafficandmore.php', '/console/datechar.php'];
    let consoleOk = true;
    const consoleDetail = [];
    for (const p of anonConsole) {
      const r = await api.get(BASE + p, { maxRedirects: 0 });
      const body = await r.text();
      consoleDetail.push(p + '=' + r.status());
      if (r.status() !== 302 || /ui-workspace|WORKBENCH|卷宗清单/.test(body)) consoleOk = false;
    }
    check('H-08', 'authz', '未登录访问控制台 6 页 302 且不渲染工作台内容', consoleOk, consoleDetail.join(', '));

    // ================= 3. 用户登录 + 上传负向（S3/DPTL/代理） =================
    const userA = await browser.newContext();
    const loginA = await userA.request.post(BASE + '/calllog.php', {
      form: { token: API_TOKEN, account2: 'archivist', password2: 'demo-only' }, maxRedirects: 0
    });
    check('U-01', 'auth', '用户 A 真实登录成功', /登录成功/.test(await loginA.text()));
    const pageA = await userA.newPage();
    await pageA.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const htmlA = await pageA.content();
    const tokenA = pick(htmlA, /_session_token_encdio\s*=\s*"([^"]+)"/);
    const csrfA = pick(htmlA, /name="csrf-token" content="([^"]+)"/);
    check('U-02', 'auth', '用户 A 获取上传 token 与 CSRF', tokenA.length > 10 && csrfA.length > 10);
    const tokenHeadersA = { 'x-file-token-s': tokenA, 'x-file-token-e': 'AC2026', 'Content-Type': 'application/json' };

    const badInitNoToken = await api.post(BASE + '/upload/init', { data: { name: 'x.txt', size: 10 }, headers: { 'Content-Type': 'application/json' } });
    const badInitNoTokenJson = await badInitNoToken.json().catch(() => ({}));
    check('U-03', 'upload', '直传 init 缺 token 被拒', badInitNoTokenJson.success === false && /token/i.test(badInitNoTokenJson.message || ''), JSON.stringify(badInitNoTokenJson));

    const badExt = await api.post(BASE + '/upload/init', { data: { name: 'evil.php', size: 10, type: 'text/plain', pwd: 'null', dic: '/' }, headers: tokenHeadersA });
    const badExtJson = await badExt.json().catch(() => ({}));
    check('U-04', 'upload', '直传 init 拒绝 .php 扩展名', badExtJson.success === false && /not allowed/i.test(badExtJson.message || ''), JSON.stringify(badExtJson));

    const badSize = await api.post(BASE + '/upload/init', { data: { name: 'big.txt', size: 104857601, type: 'text/plain', pwd: 'null', dic: '/' }, headers: tokenHeadersA });
    const badSizeJson = await badSize.json().catch(() => ({}));
    check('U-05', 'upload', '直传 init 拒绝超过 100MB 文件', badSizeJson.success === false && /too large/i.test(badSizeJson.message || ''), JSON.stringify(badSizeJson));

    const badComplete = await api.post(BASE + '/upload/complete', { data: { upload_id: 'nonexistent-xyz' }, headers: tokenHeadersA });
    const badCompleteJson = await badComplete.json().catch(() => ({}));
    check('U-06', 'upload', '直传 complete 拒绝不存在的 upload_id', badCompleteJson.success === false && /not found/i.test(badCompleteJson.message || ''), JSON.stringify(badCompleteJson));

    const proxyNoToken = await api.post(BASE + '/upload/', { headers: { 'Content-Range': 'bytes 0-1/2', 'X-File-Name': 'a.txt' }, data: 'ab' });
    const proxyNoTokenJson = await proxyNoToken.json().catch(() => ({}));
    check('U-07', 'upload', '代理上传缺 token 被拒', proxyNoTokenJson.success === false && /token/i.test(proxyNoTokenJson.message || ''), JSON.stringify(proxyNoTokenJson));

    // ================= 4. IDOR / 身份上下文（创建临时用户 B） =================
    const createUser = await adminCtx.request.post(BASE + '/admin/user/insert/index.php', {
      form: { username: userName, password: userPass, bdmail: userName + '@example.com', vip: '2020-01-01 00:00:00', capacity: '1', rate: '1', capacityed: '0', rated: '0', csrf_token: adminCsrf },
      maxRedirects: 0
    });
    const createUserBody = await createUser.text();
    check('I-01', 'idor', '创建临时用户 B 用于越权对照', createUserBody.includes('register success'), 'status=' + createUser.status());
    const userListResp = await adminCtx.request.get(BASE + '/admin/user/select/index.php');
    const userListJson = await userListResp.json().catch(() => ({}));
    const userBRow = Array.isArray(userListJson.data) ? userListJson.data.find(u => u.username === userName) : null;
    userId = userBRow ? String(userBRow.id) : '';
    check('I-02', 'idor', '定位临时用户 B 的 id', userId !== '');

    const userB = await browser.newContext();
    const loginB = await userB.request.post(BASE + '/calllog.php', {
      form: { token: API_TOKEN, account2: userName, password2: userPass }, maxRedirects: 0
    });
    check('I-03', 'auth', '用户 B 真实登录成功', /登录成功/.test(await loginB.text()), 'status=' + loginB.status());
    const pageB = await userB.newPage();
    await pageB.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const tokenB = pick(await pageB.content(), /_session_token_encdio\s*=\s*"([^"]+)"/);
    check('I-04', 'auth', '用户 B 获取上传 token', tokenB.length > 10);

    const listA = await userA.request.post(BASE + '/apicommand/listfiles/', { data: { token: tokenA } });
    const listAJson = await listA.json().catch(() => ({}));
    const targetFile = Array.isArray(listAJson.data) ? (listAJson.data.find(f => f.names === '云端归档规范.md') || listAJson.data[0]) : null;
    check('I-05', 'idor', '用户 A 文件列表可读且取到目标文件', !!targetFile && !!targetFile.id, JSON.stringify(listAJson).slice(0, 160));
    const targetEncId = targetFile ? String(targetFile.id) : '';

    const bGetInfo = await userB.request.post(BASE + '/apicommand/getinfo/', {
      data: { token: tokenB, userid: 'AC2026', type: 'file', fileid: targetEncId }, headers: { 'Content-Type': 'application/json' }
    });
    const bGetInfoJson = await bGetInfo.json().catch(() => ({}));
    check('I-06', 'idor', '用户 B 伪造 userid 读取用户 A 文件详情被拒', bGetInfoJson.success === false, JSON.stringify(bGetInfoJson).slice(0, 160));

    const bDelete = await userB.request.post(BASE + '/apicommand/delete/', {
      data: { token: tokenB, userid: 'AC2026', fileid: targetEncId }, headers: { 'Content-Type': 'application/json' }
    });
    const bDeleteJson = await bDelete.json().catch(() => ({}));
    check('I-07', 'idor', '用户 B 伪造 userid 删除用户 A 文件被拒', bDeleteJson.success === false, JSON.stringify(bDeleteJson).slice(0, 160));

    const bTags = await userB.request.post(BASE + '/apicommand/updatetags/', {
      data: { token: tokenB, userid: 'AC2026', fileid: targetEncId, tags: 'hacked' }, headers: { 'Content-Type': 'application/json' }
    });
    const bTagsJson = await bTags.json().catch(() => ({}));
    check('I-08', 'idor', '用户 B 伪造 userid 修改用户 A 标签被拒', bTagsJson.success === false, JSON.stringify(bTagsJson).slice(0, 160));

    const listAAfter = await userA.request.post(BASE + '/apicommand/listfiles/', { data: { token: tokenA } });
    const listAAfterJson = await listAAfter.json().catch(() => ({}));
    const stillThere = Array.isArray(listAAfterJson.data) && listAAfterJson.data.some(f => String(f.id) === targetEncId && f.names === '云端归档规范.md');
    check('I-09', 'idor', '用户 A 目标文件未被 B 删除/破坏', stillThere);

    const bMismatch = await userB.request.post(BASE + '/upload/init', {
      data: { name: 'idor.txt', size: 10, type: 'text/plain', pwd: 'null', dic: '/' },
      headers: { 'x-file-token-s': tokenB, 'x-file-token-e': 'AC2026', 'Content-Type': 'application/json' }
    });
    const bMismatchJson = await bMismatch.json().catch(() => ({}));
    check('I-10', 'idor', '上传身份头与 token 绑定用户不一致被拒', bMismatchJson.success === false && /identity mismatch/i.test(bMismatchJson.message || ''), JSON.stringify(bMismatchJson).slice(0, 160));

    const badApi = await userB.request.post(BASE + '/apicommand/listfiles/', { data: { token: tokenB + 'x' } });
    check('I-11', 'auth', '无效 API token 返回 401', badApi.status() === 401, 'status=' + badApi.status());

    // ================= 5. 支付与分享链接负向 =================
    const badNotify = await api.get(BASE + '/pay-api/yzf/notify_url.php?out_trade_no=SEC' + stamp + '&trade_status=TRADE_SUCCESS&money=25&sign=bad');
    check('P-01', 'payment', '支付伪签名异步通知返回 fail', (await badNotify.text()).trim() === 'fail');
    const badReturn = await api.get(BASE + '/pay-api/yzf/return_url.php?out_trade_no=SEC' + stamp + '&trade_status=TRADE_SUCCESS&sign=bad&param=' + encodeURIComponent('c|vip_month|/console/vips.php|w'));
    check('P-02', 'payment', '支付伪签名同步页提示失败且不履约', (await badReturn.text()).includes('支付未完成或签名校验失败'));
    const expiredLease = await api.get(BASE + '/files/lease.php?share=ffeeddcc55667788ffeeddcc55667788&offset=0');
    const expiredLeaseJson = await expiredLease.json().catch(() => ({}));
    check('P-03', 'share', '过期分享链接申请下载租约被拒', expiredLease.status() >= 400 && expiredLeaseJson.success === false, 'status=' + expiredLease.status() + ' ' + JSON.stringify(expiredLeaseJson).slice(0, 120));
    const badTicket = await api.get(BASE + '/files/lease.php?ticket=bad.signature&offset=0');
    check('P-04', 'dptl', '伪造/损坏租约票据返回 401', badTicket.status() === 401, 'status=' + badTicket.status());
    const expiredSharePage = await api.get(BASE + '/shared/ffeeddcc55667788ffeeddcc55667788/download', { maxRedirects: 0 });
    const expiredShareBody = await expiredSharePage.text();
    check('P-05', 'share', '过期分享链接代理下载不返回文件', !/Content-Disposition/i.test(JSON.stringify(expiredSharePage.headers())) && expiredShareBody.length < 200000, 'status=' + expiredSharePage.status());
  } catch (err) {
    fail++;
    results.push({ id: 'FATAL', category: 'runtime', name: '安全复测异常中断', ok: false, detail: String(err && err.stack ? err.stack : err) });
    console.log('FAIL [FATAL] 安全复测异常中断 :: ' + (err && err.message ? err.message : err));
  } finally {
    // 清理临时用户 B
    if (userId && adminCtx) {
      try {
        const del = await adminCtx.request.post(BASE + '/admin/user/delete/index.php', {
          form: { userid: userId, csrf_token: adminCsrf }, maxRedirects: 0
        });
        const dj = await del.json().catch(() => ({}));
        console.log('[cleanup] user B delete: ' + JSON.stringify(dj));
      } catch (e) {
        console.log('[cleanup] user B delete failed: ' + (e.message || e));
      }
    }
    try { await browser.close(); } catch (e) { /* ignore */ }
  }
  const report = {
    generated_at: new Date().toISOString(),
    base: BASE,
    environment: 'test-server (tests/e2e/router.php 定义 CSD_TEST_HARNESS=true；生产入口不定义)',
    total: pass + fail,
    passed: pass,
    failed: fail,
    categories: results.reduce((acc, r) => { if (!acc[r.category]) acc[r.category] = { total: 0, passed: 0, failed: 0 }; acc[r.category].total++; r.ok ? acc[r.category].passed++ : acc[r.category].failed++; return acc; }, {}),
    results
  };
  fs.mkdirSync(path.dirname(REPORT), { recursive: true });
  fs.writeFileSync(REPORT, JSON.stringify(report, null, 2) + '\n', 'utf8');
  console.log('\nTOTAL=' + report.total + ' PASS=' + report.passed + ' FAIL=' + report.failed);
  console.log('report=' + path.relative(ROOT, REPORT));
  process.exit(report.failed === 0 ? 0 : 1);
})();
