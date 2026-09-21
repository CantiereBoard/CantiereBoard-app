<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';

/**
 * Trasforma un'impresa in artigiano o un artigiano in impresa.
 *
 * Fra le due la differenza è una sola — **l'artigiano non ha dipendenti** — e
 * cambia: l'artigiano assume due operai, l'impresa resta senza. Succede anche di
 * sbagliare al primo inserimento. Rifarla da capo vorrebbe dire ricaricare i
 * documenti, riassociarla ai cantieri e perdere i verbali che la nominano;
 * convertirla la sposta con tutto quello che ha attaccato.
 *
 * Il modulo chiede i campi che nell'altra anagrafica non esistono — nome e
 * cognome di un artigiano che nasce da una ragione sociale non si indovinano —
 * e **dice prima cosa si perde**, che è l'unica parte irreversibile.
 */
const props = defineProps({
    // 'impresa' oppure 'artigiano': quello che si sta convertendo.
    tipo: { type: String, required: true },
    entita: { type: Object, required: true },
});

const emit = defineEmits(['convertita', 'chiudi']);

const verso = computed(() => (props.tipo === 'impresa' ? 'artigiano' : 'impresa'));
const nome = computed(() => (props.tipo === 'impresa'
    ? props.entita.ragione_sociale
    : `${props.entita.cognome} ${props.entita.nome}`.trim()));

const form = ref({ nome: '', cognome: '', attivita: '', ragione_sociale: '' });
const avvertenze = ref([]);
const caricando = ref(true);
const salvando = ref(false);
const errore = ref('');

const percorso = computed(() => `/${props.tipo === 'impresa' ? 'imprese' : 'artigiani'}/${props.entita.id}/conversione`);

onMounted(async () => {
    try {
        const { data } = await api.get(percorso.value);
        form.value = { ...form.value, ...data.suggerimento };
        avvertenze.value = data.avvertenze ?? [];
    } catch (e) {
        errore.value = 'Non riesco a preparare la conversione.';
    } finally {
        caricando.value = false;
    }
});

async function converti() {
    salvando.value = true;
    errore.value = '';

    try {
        const corpo = verso.value === 'artigiano'
            ? {
                nome: form.value.nome || null,
                cognome: form.value.cognome,
                attivita: form.value.attivita || null,
                ragione_sociale: form.value.ragione_sociale || null,
            }
            : { ragione_sociale: form.value.ragione_sociale };

        const { data } = await api.post(percorso.value, corpo);
        emit('convertita', data);
    } catch (e) {
        const dati = e.response?.data;
        errore.value = dati?.errors ? Object.values(dati.errors).flat().join(' ') : (dati?.message || 'Conversione non riuscita.');
    } finally {
        salvando.value = false;
    }
}
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('chiudi')">
        <form class="modal" @submit.prevent="converti">
            <h3>
                <template v-if="verso === 'artigiano'">Converti «{{ nome }}» in artigiano</template>
                <template v-else>Converti «{{ nome }}» in impresa</template>
            </h3>

            <p class="muted" style="margin-top:0;">
                <template v-if="verso === 'artigiano'">
                    Un artigiano è un'impresa senza dipendenti. Documenti, cantieri, lavorazioni,
                    preventivi, verbali, mansioni e contatti restano tutti attaccati.
                </template>
                <template v-else>
                    Un'impresa è un artigiano che ha dei dipendenti. Documenti, cantieri, lavorazioni,
                    preventivi, verbali, mansioni e contatti restano tutti attaccati.
                </template>
            </p>

            <div v-if="caricando" class="empty">Preparazione…</div>

            <template v-else>
                <template v-if="verso === 'artigiano'">
                    <div class="form-row">
                        <div><label>Cognome *</label><input v-model="form.cognome" required /></div>
                        <div><label>Nome</label><input v-model="form.nome" /></div>
                    </div>
                    <p class="muted piccolo">
                        Proposti dalla ragione sociale: correggili, che una ragione sociale non si
                        divide sempre in nome e cognome.
                    </p>
                    <div class="form-field">
                        <label>Attività / mestiere</label>
                        <input v-model="form.attivita" placeholder="idraulico, elettricista…" />
                    </div>
                    <div class="form-field">
                        <label>Ragione sociale</label>
                        <input v-model="form.ragione_sociale" />
                        <p class="muted piccolo sotto-campo">
                            La ditta individuale: resta quella con cui fattura. Svuotala solo se
                            lavora davvero a nome proprio.
                        </p>
                    </div>
                </template>

                <div v-else class="form-field">
                    <label>Ragione sociale *</label>
                    <input v-model="form.ragione_sociale" required />
                </div>

                <!-- L'unica parte che non si recupera tornando indietro: si
                     legge prima di premere, non dopo. -->
                <div v-if="avvertenze.length" class="avvisi">
                    <strong>Cosa si perde</strong>
                    <ul>
                        <li v-for="(a, i) in avvertenze" :key="i">{{ a }}</li>
                    </ul>
                </div>
            </template>

            <p v-if="errore" class="error">{{ errore }}</p>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emit('chiudi')">Annulla</button>
                <button class="btn" :disabled="salvando || caricando">
                    {{ salvando ? 'Converto…' : `Converti in ${verso}` }}
                </button>
            </div>
        </form>
    </div>
</template>

<style scoped>
.piccolo { font-size: .84rem; margin: -6px 0 12px; }
/* Sotto un campo solo, invece che sotto una riga di campi: il margine
   negativo lo farebbe toccare il bordo. */
.piccolo.sotto-campo { margin: 4px 0 0; }

.avvisi {
    margin-top: 6px;
    padding: 10px 12px;
    border-left: 3px solid var(--arancione);
    border-radius: 0 6px 6px 0;
    background: #fcefd9;
    font-size: .86rem;
    color: #5d4a1f;
}

.avvisi ul { margin: 6px 0 0; padding-left: 18px; }
.avvisi li { margin-bottom: 4px; }
</style>
