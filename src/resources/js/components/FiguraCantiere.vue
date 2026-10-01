<script setup>
import { ref, computed } from 'vue';
import api from '../lib/api';
import Recapito from './Recapito.vue';

/**
 * Una figura del cantiere: direttore lavori, CSP, CSE.
 *
 * **Si sceglie dall'anagrafica dei tecnici**, non si scrive. Prima erano due
 * caselle — nome ed email — e ne veniva quello che viene sempre dal testo
 * libero: lo stesso professionista scritto in tre modi su tre commesse, senza
 * un recapito dove serviva, e senza nessun modo di incaricarlo di una pratica
 * nel cronoprogramma. Adesso è una persona, e sceglierla la porta dentro al
 * cantiere fra chi ci lavora.
 *
 * I colleghi dello studio in anagrafica ci sono già — ce li mette il programma,
 * uno per ogni accesso — e chi manca è quasi sempre un esterno: per quello c'è
 * **«+ Nuovo tecnico»** qui dentro, che lo crea e lo sceglie senza far uscire
 * dalla pagina. Senza, il primo CSE esterno sarebbe un vicolo cieco.
 */
const props = defineProps({
    etichetta: { type: String, required: true },
    // Come si chiama questa figura in due parole: è l'incarico con cui nasce
    // un tecnico creato da qui. L'etichetta per esteso — «CSP — coordinatore
    // per la progettazione» — su una pastiglia accanto a un nome non ci sta.
    incarico: { type: String, default: '' },
    // L'id del tecnico scelto (v-model), null = figura non indicata.
    modelValue: { type: [Number, String], default: null },
    // L'anagrafica, passata dal modulo che ospita le tre figure: è la stessa
    // per tutte e tre, e chiederla una volta per figura sarebbe chiederla tre.
    tecnici: { type: Array, default: () => [] },
    aiuto: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'aggiunto']);

const creazione = ref(false);
const salvando = ref(false);
const errore = ref('');
const nuovo = ref({ titolo: '', nome: '', cognome: '', ruolo: '', studio: '', email: '' });

const scelto = computed(() => props.tecnici.find((t) => String(t.id) === String(props.modelValue)) ?? null);

function scegli(valore) {
    if (valore === 'nuovo') {
        // La scelta torna dov'era: il modulo qui sotto è un gesto, non un
        // valore, e lasciare la tendina su «+ Nuovo tecnico» direbbe che la
        // figura è quella.
        nuovo.value = { titolo: '', nome: '', cognome: '', ruolo: props.incarico, studio: '', email: '' };
        errore.value = '';
        creazione.value = true;
        return;
    }

    emit('update:modelValue', valore === '' ? null : Number(valore));
}

async function crea() {
    if (!nuovo.value.cognome.trim()) {
        errore.value = 'Il cognome serve: è con quello che lo si ritrova in anagrafica.';
        return;
    }

    salvando.value = true;
    errore.value = '';

    try {
        // L'anagrafica tiene più indirizzi; qui se ne scrive uno, che diventa
        // il primo. Gli altri si aggiungono dalla scheda del tecnico.
        const { email, ...resto } = nuovo.value;
        const { data } = await api.post('/tecnici', {
            ...resto,
            indirizzi_email: email.trim() ? [{ email: email.trim() }] : [],
        });
        // Il nuovo arrivato va prima annunciato a chi tiene l'elenco, o la
        // tendina si troverebbe scelto un id che per lei non esiste.
        emit('aggiunto', data);
        emit('update:modelValue', data.id);
        creazione.value = false;
    } catch (e) {
        const dati = e.response?.data;
        errore.value = dati?.errors ? Object.values(dati.errors).flat().join(' ')
            : (dati?.message || 'Non sono riuscito a salvare il tecnico.');
    } finally {
        salvando.value = false;
    }
}
</script>

<template>
    <div class="figura">
        <label>{{ etichetta }}</label>

        <select :value="modelValue ?? ''" @change="scegli($event.target.value)">
            <option value="">— non indicato —</option>
            <option v-for="t in tecnici" :key="t.id" :value="t.id">
                {{ t.cognome }} {{ t.nome }}<template v-if="t.studio"> — {{ t.studio }}</template>
            </option>
            <option value="nuovo">+ Nuovo tecnico…</option>
        </select>

        <!-- Il recapito scelto, per controllo: è quello che riceverà i verbali,
             e vederlo qui evita di scoprire da un'email tornata indietro che il
             tecnico giusto aveva l'indirizzo sbagliato. -->
        <small v-if="scelto" class="muted recapito">
            <template v-if="scelto.indirizzi_email?.length">
                <!-- Uno per uno e non incollati con una virgola: da qui si
                     scrive, e un indirizzo dentro una stringa non si clicca. -->
                <template v-for="(r, i) in scelto.indirizzi_email" :key="r.email">
                    <Recapito tipo="email" :valore="r.email" /><template v-if="i < scelto.indirizzi_email.length - 1">, </template>
                </template>
            </template>
            <template v-else>Senza email: i verbali non gli arrivano.</template>
        </small>

        <div v-if="creazione" class="nuovo">
            <input v-model="nuovo.titolo" placeholder="Titolo (Ing., Geom.…)" />
            <input v-model="nuovo.cognome" placeholder="Cognome" />
            <input v-model="nuovo.nome" placeholder="Nome" />
            <input v-model="nuovo.email" type="email" placeholder="email@esempio.it" />
            <input v-model="nuovo.studio" placeholder="Studio o società (facoltativo)" />
            <p v-if="errore" class="error">{{ errore }}</p>
            <div class="azioni">
                <button type="button" class="btn btn-light btn-sm" @click="creazione = false">Annulla</button>
                <button type="button" class="btn btn-sm" :disabled="salvando" @click="crea">
                    {{ salvando ? 'Salvataggio…' : 'Aggiungi in anagrafica' }}
                </button>
            </div>
        </div>

        <small v-if="aiuto" class="muted">{{ aiuto }}</small>
    </div>
</template>

<style scoped>
.figura { display: flex; flex-direction: column; gap: 4px; }
/* «CSP — coordinatore per la progettazione» va a capo e «Direttore lavori» no:
   senza un'altezza minima i campi delle tre colonne partirebbero sfalsati. */
.figura > label { display: block; min-height: 2.6em; }
.figura select, .figura input { width: 100%; }

.recapito { font-size: .78rem; overflow-wrap: anywhere; }

/* Il tecnico nuovo si scrive qui sotto, senza uscire dalla pagina: uscire
   vorrebbe dire perdere quello che si stava compilando sul cantiere. */
.nuovo {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-top: 6px;
    padding: 8px;
    border: 1px dashed var(--border);
    border-radius: 8px;
    background: #fbfcfd;
}

/* Tutto in colonna, compresi i bottoni: le tre figure stanno affiancate, e in
   un terzo di modale due campi sulla stessa riga diventano due caselle in cui
   non si legge nemmeno il segnaposto. */
.azioni { display: flex; flex-direction: column; gap: 6px; }
.azioni .btn { width: 100%; }
.error { margin: 0; }
</style>
