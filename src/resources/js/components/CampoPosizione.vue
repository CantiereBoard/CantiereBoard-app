<script setup>
import { ref, watch, nextTick, onBeforeUnmount, computed } from 'vue';
import { chiediPosizione, coordinateValide, formattaDistanza, leggiCoordinate, leggiNumero } from '../lib/posizione';

/**
 * Dove sta il cantiere: latitudine e longitudine, in tre modi.
 *
 * - **Usa la mia posizione**: chi è sul posto preme e ha finito. È il modo più
 *   preciso, perché lo dà il GPS del telefono davanti al cancello.
 * - **A mano**: le due coordinate scritte o incollate. Si può incollare anche
 *   la coppia intera in una casella sola, o il collegamento di una mappa:
 *   vedi `leggiCoordinate()`.
 * - **Sulla mappa**: un tocco sulla mappa di OpenStreetMap mette il
 *   segnaposto, che poi si trascina dove serve. È il modo di chi lo fa
 *   dall'ufficio. La disegna MapLibre, con le tessere raster di
 *   OpenStreetMap come unica sorgente: niente stile vettoriale da un
 *   fornitore esterno, niente chiave, niente caratteri da scaricare.
 *
 * La mappa si carica solo quando la si apre: è l'unico momento in cui il
 * browser chiede qualcosa a un sito che non è il nostro (le tessere di
 * openstreetmap.org), e chi non la apre non lo contatta mai. Per lo stesso
 * motivo non c'è la ricerca per indirizzo: vorrebbe dire mandare l'indirizzo
 * del cantiere a un servizio esterno.
 *
 * I due valori viaggiano come numeri (v-model:latitudine, v-model:longitudine);
 * una casella scritta male passa così com'è, e ci pensa il server a dire cosa
 * non va, invece di sparire senza avviso al salvataggio.
 */
const props = defineProps({
    latitudine: { type: [Number, String], default: null },
    longitudine: { type: [Number, String], default: null },
});

const emit = defineEmits(['update:latitudine', 'update:longitudine']);

// Lo stile della mappa: una sola sorgente, le tessere di OpenStreetMap.
const STILE = {
    version: 8,
    sources: {
        osm: {
            type: 'raster',
            tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
            tileSize: 256,
            maxzoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
        },
    },
    layers: [{ id: 'osm', type: 'raster', source: 'osm' }],
};

/**
 * Le tessere partono con l'origine del sito nel Referer.
 *
 * La politica d'uso di tile.openstreetmap.org la pretende dalle applicazioni
 * web, e senza risponde 403 con un'immagine «Access blocked» al posto della
 * mappa. La pagina invece dichiara `no-referrer` (vedi app.blade.php, per il
 * token dei link pubblici che sta nell'indirizzo), e i lavoratori di MapLibre
 * prendono la politica dall'intestazione con cui arriva il loro file, che
 * dipende da cosa ci mette davanti il proxy: in produzione le tessere
 * partivano senza Referer. `strict-origin` manda solo lo schema e il dominio,
 * mai il percorso, quindi un token nell'indirizzo resta dov'è; e vale solo per
 * queste richieste, non per il resto della pagina.
 */
function richiestaTessera(url) {
    return url.startsWith('https://tile.openstreetmap.org/')
        ? { url, referrerPolicy: 'strict-origin' }
        : { url };
}

// Il centro d'Italia, per la mappa aperta su un cantiere che un punto non ce
// l'ha ancora.
const ITALIA = { lat: 42.5, lng: 12.5, zoom: 6 };

const testoLat = ref(scrivi(props.latitudine));
const testoLng = ref(scrivi(props.longitudine));

const cercando = ref(false);
const messaggio = ref('');
const errore = ref('');

const mappaAperta = ref(false);
const caricandoMappa = ref(false);
const contenitore = ref(null);

let maplibregl = null;
let mappa = null;
let segnaposto = null;

function scrivi(valore) {
    return valore === null || valore === undefined || valore === '' ? '' : String(valore);
}

/** I due numeri attuali, se fanno un punto. */
const punto = computed(() => {
    const lat = leggiNumero(testoLat.value);
    const lng = leggiNumero(testoLng.value);

    return coordinateValide(lat, lng) ? { lat, lng } : null;
});

const geolocalizzazione = typeof navigator !== 'undefined' && !!navigator.geolocation && window.isSecureContext;

const vuoto = computed(() => !testoLat.value && !testoLng.value);

/** Cosa non va in quello che è scritto, detto subito e non al salvataggio. */
const nonValido = computed(() => {
    const lat = testoLat.value.trim();
    const lng = testoLng.value.trim();

    if (!lat && !lng) return '';
    if (!lat || !lng) return 'Servono tutte e due le coordinate.';

    const nLat = leggiNumero(lat);
    const nLng = leggiNumero(lng);

    if (nLat === null || nLng === null) return 'Le coordinate vanno in gradi decimali, per esempio 45.4642.';
    if (Math.abs(nLat) > 90) return 'La latitudine va da -90 a 90 gradi.';
    if (Math.abs(nLng) > 180) return 'La longitudine va da -180 a 180 gradi.';

    return '';
});

const collegamentoOsm = computed(() => (punto.value
    ? `https://www.openstreetmap.org/?mlat=${punto.value.lat}&mlon=${punto.value.lng}#map=18/${punto.value.lat}/${punto.value.lng}`
    : null));

// Dal genitore verso le caselle: quando il modulo viene riempito da fuori.
watch(() => props.latitudine, (v) => {
    if (leggiNumero(testoLat.value) !== (v === null ? null : Number(v))) testoLat.value = scrivi(v);
});
watch(() => props.longitudine, (v) => {
    if (leggiNumero(testoLng.value) !== (v === null ? null : Number(v))) testoLng.value = scrivi(v);
});

function valore(testo) {
    if (!testo.trim()) return null;
    const numero = leggiNumero(testo);
    return numero === null ? testo : numero;
}

function emetti() {
    emit('update:latitudine', valore(testoLat.value));
    emit('update:longitudine', valore(testoLng.value));
    aggiornaSegnaposto(false);
}

/** Sette decimali, come le tiene il database: il centimetro. */
function imposta(lat, lng) {
    testoLat.value = String(Number(lat.toFixed(7)));
    testoLng.value = String(Number(lng.toFixed(7)));
    emetti();
}

/**
 * Una casella scritta a mano. Se dentro c'è la coppia intera — incollata da
 * una mappa — si divide fra le due caselle.
 */
function scritto(quale, evento) {
    const testo = evento.target.value;
    const coppia = /[\s,;/@=:]/.test(testo.trim()) ? leggiCoordinate(testo) : null;

    errore.value = '';
    messaggio.value = '';

    if (coppia) {
        imposta(coppia.lat, coppia.lng);
        messaggio.value = 'Coordinate lette dal testo incollato.';
        return;
    }

    if (quale === 'lat') testoLat.value = testo;
    else testoLng.value = testo;

    emetti();
}

async function usaPosizione() {
    cercando.value = true;
    errore.value = '';
    messaggio.value = '';

    try {
        const p = await chiediPosizione({ precisa: true, attesa: 20000, vecchiaAl: 0 });
        imposta(p.lat, p.lng);

        const precisione = formattaDistanza(p.precisione);

        // Da un computer la posizione la stima la rete, e può sbagliare di
        // chilometri: meglio dirlo che lasciarla passare per buona.
        messaggio.value = p.precisione > 150
            ? `Posizione presa, ma poco precisa (±${precisione}): controllala sulla mappa.`
            : `Posizione presa, precisione ±${precisione}.`;

        if (mappaAperta.value) aggiornaSegnaposto(true);
    } catch (e) {
        errore.value = e.message;
    } finally {
        cercando.value = false;
    }
}

function togli() {
    if (!confirm('Togliere la posizione?')) return;
    testoLat.value = '';
    testoLng.value = '';
    messaggio.value = '';
    errore.value = '';
    emetti();
}

async function apriMappa() {
    if (mappaAperta.value) {
        chiudiMappa();
        return;
    }

    mappaAperta.value = true;
    caricandoMappa.value = true;
    errore.value = '';

    try {
        // MapLibre si scarica solo qui: chi non apre la mappa non lo paga.
        if (!maplibregl) {
            const [modulo, lavoratore] = await Promise.all([
                import('maplibre-gl'),
                // MapLibre cerca il suo lavoratore accanto a sé, col nome che
                // ha nel pacchetto: dentro la build quel file non c'è, e senza
                // dirgli dove sta i lavoratori non partono. `?worker&url` e non
                // `?url` per la stessa ragione di MotorePdf: il file esce come
                // `.js` e non `.mjs`, che nginx servirebbe con un tipo che il
                // browser rifiuta per un lavoratore.
                import('maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url'),
                import('maplibre-gl/dist/maplibre-gl.css'),
            ]);
            maplibregl = modulo.default ?? modulo;
            maplibregl.setWorkerUrl(lavoratore.default);
        }
    } catch {
        errore.value = 'Non riesco a caricare la mappa: riprova fra poco.';
        mappaAperta.value = false;
        return;
    } finally {
        caricandoMappa.value = false;
    }

    await nextTick();

    if (!contenitore.value || mappa) return;

    const inizio = punto.value;

    try {
        mappa = new maplibregl.Map({
            container: contenitore.value,
            style: STILE,
            center: inizio ? [inizio.lng, inizio.lat] : [ITALIA.lng, ITALIA.lat],
            zoom: inizio ? 18 : ITALIA.zoom,
            maxZoom: 19,
            // Una mappa per mettere un punto, non per guardare il paesaggio:
            // senza rotazione il nord resta in alto, e un dito non la gira
            // per sbaglio mentre trascina il segnaposto.
            dragRotate: false,
            pitchWithRotate: false,
            touchPitch: false,
            attributionControl: { compact: true },
            transformRequest: richiestaTessera,
        });
    } catch {
        // MapLibre disegna con WebGL: su un browser che non ce l'ha la mappa
        // non c'è, ma le coordinate a mano e il GPS funzionano lo stesso.
        errore.value = 'Questo browser non riesce a disegnare la mappa: inserisci le coordinate a mano o con la tua posizione.';
        chiudiMappa();
        return;
    }

    mappa.touchZoomRotate.disableRotation();
    mappa.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-left');

    mappa.on('click', (e) => {
        imposta(e.lngLat.lat, e.lngLat.lng);
        messaggio.value = 'Punto messo sulla mappa: trascinalo per spostarlo.';
    });

    aggiornaSegnaposto(false);
}

function chiudiMappa() {
    segnaposto?.remove();
    mappa?.remove();
    mappa = null;
    segnaposto = null;
    mappaAperta.value = false;
}

/** Il segnaposto segue le caselle, e trascinato le aggiorna. */
function aggiornaSegnaposto(centra) {
    if (!mappa || !maplibregl) return;

    const p = punto.value;

    if (!p) {
        segnaposto?.remove();
        segnaposto = null;
        return;
    }

    if (!segnaposto) {
        const colore = getComputedStyle(document.documentElement).getPropertyValue('--primary').trim() || '#1f6feb';

        segnaposto = new maplibregl.Marker({ draggable: true, color: colore })
            .setLngLat([p.lng, p.lat])
            .addTo(mappa);

        segnaposto.on('dragend', () => {
            const q = segnaposto.getLngLat();
            imposta(q.lat, q.lng);
        });
    } else {
        segnaposto.setLngLat([p.lng, p.lat]);
    }

    // Un punto scritto a mano può cadere fuori da quello che si sta
    // guardando: la mappa lo raggiunge, o il segnaposto sarebbe da cercare.
    if (centra) {
        mappa.jumpTo({ center: [p.lng, p.lat], zoom: Math.max(mappa.getZoom(), 17) });
    } else if (!mappa.getBounds().contains([p.lng, p.lat])) {
        mappa.jumpTo({ center: [p.lng, p.lat] });
    }
}

onBeforeUnmount(chiudiMappa);
</script>

<template>
    <div class="campo-posizione">
        <label>Posizione del cantiere</label>
        <div class="coordinate">
            <input :value="testoLat" inputmode="decimal" placeholder="Latitudine, es. 45.4642" aria-label="Latitudine"
                   @input="scritto('lat', $event)" />
            <input :value="testoLng" inputmode="decimal" placeholder="Longitudine, es. 9.1900" aria-label="Longitudine"
                   @input="scritto('lng', $event)" />
        </div>
        <div class="azioni">
            <button v-if="geolocalizzazione" type="button" class="btn small" :disabled="cercando" @click="usaPosizione">
                {{ cercando ? 'Cerco la posizione…' : '📍 Usa la mia posizione' }}
            </button>
            <button type="button" class="btn small" @click="apriMappa">
                {{ mappaAperta ? 'Chiudi la mappa' : '🗺️ Indica sulla mappa' }}
            </button>
            <a v-if="collegamentoOsm && !mappaAperta" :href="collegamentoOsm" target="_blank" rel="noopener" class="small">Vedi su OpenStreetMap</a>
            <button v-if="!vuoto" type="button" class="btn small link" @click="togli">Togli</button>
        </div>
        <small v-if="errore" class="error">{{ errore }}</small>
        <small v-else-if="nonValido" class="error">{{ nonValido }}</small>
        <small v-else-if="messaggio" class="muted">{{ messaggio }}</small>
        <small v-else class="muted">
            Serve a «Sono in cantiere» per mettere in cima il cantiere più vicino. Puoi incollare le due
            coordinate insieme o il collegamento di una mappa.
        </small>
        <div v-if="mappaAperta" class="contenitore-mappa">
            <p v-if="caricandoMappa" class="muted">Carico la mappa…</p>
            <div ref="contenitore" class="mappa"></div>
            <small class="muted">Tocca la mappa per mettere il punto, poi trascinalo per aggiustarlo.</small>
        </div>
    </div>
</template>

<style scoped>
.campo-posizione { margin-bottom: 12px; }

.coordinate { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }

.azioni { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 6px 0 4px; }

.azioni .link { background: none; border: 0; color: var(--primary); padding: 0 4px; }

.campo-posizione small { display: block; }

.contenitore-mappa { margin-top: 8px; }

.mappa {
    height: 320px;
    border: 1px solid var(--border);
    border-radius: 8px;
    margin-bottom: 4px;
}

@media (max-width: 400px) {
    .coordinate { grid-template-columns: 1fr; }
}
</style>
