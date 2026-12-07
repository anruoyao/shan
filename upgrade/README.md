# 数据库升级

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
