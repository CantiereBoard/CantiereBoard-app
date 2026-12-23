<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import CanaleNotificaForm from '../components/CanaleNotificaForm.vue';
import Avviso from '../components/Avviso.vue';
import Recapito from '../components/Recapito.vue';
import BarraSpazio from '../components/BarraSpazio.vue';
import CampoQuota from '../components/CampoQuota.vue';
import ImpostazioniGiornata from '../components/ImpostazioniGiornata.vue';
import ImpostazioniCosePersonali from '../components/ImpostazioniCosePersonali.vue';
import ImpostazioniAccesso from '../components/ImpostazioniAccesso.vue';
import { disdici } from '../lib/push';

const auth = useAuthStore();

const tipi = ref([]);        // gli schemi dei canali disponibili
const canali = ref([]);      // l'email sempre presente, più quelli aggiunti

// Cosa si sta compilando: { tipo, canale } — canale null se è nuovo.
const inModifica = ref(null);
const scegliTipo = ref(false);

const avviso = ref(null);    // { testo, tipo }
const provando = ref(null);  // id del canale in prova

async function carica() {
    const { data } = await api.get('/profilo/canali');
    tipi.value = data.tipi;
    canali.value = data.canali;
}

// --- Le informazioni di base dello studio --------------------------------

/**
 * Nome, sito e recapiti dello studio. Le cambia un amministratore; agli altri
 * si mostrano in sola lettura, e solo se c'è qualcosa oltre al nome. Il sito
 * conta più degli altri campi: è dove porta il nome dello studio in testa a
 * ogni mail che parte.
 */
const studio = ref(null);         // come l'ha restituito il server
const bozzaStudio = ref({});
const salvandoStudio = ref(false);
const erroriStudio = ref({});

const campiStudio = [
    { chiave: 'sottotitolo', etichetta: 'Sottotitolo', tipo: 'text', segnaposto: 'Ingegneria e coordinamento della sicurezza' },
    { chiave: 'sito_web', etichetta: 'Sito web', tipo: 'url', segnaposto: 'https://www.studio.it' },
    { chiave: 'email', etichetta: 'Email', tipo: 'email', segnaposto: 'info@studio.it' },
    { chiave: 'telefono', etichetta: 'Telefono', tipo: 'tel', segnaposto: '' },
    { chiave: 'indirizzo', etichetta: 'Indirizzo', tipo: 'text', segnaposto: 'Via, numero, comune' },
    { chiave: 'partita_iva', etichetta: 'Partita IVA', tipo: 'text', segnaposto: '' },
];

const studioCompilato = computed(() => !!studio.value?.logo || campiStudio.some((c) => studio.value?.[c.chiave]));

// Il logo viaggia a parte dal resto: è un file, e cambiarlo non deve
// costringere a salvare il modulo (né perdere quello che vi si sta scrivendo).
const inputLogo = ref(null);
const caricandoLogo = ref(false);
const erroreLogo = ref('');

async function caricaLogo(evento) {
    const file = evento.target.files?.[0];
    evento.target.value = '';
    if (!file) return;

    caricandoLogo.value = true;
    erroreLogo.value = '';

    try {
        const corpo = new FormData();
        corpo.append('logo', file);
        const { data } = await api.post('/impostazioni/organizzazione/logo', corpo, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        studio.value = { ...studio.value, logo: data.logo };
        avviso.value = { testo: 'Logo dello studio aggiornato.', tipo: 'ok' };
    } catch (e) {
        erroreLogo.value = e.response?.data?.errors?.logo?.[0] || e.response?.data?.message || 'Non riesco a caricare il logo.';
    } finally {
        caricandoLogo.value = false;
    }
}

async function togliLogo() {
    if (!confirm('Togliere il logo dello studio?')) return;

    caricandoLogo.value = true;
    erroreLogo.value = '';

    try {
        const { data } = await api.delete('/impostazioni/organizzazione/logo');
        studio.value = { ...studio.value, logo: data.logo };
        avviso.value = { testo: 'Logo dello studio tolto.', tipo: 'ok' };
    } catch (e) {
        erroreLogo.value = e.response?.data?.message || 'Non riesco a togliere il logo.';
    } finally {
        caricandoLogo.value = false;
    }
}

// --- L'intestazione personale -------------------------------------------

/**
 * Come ci si presenta sui cantieri segnati come personali invece che dello
 * studio: nome, sottotitolo, sito e logo. La cambia ciascuno per sé.
 *
 * Il nome lasciato vuoto vale quello da documento della propria scheda in
 * anagrafica: si mostra come segnaposto, così si vede cosa uscirà.
 */
const personale = ref(null);
const bozzaPersonale = ref({});
const salvandoPersonale = ref(false);
const erroriPersonale = ref({});
const inputLogoPersonale = ref(null);
const caricandoLogoPersonale = ref(false);
const erroreLogoPersonale = ref('');

function riceviPersonale(data) {
    personale.value = data;
    bozzaPersonale.value = {
        nome: data.nome_scritto ? data.nome : '',
        sottotitolo: data.sottotitolo,
        sito_web: data.sito_web,
    };
}

async function caricaPersonale() {
    try {
        const { data } = await api.get('/profilo/intestazione');
        riceviPersonale(data);
    } catch (e) {
        personale.value = null;
    }
}

async function salvaPersonale() {
    salvandoPersonale.value = true;
    erroriPersonale.value = {};

    try {
        const { data } = await api.put('/profilo/intestazione', bozzaPersonale.value);
        riceviPersonale(data);
        avviso.value = { testo: 'Intestazione personale salvata.', tipo: 'ok' };
    } catch (e) {
        erroriPersonale.value = e.response?.data?.errors ?? {};
        avviso.value = { testo: e.response?.data?.message || 'Non riesco a salvare l\'intestazione.', tipo: 'errore' };
    } finally {
        salvandoPersonale.value = false;
    }
}

async function caricaLogoPersonale(evento) {
    const file = evento.target.files?.[0];
    evento.target.value = '';
    if (!file) return;

    caricandoLogoPersonale.value = true;
    erroreLogoPersonale.value = '';

    try {
        const corpo = new FormData();
        corpo.append('logo', file);
        const { data } = await api.post('/profilo/intestazione/logo', corpo, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        personale.value = { ...personale.value, logo: data.logo };
        avviso.value = { testo: 'Logo personale aggiornato.', tipo: 'ok' };
    } catch (e) {
        erroreLogoPersonale.value = e.response?.data?.errors?.logo?.[0] || e.response?.data?.message || 'Non riesco a caricare il logo.';
    } finally {
        caricandoLogoPersonale.value = false;
    }
}

async function togliLogoPersonale() {
    if (!confirm('Togliere il logo personale?')) return;

    caricandoLogoPersonale.value = true;
    erroreLogoPersonale.value = '';

    try {
        const { data } = await api.delete('/profilo/intestazione/logo');
        personale.value = { ...personale.value, logo: data.logo };
        avviso.value = { testo: 'Logo personale tolto.', tipo: 'ok' };
    } catch (e) {
        erroreLogoPersonale.value = e.response?.data?.message || 'Non riesco a togliere il logo.';
    } finally {
        caricandoLogoPersonale.value = false;
    }
}

// --- Lo spazio occupato --------------------------------------------------

/**
 * Il proprio spazio e quello dello studio li vede chiunque; la quota dello
 * studio la cambia il super amministratore — qui per il proprio, dall'elenco
 * delle organizzazioni per gli altri. Il dettaglio sta nella pagina dello spazio.
 */
const spazio = ref(null);
const quotaStudio = ref(null);
const salvandoQuota = ref(false);
const erroreQuota = ref('');

async function caricaSpazio() {
    try {
        const { data } = await api.get('/profilo/spazio');
        spazio.value = data;
        quotaStudio.value = data.studio?.quota ?? null;
    } catch (e) {
        spazio.value = null;
    }
}

async function salvaQuotaStudio() {
    salvandoQuota.value = true;
    erroreQuota.value = '';

    try {
        const { data } = await api.put(`/organizzazioni/${spazio.value.studio.id}/quota`, { quota_spazio: quotaStudio.value });
        spazio.value = { ...spazio.value, studio: data };
        avviso.value = { testo: data.quota ? 'Quota dello studio salvata.' : 'Lo studio non ha più un limite di spazio.', tipo: 'ok' };
    } catch (e) {
        erroreQuota.value = e.response?.data?.errors?.quota_spazio?.[0] || e.response?.data?.message || 'Non riesco a salvare la quota.';
    } finally {
        salvandoQuota.value = false;
    }
}

async function caricaStudio() {
    try {
        const { data } = await api.get('/impostazioni/organizzazione');
        studio.value = data;
        bozzaStudio.value = { ...data };
    } catch (e) {
        studio.value = null;
    }
}

async function salvaStudio() {
    salvandoStudio.value = true;
    erroriStudio.value = {};

    try {
        const { data } = await api.put('/impostazioni/organizzazione', bozzaStudio.value);
        studio.value = data;
        bozzaStudio.value = { ...data };
        // Il nome compare anche nel resto dell'interfaccia: lo si aggiorna
        // nel profilo invece di ricaricare.
        if (auth.user?.organization) auth.user.organization.nome = data.nome;
        avviso.value = { testo: 'Informazioni dello studio salvate.', tipo: 'ok' };
    } catch (e) {
        erroriStudio.value = e.response?.data?.errors ?? {};
        avviso.value = { testo: e.response?.data?.message || 'Non riesco a salvare le informazioni.', tipo: 'errore' };
    } finally {
        salvandoStudio.value = false;
    }
}

// --- Il testo della mail con cui partono i verbali ----------------------

/**
 * Una sezione per specie di verbale, e solo per chi ha il modulo che la
 * riguarda: chi non fa sicurezza non deve trovarsi qui una casella per una mail
 * che non manderà mai. L'elenco lo decide il server, che i moduli li conosce.
 */
const testiVerbale = ref(null);       // { sezioni, segnaposti, modificabile, gestori }
const bozzeTesto = ref({});           // quello che si sta scrivendo, per tipo
const salvandoTesto = ref(null);      // il tipo in salvataggio

async function caricaTestiVerbale() {
    try {
        const { data } = await api.get('/impostazioni/verbali');
        testiVerbale.value = data;
        // Il campo parte dal testo salvato, non dal predefinito: chi non ha
        // ancora scritto niente vede il campo vuoto e la spiegazione che dice
        // cosa succede lasciandolo così.
        bozzeTesto.value = Object.fromEntries(data.sezioni.map((s) => [s.tipo, s.corpo]));
    } catch (e) {
        testiVerbale.value = null;
    }
}

async function salvaTestoVerbale(sezione) {
    salvandoTesto.value = sezione.tipo;

    try {
        const { data } = await api.put('/impostazioni/verbali', {
            tipo: sezione.tipo,
            corpo: bozzeTesto.value[sezione.tipo] ?? '',
        });
        testiVerbale.value = data;
        bozzeTesto.value = Object.fromEntries(data.sezioni.map((s) => [s.tipo, s.corpo]));
        avviso.value = { testo: 'Testo della mail salvato.', tipo: 'ok' };
    } catch (e) {
        avviso.value = { testo: e.response?.data?.message || 'Non riesco a salvare il testo.', tipo: 'errore' };
    } finally {
        salvandoTesto.value = null;
    }
}

/** Riporta il campo al testo predefinito, senza salvarlo: si guarda e si decide. */
function riprendiPredefinito(sezione) {
    bozzeTesto.value[sezione.tipo] = sezione.predefinito;
}

// --- La pagina iniziale --------------------------------------------------

/**
 * Dove si atterra aprendo l'applicazione: la dashboard o il kanban.
 *
 * Si salva alla scelta, senza un pulsante: è una domanda con due risposte, e
 * il profilo in memoria si aggiorna subito così il logo porta già dove si è
 * scelto, senza ricaricare la pagina.
 */
const salvandoIniziale = ref(false);

async function scegliPaginaIniziale(pagina) {
    if (salvandoIniziale.value || auth.user?.pagina_iniziale === pagina) return;

    salvandoIniziale.value = true;

    try {
        await api.put('/profilo/preferenze', { pagina_iniziale: pagina });
        auth.user.pagina_iniziale = pagina;
        avviso.value = { testo: 'Pagina iniziale salvata.', tipo: 'ok' };
    } catch (e) {
        avviso.value = { testo: e.response?.data?.message || 'Non riesco a salvare la pagina iniziale.', tipo: 'errore' };
    } finally {
        salvandoIniziale.value = false;
    }
}

onMounted(() => {
    carica();
    caricaStudio();
    caricaPersonale();
    caricaSpazio();
    caricaTestiVerbale();
});

function schemaDi(canale) {
    return tipi.value.find((t) => t.chiave === canale.tipo) ?? null;
}

function nuovo(tipo) {
    scegliTipo.value = false;
    inModifica.value = { tipo, canale: null };
}

function modifica(canale) {
    const tipo = schemaDi(canale);
    if (tipo) inModifica.value = { tipo, canale };
}

function salvato(canale) {
    aggiorna(canale, true);
    inModifica.value = null;
    avviso.value = { testo: 'Canale salvato. Manda una notifica di prova per essere sicuro che funzioni.', tipo: 'ok' };
}

async function prova(canale) {
    provando.value = chiaveDi(canale);
    avviso.value = null;

    try {
        // I canali sempre presenti non hanno un id: si provano per tipo.
        const { data } = canale.implicito
            ? await api.post(`/profilo/canali/tipo/${canale.tipo}/prova`)
            : await api.post(`/profilo/canali/${canale.id}/prova`);

        if (data.canale) aggiorna(data.canale);

        avviso.value = { testo: data.messaggio, tipo: 'ok' };
    } catch (e) {
        // Il server spiega *perché* non ha funzionato — "chat non trovata",
        // "token non valido" — ed è l'unica informazione che serve davvero.
        avviso.value = { testo: e.response?.data?.messaggio || 'Invio non riuscito.', tipo: 'errore' };
    } finally {
        provando.value = null;
    }
}

async function commuta(canale) {
    // I canali sempre presenti non hanno un id: si indirizzano per tipo, e la
    // scelta sta nelle preferenze dell'utente invece che in una riga.
    const { data } = canale.implicito
        ? await api.put(`/profilo/canali/tipo/${canale.tipo}`, { attivo: !canale.attivo })
        : await api.put(`/profilo/canali/${canale.id}`, { attivo: !canale.attivo });

    aggiorna(data);
}

async function elimina(canale) {
    if (!confirm(`Eliminare il canale ${canale.nome_tipo} (${canale.descrizione})?`)) return;

    await api.delete(`/profilo/canali/${canale.id}`);

    // Le push hanno una controparte nel browser: senza disdire, questo
    // dispositivo resterebbe iscritto a un servizio che nessuno userà più.
    if (canale.tipo === 'webpush') await disdici();

    canali.value = canali.value.filter((c) => c.id !== canale.id);
    avviso.value = { testo: 'Canale eliminato.', tipo: 'ok' };
}

/** Chiave stabile per una riga: i canali sempre presenti non hanno un id. */
function chiaveDi(canale) {
    return canale.implicito ? `tipo:${canale.tipo}` : canale.id;
}

/** I tipi che si possono aggiungere: quelli sempre presenti ci sono già. */
const tipiAggiungibili = computed(() => tipi.value.filter((t) => t.modo !== 'account'));

function aggiorna(canale, aggiungiSeManca = false) {
    // I canali sempre presenti hanno `id` nullo: cercarli per id farebbe
    // combaciare il primo che ne ha uno nullo, cioè un altro canale appena
    // ce ne fosse un secondo. Si riconoscono dal tipo, che per loro è unico.
    const i = canale.implicito
        ? canali.value.findIndex((c) => c.implicito && c.tipo === canale.tipo)
        : canali.value.findIndex((c) => c.id === canale.id);

    if (i >= 0) canali.value[i] = canale;
    else if (aggiungiSeManca) canali.value.push(canale);
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : null;
}
</script>

<template>
    <div>
        <Avviso v-if="avviso" :testo="avviso.testo" :tipo="avviso.tipo" @chiudi="avviso = null" />

        <h1>Impostazioni</h1>
        <p class="subtitle" style="margin-top:0;">
            {{ auth.user?.name }} · {{ auth.roleLabel }}<template v-if="auth.organization"> · {{ auth.organization.nome }}</template>
            <!-- L'indirizzo con cui si entra: è anche quello a cui arrivano
                 inviti, recupero password e notifiche via mail, e qui è il
                 primo posto dove lo si cerca. Su una riga sua, perché è
                 quello che si copia. -->
            <span v-if="auth.user?.email" class="email-account">{{ auth.user.email }}</span>
        </p>

        <!-- ============ Le informazioni di base dello studio ============ -->
        <div v-if="studio && (studio.modificabile || studioCompilato)" class="card" style="max-width:680px;">
            <h2 style="margin-top:0;">Studio</h2>
            <p class="muted" style="margin-top:0;">
                Come si presenta lo studio. Logo, nome e sottotitolo compaiono insieme
                in testa alle mail, nel cartiglio del cronoprogramma stampato e nella
                scheda del cantiere esportato; nelle mail il nome porta al sito web, se
                è indicato. Sui cantieri segnati come personali compare invece
                l'intestazione del proprietario.
            </p>

            <div class="form-field">
                <label>Logo</label>
                <div class="logo-studio">
                    <img v-if="studio.logo" :src="studio.logo" alt="Logo dello studio" />
                    <span v-else class="muted">Nessun logo</span>
                    <template v-if="studio.modificabile">
                        <input ref="inputLogo" type="file" accept="image/png,image/jpeg" hidden @change="caricaLogo" />
                        <button class="btn btn-light" type="button" :disabled="caricandoLogo" @click="inputLogo.click()">
                            {{ caricandoLogo ? 'Caricamento…' : (studio.logo ? 'Cambia' : 'Carica') }}
                        </button>
                        <button v-if="studio.logo" class="btn btn-light" type="button" :disabled="caricandoLogo" @click="togliLogo">
                            Togli
                        </button>
                    </template>
                </div>
                <small v-if="studio.modificabile" class="muted">PNG o JPEG, al massimo 2 MB. Meglio su fondo trasparente.</small>
                <small v-if="erroreLogo" class="errore-campo">{{ erroreLogo }}</small>
            </div>

            <form v-if="studio.modificabile" @submit.prevent="salvaStudio">
                <div class="form-field">
                    <label for="studio-nome">Nome</label>
                    <input id="studio-nome" v-model="bozzaStudio.nome" required maxlength="255" />
                    <small v-if="erroriStudio.nome" class="errore-campo">{{ erroriStudio.nome[0] }}</small>
                </div>
                <div v-for="c in campiStudio" :key="c.chiave" class="form-field">
                    <label :for="`studio-${c.chiave}`">{{ c.etichetta }}</label>
                    <!-- Il sito come testo e non come url: «www.studio.it» il
                         browser lo rifiuterebbe, il server ci aggiunge https. -->
                    <input :id="`studio-${c.chiave}`" v-model="bozzaStudio[c.chiave]"
                           :type="c.tipo === 'url' ? 'text' : c.tipo" :inputmode="c.tipo === 'url' ? 'url' : undefined"
                           :placeholder="c.segnaposto" maxlength="255" />
                    <small v-if="erroriStudio[c.chiave]" class="errore-campo">{{ erroriStudio[c.chiave][0] }}</small>
                </div>
                <div class="modal-actions" style="justify-content:flex-start;">
                    <button class="btn" type="submit" :disabled="salvandoStudio">
                        {{ salvandoStudio ? 'Salvataggio…' : 'Salva' }}
                    </button>
                </div>
            </form>

            <dl v-else class="dati-studio">
                <template v-for="c in campiStudio" :key="c.chiave">
                    <template v-if="studio[c.chiave]">
                        <dt>{{ c.etichetta }}</dt>
                        <dd>
                            <a v-if="c.chiave === 'sito_web'" :href="studio.sito_web" target="_blank" rel="noopener">{{ studio.sito_web }}</a>
                            <template v-else>{{ studio[c.chiave] }}</template>
                        </dd>
                    </template>
                </template>
            </dl>
        </div>

        <!-- ============ L'intestazione personale ============ -->
        <div v-if="personale" class="card" style="max-width:680px;">
            <h2 style="margin-top:0;">La tua intestazione</h2>
            <p class="muted" style="margin-top:0;">
                Come ti presenti sui cantieri che segni come <strong>personali</strong>
                invece che dello studio: al posto di logo e nome dello studio, in testa
                alle mail di verbali e solleciti, nel cartiglio del cronoprogramma
                stampato e nella scheda del cantiere esportato. Si sceglie in ogni
                cantiere, dalla linguetta Impostazioni.
            </p>

            <div class="form-field">
                <label>Logo</label>
                <div class="logo-studio">
                    <img v-if="personale.logo" :src="personale.logo" alt="Il tuo logo" />
                    <span v-else class="muted">Nessun logo</span>
                    <input ref="inputLogoPersonale" type="file" accept="image/png,image/jpeg" hidden @change="caricaLogoPersonale" />
                    <button class="btn btn-light" type="button" :disabled="caricandoLogoPersonale" @click="inputLogoPersonale.click()">
                        {{ caricandoLogoPersonale ? 'Caricamento…' : (personale.logo ? 'Cambia' : 'Carica') }}
                    </button>
                    <button v-if="personale.logo" class="btn btn-light" type="button" :disabled="caricandoLogoPersonale" @click="togliLogoPersonale">
                        Togli
                    </button>
                </div>
                <small class="muted">PNG o JPEG, al massimo 2 MB. Meglio su fondo trasparente.</small>
                <small v-if="erroreLogoPersonale" class="errore-campo">{{ erroreLogoPersonale }}</small>
            </div>

            <form @submit.prevent="salvaPersonale">
                <div class="form-field">
                    <label for="personale-nome">Nome</label>
                    <input id="personale-nome" v-model="bozzaPersonale.nome" maxlength="255" :placeholder="personale.nome_predefinito" />
                    <small class="muted">Vuoto, vale quello della tua scheda fra i tecnici.</small>
                    <small v-if="erroriPersonale.nome" class="errore-campo">{{ erroriPersonale.nome[0] }}</small>
                </div>
                <div class="form-field">
                    <label for="personale-sottotitolo">Sottotitolo</label>
                    <input id="personale-sottotitolo" v-model="bozzaPersonale.sottotitolo" maxlength="255" placeholder="Coordinatore della sicurezza" />
                    <small v-if="erroriPersonale.sottotitolo" class="errore-campo">{{ erroriPersonale.sottotitolo[0] }}</small>
                </div>
                <div class="form-field">
                    <label for="personale-sito">Sito web</label>
                    <input id="personale-sito" v-model="bozzaPersonale.sito_web" type="text" inputmode="url" maxlength="255" placeholder="https://www.mionome.it" />
                    <small v-if="erroriPersonale.sito_web" class="errore-campo">{{ erroriPersonale.sito_web[0] }}</small>
                </div>
                <div class="modal-actions" style="justify-content:flex-start;">
                    <button class="btn" type="submit" :disabled="salvandoPersonale">
                        {{ salvandoPersonale ? 'Salvataggio…' : 'Salva' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- ============ Lo spazio occupato dai file ============ -->
        <div v-if="spazio" class="card" style="max-width:680px;">
            <h2 style="margin-top:0;">Spazio</h2>
            <p class="muted" style="margin-top:0;">
                Quanto occupano i file caricati: foto, documenti, disegni, attestati. Le
                foto troppo grandi le riduce il sistema prima di salvarle.
                <router-link :to="{ name: 'spazio' }">Vedi dove è andato lo spazio</router-link>.
            </p>

            <div class="form-field">
                <label>I tuoi file</label>
                <BarraSpazio :usato="spazio.mio.usato" :quota="spazio.mio.quota" />
                <small v-if="spazio.mio.quota" class="muted">La quota personale la decide un amministratore dello studio.</small>
            </div>

            <div v-if="spazio.studio" class="form-field">
                <label>Tutto lo studio</label>
                <BarraSpazio :usato="spazio.studio.usato" :quota="spazio.studio.quota" />
            </div>

            <form v-if="spazio.studio?.modificabile" @submit.prevent="salvaQuotaStudio">
                <div class="form-field">
                    <label for="quota-studio">Quota dello studio</label>
                    <CampoQuota id="quota-studio" v-model="quotaStudio" />
                    <small class="muted">
                        Vuoto, nessun limite. Le quote delle singole persone si danno
                        dall'elenco utenti.
                    </small>
                    <small v-if="erroreQuota" class="errore-campo">{{ erroreQuota }}</small>
                </div>
                <div class="modal-actions" style="justify-content:flex-start;">
                    <button class="btn" type="submit" :disabled="salvandoQuota">
                        {{ salvandoQuota ? 'Salvataggio…' : 'Salva quota' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Una scelta sola fra due pagine: compare solo a chi ha il kanban,
             perché senza c'è soltanto la dashboard. -->
        <div v-if="auth.hasModule('kanban')" class="card" style="max-width:680px;">
            <h2 style="margin-top:0;">Pagina iniziale</h2>
            <p class="muted" style="margin-top:0;">
                Quella che si apre entrando nell'applicazione o toccando il logo. L'altra
                resta sempre a portata di menu.
            </p>
            <div class="scelte-iniziale">
                <label>
                    <input type="radio" name="pagina-iniziale" value="dashboard"
                           :checked="(auth.user?.pagina_iniziale ?? 'dashboard') === 'dashboard'"
                           :disabled="salvandoIniziale"
                           @change="scegliPaginaIniziale('dashboard')" />
                    <span><strong>Dashboard</strong> — scadenze, lavorazioni e cose urgenti di tutti i cantieri</span>
                </label>
                <label>
                    <input type="radio" name="pagina-iniziale" value="kanban"
                           :checked="auth.user?.pagina_iniziale === 'kanban'"
                           :disabled="salvandoIniziale"
                           @change="scegliPaginaIniziale('kanban')" />
                    <span><strong>Kanban</strong> — le cose da fare in studio, in colonna per stato</span>
                </label>
            </div>
        </div>

        <ImpostazioniAccesso @avviso="avviso = $event" />

        <ImpostazioniGiornata v-if="auth.hasModule('giornata')" @avviso="avviso = $event" />
        <ImpostazioniCosePersonali v-if="auth.hasModule('cose_personali')" @avviso="avviso = $event" />

        <div class="card" style="max-width:680px;">
            <h2 style="margin-top:0;">Canali di notifica</h2>
            <p class="muted" style="margin-top:0;">
                Ogni promemoria che ricevi nell'applicazione viene rilanciato su tutti i
                canali attivi qui sotto. L'<strong>email</strong> c'è sempre e va
                all'indirizzo con cui accedi: è il recapito su cui il sistema sa di
                poterti trovare. Gli altri si aggiungono a quello — puoi tenerne più
                d'uno acceso insieme, per esempio ntfy sul telefono e Telegram sul
                computer, o sospenderne uno senza perderne la configurazione.
            </p>

            <ul class="elenco-canali">
                <li v-for="canale in canali" :key="chiaveDi(canale)" :class="{ sospeso: !canale.attivo }">
                    <div class="riga">
                        <div class="chi">
                            <span class="badge badge-grigio">{{ canale.nome_tipo }}</span>
                            <strong>{{ canale.descrizione }}</strong>
                            <span v-if="!canale.attivo" class="badge badge-arancione">Sospeso</span>
                            <span v-else-if="canale.implicito" class="badge badge-verde">Attivo di suo</span>
                        </div>

                        <div class="azioni">
                            <button class="btn btn-light btn-sm" :disabled="provando === chiaveDi(canale)"
                                    @click="prova(canale)">
                                {{ provando === chiaveDi(canale) ? 'Invio…' : 'Prova' }}
                            </button>

                            <!-- Un canale sempre presente non si modifica e non
                                 si elimina — non c'è niente da configurare e
                                 l'indirizzo è quello dell'account — ma si può
                                 sospendere: resta in elenco, spento, e si
                                 riaccende da qui. -->
                            <button class="btn btn-light btn-sm" @click="commuta(canale)">
                                {{ canale.attivo ? 'Sospendi' : 'Riattiva' }}
                            </button>

                            <template v-if="!canale.implicito">
                                <button class="btn btn-light btn-sm" @click="modifica(canale)">Modifica</button>
                                <button class="btn btn-danger btn-sm" @click="elimina(canale)">Elimina</button>
                            </template>
                        </div>
                    </div>

                    <small class="muted stato">
                        <template v-if="canale.implicito">
                            Va all'indirizzo con cui accedi, e non si può cambiare.
                            <template v-if="canale.attivo">
                                È acceso di suo: è il recapito su cui il sistema sa di
                                poterti trovare, e ci arriva <strong>ogni</strong> notifica,
                                promemoria compresi.
                            </template>
                            <template v-else>
                                Sospeso: le notifiche restano nella campanella e sugli altri
                                canali, ma per email non ti arriva più niente — nemmeno i
                                promemoria con la spunta «email dettagliata».
                            </template>
                        </template>
                        <template v-else-if="canale.provato_il">
                            Ultima prova riuscita il {{ quando(canale.provato_il) }}.
                        </template>
                        <template v-else>
                            Mai provato: manda una notifica di prova per sapere se funziona davvero.
                        </template>
                    </small>
                </li>
            </ul>

            <CanaleNotificaForm
                v-if="inModifica"
                :key="`${inModifica.tipo.chiave}-${inModifica.canale?.id ?? 'nuovo'}`"
                :tipo="inModifica.tipo"
                :canale="inModifica.canale"
                @salvato="salvato"
                @annulla="inModifica = null"
            />

            <template v-else>
                <div v-if="scegliTipo" class="scelta-tipo">
                    <p class="muted" style="margin-top:0;">Che canale vuoi aggiungere?</p>
                    <div class="tipi">
                        <button v-for="tipo in tipiAggiungibili" :key="tipo.chiave" class="btn btn-light" @click="nuovo(tipo)">
                            {{ tipo.nome }}
                        </button>
                        <button class="btn btn-light" @click="scegliTipo = false">Annulla</button>
                    </div>
                </div>

                <button v-else class="btn" style="margin-top:12px;" @click="scegliTipo = true">
                    Aggiungi un canale
                </button>
            </template>

            <p class="muted nota">
                La prova è l'unico modo per sapere davvero se un canale funziona: un
                servizio esterno accetta qualunque configurazione gli si salvi addosso e
                fallisce solo al primo invio vero, che senza questa prova arriverebbe di
                notte con un promemoria che serviva.
            </p>
        </div>

        <!-- ============ Il testo della mail dei verbali ============ -->
        <!-- Una sezione per specie di verbale, e solo per chi ha il modulo che
             la riguarda: l'elenco lo decide il server, che i moduli li conosce. -->
        <div v-for="sezione in (testiVerbale?.sezioni ?? [])" :key="sezione.tipo"
             class="card" style="max-width:680px;">
            <!-- La richiesta dei documenti porta il suo titolo e la sua
                 spiegazione: non accompagna un PDF, e la si ritocca a ogni invio. -->
            <h2 style="margin-top:0;">{{ sezione.spiegazione ? sezione.nome : `Mail dei ${sezione.nome.toLowerCase()}` }}</h2>
            <p v-if="sezione.spiegazione" class="muted" style="margin-top:0;">
                {{ sezione.spiegazione }} Vale per tutto lo studio, come i testi dei verbali.
            </p>
            <p v-else class="muted" style="margin-top:0;">
                È il testo che accompagna il PDF quando qualcuno preme «invia». Vale per
                tutto lo studio: la stessa mail, chiunque la mandi — altrimenti allo
                stesso cantiere arrivano tre messaggi scritti in tre modi e chi li legge
                non capisce se parlano della stessa cosa.
            </p>

            <!-- Il campo e l'elenco dei segnaposti servono a **scrivere** il
                 testo: a chi non può cambiarlo si mostra solo come viene, che è
                 la sola cosa che gli serve sapere — parte a suo nome. Un campo
                 grigio e spento era un invito a provare a scriverci. -->
            <div v-if="testiVerbale.modificabile" class="form-field">
                <label :for="`corpo-${sezione.tipo}`">Testo della mail</label>
                <textarea
                    :id="`corpo-${sezione.tipo}`"
                    v-model="bozzeTesto[sezione.tipo]"
                    rows="9"
                    maxlength="5000"
                    :placeholder="sezione.predefinito"
                ></textarea>
                <small class="muted">
                    <template v-if="!sezione.corpo">
                        Vuoto: si usa il testo predefinito, quello che vedi in grigio.
                    </template>
                    <template v-else>
                        Svuotandolo si torna al testo predefinito.
                    </template>
                </small>
            </div>

            <!-- I segnaposti. Si cliccano per copiarli? No: si leggono e si
                 battono. Sono tredici parole, e un pulsante «copia» per ognuna
                 riempirebbe la pagina di pulsanti per risparmiare due secondi. -->
            <div v-if="testiVerbale.modificabile" class="form-field">
                <label>Dati variabili</label>
                <p class="muted" style="margin:0 0 6px; font-size:.85rem;">
                    Scrivili nel testo così come sono: al momento dell'invio diventano i
                    dati {{ sezione.spiegazione ? 'di quel cantiere e di quell\'impresa' : 'di quel verbale' }}. Uno battuto male resta scritto com'è, così te ne
                    accorgi dall'anteprima invece che da una mail già partita.
                </p>
                <ul class="segnaposti">
                    <li v-for="s in (sezione.segnaposti ?? testiVerbale?.segnaposti ?? [])" :key="s.chiave">
                        <code>{{ s.segnaposto }}</code>
                        <span class="muted">{{ s.spiegazione }}</span>
                    </li>
                </ul>
            </div>

            <div class="form-field">
                <label>{{ testiVerbale.modificabile ? 'Come verrà' : 'Il testo che parte a tuo nome' }}</label>
                <p class="muted" style="margin:0 0 6px; font-size:.85rem;">
                    <template v-if="sezione.spiegazione">
                        Con dei dati d'esempio: al momento dell'invio diventano quelli del
                        cantiere e dell'impresa, con l'elenco vero dei suoi documenti.
                    </template>
                    <template v-else-if="testiVerbale.modificabile">
                        Con dei dati d'esempio: le impostazioni si aprono anche quando di
                        verbali non ce n'è ancora nessuno, ed è proprio allora che uno
                        scrive il testo.
                    </template>
                    <template v-else>
                        Con dei dati d'esempio: in un verbale vero diventano quelli di
                        quel cantiere.
                    </template>
                </p>
                <div class="anteprima-mail">{{ sezione.anteprima }}</div>
            </div>

            <div v-if="testiVerbale.modificabile" class="modal-actions" style="justify-content:flex-start;">
                <button class="btn" :disabled="salvandoTesto === sezione.tipo"
                        @click="salvaTestoVerbale(sezione)">
                    {{ salvandoTesto === sezione.tipo ? 'Salvataggio…' : 'Salva' }}
                </button>
                <button class="btn btn-light" @click="riprendiPredefinito(sezione)">
                    Riprendi il testo predefinito
                </button>
            </div>

            <!-- Chi lo gestisce, con nome e indirizzo: a chi vuole una
                 correzione serve una persona a cui chiederla, e la pagina
                 Utenti — dove li troverebbe — non la vede. -->
            <p v-else class="muted nota">
                <template v-if="testiVerbale.gestori?.length">
                    Lo gestisce chi amministra lo studio:
                    <template v-for="(g, i) in testiVerbale.gestori" :key="g.email">
                        <strong>{{ g.nome }}</strong> (<Recapito tipo="email" :valore="g.email" />)<template
                            v-if="i < testiVerbale.gestori.length - 1">, </template>
                    </template>.
                </template>
                <template v-else>
                    Lo gestisce chi amministra lo studio.
                </template>
                È la voce dello studio verso committenti e imprese, e un testo che ognuno
                riscrive a modo suo farebbe arrivare allo stesso cantiere tre mail diverse.
                Qui lo leggi perché è quello che parte a tuo nome quando premi «invia».
            </p>
        </div>
    </div>
</template>

<style scoped>
.email-account { display: block; margin-top: 2px; overflow-wrap: anywhere; }
.dati-studio { display: grid; grid-template-columns: max-content 1fr; gap: 6px 16px; margin: 0; }
.dati-studio dt { font-weight: 600; color: #6b7683; }
.dati-studio dd { margin: 0; overflow-wrap: anywhere; }
.errore-campo { color: #b42318; }

.logo-studio { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.logo-studio img {
    max-height: 56px; max-width: 200px; padding: 6px;
    border: 1px solid #e2e6ec; border-radius: 6px; background: #fff;
}

.scelte-iniziale { display: flex; flex-direction: column; gap: 8px; }
.scelte-iniziale label { display: flex; gap: 8px; align-items: baseline; cursor: pointer; font-weight: normal; }
.scelte-iniziale input { width: auto; flex: none; }

.segnaposti { list-style: none; margin: 0; padding: 0; }
.segnaposti li { display: flex; gap: 10px; align-items: baseline; padding: 2px 0; font-size: .86rem; }
.segnaposti code {
    background: #eef1f5;
    padding: 1px 6px;
    border-radius: 4px;
    font-size: .82rem;
    white-space: nowrap;
    flex: 0 0 auto;
}

/* L'anteprima si legge come una mail, quindi con i suoi a capo: il testo è
   scritto a mano e gli a capo sono parte di come è scritto. */
.anteprima-mail {
    white-space: pre-wrap;
    line-height: 1.55;
    background: #f7f9fc;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 12px 14px;
    font-size: .9rem;
}

.elenco-canali {
    list-style: none;
    margin: 0;
    padding: 0;
}

.elenco-canali li {
    padding: 12px 0;
    border-top: 1px solid var(--border);
}

.elenco-canali li:last-child { border-bottom: 1px solid var(--border); }
.elenco-canali li.sospeso .chi strong { color: #8b95a1; }

.riga {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    justify-content: space-between;
}

.chi {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    min-width: 0;
}

.azioni { display: flex; gap: 6px; flex-wrap: wrap; }
.stato { display: block; margin-top: 4px; }
.vuoto { padding: 10px 0; }

.scelta-tipo {
    border: 1px dashed var(--border);
    border-radius: 8px;
    padding: 14px 16px;
    margin-top: 12px;
}

.tipi { display: flex; gap: 8px; flex-wrap: wrap; }
.nota { margin-bottom: 0; font-size: .85rem; }
</style>
