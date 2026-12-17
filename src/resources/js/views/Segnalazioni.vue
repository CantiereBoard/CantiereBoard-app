<script setup>
import { ref, onMounted } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';
import TestoConLink from '../components/TestoConLink.vue';

/**
 * Le segnalazioni fatte: le proprie, o tutte quelle dello studio per chi
 * amministra. Si vede lo stato e si rileggono le risposte, che arrivano anche
 * per mail. La discussione vera sta in Redmine, dove si gestiscono.
 */
const caricamento = ref(true);
const errore = ref('');
const dati = ref(null);
const aperta = ref(null);

onMounted(async () => {
    try {
        const { data } = await api.get('/segnalazioni');
        dati.value = data;
    } catch (e) {
        errore.value = e.response?.data?.message || 'Caricamento non riuscito.';
    } finally {
        caricamento.value = false;
    }
});

const CLASSI = {
    in_attesa: 'badge badge-grigio',
    ricevuta: 'badge badge-arancione',
    in_lavorazione: 'badge badge-arancione',
    chiusa: 'badge badge-verde',
};
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h2 style="margin:0;">🐞 Segnalazioni</h2>
                <p class="muted" style="margin:4px 0 0; font-size:.9rem; max-width:760px;">
                    {{ dati?.di_tutti ? 'Le segnalazioni di tutto lo studio.' : 'Le tue segnalazioni.' }}
                    Per farne una nuova usa il pulsante 🐞 accanto alla campanella, dalla pagina in cui ti trovi:
                    così chi la legge sa dove guardare. Le risposte arrivano anche per mail.
                </p>
            </div>
        </div>

        <p v-if="errore" class="error">{{ errore }}</p>
        <div v-if="caricamento" class="muted">Caricamento…</div>

        <div v-else-if="dati" class="card">
            <div v-if="!dati.segnalazioni.length" class="muted">Nessuna segnalazione.</div>

            <div v-for="s in dati.segnalazioni" :key="s.id" class="segnalazione">
                <button type="button" class="testa" @click="aperta = aperta === s.id ? null : s.id">
                    <span :class="CLASSI[s.stato]">{{ dati.stati[s.stato] }}</span>
                    <strong>{{ s.titolo }}</strong>
                    <span class="muted dettagli">
                        {{ dati.tipi[s.tipo] }} · {{ formatData(s.created_at) }}
                        <template v-if="dati.di_tutti && s.autore"> · {{ s.autore.name }}</template>
                        <template v-if="s.stato_ticket && s.stato !== 'in_attesa'"> · {{ s.stato_ticket }}</template>
                        <template v-if="s.risposte?.length"> · 💬 {{ s.risposte.length }}</template>
                    </span>
                </button>

                <div v-if="aperta === s.id" class="corpo">
                    <p class="testo"><TestoConLink :testo="s.descrizione" /></p>
                    <div v-for="(r, i) in s.risposte ?? []" :key="i" class="risposta">
                        <div class="muted" style="font-size:.78rem;">Risposta{{ r.il ? ' del ' + formatData(r.il) : '' }}</div>
                        <p class="testo"><TestoConLink :testo="r.testo" /></p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.segnalazione { border-bottom: 1px solid var(--border); }
.segnalazione:last-child { border-bottom: 0; }
.testa { width: 100%; display: flex; flex-wrap: wrap; align-items: baseline; gap: 8px; background: none; border: 0; text-align: left; cursor: pointer; padding: 10px 2px; color: inherit; font-size: .95rem; }
.dettagli { font-size: .8rem; }
.corpo { padding: 0 2px 12px; }
.testo { white-space: pre-wrap; font-size: .9rem; margin: 4px 0; max-width: 820px; line-height: 1.45; }
.risposta { border-left: 3px solid var(--primary); padding: 2px 0 2px 10px; margin: 8px 0; background: #f7f9fc; }
</style>
