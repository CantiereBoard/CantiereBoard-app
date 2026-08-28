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

/** Brave lo dichiara da sé, ed è l'unico modo onesto di riconoscerlo. */
async function siamoSuBrave() {
    try {
        return Boolean(await navigator.brave?.isBrave?.());
    } catch (e) {
        return false;
    }
}

/**
 * Traduce l'errore che il browser tira fuori dall'iscrizione.
 *
 * Sono sempre gli stessi tre o quattro, arrivano in inglese e non dicono cosa
 * fare: «Registration failed - push service error» davanti a un utente vale
 * quanto nessun messaggio. Peggio: sembra un guasto del portale, e non lo è —
 * il portale in quel momento non è nemmeno stato interpellato.
 *
 * Si guarda il nome **e** il testo, perché il nome che i browser danno allo
 * stesso guasto non è lo stesso: quello che in Chromium è un `AbortError`
 * altrove è un errore generico, e il testo è l'unica cosa che si somiglia.
 */
async function spiega(errore) {
    const indizio = `${errore?.name ?? ''} ${errore?.message ?? ''}`.toLowerCase();

    if (indizio.includes('push service')) {
        // La causa quasi certa quando c'è Brave, che spegne di serie il
        // servizio push di Google — l'unico che Chromium sappia usare.
        if (await siamoSuBrave()) {
            return 'Brave tiene spento il servizio di push, e senza quello non riesce a '
                + 'iscriversi.\nAccendi «Use Google services for push messaging» in '
                + 'brave://settings/privacy, riavvia il browser e riprova.\n'
                + 'In alternativa usa Firefox, che ha un servizio suo e non ha bisogno di niente.';
        }

        return 'Il browser non è riuscito a registrarsi al suo servizio di push.\n'
            + 'Di solito è la rete che lo blocca — una rete aziendale, un proxy, un filtro DNS — '
            + 'oppure il servizio del browser è disattivato nelle sue impostazioni sulla privacy.\n'
            + 'Da un\'altra rete o con un altro browser di solito funziona.';
    }

    if (errore?.name === 'NotAllowedError') {
        return 'Le notifiche sono bloccate per questo sito. Sbloccale dalle impostazioni del '
            + 'browser (il lucchetto accanto all\'indirizzo) e riprova.';
    }

    if (errore?.name === 'NotSupportedError') {
        return 'Questo browser non sa iscriversi alle push in un modo che il portale possa usare. '
            + 'Prova con Firefox o con Chrome aggiornato.';
    }

    return errore?.message
        ? `Attivazione non riuscita: ${errore.message}`
        : 'Attivazione non riuscita.';
}

function abbonati(registrazione, chiavePubblica) {
    // `userVisibleOnly` non è una scelta: Chrome rifiuta le iscrizioni che non
    // promettono di mostrare *sempre* qualcosa all'utente.
    return registrazione.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: aByte(chiavePubblica),
    });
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

    let iscrizione;

    try {
        iscrizione = await abbonati(registrazione, chiavePubblica);
    } catch (e) {
        // **Un'iscrizione vecchia con un'altra chiave del server blocca quella
        // nuova**, e il browser non la sostituisce da sé: succede se le chiavi
        // VAPID sono state rigenerate, o se il dispositivo era iscritto a
        // un'altra installazione sullo stesso indirizzo. Si disdice e si
        // riprova una volta sola: al secondo fallimento c'è un altro motivo.
        if (e?.name !== 'InvalidStateError') throw new Error(await spiega(e));

        const vecchia = await registrazione.pushManager.getSubscription();

        if (vecchia) await vecchia.unsubscribe();

        try {
            iscrizione = await abbonati(registrazione, chiavePubblica);
        } catch (secondo) {
            throw new Error(await spiega(secondo));
        }
    }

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
