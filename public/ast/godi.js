/* Share-space interactions: folder navigation, download and report. Uses shared UI components. */
(function () {
  'use strict';

  function submitPost(url, data) {
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = url;
    form.style.display = 'none';
    Object.keys(data).forEach(function (key) {
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = key;
      input.value = data[key];
      form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
  }

  function initNavigation() {
    document.querySelectorAll('.dic-name').forEach(function (btn) {
      btn.addEventListener('click', function () {
        submitPost(window.location.href, { pathid: btn.getAttribute('data-fileid'), pathname: btn.getAttribute('data-name') });
      });
    });
    var back = document.querySelector('.file-back');
    if (back) back.addEventListener('click', function () {
      submitPost(window.location.href, { pathid: '@left-back', pathname: '@left-back' });
    });
  }

  function downloadFile(fileId, filename, sizeBytes, pwd) {
    var bar = document.getElementById('progressbar_' + fileId);
    var setWidth = function (pct) { if (bar) bar.style.width = pct + '%'; };
    setWidth(0);
    if (!window.CSDTransfer) {
      UI.toast('下载暂不可用，请稍后重试。', 'error');
      return;
    }
    var notice = UI.downloadNotice
      ? UI.downloadNotice({ name: filename, onRetry: function () { downloadFile(fileId, filename, sizeBytes, pwd); } })
      : null;
    window.CSDTransfer.download({
      id: fileId,
      pwd: pwd,
      name: filename,
      size: parseInt(sizeBytes, 10) || 0,
      progressBar: bar
    }).then(function () {
      setWidth(100);
      if (notice) notice.done();
    }).catch(function () {
      if (notice) notice.failed();
      UI.toast('下载未完成，请检查网络后重试。', 'error');
    });
  }

  function initDownloads() {
    document.querySelectorAll('#download_ico_one_file').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var fileId = btn.getAttribute('data-fileid');
        var filename = btn.getAttribute('data-name');
        var size = btn.getAttribute('data-sizes');
        UI.confirm({
          title: '下载文件',
          message: filename + '\n该文件需要提取码吗？',
          confirmText: '无需提取码',
          cancelText: '输入提取码'
        }).then(function (noCode) {
          if (noCode) { downloadFile(fileId, filename, size, 'no_pwd'); return; }
          UI.prompt({ title: '提取码', placeholder: '请输入提取码' }).then(function (pwd) {
            if (pwd) downloadFile(fileId, filename, size, pwd);
          });
        });
      });
    });
  }

  function reportToken() {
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

  function initReports() {
    document.querySelectorAll('#report_ico_one_file').forEach(function (item) {
      item.addEventListener('click', function () {
        if (item.getAttribute('data-busy') === '1') return;
        reportToken().then(function (token) {
          if (!token) {
            UI.toast('请先登录后再举报。', 'warning');
            return;
          }
          var toolbar = item.closest('.file-toolbar');
          var downloadIcon = toolbar ? toolbar.querySelector('#download_ico_one_file') : null;
          var fileId = item.getAttribute('data-report-file') || (downloadIcon ? downloadIcon.getAttribute('data-fileid') : '');
          var fileName = downloadIcon ? downloadIcon.getAttribute('data-name') : '';
          if (!fileId || !fileName) return;
          UI.prompt({ title: '举报文件', message: '请填写举报原因（10-200 字）', placeholder: '举报原因' })
            .then(function (reason) {
              if (reason === null || reason === undefined) return;
              reason = String(reason).trim();
              if (reason.length < 10 || reason.length > 200) { UI.toast('举报原因需为 10-200 字。', 'warning'); return; }
              item.setAttribute('data-busy', '1');
              item.disabled = true;
              var path = window.location.pathname.split('/').pop();
              fetch('/apicommand/reportnew/', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                  beuserid: path,
                  file_name: fileName,
                  file_ids: fileId,
                  reason: reason,
                  token: token
                })
              }).then(function (r) {
                return r.json().catch(function () { return { success: false }; }).then(function (data) {
                  if (!r.ok && data.success === undefined) data.success = false;
                  return data;
                });
              }).then(function (data) {
                UI.toast(data.success ? '举报已提交，感谢你的反馈。' : '举报未能提交，请稍后重试。', data.success ? 'success' : 'error');
              }).catch(function () {
                UI.toast('网络异常，举报未能提交，请稍后重试。', 'error');
              }).then(function () {
                item.removeAttribute('data-busy');
                item.disabled = false;
              });
            });
        });
      });
    });
  }

  function init() {
    initNavigation();
    initDownloads();
    initReports();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
