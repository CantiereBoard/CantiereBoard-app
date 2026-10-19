<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { daTelefono } from '../lib/foto';

/**
 * La scelta di più file da allegare: foto scattate sul momento, dalla galleria,
 * o documenti.
 *
 * Una sola casella per tutti i posti dove si allega — note, cose da fare,
 * commenti — perché la domanda è sempre la stessa e la risposta deve
 * somigliarsi: chi ha imparato a mettere tre foto su un commento deve saperlo
 * fare anche su una nota.
 *
 * Si sceglie **a più riprese**: tre scatti uno dopo l'altro, poi due dalla
 * galleria, poi il PDF. Ogni scelta si aggiunge alle precedenti invece di
 * sostituirle, che è quello che fa un `<input multiple>` da solo e che sul
 * telefono vorrebbe dire perdere la foto appena scattata.
 *
 * I file restano nel browser finché chi scrive non salva: qui si mostrano, si
 * tolgono, e si consegnano al genitore con `v-model`.
 */
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    /** Solo foto: cose da fare e commenti, dove il file è la prova di un posto. */
    soloFoto: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

/** Gli stessi formati che il server accetta per le note (vedi `Allegati::REGOLE_FILE`). */
const FORMATI = '.jpg,.jpeg,.png,.webp,.gif,.heic,.heif,.pdf,.doc,.docx,.odt,.rtf,.txt,.xls,.xlsx,.ods,.csv,.ppt,.pptx,.odp,.dwg,.dxf,.zip,.7z,.p7m,.eml,.msg';
const MASSIMO = 20;

const telefono = daTelefono();
const fotocamera = ref(null);
const galleria = ref(null);
const documenti = ref(null);
const avviso = ref('');

// Un'anteprima per ogni foto scelta, legata al file stesso: con l'indice si
// mescolerebbero togliendone una in mezzo.
const anteprime = new Map();

function anteprima(file) {
    if (!file.type.startsWith('image/')) return null;
    if (!anteprime.has(file)) anteprime.set(file, URL.createObjectURL(file));

    return anteprime.get(file);
}

function dimentica(file) {
    const url = anteprime.get(file);
    if (url) URL.revokeObjectURL(url);
    anteprime.delete(file);
}

const voci = computed(() => props.modelValue.map((file) => ({ file, url: anteprima(file) })));

function aggiungi(evento) {
    const nuovi = Array.from(evento.target.files ?? []);
    // Svuotato subito: scegliere di nuovo lo stesso file deve funzionare, e un
    // input che ricorda l'ultima scelta non manda `change`.
    evento.target.value = '';
    if (!nuovi.length) return;

    const scelti = props.soloFoto ? nuovi.filter((f) => f.type.startsWith('image/')) : nuovi;
    avviso.value = scelti.length < nuovi.length ? 'Qui si possono allegare solo foto: gli altri file sono stati lasciati fuori.' : '';

    const tutti = [...props.modelValue, ...scelti];
    if (tutti.length > MASSIMO) {
        avviso.value = `Al massimo ${MASSIMO} file per volta: gli ultimi sono stati lasciati fuori.`;
    }

    emit('update:modelValue', tutti.slice(0, MASSIMO));
}

function togli(file) {
    dimentica(file);
    emit('update:modelValue', props.modelValue.filter((f) => f !== file));
}

// Quando il genitore svuota l'elenco — nota salvata — le anteprime se ne vanno.
watch(() => props.modelValue, (adesso) => {
    for (const file of [...anteprime.keys()]) {
        if (!adesso.includes(file)) dimentica(file);
    }
    if (!adesso.length) avviso.value = '';
});

onBeforeUnmount(() => {
    for (const url of anteprime.values()) URL.revokeObjectURL(url);
    anteprime.clear();
});

function peso(byte) {
    if (byte < 1024 * 1024) return `${Math.max(1, Math.round(byte / 1024))} kB`;

    return `${(byte / 1024 / 1024).toLocaleString('it-IT', { maximumFractionDigits: 1 })} MB`;
}

function icona(file) {
    if (/pdf$/i.test(file.type) || /\.pdf$/i.test(file.name)) return '📕';
    if (/\.(dwg|dxf)$/i.test(file.name)) return '📐';
    if (/\.(xls|xlsx|ods|csv)$/i.test(file.name)) return '📊';

    return '📄';
}
</script>

<template>
    <div class="scelta-file">
        <ul v-if="voci.length" class="scelti">
            <li v-for="v in voci" :key="v.file.name + v.file.size + v.file.lastModified" :class="{ foto: v.url }">
                <img v-if="v.url" :src="v.url" :alt="v.file.name" />
                <span v-else class="documento">
                    <span aria-hidden="true">{{ icona(v.file) }}</span>
                    <span class="nome">{{ v.file.name }}</span>
                    <small class="muted">{{ peso(v.file.size) }}</small>
                </span>
                <button type="button" class="togli" :disabled="disabled" :aria-label="`Togli ${v.file.name}`"
                        title="Togli" @click="togli(v.file)">×</button>
            </li>
        </ul>

        <div class="strumenti">
            <!-- Tre input nascosti e pulsanti veri: un `<input type=file>` non si
                 lascia vestire, e su telefono la differenza fra scattare e
                 scegliere dalla galleria è una scelta che va offerta. Su un
                 computer fotocamera e galleria aprirebbero lo stesso selettore,
                 e due pulsanti prometterebbero qualcosa che non succede. -->
            <input ref="fotocamera" type="file" accept="image/*" capture="environment" class="nascosto" @change="aggiungi" />
            <input ref="galleria" type="file" accept="image/*" multiple class="nascosto" @change="aggiungi" />
            <input v-if="!soloFoto" ref="documenti" type="file" :accept="FORMATI" multiple class="nascosto" @change="aggiungi" />

            <template v-if="telefono">
                <button type="button" class="btn btn-light btn-sm" :disabled="disabled" @click="fotocamera.click()">📷 Scatta</button>
                <button type="button" class="btn btn-light btn-sm" :disabled="disabled" @click="galleria.click()">🖼 Galleria</button>
            </template>
            <button v-else type="button" class="btn btn-light btn-sm" :disabled="disabled" @click="galleria.click()">📷 Foto</button>
            <button v-if="!soloFoto" type="button" class="btn btn-light btn-sm" :disabled="disabled" @click="documenti.click()">
                📎 {{ telefono ? 'File' : 'PDF e altri file' }}
            </button>

            <slot />
        </div>

        <small v-if="avviso" class="muted avviso">{{ avviso }}</small>
    </div>
</template>

<style scoped>
.nascosto { display: none; }

.strumenti { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }

.scelti {
    list-style: none;
    margin: 0 0 8px;
    padding: 0;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.scelti li {
    position: relative;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: #fff;
    overflow: hidden;
}

/* Le foto come miniature quadrate: se ne riconosce il soggetto, e dieci stanno
   su una riga. */
.scelti li.foto { width: 72px; height: 72px; }
.scelti img { width: 100%; height: 100%; object-fit: cover; display: block; }

.documento {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 30px 6px 9px;
    max-width: 260px;
    font-size: .85rem;
}
.documento .nome { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }

.togli {
    position: absolute;
    top: 3px;
    right: 3px;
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

.avviso { display: block; margin-top: 4px; }
</style>
