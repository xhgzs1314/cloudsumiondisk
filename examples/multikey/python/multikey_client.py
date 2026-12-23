#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""多匙（MultiKey V1）Python 客户端示例。

依赖：Python 3.8+ 与 cryptography（Ed25519）；其余均为标准库。
功能：
  python multikey_client.py channel
  python multikey_client.py cert --sk-a ... --pk-a ... --pk-c ... --channel ... --file ...
  python multikey_client.py auth --base https://host --f ENC_ID --channel ... --cert cert.json --sk-c ... [--out FILE]

示例完整实现：base64url、canonical JSON、kid/algo/S/cert_id/feat 公开派生、
A_attest 离线签发、challenge → 现场合成 proof → mk-auth 一次认证、
按既有租约协议下载（含 409 过期重试、服务端时间校准与结构化错误）。
"""
import argparse
import base64
import hashlib
import hmac
import http.cookiejar
import json
import re
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

try:
    from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
    from cryptography.hazmat.primitives.serialization import Encoding, PublicFormat
except ImportError:  # pragma: no cover
    sys.stderr.write("缺少依赖 cryptography：请先执行 pip install cryptography\n")
    sys.exit(2)


# ---------------- 编码与 canonical JSON ----------------

def b64url_encode(raw: bytes) -> str:
    return base64.urlsafe_b64encode(raw).rstrip(b"=").decode("ascii")


def b64url_decode(text: str) -> bytes:
    text = str(text or "").strip()
    if not text or re.search(r"[^A-Za-z0-9_-]", text):
        raise ValueError("非法的 base64url 编码")
    padded = text + "=" * ((4 - len(text) % 4) % 4)
    return base64.urlsafe_b64decode(padded.encode("ascii"))


def canonical_json(value) -> str:
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"), sort_keys=True)


def canonical_bytes(value) -> bytes:
    return canonical_json(value).encode("utf-8")


def sha256_hex(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def hmac_sha256(key: bytes, data: bytes) -> bytes:
    return hmac.new(key, data, hashlib.sha256).digest()


def utf8(text: str) -> bytes:
    return str(text).encode("utf-8")


# ---------------- 公开派生规则 ----------------

def kid_of(pk_raw: bytes, domain: str) -> str:
    tag = "B" if str(domain).upper() == "B" else "A"
    return sha256_hex(utf8("csd-mk-v1-kid" + tag + "|") + pk_raw)[:8]


def derive_algo(pk_a_raw: bytes, file_id: str, kid_a: str) -> dict:
    seed = hmac_sha256(pk_a_raw, utf8("csd-mk-v1-algo|" + file_id + "|" + kid_a))
    u16 = (seed[1] << 8) | seed[2]
    return {
        "featureScheme": seed[0] % 4,
        "offsetModulus": 31 + (u16 % 97),
        "offsetStride": 1 + (u16 % 13),
        "complexity": (seed[3] % 4) + 1,
        "family": seed[4:8].hex(),
        "rule_bits": seed[8:16].hex(),
    }


def session_digest(file_id: str, ch: str, nonce: str, pk_c_b64: str) -> str:
    return sha256_hex(utf8(file_id + "|" + ch + "|" + nonce + "|" + pk_c_b64))


def cert_id_of(cert: dict) -> str:
    return sha256_hex(canonical_bytes(cert))


def feature(scheme: int, algo: dict, nonce: str, pk_a_raw: bytes, ch: str, ts: int) -> str:
    mod = max(1, int(algo.get("offsetModulus", 1)))
    stride = max(1, int(algo.get("offsetStride", 1)))
    rounds = max(1, min(4, int(algo.get("complexity", 1))))
    scheme = int(scheme) % 4
    base = f"csd-mk-v1-feat|{scheme}|{ch}|{nonce}|{ts}|{mod}|{stride}|{rounds}".encode("utf-8")
    if scheme == 0:
        state = hmac_sha256(pk_a_raw, base)
    elif scheme == 1:
        h = hmac_sha256(pk_a_raw, base)
        off = int.from_bytes(h[:4], "big") % mod
        state = hmac_sha256(pk_a_raw, base + f"|off={off}".encode("ascii"))
    elif scheme == 2:
        h = hmac_sha256(pk_a_raw, utf8(nonce) + b"|" + base)
        off = int.from_bytes(h[:2], "big") % mod
        state = hmac_sha256(h, f"stride={stride}|off={off}".encode("ascii"))
    else:
        h = hmac_sha256(pk_a_raw, base + f"|s={stride}".encode("ascii"))
        off = int.from_bytes(h[:4], "big") % mod
        state = hmac_sha256(pk_a_raw, base + f"|off={off}".encode("ascii"))
    for _ in range(rounds):
        state = hmac_sha256(pk_a_raw, state)
    return state.hex()


# ---------------- Ed25519 密钥与签名 ----------------

def load_signing_key(sk_b64: str) -> Ed25519PrivateKey:
    raw = b64url_decode(sk_b64)
    if len(raw) == 64:
        seed = raw[:32]
        pk_expected = raw[32:64]
        key = Ed25519PrivateKey.from_private_bytes(seed)
        pk_actual = key.public_key().public_bytes(Encoding.Raw, PublicFormat.Raw)
        if pk_actual != pk_expected:
            raise ValueError("私钥后半段公钥与种子不匹配")
        return key
    if len(raw) == 32:
        return Ed25519PrivateKey.from_private_bytes(raw)
    raise ValueError("Ed25519 私钥长度必须为 32 或 64 字节")


def public_raw(key: Ed25519PrivateKey) -> bytes:
    return key.public_key().public_bytes(Encoding.Raw, PublicFormat.Raw)


def generate_channel_keypair() -> dict:
    key = Ed25519PrivateKey.generate()
    seed = key.private_bytes_raw()
    pk = public_raw(key)
    return {"pk_c": b64url_encode(pk), "sk_c": b64url_encode(seed + pk)}


def issue_cert(args) -> dict:
    sk_a = load_signing_key(args.sk_a)
    pk_a_raw = b64url_decode(args.pk_a)
    if len(pk_a_raw) != 32:
        raise ValueError("--pk-a 必须为 32 字节 Ed25519 公钥")
    if public_raw(sk_a) != pk_a_raw:
        raise ValueError("--pk-a 与 --sk-a 不匹配")
    pk_c_raw = b64url_decode(args.pk_c)
    if len(pk_c_raw) != 32:
        raise ValueError("--pk-c 必须为 32 字节 Ed25519 公钥")
    if len(args.channel.encode("utf-8")) > 128:
        raise ValueError("渠道标识过长")
    kid_a = kid_of(pk_a_raw, "A")
    algo = derive_algo(pk_a_raw, args.file, kid_a)
    now = int(time.time())
    nbf = args.nbf if args.nbf else now
    exp = args.exp if args.exp else nbf + max(1, args.days) * 86400
    if exp <= nbf:
        raise ValueError("exp 必须大于 nbf")
    caveats = {"file_id": args.file, "max_bytes": max(0, args.max_bytes)}
    if args.weak_ip:
        weak_ip = args.weak_ip.lower()
        if not re.fullmatch(r"[0-9a-f]{8}", weak_ip):
            raise ValueError("--weak-ip 必须为 8 位十六进制")
        caveats["weak_ip"] = weak_ip
    if args.weak_ua:
        weak_ua = args.weak_ua.lower()
        if not re.fullmatch(r"[0-9a-f]{8}", weak_ua):
            raise ValueError("--weak-ua 必须为 8 位十六进制")
        caveats["weak_ua"] = weak_ua
    cert = {
        "v": 1,
        "pol_a": kid_a,
        "ch": args.channel,
        "pk_c": b64url_encode(pk_c_raw),
        "cap": ["download"],
        "rule_bits": algo["rule_bits"],
        "nbf": int(nbf),
        "exp": int(exp),
        "caveats": caveats,
    }
    sig = sk_a.sign(canonical_bytes(cert))
    cert["sig_a"] = b64url_encode(sig)
    return cert


# ---------------- HTTP 会话与请求 ----------------

class MkError(Exception):
    def __init__(self, message: str, status: int = 0, code: str = "failed", retryable: bool = False):
        super().__init__(message)
        self.status = int(status)
        self.code = code
        self.retryable = bool(retryable)


def error_from_response(status: int, data: dict) -> MkError:
    message = data.get("message") if isinstance(data, dict) and isinstance(data.get("message"), str) and data.get("message") else "接入验证失败，请稍后重试。"
    if status == 409:
        return MkError(message, status, "expired", True)
    if status == 429:
        return MkError(message, status, "rate_limited", True)
    if status == 503:
        return MkError(message, status, "service_unavailable", True)
    if status == 403:
        return MkError(message, status, "unavailable", False)
    if status == 401:
        return MkError(message, status, "invalid", False)
    if status >= 500:
        return MkError(message, status, "server_error", True)
    return MkError(message, status, "failed", False)


class HttpClient:
    def __init__(self, base: str, ca_bundle: str = ""):
        self.base = base.rstrip("/")
        self.cookies = http.cookiejar.CookieJar()
        ctx = ssl.create_default_context(cafile=ca_bundle) if ca_bundle else ssl.create_default_context()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cookies),
            urllib.request.HTTPSHandler(context=ctx),
        )
        self.csrf = ""

    def raw_request(self, method: str, url: str, headers=None, body: bytes = None, timeout: float = 30.0):
        req = urllib.request.Request(url, data=body, method=method)
        for key, value in (headers or {}).items():
            req.add_header(key, value)
        try:
            with self.opener.open(req, timeout=timeout) as resp:
                return resp.status, dict(resp.headers.items()), resp.read()
        except urllib.error.HTTPError as exc:
            return exc.code, dict(exc.headers.items()), exc.read()
        except urllib.error.URLError as exc:
            raise MkError("网络异常，请稍后重试。", 0, "network", True) from exc

    def request_json(self, method: str, path_or_url: str, query=None, payload=None, with_csrf: bool = False, timeout: float = 30.0):
        url = path_or_url if path_or_url.startswith("http") else self.base + path_or_url
        if query:
            url += ("&" if "?" in url else "?") + urllib.parse.urlencode(query)
        headers = {"Accept": "application/json"}
        body = None
        if payload is not None:
            headers["Content-Type"] = "application/json"
            body = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        if with_csrf:
            headers["X-CSRF-Token"] = self.csrf
        try:
            status, _resp_headers, raw = self.raw_request(method, url, headers=headers, body=body, timeout=timeout)
        except MkError:
            raise
        try:
            data = json.loads(raw.decode("utf-8")) if raw else {}
        except Exception:
            data = {}
        if not isinstance(data, dict):
            data = {}
        return status, data

    def get_bytes(self, url: str, headers=None, timeout: float = 60.0):
        status, _h, raw = self.raw_request("GET", url, headers=headers, timeout=timeout)
        return status, raw

    def bootstrap_csrf(self):
        """获取同源匿名会话 Cookie 与 CSRF 令牌（用于 mk-auth 的 CSRF 校验）。"""
        status, _headers, raw = self.raw_request(
            "GET", self.base + "/console/login.php",
            headers={"Accept": "text/html"}, timeout=30.0,
        )
        if status != 200:
            raise MkError("无法建立请求会话，请稍后重试。", status, "session", True)
        html = raw.decode("utf-8", errors="replace")
        token = ""
        idx = html.find('name="csrf_token"')
        if idx >= 0:
            tail = html[idx:idx + 400]
            m = re.search(r'value="([0-9a-f]+)"', tail)
            if m:
                token = m.group(1)
        if not token:
            raise MkError("无法获取会话校验令牌，请稍后重试。", 0, "session", True)
        self.csrf = token


# ---------------- 认证与下载 ----------------

def authenticate_once(http: HttpClient, f: str, ch: str, cert: dict, sk_c: str, pwd: str, pk_a_option: str, local_start: float) -> dict:
    pk_c_b64 = str(cert.get("pk_c") or "")
    pk_c_raw = b64url_decode(pk_c_b64)
    if len(pk_c_raw) != 32:
        raise MkError("接入参数格式不正确", 0, "config", False)
    status, challenge = http.request_json("GET", "/files/mk-challenge.php", query={"f": f, "ch": ch, "pk_c": pk_c_b64})
    if status != 200 or not challenge.get("success"):
        raise error_from_response(status, challenge)
    nonce = str(challenge.get("challenge") or "")
    server_s = str(challenge.get("S") or "")
    b_token = challenge.get("B_token") or {}
    pk_a_b64 = str(challenge.get("pk_a") or "")
    if not nonce or not server_s or not pk_a_b64 or not isinstance(b_token, dict) or not b_token.get("file_id"):
        raise MkError("接入验证失败，请稍后重试。", 0, "invalid_response", False)
    pk_a_raw = b64url_decode(pk_a_b64)
    if len(pk_a_raw) != 32:
        raise MkError("接入验证失败，请稍后重试。", 0, "invalid_response", False)
    if pk_a_option and b64url_decode(pk_a_option) != pk_a_raw:
        raise MkError("接入配置与文件策略不一致，请刷新接入配置后重试。", 0, "pk_mismatch", False)
    file_id = str(b_token["file_id"])
    expected_s = session_digest(file_id, ch, nonce, pk_c_b64)
    if expected_s != server_s:
        raise MkError("接入验证失败，请稍后重试。", 0, "invalid_response", False)
    now = time.time()
    server_time = challenge.get("server_time")
    if isinstance(server_time, (int, float)) and server_time > 0:
        ts = int(server_time) + max(0, int(now - local_start))
    else:
        ts = int(now)
    algo = challenge.get("algo") or {}
    feat = feature(int(algo.get("featureScheme", 0)), algo, nonce, pk_a_raw, ch, ts)
    proof = {
        "n": nonce,
        "kid_a": str(challenge.get("kid_a") or ""),
        "kid_b": str(challenge.get("kid_b") or ""),
        "file_id": file_id,
        "ch": ch,
        "S": server_s,
        "cert_id": cert_id_of(cert),
        "ts": ts,
        "feat": feat,
    }
    sig = load_signing_key(sk_c).sign(canonical_bytes(proof))
    proof["sig"] = b64url_encode(sig)
    body = {"f": f, "ch": ch, "challenge": nonce, "B_token": b_token, "cert": cert, "proof": proof}
    if pwd:
        body["pwd"] = pwd
    status, auth = http.request_json("POST", "/files/mk-auth.php", payload=body, with_csrf=True, timeout=30.0)
    if status != 200 or not auth.get("success"):
        raise error_from_response(status, auth)
    return auth


def authenticate(http: HttpClient, f: str, ch: str, cert: dict, sk_c: str, pwd: str = "", pk_a: str = "", max_attempts: int = 2) -> dict:
    max_attempts = max(1, min(3, int(max_attempts)))
    local_start = time.time()
    last_error = None
    for attempt in range(1, max_attempts + 1):
        try:
            return authenticate_once(http, f, ch, cert, sk_c, pwd, pk_a, local_start)
        except MkError as exc:
            last_error = exc
            if exc.code == "expired" and attempt < max_attempts:
                local_start = time.time()
                continue
            raise
    raise last_error or MkError("接入验证失败，请稍后重试。")


def download_lease(http: HttpClient, base: str, packet: dict, out_path: str) -> int:
    first = packet
    ticket = ""
    offset = 0
    total = int(packet.get("size") or 0)
    chunks = []
    guard = 0
    while True:
        guard += 1
        if guard > 20000:
            raise MkError("下载异常，请重试。", 0, "download", False)
        if first is not None:
            data = first
            first = None
        else:
            query = {"offset": str(offset)}
            if ticket:
                query = {"ticket": ticket, "offset": str(offset)}
            status, data = http.request_json("GET", "/files/lease.php", query=query)
            if status != 200 or not data.get("success"):
                raise MkError(str(data.get("message") or "下载失败，请重试。"), status, "download", False)
        if data.get("mode") == "proxy":
            url = str(data.get("download_url") or "")
            if url.startswith("/"):
                url = base + url
            status, raw = http.get_bytes(url)
            if status != 200:
                raise MkError("下载失败，请重试。", status, "download", False)
            chunks = [raw]
            break
        if data.get("ticket"):
            ticket = str(data["ticket"])
        if data.get("size"):
            total = int(data["size"])
        leases = data.get("leases") or []
        if not leases:
            if data.get("eof") or (total and offset >= total):
                break
            time.sleep(max(0.01, float(data.get("wait_ms") or 100) / 1000.0))
            continue
        lease = leases[0]
        status, raw = http.get_bytes(str(lease["url"]), headers={"Range": str(lease["range"])}, timeout=120.0)
        expected = int(lease.get("bytes") or 0)
        if status not in (200, 206) or (expected > 0 and len(raw) != expected):
            raise MkError("下载失败，请重试。", status, "download", False)
        chunks.append(raw)
        offset = int(lease.get("end") or 0) + 1
        if data.get("eof") or (data.get("size") and offset >= int(data["size"])):
            break
    content = b"".join(chunks)
    Path(out_path).write_bytes(content)
    return len(content)


# ---------------- CLI ----------------

def parse_args(argv):
    parser = argparse.ArgumentParser(description="多匙（MultiKey V1）Python 客户端示例")
    sub = parser.add_subparsers(dest="cmd", required=True)

    sub.add_parser("channel", help="生成渠道 Ed25519 密钥对 sk_c/pk_c（base64url）")

    p_cert = sub.add_parser("cert", help="用 sk_A 离线预签渠道证书 A_attest")
    p_cert.add_argument("--sk-a", required=True)
    p_cert.add_argument("--pk-a", required=True)
    p_cert.add_argument("--pk-c", required=True)
    p_cert.add_argument("--channel", required=True)
    p_cert.add_argument("--file", required=True, help="解密后的原始文件编号")
    p_cert.add_argument("--days", type=int, default=30)
    p_cert.add_argument("--nbf", type=int, default=0)
    p_cert.add_argument("--exp", type=int, default=0)
    p_cert.add_argument("--max-bytes", type=int, default=0)
    p_cert.add_argument("--weak-ip", default="")
    p_cert.add_argument("--weak-ua", default="")
    p_cert.add_argument("--out", default="")

    p_auth = sub.add_parser("auth", help="一次认证并按租约下载（校验多匙协议）")
    p_auth.add_argument("--base", required=True, help="站点基础地址，例如 https://example.com")
    p_auth.add_argument("--f", required=True, help="加密文件编号")
    p_auth.add_argument("--channel", required=True, help="渠道标识 ch")
    p_auth.add_argument("--cert", required=True, help="A_attest 文件路径或 JSON 字符串")
    p_auth.add_argument("--sk-c", required=True, help="渠道私钥 sk_c（base64url）")
    p_auth.add_argument("--pwd", default="", help="可选提取码")
    p_auth.add_argument("--pk-a", default="", help="可选：传入时校验与文件策略公开 pk_a 一致")
    p_auth.add_argument("--out", default="", help="下载保存路径；不传则仅认证")
    p_auth.add_argument("--max-attempts", type=int, default=2, help="409 过期时最多尝试次数（1~3）")
    p_auth.add_argument("--no-download", action="store_true", help="仅完成认证，不下载")
    p_auth.add_argument("--ca-bundle", default="", help="可选自定义 CA 证书包（HTTPS）")
    return parser.parse_args(argv)


def main(argv) -> int:
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8")
    if hasattr(sys.stderr, "reconfigure"):
        sys.stderr.reconfigure(encoding="utf-8")
    args = parse_args(argv)
    try:
        if args.cmd == "channel":
            print(json.dumps(generate_channel_keypair(), ensure_ascii=False))
            return 0
        if args.cmd == "cert":
            cert = issue_cert(args)
            text = json.dumps(cert, ensure_ascii=False, separators=(",", ":"))
            if args.out:
                Path(args.out).write_text(text, encoding="utf-8")
            print(text)
            return 0
        if args.cmd == "auth":
            cert_text = args.cert
            if not cert_text.lstrip().startswith("{"):
                cert_text = Path(cert_text).read_text(encoding="utf-8")
            cert = json.loads(cert_text)
            if not isinstance(cert, dict):
                raise MkError("证书格式不正确", 0, "config", False)
            http = HttpClient(args.base, args.ca_bundle)
            http.bootstrap_csrf()
            packet = authenticate(
                http, args.f, args.channel, cert, args.sk_c,
                pwd=args.pwd, pk_a=args.pk_a, max_attempts=args.max_attempts,
            )
            result = {
                "success": True,
                "mode": packet.get("mode"),
                "name": packet.get("name"),
                "size": int(packet.get("size") or 0),
                "leases": len(packet.get("leases") or []),
            }
            if args.out and not args.no_download:
                written = download_lease(http, args.base.rstrip("/"), packet, args.out)
                result["downloaded"] = written
                result["sha256"] = sha256_hex(Path(args.out).read_bytes())
                result["out"] = args.out
            print(json.dumps(result, ensure_ascii=False))
            return 0
        return 2
    except MkError as exc:
        err = {"success": False, "message": str(exc), "status": exc.status, "code": exc.code, "retryable": exc.retryable}
        print(json.dumps(err, ensure_ascii=False))
        return 1
    except Exception as exc:  # 配置或输入错误
        print(json.dumps({"success": False, "message": str(exc), "code": "error"}, ensure_ascii=False))
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
