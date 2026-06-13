// Service worker minimo: serve a rendere l'app installabile su Android
// (Chrome richiede un SW con gestore fetch) e a mostrare la shell anche
// offline. NON fa caching aggressivo degli asset con hash, così dopo un
// deploy gli utenti ricevono sempre la versione aggiornata.

const CACHE = 'bcse-shell-v1';

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE).then((cache) => cache.add('/'))
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))
        )
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const req = event.request;

    // Solo le navigazioni: rete prima, fallback alla shell in cache se offline.
    if (req.mode === 'navigate') {
        event.respondWith(
            fetch(req)
                .then((res) => {
                    // Aggiorna la shell in cache con l'ultima versione.
                    const copy = res.clone();
                    caches.open(CACHE).then((cache) => cache.put('/', copy));
                    return res;
                })
                .catch(() => caches.match('/'))
        );
    }
    // Tutto il resto passa direttamente alla rete (nessun intercetto).
});
