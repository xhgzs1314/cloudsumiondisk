# CloudsumionDisk / 云岚档案局

> PHP 单体架构的网盘/档案交付系统：分片与 DPTL 直传、限速流量与 VIP、分享空间与分享链接、搜索/预览/回收站/打包下载、WebDAV、后台管理、队列与监控告警。


---

## 1. 功能概览

- **账户**：注册/登录（bcrypt 密码哈希、旧明文/MD5 登录时自动升级）、服务端邮箱验证码注册与找回密码、登录/管理员限流、改密后全端退出（会话纪元 + API token 撤销）、每日签到（奖励流量方向已修正）。
- **文件**：分片上传、直传对象存储（DPTL）、断点/乱序安全会话、配额预占与事务落库、文件/目录管理、标签、目录图标、在线预览（图片/文本/视频 Range）、回收站（软删除 30 天）、批量移动/删除、队列 ZIP 打包下载；单文件支持重命名、提取码、标签、个人备注与星标，可在清单中按星标筛选。
- **下载与流量**：提取码、访客次数、VIP/普通用户流量计费、限速档位；S3 文件走 DPTL 分片租约（PHP 只发短时签名与令牌，不占用 worker 等待传输），本地存储自动回退代理流式下载；后台可配置优先存储位置（默认 OSS 优先，可选本地优先，目标不可用自动回退）。
- **分享**：分享空间配置数据库化（顶部标题、清单标题、交付凭证与提示、凭证/清单背景、公告、卷首语、页脚落款、主题配色、清单布局、排序方式、元信息/公告展示开关、在线预览开关）；分享链接支持单文件、单目录以及多文件/多目录批量筛选创建，可设置开放对象（所有人/仅登录用户）、有效期、访问密码与 `view`/`download` 权限，已生成的链接可调整开放对象、权限模型、有效期与访问密码，支持撤销、访问计数、过期/撤销状态页。
- **支付**：易支付下单、异步通知唯一履约（签名校验 + 商品服务端定价 + 订单主键幂等 + 金额校验）、同步回跳只展示、订单对账降级与用户订单页。
- **管理后台**：馆长登录、配置管理（结构化写入 `private/settings.php`）、用户/文件/举报/CDK/订单、审计检索、运行监控（错误率/5xx/队列/支付通知失败/告警）。
- **多匙接入（MultiKey V1）**：文件级双独立公钥（A 半规则根 `pk_A` + B 半见证根 `pk_B`）互谓不透明认证；A 半由开发者持 `sk_A` 离线预签渠道证书 `A_attest`，B 半由独立见证签名服务（独立进程/密钥域，持有 `sk_B`）现场签发一次性 `B_token`，下载端持渠道 `sk_c` 现场合成一次性 `proof`（锚点 `S`/`cert_id`）；challenge 响应公开下发 `pk_a` 与服务端时间 `server_time` 供客户端独立校准与计算；认证成功返回与现有 DPTL 租约首包同构的结果并复用既有下载/计费/限速链路；支持控制台单文件双公钥配置/轮换/停用（禁止两半同公钥）与渠道证书撤销；浏览器 SDK 支持结构化错误、409 自动重试与服务端时间校准。
- **协议与集成**：API Token（`/apicommand/*`）、WebDAV 基础子集（`/dav`）、多匙接入（`/files/mk-challenge.php`、`/files/mk-auth.php` 与控制台 `/console/multikey/*`）、独立 API 文档 `/api-docs.php`、多匙开发者接入指南 `/multikey-docs.php`。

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
  ast/                      业务 CSS/JS 与保留的静态库（jquery 3.3.1、fontawesome、sweetalert2.all.js、message.min.js、preview/console/transfer 脚本、silent-auth.js 静默验证、语言字典）
bootstrap.php               自动加载（App\ PSR-4 + vendor/autoload）、常量、错误处理、监控请求生命周期
src/
  Http/                     Router、Routes（显式路由表）、Request、Response、Middleware、HttpException
  Controllers/              Home/Main/Auth/Console/ConsoleTool/Share/Download/Lease/Preview/Files/Upload/Token/Api/Admin/Payment/Mail/Install/Dav/Docs/Error/TestHarness/MultiKey
  Services/                 Auth/File/Upload/UploadSessionStore/DownloadLease/Quota/Share/Search/Preview/RecycleBin/Export/WebDav/EmailCode/Payment(+Payment/EpayCore)/Audit/Mail/Settings/Profile/Cdk/Report/Thumbnail/Monitor/MultiKeyService/MultiKeyWitnessClient
  Repositories/             PDO 预处理仓储（User/File/Directory/Share/Order/Cdk/Audit/Report/MultiKey）
  Storage/                  StorageInterface、LocalStorage、S3Storage、RangeSignatureV4、StorageManager
  Jobs/                     Redis 队列 Queue、Worker、任务：CleanupUploads/CleanupTempFiles/CleanupTrash/FlushAuditFallback/ReconcileOrders/GenerateThumbnail/BuildZip
  Support/                  Config/Settings/Database/RedisClient/Logger/ErrorHandler/Session/Csrf/SilentAuth/Security/Validator/Password/Challenge/Crypto/RateLimiter/ConfigWriter/View/Metrics/MultiKeyCrypto
views/
  layouts/                  public / app（控制台）/ admin 三套布局
  partials/                 header/footer/sidebar-console/sidebar-admin/empty/loading/toast
  pages/                    全部页面（落地页/首页/认证/控制台/分享/分享链接/后台/错误/安装/API 文档/多匙指南/结果页）
private/                    配置与日志（Web 根外，勿入库真实密钥）
  config.php                app_key / api_token / pay_key / redis / app_keys / security / logs
  db.php                    数据库连接
  settings.php              站点运行配置（OSS、SMTP、注册配额、网站参数、支付、限速档位、monitor）
  profile.php               馆长署名
  certs/                    CA 包（可选，忽略）
  s3.local.php              本机 S3 测试凭据（仅 tools 使用，忽略）
  logs/                     应用/审计/测试日志（忽略）
storage/                    Web 根外运行数据（uploads 本地文件、thumbnails、exports、test-tmp 等，按部署备份）
migrations/                 可逆迁移（初始表、支付幂等、架构收敛、功能补齐、公告空间展示开关、分享空间数据库化/分享链接多对象/文件备注星标、多匙 V1 双公钥策略/撤销表、schema.sql、migrate.php）
bin/                        worker.php、schedule-jobs.php、monitor.php、queue-status.php、audit-search.php、mk-keygen.php（多匙离线 keygen/channel/cert）、mk-witnessd.php（独立见证签名服务）
tests/                      unit/、integration/、e2e/、tools/（Mock S3、DPTL 压测、清理与基线归档）
examples/multikey/          Python/Rust 多匙客户端参考实现（channel/cert/auth，含独立公开派生规则与租约下载）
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
- **存储**：`StorageManager::forUpload()` 按后台「优先存储位置」（`storage_priority.priority`，默认 `oss`，可选 `local`；优先目标不可用自动回退另一侧；环境变量 `CSD_STORAGE_PRIORITY` 可覆盖；`strategy=s3`/`CSD_S3_FORCE=1` 仍强制对象存储）选择适配器，代理上传、直传初始化与 WebDAV PUT/COPY 共用；记录前缀 `s3::>` 标识对象存储；TLS 校验始终开启，CA 可来自配置 `cacert`、`CSD_S3_CA_BUNDLE`、`CSD_CA_BUNDLE` 或 `private/certs/cacert.pem`。
- **分享数据模型**：分享空间个性化配置存数据库 `share_spaces`（旧版 `storage/uploads/<uid>/drivenormalpz.afikconfig` 由迁移导入数据库，运行期不再读取文件）；分享链接对象清单存 `share_link_items`（单对象链接兼容 `shares.resource_type/resource_id`）；文件备注与星标存 `files.remark` / `files.starred`。
- **队列**：Redis List/ZSet/死信 + `bin/worker.php` 常驻消费；支持延迟、指数退避重试、死信、状态查询与指标。

---

## 5. 双平面令牌租约传输（DPTL）

设计目标：PHP 控制面只做鉴权、配额预占、Redis 原子状态迁移、短时签名与令牌桶；文件字节由浏览器直连对象存储，避免长请求占满 PHP worker 与 `sleep` 限速。

### 5.1 上传

- **直传（S3）**：`POST /upload/init`（5 MB/片，上限后台「上传限制」可配、默认 100 MB）返回 `upload_id` 与分片预签名 PUT URL（1 小时有效）；客户端并发 PUT；`POST /upload/complete` 以 S3 `ListParts` 为权威校验片号/大小，合并后读取真实对象前 64 字节做内容安全校验，再事务落库/释放配额预占/入队缩略图。`{upload_id, abort:true}` 可中止并释放配额；超时由 `CleanupUploadsJob` 清理并 abort multipart。目标存储由「优先存储位置」决定：默认 OSS 优先，本地优先或 OSS 未配置时走本地代理分片，本地空间不足时回退 OSS。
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

### 5.3 多匙接入（MultiKey V1）

核心是「A/B 双独立公钥根 + `S`/`cert_id` 互谓交叉锁定 + 下载端现场一次性合成 proof」，是取得现行 DPTL 租约的**前置认证**，不改票据核心、租约协议、Range 签名与 S3 交付；认证成功返回与 `/files/lease.php` 首次签发同构的首包，可无缝交给 `CSDTransfer`。

- **三方与密钥分离**：A 半规则根 `pk_A` 由开发者在控制台配置（`sk_A` 仅开发者离线持有，用 `bin/mk-keygen.php cert` 预签不含会话量的 `A_attest` 渠道证书）；B 半见证根 `pk_B` 配到文件策略，`sk_B` 只存在独立见证签名服务进程（`php -S 127.0.0.1:8130 bin/mk-witnessd.php`，密钥来自 `CSD_MK_WITNESS_SK_FILE` 独立密钥库或 `CSD_MK_WITNESS_SK_B` 环境变量）；下载端只持有渠道私钥 `sk_c`（`bin/mk-keygen.php channel` 生成，多个渠道 = 多把钥匙）；本站数据库 `mk_policies` 只存 `pk_a/pk_b` 与状态，`mk_revocations` 只存撤销记录。
- **认证链路**：`GET /files/mk-challenge.php?f&ch&pk_c`（响应含 `challenge`、`kid_a`、`kid_b`、`pk_a`、`family`、`algo`、`S`、`B_token`、`expires_at`、`server_time`、`ttl:60`，服务端经窄接口向独立见证服务取 `B_token`，Redis 一次性记录 challenge/B_token，TTL 60s）→ 下载端现场计算 `S`/`cert_id`/`feat` 并用 `sk_c` 签 `proof` → `POST /files/mk-auth.php`（验证式 1~7：查策略 → 验 `P_B` → 验 `P_A` → 验 proof → 重算 feat → Redis Lua 原子核销 → 弱绑定异常审计 → 调用既有下载校验签发租约首包）。错误码统一受控中文：401 接入凭证未通过验证 / 403 接入凭证已不可用 / 409 接入验证已过期，请重试 / 429 接入请求过于频繁，请稍后再试 / 503 接入服务暂时不可用，请稍后再试；Redis 或见证服务不可达时受控 503，**绝不降级、绝不由主应用本地兜底签发 `B_token`**。
- **算法族与特征**：A 半算法族、衍生位码与 `feat` 公开可推导（`src/Support/MultiKeyCrypto.php` 与浏览器 SDK `public/ast/ui/multikey-client.js` 逐字节一致），不构成安全边界；真正阻断离线伪造的是双根分离与 B 半现场一次性票据。A/B 双根互不派生、互不背书；配置时禁止 `pk_a` 与 `pk_b` 相同；`kid_a`/`kid_b` 使用独立域前缀 `csd-mk-v1-kidA|`/`csd-mk-v1-kidB|`。`A_attest` 仅接受 `cap=["download"]` 与受控的 `caveats` 字段类型。
- **控制台**：文件管理 → 设置弹窗「接入策略」区块可配置/轮换双公钥（硬切换，旧凭证立即失效）、停用策略、按 `cert_id` 或 `channel_id` 撤销单渠道证书；保存后状态栏显示 `file_id`（用于离线签发证书）与 `kid_a/kid_b/family`；换任一公钥后需重新发布客户端证书。UI 明示「sk_A 由开发者保管、sk_B 由独立见证服务保管、sk_c 由下载端持有，本站只存两个公钥」。
- **浏览器 SDK**：`public/ast/ui/multikey-client.js` 暴露 `MultiKey.authenticate({f, ch, cert, sk_c, pk_a?, pwd?, csrfToken?, maxAttempts?})` 与 `MultiKey.download(...)`（认证后把租约首包交给既有 `CSDTransfer.download({leaseFirst})` 完成下载）；`pk_a` 由 challenge 响应公开下发，默认无需传入（显式传入时校验与策略一致），`cert` 为 `A_attest` 对象或 JSON 字符串，`sk_c` 为渠道私钥 base64url。`proof.ts` 使用服务端 `server_time` 校准；错误为带 `status/code/retryable/message` 的结构化错误；遇 409 默认自动重新获取 challenge 重试一次（`maxAttempts` 1~3）；429/503 标记可退避重试但不自动循环。
- **审计动作**：`mk_challenge`、`mk_btoken`、`mk_auth_ok`、`mk_auth_fail`、`mk_rotate`、`mk_revoke`、`mk_anomaly`（弱绑定变化只记异常不硬拒）。
- **路由**：`GET /files/mk-challenge.php`（same-origin）、`POST /files/mk-auth.php`（same-origin + csrf）、`POST /console/multikey/{config,rotate,revoke}.php`（console + csrf）；详细契约见 `/multikey-docs.php`（完整开发者接入指南）与 `/api-docs.php` 多匙接入章节。

---

## 6. 安装与部署

> 安装/升级前请先备份现有数据库与 `storage/`、`private/`。

1. 配置 Web 根：

   - **Apache**：`DocumentRoot /path/to/clousuimonisk/public`，启用 `mod_rewrite`；或沿用根目录 `.htaccess`（把 `/ast` 转发到 `public/ast/`，其余请求交给 `public/index.php`）。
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
| `multikey_witness_url` | 多匙独立见证签名服务地址（默认 `http://127.0.0.1:8130/sign`） | `CSD_MK_WITNESS_URL` / `MULTIKEY_WITNESS_URL` |
| `multikey_witness_token` | 可选，主应用调用见证服务的共享令牌（请求头 `X-MK-Witness-Token`） | `CSD_MK_WITNESS_TOKEN` / `MULTIKEY_WITNESS_TOKEN` |
| `logs.dir` | 日志目录（默认 `private/logs`） | — |

> 仓库内 `private/config.php` 与 `private/settings.php` 含有历史默认占位密钥（用于兼容既有加密数据与本地测试）。**生产部署必须通过环境变量覆盖 `CLOUD_APP_KEY`、`CLOUD_API_TOKEN`、`CLOUD_PAY_KEY`、`CLOUD_REDIS_PASSWORD`，并在评估历史加密数据后执行密钥轮换**。`private/s3.local.php`、`private/certs/`、`storage/s3-bench/`、`storage/test-*`、`private/logs/` 已列入 `.gitignore`。

`private/settings.php` 主要配置段：`redis_pz`、`setting_mail_array`（SMTP）、`mail_imaps`、`rainyun_oss`（S3 兼容对象存储）、`storage_priority`（优先存储位置 / 后台项「优先存储单位」`priority`：`oss` 默认 / `local`，后台「存储优先」页可改；仅影响新上传，已有文件保持原存储位置）、`setting_regist`（新用户默认容量/流量）、`website_array`（后台路径、`quascode`、访客限制 `notlogined/notlogined2`）、`payment`（易支付，加密存储）、`speed_download_arr`、`monitor`（监控阈值与 webhook）、`upload_limit`（单文件上传上限 `max_mb`，默认 100、范围 1~10240MB，后台「上传限制」页可改，浏览器/代理/WebDAV 共用）。修改走 `SettingsService`/`Settings::update` 原子 `var_export` 写入，后台配置表单不拼接 PHP 源码。

### 7.2 对象存储（S3 兼容）

`rainyun_oss` 段或环境变量：

| 变量 | 说明 |
|---|---|
| `CSD_S3_ENDPOINT` | 例如 `https://cn-nb2.rains3.com` |
| `CSD_S3_BUCKET` / `CSD_S3_ACCESS_KEY` / `CSD_S3_SECRET_KEY` / `CSD_S3_REGION` | 对象存储连接与签名 |
| `CSD_S3_STRATEGY=s3` 或 `CSD_S3_FORCE=1` | 强制所有上传走对象存储（本地空间充足时默认走本地） |
| `CSD_S3_CA_BUNDLE` / `CSD_CA_BUNDLE` | 自定义 CA 包路径（Linux 未配置系统 CA 时使用） |
| `CSD_STORAGE_PRIORITY=oss\|local` | 覆盖后台「优先存储位置」设置，决定新上传默认落点 |

- S3 客户端与所有原生 cURL 始终开启 TLS 校验（CA 未找到时退回系统默认证书库）。
- 本地开发验证真实 S3 时可把凭据放在被忽略的 `private/s3.local.php`（仅 `tests/tools` 读取），不要写入源码或文档。
- 浏览器直传依赖桶 CORS 允许 `PUT/GET/HEAD/OPTIONS` 及 `Range`/`Content-Type` 头；Rains3 测试桶 CORS 为 `*`，生产请限制为业务域名。

### 7.3 监控阈值

`private/settings.php` 的 `monitor` 段（缺省值在 `MonitorService::DEFAULTS`）：`window_minutes`(5)、`http_5xx_min`(3)、`http_5xx_rate`(0.05)、`http_5xx_min_requests`(20)、`php_fatal_min`(1)、`php_warning_min`(20)、`php_error_rate`(0.05)、`php_rate_min_requests`(20)、`queue_ready_max`(100)、`queue_delayed_max`(200)、`queue_dead_max`(0)、`pay_notify_fail_min`(1)、`alert_cooldown_sec`(300)、`alert_webhook`（也可用 `CSD_ALERT_WEBHOOK` 覆盖）。

---

## 8. 安全设计摘要

- **密码与会话**：bcrypt（`password_hash`）+ 旧明文/MD5 兼容升级；会话 Cookie `HttpOnly + SameSite=Lax + Secure(HTTPS)`，登录/改密 `session_regenerate_id`/会话纪元；`console`/`admin` 鉴权由路由中间件统一。
- **CSRF/限流**：后台写操作与工具页写操作校验 CSRF；登录/注册/入馆/验证码/分享密码/WebDAV 认证失败按 IP/账号双维度限流；API/上传走 token + 同源校验。
- **身份权威**：API/上传身份取自 token 绑定用户；请求体 `userid` 与服务端不一致时无效；文件/目录/分享/订单均做归属校验。分享链接开放对象为「仅登录用户」时，落地页、预览、代理下载与租约下载均校验控制台登录态；文件备注与星标仅所有者可见，不进入公开清单、分享空间或他人视图。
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

- 在线文档：`GET /api-docs.php`（或 `/apidoc.php`），包含：鉴权方式（控制台会话 / API Token / WebDAV Basic / 分享访问密码）、JSON 响应结构与状态码、`/apicommand/*` 接口表、上传（代理 + 直传 DPTL）、下载（代理 + 租约 DPTL，含分享链接租约）、分享链接、WebDAV、多匙接入概要（A/B 双独立公钥、算法族/`S`/`cert_id`/`feat` 派生、`A_attest`/`proof` 格式、控制台配置/轮换/撤销端点、错误码与浏览器 SDK）、限流规则与 curl/JS 示例。
- 多匙完整开发者接入指南：`GET /multikey-docs.php`，逐字段说明编码与 canonical JSON、公开派生公式、`A_attest`/`B_token`/`proof` 契约、challenge/auth/控制台接口、失败提示与重试、轮换撤销、非浏览器会话要求、浏览器 SDK 结构化错误以及 Python/Rust 参考实现用法；§11 提供受控下载 `GET /multikey-docs/download.php?type=python|rust|all`（Python 单文件、Rust 源码 zip、全部示例 zip，白名单读取 Web 根外源码，非法 type/路径穿越 404）。
- 常用入口：
  - API Token 由登录后控制台页面下发（页面内 `_session_token_encdio`）；`/apicommand/*` 请求体传 `token`，服务端绑定 uid。
  - 上传：`POST /upload/init` → 分片 PUT 预签名 URL → `POST /upload/complete`（或代理 `POST /upload/`）。
  - 下载：`GET /files/lease.php`（控制台/分享空间 `id`；分享链接 `share[&file]`）→ 按 Range 直连对象存储；`GET /files/?<加密ID>&pwd=` 与 `GET /shared/<token>/download` 仍为本地存储/兼容代理路径。
- 详细协议与示例以 `/api-docs.php` 为准，路由与鉴权要求可与 `src/Http/Routes.php` 对照。
- 分享链接：`POST /console/sharelinks.php` 支持 `items[{resource_type,resource_id}]` 多对象创建与 `audience(public|login)`，`POST /console/sharelink/update.php` 可调整开放对象、权限、有效期与访问密码。文件个性化：`/apicommand/update/` 支持 `remark`、`starred`，`/apicommand/starfile/` 用于切换星标。

---

## 11. 备份与恢复

### 11.1 需要备份

1. **数据库**：`mysqldump --single-transaction --routines --triggers <db> > backup.sql`（包含 `user/files/dic/shares/share_link_items/share_spaces/orders/cdk/report/audit_log/migrations` 与多匙 `mk_policies/mk_revocations` 等）。
2. **本地文件与生成物**：`storage/uploads/`（本地存储对象；旧版分享空间文件配置已迁移至数据库，如仍存在可保留备份）、`storage/thumbnails/`（可重建，建议保留）、`storage/sharingconfigure/`（若存在）、`storage/exports/`（临时包可忽略）。
3. **配置与密钥**：`private/config.php`、`private/db.php`、`private/settings.php`、`private/profile.php`、`private/certs/`（若使用自定义 CA）、实际生效的环境变量清单（密钥不得写入工单/仓库）。多匙的 `sk_A`（开发者侧离线保管）、`sk_c`（客户端渠道密钥）与 `sk_B`（独立见证服务密钥库，如 `CSD_MK_WITNESS_SK_FILE` 指向的文件）**不进入**主应用数据库与 `private/` 主配置；`sk_B` 只由独立见证服务所在信任域单独保护与备份。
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
:: UI 视觉/无障碍审计（31 页 × 3 视口 × 明/暗 = 186 截图 + 5 交互 = 191 用例；截图输出 docs/qa/screenshots，报告 docs/qa/ui-audit.json）
php -S 127.0.0.1:8123 -t public tests/e2e/router.php
php tests/e2e/seed.php
node tests/e2e/ui-audit.cjs

:: DPTL 浏览器直传/租约下载（离线 Mock S3，自动起停 18124/18125 并清理测试对象）
node tests/e2e/p4-dptl-e2e.cjs

:: 多匙 V1 全流程 E2E（自动起停 18126/18127/18128 与独立见证服务，含 pk_a 下发/时钟校准/409 重试/轮换/撤销/停机 503 与清理）
node tests/e2e/multikey-v1-e2e.cjs

:: 真实 OSS/S3 多匙全流程 E2E（读取 private/s3.local.php，自动上传并清理测试对象，校验无残留）
set MK_REAL_S3=1 && node tests/e2e/multikey-v1-e2e.cjs

:: 多匙 V1 单元/集成测试 T-01~T-18
php tools/phpunit.phar --configuration phpunit.xml --filter MultiKeyV1Test

:: 多匙 Python/Rust 跨语言示例验证（自动起停应用/Mock S3/独立见证服务，校验逐字节下载与负向错误）
cargo build --release --manifest-path examples/multikey/rust/Cargo.toml
node tests/e2e/multikey-lang-examples.cjs

:: 真实 S3 浏览器直传/租约下载实测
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

- `tests/tools/mock-s3.php` 是测试用最小 S3 服务，数据位于 `storage/test-mock-s3/`。
- `tests/tools/p4-cleanup.php` 负责删除 `p4dptl-`/`p4local-` 前缀测试文件、分享链接与对象，快照/恢复用户容量与已用流量；`--clear-rl` 清理测试限流窗口。
- `tests/tools/mk-e2e-prep.php` 负责准备/清理多匙 E2E 测试文件 `MKV1E2E`（支持 `--real --payload` 上传到真实 S3 并在清理时校验对象已删除）、`--set-policy` 写入测试策略、演示账号与 `mk_policies/mk_revocations`、`csd:mk:*` 临时状态；不触碰其它业务数据。
- `tests/e2e/router.php` 定义 `CSD_TEST_HARNESS=true` 并启用 `/tests/e2e/*-preview.php` 视觉预览路由；生产入口 `public/index.php` 不定义该常量，相关路由 404。

---


## 13. 变更影响面与排障

### 13.1 配置项影响面

| 变更项 | 立即影响 | 需要同步确认 |
|---|---|---|
| `private/config.php` 的 `app_key` / `api_token` / `pay_key` | 加密编号、票据签名、接口令牌、支付配置解密 | 历史加密数据需评估轮换；`app_keys` 保留旧密钥可灰度切换票据校验 |
| `private/settings.php` 的 `redis_pz` | 会话、限流、上传会话、下载租约、队列与监控桶 | 连接变更后旧令牌与上传会话可能失效，用户需重新登录 |
| `private/settings.php` 的 `upload_limit.max_mb` | 浏览器直传、代理上传与 WebDAV PUT 的单文件上限 | 不超过对象存储单片上限；已签发未完成上传按签发时上限处理 |
| `private/settings.php` 的 `storage_priority.priority`（或 `CSD_STORAGE_PRIORITY`） | 新上传文件的默认落点（默认 OSS 优先；本地优先时空间不足回退 OSS） | 仅影响改动后新上传；已有文件按 `asets` 前缀保持原位置；OSS 未配置或未就绪时自动回退本地 |
| `private/settings.php` 的 `website_array.notlogined2` | 访客上传上限 | 与全局上限是同时满足的关系，不是覆盖关系 |
| `private/settings.php` 的 `speed_download_arr` | 非 VIP 下载限速档位 | 限速档位影响续租次数与租约总量，档位调低后长文件续租次数增加 |
| `private/settings.php` 的 `monitor` | 告警阈值、冷却与通知地址 | 调整后下一个统计窗口生效 |
| `rainyun_oss` 或 `CSD_S3_*` 环境变量 | 对象存储端点、桶、凭据与 CA | 桶 CORS 必须允许业务域名的 `PUT/GET/HEAD/OPTIONS` 与 `Range` 头 |
| `CSD_MK_WITNESS_URL`（或 `multikey_witness_url`）/ `CSD_MK_WITNESS_TOKEN` | 多匙 challenge 向独立见证签名服务取 `B_token` 的地址与可选共享令牌 | 生产需与主应用分进程部署；服务不可达时多匙接口受控 503 不降级；`sk_B` 只存在于见证服务密钥库/环境变量（`CSD_MK_WITNESS_SK_FILE`/`CSD_MK_WITNESS_SK_B`），不入库、不进主应用配置 |
| 文件接入策略（控制台「接入策略」：`pk_A`/`pk_B`、轮换、停用、渠道撤销） | 仅影响该文件的多匙认证；轮换/停用立即生效（硬切换，无宽限期）；撤销按 `cert_id` 或 `channel_id` 只影响对应渠道 | 更换任一公钥后旧客户端凭证立即失效，需重新签发证书并发布客户端；策略与撤销记录是权威数据，缓存中的 challenge/B_token 记录可重建；真实凭据（`sk_A/sk_B/sk_c`）不属于本站数据 |

### 13.2 常见故障与处置

| 现象 | 判断依据 | 处置 |
|---|---|---|
| 下载请求返回 503 | 响应 `success=false` 且 HTTP 503 | 控制面依赖的缓存服务不可用；恢复后客户端重新发起首次鉴权，不要复用旧票据 |
| 下载请求返回 401 | 票据无效、过期或主体不匹配 | 丢弃票据，重新申请；跨设备或匿名/登录切换会触发主体绑定校验 |
| 下载请求返回 409 | 响应含 `expected` 字段 | 分片偏移与已授权区间不衔接；按 `expected` 重试或重新鉴权 |
| 下载地址 403 | 带 `Range` 请求被拒绝 | 地址 60 秒有效，且 `Range` 必须与服务签发的区间完全一致；重新申请租约 |
| 上传在 `complete` 阶段报缺片 | 响应含 `missing` / `mismatched` | 补传缺失片后再次提交完成；仍失败可用 `abort:true` 中止并重新上传 |
| 后台已设 OSS 优先但上传走了本地代理 | `/upload/init` 返回 `mode=proxy`，记录落本地 | 检查对象存储凭据/桶/端点是否齐全（未就绪会自动回退本地），或是否设置了 `CSD_STORAGE_PRIORITY=local` |
| 分享链接仅登录用户但访客打不开 | 落地页提示需登录，预览/下载/租约返回 403 | 属开放对象限制；访客登录后访问，或由分享者在「设置」中改为所有人 |
| 多匙认证返回 401「接入凭证未通过验证」 | 证书/证据签名、`S`/`cert_id`/`feat` 或时钟不一致 | 核对客户端 `pk_A`、证书 `rule_bits`/`pk_c`/`channel` 与 `file_id`；确认使用 challenge 返回的 `pk_a` 与 `server_time` 计算，且 `ts` 偏差在 ±300 秒内 |
| 多匙认证返回 409「接入验证已过期，请重试」 | challenge 或 B_token 已过期/已核销/重放 | 重新获取 challenge 并重新合成 proof；浏览器 SDK 默认自动重试一次，其他客户端按 `retryable=true` 退避重试 |
| 多匙认证返回 403「接入凭证已不可用」 | 证书或渠道已撤销、策略已停用、`max_bytes` caveat 不满足 | 检查控制台撤销记录与策略状态；如为轮换导致，用新 `sk_A` 重新签发证书并更新客户端配置 |
| 登录页提示邮箱验证不可用 | 页面提示“邮箱验证暂不可用” | 使用账号密码登录；邮箱验证需要对应的收件扩展与邮件配置 |
| 后台监控部分数据不可用 | 监控页提示部分数据暂不可用 | 不影响文件读写；检查缓存服务与后台任务运行状态 |
| 访问 `/install/` 被拦截 | 存在 `install.lock` | 这是预期行为；如需重装先备份数据并移除锁文件 |

### 13.3 数据权威与可重建边界

- **数据库是资源与业务的权威来源**：文件与目录条目、归属、配额、订单、分享链接及其对象清单、分享空间配置、文件备注/星标与审计记录以数据库为准。对象存储中的字节是文件内容权威来源；数据库记录的大小字段保留 6 位小数，与对象实际字节存在不超过 1 KB 的换算误差，下载鉴权按此容差处理。
- **缓存服务中的状态可重建**：会话、限流窗口、上传会话、下载租约进度与限速令牌、队列与监控分钟桶、多匙 challenge/B_token 一次性核销记录（`csd:mk:*`，TTL 60s）均可丢失后重建。清理缓存会导致用户重新登录、未完成上传失效与未核销的多匙认证过期，但不会损坏已落库的文件。多匙 `mk_policies`/`mk_revocations` 是策略与撤销的权威数据；`sk_A/sk_B/sk_c` 不属于本站数据。
- **后台任务是最终一致性的组成部分**：ZIP 打包、回收站到期清理、缩略图生成、审计补写与订单对账由 `bin/worker.php` 承载。守护进程未运行时，这些动作不会自动完成。
- **审计双写有回退通道**：写库失败时落 `audit-fallback.jsonl`，由 `FlushAuditFallbackJob` 或 `bin/audit-search.php` 补写；排障时应同时检查数据库与回退文件。

---

## 14. 接手者上手路径

1. 阅读 §2 运行环境与 §4 请求链路，确认站点根目录指向 `public/`，`private/` 与 `storage/` 不在 Web 可访问路径下。
2. 按 §6 完成安装或升级，确认 `install.lock` 存在，并配置 `worker.php` 守护与两个定时任务。
3. 在测试库执行 `php tests/run-all.php` 建立基线（脚本会清空测试库业务表，严禁对生产库运行）。
4. 按 §7 核对生产密钥已由环境变量覆盖，确认 `private/s3.local.php`、`private/certs/` 未公开。
5. 修改功能前先查 §5 的传输契约与 §8 的安全设计；涉及上传/下载改动时，同时跑 `p4-e2e.cjs` 与 `p4-dptl-e2e.cjs`。
