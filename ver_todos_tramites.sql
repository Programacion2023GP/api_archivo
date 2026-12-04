-- 1) Crear el permiso
INSERT INTO permissions (name, active, created_at, updated_at)
SELECT 'ver_todos_tramites', 1, NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = 'ver_todos_tramites');

-- 2) Asignarlo al director (cambia la nómina)
INSERT INTO user_permissions (user_id, permission_id, created_at, updated_at)
SELECT u.id, p.id, NOW(), NOW()
FROM users u JOIN permissions p ON p.name = 'ver_todos_tramites'
WHERE u.payroll = 'NOMINA_DEL_DIRECTOR'
  AND NOT EXISTS (SELECT 1 FROM user_permissions up WHERE up.user_id = u.id AND up.permission_id = p.id);
