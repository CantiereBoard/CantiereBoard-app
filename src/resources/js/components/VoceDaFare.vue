<script setup>
import { ref, computed } from 'vue';
import api from '../lib/api';
import { usaFoto, daTelefono } from '../lib/foto';
import { PRIORITA, priorita as descrivi } from '../lib/priorita';
import TestoConLink from './TestoConLink.vue';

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

/**
 * Quanto conta questa voce, se conta.
 *
 * Solo in studio: in cantiere l'ordine lo decide il giro che si sta facendo, e
 * una pastiglia in più su ogni riga sarebbe rumore su una schermata che si
 * legge col telefono in mano.
 */
const suaPriorita = computed(() => (
    props.voce.ambito === 'studio' ? descrivi(props.voce.priorita) : null
));

const { urls, inCorso, commuta: commutaFoto, dimentica } = usaFoto();
const telefono = daTelefono();

const apertaDiscussione = ref(false);
const aperteEtichette = ref(false);

/**
 * La descrizione in modifica: `null` quando non la si sta toccando.
 *
 * Si apre e si chiude come i commenti invece di essere un campo sempre
 * modificabile: la descrizione si scrive una volta e si rilegge cento, e un'area
 * di testo aperta sotto ogni voce trasformerebbe l'elenco in un modulo.
 */
const descrizioneInModifica = ref(null);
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

/**
 * Cambia quanto conta.
 *
 * Stessa rotta e stesso modo delle etichette e dell'incaricato — un campo per
 * volta, salvato al tocco: una voce che diventa urgente lo diventa mentre si
 * legge la lista, non aprendo un modulo da confermare.
 *
 * Non c'è un «senza priorità»: in studio le voci ne hanno sempre una delle tre,
 * e una quarta casella vuota non sarebbe né più né meno urgente delle altre.
 */
async function cambiaPriorita(evento) {
    try {
        const { data } = await api.put(base.value, { priorita: evento.target.value });
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Priorità non salvata.';
    }
}

function apriDescrizione() {
    descrizioneInModifica.value = props.voce.descrizione ?? '';
}

/**
 * Salva la descrizione, o la toglie.
 *
 * Stessa rotta di etichette, incaricato e priorità: un campo per volta, così
 * chi cambia una cosa non deve rimandare le altre per non perderle.
 */
async function salvaDescrizione() {
    try {
        const { data } = await api.put(base.value, { descrizione: descrizioneInModifica.value.trim() || null });
        descrizioneInModifica.value = null;
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Descrizione non salvata.';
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

function giorno(iso) {
    return iso ? new Date(`${String(iso).slice(0, 10)}T00:00:00`).toLocaleDateString('it-IT') : '';
}

/** Da quanto aspetta: è il numero che fa decidere se sollecitare. */
const daQuantoAspetta = computed(() => {
    if (!props.voce.in_attesa_dal) return '';

    const giorni = Math.floor((Date.now() - new Date(props.voce.in_attesa_dal)) / 86_400_000);

    if (giorni <= 0) return 'da oggi';
    if (giorni === 1) return 'da ieri';
    if (giorni < 30) return `da ${giorni} giorni`;

    const mesi = Math.round(giorni / 30.44);

    return mesi === 1 ? 'da un mese' : `da ${mesi} mesi`;
});

/** Aspetta una risposta da qualcun altro, o ha smesso di aspettarla. */
async function commutaAttesa() {
    try {
        const { data } = await api.put(base.value, { in_attesa: !props.voce.in_attesa });
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Stato non salvato.';
    }
}

// Il campo della data si apre su richiesta: è un gesto raro, e un selettore di
// date aperto su ogni riga sarebbe rumore su tutte quelle che non si rinviano.
const dataRinvio = ref(null);

function apriRinvio() {
    dataRinvio.value = props.voce.nascosta_fino_al ?? '';
}

async function salvaRinvio() {
    try {
        const { data } = await api.put(base.value, { nascosta_fino_al: dataRinvio.value || null });
        dataRinvio.value = null;
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.errors?.nascosta_fino_al?.[0]
            || e.response?.data?.message
            || 'Data non salvata.';
    }
}

async function annullaRinvio() {
    try {
        const { data } = await api.put(base.value, { nascosta_fino_al: null });
        dataRinvio.value = null;
        emit('aggiornata', { ...data, commenti: props.voce.commenti });
    } catch (e) {
        errore.value = e.response?.data?.message || 'Data non salvata.';
    }
}
</script>

<template>
    <li :class="suaPriorita ? `con-priorita bordo-${suaPriorita.chiave}` : null">
        <label class="riga">
            <input type="checkbox" :checked="voce.fatta" @change="emit('commuta', voce)" />
            <span class="testo">
                <!-- Prima del testo, non dopo: quanto conta è la cosa che
                     decide se leggere il resto adesso o dopo. -->
                <span v-if="suaPriorita" class="priorita" :class="suaPriorita.classe">
                    {{ suaPriorita.nome }}
                </span>
                <!-- Lo stato prima del testo come la priorità: dice se questa
                     riga chiede qualcosa adesso o no. -->
                <span v-if="voce.in_attesa" class="stato attesa">in attesa {{ daQuantoAspetta }}</span>
                <span v-if="voce.nascosta" class="stato rinviata">torna il {{ giorno(voce.nascosta_fino_al) }}</span>
                <TestoConLink :testo="voce.testo" />
                <!-- Le etichette accanto al testo e non sotto: dicono che
                     genere di lavoro è, e serve saperlo mentre si legge la
                     voce, non dopo. -->
                <span v-for="e in voce.etichette" :key="e.id"
                      class="etichetta" :style="{ background: e.colore }">
                    <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                </span>
            </span>
        </label>

        <!-- La descrizione sotto il titolo, non dentro: la riga si legge
             scorrendo l'elenco, questa si legge quando ci si ferma su una voce.
             Gli indirizzi ci sono cliccabili come nel resto. -->
        <div v-if="voce.descrizione && descrizioneInModifica === null" class="descrizione">
            <TestoConLink :testo="voce.descrizione" />
        </div>

        <form v-if="descrizioneInModifica !== null" class="descrizione-modifica" @submit.prevent="salvaDescrizione">
            <textarea v-model="descrizioneInModifica" rows="3" maxlength="5000"
                      placeholder="Quello che chi la farà deve sapere prima di partire…"></textarea>
            <div class="azioni">
                <button class="btn btn-sm">Salva</button>
                <button type="button" class="btn btn-light btn-sm" @click="descrizioneInModifica = null">Annulla</button>
            </div>
        </form>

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
            <!-- Solo in studio e solo se aperta: su una voce fatta «quanto
                 contava» non è più una domanda. -->
            <label v-if="!voce.fatta && voce.ambito === 'studio'" class="incarico">
                <span class="muted">❗</span>
                <select :value="voce.priorita ?? 'media'" @change="cambiaPriorita">
                    <option v-for="p in PRIORITA" :key="p.chiave" :value="p.chiave">{{ p.nome }}</option>
                </select>
            </label>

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

                <button v-if="!voce.fatta && descrizioneInModifica === null"
                        class="btn btn-light btn-sm" @click="apriDescrizione">
                    📄 {{ voce.descrizione ? 'Modifica descrizione' : 'Descrizione' }}
                </button>

                <button v-if="voce.ambito === 'studio' && etichette.length"
                        class="btn btn-light btn-sm"
                        @click="aperteEtichette = !aperteEtichette">
                    🏷 {{ aperteEtichette ? 'chiudi' : 'Etichette' }}
                </button>

                <!-- Solo su quelle aperte: su una fatta «aspetto una risposta»
                     non vuol dire più niente. -->
                <button v-if="!voce.fatta" class="btn btn-light btn-sm" @click="commutaAttesa">
                    {{ voce.in_attesa ? '✅ Riscontro arrivato' : '⏳ In attesa di riscontro' }}
                </button>

                <button v-if="!voce.fatta && dataRinvio === null" class="btn btn-light btn-sm" @click="apriRinvio">
                    🕐 {{ voce.nascosta_fino_al ? 'Cambia la data' : 'Nascondi fino al…' }}
                </button>

                <button v-if="voce.eliminabile" class="btn btn-danger btn-sm" @click="emit('elimina', voce)">
                    Elimina
                </button>
            </div>
        </div>

        <!-- Il giorno scelto è quello in cui la voce TORNA: scritto così non
             serve chiedersi se la data è compresa o esclusa. -->
        <form v-if="dataRinvio !== null" class="rinvio" @submit.prevent="salvaRinvio">
            <label>
                <span class="muted">Torna in elenco il</span>
                <input v-model="dataRinvio" type="date" required />
            </label>
            <button class="btn btn-sm">Nascondi</button>
            <button v-if="voce.nascosta_fino_al" type="button" class="btn btn-light btn-sm" @click="annullaRinvio">
                Rimettila subito
            </button>
            <button type="button" class="btn btn-light btn-sm" @click="dataRinvio = null">Annulla</button>
        </form>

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
                <div class="commento-testo"><TestoConLink :testo="c.testo" /></div>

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
/* Lo stato di una voce messa da parte: una pastiglia smorzata, non un allarme.
   Dice perché quella riga non è fra quelle da fare adesso. */
.stato {
    display: inline-block;
    margin-right: 6px;
    padding: 1px 8px;
    border-radius: 999px;
    font-size: .72rem;
    font-weight: 600;
    vertical-align: middle;
}

.stato.attesa { background: #eef0f2; color: #5d6873; }
.stato.rinviata { background: #e8eef7; color: #44607f; }

/* Il campo della data: una riga sola sotto le azioni, come la modifica della
   descrizione. */
.rinvio { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 8px; }
.rinvio label { display: flex; align-items: center; gap: 6px; font-size: .88rem; }
.rinvio input { width: auto; }

li { padding: 10px 0; border-top: 1px solid var(--border); }
li:last-child { border-bottom: 1px solid var(--border); }

/* Una barra sul fianco, oltre alla pastiglia: scorrendo un elenco lungo il
   colore si vede senza leggere, ed è quello che serve per capire dove finiscono
   le urgenti e cominciano le altre. La parola resta perché il colore da solo
   non basta a chi non lo distingue. */
/* Classi proprie e non le `.priorita-*` della pastiglia: quelle portano anche
   uno sfondo, e sulla riga intera colorerebbero tutto. */
.con-priorita { padding-left: 10px; border-left: 3px solid transparent; }
.con-priorita.bordo-alta { border-left-color: var(--rosso); }
.con-priorita.bordo-media { border-left-color: var(--arancione); }
.con-priorita.bordo-bassa { border-left-color: var(--grigio); }

.testo .priorita { margin-right: 6px; }

.riga { display: flex; align-items: flex-start; gap: 10px; cursor: pointer; }

/* Bersaglio comodo: la casella si spunta col dito, spesso con i guanti. */
.riga input[type="checkbox"] { width: 20px; height: 20px; margin-top: 1px; flex: 0 0 auto; }

.testo { flex: 1; min-width: 0; overflow-wrap: anywhere; }

/* Rientrata come il piede, così sta sotto il testo e non sotto la casella. */
.descrizione {
    margin: 4px 0 0 30px;
    white-space: pre-line;
    line-height: 1.5;
    font-size: .92rem;
    color: #44505d;
}

.descrizione-modifica { margin: 6px 0 0 30px; }
.descrizione-modifica textarea { width: 100%; resize: vertical; }
.descrizione-modifica .azioni { margin-top: 6px; }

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
    .descrizione, .descrizione-modifica { margin-left: 0; }
    .etichette-scelta { margin-left: 0; }
    .foto { margin-left: 0; }
    .discussione { margin-left: 0; }
}
</style>
