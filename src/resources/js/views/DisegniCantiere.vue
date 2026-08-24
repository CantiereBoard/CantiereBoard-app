<script setup>
import { ref, computed, onMounted, defineAsyncComponent } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { formatDataOra, formatDimensione } from '../lib/format';
import Avviso from '../components/Avviso.vue';

/**
 * Il visualizzatore si scarica solo quando si apre un disegno.
 *
 * Si porta dietro three.js e il lettore di DXF: oltre un megabyte di codice che
 * non ha senso far scaricare a chi apre l'applicazione per guardare le
 * scadenze, tanto più che il modulo disegni non ce l'hanno tutti. Con
 * l'importazione asincrona diventa un pezzo a parte, che arriva al primo
 * disegno aperto e resta in cache per quelli dopo.
 */
const VisualizzatoreDisegno = defineAsyncComponent(
    () => import('../components/VisualizzatoreDisegno.vue')
);

/**
 * I disegni di un cantiere: l'elenco delle tavole e quella che si sta guardando.
 *
 * Si guarda e basta. Chi disegna lo fa nel proprio CAD, e un secondo posto dove
 * modificare le tavole vorrebbe dire due versioni dello stesso disegno che
 * divergono senza che nessuno se ne accorga. Qui si carica, si guarda, si
 * scarica l'originale per lavorarci altrove.
 *
 * Nemmeno la sostituzione esiste: una tavola aggiornata è un disegno nuovo e si
 * carica come tale. Sovrascrivere la riga cancellerebbe la revisione
 * precedente, che è esattamente quello che serve quando in cantiere qualcuno
 * sta ancora lavorando sulla versione di prima.
 */
const props = defineProps({ id: { type: [String, Number], required: true } });

const auth = useAuthStore();

const disegni = ref([]);
const converteDwg = ref(true);
const caricando = ref(true);
const avviso = ref(null);

// Il disegno aperto, completo dello stato dei livelli.
const aperto = ref(null);
const inApertura = ref(false);

// Il modulo di caricamento, aperto solo quando serve.
const nuovo = ref(null);
const salvando = ref(false);

// La rinomina avviene nella riga stessa: aprire una finestra per cambiare una
// parola è un giro lungo per un gesto corto.
const inModifica = ref(null);

const formati = computed(() => (converteDwg.value ? '.dwg,.dxf' : '.dxf'));

onMounted(carica);

async function carica() {
    caricando.value = true;

    try {
        const { data } = await api.get(`/cantieri/${props.id}/disegni`);
        disegni.value = data.disegni;
        converteDwg.value = data.converte_dwg;
    } catch (e) {
        // Il 403 qui vuol dire «il modulo non è in uso su questo cantiere»:
        // non è un errore da mostrare, è una parte di pagina che non c'è.
        if (e.response?.status !== 403) {
            avviso.value = { testo: 'Non riesco a caricare i disegni.', tipo: 'errore' };
        }
    } finally {
        caricando.value = false;
    }
}

async function apri(disegno) {
    inApertura.value = true;

    try {
        const { data } = await api.get(`/disegni/${disegno.id}`);
        aperto.value = data;
    } catch (e) {
        avviso.value = { testo: 'Non riesco ad aprire questo disegno.', tipo: 'errore' };
    } finally {
        inApertura.value = false;
    }
}

function apriCaricamento() {
    nuovo.value = { file: null, nome: '', descrizione: '' };
}

function scegliFile(evento) {
    const file = evento.target.files[0] ?? null;
    nuovo.value.file = file;

    // Il nome del file è quasi sempre una sigla («TAV_03_REV_B»): si propone,
    // perché è meglio di niente, ma resta lì da riscrivere.
    if (file && !nuovo.value.nome) {
        nuovo.value.nome = file.name.replace(/\.(dwg|dxf)$/i, '');
    }
}

async function salva() {
    if (!nuovo.value.file) return;

    salvando.value = true;
    avviso.value = null;

    const modulo = new FormData();
    modulo.append('file', nuovo.value.file);
    modulo.append('nome', nuovo.value.nome);

    if (nuovo.value.descrizione) {
        modulo.append('descrizione', nuovo.value.descrizione);
    }

    try {
        const { data } = await api.post(`/cantieri/${props.id}/disegni`, modulo);
        disegni.value = [data, ...disegni.value];
        nuovo.value = null;
        avviso.value = { testo: 'Disegno caricato.', tipo: 'ok' };

        // Chi carica un disegno lo vuole vedere: è il modo più rapido per
        // accorgersi che è la tavola sbagliata.
        await apri(data);
    } catch (e) {
        // Il messaggio della conversione fallita è scritto per essere letto —
        // dice cosa fare — e va mostrato tale e quale.
        avviso.value = {
            testo: e.response?.data?.errors?.file?.[0]
                || e.response?.data?.message
                || 'Caricamento non riuscito.',
            tipo: 'errore',
        };
    } finally {
        salvando.value = false;
    }
}

function iniziaModifica(disegno) {
    inModifica.value = { id: disegno.id, nome: disegno.nome, descrizione: disegno.descrizione || '' };
}

async function salvaModifica() {
    try {
        const { data } = await api.put(`/disegni/${inModifica.value.id}`, {
            nome: inModifica.value.nome,
            descrizione: inModifica.value.descrizione || null,
        });

        disegni.value = disegni.value.map((d) => (d.id === data.id ? { ...d, ...data } : d));

        if (aperto.value?.id === data.id) {
            aperto.value = { ...aperto.value, nome: data.nome, descrizione: data.descrizione };
        }

        inModifica.value = null;
    } catch (e) {
        avviso.value = { testo: 'Non riesco a salvare il nome.', tipo: 'errore' };
    }
}

async function elimina(disegno) {
    if (!confirm(`Elimino «${disegno.nome}»? Sparisce anche il file caricato.`)) return;

    try {
        await api.delete(`/disegni/${disegno.id}`);
        disegni.value = disegni.value.filter((d) => d.id !== disegno.id);

        if (aperto.value?.id === disegno.id) {
            aperto.value = null;
        }
    } catch (e) {
        avviso.value = { testo: 'Non riesco a eliminare il disegno.', tipo: 'errore' };
    }
}

/**
 * L'originale si scarica con il token, come ogni altro allegato: passa
 * dall'API e non da un indirizzo statico, quindi serve il giro del blob.
 */
async function scaricaOriginale(disegno) {
    try {
        const risposta = await api.get(`/disegni/${disegno.id}/originale`, { responseType: 'blob' });
        const url = URL.createObjectURL(risposta.data);
        const link = document.createElement('a');

        link.href = url;
        link.download = disegno.nome_file;
        link.click();

        URL.revokeObjectURL(url);
    } catch (e) {
        avviso.value = { testo: 'Non riesco a scaricare il file.', tipo: 'errore' };
    }
}
</script>

<template>
    <div>
        <Avviso v-if="avviso" :testo="avviso.testo" :tipo="avviso.tipo" :durata="avviso.tipo === 'ok' ? 3000 : 0"
                @chiudi="avviso = null" />

        <div class="card">
            <div class="toolbar" style="margin-bottom:6px;">
                <h3 style="margin:0;">Disegni</h3>
                <button v-if="auth.canWrite && !nuovo" class="btn btn-sm" @click="apriCaricamento">+ Carica disegno</button>
            </div>

            <form v-if="nuovo" class="caricamento" @submit.prevent="salva">
                <div class="form-field">
                    <label>File * <span class="muted">({{ converteDwg ? 'DWG o DXF' : 'DXF' }}, fino a 50 MB)</span></label>
                    <input type="file" :accept="formati" required @change="scegliFile" />
                    <p v-if="!converteDwg" class="muted nota">
                        Questo server non converte i DWG. Dal tuo CAD: <em>Salva con nome</em> → DXF,
                        e carica quello.
                    </p>
                </div>

                <div class="form-field">
                    <label>Nome</label>
                    <input v-model="nuovo.nome" placeholder="Es. Pianta piano terra" />
                </div>

                <div class="form-field">
                    <label>Descrizione</label>
                    <textarea v-model="nuovo.descrizione" rows="2" placeholder="Facoltativa"></textarea>
                </div>

                <div style="display:flex; gap:8px;">
                    <button class="btn" :disabled="salvando || !nuovo.file">
                        {{ salvando ? 'Carico e converto…' : 'Carica' }}
                    </button>
                    <button type="button" class="btn btn-light" :disabled="salvando" @click="nuovo = null">Annulla</button>
                </div>

                <p v-if="salvando" class="muted nota">
                    Un DWG grande può metterci qualche decina di secondi: si converte adesso, una volta sola.
                </p>
            </form>

            <p v-if="caricando" class="muted">Carico…</p>

            <p v-else-if="!disegni.length" class="muted">
                Nessun disegno.
                <template v-if="auth.canWrite">Carica la prima tavola per guardarla senza aprire il CAD.</template>
            </p>

            <table v-else>
                <thead>
                    <tr>
                        <th>Disegno</th>
                        <th>Formato</th>
                        <th>Caricato da</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="d in disegni" :key="d.id" :class="{ corrente: aperto?.id === d.id }">
                        <td>
                            <template v-if="inModifica?.id === d.id">
                                <input v-model="inModifica.nome" @keyup.enter="salvaModifica" @keyup.esc="inModifica = null" />
                                <a href="#" style="margin-left:6px; font-size:.82rem;" @click.prevent="salvaModifica">Salva</a>
                            </template>
                            <template v-else>
                                <a href="#" @click.prevent="apri(d)"><strong>{{ d.nome }}</strong></a>
                                <div v-if="d.descrizione" class="muted piccolo">{{ d.descrizione }}</div>
                                <div class="muted piccolo">{{ d.nome_file }} · {{ formatDimensione(d.dimensione) }}</div>
                            </template>
                        </td>
                        <td><span class="pill">{{ d.formato.toUpperCase() }}</span></td>
                        <td class="muted">
                            <div>{{ d.caricato_da ?? 'utente eliminato' }}</div>
                            <div class="piccolo">{{ formatDataOra(d.created_at) }}</div>
                        </td>
                        <td class="azioni-riga">
                            <button class="btn btn-light btn-sm" @click="apri(d)">Apri</button>
                            <button class="btn btn-light btn-sm" @click="scaricaOriginale(d)">Scarica</button>
                            <template v-if="auth.canWrite">
                                <button class="btn btn-light btn-sm" @click="iniziaModifica(d)">Rinomina</button>
                                <button class="btn btn-light btn-sm" @click="elimina(d)">Elimina</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="inApertura" class="card muted">Apro il disegno…</div>

        <div v-if="aperto" class="card">
            <div class="toolbar" style="margin-bottom:8px;">
                <div>
                    <h3 style="margin:0;">{{ aperto.nome }}</h3>
                    <div v-if="aperto.descrizione" class="muted piccolo">{{ aperto.descrizione }}</div>
                    <div class="muted piccolo">
                        Caricato da {{ aperto.caricato_da ?? 'utente eliminato' }}
                        il {{ formatDataOra(aperto.created_at) }}
                    </div>
                </div>
                <button class="btn btn-light btn-sm" @click="aperto = null">Chiudi</button>
            </div>

            <!-- La chiave rimonta il visualizzatore quando si passa a un'altra
                 tavola: una scena vecchia mezza smontata è peggio di un'attesa. -->
            <VisualizzatoreDisegno :key="aperto.id" :disegno="aperto" />
        </div>
    </div>
</template>

<style scoped>
.caricamento { border-bottom: 1px dashed var(--border); padding-bottom: 12px; margin-bottom: 12px; }
.nota { font-size: .85rem; margin: 6px 0 0; }
.piccolo { font-size: .82rem; }
.azioni-riga { white-space: nowrap; }
.azioni-riga .btn { margin-left: 4px; }
tr.corrente { background: #eef3fa; }
</style>
