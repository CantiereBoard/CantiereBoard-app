<script setup>
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from './stores/auth';
import CampanellaNotifiche from './components/CampanellaNotifiche.vue';
import RicercaGlobale from './components/RicercaGlobale.vue';
import InvitoInstallazione from './components/InvitoInstallazione.vue';
import SegnalaProblema from './components/SegnalaProblema.vue';
import SceltaLingua from './components/SceltaLingua.vue';
import BarraPreferiti from './components/BarraPreferiti.vue';
import api from './lib/api';
import { formatDimensione } from './lib/format';

const auth = useAuthStore();
const { t } = useI18n();

// Nell'interruttore le etichette corte: tre posizioni nella larghezza della barra.
const CORTE = { superadmin: 'Super admin', admin: 'Admin', editor: 'Editor' };
function etichettaModalita(m) {
    return CORTE[m.valore] ?? m.etichetta;
}

// I riferimenti del progetto in fondo al menu. Qui e non nelle traduzioni: gli
// indirizzi sono gli stessi in ogni lingua.
const COLLEGAMENTI = [
    { chiave: 'sito', indirizzo: 'https://cantiereboard.it' },
    { chiave: 'codice', indirizzo: 'https://github.com/CantiereBoard/CantiereBoard-app', github: true },
    { chiave: 'codiceMobile', indirizzo: 'https://github.com/CantiereBoard/CantiereBoard-mobile-app', github: true },
];

const router = useRouter();
const route = useRoute();

const loggedIn = computed(() => auth.isAuthenticated);
const showLayout = computed(() => loggedIn.value && !route.meta.public);
const isAdmin = computed(() => auth.isAdmin);

// La voce di raccordo "Moduli" ha senso solo per chi ne ha più d'uno: con uno
// solo direbbe una cosa che si sa già. La base non conta, è sempre presente.
const moduliConPagina = computed(() => auth.moduliDettaglio.filter((m) => m.rotta && !m.core));
const piuModuli = computed(() => moduliConPagina.value.length > 1);

/**
 * Il gruppo "Configurazione" compare solo se contiene qualcosa.
 *
 * Le sue voci hanno permessi diversi fra loro — i tipi documento li vede chi ha
 * la sicurezza, le mansioni solo gli amministratori — e un'intestazione sopra
 * il vuoto è peggio di nessuna intestazione.
 */
const mostraConfigurazione = computed(() => (
    auth.hasModule('sicurezza') || isAdmin.value || auth.isSuperadmin || piuModuli.value
));

// Drawer del menu su mobile: chiuso di default, si chiude a ogni navigazione.
const menuOpen = ref(false);
watch(() => route.fullPath, () => { menuOpen.value = false; });

/**
 * Lo spazio dello studio, per la barra sotto le impostazioni.
 *
 * Solo se lo studio ha un limite: senza, una percentuale non c'è e resta la
 * voce del riepilogo. Si rilegge cambiando pagina, al più una volta al minuto —
 * è una somma su tutti i file, e basta che si accorga entro poco che un
 * caricamento l'ha fatta salire.
 */
const spazioStudio = ref(null);
const spazioMio = ref(null);
let spazioLettoAlle = 0;

async function leggiSpazio(forza = false) {
    if (!showLayout.value || (!forza && Date.now() - spazioLettoAlle < 60_000)) return;
    spazioLettoAlle = Date.now();

    try {
        const { data } = await api.get('/profilo/spazio');
        spazioStudio.value = data.studio;
        spazioMio.value = data.mio;
    } catch (e) {
        spazioStudio.value = null;
        spazioMio.value = null;
    }
}

watch(showLayout, (visibile) => {
    if (visibile) leggiSpazio(true);
    else { spazioStudio.value = null; spazioMio.value = null; }
}, { immediate: true });
watch(() => route.path, () => leggiSpazio());

const percentualeSpazio = computed(() => {
    const s = spazioStudio.value;
    return s?.quota ? Math.min(100, Math.round((s.usato / s.quota) * 100)) : null;
});

/**
 * L'avviso in cima alla pagina, quando lo spazio supera il 90%.
 *
 * La barra nel menu si scalda, ma sul telefono il menu è chiuso e la barra
 * non la vede nessuno: oltre il 90% manca poco al caricamento rifiutato, e
 * va detto dove lo si legge comunque. Vale il più pieno fra lo studio e il
 * proprio limite, perché è quello che ferma per primo.
 *
 * Si può chiudere, e resta chiuso fino alla prossima sessione del browser —
 * ma solo per la soglia in cui lo si è chiuso: se lo spazio poi finisce del
 * tutto, ricompare.
 */
const SOGLIA_AVVISO_SPAZIO = 0.9;

const avvisoSpazio = computed(() => {
    const candidati = [
        { chi: 'studio', ...spazioStudio.value },
        { chi: 'mio', ...spazioMio.value },
    ].filter((c) => c.quota && c.usato / c.quota > SOGLIA_AVVISO_SPAZIO);

    if (!candidati.length) return null;

    const c = candidati.sort((a, b) => b.usato / b.quota - a.usato / a.quota)[0];
    const finito = c.usato >= c.quota;
    const percentuale = Math.min(100, Math.floor((c.usato / c.quota) * 100));
    const quanto = t('app.spazio.quanto', { usato: formatDimensione(c.usato), quota: formatDimensione(c.quota) });
    const chiave = `${c.chi}${finito ? 'Finito' : 'Quasi'}`;

    return {
        chiave: `${c.chi}:${finito ? 'finito' : 'quasi'}`,
        finito,
        testo: t(`app.spazio.${chiave}`, { quanto, percentuale }),
    };
});

const avvisiSpazioChiusi = ref(JSON.parse(sessionStorage.getItem('avvisiSpazioChiusi') || '[]'));

function chiudiAvvisoSpazio() {
    avvisiSpazioChiusi.value = [...avvisiSpazioChiusi.value, avvisoSpazio.value.chiave];
    sessionStorage.setItem('avvisiSpazioChiusi', JSON.stringify(avvisiSpazioChiusi.value));
}

const mostraAvvisoSpazio = computed(() => (
    avvisoSpazio.value !== null
    && !avvisiSpazioChiusi.value.includes(avvisoSpazio.value.chiave)
    && route.name !== 'spazio'
));

async function logout() {
    await auth.logout();
    router.push({ name: 'login' });
}
</script>

<template>
    <div v-if="showLayout" class="layout" :class="{ 'menu-open': menuOpen }">
        <!-- Barra superiore solo mobile -->
        <header class="topbar">
            <button class="hamburger" @click="menuOpen = true" :aria-label="t('app.apriMenu')">☰</button>
            <!-- Il logo vero, nella variante chiara: la barra è scura, e la
                 scritta del marchio nella sua versione normale è quasi nera.
                 Cliccarlo riporta alla pagina iniziale: è la convenzione che
                 tutti si aspettano da un marchio in cima. -->
            <router-link :to="{ name: 'home' }" class="topbar-logo-link">
                <img class="topbar-logo" src="/brand/logo-full-chiaro.svg"
                     :alt="t('app.logoAlt')" />
            </router-link>
            <!-- Sul telefono il menu è chiuso in un cassetto, e chi arriva in
                 cantiere non deve aprirlo per dire dove si trova: il pulsante
                 sta sempre in vista, dove arriva il pollice. -->
            <router-link :to="{ name: 'in-cantiere' }" class="topbar-in-cantiere"
                         :aria-label="t('nav.inCantiere')" :title="t('nav.inCantiere')">
                📍 <span>{{ t('app.inCantiere') }}</span>
            </router-link>
        </header>

        <!-- Sfondo cliccabile quando il drawer è aperto -->
        <div class="sidebar-backdrop" @click="menuOpen = false"></div>

        <aside class="sidebar">
            <div class="brand">
                <router-link :to="{ name: 'home' }">
                    <img src="/brand/logo-full-chiaro.svg"
                         :alt="t('app.logoAlt')" />
                </router-link>
            </div>
            <!-- Sopra il menu: si cerca prima di sapere in che pagina andare. -->
            <RicercaGlobale />

            <!--
                Il menu è diviso per **quanto spesso si usa una cosa**, non per
                quale modulo la possiede.

                Prima il lavoro di ogni giorno, che comincia sempre da un
                cantiere; poi le anagrafiche, che si aprono quando se ne
                aggiunge una; in fondo la configurazione, che si tocca due volte
                l'anno e solo se si può. Prima "Moduli" era la voce in cima —
                una pagina che si apre di rado — e "Cantieri" stava annegata
                sotto un'intestazione che dice "Anagrafiche", parola che in
                cantiere non significa niente.
            -->
            <nav @click="menuOpen = false">
                <div class="nav-sezione">{{ t('nav.sezioni.lavoro') }}</div>
                <!-- Prima voce e pagina iniziale: risponde a «cosa devo fare
                     adesso», che è la domanda con cui si apre il gestionale. -->
                <router-link :to="{ name: 'mia-dashboard' }">{{ t('nav.dashboard') }}</router-link>
                <!-- Accanto alla dashboard: quella dice cosa c'è da fare, questa
                     quando lo si fa. -->
                <router-link v-if="auth.hasModule('giornata')" :to="{ name: 'mia-giornata' }">{{ t('nav.giornata') }}</router-link>
                <!-- Accanto alla giornata: sono le cose di una persona, fuori dai
                     cantieri, e chi pianifica il giorno le guarda insieme. -->
                <router-link v-if="auth.hasModule('cose_personali')" :to="{ name: 'mie-cose-da-fare' }">{{ t('nav.cosePersonali') }}</router-link>
                <!-- Subito dopo la dashboard: è l'altra domanda con cui si apre
                     il gestionale, quando lo si apre sul posto. -->
                <router-link :to="{ name: 'in-cantiere' }">{{ t('nav.inCantiere') }}</router-link>
                <!-- Voce a sé: è un modo di lavorare, non una parte della
                     dashboard, e chi l'ha scelta come pagina iniziale ci torna
                     da qui. -->
                <router-link v-if="auth.hasModule('kanban')" :to="{ name: 'kanban' }">{{ t('nav.kanban') }}</router-link>
                <router-link :to="{ name: 'cantieri' }">{{ t('nav.cantieri') }}</router-link>
                <!-- Gli stessi cantieri, ma nel tempo: si apre per ritrovare
                     l'anno di un lavoro, non per lavorarci sopra. -->
                <router-link :to="{ name: 'storico-cantieri' }">{{ t('nav.storico') }}</router-link>
                <!-- "Dashboard" non direbbe di quale: è il riepilogo delle
                     scadenze documentali, ed è del modulo sicurezza. -->
                <router-link v-if="auth.hasModule('sicurezza')" :to="{ name: 'dashboard' }">
                    {{ t('nav.scadenze') }}
                </router-link>
                <router-link :to="{ name: 'archivio' }">{{ t('nav.archivio') }}</router-link>
                <!-- Fra il lavoro e non nella configurazione: la libreria si
                     scrive mentre si fanno i piani, non una volta all'anno. -->
                <router-link v-if="auth.hasModule('psc')" :to="{ name: 'libreria-sicurezza' }">
                    {{ t('nav.libreriaPsc') }}
                </router-link>

                <!-- Condivise fra tutti i moduli: lo stesso artigiano porta i
                     documenti alla sicurezza e le lavorazioni al gantt. -->
                <div class="nav-sezione">{{ t('nav.sezioni.anagrafiche') }}</div>
                <router-link :to="{ name: 'imprese' }">{{ t('nav.imprese') }}</router-link>
                <router-link :to="{ name: 'artigiani' }">{{ t('nav.artigiani') }}</router-link>
                <router-link :to="{ name: 'tecnici' }">{{ t('nav.tecnici') }}</router-link>

                <template v-if="mostraConfigurazione">
                    <div class="nav-sezione">{{ t('nav.sezioni.configurazione') }}</div>
                    <router-link v-if="auth.hasModule('sicurezza')" :to="{ name: 'tipi-documento' }">
                        {{ t('nav.tipiDocumento') }}
                    </router-link>
                    <router-link v-if="isAdmin" :to="{ name: 'mansioni' }">{{ t('nav.mansioni') }}</router-link>
                    <router-link v-if="isAdmin" :to="{ name: 'etichette-da-fare' }">
                        {{ t('nav.etichetteDaFare') }}
                    </router-link>
                    <router-link v-if="isAdmin" :to="{ name: 'categorie-note' }">
                        {{ t('nav.categorieNote') }}
                    </router-link>
                    <router-link v-if="piuModuli" :to="{ name: 'moduli' }">{{ t('nav.moduli') }}</router-link>
                    <router-link v-if="isAdmin" :to="{ name: 'utenti' }">{{ t('nav.utenti') }}</router-link>
                    <!-- Il registro chiede due condizioni invece di una: il
                         modulo dice che l'organizzazione lo usa, il ruolo che
                         questa persona può guardare il lavoro degli altri. -->
                    <router-link v-if="isAdmin && auth.hasModule('audit')" :to="{ name: 'audit' }">
                        {{ t('nav.registro') }}
                    </router-link>
                    <router-link v-if="auth.isSuperadmin" :to="{ name: 'organizzazioni' }">
                        {{ t('nav.organizzazioni') }}
                    </router-link>
                </template>

                <div class="nav-sezione">{{ t('nav.sezioni.account') }}</div>
                <!-- Sotto l'account e non fra il lavoro: sono i titoli di chi è
                     collegato, non di un cantiere. -->
                <router-link v-if="auth.hasModule('aggiornamento')" :to="{ name: 'aggiornamento' }">
                    {{ t('nav.aggiornamento') }}
                </router-link>
                <router-link v-if="auth.hasModule('segnalazioni')" :to="{ name: 'segnalazioni' }">{{ t('nav.segnalazioni') }}</router-link>
                <router-link :to="{ name: 'impostazioni' }">{{ t('nav.impostazioni') }}</router-link>
                <!-- Con un limite, la barra di quanto è pieno lo studio; senza,
                     solo la voce per il riepilogo. -->
                <router-link v-if="percentualeSpazio !== null" :to="{ name: 'spazio' }" class="nav-spazio"
                             :title="t('app.spazio.quanto', { usato: formatDimensione(spazioStudio.usato), quota: formatDimensione(spazioStudio.quota) })">
                    <span class="nav-spazio-testo">
                        <span>{{ t('nav.spazioStudio') }}</span>
                        <span>{{ percentualeSpazio }}%</span>
                    </span>
                    <span class="nav-spazio-pista" role="progressbar" :aria-valuenow="percentualeSpazio" aria-valuemin="0" aria-valuemax="100">
                        <span class="nav-spazio-pieno" :class="{ quasi: percentualeSpazio >= 80, pieno: percentualeSpazio >= 95 }"
                              :style="{ width: `${percentualeSpazio}%` }"></span>
                    </span>
                </router-link>
                <router-link v-else :to="{ name: 'spazio' }">{{ t('nav.spazio') }}</router-link>
            </nav>
            <div v-if="auth.user" class="user-box">
                <CampanellaNotifiche />
                <SegnalaProblema v-if="auth.hasModule('segnalazioni')" />
                <span class="user-nome">
                    {{ auth.user.name }}
                    <span class="pill">{{ auth.roleLabel }}</span>
                </span>
            </div>
            <!-- Admin e superadmin scelgono con che ruolo lavorare: il loro, o
                 uno più basso — il superadmin anche da amministratore dello
                 studio. Il ruolo vero non cambia, si torna indietro qui. -->
            <div v-if="auth.puoCambiareModalita" class="modalita" role="group" :aria-label="t('app.ruoloConCuiLavorare')">
                <button v-for="m in auth.modalita" :key="m.valore" type="button"
                        :class="{ attiva: auth.modalitaAttiva === m.valore }"
                        :aria-pressed="auth.modalitaAttiva === m.valore"
                        :title="`${m.etichetta}: ${m.descrizione}`"
                        @click="auth.modalitaAttiva !== m.valore && auth.cambiaModalita(m.valore)">
                    {{ etichettaModalita(m) }}
                </button>
            </div>
            <button class="logout" @click="logout">{{ t('app.esci') }}</button>
            <!-- Il progetto fuori da qui: come sostenerlo, il sito e i due
                 repository. I collegamenti esterni si aprono in una scheda
                 nuova, per non perdere la pagina su cui si stava lavorando. -->
            <div class="progetto" role="group" :aria-label="t('app.progetto.etichetta')">
                <router-link v-if="auth.user?.sostegno_attivo" :to="{ name: 'sostieni' }"
                             class="progetto-bottone progetto-sostieni" @click="menuOpen = false">
                    {{ t('app.sostieni') }}
                </router-link>
                <a v-for="c in COLLEGAMENTI" :key="c.chiave" :href="c.indirizzo" target="_blank" rel="noopener"
                   class="progetto-bottone" :class="{ 'progetto-largo': !c.github }"
                   :title="t(`app.progetto.${c.chiave}Titolo`)">
                    <svg v-if="c.github" viewBox="0 0 16 16" width="14" height="14" fill="currentColor" aria-hidden="true">
                        <path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8z" />
                    </svg>
                    <span v-else aria-hidden="true">🌐</span>
                    {{ t(`app.progetto.${c.chiave}`) }}
                </a>
            </div>
            <!-- In fondo e in piccolo, come in ogni sito: si cercano lì. -->
            <div class="sidebar-informative">
                <router-link :to="{ name: 'privacy' }">{{ t('app.privacy') }}</router-link>
                ·
                <router-link :to="{ name: 'cookie' }">{{ t('app.cookie') }}</router-link>
                <div class="sidebar-lingua"><SceltaLingua /></div>
            </div>
        </aside>
        <main class="content">
            <!-- Nella demo pubblica, sempre: chi entra deve sapere che gli
                 account sono di tutti e che stanotte si azzera. Non si chiude,
                 perché vale per ogni pagina e chi arriva su una pagina interna
                 da un collegamento non è passato dalla pagina di accesso. -->
            <div v-if="auth.user?.demo" class="avviso-demo" role="note">
                <strong>{{ t('app.demo.titolo') }}</strong>
                {{ t('app.demo.testo', { ora: auth.user.demo.ora_ripristino }) }}
            </div>
            <div v-if="mostraAvvisoSpazio" class="avviso-spazio" :class="{ finito: avvisoSpazio.finito }" role="alert">
                <span class="avviso-spazio-icona">⚠</span>
                <span class="avviso-spazio-testo">
                    {{ avvisoSpazio.testo }}
                    <router-link :to="{ name: 'spazio' }">{{ t('app.spazio.vediDove') }}</router-link>
                </span>
                <button type="button" class="avviso-spazio-chiudi" :aria-label="t('app.chiudi')" @click="chiudiAvvisoSpazio">×</button>
            </div>
            <!-- La chiave è il percorso: da un cantiere a un altro (dalla
                 ricerca globale, per esempio) la pagina va rifatta, non solo
                 cambiata di parametro — le pagine leggono i loro dati al
                 montaggio, e senza restava il cantiere di prima con
                 l'indirizzo di quello nuovo. Il percorso e non l'indirizzo
                 intero: cambiare linguetta tocca solo la query, e non deve
                 ricaricare niente. -->
            <!-- I preferiti sopra il titolo di ogni pagina: ci si torna da dove
                 si è, non passando dalla dashboard. -->
            <BarraPreferiti />
            <router-view :key="$route.path" />
        </main>
        <!-- Solo dentro l'app: chi apre il link pubblico di un cantiere non
             e' un utente, e non ha niente da installare. -->
        <InvitoInstallazione />
    </div>
    <router-view v-else />
</template>

<style scoped>
/* Intestazione di gruppo nel menu: dice a che serve il blocco che segue. */
.nav-sezione {
    margin: 14px 0 4px;
    padding: 0 12px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
    opacity: .55;
}

/* Il primo gruppo è attaccato alla ricerca: sopra non ha niente da separare. */
.nav-sezione:first-child { margin-top: 4px; }

/* La barra dello spazio sotto le impostazioni: chiara sul fondo scuro. */
.nav-spazio { display: block; }
.nav-spazio-testo { display: flex; justify-content: space-between; font-size: .82rem; }
.nav-spazio-testo span:last-child { opacity: .75; }
.nav-spazio-pista {
    display: block;
    height: 5px;
    margin-top: 5px;
    border-radius: 3px;
    background: rgba(255, 255, 255, .15);
    overflow: hidden;
}
.nav-spazio-pieno { display: block; height: 100%; border-radius: 3px; background: #4ade80; }
.nav-spazio-pieno.quasi { background: #fbbf24; }
.nav-spazio-pieno.pieno { background: #f87171; }

/* La fascia della demo pubblica: sottile, perché c'è su ogni pagina. */
.avviso-demo {
    margin-bottom: 14px;
    padding: 8px 14px;
    border-radius: 10px;
    background: #eef6ff;
    border: 1px solid #c6dcf5;
    color: #1d3f63;
    font-size: 13.5px;
    line-height: 1.45;
}

/* In cima al contenuto, quando lo spazio supera il 90%. */
.avviso-spazio {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin-bottom: 16px;
    padding: 11px 14px;
    border-radius: 10px;
    background: #fdf3dc;
    border: 1px solid #f1d28a;
    color: #7a4b00;
    font-size: 14px;
    line-height: 1.45;
}
.avviso-spazio.finito { background: #fbe5e3; border-color: #f0b6b0; color: #8f2118; }
.avviso-spazio-icona { flex: 0 0 auto; font-weight: 700; }
.avviso-spazio-testo { flex: 1; }
.avviso-spazio-testo a { margin-left: 4px; color: inherit; font-weight: 600; text-decoration: underline; }
.avviso-spazio-chiudi {
    flex: 0 0 auto;
    background: none;
    border: 0;
    font-size: 20px;
    line-height: 1;
    color: inherit;
    opacity: .65;
    cursor: pointer;
    padding: 0 2px;
}
.avviso-spazio-chiudi:hover { opacity: 1; }

/* A destra nella barra del telefono: il logo occupa il resto. */
.topbar-in-cantiere {
    margin-left: auto;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 6px 10px;
    border: 1px solid rgba(223, 230, 238, .35);
    border-radius: 999px;
    color: #dfe6ee;
    font-size: .85rem;
    font-weight: 600;
    white-space: nowrap;
}

.topbar-in-cantiere.router-link-active { background: rgba(255, 255, 255, .14); }

/* Sui telefoni più stretti resta il segno: la scritta col logo non ci sta. */
@media (max-width: 374px) {
    .topbar-in-cantiere span { display: none; }
}

/* La campanella sta accanto al nome, in fondo alla barra: è l'unico punto
   sempre visibile in ogni pagina. */
.user-box {
    display: flex;
    align-items: center;
    gap: 8px;
}

.user-nome {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
}

.user-nome .pill { margin-left: 4px; }

/* Interruttore a due o tre posizioni sotto il nome, sul fondo scuro della barra. */
.modalita {
    display: flex;
    margin: 2px 12px 6px;
    padding: 2px;
    border-radius: 8px;
    background: rgba(255,255,255,.08);
}

.modalita button {
    flex: 1;
    padding: 5px 8px;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: #aebccb;
    font-size: .78rem;
    font-weight: 600;
    cursor: pointer;
}

.modalita button:hover:not(.attiva) { color: #fff; }

.modalita button.attiva {
    background: var(--primary);
    color: #fff;
    cursor: default;
}

/* I pulsanti del progetto: i due repository affiancati, a tutta riga il resto.
   A capo e non a colonne fisse: quando il menu è lungo la barra di scorrimento
   si prende 15px, e affiancati non ci starebbero più. */
.progetto {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 10px;
}

.progetto-bottone {
    flex: 1 1 auto;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 6px 4px;
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: 8px;
    color: #cdd8e3;
    font-size: .78rem;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
}

.progetto-bottone:hover { background: rgba(255, 255, 255, .1); color: #fff; }
.progetto-bottone svg { flex: 0 0 auto; }
.progetto-largo, .progetto-sostieni { flex-basis: 100%; }

/* L'unico pieno dei quattro: è l'unico che chiede qualcosa. */
.progetto-sostieni { background: #b83256; border-color: #b83256; color: #fff; }
.progetto-sostieni:hover { background: #cf3d64; }
</style>
