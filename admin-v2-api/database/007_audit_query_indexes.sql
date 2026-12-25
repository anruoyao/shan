-- Apply with the V2 schema owner. Existing event values and hashes are preserved.
-- 0 = ordinary events, 1 = all channel markers, 2 = partial channel markers.
SET @v2_add_channel_class = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events' AND COLUMN_NAME = 'channel_class'
    ),
    'SELECT 1',
    'ALTER TABLE ay_v2_audit_events ADD COLUMN channel_class TINYINT GENERATED ALWAYS AS (
        CASE
            WHEN action = ''channel.api.request'' AND source = ''channel_api'' AND object_type = ''channel_api'' THEN 1
            WHEN action = ''channel.api.request'' OR source = ''channel_api'' OR object_type = ''channel_api'' THEN 2
            ELSE 0
        END
    ) VIRTUAL'
);
PREPARE v2_audit_index_migration FROM @v2_add_channel_class;
EXECUTE v2_audit_index_migration;
DEALLOCATE PREPARE v2_audit_index_migration;

-- Keep the original JSON comparison's case sensitivity and trailing-space rules.
SET @v2_add_channel_response_kind = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events' AND COLUMN_NAME = 'channel_response_kind'
    ),
    'SELECT 1',
    'ALTER TABLE ay_v2_audit_events ADD COLUMN channel_response_kind VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin GENERATED ALWAYS AS (
        CASE
            WHEN action = ''channel.api.request'' AND source = ''channel_api'' AND object_type = ''channel_api'' THEN
                CASE WHEN JSON_VALID(detail_json) THEN
                    CASE WHEN CAST(RTRIM(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE ''null'' END, ''$.response_kind''))) AS BINARY) IN
                        (CAST(''success'' AS BINARY), CAST(''empty'' AS BINARY), CAST(''error'' AS BINARY), CAST(''non_json'' AS BINARY), CAST(''unknown'' AS BINARY))
                        THEN CONVERT(RTRIM(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE ''null'' END, ''$.response_kind''))) USING ascii)
                        ELSE NULL END
                    ELSE NULL END
            ELSE NULL
        END
    ) VIRTUAL'
);
PREPARE v2_audit_index_migration FROM @v2_add_channel_response_kind;
EXECUTE v2_audit_index_migration;
DEALLOCATE PREPARE v2_audit_index_migration;

-- Cover kind-filtered channel summaries, including endpoint and channel filters.
SET @v2_channel_kind_columns = (
    SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events' AND INDEX_NAME = 'ix_v2_audit_channel_kind_time'
);
SET @v2_add_channel_kind_index = IF(
    @v2_channel_kind_columns = 'channel_class,channel_response_kind,object_id,actor_id,occurred_at,id,result',
    'SELECT 1',
    IF(
        @v2_channel_kind_columns IS NULL,
        'ALTER TABLE ay_v2_audit_events ADD INDEX ix_v2_audit_channel_kind_time (channel_class, channel_response_kind, object_id, actor_id, occurred_at, id, result)',
        'ALTER TABLE ay_v2_audit_events DROP INDEX ix_v2_audit_channel_kind_time, ADD INDEX ix_v2_audit_channel_kind_time (channel_class, channel_response_kind, object_id, actor_id, occurred_at, id, result)'
    )
);
PREPARE v2_audit_index_migration FROM @v2_add_channel_kind_index;
EXECUTE v2_audit_index_migration;
DEALLOCATE PREPARE v2_audit_index_migration;

SET @v2_add_channel_class_index = IF(
    EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ay_v2_audit_events' AND INDEX_NAME = 'ix_v2_audit_channel_class_time'
    ),
    'SELECT 1',
    'ALTER TABLE ay_v2_audit_events ADD INDEX ix_v2_audit_channel_class_time (channel_class, occurred_at, id, result)'
);
PREPARE v2_audit_index_migration FROM @v2_add_channel_class_index;
EXECUTE v2_audit_index_migration;
DEALLOCATE PREPARE v2_audit_index_migration;
