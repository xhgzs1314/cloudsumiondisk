# CloudsumionDisk / 云岚档案局

> 保留 PHP 单体架构的网盘/档案交付系统：分片与 DPTL 直传、限速流量与 VIP、分享空间与分享链接、搜索/预览/回收站/打包下载、WebDAV、后台管理、队列与监控告警。

本文档描述**当前代码真实行为**，替代历史 v1.68 更新日志中已失真的安装说明与描述。完整演进记录与逐项验证证据见 `docs/OPTIMIZATION-ROADMAP.md`（该目录按 `.gitignore` 不入版本库，仅作为本地交付材料）。

---

## 1. 功能概览

- **账户**：注册/登录（bcrypt 密码哈希、旧明文/MD5 登录时自动升级）、服务端邮箱验证码注册与找回密码、登录/管理员限流、改密后全端退出（会话纪元 + API token 撤销）、每日签到（奖励流量方向已修正）。
- **文件**：分片上传、直传对象存储（DPTL）、断点/乱序安全会话、配额预占与事务落库、文件/目录管理、标签、目录图标、在线预览（图片/文本/视频 Range）、回收站（软删除 30 天）、批量移动/删除、队列 ZIP 打包下载。
- **下载与流量**：提取码、访客次数、VIP/普通用户流量计费、限速档位；S3 文件走 DPTL 分片租约（PHP 只发短时签名与令牌，不占用 worker 等待传输），本地存储自动回退代理流式下载。
- **分享**：分享空间（标题/公告/背景/访问密码/卷宗清单）与分享链接（文件或目录、有效期、访问密码、`view`/`download` 权限、撤销、访问计数、过期/撤销状态页）。
- **支付**：易支付下单、异步通知唯一履约（签名校验 + 商品服务端定价 + 订单主键幂等 + 金额校验）、同步回跳只展示、订单对账降级与用户订单页。
- **管理后台**：馆长登录、配置管理（结构化写入 `private/settings.php`）、用户/文件/举报/CDK/订单、审计检索、运行监控（错误率/5xx/队列/支付通知失败/告警）。
- **协议与集成**：API Token（`/apicommand/*`）、WebDAV 基础子集（`/dav`）、独立 API 文档 `/api-docs.php`。

---

## 2. 运行环境

| 组件 | 要求 |
|---|---|
| PHP | >= 8.0（开发/验证环境为 8.0.2 NTS），需扩展：`pdo_mysql`、`redis`、`curl`、`gd`、`fileinfo`、`mbstring`、`json`；`zip`（后台 ZIP 授权上传）；`imap`（可选，馆长邮箱挑战） |
| 数据库 | MySQL >= 5.7 或 MariaDB，`utf8mb4` |
| Redis | >= 5.0（使用 `EVAL` Lua：上传会话状态机、下载租约令牌桶、限流、队列） |
| Web 服务器 | Apache（`mod_rewrite`）或 Nginx，**站点根目录必须指向 `public/`** |
| Composer | 仅安装/更新依赖时需要；`vendor/` 已随仓库提供（Composer 2.x） |
| 测试（可选） | Node.js 18+ 与 Playwright（当前 E2E 脚本引用 `C:/Users/Administrator/node_modules/playwright`，换机器需改脚本顶部 require 路径）；`tools/phpunit.phar` 或 `vendor/bin/phpunit` |

> 安全提醒：`config.php` / `setting.php` / `install/` 旧裸文件已不存在；Web 根外仍有 `private/`、`storage/` 与开发材料，请勿把项目根目录直接暴露给 Web。

---

## 3. 目录结构

```text
public/
  index.php                 唯一 Web 入口（public/ 下唯一 PHP）
  .htaccess                 静态资源/单入口重写（推荐直接把站点 root 指向 public）
  ast/                      业务 CSS/JS 与保留的静态库（jquery 3.3.1、fontawesome、sweetalert2.all.js、message.min.js、preview/console/transfer 脚本、语言字典）
  yhxplus/                  登录页人机验证游戏所需资源（authgame + enviroment/{phaser,mathjs,sweetalert}）
bootstrap.php               自动加载（App\ PSR-4 + vendor/autoload）、常量、错误处理、监控请求生命周期
src/
  Http/                     Router、Routes（显式路由表）、Request、Response、Middleware、HttpException
  Controllers/              Home/Main/Auth/Console/ConsoleTool/Share/Download/Lease/Preview/Files/Upload/Token/Api/Admin/Payment/Mail/Install/Dav/Docs/Error/TestHarness
  Services/                 Auth/File/Upload/UploadSessionStore/DownloadLease/Quota/Share/Search/Preview/RecycleBin/Export/WebDav/EmailCode/Payment(+Payment/EpayCore)/Audit/Mail/Settings/Profile/Cdk/Report/Thumbnail/Monitor
  Repositories/             PDO 预处理仓储（User/File/Directory/Share/Order/Cdk/Audit/Report）
  Storage/                  StorageInterface、LocalStorage、S3Storage、RangeSignatureV4、StorageManager
  Jobs/                     Redis 队列 Queue、Worker、任务：CleanupUploads/CleanupTempFiles/CleanupTrash/FlushAuditFallback/ReconcileOrders/GenerateThumbnail/BuildZip
  Support/                  Config/Settings/Database/RedisClient/Logger/ErrorHandler/Session/Csrf/Security/Validator/Password/Challenge/Crypto/RateLimiter/ConfigWriter/View/Metrics
views/
  layouts/                  public / app（控制台）/ admin 三套布局
  partials/                 header/footer/sidebar-console/sidebar-admin/empty/loading/toast
  pages/                    全部页面（落地页/首页/认证/控制台/分享/分享链接/后台/错误/安装/API 文档/结果页）
private/                    配置与日志（Web 根外，勿入库真实密钥）
  config.php                app_key / api_token / pay_key / redis / app_keys / security / logs
  db.php                    数据库连接
  settings.php              站点运行配置（OSS、SMTP、注册配额、网站参数、支付、限速档位、monitor）
  profile.php               馆长署名
  certs/                    CA 包（可选，忽略）
  s3.local.php              本机 S3 测试凭据（仅 tools 使用，忽略）
  logs/                     应用/审计/测试日志（忽略）
storage/                    Web 根外运行数据（uploads 本地文件与分享配置、thumbnails、exports、test-tmp 等，按部署备份）
migrations/                 可逆迁移（000 初始、001 支付幂等、002 架构、003 P3 功能、schema.sql、migrate.php）
bin/                        worker.php、schedule-jobs.php、monitor.php、queue-status.php、audit-search.php
tests/                      unit/、integration/、e2e/、tools/（Mock S3、DPTL 压测、清理与基线归档）
docs/                       OPTIMIZATION-ROADMAP.md、qa/（UI 审计、安全复测与基线归档；按 .gitignore 忽略）
```

---

## 4. 架构与请求链路

```text
/ → public/index.php → bootstrap.php（自动加载/错误处理/Metrics::boot）
   → Router(Routes::all()) 显式路由表匹配
   → Middleware（console / admin / csrf / same-origin）
   → Controller → Service（业务不变量/归属/配额/签名/审计）→ Repository（PDO 预处理/事务）
   → Storage 适配器（local / s3）或 Redis / Queue
   → View（layouts + partials + pages）或 Response::json/html/redirect
```

- **路由**：全部 URL（含旧兼容 URL）在 `src/Http/Routes.php` 显式声明；旧的 `cofd/`、`admin/`、`apicommand/`、`console/`、`files/`、`main/` 等物理目录与 `config.php`、`setting.php` 根文件已移除。
- **中间件**：`console`（会话 uid → `$request->attribute('uid')`）、`admin`（馆长会话）、`csrf`（后台写操作/支付发起/工具页写操作）、`same-origin`（API/上传/分享配置）。鉴权/CSRF 失败会写审计记录。
- **身份**：服务端权威，请求体 `userid` 全部忽略；API/上传用加密 token 与绑定 uid 校验。
- **模板**：`views` 内无 `<style>` 块，统一使用 `public/ast/ui/{tokens,brand,components,console,admin}.css` 与主题变量；暗色通过 `data-theme` + localStorage + `prefers-color-scheme`。
- **存储**：`StorageManager::forUpload()` 按本地剩余空间或 `strategy=s3`/`CSD_S3_FORCE=1` 选择适配器；记录前缀 `s3::>` 标识对象存储；TLS 校验始终开启，CA 可来自配置 `cacert`、`CSD_S3_CA_BUNDLE`、`CSD_CA_BUNDLE` 或 `private/certs/cacert.pem`。
- **队列**：Redis List/ZSet/死信 + `bin/worker.php` 常驻消费；支持延迟、指数退避重试、死信、状态查询与指标。

---

## 5. 双平面令牌租约传输（DPTL）

设计目标：PHP 控制面只做鉴权、配额预占、Redis 原子状态迁移、短时签名与令牌桶；文件字节由浏览器直连对象存储，避免长请求占满 PHP worker 与 `sleep` 限速。

### 5.1 上传

- **直传（S3）**：`POST /upload/init`（5 MB/片，上限后台「上传限制」可配、默认 100 MB）返回 `upload_id` 与分片预签名 PUT URL（1 小时有效）；客户端并发 PUT；`POST /upload/complete` 以 S3 `ListParts` 为权威校验片号/大小，合并后读取真实对象前 64 字节做内容安全校验，再事务落库/释放配额预占/入队缩略图。`{upload_id, abort:true}` 可中止并释放配额；超时由 `CleanupUploadsJob` 清理并 abort multipart。
- **代理兼容**：`POST /upload/` 仍保留；会话由 `UploadSessionStore` Redis Lua 原子状态机维护，支持并发/乱序/幂等登记与区间重叠拒绝，失败不误杀其它分片。
- **浏览器**：`public/ast/ui/transfer.js` 的 `CSDTransfer.upload()` 优先走直传（并发 3 片、进度聚合、失败自动 abort）；当目标为本地存储、init 返回 `mode=proxy` 时自动回退 `/upload/` 代理分片。控制台上传页 `/console/upload.php` 已接入。

### 5.2 下载

`GET /files/lease.php` 返回短时租约：

- 首次请求（控制台/分享空间）：`id=<加密文件ID>&pwd=<提取码>`；复用 `FileService::prepareDownload` 的提取码/访客次数/流量计费校验，签发 HMAC 票据。
- 首次请求（分享链接）：`share=<链接token>[&file=<加密文件ID>]`；校验链接有效期/撤销/访问密码/下载权限/文件范围，复用 `prepareLinkDownload`；续租时重新校验链接状态，撤销或过期立即失效。
- 续租：`ticket=<票据>&offset=<字节偏移>`；VIP 不限速按整段 ≤8 MB 签发；限速用户按 Redis Lua 令牌桶（`burst=max(64KB,min(8MB,2×rate))`、`minGrant=min(desired,max(16KB,ceil(rate)))`）原子充能消费，令牌不足返回 `wait_ms`，客户端等待后再请求，PHP 不 sleep。
- 票据约束（v3）：票据与签发主体绑定（匿名票仅匿名可用），跨主体/篡改签名返回 401；`offset` 必须衔接上次授权末尾（否则 409），Redis Lua 原子推进 `hi` 防止旧票重放；`granted/max_bytes` 累计配额、`max_renew` 续租上限；票据 10 分钟滑动有效期、预签名 URL 60 秒；每次授权写 `lease_grant` 审计，发放限流 300/min，IP/UA 变化只记 `lease_anomaly` 不硬拒。`kid` 随票签发，配合 `app_keys` 旧密钥环可灰度轮换。
- 数据面 URL 为 **Range 绑定预签名**：`Range` 头纳入 SigV4 签名，缺少/扩大/缩小 Range 均返回 403；客户端必须严格按 `leases[0].range` 发起请求。
- 非 S3 文件返回 `mode=proxy` 与代理地址（`/files/?...` 或 `/shared/<token>/download`），浏览器自动回退原代理下载。
- 浏览器：控制台下载按钮（`console-file.js`）、分享空间下载（`godi.js`）、分享链接下载按钮（`transfer.js` 自动接管 `[data-lease-download]`）均已切换为租约优先；匿名访客仍受“5 MB 单文件 + 25 KB/s 限速档”限制，普通非 VIP 登录用户按下载档位限速。

---

## 6. 安装与部署

> 安装/升级前请先备份现有数据库与 `storage/`、`private/`。

1. 配置 Web 根：

   - **Apache**：`DocumentRoot /path/to/clousuimonisk/public`，启用 `mod_rewrite`；或沿用根目录 `.htaccess`（把 `/ast`、`/yhxplus` 转发到 `public/`，其余请求交给 `public/index.php`）。
   - **Nginx**：`root /path/to/clousuimonisk/public;`，`try_files $uri $uri/ /index.php?$query_string;`，所有 `.php` 交给 `public/index.php`；配置示例见仓库 `nginx.htaccess`。
2. 目录权限：Web 进程对 `storage/`、`private/logs/`、`private/settings.php`、`private/db.php` 可写；`private/` 与 `storage/` 不应被 Web 直接访问。
3. 安装向导：访问 `/install/` 进入安装页（`views/pages/install`）；`install/call.php` 写入 `private/db.php` 与管理员账号并自动补齐迁移、生成 `install.lock`。安装完成后应删除或重命名 `install/` 入口并保留 `install.lock` 阻断重复安装。
4. 手工安装/升级：`php migrations/migrate.php status` 查看版本、`php migrations/migrate.php up` 应用迁移、`down` 回滚单个版本、`all` 全部升级；迁移使用 `GET_LOCK` 互斥，支持 `--database=` 指定测试库。
5. 启动后台任务：
   ```bash
   php bin/worker.php                         # 常驻消费队列（建议 systemd/supervisor 守护）
   # crontab 示例
   * * * * *  php /path/to/clousuimonisk/bin/monitor.php --alert --quiet
   0 * * * *  php /path/to/clousuimonisk/bin/schedule-jobs.php
   ```
6. 首次使用：访问 `/` 完成入馆验证 → `/console/login.php` 注册/登录 → `/console/upload.php` 上传；馆长入口 `/admin/login.php`。

---

## 7. 配置说明

### 7.1 密钥与运行配置（`private/`，Web 根外）

`private/config.php`：

| 键 | 用途 | 环境变量覆盖 |
|---|---|---|
| `app_key` | 加密 ID/票据派生、兼容历史数据 | `CLOUD_APP_KEY` |
| `app_keys` | 密钥轮换期间旧密钥环（数组） | — |
| `api_token` | 注册/登录/API 入口令牌校验 | `CLOUD_API_TOKEN` |
| `pay_key` | 支付配置加解密 | `CLOUD_PAY_KEY` |
| `redis` | Redis 连接（host/port/password） | `CLOUD_REDIS_HOST/PORT/PASSWORD` |
| `security.allow_preview_harness` | 测试预览开关（生产保持 `false`） | — |
| `logs.dir` | 日志目录（默认 `private/logs`） | — |

> 仓库内 `private/config.php` 与 `private/settings.php` 含有历史默认占位密钥（用于兼容既有加密数据与本地测试）。**生产部署必须通过环境变量覆盖 `CLOUD_APP_KEY`、`CLOUD_API_TOKEN`、`CLOUD_PAY_KEY`、`CLOUD_REDIS_PASSWORD`，并在评估历史加密数据后执行密钥轮换**。`private/s3.local.php`、`private/certs/`、`storage/s3-bench/`、`storage/test-*`、`private/logs/` 已列入 `.gitignore`。

`private/settings.php` 主要配置段：`redis_pz`、`setting_mail_array`（SMTP）、`mail_imaps`、`rainyun_oss`（S3 兼容对象存储）、`setting_regist`（新用户默认容量/流量）、`website_array`（后台路径、`quascode`、访客限制 `notlogined/notlogined2`）、`payment`（易支付，加密存储）、`speed_download_arr`、`monitor`（监控阈值与 webhook）、`upload_limit`（单文件上传上限 `max_mb`，默认 100、范围 1~10240MB，后台「上传限制」页可改，浏览器/代理/WebDAV 共用）。修改走 `SettingsService`/`Settings::update` 原子 `var_export` 写入，后台配置表单不拼接 PHP 源码。

### 7.2 对象存储（S3 兼容）

`rainyun_oss` 段或环境变量：

| 变量 | 说明 |
|---|---|
| `CSD_S3_ENDPOINT` | 例如 `https://cn-nb2.rains3.com` |
| `CSD_S3_BUCKET` / `CSD_S3_ACCESS_KEY` / `CSD_S3_SECRET_KEY` / `CSD_S3_REGION` | 对象存储连接与签名 |
| `CSD_S3_STRATEGY=s3` 或 `CSD_S3_FORCE=1` | 强制所有上传走对象存储（本地空间充足时默认走本地） |
| `CSD_S3_CA_BUNDLE` / `CSD_CA_BUNDLE` | 自定义 CA 包路径（Linux 未配置系统 CA 时使用） |

- S3 客户端与所有原生 cURL 始终开启 TLS 校验（CA 未找到时退回系统默认证书库）。
- 本地开发验证真实 S3 时可把凭据放在被忽略的 `private/s3.local.php`（仅 `tests/tools` 读取），不要写入源码或文档。
- 浏览器直传依赖桶 CORS 允许 `PUT/GET/HEAD/OPTIONS` 及 `Range`/`Content-Type` 头；Rains3 测试桶 CORS 为 `*`，生产请限制为业务域名。

### 7.3 监控阈值

`private/settings.php` 的 `monitor` 段（缺省值在 `MonitorService::DEFAULTS`）：`window_minutes`(5)、`http_5xx_min`(3)、`http_5xx_rate`(0.05)、`http_5xx_min_requests`(20)、`php_fatal_min`(1)、`php_warning_min`(20)、`php_error_rate`(0.05)、`php_rate_min_requests`(20)、`queue_ready_max`(100)、`queue_delayed_max`(200)、`queue_dead_max`(0)、`pay_notify_fail_min`(1)、`alert_cooldown_sec`(300)、`alert_webhook`（也可用 `CSD_ALERT_WEBHOOK` 覆盖）。

---

## 8. 安全设计摘要

- **密码与会话**：bcrypt（`password_hash`）+ 旧明文/MD5 兼容升级；会话 Cookie `HttpOnly + SameSite=Lax + Secure(HTTPS)`，登录/改密 `session_regenerate_id`/会话纪元；`console`/`admin` 鉴权由路由中间件统一。
- **CSRF/限流**：后台写操作与工具页写操作校验 CSRF；登录/注册/入馆/验证码/分享密码/WebDAV 认证失败按 IP/账号双维度限流；API/上传走 token + 同源校验。
- **身份权威**：API/上传身份取自 token 绑定用户；请求体 `userid` 与服务端不一致时无效；文件/目录/分享/订单均做归属校验。
- **上传安全**：扩展名黑名单（含双扩展名）、危险 MIME/魔数（`<?php`/shebang/可执行 MIME）在代理首块与直传完成后读取真实对象前 64 字节双重校验；配额 Redis 预占 + 事务落库；上传目录权限 0755。
- **支付**：异步通知验签 + 金额/商品服务端校验 + 订单主键幂等 + 行锁发码；同步回跳不履约；对账任务对 pending 单二次查单；
- **输出与响应头**：模板输出统一 `e()` 转义；下载 `Content-Disposition` 使用 `filename*` + 净化；预览接口设置 `nosniff` 与严格 CSP；
- **配置与密钥**：配置结构化写入、密钥外置 Web 根外、`.gitignore` 隔离本机凭据与 CA；后台授权 ZIP 上传仅允许白名单文本类扩展名并解压至 `private/authorization/`。
- **静态门禁**：`tests/run-all.php` 校验无 `eval/new Function`、无 `new mysqli`、无超全局 include、无插值 SQL、无历史硬编码密钥、无 TLS 关闭、无混淆脚本、无视图 `<style>`、`public/` 仅 `index.php` 可执行 PHP。

---

## 9. 运维与可观测性

### 9.1 日志与审计

- `private/logs/app-YYYY-MM-DD.log`：JSON 行应用日志（自动脱敏 `pass/token/secret/key` 字段）与 PHP 错误/异常。
- `private/logs/audit.log` + `audit_log` 表：登录、上传/删除、分享、配置修改、后台操作、支付通知、权限/CSRF 失败等；写库失败落 `audit-fallback.jsonl`，由 `FlushAuditFallbackJob` 或 `bin/audit-search.php` 补写/检索。
- 检索：后台 `/admin/audit.php` 或 `php bin/audit-search.php --action=admin_login --limit=20`。

### 9.2 队列

- 查看状态：`php bin/queue-status.php`（ready/delayed/dead + 计数器/最近任务）；`--id=<jobId>` 查看单任务。
- 积压与死信会进入监控指标，死信同时在 `/admin/monitor.php` 显示最近记录；Worker 失败按指数退避重试，超限进入 `csd:q:dead`。

### 9.3 监控与告警

- 采集：请求总量/2xx~5xx/耗时/慢请求、5xx 路由排行、PHP 警告与致命错误、支付通知成功/失败与最近失败详情、队列积压与死信、告警历史（Redis 分钟桶保留 7 天）。
- 查看：后台 `/admin/monitor.php`（支持 5/15/60/360 分钟窗口）；机器接口 `GET /admin/monitor.php?format=json`（需馆长会话，可给内部探活/抓取服务使用）。
- 告警：`php bin/monitor.php` 输出快照 JSON；`php bin/monitor.php --alert` 评估阈值并按 key 冷却去重派发（写入告警历史、审计、日志；配置 `alert_webhook` 时 POST JSON，5 秒超时，TLS 校验开启），存在告警返回退出码 1，适合 cron/探活。`--text` 输出可读摘要。

---

## 10. API 文档

- 在线文档：`GET /api-docs.php`（或 `/apidoc.php`），包含：鉴权方式（控制台会话 / API Token / WebDAV Basic / 分享访问密码）、JSON 响应结构与状态码、`/apicommand/*` 接口表、上传（代理 + 直传 DPTL）、下载（代理 + 租约 DPTL，含分享链接租约）、分享链接、WebDAV、限流规则与 curl/JS 示例。
- 常用入口：
  - API Token 由登录后控制台页面下发（页面内 `_session_token_encdio`）；`/apicommand/*` 请求体传 `token`，服务端绑定 uid。
  - 上传：`POST /upload/init` → 分片 PUT 预签名 URL → `POST /upload/complete`（或代理 `POST /upload/`）。
  - 下载：`GET /files/lease.php`（控制台/分享空间 `id`；分享链接 `share[&file]`）→ 按 Range 直连对象存储；`GET /files/?<加密ID>&pwd=` 与 `GET /shared/<token>/download` 仍为本地存储/兼容代理路径。
- 详细协议与示例以 `/api-docs.php` 为准，路由与鉴权要求可与 `src/Http/Routes.php` 对照。

---

## 11. 备份与恢复

### 11.1 需要备份

1. **数据库**：`mysqldump --single-transaction --routines --triggers <db> > backup.sql`（包含 `user/files/dic/shares/orders/cdk/report/audit_log/migrations` 等）。
2. **本地文件与生成物**：`storage/uploads/`（本地存储对象、历史分享配置）、`storage/thumbnails/`（可重建，建议保留）、`storage/sharingconfigure/`（若存在）、`storage/exports/`（临时包可忽略）。
3. **配置与密钥**：`private/config.php`、`private/db.php`、`private/settings.php`、`private/profile.php`、`private/certs/`（若使用自定义 CA）、实际生效的环境变量清单（密钥不得写入工单/仓库）。
4. **代码版本**：当前工作区快照与 `composer.lock`（若重新部署执行 `composer install --no-dev --optimize-autoloader`）。

> Redis 保存会话、限流、上传会话、租约令牌、队列与监控桶，均可在故障后重建；**不要在运行中把 Redis 与数据库混作唯一数据源**。备份时无需备份 Redis，但恢复后用户需重新登录。

### 11.2 恢复步骤

1. 部署代码并将 Web 根指向 `public/`；恢复 `private/` 配置、环境变量与 `storage/` 数据，确认 `private/logs/` 与 `storage/` 可写。
2. 导入数据库备份；执行 `php migrations/migrate.php status`，若落后于代码则 `php migrations/migrate.php up`。
3. 清理或重启 Redis（旧 token/上传会话/队列若需保留请先评估）；重启 `php bin/worker.php` 与 cron（`schedule-jobs.php`、`monitor.php --alert`）。
4. 冒烟验证：`/api-docs.php` 200、登录/上传（直传或本地回退）/下载、分享链接、`/admin/monitor.php` 正常、`php bin/queue-status.php` 可读。
5. 安全复核：确认 `install.lock` 存在且 `install/` 不可访问、站长后台路径与密钥已覆盖默认值、`private/s3.local.php`/`private/certs/` 未被公开。

---

## 12. 测试与验证

### 12.1 一键回归（需要本机 MySQL + Redis + PHP；会自动起停 8123 测试服务）

```bat
php tests/run-all.php
```

包含：全量首方 `php -l` → 9 项静态门禁 → PHPUnit 单元/集成 → P0 定向脚本 → 迁移 up/down/up → 种子数据 → E2E（p0-http / console-auth / ui-audit / p2-e2e / p3-e2e / p4-e2e / p4-dptl-e2e / p4-security-retest）。

> **危险提示**：`tests/e2e/seed.php` 会清空当前配置数据库中的业务表并写入演示数据；**严禁对生产库运行测试**。迁移测试库需提前创建并授权：
> ```sql
> CREATE DATABASE IF NOT EXISTS `cloudsumion_migration_test` CHARACTER SET utf8mb4;
> GRANT ALL PRIVILEGES ON `cloudsumion_migration_test`.* TO '<db_user>'@'localhost';
> FLUSH PRIVILEGES;
> ```
> E2E 使用 Playwright，脚本顶部硬编码 `C:/Users/Administrator/node_modules/playwright`，在其它机器请改为本机 Playwright 路径或安装到该位置。

### 12.2 专项命令

```bat
:: UI 视觉/无障碍审计（30 页 × 3 视口 × 明/暗 = 180 截图 + 5 交互 = 185 用例；截图输出 docs/qa/screenshots，报告 docs/qa/ui-audit.json）
php -S 127.0.0.1:8123 -t public tests/e2e/router.php
php tests/e2e/seed.php
node tests/e2e/ui-audit.cjs

:: DPTL 浏览器直传/租约下载（离线 Mock S3，自动起停 18124/18125 并清理测试对象）
node tests/e2e/p4-dptl-e2e.cjs

:: 真实 S3 浏览器直传/租约下载实测（读取本机忽略文件 private/s3.local.php，不写日志/报告密钥）
set P4_REAL_S3=1 && node tests/e2e/p4-dptl-e2e.cjs

:: 安全复测（输出 docs/qa/security-retest.json）
node tests/e2e/p4-security-retest.cjs

:: 回归基线归档（截图副本 + 报告 + 用例哈希清单）
php tests/tools/archive-baseline.php --label=round6-2026-12-21

:: 监控 CLI
php bin/monitor.php --window=5 --text
php bin/monitor.php --alert --quiet

:: 真实 S3 压测（第五轮工具；需 private/s3.local.php，结束时自动清理 bench 对象）
php tests/tools/s3-bench.php probe
php tests/tools/app-bench.php direct-upload --workers=4 --files=4 --size=5 --verify=1
php tests/tools/app-bench.php lease-download --workers=4 --downloads=8 --size=5
```

### 12.3 测试数据说明

- `tests/tools/mock-s3.php` 是测试用最小 S3 服务，数据位于 `storage/test-mock-s3/`（已忽略，测试结束删除）。
- `tests/tools/p4-cleanup.php` 负责删除 `p4dptl-`/`p4local-` 前缀测试文件、分享链接与对象，快照/恢复用户容量与已用流量；`--clear-rl` 清理测试限流窗口。
- `tests/e2e/router.php` 定义 `CSD_TEST_HARNESS=true` 并启用 `/tests/e2e/*-preview.php` 视觉预览路由；生产入口 `public/index.php` 不定义该常量，相关路由 404。

---

## 13. 已知边界与未完成项

- **资源构建/CI 预算/Lighthouse（原 Q-01~Q-03）**：按项目方决定取消，不在本轮范围；当前保留 `jquery 3.3.1`、FontAwesome 等必要静态资源，旧无用资源已清理，但未做打包 hash 与预算门禁。
- **外部通道联调**：真实 SMTP 投递、真实易支付回调/查单、生产 CA/对象存储跨区配置仍需在部署窗口验证；本地测试覆盖了签名/重放/金额篡改/降级与 S3 直传/租约（Mock + 开发机真实 S3 小规模实测）。第七轮票据约束已在真实 S3 补跑：浏览器 43/43、8 并发 VIP、2 票并发限速档聚合速率仍为单档 512 KB/s、Range 防越界与测试桶 0 残留；100MB 上限实测 20 片直传 + 13 段滚动租约下载均 md5 一致，101MB 在 init 阶段被拒。
- **WebDAV**：为基础兼容子集（LOCK 不持久排他、PROPFIND Depth:infinity 按 1 处理、PROPPATCH 空成功），未做 Windows/macOS 客户端互测。
- **后台常驻服务**：`bin/worker.php`、`bin/schedule-jobs.php`、`bin/monitor.php --alert` 需由部署方配置守护/cron，否则队列任务、过期清理与告警不会自动运行。
- **密钥轮换**：已支持 `app_keys` 旧密钥环与集中配置，但历史加密数据（加密 ID/旧分享配置/旧票据）重加密需单独评估执行。
- **安全复测**：本轮为自动化探针 + 静态门禁复测并归档（`docs/qa/security-retest.json`），不等同于人工渗透测试；动态渗透与支付/对象存储生产联调仍建议上线前安排。
- **上传上限**：单文件默认 100 MB（后台「上传限制」可配 1~10240 MB）、5 MB/分片；匿名访客单文件 5 MB 且下载限速档 25 KB/s；超过 10 GB 需调整分片策略并重新评估对象存储限制。
- **监控存储**：分钟桶保留 7 天，存 Redis；持久化长期监控请对接 `?format=json` 或 webhook。

---

## 14. 版本与文档

- 架构与安全基线：P0 安全止血、P1 体验/品牌重构、P2 架构收敛、P3 功能补齐、第五轮 S3 真实链路与 DPTL 后端、第六轮浏览器 DPTL 接入 + 监控告警 + 依赖/死代码治理 + 安全复测与回归归档。
- 逐任务证据与操作记录：`docs/OPTIMIZATION-ROADMAP.md`（§8 任务卡、§12 执行记录）。
- QA 产物：`docs/qa/ui-audit.json`、`docs/qa/security-retest.json`、`docs/qa/screenshots/`、`docs/qa/baseline/`。
- 在线 API 文档：`/api-docs.php`。
