/**
 * Service Worker — Secure Shop PWA
 * Cache-first for static assets, Network-first for HTML pages
 */

const CACHE_NAME   = 'shop-pwa-v1';
const OFFLINE_URL  = '/offline';

const STATIC_ASSETS = [
  '/assets/css/style.css',
  '/assets/img/pwa-icon-192.png',
  '/assets/img/pwa-icon-512.png',
];

// ── Install: önbelleğe al ──────────────────────
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(cache => cache.addAll(STATIC_ASSETS))
  );
  self.skipWaiting();
});

// ── Activate: eski cache temizle ──────────────
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== CACHE_NAME).map(k => caches.delete(k)))
    )
  );
  self.clients.claim();
});

// ── Fetch ─────────────────────────────────────
self.addEventListener('fetch', event => {
  const { request } = event;
  const url = new URL(request.url);

  // Sadece aynı origin'deki GET istekleri
  if (request.method !== 'GET' || url.origin !== self.location.origin) return;

  // Statik assetler: cache-first
  if (url.pathname.startsWith('/assets/')) {
    event.respondWith(
      caches.match(request).then(cached => cached || fetch(request).then(res => {
        const clone = res.clone();
        caches.open(CACHE_NAME).then(c => c.put(request, clone));
        return res;
      }))
    );
    return;
  }

  // HTML sayfaları: network-first, offline fallback
  event.respondWith(
    fetch(request).catch(() => caches.match(request))
  );
});

// ── Push Notification ─────────────────────────
self.addEventListener('push', event => {
  if (!event.data) return;

  const data    = event.data.json();
  const title   = data.title || 'Bildirim';
  const options = {
    body:    data.body    || '',
    icon:    data.icon    || '/assets/img/pwa-icon-192.png',
    badge:   data.badge   || '/assets/img/pwa-icon-192.png',
    tag:     data.tag     || 'shop-notification',
    data:    { url: data.url || '/' },
    vibrate: [200, 100, 200],
  };

  event.waitUntil(self.registration.showNotification(title, options));
});

// ── Notification Click ────────────────────────
self.addEventListener('notificationclick', event => {
  event.notification.close();
  const targetUrl = event.notification.data?.url || '/';

  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(clientList => {
      for (const client of clientList) {
        if (client.url === targetUrl && 'focus' in client) return client.focus();
      }
      if (clients.openWindow) return clients.openWindow(targetUrl);
    })
  );
});
