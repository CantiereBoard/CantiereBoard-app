<script setup>
import { ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';

/**
 * Gli inviti ricevuti da un altro studio, in attesa di risposta
 * (docs/ospiti.md).
 *
 * Sta in cima all'elenco dei cantieri: è lì che l'avviso dell'invito manda,
 * ed è lì che il cantiere comparirà dopo averlo accettato. Senza inviti non
 * disegna niente.
 */
const emit = defineEmits(['accettato']);
const router = useRouter();

const inviti = ref([]);
const errore = ref('');

async function carica() {
    try {
        inviti.value = (await api.get('/inviti')).data;
    } catch {
        inviti.value = [];
    }
}
onMounted(carica);

async function accetta(i) {
    errore.value = '';
    try {
        const { data } = await api.post(`/inviti/${i.id}/accetta`);
        emit('accettato');
        router.push({ name: 'cantiere', params: { id: data.cantiere_id } });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Invito non accettato.';
        await carica();
    }
}

async function rifiuta(i) {
    if (!confirm(`Rifiutare l'invito al cantiere «${i.cantiere.nome}»? Per entrarci dopo servirà un invito nuovo.`)) return;
    errore.value = '';
    try {
        await api.delete(`/inviti/${i.id}`);
    } catch (e) {
        errore.value = e.response?.data?.message || 'Invito non rifiutato.';
    }
    await carica();
}

const capacita = (i) => {
    const nomi = { pianificazione: 'la pianificazione', sicurezza: 'la sicurezza' };
    const elenco = (i.capabilities || []).map((c) => nomi[c]).filter(Boolean);
    return elenco.length ? `Potrai modificare ${elenco.join(' e ')}.` : 'Potrai vederlo, senza modificarne pianificazione e sicurezza.';
};
</script>

<template>
    <div v-if="inviti.length" class="card inviti">
        <strong>Inviti da altri studi</strong>
        <p v-if="errore" class="error">{{ errore }}</p>
        <div v-for="i in inviti" :key="i.id" class="invito">
            <div>
                <div>
                    <strong>{{ i.cantiere.nome }}</strong>
                    <span v-if="i.cantiere.comune" class="muted"> · {{ i.cantiere.comune }}</span>
                </div>
                <div class="muted dettaglio">
                    {{ i.invitato_da || 'Qualcuno' }}<template v-if="i.studio"> di {{ i.studio }}</template>
                    ti invita a lavorare su questo cantiere. {{ capacita(i) }}
                    Vedrai solo questo cantiere, non il resto dello studio.
                </div>
            </div>
            <div class="azioni">
                <button class="btn btn-sm" @click="accetta(i)">Accetta</button>
                <button class="btn btn-light btn-sm" @click="rifiuta(i)">Rifiuta</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.inviti { margin-bottom: 16px; border-left: 4px solid var(--arancione); }
.invito { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid var(--border); }
.invito:last-child { border-bottom: none; }
.dettaglio { font-size: .85rem; margin-top: 2px; }
.azioni { display: flex; gap: 6px; flex-shrink: 0; }
</style>
