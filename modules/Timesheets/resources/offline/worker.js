/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Keeps one page on the device: the one that takes time without a network
 * (PRD-TIME-04). With a network every request goes there as always; the kept
 * copies answer only when it fails.
 */
const CACHE = 'offline-time';
const PAGE = '/timesheets/offline';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) =>
    event.waitUntil(self.clients.claim()),
);

async function keep(urls) {
    const page = await fetch(PAGE, { credentials: 'same-origin' });

    // Signed out meanwhile: the old copy stays, the sign-in page is never kept.
    if (!page.ok || page.redirected) {
        return;
    }

    const html = await page.clone().text();
    const named = html.match(/\/(?:build|strings)\/[^"'\s<>\\&]+/g) ?? [];
    const files = await Promise.all(
        [
            ...new Set([
                ...urls,
                ...named.map((path) => self.location.origin + path),
            ]),
        ].map(async (url) => [url, await fetch(url)]),
    );
    await caches.delete(CACHE);
    const cache = await caches.open(CACHE);
    await cache.put(PAGE, page);

    for (const [url, response] of files) {
        if (response.ok) {
            await cache.put(url, response);
        }
    }
}

self.addEventListener('message', (event) => {
    if (event.data?.type === 'keep') {
        event.waitUntil(
            keep(
                event.data.urls.filter(
                    (url) => new URL(url).origin === self.location.origin,
                ),
            ).catch(() => undefined),
        );
    }
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    if (
        request.method !== 'GET' ||
        new URL(request.url).origin !== self.location.origin
    ) {
        return;
    }

    const kept = () =>
        caches.open(CACHE).then((cache) =>
            cache.match(request.mode === 'navigate' ? PAGE : request, {
                ignoreVary: true,
            }),
        );
    event.respondWith(
        fetch(request).catch(
            async (error) => (await kept()) ?? Promise.reject(error),
        ),
    );
});
