# 山海书盟后台 V2 API

**030 · 作者站内信、中文审计与 App 统计接口**　[分库增量及既有发布记录](../upgrade/README.md) · [按 22 组核对交付结果](../后台V2功能交付与验收清单.md) · [逐动作权限与回退表](ACTIONS.md) · [部署、统计与故障处置](RUNBOOK.md)。下方的旧版专项测试和性能基准保留作对照，不代表生产配置。禁止用合成库脚本初始化站点。

## 当前能力与边界

- API 前缀为 `/api/v2/admin/`，旧 Shan 后台入口保持兼容。本地开发默认使用前端 3006 端口与独立 PHP API 的 8081 端口。
- 账号、口令、角色、区域均使用原后台目录。V2 登录页直接填写原管理员账号密码；也可从已登录的旧后台进入。无需再注册、绑定或另授 V2 角色。现任总编（实际角色编码 `R103`）与原内置总管理员同等管理。专用写身份启用时，两者都能在 V2 新增管理员或编辑组、维护账号状态和组归属，以及角色区域和菜单动作。改密、删除与内置账号维护不由 V2 提供。
- `ay_v2_*` 保留审计编号、令牌、交接、操作登记、统计与审计。旧站密码仅由旧站原方法验证，不向 V2 数据库复制密码或散列。父作品与责编范围、业务开关、独立的模块数据库权限仍需满足。
- 动态菜单最多 22 项，取决于身份、授权和连接。新增业务包括编辑审稿、书友圈、普通会员与评论、充值与提现核对、渠道、月度与正式稿费单、签约、网站与搜索、栏目与内容、运营资源、App 版本、图片、运维复核和分端阅读统计。
- 新 API 当前记录登录、登出、拒绝访问、账号创建和状态变更、令牌撤销、角色变更及归档下载等事件。旧站接入范围见下文及根目录 `后台翻新与全站审计需求.md`。
- 已接入的旧作者端与部分旧后台写入口会从服务端旧会话取操作者，并写入 v2 hash chain；旧 PHP-FPM/Apache 必须单独注入 `ADMIN_V2_AUDIT_DSN/DB_USER/DB_PASSWORD`。写 bridge 故障时旧业务优先保持兼容、错误进入 PHP error log，因此在未部署连接和告警前不得声称审计可靠或完整。
- 审计 UI/API 没有删除或编辑操作。在线事件以 3 个月为边界；归档 CLI 会检查 gzip 关闭结果、完整回读解压和事件链，再在同一 DB 事务登记元数据并清理对应在线行。归档文件需备份并定期 `verify`。
- 操作审计的中文名称仅用于显示，原始事件码仍可在详情中核对。`GET /audit` 在原权限过滤、计数和分页之后按来源批量解析账号；可选字段 `actor_name` 和 `actor_name_kind`（`account` 或 `nickname`）只表示**当前**可核对的名称，不写回历史事件。无权限、身份不匹配或联系方式无法安全展示时用身份和编号。筛选仍按原编号、角色和事件码，超管的名称前缀搜索查的是历史记录标签，不是实时账号目录。
- 新增的 [原生阅读统计接入说明](RUNBOOK.md#app-协议与-flutter-接入) 与中文审计不要求新建数据表，也不依赖作者站内信开关。服务端与 Flutter 客户端需分别发布；现有已安装的旧版不会自行开始采集。

## 启动独立本地 MySQL

需要 Docker Compose、PHP 8.3+（`pdo_mysql`, `mbstring`, `zlib`，合同另需 `zip`, `dom`，图片需含 WebP 的 `gd`，原生统计需 `sodium`）与 Node 20.19+。本节最小夹具仅监听 `127.0.0.1:13306`，完整业务夹具另用无网络 Unix 套接字。

```sh
cd admin-v2-api
cp .env.example .env
# 编辑 .env，把本地测试密码换成随机值；这些值仅用于隔离开发环境。
docker compose --env-file .env up -d admin-v2-db
```

Compose 只在 MySQL 数据目录第一次初始化时创建完整 schema。已有数据卷需由 schema 所有者按顺序执行升级迁移，再部署更新的 API。以下命令明确使用本机测试连接。

```sh
set -a; . ./.env; set +a
test "$MYSQL_DATABASE" = shan_admin_v2_test && test "$ADMIN_V2_DB_PORT" = 13306 || exit 2
for migration in database/00[4-9]_*.sql database/01[0-9]_*.sql database/02[0-9]_*.sql database/030_*.sql; do
  mysql --host=127.0.0.1 --port="$ADMIN_V2_DB_PORT" --user=root -p "$MYSQL_DATABASE" < "$migration" || exit 1
done
# 下面仅限此测试容器：002 会重置测试账号的权限，必须随后运行 099。
docker compose exec -T admin-v2-db bash -s < database/002_test_grants.sh || exit 1
docker compose exec -T admin-v2-db bash -s < database/099_test_console_grants.sh || exit 1
```

查询索引的虚拟生成列兼容已有事件，保留原有哈希链字段与归档格式。升级迁移可重复执行，DDL 需要建列与建索引权限。空 V2 库先执行 `001`，再顺序 `004` 至 `030`。`002` / `003` / `099` 只用于最小测试库。作者通知表在业务库另建，见[升级说明](../upgrade/README.md)。

历史 `007` 中两个组合索引在 100 万条合成事件的本地测量中合计约增加 147.4 MiB 索引空间。这不是含 `017` 的本轮总开销。线上建索引的耗时、磁盘余量和并发影响需按实际数据量验证。

这份 Compose 与示例账号用于本机隔离测试。生产部署需要单独配置连接、权限与备份。真实凭据应由部署环境注入，Git 仅保存示例配置。

## 统一管理员登录与启动 API

不再初始化独立账号，`bootstrap-admin` 已停止提供。空库先核对迁移及[同源登录配置](RUNBOOK.md#双端开通与撤销)。开发进程可分别启动，但真实登录须在同一 HTTPS 来源反代 `/admin.php`、`/admin-v2/` 和 `/api/v2/admin/`，不能把 3006 或 8081 单独当作登录站点。

```sh
set -a; . ./.env; set +a
php -S 127.0.0.1:8081 -t public public/router.php
```

另开终端，从仓库根目录启动前端。

```sh
cd admin-v2
pnpm dev --host 127.0.0.1
```

同源登录表单为 `/admin.php?p=/Index/v2Login`（GET 取校验值，POST 使用 `login`、`resume` 或 `logout`），必须发送 `X-Shan-Console: v2`。仅 `login` 把账号密码交给原后台。原站用普通登录流程核验，`POST /api/v2/admin/auth/legacy` 消费一次性 HttpOnly 凭条。原独立 `/api/v2/admin/auth/login` 返回 410。`ADMIN_V2_TOKEN_TTL` 限 900–28800 秒，不能超过原交接剩余有效期；不提供刷新令牌。

`GET /accounts`、`GET /accounts/:原管理员ID/permissions` 和 `GET /roles` 只读原站目录，分别需要 `accounts.read` 或 `roles.read`。已退休的账号/角色写入口和个人中心改密接口均拒绝写入。数据库中保留原角色与历史主体用于审计、回退，不参加现行身份授权。030 增加 `authors.message` 后共有 97 个权限码，现行策略不授予 `accounts.manage`、`roles.manage`。

## 作者站内信

- 「作者站内信」使用 `GET /author-messages` 查询收件人、`GET /author-messages/:ucode` 核对单人，`POST /author-messages/:ucode` 发送。发送字段为 `action: "message"`、正文 `message`、当前收件人 `version`、32 位小写十六进制 `operationId` 和 `confirm: true`；不接受其他收件人或发件人字段。需 `authors.message` 和 MEMBERS，收件人为启用的作者账号（`sign<>0`、`ucode>4`）；不受作品分配、当前编辑区域限制，也不授予作者档案、作品或账号权限。
- 在旧后台「系统管理 → 系统角色 → 修改」勾选「给作者发送站内信」，也可在 V2 角色的「作者联络」分组内修改。发布初始化 `R101`、`R102`、`R103`，后续可撤销；内置恢复账号保留发信。保留 `/authors/:ucode` 的档案内单发兼容入口，仍按档案及作品范围检查。签约、推荐与正式结算的业务通知沿用各自操作权限。
- 作品和章节审稿抽屉也有「发站内信」。`GET /review/:book/message` 或 `GET /review/:book/:chapter/message` 核对当前稿件对应的启用作者；`POST` 同一路径仅接收 `message`、`version`、`operationId`、`confirm`。收件人、作品和章节标题由服务端在发送时复核，自动附标题及编号，不附正文，不更改审核／预约状态。仍需独立 `authors.message` 和对应审阅范围。作者转移后旧信仍属于旧作者，作品管理链接自动隐藏。
- `POST /contracts/:书/:合同` 的 `start`、`approve`、`reject`、`cancel` 增加必填 `message`，`manual` 只补旧资料，不接收此字段。正文均为 1–2000 个 Unicode 码点的纯文本，换行归一，拒绝空白和仅含不可见字符。发件人由后端从重新核验的账号取得，审计不存正文。网络结果不明时查原操作号，不得换号盲发。
- `/?member/tg/` 由原站会员会话鉴权。GET 只读；标记和跳转须 POST 与作者 CSRF。签约、七个展示位、正式单及自定义来信使用 [业务库通知表](../upgrade/sql/author_notice.sql)，Web/App 读者互动用站点业务连接投递；审计另用下文所述受限 `ADMIN_V2_AUDIT_*` 连接，不复用 V2 API 身份。
- **操作审计**：单发保留 `author.message.sent.intent` 和 `author.message.sent`，成功结果即送达回执。自动通知的 `author.notice.*` 分为 `contract_start/contract_approve/contract_reject/contract_cancel`、`placement/royalty`、`monthly/recommend/urge/tip/review/paragraph`。成功对象为 `author_notice`，对象编号对应收件箱行，`author_id` 是收件人 `ucode`，涉及作品时填 `book_id`。V2 事件沿用原操作号及已核验操作人（含首次审核公开书评）；Web/App 直接投递以登录会员为触发人。只表示写入收件箱，不代表已读或打款，不记录信件、评论原文或金额。重放、未插入或回滚不产生送达记录。

## 作者会员账号启停

- 该操作修改旧站 `ay_member.status`，影响该会员账号的登录及作者 API，不修改签约状态，也不是单独停用作者功能。只管理满足 `sign <> 0`、状态为 `0` 或 `1` 的作者账号。旧后台原操作继续可用。
- 升级需先执行 `database/008_author_status.sql`，再为 V2 API 账号授予 `ay_v2_author_status_operations` 的 `SELECT/INSERT/UPDATE`，不授予 `DELETE`。需同时有 `authors.read`、`authors.status.manage`，普通管理员还需原站会员修改权限及当前负责作品；写入前重查账号、权限和当前令牌。
- 写入默认关闭。显式配置 `ADMIN_V2_LEGACY_WRITE_DSN/DB_USER/DB_PASSWORD`；写入和只读连接必须用完全一致的 MySQL DSN 以及不同账号，写入身份还必须与 V2 API 数据库账号不同。写入账号对 `ay_member` 只需 `SELECT (id, ucode, status, sign)` 和 `UPDATE (status)`；联动责编另需 `SELECT (mcode,uid,acode,ucode)` 于 `ay_content`，不得授予全表写权限。启用前确认该库是预期的可写主库，表必须是 InnoDB，`id`、`ucode` 各自有完整单列唯一索引，且满足服务的字段类型检查。MyISAM 使用表内容锁，当前不能保证有界的写入等待，因此会在创建 intent 前拒绝。缺少配置时作者查询仍可用。
- `PUT /api/v2/admin/authors/{ucode}/status` 接收列表所示的 `memberId`（正整数字符串）、`expectedStatus`、目标 `status`（不同的整数 `0`/`1`）和 32 位小写十六进制 `operationId`。作者编号、记录编号和原状态均须匹配；旧站并发更改不被无条件覆盖。
- 服务先在 V2 库提交意图与审计，再向旧库执行一次带原值条件的写入，然后单独记录结果。**这不是跨库原子事务。** 意图审计失败时不写旧库；已写旧库但结果无法确定时返回 `202`，保留编号。具有当前范围权限的原操作人或超级管理员可用 `GET /authors/{ucode}/status-operations/{id}` 查询登记，以及 `POST /authors/{ucode}/status-operations/{id}/reconcile` 复核。复核可追加审计记录，但不重复写旧库；发现账号已达目标也不追认原写入归属。
- 上线应监控处于 `pending` / `uncertain` 的操作及对应 PHP error log。要回退此能力，先关闭写入配置并按操作编号核对未决项，再回退 API；保留操作登记和审计历史。此能力的旧站部署配置、表定义和线上并发尚未验证。

## 单本作品展示设置

- 作品页可修改置顶 `istop`、推荐 `isrecommend` 或头条 `isheadline`。每次只改所选的一列，沿用旧后台批量设置对单本作品的效果；不沿用旧通用字段修改入口的封面处理，不修改作品状态、专题、章节、渠道授权或稿费。推荐和头条会影响站内及 App 栏目的选书，不改变接口格式。
- `010_book_display.sql` 只应用到 V2 库，为 API 身份加授 `ay_v2_book_display_operations` 的 `SELECT/INSERT/UPDATE`，不授予 `DELETE`。需 `books.read` 和 `books.display.manage`，按原授权核对区域和责编归属；实际写入前重查用户、令牌及权限，旧库写语句同时比较作品 ID、原作者编号和原标记。
- 单独配置 `ADMIN_V2_LEGACY_BOOK_WRITE_DSN/DB_USER/DB_PASSWORD`。DSN 须与旧库只读 DSN 相同，身份须与只读、V2 API、作者启停账号分别不同；授 `ay_content` 的 `SELECT (id,uid,title,mcode,ucode,acode,istop,isrecommend,isheadline)`、`UPDATE (istop,isrecommend,isheadline)` 和 `ay_author_notice` 的 INSERT。启动前确认实际目标为预期的可写主库，`ay_content` 为 InnoDB、`id` 有可用的完整单列唯一键、标记字段支持 `0/1`，并核对是否有额外触发器或自动更新列。旧表不自动迁移；未配置时仍可查询目录，MyISAM 不写入。
- 在 `/api/v2/admin` 下，`GET /books/{id}/display` 读取当前允许的标记；`PUT` 同一路径接收 `operationId`（32 位小写十六进制）、`ownerId`（数值字符串）、`flag`（`pinned`、`recommended`、`headline`）及不同的整数 `expected`、`value`（`0/1`）。陈旧值在登记前返回 409；实际比较未命中则记为 `conflict`。意图和审计先在 V2 库提交，旧库仅一次条件写入，结果独立记账；跨库并不原子。
- `GET /books/{id}/display-operations/{operationId}` 查询登记；在该地址后加 `/reconcile` 用 POST 复核，只观察原作品和原作者名下的当前值，绝不重复写旧库。权限要求为原操作人或超级管理员且仍有记录对应的当前权限与范围。返回 202 时保留操作编号，不应以新编号重试未确认操作；复核到目标值也不等于已确认原写入归属。回退时先关闭独立写入配置、核对未决项，再回退程序，保留登记和审计历史。

## 渠道接口审计与章节目录

渠道审计和章节目录所需的新增权限及审计索引由 `005` 至 `007` 迁移添加。索引迁移为既有事件增加可索引的渠道分类和响应类型。应用回滚需先部署旧版 API，新增索引与虚拟列可在独立维护步骤中移除，事件和归档按站点留存策略保存。

- 审计支持 12 个固定接口模板：原有四个通用入口、四个黑岩入口，以及新增的四个掌阅模板（新 REST 路由与旧 `/api/zy/*.php` 兼容入口共用）。掌阅地址、授权、配置及启用步骤见[渠道分发接入与回归](../渠道分发接入与回归.md)；代码存在不意味着生产入口已启用。
- 旧站 PHP 进程需要独立注入 `ADMIN_V2_AUDIT_DSN`、`ADMIN_V2_AUDIT_DB_USER`、`ADMIN_V2_AUDIT_DB_PASSWORD`。沿用受限的审计写入身份。`CHANNEL_AUDIT_HMAC_KEY` 配置后生成 HMAC-SHA256 响应摘要，留空时使用 SHA-256。
- 每条记录保留直连 peer IP、固定接口、渠道及鉴权状态、HTTP 状态、响应业务码（如有）、字节数、耗时和摘要哈希。成功响应另带对象总数及前 50 个数字编号，适用时关联作品编号。新记录可带白名单内原因，错误或空响应不保留作品和章节编号，历史无原因显示 `—`。
- 响应分类基于有界前缀：旧渠道使用原业务包，掌阅成功直接使用数组或对象，新旧错误分别用业务码识别。字节数与哈希覆盖捕获到的完整响应；Web 服务器后续压缩会影响线上传输字节数。签名、原始参数、正文、封面及 User-Agent 均排除在审计字段之外。
- 捕获在 PHP 输出缓冲的 FINAL 阶段完成，保留原输出。审计连接或写入失败会记录到 PHP error log，渠道业务继续响应。部署需接入该错误日志的监控。连接超时与 InnoDB 行锁等待各设为 1 秒，整体审计耗时仍受网络和数据库执行时间影响。
- `GET /api/v2/admin/channel-audit` 与页面 `/admin/channel-audit` 需要 `audit.channel.read` 及有效超级管理员身份。支持接口、渠道、完整 IP、已关联作品编号、结果、响应类型和时间筛选。列表与按日统计使用相同过滤条件，按日图表显示 UTC 日期。普通角色的通用日志查询排除渠道记录，完整归档下载要求有效超级管理员身份。
- `GET /api/v2/admin/books/{id}/chapters` 同时要求 `books.read` 和 `chapters.read`。章节编号取 `ay_article.xid`，仅返回标题和状态，父作品采用 `books` 数据范围。未授权和不存在作品返回相同的 404。连接缺失或必要列不可用时返回 `connected=false`。页面从作品行的“查看目录”打开。

### 章节审核预览（只读）

- 章节目录内的“审核预览”调用 `GET /api/v2/admin/books/{id}/chapters/{xid}/review-preview`。`009` 迁移添加 `chapters.review.read`，还需要 `books.read`、`chapters.read`，三个权限对父作品各自生效的范围必须同时满足。父作品、章节和预约状态在同一旧库查询中读取，错误归属及越权和不存在相同返回 404。
- 预览与旧审核共用审批条件和预约规则，按北京时间判断立即公开、继续等待预约或当前不能审核；等于预约秒数按已到时处理。已审核待发布且预约仍有效时，预览可能仍为状态 `3`，不表示发生了写入。只返回状态、编号、必要的预约时间和判断时刻，不读取正文或标题，预览不是审稿，也不保证下一次实际审核结果。
- 连接仍是原有旧站只读账号。预览需读取 `ay_content(id,uid,mcode)`（联动时另需 `ucode,acode`）、`ay_article(id,xid,status)` 及 `ay_member_add_update(xid,update_time)`。编号和状态需为整数列，预约时间需为 `DATETIME`，并要求作品 `id` 和章节 `xid` 各自有可用单列唯一键、预约表有可用的 `xid` 前导索引。不为旧库自动建表或加索引；配置、字段或索引不符合要求时返回 503。超出旧后台 PHP 整数范围的章节编号返回 422，不预测旧站会如何修改。预览不审核、不发布、不清理预约、不改专题。实际审核独立走 `POST /review/{book}/{chapter}`，须另授正文和审核权限及 `EDITORIAL` 专用连接；关闭后保留原后台。
- 审核预览依赖相对路径 `../include/chapter-publish.fun.php`，它提供新旧后台共用的审核规则。完整 API 还引用身份交接、签约、稿费、社区等共用服务，不能只复制 `public` 或 `src` 两个目录；见[部署手册](RUNBOOK.md)。

旧站已补充账号/角色、身份资料变更、签约流转、App 渠道切换、评论及回复审核、会员认证、注册、易支付到账、Web/App 内容购买等审计钩子。Web 注册按真实插入主键从 master 回读持久化身份后记录事件。支付回调在原结算事务提交后记录首次到账，已支付订单重放保持既有响应。内容购买仅在实际购买成功后记录。

旧后台交互登录及其兼容登录入口记录成功或匿名拒绝，退出只在原服务器会话身份可核对时记录。成功和退出仅留内部账号编号、当时的角色码及直连 IP，拒绝只采用固定原因；不保存提交的账号、密码、会话值或请求头。认证与锁定规则、原响应和跳转不变。独立写入组件不可用时只记录告警，不因审计故障拒绝旧登录。上线需在旧后台 PHP 8.3+ 进程中配置已有受限的 `ADMIN_V2_AUDIT_*`，监控日志。

旧后台评论及回复的审核状态切换使用携带 `formcheck` 的 POST 表单，服务端校验操作权限及状态值，并在实际影响行后追加事件。

支付事件保留内部订单、会员、作品及章节编号和安全状态，金额仅记录是否变化。结算事件的操作者标为系统服务，受益会员独立关联。旧站审计写入失败会进入 PHP error log，业务成功响应继续按原流程返回。

社团模型已接入 Web/App 发布、编辑、软删除、点赞状态变化、首次举报及旧后台治理。事务内排队安全状态，业务提交后由独立审计身份追加事件。重复提交、点赞无变化、重复举报和回滚操作排除在事件之外。事件仅含内部编号、状态、版本和标记，正文、标题、举报备注、治理理由和图片路径均排除。审计故障会记录固定诊断，已提交的社团业务继续返回原结果。

旧预约章节发布任务在 `update.php` 保留原发布 SQL 和输出。只有成功影响行且确认旧连接是自动提交的章节才记录 `chapter.scheduled_published`（系统身份、章节编号、`3 → 1`）。预约清理、跳过和写入失败不是发布；未确认自动提交时只告警，不冒报成功。事件不回读正文、预约表单或未确认的作品归属，也不绑定触发请求的 IP 或请求头。审计使用独立连接、每组至多 50 条；发生审计故障后停止该轮入账并记录错误，不改变已完成的发布。

旧月度稿费定时任务继续使用 `cron/monthly-gf.php`，保留原计算、命令参数、业务输出和退出码。确认旧主连接自动提交后，按月份追加一条系统任务事件 `royalty.monthly.job_completed`，只带处理的统计行数（不是变更行数，重跑也可以产生记录）。有效月份的计算异常记录 `royalty.monthly.job_failed`、写入状态未确认；旧任务可能已补录流水或更新部分统计，不以失败事件推断回滚。事件不包含金额、资金或身份明细、异常原文及请求头/IP。在新后台「操作审计」选择「系统任务」，操作类型填 `royalty.monthly.job_` 即可筛选。

事务模式或不能核验提交时不记成功；启动阶段异常和未能捕获的进程终止不在本次接入范围。部署需为任务进程注入同一受限审计连接及 PHP 8.3+（`pdo_mysql`、`mbstring`），不需要新的旧库授权或数据库迁移。审计不可用时只记录诊断，保持旧任务结果；CLI 未单独配置错误日志时，诊断可能出现在标准错误中。上线仍需核查定时任务的实际进程配置。

本轮补充旧管理员本人资料/密码提交确认、社团通知已读、内容复制和批量创建回执，以及站点、设置、栏目、专题、广告、推广、链接、轮播、版本、渠道授权等成功分支。只记可核实的对象，批量插入不推测连续主键；设置提交不代表逐项变更。旧 `sq()`、`duo()` 的原 SQL 和路由不变，其 GET 可能建列，不用于只读验证。旧站桥接失败、认证启动异常、其他网关、未接入脚本及数据库外部人工操作仍可能漏记。V2 的业务写入与状态机另见[动作表](ACTIONS.md)，不能据此声称全站无盲区。

## 三个月归档与权限边界

归档 CLI 按 500 条一批反复处理，直到没有超过 3 个月的在线事件。从仓库根目录执行以下命令。

```sh
cd admin-v2-api
set -a; . ./.env; set +a
php bin/admin-v2.php archive
php bin/admin-v2.php verify       # 检查所有归档文件、SHA-256 和事件哈希链
php bin/admin-v2.php verify 12    # 只校验指定归档 id
php bin/admin-v2.php cleanup-auth # 清理 30 天前登录尝试、失效 token 和过期交接，不触碰审计事件
```

上线时应使用分离的数据库身份：

- API 账号可对审计链状态行 `SELECT/UPDATE`，对在线审计表 `SELECT/INSERT`，**不给 `UPDATE/DELETE`**；需按实际表授予用户/角色/token 业务所需的最小权限。
- 旧 PHP 作者/编辑进程使用只允许 `INSERT ay_v2_audit_events` 及读取/更新 `ay_v2_audit_chain(last_event_id,last_hash,updated_at)` 的 `shan_legacy_audit` 等独立身份；进程环境只设置 `ADMIN_V2_AUDIT_DSN/DB_USER/DB_PASSWORD`，不共享 API 或归档口令。
- `ADMIN_V2_ARCHIVE_DB_USER` 对审计链及待归档事件仅需读取/锁定能力，对 `ay_v2_audit_events` 有 `SELECT/DELETE`，对 `ay_v2_audit_archives` 有 `SELECT/INSERT`；`archive` 与全量 `verify` 还需 `INSERT ay_v2_job_receipts`。它是保留策略执行账号，密码只交给受限定时作业，不交给后台用户。
- Archive CLI 将 NDJSON gzip 写入 `ADMIN_V2_ARCHIVE_DIR`（默认 `admin-v2-api/var/audit-archives`），默认文件权限 0600。生产可将归档进程与 Web 进程设为独立系统用户，在两端设置 `ADMIN_V2_ARCHIVE_GROUP_READ=1`：预建归档服务所有、Web 组可读的 `2750`（setgid）目录，文件继承组并设为 `0640`；Web 账号不得拥有目录或有写权限，目录不得通过站点直接访问。旧 0600 文件需另行按受控流程调整组读权限。
- Web 下载 `/api/v2/admin/archives/{id}/download` 前重新验证压缩文件 SHA-256、gzip 完整性、内部与跨归档事件哈希链、首末事件及时间边界，并以已校验的同一文件句柄输出。应将归档目录备份到受控、不可被应用账号修改的存储。
- `/admin/archives` 页面按时间显示最近 100 份归档的元数据、事件数和文件摘要。文件与事件链校验在服务端下载及 CLI `verify` 时执行。
- 保留策略本身会由归档进程删除已压缩且校验成功的在线行；任何用户都没有 UI/API 删除权限。文件系统/数据库超级用户仍属于基础设施信任边界，哈希链不等同于外部 WORM 存储。
- Compose 提供 `admin-v2-retention` 容器，每小时持续重试 `archive`；生产环境仍应由受监控的 scheduler/服务管理器运行同一 CLI，并将归档目录卷挂载为非应用写入面。

## 开发测试

```sh
find src public bin -name '*.php' -print0 | xargs -0 -n1 php -l
cd ../admin-v2 && pnpm build
```

账号管理集成测试会写入随机前缀夹具，并清理测试账号/角色；审计事件按设计保留。该测试严格拒绝非 `127.0.0.1:13306/shan_admin_v2_test` 连接：

```sh
cd ../admin-v2-api
set -a; . ./.env; set +a
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/admin-accounts.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/admin-authorization-race.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/http-smoke.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/author-status.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/book-display.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/chapter-review-preview.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/auth-throttle.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/channel-audit.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/channel-capture.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/member-audit-chain.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/club-audit.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/desk-receipts.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/audit-archives.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test \
  ADMIN_V2_LEGACY_DSN='mysql:host=127.0.0.1;port=13306;dbname=shan_v2_legacy_fixture;charset=utf8mb4' \
  php tests/rbac-scope.php
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test \
  ADMIN_V2_LEGACY_DSN='mysql:host=127.0.0.1;port=13306;dbname=shan_v2_legacy_fixture;charset=utf8mb4' \
  php tests/legacy-chapters.php
```

已有隔离数据卷需要先完成 `004`–`030`，再在测试容器按 `002 → 003 → 099` 更新最小合成库及列授权（已有 `003` 记录可跳过）。这些测试严格绑定本机测试库，审计测试记录保留在测试库中。`tests/channel-capture.php` 验证真实受限身份写入、响应字节、缓冲/关闭阶段、掌阅新旧响应与原因、摘要及归档校验兼容性。

### 完整业务离线套件（与上述最小库分离）

`php tests/offline-suite.php` 依次跑 20 套、22 次（建稿、签约各加一组总管理员），也可在命令末尾指定一个测试名，如 `author-inbox` 或 `legacy-rbac-desk`；`insights-perf` 另跑，不计入 22。只用 `@@skip_networking=1` 的隔离 MySQL 8.4 Unix socket。旧权限测试要求旧 ACL 表完全为空，合成写入在用例结束后清理；不能复用已有浏览器账号的夹具。`author-inbox` 用独立连接追加的合成审计事件保留在隔离 V2 库。绝不能指向生产或快照原表。`php tests/author-inbox-template.php` 从仓库根目录运行，不需数据库，使用旧编译器编译包含页并渲染五个通知分类。

1. 独立空库 `shan_admin_v2_test` 按 `001 → 004…030` 建 V2 表。`shan_v2_legacy_fixture` 从与目标一致的旧站**结构**创建空表，再应用两份 `20261227` 可选正向 SQL 和 [author_notice.sql](../upgrade/sql/author_notice.sql)；需完整业务表、书友圈转发及图片表、渠道测试列 `sq_1/sq_2/sq_6` 等。**不要**用 Compose 的 `003`、真实数据或含触发器/事件的导出来填充此夹具。仓库不分发站点快照。
2. 在仅用于测试的 CLI 注入 `ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test`、`SH_TEST_SOCKET`（真实绝对路径）、`SH_TEST_OPERATOR`、`SH_TEST_OPERATOR_PASSWORD`、`SH_TEST_WRITER`、`SH_TEST_WRITER_PASSWORD`。前者需要两库的夹具创建、临时表、读写能力；后者是不同的非 root 用户，仅在空结构合成业务库授予 SELECT、INSERT、UPDATE、DELETE、LOCK TABLES。切勿复用运行账号。`proc_open` 必须可用。
3. 套件用独立 PHP 子进程和固定数据库名称，签约仅复制原模板到站点外的随机私有 `contract-lab`。生成的合成文档留在打印出的私有目录供核验。`editorial` 故障注入出现 `admin-v2 pending … RuntimeException 0`、`author-inbox` 断开测试审计连接出现一次「作者通知审计未确认」均属预期，最终须为 `PASS 22 offline cases` 且进程退出码 0。此入口没有创建数据库、恢复快照、开启站点或连接远端的功能。

归档集成测试使用同一隔离实例内的新随机 `shan_admin_v2_test_archives_*` schema，凭据来自本地 `MYSQL_ROOT_PASSWORD`。测试保留该合成 schema，临时 gzip 文件在检查后清理。覆盖元数据写入故障与重试、500+1 条过期记录归档、活动记录保留、NDJSON 字段投影、0600 权限和篡改拒绝。

社团集成测试在同一隔离实例中新建随机 `shan_admin_v2_test_club_*` schema，应用仓库现有合成夹具和社团迁移。它覆盖真实提交、回放和无变化操作、通知故障回滚、审计连接故障、会员及后台身份归属、隐私字段和归档哈希兼容性，并保留合成 schema。根目录 `tests/club-audit.php` 使用无数据库夹具验证提交后回调及异常隔离。

作者启停测试使用本机 `MYSQL_ROOT_PASSWORD` 创建三个新随机合成 schema；子进程 HTTP 服务仅监听 loopback，分别使用临时 V2、旧库只读与状态写入账号。它验证真实路由的鉴权及范围、并发撤权或令牌撤销、状态条件更新、审计故障恢复与同编号重放，并验证 MyISAM 在建立意图前被拒绝。结束时删除其自建数据库账号，保留合成 schema 和审计行。

作品展示测试沿用上述隔离实例，新建并保留三个随机合成 schema，HTTP 服务仅在 loopback 用独立临时账号请求。覆盖三种标记、字段不越界、权限范围取交集、并发原值/归属变化、MyISAM 拒绝、审计意图及结果故障、真实 202 与复核；结束时只清理自建账号/触发器。从仓库根目录运行 `php tests/legacy-admin-auth-audit.php` 可无数据库验证旧控制器审计分支；`tests/member-audit-chain.php` 验证该受限身份的实际事件脱敏和归档哈希。

章节审核预览测试使用同一个已确认隔离实例及 `MYSQL_ROOT_PASSWORD` 创建和清理单独的合成旧库，只给请求进程提供列级只读旧库账号。冻结时钟的规则矩阵覆盖到点、逾期、未来与无效/重复预约；独立 API 进程验证三个权限范围、大整数编号、字段最小化、不兼容旧库及非法写请求。

从仓库根目录运行 `php tests/chapter-publish-audit.php` 可无数据库验证预约发布的自动提交检查、条件更新的事件边界、批大小与审计失败隔离。上方 `tests/member-audit-chain.php` 同时验证真实受限身份批量追加发布事件、链锁后时间及归档哈希。旧 `tests/scheduled-chapter.php` 已在无网络的临时 MySQL 实例上复测，覆盖单条和批量审核、PC/WAP 和会员可见性、扣款和奖励、MyISAM 竞态及失败重试；这项业务回归刻意不注入审计连接。

从仓库根目录运行 `php tests/monthly-gf-job-audit.php` 可无数据库验证月度稿费任务的提交判定、事件字段、部分写入后的失败及错误隔离；实际命令在临时合成根目录中验证原 stdout、业务错误行和退出码。月度稿费的原计算由 `tests/gf-monthly.php` 在独立无网络 MySQL 夹具上复测（流水汇总、月界、作者归属和手工覆盖）。`tests/member-audit-chain.php` 验证月度任务的完成与失败记录可由受限账号入链，且不附带触发身份或收入明细。

隔离 MySQL 集成已验证账号生命周期与并发撤销、登录限流边界、HTTP 授权、角色数据范围、章节目录分页、渠道过滤与响应捕获、实际旧站审计写入及归档故障恢复。登录限流验证用户名/IP 的第 5 次失败后和 IP 总第 20 次失败后的阻断、15 分钟窗口及成功尝试的排除。现行渠道回归检查解析后的业务字段、JSON 类型和授权边界，命令见[渠道分发接入与回归](../渠道分发接入与回归.md#本地回归)。浏览器回归使用本地构建与合成 API，覆盖分页、筛选、请求竞态、角色加载失败、错误重试、归档展示和作者操作复核。

上述独立密码限流、账号生命周期及 `tests/http-smoke.php` 等是历史回归，不是当前生产登录验收。旧 HTTP 夹具仅从 `tests/fixtures/previous-api.php` 在回环隔离库加载，禁止发布。`tests/offline-suite.php` 包含 `tests/unified-identity.php`，验证现行默认策略、首次登记、同名不合并、旧令牌拒绝、授权及撤销。完整浏览器验收另需原后台、合成数据库及 HTTPS 同源入口。

待验证项包括生产部署连接与权限、完整旧站 schema、未接入审计的业务入口及真实服务并发负载。测试连接与夹具仅用于隔离本机实例。

## 查询性能验证

基准脚本的 `--fresh` 模式在已确认的本机隔离实例中新建随机 schema，生成 100 万条合成事件并保留数据。`--existing` 模式校验 schema 名称、所有权标识和精确行数后，以只读方式复测。两种模式都要求前述隔离测试环境及 `MYSQL_ROOT_PASSWORD`。

```sh
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test php tests/audit-performance.php --fresh
```

将结果中的 `database` 和 `ownership_sentinel` 分别设为 `PERF_SCHEMA`、`PERF_SENTINEL`，即可复用该批合成数据。

```sh
ADMIN_V2_ALLOW_ISOLATED_TEST=shan_admin_v2_test \
  php tests/audit-performance.php --existing "$PERF_SCHEMA" "$PERF_SENTINEL"
```

基准记录每条 SQL 和完整查询序列的 p50、p95、最大值及 EXPLAIN。每组预热 3 次，采样 30 次，初步 p95 小于 25ms 时扩为 100 次。渠道统计与分页共享 REPEATABLE READ 事务。时间窗口常量查询单独计时，HTTP、认证、JSON 输出和真实并发负载的开销需单独测量。

本次使用 Intel Core i5-5200U 2.20GHz、4 个逻辑 CPU、MySQL 8.4.13、128 MiB InnoDB buffer pool 和 PHP 8.3.37。数据包含 90 万条普通事件、10 万条渠道事件，时间跨度 90 天。以下结果来自最终脚本在该合成数据集上的一次完整 `--existing` 只读复跑。

| 查询序列 | p95 |
| --- | --- |
| 普通角色三个月计数及首页 | 616.808 ms |
| 操作者编号与时间筛选、计数及首页 | 6.208 ms |
| 作品编号与时间筛选、计数及首页 | 6.018 ms |
| 操作者编号、作品编号与时间组合筛选 | 7.495 ms |
| 超级管理员全部事件计数及首页 | 976.409 ms |
| 渠道三个月按日统计及首页 | 380.274 ms |
| 渠道响应类型筛选、统计及首页 | 88.866 ms |
| 渠道接口、渠道编号、结果组合筛选 | 63.164 ms |
| 渠道接口、渠道编号、响应类型组合筛选 | 11.919 ms |

最后一项在前一版索引的复测中曾达到 3048.037 ms。最终索引将接口、渠道编号加入响应类型组合前缀，使该条件的统计扫描 500 条覆盖索引记录，计数与原谓词一致。上述数值为本机数据库查询序列的测量值。

## 本地验收范围

| 需求项 | 本地结果 |
| --- | --- |
| 新旧后台并行 | 旧入口与路由保留，旧业务定向回归通过。真实旧站登录和线上业务需在部署环境联调。 |
| 独立面板、API 与动态菜单 | 生产构建、本机 HTTPS 原登录交接、真实 PHP API 与合成库、22 个可用菜单的 7 档宽度通过。 |
| 权限与对象范围 | 覆盖 401/403、作者和作品范围、章节越权、账号停用、令牌撤销与角色范围组合。 |
| 作者会员账号启停 | InnoDB 合成库、真实 HTTP 与模拟浏览器验证通过；默认关闭，不覆盖作者签约、作品或章节管理写入。 |
| 单本作品展示设置 | InnoDB 合成库和真实 HTTP 验证三标记最小写入、范围、冲突及复核；默认关闭，作品编辑、审核及渠道授权走各自独立入口。 |
| 章节审核 | 只读预览与实际审阅分权，已验证预约、首发、授权交集、提交、冲突与保留式回收。 |
| 对象级业务审计 | 新写动作登记、旧站复制/批量回执、分发授权、已读及运营回执通过隔离回归，不含所有外部支付、脚本或人工变更。 |
| 月度稿费定时任务 | 仅记录任务级月份、结果和处理行数，不改变计算或金额，不迁移旧定时器。 |
| 只读审计与数据库保护 | 超级管理员调用编辑、清空、删除路径返回 404，应用数据库身份的事件 UPDATE/DELETE 被拒绝。 |
| 在线查询与归档 | 三个月边界、稳定分页、渠道统计、真实受限身份写入、哈希链、500+1 批次、归档失败恢复及篡改拒绝均通过隔离测试。 |
| 可重复隔离环境 | 验证空 schema 初始化及升级迁移重复执行。测试数据来自合成夹具，测试审计事件和独立性能 schema 保留。 |
| 部署与覆盖说明 | 本文列出迁移顺序、进程配置、独立数据库身份、归档运行方式及剩余入口。生产连接、外部不可变存储与真实服务负载仍待部署验证。 |
