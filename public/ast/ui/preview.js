/* 在线预览抽屉（P3 F-06）：图片 / 文本 / 视频，复用 .ui-drawer 组件。
   用法：按钮上设置 data-preview-file、data-preview-url、data-ext、data-name。 */
(function () {
  'use strict';

  var IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
  var VIDEO = ['mp4', 'mov', 'webm', 'm4v', 'ogg'];
  var TEXT = ['txt', 'md', 'markdown', 'log', 'json', 'csv', 'xml', 'yml', 'yaml', 'ini', 'conf', 'cfg',
    'js', 'mjs', 'cjs', 'ts', 'css', 'scss', 'html', 'htm', 'php', 'py', 'rb', 'java', 'go', 'c', 'h', 'cpp', 'sql', 'sh'];

  var active = null;

  function closeDrawer() {
    if (!active) return;
    var trigger = active.trigger;
    active.overlay.remove();
    active.drawer.remove();
    active = null;
    if (trigger && typeof trigger.focus === 'function') trigger.focus();
  }

  function buildDrawer(title) {
    closeDrawer();
    var overlay = document.createElement('div');
    overlay.className = 'ui-drawer-overlay';
    overlay.setAttribute('data-preview-close', '1');
    var drawer = document.createElement('aside');
    drawer.className = 'ui-drawer p3-preview-drawer';
    drawer.setAttribute('role', 'dialog');
    drawer.setAttribute('aria-modal', 'true');
    drawer.setAttribute('aria-label', '文件预览：' + title);
    var head = document.createElement('div');
    head.className = 'p3-preview-head';
    var heading = document.createElement('h2');
    heading.textContent = title;
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'ui-icon-btn';
    close.setAttribute('aria-label', '关闭预览');
    close.textContent = '×';
    close.addEventListener('click', closeDrawer);
    var meta = document.createElement('div');
    meta.className = 'ui-muted ui-text-xs p3-preview-meta';
    meta.textContent = '在线预览 · 按 Esc 或点击遮罩关闭';
    head.appendChild(heading);
    head.appendChild(close);
    var body = document.createElement('div');
    body.className = 'p3-preview-body';
    var state = document.createElement('div');
    state.className = 'ui-state';
    state.innerHTML = '';
    var stateTitle = document.createElement('div');
    stateTitle.className = 'ui-state__title';
    stateTitle.textContent = '正在加载预览…';
    state.appendChild(stateTitle);
    body.appendChild(state);
    drawer.appendChild(head);
    drawer.appendChild(meta);
    drawer.appendChild(body);
    document.body.appendChild(overlay);
    document.body.appendChild(drawer);
    overlay.addEventListener('click', closeDrawer);
    close.focus();
    active = { overlay: overlay, drawer: drawer, body: body, close: close };
    return active;
  }

  function showError(ctx, message) {
    if (!active) return;
    ctx.body.innerHTML = '';
    var state = document.createElement('div');
    state.className = 'ui-state';
    var title = document.createElement('div');
    title.className = 'ui-state__title';
    title.textContent = '无法预览该文件';
    var desc = document.createElement('div');
    desc.className = 'ui-state__desc';
    desc.textContent = message || '请下载后查看。';
    state.appendChild(title);
    state.appendChild(desc);
    ctx.body.appendChild(state);
  }

  function openPreview(trigger) {
    var url = trigger.getAttribute('data-preview-url') || '';
    var name = trigger.getAttribute('data-name') || '文件预览';
    var ext = (trigger.getAttribute('data-ext') || '').toLowerCase();
    if (!url) return;
    var ctx = buildDrawer(name);
    active.trigger = trigger;
    if (IMAGE.indexOf(ext) >= 0) {
      var img = document.createElement('img');
      img.className = 'p3-preview-media';
      img.alt = name;
      img.src = url;
      img.addEventListener('error', function () { showError(ctx, '图片无法加载，可能文件已删除、无权限或超过 20 MB 预览上限。'); });
      ctx.body.innerHTML = '';
      ctx.body.appendChild(img);
      return;
    }
    if (VIDEO.indexOf(ext) >= 0) {
      var video = document.createElement('video');
      video.className = 'p3-preview-video';
      video.controls = true;
      video.preload = 'metadata';
      video.src = url;
      video.addEventListener('error', function () { showError(ctx, '视频无法播放，可能格式不支持、无权限或超过预览上限。'); });
      ctx.body.innerHTML = '';
      ctx.body.appendChild(video);
      return;
    }
    fetch(url, { credentials: 'same-origin' })
      .then(function (response) {
        if (!response.ok) {
          return response.text().then(function (text) { throw new Error(text || ('HTTP ' + response.status)); });
        }
        return response.text();
      })
      .then(function (text) {
        if (!active || active !== ctx) return;
        var pre = document.createElement('pre');
        pre.className = 'p3-preview-text';
        pre.textContent = text;
        ctx.body.innerHTML = '';
        ctx.body.appendChild(pre);
      })
      .catch(function (error) {
        if (active === ctx) showError(ctx, error.message || '文本加载失败');
      });
  }

  function init() {
    document.addEventListener('click', function (event) {
      var trigger = event.target.closest('[data-preview-file]');
      if (trigger) {
        event.preventDefault();
        openPreview(trigger);
      }
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  window.PreviewUI = { close: closeDrawer };
})();
