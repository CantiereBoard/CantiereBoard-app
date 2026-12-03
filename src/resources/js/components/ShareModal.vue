<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import api from '../lib/api';
import Recapito from './Recapito.vue';
import { useAuthStore } from '../stores/auth';

const props = defineProps({
    // Solo 'cantieri': imprese e artigiani non si condividono più uno per uno,
    // li vede tutta l'organizzazione. La prop resta perché il componente non ha
    // ragione di sapere che oggi ne esiste uno solo.
    resource: { type: String, required: true },
    id: { type: [String, Number], required: true },
    title: { type: String, default: '' },
    // Abilita ruolo/capabilities (solo per i cantieri)
    withCapabilities: { type: Boolean, default: false },
});
// `changed` quando qualcosa è cambiato davvero, perché chi ospita la modale
// ricarichi i suoi permessi; `uscito` quando chi guarda si è tolto da solo, e
// la pagina dietro non la può più vedere.
const emit = defineEmits(['close', 'changed', 'uscito']);

const auth = useAuthStore();

// Capacità assegnabili. Le due aree dicono cosa si può **modificare**: vedere,
// chi ha il cantiere lo vede tutto. Note, cose da fare e imprese associate
// restano di chiunque lo veda.
const CAPS = [
    { key: 'pianificazione', label: 'Può modificare la pianificazione', aiuto: 'programmi lavori, lavorazioni, promemoria' },
    { key: 'sicurezza', label: 'Può modificare la sicurezza', aiuto: 'documenti, sopralluoghi, solleciti' },
    { key: 'condividi', label: 'Può condividere con altri utenti' },
];

/**
 * Le capacità da proporre a chi si sta aggiungendo: le decide il server dalla
 * figura che ricopre sul cantiere — al CSP e al CSE la sicurezza, al direttore
 * lavori la pianificazione — e chi non è una figura le riceve tutte e due.
 */
const suggerite = ref({});

function proposteFor(id) {
    return suggerite.value?.[id] ?? ['pianificazione', 'sicurezza'];
}

const tuttiUtenti = ref([]);
const condivisi = ref([]);
const selezionato = ref('');
const nuoveCapacita = ref([]); // capability per il nuovo utente
const loading = ref(true);
const errore = ref('');
// I permessi li dice il server, con il cantiere: chi amministra il proprio
// studio, su un cantiere di cui è ospite, non gestisce niente (docs/ospiti.md).
const permessi = ref(null);
const studioTitolare = ref(null);

// Gli inviti per le persone di un altro studio: l'email scritta, in attesa
// finché non accettano. Solo per i cantieri.
const inviti = ref([]);
const emailInvito = ref('');
const capacitaInvito = ref(['pianificazione', 'sicurezza']);
const invitoInviato = ref('');

async function load() {
    const entityRes = await api.get(`/${props.resource}/${props.id}`);
    condivisi.value = entityRes.data.utenti || [];
    suggerite.value = entityRes.data.capacita_suggerite || {};
    permessi.value = entityRes.data.permessi || null;
    studioTitolare.value = entityRes.data.studio || null;

    // I colleghi e gli inviti servono solo a chi può far entrare qualcuno:
    // a un ospite la lista dei colleghi del suo studio non serve a niente.
    if (possoCondividere.value) {
        const [usersRes, invitiRes] = await Promise.all([
            api.get('/users'),
            props.withCapabilities ? api.get(`/${props.resource}/${props.id}/inviti`) : Promise.resolve({ data: [] }),
        ]);
        tuttiUtenti.value = usersRes.data;
        inviti.value = invitiRes.data;
    }
    loading.value = false;
}
onMounted(load);

// Scelto un utente, le caselle si riempiono con la proposta: si possono
// cambiare prima di condividere.
watch(selezionato, (id) => {
    nuoveCapacita.value = id ? [...proposteFor(Number(id))] : [];
});

/** Perché una proposta è quella: lo si dice accanto alle caselle. */
const motivoProposta = computed(() => {
    const id = Number(selezionato.value);
    if (!id || !suggerite.value?.[id]) return '';
    const caps = suggerite.value[id];
    if (caps.length === 2) return 'Proposta in base alle figure che ricopre su questo cantiere.';
    return caps[0] === 'sicurezza'
        ? 'È il coordinatore della sicurezza di questo cantiere: gli si propone la sicurezza.'
        : 'È il direttore lavori di questo cantiere: gli si propone la pianificazione.';
});

const me = computed(() => condivisi.value.find((u) => u.id === auth.user?.id));
const sonoOwner = computed(() => permessi.value
    ? !!permessi.value.gestire
    : (auth.isAdmin || me.value?.pivot?.role === 'owner'));
const possoCondividere = computed(() => {
    // Un utente di sola lettura non condivide nulla: il backend lo bloccherebbe
    // comunque, ma mostrargli i comandi sarebbe solo una promessa mancata.
    if (!auth.canWrite) return false;
    if (!props.withCapabilities) return true; // imprese/artigiani: chiunque abbia accesso
    if (permessi.value) return !!permessi.value.condividere;
    return sonoOwner.value || (me.value?.pivot?.capabilities || []).includes('condividi');
});

/** Chi amministra lo studio titolare vede il cantiere anche senza esserci dentro. */
const amministroLoStudio = computed(() => auth.isAdmin && !permessi.value?.ospite);

/** Le capacità da mostrare su una riga: a un ospite «condividi» non si dà. */
function capsPer(u) {
    return u.studio ? CAPS.filter((c) => c.key !== 'condividi') : CAPS;
}

const disponibili = computed(() =>
    tuttiUtenti.value.filter((u) => !condivisi.value.some((c) => c.id === u.id))
);

const sonoProprietario = (u) => u.pivot?.role === 'owner';

/**
 * Se il pulsante «Revoca» va mostrato su questa riga. Lo stesso criterio del
 * backend: il proprietario non si toglie mai; sé stessi sempre; gli altri solo
 * se si è proprietari, si amministra o si ha la spunta «condividi».
 */
function possoRevocare(u) {
    if (!auth.canWrite) return false;
    if (!props.withCapabilities) return u.id !== auth.user?.id;
    if (sonoProprietario(u)) return false;
    if (u.id === auth.user?.id) return true;
    return possoCondividere.value;
}

/** Passare la proprietà spetta al proprietario, o a chi amministra. */
function possoCedereA(u) {
    // Una persona di un altro studio lavora sul cantiere, non lo prende.
    return props.withCapabilities && auth.canWrite && sonoOwner.value && !sonoProprietario(u) && !u.studio;
}

function haCap(u, key) {
    if (u.pivot?.role === 'owner') return true;
    return (u.pivot?.capabilities || []).includes(key);
}

/** Ogni chiamata passa da qui: un 403 o un 422 si deve leggere, non sparire. */
async function esegui(azione) {
    errore.value = '';
    try {
        await azione();
        return true;
    } catch (e) {
        errore.value = e.response?.data?.message || 'Operazione non riuscita.';
        return false;
    }
}

async function aggiungi() {
    if (!selezionato.value) return;
    const payload = { user_id: selezionato.value };
    if (props.withCapabilities) payload.capabilities = [...nuoveCapacita.value];
    if (!await esegui(() => api.post(`/${props.resource}/${props.id}/utenti`, payload))) return;
    selezionato.value = '';
    nuoveCapacita.value = [];
    emit('changed');
    await load();
}

async function toggleCap(u, key) {
    const attuali = new Set(u.pivot?.capabilities || []);
    if (attuali.has(key)) attuali.delete(key); else attuali.add(key);
    await esegui(() => api.put(`/${props.resource}/${props.id}/utenti/${u.id}`, { capabilities: [...attuali] }));
    emit('changed');
    await load();
}

async function rimuovi(u) {
    const ioStesso = u.id === auth.user?.id;
    const domanda = ioStesso
        ? `Uscire da «${props.title}»? Non lo vedrai più finché qualcuno non te lo condivide di nuovo.`
        : `Togliere a ${u.name} l'accesso a «${props.title}»?`;
    if (!confirm(domanda)) return;

    if (!await esegui(() => api.delete(`/${props.resource}/${props.id}/utenti/${u.id}`))) return;

    // Chi amministra vede il cantiere anche senza esserci dentro: per lui
    // uscire è solo una riga in meno.
    if (ioStesso && !amministroLoStudio.value) {
        emit('uscito');
        return;
    }

    emit('changed');
    await load();
}

async function invita() {
    const email = emailInvito.value.trim();
    if (!email) return;
    invitoInviato.value = '';
    if (!await esegui(() => api.post(`/${props.resource}/${props.id}/inviti`, { email, capabilities: [...capacitaInvito.value] }))) return;
    emailInvito.value = '';
    invitoInviato.value = email;
    await load();
}

async function ritiraInvito(i) {
    if (!confirm(`Ritirare l'invito a ${i.email}?`)) return;
    if (!await esegui(() => api.delete(`/${props.resource}/${props.id}/inviti/${i.id}`))) return;
    await load();
}

async function cediA(u) {
    if (!confirm(`Passare a ${u.name} la proprietà di «${props.title}»? Tu resterai fra i membri, con il permesso di gestire le condivisioni, e non potrai più riprendertela da solo.`)) return;
    if (!await esegui(() => api.post(`/${props.resource}/${props.id}/utenti/${u.id}/proprieta`))) return;
    emit('changed');
    await load();
}
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('close')">
        <div class="modal">
            <h3>Condivisione</h3>
            <p class="muted" style="margin-top:-6px;">{{ title }}</p>

            <div v-if="loading" class="empty">Caricamento…</div>
            <template v-else>
                <p v-if="errore" class="error">{{ errore }}</p>

                <label>Utenti con accesso</label>
                <div class="card" style="padding:8px; margin-bottom:12px;">
                    <div v-for="u in condivisi" :key="u.id" class="share-row">
                        <div>
                            {{ u.name }} <span class="muted"><Recapito tipo="email" :valore="u.email" /></span>
                            <span v-if="withCapabilities && u.pivot?.role === 'owner'" class="badge badge-verde" style="margin-left:6px;">Proprietario</span>
                            <span v-else-if="withCapabilities && u.studio" class="badge badge-arancione" style="margin-left:6px;" :title="`Di un altro studio: vede solo questo cantiere`">Ospite · {{ u.studio }}</span>
                            <span v-else-if="withCapabilities" class="badge badge-grigio" style="margin-left:6px;">Membro</span>
                            <span v-else-if="u.is_admin" class="pill" style="margin-left:6px;">admin</span>

                            <!-- Capabilities del membro (modificabili dal proprietario) -->
                            <div v-if="withCapabilities && u.pivot?.role !== 'owner'" class="caps">
                                <label v-for="c in capsPer(u)" :key="c.key" class="cap-line">
                                    <input type="checkbox"
                                           :checked="haCap(u, c.key)"
                                           :disabled="!sonoOwner"
                                           @change="toggleCap(u, c.key)" />
                                    {{ c.label }}
                                    <span v-if="c.aiuto" class="muted cap-aiuto">— {{ c.aiuto }}</span>
                                </label>
                            </div>
                            <div v-else-if="withCapabilities" class="muted cap-owner">Tutte le capacità</div>
                        </div>
                        <div class="azioni">
                            <button v-if="possoCedereA(u)" class="btn btn-light btn-sm" @click="cediA(u)">
                                Rendi proprietario
                            </button>
                            <button v-if="possoRevocare(u)" class="btn btn-light btn-sm" @click="rimuovi(u)">
                                {{ u.id === auth.user?.id ? 'Esci' : 'Revoca' }}
                            </button>
                        </div>
                    </div>
                    <div v-if="!condivisi.length" class="muted" style="padding:6px;">Nessun utente associato.</div>
                </div>

                <template v-if="possoCondividere">
                    <label>Aggiungi un utente</label>
                    <div style="display:flex; gap:8px;">
                        <select v-model="selezionato" style="flex:1;">
                            <option value="">— seleziona —</option>
                            <option v-for="u in disponibili" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
                        </select>
                        <button class="btn" @click="aggiungi">Condividi</button>
                    </div>
                    <div v-if="withCapabilities" class="caps" style="margin-top:8px;">
                        <label v-for="c in CAPS" :key="c.key" class="cap-line">
                            <input type="checkbox" :value="c.key" v-model="nuoveCapacita" />
                            {{ c.label }}
                            <span v-if="c.aiuto" class="muted cap-aiuto">— {{ c.aiuto }}</span>
                        </label>
                        <div class="muted" style="font-size:.8rem;">
                            <template v-if="motivoProposta">{{ motivoProposta }} </template>
                            Senza spunte vede il cantiere ma non può modificarne pianificazione e sicurezza.
                        </div>
                    </div>
                </template>
                <template v-if="possoCondividere && withCapabilities">
                    <label style="margin-top:16px;">Invita una persona di un altro studio</label>
                    <p class="muted aiuto-invito">
                        Scrivi la sua email. Se ha un account su questa installazione riceve un avviso,
                        e il cantiere entra fra i suoi quando accetta. Vedrà solo questo cantiere, con le
                        imprese e i tecnici collegati, mai il resto dello studio.
                    </p>
                    <form style="display:flex; gap:8px;" @submit.prevent="invita">
                        <input v-model="emailInvito" type="email" placeholder="nome@altrostudio.it" style="flex:1;" />
                        <button class="btn" type="submit">Invita</button>
                    </form>
                    <div class="caps" style="margin-top:8px;">
                        <label v-for="c in CAPS.filter((c) => c.key !== 'condividi')" :key="c.key" class="cap-line">
                            <input type="checkbox" :value="c.key" v-model="capacitaInvito" />
                            {{ c.label }}
                            <span v-if="c.aiuto" class="muted cap-aiuto">— {{ c.aiuto }}</span>
                        </label>
                    </div>
                    <p v-if="invitoInviato" class="muted" style="font-size:.85rem;">
                        Invito registrato per {{ invitoInviato }}. Per riservatezza non ti diciamo se l'indirizzo
                        ha un account: se non entra, chiedigli di controllare l'email con cui accede.
                    </p>
                    <div v-if="inviti.length" class="card" style="padding:8px; margin-top:8px;">
                        <div v-for="i in inviti" :key="i.id" class="share-row">
                            <div>
                                {{ i.email }}
                                <span class="badge badge-grigio" style="margin-left:6px;">In attesa</span>
                            </div>
                            <div class="azioni">
                                <button class="btn btn-light btn-sm" @click="ritiraInvito(i)">Ritira</button>
                            </div>
                        </div>
                    </div>
                </template>
                <p v-else-if="permessi?.ospite" class="muted">
                    Questo cantiere è di {{ studioTitolare || 'un altro studio' }}: chi ci entra lo decide lo studio titolare.
                </p>
                <p v-else-if="!possoCondividere" class="muted">Non hai il permesso di condividere questa risorsa.</p>
            </template>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emit('close')">Chiudi</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.share-row { display: flex; justify-content: space-between; align-items: flex-start; padding: 8px 6px; border-bottom: 1px solid var(--border); }
.share-row:last-child { border-bottom: none; }
.caps { margin-top: 4px; }
.cap-line { display: flex; align-items: center; gap: 6px; font-weight: 400; font-size: .85rem; margin: 2px 0; }
.cap-line input { width: auto; }
.cap-owner { font-size: .8rem; margin-top: 2px; }
.cap-aiuto { font-size: .78rem; }
.azioni { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
.aiuto-invito { font-size: .82rem; margin: 0 0 6px; }
</style>
