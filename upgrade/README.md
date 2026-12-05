# 数据库升级

## 2026-12-05 作者章节草稿箱

- 时机：部署包含作者草稿箱功能的版本前执行一次正向 SQL。
- 正向脚本：`upgrade/sql/20261205_author_draft.sql`。脚本使用 `CREATE TABLE IF NOT EXISTS`，可重复执行。
- 影响：新增独立表 `ay_author_draft`，保存作者、作品、章节草稿及更新时间；不修改现有业务表。
- 回滚：确认不再需要草稿数据后，手动执行 `upgrade/sql/20261205_author_draft_rollback.sql`。回滚会永久删除草稿表及其中数据，请先备份。
- 验证：执行 `SHOW TABLES LIKE 'ay_author_draft'`，并检查表字段与索引。
