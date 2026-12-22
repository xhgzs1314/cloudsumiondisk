/* 上传任务浮层：选择文件即开始上传，实时进度 + 暂停/继续 + 取消（删除任务） */
(function (global) {
  'use strict';

  var MAX_ACTIVE = 3;
  var panel = null;
  var listEl = null;
  var countEl = null;
  var footerEl = null;
  var hideCheckbox = null;
  var tasks = [];
  var active = 0;
  var seq = 0;

  function formatSize(bytes) {
    var units = ['B', 'KB', 'MB', 'GB', 'TB'];
    var value = Number(bytes) || 0;
    var i = 0;
    while (value >= 1024 && i < units.length - 1) { value /= 1024; i++; }
    return value.toFixed(2) + ' ' + units[i];
  }

  function ensurePanel() {
    if (panel) return panel;
    panel = document.createElement('section');
    panel.className = 'ui-upload-float';
    panel.id = 'upload-float';
    panel.setAttribute('aria-label', '上传任务');
    panel.hidden = true;

    var bar = document.createElement('div');
    bar.className = 'ui-upload-float__bar';
    var info = document.createElement('div');
    var label = document.createElement('span');
    label.className = 'micro-label';
    label.textContent = 'UPLOAD / 上传任务';
    countEl = document.createElement('strong');
    countEl.textContent = '0 个任务';
    info.appendChild(label);
    info.appendChild(document.createElement('br'));
    info.appendChild(countEl);

    var actions = document.createElement('div');
    actions.className = 'ui-row';
    var hideLabel = document.createElement('label');
    hideLabel.className = 'ui-check';
    hideCheckbox = document.createElement('input');
    hideCheckbox.type = 'checkbox';
    hideCheckbox.id = 'upload-hide-in-space';
    var hideText = document.createElement('span');
    hideText.textContent = '取消在公告空间展示';
    hideLabel.appendChild(hideCheckbox);
    hideLabel.appendChild(hideText);

    var pauseAll = document.createElement('button');
    pauseAll.type = 'button';
    pauseAll.className = 'ui-btn ui-btn--soft ui-btn--sm';
    pauseAll.textContent = '全部暂停';
    pauseAll.addEventListener('click', function () {
      var anyActive = tasks.some(function (t) { return t.state === 'uploading'; });
      tasks.forEach(function (t) {
        if (t.state === 'uploading' || t.state === 'paused') toggleTask(t, anyActive);
      });
      pauseAll.textContent = anyActive ? '全部继续' : '全部暂停';
    });

    var clear = document.createElement('button');
    clear.type = 'button';
    clear.className = 'ui-btn ui-btn--ghost ui-btn--sm';
    clear.textContent = '清空已完成';
    clear.addEventListener('click', function () {
      tasks.filter(function (t) { return t.state === 'done' || t.state === 'failed' || t.state === 'cancelled'; })
        .forEach(function (t) { if (t.row) t.row.remove(); });
      tasks = tasks.filter(function (t) { return t.state === 'uploading' || t.state === 'queued' || t.state === 'paused'; });
      updateCount();
    });

    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'ui-icon-btn';
    close.setAttribute('aria-label', '关闭上传面板');
    close.textContent = '×';
    close.addEventListener('click', function () { panel.hidden = true; });

    actions.appendChild(hideLabel);
    actions.appendChild(pauseAll);
    actions.appendChild(clear);
    actions.appendChild(close);
    bar.appendChild(info);
    bar.appendChild(actions);

    listEl = document.createElement('div');
    listEl.className = 'ui-upload-float__list';
    footerEl = document.createElement('div');
    footerEl.className = 'ui-upload-float__bar';
    footerEl.hidden = true;

    panel.appendChild(bar);
    panel.appendChild(listEl);
    panel.appendChild(footerEl);
    document.body.appendChild(panel);
    return panel;
  }

  function updateCount() {
    if (!countEl) return;
    var done = tasks.filter(function (t) { return t.state === 'done'; }).length;
    countEl.textContent = tasks.length + ' 个任务 · 已完成 ' + done;
    var settled = tasks.length > 0 && tasks.every(function (t) {
      return t.state === 'done' || t.state === 'failed' || t.state === 'cancelled';
    });
    var failed = tasks.filter(function (t) { return t.state === 'failed'; }).length;
    if (settled && !global.__uploadSummaryShown) {
      global.__uploadSummaryShown = true;
      if (global.UI && global.UI.toast) {
        if (failed > 0) global.UI.toast('有 ' + failed + ' 个文件上传失败，请稍后重试。', 'error');
        else global.UI.toast('已完成 ' + done + ' 个文件上传。', 'success');
      }
    }
    if (settled && footerEl && footerEl.hidden) {
      footerEl.hidden = false;
      footerEl.textContent = '';
      var tip = document.createElement('span');
      tip.className = 'ui-muted ui-text-sm';
      tip.textContent = failed > 0 ? ('有 ' + failed + ' 个文件上传失败，可刷新清单查看已上传结果。') : '全部任务已结束，刷新清单查看归档结果。';
      var refresh = document.createElement('button');
      refresh.type = 'button';
      refresh.className = 'ui-btn ui-btn--sm';
      refresh.textContent = '刷新清单';
      refresh.addEventListener('click', function () { global.location.reload(); });
      footerEl.appendChild(tip);
      footerEl.appendChild(refresh);
    }
    if (!settled) global.__uploadSummaryShown = false;
  }

  function setState(task, state, label) {
    task.state = state;
    if (task.row) task.row.setAttribute('data-state', state);
    if (task.statusEl) task.statusEl.textContent = label || state;
    if (task.toggleEl) task.toggleEl.textContent = state === 'paused' ? '继续' : '暂停';
    if (task.toggleEl) task.toggleEl.setAttribute('aria-label', (state === 'paused' ? '继续上传 ' : '暂停上传 ') + task.file.name);
    if (task.cancelEl) task.cancelEl.setAttribute('aria-label', '取消上传 ' + task.file.name);
  }

  function renderTask(task) {
    var row = document.createElement('div');
    row.className = 'upload-task';
    row.setAttribute('data-state', task.state);
    row.setAttribute('data-task-id', task.id);
    var head = document.createElement('div');
    head.className = 'upload-task__head';
    var name = document.createElement('span');
    name.className = 'upload-task__name ui-truncate';
    name.textContent = task.file.name;
    var size = document.createElement('span');
    size.className = 'upload-task__size';
    size.textContent = formatSize(task.file.size);
    var toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'ui-btn ui-btn--ghost ui-btn--sm';
    toggle.textContent = '暂停';
    toggle.addEventListener('click', function () { toggleTask(task); });
    var cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'ui-btn ui-btn--ghost ui-btn--sm';
    cancel.textContent = '取消';
    cancel.addEventListener('click', function () { cancelTask(task); });
    head.appendChild(name);
    head.appendChild(size);
    head.appendChild(toggle);
    head.appendChild(cancel);

    var progressWrap = document.createElement('div');
    progressWrap.className = 'progress-container';
    var bar = document.createElement('div');
    bar.className = 'progress-bar';
    bar.style.width = '0%';
    progressWrap.appendChild(bar);

    var foot = document.createElement('div');
    foot.className = 'upload-task__foot';
    var status = document.createElement('span');
    status.textContent = '排队中';
    var percent = document.createElement('span');
    percent.textContent = '0%';
    foot.appendChild(status);
    foot.appendChild(percent);

    row.appendChild(head);
    row.appendChild(progressWrap);
    row.appendChild(foot);
    listEl.appendChild(row);
    task.row = row;
    task.bar = bar;
    task.statusEl = status;
    task.percentEl = percent;
    task.toggleEl = toggle;
    task.cancelEl = cancel;
    setState(task, 'queued', '排队中');
  }

  function toggleTask(task, forcePause) {
    if (task.state !== 'uploading' && task.state !== 'paused') return;
    var shouldPause = typeof forcePause === 'boolean' ? forcePause : task.state === 'uploading';
    if (shouldPause) {
      setState(task, 'paused', '已暂停');
    } else {
      setState(task, 'uploading', '上传中');
      var waiters = task.waiters.splice(0);
      waiters.forEach(function (resolve) { resolve(); });
    }
  }

  function cancelTask(task) {
    if (task.state === 'done' || task.state === 'cancelled') return;
    task.cancelled = true;
    if (task.controller) task.controller.abort();
    var waiters = task.waiters.splice(0);
    waiters.forEach(function (resolve) { resolve(); });
    setState(task, 'cancelled', '已取消');
    if (task.row) task.row.remove();
    updateCount();
    pump();
  }

  function pump() {
    while (active < MAX_ACTIVE) {
      var next = null;
      for (var i = 0; i < tasks.length; i++) {
        if (tasks[i].state === 'queued') { next = tasks[i]; break; }
      }
      if (!next) break;
      runTask(next);
    }
  }

  async function runTask(task) {
    active++;
    setState(task, 'uploading', '上传中');
    task.controller = new global.AbortController();
    task.waiters = [];
    try {
      var result = await global.CSDTransfer.upload(task.file, {
        dic: task.options.dic,
        pwd: 'null',
        hideInSpace: task.options.hideInSpace,
        signal: task.controller.signal,
        isPaused: function () { return task.state === 'paused'; },
        waitResume: function () {
          return new Promise(function (resolve) { task.waiters.push(resolve); });
        },
        onProgress: function (pct) {
          if (task.cancelled) return;
          var value = Math.max(0, Math.min(100, Number(pct) || 0));
          if (task.bar) task.bar.style.width = value.toFixed(2) + '%';
          if (task.percentEl) task.percentEl.textContent = value.toFixed(0) + '%';
        }
      });
      if (task.cancelled) return;
      if (result && result.success) {
        setState(task, 'done', '已完成');
        if (task.bar) task.bar.style.width = '100%';
        if (task.percentEl) task.percentEl.textContent = '100%';
      } else if (result && result.cancelled) {
        setState(task, 'cancelled', '已取消');
        if (task.row) task.row.remove();
      } else {
        setState(task, 'failed', '上传失败');
        if (task.statusEl) task.statusEl.textContent = '上传失败：' + ((result && result.message) || '请重试');
      }
    } catch (error) {
      if (!task.cancelled) setState(task, 'failed', '上传失败：' + ((error && error.message) || '请重试'));
    } finally {
      active--;
      updateCount();
      pump();
    }
  }

  function addFiles(files, options) {
    if (!files || !files.length) return;
    ensurePanel();
    panel.hidden = false;
    var opts = options || {};
    Array.prototype.forEach.call(files, function (file) {
      if (!file || !file.size) return;
      var task = {
        id: 'u' + (++seq) + '-' + Date.now(),
        file: file,
        options: { dic: opts.dic || '/', hideInSpace: !!opts.hideInSpace },
        state: 'queued',
        waiters: [],
        cancelled: false
      };
      tasks.push(task);
      renderTask(task);
    });
    updateCount();
    pump();
  }

  global.UploadQueue = {
    addFiles: addFiles,
    open: function () { ensurePanel().hidden = false; },
    close: function () { if (panel) panel.hidden = true; }
  };
})(window);
