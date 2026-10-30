import { ref } from 'vue';

/**
 * Se e come si può installare l'app sul telefono.
 *
 * Chrome su Android annuncia una volta sola, con `beforeinstallprompt`, che la
 * pagina si può installare, e quasi sempre lo fa mentre l'app si sta ancora
 * caricando, prima che il componente dell'invito esista. Per questo l'evento
 * si raccoglie qui, appena parte l'app (`app.js` importa questo file), e il
 * componente lo trova già pronto.
 *
 * iPhone e iPad non hanno nessun evento né un pulsante da chiamare: si
 * installa solo dal menu Condividi del browser, e l'invito può soltanto
 * spiegare dove toccare.
 */

/** L'evento di Chrome conservato per dopo, o null se non è arrivato. */
export const richiestaInstallazione = ref(null);

/** Diventa vero quando l'app viene installata durante questa visita. */
export const installata = ref(false);

if (typeof window !== 'undefined') {
    window.addEventListener('beforeinstallprompt', (evento) => {
        // Senza preventDefault Chrome mostrerebbe da sé la sua barra, e
        // l'evento non si potrebbe più usare dal pulsante dell'invito.
        evento.preventDefault();
        richiestaInstallazione.value = evento;
    });

    window.addEventListener('appinstalled', () => {
        installata.value = true;
        richiestaInstallazione.value = null;
    });
}

/** Aperta come app (dall'icona) e non in una scheda del browser. */
export function inModalitaApp() {
    return window.matchMedia?.('(display-mode: standalone)').matches
        || window.matchMedia?.('(display-mode: minimal-ui)').matches
        || window.navigator.standalone === true;
}

/**
 * Il sistema del telefono: 'ios', 'android' o null per tutto il resto.
 *
 * L'iPad recente si presenta come un Mac: lo tradisce lo schermo tattile,
 * che i Mac non hanno.
 */
export function sistemaMobile() {
    const ua = window.navigator.userAgent || '';

    if (/iPhone|iPad|iPod/i.test(ua)) return 'ios';
    if (/Macintosh/i.test(ua) && window.navigator.maxTouchPoints > 1) return 'ios';
    if (/Android/i.test(ua)) return 'android';

    return null;
}

/** Safari vero e proprio, non Chrome o Firefox per iPhone che ne usano il motore. */
export function safariIos() {
    return !/CriOS|FxiOS|EdgiOS|OPiOS|GSA\//i.test(window.navigator.userAgent || '');
}

/** Mostra la finestra di installazione di Chrome. Vero se l'utente ha accettato. */
export async function installa() {
    const evento = richiestaInstallazione.value;

    if (!evento) return false;

    // L'evento vale una volta sola: dopo la risposta non si può riproporre.
    richiestaInstallazione.value = null;
    evento.prompt();

    const { outcome } = await evento.userChoice;

    return outcome === 'accepted';
}
