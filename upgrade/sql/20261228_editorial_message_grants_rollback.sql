-- Legacy site database only. Read-only inventory for a targeted rollback.
-- Compare with IDs recorded at deployment and retain any later manual edits.
-- An approved rollback may remove only the unchanged (id, rcode, level)
-- inserted by that release. Do not restore the whole table or rerun the seed.
SELECT id, rcode, level
FROM ay_role_level
WHERE BINARY rcode IN ('R101', 'R102', 'R103')
  AND BINARY level = '/admin/Member/authorMessage'
ORDER BY id;
