/* CloudSumionDisk UI behaviors: theme, toast, confirm, loading, i18n and a11y helpers. */
(function (global) {
  'use strict';

  var THEME_KEY = 'ui-theme';
  var LANG_KEY = 'selectedLang';

  function safeStorageGet(key) {
    try { return global.localStorage.getItem(key); } catch (e) { return null; }
  }
  function safeStorageSet(key, value) {
    try { global.localStorage.setItem(key, value); } catch (e) { /* storage unavailable */ }
  }

  function systemTheme() {
    try {
      return global.matchMedia && global.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    } catch (e) { return 'light'; }
  }

  function setTheme(theme, persist) {
    var next = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-theme', next);
    if (persist !== false) safeStorageSet(THEME_KEY, next);
    document.dispatchEvent(new CustomEvent('ui:themechange', { detail: { theme: next } }));
    return next;
  }

  function currentTheme() { return document.documentElement.getAttribute('data-theme') || 'light'; }

  function initTheme() {
    var saved = safeStorageGet(THEME_KEY);
    setTheme(saved || systemTheme(), false);
    document.addEventListener('click', function (e) {
      var trigger = e.target.closest('[data-ui-theme-toggle]');
      if (trigger) {
        e.preventDefault();
        setTheme(currentTheme() === 'dark' ? 'light' : 'dark');
      }
    });
    try {
      global.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function (e) {
        if (!safeStorageGet(THEME_KEY)) setTheme(e.matches ? 'dark' : 'light', false);
      });
    } catch (e) { /* older browsers */ }
  }

  function toastStack() {
    var stack = document.querySelector('.ui-toast-stack');
    if (!stack) {
      stack = document.createElement('div');
      stack.className = 'ui-toast-stack';
      stack.setAttribute('role', 'status');
      stack.setAttribute('aria-live', 'polite');
      document.body.appendChild(stack);
    }
    return stack;
  }

  function toast(message, type, duration) {
    var kind = ['success', 'error', 'warning', 'info'].indexOf(type) >= 0 ? type : 'info';
    var stack = toastStack();
    while (stack.children.length >= 4) stack.removeChild(stack.firstChild);
    var item = document.createElement('div');
    item.className = 'ui-toast ui-toast--' + kind;
    item.setAttribute('data-kind', kind);
    if (kind === 'error' || kind === 'warning') item.setAttribute('role', 'alert');
    var text = document.createElement('span');
    text.className = 'ui-toast__text';
    text.textContent = String(message == null ? '' : message);
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'ui-toast__close';
    close.setAttribute('aria-label', '关闭提示');
    close.textContent = '×';
    var total = Math.max(1200, Number(duration) || 3600);
    var timer = null;
    var remaining = total;
    var startedAt = Date.now();
    function dismiss() {
      if (item.classList.contains('ui-toast--leaving')) return;
      global.clearTimeout(timer);
      item.classList.add('ui-toast--leaving');
      global.setTimeout(function () { item.remove(); }, 190);
    }
    close.addEventListener('click', dismiss);
    item.appendChild(text);
    item.appendChild(close);
    stack.appendChild(item);
    timer = global.setTimeout(dismiss, remaining);
    item.addEventListener('mouseenter', function () {
      global.clearTimeout(timer);
      remaining = Math.max(500, remaining - (Date.now() - startedAt));
    });
    item.addEventListener('mouseleave', function () {
      startedAt = Date.now();
      timer = global.setTimeout(dismiss, remaining);
    });
    return item;
  }

  function confirm(options) {
    var opts = typeof options === 'string'
      ? { title: '请确认', message: options }
      : (options || {});
    return new Promise(function (resolve) {
      var overlay = document.createElement('div');
      overlay.className = 'ui-modal-overlay';
      var dialog = document.createElement('div');
      dialog.className = 'ui-modal';
      dialog.setAttribute('role', 'dialog');
      dialog.setAttribute('aria-modal', 'true');
      var title = document.createElement('div');
      title.className = 'ui-modal__title';
      title.textContent = opts.title || '请确认';
      var body = document.createElement('div');
      body.className = 'ui-modal__body';
      body.textContent = opts.message || '';
      var actions = document.createElement('div');
      actions.className = 'ui-modal__actions';
      var cancel = document.createElement('button');
      cancel.type = 'button';
      cancel.className = 'ui-btn ui-btn--ghost';
      cancel.textContent = opts.cancelText || '取消';
      var ok = document.createElement('button');
      ok.type = 'button';
      ok.className = 'ui-btn' + (opts.danger ? ' ui-btn--danger' : '');
      ok.textContent = opts.confirmText || '确定';
      actions.appendChild(cancel);
      actions.appendChild(ok);
      dialog.appendChild(title);
      dialog.appendChild(body);
      dialog.appendChild(actions);
      overlay.appendChild(dialog);
      document.body.appendChild(overlay);
      var done = function (value) { overlay.remove(); document.removeEventListener('keydown', onKey); resolve(value); };
      var onKey = function (e) { if (e.key === 'Escape') done(false); };
      cancel.addEventListener('click', function () { done(false); });
      ok.addEventListener('click', function () { done(true); });
      overlay.addEventListener('click', function (e) { if (e.target === overlay) done(false); });
      document.addEventListener('keydown', onKey);
      ok.focus();
    });
  }

  function prompt(options) {
    var opts = typeof options === 'string' ? { title: options } : (options || {});
    return new Promise(function (resolve) {
      var overlay = document.createElement('div');
      overlay.className = 'ui-modal-overlay';
      var dialog = document.createElement('div');
      dialog.className = 'ui-modal';
      dialog.setAttribute('role', 'dialog');
      dialog.setAttribute('aria-modal', 'true');
      var title = document.createElement('div');
      title.className = 'ui-modal__title';
      title.textContent = opts.title || '请输入';
      var body = document.createElement('div');
      body.className = 'ui-modal__body';
      body.textContent = opts.message || '';
      var input = document.createElement('input');
      input.type = opts.inputType || 'text';
      input.className = 'ui-field__control';
      input.placeholder = opts.placeholder || '';
      input.value = opts.value || '';
      input.setAttribute('aria-label', opts.title || '请输入');
      var actions = document.createElement('div');
      actions.className = 'ui-modal__actions';
      actions.style.marginTop = '16px';
      var cancel = document.createElement('button');
      cancel.type = 'button';
      cancel.className = 'ui-btn ui-btn--ghost';
      cancel.textContent = '取消';
      var ok = document.createElement('button');
      ok.type = 'button';
      ok.className = 'ui-btn';
      ok.textContent = '确定';
      actions.appendChild(cancel);
      actions.appendChild(ok);
      dialog.appendChild(title);
      dialog.appendChild(body);
      dialog.appendChild(input);
      dialog.appendChild(actions);
      overlay.appendChild(dialog);
      document.body.appendChild(overlay);
      var done = function (value) { overlay.remove(); document.removeEventListener('keydown', onKey); resolve(value); };
      var onKey = function (e) {
        if (e.key === 'Escape') done(null);
        if (e.key === 'Enter') done(input.value);
      };
      cancel.addEventListener('click', function () { done(null); });
      ok.addEventListener('click', function () { done(input.value); });
      overlay.addEventListener('click', function (e) { if (e.target === overlay) done(null); });
      document.addEventListener('keydown', onKey);
      input.focus();
      input.select();
    });
  }

  function loading(show, label) {
    var el = document.querySelector('[data-ui-loading]');
    if (!el) {
      el = document.createElement('div');
      el.setAttribute('data-ui-loading', '');
      el.setAttribute('role', 'status');
      el.style.cssText = 'position:fixed;inset:0;z-index:120;display:grid;place-items:center;background:rgba(16,20,28,.35);';
      var box = document.createElement('div');
      box.style.cssText = 'display:flex;align-items:center;gap:12px;padding:16px 22px;border-radius:10px;background:var(--surface-1);box-shadow:var(--shadow-2);color:var(--text-1);';
      var spin = document.createElement('span');
      spin.className = 'ui-spinner';
      var txt = document.createElement('span');
      txt.setAttribute('data-ui-loading-text', '');
      box.appendChild(spin);
      box.appendChild(txt);
      el.appendChild(box);
      document.body.appendChild(el);
    }
    el.querySelector('[data-ui-loading-text]').textContent = label || '处理中…';
    el.hidden = !show;
    return el;
  }

  /**
   * 下载悬浮提示：明确告知浏览器后台已开始下载，并给出未开始时的处置指引。
   * @param {{name?:string,onRetry?:Function}} options
   */
  function downloadNotice(options) {
    var opts = options || {};
    var el = document.createElement('section');
    el.className = 'ui-transient';
    el.setAttribute('role', 'status');
    el.setAttribute('aria-label', '下载任务提示');
    var head = document.createElement('div');
    head.className = 'ui-transient__head';
    var label = document.createElement('span');
    label.className = 'micro-label';
    label.textContent = 'DOWNLOAD / 取阅';
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'ui-icon-btn';
    close.setAttribute('aria-label', '关闭下载提示');
    close.textContent = '×';
    head.appendChild(label);
    head.appendChild(close);
    var title = document.createElement('div');
    title.className = 'ui-transient__title';
    title.textContent = '浏览器后台已开始下载';
    var body = document.createElement('div');
    body.className = 'ui-transient__body';
    body.textContent = '《' + (opts.name || '文件') + '》已交给浏览器处理，可在下载列表查看进度。';
    var hint = document.createElement('div');
    hint.className = 'ui-transient__hint';
    hint.textContent = '若未见下载，请检查浏览器的「下载被拦截」提示并允许本站下载；若允许了多文件下载仍无反应，可点击下方「重新下载」。';
    var actions = document.createElement('div');
    actions.className = 'ui-transient__actions';
    var retry = document.createElement('button');
    retry.type = 'button';
    retry.className = 'ui-btn ui-btn--soft ui-btn--sm';
    retry.textContent = '重新下载';
    var ok = document.createElement('button');
    ok.type = 'button';
    ok.className = 'ui-btn ui-btn--ghost ui-btn--sm';
    ok.textContent = '知道了';
    actions.appendChild(retry);
    actions.appendChild(ok);
    el.appendChild(head);
    el.appendChild(title);
    el.appendChild(body);
    el.appendChild(hint);
    el.appendChild(actions);
    var stack = document.querySelector('.ui-download-notice-stack');
    if (!stack) {
      stack = document.createElement('div');
      stack.className = 'ui-download-notice-stack';
      document.body.appendChild(stack);
    }
    stack.appendChild(el);
    function dismiss() { el.remove(); }
    close.addEventListener('click', dismiss);
    ok.addEventListener('click', dismiss);
    retry.addEventListener('click', function () {
      dismiss();
      if (typeof opts.onRetry === 'function') opts.onRetry();
    });
    return {
      element: el,
      close: dismiss,
      done: function () { title.textContent = '下载已完成'; body.textContent = '《' + (opts.name || '文件') + '》已保存，请在浏览器下载列表查看。'; },
      failed: function () { title.textContent = '下载未完成'; body.textContent = '《' + (opts.name || '文件') + '》未能完成，请重新下载。'; }
    };
  }

  function fieldError(input, message) {
    var field = input.closest('.ui-field');
    if (!field) { if (message) toast(message, 'error'); return; }
    var err = field.querySelector('.ui-field__error');
    if (!err) {
      err = document.createElement('div');
      err.className = 'ui-field__error';
      field.appendChild(err);
    }
    err.textContent = message || '';
    field.classList.toggle('has-error', !!message);
    if (message) input.setAttribute('aria-invalid', 'true');
    else input.removeAttribute('aria-invalid');
  }

  function clearErrors(form) {
    form.querySelectorAll('.ui-field.has-error').forEach(function (f) { f.classList.remove('has-error'); });
    form.querySelectorAll('.ui-field__error').forEach(function (e) { e.textContent = ''; });
    form.querySelectorAll('[aria-invalid]').forEach(function (e) { e.removeAttribute('aria-invalid'); });
  }

  function languageIsChinese() {
    var lang = safeStorageGet(LANG_KEY) || (global.navigator ? global.navigator.language : 'en') || 'en';
    return String(lang).toLowerCase().indexOf('zh') === 0;
  }

  function setLanguage(lang) {
    safeStorageSet(LANG_KEY, lang);
    document.documentElement.setAttribute('lang', lang);
    document.dispatchEvent(new CustomEvent('ui:languagechange', { detail: { language: lang } }));
  }

  function initA11y() {
    document.querySelectorAll('input:not([type="hidden"]), select, textarea').forEach(function (el) {
      var labelled = el.labels && el.labels.length;
      if (!labelled && !el.getAttribute('aria-label') && !el.getAttribute('aria-labelledby')) {
        if (el.placeholder) el.setAttribute('aria-label', el.placeholder);
        else if (el.id) {
          var label = document.createElement('label');
          label.className = 'sr-only';
          label.setAttribute('for', el.id);
          label.textContent = el.name || el.id;
          el.parentNode.insertBefore(label, el);
        }
      }
    });
  }

  function initKeyboard() {
    document.addEventListener('keydown', function (e) {
      if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) {
        var search = document.querySelector('[data-ui-search]');
        if (search) { e.preventDefault(); search.focus(); }
      }
      if (e.key === 'Escape') {
        document.querySelectorAll('.ui-drawer-overlay, .ui-drawer').forEach(function (el) { el.remove(); });
      }
    });
  }

  function initPostLinks() {
    document.querySelectorAll('[post-link]').forEach(function (link) {
      link.addEventListener('click', function (e) {
        e.preventDefault();
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = window.location.href;
        form.style.display = 'none';
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'redirect';
        input.value = link.getAttribute('post-link');
        form.appendChild(input);
        document.body.appendChild(form);
        form.submit();
      });
    });
  }

  function initSidebar() {
    var shell = document.querySelector('.ui-shell');
    if (!shell) return;
    var toggle = document.querySelector('[data-ui-sidebar-toggle]');
    if (toggle) toggle.addEventListener('click', function () {
      shell.setAttribute('data-sidebar-open', shell.getAttribute('data-sidebar-open') === 'true' ? 'false' : 'true');
    });
    var backdrop = document.querySelector('[data-ui-sidebar-backdrop]');
    if (backdrop) backdrop.addEventListener('click', function () { shell.setAttribute('data-sidebar-open', 'false'); });
  }

  function initSwalDefaults() {
    if (!global.Swal || typeof global.Swal.mixin !== 'function' || global.Swal.__cnDefaults) return;
    var localized = global.Swal.mixin({ confirmButtonText: '确定', cancelButtonText: '取消' });
    global.Swal.fire = localized.fire.bind(localized);
    global.Swal.__cnDefaults = true;
  }

  function init() {
    initTheme();
    initA11y();
    initKeyboard();
    initSidebar();
    initPostLinks();
    initSwalDefaults();
    var lang = safeStorageGet(LANG_KEY) || (global.navigator ? global.navigator.language.split('-')[0] : 'en') || 'en';
    document.documentElement.setAttribute('lang', lang);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  global.UI = {
    init: init,
    toast: toast,
    downloadNotice: downloadNotice,
    confirm: confirm,
    prompt: prompt,
    loading: loading,
    fieldError: fieldError,
    clearErrors: clearErrors,
    setTheme: setTheme,
    currentTheme: currentTheme,
    setLanguage: setLanguage,
    languageIsChinese: languageIsChinese
  };
  global.language_ischinese = languageIsChinese;
})(window);
