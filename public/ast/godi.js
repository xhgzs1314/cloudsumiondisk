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
    }).catch(function (error) {
      if (notice) notice.failed();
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

  function initReports() {
    document.querySelectorAll('#report_ico_one_file').forEach(function (item) {
      item.addEventListener('click', function () {
        var userid = sessionStorage.getItem('user');
        if (!userid || !window._session_token_encdio) { UI.toast('请先登录', 'warning'); return; }
        var downloadIcon = item.parentElement.querySelector('#download_ico_one_file');
        if (!downloadIcon) return;
        UI.prompt({ title: '举报文件', message: '请填写举报原因（10-200 字）', placeholder: '举报原因' })
          .then(function (reason) {
            if (!reason) return;
            if (reason.length < 10 || reason.length > 200) { UI.toast('原因需为 10-200 字', 'error'); return; }
            var path = window.location.pathname.split('/').pop();
            fetch('/apicommand/reportnew/', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({
                userid: userid,
                beuserid: path,
                file_name: downloadIcon.getAttribute('data-name'),
                file_ids: downloadIcon.getAttribute('data-fileid'),
                reason: reason,
                token: window._session_token_encdio
              })
            }).then(function (r) { return r.json(); })
              .then(function (data) { UI.toast(data.success ? '举报提交成功' : '举报提交失败', data.success ? 'success' : 'error'); })
              .catch(function () { UI.toast('举报失败，请稍后重试。', 'error'); });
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
