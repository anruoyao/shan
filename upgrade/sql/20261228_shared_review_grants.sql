-- Legacy site database. Apply once with ay_role READ and both ay_role_level names WRITE.
-- Does not change assignments or grant the legacy Sort controller itself.
INSERT INTO ay_role_level (rcode, level)
SELECT ay_role.rcode, workbench.level
FROM ay_role
CROSS JOIN (
    SELECT '/admin/Sort/sharedReview' AS level
    UNION ALL SELECT '/admin/Sort/chooseCover'
    UNION ALL SELECT '/admin/MemberComment/scopedModeration'
) AS workbench
WHERE BINARY ay_role.rcode IN ('R101', 'R102')
  AND NOT EXISTS (
      SELECT 1 FROM ay_role_level AS prior_grant
      WHERE BINARY prior_grant.rcode = BINARY ay_role.rcode
        AND BINARY prior_grant.level = BINARY workbench.level
  );
