# 后台 V2 · 启用、统计、异常复核与回退

版本：030。**New 各版本的开通情况和退回流程见[发布记录](../upgrade/README.md)。** 以下为通用核对单，不能在已迁移的环境重做初始化。其他环境应先按目标表结构和最小权限复现。对外分发、代付、作者同意、程序升级和数据库恢复均非本手册的操作。旧后台继续并存，不能整站覆盖。

## 1　制品与变更顺序

1. 以实际目标代码为准，核对本轮和同期其他开发的差异；本机实施基线 `9fde124`。先固定前一版构建和 PHP 文件，备份 V2 库、旧站相关表、原始合同文件、模板与站点配置。实测有 MyISAM，单靠 InnoDB 事务快照不能保证一致；正式备份需另有停写窗口或引擎适用的备份方式，先证明可恢复。**不要**把本地测试库、测试身份、私有配置、旧发布包、文档、日志或本地运行目录打进网站包。
2. 独立 V2 库，MySQL 8.4、时钟同步；空库先 `database/001_admin_v2.sql`，再按编号 `004` 到 `030` 的 SQL；已知完整 `010` 基线从 `011` 开始。先验证前置表，缺失则补前置迁移，不能仅按最大文件号判断。`002`、`003`、`099` 及 Compose **仅限本机测试**，会重置测试账号或写夹具。迁移账号与运行账号分离；检查 `007`、`017` 建索引的锁和空间，勿在 Web 请求中执行 DDL。030 在 029 的 96 个权限上新增 `authors.message`，不增 V2 表；切换前须在**业务库**建通知表、配齐各写身份授权，见[分库增量](../upgrade/README.md#作者通知中心与-v2-站内信030)。
3. 需要审稿回收、会员归档或段评处置时，另在**旧业务库**核对并应用[独立增量](../upgrade/README.md)。未启用时不要求这三张新表。只增表，不改原表字段。核对既有章节首发与预约、稿费月表、合同、书友圈及转发、段评举报的前置升级；不要凭缺表自动初始化旧业务或补历史记录。
4. 先安装 API 与依赖的共用 PHP 服务、旧站辅助文件，再切原控制器、模板/静态脚本，最后切 V2 前端。PHP 8.3 + `pdo_mysql`、`mbstring`、`zlib`；保留旧站所用 `mysqli`；合同需 DOM/Zip，素材需 GD 和 WebP，原生端采集需 sodium。原业务流程继续用本站版本，不替换合同或重写稿费公式。服务端目录结构须保持相对路径。
5. 在 `admin-v2` 用项目锁文件及 pnpm 构建：`VITE_BASE_URL=/admin-v2/ VITE_API_URL='' pnpm build`。只挂载 `dist/` 到 `/admin-v2/`，哈希路由的基础页为 `/admin-v2/`，`/api/v2/admin/` 转 `admin-v2-api/public/index.php`，保留原 `REQUEST_URI`、方法、Authorization、Host、HTTPS 标志。`/pulse.php` 为独立站点入口，App 使用原 `/api/v1/index.php`。禁止将 API 源码、迁移、测试、归档目录、合同目录或项目根目录按静态文件公开。不要覆盖旧 `/admin.php` 或重定向全部旧业务。
6. 禁止缓存管理 API、带登录/页面凭条的响应和动态读者 HTML；反代不记录授权头、Cookie、请求体、签约材料或统计凭条。只允许可信反代设置协议标志。管理接口 JSON 上限 64 KiB，图片上传另走 multipart。启动后先验原站总管理员和普通责编，再逐项开下列开关。不要复制开发环境的放开配置。

## 2　连接与身份分工

由部署平台向相应进程注入，不将口令、实际域名映射或真实人员资料填进仓库。PHP-FPM、CLI 和读者站是不同进程；修改后按站点管理规范重载并验证实际进程。所有 `*_ENABLED` 仅字符串 `1` 启用；未给出写入连接即关闭。不要将旧站写身份提供给读者站或 SPA。

|身份 / 变量|最低职责；相同前缀的每个后缀都是一个完整环境变量|
|---|---|
|管理 API `ADMIN_V2_DSN`、`ADMIN_V2_DB_USER`、`ADMIN_V2_DB_PASSWORD`|V2 审计身份、交接和令牌。首次使用需 `ay_v2_users`、`ay_v2_admin_links` 的读取、插入及锁定，`ay_v2_handoffs` 读取、锁定并更新 `pass_hash/pass_until/token_hash/revoked_at`；不创建原站用户，不写角色授权。审计事件仅 SELECT/INSERT，链头 SELECT、更新最后指针；只读归档元数据、小时表、汇总和作业回执。操作登记不得删除，人工复核只增查。|
|旧业务只读 `ADMIN_V2_LEGACY_DSN`、`ADMIN_V2_LEGACY_DB_USER`、`ADMIN_V2_LEGACY_DB_PASSWORD`|只授启用模块使用的表/列 SELECT 和必要元数据可见性；不授通用写权。登录联动读取 ay_user 的编号、账号名、启用状态、创建时间及登录计数，角色、角色关系、URL、区域和区域关系。禁读旧密码。作品需 `mcode`、`uid`、`ucode`、`acode`；缺授权不要去掉过滤条件。|
|旧 PHP 登录登记 `ADMIN_V2_ISSUER_DSN`、`ADMIN_V2_ISSUER_USER`、`ADMIN_V2_ISSUER_PASSWORD`|指向 V2 库，仅 `ay_v2_handoffs` 所需 SELECT、INSERT、更新 `pass_hash/pass_until/revoked_at`，不能发 V2 用户令牌。|
|旧 PHP 审计 `ADMIN_V2_AUDIT_DSN`、`ADMIN_V2_AUDIT_DB_USER`、`ADMIN_V2_AUDIT_DB_PASSWORD`|指向 V2 库，仅事件 INSERT、链头 SELECT 和必要指针列 UPDATE；不同于交接账号。旧业务提交后尽力记录，故障不能变成业务重试。|
|归档 CLI `ADMIN_V2_ARCHIVE_DSN`、`ADMIN_V2_ARCHIVE_DB_USER`、`ADMIN_V2_ARCHIVE_DB_PASSWORD`|只给作业。链头读取/锁定，过期事件 SELECT/DELETE，归档 SELECT/INSERT，作业回执 INSERT。`ADMIN_V2_ARCHIVE_DIR` 指站外私有目录；Web 若需下载只给目录组读，见 [归档说明](README.md)。|
|作者启停 `ADMIN_V2_LEGACY_WRITE_DSN`、`ADMIN_V2_LEGACY_WRITE_DB_USER`、`ADMIN_V2_LEGACY_WRITE_DB_PASSWORD`|仅 `ay_member.status` 更新、身份和范围核对列读取。独立默认关。|
|三项展示 `ADMIN_V2_LEGACY_BOOK_WRITE_DSN`、`ADMIN_V2_LEGACY_BOOK_WRITE_DB_USER`、`ADMIN_V2_LEGACY_BOOK_WRITE_DB_PASSWORD`|`ay_content.istop/isrecommend/isheadline` 更新、标题及范围核对列读取、`ay_author_notice` 插入。独立默认关。|
|原站权限目录 `ADMIN_V2_LEGACY_RBAC_ENABLED`、`_DSN`、`_USER`、`_PASSWORD`|仅独占非 root 写身份，DSN 同旧主库。授 `ay_user`、`ay_role` 必需列的 SELECT/INSERT/UPDATE，三个关系表仅必要的 SELECT/INSERT/DELETE；菜单、菜单动作、动作字典和区域只读。授此库 `LOCK TABLES` 以保护旧 MyISAM 表；禁止读取或更新旧密码列、删除 `ay_user`/`ay_role` 记录及访问作品/支付表。初始凭据仅写 `ay_user.password`，由原登录验密。|
|模块业务写 `ADMIN_V2_<模块>_ENABLED`、`_DSN`、`_USER`、`_PASSWORD`|例如 `ADMIN_V2_EDITORIAL_USER`，不是 `_DB_USER`。各配不同非 root 账号，DSN 与旧站只读 DSN **逐字相同**，用同一权威主库，不能用延迟只读副本。不要与 V2、旧只读、三标记或启停账号混用。实际按下表裁剪所需表和列；不要授文件、建表、删库、任意跨库访问权。|

业务数据范围按[动作表](ACTIONS.md)核对。授权表是上限，不代表每个成员均应获授。写入入口当前配置只检查部分账号间的差异，八个模块相互独立的数据库身份仍须由部署方逐个核准。

站内信：除三项展示身份，`CONTRACTS`、`EDITORIAL`、`ROYALTIES`、`MEMBERS` 各自对业务库 `ay_author_notice` 增授 INSERT，不授正文查询。核对送达、隐藏和旧表异常处理时遵循[升级说明](../upgrade/README.md)。

审稿信复用 `MEMBERS` 的通知 INSERT；须能按 `ay_content(id,mcode,acode,ucode,uid,title)`、`ay_article(id,xid,xtitle)`、`ay_member(id,ucode,nickname,status,sign)` 做共享锁核对，三个来源表及 `ay_author_notice` 均须为 InnoDB。不要给 `MEMBERS` 增授章节正文读取或作品写入以启用此功能。审校共享待审稿、选封面及分管评论审核三个旧授权及上线顺序见[发布记录](../upgrade/README.md)。撤权后不重跑默认授权 SQL；已发送消息与侦测到未决结果按原操作号核对。

作者档案头像、作品详情封面读取旧库的 `ay_member.headpic` 和 `ay_content.ico`。仅在原只读连接补缺少的列级 SELECT，不给初审写身份追加权限。确认与管理后台同源的 `/uploads/thumb/`、`/uploads/empty/`、`/uploads/media/avatars/`、`/uploads/author/` 和 `/static/upload/` 可按原规则读取公开图片，不能放开整个上传目录。缺图或不符合站内路径规则时显示占位，不改原图和业务记录。回退版本后只撤销本次新增的列授权。

### 双端开通与撤销

1. **唯一账号源是原后台管理员，不是前台会员。** 已启用的原管理员直接登录。总编和内置总管理员可在专用开关启用后从 V2 维护同一原站目录；区域字典本身、改密及删除仍走原后台。不需要新建、绑定或分配第二组权限；旧 V2 独立密码及其令牌不再可用。登录依赖不可用时应恢复原后台或关闭 V2，不降级到独立认证。
2. 选定**一个** HTTPS 主机，同时提供原后台、V2 静态页与 API。两端注入 `ADMIN_V2_BRIDGE_ENABLED=1`、`ADMIN_V2_BRIDGE_ORIGIN=https://核准主机`（实际为小写主机，可有端口、无尾斜线），管理 API 的 `ADMIN_V2_ALLOWED_ORIGINS` 必须精确包含它。`www` 与裸域不是同源；不能靠放宽 CORS、Cookie 域或 URL 传票解决。老地址可保留，但共享登录从核准主机重新发起。
3. 旧登录页的「前往新版 V2 后台」只跳转，不带账号或密码。可在 V2 输入原密码，或在旧端正常登录后点击「使用当前账号进入新版 V2 后台」。前者同源表单提交到旧 Index 并沿用原口令、锁定、会话更新和审计；后者不再输入密码。两者都以最长 60 秒的一次性凭条换取令牌，交接最长 8 小时。非同源或无交接信息只提供登录入口。不要保存带 `via=legacy` 的回跳链接作为书签。
4. 校验通过后，首次进入仅登记无凭据的内部编号（非密码占位 `!`），供历史外键、操作归属与审计使用。按原 `id`、`ucode`、创建时间核对，绝不按同名账号合并。原 `id=1` 且 `ucode=10001` 是受保护的内置账号；启用的账号实时属于现存 `R103` 时同等管理，不以名称或会话缓存授权。`R103` 不可删除，撤销全权限通过调整账号角色。其他角色仍按原动作路径、区域和作品归属执行。总编及其他角色的 `authors.message` 来自独立的 `/admin/Member/authorMessage` 授权，与作品、作者档案和业务通知分开。
5. 旧端退出、改密、停用或再次登录都会使原 V2 令牌失效或被拒绝；V2 主动退出先撤销该令牌及交接，再关闭同浏览器对应的原站会话。网络故障不保证两端原子注销，应再检查原后台。角色变更在两端由新请求实时读取，刷新页面同步菜单。交接登记/撤销失败须核对日志并按运维流程处置。已过期提示请重新打开正式登录页直接登录，勿复用后退页上的一次性确认。

目录写入：`GET /legacy-rbac/meta` 返回原菜单浏览与动作路径、区域和角色；`POST /accounts`、`PUT /accounts/{id}`、`POST /roles`、`PUT /roles/{rcode}` 均要求总编或内置管理员、操作编号与确认，修改还要求最新版本。删除、重置密码和内置管理员变更不在 V2 开放。V2 启停会撤销目标的 V2 交接。MyISAM 不能承诺多表事务；日志未决时按编号读取 `/operations/{operationId}`，核对当时角色和关系表后人工结案，不要重复提交或回滚全库。

## 3　业务开关和表级核查

下表的 `+ NAME` 表示再开 `ADMIN_V2_NAME_ENABLED=1`。数据库身份需读原记录、字典、授权关系及版本比较列，写只授实际开启的动作；下列是核对范围，**不是可直接用于生产的 GRANT 脚本**。任一表、键、引擎、审批条件或业务口径未核准时保持只读。

|模块|主要数据、允许写入的内容与前置要求|
|---|---|
|EDITORIAL|`ay_content.id`（模型 18）、`ay_article.xid`（id 为父书）、`ay_member_add_update.idx/xid`，校对、状态、首发、排序、预约、四个专区及 App 站内频道；核对 InnoDB、主键和预约 `xid` 前导索引。`+ MANUSCRIPTS` 建待审稿；`+ SCHEDULE` 改唯一未来预约；`+ ASSIGN` 转派前核对旧用户/角色和待签合同；`+ REVIEW_BIN` 加回收标记表。`+ TOPICS` 读 `ay_zt`、校验并更新 `ay_ztlist`，`+ TAGS` 更新 `ay_taglist/ay_tagindex` 及栏目。核对旧词库、栏目、专题和文件引用。|
|CLUB|旧版务模型原地使用 `ay_club_topic/reply/repost/repost_reply/report/moderation_log` 等 InnoDB 表，状态/标志、举报及日志同事务，读原管理员权限和相关附件。若还需网站提交转发类举报，在旧站另开 `SH_CLUB_REPOST_REPORTS_ENABLED=1`；先验证转发业务、前台可见性和 V2 能处理这类记录，关后保留 V2 处理存量的能力。|
|CHANNELS|明确 `ADMIN_V2_CHANNEL_MAP`，格式示例 `1-测试甲,2-测试乙`，**不能照抄测试编号**。逐项与原正式清单、现有 `ay_content.sq_N` 的 tinyint 0/1 列及列权限对照，完整替换只覆盖已映射集合；不允许自动添加列。单书先对比集合，批量只写勾选位；不调对外接口。|
|ROYALTIES|`ay_gf_monthly_stat`、`ay_gf_subscription_event` 和 `ay_content` 要求 InnoDB；读取旧订阅、打赏、月票、历史归属和当前渠道。重算须 `ADMIN_V2_ROYALTIES_COIN_RATE` 与旧站当前换算比例一致；沿用原月度服务，不把映射中新增渠道擅自纳入原公式。`+ ROYALTIES_LEDGER` 才可维护 `ay_gf.idx`，仅旧单一 R103 或核准总管理。旧正式表可能 MyISAM。手工值、0 和空值不得互相替代。不是付款接口。|
|CONTRACTS|`ay_book_contract`、原作品/作者及合同资料表；调用旧合同服务，不替作者确认。`+ CONTRACTS_FILES` 用于编辑同意、旧档补填、生成与查阅；检查 `include/member/contracts/template.docx`、原文件目录备份与写权限、下载鉴权和预览隔离。禁直接公网访问文件目录。仅关闭 SQL 写不代表已禁文档查阅，须同时关文件及权限。|
|MEMBERS|`ay_member.id/ucode`、`ay_member_group.gcode`、书评及回复、段评、举报。普通会员与作者分开；`+ MEMBER_ENROL` 开户需有效基础组 1、初始停用；`+ MEMBER_ARCHIVE` 需会员标记表；`+ COMMENT_TOOLS` 需段评处置表，专项删除仅已隐藏无下级的书评/回复。原段评表可能 MyISAM，隐藏用原约定位。充值、提现、会员权益只读，不给余额或支付表写权。|
|SITE|`ay_site`、`ay_company` 与指定公开字段；`+ WAP_CONFIG` 仅固定 `ay_config` 键，核对栏目、可选小说及热词；旧键可能无唯一索引，需受限短锁。不能把凭据、统计脚本、URL 路由或模板当站点文案。|
|CATALOG|按 [25 个资源定义](src/CatalogMap.php) 逐项核准。`+ TREE` 栏目与空专题；`+ CATALOG_TOOLS` 字典、部分显示字段和词库移除；`+ CMS_TEXT` 单页、普通文章受限纯文本；`+ AD_CREATIVE` 固定图片广告；`+ RETIRE_RELEASES` 停用版本或未用推广移除。`ADMIN_V2_APP_DOWNLOAD_HOSTS` 为逗号分隔、无空格的核准主机名，只接受无查询和锚点的 HTTPS URL。`ADMIN_V2_FORM_COLUMNS` 为经审批的 JSON，例如 `{"F1":{"ay_diy_survey":["rating"]}}`，表单代码/表名/实际字段一致且非敏感，最多 8 列；仅只读账号 SELECT 这些列、id 和 create_time；留空关闭。|

**文件开关不授旧库写权。** `ADMIN_V2_MEDIA_ENABLED=1` + `ADMIN_V2_MEDIA_DIR` 必须为已存在、不可全员写、以 `/v2-media` 结尾的真实绝对目录；映射 `/static/upload/v2-media/`，只做静态图片分发，禁止脚本执行。输入 JPEG/PNG/静态 WebP，≤4 MiB，最长边 4096、≤600 万像素，重新编码并校验，失败核对登记和文件。`ADMIN_V2_CACHE_ENABLED=1` + `ADMIN_V2_CACHE_RUNTIME` 仅允许核准的真实 `runtime` 目录；预览后只清 `cache/32位小写十六进制.html` 和 `complile/32位小写十六进制.php`，最多 2,000 个，跳过链接和无关文件。不要赋予 Web 进程整站写权限。

**并发与存储引擎。** 旧 `ay_user` 及角色关系、专题/标签索引、字典、部分评论、原稿费单可能为 MyISAM。仅向实际使用 `LOCK TABLES` 的专用身份单独授库级锁权限，表读写权仍须裁剪；先在低流量窗口复验阻塞和超时。不接受这种等待或跨引擎不确定性时不开该功能。业务表与 V2 操作登记分库，文件与数据库也不共用事务。不要用切代码去“回滚”已落地的稿费单、合同、删除或状态变化。

### 合同版式预览（管理后台 v2.0.0）

- 本功能只改管理后台预览，不运行 SQL 迁移，不替换签署模板和下载原件。`GET /api/v2/admin/contracts/:书/:合同/preview` 对应 `contracts.document` 和原有作品范围。已签或取消且有文件名时只能读匹配的 DOCX，缺失或不匹配拒绝；没有文件名的历史记录明确标为快照，待签使用草稿。`source` 分别为 `archive`、`snapshot`、`draft`，`pages` 为按顺序排列的 PNG Base64。旧页面需刷新。浏览器不再接收合同 HTML。
- 在 Debian 13 上使用受维护的 `libreoffice-writer-nogui`、`poppler-utils`、`fonts-noto-cjk` 和 Python 3 标准库。在站外 `/opt/shan-contract-render` 安装 [renderer.py](preview/renderer.py) 和 [fonts.conf](preview/fonts.conf)，root 拥有，不得由 PHP 写入。按站点路径及 PHP 组核对 [socket](preview/shan-contract-render.socket)，与 [service](preview/shan-contract-render.service) 一并安装到 `/etc/systemd/system/`。`systemd-analyze verify` 后运行 `systemctl daemon-reload`、`systemctl enable --now shan-contract-render.socket`。API 默认为自己 `var/contract-preview.sock`，可由 `ADMIN_V2_CONTRACT_PREVIEW_SOCKET` 指定站内私有 Unix 套接字。拒绝外网访问 API 源码目录，套接字父目录不授 Web 写权。不要开启 PHP 命令执行或暴露转换端口。
- 以合成数据校验：原件字节或模板与替换后的正文通过本机套接字交给无网络、不可访问站点的动态用户。Writer 转临时 PDF，再由 Poppler 固定为长边 2048 像素的逐页 PNG。临时文件在私有内存盘内，任务完成即清理。一次一份，忙时提示稍后重试，不排队；文件和替换正文各限 2 MiB，结果最多 12 页、8 MiB。转换超时或不支持的包拒绝预览，不回退为重排 HTML。模板、锚点和字体变更后须用合成合同核对签字、印章与附件页。非 WPS 引擎，跨字体不可保证逐字一致，正式核对请用 WPS 打开下载原件。
- 独立停用预览：`systemctl disable --now shan-contract-render.socket` 并停止对应服务，查阅时会提示不可用，签约及授权下载不依赖转换服务。整体退版先还原配套前端、API 和两份旧站模板，清对应模板缓存并重载 PHP；不要恢复数据库或覆盖合同。产品版本与前端框架的持久化键版本独立，不迁移浏览器登录信息。

## 4　阅读统计：开启方法与口径

### Web（PC / WAP）

- 先按 `011`、`020` 准备 V2 统计表，向读者 PHP 进程注入 `SH_PULSE_DSN`（同一 V2 库）、`SH_PULSE_USER`、`SH_PULSE_PASSWORD`、`SH_PULSE_KEY`（专用高熵随机值，至少 32 字节，所有采集进程一致）和 `SH_PULSE_ENABLED=1`。写身份只需 `ay_v2_pulse_live/views/titles/hours` 的 SELECT、INSERT、UPDATE，不给旧库写权、审计、归档或令牌权限。密钥轮换会改变主体键、使已有 App 凭条失效，需标注时间断点。
- 在核准环境检查 PC/WAP 公共页脚、会员、书友圈、搜索、作品、章节和连续加载；静态页面、无会话模板、未接入客户端、隐私退出和禁用脚本均无覆盖。确保 `PbootSystem` 会话能跨渲染与同源 `POST /pulse.php` 读取，模板不共享缓存；只接收服务端签发的 4 小时页面凭条，每会话最多保留 24 份，AJAX 正文续章通过响应头 `X-Shan-View` 传递。脚本不传账号、书号、余额、正文或完整 URL。服务端从匹配的会话确定身份及作品。
- 在站点隐私入口提供 `/static/pulse-privacy.html` 并核对当地告知/同意要求。DNT、GPC、本站选择退出均应不计；验收时用专用浏览器测试，不能把后台面板访问算作读者。Web 接收返回 204 **不证明入库**，看「运行与复核」最近入账与 `insights` 覆盖，监控拒绝率和延迟，不记录请求体。采集失败不应影响购买或正文分发。

### App 协议与 Flutter 接入

1. 在总开关基础上另开 `SH_PULSE_APP_ENABLED=1` 并确认 sodium。客户端位于独立的 `novel_platform` 工程。默认不参加，启动遮罩结束后读取本机选择；首页提供入口，可随时在「个人中心 → 设置 → 站内阅读统计」修改。仅原生端参加时发送 `X-Shan-Activity: 1`；登录沿用原鉴权头，不在 URL 传个人信息。预取、后台下载、锁章不报。
2. 成功页面响应可附 `X-Shan-View`。游客还需保存首次返回的 `X-Shan-Visitor`，之后每次请求原样回传；最长 30 天。不要向日志写入这些头。无凭条则不采集。登录/退出或换账号时丢弃旧页面凭条，重新获取，不合并历史匿名轨迹。
3. **实际出现在前台后**向 `/api/v1/index.php?r=activity` POST `application/json`，保持相同身份和参与头，正文仅 `{"view":"服务端返回值","seq":1,"seconds":0}`。序号正整数递增，非正文始终 0 秒；可读正文每 30 秒至多计 30 秒。后台、空闲、离开或隐私关闭要暂停，不能离线累积补传。客户端不得凭成功响应推断入库或自动重试。校验用 [native-pulse](tests/native-pulse.php)，不是已安装客户端的证明。
4. `home`、`categories`、`category/store`、`books`、`search`、`rank`、`catalog`、`club/feed`、`club/topic`、`shelf/list` 的可见浏览可取通用凭条；本地书架等没有新请求时，用 `ping` 取得零时长凭条。作品以 `book` 成功且已渲染为准。服务端仍兼容 `chapter`，本版客户端不用正文下载计数，而用已鉴权的 `chapter/paragraph-comments` 段评概要 GET 获取章节凭条，因此读缓存也不必为统计重复下载正文。没有权限、正文为空、有锁定提示或只获取评论列表都不签发章节凭条。带凭条响应 `private, no-store`，业务 JSON 不增加标识或正文。凭条最长 4 小时；断网、无凭条、旧接口或采集失效时宁缺不补。
5. 发布先核对 `api/v1/app/` 的 [activity](../api/v1/app/activity.php)、[bootstrap](../api/v1/app/bootstrap.php)、[content](../api/v1/app/content.php)、[paragraph_comments](../api/v1/app/paragraph_comments.php) 四处配套变更，检查反代允许所需请求头和响应头且不记录值。之后在独立工程构建、真机验收并分发新版。总览切「App」核对访问、作品打开、章节打开和单书有效时长；对照未参加、预取、付费墙、切后台、换账号和退出。旧包、未同意和离线阅读不在统计中，不能从服务端开关推断实际覆盖率。回退先关 `SH_PULSE_APP_ENABLED`，不影响 Web、进度或购买；恢复上一组配套 PHP，不清空历史汇总。

### 审计页面升级与回退

- 管理端先更新 [App](src/App.php) 的审计列表入口和 [AuditActors](src/AuditActors.php)，再发布管理台静态包。`ay_v2_admin_links` 映射 V2 稳定编号到旧管理员并核对编码、创建时间和关联时间；原后台按 `ay_user.id`，作者与会员按 `ay_member.ucode` 及注册时间核对。仅用已有只读身份，不要给旧站写权或口令列权限。角色、责编和区域约束先于展示；查不到可核实的安全名称则退回身份和编号。
- 演练 `php tests/offline-suite.php audit-actors` 和管理台目录下 `pnpm exec tsx --test tests/audit-labels.test.ts`。核对同号不同来源、改名、联系方式、区域和撤权，按中文操作查询后展开原始事件码。中文标签和账号名均为查询时显示，回退只还原配套管理 API 与前端，不需修改链头、历史数据或归档。

### 聚合和时间

|指标|精确定义与使用限制|
|---|---|
|活动、在线|北京时间。在线为滚动 300 秒内有有效事件的主体；日、周、月活分别从今日、前 6 天、前 29 天的 00:00 起独立去重，不是自然周或每天相加。前台约 45 秒刷新；5 分钟无新数据提示延迟。账号按同一会员码跨设备去重；访客按第一方随机会话，不用 IP。登录前后可能分别计入两组，合计是主体估计，不是真人总数。|
|访问与打开|一个有效页面凭条的首次上报计一次访问；同主体、同作品详情或同章节的打开 60 秒内合并。预读不等于阅读，连续加载在读到下一章时才切换。Web 单页两次有效上报至少间隔 5 秒，每主体每分钟最多 40 次；约 120 秒无交互暂停。|
|有效阅读和时长|服务端以可用间隔、客户端可见秒数与主体未计重叠区间中最小值入账，每次最多 30 秒；间隔超过 45 秒不补。主体同一章间隔满 1,800 秒重开一段，每段首次满 30 秒算一次有效阅读；跨小时/午夜分摊时长。平均值为窗口内达到有效条件的主体各自在该窗口计入的总秒数的平均值，含这些主体的短阅读片段。个人榜分账号、访客，各组至少 5 人，需另授权，只显示名次、时长与掩码尾码；访客无可跟踪标识。|
|首发与小说排名|现存章节 `first_published_at`，不以更新时间补空；待审、首发、收藏和金币订阅为站点事实，不随终端筛选。收藏按窗口内仍在的记录去重 UID；金币订阅按 `lx=1` 订单数，不是营收。阅读人数、打开、章节、时长按获授权作品和所选端；超过 20,000 本时暂停大范围阅读榜。旧 PV/登录单列。无覆盖时不回造往期。|

### 作业（通用命令示意，New 已由系统定时运行，勿重复调度）

在 `admin-v2-api` 目录用独立 CLI 进程运行。以下与 DSH 夜间提醒无关。预汇总与清理各自注入不同的 `ADMIN_V2_DSN/ADMIN_V2_DB_USER/ADMIN_V2_DB_PASSWORD`，不复用 Web 写入身份。

```sh
# 每分钟：读 hours；对 rollup 授 SELECT、INSERT、UPDATE。先完成一次再打开管理端缓存。
SH_PULSE_WARM=1 php bin/warm-pulse.php --apply
# 北京时间零点后：仅统计表 SELECT、DELETE；单表单次上限 100 万行，触顶核查积压。
SH_PULSE_PRUNE=1 php bin/prune-pulse.php --apply
# 审计独立身份：建议每小时归档、每天完整校验；单份 verify 不替代全量。
php bin/admin-v2.php archive
php bin/admin-v2.php verify
# 单独维护过期登录尝试、令牌、交接，不触碰审计。
php bin/admin-v2.php cleanup-auth
```

管理端 `ADMIN_V2_PULSE_ROLLUP=1` 只用当天且不超过 120 秒的 4 端 × 3 窗口预汇总；在线仍查 5 分钟索引，作品权重查。过期回到实时计算，须监控数据库开销。清理任务删除早于最近 30 个北京时间自然日的小时数据、超过 24 小时的临时状态及超过 300 秒的旧汇总。**未运行清理就不会自行过期删除**；本版没有独立 180 天趋势仓库。监控作业退出码和最近记录，归档应保存在站外并有独立备份。

## 5　验收、复核与停止条件

1. 分普通责编、原总管理员、社区运营等校验列表和直接 API。不能因能看菜单就授写入权。先验无权拒绝、其他区域/其他作品不可见，再以假数据验成功、版本冲突、撤权、关开关和文件回读。首次启用检查 320/414 宽度、真实移动 Safari、旧登录、锁定章节、预约发布、回复可见性和隐私退出。真实资金、签约或渠道操作须另行审批，不能用作探活。
2. 业务写入需二次确认、当前快照版本（适用时）和 32 位操作号。`409` 先刷新原对象；已登记或网络中断按**原号**查询；`202` 代表结果待核实，**不能新生成操作号再试**。用「操作审计」精确查请求号和操作号；普通新写在 `/operations/:号` 仅本人可看。原作者启停及三项展示按各自状态接口观察，不重新执行原写入。
3. 超过 5 分钟的未决在「运行与复核」由非操作人的原站总管理员对照原库、关联表、文件、审计及人工工单。总管理员自己的操作须转站外双人复核，不允许自审。确认已生效、未落地或已另行修复后追加结论，不能改写意图或在界面重放。合同/媒体核对实际文件和登记；专题、标签、段评核对主记录与索引；正式稿费核对作者、月份、主键及旧单。复核不代替补偿审批。作业区的“链头一致”只说明最后指针匹配，不等于全链校验。
4. 出现越权、前台锁章异常、账目不符、索引不一致、连续审计或归档失败、积压、跨引擎不确定结果时，停相关新写并保存工单证据。先冻结新请求，核对未决，关专项开关和模块写连接；采集关 `SH_PULSE_ENABLED` 与 `SH_PULSE_APP_ENABLED` 并停预汇总，按策略继续清理；联动关桥接并由超管撤销相关令牌。不要为撤销联动而删除身份表，也不要关闭原有审计或预约任务。
5. 需要退版时确认没有进行中的业务，先切回已备份的旧页面/脚本，再恢复匹配的 API 与桥接调用方，最后才移出不再引用的辅助文件。保留新增表、操作记录、归档和文件；按[升级说明](../upgrade/README.md)核对回收/归档/处置记录。**不自动反向入账、重新发布、恢复评论、启用账号、删除归档或覆盖已生成合同**。回归旧登录、作品、目录、付费拦截及受影响的原流程后再开放。
