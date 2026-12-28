-- Legacy site database only. Initialize once at release, not at app startup.
-- Reapplying immediately is harmless; do not reapply after manual revocation.
-- No role memberships, administrator records, or messages are modified.
INSERT INTO ay_role_level (rcode, level)
SELECT ay_role.rcode, '/admin/Member/authorMessage'
FROM ay_role
WHERE BINARY ay_role.rcode IN ('R101', 'R102', 'R103')
  AND NOT EXISTS (
      SELECT 1 FROM ay_role_level AS prior_grant
      WHERE BINARY prior_grant.rcode = BINARY ay_role.rcode
        AND BINARY prior_grant.level = '/admin/Member/authorMessage'
  );
