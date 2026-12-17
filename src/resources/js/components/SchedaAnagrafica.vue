<script setup>
import { ref, watch } from 'vue';
import api from '../lib/api';
import Recapito from './Recapito.vue';
import TestoConLink from './TestoConLink.vue';

/**
 * La scheda di un'impresa, di un artigiano o di un tecnico, in un modale.
 *
 * Si apre dal nome, ovunque compaia: in una lavorazione, in un preventivo, fra
 * i presenti a un verbale, nella checklist della sicurezza. Risponde alla
 * domanda che viene subito dopo aver letto quel nome — «e adesso chi chiamo?»
 * — senza far uscire dalla pagina su cui si sta lavorando.
 *
 * Solo anagrafica e recapiti: niente documenti, niente cantieri, niente
 * importi. Chi vuole quelli ha le pagine che li contengono, e una scheda che
 * prova a dire tutto diventa una pagina che non si legge.
 *
 * Il modale **non modifica niente**: da qui si legge e si telefona. Le
 * modifiche stanno nell'elenco dell'anagrafica, dove c'è anche il resto.
 */
const props = defineProps({
    tipo: { type: String, required: true }, // impresa | artigiano | tecnico
    id: { type: [String, Number], required: true },
    /** Il nome già noto a chi apre: si mostra subito, prima che arrivi il resto. */
    nome: { type: String, default: '' },
});

const emit = defineEmits(['close']);

const scheda = ref(null);
const caricamento = ref(true);
const errore = ref('');

const NOMI_TIPO = { impresa: 'Impresa', artigiano: 'Artigiano', tecnico: 'Tecnico', contatto: 'Contatto del cantiere' };

async function carica() {
    caricamento.value = true;
    errore.value = '';

    try {
        // Un contatto utile con i dati suoi non è un'anagrafica: lo cita una
        // nota con @, e la sua scheda ha un indirizzo suo. La forma è la stessa.
        const indirizzo = props.tipo === 'contatto'
            ? `/contatti-cantiere/${props.id}/scheda`
            : `/anagrafiche/${props.tipo}/${props.id}`;
        scheda.value = (await api.get(indirizzo)).data;
    } catch (e) {
        // Il 403 qui non è un errore da nascondere: dice una cosa precisa, cioè
        // che questa anagrafica non lavora su nessuno dei cantieri di chi
        // guarda. Scriverlo evita che sembri un guasto.
        errore.value = e.response?.data?.message || 'Scheda non disponibile.';
    } finally {
        caricamento.value = false;
    }
}

watch(() => [props.tipo, props.id], carica, { immediate: true });
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('close')">
        <div class="modal scheda" role="dialog" aria-modal="true">
            <div class="testa">
                <div>
                    <span class="tipo">{{ NOMI_TIPO[tipo] ?? tipo }}</span>
                    <h3>
                        <span v-if="scheda?.colore" class="pallino" :style="{ background: scheda.colore }"></span>
                        {{ scheda?.etichetta || nome }}
                        <span v-if="scheda?.archiviato" class="pill">archiviato</span>
                    </h3>
                    <p v-if="scheda?.sottotitolo" class="muted sotto">{{ scheda.sottotitolo }}</p>
                </div>
                <button class="chiudi" aria-label="Chiudi" @click="emit('close')">✕</button>
            </div>

            <p v-if="caricamento" class="muted">Caricamento…</p>
            <p v-else-if="errore" class="error">{{ errore }}</p>

            <template v-else-if="scheda">
                <p v-if="scheda.mansioni.length" class="mansioni">
                    <span v-for="m in scheda.mansioni" :key="m" class="pill">{{ m }}</span>
                </p>

                <!-- I recapiti per primi: sono il motivo per cui si apre. -->
                <div v-if="scheda.referenti.length || scheda.email.length" class="recapiti">
                    <div v-for="(r, i) in scheda.referenti" :key="`r${i}`" class="riga">
                        <span class="chi">
                            {{ r.nome }}
                            <small v-if="r.ruolo" class="muted">{{ r.ruolo }}</small>
                        </span>
                        <Recapito class="valore" tipo="telefono" :valore="r.telefono" />
                    </div>

                    <div v-for="(e, i) in scheda.email" :key="`e${i}`" class="riga">
                        <span class="chi">
                            Email
                            <small v-if="e.etichetta" class="muted">{{ e.etichetta }}</small>
                        </span>
                        <Recapito class="valore" tipo="email" :valore="e.email" />
                    </div>
                </div>
                <p v-else class="muted nessun-recapito">
                    Nessun recapito in anagrafica.
                </p>

                <dl v-if="scheda.dati.length" class="dati">
                    <template v-for="d in scheda.dati" :key="d.etichetta">
                        <dt>{{ d.etichetta }}</dt>
                        <dd>
                            <Recapito v-if="d.tipo" :tipo="d.tipo" :valore="d.valore" />
                            <template v-else>{{ d.valore }}</template>
                        </dd>
                    </template>
                </dl>

                <p v-if="scheda.note" class="note"><TestoConLink :testo="scheda.note" /></p>
            </template>

            <div class="modal-actions">
                <button class="btn btn-light" @click="emit('close')">Chiudi</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.scheda { max-width: 520px; }

.testa { display: flex; align-items: flex-start; gap: 12px; margin-bottom: 14px; }
.testa > div:first-child { flex: 1; min-width: 0; }

.tipo {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #6b7683;
}

h3 { margin: 2px 0 0; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.sotto { margin: 2px 0 0; }

/* Lo stesso colore con cui l'anagrafica dipinge le sue barre nel Gantt: chi lo
   ha in mente da lì ritrova la stessa persona. */
.pallino { width: 11px; height: 11px; border-radius: 50%; flex: none; }

.chiudi {
    border: 0;
    background: none;
    padding: 0 2px;
    font-size: 18px;
    line-height: 1;
    color: #6b7785;
    cursor: pointer;
}

.mansioni { display: flex; flex-wrap: wrap; gap: 4px; margin: 0 0 12px; }

.recapiti { border-top: 1px solid var(--border); }

.riga {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    padding: 8px 0;
    border-bottom: 1px solid #f1f4f7;
}

.chi { display: flex; flex-direction: column; font-size: 13.5px; font-weight: 600; }
.chi small { font-weight: 400; font-size: 12px; }
.valore { font-size: 13.5px; white-space: nowrap; }

.nessun-recapito { border-top: 1px solid var(--border); padding-top: 10px; }

.dati {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 4px 14px;
    margin: 12px 0 0;
    font-size: 13px;
}

dt { color: #6b7785; }
dd { margin: 0; overflow-wrap: anywhere; }

.note {
    margin: 12px 0 0;
    padding-top: 10px;
    border-top: 1px dashed var(--border);
    font-size: 13px;
    white-space: pre-line;
}
</style>
