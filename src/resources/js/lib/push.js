/**
 * Iscrizione alle push del browser.
 *
 * Tutto quello che sta fra il pulsante «attiva» e i tre valori che il server
 * deve conservare: endpoint, chiave pubblica del dispositivo e segreto di
 * autenticazione. Li produce il browser, non l'utente.
 */

/** Il browser sa fare le push? Safari sotto iOS 16.4 e i browser vecchi no. */
export function supportato() {
    return 'serviceWorker' in navigator
        && 'PushManager' in window
        && 'Notification' in window;
}

/**
 * La chiave VAPID viaggia in base64url ma `subscribe()` vuole dei byte.
 */
function aByte(base64url) {
    const riempimento = '='.repeat((4 - (base64url.length % 4)) % 4);
    const base64 = (base64url + riempimento).replace(/-/g, '+').replace(/_/g, '/');
    const grezzo = window.atob(base64);

    return Uint8Array.from(grezzo, (c) => c.charCodeAt(0));
}

/** Il percorso inverso, per le chiavi che il browser restituisce. */
function aBase64Url(buffer) {
    const byte = new Uint8Array(buffer);
    let grezzo = '';

    for (const b of byte) grezzo += String.fromCharCode(b);

    return window.btoa(grezzo).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/**
 * Chiede il permesso e iscrive **questo** dispositivo.
 *
 * Gli errori sono in italiano e dicono cosa fare, perché sono tutti casi in cui
 * l'utente può rimediare da sé: il permesso negato è quello che capita più
 * spesso, e da lì in poi il browser non lo richiede più — va tolto il blocco a
 * mano dalle impostazioni del sito.
 *
 * @returns {Promise<{endpoint: string, p256dh: string, auth: string}>}
 */
export async function iscrivi(chiavePubblica) {
    if (!supportato()) {
        throw new Error(
            'Questo browser non supporta le notifiche push. Su iPhone e iPad servono '
            + "iOS 16.4 o successivo e l'app installata sulla schermata Home."
        );
    }

    if (!chiavePubblica) {
        throw new Error(
            'Il server non ha le chiavi VAPID: vanno generate una volta sola con '
            + '`php artisan webpush:chiavi`.'
        );
    }

    const permesso = await Notification.requestPermission();

    if (permesso !== 'granted') {
        throw new Error(
            permesso === 'denied'
                ? 'Le notifiche sono bloccate per questo sito. Sbloccale dalle impostazioni '
                  + 'del browser (il lucchetto accanto all\'indirizzo) e riprova.'
                : 'Permesso non concesso: senza, il browser non può mostrare le notifiche.'
        );
    }

    // `ready` aspetta che il service worker registrato in app.js sia attivo:
    // senza di lui non c'è nessuno che possa ricevere la push.
    const registrazione = await navigator.serviceWorker.ready;

    // `userVisibleOnly` non è una scelta: Chrome rifiuta le iscrizioni che non
    // promettono di mostrare *sempre* qualcosa all'utente.
    const iscrizione = await registrazione.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: aByte(chiavePubblica),
    });

    return {
        endpoint: iscrizione.endpoint,
        p256dh: aBase64Url(iscrizione.getKey('p256dh')),
        auth: aBase64Url(iscrizione.getKey('auth')),
    };
}

/**
 * Disdice l'iscrizione di questo dispositivo, se c'è.
 *
 * Si chiama quando si elimina il canale: senza, il browser resterebbe iscritto
 * a un servizio di push che nessuno userà più.
 */
export async function disdici() {
    if (!supportato()) return;

    try {
        const registrazione = await navigator.serviceWorker.ready;
        const iscrizione = await registrazione.pushManager.getSubscription();

        if (iscrizione) await iscrizione.unsubscribe();
    } catch (e) {
        // Non è un errore che valga la pena mostrare: il canale lato server è
        // comunque sparito, che è quello che l'utente ha chiesto.
    }
}
