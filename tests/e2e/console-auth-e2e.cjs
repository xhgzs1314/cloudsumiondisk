/* 无头浏览器完整链路：未登录直连 console 页必须 302 登录页；登录后正常且无 Warning。 */
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const BASE = 'http://127.0.0.1:8123';
const CONSOLE_PAGES = ['pannel.php', 'upload.php', 'shares.php', 'vips.php', 'trafficandmore.php', 'datechar.php'];
const LOGIN_PATH = '/console/login.php';

let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}

(async () => {
  const browser = await chromium.launch();

  // ---------- A. 未登录直连：必须服务端 302 到登录页，且不泄露页面内容、无 Warning ----------
  for (const p of CONSOLE_PAGES) {
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    const warnings = [];
    page.on('console', m => { if (/warning|undefined variable|fatal error/i.test(m.text())) warnings.push(m.text()); });
    const resp = await page.goto(BASE + '/console/' + p, { waitUntil: 'domcontentloaded' });
    const finalUrl = new URL(page.url()).pathname;
    const body = await page.content();
    check('未登录直连 ' + p + ' 最终跳登录页', finalUrl === LOGIN_PATH, 'finalUrl=' + finalUrl + ' status=' + (resp && resp.status()));
    check('未登录直连 ' + p + ' 不泄露控制台内容', !/ui-workspace|WORKBENCH|卷宗清单|离馆/.test(body));
    check('未登录直连 ' + p + ' 无 PHP Warning', !/Undefined variable|Warning:/i.test(body), (body.match(/Warning:[^<]{0,80}/i) || [''])[0]);
    await ctx.close();
  }

  // ---------- B. 真实登录 → 访问 console 页：200 且内容正常、无 Warning ----------
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  const warnings = [];
  page.on('console', m => { if (/warning|undefined variable|fatal error/i.test(m.text())) warnings.push(m.text()); });

  // 通过真实登录接口（calllog.php）拿会话 cookie
  const loginResp = await page.request.post(BASE + '/calllog.php', {
    form: {
      token: 'yhalpomxhys0183',
      account2: 'archivist',
      password2: 'demo-only'
    },
    maxRedirects: 0
  });
  check('登录接口返回成功提示', /登录成功/.test(await loginResp.text()), 'status=' + loginResp.status());

  for (const p of CONSOLE_PAGES) {
    const resp = await page.goto(BASE + '/console/' + p, { waitUntil: 'domcontentloaded' });
    const finalUrl = new URL(page.url()).pathname;
    const body = await page.content();
    check('登录后 ' + p + ' 保持在控制台', finalUrl.indexOf('/console/' + p) === 0, 'finalUrl=' + finalUrl + ' status=' + (resp && resp.status()));
    check('登录后 ' + p + ' 页面渲染正常', body.length > 500 && !/登录成功|入馆凭证/.test(body));
    check('登录后 ' + p + ' 无 Undefined variable', !/Undefined variable/i.test(body), (body.match(/Undefined variable[^<]{0,80}/i) || [''])[0]);
  }

  // 登录后通过 pannel.php 的 redirect POST 切换子页面（核心导航路径）
  const navResp = await page.request.post(BASE + '/console/pannel.php', {
    form: { redirect: 'upload.php' },
    maxRedirects: 0
  });
  const navBody = await navResp.text();
  check('redirect 切换子页面成功', /卷宗清单|文件管理/.test(navBody) && !/invalid redirect/.test(navBody), 'status=' + navResp.status());
  const badNav = await page.request.post(BASE + '/console/pannel.php', {
    form: { redirect: '../../config.php' }, maxRedirects: 0
  });
  check('redirect 非法路径被拒', badNav.status() === 400);

  const realWarnings = warnings.filter(w => /undefined variable|warning:/i.test(w));
  check('浏览器 console 无 PHP Warning', realWarnings.length === 0, realWarnings.join(' | '));
  await ctx.close();

  // ---------- C. 会话过期：expires_at 已过 -> 302 登录页 ----------
  const expCtx = await browser.newContext();
  await expCtx.addCookies([{ name: 'PHPSESSID', value: 'expired-session-test', url: BASE }]);
  const expPage = await expCtx.newPage();
  const expResp = await expPage.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
  check('会话过期跳登录页', new URL(expPage.url()).pathname === LOGIN_PATH);

  await browser.close();
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
