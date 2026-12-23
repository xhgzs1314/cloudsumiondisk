/* 多匙（MultiKey）V1 全流程 E2E（K-10 / K-14 / K-15）
 *
 * 默认独立起停 18126(应用) / 18127(Mock S3) / 18128(独立见证签名服务) 与浏览器；
 * 真实 OSS/S3 模式：set MK_REAL_S3=1 && node tests/e2e/multikey-v1-e2e.cjs
 * （读取本机忽略文件 private/s3.local.php，不打印凭据，结束时删除测试对象并校验无残留）：
 *  1) 控制台登录 → 文件设置弹窗「接入策略」配置双公钥 pk_A/pk_B，界面显示 file_id/kid/family 并持久化；
 *  2) challenge 下发公开 pk_a 与 server_time；SDK 支持免 pk_a、显式 pk_a 一致性校验、服务端时间校准、
 *     409 自动重新取 challenge 重试与结构化错误；
 *  3) 两个渠道证书（sk_A 离线签发 A_attest）→ 浏览器内 MultiKey.authenticate 现场合成 proof
 *     取得租约首包 → Range 直连对象存储取得字节 → MultiKey.download 走既有 CSDTransfer 完成下载且逐字节一致；
 *  4) 轮换双根（新 pk_A/pk_B + 新独立见证服务）→ 旧渠道失败、新渠道成功；
 *  5) 撤销单渠道证书 → 该渠道 403，另一渠道仍成功；
 *  6) 独立见证服务停机 → 503 受控文案，不本地兜底、不产生租约；清理测试数据与对象无残留。
 */
const fs = require('fs');
const path = require('path');
const http = require('http');
const crypto = require('crypto');
const { spawn, execFileSync } = require('child_process');
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const ROOT = path.join(__dirname, '..', '..');
const APP_PORT = Number(process.env.MK_APP_PORT || 18126);
const S3_PORT = Number(process.env.MK_S3_PORT || 18127);
const WITNESS_PORT = Number(process.env.MK_WITNESS_PORT || 18128);
const REAL_S3 = process.env.MK_REAL_S3 === '1';
const BASE = 'http://127.0.0.1:' + APP_PORT;
const WITNESS_URL = 'http://127.0.0.1:' + WITNESS_PORT + '/sign';
const API_TOKEN = 'yhalpomxhys0183';
const FILE_ID = 'MKV1E2E';
const FILE_NAME = 'multikey-e2e.bin';
const SIZE = 98304;
const STAMP = Date.now().toString(36);
const TMP_DIR = path.join(ROOT, 'storage', 'test-tmp');
const APP_LOG = path.join(TMP_DIR, 'mk-e2e-app.log');
const S3_LOG = path.join(TMP_DIR, 'mk-e2e-s3.log');
const WITNESS_LOG = path.join(TMP_DIR, 'mk-e2e-witness.log');
const OBJECT_KEY = 'mk-e2e-object-' + STAMP;

let pass = 0, fail = 0;
const checks = [];
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}

function sleep(ms) { return new Promise(r => setTimeout(r, ms)); }
function md5(buf) { return crypto.createHash('md5').update(buf).digest('hex'); }
function phpJson(args, extraEnv) {
  const out = execFileSync('php', args, {
    cwd: ROOT,
    encoding: 'utf8',
    timeout: 60000,
    env: extraEnv ? Object.assign({}, process.env, extraEnv) : process.env
  });
  return JSON.parse(out.trim());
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
function keygen(role) {
  const data = phpJson(['bin/mk-keygen.php', 'keygen', '--role=' + role]);
  return { pk: data['pk_' + role.toLowerCase()], sk: data['sk_' + role.toLowerCase()], kid: data['kid_' + role.toLowerCase()] };
}
function channelKey() {
  return phpJson(['bin/mk-keygen.php', 'channel']);
}
function issueCert(a, channel, ch, fileId) {
  return phpJson([
    'bin/mk-keygen.php', 'cert',
    '--sk-a=' + a.sk, '--pk-a=' + a.pk, '--pk-c=' + channel.pk_c,
    '--channel=' + ch, '--file=' + fileId, '--days=1'
  ]);
}
function sortDeep(v) {
  if (Array.isArray(v)) return v.map(sortDeep);
  if (v && typeof v === 'object') {
    const o = {};
    Object.keys(v).sort().forEach(k => { o[k] = sortDeep(v[k]); });
    return o;
  }
  return v;
}
function canonical(v) { return JSON.stringify(sortDeep(v)); }
function certIdOf(cert) { return crypto.createHash('sha256').update(canonical(cert), 'utf8').digest('hex'); }

function makeContent(size, tag) {
  const unit = Buffer.from('CSD-MK-V1-' + tag + '-' + md5(Buffer.from(tag + ':unit')) + '|', 'utf8');
  const out = Buffer.alloc(size);
  for (let i = 0; i < size; i += unit.length) {
    unit.copy(out, i, 0, Math.min(unit.length, size - i));
  }
  return out;
}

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
function startWitness(keyFile) {
  const env = Object.assign({}, process.env, { CSD_MK_WITNESS_SK_FILE: keyFile });
  delete env.CSD_MK_WITNESS_SK_B;
  delete env.CSD_MK_WITNESS_TOKEN;
  return startPhp(['-S', '127.0.0.1:' + WITNESS_PORT, 'bin/mk-witnessd.php'], env, WITNESS_LOG);
}

(async () => {
  fs.mkdirSync(TMP_DIR, { recursive: true });
  let app = null, mock = null, witness = null, browser = null;
  let cleanupDone = false;
  const keyFiles = [];
  const content = makeContent(SIZE, STAMP);
  const s3Env = REAL_S3
    ? realS3Env()
    : {
        CSD_S3_ENDPOINT: 'http://127.0.0.1:' + S3_PORT,
        CSD_S3_BUCKET: 'csdtest',
        CSD_S3_ACCESS_KEY: 'test-key',
        CSD_S3_SECRET_KEY: 'test-secret',
        CSD_S3_REGION: 'rainyun'
      };
  const env = Object.assign({}, process.env, s3Env, {
    CSD_S3_FORCE: '1',
    CSD_ENV: 'testing',
    CSD_MK_WITNESS_URL: WITNESS_URL
  });
  const objectPath = path.join(ROOT, 'storage', 'test-mock-s3', 'objects',
    crypto.createHash('sha256').update('csdtest\0' + OBJECT_KEY, 'utf8').digest('hex'));
  const payloadPath = path.join(TMP_DIR, 'mk-e2e-payload-' + STAMP + '.bin');
  let cleanupResult = null;
  const cleanup = () => {
    if (cleanupDone) return;
    cleanupDone = true;
    try {
      const args = ['tests/tools/mk-e2e-prep.php', '--cleanup', '--file=' + FILE_ID, '--key=' + OBJECT_KEY];
      if (REAL_S3) args.push('--real');
      const res = execFileSync('php', args, {
        cwd: ROOT, env, encoding: 'utf8', timeout: 60000
      });
      console.log('[cleanup] ' + res.trim());
      cleanupResult = JSON.parse(res.trim());
    } catch (e) {
      cleanupResult = { ok: false };
      console.log('[cleanup] failed: ' + (e.message || e));
    }
    for (const f of keyFiles) {
      try { fs.unlinkSync(f); } catch (e) { /* ignore */ }
    }
    try { fs.unlinkSync(payloadPath); } catch (e) { /* ignore */ }
  };

  try {
    // ---------- 基础服务 ----------
    if (!REAL_S3) {
      fs.mkdirSync(path.dirname(objectPath), { recursive: true });
      fs.writeFileSync(objectPath, content);
      mock = startPhp(['-S', '127.0.0.1:' + S3_PORT, 'tests/tools/mock-s3.php'], process.env, S3_LOG);
      check('Mock S3 服务启动', await waitHttp('http://127.0.0.1:' + S3_PORT + '/csdtest/__ping'));
    } else {
      check('真实 OSS/S3 配置读取成功', !!s3Env.CSD_S3_ENDPOINT && !!s3Env.CSD_S3_BUCKET);
      fs.writeFileSync(payloadPath, content);
    }

    const b1 = keygen('B');
    const keyFile1 = path.join(TMP_DIR, 'mk-e2e-sk-b1-' + STAMP + '.key');
    fs.writeFileSync(keyFile1, JSON.stringify({ sk_b: b1.sk }));
    keyFiles.push(keyFile1);
    witness = startWitness(keyFile1);
    check('独立见证签名服务启动', await waitHttp('http://127.0.0.1:' + WITNESS_PORT + '/health'));

    const prepArgs = ['tests/tools/mk-e2e-prep.php', '--prepare', '--file=' + FILE_ID, '--key=' + OBJECT_KEY, '--size=' + SIZE];
    if (REAL_S3) prepArgs.push('--real', '--payload=' + payloadPath);
    const prep = phpJson(prepArgs, env);
    const encId = prep.enc_id;
    check('E2E 测试文件记录准备完成', !!prep.ok && !!encId);

    app = startPhp([
      '-d', 'max_execution_time=0', '-d', 'memory_limit=256M',
      '-S', '127.0.0.1:' + APP_PORT, '-t', path.join(ROOT, 'public'), path.join(ROOT, 'tests', 'e2e', 'router.php')
    ], env, APP_LOG);
    const ready = await waitHttp(BASE + '/api-docs.php');
    check('多匙测试应用服务启动', ready, ready ? '' : tailLog(APP_LOG));
    if (!ready) throw new Error('app server not ready');

    const a1 = keygen('A');
    check('生成 A 半规则根与 B 半见证根（独立生成）', !!a1.pk && !!a1.sk && !!b1.pk && !a1.pk.includes(b1.pk));

    // ---------- 浏览器 ----------
    browser = await chromium.launch({ headless: true });
    const ctx = await browser.newContext({ acceptDownloads: true });
    const page = await ctx.newPage();
    const pageErrors = [];
    page.on('pageerror', e => { pageErrors.push(String(e.message || e)); console.log('[pageerror] ' + String(e.message || e)); });
    page.on('console', msg => { if (msg.type() === 'error') console.log('[console.error] ' + msg.text()); });
    page.on('requestfailed', req => console.log('[requestfailed] ' + req.method() + ' ' + req.url() + ' :: ' + (req.failure() ? req.failure().errorText : '')));

    const login = await page.request.post(BASE + '/calllog.php', {
      form: { token: API_TOKEN, account2: 'archivist', password2: 'demo-only' },
      maxRedirects: 0
    });
    check('控制台登录成功', /登录成功/.test(await login.text()), (await login.text()).slice(0, 120));

    await page.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const row = page.locator('.file-item').filter({ hasText: FILE_NAME }).first();
    await row.waitFor({ timeout: 15000 });
    check('控制台文件清单含 E2E 目标文件', await row.count() === 1);

    // 打开文件设置弹窗，检查「接入策略」区块与隐私声明
    await row.locator('#edit_ico_one_file').click();
    await page.waitForSelector('#pop1_updatename_file', { state: 'visible' });
    check('文件设置弹窗含接入策略区块', await page.locator('#mk-save-btn').isVisible() && await page.locator('#mk-pk-a').isVisible());
    const modalText = await page.locator('#pop1_updatename_file').textContent();
    check('UI 明示 sk_A/sk_B/sk_c 归属与本站只存两公钥',
      modalText.includes('本站只存两个公钥') && modalText.includes('sk_A 由开发者保管') && modalText.includes('sk_B 由独立见证服务保管'));

    // 配置 pk_A / pk_B
    await page.fill('#mk-pk-a', a1.pk);
    await page.fill('#mk-pk-b', b1.pk);
    const [saveResp] = await Promise.all([
      page.waitForResponse(r => r.url().includes('/console/multikey/config.php'), { timeout: 10000 }),
      page.click('#mk-save-btn')
    ]);
    const saveJson = await saveResp.json();
    check('控制台保存双公钥策略成功', saveResp.status() === 200 && saveJson.success === true, JSON.stringify(saveJson));
    const statusText = await page.locator('#mk-policy-status').textContent();
    check('接入策略状态显示 file_id/kid_a/kid_b/family',
      statusText.includes('启用中') && statusText.includes('file_id=' + FILE_ID)
      && statusText.includes('kid_a=' + a1.kid) && statusText.includes('kid_b=' + b1.kid) && statusText.includes('family='),
      statusText);

    // 刷新后持久化
    await page.reload({ waitUntil: 'domcontentloaded' });
    const row2 = page.locator('.file-item').filter({ hasText: FILE_NAME }).first();
    await row2.waitFor({ timeout: 10000 });
    await row2.locator('#edit_ico_one_file').click();
    await page.waitForSelector('#pop1_updatename_file', { state: 'visible' });
    check('刷新后策略公钥回填持久化',
      (await page.inputValue('#mk-pk-a')) === a1.pk && (await page.inputValue('#mk-pk-b')) === b1.pk
      && (await page.locator('#mk-policy-status').textContent()).includes('kid_a=' + a1.kid));

    // ---------- 双渠道认证 + 下载 ----------
    const c1 = channelKey();
    const c2 = channelKey();
    const cert1 = issueCert(a1, c1, 'mk-e2e-ch1', FILE_ID);
    const cert2 = issueCert(a1, c2, 'mk-e2e-ch2', FILE_ID);
    const authOpts = (channel, ch, cert) => ({ f: encId, ch: ch, cert: cert, sk_c: channel.sk_c });

    const challengeRaw = await page.evaluate(async (args) => {
      const resp = await fetch('/files/mk-challenge.php?f=' + encodeURIComponent(args.f)
        + '&ch=' + encodeURIComponent(args.ch) + '&pk_c=' + encodeURIComponent(args.pk_c), { credentials: 'same-origin' });
      return { status: resp.status, json: await resp.json() };
    }, { f: encId, ch: 'mk-e2e-ch1', pk_c: c1.pk_c });
    check('challenge 响应下发公开 pk_a 与 server_time 供 SDK 独立完成现场合成',
      challengeRaw.status === 200 && challengeRaw.json.success === true
      && challengeRaw.json.pk_a === a1.pk
      && typeof challengeRaw.json.server_time === 'number' && challengeRaw.json.server_time > 0
      && !('sk_a' in challengeRaw.json) && !('sk_b' in challengeRaw.json) && !('sk_c' in challengeRaw.json),
      JSON.stringify(challengeRaw).slice(0, 400));

    const aOther = keygen('A');
    const mismatchTry = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status, retryable: e.retryable }; }
    }, Object.assign(authOpts(c1, 'mk-e2e-ch1', cert1), { pk_a: aOther.pk }));
    check('SDK 对显式传入的不一致 pk_a 返回受控配置错误',
      !mismatchTry.ok && mismatchTry.code === 'pk_mismatch' && mismatchTry.error === '接入配置与文件策略不一致，请刷新接入配置后重试。',
      JSON.stringify(mismatchTry));

    const lease1 = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
    }, authOpts(c1, 'mk-e2e-ch1', cert1));
    check('渠道 1 一次认证成功并返回租约首包（无需手填 pk_a）',
      lease1.ok && lease1.data.success === true && lease1.data.mode === 'range-lease' && Array.isArray(lease1.data.leases) && lease1.data.leases.length >= 1,
      JSON.stringify(lease1).slice(0, 300));

    if (lease1.ok && lease1.data.leases && lease1.data.leases[0]) {
      const first = lease1.data.leases[0];
      const partResp = await fetch(first.url, { headers: { Range: first.range } });
      const buf = Buffer.from(await partResp.arrayBuffer());
      check('按租约 Range 直连对象存储取得分片字节', (partResp.status === 206 || partResp.status === 200) && buf.length === first.bytes && buf.equals(content.subarray(first.offset, first.end + 1)),
        'status=' + partResp.status + ' len=' + buf.length + ' bytes=' + first.bytes);
    } else {
      check('按租约 Range 直连对象存储取得分片字节', false, 'no lease');
    }

    const lease2 = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
    }, authOpts(c2, 'mk-e2e-ch2', cert2));
    check('渠道 2 一次认证成功（同一 pk_A 多把渠道钥匙）', lease2.ok && lease2.data.success === true && lease2.data.mode === 'range-lease', JSON.stringify(lease2).slice(0, 300));

    // 客户端系统时钟偏移 ±15 分钟仍应成功（proof.ts 以服务端 server_time 为基准）
    const skewed = await page.evaluate(async (opts) => {
      const origNow = Date.now;
      Date.now = () => origNow() + 15 * 60 * 1000;
      try {
        const data = await MultiKey.authenticate(opts);
        return { ok: true, data };
      } catch (e) {
        return { ok: false, error: String(e.message || e), code: e.code, status: e.status };
      } finally {
        Date.now = origNow;
      }
    }, authOpts(c2, 'mk-e2e-ch2', cert2));
    check('客户端时钟偏移 15 分钟时 SDK 按服务端时间校准且认证成功',
      skewed.ok && skewed.data.success === true && skewed.data.mode === 'range-lease',
      JSON.stringify(skewed).slice(0, 300));

    // 409 过期/已核销：SDK 自动换新 challenge 重试（拦截首个 mk-auth 返回受控 409）
    let authHits = 0;
    const retryHandler = async (route) => {
      if (route.request().method() !== 'POST') return route.continue();
      authHits++;
      if (authHits === 1) {
        await route.fulfill({
          status: 409,
          contentType: 'application/json',
          body: JSON.stringify({ success: false, message: '接入验证已过期，请重试' })
        });
      } else {
        await route.continue();
      }
    };
    await page.route('**/files/mk-auth.php', retryHandler);
    let retryTry;
    try {
      retryTry = await page.evaluate(async (opts) => {
        try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
        catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
      }, authOpts(c1, 'mk-e2e-ch1', cert1));
    } finally {
      await page.unroute('**/files/mk-auth.php', retryHandler);
    }
    check('认证遇 409 时 SDK 自动重新获取 challenge 并在有限次数内重试成功',
      retryTry.ok && retryTry.data.success === true && retryTry.data.mode === 'range-lease' && authHits === 2,
      JSON.stringify(retryTry).slice(0, 300) + ' authHits=' + authHits);

    // MultiKey.download → 既有 CSDTransfer 链路完成下载并逐字节一致
    const downloadPromise = page.waitForEvent('download', { timeout: 20000 }).catch(() => null);
    const dlRes = await page.evaluate(async (opts) => {
      try { return { ok: true, result: await MultiKey.download(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
    }, Object.assign(authOpts(c2, 'mk-e2e-ch2', cert2), { name: FILE_NAME }));
    const download = await downloadPromise;
    let downloadedOk = false;
    if (download) {
      const p = await download.path();
      const bytes = fs.readFileSync(p);
      downloadedOk = bytes.length === SIZE && md5(bytes) === md5(content);
    }
    check('MultiKey.download 经既有租约下载链路完成下载且逐字节一致',
      dlRes.ok && dlRes.result && dlRes.result.bytes === SIZE && downloadedOk,
      JSON.stringify(dlRes).slice(0, 300) + ' downloadedOk=' + downloadedOk);

    // ---------- 轮换双根 ----------
    const a2 = keygen('A');
    const b2 = keygen('B');
    const keyFile2 = path.join(TMP_DIR, 'mk-e2e-sk-b2-' + STAMP + '.key');
    fs.writeFileSync(keyFile2, JSON.stringify({ sk_b: b2.sk }));
    keyFiles.push(keyFile2);
    await stopPhp(witness);
    witness = startWitness(keyFile2);
    check('独立见证服务切换为 B2 见证根', await waitHttp('http://127.0.0.1:' + WITNESS_PORT + '/health'));

    await page.reload({ waitUntil: 'domcontentloaded' });
    const row3 = page.locator('.file-item').filter({ hasText: FILE_NAME }).first();
    await row3.waitFor({ timeout: 10000 });
    await row3.locator('#edit_ico_one_file').click();
    await page.waitForSelector('#pop1_updatename_file', { state: 'visible' });
    await page.fill('#mk-pk-a', a2.pk);
    await page.fill('#mk-pk-b', b2.pk);
    const [rotateResp] = await Promise.all([
      page.waitForResponse(r => r.url().includes('/console/multikey/config.php'), { timeout: 10000 }),
      page.click('#mk-save-btn')
    ]);
    const rotateJson = await rotateResp.json();
    const rotateStatus = await page.locator('#mk-policy-status').textContent();
    check('轮换双根策略成功并刷新 kid/family',
      rotateResp.status() === 200 && rotateJson.success === true && rotateStatus.includes('kid_a=' + a2.kid) && rotateStatus.includes('kid_b=' + b2.kid),
      JSON.stringify(rotateJson) + ' status=' + rotateStatus);

    const oldTry = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
    }, authOpts(c1, 'mk-e2e-ch1', cert1));
    check('轮换后旧渠道凭证（旧 A 根证书）失败并返回结构化 401',
      !oldTry.ok && oldTry.error.includes('接入凭证未通过验证') && oldTry.status === 401 && oldTry.code === 'invalid',
      JSON.stringify(oldTry));

    const oldTry2 = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
    }, authOpts(c2, 'mk-e2e-ch2', cert2));
    check('轮换后旧 B 根下另一渠道同样失败', !oldTry2.ok && oldTry2.status === 401, JSON.stringify(oldTry2));

    const c3 = channelKey();
    const cert3 = issueCert(a2, c3, 'mk-e2e-ch3', FILE_ID);
    const newTry = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
    }, authOpts(c3, 'mk-e2e-ch3', cert3));
    check('轮换后新渠道（新 A2/B2 证书）认证成功',
      newTry.ok && newTry.data.success === true && newTry.data.mode === 'range-lease', JSON.stringify(newTry).slice(0, 300));

    // ---------- 撤销单渠道证书 ----------
    const c4 = channelKey();
    const cert4 = issueCert(a2, c4, 'mk-e2e-ch4', FILE_ID);
    const certId3 = certIdOf(cert3);
    await page.fill('#mk-revoke-cert', certId3);
    const [revokeResp] = await Promise.all([
      page.waitForResponse(r => r.url().includes('/console/multikey/revoke.php'), { timeout: 10000 }),
      page.click('#mk-revoke-btn')
    ]);
    const revokeJson = await revokeResp.json();
    check('控制台撤销单渠道证书成功', revokeResp.status() === 200 && revokeJson.success === true, JSON.stringify(revokeJson));

    const revokedTry = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status, retryable: e.retryable }; }
    }, authOpts(c3, 'mk-e2e-ch3', cert3));
    check('被撤销渠道认证失败并返回受控 403 文案与不可重试结构',
      !revokedTry.ok && revokedTry.error === '接入凭证已不可用' && revokedTry.status === 403
      && revokedTry.code === 'unavailable' && revokedTry.retryable === false,
      JSON.stringify(revokedTry));

    const otherTry = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status }; }
    }, authOpts(c4, 'mk-e2e-ch4', cert4));
    check('撤销单渠道不影响另一渠道仍成功',
      otherTry.ok && otherTry.data.success === true && otherTry.data.mode === 'range-lease', JSON.stringify(otherTry).slice(0, 300));

    // ---------- 见证服务停机：503 不降级 ----------
    await stopPhp(witness);
    witness = null;
    await sleep(400);
    const downTry = await page.evaluate(async (opts) => {
      try { return { ok: true, data: await MultiKey.authenticate(opts) }; }
      catch (e) { return { ok: false, error: String(e.message || e), code: e.code, status: e.status, retryable: e.retryable }; }
    }, authOpts(c4, 'mk-e2e-ch4', cert4));
    check('独立见证服务停机时返回受控 503 文案与可退避重试结构',
      !downTry.ok && downTry.error === '接入服务暂时不可用，请稍后再试'
      && downTry.status === 503 && downTry.code === 'service_unavailable' && downTry.retryable === true,
      JSON.stringify(downTry));
    const rawDown = await page.evaluate(async (args) => {
      const resp = await fetch('/files/mk-challenge.php?f=' + encodeURIComponent(args.f) + '&ch=mk-e2e-ch4&pk_c=' + encodeURIComponent(args.pk_c), { credentials: 'same-origin' });
      return { status: resp.status, json: await resp.json() };
    }, { f: encId, pk_c: c4.pk_c });
    check('见证服务停机时 challenge 直接 503 且不含 challenge/B_token/租约',
      rawDown.status === 503 && rawDown.json.success === false && !rawDown.json.challenge && !rawDown.json.B_token && !rawDown.json.leases,
      JSON.stringify(rawDown));

    check('全程浏览器无未捕获页面错误', pageErrors.length === 0, pageErrors.join(' | '));
  } catch (e) {
    fail++;
    console.log('FAIL uncaught :: ' + (e && e.stack ? e.stack : e));
    try {
      if (browser) {
        const pages = browser.contexts().flatMap(c => c.pages());
        if (pages[0]) {
          console.log('[dom] ' + JSON.stringify(await pages[0].evaluate(() => ({
            mk: typeof window.MultiKey,
            mkUi: typeof window.__MK_POLICIES__,
            status: (document.getElementById('mk-policy-status') || {}).textContent || '',
            saveDisabled: (document.getElementById('mk-save-btn') || {}).disabled,
            pka: (document.getElementById('mk-pk-a') || {}).value || '',
            uiState: window.__mkUiState ? window.__mkUiState() : null,
            toasts: Array.from(document.querySelectorAll('.ui-toast')).map(n => n.textContent)
          }))));
        }
      }
    } catch (e2) { console.log('[dom] failed ' + e2); }
    console.log('[app log tail] ' + tailLog(APP_LOG));
    console.log('[witness log tail] ' + tailLog(WITNESS_LOG));
  } finally {
    try { if (browser) await browser.close(); } catch (e) { /* ignore */ }
    await stopPhp(app);
    await stopPhp(mock);
    await stopPhp(witness);
    cleanup();
    check('清理测试数据与对象无残留',
      !!cleanupResult && cleanupResult.ok === true && cleanupResult.object_remaining !== true,
      JSON.stringify(cleanupResult));
  }
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})();
