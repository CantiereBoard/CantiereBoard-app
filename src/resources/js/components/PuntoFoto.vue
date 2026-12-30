<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { formatDataOra } from '../lib/format';
import { usaImmaginiProtette } from '../lib/immaginiProtette';
import { usaAppuntiFoto } from '../lib/segniFoto';
import AppuntiFoto from './AppuntiFoto.vue';
import AppuntiSopraFoto from './AppuntiSopraFoto.vue';
import EtichetteFoto from './EtichetteFoto.vue';

/**
 * Un punto delle fotografie su una tavola: le sue foto, il titolo, le etichette.
 *
 * Serve a due momenti. Appena posato (`nuovo`), è il modulo che chiede cosa
 * c'è lì e quali foto attaccarci — le foto si possono anche lasciare per dopo:
 * chi è in cantiere segna i punti prima del giro e scatta passando. Aperto da
 * un segno sulla tavola, è la galleria di quel punto, dove se ne aggiungono
 * altre e si sistemano le etichette.
 *
 * Gli appunti scritti sopra le foto si vedono subito, sulla miniatura e sulla
 * foto aperta, e si spengono con un tasto.
 *
 * Le chiamate all'API le fa lui: chi lo apre deve solo sapere quando un punto
 * è nato, cambiato o sparito, per ridisegnare i segni.
 */
const props = defineProps({
    disegnoId: { type: Number, required: true },
    // Il punto esistente, oppure null se è appena stato posato.
    punto: { type: Object, default: null },
    // Il punto appena posato: { x, y, anteprima: Blob|null }.
    nuovo: { type: Object, default: null },
    // Gli id delle foto da mostrare, quando sulla tavola c'è un filtro acceso.
    // Null vuol dire tutte.
    soloFoto: { type: Array, default: null },
    puoScrivere: { type: Boolean, default: false },
    // Le etichette già usate nel cantiere, da suggerire mentre si scrive.
    suggerimenti: { type: Array, default: () => [] },
});

const emit = defineEmits(['salvato', 'eliminato', 'chiudi']);
const auth = useAuthStore();

const { url, errori, carica, caricaSubito } = usaImmaginiProtette();
const appunti = usaAppuntiFoto();

const titolo = ref(props.punto?.titolo ?? '');
const etichette = ref([]);
const scelte = ref([]);
const salvando = ref(false);
const errore = ref('');
const grande = ref(null);   // la foto aperta a tutto schermo
const annotando = ref(null);   // la foto su cui si scrivono appunti e quote
const mostraAppunti = ref(true);

/** Le foto fuori dal filtro della tavola si nascondono, ma si dice che ci sono. */
const ancheLeAltre = ref(false);
const fotoMostrate = computed(() => {
    const foto = props.punto?.foto ?? [];

    return props.soloFoto && !ancheLeAltre.value ? foto.filter((f) => props.soloFoto.includes(f.id)) : foto;
});
const nascoste = computed(() => (props.punto?.foto?.length ?? 0) - fotoMostrate.value.length);

/** L'anteprima del punto appena posato è un blob: si mostra da sé. */
const anteprimaNuova = props.nuovo?.anteprima ? URL.createObjectURL(props.nuovo.anteprima) : null;

onBeforeUnmount(() => {
    if (anteprimaNuova) URL.revokeObjectURL(anteprimaNuova);
});

const indirizzoAnteprima = computed(() => (props.punto?.anteprima
    ? `/punti-foto/${props.punto.id}/anteprima?v=${props.punto.anteprima}`
    : null));

onMounted(() => {
    if (indirizzoAnteprima.value) caricaSubito(indirizzoAnteprima.value);
    (props.punto?.foto ?? []).forEach((f) => {
        carica(miniatura(f));
        appunti.carica(f);
    });
});

function miniatura(foto) {
    return `/fotografie/allegato/${foto.id}/miniatura`;
}

function scegli(evento) {
    scelte.value = [...evento.target.files];
}

function messaggio(e, ripiego) {
    const errori = e.response?.data?.errors;

    return (errori && Object.values(errori)[0]?.[0]) || e.response?.data?.message || ripiego;
}

/** Il modulo da mandare: le foto scelte con le etichette di questa serie. */
function moduloFoto() {
    const modulo = new FormData();

    scelte.value.forEach((f) => modulo.append('foto[]', f));
    etichette.value.forEach((e) => modulo.append('etichette[]', e));

    return modulo;
}

async function creaPunto() {
    salvando.value = true;
    errore.value = '';

    try {
        const modulo = moduloFoto();
        modulo.append('x', props.nuovo.x);
        modulo.append('y', props.nuovo.y);
        if (titolo.value.trim()) modulo.append('titolo', titolo.value.trim());
        // Nella demo i visitatori non caricano file, e l'anteprima è un file:
        // il punto si crea lo stesso, senza (vedi ProtezioneDemo).
        if (props.nuovo.anteprima && (!auth.user?.demo || auth.isSuperadmin)) modulo.append('anteprima', props.nuovo.anteprima, 'anteprima.png');

        const { data } = await api.post(`/disegni/${props.disegnoId}/punti-foto`, modulo);
        emit('salvato', data, true);
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a salvare il punto.');
    } finally {
        salvando.value = false;
    }
}

async function aggiungiFoto() {
    if (!scelte.value.length) return;

    salvando.value = true;
    errore.value = '';

    try {
        const { data } = await api.post(`/punti-foto/${props.punto.id}/foto`, moduloFoto());
        scelte.value = [];
        etichette.value = [];
        data.foto.forEach((f) => carica(miniatura(f)));
        emit('salvato', data, false);
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a caricare le foto.');
    } finally {
        salvando.value = false;
    }
}

async function salvaTitolo() {
    if (!props.punto || !props.puoScrivere || (titolo.value.trim() || null) === (props.punto.titolo || null)) return;

    try {
        const modulo = new FormData();
        modulo.append('titolo', titolo.value.trim());
        const { data } = await api.post(`/punti-foto/${props.punto.id}`, modulo);
        emit('salvato', data, false);
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a salvare il titolo.');
    }
}

async function etichetteCambiate(foto, nuove) {
    try {
        const { data } = await api.put(`/fotografie/allegato/${foto.id}/etichette`, { etichette: nuove });
        foto.etichette = data.etichette;
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a salvare le etichette.');
    }
}

async function eliminaFoto(foto) {
    if (!confirm(`Togliere «${foto.nome}» da questo punto? La foto si cancella.`)) return;

    // La foto grande copre il pannello, errore compreso.
    grande.value = null;

    try {
        const { data } = await api.delete(`/punti-foto/${props.punto.id}/foto/${foto.id}`);
        emit('salvato', data, false);
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a togliere la foto.');
    }
}

async function eliminaPunto() {
    const quante = props.punto.foto?.length ?? 0;
    const avviso = quante
        ? `Eliminare il punto con le sue ${quante === 1 ? 'una foto' : `${quante} foto`}? Le foto si cancellano.`
        : 'Eliminare questo punto?';

    if (!confirm(avviso)) return;

    try {
        await api.delete(`/punti-foto/${props.punto.id}`);
        emit('eliminato', props.punto.id);
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a eliminare il punto.');
    }
}

function apriAppunti(foto) {
    annotando.value = foto;
    caricaSubito(`/allegati/${foto.id}`);
}

function apriGrande(foto) {
    grande.value = foto;
    caricaSubito(`/allegati/${foto.id}`);
    appunti.carica(foto, true);
}

function salvati(f, con, foglio) {
    f.con_appunti = con;
    appunti.aggiorna(f, foglio);
}
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('chiudi')">
        <div class="modal punto-foto">
            <div class="testa">
                <h3>{{ nuovo ? 'Nuovo punto foto' : (punto.titolo || 'Punto foto') }}</h3>
                <button type="button" class="btn btn-light btn-sm" title="Chiudi" @click="emit('chiudi')">✕</button>
            </div>

            <div class="dove">
                <img v-if="anteprimaNuova" :src="anteprimaNuova" alt="Il punto sulla tavola" class="anteprima" />
                <img v-else-if="indirizzoAnteprima && url[indirizzoAnteprima]" :src="url[indirizzoAnteprima]"
                     alt="Il punto sulla tavola" class="anteprima" />

                <div class="campi">
                    <label class="etichetta">Cosa c'è qui</label>
                    <input
                        v-model="titolo"
                        type="text"
                        maxlength="160"
                        placeholder="es. Pilastro P3, nodo trave-solaio"
                        :disabled="!puoScrivere"
                        @blur="salvaTitolo"
                        @keydown.enter.prevent="salvaTitolo"
                    />
                    <small v-if="punto" class="muted">
                        Messo da {{ punto.autore || 'qualcuno' }} il {{ formatDataOra(punto.created_at) }}<template v-if="punto.riflesso">
                            sulla tavola «{{ punto.riflesso.disegno }}»: qui il posto è calcolato dai punti comuni</template>
                    </small>
                </div>
            </div>

            <!-- Le foto del punto. -->
            <div v-if="punto?.foto?.length" class="griglia">
                <figure v-for="f in fotoMostrate" :key="f.id">
                    <button type="button" class="francobollo" @click="apriGrande(f)" :title="f.nome">
                        <img v-if="url[miniatura(f)]" :src="url[miniatura(f)]" :alt="f.nome" />
                        <span v-else-if="errori[miniatura(f)]" class="muted">📷 {{ f.nome }}</span>
                        <span v-else class="muted">…</span>
                        <AppuntiSopraFoto
                            v-if="mostraAppunti && url[miniatura(f)] && appunti.di(f)"
                            :appunti="appunti.di(f)"
                            copri
                        />
                        <span v-if="f.con_appunti" class="con-appunti" title="Sopra questa foto ci sono appunti o quote">✏️</span>
                    </button>
                    <figcaption>
                        <span class="muted quando">
                            {{ formatDataOra(f.scattata_il) }}<template v-if="f.autore"> · {{ f.autore }}</template>
                        </span>
                        <EtichetteFoto
                            :etichette="f.etichette"
                            :modificabili="puoScrivere"
                            :suggerimenti="suggerimenti"
                            @cambiate="etichetteCambiate(f, $event)"
                        />
                        <div class="azioni">
                            <button type="button" class="btn btn-light btn-sm"
                                    :title="f.con_appunti ? 'Vedi gli appunti e le quote sulla foto' : 'Scrivi appunti e quote sulla foto'"
                                    @click="apriAppunti(f)">✏️ {{ f.con_appunti ? 'Appunti' : 'Annota' }}</button>
                            <button v-if="f.eliminabile" type="button" class="btn btn-light btn-sm"
                                    title="Elimina questa foto" @click="eliminaFoto(f)">🗑</button>
                        </div>
                    </figcaption>
                </figure>
            </div>
            <p v-else-if="punto" class="muted">Ancora nessuna foto su questo punto.</p>

            <button v-if="nascoste" type="button" class="btn btn-light btn-sm" @click="ancheLeAltre = true">
                {{ nascoste === 1 ? 'Mostra anche l\'altra foto, fuori dal filtro' : `Mostra anche le altre ${nascoste} foto, fuori dal filtro` }}
            </button>

            <!-- Aggiungere foto: al punto nuovo e a uno esistente. -->
            <div v-if="puoScrivere" class="aggiungi">
                <label class="etichetta">{{ nuovo ? 'Foto (anche dopo)' : 'Aggiungi foto' }}</label>
                <input type="file" accept="image/*" multiple @change="scegli" />
                <div v-if="scelte.length" class="serie">
                    <span class="muted">{{ scelte.length }} {{ scelte.length === 1 ? 'foto scelta' : 'foto scelte' }}, con le etichette:</span>
                    <EtichetteFoto
                        :etichette="etichette"
                        modificabili
                        aperte
                        :suggerimenti="suggerimenti"
                        @cambiate="etichette = $event"
                    />
                </div>
            </div>

            <p v-if="errore" class="errore">{{ errore }}</p>

            <div class="modal-actions">
                <button v-if="punto?.eliminabile" type="button" class="btn btn-danger" @click="eliminaPunto">Elimina il punto</button>
                <span class="spazio"></span>
                <button type="button" class="btn btn-light" @click="emit('chiudi')">{{ nuovo ? 'Annulla' : 'Chiudi' }}</button>
                <button v-if="nuovo" type="button" class="btn" :disabled="salvando" @click="creaPunto">
                    {{ salvando ? 'Salvataggio…' : 'Salva il punto' }}
                </button>
                <button v-else-if="puoScrivere && scelte.length" type="button" class="btn" :disabled="salvando" @click="aggiungiFoto">
                    {{ salvando ? 'Caricamento…' : 'Carica le foto' }}
                </button>
            </div>
        </div>

        <!-- La foto intera, sopra tutto. Si chiude toccandola. -->
        <div v-if="grande" class="grande" @click="grande = null">
            <div v-if="url[`/allegati/${grande.id}`]" class="cornice">
                <img :src="url[`/allegati/${grande.id}`]" :alt="grande.nome" />
                <AppuntiSopraFoto v-if="mostraAppunti && appunti.di(grande)" :appunti="appunti.di(grande)" />
            </div>
            <span v-else class="caricamento">Carico la foto…</span>
            <div class="comandi">
                <button v-if="grande.con_appunti" type="button" class="interruttore" @click.stop="mostraAppunti = !mostraAppunti">
                    {{ mostraAppunti ? '🙈 Nascondi appunti' : '👁 Mostra appunti' }}
                </button>
                <button v-if="grande.eliminabile" type="button" class="interruttore" @click.stop="eliminaFoto(grande)">🗑 Elimina</button>
            </div>
        </div>

        <AppuntiFoto
            v-if="annotando"
            :foto="{ tipo: 'allegato', id: annotando.id, nome: annotando.nome }"
            :src="url[`/allegati/${annotando.id}`]"
            :titolo="punto?.titolo || 'Punto foto'"
            @salvati="(con, foglio) => salvati(annotando, con, foglio)"
            @chiudi="annotando = null"
        />
    </div>
</template>

<style scoped>
.punto-foto { width: min(720px, 100%); max-height: 92vh; overflow-y: auto; }
.testa { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
.testa h3 { margin: 0; }

.dove { display: flex; gap: 14px; align-items: flex-start; margin: 12px 0; flex-wrap: wrap; }
.anteprima { width: 200px; max-width: 100%; border: 1px solid var(--bordo, #e2e6ec); border-radius: 6px; background: #fff; }
.campi { flex: 1; min-width: 200px; display: flex; flex-direction: column; gap: 4px; }
.etichetta { font-weight: 600; font-size: 13px; }

.griglia { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; margin: 10px 0; }
figure { margin: 0; display: flex; flex-direction: column; gap: 4px; }
.francobollo {
    width: 100%; aspect-ratio: 4 / 3; padding: 0; border: 1px solid var(--bordo, #e2e6ec);
    border-radius: 6px; background: #f4f6f8; overflow: hidden; cursor: zoom-in;
    display: flex; align-items: center; justify-content: center; font-size: 12px;
}
.francobollo img { width: 100%; height: 100%; object-fit: cover; }
figcaption { display: flex; flex-direction: column; gap: 4px; position: relative; }
.quando { font-size: 11.5px; }
.azioni { display: flex; gap: 6px; }
.francobollo { position: relative; }
.con-appunti {
    position: absolute; top: 5px; right: 5px; background: rgba(255, 255, 255, .92);
    border-radius: 999px; padding: 1px 6px; font-size: 12px;
}

.aggiungi { display: flex; flex-direction: column; gap: 6px; margin: 12px 0; }
.serie { display: flex; flex-direction: column; gap: 4px; }
.errore { color: var(--rosso, #c0392b); }
.spazio { flex: 1; }

.grande {
    position: fixed; inset: 0; z-index: 1000; background: rgba(0, 0, 0, .88);
    display: flex; align-items: center; justify-content: center; cursor: zoom-out;
}
.grande .cornice { position: relative; line-height: 0; }
.grande .cornice img { display: block; }
.grande img { max-width: 96vw; max-height: 94vh; object-fit: contain; }
.comandi { position: absolute; bottom: 16px; left: 0; right: 0; display: flex; justify-content: center; gap: 8px; }
.interruttore {
    background: rgba(0, 0, 0, .6); color: #fff; border: 1px solid rgba(255, 255, 255, .35);
    border-radius: 999px; padding: 6px 14px; font-size: 13px; cursor: pointer;
}
.caricamento { color: #fff; }
</style>
