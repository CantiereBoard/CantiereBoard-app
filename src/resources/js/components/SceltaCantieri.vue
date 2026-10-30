<script setup>
import { ref, computed, watch, onBeforeUnmount, nextTick } from 'vue';

/**
 * Quali cantieri tenere su una pagina: la dashboard, il kanban.
 *
 * Chiusa è un pulsante solo — «Cantieri · 8 di 10» — invece della fila di
 * pastiglie che c'era prima: con venti cantieri quella fila occupava mezza
 * schermata sopra a quello che si era venuti a leggere. Aperta è un pannello
 * con un interruttore per cantiere, i preferiti in cima, la ricerca quando
 * l'elenco è lungo e le scorciatoie per tornare a vederli tutti o solo i
 * preferiti.
 *
 * Il componente non salva niente: dice a chi lo ospita quali sono gli spenti
 * (`cambia`), e la pagina li salva nella preferenza che è sua — la dashboard e
 * il kanban hanno due elenchi separati.
 */
const props = defineProps({
    // [{ id, nome, acceso, preferito?, aperte? }]
    cantieri: { type: Array, required: true },
    // Dove si applica la scelta, per le parole: «in dashboard», «sul kanban».
    dove: { type: String, required: true },
    // Cosa conta `aperte`, se arriva: «voci aperte».
    contaCosa: { type: String, default: '' },
});

const emit = defineEmits(['cambia']);

const aperto = ref(false);
const cerca = ref('');
const radice = ref(null);
const campoCerca = ref(null);

const accesi = computed(() => props.cantieri.filter((c) => c.acceso));
const spenti = computed(() => props.cantieri.filter((c) => !c.acceso));
const conPreferiti = computed(() => props.cantieri.some((c) => c.preferito));

/** I nomi dei nascosti, per dirli anche a pannello chiuso: è quello che si dimentica. */
const riassuntoSpenti = computed(() => {
    const nomi = spenti.value.map((c) => c.nome);
    if (nomi.length <= 2) return nomi.join(', ');

    return `${nomi.slice(0, 2).join(', ')} e altri ${nomi.length - 2}`;
});

const filtrati = computed(() => {
    const testo = cerca.value.trim().toLowerCase();

    return testo ? props.cantieri.filter((c) => c.nome.toLowerCase().includes(testo)) : props.cantieri;
});

/** Preferiti prima, poi gli altri: sono quelli su cui si torna ogni giorno. */
const gruppi = computed(() => {
    const preferiti = filtrati.value.filter((c) => c.preferito);
    const altri = filtrati.value.filter((c) => !c.preferito);

    if (!preferiti.length) return [{ titolo: null, elenco: altri }];

    return [
        { titolo: 'Preferiti', elenco: preferiti },
        ...(altri.length ? [{ titolo: 'Altri cantieri', elenco: altri }] : []),
    ];
});

function manda(nuoviSpenti) {
    emit('cambia', [...new Set(nuoviSpenti)]);
}

function commuta(c) {
    const idSpenti = spenti.value.map((s) => s.id);
    manda(c.acceso ? [...idSpenti, c.id] : idSpenti.filter((id) => id !== c.id));
}

function tutti() {
    manda([]);
}

function soloPreferiti() {
    manda(props.cantieri.filter((c) => !c.preferito).map((c) => c.id));
}

// --- Aprire e chiudere ---------------------------------------------------

async function apri() {
    aperto.value = !aperto.value;
    if (aperto.value) {
        await nextTick();
        campoCerca.value?.focus();
    }
}

function fuori(evento) {
    if (radice.value && !radice.value.contains(evento.target)) aperto.value = false;
}

function tasto(evento) {
    if (evento.key === 'Escape') aperto.value = false;
}

watch(aperto, (si) => {
    if (si) {
        document.addEventListener('mousedown', fuori);
        document.addEventListener('keydown', tasto);
    } else {
        cerca.value = '';
        document.removeEventListener('mousedown', fuori);
        document.removeEventListener('keydown', tasto);
    }
});

onBeforeUnmount(() => {
    document.removeEventListener('mousedown', fuori);
    document.removeEventListener('keydown', tasto);
});
</script>

<template>
    <div ref="radice" class="scelta-cantieri">
        <button
            type="button"
            class="interruttore"
            :class="{ filtrato: spenti.length, aperto }"
            :aria-expanded="aperto"
            @click="apri"
        >
            <span class="icona" aria-hidden="true">🏗</span>
            <span class="etichetta">Cantieri</span>
            <span class="numero">
                <template v-if="spenti.length">{{ accesi.length }} di {{ cantieri.length }}</template>
                <template v-else>tutti</template>
            </span>
            <span class="freccia" aria-hidden="true">▾</span>
        </button>

        <span v-if="spenti.length && !aperto" class="nascosti muted">
            Nascosti: {{ riassuntoSpenti }}
            <button type="button" class="link" @click="tutti">mostra tutti</button>
        </span>

        <div v-if="aperto" class="pannello" role="dialog" :aria-label="`Cantieri ${dove}`">
            <header>
                <strong>Cantieri {{ dove }}</strong>
                <span class="muted">{{ accesi.length }} di {{ cantieri.length }} visibili</span>
            </header>

            <div class="scorciatoie">
                <button type="button" class="pastiglia" :disabled="!spenti.length" @click="tutti">Tutti</button>
                <button v-if="conPreferiti" type="button" class="pastiglia" @click="soloPreferiti">★ Solo i preferiti</button>
            </div>

            <input
                v-if="cantieri.length > 6"
                ref="campoCerca"
                v-model="cerca"
                type="search"
                class="cerca"
                placeholder="Cerca un cantiere…"
                aria-label="Cerca un cantiere"
            />

            <div class="elenco">
                <template v-for="g in gruppi" :key="g.titolo ?? 'tutti'">
                    <div v-if="g.titolo" class="gruppo">{{ g.titolo }}</div>
                    <label v-for="c in g.elenco" :key="c.id" class="riga" :class="{ spento: !c.acceso }">
                        <input type="checkbox" class="nascosto" :checked="c.acceso" @change="commuta(c)" />
                        <span class="switch" aria-hidden="true"><span class="pallino"></span></span>
                        <span class="nome">
                            <span v-if="c.preferito" class="stella" aria-label="preferito">★</span>
                            {{ c.nome }}
                        </span>
                        <span v-if="c.aperte !== undefined" class="conta" :title="`${c.aperte} ${contaCosa}`">
                            {{ c.aperte }}
                        </span>
                    </label>
                </template>
                <p v-if="!filtrati.length" class="muted vuoto">Nessun cantiere con questo nome.</p>
            </div>

            <footer class="muted">
                Un cantiere spento sparisce solo {{ dove }}, e solo per te. La scelta resta
                salvata su ogni dispositivo.
            </footer>
        </div>
    </div>
</template>

<style scoped>
.scelta-cantieri {
    position: relative;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 10px;
}

.interruttore {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 6px 12px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    color: #2a3542;
    font: inherit;
    font-size: .86rem;
    cursor: pointer;
    transition: border-color .12s, box-shadow .12s;
}

.interruttore:hover,
.interruttore.aperto { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(31, 59, 92, .08); }
.interruttore:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
.interruttore .etichetta { font-weight: 600; }

.interruttore .numero {
    background: #eef1f5;
    color: #44505c;
    border-radius: 999px;
    padding: 0 8px;
    font-size: .78rem;
    font-weight: 600;
}

/* Con qualcosa di spento il numero si colora: si deve vedere che la pagina
   non sta mostrando tutto. */
.interruttore.filtrato .numero { background: #fcefd9; color: #9a5b00; }

.freccia { font-size: .7rem; color: #6b7785; transition: transform .15s; }
.interruttore.aperto .freccia { transform: rotate(180deg); }

.nascosti { font-size: .8rem; }

.link {
    border: 0;
    background: none;
    padding: 0 0 0 4px;
    color: var(--primary);
    font: inherit;
    cursor: pointer;
    text-decoration: underline;
}

.pannello {
    position: absolute;
    top: calc(100% + 6px);
    left: 0;
    z-index: 30;
    width: min(380px, calc(100vw - 32px));
    max-height: min(70vh, 560px);
    display: flex;
    flex-direction: column;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 12px;
    box-shadow: 0 12px 32px rgba(20, 30, 45, .16);
    overflow: hidden;
}

.pannello header {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 10px;
    padding: 12px 14px 6px;
}

.pannello header .muted { font-size: .8rem; }

.scorciatoie { display: flex; flex-wrap: wrap; gap: 6px; padding: 4px 14px 8px; }

.pastiglia {
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #f7f9fc;
    padding: 3px 10px;
    font: inherit;
    font-size: .8rem;
    color: var(--primary);
    cursor: pointer;
}

.pastiglia:hover:not(:disabled) { border-color: var(--primary); }
.pastiglia:disabled { opacity: .45; cursor: default; }

.cerca { margin: 0 14px 8px; width: auto; font-size: .86rem; }

.elenco { overflow-y: auto; padding: 0 6px 6px; flex: 1; }

.gruppo {
    font-size: .7rem;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #8b95a1;
    padding: 8px 8px 4px;
}

.riga {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 7px 8px;
    border-radius: 8px;
    cursor: pointer;
    font-weight: 400;
    margin: 0;
}

.riga:hover { background: #f3f6fa; }

.nascosto { position: absolute; opacity: 0; pointer-events: none; width: 1px; height: 1px; }

/* L'interruttore vero e proprio: verde acceso, grigio spento. */
.switch {
    flex: none;
    width: 34px;
    height: 20px;
    border-radius: 999px;
    background: var(--verde, #2e9e5b);
    position: relative;
    transition: background .15s;
}

.pallino {
    position: absolute;
    top: 2px;
    left: 16px;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: #fff;
    box-shadow: 0 1px 2px rgba(0, 0, 0, .25);
    transition: left .15s;
}

.riga.spento .switch { background: #c9d0d8; }
.riga.spento .pallino { left: 2px; }
.riga.spento .nome { color: #8b95a1; }

.nascosto:focus-visible + .switch { outline: 2px solid var(--primary); outline-offset: 2px; }

.nome { flex: 1; min-width: 0; font-size: .9rem; overflow-wrap: anywhere; }
.stella { color: var(--arancio-marchio, #e8891d); margin-right: 2px; }

.conta {
    flex: none;
    min-width: 22px;
    text-align: center;
    background: #eef1f5;
    color: #5d6873;
    border-radius: 999px;
    padding: 0 7px;
    font-size: .75rem;
    font-weight: 600;
}

.vuoto { padding: 10px; text-align: center; font-size: .85rem; }

.pannello footer {
    border-top: 1px solid var(--border);
    padding: 8px 14px 10px;
    font-size: .76rem;
    line-height: 1.4;
}
</style>
