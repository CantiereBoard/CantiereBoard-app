<script setup>
import { ref, computed, watch, nextTick } from 'vue';

/**
 * Una scelta dall'anagrafica che si può fare in due modi: scrivendo o scorrendo.
 *
 * Con dieci imprese la tendina basta; con duecento la si scorre a occhio
 * cercando una ragione sociale che magari comincia con «Soc. Coop.», e il nome
 * che si ha in testa non è la prima parola. Qui si scrive un pezzo qualunque —
 * «bortot», «elettric», «geom pauli» — e restano le voci che lo contengono. La
 * freccia a destra apre comunque l'elenco intero, per chi preferisce scorrere o
 * non ricorda come si scrive.
 *
 * **Il confronto ignora maiuscole e accenti**, e le parole si cercano
 * ognuna per conto suo: «rossi mario» trova «Rossi Mario» e «Mario Rossi».
 *
 * Il componente non dice cosa fare quando non si trova niente: lo dice chi lo
 * usa, che sa se si tratta di un'impresa o di un tecnico e dove si aggiunge.
 * Qui si limita ad annunciarlo con `v-model:senza-risultati`, così la nota può
 * stare sotto la riga intera invece di spostare i campi accanto.
 */
const props = defineProps({
    // L'id scelto; '' = niente.
    modelValue: { type: [Number, String], default: '' },
    // [{ id, etichetta, dettaglio?, cerca? }] — `cerca` è il testo su cui si
    // filtra, quando deve contenere più dell'etichetta (l'incarico, lo studio).
    voci: { type: Array, default: () => [] },
    segnaposto: { type: String, default: 'Scrivi per cercare…' },
    senzaRisultati: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'update:senzaRisultati']);

const idElenco = `scelta-${Math.random().toString(36).slice(2, 9)}`;

const testo = ref('');
const aperto = ref(false);
// Aperto dalla freccia: l'elenco è intero, qualunque cosa ci sia nel campo,
// finché non si ricomincia a scrivere.
const tutto = ref(false);
const attiva = ref(0);
const campo = ref(null);
const elenco = ref(null);

function normalizza(valore) {
    return String(valore ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .trim();
}

const scelta = computed(() => props.voci.find((v) => String(v.id) === String(props.modelValue)) ?? null);

/** Quello che si sta cercando: niente, se nel campo c'è il nome già scelto. */
const cercato = computed(() => {
    if (scelta.value && testo.value === scelta.value.etichetta) return '';
    return normalizza(testo.value);
});

const filtrati = computed(() => {
    const parole = cercato.value.split(/\s+/).filter(Boolean);

    if (parole.length === 0) return props.voci;

    const trovate = props.voci.filter((v) => {
        const dove = normalizza(`${v.etichetta} ${v.cerca ?? ''}`);
        return parole.every((p) => dove.includes(p));
    });

    // Prima chi comincia con quello che si è scritto: è quasi sempre lui.
    return [
        ...trovate.filter((v) => normalizza(v.etichetta).startsWith(cercato.value)),
        ...trovate.filter((v) => !normalizza(v.etichetta).startsWith(cercato.value)),
    ];
});

const risultati = computed(() => (tutto.value ? props.voci : filtrati.value));

// Sul filtro e non su quello che si vede: aprire la tendina intera non rende
// «trovato» un nome che non c'è, e la nota sotto la riga deve restare.
const nessuno = computed(() => cercato.value !== '' && filtrati.value.length === 0);

watch(nessuno, (valore) => emit('update:senzaRisultati', valore), { immediate: true });

// Quando la scelta cambia da fuori — il genitore la azzera dopo «Aggiungi» —
// il campo si allinea.
watch(() => props.modelValue, () => {
    testo.value = scelta.value?.etichetta ?? '';
}, { immediate: true });

function scrivi(valore) {
    testo.value = valore;
    aperto.value = true;
    tutto.value = false;
    attiva.value = 0;

    // Appena si modifica il nome scelto, la scelta non vale più: altrimenti
    // «Aggiungi» aggiungerebbe una voce diversa da quella che si legge.
    if (props.modelValue !== '' && valore !== scelta.value?.etichetta) {
        emit('update:modelValue', '');
    }
}

function scegli(voce) {
    emit('update:modelValue', voce.id);
    testo.value = voce.etichetta;
    aperto.value = false;
}

function apriTendina() {
    // La freccia mostra tutto, anche se nel campo c'è un nome o un testo che
    // non trova niente: è il gesto di chi vuole scorrere invece di cercare.
    if (aperto.value && tutto.value) {
        aperto.value = false;
        return;
    }

    if (scelta.value) testo.value = scelta.value.etichetta;
    attiva.value = Math.max(0, props.voci.findIndex((v) => v.id === scelta.value?.id));
    tutto.value = true;
    aperto.value = true;
    campo.value?.focus();
    nextTick(portaInVista);
}

function chiudi() {
    aperto.value = false;
    tutto.value = false;
    // Uscendo con un testo che non corrisponde a niente lo si lascia: serve
    // alla nota qui sotto, che spiega perché non c'è. Uscendo dopo aver solo
    // sfiorato il nome scelto, invece, lo si rimette intero.
    if (scelta.value && normalizza(testo.value) === normalizza(scelta.value.etichetta)) {
        testo.value = scelta.value.etichetta;
    }
}

function portaInVista() {
    elenco.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
}

function tasto(evento) {
    const quante = risultati.value.length;

    if (evento.key === 'ArrowDown' || evento.key === 'ArrowUp') {
        evento.preventDefault();
        if (!aperto.value) { aperto.value = true; return; }
        if (quante === 0) return;
        attiva.value = (attiva.value + (evento.key === 'ArrowDown' ? 1 : -1) + quante) % quante;
        nextTick(portaInVista);
    } else if (evento.key === 'Enter') {
        // Invio sceglie e non manda il modulo: in questa scheda nessun campo
        // sta dentro un form, ma chi lo usa altrove non deve scoprirlo così.
        if (aperto.value && quante > 0) {
            evento.preventDefault();
            scegli(risultati.value[Math.min(attiva.value, quante - 1)]);
        }
    } else if (evento.key === 'Escape') {
        if (aperto.value) {
            evento.preventDefault();
            aperto.value = false;
        }
    }
}
</script>

<template>
    <div class="scelta" :class="{ 'scelta--nessuno': nessuno }">
        <div class="scelta__campo">
            <input
                ref="campo"
                :value="testo"
                :placeholder="voci.length ? segnaposto : 'Anagrafica vuota'"
                role="combobox"
                aria-autocomplete="list"
                :aria-expanded="aperto && risultati.length > 0"
                :aria-controls="idElenco"
                :aria-activedescendant="aperto && risultati.length ? `${idElenco}-${attiva}` : undefined"
                autocomplete="off"
                @input="scrivi($event.target.value)"
                @focus="aperto = true"
                @blur="chiudi"
                @keydown="tasto"
            />
            <!-- `mousedown.prevent` su freccia e voci: senza, il clic toglie il
                 fuoco al campo prima di arrivare, e l'elenco si chiude sotto il
                 dito. -->
            <button type="button" class="scelta__freccia" tabindex="-1"
                    :aria-label="aperto ? 'Chiudi elenco' : 'Apri elenco'"
                    @mousedown.prevent="apriTendina">▾</button>
        </div>

        <ul v-if="aperto && risultati.length" :id="idElenco" ref="elenco" class="scelta__elenco" role="listbox">
            <li
                v-for="(voce, i) in risultati"
                :id="`${idElenco}-${i}`"
                :key="voce.id"
                role="option"
                :aria-selected="i === attiva"
                class="scelta__voce"
                :class="{ 'scelta__voce--attiva': i === attiva, 'scelta__voce--scelta': voce.id === scelta?.id }"
                @mousedown.prevent="scegli(voce)"
                @mousemove="attiva = i"
            >
                <span>{{ voce.etichetta }}</span>
                <small v-if="voce.dettaglio" class="muted">{{ voce.dettaglio }}</small>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.scelta { position: relative; }

.scelta__campo { position: relative; }
.scelta__campo input { width: 100%; padding-right: 34px; }

.scelta__freccia {
    position: absolute;
    top: 0;
    right: 0;
    bottom: 0;
    width: 32px;
    border: 0;
    background: transparent;
    color: #6b7785;
    font-size: 1rem;
    cursor: pointer;
}

.scelta__freccia:hover { color: var(--primary); }

/* Un testo che non trova niente si vede anche prima di leggere la nota. */
.scelta--nessuno input { border-color: var(--arancione); }

.scelta__elenco {
    position: absolute;
    z-index: 30;
    left: 0;
    right: 0;
    top: calc(100% + 4px);
    /* Mai più stretto di così, anche se il campo lo è: un nome d'impresa va a
       capo parola per parola in una colonna di sessanta pixel. */
    min-width: 220px;
    max-height: 260px;
    overflow-y: auto;
    margin: 0;
    padding: 4px;
    list-style: none;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 8px;
    box-shadow: 0 8px 24px rgba(15, 34, 49, .12);
}

.scelta__voce {
    display: flex;
    flex-direction: column;
    gap: 1px;
    padding: 7px 10px;
    border-radius: 6px;
    cursor: pointer;
    font-size: .92rem;
}

.scelta__voce small { font-size: .78rem; }
.scelta__voce--attiva { background: #eef3f9; }
.scelta__voce--scelta span { font-weight: 600; }
</style>
