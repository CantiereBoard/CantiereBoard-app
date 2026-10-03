<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';

/**
 * Togliere una maestranza dall'anagrafica dicendo chi prende il suo posto.
 *
 * Non è il doppione — per quello c'è `UnisciMaestranze` — è il caso in cui la
 * scheda è **sbagliata**: il lavoro lo faceva un'altra ditta, e questa non
 * c'entra niente. I riferimenti passano all'altra, i dati no.
 *
 * ## Perché una sostituta è obbligatoria quando la scheda è usata
 *
 * Il passaggio di una ditta su un cantiere e la sua presenza a un verbale non
 * sono suoi: sono di quel cantiere e di quel verbale. Cancellarli perché
 * l'anagrafica va riordinata vorrebbe dire riscrivere un giorno di cantiere, e
 * un verbale che perde i presenti non è più un verbale. Finché c'è un aggancio,
 * quindi, bisogna dire a chi passa — e i verbali passano sempre, senza
 * chiedere.
 *
 * ## I documenti si decidono per tipo
 *
 * Un DURC è dell'impresa che l'ha ottenuto, e intestarlo a un'altra sarebbe un
 * falso; un allegato libero magari si tiene. Per **tipo** e non uno per uno:
 * davanti a quaranta allegati, decidere documento per documento vuol dire non
 * decidere. La scelta parte da «passa alla sostituta», perché un documento
 * spostato per sbaglio si sposta indietro e un file cancellato no.
 */
const props = defineProps({
    tipo: { type: String, required: true },
    entita: { type: Object, required: true },
    // Le altre maestranze della stessa specie, fra cui scegliere la sostituta.
    candidate: { type: Array, default: () => [] },
});

const emit = defineEmits(['eliminata', 'chiudi']);

const utilizzo = ref(null);
const sostitutaId = ref(null);
const documenti = ref({});
const ricerca = ref('');
const caricando = ref(true);
const salvando = ref(false);
const errore = ref('');

const nome = computed(() => props.entita.etichetta
    ?? props.entita.ragione_sociale
    ?? `${props.entita.cognome ?? ''} ${props.entita.nome ?? ''}`.trim());

function nomeDi(c) {
    return c.etichetta ?? c.ragione_sociale ?? `${c.cognome ?? ''} ${c.nome ?? ''}`.trim();
}

const filtrate = computed(() => {
    const q = ricerca.value.trim().toLowerCase();

    return props.candidate
        .filter((c) => c.id !== props.entita.id)
        .filter((c) => !q || nomeDi(c).toLowerCase().includes(q) || (c.partita_iva ?? '').includes(q))
        .slice(0, 40);
});

/** Quello a cui la scheda è agganciata, in parole. */
const agganci = computed(() => {
    const u = utilizzo.value;

    if (!u) return [];

    return [
        [u.cantieri.length, 'cantiere', 'cantieri'],
        [u.lavorazioni, 'lavorazione assegnata', 'lavorazioni assegnate'],
        [u.preventivi, 'preventivo', 'preventivi'],
        [u.verbali, 'verbale', 'verbali'],
        [u.contatti, 'contatto utile di cantiere', 'contatti utili di cantiere'],
        [u.figure, 'incarico in cantiere', 'incarichi in cantiere'],
    ]
        .filter(([n]) => n > 0)
        .map(([n, uno, molti]) => `${n} ${n === 1 ? uno : molti}`);
});

const serveSostituta = computed(() => utilizzo.value?.serve_sostituta ?? false);
const pronta = computed(() => !serveSostituta.value || sostitutaId.value !== null);

onMounted(async () => {
    try {
        const { data } = await api.get(`/anagrafiche/${props.tipo}/${props.entita.id}/utilizzo`);

        utilizzo.value = data;
        documenti.value = Object.fromEntries((data.documenti ?? []).map((d) => [d.chiave, 'sposta']));
    } catch {
        errore.value = 'Non riesco a vedere dove è usata questa scheda.';
    } finally {
        caricando.value = false;
    }
});

async function elimina() {
    salvando.value = true;
    errore.value = '';

    try {
        await api.delete(`/anagrafiche/${props.tipo}/${props.entita.id}`, {
            data: {
                sostituta_id: sostitutaId.value,
                documenti: sostitutaId.value === null ? {} : documenti.value,
            },
        });

        emit('eliminata');
    } catch (e) {
        errore.value = e.response?.data?.message || 'Eliminazione non riuscita.';
    } finally {
        salvando.value = false;
    }
}
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('chiudi')">
        <form class="modal largo" @submit.prevent="elimina">
            <h3>Elimina «{{ nome }}»</h3>

            <div v-if="caricando" class="empty">Guardo dove è usata…</div>

            <template v-else>
                <div v-if="agganci.length" class="dove">
                    <strong>Questa scheda è usata</strong>
                    <p>È agganciata a {{ agganci.join(', ') }}.</p>
                    <p v-if="utilizzo.cantieri.length" class="muted">
                        Cantieri: {{ utilizzo.cantieri.map((c) => c.nome).join(', ') }}.
                    </p>
                    <p>
                        Scegli chi prende il suo posto: i cantieri, le lavorazioni, i
                        preventivi e le presenze ai verbali passano a quella. Un verbale
                        dice chi c'era quel giorno, e quel giorno non si riscrive.
                    </p>
                </div>

                <p v-else class="muted" style="margin-top:0;">
                    Questa scheda non è agganciata a niente: si può eliminare senza
                    sostituirla.
                </p>

                <div class="form-field">
                    <label>{{ serveSostituta ? 'Chi la sostituisce *' : 'Chi la sostituisce (facoltativo)' }}</label>
                    <input v-model="ricerca" placeholder="Cerca per nome o partita IVA…" />
                    <select v-model="sostitutaId" size="6" class="elenco">
                        <option v-if="!serveSostituta" :value="null">— nessuna, elimina e basta —</option>
                        <option v-for="c in filtrate" :key="c.id" :value="c.id">
                            {{ nomeDi(c) }}{{ c.comune ? ` — ${c.comune}` : '' }}{{ c.partita_iva ? ` — ${c.partita_iva}` : '' }}{{ c.archiviato_il ? ' (in archivio)' : '' }}
                        </option>
                    </select>
                </div>

                <!-- I documenti: per tipo, non uno per uno. Vedi il commento
                     in testa al componente. -->
                <div v-if="sostitutaId !== null && utilizzo.documenti.length" class="form-field">
                    <label>I suoi documenti</label>
                    <p class="muted piccolo">
                        Un documento intestato a questa ditta può non avere senso sotto
                        un'altra: decidi per tipo.
                    </p>
                    <table class="documenti">
                        <tbody>
                            <tr v-for="d in utilizzo.documenti" :key="d.chiave">
                                <th scope="row">
                                    {{ d.nome }}
                                    <span class="muted">({{ d.quanti }})</span>
                                </th>
                                <td>
                                    <label>
                                        <input v-model="documenti[d.chiave]" type="radio" value="sposta" />
                                        <span>passano alla sostituta</span>
                                    </label>
                                </td>
                                <td>
                                    <label>
                                        <input v-model="documenti[d.chiave]" type="radio" value="elimina" />
                                        <span>si eliminano</span>
                                    </label>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-else-if="utilizzo.documenti.length" class="avviso">
                    I suoi {{ utilizzo.documenti.reduce((s, d) => s + d.quanti, 0) }} documenti
                    vengono eliminati insieme alla scheda, con i file.
                    Scegli una sostituta se vuoi tenerli.
                </p>

                <p v-if="!agganci.length" class="muted piccolo">
                    Se invece è la stessa ditta scritta due volte, non eliminarla:
                    usa «Unisci», che tiene tutto e non fa scegliere niente.
                </p>
            </template>

            <p v-if="errore" class="error">{{ errore }}</p>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emit('chiudi')">Annulla</button>
                <button class="btn btn-danger" :disabled="salvando || caricando || !pronta">
                    {{ salvando ? 'Elimino…' : 'Elimina la scheda' }}
                </button>
            </div>
        </form>
    </div>
</template>

<style scoped>
.modal.largo { max-width: 720px; }

.elenco { width: 100%; margin-top: 6px; }

.dove {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-left: 3px solid var(--arancione);
    border-radius: 0 6px 6px 0;
    background: #fcefd9;
    font-size: .88rem;
    color: #5d4a1f;
}

.dove p { margin: 6px 0 0; }

.avviso {
    margin: 4px 0 12px;
    padding: 9px 12px;
    border-left: 3px solid var(--rosso, #c0392b);
    border-radius: 0 6px 6px 0;
    background: #fae7e4;
    font-size: .86rem;
    color: #6b2b22;
}

.documenti { width: 100%; font-size: .89rem; }
.documenti th[scope="row"] { text-align: left; padding-right: 12px; font-weight: 600; }

/* Una scelta accanto al suo pallino: vedi UnisciMaestranze per il perché
   servano tutte e due le righe. */
.documenti td label {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 0;
    font-weight: 400;
    cursor: pointer;
}

.documenti input { width: auto; margin: 0; }

.piccolo { font-size: .84rem; }
</style>
