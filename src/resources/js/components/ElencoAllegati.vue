<script setup>
import { ref, computed, onBeforeUnmount, onMounted } from 'vue';
import api from '../lib/api';

/**
 * Gli allegati di una nota, di una cosa da fare o di un commento.
 *
 * I file non stanno a un indirizzo pubblico: si scaricano dall'API con il
 * token, quindi come blob trasformati in object URL — che vanno revocati a
 * mano, ed è per questo che la faccenda vive qui e non ripetuta in ogni posto.
 *
 * Le foto si caricano **su richiesta**, tutte insieme, con un tocco: sono scatti
 * da telefono di qualche megabyte l'uno, e chi apre le note dal cantiere con
 * la rete che ha non deve pagarle tutte per leggerne il testo. Una volta
 * caricate si vedono come miniature, e una toccata si apre grande, con le
 * frecce per scorrere le altre.
 *
 * Gli altri file sono nomi da toccare: il PDF si apre in una scheda nuova, il
 * resto il browser lo scarica.
 */
const props = defineProps({
    allegati: { type: Array, default: () => [] },
    /** Se accanto a ogni foto c'è la crocetta per toglierla. */
    eliminabili: { type: Boolean, default: false },
});
const emit = defineEmits(['elimina']);

const foto = computed(() => props.allegati.filter((a) => a.immagine));
const documenti = computed(() => props.allegati.filter((a) => !a.immagine));

const urls = ref({});
const caricando = ref(false);
const aperte = ref(false);
const errore = ref('');
const grande = ref(null); // l'indice della foto aperta grande

async function blob(allegato) {
    if (urls.value[allegato.id]) return urls.value[allegato.id];

    const risposta = await api.get(`/allegati/${allegato.id}`, { responseType: 'blob' });
    const url = URL.createObjectURL(risposta.data);
    urls.value = { ...urls.value, [allegato.id]: url };

    return url;
}

async function commutaFoto() {
    if (aperte.value) {
        aperte.value = false;

        return;
    }

    caricando.value = true;
    errore.value = '';

    try {
        // Una alla volta e non tutte insieme: su una rete scarsa dieci
        // richieste parallele arrivano tutte tardi, una dopo l'altra la prima
        // si vede subito.
        for (const a of foto.value) await blob(a);
        aperte.value = true;
    } catch (e) {
        errore.value = 'Non riesco a caricare le foto.';
    } finally {
        caricando.value = false;
    }
}

/**
 * Apre un file che non è una foto.
 *
 * La scheda si apre **prima** di scaricarlo: aperta dopo un'attesa, il browser
 * la prenderebbe per una finestra non richiesta e la bloccherebbe.
 */
async function apri(allegato) {
    const pdf = /\.pdf$/i.test(allegato.nome);
    const scheda = pdf ? window.open('', '_blank') : null;

    try {
        const url = await blob(allegato);

        if (scheda) {
            scheda.location.href = url;

            return;
        }

        const a = document.createElement('a');
        a.href = url;
        a.download = allegato.nome;
        a.click();
    } catch (e) {
        scheda?.close();
        errore.value = 'Non riesco a scaricare il file.';
    }
}

function scorri(verso) {
    const n = foto.value.length;
    grande.value = (grande.value + verso + n) % n;
}

function tasto(evento) {
    if (grande.value === null) return;
    if (evento.key === 'Escape') grande.value = null;
    if (evento.key === 'ArrowRight') scorri(1);
    if (evento.key === 'ArrowLeft') scorri(-1);
}

onMounted(() => window.addEventListener('keydown', tasto));

onBeforeUnmount(() => {
    window.removeEventListener('keydown', tasto);
    for (const url of Object.values(urls.value)) URL.revokeObjectURL(url);
});

function icona(nome) {
    if (/\.pdf$/i.test(nome)) return '📕';
    if (/\.(dwg|dxf)$/i.test(nome)) return '📐';
    if (/\.(xls|xlsx|ods|csv)$/i.test(nome)) return '📊';

    return '📄';
}
</script>

<template>
    <div v-if="allegati.length" class="elenco-allegati">
        <div class="riga">
            <button v-if="foto.length" type="button" class="btn btn-light btn-sm" :disabled="caricando" @click="commutaFoto">
                {{ caricando ? 'Carico le foto…' : aperte ? 'Nascondi le foto' : `📷 ${foto.length === 1 ? 'Vedi la foto' : `Vedi ${foto.length} foto`}` }}
            </button>
            <button v-for="d in documenti" :key="d.id" type="button" class="btn btn-light btn-sm documento"
                    :title="`Apri ${d.nome}`" @click="apri(d)">
                {{ icona(d.nome) }} <span class="nome">{{ d.nome }}</span>
            </button>
        </div>

        <ul v-if="aperte" class="miniature">
            <li v-for="(f, i) in foto" :key="f.id">
                <button type="button" class="miniatura" :title="f.nome" @click="grande = i">
                    <img :src="urls[f.id]" :alt="f.nome" />
                </button>
                <button v-if="eliminabili" type="button" class="togli" :aria-label="`Togli ${f.nome}`"
                        title="Togli questa foto" @click="emit('elimina', f)">×</button>
            </li>
        </ul>

        <small v-if="errore" class="errore">{{ errore }}</small>

        <!-- La foto grande, sopra a tutto: si chiude toccando fuori o con Esc. -->
        <Teleport to="body">
            <div v-if="grande !== null" class="visore" @click.self="grande = null">
                <img :src="urls[foto[grande].id]" :alt="foto[grande].nome" />
                <div class="comandi">
                    <button v-if="foto.length > 1" type="button" class="btn btn-light btn-sm" @click="scorri(-1)">←</button>
                    <span>{{ grande + 1 }} / {{ foto.length }}</span>
                    <button v-if="foto.length > 1" type="button" class="btn btn-light btn-sm" @click="scorri(1)">→</button>
                    <button type="button" class="btn btn-light btn-sm" @click="grande = null">Chiudi</button>
                </div>
            </div>
        </Teleport>
    </div>
</template>

<style scoped>
.elenco-allegati { margin-top: 6px; }
.riga { display: flex; flex-wrap: wrap; gap: 6px; }

.documento { max-width: 280px; display: inline-flex; align-items: center; gap: 5px; }
.documento .nome { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }

.miniature {
    list-style: none;
    margin: 8px 0 0;
    padding: 0;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.miniature li { position: relative; }

.miniatura {
    display: block;
    width: 96px;
    height: 96px;
    padding: 0;
    border: 1px solid var(--border);
    border-radius: 8px;
    overflow: hidden;
    background: #f4f6f9;
    cursor: zoom-in;
}
.miniatura img { width: 100%; height: 100%; object-fit: cover; display: block; }

.togli {
    position: absolute;
    top: 4px;
    right: 4px;
    width: 22px;
    height: 22px;
    border: 0;
    border-radius: 999px;
    background: rgba(15, 25, 40, .65);
    color: #fff;
    font-size: 15px;
    line-height: 22px;
    padding: 0;
    cursor: pointer;
}

.errore { display: block; margin-top: 4px; color: var(--rosso); }

.visore {
    position: fixed;
    inset: 0;
    z-index: 80;
    background: rgba(10, 16, 26, .88);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    padding: 16px;
}
.visore img { max-width: 100%; max-height: calc(100dvh - 90px); object-fit: contain; border-radius: 4px; }
.visore .comandi { display: flex; align-items: center; gap: 10px; color: #fff; font-size: .9rem; }
</style>
