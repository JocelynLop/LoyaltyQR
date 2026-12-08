/**
 * Service worker mínimo de Loyalty QR (solo lo registran las vistas de cliente, ver
 * `templates/customer/_pwa_register.html.twig`).
 *
 * Alcance intencionalmente reducido:
 * - Solo intercepta peticiones `GET` (deja pasar cualquier `POST` sin tocarlas: registro de
 *   cliente, confirmación de enlace/código, etc.).
 * - Precachea el "app shell" estático (CSS/JS/iconos) con estrategia cache-first.
 * - Para NAVEGACIONES (abrir una página), siempre intenta la red primero y solo cae a
 *   `offline.html` si no hay red; NUNCA sirve una copia vieja de la tarjeta/saldo de sellos
 *   desde caché, porque esos datos cambian a cada sello/canje.
 */
const CACHE_NAME = 'loyaltyqr-shell-v1';

const PRECACHE_URLS = [
    '/css/app-base.css',
    '/css/customer-portal.css',
    '/js/app-base.js',
    '/js/customer-portal.js',
    '/manifest.webmanifest',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
    '/offline.html',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(
                names.filter((name) => name !== CACHE_NAME).map((name) => caches.delete(name)),
            ))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    if (request.method !== 'GET' || new URL(request.url).origin !== self.location.origin) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() => caches.match('/offline.html')),
        );
        return;
    }

    if (PRECACHE_URLS.includes(new URL(request.url).pathname)) {
        event.respondWith(
            caches.match(request).then((cached) => cached || fetch(request)),
        );
    }
});
