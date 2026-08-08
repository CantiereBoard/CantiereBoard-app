<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';

// Ogni due minuti: i promemoria hanno risoluzione al minuto, ma tenere aperta
// una richiesta ogni sessanta secondi per un avviso che quasi sempre non c'è
// sarebbe sproporzionato. Al click si ricarica comunque.
const INTERVALLO_MS = 120_000;

const aperta = ref(false);
const caricamento = ref(false);
const notifiche = ref([]);
const nonLette = ref(0);

let timer = null;

async function carica() {
    try {
        const { data } = await api.get('/notifiche');
        notifiche.value = data.notifiche;
        nonLette.value = data.non_lette;
    } catch (e) {
        // Silenzio: la campanella è un accessorio, un errore di rete qui non
        // deve disturbare chi sta lavorando su altro.
    }
}

onMounted(() => {
    carica();
    timer = setInterval(carica, INTERVALLO_MS);
    document.addEventListener('click', chiudiSeFuori);
});

onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('click', chiudiSeFuori);
});

function chiudiSeFuori(evento) {
    if (!evento.target.closest('.campanella')) {
        aperta.value = false;
    }
}

async function apri() {
    aperta.value = !aperta.value;
    if (aperta.value) {
        caricamento.value = true;
        await carica();
        caricamento.value = false;
    }
}

async function segnaLetta(notifica) {
    if (notifica.letta) return;
    await api.post(`/notifiche/${notifica.id}/letta`);
    notifica.letta = true;
    nonLette.value = Math.max(0, nonLette.value - 1);
}

async function segnaTutte() {
    await api.post('/notifiche/tutte-lette');
    notifiche.value.forEach((n) => { n.letta = true; });
    nonLette.value = 0;
}

const etichettaConteggio = computed(() => (nonLette.value > 9 ? '9+' : String(nonLette.value)));

function quando(iso) {
    if (!iso) return '';
    const data = new Date(iso);
    const oggi = new Date();
    const stessoGiorno = data.toDateString() === oggi.toDateString();
    const ora = data.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });

    return stessoGiorno ? `oggi alle ${ora}` : `${formatData(iso)} alle ${ora}`;
}
</script>

<template>
    <div class="campanella">
        <button class="campanella-bottone" @click.stop="apri" :aria-label="`Notifiche: ${nonLette} non lette`">
            🔔
            <span v-if="nonLette > 0" class="campanella-conteggio">{{ etichettaConteggio }}</span>
        </button>

        <div v-if="aperta" class="campanella-pannello" @click.stop>
            <div class="campanella-testata">
                <strong>Notifiche</strong>
                <button v-if="nonLette > 0" class="btn btn-light btn-sm" @click="segnaTutte">
                    Segna tutte lette
                </button>
            </div>

            <p v-if="caricamento" class="campanella-vuoto">Caricamento…</p>

            <p v-else-if="!notifiche.length" class="campanella-vuoto">
                Nessuna notifica. Qui arrivano i promemoria che imposti sulle lavorazioni.
            </p>

            <ul v-else class="campanella-elenco">
                <li v-for="n in notifiche" :key="n.id" :class="{ letta: n.letta }">
                    <router-link
                        v-if="n.cantiere"
                        :to="{ name: 'cantiere', params: { id: n.cantiere.id } }"
                        class="campanella-voce"
                        @click="segnaLetta(n)"
                    >
                        <span class="campanella-titolo">{{ n.lavorazione?.nome ?? 'Promemoria' }}</span>
                        <span class="campanella-meta">{{ n.cantiere.nome }} · {{ quando(n.ricevuta_il) }}</span>
                        <span v-if="n.nota" class="campanella-nota">{{ n.nota }}</span>
                    </router-link>

                    <!-- Senza cantiere non c'è dove atterrare: resta leggibile
                         ma non cliccabile. -->
                    <span v-else class="campanella-voce" @click="segnaLetta(n)">
                        <span class="campanella-titolo">{{ n.lavorazione?.nome ?? 'Promemoria' }}</span>
                        <span class="campanella-meta">{{ quando(n.ricevuta_il) }}</span>
                    </span>
                </li>
            </ul>
        </div>
    </div>
</template>

<style scoped>
.campanella { position: relative; }

.campanella-bottone {
    position: relative;
    background: none;
    border: 0;
    font-size: 17px;
    cursor: pointer;
    padding: 4px 6px;
    line-height: 1;
}

.campanella-conteggio {
    position: absolute;
    top: -2px;
    right: -2px;
    min-width: 16px;
    padding: 0 4px;
    background: var(--rosso);
    color: #fff;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 700;
    line-height: 16px;
    text-align: center;
}

.campanella-pannello {
    position: absolute;
    bottom: calc(100% + 8px);
    left: 0;
    width: 300px;
    max-height: 60vh;
    overflow-y: auto;
    background: #fff;
    color: #1c2733;
    border-radius: 10px;
    box-shadow: 0 8px 28px rgba(0, 0, 0, .22);
    z-index: 50;
}

.campanella-testata {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 12px 14px;
    border-bottom: 1px solid var(--border);
}

.campanella-vuoto {
    margin: 0;
    padding: 16px 14px;
    font-size: 13px;
    color: #6b7280;
}

.campanella-elenco {
    list-style: none;
    margin: 0;
    padding: 0;
}

.campanella-elenco li + li { border-top: 1px solid var(--border); }

/* Le lette restano visibili ma arretrano: la barra colorata a sinistra è
   ciò che distingue a colpo d'occhio quelle ancora da vedere. */
.campanella-elenco li.letta .campanella-voce { opacity: .6; border-left-color: transparent; }

.campanella-voce {
    display: block;
    padding: 11px 14px;
    border-left: 3px solid var(--verde);
    color: inherit;
    cursor: pointer;
}

.campanella-voce:hover { background: #f7f9fb; }

.campanella-titolo { display: block; font-weight: 600; font-size: 13.5px; }
.campanella-meta { display: block; font-size: 11.5px; color: #6b7280; margin-top: 2px; }
.campanella-nota {
    display: block;
    font-size: 12.5px;
    margin-top: 5px;
    white-space: pre-line;
}
</style>
