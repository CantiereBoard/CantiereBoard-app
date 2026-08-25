<script setup>
import { ref, computed } from 'vue';
import api from '../lib/api';
import { usaFoto, daTelefono } from '../lib/foto';

/**
 * Una voce dell'elenco «da fare», con i suoi commenti.
 *
 * I commenti sono la storia della voce: un sopralluogo scopre il problema,
 * quello dopo dice a che punto è. Ognuno porta la sua data, il suo autore e —
 * se serve — la sua foto: quella di quel giorno, non l'ultima.
 */
const props = defineProps({
    voce: { type: Object, required: true },
    cantiereId: { type: [Number, String], required: true },
    // Il catalogo dell'organizzazione, per poterle cambiare senza tornare
    // sulla pagina delle impostazioni.
    etichette: { type: Array, default: () => [] },
    // Le persone a cui si può assegnare: quelle dell'organizzazione, le stesse
    // che il server accetta.
    utenti: { type: Array, default: () => [] },
});

const emit = defineEmits(['commuta', 'elimina', 'aggiornata']);

const base = computed(() => `/cantieri/${props.cantiereId}/cose-da-fare/${props.voce.id}`);

const { urls, inCorso, commuta: commutaFoto, dimentica } = usaFoto();
const telefono = daTelefono();

const apertaDiscussione = ref(false);
const aperteEtichette = ref(false);
const nuovoCommento = ref('');
const fotoCommento = ref(null);
const anteprima = ref('');
const salvando = ref(false);
const errore = ref('');

const fotocamera = ref(null);
const galleria = ref(null);

function scegliFoto(evento) {
    const file = evento.target.files?.[0];
    if (!file) return;

    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    fotoCommento.value = file;
    anteprima.value = URL.createObjectURL(file);
}

function togliFoto() {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    fotoCommento.value = null;
    anteprima.value = '';
    if (fotocamera.value) fotocamera.value.value = '';
    if (galleria.value) galleria.value.value = '';
}

async function commenta() {
    const testo = nuovoCommento.value.trim();
    if (!testo || salvando.value) return;

    salvando.value = true;
    errore.value = '';

    try {
        const modulo = new FormData();
        modulo.append('testo', testo);
        if (fotoCommento.value) modulo.append('foto', fotoCommento.value);

        const { data } = await api.post(`${base.value}/commenti`, modulo);

        emit('aggiornata', { ...props.voce, commenti: [...props.voce.commenti, data] });
        nuovoCommento.value = '';
        togliFoto();
    } catch (e) {
        errore.value = e.response?.data?.message || 'Commento non salvato.';
    } finally {
        salvando.value = false;
    }
}

/**
 * Mette o toglie un'etichetta.
 *
 * Si salva a ogni tocco invece che con un pulsante «salva»: è una scelta sola
 * fra poche voci note, e un modulo da confermare per due parole sarebbe più
 * lavoro della cosa che si sta etichettando.
 */
async function commutaEtichetta(etichetta) {
    const attuali = props.voce.etichette.map((e) => e.id);
    const dopo = attuali.includes(etichetta.id)
        ? attuali.filter((id) => id !== etichetta.id)
        : [...attuali, etichetta.id];

    try {
        const { data } = await api.put(base.value, { etichette: dopo });
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Etichetta non salvata.';
    }
}

/**
 * Cambia l'incaricato, o lo toglie.
 *
 * La stessa rotta delle etichette, e un campo per volta: chi passa una voce a
 * un collega non deve rimandare anche le etichette per non perderle.
 */
async function assegna(evento) {
    const scelto = evento.target.value;

    try {
        const { data } = await api.put(base.value, { assegnato_a: scelto === '' ? null : Number(scelto) });
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Incaricato non salvato.';
    }
}

async function eliminaCommento(commento) {
    if (!confirm('Eliminare questo commento?')) return;

    try {
        await api.delete(`${base.value}/commenti/${commento.id}`);
        dimentica(`commento-${commento.id}`);

        emit('aggiornata', {
            ...props.voce,
            commenti: props.voce.commenti.filter((c) => c.id !== commento.id),
        });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Commento non eliminato.';
    }
}

/** Aggiunge o sostituisce la foto della voce stessa. */
async function fotoDellaVoce(evento) {
    const file = evento.target.files?.[0];
    if (!file) return;

    try {
        const modulo = new FormData();
        modulo.append('foto', file);

        const { data } = await api.post(`${base.value}/foto`, modulo);
        dimentica('voce');
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Foto non salvata.';
    } finally {
        evento.target.value = '';
    }
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '';
}
</script>

<template>
    <li>
        <label class="riga">
            <input type="checkbox" :checked="voce.fatta" @change="emit('commuta', voce)" />
            <span class="testo">
                {{ voce.testo }}
                <!-- Le etichette accanto al testo e non sotto: dicono che
                     genere di lavoro è, e serve saperlo mentre si legge la
                     voce, non dopo. -->
                <span v-for="e in voce.etichette" :key="e.id"
                      class="etichetta" :style="{ background: e.colore }">
                    <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                </span>
            </span>
        </label>

        <div class="piede">
            <small class="muted">
                <template v-if="voce.fatta">
                    Fatta da {{ voce.fatto_da ?? 'utente eliminato' }} il {{ quando(voce.fatto_il) }}
                </template>
                <template v-else>
                    {{ voce.autore ?? 'utente eliminato' }} · {{ quando(voce.creata_il) }}
                </template>
            </small>

            <!-- L'incaricato si cambia da qui, senza aprire niente: passare una
                 voce a un collega è un gesto che si fa spesso, e nasconderlo
                 dentro un modulo lo renderebbe più lungo della cosa da fare. -->
            <!-- Non su quelle fatte: lì la domanda «chi doveva farla» è già
                 stata risolta da «chi l'ha fatta». -->
            <label v-if="!voce.fatta" class="incarico">
                <span class="muted">👤</span>
                <select :value="voce.assegnato_a ?? ''" @change="assegna">
                    <option value="">nessuno</option>
                    <option v-for="u in utenti" :key="u.id" :value="u.id">{{ u.name }}</option>
                </select>
            </label>

            <div class="azioni">
                <button class="btn btn-light btn-sm" @click="apertaDiscussione = !apertaDiscussione">
                    💬 {{ voce.commenti.length || '' }}
                    {{ apertaDiscussione ? 'chiudi' : (voce.commenti.length ? '' : 'commenta') }}
                </button>

                <button v-if="voce.ha_foto" class="btn btn-light btn-sm"
                        :disabled="inCorso === 'voce'"
                        @click="commutaFoto('voce', `${base}/foto`)">
                    {{ inCorso === 'voce' ? '…' : (urls.voce ? 'Nascondi foto' : '📷 Vedi foto') }}
                </button>
                <label v-else class="btn btn-light btn-sm come-pulsante">
                    📷 Foto
                    <input type="file" accept="image/*" class="nascosto" @change="fotoDellaVoce" />
                </label>

                <button v-if="voce.ambito === 'studio' && etichette.length"
                        class="btn btn-light btn-sm"
                        @click="aperteEtichette = !aperteEtichette">
                    🏷 {{ aperteEtichette ? 'chiudi' : 'Etichette' }}
                </button>

                <button v-if="voce.eliminabile" class="btn btn-danger btn-sm" @click="emit('elimina', voce)">
                    Elimina
                </button>
            </div>
        </div>

        <div v-if="aperteEtichette" class="etichette-scelta">
            <button v-for="e in etichette" :key="e.id" type="button"
                    class="etichetta commutabile"
                    :class="{ spenta: !voce.etichette.some((x) => x.id === e.id) }"
                    :style="{ background: e.colore }"
                    :aria-pressed="voce.etichette.some((x) => x.id === e.id)"
                    @click="commutaEtichetta(e)">
                <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
            </button>
        </div>

        <img v-if="urls.voce" :src="urls.voce" class="foto" alt="Foto della voce" />

        <!-- La discussione: quello che si è visto in cantiere, giorno per giorno -->
        <div v-if="apertaDiscussione" class="discussione">
            <div v-for="c in voce.commenti" :key="c.id" class="commento">
                <div class="commento-testo">{{ c.testo }}</div>

                <div class="commento-piede">
                    <small class="muted">
                        {{ c.autore ?? 'utente eliminato' }} · {{ quando(c.scritto_il) }}
                    </small>

                    <div class="azioni">
                        <button v-if="c.ha_foto" class="btn btn-light btn-sm"
                                :disabled="inCorso === `commento-${c.id}`"
                                @click="commutaFoto(`commento-${c.id}`, `${base}/commenti/${c.id}/foto`)">
                            {{ urls[`commento-${c.id}`] ? 'Nascondi foto' : '📷 Foto' }}
                        </button>
                        <button v-if="c.eliminabile" class="btn btn-light btn-sm" @click="eliminaCommento(c)">
                            Elimina
                        </button>
                    </div>
                </div>

                <img v-if="urls[`commento-${c.id}`]" :src="urls[`commento-${c.id}`]"
                     class="foto" alt="Foto del commento" />
            </div>

            <form class="nuovo-commento" @submit.prevent="commenta">
                <textarea
                    v-model="nuovoCommento"
                    rows="2"
                    maxlength="2000"
                    placeholder="Cosa hai visto in cantiere…"
                ></textarea>

                <div v-if="anteprima" class="anteprima">
                    <img :src="anteprima" alt="Foto scelta" />
                    <button type="button" class="btn btn-light btn-sm" @click="togliFoto">Togli</button>
                </div>

                <div class="strumenti">
                    <template v-if="telefono">
                        <input ref="fotocamera" type="file" accept="image/*" capture="environment"
                               class="nascosto" @change="scegliFoto" />
                        <input ref="galleria" type="file" accept="image/*" class="nascosto" @change="scegliFoto" />
                        <button type="button" class="btn btn-light btn-sm" @click="fotocamera.click()">📷 Scatta</button>
                        <button type="button" class="btn btn-light btn-sm" @click="galleria.click()">🖼 Galleria</button>
                    </template>
                    <template v-else>
                        <input ref="galleria" type="file" accept="image/*" class="nascosto" @change="scegliFoto" />
                        <button type="button" class="btn btn-light btn-sm" @click="galleria.click()">📷 Foto</button>
                    </template>

                    <button class="btn btn-sm" :disabled="!nuovoCommento.trim() || salvando">
                        {{ salvando ? 'Salvataggio…' : 'Aggiungi commento' }}
                    </button>
                </div>
            </form>

            <p v-if="errore" class="error">{{ errore }}</p>
        </div>
    </li>
</template>

<style scoped>
li { padding: 10px 0; border-top: 1px solid var(--border); }
li:last-child { border-bottom: 1px solid var(--border); }

.riga { display: flex; align-items: flex-start; gap: 10px; cursor: pointer; }

/* Bersaglio comodo: la casella si spunta col dito, spesso con i guanti. */
.riga input[type="checkbox"] { width: 20px; height: 20px; margin-top: 1px; flex: 0 0 auto; }

.testo { flex: 1; min-width: 0; overflow-wrap: anywhere; }

.piede {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 6px;
    padding-left: 30px;
}

.azioni { display: flex; gap: 6px; flex-wrap: wrap; }

.etichetta {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-left: 6px;
    padding: 1px 9px;
    border: 0;
    border-radius: 999px;
    color: #fff;
    font-size: .74rem;
    font-weight: 600;
    vertical-align: middle;
}

.incarico { display: inline-flex; align-items: center; gap: 4px; }
.incarico select { padding: 3px 6px; font-size: 12.5px; max-width: 170px; }

.etichette-scelta { display: flex; flex-wrap: wrap; gap: 6px; margin: 8px 0 0 30px; }
.etichette-scelta .etichetta { margin-left: 0; font-size: .78rem; padding: 3px 10px; }
.commutabile { cursor: pointer; }

/* Spenta, non nascosta: si vede cosa c'è di disponibile e cosa è messo. */
.etichetta.spenta { opacity: .38; }

.foto {
    display: block;
    margin: 10px 0 0 30px;
    max-width: min(100%, 420px);
    border-radius: 8px;
    border: 1px solid var(--border);
}

.discussione {
    margin: 10px 0 0 30px;
    padding-left: 12px;
    border-left: 3px solid var(--border);
}

.commento { padding: 8px 0; }
.commento + .commento { border-top: 1px solid #f1f4f7; }
.commento-testo { white-space: pre-line; font-size: 14px; line-height: 1.5; }

.commento-piede {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 2px;
}

.commento .foto { margin-left: 0; }

.nuovo-commento { margin-top: 8px; }
.nuovo-commento textarea { width: 100%; resize: vertical; }

.strumenti { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }

.anteprima { display: flex; align-items: flex-start; gap: 8px; margin-top: 8px; }

.anteprima img {
    width: 80px;
    height: 80px;
    object-fit: cover;
    border-radius: 8px;
    border: 1px solid var(--border);
}

.nascosto {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    pointer-events: none;
}

.come-pulsante { cursor: pointer; display: inline-flex; align-items: center; }

@media (max-width: 640px) {
    .piede { padding-left: 0; }
    .etichette-scelta { margin-left: 0; }
    .foto { margin-left: 0; }
    .discussione { margin-left: 0; }
}
</style>
