# 后台 V2 · 动作、原权限与回退入口

**2026-12-27｜本地验收，非生产开关表。** 对照[22 组业务结论](../后台V2功能交付与验收清单.md)、[API 路由](src/App.php)、[旧身份判定](src/LegacyIdentity.php)、[资源定义](src/CatalogMap.php)、[开关与复核手册](RUNBOOK.md)。本表列出可执行操作，不把一个菜单等同于旧控制器全部方法。

- API 省略 `/api/v2/admin`；未写方法的**查询为 GET，变更为 POST**，冒号后是路径变量。`B` = `/review/:书`，`C` = `/review/:书/:章`。`S` = 旧权限字面 `/Sort/index`，`/admin/Sort/index` 仅够作品列表，不自动推导审核权。表中旧入口表示联动账号需要的旧权限或回退时的业务归口，不是可直接发请求的操作链接。
- **V2 权限码按原站角色和动作实时映射，不是第二套授权。** 取当前身份、区域、对应原动作和业务范围的交集。书域默认另需 `books.read`、模型 18，联动普通责编只看本区本人和未分配，写限本人。显式授权 `/admin/Sort/sharedReview` 后，可对本区未分配的待审稿校对、审核、改待审作品分类或标签，以及调整未到期的章节预约（待审或已审待发）；不会认领稿件、取得别人的分管作品权限或扩大其他写入范围。章域再需 `chapters.read`，除列表和只读预览外，审稿与修改另需 `chapters.read.body`。作者按会员 `ucode`，分配作品按 `id`，责编按 `ay_content.ucode`，不可混用。会员客服、全站统计、社区、无区域的运营资源均是独立的全站能力，**不是**限定在责编书目的权限。
- `联` = 已核实的原站管理员（V2 直登与原站跳转等价）；`总` = 当前实际属于 `R103` 的总编或原内置总管理员（后者的编号和编码必须同时匹配）。`读` 不修改对应业务，敏感查阅可追加审计。`V2` 只操作 V2 自有数据。大写模块名是写入门槛，`+` 后为额外专项开关或能力。关该项后停止新写，回表中原归口核对，**不是**自动撤销已办业务。`202` 只能复核。
- 证据列为 `tests/` 中对应的 PHP 回归入口或验收场景，表示覆盖该业务的代表路径，**不表示所有组合逐个点过**。`浏览器` 指本机 HTTPS 实际接口走查；`定义` 指核对页面/服务/白名单，未独立全流程实测。`catalog`、`cms-tools` 覆盖不同资源共用的字段、授权、版本及限制。独立回归命令见 [README](README.md)。

## 01–02　工作台与身份

|动作|V2 页面 / API|权限和作用范围|开关、旧归口或副作用|证据|
|---|---|---|---|---|
|直接登录|`/admin.php?p=/Index/v2Login` 后 `/auth/legacy`|已启用原管理员，有效区域与原角色|BRIDGE；同源原站表单验证、原锁定策略、一次性凭条，未登记时自动分配审计编号|unified-identity、浏览器|
|已有原站登录|旧首页「进入 V2」或登录页继续当前账号|同上|原站确认后 `/auth/legacy`；不另建账号|unified-identity、浏览器|
|查看本人和菜单|`/me`、`/me/settings`、`/menus`|有效原站身份|读；重查角色，个人置前不改授权|浏览器|
|变更工作区域|`X-Console-Area`|联，已授权区域|仅收窄；不改旧区域表|legacy-identity|
|本人资料、密码、登录|原 Index/ucenter|原站原权限|V2 不另建身份、不绑定独立账号、不重置密码；旧 JSON `/auth/login` 已退役|unified-identity|
|退出 V2|`/auth/logout` 后旧 Index/v2Login logout|当前账号|撤令牌和对应交接，关闭同浏览器旧会话|unified-identity、浏览器|
|旧端退出|旧 Index 退出|当前旧会话|撤对应交接；旧密码变更和账号变动另有撤销钩子|legacy-identity、浏览器|
|查询管理员及权限|`/accounts`、`/accounts/:原管理员ID/permissions`|User/index → `accounts.read`|只读原站目录，不返回口令与凭条|unified-identity、浏览器|
|读取角色及菜单/动作|`/roles`、`/roles/:角色编码`、`/legacy-rbac/meta`|Role/index → `roles.read`|读原站编码、区域、授权路径及菜单字典|unified-identity、legacy-rbac-desk|
|创建原站管理员、启停或分配编辑组|`POST /accounts`、`PUT /accounts/:原管理员ID`|总；`accounts.read`、`accounts.manage`|LEGACY_RBAC；禁止内置账号变更、删除、改密；启停撤销目标 V2 交接|legacy-rbac-desk|
|创建原站编辑组、修改区域和动作|`POST /roles`、`PUT /roles/:角色编码`|总；`roles.read`、`roles.manage`|LEGACY_RBAC；只允许新增源菜单定义的动作，版本核对和操作号；无角色删除|legacy-rbac-desk|

## 03–06　作品管理、审稿工作台

原归口为旧 Sort 下的作品、章节与审核。作品写前比对快照，章节以父作品和 `xid` 共同定位。桌面和手机使用相同接口；审核、七个展示标志均可本页预览后逐项处理，不产生跨作品大事务。

|动作|V2 页面 / API|授权（另见书域、章域）|开关与结果|证据|
|---|---|---|---|---|
|查作品、筛选|`/books`|`books.read`|读；书名、作者、编号、状态、归属、推荐等|legacy-identity、浏览器|
|查书详情|`B`|`books.read`|读；按权限返回可执行项|editorial|
|待审与状态队列|`/review`|书域；章另需 `chapters.read`|读；按当前范围计总数|editorial|
|新建站内书|`/review/create`|联、S、`books.create`，查看/创建均为联动范围|EDITORIAL + MANUSCRIPTS；作者 uid=0、待审；不替用户认领|manuscripts|
|改基础资料、简介和排序|`B` · edit|S、`books.edit`|EDITORIAL；保留所有者；连载/完结用 subtitle|editorial、manuscripts|
|换封面|`B` · edit + cover|另需 `media.read`；`/admin/Sort/chooseCover` 只补选图，不补上传|EDITORIAL；仅就绪的本库素材|manuscripts、media|
|换无标签栏目|`B` · edit + scode|S、`books.edit`|EDITORIAL；同区已启用小说栏目|manuscripts|
|改标签及关联栏目|`B` · tags|联、S、`books.tags` + `books.edit`|EDITORIAL + TAGS；最多 20 个，复核两张标签索引和计数|editorial-tools|
|审核上架|`B` · approve|S、`books.review`|EDITORIAL；有专题再需联动专题权限，重建公开索引|editorial、manuscripts|
|撤回作品|`B` · withdraw|同上|EDITORIAL；保留专题归属，移除公开索引|manuscripts|
|回收作品|`B` · retire|联、S、`books.retire` + `books.review`|EDITORIAL + REVIEW_BIN；仅未公开/待审，置 0，不级联|editorial-tools|
|恢复作品|`B` · restore|同上|同上；恢复待审，旧端处理过则核对并仅移除标记|editorial-tools|
|置顶|`PUT /books/:书/display` · pinned|S、`books.display.manage`|LEGACY_BOOK_WRITE；单列 istop|book-display|
|推荐|同上 · recommended|同上|同上；isrecommend|book-display|
|头条|同上 · headline|同上|同上；isheadline|book-display|
|编辑力荐|`B` · promote|S、`books.display.manage`|EDITORIAL；bjlj|editorial|
|热读精选|同上|同上|EDITORIAL；rdjx|定义|
|火热连载|同上|同上|EDITORIAL；hrlz|定义|
|潜力佳作|同上|同上|EDITORIAL；qljz|定义|
|设定或清空专题|`B` · topics|联、S、`books.topics.manage`|EDITORIAL + TOPICS；已公开，专题清单与旧索引必须匹配|manuscripts|
|转派责编|`B` · assign|总、`books.assign`|EDITORIAL + ASSIGN；同区有效责编，待确认合同阻断|manuscripts（总）|
|改 App 站内频道|`B` · app|S、旧 Content/mod、`books.app.manage`|EDITORIAL；只写 app_channel 0/1/2，不写对外授权|manuscripts|
|查章节目录|`/books/:书/chapters`|S、`chapters.read`|读；无正文|legacy-chapters、浏览器|
|只预览审核结果|目录下 `/:章/review-preview`|另需 `chapters.review.read`|读；不消耗预约|chapter-review-preview|
|审阅正文|`C`|章域含 `chapters.read.body`|读；按纯文本呈现|editorial、浏览器|
|新增章节|`/review/create/:书`|S、`chapters.create`|EDITORIAL + MANUSCRIPTS；待审，可约未来时间，更新书字数|manuscripts|
|校对未公开章|`C` · edit|S、`chapters.edit`|EDITORIAL；0/2 标题、正文、排序。普通段落用纯文本，安全样式逐段校对，正文上限 256 KiB；含图链或引用的旧稿不转写|editorial、review-workbench|
|通过章节|`C` · approve|S、`chapters.review`|EDITORIAL；未来预约转 3，到期公开，已有首发时间不覆写|editorial、浏览器|
|撤至未公开|`C` · withdraw|同上|EDITORIAL；按旧规则处理预约|editorial|
|退回待审|`C` · resubmit|同上|EDITORIAL；状态 2|editorial|
|调整预约|`C` · schedule|S、`chapters.schedule`|EDITORIAL + SCHEDULE；一条未到期预约，状态 2/3|manuscripts|
|回收章节|`C` · retire|联、S、`chapters.retire` + `chapters.review`|EDITORIAL + REVIEW_BIN；无预约，状态 0/2|editorial-tools|
|恢复章节|`C` · restore|同上|同上；不直接发布|editorial-tools|
|给当前稿件作者发信|`B/message`、`C/message`|联、`authors.message` + 对应作品或章节审阅范围|MEMBERS；服务器核对作者、标题和归属，只附名称和编号，不带正文或改状态|review-workbench|
|复核展示结果|`/books/:书/display-operations/:号`，POST 追加 `/reconcile`|原操作者或总，需当前授权|只观察，不重放|book-display|

## 07、20　作者、签约、渠道与稿费

**030 通知增量**：签约 `start/approve/reject/cancel` 必填 `message`，不接受空白；`manual` 不发信。上表三项展示、四个专区实际变动及下表新增正式单自动发信。均沿用对应操作权限，通知表授权与异常处理见[升级说明](../upgrade/README.md)。

签约原归口 `BookContract/index`；写入与文档均需联动身份、`contracts.read` 和书域。`K` = `/contracts/:书/:合同`，未签用 0。`R` = `/royalties/:书`，原归口 Sort 月度及稿费单，写均需联、S、书域、`royalties.read`。这些操作不会发出付款或替作者同意。

|动作|API|权限|开关与结果|证据|
|---|---|---|---|---|
|查作者及档案|`/authors`、`/authors/:码`|`authors.read`，S 或 Member/author|读；按授权显示关联书和提交日历|member-desk|
|查找并单发给作者|`/author-messages`、`/author-messages/:码` · message|联、独立旧授权 `/admin/Member/authorMessage`（或内置账号） → `authors.message`|MEMBERS；全站启用作者，不受作品归属影响；只返回收件人所需字段，校验版本及现有授权；不代填发件人|editorial-message、author-inbox|
|初审通过|`/authors/:码` · approve|总、`authors.review`|MEMBERS；仅启用中 1→2，不签约、不自审|member-desk|
|启停作者的会员身份|`PUT /authors/:码/status`|Member/mod、`authors.read` + `authors.status.manage`|LEGACY_WRITE；影响会员登录，不改签约状态|author-status|
|复核账号状态|`/authors/:码/status-operations/:号`，POST 追加 `/reconcile`|原操作者或总，需当前授权|只观察|author-status|
|查签约队列/详情|`/contracts`、`K`|`contracts.read`|读；待双方、已签、取消、拒绝、旧资料缺项|contract-desk|
|编辑发起|`K` · start|`contracts.manage`|CONTRACTS；待作者|contract-desk|
|编辑同意|`K` · approve|`contracts.manage` + `contracts.document`|CONTRACTS + FILES；作者已同意方能签成，生成文件|contract-desk|
|编辑拒绝|`K` · reject|`contracts.manage`|CONTRACTS；仅待编辑|contract-desk|
|取消生效合同|`K` · cancel|总、`contracts.manage` + `contracts.cancel`|CONTRACTS；保留历史|contract-desk（总）|
|人工补填|`K` · manual|`contracts.manage` + `contracts.document` + `contracts.supplement`|CONTRACTS + FILES；旧已签/已取消，重生成|contract-desk|
|预览|`K/preview`|`contracts.document`|FILES + 本机排版服务；独立查阅留痕。返回 `source` 和 `pages`（固定分页 PNG 的 Base64 数组），不再返回可重排 HTML|contract-desk|
|下载|`K/download`|`contracts.document`|FILES；仅已有文件的已签/取消|contract-desk|
|查渠道集合|`/channels`|S、`channels.read`|读；核准映射，不调用旧 sq GET|protected-books|
|单书替换|`/channels/:书` · replace|联、S、`channels.read` + `channels.manage`|CHANNELS；核准清单内全量替换，空集清空|protected-books|
|批量授权|同上 · grant|同上|CHANNELS；逐书只开选中位|protected-books|
|批量撤销|同上 · revoke|同上|CHANNELS；逐书只关选中位|protected-books|
|月报与明细|`/royalties`、`R`|S、`royalties.read`|读；限定当前作者；正式单最近 200 条，超出提示|protected-books|
|计算/重算|`R` · calculate|`royalties.manage`|ROYALTIES + 核准汇率；保留手工值|protected-books|
|登记月度值|`R` · save|同上|ROYALTIES；按分校验，区分 0 和空值|protected-books|
|只改渠道值|`R` · save_qd|同上|ROYALTIES；不重算其他值|protected-books|
|恢复自动订阅值|`R` · reset_dy|同上|ROYALTIES；取消对应手工覆盖|protected-books|
|新增正式单|`R` · add|仅 R103 或总、`royalties.ledger.manage`|ROYALTIES + LEDGER；按当前作者插入并通知|protected-books|
|修订正式单|`R` · edit|同上|同上；核对原行及作者|protected-books|
|删除正式单|`R` · delete|同上|同上；单条条件删除，不能通过关开关恢复|protected-books|

## 08–11　会员、客服、评论与书友圈

普通会员限定 `sign=0`，写须联动并有 `members.read`；账务核对不返回收款账户。评论另需书域及 `comments.read`，回复另需 `comments.replies`。书友圈 `Q` = `/club/:类型/:号`，类型为 `topic`、`reply`、`repost`、`repost_reply` 或 `report`。版务全部需 `club.read`，处置另需联动且旧 ClubModeration/index 和原模型复验，核对版本、1–200 字理由。

|动作|API|权限 / 原授权|开关与结果|证据|
|---|---|---|---|---|
|会员检索|`POST /members/search`|`members.read`，Member/index|读；请求体传词|member-desk|
|单人权益|`/members/:id/benefits`|另需 `members.benefits.read`，Member/mod|读，留痕；金币、积分和卡期|member-desk|
|单个开户|`/members/enrol` · create|`members.create`，Member/add|MEMBERS + MEMBER_ENROL；组码 1，初始停用|member-tools|
|生成一批|同上 · generate|`members.generate`，Member/addnew|同上；逐人独立登记|member-tools|
|启停|`/members/:id` · status|`members.status`，Member/mod|MEMBERS；单人或本页分批|member-desk|
|换组|同上 · group|`members.group`，Member/mod|MEMBERS；只用有效 gcode|member-desk|
|改昵称|同上 · profile|`members.profile`，Member/mod|MEMBERS；不改密码与余额|member-desk|
|归档|同上 · retire，1|`members.retire`，Member/del + mod|MEMBERS + MEMBER_ARCHIVE；仅停用后归档，保留账务|member-tools|
|恢复档案|同上 · retire，0|同上|同上；不自动重启账号|member-tools|
|查充值|`POST /orders/search`|`orders.read`，Member/order|读；站内状态和金额，绝不调用支付查单|member-desk|
|查提现|`POST /withdrawals/search`|`withdrawals.read`，Member/tx|读；状态、金额，绝不打款|member-desk|
|查书评|`/comments/review`|MemberComment/index|读|member-desk|
|查回复|`/comments/reply`|MemberComment/re|读，含父级状态|member-desk|
|审核或隐藏书评|`/comments/review/:id`|联、`comments.manage`，MemberComment/mod|MEMBERS；逐条检查状态|member-desk|
|审核或隐藏回复|`/comments/reply/:id`|同上 + 回复权|MEMBERS；核对父级|member-desk|
|删隐藏书评|`/comments/review/:id` · delete|联、`comments.manage` + `comments.delete`，mod + del|MEMBERS + COMMENT_TOOLS；仅无下级，物理删除|member-tools|
|删隐藏回复|`/comments/reply/:id` · delete|同上 + 回复权|同上；核对父 ID 与无子回复|member-tools|
|查段评举报|`/comments/report`|MemberComment/index|读；关专项时仅原快照|member-desk|
|结案|`/comments/report/:id` · resolve|联、`comments.manage` + `comments.resolve`|MEMBERS + COMMENT_TOOLS；写处理单|member-tools|
|驳回|同上 · dismiss|同上|同上；不改段评|member-tools|
|隐藏并结案|同上 · hide|同上|同上；原段评位置、时间、作者与快照匹配才置隐藏位|member-tools|
|查社区概况|`/club/overview`|`club.read`|读；超时、7 日讨论、推书、回复、处理耗时|club-desk|
|查内容与举报|`/club/list`、`Q`|`club.read`|读；父链、当前状态、可见附件|club-desk|
|结案举报|`Q` · resolve|`club.reports.manage`|CLUB；只改当前举报|club-desk|
|驳回举报|`Q` · dismiss|同上|CLUB；不改可见性|club-desk|
|举报中隐藏并结案|`Q` · hide|`club.reports.manage` + `club.content.manage`|CLUB；联动原治理日志|club-desk、浏览器|
|隐藏内容|`Q` · hide|`club.content.manage`|CLUB；支持四类对象|club-desk|
|恢复内容|`Q` · restore|同上|CLUB；父对象必须可见，不重开旧举报|club-desk、浏览器|
|主题置顶|`Q` · pin|`club.flags.manage`|CLUB|club-desk|
|取消置顶|`Q` · unpin|同上|CLUB|club-desk|
|主题加精|`Q` · feature|同上|CLUB|club-desk|
|取消加精|`Q` · unfeature|同上|CLUB|club-desk|
|看版务记录|`/club/list` · log|`club.logs.read`|读；受限理由与处置记录，不把理由抄入全站审计|club-desk、浏览器|
|读者举报转发或转评|旧社区提交举报|前台登录、原资格与限频|SH_CLUB_REPOST_REPORTS_ENABLED；关闭不清队列|club-desk|

## 12–18　网站、栏目、运营与媒体

资源列表为 `GET /catalog`，单资源为 `GET /catalog/:资源`。常规写为 `POST /catalog/:资源/:id`，新建时 id=0；带 `area` 的对象按授权区限制。下表旧入口省略 `/`，列表默认 `index`；变更同时检查旧列表和具体动作。**新建、编辑、删除三列分别表示独立动作**，单元格为“旧动作 → V2 权限”；`—` 表示无此常规入口。默认 CATALOG 写连接，站点及企业用 SITE；`*` 另开 CATALOG_TOOLS，`†` 另开 RETIRE_RELEASES，`‡` 另开 TREE。表中变更都要求联动。核验：`catalog`、`cms-tools`、`member-desk`、25 项读投影、浏览器各分组加载；非空数据只在有样本的资源上实测。

|资源 / 旧入口|查询权限|新建|编辑|删除|限制或专用入口|
|---|---|---|---|---|---|
|site / Site|`site.read`|—|mod → `site.manage`|—|区域、站点 1；域名与主题只读|
|company / Company|`site.read`|—|mod → `site.manage`|—|区域；名称、地址、邮编|
|categories / ContentSort|`catalog.read`|add → `catalog.create` ‡|mod → `catalog.manage`|—|区域；同区参照建小说栏目，默认停用；旧网址不变|
|topics / Zt|`catalog.read`|add → `catalog.create` ‡|mod → `catalog.manage`|del → `catalog.delete` ‡|最多两层；只删停用、无子级无书无索引的专题|
|pages / Single/index/mcode/1|`catalog.read`|—|专用接口|—|区域；单页模型 1|
|articles / Content/index 或核准模型|`catalog.read`|专用接口|专用接口|—|区域；启用中的普通文章，排除小说|
|labels / Label|`catalog.read`|add → `catalog.create` *|index → `catalog.manage`|—|仅 1、6、7 型文字或开关|
|types / Type|`catalog.read`|add → `catalog.create` *|mod → `catalog.manage`|del → `catalog.delete` *|编号 1–6 保护；禁止改编码|
|links / Link|`assets.read`|add → `assets.manage`|mod → `assets.manage`|del → `assets.delete`|区域；站内或合规 HTTPS|
|slides / Slide|`assets.read`|add → `assets.manage`|mod → `assets.manage`|del → `assets.delete`|区域；站内图片、分组、排序|
|ads / Ad|`assets.read`|专用接口|status → `assets.manage`|专用接口|旧脚本只切状态，不传到浏览器|
|promotion / Tg|`assets.read`|add → `assets.manage`|edit → `assets.manage`|del → `assets.retire` †|停用、无访问、无金币记录才可删|
|rewards / Tg/jinbi|`orders.read`|—|—|—|推广流水只读；联动还须 Member/order|
|links-in-text / Tags|`assets.read`|add → `assets.manage`|mod → `assets.manage`|del → `assets.delete`|区域；只维护内链规则|
|keywords / Tags|`assets.read`|add → `assets.manage`|mod → `assets.manage`|del → `assets.words.remove` *|候选词预览，不代替随机替换|
|replace / Tags|`assets.read`|add → `assets.manage`|mod → `assets.manage`|del → `assets.words.remove` *|试算不改存量正文|
|app / App|`app.read`|add → `app.manage`|edit → `app.manage`|del → `app.retire` †|仅停用后可移除；涉及强更另需 `app.force` 并确认，不删安装包|
|groups / MemberGroup|`schema.read`|—|mod → `groups.manage`|—|只改组名与说明|
|member-fields / MemberField|`schema.read`|—|mod → `schema.manage` *|—|仅描述和排序|
|models / Model|`schema.read`|—|mod → `schema.manage` *|—|仅显示名|
|fields / ExtField|`schema.read`|—|mod → `schema.manage` *|—|仅描述和排序|
|forms / Form|`schema.read`|—|mod → `schema.manage` *|—|表单名，不改表|
|form-fields / Form|`schema.read`|—|mod → `schema.manage` *|—|仅描述和排序|
|messages / Message|`catalog.read`|—|mod → `catalog.manage`|—|区域；审核与站方回复，不返回联系方式列|
|jobs / cj|`system.read`|—|—|—|状态、栏目、进度、规则号；联动还须 Site/server|

|专用动作|API|权限与原动作|门槛和副作用|证据|
|---|---|---|---|---|
|参数核对|`/catalog/parameters`|`settings.read`，Config/index|读；分组显示配置状态|catalog|
|搜索设置|`/wap/0`|联、`settings.read` + `settings.manage`，Config/index|SITE + WAP_CONFIG；搜索提示、热词、历史|catalog|
|分类推荐|`/wap/:scode`|联、`catalog.read` + `catalog.manage` + `books.read`，ContentSort/index + mod|同上；频道与四组推荐，越权书阻断保存|catalog|
|校对纯文本|`/cms/:资源/:id` · edit|联、`catalog.read` + `cms.text`，Single/mod 或 Content/mod|CATALOG + CMS_TEXT；仅 pages、articles|cms-tools|
|上下架|同上 · publish|同上 + `cms.publish`|同上；状态单独确认|cms-tools|
|新文章草稿|`/cms/articles/0` · create|联、`catalog.read` + `cms.create`，Content/add|同上；无扩展、无访问门槛的适用栏目|cms-tools|
|复制为草稿|`/cms/articles/:id` · copy|同上 + `cms.text` 和 Content/mod|同上；重选唯一网址名|cms-tools|
|批量建草稿|`/cms/articles/0` · batch|新建权 + `cms.batch`，Content/addbatch|同上；逐篇创建|cms-tools|
|新图片广告|`/creative/0` · add|联、Ad/add、`assets.read` + `assets.creative` + `media.read`|CATALOG + AD_CREATIVE；站内路径，固定模板|cms-tools|
|改图片广告|`/creative/:id` · edit|同上，旧 Ad/edit|同上；停用后才可修改|cms-tools|
|删图片广告|同上 · del|另需 Ad/del 和 `assets.delete`|同上；仅可识别的停用固定模板|cms-tools|
|查看表单记录|`/submissions/:id`|联、Form/index、`schema.read` + `forms.read`|FORM_COLUMNS；限定表及列、查阅留痕|cms-tools|
|查素材|`/media`|`media.read`，File/index|读；就绪公开图片|media|
|公开上传|`/media` multipart|`media.read` + `media.upload`，File/index|MEDIA；重编码 WebP，失败按登记号核查|media|

## 19、21、22　运行、统计与审计

|动作|API|权限与范围|副作用及回退|证据|
|---|---|---|---|---|
|工作台待办|`/dashboard`、`/insights`|`dashboard.read` + 各业务读权|读；无权不显示对应总数|reader-insights、channel-audit|
|在线、活跃与时长|`/insights`|Tj/index → `analytics.site.read`|读；全站、新口径；停统计见手册|reader-insights|
|时长排行|同上|另需总、`analytics.readers.read`|读；每组至少 5 人，最多 5 项|reader-insights|
|阅读、收藏、订阅分榜|同上|书域 + `analytics.books.read`|读；每榜最多 10 项|reader-insights|
|单书下钻|`/insights/book/:书`|同上；首发还需章节范围|读；不继承全站个人排行|reader-insights、浏览器|
|旧会员和 IP/PV|`/insights/legacy`|`dashboard.read` + `analytics.legacy.read`，Tj/index|读；不混入活跃|reader-insights|
|健康/作业|`/system/health`|`system.read`，Site/server|读；链头不是全链校验|audit-desk|
|清页面与模板缓存|`/system/cache`|另需总、`system.cache`|CACHE；限核准目录；不清配置、会话或业务数据|audit-desk|
|按号查本人的操作|`/operations/:号`|仅发起者|读；不自动重发|editorial、audit-desk|
|记录交叉复核|`/system/check/:号`|非操作人的总管理员、`system.read`|V2；超过 5 分钟、有工单、只追加结论|audit-desk|
|查本人事件|`/audit`|`audit.read`|读；限本人 V2 管理员事件，不按旧库同号匹配|audit-desk|
|审计操作人名称|同上，原授权事件分页后|本人或 `accounts.read`；作者 `authors.read` 加原作者范围；会员 `members.read`，非总管理员仅可见昵称|按来源和账号创建时间核对；当前名称不是历史证据，不授予新事件读取权，不改链或归档|audit-actors、审计词条测试、浏览器|
|增看作品事件|同上|另需 S、`audit.books.read` 和相应书/章权|读；超过 2,000 本要求指定编号|audit-desk|
|查全站非渠道元数据|同上|另需总、`audit.site.read`|读；不隐式授予 IP、UA、内容|channel-audit|
|查状态摘要及操作号|同上|另需总、`audit.fields.read`|读；不扩大行范围|audit-desk|
|渠道接口审计|`/channel-audit`|总 `audit.channel.read`|读；不同于授权业务|channel-audit、channel-capture|
|查历史清单|`/archives`|总、`audit.archive.read`|读；最近 100 份元数据|audit-archives|
|下载归档|`/archives/:id/download`|总 + `audit.archive.read`|先校验再记下载；无修改接口|audit-archives|
|归档过期记录|CLI archive|独立归档身份|完整回读、校验后按原策略从在线转到文件|audit-archives|
|校验归档|CLI verify|独立归档身份|全量校验写作业回执，单份不冒充全量|audit-archives|

旧账号、角色和菜单权威表不由 V2 反写。高级运维、旧站特殊内容、财务实付等**未开放动作**及替代入口见[交付清单](../后台V2功能交付与验收清单.md)。不论有无对应旧菜单，不能据此重新启用已停用的旧服务。
