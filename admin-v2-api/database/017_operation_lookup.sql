-- Add covering lookups, not new event payload. No update of historical audit rows.
SET @v2_by_request = IF(EXISTS(SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE()
  AND table_name='ay_v2_audit_events' AND index_name='ix_v2_audit_request'), 'SELECT 1',
  'ALTER TABLE ay_v2_audit_events ADD INDEX ix_v2_audit_request(request_id,occurred_at,id)');
PREPARE v2_lookup FROM @v2_by_request;
EXECUTE v2_lookup;
DEALLOCATE PREPARE v2_lookup;

SET @v2_by_operation = IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
  AND table_name='ay_v2_audit_events' AND column_name='operation_key'), 'SELECT 1',
  'ALTER TABLE ay_v2_audit_events ADD COLUMN operation_key VARCHAR(32) GENERATED ALWAYS AS (
    CASE WHEN source=''admin_v2'' AND JSON_VALID(detail_json) THEN LEFT(COALESCE(
      JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(detail_json),detail_json,''{}''),''$.operationId'')),
      JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(detail_json),detail_json,''{}''),''$.operation_id''))
    ),32) ELSE NULL END) VIRTUAL');
PREPARE v2_lookup FROM @v2_by_operation;
EXECUTE v2_lookup;
DEALLOCATE PREPARE v2_lookup;
SET @v2_by_operation = IF(EXISTS(SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE()
  AND table_name='ay_v2_audit_events' AND index_name='ix_v2_audit_op'), 'SELECT 1',
  'ALTER TABLE ay_v2_audit_events ADD INDEX ix_v2_audit_op(operation_key,occurred_at,id)');
PREPARE v2_lookup FROM @v2_by_operation;
EXECUTE v2_lookup;
DEALLOCATE PREPARE v2_lookup;
