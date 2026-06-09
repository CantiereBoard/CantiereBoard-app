<script setup>
import { ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';

const router = useRouter();
const data = ref(null);
const loading = ref(true);

onMounted(async () => {
    const res = await api.get('/dashboard');
    data.value = res.data;
    loading.value = false;
});

function vaiAlCantiere(id) {
    router.push({ name: 'cantiere', params: { id } });
}
</script>

<template>
    <div>
        <h1>Dashboard</h1>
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
                <div v-for="(n, i) in data.notifiche" :key="i"
                     class="notif" :class="`notif-${n.tipo}`"
                     @click="vaiAlCantiere(n.cantiere_id)" style="cursor:pointer;">
                    <span class="dot" :class="n.tipo === 'scaduto' ? 'dot-arancione' : 'dot-rosso'"></span>
                    <div style="flex:1;">
                        <strong>{{ n.documento }}</strong>
                        <span class="muted"> — {{ n.entita }} <span class="pill">{{ n.entita_tipo }}</span></span>
                        <div class="muted">
                            Cantiere: {{ n.cantiere }}
                            <template v-if="n.tipo === 'scaduto'"> · scaduto il {{ n.data_scadenza }}</template>
                            <template v-else> · documento obbligatorio non caricato</template>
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
                            <td><span class="pill">{{ c.stato }}</span></td>
                            <td>{{ c.riepilogo.validi }}</td>
                            <td><span :style="c.riepilogo.scaduti ? 'color:var(--arancione);font-weight:700' : ''">{{ c.riepilogo.scaduti }}</span></td>
                            <td><span :style="c.riepilogo.mancanti_obbligatori ? 'color:var(--rosso);font-weight:700' : ''">{{ c.riepilogo.mancanti_obbligatori }}</span></td>
                            <td>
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
