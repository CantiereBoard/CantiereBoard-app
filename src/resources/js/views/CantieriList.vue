<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import FiguraCantiere from '../components/FiguraCantiere.vue';
import CampoPosizione from '../components/CampoPosizione.vue';
import { useAuthStore } from '../stores/auth';
import FiltriElenco from '../components/FiltriElenco.vue';
import NomeAnagrafica from '../components/NomeAnagrafica.vue';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';

import MiniaturaCantiere from '../components/MiniaturaCantiere.vue';
import StellinaPreferito from '../components/StellinaPreferito.vue';
import InvitiRicevuti from '../components/InvitiRicevuti.vue';

const router = useRouter();
const auth = useAuthStore();
const cantieri = ref([]);
// L'anagrafica dei tecnici, per le tre figure del cantiere: i colleghi dello
// studio ci sono già, gli esterni si aggiungono dal menu stesso.
const tecnici = ref([]);
// Filtri dell'elenco: viaggiano al server invece di essere applicati qui,
// così restano corretti anche quando le righe non ci stanno tutte in memoria.
const ricerca = ref('');
const showModal = ref(false);
const saving = ref(false);
const erroreSalvataggio = ref('');
const form = ref(blank());

function blank() {
    return {
        nome: '', codice: '', indirizzo: '', comune: '',
        latitudine: null, longitudine: null,
        committente: '', committente_email: '',
        // Le tre figure sono persone dell'anagrafica dei tecnici: qui
        // viaggia il loro id, e sceglierle le porta dentro al cantiere.
        direttore_lavori_tecnico_id: null, csp_tecnico_id: null, cse_tecnico_id: null,
        lavoro_pubblico: false, rup_tecnico_id: null,
        data_inizio: '', stato: 'progettazione',
    };
}



/** Gli studi presenti nell'elenco: servono solo a scrivere il nome in cima. */
const elencoOrganizzazioni = computed(() => {
    const viste = new Map();

    for (const voce of cantieri.value) {
        if (voce.organizzazione) viste.set(voce.organizzazione.id, voce.organizzazione);
    }

    return [...viste.values()];
});
/**
 * Il nome dell'organizzazione, per dire con precisione dove arriva la
 * condivisione: l'anagrafica è comune ai cantieri **di questa organizzazione**,
 * non del mondo. Su un'installazione singola è comunque il nome che l'utente
 * riconosce.
 *
 * Il superadmin fa eccezione: la pagina gli mostra le righe di tutti gli
 * studi, e scriverci il nome del suo direbbe una cosa falsa proprio in cima
 * a un elenco che lo smentisce riga per riga. Scelto uno studio nel filtro,
 * il nome torna a essere quello.
 */
const organizzazione = computed(() => {
    if (auth.isSuperadmin) {
        const scelto = elencoOrganizzazioni.value.find((o) => o.id === organizzazioneScelta.value);

        return scelto?.nome ?? 'tutte le organizzazioni';
    }

    return auth.organization?.nome ?? 'questa organizzazione';
});

async function load() {
    const params = { q: ricerca.value || undefined };

    cantieri.value = (await api.get('/cantieri', { params })).data;
}

// Ogni cambio di filtro ricarica: il debounce sta nel componente dei filtri.
watch(ricerca, load);

/**
 * I cantieri divisi per stato, nell'ordine in cui un lavoro li attraversa.
 *
 * La colonna del coordinatore cambia con la fase: in progettazione conta il
 * CSP, che scrive il piano; in esecuzione il CSE, che lo fa rispettare. A
 * cantiere chiuso resta il CSE, l'ultimo ad averlo seguito. Mostrarli tutti e
 * due vorrebbe dire una colonna mezza vuota su ogni riga.
 *
 * Uno stato che non è nessuno dei tre finisce con i cantieri in progettazione:
 * è il valore con cui un cantiere nasce.
 */
const SEZIONI = [
    { stato: 'progettazione', titolo: 'In progettazione', coordinatore: 'CSP', campo: 'csp_nome', campoId: 'csp_tecnico_id' },
    { stato: 'esecuzione', titolo: 'In esecuzione', coordinatore: 'CSE', campo: 'cse_nome', campoId: 'cse_tecnico_id' },
    { stato: 'chiuso', titolo: 'Chiusi', coordinatore: 'CSE', campo: 'cse_nome', campoId: 'cse_tecnico_id' },
];

// Il taglio del superadmin, che qui vede i cantieri di tutti gli studi. Sta
// prima delle sezioni per stato: quelle contano le righe, e conterebbero anche
// quelle di studi che non si stanno guardando.
const organizzazioneScelta = ref(null);
const proprietarioScelto = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(
    cantieri.value, organizzazioneScelta.value, proprietarioScelto.value
));

const sezioni = computed(() => SEZIONI.map((sezione) => ({
    ...sezione,
    cantieri: visibili.value.filter((c) => (SEZIONI.some((x) => x.stato === c.stato) ? c.stato : 'progettazione') === sezione.stato),
})));

/**
 * Di chi è il cantiere, se non è di chi guarda.
 *
 * Solo sui cantieri altrui: sui propri l'etichetta direbbe il proprio nome a
 * ogni riga, e l'occhio smetterebbe di guardarla proprio dove serve — sul
 * cantiere condiviso da un collega, o visto perché si amministra.
 */
function proprietarioAltrui(c) {
    return c.proprietario && c.proprietario.id !== auth.user?.id ? c.proprietario.nome : null;
}

onMounted(async () => {
    await load();
    tecnici.value = await api.get('/tecnici').then((r) => r.data).catch(() => []);
});

function apri() { form.value = blank(); erroreSalvataggio.value = ''; showModal.value = true; }

async function salva() {
    saving.value = true;
    erroreSalvataggio.value = '';
    try {
        const { data } = await api.post('/cantieri', form.value);
        showModal.value = false;
        router.push({ name: 'cantiere', params: { id: data.id } });
    } catch (e) {
        erroreSalvataggio.value = e.response?.data?.message || 'Il cantiere non è stato salvato.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Cantieri</h1>
                <p class="subtitle" style="margin:0;">
                    <template v-if="auth.isAdmin">
                        Tutti i cantieri di <strong>{{ organizzazione }}</strong>.
                    </template>
                    <template v-else>
                        I cantieri di <strong>{{ organizzazione }}</strong> che hai creato
                        o che ti sono stati condivisi.
                    </template>
                </p>
            </div>
            <button v-if="auth.canWrite" class="btn" @click="apri">+ Nuovo cantiere</button>
        </div>

        <InvitiRicevuti @accettato="load" />

        <FiltriElenco
            v-model:q="ricerca"
            
            
            segnaposto="Cerca per nome, codice, comune, committente…"
            :risultati="visibili.length"
        />

        <FiltroOrganizzazione
            v-model="organizzazioneScelta"
            v-model:proprietario="proprietarioScelto"
            :voci="cantieri"
            con-proprietario
        />

        <p v-if="!visibili.length" class="card empty">Nessun cantiere corrisponde ai filtri.</p>

        <!-- Una tabella per stato. Le sezioni vuote non si mostrano: un
             titolo sopra una tabella senza righe occupa spazio e non dice
             niente che il conteggio delle altre non dica già. -->
        <template v-for="sezione in sezioni" :key="sezione.stato">
            <section v-if="sezione.cantieri.length" class="sezione-stato">
                <h2 class="titolo-sezione">
                    {{ sezione.titolo }} <span class="muted">({{ sezione.cantieri.length }})</span>
                </h2>

                <div class="card" style="padding:0;">
                    <!-- Stesse larghezze in ogni sezione: tre tabelle una sotto
                         l'altra con le colonne sfalsate si leggono come tre
                         elenchi diversi, e non lo sono. -->
                    <table class="tabella-cantieri">
                        <colgroup>
                            <col style="width:30%" /><col style="width:15%" /><col style="width:19%" />
                            <col style="width:18%" /><col style="width:18%" />
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Nome</th><th>Comune</th><th>Committente</th>
                                <th>DL</th><th>{{ sezione.coordinatore }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in sezione.cantieri" :key="c.id" @click="router.push({ name: 'cantiere', params: { id: c.id } })" style="cursor:pointer;">
                                <td>
                                    <div class="cella-nome">
                                        <!-- La foto per riconoscerlo prima ancora di
                                             leggerne il nome; senza, l'iniziale. -->
                                        <MiniaturaCantiere :cantiere-id="c.id" :versione="c.foto_versione" :nome="c.nome" :dimensione="42" />
                                        <!-- La stellina prima del nome: si mette
                                             scorrendo l'elenco, ed è lì che si
                                             cerca. Il clic non apre il cantiere. -->
                                        <StellinaPreferito :cantiere-id="c.id" :nome="c.nome" />
                                        <div>
                                            <strong>{{ c.nome }}</strong>
                                            <!-- Da ospite: il cantiere è di un altro
                                                 studio (docs/ospiti.md). -->
                                            <span v-if="c.studio_ospite" class="pill ospite"
                                                  :title="`Cantiere di ${c.studio_ospite}: ci lavori da ospite`">
                                                di {{ c.studio_ospite }}
                                            </span>
                                            <span v-if="proprietarioAltrui(c)" class="pill proprietario"
                                                  :title="`Il cantiere è di ${proprietarioAltrui(c)}`">
                                                di {{ proprietarioAltrui(c) }}
                                            </span>
                                            <!-- Di chi è sui documenti: lo studio o il
                                                 proprietario (vedi D67). Su ogni riga e
                                                 non solo sui personali, così «Studio» si
                                                 legge come una scelta fatta e non come
                                                 un'etichetta mancante. -->
                                            <span v-if="!c.studio_ospite" class="pill intestazione" :class="{ personale: c.intestazione_personale }"
                                                  :title="c.intestazione_personale
                                                      ? 'Cantiere personale: i documenti escono con l\'intestazione del proprietario'
                                                      : 'Cantiere dello studio: i documenti escono con l\'intestazione dello studio'">
                                                {{ c.intestazione_personale ? 'Personale' : 'Studio' }}
                                            </span>
                                            <div class="muted" v-if="c.codice">{{ c.codice }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td data-label="Comune" :class="{ vuota: !c.comune }">{{ c.comune || '—' }}</td>
                                <td data-label="Committente" :class="{ vuota: !c.committente }">{{ c.committente || '—' }}</td>
                                <!-- I nomi aprono la scheda del tecnico, e fermano il
                                     clic: la riga intera apre il cantiere. -->
                                <td data-label="DL" :class="{ vuota: !c.direttore_lavori_nome }">
                                    <NomeAnagrafica
                                        v-if="c.direttore_lavori_nome"
                                        tipo="tecnico"
                                        :id="c.direttore_lavori_tecnico_id"
                                        :nome="c.direttore_lavori_nome"
                                    />
                                    <template v-else>—</template>
                                </td>
                                <td :data-label="sezione.coordinatore" :class="{ vuota: !c[sezione.campo] }">
                                    <NomeAnagrafica
                                        v-if="c[sezione.campo]"
                                        tipo="tecnico"
                                        :id="c[sezione.campoId]"
                                        :nome="c[sezione.campo]"
                                    />
                                    <template v-else>—</template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>Nuovo cantiere</h3>
                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="form.nome" required />
                </div>
                <div class="form-row">
                    <div><label>Codice</label><input v-model="form.codice" /></div>
                    <div><label>Stato</label>
                        <select v-model="form.stato">
                            <option value="progettazione">Progettazione</option>
                            <option value="esecuzione">Esecuzione</option>
                            <option value="chiuso">Chiuso</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div><label>Indirizzo</label><input v-model="form.indirizzo" /></div>
                    <div><label>Comune</label><input v-model="form.comune" /></div>
                </div>
                <CampoPosizione v-model:latitudine="form.latitudine" v-model:longitudine="form.longitudine" />
                <div class="form-row">
                    <div><label>Committente</label><input v-model="form.committente" /></div>
                    <div><label>Email committente</label><input v-model="form.committente_email" type="email" /></div>
                </div>
                <!-- Un'opera pubblica ha una figura in più, il RUP: si sceglie come
                     le altre, e nel PSC e nel fascicolo è anche il responsabile
                     dei lavori. La riga compare solo se serve. -->
                <div class="form-row pubblico">
                    <div>
                        <label class="spunta-pubblico"><input type="checkbox" v-model="form.lavoro_pubblico" /> Lavoro pubblico</label>
                        <small class="muted">Appalto di un ente pubblico: aggiunge il RUP.</small>
                    </div>
                    <FiguraCantiere v-if="form.lavoro_pubblico" etichetta="RUP — responsabile unico del progetto" incarico="RUP"
                                    :tecnici="tecnici" aiuto="Nel PSC e nel fascicolo è anche il responsabile dei lavori."
                                    v-model="form.rup_tecnico_id"
                                    @aggiunto="tecnici.push($event)" />
                </div>
                <!-- Le tre figure del cantiere, scelte dall'anagrafica: il
                     direttore lavori è spesso un collega — e in anagrafica c'è
                     già — il coordinatore spesso un esterno, che si aggiunge
                     dal menu senza uscire di qui. -->
                <div class="form-row tre">
                    <FiguraCantiere etichetta="Direttore lavori" incarico="direttore lavori" :tecnici="tecnici"
                                    v-model="form.direttore_lavori_tecnico_id"
                                    @aggiunto="tecnici.push($event)" />
                    <FiguraCantiere etichetta="CSP — coordinatore per la progettazione" incarico="CSP" :tecnici="tecnici"
                                    v-model="form.csp_tecnico_id"
                                    @aggiunto="tecnici.push($event)" />
                    <FiguraCantiere etichetta="CSE — coordinatore per l'esecuzione" incarico="CSE" :tecnici="tecnici"
                                    aiuto="Può essere la stessa persona del CSP."
                                    v-model="form.cse_tecnico_id"
                                    @aggiunto="tecnici.push($event)" />
                </div>
                <div class="form-row">
                    <div><label>Data inizio</label><input v-model="form.data_inizio" type="date" /></div>
                    <div></div>
                </div>
                <p v-if="erroreSalvataggio" class="error">{{ erroreSalvataggio }}</p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false; erroreSalvataggio = ''">Annulla</button>
                    <button class="btn" :disabled="saving">{{ saving ? 'Salvataggio…' : 'Crea cantiere' }}</button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
.spunta-pubblico { display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 22px 0 2px; }
/* Lo stile dei campi del modulo allarga ogni input a tutta riga: la spunta
   no, sta accanto alla sua scritta. */
.spunta-pubblico input { width: auto; flex: none; margin: 0; }
.sezione-stato { margin-bottom: 22px; }
.tabella-cantieri { table-layout: fixed; }
.tabella-cantieri td { overflow-wrap: anywhere; }
.cella-nome { display: flex; align-items: center; gap: 8px; }
.cella-nome > div { min-width: 0; }
.titolo-sezione { font-size: 1.05rem; margin: 0 0 8px; }

/* Il cantiere di un altro si riconosce a colpo d'occhio: un colore diverso
   dalle pastiglie neutre degli elenchi, perché è l'informazione che cambia cosa
   ci si può permettere di fare su quel cantiere. */
.pill.ospite {
    /* Pieno e non pastello come «di …» del proprietario: qui cambia lo
       studio, non solo la persona. */
    margin-left: 6px;
    background: var(--arancione);
    color: #fff;
    font-weight: 600;
    white-space: nowrap;
    vertical-align: middle;
}
.pill.proprietario {
    margin-left: 6px;
    background: #fcefd9;
    color: #8a5a06;
    font-weight: 600;
    white-space: nowrap;
    vertical-align: middle;
}

/* Studio o personale: piccola e tenue, perché si guarda quando serve e non
   deve competere con il nome. Il personale ha un suo colore — è l'eccezione,
   quella che cambia cosa riceve il committente. */
.pill.intestazione {
    margin-left: 6px;
    white-space: nowrap;
    vertical-align: middle;
}
.pill.intestazione.personale { background: #e6eefb; color: #1f4f9c; font-weight: 600; }

/* Le tre figure del cantiere stanno in fila su uno schermo largo e in colonna
   su un telefono: sono tre riquadri di tre campi, e affiancarli a forza li
   renderebbe illeggibili. */
.form-row.tre { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; align-items: start; }
@media (max-width: 900px) { .form-row.tre { grid-template-columns: 1fr; } }
</style>
