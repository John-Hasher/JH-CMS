# Background Workers (`bin/`)

The `bin/` directory contains CLI background processes that handle work outside of web requests:

- **`bin/process.php`** *(recommended)* — runs **both** the Messenger scrape worker and the recurring Scheduler in a **single process**.
- `bin/messenger_worker.php` — standalone Messenger scrape worker (if you prefer separate processes).
- `bin/scheduler.php` — standalone recurring Scheduler (if you prefer separate processes).

All scripts are **CLI-only** (requesting them through a web server returns HTTP `404`). None of them are cron jobs—they are long-running daemons.

> **Important:** Run **either** one copy of `bin/process.php`, **or** one copy each of `bin/messenger_worker.php` and `bin/scheduler.php`—never both at the same time.

---

## 1. Unified Process: `bin/process.php`

Combines the email queue, scrape queue, and recurring schedule inside a single Symfony Messenger `Worker` by mounting Symfony Scheduler as a `SchedulerTransport`:

1. **Queued emails (`mail` transport)** are polled first so password resets and account emails go out immediately.
2. **Queued scrape jobs (`scrape` transport)** are polled next so on-demand scrapes have priority over batch runs.
3. **Scheduled tasks (`scheduler` transport)** are checked on every loop tick and run in the same process.
4. **Heartbeat & self-restart** work identically to the standalone worker (heartbeat written to `cache/messenger_worker.status` every 10 seconds; clean exit after 1 hour or 256 MB so the process manager starts a fresh copy).

---

## 2. What Each Part Does

### Email Queue (`mail` transport)
Polls the `mail` queue in MySQL (`messenger_messages` table) and delivers outgoing emails via `JH\Common\Mail::sendNow()`.

- **Automatic offline fallback:** `JH\Common\Mail::send()` checks the worker heartbeat (`cache/messenger_worker.status`, 30-second window). When `bin/process.php` is online, emails are queued asynchronously; when offline (or if queueing fails), `Mail::send()` falls back to synchronous delivery automatically.
- **Retries:** failed sends are retried after **30 seconds, 1 minute, and 2 minutes** (`maxRetries: 3`, base delay 30 s, multiplier 2), then dropped and logged.
- **Redelivery:** if the worker crashes mid-send, Doctrine Transport redelivers after 5 minutes (`redeliver_timeout = 300`).

### Scrape Queue (`messenger_worker.php` / `scrape` transport)
Polls the `scrape` queue in MySQL (`messenger_messages` table, created automatically via `auto_setup`) and executes queued scrape jobs one by one.

- **Where jobs come from:**
  - **New torrent uploads:** `JH\Torrent\ScrapeQueue::scrapeNewTorrent($id, 30)` queues a scrape with a 30-second delay so the uploader's client has time to announce to trackers first.
  - **On-demand page refreshes:** `JH\Torrent\ScrapeQueue::requestScrape($id, $minIntervalSeconds)` queues a scrape when a torrent's peer counts are stale.
- **Polling:** polls every 1 second (`sleep = 1_000_000` µs) when idle.
- **Retries:** failed jobs (for example, a new torrent that no tracker knows yet) are retried with exponential backoff after **1, 2, 4, and 8 minutes** (`maxRetries: 4`, base delay 60 s, multiplier 2), then dropped and logged.
- **Redelivery:** if the worker crashes mid-job, Doctrine Transport redelivers the message after 1 hour (`redeliver_timeout = 3600`).
- **Heartbeat:** writes its PID and timestamp to `cache/messenger_worker.status` on startup and every 10 seconds while running, and clears it on shutdown. The staff panel considers the worker **online** if the heartbeat is no older than 30 seconds.

**If not running:** queued scrape jobs accumulate in `messenger_messages`, peer counts stop updating, and the staff panel reports the worker as offline.

### Recurring Scheduler (`scheduler.php` / `scheduler` transport)
Triggers recurring tasks on a fixed schedule:

| Interval | Message | Handler | Purpose |
| :--- | :--- | :--- | :--- |
| Every 30 minutes | `JH\Torrent\Message\ScrapeBatch(640)` | `ScrapeQueue::handler()->onBatch(...)` | Scrapes the 640 torrents that were tried longest ago so peer counts stay fresh across the catalogue. |
| Every 1 minute | `JH\Search\Message\ProcessSearchQueue(200)` | `(new JH\Search\Search('', '', true))->processQueue(200)` | Applies pending add/update/delete operations from `search_queue` that failed while Manticore was unavailable. |

Tasks run sequentially and never overlap. Failed scheduled runs are logged and automatically recur on the next interval.

**If not running:** older torrents stop receiving periodic peer-count updates, and failed search index writes remain in `search_queue`.

---

## Running Locally (Development / Laragon)

Run a single terminal in the project root:

```bash
php bin/process.php
```

---

## Running in Production

Manage `bin/process.php` with a process supervisor configured to **restart automatically on exit** (required because it exits intentionally after 1 hour or 256 MB).

### Linux — Supervisor

Create `/etc/supervisor/conf.d/jh-process.conf` (adjust paths and user):

```ini
[program:jh-process]
command=php /var/www/jh/bin/process.php
directory=/var/www/jh
user=www-data
numprocs=1
autostart=true
autorestart=true
startsecs=2
stopwaitsecs=30
redirect_stderr=true
stdout_logfile=/var/log/jh-process.log
```

Then reload Supervisor:

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status
```

### Linux — systemd

Create `/etc/systemd/system/jh-process.service`:

```ini
[Unit]
Description=JH CMS Background Worker and Scheduler
After=network.target mysql.service
Requires=mysql.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/jh
ExecStart=/usr/bin/php /var/www/jh/bin/process.php
Restart=always
RestartSec=3

StartLimitIntervalSec=60
StartLimitBurst=5

KillSignal=SIGTERM
TimeoutStopSec=30
MemoryMax=512M

NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=/var/www/jh/cache /var/www/jh/imports /var/www/jh/exports /var/www/public_html/images /var/www/public_html/static/js/i18n

StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
```

Enable and start it:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now jh-process
```

### Windows — NSSM

Install as a single Windows service using [NSSM](https://nssm.cc/):

```powershell
nssm install jh-process "C:\path\to\php\php.exe" "C:\path\to\app\bin\process.php"
nssm set jh-process AppDirectory "C:\path\to\app"
nssm set jh-process AppExit Default Restart
nssm start jh-process
```

---

## Deploying Code Changes

Because `bin/process.php` is a long-running PHP process, it keeps old code in memory until restarted. After deploying updates to `backend/` or `bin/`, restart the service (e.g. `supervisorctl restart jh-process` or `systemctl restart jh-process`).

---

## Troubleshooting

- **Worker shows offline in Staff Panel:** check that `bin/process.php` is running and that `cache/messenger_worker.status` is writable by the worker user.
- **Jobs stuck in `messenger_messages`:** inspect the `queue_name = 'scrape'` rows in MySQL and check the scrape log for repeated tracker or database errors.
- **Search index out of sync after Manticore downtime:** confirm `bin/process.php` is running and check `SELECT COUNT(*) FROM search_queue;` to see if pending updates are draining.
