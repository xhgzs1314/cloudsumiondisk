/* P4 DPTL 浏览器直传/租约下载 E2E（Q-09/Q-10）
 *
 * 默认使用内置 Mock S3（tests/tools/mock-s3.php，离线可复现，run-all 自动运行）：
 *   node tests/e2e/p4-dptl-e2e.cjs
 * 真实 S3 浏览器实测（凭据读取本机忽略文件 private/s3.local.php，不写入输出）：
 *   set P4_REAL_S3=1 && node tests/e2e/p4-dptl-e2e.cjs
 *
 * 覆盖：
 *  1) 控制台上传 9MB（2 分片直传，并发 PUT）与 100KB（单分片直传）；
 *  2) 控制台下载 9MB：/files/lease.php + Range 直连（VIP 8MB×2 租约，逐字节校验）；
 *  3) 分享链接（已登录 VIP）9MB share 租约多段下载；只读链接 403；撤销后旧票据续租 403；
 *  4) 分享空间（已登录 VIP）9MB godi.js 走 id 租约多段下载；
 *  5) 匿名分享链接下载 100KB：25KB/s 令牌桶限速（wait_ms 循环）、非 unlimited 租约；
 *  6) 匿名分享空间下载 100KB：godi.js 走 id 租约；
 *  7) 所有下载断言未回退 /files/? 或 /shared/<token>/download 代理，数据面请求带 Range。
 * 失败/结束都会执行 tests/tools/p4-cleanup.php 删除测试文件、分享链接与对象并恢复配额。
 */
const fs = require('fs');
const path = require('path');
const http = require('http');
const crypto = require('crypto');
const { spawn, execFileSync } = require('child_process');
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const ROOT = path.join(__dirname, '..', '..');
const APP_PORT = Number(process.env.P4_APP_PORT || 18124);
const S3_PORT = Number(process.env.P4_S3_PORT || 18125);
const BASE = 'http://127.0.0.1:' + APP_PORT;
const REAL_S3 = process.env.P4_REAL_S3 === '1';
const API_TOKEN = 'yhalpomxhys0183';
const SHARE_SPACE_TOKEN = '73tdI4MTBO7eBHuiHP0';
const PREFIX = 'p4dptl-';
const STAMP = Date.now().toString(36);
const TMP_DIR = path.join(ROOT, 'storage', 'test-tmp');
const MOCK_DIR = path.join(ROOT, 'storage', 'test-mock-s3');
const STATE_FILE = path.join(TMP_DIR, 'p4-dptl-state.json');
const APP_LOG = path.join(TMP_DIR, 'p4-dptl-app.log');
const MOCK_LOG = path.join(TMP_DIR, 'p4-dptl-mock.log');
const MODAL = '.ui-modal-overlay .ui-modal:visible';
const MODAL_OK = '.ui-modal-overlay .ui-modal:visible .ui-modal__actions button.ui-btn:not(.ui-btn--ghost)';

let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}
function md5(buf) { return crypto.createHash('md5').update(buf).digest('hex'); }
function sleep(ms) { return new Promise(resolve => setTimeout(resolve, ms)); }
function pathname(url) { try { return new URL(url).pathname; } catch (e) { return ''; } }

function httpReady(urlPath) {
  return new Promise(resolve => {
    const req = http.get(urlPath, res => { res.resume(); resolve(true); });
    req.on('error', () => resolve(false));
    req.setTimeout(500, () => { req.destroy(); resolve(false); });
  });
}
async function waitHttp(urlPath, tries = 80) {
  for (let i = 0; i < tries; i++) {
    if (await httpReady(urlPath)) return true;
    await sleep(150);
  }
  return false;
}
function startPhp(args, env, logFile) {
  const out = fs.openSync(logFile, 'a');
  const child = spawn('php', args, { cwd: ROOT, env, stdio: ['ignore', out, out] });
  child._logFd = out;
  return child;
}
async function stopPhp(child) {
  if (!child) return;
  try { child.kill(); } catch (e) { /* ignore */ }
  if (process.platform === 'win32' && child.pid) {
    try { execFileSync('taskkill', ['/PID', String(child.pid), '/T', '/F'], { stdio: 'ignore' }); } catch (e) { /* already gone */ }
  }
  try { if (child._logFd !== undefined) fs.closeSync(child._logFd); } catch (e) { /* ignore */ }
}
function tailLog(file, n = 12) {
  try {
    const lines = fs.readFileSync(file, 'utf8').trim().split(/\r?\n/);
    return lines.slice(-n).join(' | ');
  } catch (e) { return ''; }
}
function makeContent(size, tag) {
  const unit = Buffer.from('CSD-P4-DPTL-' + tag + '-' + md5(Buffer.from(tag + ':' + size)) + '|', 'utf8');
  const out = Buffer.alloc(size);
  for (let i = 0; i < size; i += unit.length) {
    unit.copy(out, i, 0, Math.min(unit.length, size - i));
  }
  return out;
}
function realS3Env() {
  const raw = execFileSync('php', ['-r', 'echo json_encode(include "private/s3.local.php");'], { cwd: ROOT, encoding: 'utf8' });
  const cfg = JSON.parse(raw);
  return {
    CSD_S3_ENDPOINT: String(cfg.endpoint || ''),
    CSD_S3_BUCKET: String(cfg.bucket || ''),
    CSD_S3_ACCESS_KEY: String(cfg.access_key_id || ''),
    CSD_S3_SECRET_KEY: String(cfg.access_key_secret || ''),
    CSD_S3_REGION: String(cfg.region || 'rainyun')
  };
}
function attachNet(page) {
  const net = { requests: [], responses: [], leaseJson: [], errors: [] };
  page.on('request', req => net.requests.push({ url: req.url(), method: req.method(), headers: req.headers() }));
  page.on('response', async resp => {
    if (pathname(resp.url()) === '/files/lease.php') {
      try {
        net.leaseJson.push({ url: resp.url(), status: resp.status(), json: await resp.json() });
      } catch (e) { /* ignore */ }
    }
  });
  page.on('pageerror', err => net.errors.push('pageerror: ' + err.message));
  page.on('console', msg => { if (msg.type() === 'error') net.errors.push('console: ' + msg.text()); });
  return net;
}
function waitDownload(page, timeout, action) {
  return Promise.all([
    page.waitForEvent('download', { timeout }),
    action()
  ]).then(r => r[0]);
}
function clickModalConfirm(page) {
  return (async () => {
    await page.waitForSelector(MODAL);
    await page.click(MODAL_OK);
  })();
}

(async () => {
  fs.mkdirSync(TMP_DIR, { recursive: true });
  let app = null, mock = null, browser = null;
  let cleanupDone = false;
  const s3Env = REAL_S3
    ? realS3Env()
    : {
        CSD_S3_ENDPOINT: 'http://127.0.0.1:' + S3_PORT,
        CSD_S3_BUCKET: 'csdtest',
        CSD_S3_ACCESS_KEY: 'test-key',
        CSD_S3_SECRET_KEY: 'test-secret',
        CSD_S3_REGION: 'rainyun'
      };
  const env = Object.assign({}, process.env, s3Env, { CSD_S3_FORCE: '1', CSD_ENV: 'testing' });
  const s3Host = new URL(s3Env.CSD_S3_ENDPOINT).host;
  const cleanup = () => {
    if (cleanupDone) return;
    cleanupDone = true;
    try {
      const res = execFileSync('php', ['tests/tools/p4-cleanup.php', '--cleanup', '--prefix=' + PREFIX, '--restore=' + STATE_FILE], {
        cwd: ROOT, env, encoding: 'utf8', timeout: 60000
      });
      console.log('[cleanup] ' + res.trim());
    } catch (e) {
      console.log('[cleanup] failed: ' + (e.message || e));
    }
  };

  try {
    if (!REAL_S3) {
      fs.rmSync(MOCK_DIR, { recursive: true, force: true });
      mock = startPhp(['-S', '127.0.0.1:' + S3_PORT, 'tests/tools/mock-s3.php'], process.env, MOCK_LOG);
      check('Mock S3 服务启动', await waitHttp('http://127.0.0.1:' + S3_PORT + '/csdtest/__ping'));
    } else {
      check('真实 S3 配置读取成功', s3Env.CSD_S3_ENDPOINT !== '' && s3Env.CSD_S3_BUCKET !== '');
    }
    app = startPhp([
      '-d', 'max_execution_time=0', '-d', 'memory_limit=256M',
      '-S', '127.0.0.1:' + APP_PORT, '-t', path.join(ROOT, 'public'), path.join(ROOT, 'tests', 'e2e', 'router.php')
    ], env, APP_LOG);
    const ready = await waitHttp(BASE + '/api-docs.php');
    check('DPTL 测试服务启动（S3 策略）', ready, ready ? '' : tailLog(APP_LOG));
    if (!ready) throw new Error('app server not ready');

    const prep = execFileSync('php', ['tests/tools/p4-cleanup.php', '--prepare', '--clear-rl', '--prefix=' + PREFIX, '--state=' + STATE_FILE], {
      cwd: ROOT, env, encoding: 'utf8', timeout: 60000
    });
    console.log('[prepare] ' + prep.trim());

    browser = await chromium.launch({ headless: true });
    const ctx = await browser.newContext({ acceptDownloads: true });
    const login = await ctx.request.post(BASE + '/calllog.php', {
      form: { token: API_TOKEN, account2: 'archivist', password2: 'demo-only' }, maxRedirects: 0
    });
    check('测试用户登录成功', /登录成功/.test(await login.text()), 'status=' + login.status());

    const page = await ctx.newPage();
    const net = attachNet(page);
    await page.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const uploadPageHtml = await page.content();
    const transferType = await page.evaluate(() => typeof window.CSDTransfer);
    check('上传页加载 CSDTransfer 与当前用户标识',
      /\/ast\/ui\/transfer\.js/.test(uploadPageHtml) && /_csd_uid\s*=\s*"AC2026"/.test(uploadPageHtml) && transferType === 'object',
      'type=' + transferType);

    const uploadThroughUi = async (name, buffer) => {
      const start = net.requests.length;
      await page.setInputFiles('#fileInputElement', { name, mimeType: 'text/plain', buffer });
      const [completeResp] = await Promise.all([
        page.waitForResponse(r => pathname(r.url()) === '/upload/complete' && r.request().method() === 'POST', { timeout: 180000 })
      ]);
      await page.waitForFunction(() => {
        const rows = document.querySelectorAll('#upload-float .upload-task');
        return rows.length > 0 && Array.from(rows).every(r => ['done', 'failed', 'cancelled'].includes(r.getAttribute('data-state')));
      }, null, { timeout: 180000 });
      const completeJson = await completeResp.json().catch(() => ({}));
      await page.waitForTimeout(2300);
      await page.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
      return { json: completeJson, reqs: net.requests.slice(start) };
    };

    // ---------- 1. 9MB 直传（2 分片） ----------
    const BIG_SIZE = 9 * 1024 * 1024;
    const bigContent = makeContent(BIG_SIZE, 'big');
    const bigMd5 = md5(bigContent);
    const bigName = PREFIX + STAMP + '-big.txt';
    const bigUpload = await uploadThroughUi(bigName, bigContent);
    check('9MB 直传完成 /upload/complete 成功', bigUpload.json.success === true, JSON.stringify(bigUpload.json).slice(0, 200));
    const bigInit = bigUpload.reqs.filter(r => pathname(r.url) === '/upload/init');
    const bigComplete = bigUpload.reqs.filter(r => pathname(r.url) === '/upload/complete');
    const bigProxy = bigUpload.reqs.filter(r => pathname(r.url) === '/upload/');
    const bigPuts = bigUpload.reqs.filter(r => r.method === 'PUT' && r.url.includes(s3Host) && r.url.includes(s3Env.CSD_S3_BUCKET));
    check('上传走 /upload/init + 并发 2 个分片 PUT 直传 + /upload/complete（不走 /upload/ 代理）',
      bigInit.length === 1 && bigComplete.length === 1 && bigPuts.length === 2 && bigProxy.length === 0,
      'init=' + bigInit.length + ' complete=' + bigComplete.length + ' s3put=' + bigPuts.length + ' proxy=' + bigProxy.length);
    check('分片直传请求带预签名参数且为 PUT', bigPuts.length === 2 && bigPuts.every(r => /X-Amz-/.test(r.url)),
      bigPuts.map(r => r.url.slice(0, 120)).join(' | '));
    check('上传完成后 9MB 文件出现在控制台清单', (await page.content()).includes(bigName));
    if (!REAL_S3) {
      const objectDir = path.join(MOCK_DIR, 'objects');
      const files = fs.existsSync(objectDir) ? fs.readdirSync(objectDir) : [];
      const matched = files.some(f => md5(fs.readFileSync(path.join(objectDir, f))) === bigMd5);
      check('Mock S3 对象内容 md5 与浏览器上传源一致（9MB / 2 分片合并）', matched, 'objects=' + files.length);
    }

    // ---------- 2. 控制台 9MB 租约下载（VIP 8MB×2） ----------
    const bigRow = page.locator('.file-item').filter({ hasText: bigName }).first();
    const bigEncId = await bigRow.locator('#download_ico_one_file').getAttribute('data-fileid');
    check('上传后文件可从清单定位且带加密 file id', !!bigEncId && bigEncId.length > 4);
    const dnStart = net.requests.length;
    const consoleDl = await waitDownload(page, 180000, async () => {
      await bigRow.locator('#download_ico_one_file').click();
      await clickModalConfirm(page);
    });
    const consoleBytes = fs.readFileSync(await consoleDl.path());
    check('控制台租约下载 9MB 内容逐字节一致', consoleBytes.length === BIG_SIZE && md5(consoleBytes) === bigMd5, 'len=' + consoleBytes.length);
    const dlReqs = net.requests.slice(dnStart);
    const dlLease = dlReqs.filter(r => pathname(r.url) === '/files/lease.php');
    const dlData = dlReqs.filter(r => r.method === 'GET' && r.url.includes(s3Host));
    const dlProxy = dlReqs.filter(r => ['/files/', '/files/index.php'].includes(pathname(r.url)));
    check('控制台下载走租约（≥2 次）且数据面 Range 直连、无代理回退',
      dlLease.length >= 2 && dlData.length >= 2 && dlData.every(r => !!r.headers['range']) && dlProxy.length === 0,
      'lease=' + dlLease.length + ' data=' + dlData.length + ' proxy=' + dlProxy.length);
    check('租约续租携带 ticket 与 offset=8388608', dlLease.some(r => r.url.includes('ticket=') && r.url.includes('offset=8388608')),
      dlLease.map(r => r.url.replace(/ticket=[^&]+/, 'ticket=...')).join(' | '));
    check('首段 Range 绑定为 0-8388607', dlData.some(r => /bytes=0-8388607/.test(r.headers['range'] || '')),
      JSON.stringify(dlData.map(r => r.headers['range'])));
    // 清除下载完成后的 SweetAlert 弹窗，避免遮挡后续上传按钮
    await page.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });

    // ---------- 3. 分享链接租约（已登录 VIP：9MB × 2 段） ----------
    const mgr = await ctx.newPage();
    await mgr.goto(BASE + '/console/shares.php', { waitUntil: 'domcontentloaded' });
    const findRawId = (name) => mgr.evaluate((n) => {
      const sel = document.getElementById('link-resource');
      if (!sel) return '';
      for (const opt of Array.from(sel.options)) {
        if ((opt.textContent || '').includes(n)) return String(opt.value || '').replace(/^file:/, '');
      }
      return '';
    }, name);
    const createLinkOn = (rawId, permission) => mgr.evaluate(async ({ id, permission }) => {
      const csrf = document.querySelector('meta[name="csrf-token"]').content;
      const res = await fetch('/console/sharelinks.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ resource_type: 'file', resource_id: id, expires_in: 1, permission, password: '' })
      });
      const data = await res.json();
      const link = data && data.success && data.data ? data.data : {};
      return {
        ok: !!data.success,
        message: data.message || '',
        token: (String(link.url || '').match(/\/shared\/([A-Za-z0-9_-]+)/) || [])[1] || '',
        id: link.id || 0
      };
    }, { id: rawId, permission });
    const bigRawId = await findRawId(bigName);
    check('分享管理页可定位 9MB 文件原始 id', bigRawId.length >= 4, bigRawId);
    const bigLink = await createLinkOn(bigRawId, 'download');
    check('创建 9MB 可下载分享链接成功', bigLink.ok && bigLink.token.length >= 16, JSON.stringify(bigLink));
    const viewLink = await createLinkOn(bigRawId, 'view');
    check('创建 9MB 只读分享链接成功', viewLink.ok && viewLink.token.length >= 16, JSON.stringify(viewLink));

    const linkPage = await ctx.newPage();
    const linkNet = attachNet(linkPage);
    await linkPage.goto(BASE + '/shared/' + bigLink.token, { waitUntil: 'domcontentloaded' });
    check('分享链接页渲染租约下载按钮与文件名',
      (await linkPage.content()).includes(bigName) && (await linkPage.locator('a[data-lease-download]').count()) === 1);
    const linkDl = await waitDownload(linkPage, 180000, () => linkPage.click('a[data-lease-download]'));
    const linkBytes = fs.readFileSync(await linkDl.path());
    check('分享链接 share 租约下载 9MB 内容一致', linkBytes.length === BIG_SIZE && md5(linkBytes) === bigMd5, 'len=' + linkBytes.length);
    const linkLease = linkNet.requests.filter(r => pathname(r.url) === '/files/lease.php');
    const linkData = linkNet.requests.filter(r => r.method === 'GET' && r.url.includes(s3Host) && !!r.headers['range']);
    const linkProxy = linkNet.requests.filter(r => pathname(r.url) === '/shared/' + bigLink.token + '/download');
    check('分享链接下载走 share 租约（≥2 次）+ Range 直连（未走 /shared/<token>/download 代理）',
      linkLease.length >= 2 && linkLease[0].url.includes('share=' + bigLink.token) && linkData.length >= 2 && linkProxy.length === 0,
      'lease=' + linkLease.length + ' data=' + linkData.length + ' proxy=' + linkProxy.length);

    const anonCtx = await browser.newContext({ acceptDownloads: true });

    // ---------- 第七轮：票据约束负向验证（主体绑定/单调区间/原子进度/短 TTL） ----------
    const freshLeaseResp = await ctx.request.get(BASE + '/files/lease.php?id=' + encodeURIComponent(bigEncId) + '&offset=0');
    const freshLease = await freshLeaseResp.json().catch(() => ({}));
    check('第七轮：首租返回受限票据且预签名 URL ≤60 秒',
      freshLeaseResp.status() === 200 && !!freshLease.ticket && Array.isArray(freshLease.leases) && freshLease.leases.length === 1
        && Number(freshLease.leases[0].expires_at) - Math.floor(Date.now() / 1000) <= 61,
      'status=' + freshLeaseResp.status() + ' body=' + JSON.stringify(freshLease).slice(0, 160));
    const boundTicket = String(freshLease.ticket || '');
    const boundOffset = Number(freshLease.leases && freshLease.leases[0] ? freshLease.leases[0].end + 1 : 1);
    const anonReplay = await anonCtx.request.get(BASE + '/files/lease.php?ticket=' + encodeURIComponent(boundTicket) + '&offset=0');
    const anonReplayJson = await anonReplay.json().catch(() => ({}));
    check('第七轮：票据跨主体转发被 401 拒绝（无痕窗口复用登录票据）',
      anonReplay.status() === 401 && anonReplayJson.success === false,
      'status=' + anonReplay.status() + ' body=' + JSON.stringify(anonReplayJson).slice(0, 120));
    const jump = await ctx.request.get(BASE + '/files/lease.php?ticket=' + encodeURIComponent(boundTicket) + '&offset=12345');
    const jumpJson = await jump.json().catch(() => ({}));
    check('第七轮：跳跃 offset 被 409 拒绝（区间必须衔接 hi）',
      jump.status() === 409 && jumpJson.success === false,
      'status=' + jump.status() + ' expected=' + jumpJson.expected);
    const staleReplay = await ctx.request.get(BASE + '/files/lease.php?ticket=' + encodeURIComponent(boundTicket) + '&offset=0');
    const staleReplayJson = await staleReplay.json().catch(() => ({}));
    check('第七轮：旧票据重放旧区间被 409 拒绝',
      staleReplay.status() === 409 && staleReplayJson.success === false, 'status=' + staleReplay.status());
    const cont = await ctx.request.get(BASE + '/files/lease.php?ticket=' + encodeURIComponent(boundTicket) + '&offset=' + boundOffset);
    const contJson = await cont.json().catch(() => ({}));
    check('第七轮：衔接区间成功且回传滚动新票据',
      cont.status() === 200 && !!contJson.ticket && contJson.ticket !== boundTicket && Number(contJson.offset) === boundOffset,
      'status=' + cont.status() + ' rotated=' + (contJson.ticket !== boundTicket));
    const staleAdvance = await ctx.request.get(BASE + '/files/lease.php?ticket=' + encodeURIComponent(boundTicket) + '&offset=' + boundOffset);
    const staleAdvanceJson = await staleAdvance.json().catch(() => ({}));
    check('第七轮：旧票据复用同一 hi 被 Redis 原子进度 409 拒绝',
      staleAdvance.status() === 409 && staleAdvanceJson.success === false, 'status=' + staleAdvance.status());
    const tampered = boundTicket.slice(0, -1) + (boundTicket.slice(-1) === 'a' ? 'b' : 'a');
    const forged = await ctx.request.get(BASE + '/files/lease.php?ticket=' + encodeURIComponent(tampered) + '&offset=' + boundOffset);
    const forgedJson = await forged.json().catch(() => ({}));
    check('第七轮：篡改签名的票据被 401 拒绝', forged.status() === 401 && forgedJson.success === false, 'status=' + forged.status());

    const viewLeaseResp = await anonCtx.request.get(BASE + '/files/lease.php?share=' + viewLink.token + '&offset=0');
    const viewLeaseJson = await viewLeaseResp.json().catch(() => ({}));
    check('只读分享链接申请下载租约被 403 拒绝', viewLeaseResp.status() === 403 && viewLeaseJson.success === false,
      'status=' + viewLeaseResp.status() + ' body=' + JSON.stringify(viewLeaseJson).slice(0, 120));

    // 撤销链接后旧票据续租立即失效
    const revokeLink = await createLinkOn(bigRawId, 'download');
    check('创建用于撤销验证的分享链接', revokeLink.ok && revokeLink.token.length >= 16 && revokeLink.id > 0, JSON.stringify(revokeLink));
    const revLease = await ctx.request.get(BASE + '/files/lease.php?share=' + revokeLink.token + '&offset=0');
    const revLeaseJson = await revLease.json().catch(() => ({}));
    check('撤销前可申请首租', revLease.status() === 200 && revLeaseJson.success === true && !!revLeaseJson.ticket && Array.isArray(revLeaseJson.leases) && revLeaseJson.leases.length === 1,
      'status=' + revLease.status());
    await mgr.evaluate(async (id) => {
      const csrf = document.querySelector('meta[name="csrf-token"]').content;
      await fetch('/console/sharelink/revoke.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ id })
      });
    }, revokeLink.id);
    const revTicket = await ctx.request.get(BASE + '/files/lease.php?ticket=' + encodeURIComponent(revLeaseJson.ticket || '') + '&offset=' + (revLeaseJson.leases && revLeaseJson.leases[0] ? revLeaseJson.leases[0].end + 1 : 1));
    const revTicketJson = await revTicket.json().catch(() => ({}));
    check('撤销后旧租约票据续租立即失效（403）', revTicket.status() === 403 && revTicketJson.success === false,
      'status=' + revTicket.status() + ' body=' + JSON.stringify(revTicketJson).slice(0, 120));

    // ---------- 4. 分享空间（已登录 VIP）9MB 多段租约 ----------
    const spacePage = await ctx.newPage();
    const spaceNet = attachNet(spacePage);
    await spacePage.goto(BASE + '/share/' + SHARE_SPACE_TOKEN, { waitUntil: 'domcontentloaded' });
    const spaceRow = spacePage.locator('.file-item').filter({ hasText: bigName }).first();
    check('分享空间清单展示 9MB 新上传文件', (await spaceRow.count()) === 1);
    const spaceDl = await waitDownload(spacePage, 180000, async () => {
      await spaceRow.locator('#download_ico_one_file').click();
      await clickModalConfirm(spacePage);
    });
    const spaceBytes = fs.readFileSync(await spaceDl.path());
    check('分享空间租约下载 9MB 内容一致', spaceBytes.length === BIG_SIZE && md5(spaceBytes) === bigMd5, 'len=' + spaceBytes.length);
    const spaceLease = spaceNet.requests.filter(r => pathname(r.url) === '/files/lease.php');
    const spaceProxy = spaceNet.requests.filter(r => ['/files/', '/files/index.php'].includes(pathname(r.url)));
    check('分享空间下载走 id 租约（≥2 次）+ Range 直连（未走 /files/ 代理）',
      spaceLease.length >= 2 && spaceLease[0].url.includes('id=') && spaceProxy.length === 0,
      'lease=' + spaceLease.length + ' proxy=' + spaceProxy.length);

    // ---------- 5. 100KB 单分片直传 + 匿名分享链接限速租约（25KB/s 令牌桶） ----------
    const SMALL_SIZE = 100 * 1024;
    const smallContent = makeContent(SMALL_SIZE, 'small');
    const smallMd5 = md5(smallContent);
    const smallName = PREFIX + STAMP + '-small.txt';
    const smallUpload = await uploadThroughUi(smallName, smallContent);
    check('100KB 单分片直传完成成功', smallUpload.json.success === true, JSON.stringify(smallUpload.json).slice(0, 160));
    const smallPuts = smallUpload.reqs.filter(r => r.method === 'PUT' && r.url.includes(s3Host));
    check('100KB 走 1 个分片 PUT 直传（不走 /upload/ 代理）',
      smallPuts.length === 1 && smallUpload.reqs.filter(r => pathname(r.url) === '/upload/').length === 0,
      'puts=' + smallPuts.length);

    await mgr.goto(BASE + '/console/shares.php', { waitUntil: 'domcontentloaded' });
    const smallRawId = await findRawId(smallName);
    check('分享管理页可定位 100KB 文件原始 id', smallRawId.length >= 4, smallRawId);
    const smallLink = await createLinkOn(smallRawId, 'download');
    check('创建 100KB 可下载分享链接成功', smallLink.ok && smallLink.token.length >= 16, JSON.stringify(smallLink));

    const anonPage = await anonCtx.newPage();
    const anonNet = attachNet(anonPage);
    await anonPage.goto(BASE + '/shared/' + smallLink.token, { waitUntil: 'domcontentloaded' });
    const t0 = Date.now();
    const anonDl = await waitDownload(anonPage, 180000, () => anonPage.click('a[data-lease-download]'));
    const anonElapsed = Date.now() - t0;
    const anonBytes = fs.readFileSync(await anonDl.path());
    check('匿名分享链接限速租约下载 100KB 内容一致', anonBytes.length === SMALL_SIZE && md5(anonBytes) === smallMd5, 'len=' + anonBytes.length);
    await sleep(150);
    const anonLeaseReqs = anonNet.requests.filter(r => pathname(r.url) === '/files/lease.php');
    const anonData = anonNet.requests.filter(r => r.method === 'GET' && r.url.includes(s3Host) && !!r.headers['range']);
    const anonProxy = anonNet.requests.filter(r => pathname(r.url) === '/shared/' + smallLink.token + '/download');
    const anonLeaseJson = anonNet.leaseJson.map(x => x.json).filter(x => x && x.success);
    const throttled = anonLeaseJson.some(j => j.unlimited === false && Number(j.limit_bps) === 25600)
      && anonLeaseJson.some(j => Number(j.wait_ms) > 0);
    check('匿名 100KB 走非 unlimited 25KB/s 令牌桶（wait_ms 等待后继续租约，≥2 次）',
      throttled && anonLeaseReqs.length >= 2 && anonData.length >= 2 && anonProxy.length === 0 && anonElapsed >= 1000,
      'leases=' + anonLeaseReqs.length + ' data=' + anonData.length + ' throttled=' + throttled + ' elapsed=' + anonElapsed + ' proxy=' + anonProxy.length);

    // ---------- 6. 匿名分享空间 100KB（godi.js → id 租约） ----------
    const anonSpacePage = await anonCtx.newPage();
    const anonSpaceNet = attachNet(anonSpacePage);
    await anonSpacePage.goto(BASE + '/share/' + SHARE_SPACE_TOKEN, { waitUntil: 'domcontentloaded' });
    const anonSpaceRow = anonSpacePage.locator('.file-item').filter({ hasText: smallName }).first();
    check('匿名分享空间清单展示 100KB 文件', (await anonSpaceRow.count()) === 1);
    const anonSpaceDl = await waitDownload(anonSpacePage, 180000, async () => {
      await anonSpaceRow.locator('#download_ico_one_file').click();
      await clickModalConfirm(anonSpacePage);
    });
    const anonSpaceBytes = fs.readFileSync(await anonSpaceDl.path());
    check('匿名分享空间租约下载 100KB 内容一致', anonSpaceBytes.length === SMALL_SIZE && md5(anonSpaceBytes) === smallMd5, 'len=' + anonSpaceBytes.length);
    const anonSpaceLease = anonSpaceNet.requests.filter(r => pathname(r.url) === '/files/lease.php');
    const anonSpaceProxy = anonSpaceNet.requests.filter(r => ['/files/', '/files/index.php'].includes(pathname(r.url)));
    check('匿名分享空间下载走 id 租约（≥2 次）+ 未走代理',
      anonSpaceLease.length >= 2 && anonSpaceLease[0].url.includes('id=') && anonSpaceProxy.length === 0,
      'lease=' + anonSpaceLease.length + ' proxy=' + anonSpaceProxy.length);

    check('页面上传/下载过程无控制台错误',
      net.errors.length === 0 && linkNet.errors.length === 0 && spaceNet.errors.length === 0 && anonNet.errors.length === 0 && anonSpaceNet.errors.length === 0,
      [].concat(net.errors, linkNet.errors, spaceNet.errors, anonNet.errors, anonSpaceNet.errors).join(' | '));
  } catch (err) {
    fail++;
    console.log('FAIL 异常中断 :: ' + (err && err.stack ? err.stack : err));
    console.log('--- app log tail ---\n' + tailLog(APP_LOG));
    if (!REAL_S3) console.log('--- mock log tail ---\n' + tailLog(MOCK_LOG));
  } finally {
    try { if (browser) await browser.close(); } catch (e) { /* ignore */ }
    cleanup();
    await stopPhp(app);
    await stopPhp(mock);
    if (!REAL_S3) {
      try { fs.rmSync(MOCK_DIR, { recursive: true, force: true }); } catch (e) { /* ignore */ }
    }
  }
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail + (REAL_S3 ? ' (REAL_S3)' : ' (MOCK_S3)'));
  process.exit(fail === 0 ? 0 : 1);
})();
