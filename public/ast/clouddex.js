/* CloudSumionDisk public file list interactions - plain static script, no eval or anti-debug. */
(function () {
  'use strict';

  function isZh() { return typeof language_ischinese === 'function' && language_ischinese(); }

  function initTabs() {
    var buttons = document.querySelectorAll('.ui-tab[data-target]');
    var contents = document.querySelectorAll('.ui-panel');
    buttons.forEach(function (button) {
      button.addEventListener('click', function () {
        var target = button.getAttribute('data-target');
        buttons.forEach(function (b) { b.classList.remove('active'); b.setAttribute('aria-selected', 'false'); });
        contents.forEach(function (c) { c.classList.remove('active'); c.hidden = true; });
        button.classList.add('active');
        button.setAttribute('aria-selected', 'true');
        var panel = document.getElementById(target);
        if (panel) { panel.classList.add('active'); panel.hidden = false; }
      });
    });
  }

  function initFileSearch() {
    var input = document.getElementById('inputs_pwdfile2');
    if (!input) return;
    input.addEventListener('input', function () {
      var needle = this.value.trim().toLowerCase();
      var rows = document.querySelectorAll('#fileInfoBody2 tr');
      rows.forEach(function (row) {
        var cell = row.querySelector('td');
        row.hidden = !!needle && !(cell && cell.textContent.toLowerCase().indexOf(needle) >= 0);
      });
    });
  }

  function downloadFile(fileId, filename, pwd) {
    var progressBar = document.getElementById('progressBar_' + fileId);
    var progressText = document.getElementById('progressText_' + fileId);
    var setProgress = function (pct, text) {
      if (progressBar) progressBar.style.width = pct + '%';
      if (progressText) progressText.textContent = text;
    };
    setProgress(0, isZh() ? '下载中…' : 'Downloading…');
    fetch('/files/?' + encodeURIComponent(fileId) + '&pwd=' + encodeURIComponent(pwd))
      .then(function (response) {
        if (!response.ok) throw new Error(isZh() ? '下载失败' : 'The download failed');
        var total = parseInt(response.headers.get('content-length'), 10);
        if (!total || total <= 0) throw new Error(isZh() ? '下载失败' : 'The download failed');
        var received = 0;
        var reader = response.body.getReader();
        var chunks = [];
        function push() {
          return reader.read().then(function (result) {
            if (result.done) return;
            chunks.push(result.value);
            received += result.value.length;
            setProgress((received / total * 100).toFixed(2), (received / total * 100).toFixed(2) + '%');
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
        setProgress(100, isZh() ? '完成' : 'Done');
        if (window.UI) UI.toast(isZh() ? '下载完成' : 'Download complete', 'success');
      })
      .catch(function (error) {
        setProgress(0, isZh() ? '下载失败，请稍后重试。' : 'Download failed. Please try again.');
        if (window.UI) UI.toast(isZh() ? '下载失败，请稍后重试。' : 'Download failed. Please try again.', 'error');
      });
  }

  function initDownloads() {
    document.querySelectorAll('.download-btn-tbody').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var fileId = btn.getAttribute('data-fileid');
        var filename = btn.getAttribute('data-name');
        if (!window.UI) return;
        UI.confirm({
          title: isZh() ? '下载文件' : 'Download file',
          message: filename + '\n' + (isZh() ? '该文件需要提取码吗？' : 'Does this file require an extraction code?'),
          confirmText: isZh() ? '无需提取码' : 'No code',
          cancelText: isZh() ? '输入提取码' : 'Enter code'
        }).then(function (noCode) {
          if (noCode) { downloadFile(fileId, filename, 'no_pwd'); return; }
          UI.prompt({ title: isZh() ? '输入提取码' : 'Extraction code', placeholder: isZh() ? '请输入提取码' : 'Enter code' })
            .then(function (pwd) { if (pwd) downloadFile(fileId, filename, pwd); });
        });
      });
    });
  }

  function init() {
    initTabs();
    initFileSearch();
    initDownloads();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
