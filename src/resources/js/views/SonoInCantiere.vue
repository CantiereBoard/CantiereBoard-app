<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import MiniaturaCantiere from '../components/MiniaturaCantiere.vue';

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

/**
 * Prima l'ultimo scelto, poi gli altri nell'ordine del server: accesi prima
 * degli spenti, preferiti prima degli altri, per nome.
 */
const ordinati = computed(() => {
    const tutti = cantieri.value ?? [];
    const primo = tutti.find((c) => c.id === ultimo);

    return primo ? [primo, ...tutti.filter((c) => c !== primo)] : tutti;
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

    return ordinati.value.filter((c) => c.acceso || conSpenti.value || c.id === ultimo);
});

const spentiNascosti = computed(() => (
    !termine.value && !conSpenti.value
        ? ordinati.value.filter((c) => !c.acceso && c.id !== ultimo).length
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
});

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
                <span v-if="c.comune" class="luogo">{{ c.comune }}</span>
                <span v-if="figure(c).length || c.id === ultimo" class="bollini">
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
