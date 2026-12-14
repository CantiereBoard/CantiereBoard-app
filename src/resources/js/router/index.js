import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';

import Login from '../views/Login.vue';
import PasswordDimenticata from '../views/PasswordDimenticata.vue';
import Iscrizione from '../views/Iscrizione.vue';
import ImpostaPassword from '../views/ImpostaPassword.vue';
import Organizzazioni from '../views/Organizzazioni.vue';
import MansioniView from '../views/Mansioni.vue';
import EtichetteDaFare from '../views/EtichetteDaFare.vue';
import CategorieNote from '../views/CategorieNote.vue';
import Archivio from '../views/Archivio.vue';
import CambiaPassword from '../views/CambiaPassword.vue';
import MiaDashboard from '../views/MiaDashboard.vue';
import Kanban from '../views/Kanban.vue';
import MiaGiornata from '../views/MiaGiornata.vue';
import CosePersonali from '../views/CosePersonali.vue';
import Notifiche from '../views/Notifiche.vue';
import Moduli from '../views/Moduli.vue';
import Audit from '../views/Audit.vue';
import Impostazioni from '../views/Impostazioni.vue';
import Spazio from '../views/Spazio.vue';
import Aggiornamento from '../views/Aggiornamento.vue';
import Dashboard from '../views/Dashboard.vue';
import CantieriList from '../views/CantieriList.vue';
import TimelineCantieri from '../views/TimelineCantieri.vue';
import CantiereDetail from '../views/CantiereDetail.vue';
import ImpreseList from '../views/ImpreseList.vue';
import ArtigianiList from '../views/ArtigianiList.vue';
import TecniciList from '../views/TecniciList.vue';
import DocumentTypes from '../views/DocumentTypes.vue';
import Users from '../views/Users.vue';
import PubCantiere from '../views/PubCantiere.vue';
import PubGantt from '../views/PubGantt.vue';
import PubDisegno from '../views/PubDisegno.vue';
import LayoutPubblico from '../views/LayoutPubblico.vue';
import SonoInCantiere from '../views/SonoInCantiere.vue';
import InCantiere from '../views/InCantiere.vue';
import LibreriaSicurezza from '../views/LibreriaSicurezza.vue';
import Segnalazioni from '../views/Segnalazioni.vue';
import InformativaPrivacy from '../views/InformativaPrivacy.vue';
import InformativaCookie from '../views/InformativaCookie.vue';
import SostieniProgetto from '../views/SostieniProgetto.vue';

// meta.module = chiave del modulo che deve essere attivo per l'utente.
// Le rotte senza module appartengono alla base e sono sempre raggiungibili.
const routes = [
    { path: '/login', name: 'login', component: Login, meta: { public: true } },
    // Recupero password: pubbliche perché ci arriva chi non riesce ad accedere.
    { path: '/password-dimenticata', name: 'password-dimenticata', component: PasswordDimenticata, meta: { public: true } },
    { path: '/imposta-password', name: 'imposta-password', component: ImpostaPassword, meta: { public: true } },
    // Aprire uno studio da soli. La pagina c'è sempre e chiede al server se
    // l'iscrizione è aperta (ISCRIZIONE_APERTA): chiusa, lo dice e basta.
    { path: '/iscrizione', name: 'iscrizione', component: Iscrizione, meta: { public: true } },

    // **Le pagine pubbliche stanno tutte qui sotto**, e non per ordine: la
    // rotta madre è la cornice con la testata e il piede di CantiereBoard (vedi
    // LayoutPubblico). Una pagina pubblica nuova si aggiunge fra i figli, e ha
    // la stessa testata delle altre senza che nessuno debba ricordarselo.
    // `meta.public` sta sulla madre e i figli lo ereditano.
    {
        path: '/pub',
        component: LayoutPubblico,
        meta: { public: true },
        children: [
            // Il programma dei lavori di un diagramma pubblicato. Ha un
            // segmento suo rispetto alla pagina del cantiere: i due token sono
            // diversi e si revocano separatamente.
            { path: 'gantt/:token', name: 'pub-gantt', component: PubGantt },
            // Una tavola mandata con un link in sola lettura. `nuda`: la
            // cornice si fa da parte, perché sul telefono la tavola vuole
            // tutto lo schermo (vedi LayoutPubblico).
            { path: 'disegno/:token', name: 'pub-disegno', component: PubDisegno, meta: { nuda: true } },
            { path: ':token', name: 'pub-cantiere', component: PubCantiere },

            // Le informative: pubbliche perché si leggono anche senza account,
            // e con la stessa cornice delle altre pagine pubbliche. Il percorso
            // assoluto le tiene fuori da /pub: «/privacy» è l'indirizzo che
            // chiunque si aspetta, e si scrive a memoria.
            { path: '/privacy', name: 'privacy', component: InformativaPrivacy, meta: { informativa: true } },
            { path: '/cookie', name: 'cookie', component: InformativaCookie, meta: { informativa: true } },
            // Pubblica per la stessa ragione delle informative: si linka dal
            // README e dal sito, e la legge anche chi il programma non lo usa.
            { path: '/sostieni', name: 'sostieni', component: SostieniProgetto, meta: { informativa: true } },
        ],
    },


    // La pagina iniziale è personale e non appartiene a nessun modulo: esiste
    // per chiunque, anche per chi ha solo il gantt.
    //
    // «/» è la pagina iniziale, e ognuno sceglie dalle impostazioni quale: la
    // dashboard o il kanban dello studio. La dashboard ha anche un indirizzo
    // suo, perché la voce di menu deve portare lì e non alla pagina iniziale —
    // per chi ha scelto il kanban sarebbero due voci per la stessa pagina.
    {
        path: '/',
        name: 'home',
        component: MiaDashboard,
        beforeEnter: () => {
            const auth = useAuthStore();
            // Solo con il modulo: chi l'ha perso torna alla dashboard invece
            // di rimbalzare sulla pagina dei moduli a ogni apertura.
            if (auth.user?.pagina_iniziale === 'kanban' && auth.hasModule('kanban')) {
                return { name: 'kanban' };
            }

            // Sempre a un indirizzo che dice dov'è: così anche la voce di menu
            // della dashboard si accende quando ci si atterra.
            return { name: 'mia-dashboard' };
        },
    },
    { path: '/dashboard', name: 'mia-dashboard', component: MiaDashboard },
    // Le cose da fare in studio di tutti i cantieri, in colonna per stato.
    { path: '/kanban', name: 'kanban', component: Kanban, meta: { module: 'kanban' } },
    // Il foglio dell'agenda di oggi, ora per ora. `?data=` per gli altri giorni.
    { path: '/la-mia-giornata', name: 'mia-giornata', component: MiaGiornata, meta: { module: 'giornata' } },
    // Le cose da fare che non riguardano un cantiere, con gli elenchi di
    // Nextcloud o di un altro server CalDAV collegati.
    { path: '/le-mie-cose-da-fare', name: 'mie-cose-da-fare', component: CosePersonali, meta: { module: 'cose_personali' } },
    // «Sono in cantiere»: prima si sceglie dove si è, poi si vede il cantiere
    // dal lato della figura che vi si ricopre. Nessun modulo, come la
    // dashboard: le cose da fare del direttore lavori sono della base, e il
    // lato della sicurezza la pagina lo mostra solo a chi ha il modulo.
    { path: '/in-cantiere', name: 'in-cantiere', component: SonoInCantiere },
    { path: '/in-cantiere/:id', name: 'in-cantiere-cantiere', component: InCantiere, props: true },
    // Ci si arriva per scelta, o perché il sistema chiede di rifare la
    // password: nel secondo caso la guardia qui sotto non lascia uscire.
    { path: '/cambia-password', name: 'cambia-password', component: CambiaPassword },
    { path: '/moduli', name: 'moduli', component: Moduli },
    // Le notifiche non appartengono a un modulo: nascono dalla pianificazione,
    // ma una già recapitata deve restare leggibile anche se quel modulo viene
    // spento — la stessa ragione per cui l'API sta fuori dai moduli.
    { path: '/notifiche', name: 'notifiche', component: Notifiche },
    { path: '/impostazioni', name: 'impostazioni', component: Impostazioni },
    // Lo spazio occupato dai file: di tutti, perché ognuno ha il suo; a chi
    // amministra mostra anche quello dello studio intero.
    { path: '/spazio', name: 'spazio', component: Spazio },
    // I crediti di aggiornamento del coordinatore: una pagina della persona,
    // non di un cantiere, e di un modulo che non tutti hanno.
    { path: '/aggiornamento', name: 'aggiornamento', component: Aggiornamento, meta: { module: 'aggiornamento' } },
    { path: '/utenti', name: 'utenti', component: Users, meta: { admin: true } },
    // Il registro delle attività: modulo `audit` e soli amministratori, le
    // stesse due condizioni dell'API. Qui il controllo è di comodità — evita di
    // mostrare una pagina che poi si rifiuta di caricare — mentre la barriera
    // vera resta il middleware lato server.
    { path: '/audit', name: 'audit', component: Audit, meta: { module: 'audit', admin: true } },
    { path: '/organizzazioni', name: 'organizzazioni', component: Organizzazioni, meta: { superadmin: true } },

    // Anagrafiche condivise: appartengono alla base, non a un modulo.
    // Lo stesso cantiere serve al modulo sicurezza per i documenti e al modulo
    // gantt per le lavorazioni, quindi non può dipendere da nessuno dei due.
    { path: '/cantieri', name: 'cantieri', component: CantieriList },
    // Lo storico su una linea del tempo: gli stessi cantieri dell'elenco, messi
    // in fila per quando sono stati fatti invece che per nome. Nessun modulo:
    // le date di apertura e chiusura stanno sull'anagrafica, e i
    // cronoprogrammi fanno solo da ripiego per chi ce li ha.
    { path: '/storico', name: 'storico-cantieri', component: TimelineCantieri },
    { path: '/cantieri/:id', name: 'cantiere', component: CantiereDetail, props: true },
    { path: '/imprese', name: 'imprese', component: ImpreseList },
    { path: '/artigiani', name: 'artigiani', component: ArtigianiList },
    // La terza anagrafica: chi firma invece di posare. Come le altre due non
    // appartiene a nessun modulo — la sicurezza non li conta, il gantt gli
    // assegna le pratiche — ma sta nella base perché è il cantiere ad averli.
    { path: '/tecnici', name: 'tecnici', component: TecniciList },
    // Le mansioni descrivono le anagrafiche condivise, quindi stanno nella base;
    // modificarle è da amministratori perché cambia le etichette a tutti.
    { path: '/mansioni', name: 'mansioni', component: MansioniView, meta: { admin: true } },
    // Le etichette delle cose da fare in studio: nella base come le mansioni —
    // le cose da fare non appartengono a nessun modulo — e per amministratori,
    // perché l'elenco è di tutta l'organizzazione.
    { path: '/etichette-da-fare', name: 'etichette-da-fare', component: EtichetteDaFare, meta: { admin: true } },
    // Le categorie delle note di cantiere: anche le note sono della base, e
    // l'elenco, come quello delle etichette, è dello studio.
    { path: '/categorie-note', name: 'categorie-note', component: CategorieNote, meta: { admin: true } },
    // L'archivio raccoglie ciò che è stato messo da parte: sta nella base
    // perché riguarda le anagrafiche condivise.
    { path: '/archivio', name: 'archivio', component: Archivio },

    // Modulo sicurezza cantieri
    // Era la pagina iniziale; adesso la home è personale e questa ha un
    // indirizzo suo, che dice anche cosa contiene.
    { path: '/scadenze', name: 'dashboard', component: Dashboard, meta: { module: 'sicurezza' } },
    { path: '/tipi-documento', name: 'tipi-documento', component: DocumentTypes, meta: { module: 'sicurezza' } },

    // Modulo PSC e fascicolo: la libreria dello studio. Il piano di ogni
    // cantiere sta invece in una linguetta della sua scheda.
    // Modulo segnalazioni: lo stato di quelle fatte. Si scrivono dal pulsante
    // 🐞 accanto alla campanella, da qualunque pagina.
    { path: '/segnalazioni', name: 'segnalazioni', component: Segnalazioni, meta: { module: 'segnalazioni' } },

    { path: '/libreria-sicurezza', name: 'libreria-sicurezza', component: LibreriaSicurezza, meta: { module: 'psc' } },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

/**
 * Dove mandare un utente che non può stare dove stava andando.
 *
 * Non è sempre la dashboard: quella appartiene al modulo sicurezza, e chi non
 * ce l'ha finirebbe in un rimbalzo infinito. L'elenco cantieri è della base,
 * quindi è sempre raggiungibile e fa da ripiego naturale.
 */
/**
 * Dove si finisce quando non si sa dove andare.
 *
 * Sempre la pagina personale: non dipende da nessun modulo, e risponde alla
 * domanda che uno si fa aprendo l'applicazione. Prima si atterrava sulla
 * dashboard della sicurezza, che per chi ha solo il gantt non esisteva
 * nemmeno.
 */
function rottaIniziale() {
    return { name: 'home' };
}

router.beforeEach(async (to) => {
    const auth = useAuthStore();

    if (!to.meta.public && !auth.isAuthenticated) {
        return { name: 'login' };
    }

    if (auth.isAuthenticated) {
        await auth.ensureUser();
    }

    if (to.name === 'login' && auth.isAuthenticated) {
        return rottaIniziale();
    }

    // **Password da rifare: non si va da nessun'altra parte.** Il server la
    // pensa allo stesso modo e risponde 423 a tutto il resto (vedi
    // EnsurePasswordAggiornata): questa è la cortesia, quella è la regola.
    if (auth.isAuthenticated && auth.user?.deve_cambiare_password && to.name !== 'cambia-password') {
        return { name: 'cambia-password' };
    }

    // Rotte riservate agli amministratori
    if (to.meta.admin && !auth.isAdmin) {
        return rottaIniziale();
    }

    // Rotte che amministrano l'installazione, non un tenant.
    if (to.meta.superadmin && !auth.isSuperadmin) {
        return rottaIniziale();
    }

    // Rotte di un modulo non attivo per questo utente. Il controllo qui è solo
    // di comodità: la vera barriera è il middleware `module:` lato API.
    if (to.meta.module && !auth.hasModule(to.meta.module)) {
        return { name: 'moduli' };
    }
});

export default router;
