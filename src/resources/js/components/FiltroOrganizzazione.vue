<script setup>
import { computed, watch } from 'vue';
import { useAuthStore } from '../stores/auth';

/**
 * Il filtro delle pagine che il superadmin vede attraversando le
 * organizzazioni: per studio e, dove la riga ha un proprietario, per persona.
 *
 * Lo vede solo lui, ed è l'unico che ne ha bisogno: chiunque altro sta dentro
 * una sola organizzazione e vedrebbe un menu con una voce sola. Compare solo
 * se c'è davvero qualcosa da separare — più di uno studio, o più di un
 * proprietario.
 *
 * Menu a tendina e non etichette accese e spente: qui si guarda una cosa alla
 * volta, e la tendina lo dice da sé. Regge anche un'installazione con venti
 * studi, dove venti etichette in fila sarebbero una riga da leggere tutta.
 *
 * ## Da dove escono le voci delle tendine
 *
 * Di norma **dalle righe già caricate** (`voci`): l'elenco che il filtro deve
 * tagliare è quello, e chiedere altrove quali studi esistono farebbe comparire
 * nella tendina nomi che poi non selezionano niente.
 *
 * Le pagine che filtrano **lato server** — il registro attività, che arriva a
 * blocchi, e le scadenze documenti, dove i totali li somma il server — non
 * possono ricavarli da lì: scelto uno studio, le righe degli altri non
 * arrivano più e la tendina si svuoterebbe da sé. Quelle passano l'elenco
 * completo con `organizzazioni`.
 *
 * Il filtro vero non sta qui ma in `lib/filtroSuperadmin.js`, perché le pagine
 * lato server non filtrano niente nel browser e le altre devono farlo tutte
 * allo stesso modo.
 */
const props = defineProps({
    /** Le righe dell'elenco, ognuna con la sua `organizzazione` (e `proprietario`). */
    voci: { type: Array, default: () => [] },
    /** Id dell'organizzazione scelta, null = tutte (v-model). */
    modelValue: { type: Number, default: null },
    /** Id del proprietario scelto, null = tutti (v-model:proprietario). */
    proprietario: { type: Number, default: null },
    /** Se mostrare anche la tendina del proprietario: solo dove le righe ne hanno uno. */
    conProprietario: { type: Boolean, default: false },
    /** Elenco esplicito degli studi, per le pagine che filtrano lato server. */
    organizzazioni: { type: Array, default: null },
});

const emit = defineEmits(['update:modelValue', 'update:proprietario']);

const auth = useAuthStore();

/** Le organizzazioni presenti, per nome. */
const elencoOrganizzazioni = computed(() => {
    if (props.organizzazioni !== null) {
        return [...props.organizzazioni].sort((a, b) => a.nome.localeCompare(b.nome));
    }

    const viste = new Map();

    for (const voce of props.voci) {
        if (voce.organizzazione) viste.set(voce.organizzazione.id, voce.organizzazione);
    }

    return [...viste.values()].sort((a, b) => a.nome.localeCompare(b.nome));
});

/**
 * I proprietari fra cui scegliere: quelli dello studio selezionato, non tutti.
 * Con dieci studi la tendina di tutti i proprietari sarebbe lunga quanto
 * l'elenco degli utenti, e quasi ogni nome darebbe zero righe.
 */
const elencoProprietari = computed(() => {
    const viste = new Map();

    for (const voce of props.voci) {
        if (!voce.proprietario) continue;
        if (props.modelValue !== null && voce.organizzazione?.id !== props.modelValue) continue;

        viste.set(voce.proprietario.id, voce.proprietario);
    }

    return [...viste.values()].sort((a, b) => a.nome.localeCompare(b.nome));
});

const mostraProprietari = computed(() => props.conProprietario && elencoProprietari.value.length > 1);

const mostra = computed(() => auth.isSuperadmin
    && (elencoOrganizzazioni.value.length > 1 || mostraProprietari.value));

// Il conteggio ha senso solo dove le righe caricate sono tutte: dove filtra il
// server, «tutte (60)» direbbe quante ne sono arrivate, non quante ce ne sono.
const conteggio = computed(() => (props.organizzazioni === null ? ` (${props.voci.length})` : ''));

// Se una scelta sparisce dall'elenco — l'ultima riga di quello studio
// eliminata, un proprietario che non ha più niente, o il filtro nascosto
// perché resta una voce sola — si torna a «tutte», altrimenti la pagina
// resterebbe vuota senza dire perché.
watch(elencoOrganizzazioni, (elenco) => {
    if (props.modelValue === null) return;
    if (!mostra.value || !elenco.some((o) => o.id === props.modelValue)) emit('update:modelValue', null);
});

watch(elencoProprietari, (elenco) => {
    if (props.proprietario === null) return;
    if (!mostraProprietari.value || !elenco.some((u) => u.id === props.proprietario)) emit('update:proprietario', null);
});
</script>

<template>
    <div v-if="mostra" class="card filtro-org">
        <template v-if="elencoOrganizzazioni.length > 1">
            <label for="filtro-organizzazione">Organizzazione</label>
            <select
                id="filtro-organizzazione"
                :value="modelValue ?? ''"
                @change="emit('update:modelValue', $event.target.value === '' ? null : Number($event.target.value))"
            >
                <option value="">Tutte{{ conteggio }}</option>
                <option v-for="o in elencoOrganizzazioni" :key="o.id" :value="o.id">{{ o.nome }}</option>
            </select>
        </template>

        <template v-if="mostraProprietari">
            <label for="filtro-proprietario">Proprietario</label>
            <select
                id="filtro-proprietario"
                :value="proprietario ?? ''"
                @change="emit('update:proprietario', $event.target.value === '' ? null : Number($event.target.value))"
            >
                <option value="">Tutti</option>
                <option v-for="u in elencoProprietari" :key="u.id" :value="u.id">{{ u.nome }}</option>
            </select>
        </template>
    </div>
</template>

<style scoped>
.filtro-org {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 12px 16px;
}

label {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #6b7683;
}

/* Il secondo gruppo si stacca dal primo: sono due domande diverse. */
label + select { margin-right: 6px; }

select { width: auto; }
</style>
