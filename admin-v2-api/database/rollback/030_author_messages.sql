-- V2 database only. The previous code does not grant the new action to editors.
-- Inventory only: keep the permission, original events, intent IDs and reconciliation history.
SELECT p.code, COUNT(r.role_id) AS granted_roles
  FROM ay_v2_permissions p LEFT JOIN ay_v2_role_permissions r ON r.permission_code=p.code
 WHERE p.code='authors.message' GROUP BY p.code;
SELECT state, COUNT(*) AS operations FROM ay_v2_operations
 WHERE action='author.message.sent' GROUP BY state;
