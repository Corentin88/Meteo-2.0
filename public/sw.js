'use strict';

// Bump with config/packages/assets.yaml when CSS/JS or the offline shell changes.
const VERSION = 'pwa-1';
const STATIC_CACHE = 'meteo-v2-static-' + VERSION;
const WEATHER_CACHE = 'meteo-v2-weather-v1';
const MAX_PAGES = 10;
const MAX_AGE = 7 * 24 * 60 * 60 * 1000;
const FILES = ['/assets/css/app.css', '/js/meteo.js', '/js/geolocalisation.js', '/js/weather-charts.js', '/js/pwa.js',
    '/manifest.webmanifest', '/assets/icons/pwa/icon-192.png', '/assets/icons/pwa/icon-512.png', '/assets/icons/pwa/apple-touch-icon.png'];
const versioned = path => path + '?v=' + VERSION;
const staticPath = url => FILES.includes(url.pathname) || /^\/assets\/icons\/weather_icons\/set01\/big\/\d{1,2}\.png$/.test(url.pathname);

self.addEventListener('install', event => {
    // No city, GPS, API or quota endpoint is fetched during installation.
    event.waitUntil(caches.open(STATIC_CACHE).then(cache => cache.addAll(['/offline', ...FILES.map(versioned)])));
});
self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) {
            if (name.startsWith('meteo-v2-static-') && name !== STATIC_CACHE) await caches.delete(name);
        }
        await self.clients.claim();
    })());
});

async function weatherKey(value) {
    const url = new URL(value, self.location.origin);
    if (url.origin !== self.location.origin || url.pathname !== '/') return null;
    let identity;
    if ([...url.searchParams.keys()].every(key => key === 'ville')) {
        identity = 'city:' + (url.searchParams.get('ville') || 'Nancy').trim().toLocaleLowerCase('fr');
    } else if ([...url.searchParams.keys()].every(key => key === 'lat' || key === 'lon') && url.searchParams.has('lat') && url.searchParams.has('lon')) {
        const lat = Number(url.searchParams.get('lat'));
        const lon = Number(url.searchParams.get('lon'));
        if (!Number.isFinite(lat) || !Number.isFinite(lon) || Math.abs(lat) > 90 || Math.abs(lon) > 180) return null;
        identity = 'gps:' + lat.toFixed(4) + ',' + lon.toFixed(4);
    } else return null;
    // Coordinates never appear in persistent cache keys.
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(identity));
    const hash = [...new Uint8Array(digest)].map(byte => byte.toString(16).padStart(2, '0')).join('');
    return self.location.origin + '/__pwa__/weather/' + hash;
}

self.addEventListener('message', event => {
    if (event.data?.type === 'ACTIVATE_UPDATE') { event.waitUntil(self.skipWaiting()); return; }
    if (event.data?.type !== 'SAVE_WEATHER') return;
    event.waitUntil((async () => {
        const { url, html, icons } = event.data;
        if (!event.source || event.source.url !== url || typeof html !== 'string' || html.length > 1500000
            || !html.includes('data-weather-page="true"') || !html.includes('data-pwa-offline="true"')) return;
        const key = await weatherKey(url);
        if (!key) return;
        const cache = await caches.open(WEATHER_CACHE);
        await cache.delete(key);
        await cache.put(key, new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'X-Meteo-Saved-At': String(Date.now()) } }));
        const keys = await cache.keys();
        for (const old of keys.slice(0, Math.max(0, keys.length - MAX_PAGES))) await cache.delete(old);
        const assets = await caches.open(STATIC_CACHE);
        for (const value of Array.isArray(icons) ? icons.slice(0, 20) : []) {
            const icon = new URL(value, self.location.origin);
            if (icon.origin !== self.location.origin || !staticPath(icon)) continue;
            try {
                if (!await assets.match(icon.href)) {
                    const response = await fetch(icon.href);
                    if (response.ok && response.type === 'basic') await assets.put(icon.href, response);
                }
            } catch { /* Optional static icons must not discard the forecast. */ }
        }
    })());
});

async function navigation(request) {
    try { return await fetch(request); }
    catch {
        const key = await weatherKey(request.url);
        const cache = await caches.open(WEATHER_CACHE);
        const saved = key ? await cache.match(key) : null;
        if (saved) {
            const stamp = Number(saved.headers.get('X-Meteo-Saved-At'));
            if (stamp > 0 && Date.now() - stamp <= MAX_AGE) return saved;
            await cache.delete(key);
        }
        return (await caches.open(STATIC_CACHE)).match('/offline');
    }
}
self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin) return;
    if (request.mode === 'navigate' && url.pathname === '/') {
        event.respondWith(navigation(request));
    } else if (staticPath(url) || url.pathname === '/offline') {
        event.respondWith((async () => {
            const cache = await caches.open(STATIC_CACHE);
            const cached = await cache.match(request) || await cache.match(url.pathname, { ignoreSearch: true });
            if (cached) return cached;
            const response = await fetch(request);
            if (response.ok && response.type === 'basic') await cache.put(request, response.clone());
            return response;
        })());
    }
});
