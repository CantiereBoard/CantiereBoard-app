<script setup>
import { ref, onMounted } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';

/**
 * L'archivio delle notifiche.
 *
 * La campanella mostra le ultime e risponde a «è successo qualcosa mentre non
 * guardavo». Questa pagina risponde a un'altra domanda — «cos'era quella cosa
 * di martedì» — e serve a chi ne riceve tante, dove una tendina di otto righe
 * non basta più.
 *
 * Si scorre all'indietro a cursore invece che a pagine numerate: l'elenco
 * cresce dalla cima, e con le pagine una notifica nuova farebbe ricomparire in
 * fondo una già vista.
 */
const notifiche = ref([]);
const nonLette = ref(0);
const altre = ref(false);
const caricando = ref(true);
const inCoda = ref(false);
const soloNonLette = ref(false);

async function carica({ seguito = false } = {}) {
    const parametri = {};

    if (soloNonLette.value) parametri.solo_non_lette = 1;
    // Il cursore è l'ultima riga già in pagina.
    if (seguito && notifiche.value.length) {
        parametri.prima_di = notifiche.value[notifiche.value.length - 1].id;
    }

    const { data } = await api.get('/notifiche/archivio', { params: parametri });

    notifiche.value = seguito ? [...notifiche.value, ...data.notifiche] : data.notifiche;
    nonLette.value = data.non_lette;
    altre.value = data.altre;
}

onMounted(async () => {
    try {
        await carica();
    } finally {
        caricando.value = false;
    }
});

/** Il filtro riparte dalla cima: il cursore vecchio non vale sull'altro elenco. */
async function commutaFiltro() {
    soloNonLette.value = !soloNonLette.value;
    caricando.value = true;

    try {
        await carica();
    } finally {
        caricando.value = false;
    }
}

async function altrePagine() {
    inCoda.value = true;

    try {
        await carica({ seguito: true });
    } finally {
        inCoda.value = false;
    }
}

async function segnaLetta(notifica) {
    if (notifica.letta) return;

    await api.post(`/notifiche/${notifica.id}/letta`);
    notifica.letta = true;
    nonLette.value = Math.max(0, nonLette.value - 1);

    // Col filtro attivo la riga appena letta non appartiene più all'elenco che
    // si sta guardando: sparisce, invece di restare lì a contraddirlo.
    if (soloNonLette.value) {
        notifiche.value = notifiche.value.filter((n) => n.id !== notifica.id);
    }
}

async function segnaTutte() {
    await api.post('/notifiche/tutte-lette');
    notifiche.value.forEach((n) => { n.letta = true; });
    nonLette.value = 0;

    if (soloNonLette.value) notifiche.value = [];
}

function quando(iso) {
    if (!iso) return '';

    const data = new Date(iso);
    const oggi = new Date();
    const ora = data.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });

    return data.toDateString() === oggi.toDateString()
        ? `oggi alle ${ora}`
        : `${formatData(iso)} alle ${ora}`;
}
</script>

<template>
    <div>
        <h1>Notifiche</h1>
        <p class="subtitle" style="margin-top:0;">
            I promemoria che ti sono stati recapitati, dal più recente.
        </p>

        <div class="toolbar" style="margin-bottom:14px;">
            <label class="filtro">
                <input type="checkbox" :checked="soloNonLette" @change="commutaFiltro" />
                <span>Solo quelle da leggere</span>
            </label>

            <button v-if="nonLette > 0" class="btn btn-light btn-sm" @click="segnaTutte">
                Segna tutte lette ({{ nonLette }})
            </button>
        </div>

        <div v-if="caricando" class="empty">Caricamento…</div>

        <p v-else-if="!notifiche.length" class="card muted" style="margin:0;">
            <template v-if="soloNonLette">Non hai notifiche da leggere.</template>
            <template v-else>
                Nessuna notifica. Qui arrivano i promemoria che imposti sulle lavorazioni.
            </template>
        </p>

        <template v-else>
            <ul class="elenco-notifiche card">
                <li v-for="n in notifiche" :key="n.id" :class="{ letta: n.letta }">
                    <component
                        :is="n.cantiere ? 'router-link' : 'div'"
                        v-bind="n.cantiere ? { to: { name: 'cantiere', params: { id: n.cantiere.id } } } : {}"
                        class="voce"
                        @click="segnaLetta(n)"
                    >
                        <span class="titolo">{{ n.lavorazione?.nome ?? 'Promemoria' }}</span>
                        <span class="meta">
                            <template v-if="n.cantiere">{{ n.cantiere.nome }} · </template>
                            {{ quando(n.ricevuta_il) }}
                        </span>
                        <span v-if="n.nota" class="nota">{{ n.nota }}</span>
                    </component>
                </li>
            </ul>

            <div v-if="altre" style="margin-top:14px; text-align:center;">
                <button class="btn btn-light" :disabled="inCoda" @click="altrePagine">
                    {{ inCoda ? 'Caricamento…' : 'Carica le precedenti' }}
                </button>
            </div>
        </template>
    </div>
</template>

<style scoped>
.filtro {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 14px;
    cursor: pointer;
}

.filtro input { width: 17px; height: 17px; }

.elenco-notifiche { list-style: none; margin: 0; padding: 0; overflow: hidden; }
.elenco-notifiche li + li { border-top: 1px solid var(--border); }

/* Come nella campanella: le lette restano leggibili ma arretrano, e la barra
   colorata a sinistra è ciò che distingue quelle ancora da vedere. */
.elenco-notifiche li.letta .voce { opacity: .6; border-left-color: transparent; }

.voce {
    display: block;
    padding: 13px 16px;
    border-left: 3px solid var(--verde);
    color: inherit;
}

a.voce { cursor: pointer; }
a.voce:hover { background: #f7f9fb; }

.titolo { display: block; font-weight: 600; font-size: 14px; }
.meta { display: block; font-size: 12px; color: #6b7280; margin-top: 2px; }
.nota { display: block; font-size: 13px; margin-top: 6px; white-space: pre-line; }
</style>
