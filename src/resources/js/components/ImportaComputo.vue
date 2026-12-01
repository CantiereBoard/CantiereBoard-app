<script setup>
import { ref, computed } from 'vue';
import api from '../lib/api';
import { formatEuro } from '../lib/format';

/**
 * Importazione di un computo metrico, in due passi.
 *
 * Il primo legge il file e fa vedere cosa il server ha capito; il secondo
 * scrive. In mezzo c'è la domanda che il sistema non può decidere da solo: a
 * quale impresa dell'anagrafica corrisponde «Rossi srl» scritto nel file.
 * Indovinare sarebbe comodo e sbagliato — legare cento lavorazioni all'impresa
 * sbagliata è un danno che si scopre settimane dopo.
 *
 * Il file si manda due volte, una per passo: costa una rilettura e fa sì che
 * il server resti l'unico a interpretarlo.
 */
const props = defineProps({
    ganttId: { type: [Number, String], required: true },
    // Se su questo cantiere si parla di soldi. Spenta, le lavorazioni si
    // importano lo stesso — sono il resto del foglio — ma le cifre no, e non
    // si annuncia un valore complessivo che poi non verrebbe salvato.
    conEconomia: { type: Boolean, default: true },
});

const emit = defineEmits(['chiudi', 'importato']);

const passo = ref('scelta');   // 'scelta' | 'anteprima' | 'fatto'
const file = ref(null);
const analisi = ref(null);
const abbinamenti = ref({});
const esito = ref(null);
const errore = ref('');
const occupato = ref(false);

const NOMI_COLONNE = {
    nome: 'Lavorazione',
    descrizione: 'Descrizione',
    inizio: 'Inizio',
    fine: 'Fine',
    costo: 'Costo',
    assegnatario: 'Impresa o artigiano',
};

function scegliFile(evento) {
    file.value = evento.target.files?.[0] ?? null;
}

async function analizza() {
    if (!file.value) return;

    occupato.value = true;
    errore.value = '';

    try {
        const modulo = new FormData();
        modulo.append('file', file.value);

        const { data } = await api.post(`/gantt/${props.ganttId}/computo/anteprima`, modulo);
        analisi.value = data;

        // Il suggerimento del server è precompilato, il resto no: chi importa
        // deve guardare ogni nome almeno una volta.
        abbinamenti.value = {};
        for (const n of data.nomi) {
            abbinamenti.value[n.nome] = !n.suggerimento ? ''
                : n.suggerimento.tipo === 'da-definire' ? 'da-definire'
                : `${n.suggerimento.tipo}:${n.suggerimento.id}`;
        }

        passo.value = 'anteprima';
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        occupato.value = false;
    }
}

/** Ogni nome trovato dev'essere stato deciso, in un modo o nell'altro. */
const abbinamentiCompleti = computed(() => (
    (analisi.value?.nomi ?? []).every((n) => abbinamenti.value[n.nome])
));

const daCreare = computed(() => (
    Object.values(abbinamenti.value).filter((v) => v === 'nuova-impresa' || v === 'nuovo-artigiano').length
));

/** I nomi che diventano imprese da definire: non entrano in rubrica. */
const daDefinire = computed(() => (
    Object.values(abbinamenti.value).filter((v) => v === 'da-definire').length
));

const totale = computed(() => (
    (analisi.value?.righe ?? []).reduce((somma, r) => somma + (r.costo ?? 0), 0)
));

async function importa() {
    occupato.value = true;
    errore.value = '';

    try {
        const modulo = new FormData();
        modulo.append('file', file.value);

        for (const [nome, scelta] of Object.entries(abbinamenti.value)) {
            modulo.append(`abbinamenti[${nome}]`, scelta);
        }

        const { data } = await api.post(`/gantt/${props.ganttId}/computo`, modulo);
        esito.value = data;
        passo.value = 'fatto';
        emit('importato', data);
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        occupato.value = false;
    }
}

function messaggioDi(e) {
    const errori = e.response?.data?.errors;

    return errori
        ? Object.values(errori).flat().join(' ')
        : (e.response?.data?.messaggio || e.response?.data?.message || 'Operazione non riuscita.');
}
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('chiudi')">
        <div class="modal computo">
            <h3 style="margin-top:0;">Importa un computo metrico</h3>

            <!-- Passo 1: il file -->
            <template v-if="passo === 'scelta'">
                <p class="muted" style="margin-top:0;">
                    Un file CSV con una riga per lavorazione. La prima riga deve contenere
                    le intestazioni, e servono solo le colonne che ti interessano.
                </p>

                <ul class="colonne-attese">
                    <li>
                        <strong>Livello</strong> — <code>1</code> lavorazione, <code>2</code>
                        sotto-lavorazione della prima riga di livello 1 che sta sopra.
                        Vuoto vale 1
                    </li>
                    <!-- L'unica senza la quale la riga non esiste: si vede,
                         invece di stare scritto in una frase sopra che si legge
                         una volta e si dimentica. -->
                    <li class="obbligatoria">
                        <strong>Lavorazione</strong> — il nome
                        <span class="pill">obbligatoria</span>
                    </li>
                    <li><strong>Descrizione</strong> — il testo lungo, finisce nelle note</li>
                    <li><strong>Inizio</strong> — il giorno in cui comincia</li>
                    <li><strong>Fine</strong> — se manca, la lavorazione dura un giorno</li>
                    <li><strong>Costo</strong> — l'importo</li>
                    <li><strong>Impresa o artigiano</strong> — chi la esegue, per nome</li>
                </ul>

                <p class="muted">
                    Se non sai come impostarlo, <strong>esporta</strong> il computo di un
                    programma qualsiasi: quel file è esattamente ciò che si può
                    reimportare, sotto-lavorazioni comprese.
                </p>

                <div class="form-field">
                    <label>File CSV</label>
                    <input type="file" accept=".csv,text/csv,text/plain" @change="scegliFile" />
                </div>

                <p v-if="errore" class="error">{{ errore }}</p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="emit('chiudi')">Annulla</button>
                    <button class="btn" :disabled="!file || occupato" @click="analizza">
                        {{ occupato ? 'Lettura…' : 'Leggi il file' }}
                    </button>
                </div>
            </template>

            <!-- Passo 2: cosa ho capito, e a chi assegnare -->
            <template v-else-if="passo === 'anteprima'">
                <p class="riassunto">
                    <strong>{{ analisi.righe.length }}</strong>
                    {{ analisi.righe.length === 1 ? 'lavorazione trovata' : 'lavorazioni trovate' }}
                    <template v-if="totale && conEconomia">· valore complessivo {{ formatEuro(totale) }}</template>
                    <template v-else-if="totale">
                        · gli importi non verranno importati: su questo cantiere la
                        gestione economica è spenta
                    </template>
                </p>

                <p class="muted" style="margin-top:0;">
                    Colonne riconosciute:
                    <template v-for="(c, i) in analisi.colonne" :key="c">
                        <span class="pill">{{ NOMI_COLONNE[c] ?? c }}</span><span v-if="i < analisi.colonne.length - 1"> </span>
                    </template>
                </p>

                <details v-if="analisi.problemi.length" class="problemi">
                    <summary>{{ analisi.problemi.length }} righe con qualcosa che non torna</summary>
                    <ul>
                        <li v-for="(p, i) in analisi.problemi" :key="i">{{ p }}</li>
                    </ul>
                </details>

                <template v-if="analisi.nomi.length">
                    <h4>A chi assegnarle</h4>
                    <p class="muted" style="margin-top:0;">
                        Nel file ci sono questi nomi. Dimmi a quale anagrafica corrispondono:
                        dove il nome somigliava a qualcosa ho già proposto un abbinamento,
                        ma controllalo — è più facile accorgersi adesso di un errore che fra
                        un mese.
                    </p>

                    <div v-for="n in analisi.nomi" :key="n.nome" class="abbinamento">
                        <div class="chi">
                            <strong>{{ n.nome }}</strong>
                            <small class="muted">
                                {{ n.righe }} {{ n.righe === 1 ? 'lavorazione' : 'lavorazioni' }}
                            </small>
                        </div>

                        <select v-model="abbinamenti[n.nome]">
                            <option value="">— scegli —</option>
                            <option value="ignora">Non assegnare a nessuno</option>
                            <option value="nuova-impresa">➕ Crea l'impresa «{{ n.nome }}»</option>
                            <option value="nuovo-artigiano">➕ Crea l'artigiano «{{ n.nome }}»</option>
                            <option value="da-definire">
                                {{ n.da_definire_esistente
                                    ? `◌ Impresa da definire «${n.nome}» (già nel cantiere)`
                                    : `◌ Crea l'impresa da definire «${n.nome}»` }}
                            </option>

                            <optgroup v-if="analisi.anagrafiche.cantiere.imprese.length" label="Imprese del cantiere">
                                <option v-for="i in analisi.anagrafiche.cantiere.imprese" :key="`ci${i.id}`" :value="`impresa:${i.id}`">
                                    {{ i.nome }}
                                </option>
                            </optgroup>
                            <optgroup v-if="analisi.anagrafiche.cantiere.artigiani.length" label="Artigiani del cantiere">
                                <option v-for="a in analisi.anagrafiche.cantiere.artigiani" :key="`ca${a.id}`" :value="`artigiano:${a.id}`">
                                    {{ a.nome }}
                                </option>
                            </optgroup>
                            <optgroup label="Tutte le imprese">
                                <option v-for="i in analisi.anagrafiche.organizzazione.imprese" :key="`oi${i.id}`" :value="`impresa:${i.id}`">
                                    {{ i.nome }}
                                </option>
                            </optgroup>
                            <optgroup label="Tutti gli artigiani">
                                <option v-for="a in analisi.anagrafiche.organizzazione.artigiani" :key="`oa${a.id}`" :value="`artigiano:${a.id}`">
                                    {{ a.nome }}
                                </option>
                            </optgroup>
                        </select>
                    </div>

                    <p v-if="daCreare" class="muted">
                        {{ daCreare }} {{ daCreare === 1 ? 'anagrafica verrà creata' : 'anagrafiche verranno create' }}
                        e {{ daCreare === 1 ? 'associata' : 'associate' }} a questo cantiere.
                    </p>
                    <p v-if="daDefinire" class="muted">
                        {{ daDefinire === 1 ? 'Un nome resterà' : `${daDefinire} nomi resteranno` }}
                        un'impresa da definire: un nome e un colore sul cantiere, senza entrare
                        in rubrica, da sostituire con l'impresa vera quando sarà scelta. Il
                        diagramma accetterà le imprese da definire, se non lo faceva già.
                    </p>
                </template>

                <p v-if="errore" class="error">{{ errore }}</p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="passo = 'scelta'">Indietro</button>
                    <button
                        class="btn"
                        :disabled="occupato || !analisi.righe.length || !abbinamentiCompleti"
                        @click="importa"
                    >
                        {{ occupato ? 'Importazione…' : `Importa ${analisi.righe.length} lavorazioni` }}
                    </button>
                </div>
            </template>

            <!-- Passo 3: com'è andata -->
            <template v-else>
                <p class="riassunto">
                    Importate <strong>{{ esito.creata }}</strong>
                    {{ esito.creata === 1 ? 'lavorazione' : 'lavorazioni' }}<template v-if="esito.assegnate">,
                    di cui {{ esito.assegnate }} assegnate</template>.
                </p>

                <p class="muted">
                    Le trovi in fondo al diagramma, nell'ordine del file. Quelle senza date
                    restano da collocare nel tempo.
                </p>

                <div class="modal-actions">
                    <button class="btn" @click="emit('chiudi')">Chiudi</button>
                </div>
            </template>
        </div>
    </div>
</template>

<style scoped>
.computo { max-width: 640px; max-height: 90vh; overflow: auto; }

.colonne-attese { margin: 0 0 14px; padding-left: 20px; font-size: 14px; }
.colonne-attese li { padding: 2px 0; }

/* La sola colonna senza la quale la riga non esiste. Si distingue con il colore
   e con una parola, non solo con il grassetto: il grassetto ce l'hanno tutte,
   perché tutte hanno un nome di colonna. */
.colonne-attese li.obbligatoria {
    color: var(--testo, #1c2733);
    background: #fff8e6;
    border-left: 3px solid var(--arancione, #f79009);
    margin-left: -20px;
    padding: 4px 8px 4px 17px;
    border-radius: 0 6px 6px 0;
    list-style: none;
}

.colonne-attese li.obbligatoria .pill {
    background: var(--arancione, #f79009);
    color: #fff;
    font-size: .72rem;
    padding: 1px 7px;
    border-radius: 999px;
    margin-left: 6px;
    vertical-align: 1px;
}

.riassunto { margin: 0 0 6px; font-size: 15px; }

.problemi {
    margin: 12px 0;
    padding: 10px 12px;
    background: #fcefd9;
    border-radius: 8px;
    font-size: 13.5px;
}

.problemi summary { cursor: pointer; font-weight: 600; color: var(--arancione); }
.problemi ul { margin: 8px 0 0; padding-left: 18px; }

h4 { margin: 18px 0 4px; font-size: 1rem; }

/* Una riga per nome: su schermo stretto il menu va sotto invece di
   schiacciare il nome dell'impresa a tre lettere. */
.abbinamento {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 9px 0;
    border-top: 1px solid var(--border);
}

.abbinamento .chi { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.abbinamento .chi strong { overflow-wrap: anywhere; }
.abbinamento select { flex: 0 1 280px; min-width: 0; }

@media (max-width: 640px) {
    .abbinamento { flex-direction: column; align-items: stretch; gap: 6px; }
    .abbinamento select { flex: none; width: 100%; }
}
</style>
