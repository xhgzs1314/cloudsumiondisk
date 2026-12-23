/* 多匙 Python / Rust 示例跨语言验证（K-17）
 *
 * 独立起停 18130(应用) / 18131(Mock S3) / 18132(独立见证签名服务)：
 *  1) 使用 Python 示例生成渠道密钥并用 sk_A 签发 A_attest（验证 Python canonical/Ed25519/派生规则）；
 *  2) 使用 Rust 示例生成渠道密钥并签发 A_attest（验证 Rust canonical/Ed25519/派生规则）；
 *  3) 两个示例各自完成 challenge → 现场合成 proof → mk-auth 一次认证 → 按租约 Range 下载；
 *  4) 下载字节逐字节一致、负向错误返回结构化受控错误；
 *  5) 清理测试文件行、策略、撤销、临时密钥与对象。
 *
 * 运行：node tests/e2e/multikey-lang-examples.cjs
 * 可选环境变量：MK_PYTHON（默认 python）、MK_RUST_BIN（默认 examples/multikey/rust/target/release/multikey-example[.exe]）
 */
const fs = require('fs');
const path = require('path');
const http = require('http');
const crypto = require('crypto');
const { spawn, execFileSync } = require('child_process');

const ROOT = path.join(__dirname, '..', '..');
const APP_PORT = Number(process.env.MK_LANG_APP_PORT || 18130);
const S3_PORT = Number(process.env.MK_LANG_S3_PORT || 18131);
const WITNESS_PORT = Number(process.env.MK_LANG_WITNESS_PORT || 18132);
const BASE = 'http://127.0.0.1:' + APP_PORT;
const WITNESS_URL = 'http://127.0.0.1:' + WITNESS_PORT + '/sign';
const FILE_ID = 'MKV1LANG';
const FILE_NAME = 'multikey-lang.bin';
const SIZE = 98304;
const STAMP = Date.now().toString(36);
const TMP_DIR = path.join(ROOT, 'storage', 'test-tmp');
const APP_LOG = path.join(TMP_DIR, 'mk-lang-app.log');
const S3_LOG = path.join(TMP_DIR, 'mk-lang-s3.log');
const WITNESS_LOG = path.join(TMP_DIR, 'mk-lang-witness.log');
const OBJECT_KEY = 'mk-lang-object-' + STAMP;
const PY_SCRIPT = path.join(ROOT, 'examples', 'multikey', 'python', 'multikey_client.py');
const RUST_DIR = path.join(ROOT, 'examples', 'multikey', 'rust');
const RUST_BIN = process.env.MK_RUST_BIN || path.join(RUST_DIR, 'target', 'release',
  process.platform === 'win32' ? 'multikey-example.exe' : 'multikey-example');
const PY = process.env.MK_PYTHON || 'python';

let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}
function sleep(ms) { return new Promise(r => setTimeout(r, ms)); }
function md5(buf) { return crypto.createHash('md5').update(buf).digest('hex'); }
function phpJson(args, env) {
  const out = execFileSync('php', args, {
    cwd: ROOT, encoding: 'utf8', timeout: 60000,
    env: env ? Object.assign({}, process.env, env) : process.env
  });
  return JSON.parse(out.trim());
}
function runCmd(cmd, args, options) {
  const res = { status: 0, stdout: '', stderr: '' };
  try {
    res.stdout = execFileSync(cmd, args, Object.assign({ cwd: ROOT, encoding: 'utf8', timeout: 120000 }, options || {}));
  } catch (e) {
    res.status = typeof e.status === 'number' ? e.status : 1;
    res.stdout = e.stdout ? String(e.stdout) : '';
    res.stderr = e.stderr ? String(e.stderr) : String(e.message || e);
  }
  return res;
}
function parseJsonLine(text) {
  const lines = String(text || '').trim().split(/\r?\n/).filter(Boolean);
  for (let i = lines.length - 1; i >= 0; i--) {
    try { return JSON.parse(lines[i]); } catch (e) { /* next */ }
  }
  return null;
}
function makeContent(size, tag) {
  const unit = Buffer.from('CSD-MK-LANG-' + tag + '-' + md5(Buffer.from(tag + ':unit')) + '|', 'utf8');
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

(async () => {
  fs.mkdirSync(TMP_DIR, { recursive: true });
  let app = null, mock = null, witness = null;
  let cleanupDone = false;
  const content = makeContent(SIZE, STAMP);
  const env = Object.assign({}, process.env, {
    CSD_S3_ENDPOINT: 'http://127.0.0.1:' + S3_PORT,
    CSD_S3_BUCKET: 'csdtest',
    CSD_S3_ACCESS_KEY: 'test-key',
    CSD_S3_SECRET_KEY: 'test-secret',
    CSD_S3_REGION: 'rainyun',
    CSD_S3_FORCE: '1',
    CSD_ENV: 'testing',
    CSD_MK_WITNESS_URL: WITNESS_URL
  });
  const objectPath = path.join(ROOT, 'storage', 'test-mock-s3', 'objects',
    crypto.createHash('sha256').update('csdtest\0' + OBJECT_KEY, 'utf8').digest('hex'));
  const tempFiles = [];
  const cleanup = () => {
    if (cleanupDone) return;
    cleanupDone = true;
    try {
      const res = execFileSync('php', ['tests/tools/mk-e2e-prep.php', '--cleanup', '--file=' + FILE_ID, '--key=' + OBJECT_KEY], {
        cwd: ROOT, env, encoding: 'utf8', timeout: 60000
      });
      console.log('[cleanup] ' + res.trim());
    } catch (e) {
      console.log('[cleanup] failed: ' + (e.message || e));
    }
    for (const f of tempFiles) {
      try { fs.unlinkSync(f); } catch (e) { /* ignore */ }
    }
  };

  try {
    // ---------- Rust 示例构建 ----------
    if (!fs.existsSync(RUST_BIN)) {
      console.log('[build] cargo build --release --manifest-path examples/multikey/rust/Cargo.toml');
      const build = runCmd('cargo', ['build', '--release', '--manifest-path', path.join(RUST_DIR, 'Cargo.toml')], { timeout: 300000 });
      if (build.status !== 0) {
        console.log(build.stdout);
        console.log(build.stderr);
      }
    }
    check('Rust 示例可执行文件就绪', fs.existsSync(RUST_BIN), RUST_BIN);

    // ---------- 基础服务 ----------
    fs.mkdirSync(path.dirname(objectPath), { recursive: true });
    fs.writeFileSync(objectPath, content);
    mock = startPhp(['-S', '127.0.0.1:' + S3_PORT, 'tests/tools/mock-s3.php'], process.env, S3_LOG);
    check('Mock S3 服务启动', await waitHttp('http://127.0.0.1:' + S3_PORT + '/csdtest/__ping'));

    const b = phpJson(['bin/mk-keygen.php', 'keygen', '--role=B']);
    const keyFile = path.join(TMP_DIR, 'mk-lang-sk-b-' + STAMP + '.key');
    fs.writeFileSync(keyFile, JSON.stringify({ sk_b: b.sk_b }));
    tempFiles.push(keyFile);
    const witnessEnv = Object.assign({}, process.env, { CSD_MK_WITNESS_SK_FILE: keyFile });
    delete witnessEnv.CSD_MK_WITNESS_SK_B;
    delete witnessEnv.CSD_MK_WITNESS_TOKEN;
    witness = startPhp(['-S', '127.0.0.1:' + WITNESS_PORT, 'bin/mk-witnessd.php'], witnessEnv, WITNESS_LOG);
    check('独立见证签名服务启动', await waitHttp('http://127.0.0.1:' + WITNESS_PORT + '/health'));

    const a = phpJson(['bin/mk-keygen.php', 'keygen', '--role=A']);
    const prep = phpJson(['tests/tools/mk-e2e-prep.php', '--prepare', '--file=' + FILE_ID, '--key=' + OBJECT_KEY, '--size=' + SIZE], env);
    const encId = prep.enc_id;
    check('E2E 测试文件记录准备完成', !!prep.ok && !!encId);

    const policy = phpJson([
      'tests/tools/mk-e2e-prep.php', '--set-policy', '--file=' + FILE_ID,
      '--pk-a=' + a.pk_a, '--pk-b=' + b.pk_b
    ], env);
    check('测试策略配置成功（pk_A/pk_B）', policy.ok === true, JSON.stringify(policy).slice(0, 200));

    app = startPhp([
      '-d', 'max_execution_time=0', '-d', 'memory_limit=256M',
      '-S', '127.0.0.1:' + APP_PORT, '-t', path.join(ROOT, 'public'), path.join(ROOT, 'tests', 'e2e', 'router.php')
    ], env, APP_LOG);
    const ready = await waitHttp(BASE + '/api-docs.php');
    check('多匙跨语言验证应用服务启动', ready, ready ? '' : tailLog(APP_LOG));
    if (!ready) throw new Error('app server not ready');

    // ---------- Python：生成渠道密钥与证书 → 认证下载 ----------
    const pyKeyRes = runCmd(PY, [PY_SCRIPT, 'channel']);
    const pyKey = parseJsonLine(pyKeyRes.stdout);
    check('Python 示例生成渠道密钥对', pyKeyRes.status === 0 && pyKey && !!pyKey.pk_c && !!pyKey.sk_c, pyKeyRes.stderr || pyKeyRes.stdout);

    const pyCertPath = path.join(TMP_DIR, 'mk-lang-py-cert-' + STAMP + '.json');
    tempFiles.push(pyCertPath);
    const pyCertRes = runCmd(PY, [
      PY_SCRIPT, 'cert',
      '--sk-a=' + a.sk_a, '--pk-a=' + a.pk_a, '--pk-c=' + pyKey.pk_c,
      '--channel=py-lang-ch', '--file=' + FILE_ID, '--days=1', '--out=' + pyCertPath
    ]);
    const pyCert = parseJsonLine(pyCertRes.stdout);
    check('Python 示例签发 A_attest 并写入文件',
      pyCertRes.status === 0 && pyCert && pyCert.pol_a === a.kid_a && pyCert.sig_a && fs.existsSync(pyCertPath),
      pyCertRes.stderr || pyCertRes.stdout);

    const pyOutPath = path.join(TMP_DIR, 'mk-lang-py-out-' + STAMP + '.bin');
    tempFiles.push(pyOutPath);
    const pyAuthRes = runCmd(PY, [
      PY_SCRIPT, 'auth', '--base=' + BASE, '--f=' + encId, '--channel=py-lang-ch',
      '--cert=' + pyCertPath, '--sk-c=' + pyKey.sk_c, '--out=' + pyOutPath
    ]);
    const pySummary = parseJsonLine(pyAuthRes.stdout);
    const pyBytes = fs.existsSync(pyOutPath) ? fs.readFileSync(pyOutPath) : Buffer.alloc(0);
    check('Python 示例认证并下载成功且逐字节一致',
      pyAuthRes.status === 0 && pySummary && pySummary.success === true && pySummary.downloaded === SIZE
      && pyBytes.length === SIZE && md5(pyBytes) === md5(content),
      (pyAuthRes.stderr || pyAuthRes.stdout || '').slice(0, 400) + ' len=' + pyBytes.length);

    const pyWrongKey = parseJsonLine(runCmd(PY, [PY_SCRIPT, 'channel']).stdout);
    const pyBadRes = runCmd(PY, [
      PY_SCRIPT, 'auth', '--base=' + BASE, '--f=' + encId, '--channel=py-lang-ch',
      '--cert=' + pyCertPath, '--sk-c=' + pyWrongKey.sk_c
    ]);
    const pyBad = parseJsonLine(pyBadRes.stdout);
    check('Python 示例错误渠道密钥返回结构化受控错误',
      pyBadRes.status !== 0 && pyBad && pyBad.success === false && pyBad.message === '接入凭证未通过验证'
      && pyBad.code === 'invalid' && pyBad.status === 401,
      (pyBadRes.stdout || pyBadRes.stderr || '').slice(0, 300));

    // ---------- Rust：生成渠道密钥与证书 → 认证下载 ----------
    const rsKeyRes = runCmd(RUST_BIN, ['channel']);
    const rsKey = parseJsonLine(rsKeyRes.stdout);
    check('Rust 示例生成渠道密钥对', rsKeyRes.status === 0 && rsKey && !!rsKey.pk_c && !!rsKey.sk_c, rsKeyRes.stderr || rsKeyRes.stdout);

    const rsCertPath = path.join(TMP_DIR, 'mk-lang-rs-cert-' + STAMP + '.json');
    tempFiles.push(rsCertPath);
    const rsCertRes = runCmd(RUST_BIN, [
      'cert',
      '--sk-a=' + a.sk_a, '--pk-a=' + a.pk_a, '--pk-c=' + rsKey.pk_c,
      '--channel=rs-lang-ch', '--file=' + FILE_ID, '--days=1', '--out=' + rsCertPath
    ]);
    const rsCert = parseJsonLine(rsCertRes.stdout);
    check('Rust 示例签发 A_attest 并写入文件',
      rsCertRes.status === 0 && rsCert && rsCert.pol_a === a.kid_a && rsCert.sig_a && fs.existsSync(rsCertPath),
      rsCertRes.stderr || rsCertRes.stdout);

    const rsOutPath = path.join(TMP_DIR, 'mk-lang-rs-out-' + STAMP + '.bin');
    tempFiles.push(rsOutPath);
    const rsAuthRes = runCmd(RUST_BIN, [
      'auth', '--base=' + BASE, '--f=' + encId, '--channel=rs-lang-ch',
      '--cert=' + rsCertPath, '--sk-c=' + rsKey.sk_c, '--out=' + rsOutPath
    ]);
    const rsSummary = parseJsonLine(rsAuthRes.stdout);
    const rsBytes = fs.existsSync(rsOutPath) ? fs.readFileSync(rsOutPath) : Buffer.alloc(0);
    check('Rust 示例认证并下载成功且逐字节一致',
      rsAuthRes.status === 0 && rsSummary && rsSummary.success === true && rsSummary.downloaded === SIZE
      && rsBytes.length === SIZE && md5(rsBytes) === md5(content),
      (rsAuthRes.stderr || rsAuthRes.stdout || '').slice(0, 400) + ' len=' + rsBytes.length);

    const rsWrongKey = parseJsonLine(runCmd(RUST_BIN, ['channel']).stdout);
    const rsBadRes = runCmd(RUST_BIN, [
      'auth', '--base=' + BASE, '--f=' + encId, '--channel=rs-lang-ch',
      '--cert=' + rsCertPath, '--sk-c=' + rsWrongKey.sk_c
    ]);
    const rsBad = parseJsonLine(rsBadRes.stdout);
    check('Rust 示例错误渠道密钥返回结构化受控错误',
      rsBadRes.status !== 0 && rsBad && rsBad.success === false && rsBad.message === '接入凭证未通过验证'
      && rsBad.code === 'invalid' && rsBad.status === 401,
      (rsBadRes.stdout || rsBadRes.stderr || '').slice(0, 300));
  } catch (e) {
    fail++;
    console.log('FAIL uncaught :: ' + (e && e.stack ? e.stack : e));
    console.log('[app log tail] ' + tailLog(APP_LOG));
    console.log('[witness log tail] ' + tailLog(WITNESS_LOG));
  } finally {
    await stopPhp(app);
    await stopPhp(mock);
    await stopPhp(witness);
    cleanup();
  }
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})();
