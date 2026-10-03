<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';

/**
 * Due schede che sono la stessa ditta diventano una.
 *
 * Il doppione non è un fastidio estetico: i documenti finiscono su una scheda e
 * le lavorazioni sull'altra, nessuna delle due racconta la verità, e chi apre
 * l'anagrafica non sa quale guardare. Unendole si tiene **tutto** — contatti,
 * mansioni, documenti, cantieri, preventivi, presenze ai verbali — e l'unica
 * cosa che va deciso è cosa scrivere nei campi dove le due dicono cose diverse.
 *
 * ## Perché la scelta è campo per campo
 *
 * Fra due partite IVA diverse il programma non può sapere quale sia quella
 * buona, e indovinare vorrebbe dire scriverne una sbagliata senza dirlo a
 * nessuno. Dove invece una delle due è **vuota** non c'è niente da scegliere: un
 * dato c'è o non c'è, e il modulo lo tiene senza chiedere — sono la maggior
 * parte dei campi, e chiedere anche per quelli vorrebbe dire nascondere i due o
 * tre che contano in mezzo a dieci che non contano.
 *
 * ## Quale delle due resta
 *
 * Si sceglie, e si vede cosa comporta: la scheda che sparisce si porta dietro i
 * suoi agganci (li elenca `utilizzo`), che vengono spostati — ma l'id cambia, e
 * un collegamento salvato altrove punta a quello che resta.
 */
const props = defineProps({
    tipo: { type: String, required: true },
    // La scheda da cui si è partiti: all'inizio è quella che resta.
    entita: { type: Object, required: true },
    // Tutte le altre maestranze della stessa specie, archiviate comprese.
    candidate: { type: Array, default: () => [] },
});

const emit = defineEmits(['unite', 'chiudi']);

const altraId = ref(null);
// Quale delle due resta: `true` = quella da cui si è partiti.
const restaLaPrima = ref(true);
const ricerca = ref('');

const confronto = ref(null);
const scelte = ref({});
const caricando = ref(false);
const salvando = ref(false);
const errore = ref('');

const superstiteId = computed(() => (restaLaPrima.value ? props.entita.id : altraId.value));
const assorbitaId = computed(() => (restaLaPrima.value ? altraId.value : props.entita.id));

const scelta = computed(() => props.candidate.find((c) => c.id === altraId.value) ?? null);

/** Le candidate che corrispondono a quello che si sta cercando. */
const filtrate = computed(() => {
    const q = ricerca.value.trim().toLowerCase();

    return props.candidate
        .filter((c) => c.id !== props.entita.id)
        .filter((c) => !q || nomeDi(c).toLowerCase().includes(q) || (c.partita_iva ?? '').includes(q))
        .slice(0, 40);
});

function nomeDi(c) {
    return c.etichetta ?? c.ragione_sociale ?? `${c.cognome ?? ''} ${c.nome ?? ''}`.trim();
}

/** I campi su cui c'è davvero una scelta da fare. */
const daScegliere = computed(() => (confronto.value?.campi ?? []).filter((c) => c.diverge));

/** Quelli che si tengono così come sono, senza chiedere niente. */
const automatici = computed(() => (confronto.value?.campi ?? [])
    .filter((c) => !c.diverge && c.proposta !== null));

async function carica() {
    if (!superstiteId.value || !assorbitaId.value) {
        confronto.value = null;

        return;
    }

    caricando.value = true;
    errore.value = '';

    try {
        const { data } = await api.get(
            `/anagrafiche/${props.tipo}/${superstiteId.value}/confronto`,
            { params: { con: assorbitaId.value } }
        );

        confronto.value = data;
        // Si parte dalla proposta: la superstite dove le due divergono.
        scelte.value = Object.fromEntries(data.campi.map((c) => [c.campo, 'superstite']));
    } catch {
        errore.value = 'Non riesco a confrontare le due schede.';
    } finally {
        caricando.value = false;
    }
}

watch([altraId, restaLaPrima], carica);

/** I valori da scrivere sulla superstite: la scelta dove c'era, il pieno altrove. */
const campiDaMandare = computed(() => Object.fromEntries(
    (confronto.value?.campi ?? []).map((c) => [
        c.campo,
        c.diverge
            ? (scelte.value[c.campo] === 'assorbita' ? c.assorbita : c.superstite)
            : c.proposta,
    ])
));

async function unisci() {
    salvando.value = true;
    errore.value = '';

    try {
        await api.post(`/anagrafiche/${props.tipo}/${superstiteId.value}/unisci`, {
            assorbita_id: assorbitaId.value,
            campi: campiDaMandare.value,
        });

        emit('unite');
    } catch (e) {
        errore.value = e.response?.data?.message || 'Unione non riuscita.';
    } finally {
        salvando.value = false;
    }
}

const quantoSiPorta = computed(() => {
    const u = confronto.value?.utilizzo;

    if (!u) return [];

    const documenti = (u.documenti ?? []).reduce((somma, d) => somma + d.quanti, 0);

    return [
        [u.cantieri.length, 'cantiere', 'cantieri'],
        [u.lavorazioni, 'lavorazione', 'lavorazioni'],
        [u.preventivi, 'preventivo', 'preventivi'],
        [u.verbali, 'verbale', 'verbali'],
        [u.contatti, 'contatto utile', 'contatti utili'],
        [u.figure, 'incarico in cantiere', 'incarichi in cantiere'],
        [documenti, 'documento', 'documenti'],
    ]
        .filter(([n]) => n > 0)
        .map(([n, uno, molti]) => `${n} ${n === 1 ? uno : molti}`);
});

onMounted(() => { if (props.candidate.length === 1) altraId.value = props.candidate[0].id; });
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('chiudi')">
        <form class="modal largo" @submit.prevent="unisci">
            <h3>Unisci «{{ nomeDi(entita) }}» con un'altra scheda</h3>

            <p class="muted" style="margin-top:0;">
                Due schede della stessa ditta diventano una. Contatti, mansioni,
                documenti, cantieri, preventivi e presenze ai verbali si sommano:
                non si perde niente. Si decide solo cosa scrivere dove le due
                dicono cose diverse.
            </p>

            <div class="form-field">
                <label>Con quale</label>
                <input v-model="ricerca" placeholder="Cerca per nome o partita IVA…" />
                <select v-model="altraId" size="6" class="elenco">
                    <option v-for="c in filtrate" :key="c.id" :value="c.id">
                        {{ nomeDi(c) }}{{ c.comune ? ` — ${c.comune}` : '' }}{{ c.partita_iva ? ` — ${c.partita_iva}` : '' }}{{ c.archiviato_il ? ' (in archivio)' : '' }}
                    </option>
                </select>
                <small v-if="!filtrate.length" class="muted">Nessun'altra scheda da unire.</small>
            </div>

            <template v-if="altraId">
                <div class="quale-resta">
                    <strong>Quale scheda resta</strong>
                    <label><input v-model="restaLaPrima" type="radio" :value="true" /><span>{{ nomeDi(entita) }}</span></label>
                    <label><input v-model="restaLaPrima" type="radio" :value="false" /><span>{{ nomeDi(scelta ?? {}) }}</span></label>
                    <small class="muted">
                        L'altra sparisce, e quello che aveva attaccato passa a questa.
                    </small>
                </div>

                <div v-if="caricando" class="empty">Confronto le due schede…</div>

                <template v-else-if="confronto">
                    <div v-if="daScegliere.length" class="form-field">
                        <label>Dove le due dicono cose diverse</label>
                        <table class="confronto">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>{{ confronto.superstite.etichetta }} <span class="muted">(resta)</span></th>
                                    <th>{{ confronto.assorbita.etichetta }} <span class="muted">(sparisce)</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="c in daScegliere" :key="c.campo">
                                    <th scope="row">{{ c.etichetta }}</th>
                                    <td>
                                        <label>
                                            <input v-model="scelte[c.campo]" type="radio" value="superstite" />
                                            <span>{{ c.superstite }}</span>
                                        </label>
                                    </td>
                                    <td>
                                        <label>
                                            <input v-model="scelte[c.campo]" type="radio" value="assorbita" />
                                            <span>{{ c.assorbita }}</span>
                                        </label>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <p v-else class="muted">
                        Le due schede non si contraddicono su nessun campo: dove una è
                        vuota si tiene il dato dell'altra.
                    </p>

                    <details v-if="automatici.length" class="tenuti">
                        <summary>{{ automatici.length }} campi si tengono senza scelta</summary>
                        <ul>
                            <li v-for="c in automatici" :key="c.campo">
                                <span class="muted">{{ c.etichetta }}:</span> {{ c.proposta }}
                            </li>
                        </ul>
                    </details>

                    <p v-if="quantoSiPorta.length" class="porta">
                        <strong>{{ confronto.assorbita.etichetta }}</strong> passa a
                        <strong>{{ confronto.superstite.etichetta }}</strong> con
                        {{ quantoSiPorta.join(', ') }}.
                    </p>
                </template>
            </template>

            <p v-if="errore" class="error">{{ errore }}</p>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emit('chiudi')">Annulla</button>
                <button class="btn" :disabled="salvando || caricando || !confronto">
                    {{ salvando ? 'Unisco…' : 'Unisci le due schede' }}
                </button>
            </div>
        </form>
    </div>
</template>

<style scoped>
.modal.largo { max-width: 760px; }

.elenco { width: 100%; margin-top: 6px; }

.quale-resta {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 6px 18px;
    margin: 4px 0 14px;
    padding: 10px 12px;
    background: #f3f6f9;
    border-radius: 8px;
    font-size: .9rem;
}

.quale-resta strong { flex: 0 0 100%; }
.quale-resta small { flex: 0 0 100%; }

.confronto { width: 100%; font-size: .9rem; }
.confronto th[scope="row"] { text-align: left; white-space: nowrap; padding-right: 10px; }

/* Una scelta accanto al suo pallino, non sopra: `label` è a blocco in tutto il
   gestionale perché di solito sta sopra al campo, e `input` è largo quanto il
   suo contenitore perché di solito è un campo di testo. Per un pallino valgono
   le due cose opposte — è la stessa riga che si trova in `ContattiUtili`. */
.quale-resta label,
.confronto td label {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 0;
    font-weight: 400;
    cursor: pointer;
}

.quale-resta input,
.confronto input { width: auto; margin: 0; }

.tenuti { margin: 10px 0; font-size: .86rem; }
.tenuti summary { cursor: pointer; color: #5a6672; }
.tenuti ul { margin: 6px 0 0; padding-left: 18px; }

.porta {
    margin: 12px 0 0;
    padding: 9px 12px;
    border-left: 3px solid var(--primary);
    border-radius: 0 6px 6px 0;
    background: #eef4f9;
    font-size: .87rem;
}
</style>
