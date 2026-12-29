# MariaDB Setup & MySQL Migration Guide

This application supports **MariaDB 10.6 LTS, 10.11 LTS, and 11.4 LTS** alongside MySQL 8.x using standard `PDO` and Doctrine DBAL (`pdo_mysql`).

---

## 1. Application Configuration (`backend/DB.env`)

No PHP driver changes are required when switching from MySQL to MariaDB:

```ini
DB_EXT=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=tt
DB_USER=your_app_user
DB_PASS=your_strong_password
DB_CHARSET=utf8mb4
```

> **Note:** Leave `DB_EXT=mysql` — PHP connects to both MySQL and MariaDB over `pdo_mysql`. Create your MariaDB user with standard password authentication (`mysql_native_password` or `ed25519`), because MariaDB does not use MySQL 8's `caching_sha2_password`.

---

## 2. Migrating an Existing MySQL Database to MariaDB

### Step A — Run Compatibility & Index Migrations on MySQL First

Before dumping from MySQL 8.x, apply:
1. `database/migrations/039_database_optimization.sql` (indexes, composite PKs, redundant index cleanup)
2. `database/migrations/040_mariadb_collation_compat.sql` (converts MySQL 8-only `utf8mb4_0900_ai_ci` tables to `utf8mb4_unicode_ci` so MariaDB will not fail with `ERROR 1273: Unknown collation`)

### Step B — Export Clean Dump

```bash
mysqldump -u root -p \
  --single-transaction \
  --routines \
  --triggers \
  --default-character-set=utf8mb4 \
  tt > tt_mariadb.sql
```

Verify zero MySQL 8 `0900` collations exist in the dump before importing:

```bash
# Linux / macOS
grep -n "utf8mb4_0900" tt_mariadb.sql

# Windows PowerShell
Select-String -Path tt_mariadb.sql -Pattern "utf8mb4_0900"
```

### Step C — Create Database & Import into MariaDB

```sql
CREATE DATABASE IF NOT EXISTS `tt`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS 'jh_app'@'localhost' IDENTIFIED BY 'your_strong_password';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP ON `tt`.* TO 'jh_app'@'localhost';
FLUSH PRIVILEGES;
```

```bash
mariadb -u root -p --default-character-set=utf8mb4 tt < tt_mariadb.sql
```

---

## 3. MariaDB Server Configuration (`my.cnf` / `my.ini`)

### Key Differences from MySQL 8.x
- **Use `innodb_log_file_size`, NOT `innodb_redo_log_capacity`:** `innodb_redo_log_capacity` is MySQL 8.0.30+ only and will prevent MariaDB from starting.
- **Keep legacy Query Cache disabled:** `query_cache_type = 0` and `query_cache_size = 0` avoid global mutex contention because Redis handles application caching.
- **Use `utf8mb4_unicode_ci`:** Default `collation-server = utf8mb4_unicode_ci` keeps tables and joins consistent across MySQL and MariaDB.

### Production Template (`/etc/mysql/mariadb.conf.d/60-jh.cnf`)

```ini
[mysqld]
character-set-server = utf8mb4
collation-server     = utf8mb4_unicode_ci

# InnoDB memory & redo log sizing (adjust buffer pool to 50-70% of dedicated DB RAM)
innodb_buffer_pool_size        = 1G
innodb_log_file_size           = 256M
innodb_flush_log_at_trx_commit = 1
innodb_flush_method            = O_DIRECT
innodb_file_per_table          = 1

# Disable MariaDB's legacy query cache (Redis is used for hot read caching)
query_cache_type = 0
query_cache_size = 0

# Temp tables, connection & table caches
tmp_table_size      = 64M
max_heap_table_size = 64M
table_open_cache    = 2000
thread_cache_size   = 32
max_connections     = 150

# Slow query monitoring (catches queries > 200 ms)
slow_query_log = 1
long_query_time = 0.2
```

### Local Development Template (Laragon `my.ini`)

```ini
[mysqld]
character-set-server = utf8mb4
collation-server     = utf8mb4_unicode_ci

innodb_buffer_pool_size        = 256M
innodb_log_file_size           = 128M
innodb_flush_log_at_trx_commit = 2

query_cache_type = 0
query_cache_size = 0

tmp_table_size      = 64M
max_heap_table_size = 64M
table_open_cache    = 1000
thread_cache_size   = 16

slow_query_log = 1
long_query_time = 0.2
```

---

## 4. Post-Migration Verification

Run these checks after importing into MariaDB:

```sql
-- 1. Confirm MariaDB version and zero legacy MyISAM tables
SELECT VERSION();
SELECT TABLE_NAME, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'tt' AND ENGINE <> 'InnoDB';

-- 2. Confirm zero MySQL 8.0-only collations remain
SELECT TABLE_NAME, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'tt' AND TABLE_COLLATION LIKE '%0900%';

SELECT TABLE_NAME, COLUMN_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'tt' AND COLLATION_NAME LIKE '%0900%';

-- 3. Confirm slow query log & InnoDB buffer pool settings
SHOW VARIABLES WHERE Variable_name IN (
  'innodb_buffer_pool_size',
  'innodb_log_file_size',
  'query_cache_type',
  'collation_server',
  'slow_query_log'
);
```
