//! 多匙（MultiKey V1）Rust 客户端示例。
//!
//! 功能：
//!   multikey-example channel
//!   multikey-example cert --sk-a=... --pk-a=... --pk-c=... --channel=... --file=...
//!   multikey-example auth --base=https://host --f=ENC_ID --channel=... --cert=cert.json --sk-c=... [--out=FILE]
//!
//! 完整实现 base64url、canonical JSON、kid/algo/S/cert_id/feat 公开派生、
//! A_attest 离线签发、challenge → 现场合成 proof → mk-auth 一次认证、
//! 既有租约续租与 Range 下载、409 过期重试与服务端时间校准。

use std::collections::HashMap;
use std::env;
use std::fs;
use std::io::Read;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::{Signer, SigningKey};
use hmac::{Hmac, Mac};
use rand_core::OsRng;
use serde_json::{json, Map, Value};
use sha2::{Digest, Sha256};

type HmacSha256 = Hmac<Sha256>;

#[derive(Debug)]
struct MkError {
    message: String,
    status: u16,
    code: String,
    retryable: bool,
}

impl MkError {
    fn new(message: impl Into<String>, status: u16, code: &str, retryable: bool) -> Self {
        Self {
            message: message.into(),
            status,
            code: code.to_string(),
            retryable,
        }
    }

    fn config(message: impl Into<String>) -> Self {
        Self::new(message, 0, "config", false)
    }
}

fn b64url_encode(bytes: &[u8]) -> String {
    URL_SAFE_NO_PAD.encode(bytes)
}

fn b64url_decode(text: &str) -> Result<Vec<u8>, MkError> {
    let trimmed = text.trim();
    if trimmed.is_empty() || trimmed.contains('=') {
        return Err(MkError::config("非法的 base64url 编码"));
    }
    URL_SAFE_NO_PAD
        .decode(trimmed)
        .map_err(|_| MkError::config("非法的 base64url 编码"))
}

fn hex_bytes(bytes: &[u8]) -> String {
    let mut out = String::with_capacity(bytes.len() * 2);
    for b in bytes {
        out.push_str(&format!("{:02x}", b));
    }
    out
}

fn sha256_hex(data: &[u8]) -> String {
    let mut hasher = Sha256::new();
    hasher.update(data);
    hex_bytes(&hasher.finalize())
}

fn hmac_sha256(key: &[u8], data: &[u8]) -> Vec<u8> {
    let mut mac = <HmacSha256 as Mac>::new_from_slice(key).expect("hmac key");
    mac.update(data);
    mac.finalize().into_bytes().to_vec()
}

fn canonical(value: &Value) -> String {
    serde_json::to_string(value).expect("canonical json")
}

fn kid_of(pk_raw: &[u8], domain: &str) -> String {
    let tag = if domain.eq_ignore_ascii_case("B") { "B" } else { "A" };
    let mut msg = format!("csd-mk-v1-kid{}|", tag).into_bytes();
    msg.extend_from_slice(pk_raw);
    sha256_hex(&msg)[..8].to_string()
}

struct Algo {
    feature_scheme: i64,
    offset_modulus: i64,
    offset_stride: i64,
    complexity: i64,
    rule_bits: String,
}

fn derive_algo(pk_a_raw: &[u8], file_id: &str, kid_a: &str) -> Algo {
    let msg = format!("csd-mk-v1-algo|{}|{}", file_id, kid_a);
    let seed = hmac_sha256(pk_a_raw, msg.as_bytes());
    let u16_be = ((seed[1] as i64) << 8) | (seed[2] as i64);
    Algo {
        feature_scheme: (seed[0] as i64) % 4,
        offset_modulus: 31 + (u16_be % 97),
        offset_stride: 1 + (u16_be % 13),
        complexity: ((seed[3] as i64) % 4) + 1,
        rule_bits: hex_bytes(&seed[8..16]),
    }
}

fn session_digest(file_id: &str, ch: &str, nonce: &str, pk_c_b64: &str) -> String {
    sha256_hex(format!("{}|{}|{}|{}", file_id, ch, nonce, pk_c_b64).as_bytes())
}

fn cert_id_of(cert: &Value) -> String {
    sha256_hex(canonical(cert).as_bytes())
}

fn feature(scheme: i64, algo: &Algo, nonce: &str, pk_a_raw: &[u8], ch: &str, ts: i64) -> String {
    let modulus = algo.offset_modulus.max(1);
    let stride = algo.offset_stride.max(1);
    let rounds = algo.complexity.clamp(1, 4);
    let scheme = ((scheme % 4) + 4) % 4;
    let base = format!(
        "csd-mk-v1-feat|{}|{}|{}|{}|{}|{}|{}",
        scheme, ch, nonce, ts, modulus, stride, rounds
    );
    let mut state: Vec<u8> = match scheme {
        0 => hmac_sha256(pk_a_raw, base.as_bytes()),
        1 => {
            let h = hmac_sha256(pk_a_raw, base.as_bytes());
            let off = u32::from_be_bytes([h[0], h[1], h[2], h[3]]) as i64 % modulus;
            hmac_sha256(pk_a_raw, format!("{}|off={}", base, off).as_bytes())
        }
        2 => {
            let h = hmac_sha256(pk_a_raw, format!("{}|{}", nonce, base).as_bytes());
            let off = u16::from_be_bytes([h[0], h[1]]) as i64 % modulus;
            hmac_sha256(&h, format!("stride={}|off={}", stride, off).as_bytes())
        }
        _ => {
            let h = hmac_sha256(pk_a_raw, format!("{}|s={}", base, stride).as_bytes());
            let off = u32::from_be_bytes([h[0], h[1], h[2], h[3]]) as i64 % modulus;
            hmac_sha256(pk_a_raw, format!("{}|off={}", base, off).as_bytes())
        }
    };
    for _ in 0..rounds {
        state = hmac_sha256(pk_a_raw, &state);
    }
    hex_bytes(&state)
}

fn load_signing_key(sk_b64: &str) -> Result<SigningKey, MkError> {
    let raw = b64url_decode(sk_b64)?;
    if raw.len() != 32 && raw.len() != 64 {
        return Err(MkError::config("Ed25519 私钥长度必须为 32 或 64 字节"));
    }
    let mut seed = [0u8; 32];
    seed.copy_from_slice(&raw[..32]);
    let key = SigningKey::from_bytes(&seed);
    if raw.len() == 64 && key.verifying_key().to_bytes().as_slice() != &raw[32..64] {
        return Err(MkError::config("私钥后半段公钥与种子不匹配"));
    }
    Ok(key)
}

fn sign_b64(key: &SigningKey, message: &[u8]) -> String {
    let sig = key.sign(message);
    b64url_encode(&sig.to_bytes())
}

fn now_secs() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs() as i64)
        .unwrap_or(0)
}

fn url_encode(text: &str) -> String {
    let mut out = String::new();
    for b in text.as_bytes() {
        if b.is_ascii_alphanumeric() || matches!(b, b'-' | b'.' | b'_' | b'~') {
            out.push(*b as char);
        } else {
            out.push_str(&format!("%{:02X}", b));
        }
    }
    out
}

// ---------------- HTTP ----------------

struct HttpResp {
    status: u16,
    body: Vec<u8>,
}

struct HttpClient {
    base: String,
    agent: ureq::Agent,
    cookie: String,
    csrf: String,
}

impl HttpClient {
    fn new(base: &str) -> Self {
        Self {
            base: base.trim_end_matches('/').to_string(),
            agent: ureq::AgentBuilder::new()
                .timeout(Duration::from_secs(60))
                .build(),
            cookie: String::new(),
            csrf: String::new(),
        }
    }

    fn call(
        &mut self,
        method: &str,
        url: &str,
        headers: &[(&str, &str)],
        body: Option<&[u8]>,
    ) -> Result<HttpResp, MkError> {
        let mut req = match method {
            "GET" => self.agent.get(url),
            "POST" => self.agent.post(url),
            _ => return Err(MkError::config("不支持的 HTTP 方法")),
        };
        if !self.cookie.is_empty() {
            req = req.set("Cookie", &self.cookie);
        }
        for (k, v) in headers {
            req = req.set(k, v);
        }
        let result = match body {
            Some(bytes) => req.send_bytes(bytes),
            None => req.call(),
        };
        let resp = match result {
            Ok(r) => r,
            Err(ureq::Error::Status(_, r)) => r,
            Err(_) => return Err(MkError::new("网络异常，请稍后重试。", 0, "network", true)),
        };
        let status = resp.status() as u16;
        let set_cookies: Vec<String> = resp.all("set-cookie").into_iter().map(|s| s.to_string()).collect();
        let mut body_bytes = Vec::new();
        if resp.into_reader().read_to_end(&mut body_bytes).is_err() {
            return Err(MkError::new("网络异常，请稍后重试。", 0, "network", true));
        }
        for sc in &set_cookies {
            if let Some(pair) = sc.split(';').next() {
                let pair = pair.trim();
                if pair.contains('=') {
                    self.cookie = pair.to_string();
                }
            }
        }
        Ok(HttpResp {
            status,
            body: body_bytes,
        })
    }

    fn request_json(
        &mut self,
        method: &str,
        path_or_url: &str,
        query: Option<&[(&str, &str)]>,
        payload: Option<&Value>,
        with_csrf: bool,
    ) -> Result<(u16, Value), MkError> {
        let mut url = if path_or_url.starts_with("http://") || path_or_url.starts_with("https://") {
            path_or_url.to_string()
        } else {
            format!("{}{}", self.base, path_or_url)
        };
        if let Some(q) = query {
            let sep = if url.contains('?') { '&' } else { '?' };
            let encoded: Vec<String> = q
                .iter()
                .map(|(k, v)| format!("{}={}", url_encode(k), url_encode(v)))
                .collect();
            url.push(sep);
            url.push_str(&encoded.join("&"));
        }
        let mut headers: Vec<(&str, &str)> = vec![("Accept", "application/json")];
        let body_bytes = match payload {
            Some(value) => {
                headers.push(("Content-Type", "application/json"));
                Some(serde_json::to_vec(value).map_err(|_| MkError::config("请求编码失败"))?)
            }
            None => None,
        };
        let csrf_value = self.csrf.clone();
        if with_csrf {
            headers.push(("X-CSRF-Token", csrf_value.as_str()));
        }
        let resp = self.call(method, &url, &headers, body_bytes.as_deref())?;
        let data: Value = if resp.body.is_empty() {
            json!({})
        } else {
            serde_json::from_slice(&resp.body).unwrap_or_else(|_| json!({}))
        };
        Ok((resp.status, data))
    }

    fn bootstrap_csrf(&mut self) -> Result<(), MkError> {
        let url = format!("{}/console/login.php", self.base);
        let resp = self.call("GET", &url, &[("Accept", "text/html")], None)?;
        if resp.status != 200 {
            return Err(MkError::new("无法建立请求会话，请稍后重试。", resp.status, "session", true));
        }
        let html = String::from_utf8_lossy(&resp.body).to_string();
        let name_pos = html
            .find("name=\"csrf_token\"")
            .ok_or_else(|| MkError::new("无法获取会话校验令牌，请稍后重试。", 0, "session", true))?;
        let tail = &html[name_pos..];
        let value_pos = tail
            .find("value=\"")
            .ok_or_else(|| MkError::new("无法获取会话校验令牌，请稍后重试。", 0, "session", true))?
            + "value=\"".len();
        let rest = &tail[value_pos..];
        let end = rest
            .find('"')
            .ok_or_else(|| MkError::new("无法获取会话校验令牌，请稍后重试。", 0, "session", true))?;
        let token = rest[..end].trim().to_string();
        if token.is_empty() {
            return Err(MkError::new("无法获取会话校验令牌，请稍后重试。", 0, "session", true));
        }
        self.csrf = token;
        Ok(())
    }
}

fn error_from_response(status: u16, data: &Value) -> MkError {
    let message = data
        .get("message")
        .and_then(|v| v.as_str())
        .filter(|s| !s.is_empty())
        .unwrap_or("接入验证失败，请稍后重试。");
    match status {
        409 => MkError::new(message, status, "expired", true),
        429 => MkError::new(message, status, "rate_limited", true),
        503 => MkError::new(message, status, "service_unavailable", true),
        403 => MkError::new(message, status, "unavailable", false),
        401 => MkError::new(message, status, "invalid", false),
        500..=599 => MkError::new(message, status, "server_error", true),
        _ => MkError::new(message, status, "failed", false),
    }
}

fn str_field(data: &Value, key: &str) -> String {
    data.get(key)
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string()
}

fn authenticate_once(
    http: &mut HttpClient,
    f: &str,
    ch: &str,
    cert: &Value,
    sk_c: &str,
    pwd: &str,
    pk_a_option: &str,
    local_start: Instant,
) -> Result<Value, MkError> {
    let cert_obj = cert
        .as_object()
        .ok_or_else(|| MkError::config("证书格式不正确"))?;
    let pk_c_b64 = cert_obj
        .get("pk_c")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string();
    let pk_c_raw = b64url_decode(&pk_c_b64)?;
    if pk_c_raw.len() != 32 {
        return Err(MkError::config("接入参数格式不正确"));
    }
    let (status, challenge) = http.request_json(
        "GET",
        "/files/mk-challenge.php",
        Some(&[("f", f), ("ch", ch), ("pk_c", &pk_c_b64)]),
        None,
        false,
    )?;
    if status != 200 || challenge.get("success").and_then(|v| v.as_bool()) != Some(true) {
        return Err(error_from_response(status, &challenge));
    }
    let nonce = str_field(&challenge, "challenge");
    let server_s = str_field(&challenge, "S");
    let pk_a_b64 = str_field(&challenge, "pk_a");
    let b_token = challenge.get("B_token").cloned().unwrap_or(Value::Null);
    let file_id = str_field(&b_token, "file_id");
    if nonce.is_empty() || server_s.is_empty() || pk_a_b64.is_empty() || file_id.is_empty() {
        return Err(MkError::new("接入验证失败，请稍后重试。", 0, "invalid_response", false));
    }
    let pk_a_raw = b64url_decode(&pk_a_b64)?;
    if pk_a_raw.len() != 32 {
        return Err(MkError::new("接入验证失败，请稍后重试。", 0, "invalid_response", false));
    }
    if !pk_a_option.is_empty() && b64url_decode(pk_a_option)? != pk_a_raw {
        return Err(MkError::new(
            "接入配置与文件策略不一致，请刷新接入配置后重试。",
            0,
            "pk_mismatch",
            false,
        ));
    }
    let expected_s = session_digest(&file_id, ch, &nonce, &pk_c_b64);
    if expected_s != server_s {
        return Err(MkError::new("接入验证失败，请稍后重试。", 0, "invalid_response", false));
    }
    let algo_val = challenge.get("algo").cloned().unwrap_or(json!({}));
    let algo = Algo {
        feature_scheme: algo_val.get("featureScheme").and_then(|v| v.as_i64()).unwrap_or(0),
        offset_modulus: algo_val.get("offsetModulus").and_then(|v| v.as_i64()).unwrap_or(1),
        offset_stride: algo_val.get("offsetStride").and_then(|v| v.as_i64()).unwrap_or(1),
        complexity: algo_val.get("complexity").and_then(|v| v.as_i64()).unwrap_or(1),
        rule_bits: String::new(),
    };
    let server_time = challenge.get("server_time").and_then(|v| v.as_i64());
    let ts = match server_time {
        Some(st) if st > 0 => st + local_start.elapsed().as_secs() as i64,
        _ => now_secs(),
    };
    let feat = feature(
        algo.feature_scheme,
        &algo,
        &nonce,
        &pk_a_raw,
        ch,
        ts,
    );
    let mut proof = Map::new();
    proof.insert("n".to_string(), json!(nonce));
    proof.insert("kid_a".to_string(), json!(str_field(&challenge, "kid_a")));
    proof.insert("kid_b".to_string(), json!(str_field(&challenge, "kid_b")));
    proof.insert("file_id".to_string(), json!(file_id));
    proof.insert("ch".to_string(), json!(ch));
    proof.insert("S".to_string(), json!(server_s));
    proof.insert("cert_id".to_string(), json!(cert_id_of(cert)));
    proof.insert("ts".to_string(), json!(ts));
    proof.insert("feat".to_string(), json!(feat));
    let proof_value = Value::Object(proof);
    let signing_key = load_signing_key(sk_c)?;
    let sig = sign_b64(&signing_key, canonical(&proof_value).as_bytes());
    let mut proof_signed = proof_value;
    if let Some(obj) = proof_signed.as_object_mut() {
        obj.insert("sig".to_string(), json!(sig));
    }
    let mut body = Map::new();
    body.insert("f".to_string(), json!(f));
    body.insert("ch".to_string(), json!(ch));
    body.insert("challenge".to_string(), json!(nonce));
    body.insert("B_token".to_string(), b_token);
    body.insert("cert".to_string(), cert.clone());
    body.insert("proof".to_string(), proof_signed);
    if !pwd.is_empty() {
        body.insert("pwd".to_string(), json!(pwd));
    }
    let (status, auth) = http.request_json(
        "POST",
        "/files/mk-auth.php",
        None,
        Some(&Value::Object(body)),
        true,
    )?;
    if status != 200 || auth.get("success").and_then(|v| v.as_bool()) != Some(true) {
        return Err(error_from_response(status, &auth));
    }
    Ok(auth)
}

fn authenticate(
    http: &mut HttpClient,
    f: &str,
    ch: &str,
    cert: &Value,
    sk_c: &str,
    pwd: &str,
    pk_a: &str,
    max_attempts: usize,
) -> Result<Value, MkError> {
    let attempts = max_attempts.clamp(1, 3);
    let mut last_error: Option<MkError> = None;
    let mut local_start = Instant::now();
    for attempt in 1..=attempts {
        match authenticate_once(http, f, ch, cert, sk_c, pwd, pk_a, local_start) {
            Ok(value) => return Ok(value),
            Err(err) => {
                let can_retry = err.code == "expired" && attempt < attempts;
                last_error = Some(err);
                if can_retry {
                    local_start = Instant::now();
                    continue;
                }
                return Err(last_error.unwrap());
            }
        }
    }
    Err(last_error.unwrap_or_else(|| MkError::new("接入验证失败，请稍后重试。", 0, "unknown", false)))
}

fn download_lease(http: &mut HttpClient, base: &str, packet: &Value, out_path: &str) -> Result<usize, MkError> {
    let mut first = Some(packet.clone());
    let mut ticket = String::new();
    let mut offset: u64 = 0;
    let mut total: u64 = packet.get("size").and_then(|v| v.as_u64()).unwrap_or(0);
    let mut chunks: Vec<u8> = Vec::new();
    let mut guard = 0;
    loop {
        guard += 1;
        if guard > 20000 {
            return Err(MkError::new("下载异常，请重试。", 0, "download", false));
        }
        let data = if let Some(first_packet) = first.take() {
            first_packet
        } else {
            let mut query: Vec<(&str, &str)> = Vec::new();
            let offset_text = offset.to_string();
            if !ticket.is_empty() {
                query.push(("ticket", &ticket));
            }
            query.push(("offset", &offset_text));
            let (status, data) = http.request_json("GET", "/files/lease.php", Some(&query), None, false)?;
            if status != 200 || data.get("success").and_then(|v| v.as_bool()) != Some(true) {
                let message = data
                    .get("message")
                    .and_then(|v| v.as_str())
                    .unwrap_or("下载失败，请重试。");
                return Err(MkError::new(message, status, "download", false));
            }
            data
        };
        if data.get("mode").and_then(|v| v.as_str()) == Some("proxy") {
            let url = str_field(&data, "download_url");
            if url.is_empty() {
                return Err(MkError::new("暂不支持下载该文件", 0, "download", false));
            }
            let full = if url.starts_with('/') {
                format!("{}{}", base, url)
            } else {
                url
            };
            let resp = http.call("GET", &full, &[], None)?;
            if resp.status != 200 {
                return Err(MkError::new("下载失败，请重试。", resp.status, "download", false));
            }
            chunks = resp.body;
            break;
        }
        if let Some(t) = data.get("ticket").and_then(|v| v.as_str()) {
            if !t.is_empty() {
                ticket = t.to_string();
            }
        }
        if let Some(s) = data.get("size").and_then(|v| v.as_u64()) {
            if s > 0 {
                total = s;
            }
        }
        let leases = data.get("leases").and_then(|v| v.as_array()).cloned().unwrap_or_default();
        if leases.is_empty() {
            if data.get("eof").and_then(|v| v.as_bool()) == Some(true) || (total > 0 && offset >= total) {
                break;
            }
            let wait_ms = data.get("wait_ms").and_then(|v| v.as_u64()).unwrap_or(100).max(10);
            std::thread::sleep(Duration::from_millis(wait_ms));
            continue;
        }
        let lease = &leases[0];
        let url = str_field(lease, "url");
        let range = str_field(lease, "range");
        let resp = http.call("GET", &url, &[("Range", &range)], None)?;
        let expected = lease.get("bytes").and_then(|v| v.as_u64()).unwrap_or(0) as usize;
        if (resp.status != 200 && resp.status != 206) || (expected > 0 && resp.body.len() != expected) {
            return Err(MkError::new("下载失败，请重试。", resp.status, "download", false));
        }
        chunks.extend_from_slice(&resp.body);
        offset = lease.get("end").and_then(|v| v.as_u64()).unwrap_or(0) + 1;
        let eof = data.get("eof").and_then(|v| v.as_bool()) == Some(true);
        let packet_size = data.get("size").and_then(|v| v.as_u64()).unwrap_or(0);
        if eof || (packet_size > 0 && offset >= packet_size) {
            break;
        }
    }
    fs::write(out_path, &chunks).map_err(|e| MkError::new(format!("写入失败：{}", e), 0, "io", false))?;
    Ok(chunks.len())
}

// ---------------- CLI ----------------

fn arg_map(args: &[String]) -> HashMap<String, String> {
    let mut out = HashMap::new();
    for arg in args {
        if let Some(rest) = arg.strip_prefix("--") {
            if let Some(pos) = rest.find('=') {
                out.insert(rest[..pos].to_string(), rest[pos + 1..].to_string());
            } else {
                out.insert(rest.to_string(), "1".to_string());
            }
        }
    }
    out
}

fn get_str(map: &HashMap<String, String>, key: &str) -> String {
    map.get(key).cloned().unwrap_or_default()
}

fn issue_cert(args: &HashMap<String, String>) -> Result<Value, MkError> {
    let sk_a_b64 = get_str(args, "sk-a");
    let pk_a_b64 = get_str(args, "pk-a");
    let pk_c_b64 = get_str(args, "pk-c");
    let channel = get_str(args, "channel");
    let file_id = get_str(args, "file");
    if sk_a_b64.is_empty() || pk_a_b64.is_empty() || pk_c_b64.is_empty() || channel.is_empty() || file_id.is_empty() {
        return Err(MkError::config("cert 需要 --sk-a --pk-a --pk-c --channel --file"));
    }
    if channel.as_bytes().len() > 128 {
        return Err(MkError::config("渠道标识过长"));
    }
    let sk_a = load_signing_key(&sk_a_b64)?;
    let pk_a_raw = b64url_decode(&pk_a_b64)?;
    if pk_a_raw.len() != 32 {
        return Err(MkError::config("--pk-a 必须为 32 字节 Ed25519 公钥"));
    }
    if sk_a.verifying_key().to_bytes().as_slice() != pk_a_raw.as_slice() {
        return Err(MkError::config("--pk-a 与 --sk-a 不匹配"));
    }
    let pk_c_raw = b64url_decode(&pk_c_b64)?;
    if pk_c_raw.len() != 32 {
        return Err(MkError::config("--pk-c 必须为 32 字节 Ed25519 公钥"));
    }
    let kid_a = kid_of(&pk_a_raw, "A");
    let algo = derive_algo(&pk_a_raw, &file_id, &kid_a);
    let now = now_secs();
    let nbf = args.get("nbf").and_then(|v| v.parse::<i64>().ok()).filter(|v| *v > 0).unwrap_or(now);
    let days = args.get("days").and_then(|v| v.parse::<i64>().ok()).unwrap_or(30).max(1);
    let exp = args
        .get("exp")
        .and_then(|v| v.parse::<i64>().ok())
        .filter(|v| *v > 0)
        .unwrap_or(nbf + days * 86400);
    if exp <= nbf {
        return Err(MkError::config("exp 必须大于 nbf"));
    }
    let max_bytes = args.get("max-bytes").and_then(|v| v.parse::<i64>().ok()).unwrap_or(0).max(0);
    let mut caveats = Map::new();
    caveats.insert("file_id".to_string(), json!(file_id));
    caveats.insert("max_bytes".to_string(), json!(max_bytes));
    if let Some(w) = args.get("weak-ip").map(|s| s.to_lowercase()).filter(|s| !s.is_empty()) {
        if w.len() != 8 || !w.bytes().all(|b| b.is_ascii_hexdigit()) {
            return Err(MkError::config("--weak-ip 必须为 8 位十六进制"));
        }
        caveats.insert("weak_ip".to_string(), json!(w));
    }
    if let Some(w) = args.get("weak-ua").map(|s| s.to_lowercase()).filter(|s| !s.is_empty()) {
        if w.len() != 8 || !w.bytes().all(|b| b.is_ascii_hexdigit()) {
            return Err(MkError::config("--weak-ua 必须为 8 位十六进制"));
        }
        caveats.insert("weak_ua".to_string(), json!(w));
    }
    let mut cert = Map::new();
    cert.insert("v".to_string(), json!(1));
    cert.insert("pol_a".to_string(), json!(kid_a));
    cert.insert("ch".to_string(), json!(channel));
    cert.insert("pk_c".to_string(), json!(b64url_encode(&pk_c_raw)));
    cert.insert("cap".to_string(), json!(["download"]));
    cert.insert("rule_bits".to_string(), json!(algo.rule_bits));
    cert.insert("nbf".to_string(), json!(nbf));
    cert.insert("exp".to_string(), json!(exp));
    cert.insert("caveats".to_string(), Value::Object(caveats));
    let cert_unsigned = Value::Object(cert);
    let sig = sign_b64(&sk_a, canonical(&cert_unsigned).as_bytes());
    let mut cert_signed = cert_unsigned;
    if let Some(obj) = cert_signed.as_object_mut() {
        obj.insert("sig_a".to_string(), json!(sig));
    }
    Ok(cert_signed)
}

fn run() -> Result<i32, MkError> {
    let args_list: Vec<String> = env::args().skip(1).collect();
    let cmd = args_list.first().cloned().unwrap_or_default();
    let rest = if args_list.len() > 1 { &args_list[1..] } else { &[][..] };
    let args = arg_map(rest);
    match cmd.as_str() {
        "channel" => {
            let key = SigningKey::generate(&mut OsRng);
            let seed = key.to_bytes();
            let pk = key.verifying_key().to_bytes();
            let mut sk = Vec::with_capacity(64);
            sk.extend_from_slice(&seed);
            sk.extend_from_slice(&pk);
            println!("{}", json!({"pk_c": b64url_encode(&pk), "sk_c": b64url_encode(&sk)}));
            Ok(0)
        }
        "cert" => {
            let cert = issue_cert(&args)?;
            let text = serde_json::to_string(&cert).unwrap_or_else(|_| "{}".to_string());
            if let Some(out) = args.get("out").filter(|s| !s.is_empty()) {
                fs::write(out, &text).map_err(|e| MkError::config(format!("写入失败：{}", e)))?;
            }
            println!("{}", text);
            Ok(0)
        }
        "auth" => {
            let base = get_str(&args, "base");
            let f = get_str(&args, "f");
            let channel = get_str(&args, "channel");
            let cert_arg = get_str(&args, "cert");
            let sk_c = get_str(&args, "sk-c");
            if base.is_empty() || f.is_empty() || channel.is_empty() || cert_arg.is_empty() || sk_c.is_empty() {
                return Err(MkError::config("auth 需要 --base --f --channel --cert --sk-c"));
            }
            let cert_text = if cert_arg.trim_start().starts_with('{') {
                cert_arg.clone()
            } else {
                fs::read_to_string(&cert_arg).map_err(|e| MkError::config(format!("读取证书失败：{}", e)))?
            };
            let cert: Value = serde_json::from_str(&cert_text).map_err(|_| MkError::config("证书格式不正确"))?;
            let mut http = HttpClient::new(&base);
            http.bootstrap_csrf()?;
            let max_attempts = args
                .get("max-attempts")
                .and_then(|v| v.parse::<usize>().ok())
                .unwrap_or(2);
            let packet = authenticate(
                &mut http,
                &f,
                &channel,
                &cert,
                &sk_c,
                &get_str(&args, "pwd"),
                &get_str(&args, "pk-a"),
                max_attempts,
            )?;
            let leases = packet.get("leases").and_then(|v| v.as_array()).map(|a| a.len()).unwrap_or(0);
            let mut summary = Map::new();
            summary.insert("success".to_string(), json!(true));
            summary.insert("mode".to_string(), packet.get("mode").cloned().unwrap_or(Value::Null));
            summary.insert("name".to_string(), packet.get("name").cloned().unwrap_or(Value::Null));
            summary.insert("size".to_string(), json!(packet.get("size").and_then(|v| v.as_u64()).unwrap_or(0)));
            summary.insert("leases".to_string(), json!(leases));
            let out = get_str(&args, "out");
            let no_download = args.contains_key("no-download");
            if !out.is_empty() && !no_download {
                let written = download_lease(&mut http, base.trim_end_matches('/'), &packet, &out)?;
                let bytes = fs::read(&out).map_err(|e| MkError::config(format!("读取下载结果失败：{}", e)))?;
                summary.insert("downloaded".to_string(), json!(written));
                summary.insert("sha256".to_string(), json!(sha256_hex(&bytes)));
                summary.insert("out".to_string(), json!(out));
            }
            println!("{}", Value::Object(summary));
            Ok(0)
        }
        _ => {
            eprintln!("用法: multikey-example <channel|cert|auth> [--key=value ...]");
            Ok(2)
        }
    }
}

fn main() {
    match run() {
        Ok(code) => std::process::exit(code),
        Err(err) => {
            let value = json!({
                "success": false,
                "message": err.message,
                "status": err.status,
                "code": err.code,
                "retryable": err.retryable
            });
            println!("{}", value);
            std::process::exit(1);
        }
    }
}
