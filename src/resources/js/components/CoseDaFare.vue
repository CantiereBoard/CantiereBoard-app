<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';

/**
 * Le cose da fare di un cantiere: la lista con la spunta.
 *
 * Non sono le note — quelle raccontano cos'è successo — e non sono i promemoria
 * delle lavorazioni, che scattano a una data. Qui c'è il lavoro aperto:
 * «chiedere il DURC a Rossi», «rimettere il parapetto al secondo piano». Si
 * chiude spuntandolo, e le voci chiuse scendono in fondo invece di sparire:
 * quello che è stato fatto ieri è la risposta a metà delle domande di oggi.
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
});

const voci = ref([]);
const nuovoTesto = ref('');
const nuovaFoto = ref(null);
const anteprima = ref('');       // object URL della foto scelta, prima di salvare
const salvando = ref(false);
const errore = ref('');

// Le foto già salvate, caricate su richiesta: id => object URL.
const foto = ref({});
const caricandoFoto = ref(null);

const daFare = computed(() => voci.value.filter((v) => !v.fatta));
const fatte = computed(() => voci.value.filter((v) => v.fatta));

/**
 * Su un telefono la scelta fra fotocamera e galleria è una scelta vera, e la
 * fa l'utente: due pulsanti, uno con `capture` che apre direttamente la
 * fotocamera e uno senza che apre il rullino. Su un computer quella distinzione
 * non esiste — entrambi aprirebbero lo stesso selettore di file — quindi si
 * mostra un pulsante solo, che non promette qualcosa che non succederà.
 */
const daTelefono = typeof window !== 'undefined'
    && window.matchMedia?.('(pointer: coarse)').matches;

const fotocamera = ref(null);
const galleria = ref(null);

async function carica() {
    voci.value = (await api.get(`/cantieri/${props.cantiereId}/cose-da-fare`)).data;
}
onMounted(carica);

// Gli object URL vanno revocati a mano: il browser non li libera da solo.
onBeforeUnmount(() => {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);
    for (const url of Object.values(foto.value)) URL.revokeObjectURL(url);
});

function scegliFoto(evento) {
    const file = evento.target.files?.[0];
    if (!file) return;

    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    nuovaFoto.value = file;
    anteprima.value = URL.createObjectURL(file);
}

function togliFoto() {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    nuovaFoto.value = null;
    anteprima.value = '';
    if (fotocamera.value) fotocamera.value.value = '';
    if (galleria.value) galleria.value.value = '';
}

async function aggiungi() {
    const testo = nuovoTesto.value.trim();
    if (!testo || salvando.value) return;

    salvando.value = true;
    errore.value = '';

    try {
        const modulo = new FormData();
        modulo.append('testo', testo);
        if (nuovaFoto.value) modulo.append('foto', nuovaFoto.value);

        const { data } = await api.post(`/cantieri/${props.cantiereId}/cose-da-fare`, modulo);

        voci.value.unshift(data);
        nuovoTesto.value = '';
        togliFoto();
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        salvando.value = false;
    }
}

async function commuta(voce) {
    try {
        const { data } = await api.put(
            `/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}/fatto`,
            { fatto: !voce.fatta },
        );

        sostituisci(data);
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

async function elimina(voce) {
    if (!confirm('Eliminare questa voce?')) return;

    try {
        await api.delete(`/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}`);

        if (foto.value[voce.id]) {
            URL.revokeObjectURL(foto.value[voce.id]);
            delete foto.value[voce.id];
        }

        voci.value = voci.value.filter((v) => v.id !== voce.id);
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

/**
 * La foto si carica quando la si chiede, non insieme all'elenco.
 *
 * Sono scatti da telefono da qualche megabyte l'uno: scaricarli tutti per
 * mostrarne uno significherebbe far pagare a chi è in cantiere, con la rete che
 * ha, una comodità che non ha chiesto.
 */
async function mostraFoto(voce) {
    if (foto.value[voce.id]) {
        URL.revokeObjectURL(foto.value[voce.id]);
        delete foto.value[voce.id];

        return;
    }

    caricandoFoto.value = voce.id;

    try {
        const risposta = await api.get(
            `/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}/foto`,
            { responseType: 'blob' },
        );

        foto.value = { ...foto.value, [voce.id]: URL.createObjectURL(risposta.data) };
    } catch (e) {
        errore.value = 'Non riesco a caricare la foto.';
    } finally {
        caricandoFoto.value = null;
    }
}

/** Aggiunge una foto a una voce già scritta. */
async function aggiungiFotoA(voce, evento) {
    const file = evento.target.files?.[0];
    if (!file) return;

    try {
        const modulo = new FormData();
        modulo.append('foto', file);

        const { data } = await api.post(
            `/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}/foto`,
            modulo,
        );

        // La foto vecchia non vale più: la prossima richiesta prende quella nuova.
        if (foto.value[voce.id]) {
            URL.revokeObjectURL(foto.value[voce.id]);
            delete foto.value[voce.id];
        }

        sostituisci(data);
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        evento.target.value = '';
    }
}

function sostituisci(voce) {
    const i = voci.value.findIndex((v) => v.id === voce.id);
    if (i >= 0) voci.value[i] = voce;
}

function messaggioDi(e) {
    const errori = e.response?.data?.errors;

    return errori
        ? Object.values(errori).flat().join(' ')
        : (e.response?.data?.message || 'Operazione non riuscita.');
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '';
}
</script>

<template>
    <div>
        <div class="card">
            <h3 style="margin-top:0;">Da fare</h3>
            <p class="muted" style="margin-top:0;">
                Il lavoro aperto su questo cantiere. Le vede e le spunta chiunque abbia
                accesso: se l'ha già fatto un collega, deve poterlo dire lui.
            </p>

            <form class="nuova" @submit.prevent="aggiungi">
                <input
                    v-model="nuovoTesto"
                    maxlength="500"
                    placeholder="Chiedere il DURC aggiornato a Rossi…"
                />

                <div class="foto-scelta">
                    <!-- `capture` apre direttamente la fotocamera; senza, il
                         browser mostra il rullino. Due input separati per due
                         gesti diversi. -->
                    <template v-if="daTelefono">
                        <input ref="fotocamera" type="file" accept="image/*" capture="environment"
                               class="nascosto" @change="scegliFoto" />
                        <input ref="galleria" type="file" accept="image/*"
                               class="nascosto" @change="scegliFoto" />
                        <button type="button" class="btn btn-light btn-sm" @click="fotocamera.click()">
                            📷 Scatta
                        </button>
                        <button type="button" class="btn btn-light btn-sm" @click="galleria.click()">
                            🖼 Galleria
                        </button>
                    </template>
                    <template v-else>
                        <input ref="galleria" type="file" accept="image/*"
                               class="nascosto" @change="scegliFoto" />
                        <button type="button" class="btn btn-light btn-sm" @click="galleria.click()">
                            📷 Aggiungi foto
                        </button>
                    </template>

                    <button class="btn" :disabled="!nuovoTesto.trim() || salvando">
                        {{ salvando ? 'Salvataggio…' : 'Aggiungi' }}
                    </button>
                </div>
            </form>

            <div v-if="anteprima" class="anteprima">
                <img :src="anteprima" alt="Foto scelta" />
                <button type="button" class="btn btn-light btn-sm" @click="togliFoto">Togli la foto</button>
            </div>

            <p v-if="errore" class="error">{{ errore }}</p>

            <p v-if="!daFare.length" class="muted vuoto">
                Niente da fare al momento.
            </p>

            <ul v-else class="voci">
                <li v-for="v in daFare" :key="v.id">
                    <label class="riga">
                        <input type="checkbox" :checked="v.fatta" @change="commuta(v)" />
                        <span class="testo">{{ v.testo }}</span>
                    </label>

                    <div class="piede">
                        <small class="muted">
                            {{ v.autore ?? 'utente eliminato' }} · {{ quando(v.creata_il) }}
                        </small>

                        <div class="azioni">
                            <button v-if="v.ha_foto" class="btn btn-light btn-sm"
                                    :disabled="caricandoFoto === v.id" @click="mostraFoto(v)">
                                {{ caricandoFoto === v.id ? '…' : (foto[v.id] ? 'Nascondi foto' : '📷 Vedi foto') }}
                            </button>
                            <label v-else class="btn btn-light btn-sm come-pulsante">
                                📷 Foto
                                <input type="file" accept="image/*" class="nascosto"
                                       @change="aggiungiFotoA(v, $event)" />
                            </label>
                            <button v-if="v.eliminabile" class="btn btn-danger btn-sm" @click="elimina(v)">
                                Elimina
                            </button>
                        </div>
                    </div>

                    <img v-if="foto[v.id]" :src="foto[v.id]" class="foto" alt="Foto della voce" />
                </li>
            </ul>
        </div>

        <!-- Le fatte in una scheda a parte: chiuse, ma non sparite. -->
        <div v-if="fatte.length" class="card">
            <h3 style="margin-top:0;">Fatte</h3>

            <ul class="voci fatte">
                <li v-for="v in fatte" :key="v.id">
                    <label class="riga">
                        <input type="checkbox" :checked="v.fatta" @change="commuta(v)" />
                        <span class="testo">{{ v.testo }}</span>
                    </label>

                    <div class="piede">
                        <small class="muted">
                            Fatta da {{ v.fatto_da ?? 'utente eliminato' }} il {{ quando(v.fatto_il) }}
                        </small>

                        <div class="azioni">
                            <button v-if="v.ha_foto" class="btn btn-light btn-sm"
                                    :disabled="caricandoFoto === v.id" @click="mostraFoto(v)">
                                {{ caricandoFoto === v.id ? '…' : (foto[v.id] ? 'Nascondi foto' : '📷 Vedi foto') }}
                            </button>
                            <button v-if="v.eliminabile" class="btn btn-danger btn-sm" @click="elimina(v)">
                                Elimina
                            </button>
                        </div>
                    </div>

                    <img v-if="foto[v.id]" :src="foto[v.id]" class="foto" alt="Foto della voce" />
                </li>
            </ul>
        </div>
    </div>
</template>

<style scoped>
.nuova { margin-bottom: 14px; }
.nuova input[type="text"], .nuova > input { width: 100%; }

.foto-scelta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 8px;
}

/* Il pulsante vero è il <button>: l'input file resta nascosto ma raggiungibile
   da tastiera attraverso la propria etichetta. */
.nascosto {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    pointer-events: none;
}

.come-pulsante { cursor: pointer; display: inline-flex; align-items: center; }

.anteprima {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin-bottom: 14px;
}

.anteprima img {
    width: 96px;
    height: 96px;
    object-fit: cover;
    border-radius: 8px;
    border: 1px solid var(--border);
}

.voci { list-style: none; margin: 0; padding: 0; }

.voci li {
    padding: 10px 0;
    border-top: 1px solid var(--border);
}

.voci li:last-child { border-bottom: 1px solid var(--border); }

.riga {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    cursor: pointer;
}

/* Bersaglio comodo: la casella si spunta col dito, spesso con i guanti. */
.riga input[type="checkbox"] { width: 20px; height: 20px; margin-top: 1px; flex: 0 0 auto; }

.testo { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.fatte .testo { text-decoration: line-through; color: #8b95a1; }

.piede {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 6px;
    padding-left: 30px;
}

.azioni { display: flex; gap: 6px; flex-wrap: wrap; }

.foto {
    display: block;
    margin: 10px 0 0 30px;
    max-width: min(100%, 420px);
    border-radius: 8px;
    border: 1px solid var(--border);
}

.vuoto { padding: 10px 0; }

@media (max-width: 640px) {
    .piede { padding-left: 0; }
    .foto { margin-left: 0; }
}
</style>
