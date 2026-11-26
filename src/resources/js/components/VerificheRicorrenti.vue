<script setup>
import { ref, onMounted } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';

/**
 * Le verifiche ricorrenti della sicurezza di un cantiere: cosa controllare a
 * ogni sopralluogo del CSE.
 *
 * Qui si scrive solo **cosa** verificare. L'esito si dà nel verbale di
 * sopralluogo, che è l'unico posto dove ha una data e un documento che lo
 * prova; accanto a ogni verifica si legge com'era andata l'ultima volta in un
 * verbale inviato.
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
    modificabile: { type: Boolean, default: false },
});

const verifiche = ref([]);
const proposte = ref([]);
const nuova = ref('');
const inModifica = ref(null); // { id, descrizione }
const errore = ref('');
const salvando = ref(false);

async function carica() {
    try {
        const { data } = await api.get(`/cantieri/${props.cantiereId}/verifiche`);
        verifiche.value = data.verifiche;
        proposte.value = data.proposte;
    } catch (e) {
        verifiche.value = [];
    }
}

onMounted(carica);

/** Le proposte che il cantiere non ha già, per non offrire due volte la stessa. */
function proposteLibere() {
    const gia = new Set(verifiche.value.map((v) => v.descrizione.trim().toLowerCase()));
    return proposte.value.filter((p) => !gia.has(p.toLowerCase()));
}

async function aggiungi(testo) {
    const descrizione = (testo ?? nuova.value).trim();
    if (!descrizione) return;
    salvando.value = true;
    errore.value = '';
    try {
        const { data } = await api.post(`/cantieri/${props.cantiereId}/verifiche`, { descrizione });
        verifiche.value.push(data);
        if (testo === undefined) nuova.value = '';
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        salvando.value = false;
    }
}

async function salvaModifica() {
    const m = inModifica.value;
    if (!m.descrizione.trim()) return;
    try {
        const { data } = await api.put(`/verifiche/${m.id}`, { descrizione: m.descrizione });
        const i = verifiche.value.findIndex((v) => v.id === m.id);
        if (i >= 0) verifiche.value.splice(i, 1, data);
        inModifica.value = null;
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

async function elimina(v) {
    if (!confirm(`Togliere «${v.descrizione}» dalle verifiche ricorrenti? I verbali già scritti la conservano.`)) return;
    try {
        await api.delete(`/verifiche/${v.id}`);
        verifiche.value = verifiche.value.filter((x) => x.id !== v.id);
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

async function sposta(v, verso) {
    const elenco = [...verifiche.value];
    const i = elenco.findIndex((x) => x.id === v.id);
    const j = i + verso;
    if (j < 0 || j >= elenco.length) return;
    [elenco[i], elenco[j]] = [elenco[j], elenco[i]];
    verifiche.value = elenco;
    try {
        const { data } = await api.put(`/cantieri/${props.cantiereId}/verifiche/ordine`, { ordine: elenco.map((x) => x.id) });
        verifiche.value = data.verifiche;
    } catch (e) {
        errore.value = messaggioDi(e);
        carica();
    }
}

function messaggioDi(e) {
    const errori = e.response?.data?.errors;
    return errori ? Object.values(errori).flat().join(' ') : (e.response?.data?.message || 'Operazione non riuscita.');
}
</script>

<template>
    <div class="card" style="margin-bottom:20px;">
        <h3 style="margin:0 0 4px;">Verifiche ricorrenti</h3>
        <p class="muted" style="margin:0 0 10px; font-size:.86rem;">
            Cosa controllare a ogni sopralluogo. Le ritrovi in ogni verbale di sopralluogo, dove si indica
            l'esito — positivo, negativo o nessuno — e un commento: nel verbale compaiono solo quelle
            su cui hai scritto qualcosa.
        </p>

        <p v-if="errore" class="error">{{ errore }}</p>

        <div v-if="!verifiche.length" class="muted" style="font-size:.9rem; margin-bottom:8px;">
            Nessuna verifica ricorrente su questo cantiere.
        </div>

        <ul v-else class="verifiche">
            <li v-for="(v, i) in verifiche" :key="v.id">
                <template v-if="inModifica?.id === v.id">
                    <input v-model="inModifica.descrizione" maxlength="500" @keydown.enter.prevent="salvaModifica" @keydown.esc="inModifica = null" />
                    <div class="comandi">
                        <button class="btn btn-sm" @click="salvaModifica">Salva</button>
                        <button class="btn btn-light btn-sm" @click="inModifica = null">Annulla</button>
                    </div>
                </template>
                <template v-else>
                    <span class="descrizione">{{ v.descrizione }}</span>
                    <span v-if="v.ultimo_esito" class="ultimo" :class="v.ultimo_esito.esito"
                          :title="`Ultimo esito in un verbale inviato`">
                        {{ v.ultimo_esito.esito === 'positivo' ? '✓' : '✗' }}
                        {{ v.ultimo_esito.data ? formatData(v.ultimo_esito.data) : '' }}
                    </span>
                    <div v-if="modificabile" class="comandi">
                        <button class="btn btn-light btn-sm" :disabled="i === 0" title="Sposta su" @click="sposta(v, -1)">↑</button>
                        <button class="btn btn-light btn-sm" :disabled="i === verifiche.length - 1" title="Sposta giù" @click="sposta(v, 1)">↓</button>
                        <button class="btn btn-light btn-sm" title="Correggi" @click="inModifica = { id: v.id, descrizione: v.descrizione }">✎</button>
                        <button class="btn btn-danger btn-sm" title="Togli" @click="elimina(v)">✕</button>
                    </div>
                </template>
            </li>
        </ul>

        <template v-if="modificabile">
            <form class="nuova" @submit.prevent="aggiungi()">
                <input v-model="nuova" maxlength="500" placeholder="Es. Funzionamento del differenziale del quadro elettrico di cantiere" />
                <button class="btn btn-sm" :disabled="salvando || !nuova.trim()">Aggiungi</button>
            </form>

            <div v-if="proposteLibere().length" class="proposte">
                <span class="muted">Proposte:</span>
                <button v-for="p in proposteLibere()" :key="p" type="button" class="pill proposta" :disabled="salvando" @click="aggiungi(p)">+ {{ p }}</button>
            </div>
        </template>
    </div>
</template>

<style scoped>
.verifiche { list-style: none; margin: 0 0 10px; padding: 0; }
.verifiche li { display: flex; align-items: center; gap: 8px; padding: 6px 0; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.verifiche li:last-child { border-bottom: 0; }
.descrizione { flex: 1; min-width: 200px; font-size: .92rem; }
.verifiche li input { flex: 1; min-width: 200px; }
.comandi { display: flex; gap: 4px; flex: none; }
.ultimo { font-size: .78rem; border-radius: 9px; padding: 1px 8px; white-space: nowrap; }
.ultimo.positivo { background: #eaf6ee; color: #1d6b3a; }
.ultimo.negativo { background: #fdecea; color: #b42318; }
.nuova { display: flex; gap: 8px; align-items: center; }
.nuova input { max-width: 720px; }
.proposte { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 8px; font-size: .82rem; }
.proposta { border: 1px dashed var(--border); background: #fff; cursor: pointer; font-size: .8rem; }
.proposta:hover { background: #f6f8fb; }
</style>
