<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { formatData } from '../lib/format';
import StatoDot from '../components/StatoDot.vue';
import LegendaStati from '../components/LegendaStati.vue';
import { conteggioStato } from '../lib/statiDocumento';
import TestoConLink from '../components/TestoConLink.vue';
import NomeAnagrafica from '../components/NomeAnagrafica.vue';
import SceltaCantieri from '../components/SceltaCantieri.vue';
import { useCosePersonali, confrontaPersonali, oggiLocale, messaggioErrore } from '../lib/cosePersonali';
import InterruttoreCaldav from '../components/InterruttoreCaldav.vue';

/**
 * La pagina che risponde a «cosa devo fare adesso».
 *
 * Non è il riepilogo di un cantiere né di un modulo: è quello di una persona,
 * attraverso tutti i cantieri che vede. Le altre pagine sono organizzate per
 * oggetto e vanno benissimo quando si sa già dove andare; questa serve per il
 * momento in cui non lo si sa, che è quasi sempre il primo della giornata.
 *
 * Ci finisce solo roba **con una scadenza addosso**. Un numero che non chiede
 * un'azione occupa spazio e insegna a non guardare la pagina.
 */
const auth = useAuthStore();

const dati = ref(null);
const caricando = ref(true);

// --- Le mie cose da fare personali -------------------------------------

/**
 * Le personali e le attività degli elenchi collegati, se si ha il modulo.
 * Arrivano per conto loro, dopo la pagina: Nextcloud può essere lento, e il
 * resto della dashboard non lo aspetta.
 *
 * Come per le cose da fare in studio, aperte ci sono solo quelle che chiedono
 * qualcosa adesso — scadute, in scadenza entro una settimana, o a priorità
 * alta — e le altre stanno sotto un'apertura. Si spuntano da qui: è il gesto
 * che si fa più spesso, e su Nextcloud arriva subito.
 */
const conPersonali = auth.hasModule('cose_personali');
const personali = useCosePersonali('dashboard');
const erroreSpunta = ref('');
const inSettimana = (() => {
    const d = new Date();
    d.setDate(d.getDate() + 7);

    return d.toLocaleDateString('sv-SE');
})();
const oggi = oggiLocale();

/** Le aperte, più quelle spuntate adesso: restano barrate per poter tornare indietro. */
const spuntateQui = ref(new Set());
const personaliAperte = computed(() => personali.voci.value
    .filter((v) => !v.fatta || spuntateQui.value.has(v.chiave))
    .sort(confrontaPersonali));

/** Chi aspetta un riscontro non è da fare adesso: sta fra le altre, come in studio. */
function urgentePersonale(v) {
    if (v.colonna === 'in_attesa') return false;

    return v.priorita === 'alta' || (v.scadenza && v.scadenza.slice(0, 10) <= inSettimana);
}

const personaliUrgenti = computed(() => personaliAperte.value.filter(urgentePersonale));
const personaliAltre = computed(() => personaliAperte.value.filter((v) => !urgentePersonale(v)));

function scadenzaPersonale(v) {
    if (!v.scadenza) return '';
    const giorno = v.scadenza.slice(0, 10);
    const ora = v.scadenza.length > 10 ? ` alle ${v.scadenza.slice(11, 16)}` : '';
    if (giorno < oggi) return `scaduta il ${formatData(giorno)}${ora}`;
    if (giorno === oggi) return `scade oggi${ora}`;

    return `scade il ${formatData(giorno)}${ora}`;
}

function pallinoPersonale(v) {
    if (v.scadenza && v.scadenza.slice(0, 10) <= oggi) return 'rosso';

    return { alta: 'rosso', media: 'arancione' }[v.priorita] ?? 'grigio';
}

async function spuntaPersonale(v) {
    spuntateQui.value = new Set([...spuntateQui.value, v.chiave]);
    erroreSpunta.value = '';

    try {
        await personali.spunta(v);
    } catch (e) {
        erroreSpunta.value = messaggioErrore(e, 'Non riesco a segnarla.');
    }
}

async function carica() {
    dati.value = (await api.get('/mia-dashboard')).data;
}

onMounted(async () => {
    if (conPersonali) personali.carica();

    try {
        await carica();
    } finally {
        caricando.value = false;
    }
});


const mostraRitardi = computed(() => dati.value?.preferenze?.mostra_lavorazioni_in_ritardo !== false);

/**
 * Accende e spegne i cantieri sulla dashboard.
 *
 * Gli interruttori cambiano subito e la pagina si ricarica dopo: aspettare il
 * giro completo per vederli muoversi fa premere due volte, e la seconda
 * pressione rimette le cose com'erano.
 *
 * Si mandano gli **spenti** perché è così che il server li conserva: un
 * cantiere condiviso domani si accende da solo invece di restare invisibile.
 */
async function cambiaCantieri(spenti) {
    (dati.value?.elenco_cantieri ?? []).forEach((c) => { c.acceso = !spenti.includes(c.id); });

    await salvaCantieriSpenti(spenti);
}

async function salvaCantieriSpenti(spenti) {
    await api.put('/profilo/preferenze', { cantieri_spenti: spenti });
    await carica();
}

/**
 * La preferenza si salva sull'utente e vale su ogni dispositivo.
 *
 * Ricarica invece di nascondere lato client: spegnendola il server non fa
 * nemmeno la query, e riaccendendola le righe devono esserci davvero.
 */
async function commutaRitardi(evento) {
    const valore = evento.target.checked;

    await api.put('/profilo/preferenze', { mostra_lavorazioni_in_ritardo: valore });
    await carica();
}

const saluto = computed(() => {
    const ora = new Date().getHours();

    if (ora < 13) return 'Buongiorno';

    return ora < 18 ? 'Buon pomeriggio' : 'Buonasera';
});

/** Quanto manca, a parole: è più leggibile di una data quando è vicina. */
function fraQuanto(giorni) {
    if (giorni === 0) return 'oggi';
    if (giorni === 1) return 'domani';
    if (giorni === -1) return 'ieri';

    return giorni > 0 ? `fra ${giorni} giorni` : `${Math.abs(giorni)} giorni fa`;
}

/** «lun», «mar»… con l'iniziale maiuscola. */
function nomeGiorno(iso) {
    const nome = new Date(`${iso}T00:00:00`).toLocaleDateString('it-IT', { weekday: 'short' });

    return nome.charAt(0).toUpperCase() + nome.slice(1).replace('.', '');
}

/** Il numero del giorno, col mese solo quando cambia mese a metà settimana. */
function numeroGiorno(iso) {
    const data = new Date(`${iso}T00:00:00`);

    return data.getDate() === 1
        ? data.toLocaleDateString('it-IT', { day: 'numeric', month: 'short' })
        : String(data.getDate());
}

/** Da quanto una voce aspetta un riscontro: giorni finché contano, poi mesi. */
function daQuanto(iso) {
    if (!iso) return '';

    const giorni = Math.floor((Date.now() - new Date(iso)) / 86_400_000);

    if (giorni <= 0) return 'da oggi';
    if (giorni === 1) return 'da ieri';
    if (giorni < 30) return `da ${giorni} giorni`;

    const mesi = Math.round(giorni / 30.44);

    return mesi === 1 ? 'da un mese' : `da ${mesi} mesi`;
}

/** I crediti come si scrivono: «8», «2,5». */
function crediti(x) {
    return Number(x).toLocaleString('it-IT', { maximumFractionDigits: 1 });
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '';
}

/**
 * I documenti da sistemare, per cantiere e poi per impresa.
 *
 * Una riga per documento ripeteva tre volte lo stesso cantiere e due volte la
 * stessa impresa, e con date che qui non servono: da qui si decide **dove
 * andare**, e il dettaglio — quando è scaduto, da quanto — sta nella scheda
 * sicurezza del cantiere, che è un clic più in là. Così ogni cantiere ha un
 * solo «Apri» e ogni impresa una riga sola, con i documenti divisi per stato.
 *
 * Le imprese dal peggio al meglio, come la legenda: prima chi ha qualcosa che
 * manca, poi chi ha qualcosa di scaduto, poi chi l'ha solo in scadenza.
 */
const documentiPerCantiere = computed(() => {
    const d = dati.value?.documenti;
    if (!d) return [];

    const cantieri = new Map();

    function voce(cantiereId, cantiere, tipo, id, nome) {
        if (!cantieri.has(cantiereId)) {
            cantieri.set(cantiereId, { id: cantiereId, nome: cantiere, entita: new Map() });
        }
        const entita = cantieri.get(cantiereId).entita;
        // I documenti del cantiere stesso non hanno un'anagrafica: stanno in una
        // riga loro, a nome del cantiere.
        const chiave = tipo ? `${tipo}${id}` : 'cantiere';
        if (!entita.has(chiave)) {
            entita.set(chiave, {
                chiave, tipo, id, nome: tipo ? nome : 'Documenti del cantiere',
                mancante: [], scaduto: [], in_scadenza: [],
            });
        }

        return entita.get(chiave);
    }

    for (const m of d.mancanti) {
        voce(m.cantiere_id, m.cantiere, m.tipo, m.di_id, m.di).mancante.push(...m.documenti);
    }
    for (const [stato, elenco] of [['scaduto', d.scaduti], ['in_scadenza', d.in_scadenza]]) {
        for (const doc of elenco) {
            voce(doc.cantiere_id, doc.cantiere, doc.di_tipo, doc.di_id, doc.di)[stato].push(doc.titolo);
        }
    }

    const gravita = (e) => (e.mancante.length ? 0 : e.scaduto.length ? 1 : 2);

    return [...cantieri.values()]
        .sort((a, b) => (a.nome ?? '').localeCompare(b.nome ?? '', 'it'))
        .map((c) => ({
            ...c,
            entita: [...c.entita.values()].sort((a, b) => gravita(a) - gravita(b)
                || (a.nome ?? '').localeCompare(b.nome ?? '', 'it')),
        }));
});

/** Se non c'è proprio niente da segnalare, la pagina lo dice invece di restare vuota. */
const tuttoAPosto = computed(() => {
    const d = dati.value;
    if (!d) return false;

    return !(d.documenti?.scaduti.length || d.documenti?.in_scadenza.length || d.documenti?.mancanti.length)
        && !d.da_fare.studio.length
        // Anche quelle non urgenti: sono poche righe più giù, e dire «tutto a
        // posto» sopra un numero diverso da zero sarebbe una smentita.
        && !d.da_fare.studio_medie.length
        && !d.da_fare.studio_basse.length
        && !d.da_fare.studio_attesa.length
        && !d.da_fare.cantiere_totale
        && !d.promemoria.length
        && !d.lavorazioni?.in_ritardo.length
        && !d.da_programmare?.length
        && !d.aggiornamento
        && !personaliAperte.value.length;
});
</script>

<template>
    <div>
        <h1>Dashboard</h1>
        <p class="subtitle" style="margin-top:0;">
            {{ saluto }}, {{ auth.user?.name }}. Quello che riguarda te, su tutti i
            cantieri che segui.
        </p>

        <!-- L'interruttore sta qui e non nelle impostazioni: si decide guardando
             la pagina, ed è lì che ci si accorge che quelle righe sono di troppo
             (o che mancano). La scelta resta salvata sull'utente. -->
        <label v-if="dati && dati.lavorazioni" class="opzione">
            <input type="checkbox" :checked="mostraRitardi" @change="commutaRitardi" />
            <span>
                Mostra le lavorazioni passate e non terminate
                <small class="muted">
                    Su piani lunghi diventano una coda che si conosce a memoria e
                    copre quello che sta per succedere.
                </small>
            </span>
        </label>

        <!-- Un interruttore per cantiere. Sta qui, in cima e sempre visibile,
             perché è guardando la pagina che ci si accorge che quel cantiere
             fermo da tre mesi sta coprendo gli altri. Compare da due cantieri
             in su: con uno solo, spegnerlo vorrebbe dire svuotare la pagina. -->
        <!-- Spento vuol dire assente da tutta la pagina, non da un riquadro:
             vedi MiaDashboardController. -->
        <SceltaCantieri
            v-if="dati && dati.elenco_cantieri && dati.elenco_cantieri.length > 1"
            class="filtro-cantieri"
            :cantieri="dati.elenco_cantieri"
            dove="in dashboard"
            @cambia="cambiaCantieri"
        />

        <div v-if="caricando" class="empty">Caricamento…</div>

        <template v-else-if="dati">
            <p v-if="tuttoAPosto" class="card tutto-a-posto">
                Non c'è niente in scadenza né in sospeso.
                <span class="muted">Buon lavoro.</span>
            </p>

            <div class="riquadri">
                <!-- Documenti scaduti: la cosa che blocca un cantiere -->
                <section v-if="dati.documenti && (dati.documenti.scaduti.length || dati.documenti.in_scadenza.length || dati.documenti.mancanti.length)"
                         class="card">
                    <h2>
                        Documenti
                        <span v-if="dati.documenti.mancanti_totale" class="badge badge-rosso">
                            {{ conteggioStato(dati.documenti.mancanti_totale, 'mancante') }}
                        </span>
                        <span v-if="dati.documenti.scaduti.length" class="badge badge-rosso">
                            {{ conteggioStato(dati.documenti.scaduti.length, 'scaduto') }}
                        </span>
                        <span v-if="dati.documenti.in_scadenza.length" class="badge badge-arancione">
                            {{ conteggioStato(dati.documenti.in_scadenza.length, 'in_scadenza') }}
                        </span>
                    </h2>

                    <!-- Solo i cantieri che si coordinano: le scadenze sono il
                         lavoro del CSP e del CSE, e al direttore lavori con lo
                         stesso cantiere condiviso non chiedono niente. -->
                    <p class="muted spiega">Sui cantieri di cui sei CSP o CSE.</p>

                    <div v-for="c in documentiPerCantiere" :key="c.id" class="doc-cantiere">
                        <div class="doc-cantiere-testa">
                            <strong>{{ c.nome }}</strong>
                            <router-link class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: c.id }, query: { scheda: 'sicurezza' } }">
                                Apri
                            </router-link>
                        </div>
                        <ul class="doc-entita">
                            <li v-for="e in c.entita" :key="e.chiave">
                                <span class="doc-nome">
                                    <NomeAnagrafica v-if="e.tipo" :tipo="e.tipo" :id="e.id" :nome="e.nome" />
                                    <template v-else>{{ e.nome }}</template>
                                </span>
                                <template v-for="stato in ['mancante', 'scaduto', 'in_scadenza']" :key="stato">
                                    <span v-if="e[stato].length" class="doc-stato">
                                        <StatoDot :stato="stato" />
                                        {{ e[stato].join(', ') }}
                                    </span>
                                </template>
                            </li>
                        </ul>
                    </div>
                    <p v-if="dati.documenti.mancanti_entita > dati.documenti.mancanti.length" class="muted altre-doc">
                        {{ dati.documenti.mancanti_entita - dati.documenti.mancanti.length === 1
                            ? 'C\'è 1 altra impresa o artigiano'
                            : `Ci sono altre ${dati.documenti.mancanti_entita - dati.documenti.mancanti.length} imprese o artigiani` }}
                        con documenti mancanti: si vedono nella scheda sicurezza dei cantieri.
                    </p>

                    <LegendaStati :stati="['mancante', 'scaduto', 'in_scadenza'].filter((s) => s !== 'mancante' || dati.documenti.mancanti.length)" />
                </section>

                <!-- I crediti di aggiornamento: arriva solo quando c'è da
                     muoversi — sotto quota, o una scadenza entro sei mesi. -->
                <section v-if="dati.aggiornamento" class="card">
                    <h2>
                        Aggiornamento CSP/CSE
                        <span v-if="!dati.aggiornamento.in_regola" class="badge badge-rosso">sotto quota</span>
                        <span v-else class="badge badge-arancione">
                            servono {{ crediti(dati.aggiornamento.prossima.mancano) }} crediti
                        </span>
                    </h2>

                    <ul class="elenco">
                        <li>
                            <span class="pallino" :class="dati.aggiornamento.in_regola ? 'arancione' : 'rosso'"></span>
                            <div class="corpo">
                                <template v-if="!dati.aggiornamento.in_regola">
                                    <strong>
                                        {{ crediti(dati.aggiornamento.saldo) }} crediti validi su {{ dati.aggiornamento.quota }}
                                    </strong>
                                    <small class="muted">
                                        Sotto quota dal {{ formatData(dati.aggiornamento.sotto_dal) }}:
                                        ne mancano {{ crediti(dati.aggiornamento.mancano) }}.
                                    </small>
                                </template>
                                <template v-else>
                                    <strong>
                                        Il {{ formatData(dati.aggiornamento.prossima.data) }} scendi a
                                        {{ crediti(dati.aggiornamento.prossima.saldo_dopo) }} crediti
                                    </strong>
                                    <small class="muted">
                                        Scadono {{ dati.aggiornamento.prossima.corsi.map((c) => c.titolo).join(', ') }}
                                        · {{ fraQuanto(dati.aggiornamento.prossima.giorni) }}
                                    </small>
                                </template>
                            </div>
                            <router-link class="btn btn-light btn-sm" :to="{ name: 'aggiornamento' }">Apri</router-link>
                        </li>
                    </ul>
                </section>

                <!-- Da fare in studio: le cose che si fanno da qui -->
                <section v-if="dati.da_fare.studio.length || dati.da_fare.studio_medie.length || dati.da_fare.studio_basse.length || dati.da_fare.studio_attesa.length || dati.da_fare.cantiere_totale" class="card">
                    <h2>
                        Da fare in studio
                        <span v-if="dati.da_fare.studio_totale" class="badge badge-rosso">
                            {{ dati.da_fare.studio_totale }}
                        </span>
                    </h2>

                    <!-- Ci sono tutte, ma aperte solo le urgenti: la pagina
                         risponde a «cosa faccio adesso», e un elenco intero
                         spiegato per esteso risponderebbe a un'altra domanda
                         coprendo la prima. Le altre restano a un clic, che è
                         meno del giro dalla scheda del cantiere. -->
                    <p class="muted spiega">
                        Tutte le voci aperte, su tutti i cantieri accesi. Quelle a
                        priorità alta sono qui sotto; le altre si aprono.
                    </p>

                    <ul v-if="dati.da_fare.studio.length" class="elenco">
                        <li v-for="c in dati.da_fare.studio" :key="c.id">
                            <span class="pallino rosso"></span>
                            <div class="corpo">
                                <strong>
                                    <TestoConLink :testo="c.testo" />
                                    <span v-for="e in c.etichette" :key="e.id"
                                          class="etichetta" :style="{ background: e.colore }">
                                        <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                                    </span>
                                </strong>
                                <small class="muted">
                                    {{ c.cantiere }} · {{ c.autore }}
                                    <template v-if="c.incaricato"> · 👤 {{ c.incaricato }}</template>
                                </small>
                            </div>
                            <router-link class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: c.cantiere_id }, query: { scheda: 'da-fare' } }">
                                Apri
                            </router-link>
                        </li>
                    </ul>
                    <p v-else class="muted" style="margin:0;">Niente di urgente da fare in studio.</p>

                    <!-- Le medie ci sono, ma ripiegate: chiuso è un elenco in
                         più che non toglie spazio a quelle urgenti, aperto
                         risparmia il giro dalla scheda del cantiere per sapere
                         di cosa parlavano. Chiuso di default, e non ricordato:
                         la pagina deve riaprirsi sempre com'è pensata. -->
                    <details v-if="dati.da_fare.studio_medie.length" class="medie">
                        <summary>
                            <!-- Il triangolino di sistema sparisce appena il
                                 riepilogo diventa flex: senza una freccia
                                 disegnata a mano, la riga sembra un titolo e
                                 nessuno prova ad aprirla. -->
                            <span class="freccia" aria-hidden="true">▸</span>
                            Anche a priorità media
                            <span class="badge badge-arancione">{{ dati.da_fare.studio_medie_totale }}</span>
                        </summary>

                        <ul class="elenco">
                            <li v-for="c in dati.da_fare.studio_medie" :key="c.id">
                                <span class="pallino arancione"></span>
                                <div class="corpo">
                                    <strong>
                                        <TestoConLink :testo="c.testo" />
                                        <span v-for="e in c.etichette" :key="e.id"
                                              class="etichetta" :style="{ background: e.colore }">
                                            <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                                        </span>
                                    </strong>
                                    <small class="muted">
                                        {{ c.cantiere }} · {{ c.autore }}
                                        <template v-if="c.incaricato"> · 👤 {{ c.incaricato }}</template>
                                    </small>
                                </div>
                                <router-link class="btn btn-light btn-sm"
                                             :to="{ name: 'cantiere', params: { id: c.cantiere_id }, query: { scheda: 'da-fare' } }">
                                    Apri
                                </router-link>
                            </li>
                            <li v-if="dati.da_fare.studio_medie_totale > dati.da_fare.studio_medie.length" class="muted altre">
                                Ce ne sono altre {{ dati.da_fare.studio_medie_totale - dati.da_fare.studio_medie.length }}:
                                si leggono dalla scheda «Da fare» del cantiere.
                            </li>
                        </ul>
                    </details>

                    <!-- Le basse come le medie: ripiegate, non riassunte in un
                         numero. Un conteggio diceva che c'erano senza dire cosa
                         erano, e per saperlo bisognava aprire la scheda del
                         cantiere — che è proprio il giro che questa pagina
                         esiste per risparmiare. -->
                    <details v-if="dati.da_fare.studio_basse.length" class="medie">
                        <summary>
                            <span class="freccia" aria-hidden="true">▸</span>
                            Anche a priorità bassa
                            <span class="badge badge-grigio">{{ dati.da_fare.studio_basse_totale }}</span>
                        </summary>

                        <ul class="elenco">
                            <li v-for="c in dati.da_fare.studio_basse" :key="c.id">
                                <span class="pallino grigio"></span>
                                <div class="corpo">
                                    <strong>
                                        <TestoConLink :testo="c.testo" />
                                        <span v-for="e in c.etichette" :key="e.id"
                                              class="etichetta" :style="{ background: e.colore }">
                                            <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                                        </span>
                                    </strong>
                                    <small class="muted">
                                        {{ c.cantiere }} · {{ c.autore }}
                                        <template v-if="c.incaricato"> · 👤 {{ c.incaricato }}</template>
                                    </small>
                                </div>
                                <router-link class="btn btn-light btn-sm"
                                             :to="{ name: 'cantiere', params: { id: c.cantiere_id }, query: { scheda: 'da-fare' } }">
                                    Apri
                                </router-link>
                            </li>
                            <!-- Oltre il tetto del riquadro: dire quante ne
                                 restano evita di credere che siano finite. -->
                            <li v-if="dati.da_fare.studio_basse_totale > dati.da_fare.studio_basse.length" class="muted altre">
                                Ce ne sono altre {{ dati.da_fare.studio_basse_totale - dati.da_fare.studio_basse.length }}:
                                si leggono dalla scheda «Da fare» del cantiere.
                            </li>
                        </ul>
                    </details>

                    <!-- In attesa di riscontro: fuori dalle priorità perché non
                         c'è niente da fare finché non risponde qualcuno, ma in
                         pagina perché «da quanto aspetta» è la cosa che fa
                         prendere il telefono. -->
                    <details v-if="dati.da_fare.studio_attesa.length" class="medie">
                        <summary>
                            <span class="freccia" aria-hidden="true">▸</span>
                            In attesa di riscontro
                            <span class="badge badge-grigio">{{ dati.da_fare.studio_attesa_totale }}</span>
                        </summary>

                        <ul class="elenco">
                            <li v-for="c in dati.da_fare.studio_attesa" :key="c.id">
                                <span class="pallino grigio"></span>
                                <div class="corpo">
                                    <strong>
                                        <TestoConLink :testo="c.testo" />
                                        <span v-for="e in c.etichette" :key="e.id"
                                              class="etichetta" :style="{ background: e.colore }">
                                            <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                                        </span>
                                    </strong>
                                    <small class="muted">
                                        {{ c.cantiere }} · in attesa {{ daQuanto(c.in_attesa_dal) }}
                                        <template v-if="c.incaricato"> · 👤 {{ c.incaricato }}</template>
                                    </small>
                                </div>
                                <router-link class="btn btn-light btn-sm"
                                             :to="{ name: 'cantiere', params: { id: c.cantiere_id }, query: { scheda: 'da-fare' } }">
                                    Apri
                                </router-link>
                            </li>
                            <li v-if="dati.da_fare.studio_attesa_totale > dati.da_fare.studio_attesa.length" class="muted altre">
                                Ce ne sono altre {{ dati.da_fare.studio_attesa_totale - dati.da_fare.studio_attesa.length }}:
                                si leggono dalla scheda «Da fare» del cantiere.
                            </li>
                        </ul>
                    </details>

                    <!-- Quelle di cantiere si leggono sul posto: da qui basta
                         sapere quante e dove. -->
                    <p v-if="dati.da_fare.cantiere_totale" class="muted in-cantiere">
                        In cantiere ci sono <strong>{{ dati.da_fare.cantiere_totale }}</strong>
                        {{ dati.da_fare.cantiere_totale === 1 ? 'cosa' : 'cose' }} da controllare:
                        <template v-for="(c, i) in dati.da_fare.cantiere_per_cantiere" :key="c.cantiere_id">
                            <router-link :to="{ name: 'cantiere', params: { id: c.cantiere_id }, query: { scheda: 'da-fare' } }">
                                {{ c.cantiere }} ({{ c.quante }})
                            </router-link><template v-if="i < dati.da_fare.cantiere_per_cantiere.length - 1">, </template>
                        </template>
                    </p>

                    <!-- Quelle di cantiere che aspettano un riscontro si contano
                         a parte: il numero sopra deve dire quante cose si
                         possono davvero fare andando là. -->
                    <p v-if="dati.da_fare.cantiere_attesa" class="muted in-cantiere">
                        <!-- «Altre» solo se sopra c'è davvero un elenco a cui
                             riferirsi: quando le altre sono zero, questa riga è
                             la prima che parla di cantiere e deve dirlo. -->
                        <template v-if="dati.da_fare.cantiere_totale">
                            {{ dati.da_fare.cantiere_attesa === 1
                                ? 'Un\'altra aspetta'
                                : `Altre ${dati.da_fare.cantiere_attesa} aspettano` }}
                            un riscontro.
                        </template>
                        <template v-else>
                            In cantiere {{ dati.da_fare.cantiere_attesa === 1
                                ? 'c\'è una cosa che aspetta'
                                : `ci sono ${dati.da_fare.cantiere_attesa} cose che aspettano` }}
                            un riscontro.
                        </template>
                    </p>
                </section>

                <!-- Le mie cose da fare personali, e quelle di Nextcloud. -->
                <!-- Resta anche vuoto se ci sono elenchi collegati: è lì l'interruttore
                     per riaccenderli. -->
                <section v-if="conPersonali && (personaliAperte.length || personali.liste.value.length)" class="card">
                    <h2>
                        Le mie cose da fare
                        <span v-if="personaliUrgenti.length" class="badge badge-rosso">{{ personaliUrgenti.length }}</span>
                        <router-link class="btn btn-light btn-sm tutte-personali" :to="{ name: 'mie-cose-da-fare' }">Tutte</router-link>
                    </h2>
                    <p class="muted spiega">
                        Fuori dai cantieri. Qui sotto le scadute, quelle in scadenza
                        entro una settimana e quelle a priorità alta; le altre si aprono.
                    </p>

                    <InterruttoreCaldav v-if="personali.liste.value.length" class="interruttore"
                                        :accese="personali.caldavAccese.value" @cambia="personali.commutaCaldav" />

                    <p v-if="erroreSpunta" class="error">{{ erroreSpunta }}</p>

                    <ul v-if="personaliUrgenti.length" class="elenco">
                        <li v-for="v in personaliUrgenti" :key="v.chiave" :class="{ fatta: v.fatta }">
                            <input type="checkbox" class="spunta" :checked="v.fatta" :disabled="v.ricorrente"
                                   :title="v.ricorrente ? 'Si ripete: segnala fatta da Nextcloud' : (v.fatta ? 'Riapri' : 'Fatta')"
                                   @change="spuntaPersonale(v)" />
                            <div class="corpo">
                                <strong><TestoConLink :testo="v.titolo" /></strong>
                                <small class="muted">
                                    <span v-if="v.colore" class="pallino-lista" :style="{ background: v.colore }"></span>{{ v.fonte }}
                                    <template v-if="v.scadenza"> · <span :class="{ scaduta: v.scadenza.slice(0, 10) <= oggi && !v.fatta }">{{ scadenzaPersonale(v) }}</span></template>
                                </small>
                            </div>
                            <span class="pallino" :class="pallinoPersonale(v)"></span>
                        </li>
                    </ul>
                    <p v-else class="muted" style="margin:0;">Niente in scadenza questa settimana.</p>

                    <details v-if="personaliAltre.length" class="medie">
                        <summary>
                            <span class="freccia" aria-hidden="true">▸</span>
                            Le altre
                            <span class="badge badge-grigio">{{ personaliAltre.length }}</span>
                        </summary>
                        <ul class="elenco">
                            <li v-for="v in personaliAltre" :key="v.chiave" :class="{ fatta: v.fatta }">
                                <input type="checkbox" class="spunta" :checked="v.fatta" :disabled="v.ricorrente"
                                       :title="v.ricorrente ? 'Si ripete: segnala fatta da Nextcloud' : (v.fatta ? 'Riapri' : 'Fatta')"
                                       @change="spuntaPersonale(v)" />
                                <div class="corpo">
                                    <strong><TestoConLink :testo="v.titolo" /></strong>
                                    <small class="muted">
                                        <span v-if="v.colore" class="pallino-lista" :style="{ background: v.colore }"></span>{{ v.fonte }}
                                        <template v-if="v.scadenza"> · {{ scadenzaPersonale(v) }}</template>
                                    </small>
                                </div>
                                <span class="pallino" :class="pallinoPersonale(v)"></span>
                            </li>
                        </ul>
                    </details>

                    <p v-for="e in personali.errori.value" :key="e.fonte" class="muted errore-lista">{{ e.fonte }}: {{ e.errore }}</p>
                </section>

                <!-- Le lavorazioni che aspettano una decisione. Non sono un
                     ritardo: sono ferme perché manca qualcosa, e finché
                     restano dentro al diagramma nessuno se le ricorda. -->
                <section v-if="dati.da_programmare?.length" class="card">
                    <h2>
                        Da programmare
                        <span class="badge badge-arancione">{{ dati.da_programmare.length }}</span>
                    </h2>
                    <p class="muted spiega">
                        Lavorazioni in attesa di una decisione: un preventivo, una pratica,
                        una scelta del committente.
                    </p>

                    <ul class="elenco">
                        <li v-for="l in dati.da_programmare" :key="`p${l.id}`">
                            <span class="pallino arancione"></span>
                            <div class="corpo">
                                <strong>{{ l.nome }}</strong>
                                <small class="muted">
                                    {{ l.cantiere }}<template v-if="l.gantt"> · {{ l.gantt }}</template>
                                    <template v-if="l.data_inizio">
                                        · date provvisorie: {{ formatData(l.data_inizio) }} — {{ formatData(l.data_fine) }}
                                    </template>
                                    <template v-else> · senza date</template>
                                </small>
                            </div>
                            <router-link class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: l.cantiere_id }, query: { scheda: 'pianificazione' } }">
                                Apri
                            </router-link>
                        </li>
                    </ul>
                </section>

                <!-- Prossime notifiche -->
                <section v-if="dati.promemoria.length" class="card">
                    <h2>Prossime notifiche</h2>

                    <ul class="elenco">
                        <li v-for="p in dati.promemoria" :key="p.id">
                            <span class="pallino blu"></span>
                            <div class="corpo">
                                <strong>{{ p.lavorazione ?? 'Promemoria' }}</strong>
                                <small class="muted">
                                    {{ quando(p.notifica_il) }}<template v-if="p.cantiere"> · {{ p.cantiere }}</template>
                                    <template v-if="p.nota"> · {{ p.nota }}</template>
                                </small>
                            </div>
                            <router-link v-if="p.cantiere_id" class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: p.cantiere_id }, query: { scheda: 'pianificazione' } }">
                                Apri
                            </router-link>
                        </li>
                    </ul>
                </section>

                <!-- Lavorazioni: in ritardo e in partenza -->
                <section v-if="dati.lavorazioni && dati.lavorazioni.in_ritardo.length" class="card">
                    <h2>
                        Lavorazioni
                        <span v-if="dati.lavorazioni.in_ritardo.length" class="badge badge-rosso">
                            {{ dati.lavorazioni.in_ritardo.length }} in ritardo
                        </span>
                    </h2>

                    <ul class="elenco">
                        <li v-for="l in dati.lavorazioni.in_ritardo" :key="`r${l.id}`">
                            <span class="pallino rosso"></span>
                            <div class="corpo">
                                <strong>{{ l.milestone ? '◆ ' : '' }}{{ l.nome }}</strong>
                                <small class="muted">
                                    {{ l.cantiere }} · doveva finire {{ fraQuanto(l.giorni) }}
                                    <template v-if="l.avanzamento"> · al {{ l.avanzamento }}%</template>
                                </small>
                            </div>
                            <router-link class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: l.cantiere_id }, query: { scheda: 'pianificazione' } }">
                                Apri
                            </router-link>
                        </li>

                    </ul>
                </section>
            </div>

            <!-- La settimana, a tutta larghezza e sotto i riquadri: è l'unica
                 cosa qui che non segnala un problema ma fa vedere un periodo, e
                 vuole spazio orizzontale per farlo. -->
            <section v-if="dati.settimana" class="card settimana">
                <h2>
                    Prossimi 7 giorni
                    <span v-if="dati.settimana.totale" class="badge badge-grigio">
                        {{ dati.settimana.totale }}
                        {{ dati.settimana.totale === 1 ? 'lavorazione' : 'lavorazioni' }}
                    </span>
                </h2>

                <p class="muted" style="margin:-6px 0 12px;">
                    Tutte le lavorazioni in corso sui tuoi cantieri. Una lavorazione
                    compare in ogni giorno che occupa, non solo il primo.
                </p>

                <div class="giorni">
                    <div
                        v-for="g in dati.settimana.giorni"
                        :key="g.data"
                        class="giorno"
                        :class="{ oggi: g.oggi, festivo: g.festivo }"
                    >
                        <div class="intestazione">
                            <strong>{{ nomeGiorno(g.data) }}</strong>
                            <span class="muted">{{ numeroGiorno(g.data) }}</span>
                            <span v-if="g.oggi" class="badge badge-verde">oggi</span>
                        </div>

                        <p v-if="!g.lavorazioni.length" class="muted niente">—</p>

                        <ul v-else>
                            <li
                                v-for="l in g.lavorazioni"
                                :key="l.id"
                                :class="{ provvisoria: !l.confermata }"
                                :title="`${l.nome}\n${l.cantiere}${l.assegnatario ? '\n' + l.assegnatario : ''}`"
                            >
                                <router-link
                                    :to="{ name: 'cantiere', params: { id: l.cantiere_id }, query: { scheda: 'pianificazione' } }"
                                >
                                    <span class="tacca" :style="{ background: l.colore || '#7a8794' }"></span>
                                    <span class="nome">
                                        <!-- Inizio e fine sono i due momenti in cui
                                             bisogna esserci: si vedono a colpo d'occhio. -->
                                        <template v-if="l.milestone">◆ </template>
                                        <template v-else-if="l.comincia">▶ </template>
                                        <template v-else-if="l.finisce">■ </template>
                                        {{ l.nome }}
                                    </span>
                                    <small class="muted">{{ l.cantiere }}</small>
                                </router-link>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>
        </template>
    </div>
</template>

<style scoped>
.filtro-cantieri { margin: 10px 0 4px; }

/* Il calendario si prende tutta la larghezza della pagina, che ormai non ha
   più un tetto; il resto di questa pagina no, e il tetto se lo mette da sé.
   Non è un residuo: qui sotto ci sono elenchi e testo, e un elenco largo due
   schermi si legge peggio, non meglio. 1132px è la misura di prima — i 1200
   che `.content` imponeva a tutti, meno i suoi 34px di padding per lato.
   Sotto i 768px lo schermo è più stretto di così e questo tetto non tocca
   niente. */
h1,
.subtitle,
.opzione,
.empty,
.tutto-a-posto,
.riquadri {
    max-width: 1132px;
}

/* L'interruttore in cima: una riga sola, che non rubi spazio ai riquadri. */
.opzione {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin: 0 0 16px;
    cursor: pointer;
    font-size: 14px;
}

.opzione input { width: 18px; height: 18px; margin-top: 2px; flex: 0 0 auto; }
.opzione span { display: flex; flex-direction: column; gap: 1px; }
.opzione small { font-size: 12.5px; }

/* Due colonne dove c'è spazio, una sola dove non ce n'è: i riquadri sono
   indipendenti fra loro e non hanno un ordine di lettura obbligato. */
.riquadri {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(340px, 1fr));
    gap: 16px;
    align-items: start;
}

h2 {
    margin: 0 0 12px;
    font-size: 1.05rem;
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.elenco { list-style: none; margin: 0; padding: 0; }

.elenco li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 9px 0;
    border-top: 1px solid #f1f4f7;
}

.elenco li:first-child { border-top: 0; }
/* «Ci sono altre N imprese…»: una frase, non una voce con il puntino. */
.elenco li.altre { display: block; font-size: .88rem; }

.corpo { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.corpo strong { font-size: 14px; overflow-wrap: anywhere; }
.corpo small { font-size: 12.5px; }

/* L'etichetta di una cosa da fare in studio: dice che genere di lavoro è —
   telefonata, disegno — che è il criterio con cui si sceglie cosa fare
   adesso. */
.etichetta {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    margin-left: 6px;
    padding: 1px 8px;
    border-radius: 999px;
    color: #fff;
    font-size: .72rem;
    font-weight: 600;
    vertical-align: middle;
}

/* Le mie cose da fare: la spunta al posto del pallino a sinistra, il
   pallino della priorità a destra. */
.spunta { flex: none; width: 16px; height: 16px; margin: 3px 0 0; }
.elenco li.fatta .corpo strong { text-decoration: line-through; color: #8b95a1; }
.pallino-lista { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 5px; vertical-align: middle; }
.scaduta { color: var(--rosso); font-weight: 600; }
.tutte-personali { margin-left: auto; }
.interruttore { margin: -2px 0 8px; }
.errore-lista { margin: 8px 0 0; font-size: .84rem; color: var(--rosso); }

/* Il pallino qui è rosso e non grigio come prima: nel riquadro ci sono solo
   voci a priorità alta, e il colore è lo stesso che le segna nella scheda del
   cantiere. */
.spiega { margin: -6px 0 10px; font-size: .84rem; }

.pallino {
    flex: 0 0 auto;
    width: 9px;
    height: 9px;
    margin-top: 6px;
    border-radius: 50%;
}

.pallino.rosso { background: var(--rosso); }
.pallino.blu { background: var(--primary); }
/* Lo stesso arancione della priorità media nella scheda del cantiere: il
   colore di una priorità viene da un posto solo. */
.pallino.arancione { background: var(--arancione); }
/* La priorità bassa è grigia qui come nella scheda del cantiere. */
.pallino.grigio { background: var(--grigio); }

/* Medie e basse stanno sotto un'apertura — la classe è una sola perché la
   forma è la stessa — e si vedono che contano meno prima ancora di aprirle:
   nessun bordo, testo più piccolo, il triangolino di sistema. */
.medie { margin-top: 12px; padding-top: 10px; border-top: 1px solid var(--border); }

/* Fra le due aperture basta il filo sopra: due separazioni di fila sarebbero
   un rigo doppio. */
.medie + .medie { margin-top: 6px; padding-top: 8px; }

.medie > summary {
    cursor: pointer;
    font-size: 13.5px;
    font-weight: 600;
    color: #5d6873;
    display: flex;
    align-items: center;
    gap: 8px;
    list-style-position: outside;
}

.medie > summary:hover { color: var(--primary); }
.medie > summary::-webkit-details-marker { display: none; }
.medie[open] > summary { margin-bottom: 4px; }

.medie .freccia { display: inline-block; transition: transform .12s ease; color: #97a1ab; }
.medie[open] .freccia { transform: rotate(90deg); }

/* Dentro l'apertura le voci sono un elenco secondario: stessa forma di quelle
   urgenti, un filo più smorzate, così l'occhio torna sempre prima in cima. */
.medie .elenco li { padding: 8px 0; }
.medie .corpo strong { font-weight: 600; }

/* I documenti invece hanno il puntino comune (`StatoDot`), che sa anche dire
   «in scadenza»: qui si rimpicciolisce alla misura di questi elenchi fitti e si
   allinea alla prima riga, come il pallino accanto. Il colore no: quello viene
   da un posto solo, ed è tutto il punto. */
.elenco li > .stato { margin-top: 3px; }
.elenco li :deep(.dot) { width: 10px; height: 10px; }

/* I documenti per cantiere: il nome del cantiere fa da intestazione con il suo
   unico «Apri», e sotto una riga fitta per impresa. Il nome dell'impresa e i
   gruppi di documenti vanno a capo da soli, ognuno intero. */
.doc-cantiere + .doc-cantiere { margin-top: 8px; padding-top: 8px; border-top: 1px solid #f1f4f7; }

.doc-cantiere-testa {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    font-size: 14px;
}

.doc-entita { list-style: none; margin: 4px 0 0; padding: 0; }

.doc-entita li {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    column-gap: 10px;
    row-gap: 1px;
    padding: 3px 0;
    font-size: 13px;
}

.doc-nome { font-weight: 600; overflow-wrap: anywhere; }

.doc-stato { color: #5d6873; }
.doc-stato :deep(.dot) { width: 8px; height: 8px; margin-right: 2px; }

.altre-doc { margin: 8px 0 0; font-size: .84rem; }

/* La legenda, staccata dall'ultima riga dell'elenco. */
.doc-cantiere + .legenda,
.altre-doc + .legenda,
.elenco + .legenda { margin-top: 10px; padding-top: 9px; border-top: 1px solid #f1f4f7; }

.in-cantiere { margin: 12px 0 0; padding-top: 10px; border-top: 1px solid var(--border); font-size: 13.5px; }

.tutto-a-posto { font-size: 15px; }

/* --- I prossimi sette giorni --- */

.settimana { margin-top: 16px; }

/* Sette colonne dove c'è spazio; sotto, `auto-fit` le riduce da sé fino a una
   sola. Non c'è uno scorrimento orizzontale di proposito: su un telefono un
   calendario che si scorre di lato si guarda una volta e mai più. */
.giorni {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(132px, 1fr));
    gap: 10px;
}

.giorno {
    min-width: 0;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 8px 9px 9px;
    background: #fff;
}

/* Il fine settimana si distingue: una lavorazione prevista di domenica è quasi
   sempre una data da correggere. */
.giorno.festivo { background: #fafbfc; }

.giorno.oggi {
    border-color: var(--primary);
    box-shadow: inset 0 0 0 1px var(--primary);
}

.intestazione {
    display: flex;
    align-items: baseline;
    gap: 6px;
    flex-wrap: wrap;
    padding-bottom: 6px;
    margin-bottom: 6px;
    border-bottom: 1px solid #f1f4f7;
    font-size: 13px;
}

.intestazione .badge { font-size: .64rem; padding: 1px 6px; }

.giorno ul { list-style: none; margin: 0; padding: 0; }
.giorno li { padding: 3px 0; }

.giorno a {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    color: inherit;
}

.giorno a:hover .nome { text-decoration: underline; }

/* La tacca del colore dell'impresa: la stessa che si vede nel Gantt del
   cantiere, così una barra riconosciuta là si riconosce anche qui. */
.tacca {
    flex: 0 0 auto;
    width: 4px;
    align-self: stretch;
    min-height: 26px;
    border-radius: 2px;
}

.giorno .nome {
    display: block;
    font-size: 12.5px;
    font-weight: 600;
    line-height: 1.25;
    overflow-wrap: anywhere;
}

.giorno small { display: block; font-size: 11.5px; }

/* Tratteggiata come nel diagramma: è ancora un'ipotesi. */
.giorno li.provvisoria .tacca {
    background-image: repeating-linear-gradient(
        180deg, rgba(255, 255, 255, .65) 0, rgba(255, 255, 255, .65) 3px,
        transparent 3px, transparent 6px
    );
}

.giorno li.provvisoria .nome { font-weight: 500; }

.niente { margin: 2px 0 0; text-align: center; }

@media (max-width: 640px) {
    /* Il pulsante «Apri» sotto il testo invece che a fianco: su schermo stretto
       toglierebbe al nome del documento la metà della riga. */
    .elenco li { flex-wrap: wrap; }
    .elenco li .btn { margin-left: 19px; }
}
</style>
