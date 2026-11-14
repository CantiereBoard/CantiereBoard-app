<script setup>
import { ref, computed, onBeforeUnmount } from 'vue';
import { useRoute } from 'vue-router';
import api from '../lib/api';

/**
 * Il pulsante 🐞 accanto alla campanella, e la finestra per segnalare.
 *
 * Sta sempre in vista e non in una pagina, perché un difetto si segnala dove
 * lo si è visto: aprire il menu e cercare «Segnalazioni» vuol dire perdere la
 * pagina da cui si partiva — che è proprio l'informazione che serve a chi lo
 * deve correggere. Per questo il contesto (pagina, cantiere, browser) lo
 * raccoglie il pulsante, al momento del clic.
 */
const route = useRoute();

const aperta = ref(false);
const invio = ref(false);
const errore = ref('');
const fatta = ref(null);

const TIPI = [
    { chiave: 'difetto', etichetta: '🐞 Qualcosa non funziona' },
    { chiave: 'proposta', etichetta: '💡 Proposta' },
    { chiave: 'domanda', etichetta: '❓ Domanda' },
    { chiave: 'altro', etichetta: '✉️ Altro' },
];

const modulo = ref(nuovo());
const contesto = ref({});
const anteprima = ref(null);

function nuovo() {
    return { tipo: 'difetto', titolo: '', descrizione: '', immagine: null };
}

function apri() {
    modulo.value = nuovo();
    togliImmagine();
    errore.value = '';
    fatta.value = null;
    // Fotografato adesso: è la pagina su cui ci si trovava quando si è
    // deciso di segnalare, non quella su cui si sarà dopo.
    const cantiere = route.path.match(/^\/(?:cantieri|in-cantiere)\/(\d+)/);
    contesto.value = {
        pagina: route.fullPath,
        titolo_pagina: document.title,
        browser: navigator.userAgent,
        finestra: `${window.innerWidth}×${window.innerHeight}`,
        cantiere_id: cantiere ? Number(cantiere[1]) : null,
    };
    aperta.value = true;
}

function scegliImmagine(file) {
    if (!file || !file.type.startsWith('image/')) return;
    togliImmagine();
    modulo.value.immagine = file;
    anteprima.value = URL.createObjectURL(file);
}

function togliImmagine() {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);
    anteprima.value = null;
    modulo.value.immagine = null;
}

/** Un'immagine incollata (Stamp, Win+Shift+S, Cmd+Ctrl+Shift+4) va allegata. */
function incolla(evento) {
    const file = [...(evento.clipboardData?.items ?? [])]
        .find((i) => i.type.startsWith('image/'))?.getAsFile();
    if (file) {
        evento.preventDefault();
        scegliImmagine(file);
    }
}

onBeforeUnmount(togliImmagine);

const pronta = computed(() => modulo.value.titolo.trim() && modulo.value.descrizione.trim());

const suggerimento = computed(() => ({
    difetto: 'Cosa stavi facendo, cosa ti aspettavi, cosa è successo invece.',
    proposta: 'Cosa vorresti poter fare, e a cosa ti servirebbe.',
    domanda: 'La tua domanda.',
    altro: 'Scrivi pure.',
}[modulo.value.tipo]));

async function invia() {
    invio.value = true;
    errore.value = '';
    try {
        const fd = new FormData();
        fd.append('tipo', modulo.value.tipo);
        fd.append('titolo', modulo.value.titolo);
        fd.append('descrizione', modulo.value.descrizione);
        if (modulo.value.immagine) fd.append('immagine', modulo.value.immagine);
        for (const [k, v] of Object.entries(contesto.value)) {
            if (v !== null && v !== '') fd.append(`contesto[${k}]`, v);
        }
        const { data } = await api.post('/segnalazioni', fd);
        fatta.value = data;
        togliImmagine();
    } catch (e) {
        const errori = e.response?.data?.errors;
        errore.value = errori ? Object.values(errori).flat().join(' ') : (e.response?.data?.message || 'Invio non riuscito.');
    } finally {
        invio.value = false;
    }
}
</script>

<template>
    <button type="button" class="pulsante-segnala" title="Segnala un problema o proponi qualcosa" aria-label="Segnala" @click="apri">🐞</button>

    <Teleport to="body">
        <div v-if="aperta" class="modal-backdrop" @click.self="aperta = false">
            <div class="modal segnala" @paste="incolla">
                <template v-if="!fatta">
                    <h3>Segnala</h3>

                    <div class="tipi">
                        <button v-for="t in TIPI" :key="t.chiave" type="button"
                                :class="{ attivo: modulo.tipo === t.chiave }" @click="modulo.tipo = t.chiave">
                            {{ t.etichetta }}
                        </button>
                    </div>

                    <div class="form-field">
                        <label>In breve</label>
                        <input v-model="modulo.titolo" maxlength="200" placeholder="Es. Il PDF del verbale non si scarica" />
                    </div>
                    <div class="form-field">
                        <label>Descrizione</label>
                        <textarea v-model="modulo.descrizione" rows="6" :placeholder="suggerimento"></textarea>
                    </div>

                    <div class="form-field">
                        <label>Immagine <span class="muted">(facoltativa: scegli un file o incollala qui)</span></label>
                        <div v-if="anteprima" class="anteprima">
                            <img :src="anteprima" alt="Immagine allegata" />
                            <button type="button" class="btn btn-light btn-sm" @click="togliImmagine">Togli</button>
                        </div>
                        <input v-else type="file" accept="image/*" @change="scegliImmagine($event.target.files[0])" />
                    </div>

                    <p class="muted nota">
                        Insieme al testo mandiamo la pagina su cui ti trovi
                        (<code>{{ contesto.pagina }}</code>), il browser e il tuo nome, così chi la legge può
                        ritrovare il problema. Se alleghi un'immagine, controlla che non mostri dati che non vuoi far vedere.
                    </p>

                    <p v-if="errore" class="error">{{ errore }}</p>

                    <div class="modal-actions">
                        <button type="button" class="btn btn-light" @click="aperta = false">Annulla</button>
                        <button type="button" class="btn" :disabled="!pronta || invio" @click="invia">{{ invio ? 'Invio…' : 'Invia' }}</button>
                    </div>
                </template>

                <template v-else>
                    <h3>Grazie!</h3>
                    <p>
                        La segnalazione è {{ fatta.ticket_id ? 'arrivata' : 'salvata e partirà a breve' }}.
                        Le risposte ti arriveranno per mail; lo stato lo trovi in
                        <router-link :to="{ name: 'segnalazioni' }" @click="aperta = false">Segnalazioni</router-link>.
                    </p>
                    <div class="modal-actions">
                        <button type="button" class="btn" @click="aperta = false">Chiudi</button>
                    </div>
                </template>
            </div>
        </div>
    </Teleport>
</template>

<style scoped>
.pulsante-segnala { background: none; border: 0; cursor: pointer; font-size: 1.1rem; padding: 2px 4px; line-height: 1; opacity: .85; }
.pulsante-segnala:hover { opacity: 1; }
.segnala { max-width: 620px; }
.segnala label { display: block; font-size: .85rem; font-weight: 600; margin-bottom: 4px; }
.segnala input:not([type=file]), .segnala textarea { width: 100%; box-sizing: border-box; }
.tipi { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
.tipi button { border: 1px solid var(--border); background: #fff; border-radius: 16px; padding: 5px 11px; cursor: pointer; font-size: .86rem; }
.tipi button.attivo { background: var(--primary); border-color: var(--primary); color: #fff; }
.anteprima { display: flex; align-items: flex-start; gap: 8px; }
.anteprima img { max-width: 260px; max-height: 160px; border: 1px solid var(--border); border-radius: 4px; }
.nota { font-size: .8rem; }
.nota code { font-size: .78rem; word-break: break-all; }
</style>
