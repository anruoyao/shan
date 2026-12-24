# Shan 新后台 API（隔离测试环境）

## 当前能力与边界

- API 前缀为 `/api/v2/admin/`；旧 Shan 后台入口不变。Art Design Pro 前端运行在 3006，独立 PHP API 本地运行在 8081。
- 新后台账号、角色、token 与审计表是 `ay_v2_*` 独立表。作者/作品页面只有可选的只读旧库连接；未配置时显示未连接，不会借用或猜测旧站凭据。
- 新 API 当前记录登录、登出、拒绝访问、角色变更、归档下载等事件。**旧站作者端/旧后台/API 的所有写入口还没有全部接入**，不得将当前版本描述为“全站完整监控”；按根目录 `后台翻新与全站审计需求.md` 继续逐个业务成功分支接入。
- 已接入的旧作者端与部分旧后台写入口会从服务端旧会话取操作者，并写入 v2 hash chain；旧 PHP-FPM/Apache 必须单独注入 `ADMIN_V2_AUDIT_DSN/DB_USER/DB_PASSWORD`。写 bridge 故障时旧业务优先保持兼容、错误进入 PHP error log，因此在未部署连接和告警前不得声称审计可靠或完整。
- 审计 UI/API 没有删除或编辑操作。在线事件以 3 个月为边界；归档 CLI 会检查 gzip 关闭结果、完整回读解压和事件链，再在同一 DB 事务登记元数据并清理对应在线行。归档文件需备份并定期 `verify`。

## 启动独立本地 MySQL

需要 Docker Compose、PHP 8.3+（`pdo_mysql`, `mbstring`, `zlib`）与 Node 20.19+。所有测试数据库只监听 `127.0.0.1:13306`，不会连接旧站数据库。

```sh
cd /root/novel/admin-v2-api
cp .env.example .env
# 编辑 .env，把本地测试密码换成随机值；这些值仅用于隔离开发环境。
docker compose --env-file .env up -d admin-v2-db
```

Compose 只在 MySQL 数据目录第一次初始化时自动运行 `database/001_admin_v2.sql`。若数据目录已存在且需要手工迁移，可明确指定测试连接：

```sh
set -a; . ./.env; set +a
mysql --host=127.0.0.1 --port="$ADMIN_V2_DB_PORT" --user="$MYSQL_USER" -p "$MYSQL_DATABASE" < database/001_admin_v2.sql
```

这份 Compose 与示例账号是本机测试设施，**不是生产部署配置**。不要把旧站生产账号写到该 `.env`，也不要把 `.env`、归档、volume 或真实密码提交到 Git。

## 初始化首个后台账号并启动 API

schema 迁移后，在交互式本机终端创建唯一的 `super_admin`。密码不作为命令行参数，终端输入时关闭回显，要求至少 14 字符；已有超级管理员时会拒绝重复初始化。

```sh
set -a; . ./.env; set +a
php bin/admin-v2.php bootstrap-admin
php -S 127.0.0.1:8081 -t public public/router.php
```

另开终端启动前端：

```sh
cd /root/novel/admin-v2
pnpm dev --host 127.0.0.1
```

登录 API 在 `/api/v2/admin/auth/login`。当前采用最长 8 小时的短期 bearer token，不提供 refresh token；过期后重新登录。服务端菜单/RBAC 是授权事实来源；前端 `v-auth` 只负责呈现，不能代替 API 的 401/403 检查。

## 90 天归档与权限边界

建议每日运行一次归档；CLI 会按 500 条一批反复处理，直到没有超过 3 个月的在线事件。

```sh
cd /root/novel/admin-v2-api
set -a; . ./.env; set +a
php bin/admin-v2.php archive
php bin/admin-v2.php verify       # 检查所有归档文件、SHA-256 和事件哈希链
php bin/admin-v2.php verify 12    # 只校验指定归档 id
php bin/admin-v2.php cleanup-auth # 仅清理 30 天前登录尝试/失效 token，不触碰审计事件
```

上线时应使用分离的数据库身份：

- API 账号可对审计链状态行 `SELECT/UPDATE`，对在线审计表 `SELECT/INSERT`，**不给 `UPDATE/DELETE`**；需按实际表授予用户/角色/token 业务所需的最小权限。
- 旧 PHP 作者/编辑进程使用只允许 `INSERT ay_v2_audit_events` 及读取/更新 `ay_v2_audit_chain(last_event_id,last_hash,updated_at)` 的 `shan_legacy_audit` 等独立身份；进程环境只设置 `ADMIN_V2_AUDIT_DSN/DB_USER/DB_PASSWORD`，不共享 API 或归档口令。
- `ADMIN_V2_ARCHIVE_DB_USER` 对审计链及待归档事件仅需读取/锁定能力，对 `ay_v2_audit_events` 有 `SELECT/DELETE`，对 `ay_v2_audit_archives` 有 `SELECT/INSERT`。它是保留策略执行账号，密码只交给受限定时作业，不交给后台用户。
- Archive CLI 将 NDJSON gzip 写入 `ADMIN_V2_ARCHIVE_DIR`（默认 `admin-v2-api/var/audit-archives`），文件权限 0600；Web 下载 `/api/v2/admin/archives/{id}/download` 前重新验证压缩文件 SHA-256、gzip 完整性、内部与跨归档事件哈希链、首末事件及时间边界，并以已校验的同一文件句柄输出。应将归档目录备份到受控、不可被应用账号修改的存储。
- 保留策略本身会由归档进程删除已压缩且校验成功的在线行；任何用户都没有 UI/API 删除权限。文件系统/数据库超级用户仍属于基础设施信任边界，哈希链不等同于外部 WORM 存储。
- Compose 提供 `admin-v2-retention` 容器，每小时持续重试 `archive`；生产环境仍应由受监控的 scheduler/服务管理器运行同一 CLI，并将归档目录卷挂载为非应用写入面。

## 开发测试

```sh
find src public bin -name '*.php' -print0 | xargs -0 -n1 php -l
cd ../admin-v2 && pnpm build
```

已在独立 MySQL 测试环境验证登录和主要 API 路由 envelope；独立归档回归验证了两批连续归档、gzip 回读、下载句柄和跨归档边界篡改拒绝。完整测试仍需补齐限流边界、RBAC/数据范围、旧站写操作审计及旧站回归。目前克隆中没有完整旧站 schema/生产凭据，切勿对未知数据库执行迁移或测试。
