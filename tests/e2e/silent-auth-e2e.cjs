/* 定向验证：静默人机验证替换 yhxplus 后的登录/注册/找回表单链路（不跑全量回归） */
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const BASE = 'http://127.0.0.1:8123';
let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  const legacy = [];
  page.on('request', r => { if (/yhxplus|phaser|auth1\.1/i.test(r.url())) legacy.push(r.url()); });

  await page.goto(BASE + '/console/login.php', { waitUntil: 'networkidle' });

  for (const form of ['login', 'register', 'reset']) {
    for (const field of ['sa_token', 'sa_hp', 'sa_dwell', 'sa_act']) {
      check(form + ' 表单包含 ' + field, await page.locator('#' + form + '-form input[name="' + field + '"]').count() === 1);
    }
  }
  const token = await page.inputValue('#login-form input[name="sa_token"]');
  check('静默票据已签发', token.length > 40, 'len=' + token.length);
  check('无 yhxplus/Phaser 资源请求', legacy.length === 0, legacy.join(','));

  let captured = '';
  await page.route('**/calllog.php', async route => {
    captured = route.request().postData() || '';
    await route.fulfill({ status: 200, contentType: 'text/html', body: '<html><body>intercepted</body></html>' });
  });
  await page.fill('#louser', 'archivist');
  await page.fill('#lopass', 'demo-only');
  await page.locator('#login-form button').click();
  await page.waitForFunction(() => document.body.textContent.includes('intercepted'));
  const data = new URLSearchParams(captured);
  check('登录提交携带静默票据', data.get('sa_token') === token);
  check('蜜罐字段为空', data.get('sa_hp') === '');
  check('停留时长已回填且达标', /^\d+$/.test(data.get('sa_dwell')) && Number(data.get('sa_dwell')) >= 500, 'dwell=' + data.get('sa_dwell'));
  check('交互信号已回填', data.get('sa_act') === '1');
  await page.unroute('**/calllog.php');

  const tampered = await page.request.post(BASE + '/calllog.php', {
    form: {
      token: 'yhalpomxhys0183', account2: 'archivist', password2: 'demo-only',
      sa_token: token + 'x', sa_hp: '', sa_dwell: '1000', sa_act: '1'
    },
    headers: { Origin: BASE },
    maxRedirects: 0
  });
  check('篡改票据被服务端拒绝', /人机验证未通过/.test(await tampered.text()), 'status=' + tampered.status());

  const noToken = await page.request.post(BASE + '/calllog.php', {
    form: { token: 'yhalpomxhys0183', account2: 'archivist', password2: 'demo-only' },
    headers: { Origin: BASE },
    maxRedirects: 0
  });
  check('浏览器提交缺票据被拒绝', /人机验证未通过/.test(await noToken.text()), 'status=' + noToken.status());

  const ua = await page.evaluate(() => navigator.userAgent);
  const valid = await page.request.post(BASE + '/calllog.php', {
    form: {
      token: 'yhalpomxhys0183', account2: 'archivist', password2: 'demo-only',
      sa_token: token, sa_hp: '', sa_dwell: '1000', sa_act: '1'
    },
    headers: { Origin: BASE, 'User-Agent': ua },
    maxRedirects: 0
  });
  const validBody = await valid.text();
  check('合法票据通过服务端校验', !/人机验证未通过/.test(validBody) && /登录成功/.test(validBody), 'status=' + valid.status());

  await browser.close();
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
