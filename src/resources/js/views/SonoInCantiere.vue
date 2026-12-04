<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import MiniaturaCantiere from '../components/MiniaturaCantiere.vue';
import BadgePosizione from '../components/BadgePosizione.vue';
import { sistemaMobile } from '../lib/installazione';
import { chiediPosizione, distanza, formattaDistanza, posizioneNegata } from '../lib/posizione';

/**
 * «Sono in cantiere»: in che cantiere sei?
 *
 * Si apre col telefono davanti al cancello, spesso con una mano sola, e deve
 * chiudersi con un tocco: per questo è una griglia di riquadri grandi con la
 * foto del cantiere — si riconosce prima di leggerne il nome — e non un elenco
 * da scorrere o una tendina da aprire.
 *
 * L'ultimo cantiere scelto va in cima: chi ci torna domani ci torna nello
 * stesso, ed è il riquadro che il pollice trova senza cercare.
 *
 * **Con la posizione del telefono** l'ordine diventa quello della distanza,
 * se i cantieri hanno le coordinate: il cantiere entro `VICINO` metri va primo
 * (ci sei davanti), gli altri accesi dal più vicino al più lontano, quelli
 * senza coordinate dopo di loro nell'ordine di sempre, gli spenti in fondo.
 * Se la posizione non c'è — GPS spento, permesso negato, nessuna risposta in
 * tempo — non cambia niente e vale l'ordine con l'ultimo in cima. La posizione
 * resta nel telefono: il conto si fa qui, e il server non la vede.
 */
const router = useRouter();

const CHIAVE_ULTIMO = 'cb.in-cantiere.ultimo';

const cantieri = ref(null);
const errore = ref('');
const cerca = ref('');
const conSpenti = ref(false);

function leggiUltimo() {
    try {
        return Number(localStorage.getItem(CHIAVE_ULTIMO)) || null;
    } catch {
        return null;
    }
}

const ultimo = leggiUltimo();

// Entro questa distanza si è al cantiere, non dalle parti: è la misura di un
// cantiere grande più l'errore del GPS in mezzo alle case.
const VICINO = 300;

// Oltre questa incertezza la posizione viene dalla rete e non dal GPS: per
// mettere in fila i cantieri va ancora bene, per dire «sei qui» no.
const PRECISIONE_PER_QUI = 1000;

const posizione = ref(null);
const cercandoPosizione = ref(false);

// Il bollino della posizione si mostra sul telefono, che è dove questa pagina
// si apre davanti al cancello e dove la posizione cambia l'ordine. Sul
// computer dell'ufficio la distanza dal cantiere non dice niente.
const suTelefono = sistemaMobile() !== null || !!window.matchMedia?.('(max-width: 768px)').matches;

/** Quanto dista ogni cantiere che ha le coordinate, per id. */
const distanze = computed(() => {
    const mappa = new Map();

    if (!posizione.value) return mappa;

    for (const c of cantieri.value ?? []) {
        if (c.latitudine !== null && c.latitudine !== undefined && c.longitudine !== null && c.longitudine !== undefined) {
            mappa.set(c.id, distanza(posizione.value, { lat: Number(c.latitudine), lng: Number(c.longitudine) }));
        }
    }

    return mappa;
});

const perDistanza = computed(() => distanze.value.size > 0);

/** Il cantiere davanti a cui si è, se ce n'è uno. */
const qui = computed(() => {
    if (!perDistanza.value || posizione.value.precisione > PRECISIONE_PER_QUI) return null;

    let migliore = null;

    for (const [id, metri] of distanze.value) {
        if (metri <= VICINO && (migliore === null || metri < migliore.metri)) {
            migliore = { id, metri };
        }
    }

    return migliore?.id ?? null;
});

/**
 * Senza posizione: prima l'ultimo scelto, poi gli altri nell'ordine del
 * server — accesi prima degli spenti, preferiti prima degli altri, per nome.
 *
 * Con la posizione: prima quello in cui si è, poi gli accesi per distanza e
 * gli spenti per distanza. Chi non ha coordinate sta dopo quelli che le hanno,
 * nell'ordine del server: `sort` in JavaScript è stabile.
 */
const ordinati = computed(() => {
    const tutti = cantieri.value ?? [];

    if (!perDistanza.value) {
        const primo = tutti.find((c) => c.id === ultimo);

        return primo ? [primo, ...tutti.filter((c) => c !== primo)] : tutti;
    }

    const lontano = (c) => distanze.value.get(c.id) ?? Infinity;
    const ordina = (elenco) => [...elenco].sort((a, b) => lontano(a) - lontano(b));
    const primo = tutti.find((c) => c.id === qui.value);
    const resto = tutti.filter((c) => c !== primo);

    return [
        ...(primo ? [primo] : []),
        ...ordina(resto.filter((c) => c.acceso)),
        ...ordina(resto.filter((c) => !c.acceso)),
    ];
});

const termine = computed(() => cerca.value.trim().toLowerCase());

/**
 * Quelli da mostrare. Gli spenti sulla dashboard stanno dietro un pulsante:
 * sono i cantieri fermi, e in mezzo agli altri allungherebbero la griglia
 * proprio di quello che non si cerca. Cercando per nome invece si trovano
 * tutti — chi scrive il nome sa già quale vuole.
 */
const mostrati = computed(() => {
    if (termine.value) {
        return ordinati.value.filter((c) => [c.nome, c.comune, c.indirizzo]
            .some((t) => (t ?? '').toLowerCase().includes(termine.value)));
    }

    // Uno spento in cui si è adesso si mostra lo stesso: è quello che si cerca.
    return ordinati.value.filter((c) => c.acceso || conSpenti.value || c.id === ultimo || c.id === qui.value);
});

const spentiNascosti = computed(() => (
    !termine.value && !conSpenti.value
        ? ordinati.value.filter((c) => !c.acceso && c.id !== ultimo && c.id !== qui.value).length
        : 0
));

// Il campo di ricerca serve solo quando i riquadri non stanno in uno schermo.
const conRicerca = computed(() => (cantieri.value?.length ?? 0) > 8);

onMounted(async () => {
    try {
        cantieri.value = (await api.get('/in-cantiere')).data;
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a leggere i cantieri.';
        cantieri.value = [];
    }

    cercaPosizione();
});

/**
 * La posizione si chiede solo se serve — almeno un cantiere con le
 * coordinate — e non a chi l'ha già negata. Se non arriva si resta
 * nell'ordine di sempre, senza messaggi: la pagina funziona anche così.
 */
async function cercaPosizione() {
    const conCoordinate = (cantieri.value ?? []).some((c) => c.latitudine !== null && c.latitudine !== undefined);

    if (!conCoordinate || await posizioneNegata()) return;

    cercandoPosizione.value = true;

    try {
        // Una posizione di un minuto fa va bene: in un minuto non si cambia
        // cantiere, e arriva subito invece di far aspettare il GPS.
        posizione.value = await chiediPosizione({ precisa: true, attesa: 10000, vecchiaAl: 60000 });
    } catch {
        posizione.value = null;
    } finally {
        cercandoPosizione.value = false;
    }
}

function distanzaDi(c) {
    const metri = distanze.value.get(c.id);
    return metri === undefined ? '' : formattaDistanza(metri);
}

function scegli(cantiere) {
    try {
        localStorage.setItem(CHIAVE_ULTIMO, String(cantiere.id));
    } catch {
        // Senza memoria del browser si sceglie lo stesso: domani non sarà in cima.
    }

    router.push({ name: 'in-cantiere-cantiere', params: { id: cantiere.id } });
}

/** La figura che si ricopre su quel cantiere, per il bollino del riquadro. */
function figure(c) {
    return [c.diretto ? 'DL' : null, c.coordinato ? 'CSE' : null].filter(Boolean);
}
</script>

<template>
    <div class="sono-in-cantiere">
        <h1>📍 In che cantiere sei?</h1>
        <BadgePosizione v-if="suTelefono" @posizione="(p) => (posizione = p)" />
        <p v-if="cercandoPosizione" class="muted stato-posizione">Cerco dove sei…</p>
        <p v-else-if="perDistanza" class="muted stato-posizione">
            In ordine di distanza da dove sei (±{{ formattaDistanza(posizione.precisione) }}).
        </p>

        <input v-if="conRicerca" v-model="cerca" type="search" class="cerca"
               placeholder="Cerca per nome o comune…" aria-label="Cerca un cantiere" />

        <!-- Subito sotto la ricerca e ben visibile: in fondo alla griglia, sul
             telefono, finiva sotto il pollice di nessuno. -->
        <button v-if="spentiNascosti" type="button" class="btn altri" @click="conSpenti = true">
            Mostra anche {{ spentiNascosti === 1 ? 'il cantiere spento' : `i ${spentiNascosti} cantieri spenti` }}
            sulla dashboard
        </button>

        <p v-if="errore" class="error">{{ errore }}</p>
        <p v-if="cantieri === null" class="muted">Carico i cantieri…</p>
        <p v-else-if="!cantieri.length && !errore" class="muted">
            Non hai cantieri in esecuzione. Quelli in progettazione, chiusi o archiviati non compaiono qui.
        </p>
        <p v-else-if="!mostrati.length" class="muted">Nessun cantiere corrisponde alla ricerca.</p>

        <div class="riquadri">
            <button v-for="c in mostrati" :key="c.id" type="button" class="riquadro"
                    :class="{ spento: !c.acceso }" @click="scegli(c)">
                <MiniaturaCantiere :cantiere-id="c.id" :versione="c.foto_versione" :nome="c.nome" :dimensione="160" />
                <span class="nome">{{ c.nome }}</span>
                <span v-if="c.comune || distanzaDi(c)" class="luogo">
                    {{ [c.comune, distanzaDi(c)].filter(Boolean).join(' · ') }}
                </span>
                <span v-if="figure(c).length || c.id === ultimo || c.id === qui" class="bollini">
                    <span v-if="c.id === qui" class="bollino qui">sei qui</span>
                    <span v-if="c.id === ultimo" class="bollino ultimo">ultimo</span>
                    <span v-for="f in figure(c)" :key="f" class="bollino">{{ f }}</span>
                </span>
            </button>
        </div>
    </div>
</template>

<style scoped>
.sono-in-cantiere h1 { margin-top: 0; }

.cerca { width: 100%; max-width: 420px; margin-bottom: 14px; font-size: 1rem; padding: 10px 12px; }

/* Due colonne anche sul telefono più stretto: con una sola, cinque cantieri
   sono già da scorrere. */
.riquadri {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 12px;
}

@media (max-width: 400px) {
    .riquadri { grid-template-columns: 1fr 1fr; gap: 10px; }
}

.riquadro {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 4px;
    padding: 8px 8px 10px;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 12px;
    text-align: left;
    cursor: pointer;
    color: inherit;
    font: inherit;
    min-width: 0;
}

.riquadro:hover { border-color: var(--primary); }
.riquadro:active { transform: scale(.98); }

/* La foto prende tutta la larghezza del riquadro: la dimensione passata alla
   miniatura vale solo per l'iniziale di chi una foto non ce l'ha. */
.riquadro :deep(.miniatura) {
    width: 100% !important;
    height: auto !important;
    aspect-ratio: 4 / 3;
}

.nome {
    font-weight: 700;
    line-height: 1.25;
    overflow-wrap: anywhere;
    margin-top: 4px;
}

.luogo { font-size: .85rem; color: #6b7785; }

.bollini { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 2px; }

.bollino {
    font-size: .72rem;
    font-weight: 700;
    padding: 1px 7px;
    border-radius: 999px;
    background: var(--primary);
    color: #fff;
}

.bollino.ultimo { background: #e8edf3; color: #44505d; }

.bollino.qui { background: #1f8f4e; }

.stato-posizione { margin: -6px 0 12px; font-size: .9rem; }

.riquadro.spento { opacity: .7; }

.altri {
    display: block;
    width: 100%;
    max-width: 420px;
    margin: 0 0 14px;
    padding: 10px 12px;
    font-size: 1rem;
    font-weight: 700;
}
</style>
