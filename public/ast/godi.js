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
    UI.toast('开始下载：' + filename, 'info');
    fetch('/files/?' + encodeURIComponent(fileId) + '&pwd=' + encodeURIComponent(pwd))
      .then(function (response) {
        if (!response.ok) throw new Error('HTTP ' + response.status);
        var total = parseInt(sizeBytes, 10) || parseInt(response.headers.get('content-length'), 10);
        if (!total || total <= 0) throw new Error('文件大小未知，无法下载');
        var reader = response.body.getReader();
        var chunks = [];
        var received = 0;
        function push() {
          return reader.read().then(function (result) {
            if (result.done) return;
            chunks.push(result.value);
            received += result.value.length;
            setWidth((received / total * 100).toFixed(2));
            return push();
          });
        }
        return push().then(function () { return new Blob(chunks, { type: response.headers.get('content-type') || 'application/octet-stream' }); });
      })
      .then(function (blob) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
        setWidth(100);
        UI.toast('下载完成', 'success');
      })
      .catch(function (error) { UI.toast(error.message || '下载失败', 'error'); });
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
              .catch(function (error) { UI.toast(error.message || '举报失败', 'error'); });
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
