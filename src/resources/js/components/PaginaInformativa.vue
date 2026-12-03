<script setup>
/**
 * La cornice comune dell'informativa privacy e di quella sui cookie.
 *
 * Il testo sta nelle due pagine; qui c'è quello che hanno in comune: il
 * titolo, la data dell'ultimo aggiornamento, il rimando all'altra pagina e i
 * dati che dipendono dall'installazione (chi è il gestore, come si chiama il
 * cookie di sessione...), letti una volta da `/api/informativa` e passati alla
 * pagina attraverso lo slot.
 *
 * Se la chiamata non riesce la pagina si mostra lo stesso, con i valori
 * predefiniti: un'informativa che non si apre perché il server ha un attimo di
 * difficoltà sarebbe la peggiore delle risposte.
 */
import { ref, onMounted, computed } from 'vue';
import api from '../lib/api';

defineProps({
    titolo: { type: String, required: true },
});

const info = ref({
    applicazione: 'CantiereBoard',
    gestore: {},
    luogo_server: null,
    aggiornata_il: null,
    cookie_sessione: 'cantiereboard_session',
    durata_sessione_minuti: 120,
    inattivita_token_giorni: 30,
    statistiche: null,
});

onMounted(async () => {
    try {
        info.value = { ...info.value, ...(await api.get('/informativa')).data };
    } catch (e) {
        // Restano i valori predefiniti: vedi sopra.
    }
});

const aggiornata = computed(() => {
    if (!info.value.aggiornata_il) return null;
    const data = new Date(`${info.value.aggiornata_il}T12:00:00`);
    return Number.isNaN(data.getTime())
        ? info.value.aggiornata_il
        : data.toLocaleDateString('it-IT', { day: 'numeric', month: 'long', year: 'numeric' });
});
</script>

<template>
    <article class="informativa">
        <nav class="informativa__schede" aria-label="Informative">
            <router-link :to="{ name: 'privacy' }">Privacy</router-link>
            <router-link :to="{ name: 'cookie' }">Cookie</router-link>
        </nav>

        <h1>{{ titolo }}</h1>
        <p v-if="aggiornata" class="informativa__data">Ultimo aggiornamento: {{ aggiornata }}</p>

        <slot :info="info" />
    </article>
</template>

<style scoped>
.informativa {
    max-width: 780px;
    margin: 0 auto;
    padding: 28px 20px 40px;
    line-height: 1.6;
    color: #1c2733;
}

.informativa__schede {
    display: flex;
    gap: 6px;
    margin-bottom: 20px;
}

.informativa__schede a {
    padding: 6px 14px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    color: var(--primary);
    font-weight: 600;
    font-size: .88rem;
    text-decoration: none;
}

.informativa__schede a.router-link-exact-active {
    background: var(--primary);
    border-color: var(--primary);
    color: #fff;
}

.informativa h1 { font-size: 1.7rem; margin: 0 0 4px; }

.informativa__data { color: #6b7785; font-size: .88rem; margin: 0 0 24px; }

/* I contenuti arrivano dallo slot: senza :deep() gli stili scoped non li
   raggiungono. */
.informativa :deep(h2) {
    font-size: 1.15rem;
    margin: 30px 0 8px;
    padding-top: 14px;
    border-top: 1px solid var(--border);
}

.informativa :deep(h3) { font-size: 1rem; margin: 18px 0 6px; }

.informativa :deep(ul) { padding-left: 22px; margin: 6px 0 12px; }
.informativa :deep(li) { margin: 4px 0; }

.informativa :deep(code) {
    background: #eef1f5;
    padding: 1px 5px;
    border-radius: 4px;
    font-size: .86em;
    white-space: nowrap;
}

.informativa :deep(.riquadro) {
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 12px 16px;
    margin: 10px 0 14px;
}

.informativa :deep(.riquadro p) { margin: 2px 0; }

.informativa :deep(.avviso) {
    border-left: 4px solid var(--arancione);
    background: #fff8ec;
}

/* Le tabelle scorrono da sole su un telefono, invece di allargare la pagina. */
.informativa :deep(.tabella) { overflow-x: auto; margin: 10px 0 14px; }

.informativa :deep(table) {
    width: 100%;
    /* Sotto questa larghezza le colonne diventano strisce di una parola: meglio
       far scorrere la tabella nel suo riquadro. */
    min-width: 560px;
    border-collapse: collapse;
    background: #fff;
    font-size: .9rem;
}

.informativa :deep(th),
.informativa :deep(td) {
    text-align: left;
    vertical-align: top;
    padding: 8px 10px;
    border: 1px solid var(--border);
}

.informativa :deep(th) { background: #eef1f5; }

@media (max-width: 600px) {
    .informativa { padding: 20px 14px 32px; }
    .informativa h1 { font-size: 1.4rem; }
}
</style>
