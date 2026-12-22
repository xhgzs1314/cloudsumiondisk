/* 定向验证：上传任务浮层 / 暂停取消 / Toast 关闭按钮 / 下载悬浮提示 */
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const BASE = 'http://127.0.0.1:8123';
let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ acceptDownloads: true });
  const page = await ctx.newPage();
  const login = await page.request.post(BASE + '/calllog.php', {
    form: { token: 'yhalpomxhys0183', account2: 'archivist', password2: 'demo-only' },
    maxRedirects: 0
  });
  check('登录成功', /登录成功/.test(await login.text()));

  await page.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
  await page.click('#uploadButtons');
  check('上传任务浮层可打开', await page.locator('#upload-float').isVisible());
  check('公告空间开关默认关闭', !(await page.locator('#upload-hide-in-space').isChecked()));

  await page.setInputFiles('#fileInputElement', {
    name: 'ux-upload.txt', mimeType: 'text/plain', buffer: Buffer.from('hello ux')
  });
  await page.waitForSelector('#upload-float .upload-task[data-state="done"]', { timeout: 60000 });
  check('选择文件后自动上传完成', await page.locator('#upload-float .upload-task[data-state="done"]').count() === 1);
  check('任务不在文件列表底部追加', await page.locator('.file-list [axsi-notupload]').count() === 0);
  check('任务行有暂停与取消按钮',
    await page.locator('#upload-float .upload-task button').count() >= 2);

  await page.route('**/upload/init', async route => {
    await new Promise(resolve => setTimeout(resolve, 1500));
    await route.continue();
  });
  await page.setInputFiles('#fileInputElement', {
    name: 'ux-cancel.txt', mimeType: 'text/plain', buffer: Buffer.from('cancel me')
  });
  await page.waitForSelector('#upload-float .upload-task[data-state="uploading"]', { timeout: 15000 });
  await page.locator('#upload-float .upload-task[data-state="uploading"] button').nth(1).click();
  check('取消后任务行被移除', await page.locator('#upload-float .upload-task[data-state="cancelled"]').count() === 0
    && !(await page.locator('#upload-float').textContent()).includes('ux-cancel.txt'));
  await page.unroute('**/upload/init');

  const toastCursor = await page.evaluate(() => {
    UI.toast('样式检查');
    return getComputedStyle(document.querySelector('.ui-toast__close')).cursor;
  });
  check('Toast 关闭按钮已挂 CSS', toastCursor === 'pointer', 'cursor=' + toastCursor);

  const notice = await page.evaluate(() => {
    const h = UI.downloadNotice({ name: '示例文件' });
    const el = h.element;
    return { text: el.textContent, role: el.getAttribute('role') };
  });
  check('下载悬浮层提示后台已开始下载', notice.text.includes('浏览器后台已开始下载'));
  check('下载悬浮层含未开始时的处置指引', notice.text.includes('下载被拦截') && notice.text.includes('重新下载'));

  await browser.close();
  console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
