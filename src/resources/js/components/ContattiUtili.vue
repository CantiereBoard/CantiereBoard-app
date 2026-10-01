<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import SceltaAnagrafica from './SceltaAnagrafica.vue';
import NomeAnagrafica from './NomeAnagrafica.vue';

/**
 * I contatti utili del cantiere: chi c'entra senza lavorarci.
 *
 * L'amministratore del condominio, il custode che apre il cancello, l'ufficio
 * tecnico del Comune, il vicino con cui si è concordato il passaggio, il
 * noleggiatore della gru. Sono numeri che oggi stanno su un foglietto o nella
 * rubrica del telefono di una persona sola, e che servono proprio nel giorno in
 * cui quella persona è in ferie.
 *
 * ## Due modi di aggiungere, e perché il secondo non tocca l'anagrafica
 *
 * **Dall'anagrafica**: un'impresa, un artigiano o un tecnico già registrati,
 * che su questo cantiere non lavorano ma serve poter sentire. Nome e recapiti
 * restano quelli dell'anagrafica — se cambiano lì, cambiano anche qui.
 *
 * **Scritto a mano**: tutto il resto, con i dati addosso al cantiere. Non
 * finisce nell'anagrafica dello studio, ed è il punto della funzione: quella è
 * condivisa fra tutte le commesse e si tiene in ordine, mentre il custode di
 * via Tuscolana lì dentro non ci va.
 *
 * In tutti e due i casi si scrivono il **ruolo** — cosa c'entra con *questo*
 * cantiere — e una **nota**, che è il campo che in cantiere serve più di tutti:
 * «risponde solo il mattino», «chiedere di Luisa», «le chiavi le tiene lui».
 *
 * La sezione la vede chiunque veda il cantiere; la scrive chi può scrivere.
 * Nelle pagine pubbliche non compare: quelle espongono lo stato documentale,
 * non la rubrica.
 */
const props = defineProps({
    cantiereId: { type: [String, Number], required: true },
    /** Le anagrafiche fra cui scegliere, già pronte per la casella di ricerca. */
    voci: { type: Array, default: () => [] },
    modificabile: { type: Boolean, default: false },
});

const emit = defineEmits(['aggiornati']);

const contatti = ref([]);
const caricamento = ref(true);
const form = ref(null);
const salvando = ref(false);
const errore = ref('');
const senzaRisultati = ref(false);

function vuoto() {
    return {
        id: null,
        // 'anagrafica' oppure 'mano': è la sola scelta che cambia il modulo.
        modo: 'anagrafica',
        scelta: '',
        ruolo: '',
        ragione_sociale: '',
        nome: '',
        cognome: '',
        telefono: '',
        email: '',
        pec: '',
        partita_iva: '',
        codice_fiscale: '',
        indirizzo: '',
        comune: '',
        nota: '',
    };
}

async function carica() {
    try {
        contatti.value = (await api.get(`/cantieri/${props.cantiereId}/contatti`)).data;
    } finally {
        caricamento.value = false;
    }
}
onMounted(carica);

function aggiungi() {
    errore.value = '';
    form.value = vuoto();
}

function modifica(c) {
    errore.value = '';
    form.value = {
        ...vuoto(),
        id: c.id,
        modo: c.anagrafica_type ? 'anagrafica' : 'mano',
        scelta: c.anagrafica_type ? `${c.anagrafica_type}:${c.anagrafica_id}` : '',
        ruolo: c.ruolo ?? '',
        ragione_sociale: c.ragione_sociale ?? '',
        nome: c.nome ?? '',
        cognome: c.cognome ?? '',
        telefono: c.telefono ?? '',
        email: c.email ?? '',
        pec: c.pec ?? '',
        partita_iva: c.partita_iva ?? '',
        codice_fiscale: c.codice_fiscale ?? '',
        indirizzo: c.indirizzo ?? '',
        comune: c.comune ?? '',
        nota: c.nota ?? '',
    };
}

const corpo = computed(() => {
    const f = form.value;
    if (!f) return {};

    if (f.modo === 'anagrafica') {
        const [tipo, id] = String(f.scelta).split(':');

        return { anagrafica_type: tipo, anagrafica_id: id, ruolo: f.ruolo, nota: f.nota };
    }

    const { id, modo, scelta, ...dati } = f;

    return dati;
});

async function salva() {
    if (form.value.modo === 'anagrafica' && !form.value.scelta) {
        errore.value = "Scegli l'anagrafica, oppure passa a «scrivo io i dati».";

        return;
    }

    salvando.value = true;
    errore.value = '';

    try {
        const url = form.value.id
            ? `/cantieri/${props.cantiereId}/contatti/${form.value.id}`
            : `/cantieri/${props.cantiereId}/contatti`;

        const risposta = form.value.id ? await api.put(url, corpo.value) : await api.post(url, corpo.value);

        contatti.value = risposta.data;
        form.value = null;
        emit('aggiornati', contatti.value);
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : (e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvando.value = false;
    }
}

async function elimina(c) {
    if (!confirm(`Togliere «${c.etichetta}» dai contatti di questo cantiere?`)) return;

    contatti.value = (await api.delete(`/cantieri/${props.cantiereId}/contatti/${c.id}`)).data;
    emit('aggiornati', contatti.value);
}

/** I dati scritti a mano che non stanno nelle colonne: si leggono sotto il nome. */
function dettagli(c) {
    if (c.anagrafica_type) return '';

    return [c.partita_iva && `P. IVA ${c.partita_iva}`, c.codice_fiscale, c.indirizzo, c.comune, c.pec]
        .filter(Boolean)
        .join(' · ');
}

function telefonabile(numero) {
    return String(numero ?? '').replace(/\s/g, '');
}
</script>

<template>
    <div class="card contatti-utili">
        <div class="toolbar" style="margin-bottom:8px;">
            <div>
                <h3 style="margin:0;">Contatti utili</h3>
                <p class="muted spiega">
                    Chi c'entra con il cantiere senza lavorarci: l'amministratore di
                    condominio, il custode, l'ufficio tecnico, il vicino. Si prendono
                    dall'anagrafica o si scrivono qui, e in quel caso
                    <strong>restano solo su questo cantiere</strong>.
                </p>
            </div>
            <button v-if="modificabile" class="btn" @click="aggiungi">+ Nuovo contatto</button>
        </div>

        <p v-if="caricamento" class="muted">Caricamento…</p>

        <p v-else-if="!contatti.length" class="muted vuoto">
            Nessun contatto. <template v-if="modificabile">Il primo si aggiunge col pulsante qui sopra.</template>
        </p>

        <table v-else>
            <thead>
                <tr>
                    <th>Chi</th>
                    <th>Ruolo</th>
                    <th>Telefono</th>
                    <th>Email</th>
                    <th>Nota</th>
                    <th v-if="modificabile" aria-label="Azioni"></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="c in contatti" :key="c.id">
                    <td>
                        <!-- Chi viene dall'anagrafica apre la sua scheda, come il
                             suo nome fa in ogni altra pagina. -->
                        <strong>
                            <NomeAnagrafica
                                :tipo="c.anagrafica_type"
                                :id="c.anagrafica_id"
                                :nome="c.etichetta"
                            />
                        </strong>
                        <span v-if="c.anagrafica_type" class="pill">in anagrafica</span>
                        <div v-if="dettagli(c)" class="muted piccolo">{{ dettagli(c) }}</div>
                    </td>
                    <td data-label="Ruolo">{{ c.ruolo || '—' }}</td>
                    <td data-label="Telefono">
                        <a v-if="c.recapito_telefono" :href="`tel:${telefonabile(c.recapito_telefono)}`">
                            {{ c.recapito_telefono }}
                        </a>
                        <span v-else class="muted">—</span>
                    </td>
                    <td data-label="Email">
                        <a v-if="c.recapito_email" :href="`mailto:${c.recapito_email}`">{{ c.recapito_email }}</a>
                        <span v-else class="muted">—</span>
                    </td>
                    <td data-label="Nota" class="nota">{{ c.nota }}</td>
                    <td v-if="modificabile" style="text-align:right; white-space:nowrap;">
                        <button class="btn btn-light btn-sm" @click="modifica(c)">Modifica</button>
                        <button class="btn btn-danger btn-sm" @click="elimina(c)">Elimina</button>
                    </td>
                </tr>
            </tbody>
        </table>

        <div v-if="form" class="modal-backdrop" @click.self="form = null">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica contatto' : 'Nuovo contatto utile' }}</h3>

                <!-- La scelta sta in cima perché decide tutto il resto del modulo. -->
                <div class="scelta-modo">
                    <label class="spunta">
                        <input v-model="form.modo" type="radio" value="anagrafica" />
                        È già in anagrafica
                    </label>
                    <label class="spunta">
                        <input v-model="form.modo" type="radio" value="mano" />
                        Scrivo io i dati
                    </label>
                </div>

                <template v-if="form.modo === 'anagrafica'">
                    <div class="form-field">
                        <label>Impresa, artigiano o tecnico *</label>
                        <SceltaAnagrafica
                            v-model="form.scelta"
                            :voci="voci"
                            v-model:senza-risultati="senzaRisultati"
                            segnaposto="Scrivi o scegli dall'anagrafica…"
                        />
                        <small v-if="senzaRisultati" class="muted">
                            Non è in anagrafica: passa a «scrivo io i dati», così resta
                            solo su questo cantiere.
                        </small>
                        <small v-else class="muted">
                            Nome e recapiti restano quelli dell'anagrafica: se cambiano lì,
                            cambiano anche qui.
                        </small>
                    </div>
                </template>

                <template v-else>
                    <div class="form-field">
                        <label>Ragione sociale</label>
                        <input v-model="form.ragione_sociale" placeholder="Condominio Via Tuscolana 10" />
                    </div>
                    <div class="form-row">
                        <div class="form-field">
                            <label>Nome</label>
                            <input v-model="form.nome" />
                        </div>
                        <div class="form-field">
                            <label>Cognome</label>
                            <input v-model="form.cognome" />
                        </div>
                    </div>
                    <small class="muted avviso-nome">
                        Serve almeno la ragione sociale oppure il nome e il cognome.
                        Questi dati <strong>non entrano nell'anagrafica dello studio</strong>.
                    </small>

                    <div class="form-row">
                        <div class="form-field">
                            <label>Telefono</label>
                            <input v-model="form.telefono" placeholder="333 1234567" />
                        </div>
                        <div class="form-field">
                            <label>Email</label>
                            <input v-model="form.email" type="email" />
                        </div>
                    </div>

                    <!-- Il resto sta sotto: su un custode non si riempie, su un
                         fornitore con partita IVA serve tutto. -->
                    <details class="altri-dati">
                        <summary>Altri dati</summary>
                        <div class="form-row">
                            <div class="form-field">
                                <label>PEC</label>
                                <input v-model="form.pec" type="email" />
                            </div>
                            <div class="form-field">
                                <label>Partita IVA</label>
                                <input v-model="form.partita_iva" />
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-field">
                                <label>Codice fiscale</label>
                                <input v-model="form.codice_fiscale" />
                            </div>
                            <div class="form-field">
                                <label>Comune</label>
                                <input v-model="form.comune" />
                            </div>
                        </div>
                        <div class="form-field">
                            <label>Indirizzo</label>
                            <input v-model="form.indirizzo" />
                        </div>
                    </details>
                </template>

                <div class="form-field">
                    <label>Ruolo su questo cantiere</label>
                    <input v-model="form.ruolo" maxlength="120"
                           placeholder="Amministratore di condominio, custode, ufficio tecnico…" />
                </div>

                <div class="form-field">
                    <label>Nota</label>
                    <textarea v-model="form.nota" rows="2"
                              placeholder="Risponde solo il mattino. Le chiavi le tiene lui."></textarea>
                </div>

                <p v-if="errore" class="error">{{ errore }}</p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="form = null">Annulla</button>
                    <button class="btn" :disabled="salvando">{{ salvando ? 'Salvataggio…' : 'Salva' }}</button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
.spiega { margin: 3px 0 0; max-width: 640px; }
.vuoto { margin: 4px 0 0; }
.piccolo { font-size: .82rem; }
.nota { white-space: pre-line; font-size: .9rem; }
/* «in anagrafica» su una riga sola: spezzata in due sembra un'altra cosa. */
.pill { white-space: nowrap; }

/* La scelta fra le due specie: due pastiglie in fila, non una tendina — sono
   due e si vedono entrambe senza aprire niente. */
.scelta-modo { display: flex; gap: 16px; margin: 0 0 14px; }
.scelta-modo .spunta { display: flex; align-items: center; gap: 6px; cursor: pointer; }
.scelta-modo input { width: auto; margin: 0; }

.avviso-nome { display: block; margin: -4px 0 12px; }

.altri-dati { margin-bottom: 12px; }
.altri-dati summary { cursor: pointer; font-size: .88rem; color: var(--primary); margin-bottom: 8px; }
</style>
