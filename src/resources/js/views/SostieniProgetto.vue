<script setup>
/**
 * Sostieni il progetto: i modi per contribuire con una donazione.
 *
 * Solo collegamenti verso i servizi esterni, aperti in una scheda nuova. Un
 * pulsante incorporato (il widget di Ko-fi, quello di PayPal) caricherebbe gli
 * script e i cookie del servizio su questa pagina, e con loro l'obbligo di un
 * banner del consenso che oggi non serve: l'informativa cookie dice «nessun
 * cookie di terze parti», e deve restare vero.
 *
 * I canali arrivano da `/api/sostegno` (vedi config/sostegno.php): un
 * indirizzo di donazione cambia, e cambiarlo non deve voler dire ricompilare.
 */
import { ref, onMounted } from 'vue';
import api from '../lib/api';

/** Come si presenta ogni canale: le chiavi sono quelle di config/sostegno.php. */
const CANALI = {
    kofi: {
        nome: 'Ko-fi',
        icona: '☕',
        testo: 'Un caffè o un contributo mensile, con carta o PayPal, senza bisogno di un account.',
        azione: 'Offri un caffè',
    },
    liberapay: {
        nome: 'Liberapay',
        icona: '🔁',
        testo: 'Una piccola cifra ricorrente, ogni settimana, mese o anno. Si sospende quando si vuole.',
        azione: 'Dona con Liberapay',
    },
    github: {
        nome: 'GitHub Sponsors',
        icona: '💜',
        testo: 'Per chi ha già un account GitHub: una sponsorizzazione mensile o una tantum.',
        azione: 'Diventa sponsor',
    },
    paypal: {
        nome: 'PayPal',
        icona: '💳',
        testo: 'Una donazione libera dal tuo conto PayPal.',
        azione: 'Dona con PayPal',
    },
};

const canali = ref([]);
const bonifico = ref(null);
const caricato = ref(false);
const copiato = ref(false);

onMounted(async () => {
    try {
        const { data } = await api.get('/sostegno');
        canali.value = (data.canali ?? []).filter((c) => CANALI[c.chiave]);
        bonifico.value = data.bonifico ?? null;
    } catch (e) {
        // Resta la pagina con il solo testo: chi vuole aiutare può sempre
        // segnalare, contribuire al codice o parlarne.
    } finally {
        caricato.value = true;
    }
});

async function copiaIban() {
    try {
        await navigator.clipboard.writeText(bonifico.value.iban.replace(/\s+/g, ''));
        copiato.value = true;
        setTimeout(() => { copiato.value = false; }, 2000);
    } catch (e) {
        // Senza appunti (http, permessi) l'IBAN resta lì da selezionare.
    }
}
</script>

<template>
    <article class="sostieni">
        <h1>Sostieni il progetto</h1>
        <p class="sostieni__intro">
            CantiereBoard è software libero: lo puoi usare, studiare e installare sul tuo server senza
            pagare niente. Dietro ci sono ore di sviluppo, di prove sui cantieri veri e di server
            accesi. Se il programma ti fa risparmiare tempo, un contributo aiuta a farlo crescere:
            nuove funzioni, correzioni più rapide, e la certezza che resti libero.
        </p>

        <p v-if="!caricato" class="muted">Caricamento…</p>

        <template v-else>
            <div v-if="canali.length" class="sostieni__canali">
                <a v-for="c in canali" :key="c.chiave" :href="c.url" target="_blank" rel="noopener"
                   class="canale">
                    <span class="canale__icona" aria-hidden="true">{{ CANALI[c.chiave].icona }}</span>
                    <span class="canale__testo">
                        <strong>{{ CANALI[c.chiave].nome }}</strong>
                        <span>{{ CANALI[c.chiave].testo }}</span>
                    </span>
                    <span class="canale__azione">{{ CANALI[c.chiave].azione }} ↗</span>
                </a>
            </div>

            <section v-if="bonifico" class="bonifico">
                <h2>Con un bonifico</h2>
                <p class="muted">
                    Senza commissioni, ed è il modo più semplice se la donazione deve passare
                    dall'amministrazione dello studio.
                </p>
                <dl>
                    <template v-if="bonifico.intestatario">
                        <dt>Intestatario</dt>
                        <dd>{{ bonifico.intestatario }}</dd>
                    </template>
                    <dt>IBAN</dt>
                    <dd class="iban">
                        <code>{{ bonifico.iban }}</code>
                        <button type="button" class="btn btn-sm btn-light" @click="copiaIban">
                            {{ copiato ? 'Copiato ✓' : 'Copia' }}
                        </button>
                    </dd>
                    <template v-if="bonifico.causale">
                        <dt>Causale</dt>
                        <dd>{{ bonifico.causale }}</dd>
                    </template>
                </dl>
            </section>

            <p v-if="!canali.length && !bonifico" class="riquadro">
                Su questa installazione non sono ancora indicati i canali per le donazioni.
            </p>
        </template>

        <h2>Anche senza soldi</h2>
        <ul>
            <li>Segnala un difetto o proponi una funzione: è il modo più diretto per migliorarlo.</li>
            <li>Parlane con i colleghi: uno studio che lo conosce per passaparola vale più di qualunque pubblicità.</li>
            <li>Se scrivi codice, i contributi sono benvenuti: le regole sono nel file CONTRIBUTING del progetto.</li>
        </ul>

        <p class="muted sostieni__nota">
            Le donazioni si fanno sul sito del servizio scelto, con le sue condizioni e le sue
            ricevute: da questa pagina non passa nessun pagamento e nessun dato di pagamento.
            Una donazione è un regalo al progetto e non dà diritto a un'assistenza o a una licenza
            commerciale.
        </p>
    </article>
</template>

<style scoped>
.sostieni {
    max-width: 780px;
    margin: 0 auto;
    padding: 28px 20px 40px;
    line-height: 1.6;
    color: #1c2733;
}

.sostieni h1 { font-size: 1.7rem; margin: 0 0 10px; }
.sostieni h2 { font-size: 1.15rem; margin: 30px 0 8px; padding-top: 14px; border-top: 1px solid var(--border); }
.sostieni ul { padding-left: 22px; }
.sostieni li { margin: 4px 0; }
.sostieni__intro { font-size: 1.02rem; }
.sostieni__nota { font-size: .85rem; margin-top: 28px; }

.sostieni__canali { display: grid; gap: 10px; margin: 18px 0; }

.canale {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px 16px;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 10px;
    color: inherit;
    text-decoration: none;
    transition: border-color .12s, box-shadow .12s;
}

.canale:hover { border-color: var(--primary); box-shadow: 0 2px 10px rgba(15, 25, 40, .08); }
.canale__icona { font-size: 1.7rem; flex: 0 0 auto; }
.canale__testo { display: flex; flex-direction: column; flex: 1; min-width: 0; }
.canale__testo span { color: #5d6873; font-size: .9rem; line-height: 1.4; }
.canale__azione { flex: 0 0 auto; color: var(--primary); font-weight: 600; font-size: .9rem; white-space: nowrap; }

.bonifico dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 14px; margin: 10px 0; }
.bonifico dt { color: #6b7785; font-size: .9rem; }
.bonifico dd { margin: 0; }
.iban { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.iban code { background: #eef1f5; padding: 3px 8px; border-radius: 4px; font-size: .95rem; letter-spacing: .03em; }

.riquadro { background: #fff; border: 1px solid var(--border); border-radius: 8px; padding: 12px 16px; }

@media (max-width: 560px) {
    .canale { flex-wrap: wrap; }
    .canale__azione { width: 100%; text-align: right; }
}
</style>
