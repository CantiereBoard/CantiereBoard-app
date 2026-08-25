<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { daTelefono } from '../lib/foto';
import VoceDaFare from './VoceDaFare.vue';

/**
 * Le cose da fare di un cantiere, divise in due elenchi.
 *
 * «Controllare il parapetto al secondo piano» e «mandare il POS al committente»
 * non si guardano nello stesso momento: la prima sul posto, col telefono in
 * mano; la seconda alla scrivania. Un elenco solo con un'etichetta
 * costringerebbe a filtrare ogni volta per vedere quello che serve adesso.
 *
 * Le fatte scendono in una scheda a parte invece di sparire: su un cantiere
 * «l'ha già fatto qualcuno?» è una domanda frequente quanto «cosa manca».
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
});

const AMBITI = [
    {
        chiave: 'cantiere',
        titolo: '🏗 Da fare o controllare in cantiere',
        spiegazione: 'Quello che si guarda sul posto. Ogni voce si può commentare '
            + 'sopralluogo per sopralluogo, con la foto di quel giorno.',
        invito: 'Controllare il parapetto al secondo piano…',
    },
    {
        chiave: 'studio',
        titolo: '🗂 Da fare in studio',
        spiegazione: 'Quello che si fa dalla scrivania. Compare anche nella tua '
            + 'pagina iniziale, insieme a quello degli altri cantieri.',
        invito: 'Mandare il POS aggiornato al committente…',
    },
];

const voci = ref([]);
const nuovo = ref({ cantiere: '', studio: '' });

// Le etichette dell'organizzazione, decise dall'amministratore. Servono solo
// alle voci di studio: in cantiere conta dove sta il problema, e la voce lo
// dice già da sé.
const etichette = ref([]);
const etichetteScelte = ref([]);

// Le persone dell'organizzazione, per dire chi deve fare una cosa. Vale per
// tutte e due le liste: «qualcuno chiami l'impresa» è il modo migliore perché
// non chiami nessuno.
const utenti = ref([]);
const incaricato = ref({ cantiere: '', studio: '' });
const nuovaFoto = ref(null);
const anteprima = ref('');
const ambitoConFoto = ref(null);   // a quale dei due moduli appartiene la foto scelta
const salvando = ref(null);
const errore = ref('');

const telefono = daTelefono();

const aperte = (ambito) => voci.value.filter((v) => !v.fatta && v.ambito === ambito);
const fatte = computed(() => voci.value.filter((v) => v.fatta));

async function carica() {
    voci.value = (await api.get(`/cantieri/${props.cantiereId}/cose-da-fare`)).data;
}

async function caricaEtichette() {
    etichette.value = (await api.get('/etichette-da-fare')).data;
}

async function caricaUtenti() {
    utenti.value = (await api.get('/users')).data;
}

onMounted(() => {
    carica();
    caricaEtichette();
    caricaUtenti();
});

function commutaEtichetta(id) {
    etichetteScelte.value = etichetteScelte.value.includes(id)
        ? etichetteScelte.value.filter((x) => x !== id)
        : [...etichetteScelte.value, id];
}

onBeforeUnmount(() => {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);
});

function scegliFoto(evento, ambito) {
    const file = evento.target.files?.[0];
    if (!file) return;

    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    nuovaFoto.value = file;
    anteprima.value = URL.createObjectURL(file);
    ambitoConFoto.value = ambito;
}

function togliFoto() {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    nuovaFoto.value = null;
    anteprima.value = '';
    ambitoConFoto.value = null;

    // Gli input file conservano la scelta: senza azzerarli, riscegliere lo
    // stesso file non farebbe scattare `change` e la foto non tornerebbe.
    for (const input of document.querySelectorAll('.nuova input[type="file"]')) {
        input.value = '';
    }
}

async function aggiungi(ambito) {
    const testo = nuovo.value[ambito].trim();
    if (!testo || salvando.value) return;

    salvando.value = ambito;
    errore.value = '';

    try {
        const modulo = new FormData();
        modulo.append('testo', testo);
        modulo.append('ambito', ambito);

        // La foto vale per il modulo in cui è stata scelta: sceglierne una
        // sotto «cantiere» e vedersela finire su una voce di studio sarebbe
        // una sorpresa.
        if (nuovaFoto.value && ambitoConFoto.value === ambito) {
            modulo.append('foto', nuovaFoto.value);
        }

        // Solo in studio: il server rifiuta le etichette sulle voci di
        // cantiere, e mandarle vuote qui eviterebbe il rifiuto ma non
        // l'equivoco.
        if (ambito === 'studio') {
            for (const id of etichetteScelte.value) modulo.append('etichette[]', id);
        }

        // Facoltativo: molte voci si scrivono per non dimenticarle, e chi le
        // farà si decide dopo.
        if (incaricato.value[ambito]) modulo.append('assegnato_a', incaricato.value[ambito]);

        const { data } = await api.post(`/cantieri/${props.cantiereId}/cose-da-fare`, modulo);

        voci.value.unshift(data);
        nuovo.value[ambito] = '';
        if (ambitoConFoto.value === ambito) togliFoto();

        // Le etichette scelte non si azzerano, a differenza del testo e della
        // foto: chi inserisce cinque telefonate di fila non deve ripetere la
        // stessa scelta cinque volte.
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        salvando.value = null;
    }
}

async function commuta(voce) {
    try {
        const { data } = await api.put(
            `/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}/fatto`,
            { fatto: !voce.fatta },
        );

        // La risposta non porta i commenti già caricati: tenerli evita che la
        // discussione sparisca spuntando la voce.
        aggiorna({ ...data, commenti: voce.commenti });
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

async function elimina(voce) {
    if (!confirm('Eliminare questa voce e i suoi commenti?')) return;

    try {
        await api.delete(`/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}`);
        voci.value = voci.value.filter((v) => v.id !== voce.id);
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

function aggiorna(voce) {
    const i = voci.value.findIndex((v) => v.id === voce.id);
    if (i >= 0) voci.value[i] = voce;
}

function messaggioDi(e) {
    const errori = e.response?.data?.errors;

    return errori
        ? Object.values(errori).flat().join(' ')
        : (e.response?.data?.message || 'Operazione non riuscita.');
}
</script>

<template>
    <div>
        <p v-if="errore" class="error">{{ errore }}</p>

        <div v-for="ambito in AMBITI" :key="ambito.chiave" class="card">
            <h3 style="margin-top:0;">{{ ambito.titolo }}</h3>
            <p class="muted" style="margin-top:0;">{{ ambito.spiegazione }}</p>

            <form class="nuova" @submit.prevent="aggiungi(ambito.chiave)">
                <input v-model="nuovo[ambito.chiave]" maxlength="500" :placeholder="ambito.invito" />

                <div class="strumenti">
                    <template v-if="telefono">
                        <input type="file" accept="image/*" capture="environment"
                               class="nascosto" :id="`scatta-${ambito.chiave}`"
                               @change="scegliFoto($event, ambito.chiave)" />
                        <input type="file" accept="image/*" class="nascosto" :id="`galleria-${ambito.chiave}`"
                               @change="scegliFoto($event, ambito.chiave)" />
                        <label class="btn btn-light btn-sm come-pulsante" :for="`scatta-${ambito.chiave}`">📷 Scatta</label>
                        <label class="btn btn-light btn-sm come-pulsante" :for="`galleria-${ambito.chiave}`">🖼 Galleria</label>
                    </template>
                    <template v-else>
                        <input type="file" accept="image/*" class="nascosto" :id="`galleria-${ambito.chiave}`"
                               @change="scegliFoto($event, ambito.chiave)" />
                        <label class="btn btn-light btn-sm come-pulsante" :for="`galleria-${ambito.chiave}`">📷 Foto</label>
                    </template>

                    <button class="btn" :disabled="!nuovo[ambito.chiave].trim() || salvando === ambito.chiave">
                        {{ salvando === ambito.chiave ? 'Salvataggio…' : 'Aggiungi' }}
                    </button>
                </div>

                <div class="incarico">
                    <label :for="`incaricato-${ambito.chiave}`" class="muted">Assegna a</label>
                    <select :id="`incaricato-${ambito.chiave}`" v-model="incaricato[ambito.chiave]">
                        <option value="">nessuno per ora</option>
                        <option v-for="u in utenti" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>
                </div>

                <!-- Le etichette solo in studio, e solo se l'amministratore ne
                     ha create: due caselle vuote non spiegherebbero niente. -->
                <div v-if="ambito.chiave === 'studio' && etichette.length" class="etichette-scelta">
                    <button v-for="e in etichette" :key="e.id" type="button"
                            class="etichetta" :class="{ spenta: !etichetteScelte.includes(e.id) }"
                            :style="{ background: e.colore }"
                            :aria-pressed="etichetteScelte.includes(e.id)"
                            @click="commutaEtichetta(e.id)">
                        <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                    </button>
                </div>

                <div v-if="anteprima && ambitoConFoto === ambito.chiave" class="anteprima">
                    <img :src="anteprima" alt="Foto scelta" />
                    <button type="button" class="btn btn-light btn-sm" @click="togliFoto">Togli la foto</button>
                </div>
            </form>

            <p v-if="!aperte(ambito.chiave).length" class="muted vuoto">
                Niente da fare {{ ambito.chiave === 'cantiere' ? 'in cantiere' : 'in studio' }} al momento.
            </p>

            <ul v-else class="voci">
                <VoceDaFare
                    v-for="v in aperte(ambito.chiave)"
                    :key="v.id"
                    :voce="v"
                    :cantiere-id="cantiereId"
                    :etichette="etichette"
                    :utenti="utenti"
                    @commuta="commuta"
                    @elimina="elimina"
                    @aggiornata="aggiorna"
                />
            </ul>
        </div>

        <!-- Le fatte insieme, dei due ambiti: chiuse, ma non sparite. -->
        <div v-if="fatte.length" class="card">
            <h3 style="margin-top:0;">Fatte</h3>

            <ul class="voci fatte">
                <VoceDaFare
                    v-for="v in fatte"
                    :key="v.id"
                    :voce="v"
                    :cantiere-id="cantiereId"
                    :etichette="etichette"
                    :utenti="utenti"
                    @commuta="commuta"
                    @elimina="elimina"
                    @aggiornata="aggiorna"
                />
            </ul>
        </div>
    </div>
</template>

<style scoped>
.nuova { margin-bottom: 14px; }
.nuova > input { width: 100%; }

.strumenti { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }

/* L'input vero resta nascosto ma raggiungibile: il pulsante è la sua <label>,
   che funziona anche da tastiera senza JavaScript di mezzo. */
.nascosto {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    pointer-events: none;
}

.come-pulsante { cursor: pointer; display: inline-flex; align-items: center; }

.incarico { display: flex; align-items: center; gap: 8px; margin-top: 8px; }
.incarico select { width: auto; min-width: 180px; }

.etichette-scelta { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }

.etichetta {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 10px;
    border: 0;
    border-radius: 999px;
    color: #fff;
    font-size: .78rem;
    font-weight: 600;
    cursor: pointer;
}

/* Le non scelte restano leggibili ma spente: si vede subito quali sono
   attive senza doverle confrontare a due a due. */
.etichetta.spenta { opacity: .38; }

.anteprima { display: flex; align-items: flex-start; gap: 10px; margin-top: 10px; }

.anteprima img {
    width: 96px;
    height: 96px;
    object-fit: cover;
    border-radius: 8px;
    border: 1px solid var(--border);
}

.voci { list-style: none; margin: 0; padding: 0; }
.fatte :deep(.testo) { text-decoration: line-through; color: #8b95a1; }
.vuoto { padding: 10px 0; }
</style>
