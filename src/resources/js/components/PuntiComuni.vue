<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../lib/api';

/**
 * I punti comuni fra le tavole dello stesso piano.
 *
 * Si sceglie il piano, si segnano A, B e C sulla tavola aperta, e si fa lo
 * stesso sull'altra: da lì in poi le foto messe su una si vedono anche
 * sull'altra. Sta sopra la tavola e non in una finestra, perché i punti si
 * toccano sul disegno: il pannello dice al visualizzatore cosa segnare
 * (`mostra`), e il tocco torna qui con `segna()`.
 *
 * Ogni punto si salva appena segnato: non c'è un «salva» da dimenticare.
 */
const props = defineProps({
    disegno: { type: Object, required: true },
    // I punti foto messi dal web prima che si salvassero le coordinate del
    // file, e la funzione che dice di quanto sono spostati.
    puntiVecchi: { type: Array, default: () => [] },
    origine: { type: Function, required: true },
});

const emit = defineEmits(['mostra', 'cambiati', 'chiudi']);

const ETICHETTE = ['A', 'B', 'C', 'D', 'E', 'F'];

const riferimenti = ref([]);
const scelto = ref(null);          // id, 'nuovo' oppure null
const nome = ref('');
const note = ref({});
const punti = ref({});
const riquadro = ref(null);
const daSegnare = ref(null);       // 'A'…'F', 'riquadro-1', 'riquadro-2'
const primoAngolo = ref(null);
const errore = ref('');
const salvando = ref(false);

const attuale = computed(() => riferimenti.value.find((r) => r.id === scelto.value) ?? null);
const quanti = computed(() => Object.keys(punti.value).length);

/** Tre righe sempre, e una in più quando sono piene. */
const righe = computed(() => {
    const ultima = Math.max(2, ...ETICHETTE.map((e, i) => (punti.value[e] || note.value[e] ? i : 0)));

    return ETICHETTE.slice(0, Math.min(ETICHETTE.length, ultima + (punti.value[ETICHETTE[ultima]] ? 2 : 1)));
});

watch([punti, riquadro, daSegnare], () => emit('mostra', {
    punti: punti.value,
    riquadro: riquadro.value,
    daSegnare: daSegnare.value,
    nota: note.value[daSegnare.value] ?? null,
}));

function messaggio(e, ripiego) {
    const errori = e.response?.data?.errors;

    return (errori && Object.values(errori)[0]?.[0]) || e.response?.data?.message || ripiego;
}

onMounted(async () => {
    try {
        riferimenti.value = (await api.get(`/disegni/${props.disegno.id}/punti-comuni`)).data.riferimenti;
        // Quello già segnato qui, o l'unico che c'è: di solito è lui.
        const primo = riferimenti.value.find((r) => r.punti) ?? (riferimenti.value.length === 1 ? riferimenti.value[0] : null);
        scegli(primo?.id ?? (riferimenti.value.length ? null : 'nuovo'));
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a leggere i punti comuni.');
    }
});

function scegli(id) {
    scelto.value = id;
    daSegnare.value = null;
    errore.value = '';
    riprendi();
}

/** Rimette a video quello che c'è sul server. */
function riprendi() {
    nome.value = attuale.value?.nome ?? '';
    note.value = { ...attuale.value?.note };
    punti.value = { ...attuale.value?.punti };
    riquadro.value = attuale.value?.riquadro ?? null;
}

function chiediPunto(cosa) {
    errore.value = '';

    if (!nome.value.trim()) {
        errore.value = 'Prima dai un nome al piano, per esempio «Piano terra».';

        return;
    }

    daSegnare.value = daSegnare.value === cosa ? null : cosa;
}

/** Il tocco sulla tavola, in coordinate del file. */
async function segna(posto) {
    const cosa = daSegnare.value;

    if (!cosa || salvando.value) return;

    if (cosa === 'riquadro-1') {
        primoAngolo.value = posto;
        daSegnare.value = 'riquadro-2';

        return;
    }

    if (cosa === 'riquadro-2') {
        const a = primoAngolo.value;
        riquadro.value = {
            min_x: Math.min(a.x, posto.x), min_y: Math.min(a.y, posto.y),
            max_x: Math.max(a.x, posto.x), max_y: Math.max(a.y, posto.y),
        };
        daSegnare.value = null;
        await salva();

        return;
    }

    const nuovo = !punti.value[cosa];
    punti.value = { ...punti.value, [cosa]: posto };

    // Segnato uno si passa al successivo, finché ce ne sono tre. Correggendone
    // uno no: si voleva spostare quello.
    const prossimo = nuovo ? ETICHETTE.slice(0, 3).find((e) => !punti.value[e]) ?? null : null;

    daSegnare.value = await salva() ? prossimo : cosa;
}

function smetti() {
    daSegnare.value = null;
}

async function salva() {
    if (!quanti.value || !nome.value.trim()) return false;

    salvando.value = true;
    errore.value = '';

    try {
        const { data } = await api.put(`/disegni/${props.disegno.id}/punti-comuni`, {
            riferimento_id: attuale.value?.id ?? null,
            nome: nome.value.trim(),
            note: note.value,
            punti: punti.value,
            riquadro: riquadro.value,
        });
        riferimenti.value = data.riferimenti;
        scelto.value = data.salvato;
        emit('cambiati');

        return true;
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a salvare i punti.');
        punti.value = { ...attuale.value?.punti };
        riquadro.value = attuale.value?.riquadro ?? null;

        return false;
    } finally {
        salvando.value = false;
    }
}

function togliPunto(e) {
    if (quanti.value === 1) return togliTutto();

    const { [e]: _, ...altri } = punti.value;
    punti.value = altri;

    return salva();
}

function togliRiquadro() {
    riquadro.value = null;
    salva();
}

async function togliTutto() {
    if (!confirm(`Togliere da questa tavola i punti di «${attuale.value.nome}»? Le foto restano sulla tavola dove sono state messe.`)) return;

    try {
        const { data } = await api.delete(`/disegni/${props.disegno.id}/punti-comuni/${attuale.value.id}`);
        riferimenti.value = data.riferimenti;
        scegli(data.riferimenti.some((r) => r.id === scelto.value) ? scelto.value : null);
        emit('cambiati');
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a togliere i punti.');
    }
}

/** Sotto il cinque per mille delle distanze è il dito; sopra il due per cento è un punto sbagliato. */
function giudizio(t) {
    if (!t.allineata) return { classe: 'muted', testo: `servono almeno due punti uguali (là ci sono ${t.punti.join(', ')})` };
    if (t.scarto_relativo === null) return { classe: 'muted', testo: 'allineata; col terzo punto si controlla se torna' };

    const quanto = t.scarto !== null
        ? `${t.scarto.toLocaleString('it-IT', { maximumSignificantDigits: 2 })} ${t.unita}`
        : `${(t.scarto_relativo * 100).toLocaleString('it-IT', { maximumFractionDigits: 1 })}%`;

    if (t.scarto_relativo > 0.02) return { classe: 'male', testo: `i punti non tornano, scarto ${quanto}: uno è segnato nel posto sbagliato` };

    return { classe: 'bene', testo: `allineata, scarto ${quanto}` };
}

// --- I punti foto di prima -----------------------------------------------

const correggendo = ref(false);

/** Ne salva le coordinate del file: a schermo restano dove sono. */
async function correggiVecchi() {
    const o = props.origine();

    if (!o) {
        errore.value = 'Aspetta che la tavola sia aperta.';

        return;
    }

    correggendo.value = true;

    try {
        for (const p of [...props.puntiVecchi]) {
            await api.post(`/punti-foto/${p.id}`, { x: p.x + o.x, y: p.y + o.y });
        }
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a correggere tutti i punti: riprova.');
    } finally {
        correggendo.value = false;
        emit('cambiati');
    }
}

defineExpose({ segna, smetti });
</script>

<template>
    <div class="card comuni">
        <div class="riga">
            <strong>🧭 Punti comuni</strong>
            <select :value="scelto ?? ''" aria-label="Piano" @change="scegli($event.target.value === 'nuovo' ? 'nuovo' : Number($event.target.value) || null)">
                <option value="" disabled>Scegli il piano…</option>
                <option v-for="r in riferimenti" :key="r.id" :value="r.id">{{ r.nome }}{{ r.punti ? ' ✓' : '' }}</option>
                <option value="nuovo">+ Nuovo piano</option>
            </select>
            <input v-if="scelto" v-model="nome" maxlength="120" placeholder="Nome, es. Piano terra" aria-label="Nome del piano" @change="salva" />
            <button type="button" class="btn btn-light btn-sm chiudi" title="Chiudi" @click="emit('chiudi')">✕</button>
        </div>

        <p class="muted aiuto">
            Segna gli stessi spigoli su questa tavola e su un'altra dello stesso piano: le foto messe su una
            si vedono anche sull'altra. Ne bastano due, il terzo controlla. Sceglili lontani fra loro.
        </p>

        <template v-if="scelto">
            <p v-if="attuale?.da_ricontrollare" class="male">
                Questi punti sono stati segnati su un'altra versione della tavola: controlla che siano ancora al loro posto.
                <button type="button" class="btn btn-light btn-sm" :disabled="salvando" @click="salva">Sono giusti</button>
            </p>

            <div v-for="e in righe" :key="e" class="riga">
                <b class="nome" :class="{ segnato: punti[e] }">{{ e }}</b>
                <input v-model="note[e]" maxlength="160" placeholder="Dov'è, es. spigolo nord del vano scale" :aria-label="`Dov'è il punto ${e}`" @change="salva" />
                <button type="button" class="btn btn-sm" :class="daSegnare === e ? 'btn-attivo' : 'btn-light'" :disabled="salvando" @click="chiediPunto(e)">
                    {{ daSegnare === e ? 'Tocca la tavola…' : punti[e] ? 'Sposta' : 'Segna' }}
                </button>
                <button v-if="punti[e]" type="button" class="btn btn-light btn-sm" :title="`Togli il punto ${e}`" :disabled="salvando" @click="togliPunto(e)">✕</button>
            </div>

            <div v-if="quanti" class="riga">
                <span class="muted">Più piani su questa tavola?</span>
                <button type="button" class="btn btn-sm" :class="daSegnare?.startsWith('riquadro') ? 'btn-attivo' : 'btn-light'" :disabled="salvando"
                        title="Due angoli opposti attorno a questo piano" @click="chiediPunto('riquadro-1')">
                    {{ riquadro ? 'Rifai il riquadro' : 'Riquadra questo' }}
                </button>
                <button v-if="riquadro" type="button" class="btn btn-light btn-sm" :disabled="salvando" @click="togliRiquadro">Tutta la tavola</button>
            </div>

            <ul v-if="attuale?.altre.length">
                <li v-for="t in attuale.altre" :key="t.disegno_id">
                    {{ t.nome }} <span :class="giudizio(t).classe">{{ giudizio(t).testo }}</span>
                    <span v-if="t.da_ricontrollare" class="male"> (segnati su un'altra versione)</span>
                </li>
            </ul>
            <p v-else-if="quanti >= 2" class="muted aiuto">Ora apri l'altra tavola di questo piano e segna gli stessi punti.</p>
        </template>

        <p v-if="puntiVecchi.length" class="aiuto">
            {{ puntiVecchi.length === 1 ? 'Un punto foto è stato messo' : `${puntiVecchi.length} punti foto sono stati messi` }}
            prima del 29 dicembre 2026 e non si può riportare sulle altre tavole. Se qui {{ puntiVecchi.length === 1 ? 'lo vedi' : 'li vedi' }} al posto giusto,
            <button type="button" class="btn btn-light btn-sm" :disabled="correggendo" @click="correggiVecchi">{{ correggendo ? 'Correggo…' : 'correggi' }}</button>
        </p>

        <p v-if="errore" class="error">{{ errore }}</p>
    </div>
</template>

<style scoped>
.comuni { padding: 10px 12px; margin-bottom: 8px; }
.riga { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; flex-wrap: wrap; }
.riga input, .riga select { width: auto; margin: 0; padding: 4px 8px; font-size: .9rem; }
.riga input { flex: 1 1 180px; max-width: 420px; }
.chiudi { margin-left: auto; }
.aiuto { font-size: .85rem; margin: 0 0 8px; }
.nome { width: 24px; text-align: center; border-radius: 4px; background: var(--border); }
.nome.segnato { background: #0f8a5f; color: #fff; }
ul { margin: 4px 0; padding-left: 18px; font-size: .9rem; }
.bene { color: #0f8a5f; }
.male { color: #b3261e; }
</style>
