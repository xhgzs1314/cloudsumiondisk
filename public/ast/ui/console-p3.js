/* 控制台 P3 交互：批量操作、回收站、分享空间与分享链接管理 */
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
          data.message = data.message || '请求未完成，请稍后重试。';
        }
        return data;
      });
    });
  }

  function toast(message, type) {
    if (window.UI && UI.toast) UI.toast(message, type || 'info');
  }

  function busy(button, isBusy) {
    if (!button) return;
    if (isBusy) {
      button.setAttribute('data-busy', '1');
      button.disabled = true;
    } else {
      button.removeAttribute('data-busy');
      button.disabled = false;
    }
  }

  function friendlyMessage(data, fallback) {
    var message = data && typeof data.message === 'string' ? data.message : '';
    if (message && message.length <= 60 && /[\u4e00-\u9fa5]/.test(message)) return message;
    return fallback || '操作未完成，请稍后重试。';
  }

  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text).then(function () { return true; }).catch(function () { return fallbackCopy(text); });
    }
    return Promise.resolve(fallbackCopy(text));
  }

  function fallbackCopy(text) {
    var textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.left = '-9999px';
    document.body.appendChild(textarea);
    textarea.focus();
    textarea.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(textarea);
    return ok;
  }

  function sessionToken() {
    if (window._session_token_encdio) return Promise.resolve(window._session_token_encdio);
    return fetch('/upload/token', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json().catch(function () { return {}; }); })
      .then(function (data) {
        if (data && data.success && data.token) {
          window._session_token_encdio = data.token;
          return data.token;
        }
        return '';
      })
      .catch(function () { return ''; });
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
      toast('已取消选择。', 'info');
    });
    refresh();

    bar.querySelectorAll('[data-batch-action]').forEach(function (button) {
      button.addEventListener('click', function () {
        var action = button.getAttribute('data-batch-action');
        var sel = selected();
        if (!sel.files.length && !sel.dirs.length) {
          toast('请先勾选要操作的条目。', 'warning');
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
            busy(button, true);
            postJson('/console/batch.php', { action: 'move', file_ids: sel.files, dir_ids: sel.dirs, target: target })
              .then(function (data) {
                toast(data.success ? '已移动选中条目。' : friendlyMessage(data, '移动失败，请稍后重试。'), data.success ? 'success' : 'error');
                if (data.success) setTimeout(function () { window.location.reload(); }, 700);
                else busy(button, false);
              })
              .catch(function () { toast('网络异常，移动未完成，请稍后重试。', 'error'); busy(button, false); });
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
            busy(button, true);
            postJson('/console/batch.php', { action: 'delete', file_ids: sel.files, dir_ids: sel.dirs })
              .then(function (data) {
                toast(data.success ? '已移入回收站。' : friendlyMessage(data, '删除失败，请稍后重试。'), data.success ? 'success' : 'error');
                if (data.success) setTimeout(function () { window.location.reload(); }, 700);
                else busy(button, false);
              })
              .catch(function () { toast('网络异常，删除未完成，请稍后重试。', 'error'); busy(button, false); });
          });
          return;
        }
        if (action === 'download') {
          UI.confirm({
            title: '打包下载',
            message: '正在准备下载，完成后将自动开始。',
            confirmText: '开始打包'
          }).then(function (ok) {
            if (!ok) return;
            busy(button, true);
            postJson('/console/batch.php', { action: 'download', file_ids: sel.files, dir_ids: sel.dirs })
              .then(function (data) {
                if (!data.success) {
                  toast(friendlyMessage(data, '打包任务创建失败，请稍后重试。'), 'error');
                  busy(button, false);
                  return;
                }
                pollExport(data.id, 0, button);
              })
              .catch(function () { toast('网络异常，打包任务创建失败，请稍后重试。', 'error'); busy(button, false); });
          });
        }
      });
    });

    function pollExport(id, attempt, trigger) {
      if (!id) return;
      if (attempt === 0 && window.UI) UI.loading(true, '正在打包，请稍候…');
      fetch('/console/batch.php?status=' + encodeURIComponent(id), { credentials: 'same-origin' })
        .then(function (response) { return response.json(); })
        .then(function (data) {
          if (!data.ok) {
            if (window.UI) UI.loading(false);
            toast('打包任务失败，请稍后重试。', 'error');
            busy(trigger, false);
            return;
          }
          if (data.status === 'ready' && data.download) {
            if (window.UI) UI.loading(false);
            toast('打包完成，开始下载。', 'success');
            window.location.href = data.download;
            return;
          }
          if (data.status === 'failed' || data.status === 'expired') {
            if (window.UI) UI.loading(false);
            toast('打包失败，请稍后重试。', 'error');
            busy(trigger, false);
            return;
          }
          if (attempt >= 90) {
            if (window.UI) UI.loading(false);
            toast('打包仍在进行中，请稍后重试。', 'warning');
            busy(trigger, false);
            return;
          }
          setTimeout(function () { pollExport(id, attempt + 1, trigger); }, 1200);
        })
        .catch(function () {
          if (window.UI) UI.loading(false);
          toast('查询打包状态失败，请稍后重试。', 'error');
          busy(trigger, false);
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
        toast('请先勾选要彻底删除的条目。', 'warning');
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

  // ---------- 分享空间设置与交付地址 ----------
  function initShareSpace() {
    var form = document.getElementById('share-space-form');
    var copyBtn = document.querySelector('[data-copy-space-url]');
    if (copyBtn) {
      copyBtn.addEventListener('click', function () {
        var input = document.getElementById('input-space');
        if (!input) return;
        copyText(input.value).then(function (ok) {
          if (ok) {
            toast('交付地址已复制。', 'success');
          } else {
            input.focus();
            input.select();
            toast('复制失败，请手动选择地址复制。', 'warning');
          }
        });
      });
    }
    if (!form) return;
    var button = form.querySelector('[data-space-save]');
    var statusEl = form.querySelector('[data-space-save-status]');
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var val = function (id) {
        var el = document.getElementById(id);
        return el ? el.value : '';
      };
      var checked = function (id) {
        var el = document.getElementById(id);
        return el && el.checked ? '1' : '0';
      };
      var settings = {
        head: val('input-space1'),
        title: val('input-space2'),
        password: val('input-space3'),
        password_hint: val('input-space-hint'),
        bkg1: val('input-space4'),
        bkg2: val('input-space5'),
        tagline: val('input-space-tagline'),
        footer: val('input-space-footer'),
        accent: val('input-space-accent'),
        layout: val('input-space-layout'),
        sort_by: val('input-space-sort'),
        show_meta: checked('input-space-show-meta'),
        show_notice: checked('input-space-show-notice'),
        allow_preview: checked('input-space-allow-preview'),
        notice: val('input-space6')
      };
      busy(button, true);
      if (statusEl) statusEl.textContent = '正在保存…';
      sessionToken().then(function (token) {
        if (!token) {
          toast('登录状态已失效，请重新登录后操作。', 'warning');
          if (statusEl) statusEl.textContent = '登录状态已失效，请重新登录。';
          busy(button, false);
          return;
        }
        fetch('/files/updatepz.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ token: token, settings: settings })
        }).then(function (response) {
          return response.json().catch(function () { return {}; }).then(function (data) {
            return data;
          });
        }).then(function (data) {
          if (data && data.success) {
            if (statusEl) statusEl.textContent = '设置已保存。';
            toast('空间设置已保存。', 'success');
          } else {
            if (statusEl) statusEl.textContent = friendlyMessage(data, '保存失败，请稍后重试。');
            toast(friendlyMessage(data, '保存失败，请稍后重试。'), 'error');
          }
        }).catch(function () {
          if (statusEl) statusEl.textContent = '网络异常，保存未完成，请稍后重试。';
          toast('网络异常，保存未完成，请稍后重试。', 'error');
        }).then(function () {
          busy(button, false);
        });
      });
    });
  }

  // ---------- 分享链接管理 ----------
  function initShareLinks() {
    var form = document.getElementById('share-link-form');
    var picker = document.getElementById('share-object-picker');
    if (!form) return;
    var resultEl = form.querySelector('[data-share-link-result]');
    var submitBtn = form.querySelector('button[type="submit"]');
    var countEl = document.querySelector('[data-share-pick-count]');
    var filterInput = document.getElementById('share-object-filter');
    var picks = picker ? Array.prototype.slice.call(picker.querySelectorAll('.p3-share-pick')) : [];

    function updateCount() {
      var selected = picks.filter(function (box) { return box.checked; }).length;
      if (countEl) countEl.textContent = '已选 ' + selected + ' 项';
    }

    function applyFilter() {
      if (!picker) return;
      var keyword = filterInput ? String(filterInput.value || '').trim().toLowerCase() : '';
      picker.querySelectorAll('.p3-pick-item').forEach(function (item) {
        var name = String(item.getAttribute('data-pick-name') || '').toLowerCase();
        item.hidden = keyword !== '' && name.indexOf(keyword) === -1;
      });
    }

    picks.forEach(function (box) { box.addEventListener('change', updateCount); });
    if (filterInput) filterInput.addEventListener('input', applyFilter);
    var allBtn = form.querySelector('[data-share-pick-all]');
    if (allBtn) allBtn.addEventListener('click', function () {
      if (!picker) return;
      var changed = 0;
      picker.querySelectorAll('.p3-pick-item').forEach(function (item) {
        if (item.hidden) return;
        var box = item.querySelector('.p3-share-pick');
        if (box && !box.checked) { box.checked = true; changed++; }
      });
      updateCount();
      toast(changed ? '已选择当前筛选结果。' : '没有可新增的选择项。', changed ? 'success' : 'info');
    });
    var clearBtn = form.querySelector('[data-share-pick-clear]');
    if (clearBtn) clearBtn.addEventListener('click', function () {
      picks.forEach(function (box) { box.checked = false; });
      updateCount();
      toast('已清空选择。', 'info');
    });
    updateCount();

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var items = picks.filter(function (box) { return box.checked; }).map(function (box) {
        return { resource_type: box.getAttribute('data-kind'), resource_id: box.getAttribute('data-id') };
      });
      if (!items.length) {
        var legacySel = document.getElementById('link-resource');
        var legacyValue = legacySel ? String(legacySel.value || '') : '';
        var idx = legacyValue.indexOf(':');
        if (idx > 0) {
          items = [{ resource_type: legacyValue.slice(0, idx), resource_id: legacyValue.slice(idx + 1) }];
        }
      }
      if (!items.length) {
        toast('请先勾选要分享的文件或卷宗。', 'warning');
        if (resultEl) resultEl.textContent = '请先选择分享对象。';
        return;
      }
      var audienceEl = document.getElementById('link-audience');
      var payload = {
        items: items,
        audience: audienceEl ? audienceEl.value : 'public',
        expires_in: document.getElementById('link-expires').value,
        permission: document.getElementById('link-permission').value,
        password: document.getElementById('link-password').value
      };
      busy(submitBtn, true);
      if (resultEl) resultEl.textContent = '正在生成…';
      postJson('/console/sharelinks.php', payload)
        .then(function (data) {
          if (!data.success) {
            var message = friendlyMessage(data, '生成失败，请稍后重试。');
            if (resultEl) resultEl.textContent = message;
            toast(message, 'error');
            busy(submitBtn, false);
            return;
          }
          var url = data.data && data.data.url ? data.data.url : '';
          if (resultEl) resultEl.textContent = '已生成：' + url;
          toast('分享链接已生成。', 'success');
          setTimeout(function () { window.location.reload(); }, 1000);
        })
        .catch(function () {
          if (resultEl) resultEl.textContent = '网络异常，请稍后重试。';
          toast('网络异常，生成未完成，请稍后重试。', 'error');
          busy(submitBtn, false);
        });
    });

    document.querySelectorAll('[data-copy-link]').forEach(function (button) {
      button.addEventListener('click', function () {
        var row = button.closest('tr');
        var input = row ? row.querySelector('.p3-link-url') : null;
        if (!input) return;
        copyText(input.value).then(function (ok) {
          if (ok) {
            toast('分享链接已复制。', 'success');
          } else {
            input.focus();
            input.select();
            toast('复制失败，请手动选择链接复制。', 'warning');
          }
        });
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
          busy(button, true);
          postJson('/console/sharelink/revoke.php', { id: id })
            .then(function (data) {
              toast(data.success ? '分享链接已撤销。' : friendlyMessage(data, '撤销失败，请稍后重试。'), data.success ? 'success' : 'error');
              if (data.success) setTimeout(function () { window.location.reload(); }, 700);
              else busy(button, false);
            })
            .catch(function () { toast('网络异常，撤销未完成，请稍后重试。', 'error'); busy(button, false); });
        });
      });
    });

    // 分享链接设置弹窗：开放对象、权限模型、有效期、访问密码
    var modal = document.getElementById('pop1_edit_link');
    var editId = document.getElementById('edit-link-id');
    var editName = modal ? modal.querySelector('[data-edit-link-name]') : null;
    var editAudience = document.getElementById('edit-link-audience');
    var editPermission = document.getElementById('edit-link-permission');
    var editExpires = document.getElementById('edit-link-expires');
    var editPassword = document.getElementById('edit-link-password');
    var editClearPwd = document.getElementById('edit-link-clear-pwd');
    var editSave = document.getElementById('edit-link-save');
    var editCancel = document.getElementById('edit-link-cancel');

    function closeEdit() {
      if (modal) modal.style.display = 'none';
      busy(editSave, false);
    }
    if (editCancel) editCancel.addEventListener('click', closeEdit);
    if (modal) {
      modal.addEventListener('click', function (event) {
        if (event.target === modal) closeEdit();
      });
    }
    document.querySelectorAll('[data-edit-link]').forEach(function (button) {
      button.addEventListener('click', function () {
        if (!modal) return;
        var id = button.getAttribute('data-edit-link') || '';
        editId.value = id;
        editAudience.value = button.getAttribute('data-audience') || 'public';
        editPermission.value = button.getAttribute('data-permission') || 'download';
        editExpires.value = '';
        editPassword.value = '';
        editClearPwd.checked = false;
        var name = button.getAttribute('data-resource-name') || '分享链接';
        var expiresAt = button.getAttribute('data-expires-at') || '';
        var status = button.getAttribute('data-status') || '';
        if (editName) {
          editName.textContent = '对象：' + name + ' · 当前有效期：' + (expiresAt || '永久') + (status === 'expired' ? '（已过期，可重新设置有效期）' : '');
        }
        modal.style.display = 'grid';
        editAudience.focus();
      });
    });
    if (editSave) {
      editSave.addEventListener('click', function () {
        var id = parseInt(editId.value, 10);
        if (!id) { closeEdit(); return; }
        var payload = {
          id: id,
          audience: editAudience.value,
          permission: editPermission.value
        };
        if (editExpires.value !== '') payload.expires_in = editExpires.value;
        if (editClearPwd.checked) {
          payload.clear_password = true;
        } else if (String(editPassword.value || '').trim() !== '') {
          payload.password = String(editPassword.value).trim();
        }
        busy(editSave, true);
        postJson('/console/sharelink/update.php', payload)
          .then(function (data) {
            if (data.success) {
              toast('分享链接设置已更新。', 'success');
              if (modal) modal.style.display = 'none';
              setTimeout(function () { window.location.reload(); }, 800);
            } else {
              toast(friendlyMessage(data, '更新失败，请检查填写内容后重试。'), 'error');
              busy(editSave, false);
            }
          })
          .catch(function () { toast('网络异常，更新未完成，请稍后重试。', 'error'); busy(editSave, false); });
      });
    }
  }

  function init() {
    initBatch();
    initTrash();
    initShareSpace();
    initShareLinks();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
