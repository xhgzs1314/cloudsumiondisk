/* P4 本地存储回退 + 监控页 E2E（Q-04 / Q-09 / Q-10）
 * 运行在 run-all 启动的主测试服务（127.0.0.1:8123，本地存储）上：
 *  - 浏览器上传：/upload/init 返回 mode=proxy → 自动回退 /upload/ 分片代理，内容落本地存储；
 *  - 浏览器下载：/files/lease.php 返回 mode=proxy → 回退 /files/? 代理，校验内容一致；
 *  - 分享链接本地回退：点击 data-lease-download → 跳转 /shared/<token>/download 原生下载；
 *  - 分享空间（godi.js）本地回退下载；
 *  - 管理后台 /admin/monitor.php 页面、JSON 接口、未登录拦截与真实指标采集。
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { execFileSync } = require('child_process');
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const ROOT = path.join(__dirname, '..', '..');
const BASE = 'http://127.0.0.1:8123';
const API_TOKEN = 'yhalpomxhys0183';
const SHARE_SPACE_TOKEN = '73tdI4MTBO7eBHuiHP0';
const PREFIX = 'p4local-';
const STAMP = Date.now().toString(36);
const TMP_DIR = path.join(ROOT, 'storage', 'test-tmp');
const STATE_FILE = path.join(TMP_DIR, 'p4-e2e-state.json');
let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}
function md5(buf) { return crypto.createHash('md5').update(buf).digest('hex'); }
function makeContent(size) {
  const unit = Buffer.from('CSD-P4-LOCAL-FALLBACK-' + STAMP + '|', 'utf8');
  const out = Buffer.alloc(size);
  for (let i = 0; i < size; i += unit.length) unit.copy(out, i, 0, Math.min(unit.length, size - i));
  return out;
}

(async () => {
  fs.mkdirSync(TMP_DIR, { recursive: true });
  let cleanupDone = false;
  const cleanup = () => {
    if (cleanupDone) return;
    cleanupDone = true;
    try {
      const res = execFileSync('php', ['tests/tools/p4-cleanup.php', '--cleanup', '--prefix=' + PREFIX, '--restore=' + STATE_FILE], { cwd: ROOT, encoding: 'utf8', timeout: 60000 });
      console.log('[cleanup] ' + res.trim());
    } catch (e) {
      console.log('[cleanup] failed: ' + (e.message || e));
    }
  };
  let browser = null;
  try {
    execFileSync('php', ['tests/tools/p4-cleanup.php', '--prepare', '--clear-rl', '--prefix=' + PREFIX, '--state=' + STATE_FILE], { cwd: ROOT, encoding: 'utf8', timeout: 60000 });
    browser = await chromium.launch({ headless: true });
    const ctx = await browser.newContext({ acceptDownloads: true });
    const login = await ctx.request.post(BASE + '/calllog.php', {
      form: { token: API_TOKEN, account2: 'archivist', password2: 'demo-only' }, maxRedirects: 0
    });
    check('主站测试用户登录成功', /登录成功/.test(await login.text()), 'status=' + login.status());
    const page = await ctx.newPage();
    const net = { requests: [], responses: [], errors: [] };
    page.on('request', req => net.requests.push({ url: req.url(), method: req.method(), headers: req.headers() }));
    page.on('pageerror', err => net.errors.push('pageerror: ' + err.message));
    page.on('console', msg => { if (msg.type() === 'error') net.errors.push('console: ' + msg.text()); });

    await page.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const content = makeContent(1200 * 1024);
    const expectedMd5 = md5(content);
    const fileName = PREFIX + STAMP + '.txt';

    // ---------- 1. 浏览器上传：本地存储自动回退代理 ----------
    await page.setInputFiles('#fileInputElement', { name: fileName, mimeType: 'text/plain', buffer: content });
    const initRespPromise = page.waitForResponse(r => new URL(r.url()).pathname === '/upload/init');
    const uploadRespPromise = page.waitForResponse(r => new URL(r.url()).pathname === '/upload/' && r.request().method() === 'POST', { timeout: 60000 });
    const [initResp, uploadResp] = await Promise.all([initRespPromise, uploadRespPromise]);
    await page.waitForFunction(() => {
      const rows = document.querySelectorAll('#upload-float .upload-task');
      return rows.length > 0 && Array.from(rows).every(r => ['done', 'failed', 'cancelled'].includes(r.getAttribute('data-state')));
    }, null, { timeout: 60000 });
    const initJson = await initResp.json().catch(() => ({}));
    check('/upload/init 对本地存储返回 mode=proxy 回退指令', initJson.success === false && initJson.mode === 'proxy', JSON.stringify(initJson).slice(0, 160));
    const uploadJson = await uploadResp.json().catch(() => ({}));
    check('浏览器自动回退 /upload/ 代理分片并上传成功', uploadJson.success === true, JSON.stringify(uploadJson).slice(0, 160));

    await page.waitForTimeout(2300);
    await page.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    check('回退代理上传后文件出现在清单', (await page.content()).includes(fileName));

    // ---------- 2. 浏览器下载：lease mode=proxy → 回退 /files/? ----------
    const row = page.locator('.file-item').filter({ hasText: fileName }).first();
    const encId = await row.locator('#download_ico_one_file').getAttribute('data-fileid');
    const dlStart = net.requests.length;
    const [dl] = await Promise.all([
      page.waitForEvent('download', { timeout: 60000 }),
      (async () => {
        await row.locator('#download_ico_one_file').click();
        await page.waitForSelector('.ui-modal-overlay .ui-modal:visible');
        await page.click('.ui-modal-overlay .ui-modal:visible .ui-modal__actions button.ui-btn:not(.ui-btn--ghost)');
      })()
    ]);
    const dlBytes = fs.readFileSync(await dl.path());
    check('本地存储下载内容一致', dlBytes.length === content.length && md5(dlBytes) === expectedMd5, 'len=' + dlBytes.length);
    const dlReqs = net.requests.slice(dlStart);
    const hadLease = dlReqs.some(r => new URL(r.url).pathname === '/files/lease.php');
    const hadProxy = dlReqs.some(r => new URL(r.url).pathname === '/files/' && r.method === 'GET');
    check('下载先申请 lease 收到 proxy 回退后走 /files/? 代理', hadLease && hadProxy, 'lease=' + hadLease + ' proxy=' + hadProxy);

    // ---------- 3. 分享链接本地回退（锚点跳转原生代理下载） ----------
    const mgr = await ctx.newPage();
    await mgr.goto(BASE + '/console/shares.php', { waitUntil: 'domcontentloaded' });
    const rawId = await mgr.evaluate((name) => {
      const sel = document.getElementById('link-resource');
      if (!sel) return '';
      for (const opt of Array.from(sel.options)) {
        if ((opt.textContent || '').includes(name)) return String(opt.value || '').replace(/^file:/, '');
      }
      return '';
    }, fileName);
    check('分享管理页可定位回退上传文件原始 id', rawId.length >= 4, rawId);
    const created = await mgr.evaluate(async (id) => {
      const csrf = document.querySelector('meta[name="csrf-token"]').content;
      const res = await fetch('/console/sharelinks.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ resource_type: 'file', resource_id: id, expires_in: 1, permission: 'download', password: '' })
      });
      const data = await res.json();
      const m = String(data && data.success && data.data ? data.data.url : '').match(/\/shared\/([A-Za-z0-9_-]+)/);
      return { ok: !!data.success, token: m ? m[1] : '' };
    }, rawId);
    const shareToken = created.token;
    check('创建本地存储分享链接成功', created.ok && shareToken.length >= 16, JSON.stringify(created));
    const anonCtx = await browser.newContext({ acceptDownloads: true });
    const linkPage = await anonCtx.newPage();
    const linkReqs = [];
    linkPage.on('request', req => linkReqs.push({ url: req.url(), method: req.method() }));
    await linkPage.goto(BASE + '/shared/' + shareToken, { waitUntil: 'domcontentloaded' });
    const [linkDl] = await Promise.all([
      linkPage.waitForEvent('download', { timeout: 60000 }),
      linkPage.click('a[data-lease-download]')
    ]);
    const linkBytes = fs.readFileSync(await linkDl.path());
    check('分享链接本地回退下载内容一致', linkBytes.length === content.length && md5(linkBytes) === expectedMd5, 'len=' + linkBytes.length);
    check('分享链接本地回退走 lease(mode=proxy) → /shared/<token>/download 原生下载',
      linkReqs.some(r => new URL(r.url).pathname === '/files/lease.php')
      && linkReqs.some(r => new URL(r.url).pathname === '/shared/' + shareToken + '/download'),
      linkReqs.map(r => r.method + ' ' + new URL(r.url).pathname).join(' | '));

    // ---------- 4. 分享空间（godi.js）本地回退 ----------
    const spaceCtx = await browser.newContext({ acceptDownloads: true });
    const spacePage = await spaceCtx.newPage();
    const spaceReqs = [];
    spacePage.on('request', req => spaceReqs.push({ url: req.url(), method: req.method() }));
    await spacePage.goto(BASE + '/share/' + SHARE_SPACE_TOKEN, { waitUntil: 'domcontentloaded' });
    const spaceRow = spacePage.locator('.file-item').filter({ hasText: fileName }).first();
    check('分享空间清单展示回退上传的文件', (await spaceRow.count()) === 1);
    const [spaceDl] = await Promise.all([
      spacePage.waitForEvent('download', { timeout: 60000 }),
      (async () => {
        await spaceRow.locator('#download_ico_one_file').click();
        await spacePage.waitForSelector('.ui-modal-overlay .ui-modal:visible');
        await spacePage.click('.ui-modal-overlay .ui-modal:visible .ui-modal__actions button.ui-btn:not(.ui-btn--ghost)');
      })()
    ]);
    const spaceBytes = fs.readFileSync(await spaceDl.path());
    check('分享空间本地回退下载内容一致', spaceBytes.length === content.length && md5(spaceBytes) === expectedMd5, 'len=' + spaceBytes.length);
    check('分享空间本地回退走 lease(mode=proxy) → /files/? 代理',
      spaceReqs.some(r => new URL(r.url).pathname === '/files/lease.php')
      && spaceReqs.some(r => new URL(r.url).pathname === '/files/' && r.method === 'GET'),
      spaceReqs.map(r => r.method + ' ' + new URL(r.url).pathname).join(' | '));
    check('页面无控制台错误', net.errors.length === 0, net.errors.join(' | '));

    // ---------- 5. 监控页与 JSON 接口（Q-04） ----------
    const anonAdmin = await browser.newContext();
    const monitorAnon = await anonAdmin.request.get(BASE + '/admin/monitor.php', { maxRedirects: 0 });
    check('未登录访问运行监控页被 302 拦截', monitorAnon.status() === 302 && (monitorAnon.headers()['location'] || '').includes('login'), 'status=' + monitorAnon.status());
    const monitorAnonJson = await anonAdmin.request.get(BASE + '/admin/monitor.php?format=json', { maxRedirects: 0 });
    check('未登录访问监控 JSON 同样被拦截', monitorAnonJson.status() === 302, 'status=' + monitorAnonJson.status());

    const adminCtx = await browser.newContext();
    const adminLogin = await adminCtx.request.post(BASE + '/admin/login.php', {
      form: { type: 'pass', username: 'admin', password: 'demo-admin' }, maxRedirects: 0
    });
    check('馆长登录成功', adminLogin.status() === 302 && (adminLogin.headers()['location'] || '').includes('message=ok'), 'status=' + adminLogin.status());
    const monitorPage = await adminCtx.newPage();
    const monitorErrors = [];
    monitorPage.on('pageerror', err => monitorErrors.push(err.message));
    const monitorResp = await monitorPage.goto(BASE + '/admin/monitor.php', { waitUntil: 'domcontentloaded' });
    const monitorHtml = await monitorPage.content();
    check('运行监控页可访问且包含关键区块',
      monitorResp.status() === 200 && monitorHtml.includes('运行监控') && monitorHtml.includes('告警规则')
      && monitorHtml.includes('支付通知失败') && monitorHtml.includes('后台任务状态') && monitorHtml.includes('异常请求分布'),
      'status=' + monitorResp.status());
    check('运行监控页无脚本错误', monitorErrors.length === 0, monitorErrors.join(' | '));
    const jsonResp = await adminCtx.request.get(BASE + '/admin/monitor.php?window=15&format=json');
    const jsonText = await jsonResp.text();
    let monitorJson = {};
    try { monitorJson = JSON.parse(jsonText); } catch (e) { /* ignore */ }
    const snap = monitorJson.snapshot || {};
    check('监控 JSON 接口返回完整快照结构',
      jsonResp.status() === 200 && typeof monitorJson.ok === 'boolean'
      && snap.http && snap.php && snap.queue && snap.payment && Array.isArray(snap.alerts) && snap.thresholds
      && snap.window_minutes === 15,
      'status=' + jsonResp.status() + ' body=' + jsonText.slice(0, 160));
    check('监控真实采集到请求指标与阈值',
      Number(snap.http && snap.http.total) > 0 && typeof (snap.http && snap.http.s5xx) === 'number'
      && Number(snap.thresholds && snap.thresholds.http_5xx_min) === 3
      && typeof (snap.queue && snap.queue.ready) === 'number'
      && typeof (snap.payment && snap.payment.notify_fail) === 'number',
      JSON.stringify({ http: snap.http, thresholds: snap.thresholds }).slice(0, 260));
    check('监控页（近 15 分钟）显示请求计数', /近 15 分钟/.test(monitorHtml));

    let cliJsonOk = false, cliDetail = '';
    try {
      const cliOut = execFileSync('php', ['bin/monitor.php', '--window=5'], { cwd: ROOT, encoding: 'utf8', timeout: 30000 });
      const parsed = JSON.parse(cliOut);
      cliJsonOk = !!(parsed && parsed.snapshot && parsed.snapshot.http && typeof parsed.ok === 'boolean' && parsed.snapshot.thresholds);
      cliDetail = 'ok=' + (parsed ? parsed.ok : 'null');
    } catch (e) {
      cliDetail = e && e.message ? e.message : String(e);
    }
    check('监控 CLI bin/monitor.php --window=5 返回结构化快照', cliJsonOk, cliDetail);
  } catch (err) {
    fail++;
    console.log('FAIL 异常中断 :: ' + (err && err.stack ? err.stack : err));
  } finally {
    try { if (browser) await browser.close(); } catch (e) { /* ignore */ }
    cleanup();
  }
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})();
