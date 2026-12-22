# 作者章节草稿跨端同步

- 先确认 `20261205_author_draft.sql` 和 `20261206_author_draft_picker.sql` 已执行；在已存在作者草稿表的站点上，先备份 `ay_author_draft`、`ay_author_chapter_draft`，再依次执行 `sql/20261222_author_chapter_draft_revision.sql` 与 `sql/20261222_author_chapter_draft_body_format.sql`。两脚本可重复运行，不删除草稿。
- revision 同时覆盖旧 Web 草稿表与新章节草稿表；缺少版本号的旧浏览器页面会收到冲突提示而不会覆盖新内容。App 可读取旧 `xid=0` 网页草稿，首次编辑/静音时提升到新表并保留正文格式、作者话和静音状态；升级前草稿不按标题合并。
- 核对两表 `revision`，新表另核对 `body_format`。App 纯文本为 `body_format=1`，旧 CKEditor HTML 为 `0`；不要把纯文本中的字面标签当作 HTML。提交新章节前，服务端校验携带的草稿 revision，只有相同版本才提交并清理，避免丢弃另一设备刚更新的草稿。
