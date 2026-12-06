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
