<script setup>
import { ref, computed, onMounted, defineAsyncComponent } from 'vue';
import { useRoute } from 'vue-router';
import api from '../lib/api';

// Il visualizzatore si porta dietro three e dxf-viewer: un peso che si scarica
// solo quando c'è davvero una tavola da mostrare, non per dire che il link è
// scaduto.
const VisualizzatoreDisegno = defineAsyncComponent(() => import('../components/VisualizzatoreDisegno.vue'));

/**
 * Una tavola mandata con un link in sola lettura.
 *
 * Chi la apre è quasi sempre in cantiere con il telefono: l'impresa a cui il
 * direttore lavori ha mandato il particolare, il committente. La pagina è la
 * tavola e basta — una riga col nome sopra, il disegno sotto a tutto schermo —
 * e i comandi sono quelli per spostarsi e il metro. I livelli e gli appunti
 * sono quelli che ha scelto chi l'ha mandata, e da qui non si cambiano: il
 * link dice «guarda questo», non «esplora la tavola».
 *
 * Niente testata e piede delle altre pagine pubbliche (vedi `meta.nuda` nel
 * router): su un telefono si mangerebbero un terzo dello schermo. Il marchio
 * resta, piccolo, nella riga del nome.
 */
const route = useRoute();

const dati = ref(null);
const errore = ref('');
const caricamento = ref(true);

const condiviso = computed(() => dati.value && {
    file: `/pub/disegni/${route.params.token}/file`,
    stato: dati.value.stato,
});

onMounted(async () => {
    try {
        dati.value = (await api.get(`/pub/disegni/${route.params.token}`)).data;
        document.title = `${dati.value.disegno.nome} — ${dati.value.cantiere.nome}`;
    } catch (e) {
        errore.value = e.response?.status === 404
            ? 'Questo link non è più attivo. Chiedi un indirizzo nuovo a chi te lo ha mandato.'
            : 'Non è stato possibile aprire la tavola. Riprova fra poco.';
    } finally {
        caricamento.value = false;
    }
});
</script>

<template>
    <div class="pub-disegno">
        <header class="testa">
            <div class="titolo">
                <strong>{{ dati?.disegno.nome ?? 'Tavola' }}</strong>
                <small v-if="dati">{{ dati.cantiere.nome }} · sola lettura</small>
            </div>
            <a href="https://cantiereboard.it" target="_blank" rel="noopener" class="marchio" title="CantiereBoard">
                <img src="/brand/logo-full.svg" alt="CantiereBoard" />
            </a>
        </header>

        <div v-if="caricamento" class="stato muted">Apro la tavola…</div>
        <p v-else-if="errore" class="stato muted">{{ errore }}</p>

        <VisualizzatoreDisegno v-else-if="dati" class="vetro" :disegno="dati.disegno" :condiviso="condiviso" />
    </div>
</template>

<style scoped>
/* Alta quanto lo schermo visibile: `dvh` e non `vh`, perché sul telefono `vh`
   conta anche la barra del browser e il fondo della tavola finirebbe sotto. */
.pub-disegno {
    height: 100vh;
    height: 100dvh;
    display: flex;
    flex-direction: column;
    background: #fff;
    overflow: hidden;
}

.testa {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 10px;
    border-bottom: 1px solid var(--border);
}

.titolo { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.2; }
.titolo strong, .titolo small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.titolo small { color: #6b7785; font-size: .78rem; }

.marchio { flex: none; display: block; }
/* Per larghezza, come nella cornice pubblica: il file porta con sé un'altezza
   fissa, e dimensionato per altezza il browser lo schiaccia. */
.marchio img { display: block; width: 110px; height: auto; }

.stato { padding: 24px 16px; text-align: center; }

.vetro { flex: 1; min-height: 0; }

@media (max-width: 420px) {
    .marchio img { width: 84px; }
}
</style>
