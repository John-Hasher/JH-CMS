'use strict';

const CACHE_NAME = 'jh-static-v2';
const OFFLINE_URL = '/offline.html';
const PRECACHE_URLS = [OFFLINE_URL, '/static/images/logo.png', '/static/images/favicon.ico'];

self.addEventListener('install', (event) => {
    self.skipWaiting();
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.addAll(PRECACHE_URLS).catch(() => undefined))
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(
                keys
                    .filter((k) => k.startsWith('jh-static-') && k !== CACHE_NAME)
                    .map((k) => caches.delete(k))
            )
        ).then(() => self.clients.claim())
    );
});

let workboxLoaded = false;
try {
    importScripts('/static/js/workbox/workbox-sw.js');
    if (typeof workbox !== 'undefined') {
        workbox.setConfig({ modulePathPrefix: '/static/js/workbox/', debug: false });
        workboxLoaded = true;
    }
} catch {
    workboxLoaded = false;
}

if (workboxLoaded) {
    // Stale-while-revalidate for stylesheets & scripts
    workbox.routing.registerRoute(
        ({ request, url }) =>
            url.origin === self.location.origin &&
            request.method === 'GET' &&
            (url.pathname.startsWith('/static/css/') || url.pathname.startsWith('/static/js/')),
        new workbox.strategies.StaleWhileRevalidate({
            cacheName: 'jh-assets-v2',
        })
    );

    // Cache-first with bounded expiration for static images & fonts
    workbox.routing.registerRoute(
        ({ request, url }) =>
            url.origin === self.location.origin &&
            request.method === 'GET' &&
            (url.pathname.startsWith('/static/images/') ||
                url.pathname.startsWith('/static/fonts/')),
        new workbox.strategies.CacheFirst({
            cacheName: 'jh-media-v2',
            plugins: [
                new workbox.expiration.ExpirationPlugin({
                    maxEntries: 150,
                    maxAgeSeconds: 30 * 24 * 60 * 60,
                    purgeOnQuotaError: true,
                }),
            ],
        })
    );

    // Stale-while-revalidate for gallery thumbnails so in-place transforms update cleanly
    workbox.routing.registerRoute(
        ({ request, url }) =>
            url.origin === self.location.origin &&
            request.method === 'GET' &&
            /^\/image\/[^/]+\/thumb\/?$/.test(url.pathname),
        new workbox.strategies.StaleWhileRevalidate({
            cacheName: 'jh-thumbs-v3',
            plugins: [
                new workbox.expiration.ExpirationPlugin({
                    maxEntries: 150,
                    maxAgeSeconds: 7 * 24 * 60 * 60,
                    purgeOnQuotaError: true,
                }),
            ],
        })
    );

    // Network-only for navigations (never cache private/authenticated HTML), with offline fallback page
    workbox.routing.registerRoute(
        ({ request }) => request.mode === 'navigate',
        async ({ event }) => {
            try {
                return await fetch(event.request);
            } catch {
                const cache = await caches.open(CACHE_NAME);
                const fallback = await cache.match(OFFLINE_URL);
                return fallback || Response.error();
            }
        }
    );
} else {
    // Native fallback if self-hosted Workbox modules are missing
    const STATIC_PREFIXES = ['/static/css/', '/static/js/', '/static/images/'];
    self.addEventListener('fetch', (event) => {
        const req = event.request;
        if (req.method !== 'GET') return;
        const url = new URL(req.url);
        if (url.origin !== self.location.origin) return;

        if (req.mode === 'navigate') {
            event.respondWith(
                fetch(req).catch(async () => {
                    const cache = await caches.open(CACHE_NAME);
                    return (await cache.match(OFFLINE_URL)) || Response.error();
                })
            );
            return;
        }

        if (!STATIC_PREFIXES.some((prefix) => url.pathname.startsWith(prefix))) {
            return;
        }
        event.respondWith(
            caches.open(CACHE_NAME).then(async (cache) => {
                const cached = await cache.match(req);
                const networkPromise = fetch(req).then((res) => {
                    if (res && res.ok && res.type === 'basic') {
                        cache.put(req, res.clone());
                    }
                    return res;
                }).catch(() => cached);
                return cached || networkPromise;
            })
        );
    });
}

self.addEventListener('push', (event) => {
    let data = {};
    if (event.data) {
        try {
            data = event.data.json();
        } catch {
            data = { body: event.data.text() };
        }
    }

    const title = data.title || 'New Alert';
    const options = {
        body: data.body || '',
        icon: data.icon || '/static/images/logo.png',
        badge: '/static/images/favicon.ico',
        tag: data.tag || 'jh-alert',
        data: { url: data.url || '/' },
    };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const targetUrl = (event.notification.data && event.notification.data.url) ? event.notification.data.url : '/';
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            for (const client of clients) {
                if (client.url.includes(self.location.origin) && 'focus' in client) {
                    client.navigate(targetUrl);
                    return client.focus();
                }
            }
            return self.clients.openWindow ? self.clients.openWindow(targetUrl) : undefined;
        })
    );
});
