<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { chiediPosizione, osservaPermessoPosizione } from '../lib/posizione';
import { inModalitaApp, safariIos, sistemaMobile } from '../lib/installazione';

/**
 * Il bollino che dice se il telefono sta dando la posizione, e che porta a
 * cambiarlo.
 *
 * Serve perché la pagina «Sono in cantiere», quando la posizione manca,
 * funziona lo stesso e non dice niente (è voluto: l'ordine di sempre va
 * benissimo). Il rovescio è che chi ha risposto «no» una volta, magari per
 * sbaglio con il pollice, non scopre mai che i cantieri potevano mettersi in
 * fila da soli.
 *
 * ## Quello che una pagina può fare, e quello che no
 *
 * Nessun browser lascia a una pagina aprire le proprie impostazioni dei
 * permessi, né togliere un permesso già dato: sono decisioni dell'utente, ed
 * è giusto che una pagina non possa prenderle al posto suo. L'unica finestra
 * che una pagina può far comparire è la richiesta «consenti / blocca», e solo
 * finché l'utente non ha già risposto. Quindi:
 *
 * - **da chiedere** — il tocco fa comparire la richiesta del browser;
 * - **concessa** o **negata** — il tocco apre qui sotto i passi per
 *   cambiarla, scritti per il telefono e il browser che si stanno usando:
 *   «vai nelle impostazioni» senza dire dove è il modo di non farlo fare.
 *
 * Su un browser che lo stato non lo dice (Safari prima della 16) il bollino
 * parte da «da chiedere» e si corregge con la risposta.
 */
const emit = defineEmits(['posizione']);

const stato = ref(null); // concessa | da-chiedere | negata | assente | ignota
const cercando = ref(false);
const aperto = ref(false);
const errore = ref('');
let smetti = () => {};

const sistema = sistemaMobile();
const comeApp = inModalitaApp();

async function osserva() {
    smetti();
    smetti = await osservaPermessoPosizione((nuovo) => {
        const prima = stato.value;
        stato.value = nuovo;

        // Riattivata nelle impostazioni e tornati alla pagina: la posizione
        // si prende da sola, è quello per cui si è andati a cambiarla.
        if (nuovo === 'concessa' && prima && prima !== 'concessa') {
            aperto.value = false;
            trova();
        }
    });
}

// Safari non sempre annuncia il cambiamento: si rilegge tornando alla pagina.
function alRitorno() {
    if (document.visibilityState === 'visible') osserva();
}

onMounted(() => {
    osserva();
    document.addEventListener('visibilitychange', alRitorno);
});

onBeforeUnmount(() => {
    smetti();
    document.removeEventListener('visibilitychange', alRitorno);
});

async function trova() {
    cercando.value = true;
    errore.value = '';

    try {
        emit('posizione', await chiediPosizione({ precisa: true, attesa: 15000, vecchiaAl: 60000 }));
        if (stato.value === 'ignota' || stato.value === 'da-chiedere') stato.value = 'concessa';
    } catch (e) {
        if (e.motivo === 'negata') {
            stato.value = 'negata';
            aperto.value = true;
        } else {
            errore.value = e.message;
        }
    } finally {
        cercando.value = false;
    }
}

function tocca() {
    if (stato.value === 'da-chiedere' || stato.value === 'ignota') {
        trova();
    } else {
        aperto.value = !aperto.value;
    }
}

const aspetto = computed(() => ({
    concessa: { icona: '📍', testo: 'Posizione condivisa', classe: 'si' },
    'da-chiedere': { icona: '📍', testo: 'Condividi la posizione', classe: 'chiedi' },
    ignota: { icona: '📍', testo: 'Condividi la posizione', classe: 'chiedi' },
    negata: { icona: '🚫', testo: 'Posizione bloccata', classe: 'no' },
    assente: { icona: '⚠️', testo: 'Posizione non disponibile', classe: 'no' },
}[stato.value] ?? null));

/** I passi per cambiare il permesso, per questo telefono e questo browser. */
const passi = computed(() => {
    if (stato.value === 'assente') {
        return [
            window.isSecureContext
                ? 'Questo browser non sa dare la posizione: prova con Chrome o Safari.'
                : 'Il browser dà la posizione solo alle pagine aperte in https: chiedi a chi gestisce il portale.',
        ];
    }

    const verbo = stato.value === 'concessa' ? 'scegli «Chiedi» o «Blocca»' : 'scegli «Consenti»';

    if (sistema === 'ios') {
        if (comeApp || safariIos()) {
            return [
                comeApp
                    ? 'Apri Impostazioni dell\'iPhone › Privacy e sicurezza › Localizzazione.'
                    : 'In Safari tocca l\'icona a sinistra dell\'indirizzo (aA) › Impostazioni sito web › Posizione, e ' + verbo + '.',
                comeApp
                    ? 'Alla voce «Siti web di Safari» scegli «Mentre usi l\'app» per condividerla, «Mai» per non farlo.'
                    : 'Se non cambia niente: Impostazioni dell\'iPhone › Privacy e sicurezza › Localizzazione › Siti web di Safari, «Mentre usi l\'app».',
                'Poi torna qui: il bollino si aggiorna da solo.',
            ];
        }

        return [
            'Apri Impostazioni dell\'iPhone, scorri fino al browser che stai usando (Chrome, Firefox…) › Posizione.',
            stato.value === 'concessa' ? 'Scegli «Mai» per non condividerla più.' : 'Scegli «Mentre usi l\'app».',
            'Poi torna qui: il bollino si aggiorna da solo.',
        ];
    }

    if (sistema === 'android') {
        return [
            comeApp
                ? 'Tocca i tre puntini in alto (o tieni premuta l\'icona dell\'app) › Impostazioni sito › Posizione, e ' + verbo + '.'
                : 'Tocca l\'icona a sinistra dell\'indirizzo › Autorizzazioni (o Impostazioni sito) › Posizione, e ' + verbo + '.',
            stato.value === 'negata'
                ? 'Controlla anche che la localizzazione del telefono sia accesa: è l\'icona «Posizione» nella tendina in alto.'
                : null,
            'Poi torna qui: il bollino si aggiorna da solo.',
        ].filter(Boolean);
    }

    return [
        'Clicca l\'icona a sinistra dell\'indirizzo (il lucchetto o le regolazioni) › Posizione, e ' + verbo + '.',
        'Poi torna qui: il bollino si aggiorna da solo.',
    ];
});
</script>

<template>
    <div v-if="aspetto" class="badge-posizione">
        <button type="button" class="badge" :class="aspetto.classe" :aria-expanded="aperto" :disabled="cercando" @click="tocca">
            <span aria-hidden="true">{{ aspetto.icona }}</span>
            {{ cercando ? 'Cerco dove sei…' : aspetto.testo }}
            <span v-if="!cercando && (stato === 'concessa' || stato === 'negata' || stato === 'assente')" class="cambia" aria-hidden="true">›</span>
        </button>

        <p v-if="errore" class="muted errore">{{ errore }}</p>

        <div v-if="aperto" class="passi">
            <p v-if="stato === 'concessa'">
                Il telefono sta dando la posizione a questa pagina, che la usa solo per mettere in fila i cantieri
                dal più vicino: resta sul telefono e non va al server. Il permesso lo toglie il browser, non la pagina:
            </p>
            <p v-else-if="stato === 'negata'">
                La posizione è bloccata per questo sito, e il browser non la richiede più da solo. Si riattiva
                dalle sue impostazioni:
            </p>
            <ol>
                <li v-for="p in passi" :key="p">{{ p }}</li>
            </ol>
            <button v-if="stato === 'negata'" type="button" class="btn secondary" @click="trova">Ho cambiato, riprova</button>
        </div>
    </div>
</template>

<style scoped>
.badge-posizione { margin: -4px 0 12px; }

.badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 999px;
    border: 1px solid transparent;
    font: inherit;
    font-size: .88rem;
    font-weight: 700;
    cursor: pointer;
    min-height: 36px;
}

.badge.si { background: #e3f4ea; color: #1f6b3d; border-color: #b9e0c8; }
.badge.chiedi { background: #e7f0fb; color: var(--primary); border-color: #c7dbf3; }
.badge.no { background: #fdecea; color: #a5281b; border-color: #f5c6c0; }
.badge:disabled { opacity: .7; cursor: default; }

.cambia { font-size: 1.1rem; line-height: 1; }

.errore { margin: 6px 0 0; font-size: .85rem; }

.passi {
    margin-top: 8px;
    padding: 10px 12px;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 10px;
    font-size: .9rem;
    max-width: 520px;
}

.passi p { margin: 0 0 6px; }
.passi ol { margin: 0 0 8px; padding-left: 20px; }
.passi li { margin-bottom: 4px; }
</style>
