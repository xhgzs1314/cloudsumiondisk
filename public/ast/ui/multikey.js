/* 多匙控制台「接入策略」配置交互（K-07）
 * 在文件设置弹窗内配置/轮换/停用双公钥策略，并撤销指定渠道证书。
 * 仅调用受控 JSON 接口（console + csrf），显示层不展示内部实现细节与任何私钥材料。
 */
(function () {
  'use strict';

  var policies = window.__MK_POLICIES__ || {};
  var currentEnc = '';
  var currentPolicy = null;

  function csrfToken() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? String(meta.getAttribute('content') || '') : '';
  }

  function toast(message, type) {
    if (window.UI && typeof window.UI.toast === 'function') {
      window.UI.toast(message, type || 'info');
    }
  }

  function el(id) {
    return document.getElementById(id);
  }

  function setStatus() {
    var node = el('mk-policy-status');
    if (!node) return;
    if (!currentPolicy) {
      node.textContent = '当前未配置接入策略';
      return;
    }
    var created = currentPolicy.created_at || '';
    var fileIdText = currentPolicy.file_id ? (' · file_id=' + currentPolicy.file_id) : '';
    node.textContent = '启用中' + fileIdText + ' · kid_a=' + currentPolicy.kid_a + ' · kid_b=' + currentPolicy.kid_b
      + ' · family=' + (currentPolicy.family || '-') + (created ? ' · 配置时间 ' + created : '');
  }

  function fillFromPolicy(policy) {
    currentPolicy = policy || null;
    var pka = el('mk-pk-a');
    var pkb = el('mk-pk-b');
    if (pka) pka.value = currentPolicy ? (currentPolicy.pk_a || '') : '';
    if (pkb) pkb.value = currentPolicy ? (currentPolicy.pk_b || '') : '';
    var cert = el('mk-revoke-cert');
    var channel = el('mk-revoke-channel');
    if (cert) cert.value = '';
    if (channel) channel.value = '';
    setStatus();
  }

  function postJson(url, payload, onSuccess, button) {
    var btn = button || null;
    if (btn) btn.disabled = true;
    fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-Token': csrfToken()
      },
      body: JSON.stringify(payload)
    })
      .then(function (response) {
        return response.json().catch(function () { return { success: false }; });
      })
      .then(function (data) {
        if (data && data.success) {
          if (typeof onSuccess === 'function') onSuccess(data);
        } else {
          toast((data && data.message) ? data.message : '操作未完成，请稍后重试。', 'error');
        }
      })
      .catch(function () {
        toast('网络异常，操作未完成，请稍后重试。', 'error');
      })
      .then(function () {
        if (btn) btn.disabled = false;
      });
  }

  document.querySelectorAll('#edit_ico_one_file').forEach(function (item) {
    item.addEventListener('click', function () {
      var row = item.closest('.file-item');
      var container = row ? row.querySelector('.file-name-container') : null;
      if (!container) return;
      currentEnc = String(container.getAttribute('data-fileid') || '');
      fillFromPolicy(policies[currentEnc] || null);
    });
  });

  var saveBtn = el('mk-save-btn');
  if (saveBtn) {
    saveBtn.addEventListener('click', function () {
      if (!currentEnc) { toast('请先选择要配置的文件。', 'warning'); return; }
      var pkA = (el('mk-pk-a') ? el('mk-pk-a').value : '').trim();
      var pkB = (el('mk-pk-b') ? el('mk-pk-b').value : '').trim();
      if (pkA === '' || pkB === '') { toast('请填写 pk_A 与 pk_B 两个公钥。', 'warning'); return; }
      postJson('/console/multikey/config.php', { f: currentEnc, pk_a: pkA, pk_b: pkB }, function (data) {
        var policy = data.policy || null;
        if (policy) policies[currentEnc] = policy;
        fillFromPolicy(policy);
        toast(data.message || '接入策略已保存。', 'success');
      }, saveBtn);
    });
  }

  var disableBtn = el('mk-disable-btn');
  if (disableBtn) {
    disableBtn.addEventListener('click', function () {
      if (!currentEnc) { toast('请先选择要配置的文件。', 'warning'); return; }
      postJson('/console/multikey/config.php', { f: currentEnc, op: 'disable' }, function (data) {
        policies[currentEnc] = null;
        fillFromPolicy(null);
        toast(data.message || '接入策略已停用。', 'success');
      }, disableBtn);
    });
  }

  var revokeBtn = el('mk-revoke-btn');
  if (revokeBtn) {
    revokeBtn.addEventListener('click', function () {
      if (!currentPolicy || !currentPolicy.kid_a) {
        toast('请先配置或载入该文件的接入策略。', 'warning');
        return;
      }
      var certId = (el('mk-revoke-cert') ? el('mk-revoke-cert').value : '').trim();
      var channelId = (el('mk-revoke-channel') ? el('mk-revoke-channel').value : '').trim();
      if (certId === '' && channelId === '') {
        toast('请填写证书编号或渠道标识。', 'warning');
        return;
      }
      postJson('/console/multikey/revoke.php', {
        kid_a: currentPolicy.kid_a,
        cert_id: certId,
        channel_id: channelId,
        reason: 'console_revoke'
      }, function (data) {
        toast(data.message || '渠道证书已撤销。', 'success');
        if (el('mk-revoke-cert')) el('mk-revoke-cert').value = '';
        if (el('mk-revoke-channel')) el('mk-revoke-channel').value = '';
      }, revokeBtn);
    });
  }
})();
