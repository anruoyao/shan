# 数据库升级

## 2026-12-28 小说简介实体显示与渠道分发（New 已上线）

- **北京时间 21:34:22 切换完成**，生产代码 [`e5cdbcb`](https://github.com/anruoyao/shan/commit/e5cdbcb589bcabba490bcceef05d1f460f6cfb99)，上一版 `1abffd3311d51770655970d8dcef44d8c5bd4d8d`。部署 16 个源码／模板、517 个 V2 构建文件，保留旧散列资源，移出一份受影响的旧编译模板；维护开关约 204 毫秒。
- **根因与范围。** 旧作者编辑器会把标点以 HTML 实体存入 `ay_content.description`；旧后台浏览器会解码显示，而 V2 和两个渠道详情接口此前把实体当字面文本。V2、PC／WAP、App、旧后台和两路渠道复用[简介读写规则](../include/book-description.fun.php)：读取时兼容旧实体，展示或发送 JSON 时只做相应的输出转义；存储新文本时保留普通 Unicode 标点，兼容旧列及用户有意输入的字面符号。V2 区分对外简介与仅供维护的附文，版本校验仍使用原始字段。不批改数据库，不改变章节正文、权限、签约或稿费。
- **渠道契约。** 通用接口返回 `content.introduction`，黑岩接口返回 `data.introduce`。两者仍使用各自原有的路径、签名、权限条件、错误码、字段类型及紧凑单行简介格式；现在使用 JSON 序列化写出正常标点和可解析的字符串。已经被外部抓取或缓存的旧简介须由渠道重新同步，本站不代刷第三方缓存。
- **验收。** 合成环境验证 8 路渠道 40 个请求、14 套站点兼容回归、4 次隔离 SQL 用例及 390px／1366px V2 编辑往返；PHP 语法检查、Vue 类型检查和构建通过。源站与公网核对 V2 入口及 5 个资源、匿名拒绝、PC／WAP 首页和 App 接口。作品 #9933 的 App 与共用解码结果一致，显示正常中文引号及七行内容；切换前后其库内简介摘要一致。未使用真实渠道签名、真实账号登录或提交业务数据。
- **备份与退版。** 站外私有目录 `/www/backup/shan-synopsis.gbykWnYl` 已验证 3,171 个上一版源码／制品的备份；无数据库迁移、无渠道或运行配置变更。退版须另获批准，先核对是否已有新版或内容写入，校验 `previous.sha256` 及 `release.py` 摘要 `1617303272e03fe4ed70a56347e31788ce433914edbefa292bbf76f398e4caee`。运行 `python3 -B release.py check-live`；仅在当前文件仍与该版一致时执行 `restore-previous`，再执行 `check-returned`。只退代码和资源，不回滚作品、授权或账目。

## 2026-12-28 V2 审稿校对、稿件站内信和编辑分权（New 已上线）

- **北京时间 19:56:29 切换完成**，生产代码 [`1abffd3`](https://github.com/anruoyao/shan/commit/1abffd3311d51770655970d8dcef44d8c5bd4d8d)，上一版 `4bfab27b5eb1c4a5a021eca46abf2c6d788f5a89`。从 GitHub 拉取并校验 12 个源码／模板文件及 517 个已测试制品；保留旧散列资源，移出一份旧角色表单编译缓存，平滑重载 PHP-FPM。维护开关约 194 毫秒。

- 主编 `R101`、责编 `R102` 除原本分管的作品外，可以审校本区未分配的待审作品及章节；不认领稿件、不改变其他编辑的归属。待审作品可维护资料、栏目和标签，章节的校对保留预约与首发记录；未来预约允许单独调整。下放选用已发布封面素材、审核分管作品评论和处理段评举报，不新增素材上传、硬删、系统管理、账户、渠道或稿费权限。
- 章节抽屉「编辑」支持常规段落和部分旧式排版，未公开章和待审章的正文上限为 256 KiB。采集引用、图片和链接等不能安全保留的复杂排版继续走旧后台。在作品和章节抽屉「发站内信」只附名称和编号，作者归属和权限均在服务器重查；发信不更改审核状态或预约。
- 本次不改表结构。备份代码和旧库 `ay_role_level` 后，在短维护窗口中配套切换 V2 源码、构建和旧角色表单；确认角色为 `R101`／`R102`、不存在冲突条目，再只在旧库按 [授权增量](sql/20261228_shared_review_grants.sql) 所注表锁初始化各 3 项。其它环境先核对 [运行授权和开关](../admin-v2-api/RUNBOOK.md)。旧后台和 V2 的角色表单均可撤销；撤权后不得重跑初始化。已保存的稿件、通知和审计历史不随撤权或代码退版删除。
- **验收。** 24 次隔离业务用例和旧模板回归通过；Chromium 390px／1366px 验证校对、附稿发信、取消、结果待核实和撤权。源站切换前 343 项、切换后 455 项只读核对通过。现场 28 个主编／责编生效、5 个总编及内置账号权限保持，并且仅向旧角色表新增 `1370`–`1375` 六条授权。公网核对管理台入口和 7 项制品摘要（包含校对及附稿发信）、匿名拒绝、统一登录、两域收件箱跳转、PC／WAP 首页和 App `ping`。先前已有 1 条稿费月报未决，未处理或回放。未登录真实账号、修改真实稿件或试发站内信。
- **备份与退版。** 站外私有目录 `/www/backup/shan-v2-workbench.T8LVlNZk` 保留 2,820 个上一版源文件／制品、6 个依赖、配置和 `ay_role_level` 127 行备份。退版需审批，先暂停相关写入、另备份现状并核对未决事项，校验 `previous.sha256` 和 `release.py` 摘要 `59fd4c6b78fd7e74ecb59a59753a4ff309b76d1156fd1e1fe4fd353ffaaaea4c`，执行 `python3 -B release.py check-live`。未被后续版本覆盖才可执行 `restore-previous` 再 `check-returned`（同一脚本）；只退源码与制品，不回滚业务库。需要撤销授权时，用角色设置或通过 `seed-receipt.json` 确认本次新增且未被后续调整的对应条目，不整表恢复、不重放站内信。

## 2026-12-28 总编等权与作者站内信授权（New 已上线）

- **北京时间 17:50:12 切换完成**，生产代码 [`4bfab27`](https://github.com/anruoyao/shan/commit/4bfab27b5eb1c4a5a021eca46abf2c6d788f5a89)，上一版 `cb58b1847cfafb3581825bc3dfd8471e80c052a4`。New 从 GitHub `main` 拉取提交并逐个比对原件；同步 33 个服务端／旧模板文件及 515 个已验收的 V2 构建文件，保留旧散列资源，只移出本次受影响的两份现存编译缓存，平滑重载 PHP-FPM。短维护开关约 211 毫秒。[逐文件差异与测试](https://github.com/anruoyao/shan/compare/cb58b1847cfafb3581825bc3dfd8471e80c052a4...4bfab27b5eb1c4a5a021eca46abf2c6d788f5a89)。
- 启用且实时属于 `R103` 的总编与北齐同等管理，北齐仍是不可由他人修改或删除的内置账号。总编可跨编辑组编辑作品；主编 `R101` 和责编 `R102` 的新增审稿范围见上节。三者首次均可在 [V2「作者站内信」](https://shbook.top/admin-v2/#/admin/author-messages) 向全站启用作者单发，不限分管作品。旧后台「系统管理 → 系统角色 → 修改」新增「给作者发送站内信」，V2 也能撤销。撤销后不再允许新发信，但不撤回已送达消息、不改变作品权限；多角色账号以实际授权并集为准，内置账号保留发信能力。
- **只初始化三条发信授权。** 本次只在旧库执行[正向授权 SQL](sql/20261228_editorial_message_grants.sql)，不改表结构、账号或角色归属；不改 V2 库权限目录、渠道 API、支付、合同或稿费数据，也不调用外部渠道。[回退核对 SQL](sql/20261228_editorial_message_grants_rollback.sql) 只读。合成库在 MyISAM 写锁下运行正向 SQL 两遍，依次新增 3 条和 0 条。不要在人工撤权后重跑。其他环境部署前先备份，核对旧角色编码、分权读写身份和[启用手册](../admin-v2-api/RUNBOOK.md)；暂停相关写入，在同一窗口初始化三条授权，再配套切换旧站源码、V2 API 和构建文件。
- **验收。** 11 个隔离数据库用例、旧角色/合同/作者搜索回归、390px 和 1366px 的 V2 交互检查通过。源站切换前后各通过 79 项只读检查，切换后 6 个启用总编均有与内置总管理员一致的 97 项 V2 权限，另有 28 个启用主编/责编享有发信与作品编辑权限，但无总编权限。公网复核 V2 入口和 3 个直接引用的资源摘要、新旧登录和作者通知入口、匿名拒绝、PC/WAP 首页、公开作品／章节及 App `ping`。未登录真实账号或试发消息。
- **备份与退版。** 站外私有目录 `/www/backup/shan-v2-editorial.echvReGU` 保留 2,492 个上版源码／静态文件、5 个未变依赖、配置及旧库 `ay_role_level` 的 124 行备份。退版需另获批准，先备份现状、检查权限后续变更和未决操作，校验 `previous.sha256` 及 `release.py` 摘要 `f8c470cf6e3ef530cba98a2d139f188c6ed7e33353dc95af83fe3a34a5622add`，执行 `python3 -B release.py check-live`。确认未被新版覆盖才可执行 `python3 -B release.py restore-previous`，再执行 `check-returned`（用同一脚本）。该操作只退程序和资源，保留授权、已发信及审计；如需撤销本次种子授权，先看 `seed-receipt.json` 和回退核对 SQL，只复核本次实际新增且未被后来更改的三行，禁止整表恢复或重放消息。

## 2026-12-28 后台 V2 权限目录与作者通知热修（New 已上线）

以下为历史热修记录，权限范围见上方总编等权和审稿分权发布记录。

- **北京时间 15:38:34 切换完成**，生产代码 `cb58b1847cfafb3581825bc3dfd8471e80c052a4`，上一版 `f44b44dd0d33483d10ac649a28033763eed49910`。同步 8 个 PHP／模板文件及 513 个管理台构建文件，保留现有散列资源；只移出作者通知中心对应的旧编译缓存，不改通用编译器。Nginx、PHP-FPM 平滑重载，维护开关约 506 毫秒。
- **无表结构迁移、无业务数据回填。** 增设独占回环角色写身份并给原只读账号补齐 5 张表的必要列，按[分权手册](../admin-v2-api/RUNBOOK.md)启用 `ADMIN_V2_LEGACY_RBAC_ENABLED=1`。V2 的「管理员」「角色与权限」直接维护原目录，仅原内置总管理员可写。身份、口令验证和区域范围仍由原站决定；旧后台已有会话的权限缓存需退出重登。作者管理列表的「发送站内信」只为在当前编辑范围内且可接收的作者显示。
- **验收。** 隔离库以专用列级权限走通账号创建、编辑组、角色菜单与区域、撤销、冲突和防重；实际模板编译后渲染五个通知分类；390px、1366px 用隔离响应验证表单和接口方法。源站 49 项 `SELECT`／`EXPLAIN` 及模板检查通过，另用实际只读目录确认 41 个旧菜单定义与内置总管理员的 97 个 V2 权限码。公网新入口及 9 个资源与构建逐字节一致，未登录的目录和作者接口返回 401，裸域及 `www` 通知入口正常跳转登录，App `ping` 正常。未用真实管理员或作者登录，未测试性发送通知或改业务数据。
- **备份与回退。** 站外目录 `/www/backup/shan-v2-rbac-inbox.3hWxZbiY`，限主机管理员。校验了切换前 2,148 个站点／配置文件，旧库 48 张 MyISAM 表（读锁 908 毫秒）、48 张 InnoDB 表及 V2 库 25 张 InnoDB 表的压缩备份，分批备份不是跨库同一时刻快照。若只需停权限目录写入，应关闭专项开关并保留通知修复。若获准整版回退，先暂停新写、另做现状备份、核对未决操作和此后变更；在该站外目录校验 `previous.sha256`、发布脚本摘要 `39b5c2d58b2c4b61ce0e112edd3612c5e6dacd3817ad1ffb493a08b8624edce7` 与 `python3 -B release.py check-live`，仅在清单仍一致时执行 `python3 -B release.py restore-previous`。该操作仅切换程序和配置，**会退掉本次通知模板修复，不回滚数据库**；新版请求退出后再按实际依赖单独审阅 `retire-grants.sql`。不要重跑下方历史脚本、全库导入或重放通知。

## 作者通知中心与 V2 站内信（030）

**New 已于北京时间 2026-12-28 01:07:30 上线，不要重跑。** 网站基线 `f6517b4`，整合 `686f0be`，生产代码 `f44b44dd0d33483d10ac649a28033763eed49910`。作家专区[通知中心](https://shbook.top/?member/tg/)走主站会员路由，手机使用同一响应式入口。已打开的管理台请刷新再办签约。以下第 1–5 项为其他环境的发布顺序。

只通知新事件，不回填历史数据。不改变旧后台的操作和发信逻辑。部署前暂停相关写入，备份两库、旧程序及静态资源；不要重跑下方的历史发布流程。

1. **站点业务库**先执行 [author_notice.sql](sql/author_notice.sql)，核实 `ay_author_notice` 为 InnoDB、utf8mb4，`event_key` 唯一，收件人是会员 `ucode`，不是会员记录 `id`。已有同名表先比对结构。**独立 V2 库**在完整 029 之上执行 [030_author_messages.sql](../admin-v2-api/database/030_author_messages.sql)，核对 `authors.message`（共 97 个权限码）。两份 SQL 可重复执行，不可混库。
2. **最小增量授权**：站点作者页对通知表需要 SELECT、UPDATE (`read_at`)，Web/App 互动写入需要 INSERT。V2 的 `CONTRACTS`、`EDITORIAL`、`LEGACY_BOOK_WRITE`、`ROYALTIES`、`MEMBERS` 各业务写身份只需对通知表追加 INSERT，能看见相应表元数据；三标记写身份还须读取 `ay_content.title`。不为 V2 授通知正文读取、修改或删除权。复核 MEMBERS 已具备作者档案、作品范围读取；书评首次公开的写身份须能按 `ay_member_comment` 的 `id/contentid/uid/pid/puid/status/comment`、`ay_content` 的 `id/mcode/status/uid/title`、`ay_member` 的 `id/ucode/status/nickname/username/useremail/usermobile` 做作者和公开昵称核验。禁止把这些字段返回前端或写入日志。站点须保留相应读取权。
3. **全站审计**：不增加审计表或迁移。确认 Web 与 App PHP 进程都已注入独立的 `ADMIN_V2_AUDIT_DSN`、`ADMIN_V2_AUDIT_DB_USER`、`ADMIN_V2_AUDIT_DB_PASSWORD`，复用现有受限审计身份，能加载 [审计写入器](../admin-v2-api/src/Audit.php) 与 [通知回执](../include/author-notice-audit.php)。确认站点未开启请求结束才提交的全局事务；读者事件只在已确认提交后尽力记账。监测「作者通知审计未确认」并按通知编号核查，切勿让读者重复投票、扣款或评论。
4. **按整组发布**：先部署共用 PHP 辅助和业务写入、作者工作台的控制器/模板/CSS 及 Web/App 互动入口，再同步切换 V2 API 和新前端构建；更新模板编译缓存及 PHP 缓存，禁用私有页缓存。旧前端没有签约 `message` 字段，会被新版 API 拒绝。核对[验收路径](../后台V2功能交付与验收清单.md#作者通知中心与站内信030)。
5. **异常与退版**：按原操作号核对业务和消息（`event_key` 为 `v2:` 加操作号），不重复发信、签约或开单。签约、推荐、自定义信与业务用同一业务库事务；正式单先暂存消息再写原账，若 `ay_gf` 为 MyISAM，宕机或提交异常要人工对单，不能承诺跨引擎或跨库原子性。投票和打赏在通知表就绪后与事件同事务；评论旧表可能非事务，投递失败只记错误，不要求读者重发。监测 PHP 错误和 V2 未决操作。退版先停新写、核清未决项，配套退回程序、模板、资源并刷新缓存，保留通知表、权限码、账单与审计历史，按需撤销新增运行授权，不能用删表退版。

退版后分别执行[业务库保留式核对](sql/author_notice_rollback.sql)、[V2 库保留式核对](../admin-v2-api/database/rollback/030_author_messages.sql)。仅统计，不删除投递记录、操作号或权限。审核通过的书评按 `review:主评编号` 去重，直接互动按原事件键去重，不按 `v2:` 操作号猜测是否送达。

### New · 030 联合发布与回退点

- 站外目录 `/www/backup/shan-v2-notice-030.jEnfiqog`，限主机管理员。00:43:47–00:44:26 分批备份业务库 MyISAM 48 表（显式 READ 锁约 1.05 秒）、InnoDB 47 表与 V2 InnoDB 25 表（各自一致快照），另存授权和站点程序、模板、管理台资源与配置。逐项校验 8 个备份摘要、压缩流结束标志、建表清单和程序原件；未在生产演练全库恢复，不是跨库同一时间点快照。
- 合并版已在本机空库从 029 上连续应用两遍增量和两遍保留式核对，均为 97 权限、97 条内置角色授权、通知表空。New 在既有短维护开关下分库各执行一次，核对通知表 InnoDB、utf8mb4、事件唯一索引；未回填。V2 5 个业务写身份对新表仅增授 `INSERT`；展示位身份增加作品 `title` 读取，MEMBERS 增加书评 `uid,puid` 及作品 `status` 读取。使用共享锁核对责编归属，未给会员身份作品写权。沿用既有 Web/App 业务连接与独立审计连接，未变更原站库级授权或外部渠道。
- 核对 28 个既有目标及 52 个不变依赖；部署 35 个服务端/模板/样式文件及 509 个管理台制品，保留旧页签使用的散列资源。移出 58 个编译缓存、平滑重载 PHP-FPM。维护开关 797 毫秒，主日志对应两秒内有 5 条 GET 503，01:07:31 至 01:18:31 检查无后续 5xx。验收检查 119 项，含受限连接和语句预检、独立审计、启动开关、旧角色映射、收件箱空态；线上未登录、未发信或发起真实付费、签约和结算。发布前已有 1 条 `royalty.monthly.calculate` 未决，未追认或重算。
- 公网检查新旧后台、PC/WAP 首页与书章、收件箱匿名转登录、关键制品哈希。App 的 `ping` 和已公开章段评概要仅在明确参加且未设 DNT 时签发凭条；GET 不等于入账，未向生产提交模拟阅读。独立客户端 `main` 提交 `53676395b591aab343b62551587fac750fd1a2a7`，不含未交接功能。**未分发新 APK**：生产仍指向蒲公英，须在正式版本分支整合、使用原签名、真机验证后独立发布。
- **退版须另批准**。先暂停有关写操作，另备份现状并核对未决、账本、通知和操作号。确认无更新版本或人工变更后，在上述站外目录核对 `previous.sha256`、`switch030.py` 的 SHA-256 `8c0fcdadd4ebcd2250382acdeb67ddd71b08c4f1fb4ac44f9e6df2aa31a032cb`，执行 `python3 -B switch030.py check-live` 做只读预检（已验证当前 2,159 项及回退原件 1,811 项）。确认条件仍一致才可执行 `python3 -B switch030.py restore-f6517b4`，该命令只配套回退代码和资源、移出编译缓存并重载 PHP，不回滚数据。用 `python3 -B switch030.py check-returned`、匿名入站和两份保留式 SQL 复核。待旧请求全部结束、确认没有其他模块依赖后方可单独审阅站外 `retire.sql` 撤销本次增量授权。禁止重放投递、支付或审核，禁止用历史版本脚本覆盖现网。

## 2026-12-27 后台统一账号修订（New 已上线）

**登录请以本节为准，替代 13:38 版本的手工绑定流程。** 北京时间 15:42:49，`7a172ba71142cbc350dba0cc9115f1be3b8cfa04` 已切换。打开 [V2 登录页](https://shbook.top/admin-v2/#/auth/login) 输入原管理员账号密码，或从[原后台](https://shbook.top/admin.php)首页进入。首次使用自动分配审计编号，无须另开账号。不要收藏一次性回跳地址。旧独立密码及其令牌不再接受。人员和角色目录后来新增了受限的 V2 维护入口，见本页最新发布记录。详见[统一登录说明](../admin-v2-api/RUNBOOK.md#双端开通与撤销)。

- **程序变更，不执行 SQL 迁移。** 沿用 `029` 及原分权连接，不批量创建账号、复制口令、修改原角色或重置密码。核对 15 个服务端文件（含一个新目录查询类）及 497 个前端制品，保留旧标签页引用的散列资源；只重载 PHP-FPM。站外备份 `/www/backup/shan-v2-identity.vMMn2EsN/` 包括本次切换前的 790 个文件、摘要和原子交换后的上一版原件，不替代上次数据库备份。
- **核对。** 旧站验密、首次进入、拒绝错误密码、同名隔离、角色范围、停用及两端退出用本机合成身份回归。上线前后通过现有只读连接核对 35 个启用管理员、1 个内置总管理员的权限映射；仅预编译 8 条认证相关语句，不执行登录写入。公网浏览器以 390、414、1366 像素验证匿名登录页、同源表单及前端摘要，包括 `www` 入口转至裸域。原站首页、WAP、旧登录与 V2 入口均返回 200。未用真实管理员密码登录。
- **退版仅限审批后。** 先暂停 V2 新请求，核清新会话、业务结果及未决操作，单独备份当前状态。进入本节站外目录，核验 `previous.sha256`、`identity-switch.py` 摘要 `5b63fa58ea4b1de3c35c95e3148c417cb1a61fcf8e119185e70771ebd2111a0f`，用 `python3 -B identity-switch.py verify-active` 只读核对新旧两侧。无后续变动、确认原独立管理入口恢复条件后，方可用 `python3 -B identity-switch.py restore-bbe8ae3` 退回紧邻上一版。此举会恢复旧的独立登录与手工绑定逻辑，不会回滚数据。复查认证入口、旧会话及服务状态再恢复访问。若已有新版本须逐项逆向合并，**不能**直接运行 13:38 的整版回退脚本。

## 2026-12-27 后台 V2 蓝白版（New 已上线）

**New 已执行，勿重复初始化。** 业务提交 `98fc62003928a193c5d864bff7a98d16162cb13a`，北京时间 13:38 切换。使用 [V2 登录页](https://shbook.top/admin-v2/#/auth/login)；从[旧后台](https://shbook.top/admin.php)交接时也用不带 `www` 的域名。旧入口继续服务。业务覆盖见[交付清单](../后台V2功能交付与验收清单.md)，分配权限见[动作台账](../admin-v2-api/ACTIONS.md)。

### 发布与复核记录

1. **备份和基线。** 站外私有目录 `/www/backup/shan-v2-98fc620.KoGPwl4i/` 保存原程序、静态页、合同、模板、服务配置、授权和数据库备份。旧库 48 张 MyISAM 表短时读锁导出，44 张 InnoDB 表一致性导出，V2 原 13 张表单独导出；分批备份不是跨库同一时刻快照。五份备份摘要、压缩流和建表数量已校验，未演练全库恢复。代码基线 `9fde124`，核对 55 个既有文件和 16 个依赖，正反向补丁检查通过（保留旧 CRLF）。
2. **分库增量。** V2 库自完整 `010` 升到 `029`（19 个增量），实查 25 表、96 个权限码、内置超管 96 项授权、操作和请求检索索引；旧业务库仅执行下方两份正向 SQL，增加 3 张 InnoDB 表。未改渠道列、稿费、合同和支付数据。八个原分发接口、月度和合同等 11 份原代码摘要一致；旧后台渠道入口仅加成功回执，不修改两处授权 SQL。未调用真实分发、打款或签约。
3. **切换。** 按清单安装 API、旧站辅助与模板、读者采集、业务分权与反代配置。移动 54 份旧编译缓存到私有目录，校验 Nginx 后重载 PHP-FPM 和 Nginx，交换 API 源目录与 V2 静态目录，保留旧页签可能引用的哈希资源。核对 94 个服务端文件、502 个前端制品；未把开发路由、测试程序、数据库导出或本地配置发布到站点。
4. **运行作业。** 原每小时审计归档保留；新增每分钟预汇总、每日 00:16 清理过期统计、03:46 清理过期登录数据、04:28 归档完整校验（北京时间）。五个 timer 均已启用。13:50 首次校验、14:01 归档作业回执成功，当时没有历史归档文件可回读。12 组预汇总可更新，PC/WAP 均有访问与章节打开入库，14:09 已观察到 PC 阅读时长和有效阅读。清理任务尚未到首次计划时间，未手动提前清理；已装 App 仍需客户端对接。没有向生产库注入模拟时长。
5. **抽查。** 源站只读检查 93 项符合预期，含 WAP 栏目 `11` 旧连载与编辑推荐各有一项不在当前范围，读取配置会返回 `409`。请由运营核对旧分类和推荐位；未自动换书。公网验证桌面及 414px 登录、主资源摘要、旧登录、PC/WAP 首页，以及 `/?pbcode/contents/22/9069.html`、`/?pbcode/article/14586/`、`/wap/?pbcode/contents/11/9896.html`、`/wap/?pbcode/article/36894/` 公开页面。未登录真实管理员、作者或读者账号，线上没有做业务写入验收。
6. **首次发布状态（已被统一账号修订取代）。** 当时保留原独立超管，未代绑旧管理员。当前无需手工绑定。没有核准的自定义表单列，保持关闭。

### 发布窗口异常与退版

- 13:39–13:47 左右出现主机磁盘 I/O 长等待，公网 TLS 请求曾超时，13:38–13:48 的站点主日志中有 18 条 499。观察到内核写回与文件系统等待，未确认根因。未重启、未调整内核参数，13:48 已复测恢复；14:09:56 回看最近 15 分钟，主日志 2,207 条请求无 499 或 5xx，不能据此排除握手前失败。后续应关注云盘延迟、I/O 压力、阻塞任务与公网可达性。
- **只有决定退版时**，先冻结新写并核对未决操作、归档、上传与合同，另备份当前状态。核对上述目录、`previous.sha256` 和 `release-switch.py` 摘要 `91a0c77e1bea486a5afe332073693bbb1f7063aee667a498dedcc36fc860378b`。14:06 只读预检 71 项现状和 48 项原件一致；未实际回退。有后续变更时请逐项逆向合并，不能整包覆盖。
- 确定无后续变更、作业空闲且维护窗口获准后，在上述站外目录执行 `python3 -B release-switch.py rollback-98fc620-code-only`。它比对清单，停本版四个 timer，撤回代码和运行配置，移出编译缓存并重载服务。保留原归档任务、增量表、授予的数据库身份、业务结果与文件。检查旧登录、访问、付费拦截和原 V2；另行核对不再使用的权限及统计数据保留策略。不要重跑切换、导入历史全库或自动反向入账。

### 其他环境安装与旧库增量

**分库执行。** V2 独立库的建库和 `004`–`029` 增量、授权、统计清理见[启用与回退手册](../admin-v2-api/RUNBOOK.md)。不要在旧站业务库执行 V2 的独立库迁移；`002`、`003`、`099` 是测试用脚本，不能在站点执行。

旧站仅以下两组可选增量。先备份并核对现有业务表和键；若已存在同名表先比对定义，`IF NOT EXISTS` 不会纠正旧结构。按需执行正向 SQL，检查 InnoDB、主键与唯一约束，再把相应表的读写权限限给专用身份，最后开启该模块。两份正向和保留式回退脚本在本机合成库分别重复执行两遍。

|范围|正向 SQL 与生效条件|停止和回退|
|---|---|---|
|审稿回收|[审稿标记](sql/20261227_editorial_bin.sql) 新建 `ay_editorial_bin`，旧读账号 SELECT，EDITORIAL 按需 SELECT/INSERT/DELETE。开启 `ADMIN_V2_REVIEW_BIN_ENABLED` 前核对原作品与章节的状态、预约。|先停编辑写入、关闭专项，再用[保留式核对](sql/20261227_editorial_bin_rollback.sql) 清点。作品和章节状态 0 原样保留；不能重新批量上架，不能删除标记。|
|会员退档与段评举报|[客服标记](sql/20261227_support.sql) 新建 `ay_member_retirement`、`ay_paragraph_decision`。只读账号按需 SELECT；MEMBERS 按需读写退档标记，处置表只查和插入；核对旧段评隐藏位与原表引擎。分别由 `ADMIN_V2_MEMBER_ARCHIVE_ENABLED` 和 `ADMIN_V2_COMMENT_TOOLS_ENABLED` 控制。|先停专项和相关写入，再用[保留式核对](sql/20261227_support_rollback.sql) 清点数量与处置结果；不批量重启会员、不还原已隐藏段评、不清账。|

两组均不变更旧表定义。关闭开关会让旧流程不再使用这些标记，不等于撤销实际业务结果。先核对待复核操作号，涉及文件、正式稿费单、原站 MyISAM 索引等按人工工单逐项核对，不用逆向 SQL 猜测。

## 2026-12-26 App 作品红包与充值、提现兼容修复

- **已有网页红包的站点无需执行 SQL。** App 共用下文的红包账本、资格规则和退款任务，不增加第二份调度。先确认网页红包可用、每分钟退款任务正常；新环境先按下文安装网页红包。
- 先发布 `api/v1/app/redpacket.php`，再更新 `api/v1/index.php`，最后更新 `api/v1/app/bootstrap.php`。通过 `/api/v1/index.php?r=redpacket/feed` 和 `redpacket/rank&rank=books`（或 `users`）读取列表和榜单。`redpacket/send`、`redpacket/claim` 用 POST JSON，令牌只放在 `Authorization: Bearer …` 或 `X-Token` 请求头。检查响应体 `code` 和 `Cache-Control: private, no-store`，不要只看 HTTP 200。
- 仅撤销 App 接入时先撤路由，再恢复入口，待旧请求结束后移出新增处理文件。**不要回滚账本、已入账金币或退款任务**。若要停用整个红包功能，下文的网页停写步骤还须同时停用这两个 App 写接口，包括支持的 PATH_INFO 入口。
- `pay/epay/orders.php` 和 `include/member/include/member.fun.php` 在创建充值和提现订单时显式写入空 `tip`，兼容严格模式下无默认值的非空备注列。无需修改表定义或历史订单。线上两处已修复，回退 App 时保留此修复。
- 回归仅用一次性 MySQL 8.4：按下文网页夹具准备全新库，额外导入 `sql/20261203_app_api.sql`，配置测试端口和密码后执行 `php tests/club-app.php --redpacket`（调用 `tests/app-redpacket.php`）。另用独立空库和测试套接字执行 `php tests/epay.php /tmp/shbook-epay-test.XXXXXX/mysql.sock`；省略套接字只测金额、渠道和验签，不覆盖订单写入。

## 2026-12-26 读者首页访问提速（已在新生产机应用）

**范围**：PC 首页横幅、WAP 首页和公共图片传输。作者端及编辑端代码、渠道、稿费、支付、App 数据接口和书籍正文均未改动。仅修正 `ay_ad.id=104` 的七组图片与跳转地址，改用本站 HTTPS（其中两张图原指向旧 IP），路径和目标作品不变。未改表结构。**生产机已修复，不需要再跑 SQL。**

### 发布和回退

1. 以 `078bef3` 为代码基线，核对服务器上五个文件的摘要后备份。`wap/template/index.html` 去掉隐藏的旧图库，按视口加载推荐图；`wap/template/header_index.html` 提供占位及禁用 JS 时的样式；`wap/template/home-recommendation.html` 保留畅销区直接加载、其他推荐区按需加载和无脚本回退；`wap/include/home.fun.php` 与 `wap/template/home-categories.html` 只限制首页卡片简介长度。五个文件按原路径覆盖，先发布首页加载器再发布推荐卡片，保留属主和权限。WAP 入口直接引用这些模板，生产编译目录检查无匹配项，不动其他页面缓存。不生成静态首页。
2. 仅在恢复旧版数据的环境：先单独备份该广告记录，再用 MySQL 客户端在对应站点库执行 [正向 SQL](sql/20261226_home_banner_https.sql)。语句要求启用状态及变更前内容摘要完全匹配；影响 0 行时先确认是否已应用或已被编辑，不要去掉条件。该表为 MyISAM，不能依赖事务回滚。回退用 [反向 SQL](sql/20261226_home_banner_https_rollback.sql)，同样校验摘要；回退会重新引入旧图源，仅在确需还原该条数据时执行。已在 MySQL 8.4 的独立连接临时表副本上验证：正向两次影响 1、0 行，反向两次影响 1、0 行，逐次摘要正确。线上只执行过一次定向修复。
3. **新生产机专有配置，不随代码覆盖**：Nginx 启用 HTTP/2 和 TLS 会话复用，按 `Accept` 和 Dart 客户端类型选择 WebP，缺预览时返回原图；不缓存动态首页或 API。仅对 Windows 匿名 GET `/wap/` 且来源为本站 `/wap`、无参数、无 Cookie 及 Authorization 的同类突发流量共享 1 次/秒、额外突发 4 次的保护，超量返回 429。Android 安装包前 256 KiB 不限，之后单请求 128 KiB/s。网卡已恢复原来的 `fq` + BBR，没有固定总限速。预览放在 `/var/cache/shbook-covers-v2`，由 `shbook-preview-refresh.path` 监听现有封面、头像和作者图片目录变动，受限服务以 `www` 运行，原件不改。新增分类或年月子目录时要更新监听路径；更换站点根目录时同步调整生成器和监听路径。需要补建时运行 `systemctl start shbook-preview-refresh.service` 并检查服务日志。新图或不适合转换的图片可能继续返回原图，已缓存的预览有效期一天。
4. **生产回退**：新机私有备份在 `/www/backup/shbook-net-20261226.XHimJoRT/`。先核对线上没有后续变更；只退前端时从该目录按原路径恢复 `before-lazy-home-recommendation.html`、`before-lazy-header_index.html`、`orig-index.html`、`orig-home-categories.html`、`orig-home.fun.php`（去掉备份前缀），或使用同版基线文件。仅撤销图片及 Nginx 策略时，先备份现状，再将原 `shbook-migration-20261222.conf` 恢复到 `/www/server/panel/vhost/nginx/`，使用 `/www/server/nginx/sbin/nginx -t` 确认通过后才 `-s reload`，然后 `systemctl disable --now shbook-preview-refresh.path`。有后续改动时仅逆向合并本次差异，不能直接覆盖。保留预览与备份，禁止删除上传目录。广告可独立回退。

### 验证与剩余风险

- 上线前五个生产文件与基线逐字节一致，正向和反向 `git apply --check` 及实际补丁均验证。PHP 8.3 语法、`tests/wap-home-payload.php`、`tests/reader-home-slides.php`、`tests/wap-catalog-page.php` 在隔离默认配置下通过。本机私有配置开启书友圈，与目录用例默认关闭的前提不同，未为测试修改业务开关。
- 匿名访问 `https://shbook.top`，PC 和 WAP 均验证首页、详情及公开章节返回 200；样例 PC `/?pbcode/contents/22/9069.html`、`/?pbcode/article/14586/`，WAP `/wap/?pbcode/contents/11/9896.html`、`/wap/?pbcode/article/36894/`。真实 Chromium 交互验证轮播、滚动、分类切换，无可见坏图及 JS 错误。关闭脚本和不支持观察器的回退用本地样例测试。App 按 Dart 请求 `/api/v1/index.php?r=home` 及 `&channel=girl`，校验频道、返回码与封面内容，不代表真机全流程。未登录或操作后台。
- 最终公网四轮，主文档/接口总耗时中位数 PC 0.64 s、WAP 0.84 s、男频 1.17 s、女频 0.50 s。2026-12-26 19:17:13–19:22:08（北京时间）排除回环，主访问日志 715 条，无 429、499 或 5xx；此窗口没有再次撞上同规模突发，不等于高峰保障。此前同类数百地址并发时有明显 TCP 重传，服务商出口容量及线路稳定性仍需关注。限流只做过小规模回环验证，匹配该特征的正常用户在高峰也可能收到 429。

## 2026-12-26 作品红包（PC / WAP / 书友圈）

**范围**：读者端。作者端、编辑端、渠道分发与结算均未涉及。红包使用站内金币 `ay_member.jinbi`；不产生稿费、打赏或积分，不改旧表定义。游客可浏览，发放和领取须使用启用的注册账号。只展示上架作品，单书列表包括本人和其他书友的记录。两榜按发放本金扣除实际退款后的累计金额排序，各取前 50 名。

| 类型 | 每份 / 每笔最低金币 | 领取条件 |
|---|---:|---|
| 普通 | 1 / 50 | 登录即可 |
| 分享 | 5 / 100 | 红包发出后，本人在书友圈公开发布包含本书的推书帖 |
| 推荐 | 10 / 100 | 红包发出后给本书投一张推荐票 |
| 收藏 | 20 / 100 | 当前已将本书加入书架 |
| 催更 | 100 / 500 | 同样使用一张**推荐票**，不消耗催更票 |
| 粉丝 | 1 / 50 | 本书粉丝贡献榜口径：本人累计打赏金币大于零 |

1～10000 份，每笔本金最多 1000000 金币，按整数随机分配并预留各份保底；同一账号每笔限领一份。另收 20% 手续费，向上取整（100 实付 120，51 实付 62）。推荐、催更共用一次性投票流水，没有可用记录时，确认后扣一张推荐票并与领取同一事务提交。分享不会静默发帖：明确确认后通过原发帖流程发布，沿用频控、幂等与审计；发帖和领取是两笔独立操作，期间可能被抢完，已发布的帖子不会因此撤销。

### 上线、巡检及回退

1. 先备份主库和对应版本代码。在隔离副本确认 PHP 8.3、`pdo_mysql`、`mbstring`、MySQL 8.4、`ay_` 前缀及 **InnoDB** 会员钱包；需有 `ay_member_stow`、[票券](sql/20261210_score_tickets.sql)、[票券金币流水](sql/20261213_score_ticket_coin_delta.sql)、[打赏](sql/20261211_reader_tips.sql)、[书友圈](sql/20261220_club.sql)和[书友圈图片](sql/20261222_club_media_flags.sql)等既有功能。发领使用书友圈的注册会员登录凭证。全站发布前确认书友圈与会员登录同源、`club_mode=public` 且 `club_write_enabled=true`；分享需允许发帖，不改原开关。
2. 执行 `mysql --default-character-set=utf8mb4 --skip-force -u DB_USER -p DB_NAME < upgrade/sql/20261226_red_packets.sql`。仅新增 `ay_red_packet` 和 `ay_red_packet_claim` 两张 InnoDB 表，可重复执行。核对 `SHOW CREATE TABLE` 和发放请求、领取人、投票事件三个唯一约束；如已有同名异构表，停止发布。网页不会自动建表，缺少必要表时不会扣款。
3. 按下方清单原路径一起发布，保留站点私有配置；清理 `runtime/complile` 模板编译缓存并刷新静态资源。确认 `/redpacket.php` 可直达 PHP，`/club/` 的重写保留查询串，两个动态入口不得做公共缓存。不需要重新生成静态页。
4. **在一台任务机上配置每分钟执行**，将路径换成实际值：`* * * * * cd /path/to/site && /usr/bin/php cron/redpacket-refund.php`。未领取本金在发出 48 小时后不再可领，由下一轮任务退回，手续费不退。每轮最多 500 笔，允许安全重跑。告警监控非零退出码及到期未退笔数；失败记录仅记红包编号，同批其他笔仍处理。排除账号丢失、余额上限等问题后重跑，不要手工重复加款。**未调度会导致超时本金滞留。**
5. 退版时先停发、停领（拦截 `/redpacket.php` 的 POST，不要只停社区写入），保留这版退款脚本及依赖，等最后一批满 48 小时并退完。核对下面两项均为空后，执行 `mysql --skip-force -u DB_USER -p DB_NAME < upgrade/sql/20261226_red_packets_rollback.sql` 留存账本统计，撤销调度、恢复原代码并清理模板缓存。回滚**保留**账本、已入账金币、投票和推书帖，不删表、不逆转已完成交易。

```sql
SELECT id FROM ay_red_packet WHERE remaining_amount > 0;
SELECT p.id, p.total_amount, p.remaining_amount, p.refunded_amount, COALESCE(SUM(c.amount),0) AS claimed
FROM ay_red_packet p LEFT JOIN ay_red_packet_claim c ON c.packet_id=p.id
GROUP BY p.id HAVING p.total_amount <> p.remaining_amount + p.refunded_amount + claimed;
```

### 文件与验证

| 文件 | 用途 |
|---|---|
| `template/tpl/html/book.html`、`wap/template/book-panels.html`、`wap/template/header_inner.html`、`wap/style/css/book-detail-ui.css` | 增加 PC 入口，替换 WAP 占位、保持样式并更新资源版本 |
| `include/club.fun.php`、`apps/home/controller/ClubController.php`、`template/tpl/html/club/{layout,redpacket}.php` | 复用主库 PDO、检查账本可用性，支持同源红包登录回跳，加入社区红包页签、列表和榜单 |
| `redpacket.php`、`apps/home/controller/RedPacketController.php` | 单书页面、登录与 CSRF 校验、发包/领取 POST、公开荐书确认 |
| `apps/home/model/RedPacket{Model,Exception,Feed}.php` | 交易与资格、业务错误、只读列表与榜单 |
| `template/tpl/html/redpacket/{layout,list,send}.php`、`static/redpacket{,-list,-send}.{css,js}` | 页面与说明、列表和领取弹窗、类型选择、金额预览、寄语及支付确认 |
| `cron/redpacket-refund.php`、`upgrade/sql/20261226_red_packets{,_rollback}.sql` | CLI 定时退款和账本升级、退版核查 |
| `tests/redpacket.php`、`tests/fixtures/redpacket.sql`、`tests/redpacket-web.php`、`upgrade/README.md` | 合成账务与并发测试、页面集成测试、部署说明 |

- 账务：按 [CLI 测试文件开头](../tests/redpacket.php) 创建全新一次性 MySQL 8.4，执行 `php tests/redpacket.php --fixture`。覆盖两次升级、六类下限、余额不足、重复扣款保护、同秒票据、投票失败回滚、多人争抢、过期部分退款、失败补退和无损回滚。模拟超出余额上限时有一条预期退款失败日志。
- 页面：在另一套独立 MySQL 8.4 空实例导入 `tests/fixtures/club.sql`，按上文执行书友圈及图片、票券及金币、打赏、红包迁移。为 `shbook_club_test` 授予该夹具库权限，设置 `CLUB_TEST_MYSQL_PORT` 和 `CLUB_TEST_MYSQL_PASSWORD`，运行 `php tests/redpacket-web.php --fixture`。使用合成会员 5001、5002，校验游客/CSRF 拒绝、`/club/?tab=redpacket`、`/redpacket.php?book_id=910001`、两榜、跨书隔离、寄语转义、分页和分享重试。此测试不接入真实独立审计库，预期有一条社团审计未配置日志。测试会写入合成数据，不得对正式库执行。
- 上线验收另用隔离账号从小说详情进入，验证登录回跳、充值链接、六类发放、到账和定时退款，再检查原广场、书架和阅读入口；本地夹具不代表已验收生产登录、Nginx 或系统调度。

## 2026-12-23 公开昵称和头像（网页 / App）

1. 先备份数据库及 `uploads/`，在隔离库执行 `upgrade/sql/20261223_member_profile.sql`。迁移只新增独立 InnoDB 表 `ay_member_profile_rate` 保存跨网页/App 共用的修改冷却时间，不修改或回填 `ay_member`、`ay_content`，可重复执行；MySQL 5.5 和 8.4 均已验证。已有头像不会被删除。
2. 部署共享服务 `include/member-profile.fun.php`、`include/member-profile-avatar.fun.php`、App API `api/v1/app/member_profile.php` 及其 bootstrap/index 路由、网页 `apps/home/controller/MemberController.php` 和 PC/WAP 模板、`include/pbcode.fun.php`。Web 表单分开公开资料和登录安全设置；公开表单有会话 CSRF，App 写入只接受请求头 Bearer/X-Token 并且无 Cookie 会话桥。用户名、邮箱、手机继续留在安全表单，不写入 App 公开主页。
3. Nginx HTTPS 站点 server 内包含 `deploy/nginx-member-avatars.conf`，确保该精确 location 优先于通用静态图片和 CDN 回源规则。它只提供规范路径的最终 `.jpg`，限定 GET/HEAD、禁止目录浏览与符号链接，并拒绝 `.pending-*` 临时文件。头像生成位置为 `uploads/media/avatars/YYYY/MM/2位散列/32位随机名.jpg`；不要用 CDN 地址替换这个站点本地目录。确认 Web/PHP-FPM 用户可在 `uploads/media/avatars/` 下创建目录和文件，测试 HTTPS 头像 GET/HEAD 为 200、POST 和 `.pending-*` 为 405/404。
4. 头像只接收 JPEG、PNG、WebP，每个文件最多 5 MiB，输入边长 64–8192 像素、最多 400 万像素，并按 PHP `memory_limit` 再做预解码预算检查；输出为去掉 EXIF/元数据的 384×384 JPEG。若 PHP worker 无法安全解码，服务会返回 422 要求换小图，不要为此提高 FPM 内存限制。公开昵称最多 25 个字符；现有生产字段为 utf8mb3，Emoji 等补充平面字符会明确拒绝，不可用会丢字符的静默截断。昵称和头像分别限频 10 秒、60 秒。
   会员公开昵称与作品署名独立保存：从 2026-12-25 修复起，Web 和 App 改昵称或换头像都不会触碰存量作品（含草稿）的署名和归属。只为这个修复更新共享服务及说明模板，不需要执行数据库迁移，也不回填署名。确需纠正作品署名时先核对原署名和归属，逐本处理；不能把不同署名一律认作错误。
5. App 使用 `GET|POST /api/v1/index.php?r=user/profile`，由当前账号的严格请求头令牌确定用户，不能传用户 ID。GET 返回 `{ucode,nickname,avatar}`；POST 为 multipart，至少传 `nickname` 或 `avatar` 之一。`CONTENT_LENGTH` 检查只作应用层防线，Nginx 和 PHP `post_max_size` 仍需限制请求总大小；本站其他书友圈上传需要允许 30 MiB 多文件表单，不能为此路由把整个 `/api/v1/index.php` 限制到 5 MiB。网页在会员中心「修改资料」编辑；作者资料页保留简介、实名及收款信息，公开昵称/头像只在独立资料页修改。
6. 验收运行 `php tests/member-profile-storage.php <隔离MySQL socket>`、`php tests/app-member-profile.php <隔离MySQL socket>`、`php tests/member-profile-web.php`；由隔离账号在 App 和 PC/WAP 修改昵称及头像，核对公开资料能更新，已有作品（含不同笔名）不变，登录邮箱和手机号不出现在公开 API 或页面。不要在生产账号上做写入测试。

回退代码时**保留** `ay_member_profile_rate` 和所有新头像，不恢复昵称覆盖作品署名的旧逻辑。尤其必须保留 `include/pbcode.fun.php` 中本地 `uploads/media/avatars/` 绕过可选封面 CDN 的分支，以及 Nginx 头像 location，否则回退后的旧版 `ico()` 可能将仍在 `ay_member.headpic` 中引用的头像错误送往封面 CDN，或让头像路径落入通用静态规则。只在有经过核对的数据库与文件备份、且确认没有记录再引用这些路径后，才可另行设计清理；不可盲删文件或执行 DROP migration。

## 2026-12-23 原生 App 书友圈、公开主页与书评

1. 先在隔离库验证备份和迁移。书友圈继续使用原有表，必须已有 [书友圈基础迁移](sql/20261220_club.sql) 及[图片、置顶和精华迁移](sql/20261222_club_media_flags.sql)。执行[书评迁移](sql/20261223_book_reviews.sql)：增加验证码挑战表 `ay_app_book_review_captcha` 和书评/回复查询索引，不替换 `ay_member_comment` 或 `ay_member_comment_re`，不改写已有评论。旧版 MyISAM 的索引变更可能锁表，安排维护窗口。PHP 8.3 需有 `mbstring`、`mysqli`、`pdo_mysql`；评论验证码启用时还需 GD 的 PNG 和 FreeType 支持。
2. 再部署 PHP、PC/WAP 相关资源及 App API（路径 `api/v1/index.php`，路由参数 `r`）。上传需允许单文件 5 MiB、9 个文件和合计至少 30 MiB 加表单开销，核对 Nginx `client_max_body_size`、PHP `upload_max_filesize`、`post_max_size` 和 `max_file_uploads`。保持 `/uploads/club/` 禁止静态直出，帖子图片从 `/club/media/` 按可见性读取。上线先用测试账号核对站点书友圈 `public` 模式和写入开关，不为接入 App 放松站点权限。
3. 后端验收完成后再发新版 App。可用隔离测试账号从 App 选图发帖、在网页查看、在后台置顶和加精，再从 App 查看帖和公开资料。书评双端共表，验证码按站点原开关，开审核时新内容只允许提交者在 App 查看，批准后才公开。书评列表与回复仍只对公开作品可读，无需登录；后台审批入口不变。
4. 回退先撤 App 发布/后端此次接口，再按需执行[书评回滚](sql/20261223_book_reviews_rollback.sql)。回滚移除验证码表及本次索引，保留已有书评、回复和书友圈内容。若只回退 App，不需要回退数据库。不要把新 App 连接到未部署新 API 的环境做写入验收。

书评正向迁移与回滚均须在独立 MySQL 客户端连接执行，遇错立即退出（不要使用 `--force`）。建删索引时仅在该连接临时移除 `NO_ZERO_DATE`、`NO_ZERO_IN_DATE`，保留已有的零日期，不改全局设置；成功后恢复会话原值。正向脚本可在部分执行后重跑。

| `r` | 方法与必要字段 |
| --- | --- |
| `club/feed`, `club/topic` | GET；公开帖、图片、置顶/精华及分页；登录时包含点赞状态 |
| `club/create` | POST multipart；`type,title,body,request_key`，可选 `images[]`、`book_ids[]` |
| `club/delete` | POST JSON；主题作者可传正整数 `topic_id,version` 软删除主题；成功返回 `{topic_id,deleted:true}`；仅公开且写入开放时，主题作者获得 `can_delete=true` 和当前 `version`，其他查看者或停写时的 `version` 为 `null` |
| `club/reply`, `club/repost` | POST JSON；`topic_id,body,request_key` |
| `club/like` | POST JSON；`target_type,target_id,liked`，支持重试用的 `request_key` |
| `user/public-profile` | GET；`ucode`，可分别传 `works_page,posts_page,reviews_page,paragraphs_page`。仅返回公开数据 |
| `book/reviews` | GET；`book_id`、可选 `page`。POST JSON；`book_id,text` |
| `book/reviews/detail` | GET；`review_id`、可选 `page`。POST JSON；`review_id,text`、可选 `reply_id` |
| `book/reviews/captcha` | POST JSON；`book_id` 或 `review_id`。仅在启用验证码时使用，返回 `id,image_png,expires_in,code_length`；提交书评/回复时传 `captcha_id,captcha_code` |

所有新的写接口都使用请求头 App Token；不要把令牌写进 URL 或请求正文。书评读接口以 `captcha_required` 告知客户端是否需要验证码；提交返回 `code=460` 时更换图片并保留草稿。PHP 回归入口：[书友圈](../tests/club-app.php)、[公开主页](../tests/app-public-profile.php)、[App 书评](../tests/app-book-reviews.php)、[网页书评](../tests/book-review-web.php)、[会员中心删除](../tests/member-review-deletion.php)。数据库夹具仅在独立测试实例运行。

如果前述迁移已上线，本次 App 删帖只需部署 `api/v1/app/club.php` 和 `api/v1/app/bootstrap.php`，无需执行额外 SQL。用隔离测试账号确认：非作者不能删帖；作者提交旧版本会收到 `409`，刷新后可用新版本删除；删除后原帖子、回复和关联图片不再公开。

## 2026-12-21 App 作品男频/女频分流

- 发布前备份 `ay_content`，在维护窗口执行 `upgrade/sql/20261221_app_channel.sql`，再部署后台和 App API PHP。脚本通过 `information_schema` 检查字段和索引，兼容 MySQL 5.5+，连续执行多次不会重复 `ALTER TABLE`；页面请求不会建表或改表。执行后核对 `SHOW COLUMNS FROM ay_content LIKE 'app_channel'` 和 `SHOW INDEX FROM ay_content`，应看到 `app_channel`（`0=未分配，1=男频，2=女频`）及 `idx_ay_content_app_channel`。
- 首次迁移保留已有 `1/2` 明确值；其余存量作品优先使用现有 `wap_cat_<scode>_channel` 配置（`boy`/`girl`），再按栏目名中的 `女频`、`女生`、`言情`、`耽美`、`纯爱` 标记为女频，按 `历史`、`军事`、`玄幻`、`奇幻`、`都市`、`游戏`、`科幻`、`悬疑`、`仙侠`、`武侠` 标记为男频。无法确定的栏目故意保留为 `0`，不会被 App 任一频道返回；请在后台「内容管理 → 书籍 → 编辑」逐本选择男频或女频。
- 后台书籍新增/编辑提供 App 频道选择；App `home`、`categories`、`category/store`、`books`、`rank`、`search` 均按该作品字段精确过滤。缺少迁移字段或 schema 探测失败时 API fail-closed（返回空结果），不会回退到栏目名或 UI tab 推断，也不会让男女频互串。WAP 目录与栏目频道规则保持不变。
- 验证：核对频道分布查询结果，并运行 `php -l include/app-channel.fun.php`、`php -l api/v1/app/content.php`、`php -l apps/admin/controller/content/ContentController.php`。如需销毁字段（会丢失人工分配），先备份再执行 `upgrade/sql/20261221_app_channel_rollback.sql`。

## 2026-12-20 书友圈

### 帖子图片、置顶与精华（2026-12-22）

- 在已成功执行 `20261220_club.sql` 的同一数据库上执行 `upgrade/sql/20261222_club_media_flags.sql`。脚本可重复执行，新增帖子置顶/精华字段、图片关联表和审核日志标记前后值；不会删除或改写既有帖子及回复。先备份数据库并核对 `ay_club_topic`、`ay_club_moderation_log` 的定义，再验证新增列、索引及 `ay_club_topic_image`。
- 回滚前先停用写入并备份；`upgrade/sql/20261222_club_media_flags_rollback.sql` 会删除已上传图片的数据库关联、置顶/精华状态及对应审计字段。若需要保留图片或治理记录，先归档；此回滚不删除 `uploads/club/` 下的图片文件。

### 发布前：先迁移，入口和写入保持关闭

1. 核对目标部署提交、PHP 8.3/FPM、MySQL 8.4 及 `mbstring`、`pdo_mysql`（书友圈原生预处理）、`mysqli`（现网站依赖），确认站点连接使用 `utf8mb4`、表前缀是 `ay_`，记录备份及恢复点。先在同基线的独立脱敏库演练，不在生产发测试帖、不使用生产会员或授予未经确认的任何角色。迁移账号需能读取表结构和菜单/权限信息、创建永久表及临时表并写入新增菜单；回滚账号还需能删除菜单和权限。维护窗口内暂停后台菜单与角色修改：旧权限表可能不是 InnoDB，不能依赖事务回滚。
2. 从项目根执行正向脚本，选定正确的数据库（替换示例中的 `DB_USER`、`DB_NAME`；不要使用 `--force`）。在隔离库连续执行两次，均应成功且显示 `club_preflight = OK` 和同一个菜单编码；新增十一张 InnoDB、`utf8mb4` 社区表（含 `ay_club_repost`、`ay_club_repost_reply`、`ay_club_like`、`ay_club_like_request`、`ay_club_notification`）与唯一书友圈菜单，不修改旧字段、不给角色授权。任何冲突或报错都要停止发布；先核对 `club_preflight`、`SHOW CREATE TABLE` 和会员菜单，不强制重跑，不覆盖旧定义。转发及其回复通过源主题可见性 JOIN 隐藏，不扩展现有举报/后台治理对象类型。

   ```sh
   mysql --default-character-set=utf8mb4 --skip-force -u DB_USER -p DB_NAME < upgrade/sql/20261220_club.sql
   ```

3. 迁移只定位唯一启用的顶级「会员管理」，或带启用的 `/Member/index`（也接受 `/admin/Member/index`）子菜单的顶级「会员中心」。以后者命名的旧版侧栏中，「书友圈管理」与「会员管理」「文章评论」同级，均归入「会员中心」。若目标库沿用其他命名、层级或存在多个候选，先确认真实菜单树与授权策略；不能改挂到「内容管理」或给全部责编添加父级权限。以下核对须返回一行正确的父子关系；首次迁移后第二个查询应返回零行。重复迁移应保留已明确授予的运营权限。

   ```sql
   SELECT child.mcode, child.pcode, child.name, parent.name AS parent_name, parent.pcode AS parent_depth
   FROM ay_menu AS child JOIN ay_menu AS parent ON parent.mcode = child.pcode
   WHERE child.url = '/admin/ClubModeration/index';
   SELECT rcode, level FROM ay_role_level WHERE level = '/admin/ClubModeration/index';

   SHOW CREATE TABLE ay_club_topic;
   SHOW CREATE TABLE ay_club_reply;
   SHOW CREATE TABLE ay_club_topic_book;
   SHOW CREATE TABLE ay_club_report;
   SHOW CREATE TABLE ay_club_moderation_log;
     SHOW CREATE TABLE ay_club_rate_limit;
     SHOW CREATE TABLE ay_club_repost;
     SHOW CREATE TABLE ay_club_repost_reply;
     SHOW CREATE TABLE ay_club_like;
     SHOW CREATE TABLE ay_club_like_request;
     SHOW CREATE TABLE ay_club_notification;
   EXPLAIN SELECT id, created_at FROM ay_club_topic
      WHERE status = 'visible' ORDER BY created_at DESC, id DESC LIMIT 20;
   EXPLAIN SELECT id, created_at FROM ay_club_topic
      WHERE status = 'visible' AND type = 'recommendation' ORDER BY created_at DESC, id DESC LIMIT 20;
   EXPLAIN SELECT id FROM ay_club_reply
      WHERE topic_id = 1 AND status = 'visible' AND id > 0 ORDER BY id LIMIT 30;
    EXPLAIN SELECT id FROM ay_club_report WHERE status = 'open' AND id > 0 ORDER BY id LIMIT 20;
    EXPLAIN SELECT id FROM ay_club_repost
       WHERE source_topic_id = 1 AND status = 'visible' AND id > 0 ORDER BY id LIMIT 30;
     EXPLAIN SELECT id FROM ay_club_repost_reply
        WHERE repost_id = 1 AND status = 'visible' AND id > 0 ORDER BY id LIMIT 30;
     EXPLAIN SELECT id FROM ay_club_like
        WHERE target_type = 'topic' AND target_id = 1 AND status = 'active';
     EXPLAIN SELECT id,created_at FROM ay_club_notification
        WHERE recipient_id = 1 AND read_at IS NULL ORDER BY created_at DESC,id DESC LIMIT 20;
   ```

    核对索引分别为 `idx_club_topic_public`、`idx_club_topic_type`、`idx_club_reply_topic`、`idx_club_report_queue`、`idx_club_repost_source`、`idx_club_repost_reply_parent`、`uq_club_like_target`、`idx_club_like_request_target`、`idx_club_notification_recipient` 和 `idx_club_notification_unread`；在空库或极小夹具上优化器可能不选索引，应用有代表性的隔离数据复核。确认会员、作品、后台操作人引用的都是对应旧表的 `INT UNSIGNED` 主键；社区自增主键与内部引用为 `BIGINT UNSIGNED`。页面请求不会执行建表或改表。
    点赞写入使用 `setLike()` 或 `toggleLike()` 的 32 位小写十六进制 `requestKey`。`ay_club_like_request` 永久保留 `(member_id,request_key)` 的目标和期望状态；旧请求重试返回当前状态，不会因后续取消/重赞而再次翻转。`setLike()` 适合客户端明确传递目标状态，`toggleLike()` 也具备同一请求键的强幂等保护。当前状态保存在 `ay_club_like.status`（`active`/`removed`），计数只统计 `active`，对象或任一可见父级隐藏/删除时模型返回 404，不泄漏点赞记录。
    主题回复、转发和转发回复会在各自内容事务内写入消息事件；点赞仅在从未点赞切换为 `active` 时写入。`ay_club_notification` 以 `(actor_id,recipient_id,type,target_type,target_id,reference_type,reference_id)` 唯一去重，取消点赞不删除历史通知，取消后再点赞返回同一事件 ID，不重复通知。`type` 为 `like`、`reply`、`repost`、`repost_reply`；消息中心分类 `likes` 映射 `like`，`comments` 映射 `reply`/`repost`/`repost_reply`（转发事件在现有评论页合并展示），`follows` 当前固定空（尚无关注数据源）。只有收件人可标记已读；查询先按对象及所有父级可见性过滤，再分页。
4. 核对目标 Web 已包含 [`sh_member_auth_login_url()`](../include/member/include/auth-dialog.fun.php#L59-L81)。该登录回跳助手由 `9a78532` 引入；历史切换记录中的 `93b9d36` 不含此助手，补丁能应用不代表可直接启用。社区只使用现有账号密码、验证码和状态校验；严格 `/club/` 回跳不执行旧 WAP 身份桥，普通登录回跳仍保持原行为。缺助手时保持社区关闭，先确认目标应用版本，不在社区另造登录。
5. 更新应用后清理 `runtime/complile` 模板编译缓存。如果 Nginx 需要显式映射，按 `deploy/nginx-club.conf` 核对现有 HTTPS 站点，变更只涉及 `/club` 和 `/club/…`，通过 `nginx -t` 才重载，不改旧站 URL、FastCGI 分流或 Cookie 范围。Nginx 还须加载其中禁止直取 `/uploads/club/` 的规则；图片通过 `/club/media/…` 按帖子可见状态读取。Apache 部署需启用仓库根 `.htaccess` 的重写规则来阻止直取。实际部署值仅填入可选的 `config/club.php`，不提交私有配置或白名单：`club_mode` 默认为 `off`，`club_write_enabled` 默认为 `false`，`club_pilot_member_ids` 使用已启用会员的 `ay_member.id`。

### 运营授权与试运行

- 首次未特别授权运营角色时，只有沿用现有超管规则的后台账号可浏览治理页。由管理员在原「角色管理 → 修改 → 菜单权限」只勾选已经确认的运营角色的「书友圈管理」，其内部权限值为 `/admin/ClubModeration/index`（不是浏览器路径）；保留已有其他授权不变。侧栏还沿用原有的父组浏览权限：若角色原本没有该权限，不因本功能自动增授，可先验证其直接入口。授权后退出重登以刷新菜单和会话权限；撤权后即使旧会话还显示菜单，也不应再读写社区治理数据。
- 后台固定入口为 `/admin.php?p=/ClubModeration/index`，`tab` 可取 `reports`、`topics`、`replies` 或 `logs`。先在隔离环境检查超管、明确授权运营、未授权账号和撤权后旧会话；跑通登记举报、处置、审计和恢复。
- 开启白名单写入前，按[真实登录放行判据](../书友圈开发文档.md#真实登录放行判据)用 PC/WAP 在隔离 HTTPS 环境验收真实登录、注销及切号。当前接入只在原账号密码、验证码和状态成功后签发社区标记，严格社区回跳跳过非密码 WAP 桥；如果任一真实认证验收失败，保持 `club_write_enabled=false`，不以注入测试会话替代。核对通过后前台设 `club_mode=pilot` 并按计划开启写入，用白名单测试会员验证选书、发帖、回复和举报；确认仅登录且启用的注册会员可回复。双端和旧站回归通过后才按审批将 `club_mode` 设为 `public`，游客只读。先设 `club_write_enabled=false` 即可停写而保留允许的阅读，后台仍可治理。

### 保留数据回滚

1. 先设 `club_write_enabled=false`，有需要再设 `club_mode=off`；在回退前停止后台治理并冻结菜单和角色修改。记录十一张社区表的准确行数和必要的样本状态，保留备份。将应用回退到发布前版本；如果加过路由，撤回专用社区映射，`nginx -t` 成功后重载，清理模板编译缓存。保留当前 PHP/MySQL 基线，不切库。
2. 对已成功执行正向迁移的同一数据库执行回滚脚本（同样不用 `--force`）：

   ```sh
   mysql --default-character-set=utf8mb4 --skip-force -u DB_USER -p DB_NAME < upgrade/sql/20261220_club_rollback.sql
   ```

     `club_rollback_preflight` 应为 `OK`，`remaining_club_menus`、`remaining_club_grants` 都为 `0`；脚本逐表给出保留行数，应与停写时一致。在隔离环境重复回滚，结果应相同，并用上面的 `SHOW CREATE TABLE` 查核十一张表和索引均在。若发现非本迁移拥有的菜单、菜单子项或非规范权限，不扩大删除范围，先核对。脚本只撤销本模块菜单和同 URL 的明确授权，不删除帖子、回复、转发、作品关联、举报、审计、限频、点赞请求账本、点赞或消息数据；其他后台权限与菜单保留。转发及转发回复暂不接入现有举报/后台治理对象类型。
3. 复测旧站首页、作品与章节、登录和原后台入口。恢复发布时重跑正向迁移，核对已保留数据，重新确认并明确授予运营角色，再由白名单开始；不会自动恢复曾撤销的授权。

## 2026-12-16 作品签约与合同生成

- 本地或目标环境先备份数据库，再执行 `upgrade/sql/20261216_book_contract.sql`。脚本新增 `ay_book_contract`，把现有签约作者名下已审核的作品按历史已签约记录导入；不会改写 `ay_member.sign`、作品归属或渠道字段。脚本可重复执行。
- 部署代码和 `include/member/contracts/template.docx` 后，在 PHP 7.4+、ZipArchive 与 SimpleXML 可用且 `uploads` 可写的环境执行 `php upgrade/tools/20261216_book_contract_backfill.php`，为导入的历史签约记录生成合同文件。缺少的作者资料会在合同中标为“请人工填写”，不伪造身份信息。文件保存在受限访问的 `uploads/contracts/`，只能通过登录后的作者/编辑合同页下载。
- Apache 环境由程序写入目录级拒绝规则。若目标环境使用 Nginx，还需在站点 `server` 配置中加入 `location ^~ /uploads/contracts/ { deny all; }`，防止绕过登录下载路由直取文件。
- 作者申请入口为 `/index.php?p=/member/sign`，合同记录为 `/index.php?p=/member/contracts`；编辑入口为 `/admin.php?p=/BookContract/index`。编辑发起后作者需确认；作者发起后编辑需确认。双方确认成功后保存资料快照并自动生成合同。历史合同缺少的作者红字资料可由有权编辑在“签约”栏目补填并重新生成。只有 `ucode=10001` 能取消有效签约状态。
- 后台权限随现有 `/Sort/index` 角色权限增补，只显示给已有内容管理权限的角色。`未审核` 和 `待审章节` 两栏沿用现有后台书籍/章节审核入口。
- 回滚前先恢复代码，再执行 `upgrade/sql/20261216_book_contract_rollback.sql`，撤销新增菜单和角色入口。为保留合同及签约状态，回滚不会删除 `ay_book_contract` 或已生成文件；确认备份后如需彻底清理，应单独归档并人工删除该表和 `uploads/contracts/`。

## 2026-12-14 排行榜日/周/月/总榜

- 发布前备份 `ay_member_buy` 和 `ay_member_stow`，再执行 `upgrade/sql/20261214_rank_periods.sql`。脚本可重复执行，只增加周期榜查询索引，不修改订单、收藏或作品数据。
- 日榜按北京时间当天统计，周榜从周一开始，月榜从当月 1 日开始，周期均截至次日零点。畅销周期榜按金币订阅订单数排序，总榜沿用作品累计订阅数；收藏周期榜按周期内收藏人数排序，总榜按当前收藏人数排序。无周期记录时返回空榜。
- 索引分别为 `ay_member_buy(lx, create_time, id)` 和 `ay_member_stow(create_time, id, uid)`。核对方式为 `SHOW INDEX FROM ay_member_buy` 和 `SHOW INDEX FROM ay_member_stow`，确认索引名分别为 `idx_rank_sale_period`、`idx_rank_favorite_period`。新增索引期间数据库会重建对应表。
- 部署 PC、WAP 与 App API 代码后清理 `runtime/complile` 中的 PHP 模板缓存。验证收藏榜和畅销榜的日、周、月、总榜，并检查 App 排行榜接口返回的 `rank_metric`。
- 回滚时先恢复代码并清理模板缓存，再执行 `upgrade/sql/20261214_rank_periods_rollback.sql` 删除新增索引。该操作不影响订单、收藏及作品数据。

## 2026-12-12 正式稿费的作者归属

- 发布前备份 `ay_gf`，暂停正式稿费写入和作品删除、改归属等操作。先在站点数据库执行 `upgrade/sql/20261212_ay_gf_author.sql`，核对结果，再部署 PHP 并恢复写入。脚本包含一次性 `ALTER TABLE`；若中途失败，先检查列和索引是否已创建，不要直接重跑完整脚本。
- 新记录保存录入时绑定的作者会员编号（`ay_content.uid` 对应 `ay_member.ucode`），编辑金额不重写归属。作者稿费明细、稿费分和等级不再随作品删除或改归属而变化。原有金额、月份、折算和等级口径不变。
- 存量记录按迁移时的作品作者补录，延续旧系统的归属口径；这不是对历史收款人的证明。已删作品、未绑定作者等无法补录的条目保留 `author_uid = NULL`，不计入任何作者，须凭历史结算凭证按记录核对。上线前记录待核条数；对已知曾改归属的作品也应核对。不要按书名、笔名或订阅统计推猜收款人。
- 回退 PHP 时保留 `author_uid`，并继续暂停上述写入，旧代码既不保存也不读取该字段。可执行 `upgrade/sql/20261212_ay_gf_author_rollback.sql` 核对快照保留情况。

## 2026-12-12 章节更新时间

- 发布前在站点数据库执行 `upgrade/sql/20261212_article_updated_at.sql`，再更新代码并清理 `runtime/complile`。脚本可重复执行，为 `ay_article` 增加可空的 `updated_at` 字段，不修改章节正文、作品、订阅和渠道字段。
- 作者新增或编辑章节、后台新增或编辑章节、后台审核公开、定时章节到点公开时，写入北京时间。作者端章节列表显示日期，后台章节列表显示完整时间；字段为空时显示“—”。迁移前的历史章节没有可靠时间来源，不回填。
- 历史正文实体修复：先备份数据库，再执行 `php upgrade/tools/20261212_fix_entities.php` 预览，确认后加 `--apply` 写库。脚本只处理《魂穿蜀山，你们却称我炼魂天尊！》全部章节和两章已知双重转义正文，将 HTML 实体还原为正常 Unicode 字符；可重复执行，不修改作品更新时间、章节状态和渠道字段。修复后需渠道重新拉取对应章节才能更新外部缓存。
- 回退代码时保留已记录的更新时间和已修复正文。可执行 `upgrade/sql/20261212_article_updated_at_rollback.sql` 检查保留字段。

## 2026-12-11 段评图片与回复

- 发布前执行 `upgrade/sql/20261211_paragraph_comment_media.sql`，再部署代码并清理 `runtime/complile`。迁移可重复执行，新增 `ay_member_xidcmt_media`。主评、回复、段落编号和历史记录沿用原表。
- 每条正文段评可发一张图片，也可只发图。接受最大 4 MiB、最长边不超过 4096 像素的 JPEG、PNG 和 WebP。PHP 需有支持 WebP 的 GD，上传大小需允许 4 MiB，`post_max_size` 需留出表单开销。服务端重新编码为最长边 1600 像素的 WebP，保存在站点 `/uploads/paragraph-comments/{章节ID}/`。确认 PHP 有写权限、静态服务能返回 `image/webp`，以及图片域名可回源到该目录。
- App 沿用 `chapter/paragraph-comments`。发布时可用 multipart 字段 `image`，主评新增 `image` 字段，值为 `null` 或 `{url,width,height}`。回复列表用 `GET action=replies`，传 `chapter_id`、正整数 `paragraph`、`hash`、`comment_id` 和可选 `before`，返回 `list,next_before`。回复使用 `POST action=reply`，同样传章、段、hash 和主评 ID，再传 `text` 与可选 `reply_to`，省略或传 `0` 表示直回。
- 回退时一起恢复两端阅读模板、JS、Ajax 及 App API，保留媒体表和上传目录，可运行 `upgrade/sql/20261211_paragraph_comment_media_rollback.sql` 核对。备份时同时保留数据库与图片目录。软删主评会从段评接口隐藏附件，已知的静态图片地址仍能访问。迁移核对中隐藏的媒体记录也可能来自正常软删。

## 2026-12-11 作者首页码字日历

- 发布前执行 `upgrade/sql/20261211_author_writing_calendar.sql`，部署后清理 `runtime/complile`。迁移为章节表增加两个可空字段，可重复执行。
- 在作者中心 `/index.php?p=/member/ucenter` 底部按月份查看每日字数。按北京时间统计作者首次提交的新章节正文字数，预约章节按提交日期计入。草稿、改稿与历史缺少记录的章节不计入。作品数据页保留首发统计。
- 回退代码时保留记录，可执行 `upgrade/sql/20261211_author_writing_calendar_rollback.sql` 核对字段。

## 2026-12-11 作者分卷管理

- 发布前备份数据库，执行 `upgrade/sql/20261211_author_volume.sql`，再更新 `include/author-volume.fun.php` 与 `include/member/pc/yc_chapter.html` 并清理 `runtime/complile` 模板缓存。WAP 章节管理复用 PC 模板。两张新增 InnoDB 表保存卷名、排序及章节归属，脚本可重复执行；页面请求不创建表、不修改既有表结构。
- 作者通过 `/index.php?p=/member/yc_chapter/作品ID` 新建、改名、排序、删除分卷，勾选章节后批量移动，按分卷筛选。卷排序只作用于工作台分卷选项，章节仍沿用原有顺序。删除卷保留正文、发布状态与历史订阅，所属章节回到未分卷。旧章节默认未分卷。
- 当前环境 `ay_member_buy` 使用 MyISAM，金币账户使用 InnoDB，原有扣款与购买写入无法组成可回滚事务。此次界面明确禁用免费／付费调整，不保存待生效定价，不修改账单、渠道接口及现有阅读鉴权。已发布章节显示按站点免费章节数及作品金币／积分／权限配置推导的现有计费标签，实际个人权益仍由原鉴权处理。安全支持新定价需要后续独立的事务型购买账本及完整调用链接入。
- 回滚时恢复上述两个代码文件到发布前版本、清理模板缓存，保留新增表。执行 `upgrade/sql/20261211_author_volume_rollback.sql` 核对保留条数，重新发布新版后可继续使用元数据。

## 2026-12-11 作者数据与评论管理

- 发布前在站点数据库执行 `upgrade/sql/20261211_author_publication.sql`，再更新代码并清理 `runtime/complile`。脚本可重复执行，增加可空的 `ay_article.first_published_at`。签约作者直接公开、后台审核公开和定时公开时记录首次公开的北京时间，已有记录在改稿或重新公开时保留。历史缺失日期不回填。
- 验证作品数据页 `/index.php?p=/member/yc_info/作品ID` 的月份切换、首发及预约统计。直接公开和定时公开各一章后，检查 `first_published_at` 和对应日期的统计。金币订阅按订单计数，现有收藏和书评按各自记录时间统计。
- 在 `/index.php?p=/member/yc_comments/作品ID` 验证书评、本章说和段评，检查作者只能处理自己作品的评论。读者通过 PC/WAP 阅读页进入本章说，沿用现有章节及会话权限。
- 回退代码时保留首发时间和评论记录。可执行 `upgrade/sql/20261211_author_publication_rollback.sql` 检查保留字段。

## 2026-12-05 作者章节草稿箱

- 时机：部署包含作者草稿箱功能的版本前执行一次正向 SQL。
- 正向脚本：`upgrade/sql/20261205_author_draft.sql`。脚本使用 `CREATE TABLE IF NOT EXISTS`，可重复执行。
- 影响：新增独立表 `ay_author_draft`，保存作者、作品、章节草稿及更新时间；不修改现有业务表。
- 回滚：确认不再需要草稿数据后，手动执行 `upgrade/sql/20261205_author_draft_rollback.sql`。回滚会永久删除草稿表及其中数据，请先备份。
- 验证：执行 `SHOW TABLES LIKE 'ay_author_draft'`，并检查表字段与索引。

## 2026-12-06 同一作品的多份章节草稿与提醒

- 使用 64 位 PHP。先确认上面的草稿箱迁移已经执行，再对站点数据库执行 `upgrade/sql/20261206_author_draft_picker.sql`。脚本可重跑，保留原草稿及其链接。
- 确认 `ay_author_draft.picker_muted` 已添加，以及 `ay_author_chapter_draft` 的自增起点至少为 `4294967296`。之后部署代码并清理 `runtime/complile`，让作者端实例一并切换到新版。
- 回滚时保留两张草稿表和新增字段，参考 `upgrade/sql/20261206_author_draft_picker_rollback.sql` 核对数据。回退旧版代码期间只能从草稿箱访问旧表记录。重新部署新版即可访问新表中的草稿和原有提醒设置。

## 2026-12-07 段评举报

- 启用前在站点数据库执行 `upgrade/sql/20261207_paragraph_comment_report.sql`。脚本可重复执行，只新增独立的 `ay_member_xidcmt_report` 表。应用先更新时，举报接口返回 `code=503`，后台举报页提示执行升级。
- 用 `SHOW CREATE TABLE ay_member_xidcmt_report` 确认表和 `(reporter_ucode, comment_id)` 唯一键，然后发布应用并清理 `runtime/complile` 模板缓存。通过后台评论列表的「段评举报」标签查看记录，入口为 `/admin.php?p=/MemberComment/index&paragraph_reports=1`。
- 在隔离环境中，用有章节权限的已登录读者举报他人的可见段评，并重试同一举报。两次均应成功，后台应只有一条记录，保留首次原因和快照。验证评论内容和段评数量未发生变化。
- 回滚时回退后端代码并清理模板缓存。若已执行迁移，在回退前后运行 `upgrade/sql/20261207_paragraph_comment_report_rollback.sql` 核对举报数量。回滚保留举报表和记录，重新发布新版即可恢复访问。

## 2026-12-07 App 账号云书架

- `api/v1/app/bootstrap.php` 注册 `shelf/sync`，`api/v1/app/user.php` 处理同步。GET 返回当前账号的完整书架，POST 每次接收最多 100 条明确的加入或移除操作。请求中的账号必须与登录令牌对应。站内作品使用网页书架的 `ay_member_stow`，同步保留既有书签及网页收藏时间，无需另建书架表。
- 发布时先更新 PHP 和段评举报表，再发布 App。App 首次升级会保留本机藏书、阅读进度和章节缓存，登录后把访客书架里的站内作品合并到当前账号。阅读进度、缓存和本地示例继续保存在设备上。
- 验证时可用同一测试账号在 App 加书，再从 PC 和手机网页查看或移除，最后在 App 同步。换用另一账号确认收藏保持独立。测试离线增删时，恢复网络后应补传本机改动。
- 回退 PHP 后，网页继续使用同一份书架数据。新版 App 保留本机书架和待同步的操作，重新发布接口后可继续同步。
- 段评举报涉及 `api/v1/app/paragraph_comments.php`、`include/paragraph-comment-report.fun.php`、后台 `MemberCommentController.php` 与评论列表和举报模板。两项功能均未涉及渠道分发或结算。

## 2026-12-08 App 和网页继续阅读

- 新增独立的 InnoDB 表 `ay_reading_progress`，用会员 `ucode` 与作品 ID 存储最近位置。访客进度保存在 App 或浏览器本地，登录账号不会认领访客记录。旧账号章节记录按需回退，首次保存精确位置后以新记录为准。
- `api/v1/app/reading-progress.php` 接入现有 App Bearer 鉴权，`api/v1/reading-progress.php` 接入网页会话。两者复用 `include/reading-progress.fun.php`。离线重试按记录时间更新，单本删除与清空历史会挡住早于删除的离线操作。章节正常走原有的可见性及付费权限检查。
- PC、WAP 的详情、章节模板与 `static/reading-progress.js` 支持本地位置和账号同步。会员页、书架和旧 App 历史列表可读到新账号记录。改动范围为读者端和原生 App API，未涉及渠道分发或结算。

### 发布

1. 备份站点数据库，记录服务器当前的 `git rev-parse HEAD`。在服务器站点根目录获取包含本功能的发布提交，先运行迁移，再切换代码。以下以功能分支为例，`DB_USER` 和 `DB_NAME` 替换为站点数据库的用户名和名称。

   ```sh
   git fetch origin feat/continue-reading
   git show FETCH_HEAD:upgrade/sql/20261208_reading_progress.sql > /tmp/20261208_reading_progress.sql
   mysql -u DB_USER -p DB_NAME < /tmp/20261208_reading_progress.sql
   mysql -u DB_USER -p DB_NAME -e 'SHOW CREATE TABLE ay_reading_progress\G'
   git merge --ff-only FETCH_HEAD
   find runtime/complile -type f -name '*.php' -delete
   ```

   如功能提交已合入 `main`，也可将上述 `git fetch` 的分支替换为 `main`。通过文件覆盖发布时同样先执行 SQL，再发布代码，保留服务器私有配置。PHP 需为 64 位。若 PHP OPcache 禁用了时间戳校验，发布后重载站点的 PHP-FPM。
2. 用同一测试账号分别在 PC 网页、手机网页和 App 打开一本已有章节的作品。跨端续读应进入最近打开的章节；滚动或翻页后再跨端检查章内位置。另用无痕浏览器、退出登录后的 App 或第二个账号查看同一作品，验证访客与账户数据独立。通过会员页删除该作品的记录，再回详情检查按钮。接口和模板验证后发布新版 App。
3. 如需回滚，把站点代码切回发布前记录的提交并再次清理模板缓存。新版进度表保留，重发新版后可恢复读取。`upgrade/sql/20261208_reading_progress_rollback.sql` 用于核对保留行数。

### 验证记录

- 在隔离 MySQL 5.5 上连续执行两次正向迁移，运行了保留数据的回滚核对脚本。`tests/reading-progress.php` 在 PHP 7.4 环境验证了旧记录读取、同书账号隔离、已下架或不属于该作品的章节校验、重复和过期写入、向前重读、单本删除和清空后的离线重放。
- PHP 8.3 `php -l` 和 Node `--check` 检查通过。`tests/reading-progress-web.cjs` 使用 Firefox 和本地夹具，覆盖 PC 和 WAP 横向、纵向翻页的续读、本地与账号隔离、离线重试、删除及失效章节回退。运行方式为启动 geckodriver 后执行 `WEBDRIVER_URL=http://127.0.0.1:4461 node tests/reading-progress-web.cjs`。
- 本地站点的 PC `/book001/`、`/?pbcode/article/8154/` 与 WAP `/wap/?pbcode/contents/11/9659.html`、`/wap/?pbcode/article/28343/` 均返回 200 并渲染新版标记。两套 API 均拒绝未登录读取，网页写入缺少专用请求头时返回 `code=403`。部署后仍需使用测试账号在目标服务器上复验跨端流程。

### 续读修复更新

已执行 `20261208_reading_progress.sql` 的站点直接更新代码并清理模板编译缓存。

```sh
git fetch origin feat/continue-reading
git merge --ff-only FETCH_HEAD
find runtime/complile -type f -name '*.php' -delete
```

如果这是首次部署续读功能，先完成上面的建表步骤。发布新版 App 时，使用大于服务器当前发布版本的 Android `versionCode`，以便已安装用户收到更新。用同一测试账号在新版 App 阅读到第三章，退出阅读器后从 PC 和 WAP 的作品详情进入，核对章节与章内位置。

本地 Firefox 回归覆盖慢请求、陈旧浏览器缓存、App 迟到上传、首次阅读和主动选择目录章节。网页临时打开的首章不会自动覆盖已存在的账号进度。

## 2026-12-08 作品角色卡

- 作者端在现有「作品信息」页提供独立的角色卡表单，保存头像、名称、身份和介绍。`apps/home/controller/MemberController.php` 校验会话、CSRF 和作品归属，`include/book-characters.fun.php` 保存有序角色卡。`include/member/pc/yc_edit.html` 和角色卡模板、样式、脚本同时用于桌面和手机作者工作台。角色卡保存沿用作品当前的审核和上架状态。
- `wap/include/book-detail.fun.php` 提供已上架小说的角色卡数据，供 `api/v1/app/content.php` 和 WAP `book-panels.html` 使用。App 和 WAP 在简介下横滑浏览，点击查看完整资料。未配置角色卡的作品继续正常显示。未涉及渠道分发、授权或结算。
- `upgrade/sql/20261208_book_characters.sql` 幂等创建独立表 `ay_book_characters`，现有作品表无需变更。上线前备份数据库，获取发布提交后执行正向 SQL，用 `SHOW CREATE TABLE ay_book_characters` 核对表，再部署网站代码并清理 `runtime/complile` 中的模板编译缓存。若此次同时首次部署续读功能，先按上节执行续读迁移。头像需要 PHP GD（支持 JPG、PNG、WebP），站点须可写入并提供 `/uploads/thumb/characters/`。单张头像上限 2 MB。如一次上传多张超过服务器请求体上限，可分批保存。网站更新完成后发布新版 App。
- 部署后，用测试作者从 `/index.php?p=/member/yc` 进入已上架作品的「作品信息」，保存两张角色卡，再打开作者端、App 和 WAP 详情核对字段及顺序。移除全部角色并保存后，读者页应隐藏该区。未执行迁移时，现有页面仍可访问，角色卡入口和展示暂时隐藏。
- 回滚时切回上一版代码并清理模板编译缓存。用 `upgrade/sql/20261208_book_characters_rollback.sql` 核对保留条数。保留角色卡表和 `uploads/thumb/characters/` 文件，重新部署后可以恢复使用。
- 本地验证使用内存样本执行 `php tests/book-characters.php`，另检查改动的 PHP 和 JavaScript 语法。数据库迁移与线上作者账号尚待在部署环境验证。

## 2026-12-13 金币兑换月票与月度稿费公式

1. 部署前确认已执行 `sql/20261129_gf_monthly.sql`、`upgrade/sql/20261210_score_tickets.sql` 和 `upgrade/sql/20261211_reader_tips.sql`，再执行可重跑的 `upgrade/sql/20261213_score_ticket_coin_delta.sql`。发布后清理模板编译缓存。回退代码时保留金币扣款流水。
2. App 通过 `POST /api/v1/index.php?r=wallet/exchange`，传 `type: "monthly"`、`currency: "coins"` 和 32 位小写十六进制 `request_id`；重试同一笔交易时复用请求编号。每张扣 500 金币；未明确传金币币种的月票请求不会扣款。钱包返回 `wallet.coins` 与 `cost_currencies`；推荐票和催更票仍使用积分。
3. 通过后台“重新统计”或 `php cron/monthly-gf.php --month=YYYY-MM` 按北京时间自然月重算。新公式按订阅和打赏总流水各取 80%，每张实际投出的月票加 4 元；仅兑换未投出的月票不计。没有作者快照的投票按重算时的作品作者归属。
4. 自动统计不创建付款单，也不修改已存的人工金额或正式稿费单。新统计已包含打赏分成；财务按该统计生成正式稿费单前，须核对独立打赏结算单，不要为同一批打赏重复发放。不要把旧的打赏结算步骤与新的合并口径同时用于付款。

## 2026-12-11 作品支持、打赏与打赏稿费

1. 确认已执行 `upgrade/sql/20261210_score_tickets.sql`，再执行 `upgrade/sql/20261211_reader_tips.sql`。打赏扣款依赖 InnoDB 会员表和奖励操作锁。发布后清理模板缓存。
2. 作品页可投推荐票、催更票和月票。排行榜按北京时间自然日、周一开始的自然周、自然月或累计流水排序。打赏榜与作品粉丝贡献榜按消费金币排序。App 可通过 `POST /api/v1/index.php?r=book/tip` 提交 `book_id`、`coins` 和 32 位小写十六进制 `request_id`，重试同一笔打赏时使用相同请求参数及编号。详情接口在 `support` 返回支持数据。
3. 每笔打赏保存当时的金币兑换比例和作者 80% 分成，人民币分成四舍五入到分。作者后台查看按月累计和财务结算单。每月结束后可运行 `php scripts/tip-settlement.php --period YYYY-MM --db-config=/path/to/database.php` 核对金额，追加 `--apply` 生成待支付结算单。重复生成保留已存在的结算单。财务完成付款后，用同一命令指定 `--mark-paid=作者编号 --amount-fen=结算单金额分` 登记支付状态，脚本核对金额并保留首次登记时间。
4. 回退代码时保留打赏流水和结算表，以供核对已扣金币及应付稿费。验证命令为 `php tests/reader-tips.php`、`php tests/score-tickets.php`、`php tests/score-ticket-rank.php` 和 `php tests/tip-settlement.php`。

## 2026-12-10 签到、票券与积分恢复

1. 在维护窗口先执行 `upgrade/sql/20261210_score_tickets.sql` 和 `upgrade/sql/20261210_score_recovery.sql`，确认会员表、票券表及恢复审计表均为 InnoDB。迁移可重跑，并升级恢复审计状态枚举。
2. 执行 `php scripts/score-recovery.php --dump /path/to/shbook_top_2026-11-17_04-00-02_mysql_data.sql.gz` 可连接当前配置数据库做只读 dry-run。报告列出匹配的备份前账号、2026-11-17 至 2026-12-10 清零账号、备份后新增账号和重复／无效记录数。按 Asia/Shanghai 计算日期，清零区间为 `[2026-11-17 00:00:00, 2026-12-11 00:00:00)`。备份前账号必须通过 `id + ucode + register_time` 精确匹配，否则拒绝 apply。
3. 核对 dry-run、隔离副本验证结果并完成实时数据库备份后，在维护窗口执行 `php scripts/score-recovery.php --dump /path/to/backup.sql.gz --apply --db-config /path/to/database.php`。apply 会锁定并复核目标会员，只更新 `ay_member.score`，逐账号写入审计记录，并用固定事件主键阻止重复执行。apply 必须提供目标配置参数。
4. 本地测试执行 `php tests/score-recovery.php` 和 `php tests/score-tickets.php`。原始备份文件不得提交到 Git，脚本不修改备份。


## 2026-12-09 易支付充值

1. 在维护窗口备份站点库。先检查 `ay_member`、`ay_member_money` 和 `ay_tg_jinbi` 的引擎、`ay_member_money.ding` 的长度和索引。入账事务需要这三张表使用 InnoDB，`ding` 至少容纳 20 位字符，并有以 `ding` 为首列的索引。若旧库不符合条件，需由 DBA 在同版本副本验证后单独安排引擎或索引变更。执行 `upgrade/sql/20261209_epay_orders.sql` 新增支付元数据表和渠道交易号唯一索引，脚本可重跑。
2. 用 `upgrade/sql/20261209_epay_orders_rollback.sql` 核对四张表均为 InnoDB。再发布代码并清理 `runtime/complile` 模板缓存。站点继续使用私有配置中的商户、渠道、金额档位和 `rmb2jinbi`。检查 PC 站点配置的完整 URL 从公网可访问，且 `/pay/epay/notify.php` 的 GET 请求直达 PHP，保留完整查询参数。
3. 执行 `php tests/epay.php` 验证金额、渠道和验签。`php tests/epay.php --local` 通过回环地址连接本地 MySQL，以连接级临时表复测两次建表、交易号冲突、订单归属、取消、重复到账、权益和事务回滚。运行完整迁移及回滚核对脚本时，使用独立 MySQL 实例的空库 `epay_test`，将 `/tmp/shbook-epay-test.<随机后缀>/mysql.sock` 传给测试脚本，并通过 `EPAY_TEST_PASSWORD` 提供本地测试账号 `epay_test` 的密码。
4. 上线验收时，用测试账号分别从 PC、WAP 钱包和 App 下单，以配置比例核对金币增加量。重试同一通知，再从后台「订单管理」点「易支付查单」，核对金币和推广流水只变化一次。用户取消只关闭站内订单。若已打开的收银台后来确认付款，仍按原订单金额到账。无易支付元数据的历史 `pay=3` 订单需要结合旧账核对余额，查单会提示待核对。
5. 回滚时保留 InnoDB、订单元数据和渠道交易号。使用回滚核对脚本记录已确认交易数，清理模板缓存。旧代码没有新版的交易绑定与原子入账保护，回退期间应暂停下单并保留渠道未处理通知，恢复新版后查单补齐。

## App 章节／全本订阅

- 开放 App 订阅前，确认主库 `ay_member` 和 `ay_member_buy` 均为 InnoDB，数据库连接使用自动提交。若订阅流水仍为 MyISAM，在同版本脱敏副本验证 `ALTER TABLE ay_member_buy ENGINE=InnoDB`，评估重建耗时、停写窗口与空间，备份后再由 DBA 安排转换；网站不会自动执行 DDL。App 在不支持事务的库上返回 503，不扣费。
- 已转换的库中，扣款与订阅记录同事务提交。切换代码时让所有 App、PC 和 WAP 实例一并更新，旧版实例不会参与共享订阅锁。使用测试账号核对单章、全本、连载新增章节补订及重复提交只扣一次。旧库的网页入口保留原有购买方式；正常插入失败时尝试退回扣款，但在 MyISAM 上断连或进程崩溃不能保证原子性，须核对余额与订阅记录。回退代码时建议保留 InnoDB，不重新转换为 MyISAM。
