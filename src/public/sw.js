// Service worker.
//
// Serve a tre cose: rendere l'app installabile (Chrome ed Edge pretendono un
// service worker con un gestore `fetch`), dire qualcosa di sensato quando la
// rete manca, e ricevere le **push del browser** — che possono arrivare a
// scheda chiusa, ed è proprio il motivo per cui devono passare da qui.
//
// **Non fa caching degli asset**, di proposito. I dati stanno tutti sul server,
// quindi un'app offline non avrebbe niente da mostrare; e mettere in cache i
// bundle con hash significa rischiare di servire una versione vecchia dopo un
// rilascio, che è il modo più fastidioso di rompere un aggiornamento.

const CACHE = 'cantiereboard-shell-v1';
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

// --- Push del browser ----------------------------------------------------

self.addEventListener('push', (event) => {
    // Il corpo lo manda il server come JSON { titolo, testo, link }. Se
    // arrivasse qualcos'altro — un altro mittente, una versione futura — meglio
    // mostrare il testo grezzo che non mostrare niente: i browser mostrano
    // comunque una notifica di sistema generica se non ne creiamo una, e quella
    // sarebbe peggio.
    let dati = {};

    try {
        dati = event.data ? event.data.json() : {};
    } catch (e) {
        dati = { testo: event.data ? event.data.text() : '' };
    }

    const titolo = dati.titolo || 'CantiereBoard';

    event.waitUntil(self.registration.showNotification(titolo, {
        body: dati.testo || '',
        icon: '/icons/icon-192-maskable.png',
        badge: '/icons/icon-192-maskable.png',
        // Ci finisce il clic: vedi sotto.
        data: { url: dati.link || '/' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    const url = (event.notification.data && event.notification.data.url) || '/';

    // Se l'applicazione è già aperta si riusa quella finestra invece di
    // aprirne una seconda: due schede dello stesso gestionale sono un fastidio,
    // non un servizio.
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((finestre) => {
            for (const finestra of finestre) {
                if ('focus' in finestra) {
                    if ('navigate' in finestra) finestra.navigate(url).catch(() => {});

                    return finestra.focus();
                }
            }

            return self.clients.openWindow(url);
        })
    );
});
