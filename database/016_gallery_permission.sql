-- Register the permission without changing any existing role or user grants.
INSERT IGNORE INTO permissions (perm_key, label, category, legacy_column)
VALUES ('gallery', 'Use image gallery', 'Features', NULL);
