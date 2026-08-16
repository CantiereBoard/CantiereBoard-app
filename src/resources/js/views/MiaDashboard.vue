<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { formatData } from '../lib/format';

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

async function carica() {
    dati.value = (await api.get('/mia-dashboard')).data;
}

onMounted(async () => {
    try {
        await carica();
    } finally {
        caricando.value = false;
    }
});

const mostraRitardi = computed(() => dati.value?.preferenze?.mostra_lavorazioni_in_ritardo !== false);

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

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '';
}

/** Se non c'è proprio niente da segnalare, la pagina lo dice invece di restare vuota. */
const tuttoAPosto = computed(() => {
    const d = dati.value;
    if (!d) return false;

    return !(d.documenti?.scaduti.length || d.documenti?.in_scadenza.length)
        && !d.da_fare.studio.length
        && !d.da_fare.cantiere_totale
        && !d.promemoria.length
        && !(d.lavorazioni?.in_ritardo.length || d.lavorazioni?.in_arrivo.length);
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

        <div v-if="caricando" class="empty">Caricamento…</div>

        <template v-else-if="dati">
            <p v-if="tuttoAPosto" class="card tutto-a-posto">
                Non c'è niente in scadenza né in sospeso.
                <span class="muted">Buon lavoro.</span>
            </p>

            <div class="riquadri">
                <!-- Documenti scaduti: la cosa che blocca un cantiere -->
                <section v-if="dati.documenti && (dati.documenti.scaduti.length || dati.documenti.in_scadenza.length)"
                         class="card">
                    <h2>
                        Documenti
                        <span v-if="dati.documenti.scaduti.length" class="badge badge-rosso">
                            {{ dati.documenti.scaduti.length }} scaduti
                        </span>
                        <span v-if="dati.documenti.in_scadenza.length" class="badge badge-arancione">
                            {{ dati.documenti.in_scadenza.length }} in scadenza
                        </span>
                    </h2>

                    <ul class="elenco">
                        <li v-for="d in dati.documenti.scaduti" :key="`s${d.id}`">
                            <span class="pallino rosso"></span>
                            <div class="corpo">
                                <strong>{{ d.titolo }}</strong>
                                <small class="muted">
                                    {{ d.di }}<template v-if="d.cantiere"> · {{ d.cantiere }}</template>
                                    · scaduto {{ fraQuanto(d.giorni) }} ({{ formatData(d.data_scadenza) }})
                                </small>
                            </div>
                            <router-link v-if="d.cantiere_id" class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: d.cantiere_id }, query: { scheda: 'sicurezza' } }">
                                Apri
                            </router-link>
                        </li>

                        <li v-for="d in dati.documenti.in_scadenza" :key="`v${d.id}`">
                            <span class="pallino arancione"></span>
                            <div class="corpo">
                                <strong>{{ d.titolo }}</strong>
                                <small class="muted">
                                    {{ d.di }}<template v-if="d.cantiere"> · {{ d.cantiere }}</template>
                                    · scade {{ fraQuanto(d.giorni) }} ({{ formatData(d.data_scadenza) }})
                                </small>
                            </div>
                            <router-link v-if="d.cantiere_id" class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: d.cantiere_id }, query: { scheda: 'sicurezza' } }">
                                Apri
                            </router-link>
                        </li>
                    </ul>
                </section>

                <!-- Da fare in studio: le cose che si fanno da qui -->
                <section v-if="dati.da_fare.studio.length || dati.da_fare.cantiere_totale" class="card">
                    <h2>
                        Da fare in studio
                        <span v-if="dati.da_fare.studio_totale" class="badge badge-grigio">
                            {{ dati.da_fare.studio_totale }}
                        </span>
                    </h2>

                    <ul v-if="dati.da_fare.studio.length" class="elenco">
                        <li v-for="c in dati.da_fare.studio" :key="c.id">
                            <span class="pallino grigio"></span>
                            <div class="corpo">
                                <strong>{{ c.testo }}</strong>
                                <small class="muted">{{ c.cantiere }} · {{ c.autore }}</small>
                            </div>
                            <router-link class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: c.cantiere_id }, query: { scheda: 'da-fare' } }">
                                Apri
                            </router-link>
                        </li>
                    </ul>
                    <p v-else class="muted" style="margin:0;">Niente da fare in studio.</p>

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
                <section v-if="dati.lavorazioni && (dati.lavorazioni.in_ritardo.length || dati.lavorazioni.in_arrivo.length)"
                         class="card">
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

                        <li v-for="l in dati.lavorazioni.in_arrivo" :key="`a${l.id}`">
                            <span class="pallino verde"></span>
                            <div class="corpo">
                                <strong>{{ l.milestone ? '◆ ' : '' }}{{ l.nome }}</strong>
                                <small class="muted">{{ l.cantiere }} · comincia {{ fraQuanto(l.giorni) }}</small>
                            </div>
                            <router-link class="btn btn-light btn-sm"
                                         :to="{ name: 'cantiere', params: { id: l.cantiere_id }, query: { scheda: 'pianificazione' } }">
                                Apri
                            </router-link>
                        </li>
                    </ul>
                </section>
            </div>
        </template>
    </div>
</template>

<style scoped>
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

.corpo { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.corpo strong { font-size: 14px; overflow-wrap: anywhere; }
.corpo small { font-size: 12.5px; }

.pallino {
    flex: 0 0 auto;
    width: 9px;
    height: 9px;
    margin-top: 6px;
    border-radius: 50%;
}

.pallino.rosso { background: var(--rosso); }
.pallino.arancione { background: var(--arancione); }
.pallino.verde { background: var(--verde); }
.pallino.blu { background: var(--primary); }
.pallino.grigio { background: var(--grigio); }

.in-cantiere { margin: 12px 0 0; padding-top: 10px; border-top: 1px solid var(--border); font-size: 13.5px; }

.tutto-a-posto { font-size: 15px; }

@media (max-width: 640px) {
    /* Il pulsante «Apri» sotto il testo invece che a fianco: su schermo stretto
       toglierebbe al nome del documento la metà della riga. */
    .elenco li { flex-wrap: wrap; }
    .elenco li .btn { margin-left: 19px; }
}
</style>
