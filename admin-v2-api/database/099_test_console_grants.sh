#!/bin/bash
# Test-only. Apply after migrations and after any rerun of 002_test_grants.sh.
(
  set -eu
  [[ "$MYSQL_DATABASE" == shan_admin_v2_test && "$MYSQL_USER" =~ ^shan_[a-z0-9_]{1,25}$ && "$MYSQL_USER" != shan_v2_archivist && "$MYSQL_USER" != shan_legacy_audit ]] || exit 2
  export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
  mysql --protocol=socket -uroot <<SQL
GRANT SELECT, INSERT, DELETE ON ${MYSQL_DATABASE}.ay_v2_admin_links TO '${MYSQL_USER}'@'%';
GRANT SELECT, UPDATE, DELETE ON ${MYSQL_DATABASE}.ay_v2_handoffs TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON ${MYSQL_DATABASE}.ay_v2_linked_role_scopes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE(state,completed_at,object_id,book_id) ON ${MYSQL_DATABASE}.ay_v2_operations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON ${MYSQL_DATABASE}.ay_v2_operation_checks TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE(ready) ON ${MYSQL_DATABASE}.ay_v2_media TO '${MYSQL_USER}'@'%';
GRANT SELECT ON ${MYSQL_DATABASE}.ay_v2_pulse_hours TO '${MYSQL_USER}'@'%';
GRANT SELECT ON ${MYSQL_DATABASE}.ay_v2_pulse_rollup TO '${MYSQL_USER}'@'%';
GRANT SELECT ON ${MYSQL_DATABASE}.ay_v2_job_receipts TO '${MYSQL_USER}'@'%';
GRANT INSERT ON ${MYSQL_DATABASE}.ay_v2_job_receipts TO 'shan_v2_archivist'@'%';
SQL
)
