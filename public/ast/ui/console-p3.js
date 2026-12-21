/* 控制台 P3 交互：批量操作、回收站确认、分享链接管理（P3 F-03/F-07/F-09） */
(function () {
  'use strict';

  function csrfToken() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  function postJson(url, payload) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken()
      },
      body: JSON.stringify(payload || {})
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok && data && data.success === undefined) {
          data.success = false;
          data.message = data.message || ('HTTP ' + response.status);
        }
        return data;
      });
    });
  }

  function toast(message, type) {
    if (window.UI && UI.toast) UI.toast(message, type || 'info');
  }

  // ---------- 批量选择与操作（上传页） ----------
  function initBatch() {
    var bar = document.querySelector('[data-batch-bar]');
    if (!bar) return;
    var countEl = bar.querySelector('[data-batch-count]');
    var clearBtn = bar.querySelector('[data-batch-clear]');
    var selects = document.querySelectorAll('.p3-select');

    function selected() {
      var files = [];
      var dirs = [];
      document.querySelectorAll('.p3-select:checked').forEach(function (box) {
        if (box.getAttribute('data-kind') === 'file') files.push(box.getAttribute('data-id'));
        else dirs.push(box.getAttribute('data-id'));
      });
      return { files: files, dirs: dirs };
    }

    function refresh() {
      var sel = selected();
      var total = sel.files.length + sel.dirs.length;
      bar.hidden = total === 0;
      if (countEl) countEl.textContent = '已选 ' + total + ' 项';
    }

    selects.forEach(function (box) {
      box.addEventListener('change', refresh);
    });
    if (clearBtn) clearBtn.addEventListener('click', function () {
      selects.forEach(function (box) { box.checked = false; });
      refresh();
    });
    refresh();

    bar.querySelectorAll('[data-batch-action]').forEach(function (button) {
      button.addEventListener('click', function () {
        var action = button.getAttribute('data-batch-action');
        var sel = selected();
        if (!sel.files.length && !sel.dirs.length) {
          toast('请先勾选要操作的条目', 'warning');
          return;
        }
        if (action === 'move') {
          var targetEl = document.getElementById('batch-move-target');
          var target = targetEl ? targetEl.value : '/';
          UI.confirm({
            title: '批量移动',
            message: '将选中的 ' + (sel.files.length + sel.dirs.length) + ' 项移动到所选卷宗？',
            confirmText: '确认移动'
          }).then(function (ok) {
            if (!ok) return;
            postJson('/console/batch.php', { action: 'move', file_ids: sel.files, dir_ids: sel.dirs, target: target })
              .then(function (data) {
                toast(data.message || (data.success ? '已移动' : '移动失败'), data.success ? 'success' : 'error');
                if (data.success) setTimeout(function () { window.location.reload(); }, 700);
              })
              .catch(function (err) { toast(err.message || '网络错误', 'error'); });
          });
          return;
        }
        if (action === 'delete') {
          UI.confirm({
            title: '移入回收站',
            message: '选中的 ' + (sel.files.length + sel.dirs.length) + ' 项将移入回收站，30 天内可恢复。',
            confirmText: '确认删除',
            danger: true
          }).then(function (ok) {
            if (!ok) return;
            postJson('/console/batch.php', { action: 'delete', file_ids: sel.files, dir_ids: sel.dirs })
              .then(function (data) {
                toast(data.message || (data.success ? '已移入回收站' : '删除失败'), data.success ? 'success' : 'error');
                if (data.success) setTimeout(function () { window.location.reload(); }, 700);
              })
              .catch(function (err) { toast(err.message || '网络错误', 'error'); });
          });
          return;
        }
        if (action === 'download') {
          UI.confirm({
            title: '打包下载',
            message: '服务端将在队列中打包选中的文件，完成后自动开始下载。',
            confirmText: '开始打包'
          }).then(function (ok) {
            if (!ok) return;
            postJson('/console/batch.php', { action: 'download', file_ids: sel.files, dir_ids: sel.dirs })
              .then(function (data) {
                if (!data.success) {
                  toast(data.message || '打包任务创建失败', 'error');
                  return;
                }
                pollExport(data.id, 0);
              })
              .catch(function (err) { toast(err.message || '网络错误', 'error'); });
          });
        }
      });
    });

    function pollExport(id, attempt) {
      if (!id) return;
      if (attempt === 0 && window.UI) UI.loading(true, '正在打包，请稍候…');
      fetch('/console/batch.php?status=' + encodeURIComponent(id), { credentials: 'same-origin' })
        .then(function (response) { return response.json(); })
        .then(function (data) {
          if (!data.ok) {
            if (window.UI) UI.loading(false);
            toast(data.message || '打包任务失败', 'error');
            return;
          }
          if (data.status === 'ready' && data.download) {
            if (window.UI) UI.loading(false);
            toast('打包完成，开始下载', 'success');
            window.location.href = data.download;
            return;
          }
          if (data.status === 'failed' || data.status === 'expired') {
            if (window.UI) UI.loading(false);
            toast(data.message || '打包失败', 'error');
            return;
          }
          if (attempt >= 90) {
            if (window.UI) UI.loading(false);
            toast('打包仍在进行中，请稍后重试', 'warning');
            return;
          }
          setTimeout(function () { pollExport(id, attempt + 1); }, 1200);
        })
        .catch(function () {
          if (window.UI) UI.loading(false);
          toast('查询打包状态失败，请稍后重试', 'error');
        });
    }
  }

  // ---------- 回收站 ----------
  function initTrash() {
    var form = document.querySelector('[data-trash-form]');
    if (!form) return;
    var all = form.querySelector('[data-check-all]');
    if (all) {
      all.addEventListener('change', function () {
        form.querySelectorAll('[data-check-item]').forEach(function (box) { box.checked = all.checked; });
      });
    }
    form.addEventListener('submit', function (event) {
      var submitter = event.submitter;
      if (!submitter || !submitter.hasAttribute('data-confirm-purge')) return;
      event.preventDefault();
      var checked = form.querySelectorAll('[data-check-item]:checked').length;
      if (!checked) {
        toast('请先勾选要彻底删除的条目', 'warning');
        return;
      }
      UI.confirm({
        title: '彻底删除',
        message: submitter.getAttribute('data-confirm-purge') + '（已选 ' + checked + ' 项）',
        confirmText: '确认彻底删除',
        danger: true
      }).then(function (ok) {
        if (!ok) return;
        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'action';
        hidden.value = submitter.value || 'purge';
        form.appendChild(hidden);
        HTMLFormElement.prototype.submit.call(form);
      });
    });
  }

  // ---------- 分享链接管理 ----------
  function initShareLinks() {
    var form = document.getElementById('share-link-form');
    if (!form) return;
    var resultEl = form.querySelector('[data-share-link-result]');
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var resource = document.getElementById('link-resource').value || '';
      var idx = resource.indexOf(':');
      if (idx <= 0) {
        toast('请选择要分享的文件或卷宗', 'warning');
        return;
      }
      var payload = {
        resource_type: resource.slice(0, idx),
        resource_id: resource.slice(idx + 1),
        expires_in: document.getElementById('link-expires').value,
        permission: document.getElementById('link-permission').value,
        password: document.getElementById('link-password').value
      };
      if (resultEl) resultEl.textContent = '正在生成…';
      postJson('/console/sharelinks.php', payload)
        .then(function (data) {
          if (!data.success) {
            if (resultEl) resultEl.textContent = data.message || '生成失败';
            toast(data.message || '生成失败', 'error');
            return;
          }
          var url = data.data && data.data.url ? data.data.url : '';
          if (resultEl) resultEl.textContent = '已生成：' + url;
          toast('分享链接已生成', 'success');
          setTimeout(function () { window.location.reload(); }, 900);
        })
        .catch(function (error) {
          if (resultEl) resultEl.textContent = error.message || '网络错误';
          toast(error.message || '网络错误', 'error');
        });
    });

    document.querySelectorAll('[data-copy-link]').forEach(function (button) {
      button.addEventListener('click', function () {
        var row = button.closest('tr');
        var input = row ? row.querySelector('.p3-link-url') : null;
        if (!input) return;
        var text = input.value;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function () { toast('链接已复制', 'success'); })
            .catch(function () { input.select(); document.execCommand('copy'); toast('链接已复制', 'success'); });
        } else {
          input.select();
          try { document.execCommand('copy'); toast('链接已复制', 'success'); } catch (e) { toast('复制失败，请手动复制', 'error'); }
        }
      });
    });

    document.querySelectorAll('[data-revoke-link]').forEach(function (button) {
      button.addEventListener('click', function () {
        var id = parseInt(button.getAttribute('data-revoke-link'), 10);
        if (!id) return;
        UI.confirm({
          title: '撤销分享链接',
          message: '撤销后该链接立即失效，访客无法再访问。',
          confirmText: '确认撤销',
          danger: true
        }).then(function (ok) {
          if (!ok) return;
          postJson('/console/sharelink/revoke.php', { id: id })
            .then(function (data) {
              toast(data.message || (data.success ? '已撤销' : '撤销失败'), data.success ? 'success' : 'error');
              if (data.success) setTimeout(function () { window.location.reload(); }, 600);
            })
            .catch(function (error) { toast(error.message || '网络错误', 'error'); });
        });
      });
    });
  }

  function init() {
    initBatch();
    initTrash();
    initShareLinks();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
