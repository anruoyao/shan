-- Disable ADMIN_V2_MEMBER_ARCHIVE_ENABLED and ADMIN_V2_COMMENT_TOOLS_ENABLED.
-- Keep records for reconciliation. No mass reactivation or reversal of moderation.
SELECT COUNT(*) AS retired_members FROM ay_member_retirement;
SELECT decision,COUNT(*) AS reports FROM ay_paragraph_decision GROUP BY decision;
