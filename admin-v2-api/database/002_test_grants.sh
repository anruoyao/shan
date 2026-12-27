#!/bin/bash
# MySQL Docker entrypoint sources this file with a local root socket open.
# Can be rerun inside the same isolated Compose database using bash explicitly.
(
  set -e
  [[ "$MYSQL_DATABASE" =~ ^shan_admin_v2_test([_a-z0-9]{0,32})$ ]] || { echo 'Refusing non-test database name.' >&2; exit 2; }
  [[ "$MYSQL_USER" =~ ^shan_[a-z0-9_]{1,25}$ && "$MYSQL_USER" != shan_v2_archivist && "$MYSQL_USER" != shan_legacy_audit ]] || { echo 'Invalid test API identity.' >&2; exit 2; }
  for secret in "$SHAN_ARCHIVE_PASSWORD" "$SHAN_LEGACY_AUDIT_PASSWORD"; do
    [[ "$secret" =~ ^[a-zA-Z0-9_-]{24,128}$ && "$secret" != "$MYSQL_PASSWORD" && "$secret" != "$MYSQL_ROOT_PASSWORD" ]] || { echo 'Use distinct random test passwords (24+ URL-safe characters).' >&2; exit 2; }
  done
  [[ "$SHAN_ARCHIVE_PASSWORD" != "$SHAN_LEGACY_AUDIT_PASSWORD" ]] || { echo 'The archive and legacy writer passwords must differ.' >&2; exit 2; }

  export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
  mysql --protocol=socket -uroot <<SQL
CREATE DATABASE IF NOT EXISTS shan_v2_legacy_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS shan_v2_legacy_fixture.ay_member (id BIGINT UNSIGNED PRIMARY KEY, ucode BIGINT UNSIGNED NOT NULL UNIQUE, username VARCHAR(64), nickname VARCHAR(90), status TINYINT NOT NULL, sign TINYINT NOT NULL DEFAULT 2);
SET @fixture_sign_sql = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='shan_v2_legacy_fixture' AND TABLE_NAME='ay_member' AND COLUMN_NAME='sign'), 'SELECT 1', 'ALTER TABLE shan_v2_legacy_fixture.ay_member ADD COLUMN sign TINYINT NOT NULL DEFAULT 2');
PREPARE fixture_sign_stmt FROM @fixture_sign_sql;
EXECUTE fixture_sign_stmt;
DEALLOCATE PREPARE fixture_sign_stmt;
CREATE TABLE IF NOT EXISTS shan_v2_legacy_fixture.ay_content (id BIGINT UNSIGNED PRIMARY KEY, uid BIGINT UNSIGNED NOT NULL, title VARCHAR(160), author VARCHAR(90), status TINYINT NOT NULL, scode VARCHAR(16), update_time DATETIME, INDEX (uid, id));
SET @fixture_model_sql = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='shan_v2_legacy_fixture' AND TABLE_NAME='ay_content' AND COLUMN_NAME='mcode'), 'SELECT 1', 'ALTER TABLE shan_v2_legacy_fixture.ay_content ADD COLUMN mcode TINYINT UNSIGNED NOT NULL DEFAULT 18');
PREPARE fixture_model_stmt FROM @fixture_model_sql;
EXECUTE fixture_model_stmt;
DEALLOCATE PREPARE fixture_model_stmt;
CREATE TABLE IF NOT EXISTS shan_v2_legacy_fixture.ay_article (xid BIGINT UNSIGNED PRIMARY KEY, id BIGINT UNSIGNED NOT NULL, xtitle VARCHAR(150) NOT NULL, status TINYINT NOT NULL, INDEX (id, xid));
CREATE TABLE IF NOT EXISTS shan_v2_legacy_fixture.ay_member_add_update (idx BIGINT UNSIGNED PRIMARY KEY, xid BIGINT UNSIGNED NOT NULL, update_time DATETIME NOT NULL, INDEX (xid, update_time));
CREATE USER IF NOT EXISTS 'shan_v2_archivist'@'%' IDENTIFIED BY '${SHAN_ARCHIVE_PASSWORD}';
CREATE USER IF NOT EXISTS 'shan_legacy_audit'@'%' IDENTIFIED BY '${SHAN_LEGACY_AUDIT_PASSWORD}';
ALTER USER 'shan_v2_archivist'@'%' IDENTIFIED BY '${SHAN_ARCHIVE_PASSWORD}';
ALTER USER 'shan_legacy_audit'@'%' IDENTIFIED BY '${SHAN_LEGACY_AUDIT_PASSWORD}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${MYSQL_USER}'@'%', 'shan_v2_archivist'@'%', 'shan_legacy_audit'@'%';

GRANT SELECT, INSERT, UPDATE ON ${MYSQL_DATABASE}.ay_v2_users TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON ${MYSQL_DATABASE}.ay_v2_roles TO '${MYSQL_USER}'@'%';
GRANT SELECT ON ${MYSQL_DATABASE}.ay_v2_permissions TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON ${MYSQL_DATABASE}.ay_v2_user_roles TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON ${MYSQL_DATABASE}.ay_v2_role_permissions TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON ${MYSQL_DATABASE}.ay_v2_role_scopes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON ${MYSQL_DATABASE}.ay_v2_tokens TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON ${MYSQL_DATABASE}.ay_v2_login_attempts TO '${MYSQL_USER}'@'%';
GRANT SELECT, UPDATE (last_event_id, last_hash, updated_at) ON ${MYSQL_DATABASE}.ay_v2_audit_chain TO '${MYSQL_USER}'@'%', 'shan_legacy_audit'@'%';
GRANT SELECT, INSERT ON ${MYSQL_DATABASE}.ay_v2_audit_events TO '${MYSQL_USER}'@'%';
GRANT INSERT ON ${MYSQL_DATABASE}.ay_v2_audit_events TO 'shan_legacy_audit'@'%';
GRANT SELECT ON ${MYSQL_DATABASE}.ay_v2_audit_archives TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON ${MYSQL_DATABASE}.ay_v2_author_status_operations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON ${MYSQL_DATABASE}.ay_v2_book_display_operations TO '${MYSQL_USER}'@'%';
GRANT SELECT ON shan_v2_legacy_fixture.ay_member TO '${MYSQL_USER}'@'%';
GRANT SELECT ON shan_v2_legacy_fixture.ay_content TO '${MYSQL_USER}'@'%';
GRANT SELECT ON shan_v2_legacy_fixture.ay_article TO '${MYSQL_USER}'@'%';
GRANT SELECT (xid, update_time) ON shan_v2_legacy_fixture.ay_member_add_update TO '${MYSQL_USER}'@'%';

GRANT SELECT, UPDATE (updated_at) ON ${MYSQL_DATABASE}.ay_v2_audit_chain TO 'shan_v2_archivist'@'%';
GRANT SELECT, DELETE ON ${MYSQL_DATABASE}.ay_v2_audit_events TO 'shan_v2_archivist'@'%';
GRANT SELECT, INSERT ON ${MYSQL_DATABASE}.ay_v2_audit_archives TO 'shan_v2_archivist'@'%';
SQL
)
