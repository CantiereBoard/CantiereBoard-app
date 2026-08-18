<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';

// Ogni due minuti: i promemoria hanno risoluzione al minuto, ma tenere aperta
// una richiesta ogni sessanta secondi per un avviso che quasi sempre non c'è
// sarebbe sproporzionato. Al click si ricarica comunque.
const INTERVALLO_MS = 120_000;

/**
 * Quante ne mostra il pannello.
 *
 * La campanella risponde a «è successo qualcosa mentre non guardavo», che si
 * esaurisce nelle prime righe. Un elenco lungo dentro una tendina si scorre
 * male e non si può filtrare: da lì in poi il posto giusto è la pagina.
 */
const NEL_PANNELLO = 8;

const aperta = ref(false);
const caricamento = ref(false);
const notifiche = ref([]);
const nonLette = ref(0);
const bottone = ref(null);
const posizione = ref({});

let timer = null;

const inPannello = computed(() => notifiche.value.slice(0, NEL_PANNELLO));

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
    window.addEventListener('resize', collocaPannello);
});

onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('click', chiudiSeFuori);
    window.removeEventListener('resize', collocaPannello);
});

function chiudiSeFuori(evento) {
    // Il pannello è teletrasportato nel body, quindi non sta più dentro
    // `.campanella`: va nominato a parte o un click al suo interno lo
    // chiuderebbe.
    if (!evento.target.closest('.campanella') && !evento.target.closest('.campanella-pannello')) {
        aperta.value = false;
    }
}

/**
 * Il pannello si colloca da sé, in coordinate di schermo.
 *
 * Non può stare dentro la barra laterale: quella ha `overflow-y: auto` perché
 * con tutti i moduli il menu supera l'altezza dello schermo, e un riquadro con
 * overflow ritaglia tutto ciò che gli esce — è il motivo per cui il pannello si
 * vedeva tagliato. Nemmeno `position: fixed` basterebbe: su mobile la barra ha
 * una `transform` per scorrere via, e una trasformazione rende l'elemento il
 * blocco di contenimento anche dei figli fissi. L'unica uscita è il `Teleport`
 * nel body, e da lì la posizione va calcolata a mano.
 */
function collocaPannello() {
    const riferimento = bottone.value?.getBoundingClientRect();

    if (!riferimento) return;

    const larghezza = Math.min(320, window.innerWidth - 16);
    // Ancorato al bottone, ma senza uscire dallo schermo a destra: la barra
    // laterale è stretta e il pannello è più largo di lei.
    const sinistra = Math.max(8, Math.min(riferimento.left, window.innerWidth - larghezza - 8));

    posizione.value = {
        left: `${sinistra}px`,
        // Si apre verso l'alto: la campanella sta in fondo alla barra.
        bottom: `${window.innerHeight - riferimento.top + 8}px`,
        width: `${larghezza}px`,
        // Su schermi bassi il pannello arriverebbe sopra il bordo: qui si ferma
        // prima e scorre al proprio interno.
        maxHeight: `${Math.max(160, Math.min(window.innerHeight * 0.6, riferimento.top - 16))}px`,
    };
}

async function apri() {
    aperta.value = !aperta.value;

    if (aperta.value) {
        collocaPannello();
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
        <button ref="bottone" class="campanella-bottone" @click.stop="apri"
                :aria-label="`Notifiche: ${nonLette} non lette`">
            🔔
            <span v-if="nonLette > 0" class="campanella-conteggio">{{ etichettaConteggio }}</span>
        </button>

        <Teleport to="body">
        <div v-if="aperta" class="campanella-pannello" :style="posizione" @click.stop>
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
                <li v-for="n in inPannello" :key="n.id" :class="{ letta: n.letta }">
                    <router-link
                        v-if="n.cantiere"
                        :to="{ name: 'cantiere', params: { id: n.cantiere.id } }"
                        class="campanella-voce"
                        @click="segnaLetta(n); aperta = false"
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

            <!-- Sempre presente, anche quando ce ne sono poche: è il posto dove
                 si ritrova quella letta ieri e già scivolata via dalla tendina. -->
            <router-link :to="{ name: 'notifiche' }" class="campanella-tutte" @click="aperta = false">
                Vedi tutte le notifiche
                <span v-if="notifiche.length > NEL_PANNELLO" class="muted">
                    (qui le ultime {{ NEL_PANNELLO }})
                </span>
            </router-link>
        </div>
        </Teleport>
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

/* Posizione, larghezza e altezza massima arrivano da `collocaPannello()`:
   teletrasportato nel body, non ha più un riferimento da cui dedurle. */
.campanella-pannello {
    position: fixed;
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

.campanella-tutte {
    display: block;
    padding: 11px 14px;
    border-top: 1px solid var(--border);
    font-size: 13px;
    font-weight: 600;
    text-align: center;
    /* Resta agganciato in fondo mentre l'elenco sopra scorre. */
    position: sticky;
    bottom: 0;
    background: #fff;
}

.campanella-tutte .muted { font-weight: 400; }
</style>
