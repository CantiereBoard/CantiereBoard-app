<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    inModalitaApp,
    installa,
    installata,
    richiestaInstallazione,
    safariIos,
    sistemaMobile,
} from '../lib/installazione';

/**
 * L'invito a installare l'app, per chi la apre dal browser del telefono.
 *
 * Installata si apre dall'icona a tutto schermo, senza la barra del browser,
 * e su iPhone è l'unico modo di ricevere le notifiche push. Da computer non
 * compare: lì il browser lo propone già da sé nella barra degli indirizzi.
 *
 * «Non ora» lo nasconde per un mese su quel telefono: un invito che torna a
 * ogni pagina diventa un fastidio, uno che non torna mai si dimentica.
 */

const CHIAVE = 'cb.invitoInstallazione';
const PAUSA_GIORNI = 30;

// Su Android l'evento di Chrome può arrivare qualche istante dopo il
// caricamento: prima di ripiegare sulle istruzioni a mano lo si aspetta un po'.
const ATTESA_MS = 2500;

const sistema = sistemaMobile();
const pronto = ref(false);
const nascosto = ref(rimandato());
let timer = null;

const visibile = computed(() => (
    sistema !== null
    && pronto.value
    && !nascosto.value
    && !installata.value
    && !inModalitaApp()
));

// Chrome su Android ha il suo pulsante; Firefox, Samsung Internet e gli altri
// lo hanno solo nel menu.
const pulsante = computed(() => sistema === 'android' && richiestaInstallazione.value !== null);

const istruzioni = computed(() => {
    if (sistema === 'ios') {
        return safariIos()
            ? 'Tocca Condividi (il quadrato con la freccia) in basso, poi «Aggiungi alla schermata Home».'
            : 'Tocca Condividi (il quadrato con la freccia) nella barra del browser, poi «Aggiungi alla schermata Home».';
    }

    return 'Apri il menu del browser (⋮) e scegli «Installa app» o «Aggiungi a schermata Home».';
});

function rimandato() {
    try {
        const quando = Number(window.localStorage.getItem(CHIAVE));

        return quando > 0 && Date.now() - quando < PAUSA_GIORNI * 86400000;
    } catch (e) {
        return false;
    }
}

function nonOra() {
    nascosto.value = true;

    try {
        window.localStorage.setItem(CHIAVE, String(Date.now()));
    } catch (e) {
        // Navigazione privata o memoria bloccata: resta nascosto fino al
        // prossimo caricamento, che è il meglio che si può fare.
    }
}

async function installaOra() {
    const accettato = await installa();

    // Accettata, l'invito sparisce subito: l'avviso `appinstalled` arriva
    // solo a installazione finita, e nel frattempo ricomparirebbero le
    // istruzioni a mano. Rifiutata, l'evento non torna: insistere con un
    // pulsante che non fa più niente sarebbe peggio che tacere.
    if (accettato) {
        nascosto.value = true;
    } else {
        nonOra();
    }
}

onMounted(() => {
    if (sistema === 'android' && !richiestaInstallazione.value) {
        timer = setTimeout(() => { pronto.value = true; }, ATTESA_MS);
    } else {
        pronto.value = true;
    }
});

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div v-if="visibile" class="invito-installazione" role="region" aria-label="Installa l'app">
        <img class="icona" src="/icons/icon-192.png" alt="" width="44" height="44" />
        <div class="testo">
            <strong>Installa CantiereBoard sul telefono</strong>
            <span v-if="pulsante">Si apre dall'icona, a tutto schermo, come un'app.</span>
            <span v-else>{{ istruzioni }}</span>
            <span v-if="sistema === 'ios'" class="nota">
                Su iPhone le notifiche arrivano solo con l'app installata.
            </span>
        </div>
        <div class="azioni">
            <button v-if="pulsante" class="btn btn-sm" @click="installaOra">Installa</button>
            <button class="btn btn-sm btn-light" @click="nonOra">Non ora</button>
        </div>
    </div>
</template>

<style scoped>
.invito-installazione {
    position: fixed;
    left: 12px;
    right: 12px;
    /* Sopra la barra dei gesti dell'iPhone, non sotto. */
    bottom: calc(12px + env(safe-area-inset-bottom, 0px));
    z-index: 90;   /* sotto gli avvisi (100), sopra il contenuto */

    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    padding: 12px 14px;
    border-radius: 12px;
    background: var(--primary-dark);
    color: #dfe6ee;
    box-shadow: 0 8px 28px rgba(15, 25, 40, .35);
    font-size: 14px;
    line-height: 1.4;
}

.icona { border-radius: 10px; flex-shrink: 0; }

.testo {
    flex: 1;
    min-width: 180px;
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.testo strong { color: #fff; }

.nota { font-size: 12px; opacity: .75; }

.azioni {
    display: flex;
    gap: 8px;
    margin-left: auto;
}

/* Il blu dei pulsanti sparisce sul blu scuro del riquadro. */
.azioni .btn:not(.btn-light) { background: var(--verde); }
</style>
