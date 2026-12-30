<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../lib/api';

/**
 * Lo ZIP per Wedge: quali PDF usare, e prima di scaricare quante foto ci
 * finiscono sopra e quali restano fuori, con il motivo. Una foto che manca in
 * Wedge si scoprirebbe solo impaginando.
 */
const props = defineProps({
    cantiereId: { type: Number, required: true },
});

const emit = defineEmits(['chiudi']);

const dati = ref(null);
const scelte = ref([]);
const errore = ref('');
const lavorando = ref(false);

const fuori = computed(() => dati.value?.escluse.reduce((n, e) => n + e.foto, 0) ?? 0);

async function leggi(params = {}) {
    lavorando.value = true;
    errore.value = '';

    try {
        dati.value = (await api.get(`/cantieri/${props.cantiereId}/fotografie/wedge/riepilogo`, { params })).data;
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a leggere le tavole.';
    } finally {
        lavorando.value = false;
    }
}

onMounted(async () => {
    await leggi();
    scelte.value = dati.value?.tavole.map((t) => t.id) ?? [];
});

/** Nessuna tavola scelta si manda come 0: un elenco vuoto sparirebbe dall'indirizzo, e vorrebbe dire «tutte». */
const parametri = () => ({ tavole: scelte.value.length ? scelte.value : [0] });

async function scarica() {
    lavorando.value = true;
    errore.value = '';

    try {
        const risposta = await api.get(`/cantieri/${props.cantiereId}/fotografie/wedge`, { params: parametri(), responseType: 'blob' });
        const url = URL.createObjectURL(risposta.data);
        const link = document.createElement('a');

        link.href = url;
        link.download = /filename="?([^";]+)/.exec(risposta.headers['content-disposition'] ?? '')?.[1] ?? 'wedge.zip';
        link.click();
        URL.revokeObjectURL(url);
        emit('chiudi');
    } catch {
        errore.value = 'Non riesco a preparare l\'archivio.';
        lavorando.value = false;
    }
}
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('chiudi')">
        <div class="modal">
            <h3>Esporta per Wedge</h3>
            <p class="muted">Uno ZIP con le foto, le tavole in PDF e le posizioni: si scompatta nella cartella del progetto Wedge.</p>

            <template v-if="dati">
                <p v-if="!dati.tavole.length">In questo cantiere non c'è nessuna tavola in PDF, e Wedge apre solo quelle.</p>
                <fieldset v-else :disabled="lavorando">
                    <legend>Tavole da usare</legend>
                    <label v-for="t in dati.tavole" :key="t.id">
                        <input v-model="scelte" type="checkbox" :value="t.id" @change="leggi(parametri())" />
                        {{ t.nome }} <span class="muted">{{ t.foto }} foto</span>
                    </label>
                </fieldset>

                <div v-if="fuori" class="fuori">
                    <strong>{{ fuori === 1 ? 'Una foto resta fuori' : `${fuori} foto restano fuori` }}</strong>
                    <ul>
                        <li v-for="e in dati.escluse" :key="e.motivo">{{ e.foto }} {{ e.motivo }} <span class="muted">({{ e.tavole.join(', ') }})</span></li>
                    </ul>
                </div>
            </template>
            <p v-else-if="!errore" class="muted">Guardo le tavole…</p>

            <p v-if="errore" class="error">{{ errore }}</p>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emit('chiudi')">Annulla</button>
                <button type="button" class="btn" :disabled="lavorando || !dati?.foto" @click="scarica">
                    {{ lavorando ? 'Un momento…' : `Scarica ${dati?.foto ?? 0} foto` }}
                </button>
            </div>
        </div>
    </div>
</template>

<style scoped>
fieldset { border: 1px solid var(--border); border-radius: 8px; padding: 8px 12px; max-height: 40vh; overflow-y: auto; }
legend { font-size: .85rem; font-weight: 600; padding: 0 4px; }
label { display: flex; align-items: center; gap: 8px; padding: 4px 0; font-weight: 400; }
label input { width: auto; margin: 0; }
.fuori { margin-top: 12px; font-size: .9rem; }
.fuori ul { margin: 4px 0 0; padding-left: 18px; }
</style>
