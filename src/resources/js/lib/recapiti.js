/**
 * I recapiti come cose da usare, non da leggere: un numero si chiama, un
 * indirizzo si scrive.
 *
 * Qui stanno le tre domande che servono a disegnarli — su che dispositivo
 * siamo, come si scrive il numero per WhatsApp, e se quel numero un WhatsApp
 * può riceverlo — perché la risposta dev'essere la stessa in ogni punto del
 * portale.
 */

/** Il prefisso che si dà per scontato quando il numero non ne porta uno. */
const PREFISSO_PREDEFINITO = '39';

/**
 * Se siamo su un telefono.
 *
 * Due condizioni insieme, e nessuna delle due basta da sola: il puntatore
 * grossolano (un dito) e un nome di sistema da telefono. Un portatile con lo
 * schermo tattile ha il primo ma non è un telefono, e un emulatore ha il
 * secondo senza il primo.
 *
 * Serve a una cosa sola: decidere se mostrare «chiama». Un computer il
 * collegamento `tel:` lo apre lo stesso, ma lo passa a qualunque programma si
 * sia preso l'associazione — di solito Skype o Teams — e chi preme si ritrova
 * davanti una finestra che non aveva chiesto. Meglio non offrirlo.
 *
 * Si calcola una volta sola: il dispositivo non cambia mentre si lavora.
 */
export const suTelefono = (() => {
    if (typeof window === 'undefined' || typeof navigator === 'undefined') return false;

    const dito = window.matchMedia?.('(pointer: coarse)')?.matches ?? false;
    const sistema = /Android|iPhone|iPod|Windows Phone|IEMobile/i.test(navigator.userAgent ?? '');

    return dito && sistema;
})();

/**
 * Il numero ridotto alle sole cifre, con il prefisso internazionale.
 *
 * WhatsApp vuole il numero senza spazi, senza segni e **con il prefisso del
 * paese**: `+39 333 12 34 567` e `333-1234567` devono diventare la stessa
 * cosa, o il collegamento si apre su una chat vuota con scritto che il numero
 * non esiste.
 *
 * Senza prefisso si mette quello italiano. È un'assunzione, e si vede: questo
 * gestionale lavora su cantieri italiani, e i numeri in rubrica sono scritti
 * come li si detta al telefono — «333...», non «+39 333...». Chi scrive un
 * numero estero mette il prefisso, e allora si usa il suo.
 */
export function numeroPerWhatsapp(numero) {
    const grezzo = String(numero ?? '').trim();

    if (grezzo === '') return null;

    // `+` e `00` dicono la stessa cosa: segue il prefisso del paese.
    const internazionale = grezzo.startsWith('+') || grezzo.startsWith('00');
    const cifre = grezzo.replace(/\D/g, '').replace(/^00/, '');

    if (cifre === '') return null;

    return internazionale ? cifre : `${PREFISSO_PREDEFINITO}${cifre}`;
}

/**
 * Se a quel numero ha senso mandare un WhatsApp.
 *
 * In Italia i cellulari cominciano per 3 e hanno nove o dieci cifre dopo il
 * prefisso; un fisso comincia per 0. Mandare un WhatsApp a un fisso apre una
 * chat che non riceverà mai niente, e l'icona avrebbe promesso una cosa falsa.
 *
 * Fuori dall'Italia non si indovina: il prefisso lo ha scritto chi conosce il
 * numero, e l'icona si mostra.
 */
export function puoRicevereWhatsapp(numero) {
    const completo = numeroPerWhatsapp(numero);

    if (completo === null) return false;

    if (! completo.startsWith(PREFISSO_PREDEFINITO)) return true;

    const nazionale = completo.slice(PREFISSO_PREDEFINITO.length);

    return /^3\d{8,9}$/.test(nazionale);
}

/**
 * L'indirizzo a cui mandare il messaggio.
 *
 * Sul telefono `wa.me` apre l'applicazione; sul computer si va diretti a
 * WhatsApp Web, che è dove la conversazione si scrive con la tastiera. `wa.me`
 * su un computer funziona, ma passa da una pagina di mezzo che chiede se
 * aprire l'applicazione — un clic in più ogni volta.
 */
export function linkWhatsapp(numero) {
    const completo = numeroPerWhatsapp(numero);

    if (completo === null) return null;

    return suTelefono
        ? `https://wa.me/${completo}`
        : `https://web.whatsapp.com/send?phone=${completo}`;
}

/** Il numero come lo vuole `tel:`: niente spazi, il resto com'è scritto. */
export function linkChiamata(numero) {
    const pulito = String(numero ?? '').replace(/[\s.()-]/g, '');

    return pulito === '' ? null : `tel:${pulito}`;
}

/** Un indirizzo email buono abbastanza da metterci un collegamento sopra. */
export function sembraEmail(valore) {
    const testo = String(valore ?? '').trim();

    return testo.includes('@') && !/\s/.test(testo);
}
