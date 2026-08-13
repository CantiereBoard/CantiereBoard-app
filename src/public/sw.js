// Service worker minimo.
//
// Serve a due cose sole: rendere l'app installabile (Chrome ed Edge pretendono
// un service worker con un gestore `fetch`) e dire qualcosa di sensato quando
// la rete manca.
//
// **Non fa caching degli asset**, di proposito. I dati stanno tutti sul server,
// quindi un'app offline non avrebbe niente da mostrare; e mettere in cache i
// bundle con hash significa rischiare di servire una versione vecchia dopo un
// rilascio, che è il modo più fastidioso di rompere un aggiornamento.

const CACHE = 'erpbunt-shell-v2';
const OFFLINE = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE).then((cache) => cache.addAll([OFFLINE]))
    );

    // Il nuovo service worker prende servizio subito invece di aspettare che
    // tutte le schede siano chiuse: qui non c'è stato da preservare.
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((chiavi) => Promise.all(
                chiavi.filter((k) => k !== CACHE).map((k) => caches.delete(k))
            ))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const richiesta = event.request;

    // Solo le navigazioni: sempre rete, con la pagina di cortesia se non c'è.
    // Tutto il resto — API comprese — passa senza essere intercettato.
    if (richiesta.mode !== 'navigate') {
        return;
    }

    event.respondWith(
        fetch(richiesta).catch(() => caches.match(OFFLINE))
    );
});
