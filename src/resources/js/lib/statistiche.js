/**
 * Le statistiche di visita con Umami, quando l'installazione le ha accese.
 *
 * I dati arrivano da un <meta name="cb-statistiche"> che la pagina mette solo
 * se config/statistiche.php ha script e id del sito: senza, qui non succede
 * niente, e nessuna richiesta parte verso Umami.
 *
 * ## Il filtro, prima dello script
 *
 * Umami registra l'indirizzo di ogni pagina vista. Alcuni indirizzi sono
 * chiavi: `/pub/<token>` apre a chiunque la pagina pubblica di un cantiere, e
 * `/imposta-password?token=…` reimposta una password. Non devono finire in un
 * altro database, nemmeno nel nostro.
 *
 * - le query string non partono proprio (`data-exclude-search`);
 * - i token dei percorsi pubblici diventano `…`, nella funzione che Umami
 *   chiama prima di ogni invio (`data-before-send`).
 *
 * La funzione deve esistere prima che lo script la cerchi, ed è per questo che
 * lo script lo aggiunge questo file e non la pagina.
 *
 * `data-do-not-track`: chi ha chiesto al browser di non essere tracciato non
 * viene contato. Umami non salva niente nel browser, quindi non c'è da dirlo
 * nell'elenco della pagina dei cookie.
 */

const PERCORSI_CON_TOKEN = [
    [/^\/pub\/gantt\/[^/?#]+/, '/pub/gantt/…'],
    [/^\/pub\/(?!gantt\/)[^/?#]+/, '/pub/…'],
];

export function ripulisciIndirizzo(indirizzo) {
    if (typeof indirizzo !== 'string') return indirizzo;

    let percorso = indirizzo;
    let origine = '';

    // Umami manda il percorso; per sicurezza si accetta anche l'indirizzo intero.
    const assoluto = indirizzo.match(/^(https?:\/\/[^/]+)(.*)$/);
    if (assoluto) {
        [, origine, percorso] = assoluto;
    }

    percorso = percorso.split(/[?#]/)[0];
    for (const [schema, sostituto] of PERCORSI_CON_TOKEN) {
        percorso = percorso.replace(schema, sostituto);
    }

    return origine + percorso;
}

function filtro(tipo, dati) {
    if (dati && typeof dati === 'object') {
        if ('url' in dati) dati.url = ripulisciIndirizzo(dati.url);
        if ('referrer' in dati && typeof dati.referrer === 'string' && dati.referrer.startsWith(location.origin)) {
            dati.referrer = ripulisciIndirizzo(dati.referrer);
        }
    }
    return dati;
}

export function avviaStatistiche() {
    const meta = document.querySelector('meta[name="cb-statistiche"]');
    const script = meta?.dataset.script;
    const sito = meta?.dataset.sito;

    if (!script || !sito) return;

    window.cbFiltroStatistiche = filtro;

    const tag = document.createElement('script');
    tag.defer = true;
    tag.src = script;
    tag.dataset.websiteId = sito;
    tag.dataset.beforeSend = 'cbFiltroStatistiche';
    tag.dataset.excludeSearch = 'true';
    tag.dataset.excludeHash = 'true';
    tag.dataset.doNotTrack = 'true';
    document.head.appendChild(tag);
}
