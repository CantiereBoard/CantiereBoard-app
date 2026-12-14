<script setup>
import { ref, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import NotaSpostamentoUtente from '../components/NotaSpostamentoUtente.vue';
import BarraSpazio from '../components/BarraSpazio.vue';
import CampoQuota from '../components/CampoQuota.vue';
import IconeModuli from '../components/IconeModuli.vue';

const auth = useAuthStore();

const organizzazioni = ref([]);
const moduliDisponibili = ref([]);
// I piani di config/piani.php: la tendina offre solo quelli.
const piani = ref([]);
const caricamento = ref(true);
const form = ref(null);
const salvando = ref(false);
const errore = ref('');

function vuota() {
    // La quota di partenza la decide il server (QUOTA_NUOVE_ORGANIZZAZIONI_MB):
    // `undefined` vuol dire «non l'ho toccata», e non si manda.
    return { id: null, nome: '', slug: '', piano: '', attiva: true, moduli: [], quota_spazio: undefined };
}

async function carica() {
    const [elenco, opzioni, elencoPiani] = await Promise.all([
        api.get('/organizzazioni'),
        api.get('/users/opzioni'),
        api.get('/organizzazioni/piani'),
    ]);
    organizzazioni.value = elenco.data;
    moduliDisponibili.value = opzioni.data.moduli;
    piani.value = elencoPiani.data;
    caricamento.value = false;
}
onMounted(carica);

function pianoDi(chiave) {
    return piani.value.find((p) => p.chiave === chiave) ?? null;
}

// Il nome del piano, o l'etichetta così com'è se non è fra quelli configurati.
function nomePiano(chiave) {
    return pianoDi(chiave)?.nome ?? chiave;
}

// L'etichetta di uno studio che non è fra i piani configurati: scritta a mano
// prima della tendina. Resta fra le scelte per non perderla salvando altro.
function pianoNonConfigurato() {
    const attuale = form.value?.pianoOriginale;
    return attuale && !pianoDi(attuale) ? attuale : null;
}

// Un piano «con tutto» spunta da sé ogni modulo; gli altri non toccano la
// scelta già fatta, che resta libera.
function sceltoPiano() {
    if (pianoDi(form.value.piano)?.tutti_i_moduli) {
        form.value.moduli = moduliDisponibili.value.map((m) => m.chiave);
    }
}

function nuova() {
    errore.value = '';
    form.value = vuota();
}

function modifica(o) {
    errore.value = '';
    form.value = { ...o, piano: o.piano ?? '', pianoOriginale: o.piano, moduli: [...o.moduli], quota_spazio: o.spazio?.quota ?? null };
}

async function salva() {
    salvando.value = true;
    errore.value = '';

    try {
        const payload = {
            nome: form.value.nome,
            piano: form.value.piano || null,
            attiva: form.value.attiva,
            moduli: form.value.moduli,
        };
        if (form.value.quota_spazio !== undefined) payload.quota_spazio = form.value.quota_spazio;
        // Lo slug si manda solo se scritto: vuoto, lo deriva il backend dal nome.
        if (form.value.slug) payload.slug = form.value.slug;

        if (form.value.id) {
            await api.put(`/organizzazioni/${form.value.id}`, payload);
        } else {
            await api.post('/organizzazioni', payload);
        }

        form.value = null;
        await carica();
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : (e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvando.value = false;
    }
}

async function elimina(o) {
    if (!confirm(`Eliminare l'organizzazione "${o.nome}"? Con lei spariscono tutti i suoi dati.`)) return;

    try {
        await api.delete(`/organizzazioni/${o.id}`);
        await carica();
    } catch (e) {
        alert(e.response?.data?.message || 'Eliminazione non riuscita.');
    }
}

</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Organizzazioni</h1>
                <p class="subtitle" style="margin:0;">
                    Ogni organizzazione è un cliente con i propri dati, isolati dagli
                    altri. I moduli concessi qui sono il limite massimo: dentro, ogni
                    amministratore decide chi può usarli.
                </p>
            </div>
            <button class="btn" @click="nuova">+ Nuova organizzazione</button>
        </div>

        <!-- Solo per il super amministratore: vedi il componente. -->
        <NotaSpostamentoUtente />

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <div v-else class="card" style="padding:0;">
            <table>
                <thead>
                    <tr>
                        <th>Nome</th><th>Identificativo</th><th>Piano</th>
                        <th>Moduli</th><th>Utenti</th><th>Spazio</th><th>Stato</th><th aria-label="Azioni"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="o in organizzazioni" :key="o.id">
                        <td>
                            <strong>{{ o.nome }}</strong>
                            <span v-if="o.id === auth.organization?.id" class="muted"> (la tua)</span>
                        </td>
                        <td data-label="Identificativo"><code>{{ o.slug }}</code></td>
                        <td data-label="Piano">{{ o.piano ? nomePiano(o.piano) : '—' }}</td>
                        <td data-label="Moduli">
                            <IconeModuli :chiavi="o.moduli" :catalogo="moduliDisponibili" />
                        </td>
                        <td data-label="Utenti">{{ o.utenti_count }}</td>
                        <td data-label="Spazio">
                            <BarraSpazio :usato="o.spazio?.usato ?? 0" :quota="o.spazio?.quota ?? null" compatta />
                        </td>
                        <td data-label="Stato">
                            <span class="badge" :class="o.attiva ? 'badge-verde' : 'badge-rosso'">
                                {{ o.attiva ? 'Attiva' : 'Sospesa' }}
                            </span>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="modifica(o)">Modifica</button>
                            <button
                                class="btn btn-danger btn-sm"
                                :disabled="o.id === auth.organization?.id || o.utenti_count > 0"
                                :title="o.utenti_count > 0 ? 'Ha ancora degli utenti' : ''"
                                @click="elimina(o)"
                            >Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!organizzazioni.length"><td colspan="8" class="empty">Nessuna organizzazione.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="form" class="modal-backdrop" @click.self="form = null">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica organizzazione' : 'Nuova organizzazione' }}</h3>

                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="form.nome" required autofocus placeholder="Studio Rossi" />
                </div>

                <div class="form-field">
                    <label>Identificativo breve</label>
                    <input v-model="form.slug" placeholder="derivato dal nome" pattern="[A-Za-z0-9_-]+" />
                    <small class="muted">
                        Serve nei comandi da terminale (<code>admin:crea --org=…</code>).
                        Lascialo vuoto e lo deriviamo dal nome.
                    </small>
                </div>

                <div class="form-field">
                    <label>Piano</label>
                    <select v-model="form.piano" @change="sceltoPiano">
                        <option value="">Nessun piano — senza limiti</option>
                        <option v-for="p in piani" :key="p.chiave" :value="p.chiave">
                            {{ p.nome }}<template v-if="p.descrizione"> — {{ p.descrizione }}</template>
                        </option>
                        <option v-if="pianoNonConfigurato()" :value="pianoNonConfigurato()">
                            {{ pianoNonConfigurato() }} — non configurato, senza limiti
                        </option>
                    </select>
                    <small class="muted">
                        I piani e i loro limiti si definiscono in <code>config/piani.php</code>.
                    </small>
                </div>

                <div class="form-field">
                    <label>Moduli concessi</label>
                    <label v-for="m in moduliDisponibili" :key="m.chiave" class="modulo-check">
                        <input type="checkbox" :value="m.chiave" v-model="form.moduli" />
                        <span>
                            <strong>{{ m.icona }} {{ m.nome }}</strong>
                            <small class="muted">{{ m.descrizione }}</small>
                        </span>
                    </label>
                </div>

                <div class="form-field">
                    <label for="quota-organizzazione">Spazio per i file</label>
                    <CampoQuota id="quota-organizzazione" :model-value="form.quota_spazio ?? null" @update:model-value="form.quota_spazio = $event" />
                    <small class="muted">
                        Il massimo che lo studio può occupare fra foto, documenti e disegni.
                        Vuoto, nessun limite<template v-if="!form.id">; lasciandolo com'è vale
                        la quota di partenza dell'installazione, se ce n'è una</template>.
                        Dentro, l'amministratore dello studio può dare un limite a ogni persona.
                    </small>
                </div>

                <label class="modulo-check">
                    <input type="checkbox" v-model="form.attiva" />
                    <span>
                        <strong>Attiva</strong>
                        <small class="muted">
                            Sospendendola nessuno dei suoi utenti riesce più ad accedere,
                            ma i dati restano intatti e riattivarla è immediato.
                        </small>
                    </span>
                </label>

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
.modulo-check {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin: 6px 0;
    font-weight: 400;
    cursor: pointer;
}

.modulo-check input { margin-top: 3px; width: auto; }
.modulo-check small { display: block; font-size: 12px; }
</style>
