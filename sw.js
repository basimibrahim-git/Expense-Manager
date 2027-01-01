// Bump CACHE_NAME whenever the precached asset list (or the caching strategy) changes.
const CACHE_NAME = 'expense-manager-v4';

// Paths are relative to this script (registered from BASE_URL, e.g. /expenses/sw.js),
// so they work whether the app lives at / or /expenses/.
const OFFLINE_URL = new URL('./offline.html', self.location).href;
const ASSETS_TO_CACHE = [
    OFFLINE_URL,
    new URL('./assets/css/style.css', self.location).href,
    new URL('./assets/js/app.js', self.location).href,
    new URL('./manifest.json', self.location).href,
    new URL('./assets/icons/icon-192.png', self.location).href,
    // Same CDN files the pages load (includes/header.php, includes/footer.php)
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css',
    'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.4.0/css/all.min.css',
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js'
];

// Install Event: precache static assets. One failing URL must not abort the install.
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) =>
            Promise.all(ASSETS_TO_CACHE.map((url) =>
                cache.add(url).catch((err) => console.warn('SW precache failed:', url, err))
            ))
        ).then(() => self.skipWaiting())
    );
});

// Activate Event: drop old caches
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((cacheNames) => Promise.all(
            cacheNames.map((cacheName) => {
                if (cacheName !== CACHE_NAME) {
                    return caches.delete(cacheName);
                }
                return undefined;
            })
        )).then(() => self.clients.claim())
    );
});

/**
 * Static assets (CSS/JS/fonts/images from our /assets/ folder or the jsDelivr CDN) may be cached.
 * Pages and API responses are never cached: they contain authenticated, per-user data.
 */
function isStaticAsset(request) {
    const url = new URL(request.url);
    if (url.hostname === 'cdn.jsdelivr.net') {
        return true;
    }
    if (url.origin !== self.location.origin) {
        return false;
    }
    return ['style', 'script', 'font', 'image', 'manifest'].includes(request.destination)
        || url.pathname.indexOf('/assets/') !== -1
        || url.pathname.endsWith('/manifest.json');
}

// Fetch Event (network-first)
self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Only intercept GET requests to prevent issues with POST/PUT/DELETE actions
    if (request.method !== 'GET') {
        return;
    }

    // Page navigations: always from the network; offline page as the only fallback
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() =>
                caches.match(OFFLINE_URL).then((offlineResponse) =>
                    offlineResponse || new Response('<h1>Offline</h1><p>Please check your internet connection.</p>', {
                        status: 503,
                        headers: { 'Content-Type': 'text/html' }
                    })
                )
            )
        );
        return;
    }

    if (!isStaticAsset(request)) {
        return; // let the browser handle it normally (no caching of dynamic data)
    }

    // Static assets: network first, refresh the cache, fall back to the cache offline.
    // ignoreSearch so "style.css?v=1.2.3" matches the precached "style.css".
    event.respondWith(
        fetch(request)
            .then((response) => {
                if (response && (response.ok || response.type === 'opaque')) {
                    const copy = response.clone();
                    caches.open(CACHE_NAME).then((cache) => cache.put(request, copy)).catch(() => {});
                }
                return response;
            })
            .catch(() =>
                caches.match(request, { ignoreSearch: true }).then((cached) =>
                    cached || new Response('Network error occurred', {
                        status: 408,
                        headers: { 'Content-Type': 'text/plain' }
                    })
                )
            )
    );
});

// ── Notifications ───────────────────────────────────────────────────────────
// A push carries no data. The text is fetched with the signed-in user's session, so a signed-out
// device (or any failure) shows a generic message without details.

const PUSH_API = new URL('./push_actions.php', self.location).href;
let pushQueue = Promise.resolve(); // one at a time, so two pushes do not show the same alert twice

self.addEventListener('push', (event) => {
    pushQueue = pushQueue.then(handlePush, handlePush);
    event.waitUntil(pushQueue);
});

function pushFetch(url, options) {
    const abort = new AbortController();
    const timer = setTimeout(() => abort.abort(), 8000);
    return fetch(url, Object.assign({ credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: abort.signal }, options))
        .then((response) => {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        })
        .finally(() => clearTimeout(timer));
}

function pushPost(fields) {
    return pushFetch(PUSH_API, { method: 'POST', body: new URLSearchParams(fields) });
}

function showAlert(title, body, tag, url, silent) {
    return self.registration.showNotification(title, {
        body: body,
        tag: tag,
        silent: silent === true,
        icon: new URL('./assets/icons/icon-192.png', self.location).href,
        data: { url: url }
    });
}

async function handlePush() {
    let subscription = null;
    let device = '';
    let answer = null;
    try {
        subscription = await self.registration.pushManager.getSubscription();
        const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(subscription.endpoint));
        device = Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, '0')).join('');
        answer = await pushFetch(PUSH_API + '?action=unread&device=' + device);
    } catch (err) {
        answer = null; // signed out, offline or server error
    }

    if (!answer || !answer.mine || !answer.items.length) {
        await showAlert('Expense Manager', 'You have a new alert', 'alert-generic', 'dashboard.php');
        if (answer && answer.known && !answer.mine) {
            // Somebody else is signed in on this device now: stop the previous person's alerts
            await pushPost({ action: 'unsubscribe', endpoint: subscription.endpoint, csrf_token: answer.csrf })
                .then(() => subscription.unsubscribe())
                .catch(() => {});
        }
        return;
    }

    let lastId = 0;
    for (const item of answer.items) {
        await showAlert(item.title, item.body, 'alert-' + item.id, item.url, answer.repeat);
        lastId = Math.max(lastId, item.id);
    }
    if (!answer.repeat) {
        await pushPost({ action: 'shown', device: device, last_id: lastId, csrf_token: answer.csrf }).catch(() => {});
    }
}

// Open the alert's page. Only pages of this app, whatever the notification contains.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const home = self.registration.scope;
    let target = new URL('dashboard.php', home).href;
    try {
        const wanted = new URL((event.notification.data || {}).url, home);
        if (wanted.origin === self.location.origin && wanted.href.startsWith(home)) {
            target = wanted.href;
        }
    } catch (err) {
        // keep the dashboard
    }
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            const open = windows.find((client) => client.url === target);
            return open ? open.focus() : self.clients.openWindow(target);
        })
    );
});
