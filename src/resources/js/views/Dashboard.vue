<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import { formatData as fmtData } from '../lib/format';
import StatoDot from '../components/StatoDot.vue';
import LegendaStati from '../components/LegendaStati.vue';
import { nomeStatoPlurale, conteggioStato } from '../lib/statiDocumento';

const router = useRouter();
const data = ref(null);
const loading = ref(true);

// Stato apertura accordion: chiuso di default per ogni cantiere.
const aperti = ref({});

onMounted(async () => {
    const res = await api.get('/dashboard');
    data.value = res.data;
    loading.value = false;
});

// Notifiche raggruppate per cantiere, con contatori.
const gruppiNotifiche = computed(() => {
    if (!data.value) return [];
    const map = new Map();
    for (const n of data.value.notifiche) {
        if (!map.has(n.cantiere_id)) {
            map.set(n.cantiere_id, {
                cantiere_id: n.cantiere_id, cantiere: n.cantiere, items: [],
                mancante: 0, scaduto: 0, in_scadenza: 0,
            });
        }
        const g = map.get(n.cantiere_id);
        g.items.push(n);
        // `tipo` è lo stato che manda il server: si conta con la sua stessa
        // parola, così aggiungerne uno domani non richiede di toccare questo.
        g[n.tipo]++;
    }
    return Array.from(map.values());
});

/**
 * Le colonne di conteggio della tabella, nell'ordine in cui si guardano: prima
 * quello che blocca, poi quello che avvisa, poi quello che va bene. Sono gli
 * stati del vocabolario comune, meno «facoltativo»: un documento che nessuno
 * ha chiesto non è un numero da tenere d'occhio.
 */
const COLONNE = ['mancante', 'scaduto', 'in_scadenza', 'valido'];

/** Il riepilogo del cantiere usa nomi suoi: qui si legge per stato. */
function quanti(cantiere, stato) {
    const r = cantiere.riepilogo;

    return {
        mancante: r.mancanti_obbligatori,
        scaduto: r.scaduti,
        in_scadenza: r.in_scadenza,
        valido: r.validi,
    }[stato] ?? 0;
}

function toggle(id) {
    aperti.value[id] = !aperti.value[id];
}

function vaiAlCantiere(id) {
    router.push({ name: 'cantiere', params: { id } });
}
</script>

<template>
    <div>
        <h1>Scadenze documenti</h1>
        <p class="subtitle">Riepilogo dello stato documentale di tutti i cantieri.</p>

        <div v-if="loading" class="empty">Caricamento…</div>

        <template v-else>
            <div class="grid grid-3">
                <div class="card">
                    <div class="muted">Cantieri</div>
                    <div style="font-size:2rem; font-weight:700;">{{ data.totali.cantieri }}</div>
                </div>
                <div class="card">
                    <div class="muted">Documenti scaduti</div>
                    <div class="totale rosso">{{ data.totali.scaduti }}</div>
                </div>
                <div class="card">
                    <div class="muted">In scadenza</div>
                    <div class="totale arancione">{{ data.totali.in_scadenza }}</div>
                </div>
                <div class="card">
                    <div class="muted">Obbligatori mancanti</div>
                    <div class="totale rosso">{{ data.totali.mancanti }}</div>
                </div>
            </div>

            <h2>Notifiche</h2>
            <div class="card">
                <div v-if="!data.notifiche.length" class="empty">Tutto in regola. Nessuna scadenza o documento mancante. ✅</div>

                <div v-for="g in gruppiNotifiche" :key="g.cantiere_id" class="accordion">
                    <button class="accordion-header" @click="toggle(g.cantiere_id)">
                        <span class="acc-chevron">{{ aperti[g.cantiere_id] ? '▾' : '▸' }}</span>
                        <strong class="acc-title">{{ g.cantiere }}</strong>
                        <span class="acc-counters">
                            <span v-if="g.mancante" class="badge badge-rosso">{{ conteggioStato(g.mancante, 'mancante') }}</span>
                            <span v-if="g.scaduto" class="badge badge-rosso">{{ conteggioStato(g.scaduto, 'scaduto') }}</span>
                            <span v-if="g.in_scadenza" class="badge badge-arancione">{{ conteggioStato(g.in_scadenza, 'in_scadenza') }}</span>
                            <span class="pill acc-total">{{ g.items.length }}</span>
                        </span>
                    </button>
                    <div v-show="aperti[g.cantiere_id]" class="accordion-body">
                        <div v-for="(n, i) in g.items" :key="i"
                             class="notif" :class="`notif-${n.tipo}`"
                             @click="vaiAlCantiere(n.cantiere_id)" style="cursor:pointer;">
                            <StatoDot :stato="n.tipo" />
                            <div style="flex:1;">
                                <strong>{{ n.documento }}</strong>
                                <span class="muted"> — {{ n.entita }} <span class="pill">{{ n.entita_tipo }}</span></span>
                                <div class="muted">
                                    <template v-if="n.tipo === 'scaduto'">scaduto il {{ fmtData(n.data_scadenza) }}</template>
                                    <template v-else-if="n.tipo === 'in_scadenza'">scade il {{ fmtData(n.data_scadenza) }}</template>
                                    <template v-else>documento obbligatorio non caricato</template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <LegendaStati v-if="data.notifiche.length" :stati="['mancante', 'scaduto', 'in_scadenza']" />
            </div>

            <h2>Cantieri</h2>
            <div class="card" style="padding:0;">
                <table>
                    <thead>
                        <tr>
                            <th>Cantiere</th><th>Stato</th>
                            <th v-for="s in COLONNE" :key="s">{{ nomeStatoPlurale(s) }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in data.cantieri" :key="c.id" @click="vaiAlCantiere(c.id)" style="cursor:pointer;">
                            <td><strong>{{ c.nome }}</strong></td>
                            <td data-label="Stato"><span class="pill">{{ c.stato }}</span></td>
                            <td v-for="s in COLONNE" :key="s"
                                :data-label="nomeStatoPlurale(s)" :class="{ vuota: !quanti(c, s) }">
                                <span class="conteggio" :class="quanti(c, s) ? `conteggio-${s}` : ''">{{ quanti(c, s) }}</span>
                            </td>
                            <td data-label="Esito">
                                <span v-if="c.riepilogo.in_regola" class="badge badge-verde">In regola</span>
                                <span v-else class="badge badge-rosso">Da sistemare</span>
                            </td>
                        </tr>
                        <tr v-if="!data.cantieri.length"><td colspan="7" class="empty">Nessun cantiere. Creane uno nella sezione Cantieri.</td></tr>
                    </tbody>
                </table>
            </div>

        </template>
    </div>
</template>

<style scoped>
.totale { font-size: 2rem; font-weight: 700; }
.totale.rosso { color: var(--rosso); }
.totale.arancione { color: var(--arancione); }

/* Il numero in tabella prende il colore del suo puntino solo quando non è
   zero: una colonna di zeri colorati griderebbe tutta uguale, e il punto della
   pagina è vedere dove guardare. */
.conteggio { font-weight: 700; }
.conteggio-mancante, .conteggio-scaduto { color: var(--rosso); }
.conteggio-in_scadenza { color: var(--arancione); }
.conteggio-valido { color: var(--verde); }

.legenda { margin-top: 10px; }
</style>
