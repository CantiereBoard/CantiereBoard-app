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
onMounted(carica);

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

        const { data } = await api.post(`/cantieri/${props.cantiereId}/cose-da-fare`, modulo);

        voci.value.unshift(data);
        nuovo.value[ambito] = '';
        if (ambitoConFoto.value === ambito) togliFoto();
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
