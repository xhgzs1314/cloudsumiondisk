/* 双平面令牌租约传输（DPTL）浏览器客户端
 * 上传：POST /upload/init → 并发直传 PUT 到对象存储分片预签名 URL → POST /upload/complete；
 *       本地存储（mode=proxy）时回退原 /upload/ 代理分片协议。
 * 下载：GET /files/lease.php 按 offset 申请短时 Range 绑定租约 → 直连对象存储拉取分片；
 *       本地存储/回退（mode=proxy）时走原 /files/ 或 /shared/{token}/download 代理路径。
 * 依赖同源 Cookie 会话；不缓存票据；错误向上抛出由页面统一提示。
 */
(function (global) {
  'use strict';

  var MAX_PARALLEL_PARTS = 3;
  var PART_SIZE = 5 * 1024 * 1024;

  function uploadToken() {
    return global._encok_tokens || global._session_token_encdio || '';
  }

  function uploadUid() {
    try {
      if (global._csd_uid) return String(global._csd_uid);
      var stored = global.sessionStorage ? global.sessionStorage.getItem('user') : '';
      if (stored) return String(stored);
    } catch (e) { /* ignore */ }
    return 'visitor';
  }

  function sleep(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  function errorMessage(data, fallback) {
    void data;
    return fallback;
  }

  async function readJson(response) {
    var text = await response.text();
    try {
      return JSON.parse(text);
    } catch (e) {
      return { success: false, message: '请求未完成，请稍后重试。' };
    }
  }

  function reportProgress(options, loaded, total) {
    var pct = total > 0 ? Math.min(100, Math.max(0, (loaded / total) * 100)) : 0;
    if (options && options.progressBar) {
      var bar = typeof options.progressBar === 'string' ? document.getElementById(options.progressBar) : options.progressBar;
      if (bar) bar.style.width = pct.toFixed(2) + '%';
    }
    if (options && typeof options.onProgress === 'function') {
      options.onProgress(pct, loaded, total);
    }
  }

  function saveBlob(blob, filename) {
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = filename || 'download';
    a.style.display = 'none';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(function () { URL.revokeObjectURL(url); }, 1500);
  }

  // ---------------- 上传 ----------------

  function uploadHeaders() {
    return {
      'x-file-token-s': uploadToken(),
      'x-file-token-e': uploadUid()
    };
  }

  function putPart(url, blob, onLoaded, signal, xhrs) {
    return new Promise(function (resolve, reject) {
      var xhr = new XMLHttpRequest();
      if (xhrs) xhrs.push(xhr);
      if (signal) {
        if (signal.aborted) { xhr.abort(); return; }
        signal.addEventListener('abort', function () { try { xhr.abort(); } catch (e) { /* ignore */ } }, { once: true });
      }
      xhr.open('PUT', url, true);
      xhr.setRequestHeader('Content-Type', 'application/octet-stream');
      xhr.upload.onprogress = function (event) {
        if (event.lengthComputable) onLoaded(event.loaded, event.total || blob.size);
      };
      xhr.onload = function () {
        if (xhr.status >= 200 && xhr.status < 300) {
          onLoaded(blob.size, blob.size);
          resolve(xhr);
        } else {
          reject(new Error('上传失败，请重试。'));
        }
      };
      xhr.onerror = function () { reject(new Error('网络异常，请重试。')); };
      xhr.onabort = function () { reject(new Error('上传已取消。')); };
      xhr.send(blob);
    });
  }

  async function postComplete(uploadId, abort) {
    var payload = { upload_id: uploadId };
    if (abort) payload.abort = true;
    var response = await fetch('/upload/complete', {
      method: 'POST',
      credentials: 'same-origin',
      headers: Object.assign({
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      }, uploadHeaders()),
      body: JSON.stringify(payload)
    });
    return readJson(response);
  }

  async function directUpload(file, options) {
    var initResp = await fetch('/upload/init', {
      method: 'POST',
      credentials: 'same-origin',
      headers: Object.assign({
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      }, uploadHeaders()),
      body: JSON.stringify({
        name: file.name,
        size: file.size,
        type: file.type || 'application/octet-stream',
        pwd: options.pwd || 'null',
        dic: options.dic || '/',
        hide_in_space: options.hideInSpace ? 1 : 0
      })
    });
    var init = await readJson(initResp);
    if (!init.success) {
      if (init.mode === 'proxy') {
        return { fallbackProxy: true, message: init.message || '' };
      }
      return { success: false, message: errorMessage(init, '上传准备失败，请重试。') };
    }
    var uploadId = String(init.upload_id || '');
    var parts = Array.isArray(init.parts) ? init.parts : [];
    if (!uploadId || !parts.length) {
      return { success: false, message: '上传准备失败，请重试。' };
    }
    var totalSize = Number(init.total_size || file.size);
    var loadedByPart = new Array(parts.length).fill(0);
    var nextIndex = 0;
    var failed = false;
    var failure = null;
    var aborted = false;
    var xhrs = [];
    var signal = options.signal || null;
    var onAbort = function () {
      if (aborted) return;
      aborted = true;
      xhrs.forEach(function (x) { try { x.abort(); } catch (e) { /* ignore */ } });
      try { postComplete(uploadId, true).catch(function () { /* best effort */ }); } catch (e) { /* ignore */ }
    };
    if (signal) {
      if (signal.aborted) onAbort();
      else signal.addEventListener('abort', onAbort, { once: true });
    }
    var waitResume = function () {
      return options.waitResume ? Promise.resolve(options.waitResume()) : Promise.resolve();
    };
    var worker = async function () {
      while (!failed && !aborted) {
        if (options.isPaused && options.isPaused()) await waitResume();
        if (aborted) return;
        var index = nextIndex++;
        if (index >= parts.length) return;
        var part = parts[index];
        var blob = file.slice(Number(part.start), Number(part.end) + 1);
        try {
          await putPart(String(part.url), blob, function (loaded) {
            loadedByPart[index] = Math.min(Number(part.size), loaded);
            var sum = 0;
            for (var i = 0; i < loadedByPart.length; i++) sum += loadedByPart[i];
            reportProgress(options, sum, totalSize);
          }, signal, xhrs);
          loadedByPart[index] = Number(part.size);
        } catch (err) {
          if (aborted) return;
          failed = true;
          failure = err;
          return;
        }
      }
    };
    var workers = [];
    var count = Math.min(MAX_PARALLEL_PARTS, parts.length);
    for (var w = 0; w < count; w++) workers.push(worker());
    await Promise.all(workers);
    if (signal) signal.removeEventListener('abort', onAbort);
    if (aborted) return { success: false, cancelled: true, message: '上传已取消' };
    if (failed) {
      try { await postComplete(uploadId, true); } catch (ignore) { /* best effort */ }
      return { success: false, message: failure ? failure.message : '上传失败' };
    }
    reportProgress(options, totalSize, totalSize);
    var complete = await postComplete(uploadId, false);
    if (!complete.success) {
      return { success: false, message: errorMessage(complete, '上传失败，请重试。'), missing: complete.missing, mismatched: complete.mismatched };
    }
    return { success: true, message: errorMessage(complete, '上传成功'), mode: 'direct-s3' };
  }

  function generateUploadId(file) {
    return Date.now() + '-' + file.name + '-' + file.size + '-' + (file.type || '') + '-' +
      Math.random().toString(36).substring(2, 10);
  }

  async function proxyUpload(file, options) {
    var total = file.size;
    var chunkSize = Math.min(PART_SIZE, total);
    var totalChunks = Math.ceil(total / chunkSize);
    var uploadId = generateUploadId(file);
    var headersBase = uploadHeaders();
    var signal = options.signal || null;
    for (var index = 1, start = 0; start < total; index++, start += chunkSize) {
      if (options.isPaused && options.isPaused() && options.waitResume) await options.waitResume();
      if (signal && signal.aborted) return { success: false, cancelled: true, message: '上传已取消' };
      var end = Math.min(start + chunkSize, total);
      var chunk = file.slice(start, end);
      var response = await fetch('/upload/', {
        method: 'POST',
        credentials: 'same-origin',
        signal: signal || undefined,
        headers: Object.assign({
          'Content-Type': 'application/octet-stream; charset=ISO-8859-1',
          'Accept': 'application/json',
          'Content-Range': 'bytes ' + start + '-' + (end - 1) + '/' + total,
          'X-File-Type': encodeURIComponent(file.type || ''),
          'X-File-Name': encodeURIComponent(file.name),
          'x-file-password': options.pwd || 'null',
          'x-file-chunkindex': String(index),
          'x-file-totalchunks': String(totalChunks),
          'x-file-uploadid': encodeURIComponent(uploadId),
          'x-file-sizeall': String(total),
          'x-file-dicid': options.dic || '/',
          'x-file-hide-in-space': options.hideInSpace ? '1' : '0'
        }, headersBase),
        body: chunk
      });
      var data = await readJson(response);
      if (!data.success) {
        return { success: false, message: errorMessage(data, '上传失败，请重试。'), mode: 'proxy' };
      }
      reportProgress(options, end, total);
    }
    return { success: true, message: '上传成功', mode: 'proxy' };
  }

  /**
   * 上传文件：优先 DPTL 直传，服务端返回本地存储（mode=proxy）时回退代理分片。
   * @param {File|Blob} file 需带 name/size
   * @param {{dic?:string,pwd?:string,onProgress?:Function,progressBar?:Element|string}} options
   * @returns {Promise<{success:boolean,message:string,mode?:string}>}
   */
  async function upload(file, options) {
    options = options || {};
    if (!file || !file.size) {
      return { success: false, message: '空文件无法上传' };
    }
    if (!uploadToken()) {
      return { success: false, message: '登录状态已失效，请重新登录。' };
    }
    reportProgress(options, 0, file.size);
    var cancelled = function (err) { return !!(err && (err.name === 'AbortError' || /取消/.test(String(err.message || '')))); };
    var direct;
    try {
      direct = await directUpload(file, options);
    } catch (err) {
      return { success: false, cancelled: cancelled(err), message: err && err.message ? err.message : '上传失败，请重试。' };
    }
    if (direct && direct.fallbackProxy) {
      try {
        return await proxyUpload(file, options);
      } catch (err) {
        return { success: false, cancelled: cancelled(err), message: err && err.message ? err.message : '上传失败，请重试。' };
      }
    }
    return direct;
  }

  // ---------------- 下载 ----------------

  async function proxyDownload(url, options) {
    options = options || {};
    var response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
    var contentType = (response.headers.get('content-type') || '').toLowerCase();
    if (contentType.indexOf('application/json') !== -1) {
      var errJson = await response.json().catch(function () { return {}; });
      throw new Error(errorMessage(errJson, '下载失败或链接已失效'));
    }
    if (!response.ok || contentType.indexOf('text/html') !== -1) {
      throw new Error('下载失败或链接已失效');
    }
    var total = parseInt(response.headers.get('content-length') || '0', 10) || Number(options.size || 0) || 0;
    var chunks = [];
    var received = 0;
    if (response.body && response.body.getReader) {
      var reader = response.body.getReader();
      while (true) {
        var step = await reader.read();
        if (step.done) break;
        chunks.push(step.value);
        received += step.value.length;
        reportProgress(options, received, total || received);
      }
    } else {
      var buf = await response.arrayBuffer();
      chunks.push(buf);
      received = buf.byteLength;
      reportProgress(options, received, total || received);
    }
    saveBlob(new Blob(chunks, { type: 'application/octet-stream' }), options.name || 'download');
    reportProgress(options, total || received, total || received);
    return { mode: 'proxy', bytes: received, size: total || received };
  }

  function leaseQuery(options, ticket, offset) {
    var params = new URLSearchParams();
    if (ticket) {
      params.set('ticket', ticket);
    } else {
      if (options.share) {
        params.set('share', options.share);
        if (options.file) params.set('file', options.file);
      } else {
        params.set('id', options.id || '');
      }
      if (options.pwd) params.set('pwd', options.pwd);
    }
    params.set('offset', String(offset));
    return params.toString();
  }

  /**
   * 租约下载：循环向 /files/lease.php 申请租约并直连对象存储按 Range 取分片。
   * 后端返回 mode=proxy（本地存储）时：
   *  - navigateOnProxy=true：直接跳转代理地址（适合分享链接，保留原生下载体验）
   *  - 否则通过 fetch 流式读取并保存（保留进度条）
   * @param {{id?:string,share?:string,file?:string,pwd?:string,name?:string,size?:number,
   *          fallbackUrl?:string,navigateOnProxy?:boolean,onProgress?:Function,progressBar?:Element|string}} options
   */
  async function download(options) {
    options = options || {};
    var ticket = '';
    var offset = 0;
    var total = Number(options.size || 0) || 0;
    var received = 0;
    var chunks = [];
    var guard = 0;
    // 多匙接入（K-08）：允许直接消费 MultiKey.authenticate 返回的租约首包，协议与后续续租不变。
    var firstPacket = options.leaseFirst || null;
    while (true) {
      if (++guard > 20000) {
        throw new Error('下载异常，请重试。');
      }
      var data;
      if (firstPacket) {
        data = firstPacket;
        firstPacket = null;
      } else {
        var response = await fetch('/files/lease.php?' + leaseQuery(options, ticket, offset), {
          method: 'GET',
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { 'Accept': 'application/json' }
        });
        data = await readJson(response);
      }
      if (!data || !data.success) {
        throw new Error(errorMessage(data, '下载失败，请重试。'));
      }
      if (data.mode === 'proxy') {
        var proxyUrl = data.download_url || options.fallbackUrl;
        if (!proxyUrl) throw new Error('暂不支持下载该文件');
        if (options.navigateOnProxy) {
          global.location.href = proxyUrl;
          return { mode: 'proxy', navigated: true };
        }
        return proxyDownload(proxyUrl, options);
      }
      if (data.ticket) ticket = String(data.ticket);
      if (data.size) total = Number(data.size);
      var leases = Array.isArray(data.leases) ? data.leases : [];
      if (!leases.length) {
        if (data.eof || offset >= (Number(data.size) || 0)) break;
        var waitMs = Math.max(10, Number(data.wait_ms || 100));
        await sleep(waitMs);
        continue;
      }
      var lease = leases[0];
      var partResp = await fetch(String(lease.url), {
        method: 'GET',
        mode: 'cors',
        credentials: 'omit',
        cache: 'no-store',
        headers: { 'Range': String(lease.range) }
      });
      if (partResp.status !== 206 && partResp.status !== 200) {
        throw new Error('下载失败，请重试。');
      }
      var partBuf = await partResp.arrayBuffer();
      var expected = Number(lease.bytes || 0);
      if (expected > 0 && partBuf.byteLength !== expected) {
        throw new Error('下载内容不完整，请重试。');
      }
      chunks.push(partBuf);
      received += partBuf.byteLength;
      offset = Number(lease.end) + 1;
      reportProgress(options, received, total || received);
      if (data.eof || (data.size && offset >= Number(data.size))) break;
    }
    if (!chunks.length) {
      throw new Error('下载内容为空');
    }
    saveBlob(new Blob(chunks, { type: 'application/octet-stream' }), options.name || 'download');
    reportProgress(options, total || received, total || received);
    return { mode: 'lease', bytes: received, size: total || received };
  }

  // ---------------- 分享链接锚点自动接管 ----------------

  function toast(message, type) {
    if (global.UI && typeof global.UI.toast === 'function') {
      global.UI.toast(message, type || 'error');
    } else if (global.console) {
      global.console.warn(message);
    }
  }

  function bindLeaseAnchors() {
    document.addEventListener('click', function (event) {
      var anchor = event.target && event.target.closest ? event.target.closest('[data-lease-download]') : null;
      if (!anchor) return;
      event.preventDefault();
      if (anchor.getAttribute('data-busy') === '1') return;
      var options = {
        share: anchor.getAttribute('data-lease-share') || '',
        file: anchor.getAttribute('data-lease-file') || '',
        id: anchor.getAttribute('data-lease-id') || '',
        name: anchor.getAttribute('data-lease-name') || '',
        size: Number(anchor.getAttribute('data-lease-size') || '0'),
        fallbackUrl: anchor.getAttribute('href') || '',
        navigateOnProxy: true
      };
      var originalText = anchor.textContent;
      anchor.setAttribute('data-busy', '1');
      anchor.textContent = '准备下载…';
      var notice = global.UI && typeof global.UI.downloadNotice === 'function'
        ? global.UI.downloadNotice({ name: options.name || '文件', onRetry: function () { anchor.click(); } })
        : null;
      download(options).then(function (result) {
        if (!result || !result.navigated) {
          if (notice) notice.done(); else toast('下载完成', 'success');
        }
      }).catch(function (error) {
        if (notice) notice.failed(); else toast('下载失败，请稍后重试。', 'error');
      }).then(function () {
        anchor.removeAttribute('data-busy');
        anchor.textContent = originalText;
      });
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bindLeaseAnchors);
  else bindLeaseAnchors();

  global.CSDTransfer = {
    upload: upload,
    download: download,
    uploadDirect: directUpload,
    uploadProxy: proxyUpload,
    proxyDownload: proxyDownload
  };
})(window);
