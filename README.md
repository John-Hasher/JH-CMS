# JH CMS — Self-Hosted P2P File Distribution & Community Portal

![License: AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)
![PHP: 8.5%2B](https://img.shields.io/badge/PHP-8.5%2B%20%7C%208.6.1-777BB4.svg)
![Status: Production Ready](https://img.shields.io/badge/Status-Production%20Ready-success.svg)
![PSR: PSR-1 | PSR-4 | PSR-12](https://img.shields.io/badge/PSR-PSR--1%20%7C%20PSR--4%20%7C%20PSR--12-4F5B93.svg)
[![Live Demo](https://img.shields.io/badge/Live%20Demo-jhsoftworks.xyz-10b981.svg)](https://jhsoftworks.xyz)
[![Support on Ko-fi](https://img.shields.io/badge/Ko--fi-Support-FF5E5B.svg?logo=ko-fi&logoColor=white)](https://ko-fi.com/jhash213)

A modern, high-performance, self-hosted **P2P file distribution and community portal** built with PHP 8.5+ (tested on 8.6.1), Latte templates, Symfony components, Redis, and Manticore Search. Designed for distributing legitimate open-source releases, Linux ISOs, datasets, and indie media alongside a full community platform. BitTorrent can also be disabled completely in the Staff Panel to run solely as a standalone community portal.

**Live Demo:** [https://jhsoftworks.xyz](https://jhsoftworks.xyz) · **Support:** [Ko-fi](https://ko-fi.com/jhash213)

---

## Key Features

### File & P2P Catalog
- **BitTorrent v1 / v2 / Hybrid** parsing, magnet link generation, and peer health tracking & scraping
- **Category directory (`/browse/`)**, sub-category facets, and Manticore full-text search with batched queue indexing
- **Saved searches, curated collections, torrent requests & voting**
- **TMDB / OMDb metadata autofill**, RSS & Atom feeds, and **REST API v1** with OpenAPI docs
- **Modular feature toggles**: disable BitTorrent completely (`torrents_enabled`) to run as a standalone community portal, disable `.torrent` file downloads (`torrent_downloads_enabled`) for metadata/magnet-only mode, or enable members-only mode

### Community & Social
- **Forums** with topic access control, polls, and unified Manticore search across **forum threads, blogs, and FAQ** (with automatic MySQL fallback)
- **Blogs & News**, **Shoutbox**, **Direct Messages**, **Profile Walls**, and secure **`.zip` attachments** (with zip-bomb/path-traversal validation & SHA-256 checksums)
- **Following Feed** with real-time notifications for uploads and blog posts
- **Image Gallery & Albums** with public/unlisted/private visibility and WebP/AVIF thumbnail support
- **Achievements & Reputation** system
- **9-language i18n** (`ar`, `de`, `en`, `es`, `fr`, `ja`, `pt`, `ru`, `zh`), Light/Dark mode, keyboard shortcuts (`?`), and `Ctrl+K` quick jump

### Security & Performance
- **Argon2id** password hashing, time-boxed exponential login lockouts, and **WebAuthn Passkeys**
- **Encrypted TOTP 2FA** (`SecretBox` XChaCha20-Poly1305) with hashed single-use recovery codes
- **Granular RBAC**, **35-section Staff Panel**, dedicated **Moderation Panel** (alerts, context, queue counts, bulk actions), and **Audit Webhooks**
- **Strict CSP (nonce + enforce) & Subresource Integrity (SRI)**, CSRF protection, and route-level rate limiting
- **SSRF & redirect protection** (`IpGuard` DNS/IP pinning) for Web Push and outbound webhooks
- **OPcache preloading** (52 hot classes), **Redis** caching & sessions, **Nginx `X-Accel-Redirect`**, and precompressed **Brotli / gzip** static assets
- **Real-time SSE notifications** (with clickable live toast alerts) & **Web Push PWA**
- **Background worker** (`Symfony Messenger` + `Scheduler`) with optional `--queue=fast|slow|all` separation

---

## Requirements

- **PHP** `8.5+` (tested on `8.6.1`) with extensions: `pdo_mysql`, `sodium`, `gd`, `mbstring`, `intl`, `openssl`, `fileinfo` (`redis` strongly recommended)
- **Database**: MariaDB `10.6+` or MySQL `8.0+`
- **Manticore Search** `6.x / 7.x` (HTTP API on port `9308` by default) — **required** when BitTorrent is enabled (torrent listings, category browse, feeds, and unified full-text search across torrents, threads, blogs, and FAQ); optional in community-only mode (`torrents_enabled = false`), where forum and FAQ search fall back to MySQL
- **Web Server**: Nginx (recommended) or Apache
- **Composer** `2.x`
- **Optional (Recommended)**:
  - **Redis** for caching, sessions, rate limiting, and SSE performance
  - **Node.js `20+`** if you want to rebuild minified CSS/JS assets and icon subsets

---

## Quick Start

### Option A: Composer (`create-project`)
Once published on Packagist, install JH CMS and all PHP dependencies with a single command, then run the guided CLI installer:
```bash
composer create-project john-hasher/jh-cms jh-cms
cd jh-cms
php bin/install.php
```

### Option B: One-Command Local Setup (Docker Compose)
Starts PHP 8.5 FPM, Nginx, MariaDB 11 (auto-imports `database/schema.sql`), Redis 7, Manticore Search, and the background worker:
```bash
git clone https://github.com/John-Hasher/JH-CMS.git
cd JH-CMS
docker compose up -d --build
docker compose exec app composer install --optimize-autoloader
docker compose exec app php bin/install.php --db-host=db --db-user=jh --db-pass=jh_local_password --db-name=jh_cms --cache=redis --redis-host=redis --search-host=manticore --site-url=http://localhost:8080
```
Open `http://localhost:8080` in your browser.

### Option C: Guided CLI Installer (Bare Metal / VPS)
After cloning and installing Composer dependencies, run the interactive installer to check PHP extensions, generate `backend/DB.env` with a fresh `APP_KEY`, import `database/schema.sql`, configure site settings, create your Administrator account, and initialize Manticore Search:
```bash
git clone https://github.com/John-Hasher/JH-CMS.git
cd JH-CMS
composer install --no-dev --optimize-autoloader
php bin/install.php
```
Pass `--non-interactive` with flags (see `php bin/install.php --help`) for automated provisioning.

### Manual Setup

### 1. Clone & Install Dependencies
```bash
git clone https://github.com/John-Hasher/JH-CMS.git
cd JH-CMS
composer install --no-dev --optimize-autoloader
```

### 2. Configure Environment
Copy the example environment file and edit it with your credentials:
```bash
cp backend/DB.env.example backend/DB.env
```

Generate a strong `APP_KEY` (required in production for `SecretBox` encryption):
```bash
php -r "echo 'base64:' . base64_encode(random_bytes(32)) . PHP_EOL;"
```
Paste the output into `APP_KEY=` in `backend/DB.env` and keep `APP_DEBUG=false` in production.

### 3. Import Database Schema
```bash
mysql -u YOUR_DB_USER -p YOUR_DB_NAME < database/schema.sql
```
The schema contains all 90 tables plus clean reference seed data (roles, permissions, categories, countries, languages, blocks, and achievement definitions) with **no** default user accounts or personal data.

### 4. Configure Web Server
Point your web server document root to `public_html/`.

Minimal **Nginx** routing example:
```nginx
root /path/to/app/public_html;
index index.php;

location ~ /\.(?!well-known) {
    return 404;
}

location / {
    try_files $uri $uri/ /index.php$is_args$args;
}

# Optional X-Accel-Redirect for protected gallery images (set IMAGE_ACCEL_PREFIX=/_protected_imports in DB.env)
location ^~ /_protected_imports/ {
    internal;
    alias /path/to/app/imports/;
}

location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}

location ~* \.php(?:/|$) {
    return 404;
}
```

### 5. Warm Caches & Start Background Worker
```bash
php bin/cache_clear.php
```

Run the unified background worker (emails, Web Push, tracker scrapes, search queue, saved searches, hourly maintenance) under `systemd` or Supervisor:
```bash
php bin/process.php
```
For high-traffic sites, you can run separate fast and slow workers:
```bash
php bin/process.php --queue=fast   # mail + Web Push
php bin/process.php --queue=slow   # scrapes + scheduled jobs
```

### 6. Optional Tools
- **Generate Web Push VAPID keys**:
  ```bash
  php bin/generate_vapid.php
  ```
- **Rebuild minified CSS/JS, Brotli/gzip, and Bootstrap Icons subset**:
  ```bash
  npm install
  npm run build:assets
  ```

---

## Updating an Existing Installation

After uploading or pulling new release files (keeping your existing `backend/DB.env` and `imports/`):

```bash
# Preview cleanup, pending migrations, search checks, and cache tasks
php bin/update.php --dry-run

# Apply updates
php bin/update.php
```

Common flags:
- `--baseline=NNN` — Mark already-applied legacy migrations through `NNN` in `schema_migrations` without re-executing them (e.g. `php bin/update.php --baseline=050`).
- `--from=NNN` — Only run unapplied migrations numbered `>= NNN`.
- `--reindex-content` — Rebuild the Manticore content search index (blog, FAQ, topics).
- `--reindex-torrents` — Rebuild the Manticore torrents search index.
- `--skip-cleanup`, `--skip-migrations`, `--skip-search`, `--skip-cache` — Skip individual steps.

---

## Coding Standards

- **PSR-1**, **PSR-4** (`JH\` → `backend/app/`), and **PSR-12** compliant (UTF-8, LF line endings, 4-space indentation, configured via [`.editorconfig`](.editorconfig)).
- Uses **PSR-3** (`Psr\Log`), **PSR-6 / PSR-16** (caching), and **PSR-11 / PSR-13 / PSR-14** through Symfony components.

---

## Dependencies & Credits

This project relies on open-source libraries and assets (all AGPL-3.0 compatible). For the full list with version constraints, see [`docs/dependencies.md`](docs/dependencies.md); for bundled asset attribution and notices, see [`THIRD_PARTY_LICENSES.md`](THIRD_PARTY_LICENSES.md).

### Backend PHP Packages (`composer.json`)
- **Core & HTTP**: `nikic/fast-route`, `symfony/http-foundation`, `symfony/http-client`, `symfony/web-link`, `symfony/config`, `symfony/dependency-injection`, `symfony/event-dispatcher`, `symfony/string`, `symfony/var-exporter`, `vlucas/phpdotenv`
- **Templating & i18n**: `latte/latte`, `symfony/translation`, `symfony/intl`, `symfony/polyfill-intl-idn`
- **Database, Queues & Caching**: `doctrine/dbal`, `symfony/messenger`, `symfony/doctrine-messenger`, `symfony/redis-messenger`, `symfony/scheduler`, `dragonmantank/cron-expression`, `symfony/cache`, `symfony/lock`
- **P2P, Search & Async Networking**: `arokettu/torrent-file`, `manticoresoftware/manticoresearch-php`, `revolt/event-loop`, `amphp/amp`, `amphp/socket`, `amphp/http-client`, `amphp/dns`, vendored `Rhilip\Bencode` (MIT)
- **Security, Auth & Validation**: `lbuchs/webauthn`, `spomky-labs/otphp`, `bacon/bacon-qr-code`, `pragmarx/recovery`, `gregwar/captcha`, `bjeavons/zxcvbn-php`, `symfony/validator`, `symfony/rate-limiter`, `symfony/html-sanitizer`, `egulias/email-validator`, `mlocati/ip-lib`, `maxmind-db/reader`, `donatj/phpuseragentparser`, `jaybizzle/crawler-detect`
- **Media, Content, Files & Push/Mail**: `intervention/image`, `spatie/image-optimizer`, `mhor/php-mediainfo`, `league/flysystem`, `symfony/filesystem`, `symfony/mime`, `league/commonmark`, `scrivo/highlight.php`, `jfcherng/php-diff`, `league/csv`, `phpmailer/phpmailer`, `minishlink/web-push`
- **Observability & Utilities**: `monolog/monolog`, `sentry/sentry`, `tracy/tracy`, `nesbot/carbon`, `symfony/uid`

### Frontend Bundled Libraries & Assets (`public_html/static/`, self-hosted)
| Library / Asset | License | Purpose |
|---|---|---|
| **Bootstrap 6** | MIT | Grid, components, modals, tooltips, dark mode |
| **Bootstrap Icons** | MIT | UI iconography (subsetted to used glyphs) |
| **Tom Select** | Apache-2.0 | Searchable select controls (categories, tags, countries) |
| **DOMPurify** | Apache-2.0 / MPL-2.0 | Client-side HTML sanitization |
| **GLightbox** | MIT | Image & media lightbox |
| **autoComplete.js** | Apache-2.0 | Instant search autocomplete |
| **Fuse.js** | Apache-2.0 | Fuzzy matching for quick-jump palette |
| **htmx** | BSD-2-Clause | Progressive HTML requests & partial updates |
| **morphdom** | MIT | Fast DOM diffing for live updates |
| **SortableJS** | MIT | Drag-and-drop reordering |
| **uPlot** | MIT | Lightweight time-series charts |
| **Google Workbox** | MIT | PWA service worker caching |
| **flag-icons** | MIT | Country flag SVGs |
| **Open Sans** | SIL OFL 1.1 | Bundled UI typography (`public_html/static/fonts/OFL.txt`) |
| **Google Noto Animated Emoji** | [CC-BY 4.0](https://creativecommons.org/licenses/by/4.0/) | Animated WebP emojis by Google |

### Asset Build Tooling (`package.json`)
- **`esbuild`**, **`lightningcss`**, and **`subset-font`** (used by `bin/minify_assets.mjs` for JS/CSS minification, icon font subsetting, and Brotli/gzip precompression).

---

## Support the Project

This project is **free and open-source** under AGPL-3.0. If it helps you or your community, consider supporting development:

- **Ko-fi**: `https://ko-fi.com/jhash213`

### Paid Services (Optional)
Need help deploying or customizing? Reach out for optional:
- VPS installation & tuning (Nginx + Brotli + PHP-FPM + Redis + Manticore + systemd + SSL)
- Custom themes, integrations, or commercial licensing exemptions

---

## Legal & Acceptable Use

This software is provided as a **general-purpose P2P file distribution and community platform** (e.g., Linux ISOs, open-source software, public datasets, indie media). Instance operators are solely responsible for complying with applicable laws and for any content hosted, indexed, or shared on their servers.

---

## License

Released under the **GNU Affero General Public License v3.0 (AGPL-3.0-only)** — see [`LICENSE`](LICENSE) for the full text.

The software is provided **"AS IS"**, without warranty of any kind, express or implied, as detailed in Sections 15–16 of the AGPL-3.0 license.

If you require a **separate commercial license** (to modify and run privately without disclosing source code under AGPL-3.0), please contact the maintainer.
