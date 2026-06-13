<script setup>
import { ref, onMounted } from 'vue';
import QrcodeVue from 'qrcode.vue';
import api from '../lib/api';
import StatoDot from '../components/StatoDot.vue';
import ShareModal from '../components/ShareModal.vue';

const condividi = ref(false);
const generandoToken = ref(false);
const mostraQr = ref(false);
const qrWrap = ref(null);

function urlPubblico(token) {
    return `${window.location.origin}/pub/${token}`;
}

function scaricaQr() {
    const canvas = qrWrap.value?.querySelector('canvas');
    if (!canvas) return;
    const a = document.createElement('a');
    a.href = canvas.toDataURL('image/png');
    a.download = `qr-cantiere-${props.id}.png`;
    a.click();
}

async function generaToken() {
    generandoToken.value = true;
    try {
        const res = await api.post(`/cantieri/${props.id}/token-pubblico`);
        checklist.value.cantiere.token_pubblico = res.data.token_pubblico;
    } finally {
        generandoToken.value = false;
    }
}

async function revocaToken() {
    if (!confirm('Revocare il link pubblico? Chi ha il vecchio link non potrà più accedere.')) return;
    await api.delete(`/cantieri/${props.id}/token-pubblico`);
    checklist.value.cantiere.token_pubblico = null;
}

async function copiaLink(token) {
    await navigator.clipboard.writeText(urlPubblico(token));
}

const props = defineProps({ id: { type: [String, Number], required: true } });

const checklist = ref(null);
const loading = ref(true);

// Anagrafiche disponibili per l'associazione
const impreseDisponibili = ref([]);
const artigianiDisponibili = ref([]);
const nuovaImpresa = ref({ impresa_id: '', ruolo: 'esecutrice' });
const nuovoArtigiano = ref({ artigiano_id: '' });

// Modale upload (documento tipizzato della checklist)
const upload = ref(null); // { documentable_type, documentable_id, document_type_id, nome }
const uploadForm = ref({ file: null, data_scadenza: '', note: '' });
const uploading = ref(false);

// Modale allegato libero (senza tipo predefinito)
const allegato = ref(null); // { documentable_type, documentable_id, label }
const allegatoForm = ref({ titolo: '', file: null, data_scadenza: '', note: '' });
const salvandoAllegato = ref(false);

async function loadChecklist() {
    checklist.value = (await api.get(`/cantieri/${props.id}/checklist`)).data;
    loading.value = false;
}

async function loadAnagrafiche() {
    impreseDisponibili.value = (await api.get('/imprese')).data;
    artigianiDisponibili.value = (await api.get('/artigiani')).data;
}

onMounted(async () => {
    await Promise.all([loadChecklist(), loadAnagrafiche()]);
});

async function associaImpresa() {
    if (!nuovaImpresa.value.impresa_id) return;
    await api.post(`/cantieri/${props.id}/imprese`, nuovaImpresa.value);
    nuovaImpresa.value = { impresa_id: '', ruolo: 'esecutrice' };
    await loadChecklist();
}

async function rimuoviImpresa(impresaId) {
    if (!confirm('Rimuovere l\'impresa da questo cantiere? I documenti collegati verranno eliminati.')) return;
    await api.delete(`/cantieri/${props.id}/imprese/${impresaId}`);
    await loadChecklist();
}

async function associaArtigiano() {
    if (!nuovoArtigiano.value.artigiano_id) return;
    await api.post(`/cantieri/${props.id}/artigiani`, nuovoArtigiano.value);
    nuovoArtigiano.value = { artigiano_id: '' };
    await loadChecklist();
}

async function rimuoviArtigiano(artigianoId) {
    if (!confirm('Rimuovere l\'artigiano da questo cantiere? I documenti collegati verranno eliminati.')) return;
    await api.delete(`/cantieri/${props.id}/artigiani/${artigianoId}`);
    await loadChecklist();
}

function apriUpload(sezione, casella) {
    upload.value = {
        documentable_type: sezione.tipo,
        documentable_id: sezione.entita.id,
        document_type_id: casella.document_type.id,
        nome: casella.document_type.nome,
    };
    uploadForm.value = { file: null, data_scadenza: '', note: '' };
}

function onFile(e) {
    uploadForm.value.file = e.target.files[0];
}

async function salvaUpload() {
    if (!uploadForm.value.file) return;
    uploading.value = true;
    try {
        const fd = new FormData();
        fd.append('document_type_id', upload.value.document_type_id);
        fd.append('documentable_type', upload.value.documentable_type);
        fd.append('documentable_id', upload.value.documentable_id);
        fd.append('cantiere_id', props.id);
        fd.append('file', uploadForm.value.file);
        if (uploadForm.value.data_scadenza) fd.append('data_scadenza', uploadForm.value.data_scadenza);
        if (uploadForm.value.note) fd.append('note', uploadForm.value.note);
        await api.post('/documents', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        upload.value = null;
        await loadChecklist();
    } finally {
        uploading.value = false;
    }
}

function apriAllegato(sezione) {
    allegato.value = {
        documentable_type: sezione.tipo,
        documentable_id: sezione.entita.id,
        label: sezione.entita.label,
    };
    allegatoForm.value = { titolo: '', file: null, data_scadenza: '', note: '' };
}

function onFileAllegato(e) {
    allegatoForm.value.file = e.target.files[0];
}

async function salvaAllegato() {
    if (!allegatoForm.value.file || !allegatoForm.value.titolo) return;
    salvandoAllegato.value = true;
    try {
        const fd = new FormData();
        fd.append('titolo', allegatoForm.value.titolo);
        fd.append('documentable_type', allegato.value.documentable_type);
        fd.append('documentable_id', allegato.value.documentable_id);
        fd.append('cantiere_id', props.id);
        fd.append('file', allegatoForm.value.file);
        if (allegatoForm.value.data_scadenza) fd.append('data_scadenza', allegatoForm.value.data_scadenza);
        if (allegatoForm.value.note) fd.append('note', allegatoForm.value.note);
        await api.post('/documents', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        allegato.value = null;
        await loadChecklist();
    } finally {
        salvandoAllegato.value = false;
    }
}

async function scaricaDocumento(docId, nomeFile) {
    const res = await api.get(`/documents/${docId}/download`, { responseType: 'blob' });
    const url = window.URL.createObjectURL(res.data);
    const a = document.createElement('a');
    a.href = url;
    a.download = nomeFile || 'documento';
    a.click();
    window.URL.revokeObjectURL(url);
}

async function eliminaDocumento(docId) {
    if (!confirm('Eliminare questo documento?')) return;
    await api.delete(`/documents/${docId}`);
    await loadChecklist();
}

const ruoloLabels = { affidataria: 'Affidataria', esecutrice: 'Esecutrice', subappaltatrice: 'Subappaltatrice', altro: 'Altro' };
</script>

<template>
    <div v-if="loading" class="empty">Caricamento…</div>
    <div v-else-if="checklist">
        <router-link :to="{ name: 'cantieri' }" class="muted">← Tutti i cantieri</router-link>
        <div class="toolbar" style="margin-top:8px;">
            <div>
                <h1>{{ checklist.cantiere.nome }}</h1>
                <p class="subtitle" style="margin:0;">
                    Stato cantiere: <span class="pill">{{ checklist.cantiere.stato }}</span>
                </p>
            </div>
            <div style="display:flex; align-items:center; gap:10px;">
                <span v-if="checklist.riepilogo.in_regola" class="badge badge-verde">Documentazione in regola</span>
                <span v-else class="badge badge-rosso">
                    {{ checklist.riepilogo.mancanti_obbligatori }} mancanti · {{ checklist.riepilogo.scaduti }} scaduti
                </span>
                <button class="btn btn-light btn-sm" @click="condividi = true">Condividi cantiere</button>
            </div>
        </div>

        <!-- Gestione link pubblico -->
        <div class="card" style="margin-bottom:20px;">
            <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                <div>
                    <strong style="font-size:.95rem;">Link pubblico</strong>
                    <p class="muted" style="margin:2px 0 0;">Chiunque abbia il link può visualizzare il cantiere e scaricare i documenti.</p>
                </div>
                <div v-if="!checklist.cantiere.token_pubblico">
                    <button class="btn btn-light btn-sm" @click="generaToken" :disabled="generandoToken">
                        {{ generandoToken ? 'Generazione…' : 'Genera link pubblico' }}
                    </button>
                </div>
                <div v-else style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <a :href="urlPubblico(checklist.cantiere.token_pubblico)" target="_blank"
                       class="muted" style="font-size:.82rem; word-break:break-all;">
                        {{ urlPubblico(checklist.cantiere.token_pubblico) }}
                    </a>
                    <button class="btn btn-light btn-sm" @click="copiaLink(checklist.cantiere.token_pubblico)">Copia</button>
                    <button class="btn btn-light btn-sm" @click="mostraQr = !mostraQr">{{ mostraQr ? 'Nascondi QR' : 'QR code' }}</button>
                    <button class="btn btn-light btn-sm" @click="generaToken" :disabled="generandoToken">Rigenera</button>
                    <button class="btn btn-danger btn-sm" @click="revocaToken">Revoca</button>
                </div>
            </div>

            <!-- QR code del link pubblico -->
            <div v-if="checklist.cantiere.token_pubblico && mostraQr"
                 style="margin-top:16px; padding-top:16px; border-top:1px solid var(--border); display:flex; flex-direction:column; align-items:center; gap:10px;">
                <div ref="qrWrap" style="background:#fff; padding:12px; border:1px solid var(--border); border-radius:10px;">
                    <QrcodeVue :value="urlPubblico(checklist.cantiere.token_pubblico)" :size="180" level="M" />
                </div>
                <button class="btn btn-light btn-sm" @click="scaricaQr">Scarica QR (PNG)</button>
            </div>
        </div>

        <!-- Associazione anagrafiche -->
        <div class="card">
            <h3 style="margin-top:0;">Associa imprese e artigiani</h3>
            <div class="form-row">
                <div style="display:flex; gap:8px; align-items:flex-end;">
                    <div style="flex:1;">
                        <label>Impresa</label>
                        <select v-model="nuovaImpresa.impresa_id">
                            <option value="">— seleziona —</option>
                            <option v-for="i in impreseDisponibili" :key="i.id" :value="i.id">{{ i.ragione_sociale }}</option>
                        </select>
                    </div>
                    <div>
                        <label>Ruolo</label>
                        <select v-model="nuovaImpresa.ruolo">
                            <option value="affidataria">Affidataria</option>
                            <option value="esecutrice">Esecutrice</option>
                            <option value="subappaltatrice">Subappaltatrice</option>
                            <option value="altro">Altro</option>
                        </select>
                    </div>
                    <button class="btn" @click="associaImpresa">Aggiungi</button>
                </div>
                <div style="display:flex; gap:8px; align-items:flex-end;">
                    <div style="flex:1;">
                        <label>Artigiano</label>
                        <select v-model="nuovoArtigiano.artigiano_id">
                            <option value="">— seleziona —</option>
                            <option v-for="a in artigianiDisponibili" :key="a.id" :value="a.id">{{ a.cognome }} {{ a.nome }}</option>
                        </select>
                    </div>
                    <button class="btn" @click="associaArtigiano">Aggiungi</button>
                </div>
            </div>
            <p class="muted">Le anagrafiche si gestiscono nelle sezioni Imprese e Artigiani.</p>
        </div>

        <!-- Sezioni checklist -->
        <div v-for="(sezione, idx) in checklist.sezioni" :key="idx" class="card">
            <div class="toolbar" style="margin-bottom:8px;">
                <h3 style="margin:0;">
                    <span class="pill" style="margin-right:8px;">{{ sezione.tipo }}</span>
                    {{ sezione.entita.label }}
                    <span v-if="sezione.entita.ruolo" class="muted"> · {{ ruoloLabels[sezione.entita.ruolo] }}</span>
                </h3>
                <button v-if="sezione.tipo === 'impresa'" class="btn btn-light btn-sm" @click="rimuoviImpresa(sezione.entita.id)">Rimuovi dal cantiere</button>
                <button v-else-if="sezione.tipo === 'artigiano'" class="btn btn-light btn-sm" @click="rimuoviArtigiano(sezione.entita.id)">Rimuovi dal cantiere</button>
            </div>

            <table>
                <thead>
                    <tr><th style="width:30px;" aria-label="Stato"></th><th>Documento</th><th>File</th><th>Scadenza</th><th aria-label="Azioni"></th></tr>
                </thead>
                <tbody>
                    <tr v-for="casella in sezione.documenti" :key="casella.document_type.id">
                        <td data-label="Stato"><StatoDot :stato="casella.stato" /></td>
                        <td data-label="Documento">
                            {{ casella.document_type.nome }}
                            <span v-if="casella.document_type.obbligatorio" class="muted"> *</span>
                        </td>
                        <td data-label="File">
                            <a v-if="casella.documento" href="#" @click.prevent="scaricaDocumento(casella.documento.id, casella.documento.nome_file)">
                                {{ casella.documento.nome_file }}
                            </a>
                            <span v-else class="muted">—</span>
                        </td>
                        <td data-label="Scadenza">
                            <span v-if="casella.documento && casella.documento.data_scadenza"
                                  :class="casella.documento.scaduto ? 'badge badge-arancione' : ''">
                                {{ casella.documento.data_scadenza }}
                            </span>
                            <span v-else class="muted">—</span>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="apriUpload(sezione, casella)">
                                {{ casella.documento ? 'Sostituisci' : 'Carica' }}
                            </button>
                            <button v-if="casella.documento" class="btn btn-danger btn-sm" @click="eliminaDocumento(casella.documento.id)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!sezione.documenti.length"><td colspan="5" class="empty">Nessun tipo di documento definito per questa categoria.</td></tr>
                </tbody>
            </table>

            <!-- Allegati liberi della sezione -->
            <div class="allegati">
                <div class="allegati-head">
                    <strong>Allegati liberi</strong>
                    <button class="btn btn-light btn-sm" @click="apriAllegato(sezione)">+ Aggiungi allegato</button>
                </div>
                <table v-if="sezione.allegati && sezione.allegati.length">
                    <tbody>
                        <tr v-for="a in sezione.allegati" :key="a.id">
                            <td><strong>{{ a.titolo }}</strong><div class="muted" v-if="a.note">{{ a.note }}</div></td>
                            <td data-label="File">
                                <a href="#" @click.prevent="scaricaDocumento(a.id, a.nome_file)">{{ a.nome_file }}</a>
                            </td>
                            <td data-label="Scadenza">
                                <span v-if="a.data_scadenza" :class="a.scaduto ? 'badge badge-arancione' : ''">{{ a.data_scadenza }}</span>
                                <span v-else class="muted">—</span>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <button class="btn btn-danger btn-sm" @click="eliminaDocumento(a.id)">Elimina</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div v-else class="muted" style="font-size:.85rem; padding:4px 2px;">Nessun allegato libero.</div>
            </div>
        </div>

        <!-- Modale upload -->
        <div v-if="upload" class="modal-backdrop" @click.self="upload = null">
            <form class="modal" @submit.prevent="salvaUpload">
                <h3>Carica documento</h3>
                <p class="muted" style="margin-top:-6px;">{{ upload.nome }}</p>
                <div class="form-field">
                    <label>File *</label>
                    <input type="file" @change="onFile" required />
                </div>
                <div class="form-field">
                    <label>Data di scadenza (facoltativa)</label>
                    <input type="date" v-model="uploadForm.data_scadenza" />
                </div>
                <div class="form-field">
                    <label>Note</label>
                    <textarea v-model="uploadForm.note" rows="2"></textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="upload = null">Annulla</button>
                    <button class="btn" :disabled="uploading">{{ uploading ? 'Caricamento…' : 'Carica' }}</button>
                </div>
            </form>
        </div>

        <!-- Modale allegato libero -->
        <div v-if="allegato" class="modal-backdrop" @click.self="allegato = null">
            <form class="modal" @submit.prevent="salvaAllegato">
                <h3>Aggiungi allegato</h3>
                <p class="muted" style="margin-top:-6px;">{{ allegato.label }}</p>
                <div class="form-field">
                    <label>Titolo *</label>
                    <input v-model="allegatoForm.titolo" required placeholder="Es. Verbale sopralluogo" />
                </div>
                <div class="form-field">
                    <label>File *</label>
                    <input type="file" @change="onFileAllegato" required />
                </div>
                <div class="form-field">
                    <label>Data di scadenza (facoltativa)</label>
                    <input type="date" v-model="allegatoForm.data_scadenza" />
                </div>
                <div class="form-field">
                    <label>Note</label>
                    <textarea v-model="allegatoForm.note" rows="2"></textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="allegato = null">Annulla</button>
                    <button class="btn" :disabled="salvandoAllegato">{{ salvandoAllegato ? 'Caricamento…' : 'Carica allegato' }}</button>
                </div>
            </form>
        </div>

        <ShareModal v-if="condividi" resource="cantieri" :id="id" with-capabilities
                    :title="checklist.cantiere.nome" @close="condividi = false" />
    </div>
</template>
