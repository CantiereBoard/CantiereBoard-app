<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { daTelefono } from '../lib/foto';
import VoceDaFare from './VoceDaFare.vue';
import { PRIORITA, PRIORITA_PREDEFINITA, pesoPriorita } from '../lib/priorita';

/**
 * Le cose da fare di un cantiere, divise in due elenchi.
 *
 * «Controllare il parapetto al secondo piano» e «mandare il POS al committente»
 * non si guardano nello stesso momento: la prima sul posto, col telefono in
 * mano; la seconda alla scrivania. Un elenco solo con un'etichetta
 * costringerebbe a filtrare ogni volta per vedere quello che serve adesso.
 *
 * Le fatte scendono in una scheda a parte invece di sparire: su un cantiere
 * «l'ha già fatto qualcuno?» è una domanda frequente quanto «cosa manca».
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
});

/**
 * I modi di ordinare un elenco.
 *
 * `scritte` non è «nessun ordine»: è quello in cui le voci sono state scritte,
 * che su un cantiere racconta come sono andate le cose ed è il motivo per cui
 * resta la scelta di partenza in cantiere.
 */
const ORDINI = {
    scritte: 'come sono scritte',
    priorita: 'priorità',
    incaricato: 'assegnata a',
};

const AMBITI = [
    {
        chiave: 'cantiere',
        titolo: '🏗 Da fare o controllare in cantiere',
        spiegazione: 'Quello che si guarda sul posto. Ogni voce si può commentare '
            + 'sopralluogo per sopralluogo, con la foto di quel giorno.',
        invito: 'Controllare il parapetto al secondo piano…',
        // Niente priorità: in cantiere l'ordine lo decide il giro che si sta
        // facendo, non un'etichetta decisa alla scrivania.
        ordini: ['scritte', 'incaricato'],
        ordineIniziale: 'scritte',
    },
    {
        chiave: 'studio',
        titolo: '🗂 Da fare in studio',
        spiegazione: 'Quello che si fa dalla scrivania. Nella tua pagina iniziale '
            + 'compaiono le voci a priorità alta, di questo cantiere e degli altri.',
        invito: 'Mandare il POS aggiornato al committente…',
        ordini: ['priorita', 'incaricato', 'scritte'],
        // Le urgenti in cima appena si apre la scheda: una priorità che si vede
        // solo dopo aver scelto un ordinamento è mezza funzione.
        ordineIniziale: 'priorita',
    },
];

const voci = ref([]);
const nuovo = ref({ cantiere: '', studio: '' });

/**
 * Il di più che non sta nel titolo: le istruzioni, il contesto, quello che chi
 * la farà deve sapere prima di partire.
 *
 * Si apre solo se serve. La riga è quello che si scrive sempre; la descrizione
 * quasi mai, e un'area di testo sempre aperta sotto ogni campo farebbe sembrare
 * lungo un gesto che deve restare di due secondi.
 */
const descrizione = ref({ cantiere: '', studio: '' });
const conDescrizione = ref({ cantiere: false, studio: false });

// Le etichette dell'organizzazione, decise dall'amministratore. Servono solo
// alle voci di studio: in cantiere conta dove sta il problema, e la voce lo
// dice già da sé.
const etichette = ref([]);
const etichetteScelte = ref([]);

// Le persone dell'organizzazione, per dire chi deve fare una cosa. Vale per
// tutte e due le liste: «qualcuno chiami l'impresa» è il modo migliore perché
// non chiami nessuno.
const utenti = ref([]);
const incaricato = ref({ cantiere: '', studio: '' });

// Quanto conta la prossima voce di studio. Parte da «media» come il server:
// chi non ci pensa scrive una voce normale, non una urgente.
const prioritaNuova = ref(PRIORITA_PREDEFINITA);

// Come ordinare ciascuno dei due elenchi. Uno per ambito e non uno solo: le
// due liste rispondono a domande diverse e si guardano in momenti diversi.
const ordine = ref(Object.fromEntries(AMBITI.map((a) => [a.chiave, a.ordineIniziale])));
const nuovaFoto = ref(null);
const anteprima = ref('');
const ambitoConFoto = ref(null);   // a quale dei due moduli appartiene la foto scelta
const salvando = ref(null);
const errore = ref('');

const telefono = daTelefono();

/**
 * Le voci aperte di un elenco, nell'ordine scelto.
 *
 * L'ordinamento si fa qui e non sul server: le voci di un cantiere sono già
 * tutte caricate, e chiederle di nuovo per riordinarle metterebbe un'attesa di
 * rete fra il tocco e il risultato di un gesto che si ripete spesso.
 *
 * A parità — due voci con la stessa priorità, o assegnate alla stessa persona —
 * vince l'ordine in cui sono state scritte: un ordinamento che a ogni tocco
 * rimescola i pari fa perdere di vista la riga che si stava guardando.
 */
function aperte(ambito) {
    // Fuori chi aspetta un riscontro e chi è rinviata a una data: sono messe da
    // parte di proposito, e qui dentro coprirebbero quello su cui si può fare
    // qualcosa adesso. Stanno nei due elenchi in fondo alla pagina.
    const elenco = voci.value.filter((v) => !v.fatta && !v.in_attesa && !v.nascosta && v.ambito === ambito);
    const criterio = ordine.value[ambito];

    if (criterio === 'priorita') {
        return [...elenco].sort((a, b) => pesoPriorita(a.priorita) - pesoPriorita(b.priorita));
    }

    if (criterio === 'incaricato') {
        // Le non assegnate in fondo: sono quelle di cui non si sa ancora chi le
        // farà, e chi ordina per persona sta cercando le proprie.
        //
        // A parità di persona vince la priorità: chi raggruppa per incaricato
        // sta guardando il carico di qualcuno, e la domanda che segue è sempre
        // «e di queste, quale prima».
        return [...elenco].sort((a, b) => (
            (a.incaricato ?? '\uffff').localeCompare(b.incaricato ?? '\uffff', 'it')
            || pesoPriorita(a.priorita) - pesoPriorita(b.priorita)
        ));
    }

    return elenco;
}

const fatte = computed(() => voci.value.filter((v) => v.fatta));

/**
 * Le messe da parte, dei due ambiti insieme come le fatte.
 *
 * In fondo alla pagina e non sparite: una voce che aspetta da tre settimane
 * deve potersi ritrovare, o il «mettila in attesa» diventa un modo di
 * perderla.
 */
const inAttesa = computed(() => voci.value.filter((v) => !v.fatta && v.in_attesa && !v.nascosta));

const nascoste = computed(() => voci.value.filter((v) => !v.fatta && v.nascosta));

async function carica() {
    voci.value = (await api.get(`/cantieri/${props.cantiereId}/cose-da-fare`)).data;
}

async function caricaEtichette() {
    etichette.value = (await api.get('/etichette-da-fare')).data;
}

async function caricaUtenti() {
    utenti.value = (await api.get('/users')).data;
}

onMounted(() => {
    carica();
    caricaEtichette();
    caricaUtenti();
});

function commutaEtichetta(id) {
    etichetteScelte.value = etichetteScelte.value.includes(id)
        ? etichetteScelte.value.filter((x) => x !== id)
        : [...etichetteScelte.value, id];
}

onBeforeUnmount(() => {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);
});

function scegliFoto(evento, ambito) {
    const file = evento.target.files?.[0];
    if (!file) return;

    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    nuovaFoto.value = file;
    anteprima.value = URL.createObjectURL(file);
    ambitoConFoto.value = ambito;
}

function togliFoto() {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);

    nuovaFoto.value = null;
    anteprima.value = '';
    ambitoConFoto.value = null;

    // Gli input file conservano la scelta: senza azzerarli, riscegliere lo
    // stesso file non farebbe scattare `change` e la foto non tornerebbe.
    for (const input of document.querySelectorAll('.nuova input[type="file"]')) {
        input.value = '';
    }
}

async function aggiungi(ambito) {
    const testo = nuovo.value[ambito].trim();
    if (!testo || salvando.value) return;

    salvando.value = ambito;
    errore.value = '';

    try {
        const modulo = new FormData();
        modulo.append('testo', testo);
        modulo.append('ambito', ambito);

        const dettaglio = descrizione.value[ambito].trim();
        if (dettaglio) modulo.append('descrizione', dettaglio);

        // La foto vale per il modulo in cui è stata scelta: sceglierne una
        // sotto «cantiere» e vedersela finire su una voce di studio sarebbe
        // una sorpresa.
        if (nuovaFoto.value && ambitoConFoto.value === ambito) {
            modulo.append('foto', nuovaFoto.value);
        }

        // Solo in studio: il server rifiuta etichette e priorità sulle voci
        // di cantiere, e mandarle vuote qui eviterebbe il rifiuto ma non
        // l'equivoco.
        if (ambito === 'studio') {
            for (const id of etichetteScelte.value) modulo.append('etichette[]', id);
            modulo.append('priorita', prioritaNuova.value);
        }

        // Facoltativo: molte voci si scrivono per non dimenticarle, e chi le
        // farà si decide dopo.
        if (incaricato.value[ambito]) modulo.append('assegnato_a', incaricato.value[ambito]);

        const { data } = await api.post(`/cantieri/${props.cantiereId}/cose-da-fare`, modulo);

        voci.value.unshift(data);
        nuovo.value[ambito] = '';
        descrizione.value[ambito] = '';
        conDescrizione.value[ambito] = false;
        if (ambitoConFoto.value === ambito) togliFoto();

        // Le etichette scelte non si azzerano, a differenza del testo e della
        // foto: chi inserisce cinque telefonate di fila non deve ripetere la
        // stessa scelta cinque volte.
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        salvando.value = null;
    }
}

async function commuta(voce) {
    try {
        const { data } = await api.put(
            `/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}/fatto`,
            { fatto: !voce.fatta },
        );

        // La risposta non porta i commenti già caricati: tenerli evita che la
        // discussione sparisca spuntando la voce.
        aggiorna({ ...data, commenti: voce.commenti });
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

async function elimina(voce) {
    if (!confirm('Eliminare questa voce e i suoi commenti?')) return;

    try {
        await api.delete(`/cantieri/${props.cantiereId}/cose-da-fare/${voce.id}`);
        voci.value = voci.value.filter((v) => v.id !== voce.id);
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

function aggiorna(voce) {
    const i = voci.value.findIndex((v) => v.id === voce.id);
    if (i >= 0) voci.value[i] = voce;
}

function messaggioDi(e) {
    const errori = e.response?.data?.errors;

    return errori
        ? Object.values(errori).flat().join(' ')
        : (e.response?.data?.message || 'Operazione non riuscita.');
}
</script>

<template>
    <div>
        <p v-if="errore" class="error">{{ errore }}</p>

        <div v-for="ambito in AMBITI" :key="ambito.chiave" class="card">
            <h3 style="margin-top:0;">{{ ambito.titolo }}</h3>
            <p class="muted" style="margin-top:0;">{{ ambito.spiegazione }}</p>

            <form class="nuova" @submit.prevent="aggiungi(ambito.chiave)">
                <input v-model="nuovo[ambito.chiave]" maxlength="500" :placeholder="ambito.invito" />

                <div class="strumenti">
                    <template v-if="telefono">
                        <input type="file" accept="image/*" capture="environment"
                               class="nascosto" :id="`scatta-${ambito.chiave}`"
                               @change="scegliFoto($event, ambito.chiave)" />
                        <input type="file" accept="image/*" class="nascosto" :id="`galleria-${ambito.chiave}`"
                               @change="scegliFoto($event, ambito.chiave)" />
                        <label class="btn btn-light btn-sm come-pulsante" :for="`scatta-${ambito.chiave}`">📷 Scatta</label>
                        <label class="btn btn-light btn-sm come-pulsante" :for="`galleria-${ambito.chiave}`">🖼 Galleria</label>
                    </template>
                    <template v-else>
                        <input type="file" accept="image/*" class="nascosto" :id="`galleria-${ambito.chiave}`"
                               @change="scegliFoto($event, ambito.chiave)" />
                        <label class="btn btn-light btn-sm come-pulsante" :for="`galleria-${ambito.chiave}`">📷 Foto</label>
                    </template>

                    <button class="btn" :disabled="!nuovo[ambito.chiave].trim() || salvando === ambito.chiave">
                        {{ salvando === ambito.chiave ? 'Salvataggio…' : 'Aggiungi' }}
                    </button>
                </div>

                <!-- La descrizione si apre solo se serve: il titolo è quello
                     che si scrive sempre, questa quasi mai. -->
                <div v-if="conDescrizione[ambito.chiave]" class="descrizione">
                    <label :for="`descrizione-${ambito.chiave}`" class="muted">Descrizione</label>
                    <textarea
                        :id="`descrizione-${ambito.chiave}`"
                        v-model="descrizione[ambito.chiave]"
                        rows="3"
                        maxlength="5000"
                        :placeholder="ambito.chiave === 'cantiere'
                            ? 'Il ponteggio va spostato prima; il materiale è già in cantiere…'
                            : 'Riferimento pratica 2026/114, il committente aspetta risposta entro il 20…'"
                    ></textarea>
                </div>

                <div class="incarico">
                    <button type="button" class="btn btn-light btn-sm"
                            @click="conDescrizione[ambito.chiave] = !conDescrizione[ambito.chiave]">
                        {{ conDescrizione[ambito.chiave] ? '− Togli la descrizione' : '+ Descrizione' }}
                    </button>

                    <label :for="`incaricato-${ambito.chiave}`" class="muted">Assegna a</label>
                    <select :id="`incaricato-${ambito.chiave}`" v-model="incaricato[ambito.chiave]">
                        <option value="">nessuno per ora</option>
                        <option v-for="u in utenti" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>

                    <!-- Solo in studio, e già su «Media»: la scelta è lì per
                         chi vuole farla, non è un campo da compilare. -->
                    <template v-if="ambito.chiave === 'studio'">
                        <label for="priorita-nuova" class="muted">Priorità</label>
                        <select id="priorita-nuova" v-model="prioritaNuova">
                            <option v-for="p in PRIORITA" :key="p.chiave" :value="p.chiave">
                                {{ p.pallino }} {{ p.nome }}
                            </option>
                        </select>
                    </template>
                </div>

                <!-- Le etichette solo in studio, e solo se l'amministratore ne
                     ha create: due caselle vuote non spiegherebbero niente. -->
                <div v-if="ambito.chiave === 'studio' && etichette.length" class="etichette-scelta">
                    <button v-for="e in etichette" :key="e.id" type="button"
                            class="etichetta" :class="{ spenta: !etichetteScelte.includes(e.id) }"
                            :style="{ background: e.colore }"
                            :aria-pressed="etichetteScelte.includes(e.id)"
                            @click="commutaEtichetta(e.id)">
                        <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                    </button>
                </div>

                <div v-if="anteprima && ambitoConFoto === ambito.chiave" class="anteprima">
                    <img :src="anteprima" alt="Foto scelta" />
                    <button type="button" class="btn btn-light btn-sm" @click="togliFoto">Togli la foto</button>
                </div>
            </form>

            <p v-if="!aperte(ambito.chiave).length" class="muted vuoto">
                Niente da fare {{ ambito.chiave === 'cantiere' ? 'in cantiere' : 'in studio' }} al momento.
            </p>

            <template v-else>
                <!-- L'ordinamento sta sopra l'elenco che riordina, non in cima
                     alla pagina: gli elenchi sono due e rispondono a domande
                     diverse, e un comando solo per tutti e due li legherebbe. -->
                <div class="ordinamento">
                    <label :for="`ordine-${ambito.chiave}`" class="muted">Ordina per</label>
                    <select :id="`ordine-${ambito.chiave}`" v-model="ordine[ambito.chiave]">
                        <option v-for="o in ambito.ordini" :key="o" :value="o">{{ ORDINI[o] }}</option>
                    </select>
                </div>

                <ul class="voci">
                    <VoceDaFare
                        v-for="v in aperte(ambito.chiave)"
                        :key="v.id"
                        :voce="v"
                        :cantiere-id="cantiereId"
                        :etichette="etichette"
                        :utenti="utenti"
                        @commuta="commuta"
                        @elimina="elimina"
                        @aggiornata="aggiorna"
                    />
                </ul>
            </template>
        </div>

        <!-- In attesa di riscontro: fuori dalle priorità, ma sotto gli occhi.
             La palla è a qualcun altro, e l'unica cosa che si può fare è
             sollecitare — per quello serve sapere da quanto. -->
        <div v-if="inAttesa.length" class="card">
            <h3 style="margin-top:0;">In attesa di riscontro <span class="muted">({{ inAttesa.length }})</span></h3>
            <p class="muted" style="margin-top:0;">
                Aspettano una risposta: un preventivo, una mail, un ufficio. Non contano
                fra le priorità finché non torna il riscontro.
            </p>

            <ul class="voci">
                <VoceDaFare
                    v-for="v in inAttesa"
                    :key="v.id"
                    :voce="v"
                    :cantiere-id="cantiereId"
                    :etichette="etichette"
                    :utenti="utenti"
                    @commuta="commuta"
                    @elimina="elimina"
                    @aggiornata="aggiorna"
                />
            </ul>
        </div>

        <!-- Le rinviate: chiuse di default, perché il senso è non averle
             davanti. Si aprono per correggere una data sbagliata. -->
        <details v-if="nascoste.length" class="card rinviate">
            <summary>
                Rinviate a una data <span class="muted">({{ nascoste.length }})</span>
            </summary>
            <p class="muted">
                Tornano da sole nell'elenco il giorno scelto, nello stato in cui erano.
            </p>

            <ul class="voci">
                <VoceDaFare
                    v-for="v in nascoste"
                    :key="v.id"
                    :voce="v"
                    :cantiere-id="cantiereId"
                    :etichette="etichette"
                    :utenti="utenti"
                    @commuta="commuta"
                    @elimina="elimina"
                    @aggiornata="aggiorna"
                />
            </ul>
        </details>

        <!-- Le fatte insieme, dei due ambiti: chiuse, ma non sparite. -->
        <div v-if="fatte.length" class="card">
            <h3 style="margin-top:0;">Fatte</h3>

            <ul class="voci fatte">
                <VoceDaFare
                    v-for="v in fatte"
                    :key="v.id"
                    :voce="v"
                    :cantiere-id="cantiereId"
                    :etichette="etichette"
                    :utenti="utenti"
                    @commuta="commuta"
                    @elimina="elimina"
                    @aggiornata="aggiorna"
                />
            </ul>
        </div>
    </div>
</template>

<style scoped>
/* Le rinviate stanno chiuse: averle davanti sarebbe il contrario del loro
   senso, ma devono potersi aprire per correggere una data. */
.rinviate > summary { cursor: pointer; font-weight: 600; }
.rinviate > summary::marker { color: #97a1ab; }

.nuova { margin-bottom: 14px; }
.nuova > input { width: 100%; }

.strumenti { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }

/* L'input vero resta nascosto ma raggiungibile: il pulsante è la sua <label>,
   che funziona anche da tastiera senza JavaScript di mezzo. */
.nascosto {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    pointer-events: none;
}

.come-pulsante { cursor: pointer; display: inline-flex; align-items: center; }

.descrizione { margin-top: 8px; }
.descrizione textarea { width: 100%; resize: vertical; }

.incarico { display: flex; align-items: center; gap: 8px; margin-top: 8px; flex-wrap: wrap; }
.incarico select { width: auto; min-width: 180px; }

.ordinamento {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 0;
    border-top: 1px solid var(--border);
}

.ordinamento select { width: auto; padding: 3px 6px; font-size: 12.5px; }

.etichette-scelta { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }

.etichetta {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 10px;
    border: 0;
    border-radius: 999px;
    color: #fff;
    font-size: .78rem;
    font-weight: 600;
    cursor: pointer;
}

/* Le non scelte restano leggibili ma spente: si vede subito quali sono
   attive senza doverle confrontare a due a due. */
.etichetta.spenta { opacity: .38; }

.anteprima { display: flex; align-items: flex-start; gap: 10px; margin-top: 10px; }

.anteprima img {
    width: 96px;
    height: 96px;
    object-fit: cover;
    border-radius: 8px;
    border: 1px solid var(--border);
}

.voci { list-style: none; margin: 0; padding: 0; }
.fatte :deep(.testo) { text-decoration: line-through; color: #8b95a1; }
.vuoto { padding: 10px 0; }
</style>
