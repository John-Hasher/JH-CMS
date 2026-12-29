# Minimum Requirements

What a server needs to run the script. Anything marked **optional** only enables an extra feature; the site still works without it.

## 1. Software

| Component | Minimum | Recommended | Notes |
|---|---|---|---|
| **PHP** | **8.5+** | 8.6.1 | Symfony 8.x requires PHP 8.4+; developed and tested on PHP 8.6.1. CLI and web SAPI must be the same major version. |
| **Database** | MariaDB 10.6 LTS or MySQL 8.0 | MariaDB 11.4 LTS / MySQL 8.4 | Uses `pdo_mysql`, `utf8mb4`. See [mariadb-setup.md](mariadb-setup.md). |
| **Web server** | Apache 2.4 (`mod_rewrite`) or Nginx 1.20+ | Nginx + PHP-FPM | All requests route to `index.php`. For Nginx see [nginx-blocked-files.txt](nginx-blocked-files.txt). HTTPS strongly recommended (HSTS, secure cookies, Web Push and the service worker require it). |
| **Composer** | 2.7+ | latest 2.x | Run `composer install --no-dev -o` inside `backend/`. |
| **Manticore Search** | 6.x | latest 6.x / 7.x | Required for browse/search and the home page torrent list. HTTP API on port `9308` by default. |
| **Node.js** | – | 22 LTS | **Development only**, to run `node bin/minify_assets.mjs`. Not needed on the server if you deploy the built assets. |

## 2. PHP extensions

**Required** (the script will not run properly without them):

`pdo`, `pdo_mysql`, `mbstring`, `intl`, `curl`, `openssl`, `gd` (with JPEG, PNG, WebP and FreeType), `fileinfo`, `json`, `ctype`, `iconv`, `dom`, `session`, `tokenizer`, `filter`, `hash`, `pcre`, `sockets` (UDP tracker scraping), `zlib`, `bcmath` or `gmp` (Web Push / WebAuthn key maths).

**Optional but recommended:**

| Extension | Used for |
|---|---|
| `redis` | Cache, sessions and the Messenger queue (Redis Streams). Falls back to disk cache and the database queue. |
| `opcache` | Large speed-up. Enable it in production (`opcache.validate_timestamps=0` + reset on deploy, or keep revalidation on). |
| `apcu` | In-memory L1 cache. |
| `exif` | Image orientation on upload. |
| `imagick` | Alternative image driver. |
| `maxminddb` | Faster GeoIP lookups (a pure PHP reader is used otherwise). |
| `igbinary`, `zstd` | Smaller and faster cache payloads. |
| `memcached` | Alternative cache backend. |

Recommended `php.ini` values:

```ini
memory_limit = 256M
upload_max_filesize = 16M       ; raise above your max_torrent_size setting
post_max_size = 32M
max_execution_time = 60
date.timezone = UTC
session.cookie_httponly = 1
expose_php = Off
opcache.enable = 1
opcache.memory_consumption = 192
opcache.max_accelerated_files = 20000
```

## 3. Services

| Service | Required | Purpose |
|---|---|---|
| MariaDB / MySQL | **Yes** | Main database. |
| Manticore Search | **Yes** | Search index and browse listings. |
| Background worker (`php bin/process.php`) | **Yes** for scraping, mail queue, web push and saved-search alerts | Keep exactly one copy running under Supervisor, systemd or NSSM. See [background-workers.md](background-workers.md). |
| Redis 6+ | Optional | Cache, sessions, queue. Strongly recommended for more than a few hundred users. |
| SMTP server or PHP `mail()` | Optional | Registration, password reset and notifications. |
| Outbound UDP/HTTP(S) | Optional | Tracker scraping (needs outbound UDP and TCP to the trackers). |

## 4. Resources

| | Small site (hundreds of users) | Medium site (tens of thousands of torrents, thousands of users) |
|---|---|---|
| CPU | 1 vCPU | 2–4 vCPU |
| RAM | 1 GB (PHP + MariaDB + Manticore) | 4 GB or more |
| Disk | 5 GB + torrents (`imports/` is roughly 10–50 KB per torrent) | SSD, 20 GB or more |

## 5. File system permissions

The web server and worker user must be able to **write** to:

- `cache/` (Latte templates, routes, translations, tagged cache)
- `imports/` (uploaded torrents and images; the folder is not publicly served directly)
- `exports/Logs/`
- `static/js/i18n/` (generated translation bundles)

The `backend/DB.env` file must be readable by PHP only; block `backend/`, `cache/`, `imports/` and `exports/` from direct web access.

## 6. Installation checklist

1. Install PHP 8.5+ with the required extensions, MariaDB/MySQL, Manticore, and a web server.
2. Copy the files, point the web root at the project folder, and `cd backend && composer install --no-dev -o`.
3. Create the database, fill in `backend/DB.env`, then import `database/` schema and run the migrations in `database/migrations/` in numeric order (`001` to `041`).
4. Make the folders in section 5 writable.
5. Start the background worker (`php bin/process.php`) under a process manager.
6. Log in as admin → Staff Panel → **Server Info** and confirm every row is green: PHP version, extensions, database, cache, Manticore, worker heartbeat.
7. In the Manticore configuration page, run a full reindex once.
8. Optional: put a GeoIP database (for example `dbip-country-lite.mmdb`) in `imports/` to enable country flags.
