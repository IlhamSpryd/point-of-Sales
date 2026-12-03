/**
 * Apeiron POS — Service Worker (FE-PWA-01 / DEC-006)
 * Resilience, offline caching, and PWA standalone kiosk capabilities.
 */
const CACHE_VERSION = '2026-12-03-w11b';
const CACHE_NAME = `apeiron-pos-${CACHE_VERSION}`;
const PRECACHE_ASSETS = [
    '/offline.html',
    '/fonts/material-symbols-rounded.woff2',
    '/fonts/plus-jakarta-sans.woff2',
    '/vendor/qz-tray.js',
    '/js/pos-offline-queue.js',
    '/favicon.svg',
    '/manifest.json'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => {
            return cache.addAll(PRECACHE_ASSETS).catch((err) => {
                console.warn('[SW] Pre-cache partial warning:', err);
            });
        }).then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => {
            return Promise.all(
                keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))
            );
        }).then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    if (event.request.method !== 'GET') return;

    const url = new URL(event.request.url);

    // Skip non-origin requests and dynamic Livewire internal endpoints
    if (url.origin !== self.location.origin) return;
    if (url.pathname.startsWith('/livewire/')) return;

    // Static assets: /build/assets/, /fonts/, /vendor/
    if (url.pathname.startsWith('/build/assets/') || url.pathname.startsWith('/fonts/') || url.pathname.startsWith('/vendor/')) {
        event.respondWith(
            caches.match(event.request).then((cachedResponse) => {
                if (cachedResponse) {
                    fetch(event.request).then((networkResponse) => {
                        if (networkResponse && networkResponse.status === 200) {
                            caches.open(CACHE_NAME).then((cache) => cache.put(event.request, networkResponse));
                        }
                    }).catch(() => {});
                    return cachedResponse;
                }
                return fetch(event.request).then((networkResponse) => {
                    if (networkResponse && networkResponse.status === 200) {
                        const responseClone = networkResponse.clone();
                        caches.open(CACHE_NAME).then((cache) => cache.put(event.request, responseClone));
                    }
                    return networkResponse;
                });
            })
        );
        return;
    }

    // F-18: NEVER cache authenticated HTML responses (e.g. /transaction*) in Cache Storage
    // to prevent cross-tenant HTML/price/CSRF leakage on shared POS devices.
    // HTML navigation uses network-first with static unauthenticated /offline.html fallback only.
    const acceptHeader = event.request.headers.get('accept') || '';
    if (event.request.mode === 'navigate' || acceptHeader.includes('text/html')) {
        event.respondWith(
            fetch(event.request).catch(() => caches.match('/offline.html'))
        );
    }
});

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'APEIRON_PURGE_AUTH_CACHES') {
        event.waitUntil(
            caches.keys().then((keys) => Promise.all(
                keys.map((key) =>
                    caches.open(key).then((cache) =>
                        cache.keys().then((requests) =>
                            Promise.all(
                                requests
                                    .filter((req) => {
                                        const pathname = new URL(req.url).pathname;
                                        return !PRECACHE_ASSETS.includes(pathname)
                                            && !pathname.startsWith('/build/assets/')
                                            && !pathname.startsWith('/fonts/')
                                            && !pathname.startsWith('/vendor/');
                                    })
                                    .map((req) => cache.delete(req))
                            )
                        )
                    )
                )
            ))
        );
    }
});
