# Project Dependencies

Complete reference of all backend PHP packages, frontend bundled libraries, build tooling, and runtime infrastructure used by the application.

> For minimum server requirements and PHP extensions, see [requirements.md](requirements.md). For queue/scheduler workers, see [background-workers.md](background-workers.md).

---

## 1. Backend PHP Dependencies (`backend/composer.json`)

### Routing, HTTP & Core Framework
| Package | Constraint | Purpose |
|---|---|---|
| `nikic/fast-route` | `^1.3` | Attribute-driven URL routing and dispatch |
| `symfony/http-foundation` | `^8.1` | HTTP Request/Response/Cookie/Header abstractions |
| `symfony/http-client` | `^8.1` | Outbound HTTP requests (OMDb, TMDB, webhooks, etc.) |
| `symfony/web-link` | `^8.2` | HTTP `Link` preload/preconnect headers |
| `symfony/config` | `^8.1` | Configuration loading and caching support |
| `symfony/dependency-injection` | `^8.1` | Service container / DI primitives |
| `symfony/event-dispatcher` | `^8.1` | Event bus for application & worker hooks |
| `symfony/string` | `^8.2` | Object-oriented Unicode/slug string utilities |
| `symfony/var-exporter` | `^8.2` | Fast PHP code export for warmed caches |
| `vlucas/phpdotenv` | `^5.6` | `.env` environment variable loading |

### Templating & Localization
| Package | Constraint | Purpose |
|---|---|---|
| `latte/latte` | `^3.1` | Context-aware HTML templating engine (`view/*.latte`) |
| `symfony/translation` | `^8.1` | Multi-language translation loader (`assets/lang/*`) |
| `symfony/intl` | `^8.2` | Locale, language, and country formatting data |
| `symfony/polyfill-intl-idn` | `^1.38` | Internationalized domain name (IDN) handling |

### Database, Queues, Caching & Scheduling
| Package | Constraint | Purpose |
|---|---|---|
| `doctrine/dbal` | `^4.5` | Database abstraction & Doctrine Messenger transport |
| `symfony/messenger` | `^8.1` | Async background job queue & worker bus |
| `symfony/doctrine-messenger` | `^8.1` | MySQL/MariaDB-backed Messenger transport |
| `symfony/redis-messenger` | `^8.1` | Redis Streams Messenger transport |
| `symfony/scheduler` | `^8.1` | Recurring scheduled background tasks |
| `dragonmantank/cron-expression` | `^3.6` | Cron expression parsing & next-run inspection |
| `symfony/cache` | `^8.1` | Tagged/tiered PSR-6 & PSR-16 caching |
| `symfony/lock` | `^8.1` | Distributed locks for cron/worker coordination |

### Search & Torrent Handling
| Package | Constraint | Purpose |
|---|---|---|
| `manticoresoftware/manticoresearch-php` | `dev-master` | Full-text search, facets, autocomplete, and indexing |
| `arokettu/torrent-file` | `^5.3` | `.torrent` BEncode parsing, v1/v2 infohash & file tree |
| `Rhilip\Bencode` (vendored, MIT) | — | Lightweight BEncode encoder/decoder (`backend/app/Torrent/Bencode.php`) |

### Async Networking
| Package | Constraint | Purpose |
|---|---|---|
| `revolt/event-loop` | `^1.0` | Non-blocking event loop |
| `amphp/amp` | `^3.1` | Fiber-based async concurrency |
| `amphp/socket` | `^2.4` | Async TCP/UDP socket client (tracker scraping) |
| `amphp/http-client` | `^5.3` | Async HTTP client |
| `amphp/dns` | `^2.4` | Async DNS resolution |

### Security, Auth, Validation & Rate Limiting
| Package | Constraint | Purpose |
|---|---|---|
| `lbuchs/webauthn` | `^2.2` | FIDO2 / Passkey registration and authentication |
| `spomky-labs/otphp` | `^11.6` | TOTP two-factor authentication (2FA) |
| `bacon/bacon-qr-code` | `^3.1` | QR code generation for 2FA setup |
| `pragmarx/recovery` | `^0.2.1` | 2FA backup recovery codes |
| `gregwar/captcha` | `^2.1` | Image CAPTCHA generation |
| `bjeavons/zxcvbn-php` | `^1.4` | Password strength estimation & signup spam scoring |
| `symfony/validator` | `^8.2` | Constraint-based input validation |
| `symfony/rate-limiter` | `^8.1` | IP/user rate limiting across auth, API, search, PM, RSS |
| `symfony/html-sanitizer` | `^8.1` | Strict HTML sanitization for user content |
| `egulias/email-validator` | `^4.0` | RFC-compliant email address validation |
| `mlocati/ip-lib` | `^1.22` | IPv4/IPv6 CIDR & private-range matching |
| `maxmind-db/reader` | `^1.15` | GeoIP2 MMDB country/ASN lookups |
| `donatj/phpuseragentparser` | `^1.12` | Browser/OS parsing for active sessions & passkeys |
| `jaybizzle/crawler-detect` | `^1.4` | Bot/crawler detection for analytics & throttling |

### Media, Content, Files, Push & Email
| Package | Constraint | Purpose |
|---|---|---|
| `intervention/image` | `^4.4` | Image re-encoding (EXIF strip) and AVIF/WebP thumbnails |
| `spatie/image-optimizer` | `^1.10` | Lossless/optimized image post-processing |
| `mhor/php-mediainfo` | `^5.8` | MediaInfo wrapper for audio/video torrent metadata |
| `league/flysystem` | `^3.36` | Filesystem abstraction for uploads and storage |
| `symfony/filesystem` | `^8.1` | Atomic file & directory operations |
| `symfony/mime` | `^8.1` | Real MIME type detection (`fileinfo`) |
| `league/commonmark` | `^2.10` | Markdown parsing & rendering |
| `scrivo/highlight.php` | `^9.18` | Server-side syntax highlighting for code blocks |
| `jfcherng/php-diff` | `^7.0` | Unified/side-by-side diffs (audit/edit history) |
| `league/csv` | `^9.31` | RFC-compliant CSV exports in Staff Panel |
| `phpmailer/phpmailer` | `^7.5` | SMTP transactional email delivery |
| `minishlink/web-push` | `^11.0` | Browser Web Push (VAPID) notifications |

### Observability & Utilities
| Package | Constraint | Purpose |
|---|---|---|
| `monolog/monolog` | `^3.10` | Structured application & security logging |
| `sentry/sentry` | `^5.0` | Optional error & performance monitoring |
| `tracy/tracy` | `^2.12` | Development debugging bar & exception handler |
| `nesbot/carbon` | `^3.15` | Immutable date/time formatting & localization |
| `symfony/uid` | `^8.2` | UUID/ULID generation |

### Development Dependencies (`require-dev`)
| Package | Constraint | Purpose |
|---|---|---|
| `phpunit/phpunit` | `^13.5` | Unit & integration test suite (`backend/phpunit.xml`) |
| `phpstan/phpstan` | `^2.4` | Static analysis (`backend/phpstan.neon`) |
| `rector/rector` | `^2.9` | Automated PHP refactoring & upgrade checks |
| `roave/security-advisories` | `dev-latest` | Blocks Composer packages with known CVEs |

---

## 2. Frontend Bundled Libraries & Assets (`public_html/static/`)

All frontend assets are self-hosted (no external CDN runtime dependencies) and precompressed into `.br` and `.gz` variants alongside `.min.css`/`.min.js`.

| Library / Asset | Files | License | Purpose |
|---|---|---|---|
| **Bootstrap 6** | `static/css/bootstrap.min.css`, `static/js/bootstrap.bundle.min.js` | MIT | Grid, responsive utilities, modals, menus, collapses, tooltips |
| **Bootstrap Icons** | `static/css/icon/bootstrap-icons.min.css`, `static/css/icon/fonts/bootstrap-icons.subset.woff2` | MIT | Subsetted UI iconography across nav, torrent tables, and panels |
| **Tom Select** | `static/js/tom-select.complete.js`, `static/js/tom-select.bundle.js`, `static/css/tom-select.bootstrap5.min.css` | Apache-2.0 | Searchable category, tag, and country select controls |
| **DOMPurify** | `static/js/purify.min.js` | Apache-2.0 / MPL-2.0 | Client-side HTML sanitization for dynamic fragments/editor |
| **GLightbox** | `static/js/glightbox.min.js`, `static/css/glightbox.min.css` | MIT | Responsive image & media lightbox |
| **autoComplete.js** | `static/js/autoComplete.min.js` | Apache-2.0 | Instant search bar autocomplete suggestions |
| **Fuse.js** | `static/js/fuse.min.js` | Apache-2.0 | Fuzzy matching for the `Ctrl+K` quick-jump palette |
| **htmx** | `static/js/htmx.min.js` | BSD-2-Clause | Progressive HTML requests and partial updates |
| **morphdom** | `static/js/morphdom.min.js` | MIT | Fast DOM diffing for live updates |
| **SortableJS** | `static/js/Sortable.min.js` | MIT | Drag-and-drop reordering (blocks, categories, collections) |
| **uPlot** | `static/js/uPlot.iife.min.js`, `static/css/uPlot.min.css` | MIT | Lightweight time-series charts (search/staff analytics) |
| **Google Workbox** | `static/js/workbox/*.js` | MIT | PWA service worker precaching & routing |
| **flag-icons** | `static/css/flag-icon.min.css`, `static/im/flags/` | MIT | Country flag SVGs |
| **Open Sans** | `static/fonts/OpenSans-*.ttf`, `static/fonts/OFL.txt` | SIL OFL 1.1 | Bundled UI typography |
| **Google Noto Animated Emoji** | `static/emoji/*.webp` | [CC-BY 4.0](https://creativecommons.org/licenses/by/4.0/) | Animated WebP emojis by Google |
| **Application CSS/JS** | `static/css/app.css` → `app.min.css`, `static/js/app.js` → `app.min.js`, `effects.js`, `modpanel.js` | AGPL-3.0-only | Custom theme, dark mode, live notifications, PWA/Web Push, command palette |

---

## 3. Build Tooling (`package.json`)

- **Asset Minifier, Icon Subsetter & Precompressor** ([`bin/minify_assets.mjs`](../bin/minify_assets.mjs)):
  - Run with `npm install && npm run build:assets` (Node.js `20+`).
  - Dev dependencies:
    | Package | Constraint | Purpose |
    |---|---|---|
    | `esbuild` | `^0.28.2` | Fast JavaScript bundling and minification |
    | `lightningcss` | `^1.33.0` | CSS bundling and minification |
    | `subset-font` | `^2.10.0` | Subsets `bootstrap-icons.woff2` to only icons used in code + safelist |
  - Also uses `fuse.js` (`^7.5.0`) and `htmx.org` (`^2.0.11`) as frontend source packages and generates Brotli (`.br`) and Gzip (`.gz`) precompressed assets.

---

## 4. Runtime Infrastructure & Optional Services

- **Required**:
  - **PHP 8.5+** (tested on `8.6.1`, with `pdo_mysql`, `sodium`, `gd`, `mbstring`, `intl`, `openssl`, `fileinfo`)
  - **MySQL 8.0+ / MariaDB 10.6+**
  - **Manticore Search** `6.x / 7.x` (HTTP API on port `9308` by default) — required for torrent listings, browse facets, and full-text search
  - **Web Server**: Nginx (recommended) or Apache 2.4
- **Optional / Recommended**:
  - **Redis**: High-speed cache, session store, rate limiting, and Redis Streams queue
  - **MaxMind GeoIP2 `.mmdb`**: Country/IP lookups in server info & logs
  - **MediaInfo CLI**: Automatic technical media info parsing
  - **OMDb / TMDB API Keys**: Movie/TV metadata & poster auto-fill
  - **VAPID Keys**: Browser Web Push notifications
