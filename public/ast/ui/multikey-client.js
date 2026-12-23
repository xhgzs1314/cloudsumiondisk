/* 多匙（MultiKey）V1 浏览器端 SDK（K-08，MK-SPEC §5.7）
 *
 * 暴露 window.MultiKey:
 *   MultiKey.authenticate({ f, ch, cert, sk_c, pk_a, pwd?, csrfToken?, baseUrl? })
 *     1) GET  /files/mk-challenge.php?f&ch&pk_c 取 challenge + 独立见证签发的 B_token
 *     2) 现场算 S / cert_id / feat，用渠道私钥 sk_c 对互谓 transcript 签 proof
 *     3) POST /files/mk-auth.php 一次认证，返回与现有租约首包同构的结果
 *   MultiKey.download(options)
 *     authenticate 后把租约首包交给既有 CSDTransfer.download({leaseFirst}) 完成下载。
 *
 * 说明：
 *  - A 半算法族 / feat / S / cert_id 均为公开可推导，不构成安全边界；
 *  - 真正阻止离线伪造的是 A/B 双根分离与 B 半现场一次性票据（sk_B 永不下发到浏览器）；
 *  - 本 SDK 只持有渠道 sk_c，不包含 sk_A / sk_B，也不做任何本地兜底签发；
 *  - 使用 WebCrypto（需 https 或 localhost 安全上下文）与纯 JS Ed25519 签名（BigInt）。
 */
(function (global) {
  'use strict';

  var te = new TextEncoder();

  function utf8(str) {
    return te.encode(String(str));
  }

  function concat() {
    var total = 0;
    var i;
    for (i = 0; i < arguments.length; i++) total += arguments[i].length;
    var out = new Uint8Array(total);
    var offset = 0;
    for (i = 0; i < arguments.length; i++) {
      out.set(arguments[i], offset);
      offset += arguments[i].length;
    }
    return out;
  }

  function hex(bytes) {
    var s = '';
    for (var i = 0; i < bytes.length; i++) {
      s += bytes[i].toString(16).padStart(2, '0');
    }
    return s;
  }

  function b64urlEncode(bytes) {
    var bin = '';
    for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
  }

  function b64urlDecode(str) {
    var s = String(str || '').trim();
    if (!/^[A-Za-z0-9_-]*$/.test(s)) throw new Error('非法的 base64url 编码');
    s = s.replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4 !== 0) s += '=';
    var bin = atob(s);
    var out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  }

  function requireSubtle() {
    if (!global.crypto || !global.crypto.subtle) {
      throw new Error('当前环境不支持 WebCrypto，请通过 HTTPS 或 localhost 访问');
    }
    return global.crypto.subtle;
  }

  async function sha256(bytes) {
    var digest = await requireSubtle().digest('SHA-256', bytes);
    return new Uint8Array(digest);
  }

  async function sha512(bytes) {
    var digest = await requireSubtle().digest('SHA-512', bytes);
    return new Uint8Array(digest);
  }

  async function hmacSha256(keyBytes, dataBytes) {
    var subtle = requireSubtle();
    var key = await subtle.importKey('raw', keyBytes, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    var sig = await subtle.sign('HMAC', key, dataBytes);
    return new Uint8Array(sig);
  }

  function sortValue(value) {
    if (Array.isArray(value)) return value.map(sortValue);
    if (value && typeof value === 'object') {
      var out = {};
      Object.keys(value).sort().forEach(function (k) {
        out[k] = sortValue(value[k]);
      });
      return out;
    }
    return value;
  }

  function canonical(value) {
    return JSON.stringify(sortValue(value));
  }

  function u32be(bytes, offset) {
    return (((bytes[offset] << 24) | (bytes[offset + 1] << 16) | (bytes[offset + 2] << 8) | bytes[offset + 3]) >>> 0);
  }

  function u16be(bytes, offset) {
    return ((bytes[offset] << 8) | bytes[offset + 1]) >>> 0;
  }

  /** A 半公开算法族特征函数（与 PHP MultiKeyCrypto::feature 逐字节一致）。 */
  async function feature(scheme, algo, n, pkARaw, ch, ts) {
    var mod = Math.max(1, Number(algo.offsetModulus) || 1);
    var stride = Math.max(1, Number(algo.offsetStride) || 1);
    var rounds = Math.min(4, Math.max(1, Number(algo.complexity) || 1));
    scheme = ((Number(scheme) % 4) + 4) % 4;
    var base = 'csd-mk-v1-feat|' + scheme + '|' + ch + '|' + n + '|' + ts
      + '|' + mod + '|' + stride + '|' + rounds;
    var state;
    if (scheme === 0) {
      state = await hmacSha256(pkARaw, utf8(base));
    } else if (scheme === 1) {
      var h1 = await hmacSha256(pkARaw, utf8(base));
      var off1 = u32be(h1, 0) % mod;
      state = await hmacSha256(pkARaw, utf8(base + '|off=' + off1));
    } else if (scheme === 2) {
      var h2 = await hmacSha256(pkARaw, utf8(n + '|' + base));
      var off2 = u16be(h2, 0) % mod;
      state = await hmacSha256(h2, utf8('stride=' + stride + '|off=' + off2));
    } else {
      var h3 = await hmacSha256(pkARaw, utf8(base + '|s=' + stride));
      var off3 = u32be(h3, 0) % mod;
      state = await hmacSha256(pkARaw, utf8(base + '|off=' + off3));
    }
    for (var i = 0; i < rounds; i++) {
      state = await hmacSha256(pkARaw, state);
    }
    return hex(state);
  }

  // ---------------- Ed25519（纯 JS BigInt，V1 仅签名，不含验签） ----------------
  var P = (1n << 255n) - 19n;
  var L = (1n << 252n) + 27742317777372353535851937790883648493n;

  function mod(a) {
    var r = a % P;
    return r >= 0n ? r : r + P;
  }

  function modPow(base, exp, modn) {
    var b = ((base % modn) + modn) % modn;
    var e = exp;
    var result = 1n;
    while (e > 0n) {
      if (e & 1n) result = (result * b) % modn;
      b = (b * b) % modn;
      e >>= 1n;
    }
    return result;
  }

  function inv(a) {
    return modPow(a, P - 2n, P);
  }

  var D = mod(-121665n * inv(121666n));
  var I = modPow(2n, (P - 1n) / 4n, P);

  function recoverX(y, sign) {
    var y2 = mod(y * y);
    var x2 = mod(mod(y2 - 1n) * inv(mod(D * y2 + 1n)));
    var x = modPow(x2, (P + 3n) / 8n, P);
    if (mod(x * x - x2) !== 0n) {
      x = mod(x * I);
    }
    if (Number(x & 1n) !== (sign ? 1 : 0)) {
      x = mod(-x);
    }
    return x;
  }

  var GY = mod(4n * inv(5n));
  var GX = recoverX(GY, 0);
  var BASE = [GX, GY, 1n, mod(GX * GY)];
  var IDENTITY = [0n, 1n, 1n, 0n];

  function pointAdd(p, q) {
    var A = mod((p[1] - p[0]) * (q[1] - q[0]));
    var B = mod((p[1] + p[0]) * (q[1] + q[0]));
    var C = mod(2n * p[3] * q[3] * D);
    var Dd = mod(2n * p[2] * q[2]);
    var E = mod(B - A);
    var F = mod(Dd - C);
    var G = mod(Dd + C);
    var H = mod(B + A);
    return [mod(E * F), mod(G * H), mod(F * G), mod(E * H)];
  }

  function scalarMult(k, point) {
    var result = IDENTITY;
    var addend = point;
    var scalar = k;
    while (scalar > 0n) {
      if (scalar & 1n) result = pointAdd(result, addend);
      addend = pointAdd(addend, addend);
      scalar >>= 1n;
    }
    return result;
  }

  function pointCompress(point) {
    var zInv = inv(point[2]);
    var x = mod(point[0] * zInv);
    var y = mod(point[1] * zInv);
    var bytes = new Uint8Array(32);
    var yy = y;
    for (var i = 0; i < 32; i++) {
      bytes[i] = Number(yy & 0xffn);
      yy >>= 8n;
    }
    if (Number(x & 1n)) bytes[31] |= 0x80;
    return bytes;
  }

  function leToBig(bytes) {
    var n = 0n;
    for (var i = bytes.length - 1; i >= 0; i--) {
      n = (n << 8n) | BigInt(bytes[i]);
    }
    return n;
  }

  function bigToLE32(n) {
    var bytes = new Uint8Array(32);
    var v = n;
    for (var i = 0; i < 32; i++) {
      bytes[i] = Number(v & 0xffn);
      v >>= 8n;
    }
    return bytes;
  }

  function clampScalar(seed32) {
    var a = new Uint8Array(seed32);
    a[0] &= 248;
    a[31] &= 127;
    a[31] |= 64;
    return leToBig(a);
  }

  async function ed25519Sign(messageBytes, skRaw) {
    if (!(skRaw instanceof Uint8Array) || (skRaw.length !== 64 && skRaw.length !== 32)) {
      throw new Error('渠道私钥 sk_c 格式不正确');
    }
    var seed = skRaw.slice(0, 32);
    var h = await sha512(seed);
    var a = clampScalar(h.slice(0, 32));
    var pk = skRaw.length === 64 ? skRaw.slice(32, 64) : pointCompress(scalarMult(a, BASE));
    var prefix = h.slice(32, 64);
    var r = leToBig(await sha512(concat(prefix, messageBytes))) % L;
    var R = pointCompress(scalarMult(r, BASE));
    var k = leToBig(await sha512(concat(concat(R, pk), messageBytes))) % L;
    var S = (r + k * a) % L;
    return concat(R, bigToLE32(S));
  }

  var MSG_FALLBACK = '接入验证失败，请稍后重试。';
  var MSG_NETWORK = '网络异常，请稍后重试。';
  var MSG_INCOMPLETE = '接入参数不完整';
  var MSG_BAD_FORMAT = '接入参数格式不正确';
  var MSG_PK_MISMATCH = '接入配置与文件策略不一致，请刷新接入配置后重试。';

  async function readJson(response) {
    try {
      return await response.json();
    } catch (e) {
      return { success: false, message: '' };
    }
  }

  function makeError(message, status, code, retryable) {
    var err = new Error(message);
    err.status = status || 0;
    err.code = code || 'unknown';
    err.retryable = !!retryable;
    return err;
  }

  function errorFromResponse(status, data) {
    var message = (data && typeof data.message === 'string' && data.message) ? data.message : MSG_FALLBACK;
    if (status === 409) return makeError(message, status, 'expired', true);
    if (status === 429) return makeError(message, status, 'rate_limited', true);
    if (status === 503) return makeError(message, status, 'service_unavailable', true);
    if (status === 403) return makeError(message, status, 'unavailable', false);
    if (status === 401) return makeError(message, status, 'invalid', false);
    if (status >= 500) return makeError(message, status, 'server_error', true);
    return makeError(message, status, 'failed', false);
  }

  function sameBytes(a, b) {
    if (!(a instanceof Uint8Array) || !(b instanceof Uint8Array) || a.length !== b.length) return false;
    for (var i = 0; i < a.length; i++) {
      if (a[i] !== b[i]) return false;
    }
    return true;
  }

  function csrfFromPage() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? String(meta.getAttribute('content') || '') : '';
  }

  async function fetchChallenge(baseUrl, f, ch, pkCB64) {
    var response;
    try {
      response = await fetch(
        baseUrl + '/files/mk-challenge.php?f=' + encodeURIComponent(f)
        + '&ch=' + encodeURIComponent(ch) + '&pk_c=' + encodeURIComponent(pkCB64),
        { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } }
      );
    } catch (e) {
      throw makeError(MSG_NETWORK, 0, 'network', true);
    }
    var data = await readJson(response);
    if (!response.ok || !data || !data.success) {
      throw errorFromResponse(response.status, data);
    }
    return data;
  }

  async function authenticateOnce(options, pkAOptionRaw, localStartSec) {
    var baseUrl = options.baseUrl ? String(options.baseUrl).replace(/\/+$/, '') : '';
    var f = String(options.f || '');
    var ch = String(options.ch || '');
    var cert;
    try {
      cert = typeof options.cert === 'string' ? JSON.parse(options.cert) : options.cert;
    } catch (e) {
      throw makeError(MSG_BAD_FORMAT, 0, 'config', false);
    }
    var skc = String(options.sk_c || '');
    if (!f || !ch || !cert || typeof cert !== 'object' || !skc) {
      throw makeError(MSG_INCOMPLETE, 0, 'config', false);
    }
    var pkCB64 = String(cert.pk_c || '');
    var pkCOk = false;
    try {
      var pkCRaw = b64urlDecode(pkCB64);
      pkCOk = pkCRaw.length === 32;
    } catch (e) {
      pkCOk = false;
    }
    if (!pkCOk) throw makeError(MSG_BAD_FORMAT, 0, 'config', false);
    var skRaw;
    try {
      skRaw = b64urlDecode(skc);
    } catch (e) {
      throw makeError(MSG_BAD_FORMAT, 0, 'config', false);
    }
    if (skRaw.length !== 64 && skRaw.length !== 32) {
      throw makeError(MSG_BAD_FORMAT, 0, 'config', false);
    }

    var challengeData = await fetchChallenge(baseUrl, f, ch, pkCB64);
    var n = String(challengeData.challenge || '');
    var S = String(challengeData.S || '');
    var bToken = challengeData.B_token;
    if (!n || !S || !challengeData.pk_a || !bToken || typeof bToken !== 'object' || !bToken.file_id) {
      throw makeError(MSG_FALLBACK, 0, 'invalid_response', false);
    }
    var pkARaw;
    try {
      pkARaw = b64urlDecode(String(challengeData.pk_a));
    } catch (e) {
      throw makeError(MSG_FALLBACK, 0, 'invalid_response', false);
    }
    if (pkARaw.length !== 32) throw makeError(MSG_FALLBACK, 0, 'invalid_response', false);
    if (pkAOptionRaw !== null && !sameBytes(pkARaw, pkAOptionRaw)) {
      throw makeError(MSG_PK_MISMATCH, 0, 'pk_mismatch', false);
    }
    var fileId = String(bToken.file_id);
    var expectedS = hex(await sha256(utf8(fileId + '|' + ch + '|' + n + '|' + pkCB64)));
    if (expectedS !== S) throw makeError(MSG_FALLBACK, 0, 'invalid_response', false);
    var certId = hex(await sha256(utf8(canonical(cert))));
    var nowSec = Math.floor(Date.now() / 1000);
    var serverTime = Number(challengeData.server_time);
    var ts = (Number.isFinite(serverTime) && serverTime > 0)
      ? Math.floor(serverTime) + Math.max(0, nowSec - localStartSec)
      : nowSec;
    var algo = challengeData.algo || {};
    var feat = await feature(Number(algo.featureScheme), algo, n, pkARaw, ch, ts);
    var proof = {
      n: n,
      kid_a: String(challengeData.kid_a || ''),
      kid_b: String(challengeData.kid_b || ''),
      file_id: fileId,
      ch: ch,
      S: S,
      cert_id: certId,
      ts: ts,
      feat: feat
    };
    var sig = await ed25519Sign(utf8(canonical(proof)), skRaw);
    proof.sig = b64urlEncode(sig);

    var body = { f: f, ch: ch, challenge: n, B_token: bToken, cert: cert, proof: proof };
    if (options.pwd !== undefined && options.pwd !== null && String(options.pwd) !== '') {
      body.pwd = String(options.pwd);
    }
    var authResp;
    try {
      authResp = await fetch(baseUrl + '/files/mk-auth.php', {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-Token': options.csrfToken || csrfFromPage()
        },
        body: JSON.stringify(body)
      });
    } catch (e) {
      throw makeError(MSG_NETWORK, 0, 'network', true);
    }
    var authData = await readJson(authResp);
    if (!authResp.ok || !authData || !authData.success) {
      throw errorFromResponse(authResp.status, authData);
    }
    return authData;
  }

  async function authenticate(options) {
    options = options || {};
    var maxAttempts = 2;
    if (options.maxAttempts !== undefined && options.maxAttempts !== null) {
      var parsed = Math.floor(Number(options.maxAttempts));
      if (Number.isFinite(parsed)) maxAttempts = Math.min(3, Math.max(1, parsed));
    }
    var pkAOptionRaw = null;
    if (options.pk_a !== undefined && options.pk_a !== null && String(options.pk_a) !== '') {
      try {
        pkAOptionRaw = b64urlDecode(String(options.pk_a));
      } catch (e) {
        throw makeError(MSG_BAD_FORMAT, 0, 'config', false);
      }
      if (pkAOptionRaw.length !== 32) throw makeError(MSG_BAD_FORMAT, 0, 'config', false);
    }
    var localStartSec = Math.floor(Date.now() / 1000);
    var lastError = null;
    for (var attempt = 1; attempt <= maxAttempts; attempt++) {
      try {
        return await authenticateOnce(options, pkAOptionRaw, localStartSec);
      } catch (e) {
        lastError = e;
        if (e && e.code === 'expired' && attempt < maxAttempts) {
          localStartSec = Math.floor(Date.now() / 1000);
          continue;
        }
        throw e;
      }
    }
    throw lastError || makeError(MSG_FALLBACK, 0, 'unknown', false);
  }

  async function download(options) {
    options = options || {};
    var leaseFirst = await authenticate(options);
    if (global.CSDTransfer && typeof global.CSDTransfer.download === 'function') {
      return global.CSDTransfer.download(Object.assign({}, options, {
        leaseFirst: leaseFirst,
        name: leaseFirst.name || options.name || 'download',
        size: Number(leaseFirst.size || options.size || 0)
      }));
    }
    return leaseFirst;
  }

  global.MultiKey = {
    authenticate: authenticate,
    download: download,
    feature: feature,
    canonical: canonical,
    version: '1.1.0',
    _internals: {
      sha256Hex: async function (text) { return hex(await sha256(utf8(text))); },
      b64urlEncode: b64urlEncode,
      b64urlDecode: b64urlDecode,
      ed25519Sign: ed25519Sign,
      errorFromResponse: errorFromResponse
    }
  };
})(window);
