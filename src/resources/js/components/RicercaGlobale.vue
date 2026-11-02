<script setup>
import { ref, watch, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import SchedaAnagrafica from './SchedaAnagrafica.vue';

/**
 * La casella di ricerca del menu: una sola domanda, "dov'è quel nome?".
 *
 * Non sostituisce i filtri delle pagine di elenco, che servono a restringere un
 * elenco che si sta già guardando. Questa attraversa i tipi — cantieri, imprese,
 * artigiani, lavorazioni — invece di approfondirne uno.
 */
const router = useRouter();

const termine = ref('');
const gruppi = ref([]);
const troppoCorto = ref(false);
const cercando = ref(false);
const aperta = ref(false);

let attesa = null;

watch(termine, (valore) => {
    clearTimeout(attesa);

    if (valore.trim() === '') {
        gruppi.value = [];
        troppoCorto.value = false;
        aperta.value = false;
        return;
    }

    // Si aspetta la fine della digitazione: una richiesta per lettera sarebbe
    // rumore per il server e sfarfallio per chi guarda.
    attesa = setTimeout(cerca, 300);
});

async function cerca() {
    cercando.value = true;
    aperta.value = true;

    try {
        const { data } = await api.get('/ricerca', { params: { q: termine.value.trim() } });
        gruppi.value = data.gruppi;
        troppoCorto.value = data.troppo_corto;
    } catch (e) {
        gruppi.value = [];
    } finally {
        cercando.value = false;
    }
}

/**
 * Il tipo di anagrafica dietro a un risultato, se ce n'è una.
 *
 * I risultati di imprese, artigiani e tecnici portavano all'elenco intero —
 * senza nemmeno la ricerca dentro — cioè a rifare a mano quello che si era
 * appena chiesto. Adesso aprono la scheda di quella riga: chi cerca un nome
 * quasi sempre lo cerca per chiamarlo.
 */
const TIPO_ANAGRAFICA = { imprese: 'impresa', artigiani: 'artigiano', tecnici: 'tecnico' };

const scheda = ref(null);

function vai(risultato) {
    const tipo = TIPO_ANAGRAFICA[risultato.rotta];

    if (tipo) {
        scheda.value = { tipo, id: risultato.id, nome: risultato.titolo };
        chiudi();

        return;
    }

    router.push({
        name: risultato.rotta,
        params: risultato.parametri,
        query: risultato.query ?? {},
    });
    chiudi();
}

function chiudi() {
    termine.value = '';
    gruppi.value = [];
    aperta.value = false;
}

function chiudiSeFuori(evento) {
    if (!evento.target.closest('.ricerca-globale')) aperta.value = false;
}

// Scorciatoia: la ricerca è l'azione più frequente e merita la tastiera.
function scorciatoia(evento) {
    if ((evento.ctrlKey || evento.metaKey) && evento.key === 'k') {
        evento.preventDefault();
        document.querySelector('.ricerca-globale input')?.focus();
    }

    if (evento.key === 'Escape') aperta.value = false;
}

onMounted(() => {
    document.addEventListener('click', chiudiSeFuori);
    document.addEventListener('keydown', scorciatoia);
});

onBeforeUnmount(() => {
    document.removeEventListener('click', chiudiSeFuori);
    document.removeEventListener('keydown', scorciatoia);
    clearTimeout(attesa);
});
</script>

<template>
    <div class="ricerca-globale">
        <input
            v-model="termine"
            type="search"
            placeholder="Cerca ovunque…"
            aria-label="Ricerca globale"
            @focus="if (gruppi.length) aperta = true;"
        />

        <div v-if="aperta" class="pannello" @click.stop>
            <p v-if="cercando" class="stato">Ricerca…</p>

            <p v-else-if="troppoCorto" class="stato">Scrivi almeno due caratteri.</p>

            <p v-else-if="!gruppi.length" class="stato">
                Nessun risultato per «{{ termine }}».
            </p>

            <template v-else>
                <div v-for="gruppo in gruppi" :key="gruppo.chiave" class="gruppo">
                    <div class="titolo-gruppo">{{ gruppo.icona }} {{ gruppo.titolo }}</div>
                    <button
                        v-for="r in gruppo.risultati"
                        :key="`${gruppo.chiave}-${r.id}`"
                        class="risultato"
                        @click="vai(r)"
                    >
                        <span class="risultato-titolo">{{ r.titolo }}</span>
                        <span v-if="r.dettaglio" class="risultato-dettaglio">{{ r.dettaglio }}</span>
                        <!-- Il pezzo di testo in cui compare la parola: per un
                             verbale è la ragione per cui è uscito. -->
                        <span v-if="r.estratto" class="risultato-estratto">{{ r.estratto }}</span>
                    </button>
                </div>

                <p class="stato piccolo">
                    Sono i primi risultati per tipo: per l'elenco completo usa i filtri
                    della pagina.
                </p>
            </template>
        </div>
    </div>

    <Teleport to="body">
        <SchedaAnagrafica
            v-if="scheda"
            :tipo="scheda.tipo"
            :id="scheda.id"
            :nome="scheda.nome"
            @close="scheda = null"
        />
    </Teleport>
</template>

<style scoped>
.ricerca-globale { position: relative; margin-bottom: 14px; }

.ricerca-globale input {
    background: rgba(255, 255, 255, .08);
    border-color: rgba(255, 255, 255, .16);
    color: #eef3f8;
    font-size: .88rem;
    padding: 8px 11px;
}

.ricerca-globale input::placeholder { color: #93a4b6; }

.ricerca-globale input:focus {
    background: rgba(255, 255, 255, .14);
    outline: 2px solid rgba(255, 255, 255, .22);
    border-color: transparent;
}

.pannello {
    position: absolute;
    top: calc(100% + 6px);
    left: 0;
    width: 320px;
    max-height: 62vh;
    overflow-y: auto;
    background: #fff;
    color: #1c2733;
    border-radius: 10px;
    box-shadow: 0 10px 32px rgba(0, 0, 0, .28);
    z-index: 60;
    padding: 6px 0;
}

.gruppo + .gruppo { border-top: 1px solid var(--border); }

.titolo-gruppo {
    padding: 9px 14px 5px;
    font-size: 10.5px;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
    color: #8b95a1;
}

.risultato {
    display: block;
    width: 100%;
    text-align: left;
    background: none;
    border: 0;
    padding: 7px 14px;
    cursor: pointer;
    font: inherit;
    color: inherit;
}

.risultato:hover { background: #f2f6fa; }

.risultato-titolo { display: block; font-size: 13.5px; font-weight: 600; }

.risultato-dettaglio {
    display: block;
    font-size: 11.5px;
    color: #6b7280;
    margin-top: 1px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.risultato-estratto {
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    font-size: 11.5px;
    font-style: italic;
    color: #44505d;
    margin-top: 2px;
}

.stato {
    margin: 0;
    padding: 12px 14px;
    font-size: 12.5px;
    color: #6b7280;
}

.stato.piccolo {
    border-top: 1px solid var(--border);
    font-size: 11.5px;
}

@media (max-width: 768px) {
    .pannello { width: 100%; }
}
</style>
