// Service worker PWA "Sekolah Pintar".
// Halaman PHP selalu diambil dari server (data & sesi login harus terbaru); bila offline tampil offline.html.
// Hanya berkas statis (CSS, JS, ikon) yang disimpan di cache.
const CACHE = 'sekolah-pintar-v2';
const PRECACHE = [
  'offline.html',
  'manifest.json',
  'assets/css/app.css',
  'assets/js/app.js',
  'assets/js/pwa.js',
  'assets/icons/icon-192.png',
  'assets/icons/icon-512.png',
  'assets/icons/favicon.ico'
];

self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys()
      .then(keys => Promise.all(keys.filter(k => k.startsWith('sekolah-pintar-') && k !== CACHE).map(k => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', event => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  if (req.mode === 'navigate') {
    event.respondWith(fetch(req).catch(() => caches.match(new URL('offline.html', self.registration.scope).href)));
    return;
  }

  // Aset statis: ambil dari jaringan lalu simpan; bila offline pakai salinan cache.
  if (/\/assets\/(css|js|icons)\//.test(url.pathname)) {
    event.respondWith(
      fetch(req).then(res => {
        if (res.ok) { const copy = res.clone(); caches.open(CACHE).then(cache => cache.put(req, copy)); }
        return res;
      }).catch(() => caches.match(req, { ignoreSearch: true }))
    );
  }
});

// Notifikasi: siap menerima push dari server (bila nanti dipasang) dan membuka aplikasi saat notifikasi diketuk.
self.addEventListener('push', event => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = { body: event.data ? event.data.text() : '' }; }
  const scope = self.registration.scope;
  event.waitUntil(self.registration.showNotification(data.title || 'Sekolah Pintar', {
    body: data.body || 'Ada informasi baru dari sekolah.',
    icon: new URL('assets/icons/icon-192.png', scope).href,
    badge: new URL('assets/icons/favicon-32.png', scope).href,
    data: { url: new URL(data.url || 'student-portal.php', scope).href }
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  const target = (event.notification.data && event.notification.data.url) || self.registration.scope;
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const c of list) { if (c.url.startsWith(self.registration.scope) && 'focus' in c) { c.navigate(target).catch(() => {}); return c.focus(); } }
    return self.clients.openWindow(target);
  }));
});
