/**
 * Coordinate e distanze: quello che serve per mettere un cantiere su una mappa
 * e per sapere quanto lontano è il telefono che lo cerca.
 *
 * Tutto qui gira nel browser. La posizione del telefono non va mai al server:
 * la pagina «Sono in cantiere» la confronta con le coordinate dei cantieri che
 * ha già, e la dimentica.
 */

/** Raggio medio della Terra, in metri. */
const RAGGIO_TERRA = 6371008.8;

const radianti = (g) => (g * Math.PI) / 180;

/**
 * La distanza in metri fra due punti, con la formula dell'emisenoverso.
 * Su distanze da cantiere a cantiere l'errore della Terra sferica è di qualche
 * metro su cento chilometri: per mettere in ordine basta e avanza.
 */
export function distanza(a, b) {
    const dLat = radianti(b.lat - a.lat);
    const dLng = radianti(b.lng - a.lng);
    const h = Math.sin(dLat / 2) ** 2
        + Math.cos(radianti(a.lat)) * Math.cos(radianti(b.lat)) * Math.sin(dLng / 2) ** 2;

    return 2 * RAGGIO_TERRA * Math.asin(Math.min(1, Math.sqrt(h)));
}

/** «350 m», «1,2 km», «38 km»: come la si direbbe a voce. */
export function formattaDistanza(metri) {
    if (metri < 1000) {
        // Sotto i cento metri le decine bastano: il GPS non fa meglio.
        return `${Math.max(10, Math.round(metri / 10) * 10)} m`;
    }

    if (metri < 10000) {
        return `${(metri / 1000).toFixed(1).replace('.', ',')} km`;
    }

    return `${Math.round(metri / 1000)} km`;
}

/** Un numero scritto a mano, con la virgola o con il punto; null se non lo è. */
export function leggiNumero(testo) {
    const pulito = String(testo ?? '').trim().replace(',', '.');

    if (!/^[-+]?\d+(\.\d+)?$/.test(pulito)) {
        return null;
    }

    return Number(pulito);
}

export function coordinateValide(lat, lng) {
    return Number.isFinite(lat) && Number.isFinite(lng)
        && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180;
}

const NUMERO = '([-+]?\\d{1,3}(?:\\.\\d+)?)';

/**
 * Le due coordinate da un testo incollato, se ce le ha.
 *
 * Chi le prende da una mappa di solito copia l'una accanto all'altra
 * («45.4642, 9.1900») o il collegamento intero: si riconoscono quelli di
 * OpenStreetMap (`#map=17/45.46/9.19`, `?mlat=…&mlon=…`), di Google Maps
 * (`@45.46,9.19,17z`, `?q=45.46,9.19`) e i `geo:` dei telefoni. Torna null se
 * non trova una coppia sensata: un indirizzo scritto a parole non è una
 * coordinata, e indovinarlo vorrebbe dire mandarlo a un servizio esterno.
 */
export function leggiCoordinate(testo) {
    let t = String(testo ?? '').trim();

    if (!t) {
        return null;
    }

    try {
        t = decodeURIComponent(t);
    } catch {
        // Un % che non è una sequenza valida: si legge com'è.
    }

    const modelli = [
        new RegExp(`mlat=${NUMERO}.*?mlon=${NUMERO}`),
        new RegExp(`map=\\d+(?:\\.\\d+)?/${NUMERO}/${NUMERO}`),
        // Su Google il segnaposto vero sta in !3d…!4d…, la vista in @…: se c'è
        // il primo vale quello.
        new RegExp(`!3d${NUMERO}!4d${NUMERO}`),
        new RegExp(`@${NUMERO},${NUMERO}`),
        new RegExp(`[?&](?:q|query|ll|destination)=${NUMERO}\\s*,\\s*${NUMERO}`),
        new RegExp(`geo:${NUMERO},${NUMERO}`),
        // Le due da sole: separate da una virgola (e allora i decimali col
        // punto), da un punto e virgola o da spazi.
        new RegExp(`^${NUMERO}\\s*[,;]\\s*${NUMERO}$`),
        new RegExp(`^${NUMERO}\\s+${NUMERO}$`),
        // Con la virgola dei decimali, separate da spazio o punto e virgola.
        /^([-+]?\d{1,3},\d+)\s*[;\s]\s*([-+]?\d{1,3},\d+)$/,
    ];

    for (const modello of modelli) {
        const trovato = t.match(modello);

        if (trovato) {
            const lat = leggiNumero(trovato[1]);
            const lng = leggiNumero(trovato[2]);

            if (coordinateValide(lat, lng)) {
                return { lat, lng };
            }
        }
    }

    return null;
}

/**
 * La posizione del dispositivo, come promessa.
 *
 * Se non arriva, l'errore porta un messaggio da mostrare così com'è, e un
 * `motivo` per chi deve solo decidere se insistere: 'negata' (l'utente ha
 * detto di no, non si richiede), 'assente' (niente GPS o pagina non sicura),
 * 'non-trovata', 'tempo'.
 */
export function chiediPosizione({ precisa = true, attesa = 15000, vecchiaAl = 0 } = {}) {
    return new Promise((risolvi, rifiuta) => {
        const fallisci = (motivo, messaggio) => rifiuta(Object.assign(new Error(messaggio), { motivo }));

        if (!window.isSecureContext) {
            fallisci('assente', 'Il browser dà la posizione solo alle pagine aperte in https.');
            return;
        }

        if (!navigator.geolocation) {
            fallisci('assente', 'Questo browser non sa dire dove si trova.');
            return;
        }

        navigator.geolocation.getCurrentPosition(
            (p) => risolvi({
                lat: p.coords.latitude,
                lng: p.coords.longitude,
                precisione: p.coords.accuracy,
            }),
            (e) => {
                if (e.code === e.PERMISSION_DENIED) {
                    fallisci('negata', 'Il permesso di usare la posizione è negato: si riattiva dalle impostazioni del browser, alla voce di questo sito.');
                } else if (e.code === e.TIMEOUT) {
                    fallisci('tempo', 'La posizione non è arrivata in tempo: all\'aperto il GPS la trova prima.');
                } else {
                    fallisci('non-trovata', 'Il dispositivo non riesce a trovare la posizione: la localizzazione è accesa?');
                }
            },
            { enableHighAccuracy: precisa, timeout: attesa, maximumAge: vecchiaAl },
        );
    });
}

/**
 * Se il permesso è già stato negato. Serve a non chiederlo a ogni apertura
 * della pagina a chi ha già risposto di no: il browser non richiederebbe
 * comunque, ma si eviterebbe anche di aspettare una risposta che non viene.
 * Dove il browser non lo dice (Safari vecchi) si risponde false e si prova.
 */
export async function posizioneNegata() {
    try {
        const stato = await navigator.permissions?.query({ name: 'geolocation' });
        return stato?.state === 'denied';
    } catch {
        return false;
    }
}

/**
 * Lo stato del permesso di usare la posizione, e ogni suo cambiamento.
 *
 * `avvisa` riceve 'concessa', 'da-chiedere', 'negata', 'assente' (pagina non
 * sicura o browser senza geolocalizzazione) o 'ignota' — dove il browser non
 * lo dice, come i Safari prima della 16: lì si sa com'è solo chiedendo.
 *
 * Il permesso lo cambia l'utente fuori dalla pagina, nelle impostazioni del
 * browser; dove il browser lo annuncia (`change`) la pagina se ne accorge
 * senza ricaricarsi, ed è il caso normale di chi va a riattivarla e torna.
 *
 * @returns {Promise<() => void>} la funzione che smette di ascoltare
 */
export async function osservaPermessoPosizione(avvisa) {
    if (!window.isSecureContext || !navigator.geolocation) {
        avvisa('assente');
        return () => {};
    }

    const traduci = { granted: 'concessa', prompt: 'da-chiedere', denied: 'negata' };

    try {
        const stato = await navigator.permissions?.query({ name: 'geolocation' });

        if (!stato) {
            avvisa('ignota');
            return () => {};
        }

        const cambia = () => avvisa(traduci[stato.state] ?? 'ignota');
        cambia();
        stato.addEventListener('change', cambia);

        return () => stato.removeEventListener('change', cambia);
    } catch {
        avvisa('ignota');
        return () => {};
    }
}
