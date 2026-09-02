<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import { formatData as fmtData } from '../lib/format';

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
            map.set(n.cantiere_id, { cantiere_id: n.cantiere_id, cantiere: n.cantiere, items: [], scaduti: 0, mancanti: 0 });
        }
        const g = map.get(n.cantiere_id);
        g.items.push(n);
        if (n.tipo === 'scaduto') g.scaduti++; else g.mancanti++;
    }
    return Array.from(map.values());
});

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
                    <div style="font-size:2rem; font-weight:700; color:var(--arancione);">{{ data.totali.scaduti }}</div>
                </div>
                <div class="card">
                    <div class="muted">Obbligatori mancanti</div>
                    <div style="font-size:2rem; font-weight:700; color:var(--rosso);">{{ data.totali.mancanti }}</div>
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
                            <span v-if="g.scaduti" class="badge badge-arancione">{{ g.scaduti }} scaduti</span>
                            <span v-if="g.mancanti" class="badge badge-rosso">{{ g.mancanti }} mancanti</span>
                            <span class="pill acc-total">{{ g.items.length }}</span>
                        </span>
                    </button>
                    <div v-show="aperti[g.cantiere_id]" class="accordion-body">
                        <div v-for="(n, i) in g.items" :key="i"
                             class="notif" :class="`notif-${n.tipo}`"
                             @click="vaiAlCantiere(n.cantiere_id)" style="cursor:pointer;">
                            <span class="dot" :class="n.tipo === 'scaduto' ? 'dot-arancione' : 'dot-rosso'"></span>
                            <div style="flex:1;">
                                <strong>{{ n.documento }}</strong>
                                <span class="muted"> — {{ n.entita }} <span class="pill">{{ n.entita_tipo }}</span></span>
                                <div class="muted">
                                    <template v-if="n.tipo === 'scaduto'">scaduto il {{ fmtData(n.data_scadenza) }}</template>
                                    <template v-else>documento obbligatorio non caricato</template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <h2>Cantieri</h2>
            <div class="card" style="padding:0;">
                <table>
                    <thead>
                        <tr><th>Cantiere</th><th>Stato</th><th>Validi</th><th>Scaduti</th><th>Mancanti</th><th></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in data.cantieri" :key="c.id" @click="vaiAlCantiere(c.id)" style="cursor:pointer;">
                            <td><strong>{{ c.nome }}</strong></td>
                            <td data-label="Stato"><span class="pill">{{ c.stato }}</span></td>
                            <td data-label="Validi" :class="{ vuota: !c.riepilogo.validi }">{{ c.riepilogo.validi }}</td>
                            <td data-label="Scaduti" :class="{ vuota: !c.riepilogo.scaduti }"><span :style="c.riepilogo.scaduti ? 'color:var(--arancione);font-weight:700' : ''">{{ c.riepilogo.scaduti }}</span></td>
                            <td data-label="Mancanti" :class="{ vuota: !c.riepilogo.mancanti_obbligatori }"><span :style="c.riepilogo.mancanti_obbligatori ? 'color:var(--rosso);font-weight:700' : ''">{{ c.riepilogo.mancanti_obbligatori }}</span></td>
                            <td data-label="Esito">
                                <span v-if="c.riepilogo.in_regola" class="badge badge-verde">In regola</span>
                                <span v-else class="badge badge-rosso">Da sistemare</span>
                            </td>
                        </tr>
                        <tr v-if="!data.cantieri.length"><td colspan="6" class="empty">Nessun cantiere. Creane uno nella sezione Cantieri.</td></tr>
                    </tbody>
                </table>
            </div>
        </template>
    </div>
</template>
