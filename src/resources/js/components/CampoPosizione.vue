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
 *   dall'ufficio.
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

const TESSERE = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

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

let L = null;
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
        // Leaflet si scarica solo qui: chi non apre la mappa non lo paga.
        if (!L) {
            const [modulo] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.css')]);
            L = modulo.default ?? modulo;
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

    mappa = L.map(contenitore.value, { zoomControl: true })
        .setView(inizio ? [inizio.lat, inizio.lng] : [ITALIA.lat, ITALIA.lng], inizio ? 18 : ITALIA.zoom);

    L.tileLayer(TESSERE, {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
    }).addTo(mappa);

    mappa.on('click', (e) => {
        imposta(e.latlng.lat, e.latlng.lng);
        messaggio.value = 'Punto messo sulla mappa: trascinalo per spostarlo.';
    });

    aggiornaSegnaposto(false);

    // Dentro una finestra che si è appena aperta Leaflet misura il
    // contenitore prima che abbia la sua grandezza: senza, metà mappa resta
    // grigia.
    setTimeout(() => mappa?.invalidateSize(), 50);
}

function chiudiMappa() {
    mappa?.remove();
    mappa = null;
    segnaposto = null;
    mappaAperta.value = false;
}

/**
 * Il segnaposto segue le caselle. È un'icona disegnata in CSS e non
 * l'immagine di Leaflet, che dentro un bundle perde la strada dei suoi file.
 */
function aggiornaSegnaposto(centra) {
    if (!mappa || !L) return;

    const p = punto.value;

    if (!p) {
        segnaposto?.remove();
        segnaposto = null;
        return;
    }

    if (!segnaposto) {
        segnaposto = L.marker([p.lat, p.lng], {
            draggable: true,
            keyboard: false,
            icon: L.divIcon({ className: 'segnaposto-cantiere', html: '<span></span>', iconSize: [28, 28], iconAnchor: [14, 28] }),
        }).addTo(mappa);

        segnaposto.on('dragend', () => {
            const q = segnaposto.getLatLng();
            imposta(q.lat, q.lng);
        });
    } else {
        segnaposto.setLatLng([p.lat, p.lng]);
    }

    if (centra) mappa.setView([p.lat, p.lng], Math.max(mappa.getZoom(), 17));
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

/* Il segnaposto: una goccia disegnata in CSS, con la punta sul punto. */
.mappa :deep(.segnaposto-cantiere span) {
    display: block;
    width: 22px;
    height: 22px;
    margin: 0 3px;
    background: var(--primary, #1f6feb);
    border: 3px solid #fff;
    border-radius: 50% 50% 50% 0;
    transform: rotate(-45deg);
    box-shadow: 0 1px 4px rgba(0, 0, 0, .4);
}

.mappa :deep(.segnaposto-cantiere) { background: none; border: 0; }

@media (max-width: 400px) {
    .coordinate { grid-template-columns: 1fr; }
}
</style>
