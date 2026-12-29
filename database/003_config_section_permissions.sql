-- Give each configuration section an independently assignable permission.
-- Existing roles and user overrides that had staff.roles.manage retain access to all sections.

INSERT IGNORE INTO permissions (perm_key, label, category, legacy_column) VALUES
    ('staff.config.site',     'Manage site configuration',              'Staff panel', NULL),
    ('staff.config.access',   'Manage accounts and access configuration', 'Staff panel', NULL),
    ('staff.config.torrents', 'Manage torrent and upload configuration',  'Staff panel', NULL),
    ('staff.config.media',    'Manage media and layout configuration',    'Staff panel', NULL),
    ('staff.config.features', 'Manage feature configuration',             'Staff panel', NULL),
    ('staff.config.cache',    'Manage cache and search configuration',    'Staff panel', NULL),
    ('staff.config.email',    'Manage email configuration',               'Staff panel', NULL);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT manager_roles.role_id, config_permissions.id
  FROM role_permissions AS manager_roles
  JOIN permissions AS manager_permission
    ON manager_permission.id = manager_roles.permission_id
   AND manager_permission.perm_key = 'staff.roles.manage'
 CROSS JOIN permissions AS config_permissions
 WHERE config_permissions.perm_key IN (
    'staff.config.site',
    'staff.config.access',
    'staff.config.torrents',
    'staff.config.media',
    'staff.config.features',
    'staff.config.cache',
    'staff.config.email'
 );

INSERT IGNORE INTO user_permissions (user_id, permission_id, allowed)
SELECT manager_overrides.user_id, config_permissions.id, manager_overrides.allowed
  FROM user_permissions AS manager_overrides
  JOIN permissions AS manager_permission
    ON manager_permission.id = manager_overrides.permission_id
   AND manager_permission.perm_key = 'staff.roles.manage'
 CROSS JOIN permissions AS config_permissions
 WHERE config_permissions.perm_key IN (
    'staff.config.site',
    'staff.config.access',
    'staff.config.torrents',
    'staff.config.media',
    'staff.config.features',
    'staff.config.cache',
    'staff.config.email'
 );