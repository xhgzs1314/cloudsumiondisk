/* Headless UI/UX audit: screenshots at 1440/768/375 in light/dark + computed CSS layout assertions. */
const fs = require('fs');
const path = require('path');
const { chromium } = require('C:/Users/Administrator/node_modules/playwright');

const BASE = 'http://127.0.0.1:8123';
const OUT = path.join(__dirname, '..', '..', 'docs', 'qa', 'screenshots');
const REPORT = path.join(__dirname, '..', '..', 'docs', 'qa', 'ui-audit.json');
fs.mkdirSync(OUT, { recursive: true });
for (const old of fs.readdirSync(OUT)) if (old.endsWith('.png')) fs.unlinkSync(path.join(OUT, old));

const VIEWPORTS = [
  { name: '1440', width: 1440, height: 900 },
  { name: '768', width: 768, height: 1024 },
  { name: '375', width: 375, height: 812 }
];

const PAGES = [
  { name: 'landing', path: '/index.php', gateCookie: false },
  { name: 'home', path: '/main/index.php', gateCookie: true },
  { name: 'login', path: '/console/login.php', gateCookie: false },
  { name: 'notfound', path: '/404.php', gateCookie: false },
  { name: 'share-gate', path: '/share/73tdI4MTBO7eBHuiHP0', gateCookie: false, expect: '卷宗内容' },
  { name: 'install', path: '/install/index.php', gateCookie: false },
  { name: 'install-form', path: '/install/install.php', gateCookie: false },
  { name: 'admin-login', path: '/admin/login.php', gateCookie: false },
  { name: 'console-overview', path: '/tests/e2e/console-preview.php?page=pannel', gateCookie: false },
  { name: 'console-files', path: '/tests/e2e/console-preview.php?page=upload', gateCookie: false },
  { name: 'console-shares', path: '/tests/e2e/console-preview.php?page=shares', gateCookie: false },
  { name: 'console-vips', path: '/tests/e2e/console-preview.php?page=vips', gateCookie: false },
  { name: 'console-traffic', path: '/tests/e2e/console-preview.php?page=trafficandmore', gateCookie: false },
  { name: 'console-checkin', path: '/tests/e2e/console-preview.php?page=datechar', gateCookie: false },
  { name: 'console-search', path: '/tests/e2e/console-preview.php?page=search', gateCookie: false, expect: '全文检索' },
  { name: 'console-trash', path: '/tests/e2e/console-preview.php?page=trash', gateCookie: false, expect: '回收站' },
  { name: 'console-orders', path: '/tests/e2e/console-preview.php?page=orders', gateCookie: false, expect: '订单记录' },
  { name: 'console-set', path: '/tests/e2e/console-preview.php?page=set', gateCookie: false, expect: '修改登录密码' },
  { name: 'share-link', path: '/shared/aabbccdd11223344aabbccdd11223344', gateCookie: false, expect: '云端归档规范.md' },
  { name: 'share-link-expired', path: '/shared/ffeeddcc55667788ffeeddcc55667788', gateCookie: false, expect: '已过期' },
  { name: 'api-docs', path: '/api-docs.php', gateCookie: false, expect: 'API 文档' },
  { name: 'multikey-docs', path: '/multikey-docs.php', gateCookie: false, expect: '多匙（MultiKey V1）开发者接入指南' },
  { name: 'admin-home', path: '/tests/e2e/admin-preview.php?page=index', gateCookie: false },
  { name: 'admin-settings', path: '/tests/e2e/admin-preview.php?page=pzsetting&s=mail', gateCookie: false },
  { name: 'admin-files', path: '/tests/e2e/admin-preview.php?page=file&s=allfiles', gateCookie: false },
  { name: 'admin-users', path: '/tests/e2e/admin-preview.php?page=alluser&s=allusers', gateCookie: false },
  { name: 'admin-cdk', path: '/tests/e2e/admin-preview.php?page=cdk&s=allcdk', gateCookie: false },
  { name: 'admin-pay', path: '/tests/e2e/admin-preview.php?page=pay&s=order', gateCookie: false },
  { name: 'admin-password', path: '/tests/e2e/admin-preview.php?page=gapwp', gateCookie: false },
  { name: 'admin-profile', path: '/tests/e2e/admin-preview.php?page=cdxl', gateCookie: false },
  { name: 'admin-monitor', path: '/tests/e2e/admin-preview.php?page=monitor', gateCookie: false }
];

const AUDIT = () => {
  const vw = window.innerWidth;
  const de = document.documentElement;
  const body = document.body;
  const bs = getComputedStyle(body);
  const overflow = de.scrollWidth - vw;

  const controls = [...document.querySelectorAll('input:not([type=hidden]), select, textarea')]
    .filter(el => el.offsetParent !== null || el.getClientRects().length > 0);
  const unnamed = controls.filter(el => {
    const labelled = el.labels && el.labels.length > 0;
    return !labelled && !el.getAttribute('aria-label') && !el.getAttribute('aria-labelledby');
  }).map(el => el.id || el.name || el.outerHTML.slice(0, 80));

  const iconButtons = [...document.querySelectorAll('button')].filter(b => {
    const text = (b.textContent || '').trim();
    const hasIcon = b.querySelector('i, svg, [aria-hidden]');
    return !text && !b.getAttribute('aria-label') && !b.getAttribute('title') && !hasIcon;
  }).length;

  const focusable = document.querySelector('input:not([type=hidden]), button, a');
  let focusOutline = null;
  if (focusable) {
    focusable.focus();
    focusOutline = getComputedStyle(focusable).outlineWidth;
  }

  const headings = [...document.querySelectorAll('h1, h2, h3')].map(h => h.textContent.trim()).filter(Boolean);
  const themeAttr = de.getAttribute('data-theme');
  const header = document.querySelector('.ui-header');
  const headerRect = header ? header.getBoundingClientRect() : null;
  const main = document.querySelector('.ui-main');
  const mainTop = main ? Math.round(main.getBoundingClientRect().top) : null;
  const headerOverlap = !!(headerRect && mainTop !== null && mainTop < headerRect.bottom - 1);
  const content = document.querySelector('.ui-workspace__body, .lyear-layout-content');
  const contentRect = content ? content.getBoundingClientRect() : null;
  const contentWidth = contentRect ? Math.round(contentRect.width) : null;
  const contentColumnOk = contentWidth === null || contentWidth > vw * 0.5;

  return {
    contentWidth,
    contentColumnOk,
    headerHeight: headerRect ? Math.round(headerRect.height) : null,
    headerOverlap,
    mainTop,
    viewportWidth: vw,
    scrollWidth: de.scrollWidth,
    overflowPx: overflow,
    bodyBackground: bs.backgroundColor,
    bodyColor: bs.color,
    fontFamily: bs.fontFamily,
    headings,
    controls: controls.length,
    unnamedControls: unnamed,
    iconButtonsWithoutName: iconButtons,
    focusOutline,
    themeAttr,
    hasDesignTokens: getComputedStyle(de).getPropertyValue('--brand-500').trim().length > 0,
    visibleTextLength: (body.innerText || '').trim().length,
    bodyText: (body.innerText || '').trim().slice(0, 4000),
    inlineStyleTags: document.querySelectorAll('style').length,
    alertCalls: 0
  };
};

(async () => {
  const browser = await chromium.launch({ headless: true });
  const results = [];

  for (const pageCfg of PAGES) {
    for (const vp of VIEWPORTS) {
      for (const theme of ['light', 'dark']) {
        const context = await browser.newContext({
          viewport: { width: vp.width, height: vp.height },
          deviceScaleFactor: 1
        });
        await context.addCookies([
          { name: 'ui-theme', value: theme, url: BASE },
          ...(pageCfg.gateCookie ? [{ name: 'auth_robot_index_x', value: '1', url: BASE }] : [])
        ]);
        await context.addInitScript(t => {
          try { localStorage.setItem('ui-theme', t); } catch (e) { /* ignore */ }
        }, theme);
        const page = await context.newPage();
        const errors = [];
        page.on('console', msg => { if (msg.type() === 'error') errors.push('console: ' + msg.text()); });
        page.on('pageerror', err => errors.push('pageerror: ' + err.message));

        let audit = null;
        let status = 'ok';
        try {
          const resp = await page.goto(BASE + pageCfg.path, { waitUntil: 'domcontentloaded', timeout: 20000 });
          await page.waitForTimeout(350);
          audit = await page.evaluate(AUDIT);
          await page.evaluate(() => { if (document.activeElement && document.activeElement.blur) document.activeElement.blur(); });
          audit.httpStatus = resp ? resp.status() : null;
          const file = path.join(OUT, `${pageCfg.name}-${vp.name}-${theme}.png`);
          await page.screenshot({ path: file, fullPage: true });
          audit.screenshot = path.relative(path.join(__dirname, '..', '..'), file).replace(/\\/g, '/');
        } catch (e) {
          status = 'error';
          audit = { error: String(e), httpStatus: null };
        }

        const failures = [];
        if (audit.httpStatus && audit.httpStatus >= 400) failures.push('HTTP ' + audit.httpStatus);
        if (typeof audit.overflowPx === 'number' && audit.overflowPx > 1) failures.push('横向溢出 ' + audit.overflowPx + 'px');
        if (audit.unnamedControls && audit.unnamedControls.length) failures.push('无名称表单控件: ' + audit.unnamedControls.join(', '));
        if (audit.iconButtonsWithoutName) failures.push('无名称图标按钮: ' + audit.iconButtonsWithoutName);
        if (audit.focusOutline && parseFloat(audit.focusOutline) < 2) failures.push('焦点环过细: ' + audit.focusOutline);
        if (audit.headerHeight !== null && audit.headerHeight > 80) failures.push('头部高度异常: ' + audit.headerHeight);
        if (audit.headerOverlap) failures.push('头部与主体内容重叠');
        if (audit.contentColumnOk === false) failures.push('主内容列过窄: ' + audit.contentWidth);
        if (audit.hasDesignTokens === false) failures.push('未加载设计 token');
        if (audit.visibleTextLength !== undefined && audit.visibleTextLength < 20) failures.push('页面内容过少');
        if (pageCfg.expect && audit.bodyText && !audit.bodyText.includes(pageCfg.expect)) failures.push('页面内容不符，期望包含: ' + pageCfg.expect);
        if (errors.length) failures.push(...errors.slice(0, 5));

        results.push({
          page: pageCfg.name,
          viewport: vp.name,
          theme,
          status: failures.length ? 'fail' : status,
          failures,
          audit,
          errors
        });
        await context.close();
      }
    }
  }

  const interactions = [
    { name: 'theme-toggle', path: '/index.php', run: async page => {
      const before = await page.evaluate(() => document.documentElement.getAttribute('data-theme'));
      await page.click('[data-ui-theme-toggle]');
      const after = await page.evaluate(() => document.documentElement.getAttribute('data-theme'));
      return { before, after, pass: before !== after };
    } },
    { name: 'language-switch', path: '/main/index.php', run: async page => {
      const before = await page.evaluate(() => document.documentElement.getAttribute('lang'));
      await page.click('#switch_language_choose_ili8_id');
      await page.waitForTimeout(200);
      const after = await page.evaluate(() => document.documentElement.getAttribute('lang'));
      return { before, after, pass: before !== after };
    } },
    { name: 'tab-switch', path: '/main/index.php', run: async page => {
      await page.click('.ui-tab[data-target="document"]');
      const visible = await page.evaluate(() => {
        const panel = document.getElementById('document');
        return panel && !panel.hidden && getComputedStyle(panel).display !== 'none';
      });
      return { visible, pass: !!visible };
    } },
    { name: 'modal-confirm', path: '/main/index.php', run: async page => {
      const opened = await page.evaluate(() => {
        window.__confirmResult = UI.confirm({ title: '测试', message: '布局断言' });
        return !!document.querySelector('.ui-modal-overlay');
      });
      await page.click('.ui-modal__actions .ui-btn:not(.ui-btn--ghost)');
      const resolved = await page.evaluate(() => window.__confirmResult);
      return { opened, resolved, pass: opened && resolved === true };
    } },
    { name: 'search-shortcut', path: '/main/index.php', run: async page => {
      await page.keyboard.press('/');
      const focused = await page.evaluate(() => document.activeElement && document.activeElement.id === 'inputs_pwdfile2');
      return { focused, pass: !!focused };
    } }
  ];

  for (const item of interactions) {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await context.addCookies([{ name: 'auth_robot_index_x', value: '1', url: BASE }]);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    let detail = { pass: false };
    try {
      const resp = await page.goto(BASE + item.path, { waitUntil: 'domcontentloaded' });
      if (resp && resp.status() < 400) detail = await item.run(page);
      if (errors.length) detail.pass = false;
    } catch (e) { detail = { pass: false, error: String(e) }; }
    results.push({
      page: 'interaction:' + item.name, viewport: '1440', theme: 'light',
      status: detail.pass ? 'ok' : 'fail', failures: detail.pass ? [] : [JSON.stringify(detail)],
      audit: detail, errors
    });
    await context.close();
  }

  fs.writeFileSync(REPORT, JSON.stringify(results, null, 2), 'utf8');
  const failed = results.filter(r => r.status !== 'ok');
  console.log(`TOTAL=${results.length} PASS=${results.length - failed.length} FAIL=${failed.length}`);
  failed.slice(0, 30).forEach(r => console.log(`FAIL ${r.page}/${r.viewport}/${r.theme}: ${r.failures.join(' | ')}`));
  await browser.close();
  if (failed.length) process.exitCode = 1;
})().catch(e => { console.error(e); process.exit(1); });
