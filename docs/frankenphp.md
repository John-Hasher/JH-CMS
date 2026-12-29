# FrankenPHP Worker Mode

Running this application with **FrankenPHP** in worker mode keeps PHP, Composer autoload, `Config`, Latte, and FastRoute warm in memory across requests—eliminating per-request bootstrap overhead and enabling native HTTP/2, HTTP/3, and `103 Early Hints` (`Link: rel=preload`).

---

## 1. Prerequisites

- FrankenPHP 1.3+ (compiled with PHP 8.6 / ZTS + `pdo_mysql`, `redis`, `igbinary`, `sodium`, `mbstring`, `intl`, `gd`/`imagick`)
- Production `php.ini` with OPcache + JIT enabled (see [requirements.md](requirements.md))

---

## 2. Example `Caddyfile`

```caddyfile
{
    frankenphp {
        worker /var/www/jh/backend/frankenphp_worker.php 4
    }
}

tracker.example.com {
    root * /var/www/jh
    encode zstd br gzip

    # Serve precompressed static assets directly
    @static path /static/*
    file_server @static {
        precompressed br gzip
    }

    # Route dynamic PHP requests through the warm worker
    php_server {
        index index.php
    }
}
```

---

## 3. Notes

- Set `MAX_REQUESTS=500` in your environment so workers periodically recycle cleanly.
- Run `node bin/minify_assets.mjs` on every deploy to refresh `.br`/`.gz` static files and `cache/config/assets_manifest.php` (asset mtimes + SHA-384 SRI hashes).
- Keep background queues/scheduler running separately via `php bin/process.php` (see [background-workers.md](background-workers.md)).
