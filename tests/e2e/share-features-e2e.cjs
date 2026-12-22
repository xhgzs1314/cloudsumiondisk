/* 本轮功能定向 E2E：分享空间个性化、批量多对象分享链接与设置弹窗、文件备注/星标、后台存储优先、跨标签页举报 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const BASE = 'http://127.0.0.1:8123';
const API_TOKEN = 'yhalpomxhys0183';
const SPACE_TOKEN = '73tdI4MTBO7eBHuiHP0';
const ROOT = path.join(__dirname, '..', '..');
let pass = 0, fail = 0;
function check(name, cond, detail) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name + (detail ? ' :: ' + detail : '')); }
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext();
  try {
    const login = await ctx.request.post(BASE + '/calllog.php', {
      form: { token: API_TOKEN, account2: 'archivist', password2: 'demo-only' },
      maxRedirects: 0
    });
    check('测试用户登录成功', /登录成功/.test(await login.text()));

    // ---------- 1. 跨标签页登录后分享空间举报 ----------
    const sharePage = await ctx.newPage();
    await sharePage.goto(BASE + '/share/' + SPACE_TOKEN, { waitUntil: 'domcontentloaded' });
    const hasTabUser = await sharePage.evaluate(() => {
      try { return sessionStorage.getItem('user'); } catch (e) { return 'err'; }
    });
    check('新标签页无 sessionStorage 用户标识', !hasTabUser, String(hasTabUser));
    const reportRow = sharePage.locator('.file-item').filter({ hasText: '云端归档规范.md' }).first();
    await reportRow.locator('#report_ico_one_file').click();
    await sharePage.waitForSelector('.ui-modal-overlay .ui-modal:visible', { timeout: 5000 });
    await sharePage.locator('.ui-modal-overlay .ui-modal:visible input.ui-field__control').fill('资料内容与归档说明不一致，请核查处理');
    await sharePage.locator('.ui-modal-overlay .ui-modal:visible .ui-modal__actions button.ui-btn:not(.ui-btn--ghost)').click();
    await sharePage.waitForSelector('.ui-toast--success', { timeout: 5000 });
    const reportToast = await sharePage.locator('.ui-toast--success').first().textContent();
    check('登录态跨标签页举报提交成功', /举报已提交/.test(reportToast || ''), reportToast || '');

    // ---------- 2. 分享空间个性化设置 ----------
    const shareMgr = await ctx.newPage();
    const mgrErrors = [];
    shareMgr.on('pageerror', e => mgrErrors.push(e.message));
    shareMgr.on('console', msg => { if (msg.type() === 'error') mgrErrors.push(msg.text()); });
    await shareMgr.goto(BASE + '/console/shares.php', { waitUntil: 'domcontentloaded' });
    await shareMgr.fill('#input-space1', '交付处·测试');
    await shareMgr.fill('#input-space2', '专题卷宗');
    await shareMgr.fill('#input-space3', '');
    await shareMgr.fill('#input-space-hint', '输入凭证后取阅');
    await shareMgr.fill('#input-space-tagline', '本周可领取的卷宗');
    await shareMgr.fill('#input-space-footer', '资料室 · 内部交付');
    await shareMgr.selectOption('#input-space-accent', 'jade');
    await shareMgr.selectOption('#input-space-layout', 'card');
    await shareMgr.selectOption('#input-space-sort', 'name');
    await shareMgr.locator('#input-space-show-meta').uncheck();
    await shareMgr.locator('#input-space-show-notice').uncheck();
    await shareMgr.locator('#input-space-allow-preview').check();
    await shareMgr.locator('[data-space-save]').click();
    await shareMgr.waitForFunction(() => {
      const el = document.querySelector('[data-space-save-status]');
      return el && el.textContent.includes('已保存');
    }, null, { timeout: 5000 });
    const spaceHtml = await (await ctx.request.get(BASE + '/share/' + SPACE_TOKEN)).text();
    check('分享空间个性化生效（主题/布局/卷首语/页脚）',
      spaceHtml.includes('data-accent="jade"') && spaceHtml.includes('data-layout="card"')
      && spaceHtml.includes('本周可领取的卷宗') && spaceHtml.includes('资料室 · 内部交付'));
    check('分享空间展示开关生效（关闭元信息与公告）',
      !spaceHtml.includes('档案主人留言') && !spaceHtml.includes('file-date'));
    check('分享空间配置不再写旧文件', !fs.existsSync(path.join(ROOT, 'storage', 'uploads', 'AC2026', 'drivenormalpz.afikconfig'))
      || fs.readFileSync(path.join(ROOT, 'storage', 'uploads', 'AC2026', 'drivenormalpz.afikconfig'), 'utf8').indexOf('交付处·测试') === -1);

    // ---------- 3. 批量多对象分享链接 + 设置弹窗 ----------
    await shareMgr.goto(BASE + '/console/shares.php', { waitUntil: 'domcontentloaded' });
    await shareMgr.fill('#share-object-filter', '年度');
    const visibleAfterFilter = await shareMgr.locator('.p3-pick-item:visible').count();
    check('分享对象可按名称筛选', visibleAfterFilter === 1, 'visible=' + visibleAfterFilter);
    await shareMgr.locator('[data-share-pick-all]').click();
    await shareMgr.fill('#share-object-filter', '');
    await shareMgr.locator('.p3-pick-item').filter({ hasText: '云端归档规范.md' }).locator('.p3-share-pick').check();
    const pickCount = await shareMgr.locator('[data-share-pick-count]').textContent();
    check('多选文件与卷宗计数正确', (pickCount || '').includes('已选 2 项'), pickCount || '');
    await shareMgr.selectOption('#link-audience', 'public');
    await shareMgr.selectOption('#link-expires', '7');
    await shareMgr.selectOption('#link-permission', 'download');
    await shareMgr.fill('#link-password', '');
    const createRespPromise = shareMgr.waitForResponse(r => new URL(r.url()).pathname === '/console/sharelinks.php', { timeout: 10000 });
    const reloadAfterCreate = shareMgr.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 10000 });
    await shareMgr.locator('#share-link-form button[type="submit"]').click();
    const createResp = await createRespPromise;
    const createJson = await createResp.json().catch(() => ({}));
    const createdToken = String(createJson && createJson.data && createJson.data.token || '');
    const createdId = Number(createJson && createJson.data && createJson.data.id || 0);
    check('批量创建多对象分享链接成功',
      createJson.success === true && createJson.data.items_count === 2 && createdToken.length >= 16 && createdId > 0,
      JSON.stringify(createJson));
    await reloadAfterCreate;

    const anon = await browser.newContext();
    const landingAnon = await anon.request.get(BASE + '/shared/' + createdToken);
    const landingAnonHtml = await landingAnon.text();
    check('多对象分享链接落地页展示全部对象',
      landingAnon.status() === 200 && landingAnonHtml.includes('年度') && landingAnonHtml.includes('云端归档规范.md'));

    const linkRow = shareMgr.locator('tr[data-link-row="' + createdId + '"]');
    check('分享链接清单展示对象数量', (await linkRow.count()) === 1 && ((await linkRow.textContent()) || '').includes('共 2 项'));
    await linkRow.locator('[data-edit-link]').click();
    await shareMgr.waitForSelector('#pop1_edit_link', { state: 'visible', timeout: 5000 });
    await shareMgr.selectOption('#edit-link-audience', 'login');
    await shareMgr.selectOption('#edit-link-permission', 'view');
    await shareMgr.selectOption('#edit-link-expires', '1');
    await shareMgr.fill('#edit-link-password', 'editpass');
    const updateRespPromise = shareMgr.waitForResponse(r => new URL(r.url()).pathname === '/console/sharelink/update.php', { timeout: 10000 });
    const reloadAfterUpdate = shareMgr.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 10000 });
    await shareMgr.locator('#edit-link-save').click();
    const updateResp = await updateRespPromise;
    const updateJson = await updateResp.json().catch(() => ({}));
    check('分享链接设置更新成功（开放对象/权限/有效期/密码）', updateJson.success === true, JSON.stringify(updateJson));
    await reloadAfterUpdate;

    const anonAfter = await anon.request.get(BASE + '/shared/' + createdToken);
    const anonAfterHtml = await anonAfter.text();
    check('仅登录开放链接匿名访问展示需登录状态页', anonAfter.status() === 200 && anonAfterHtml.includes('仅向已登录用户开放'));
    const anonLease = await anon.request.get(BASE + '/files/lease.php?share=' + createdToken + '&offset=0');
    check('仅登录开放链接匿名租约下载被 403 拒绝', anonLease.status() === 403, 'status=' + anonLease.status());
    const logged = await ctx.request.get(BASE + '/shared/' + createdToken);
    const loggedHtml = await logged.text();
    check('已登录访问仅登录链接进入密码门', logged.status() === 200 && loggedHtml.includes('查验访问密码'));

    // ---------- 4. 文件备注与星标 ----------
    await shareMgr.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const fileRow = shareMgr.locator('.file-item').filter({ hasText: '云端归档规范.md' }).first();
    await fileRow.locator('#edit_ico_one_file').click();
    await shareMgr.waitForSelector('#pop1_updatename_file', { state: 'visible', timeout: 5000 });
    const pwdPrefill = await shareMgr.locator('#filepwdnew').inputValue();
    check('文件设置弹窗回填已有提取码', pwdPrefill === '6P1K9W', pwdPrefill);
    await shareMgr.fill('#fileremarknew', '优先归档');
    await shareMgr.locator('#filestarnednew').check();
    const updateFilePromise = shareMgr.waitForResponse(r => new URL(r.url()).pathname === '/apicommand/update/', { timeout: 10000 });
    await shareMgr.locator('#newfilenamesubmit').click();
    const updateFileJson = await (await updateFilePromise).json().catch(() => ({}));
    check('文件备注与星标保存成功', updateFileJson.success === true, JSON.stringify(updateFileJson));
    await shareMgr.waitForTimeout(1100);
    await shareMgr.goto(BASE + '/console/upload.php', { waitUntil: 'domcontentloaded' });
    const fileRowAfter = shareMgr.locator('.file-item').filter({ hasText: '云端归档规范.md' }).first();
    const rowTextAfter = await fileRowAfter.textContent();
    check('文件清单展示备注与星标', (rowTextAfter || '').includes('备注：优先归档') && (rowTextAfter || '').includes('★'));
    const starRespPromise = shareMgr.waitForResponse(r => new URL(r.url()).pathname === '/apicommand/starfile/', { timeout: 10000 });
    await fileRowAfter.locator('[data-star-toggle]').click();
    const starJson = await (await starRespPromise).json().catch(() => ({}));
    check('星标快捷切换成功', starJson.success === true && (await fileRowAfter.locator('[data-star-toggle]').getAttribute('data-starred')) === '0', JSON.stringify(starJson));
    check('控制台交互无脚本错误', mgrErrors.length === 0, mgrErrors.join(' | '));

    // ---------- 5. 后台优先存储位置 ----------
    const adminCtx = await browser.newContext();
    const adminLogin = await adminCtx.request.post(BASE + '/admin/login.php', {
      form: { type: 'pass', username: 'admin', password: 'demo-admin' },
      maxRedirects: 0
    });
    check('馆长登录成功', adminLogin.status() === 302);
    const adminPage = await adminCtx.newPage();
    await adminPage.goto(BASE + '/admin/pzsetting.php?s=storage', { waitUntil: 'domcontentloaded' });
    const originalPriority = await adminPage.locator('#storage_priority').inputValue();
    const priorityOptions = await adminPage.locator('#storage_priority option').evaluateAll(els => els.map(e => e.value));
    check('后台存储优先配置页提供 OSS/本地选项', priorityOptions.includes('oss') && priorityOptions.includes('local')
      && ['oss', 'local'].includes(originalPriority), priorityOptions.join(','));
    await adminPage.selectOption('#storage_priority', 'local');
    await adminPage.locator('form[action="plugin/call/storage.php"] button[type="submit"]').click();
    await adminPage.waitForURL(/pzsetting\.php\?s=storage/, { timeout: 8000 });
    await adminPage.waitForSelector('#storage_priority', { timeout: 5000 });
    check('后台切换本地优先保存成功', (await adminPage.locator('#storage_priority').inputValue()) === 'local');
    await adminPage.selectOption('#storage_priority', 'oss');
    await adminPage.locator('form[action="plugin/call/storage.php"] button[type="submit"]').click();
    await adminPage.waitForURL(/pzsetting\.php\?s=storage/, { timeout: 8000 });
    await adminPage.waitForSelector('#storage_priority', { timeout: 5000 });
    check('后台切换 OSS 优先保存成功', (await adminPage.locator('#storage_priority').inputValue()) === 'oss');
    if (originalPriority !== 'oss') {
      await adminPage.selectOption('#storage_priority', originalPriority);
      await adminPage.locator('form[action="plugin/call/storage.php"] button[type="submit"]').click();
      await adminPage.waitForURL(/pzsetting\.php\?s=storage/, { timeout: 8000 });
    }

    await anon.close();
    await browser.close();
    console.log('\nTOTAL=' + (pass + fail) + ' PASS=' + pass + ' FAIL=' + fail);
    process.exit(fail === 0 ? 0 : 1);
  } catch (err) {
    console.error('E2E fatal:', err && err.stack ? err.stack : err);
    await browser.close().catch(() => {});
    process.exit(1);
  }
})();
