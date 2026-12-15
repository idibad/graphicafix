/**
 * Graphicafix PWA Service Worker (v2)
 * - Serves live pages when online (Network-First) and automatically caches visited pages
 * - Serves the cached version of visited pages (with CSS, logos, icons & fonts) when offline
 * - Falls back to offline.html (with inline logo) only for unvisited pages
 * - Automatically clears cached private pages on logout
 */
const SHELL_CACHE = 'graphicafix-shell-v12';
const PAGES_CACHE = 'graphicafix-pages-v2';
const MAX_CACHED_PAGES = 35;

const OFFLINE_URL = './offline.html';
const PRECACHE_SHELL = [
  OFFLINE_URL,
  './assets/images/pwa/icon-192.png',
  './assets/images/pwa/icon-512.png',
  './assets/images/pwa/icon-maskable-192.png',
  './assets/images/icon.png',
  './assets/images/logo-secondary.png',
  './assets/images/logo.png',
  './assets/css/bootstrap.css',
  './assets/css/style.css',
  './assets/css/design-system.css',
  './assets/css/dashboard.css',
  './assets/css/tasks_workspace.css',
  './assets/css/dark-mode.css',
  './assets/js/theme-toggle.js',
  './assets/js/pwa-install.js',
  './assets/js/push-notifications.js',
  './assets/js/offline-sync.js'
];

const TRUSTED_CDN_HOSTS = [
  'cdnjs.cloudflare.com',
  'cdn.jsdelivr.net',
  'fonts.googleapis.com',
  'fonts.gstatic.com',
  'code.jquery.com'
];

function isStaticAssetPath(pathname) {
  return /\.(?:css|js|png|jpe?g|webp|svg|gif|ico|woff2?|ttf|eot)$/i.test(pathname);
}

function isAuthOrSensitivePath(pathname) {
  return /(?:login|logout|forgot_password|reset_password|\/api\/|_api\.php|_action\.php|chat_stream\.php|chat_attachment\.php|mail_attachment\.php|generate_|download_)/i.test(pathname);
}

async function trimPagesCache(cache) {
  try {
    const keys = await cache.keys();
    if (keys.length > MAX_CACHED_PAGES) {
      const toDelete = keys.slice(0, keys.length - MAX_CACHED_PAGES);
      await Promise.all(toDelete.map((k) => cache.delete(k)));
    }
  } catch (e) {}
}

function stripCacheBuster(urlStr) {
  try {
    const u = new URL(urlStr);
    u.searchParams.delete('v');
    u.searchParams.delete('source');
    return u.toString();
  } catch (e) {
    return urlStr;
  }
}

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL_CACHE).then((cache) =>
      // Cache each asset individually so one missing optional file never aborts install
      Promise.all(
        PRECACHE_SHELL.map((url) =>
          cache.add(new Request(url, { cache: 'reload' })).catch(() => {})
        )
      )
    ).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  const keep = [SHELL_CACHE, PAGES_CACHE];
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys.filter((k) => !keep.includes(k)).map((k) => caches.delete(k))
      ))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;

  // Never intercept non-GET requests (POST forms, AJAX mutations, uploads)
  if (req.method !== 'GET') return;

  const url = new URL(req.url);

  // 1. Trusted CDN assets (FontAwesome, Bootstrap, Boxicons, Fonts, jQuery): Stale-While-Revalidate
  if (url.origin !== self.location.origin) {
    if (TRUSTED_CDN_HOSTS.includes(url.hostname)) {
      event.respondWith(
        caches.open(SHELL_CACHE).then(async (cache) => {
          const cached = await cache.match(req);
          const networkPromise = fetch(req).then((res) => {
            if (res && (res.ok || res.type === 'opaque')) {
              cache.put(req, res.clone()).catch(() => {});
            }
            return res;
          }).catch(() => cached);
          return cached || networkPromise;
        })
      );
    }
    return;
  }

  // 2. Logout: immediately wipe cached private pages so nothing lingers on shared devices
  if (/logout(?:\.php)?$/i.test(url.pathname)) {
    event.waitUntil(caches.delete(PAGES_CACHE));
    return;
  }

  // 3. Never cache API endpoints, AJAX actions, PDF generators, or auth endpoints
  if (isAuthOrSensitivePath(url.pathname) && req.mode !== 'navigate') {
    return;
  }

  // 4. Page Navigations: Network-First -> Cache visited pages -> Cached version offline -> offline.html
  if (req.mode === 'navigate') {
    const canCachePage = !isAuthOrSensitivePath(url.pathname);
    event.respondWith(
      fetch(req)
        .then((res) => {
          const ct = (res.headers.get('content-type') || '').toLowerCase();
          if (canCachePage && res.ok && !res.redirected && ct.includes('text/html')) {
            const copy = res.clone();
            const cleanUrl = stripCacheBuster(req.url);
            caches.open(PAGES_CACHE).then(async (cache) => {
              await cache.put(req, copy.clone());
              if (cleanUrl !== req.url) {
                await cache.put(cleanUrl, copy);
              }
              await trimPagesCache(cache);
            }).catch(() => {});
          }
          return res;
        })
        .catch(async () => {
          const pagesCache = await caches.open(PAGES_CACHE);
          // Try exact match, then clean URL match (e.g. stripping ?source=pwa), then ignoreSearch match
          let cached = await pagesCache.match(req);
          if (!cached) {
            cached = await pagesCache.match(stripCacheBuster(req.url));
          }
          if (!cached) {
            cached = await pagesCache.match(req, { ignoreSearch: true });
          }
          // If launching PWA root/admin offline and Overview was cached under /admin/index.php or /admin/
          if (!cached && /\/admin\/(?:index\.php)?$/i.test(url.pathname)) {
            const altPath = url.pathname.endsWith('index.php')
              ? url.pathname.replace(/index\.php$/i, '')
              : url.pathname.replace(/\/?$/, '/index.php');
            cached = await pagesCache.match(new URL(altPath, url.origin).toString(), { ignoreSearch: true });
          }
          if (cached) return cached;

          // Final graceful fallback: embedded-logo offline.html
          const shellCache = await caches.open(SHELL_CACHE);
          return (await shellCache.match(OFFLINE_URL)) || (await caches.match(OFFLINE_URL));
        })
    );
    return;
  }

  // 5. Same-origin Static Assets (CSS, JS, Images, Fonts): Network-First with cache-buster-safe fallback
  if (isStaticAssetPath(url.pathname)) {
    const cleanAssetUrl = stripCacheBuster(req.url);
    event.respondWith(
      caches.open(SHELL_CACHE).then(async (cache) => {
        try {
          const res = await fetch(req);
          if (res && res.ok) {
            cache.put(cleanAssetUrl, res.clone()).catch(() => {});
          }
          return res;
        } catch (err) {
          const cached =
            (await cache.match(cleanAssetUrl)) ||
            (await cache.match(req, { ignoreSearch: true }));
          if (cached) return cached;
          throw err;
        }
      })
    );
    return;
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// Web Push Notifications (Android PWA, iOS 16.4+ Home Screen PWA, Desktop)
// ─────────────────────────────────────────────────────────────────────────────

function resolveScopedUrl(relPath) {
  try {
    const clean = (relPath || 'admin/index.php').replace(/^\/+/, '');
    return new URL(clean, self.registration.scope).href;
  } catch (e) {
    return self.registration.scope + 'admin/index.php';
  }
}

self.addEventListener('push', (event) => {
  let payload = {
    title: 'Graphicafix Workspace',
    body: 'You have a new workspace notification.',
    url: 'admin/index.php',
    category: 'announcements',
    tag: 'gfx-push-' + Date.now(),
    data: {}
  };

  if (event.data) {
    try {
      const parsed = event.data.json();
      if (parsed && typeof parsed === 'object') {
        payload = Object.assign(payload, parsed);
      }
    } catch (e) {
      try {
        const txt = event.data.text();
        if (txt) payload.body = txt;
      } catch (e2) {}
    }
  }

  const iconUrl = resolveScopedUrl('assets/images/pwa/icon-192.png');
  const targetUrl = resolveScopedUrl(payload.url || 'admin/index.php');

  const notifOptions = {
    body: payload.body || '',
    icon: iconUrl,
    badge: iconUrl,
    tag: payload.tag || ('gfx-' + (payload.category || 'general')),
    renotify: true,
    vibrate: [120, 60, 120],
    timestamp: (payload.ts ? payload.ts * 1000 : Date.now()),
    data: {
      url: targetUrl,
      category: payload.category || 'announcements',
      extra: payload.data || {}
    }
  };

  // Always call showNotification (required by iOS APNs Web Push to prevent subscription revocation)
  event.waitUntil(
    self.registration.showNotification(payload.title || 'Graphicafix Workspace', notifOptions).then(() => {
      if (self.navigator && typeof self.navigator.setAppBadge === 'function') {
        const count = (payload.data && typeof payload.data.badge === 'number') ? payload.data.badge : undefined;
        return self.navigator.setAppBadge(count).catch(() => {});
      }
    })
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();

  const notifData = (event.notification && event.notification.data) ? event.notification.data : {};
  const targetUrl = notifData.url || resolveScopedUrl('admin/index.php');

  event.waitUntil(
    (async () => {
      if (self.navigator && typeof self.navigator.clearAppBadge === 'function') {
        try { await self.navigator.clearAppBadge(); } catch (e) {}
      }

      const windowClients = await self.clients.matchAll({
        type: 'window',
        includeUncontrolled: true
      });

      const targetParsed = new URL(targetUrl);

      // Prefer focusing an already-open tab at the exact URL
      for (const client of windowClients) {
        try {
          const clientUrl = new URL(client.url);
          if (clientUrl.origin === targetParsed.origin && clientUrl.pathname === targetParsed.pathname && clientUrl.search === targetParsed.search) {
            if ('focus' in client) return client.focus();
          }
        } catch (e) {}
      }

      // Otherwise reuse any open same-origin PWA window and navigate it
      for (const client of windowClients) {
        try {
          const clientUrl = new URL(client.url);
          if (clientUrl.origin === targetParsed.origin) {
            if ('navigate' in client) {
              await client.navigate(targetUrl).catch(() => {});
            }
            if ('focus' in client) return client.focus();
          }
        } catch (e) {}
      }

      // No open window — launch the PWA directly to the target URL
      if (self.clients.openWindow) {
        return self.clients.openWindow(targetUrl);
      }
    })()
  );
});

self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil(
    (async () => {
      try {
        const options = (event.oldSubscription && event.oldSubscription.options)
          ? event.oldSubscription.options
          : { userVisibleOnly: true };
        const newSub = await self.registration.pushManager.subscribe(options);
        if (newSub) {
          const apiUrl = resolveScopedUrl('admin/push_api.php?action=subscribe');
          await fetch(apiUrl, {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              subscription: newSub.toJSON(),
              is_standalone: true
            })
          });
        }
      } catch (e) {}
    })()
  );
});
