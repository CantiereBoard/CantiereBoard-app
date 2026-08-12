import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';

import Login from '../views/Login.vue';
import PasswordDimenticata from '../views/PasswordDimenticata.vue';
import ImpostaPassword from '../views/ImpostaPassword.vue';
import Organizzazioni from '../views/Organizzazioni.vue';
import MansioniView from '../views/Mansioni.vue';
import Moduli from '../views/Moduli.vue';
import Impostazioni from '../views/Impostazioni.vue';
import Dashboard from '../views/Dashboard.vue';
import Pianificazione from '../views/Pianificazione.vue';
import PianificazioneCantiere from '../views/PianificazioneCantiere.vue';
import CantieriList from '../views/CantieriList.vue';
import CantiereDetail from '../views/CantiereDetail.vue';
import ImpreseList from '../views/ImpreseList.vue';
import ArtigianiList from '../views/ArtigianiList.vue';
import DocumentTypes from '../views/DocumentTypes.vue';
import Users from '../views/Users.vue';
import PubCantiere from '../views/PubCantiere.vue';

// meta.module = chiave del modulo che deve essere attivo per l'utente.
// Le rotte senza module appartengono alla base e sono sempre raggiungibili.
const routes = [
    { path: '/login', name: 'login', component: Login, meta: { public: true } },
    // Recupero password: pubbliche perché ci arriva chi non riesce ad accedere.
    { path: '/password-dimenticata', name: 'password-dimenticata', component: PasswordDimenticata, meta: { public: true } },
    { path: '/imposta-password', name: 'imposta-password', component: ImpostaPassword, meta: { public: true } },
    { path: '/pub/:token', name: 'pub-cantiere', component: PubCantiere, meta: { public: true } },

    { path: '/moduli', name: 'moduli', component: Moduli },
    { path: '/impostazioni', name: 'impostazioni', component: Impostazioni },
    { path: '/utenti', name: 'utenti', component: Users, meta: { admin: true } },
    { path: '/organizzazioni', name: 'organizzazioni', component: Organizzazioni, meta: { superadmin: true } },

    // Anagrafiche condivise: appartengono alla base, non a un modulo.
    // Lo stesso cantiere serve al modulo sicurezza per i documenti e al modulo
    // gantt per le lavorazioni, quindi non può dipendere da nessuno dei due.
    { path: '/cantieri', name: 'cantieri', component: CantieriList },
    { path: '/cantieri/:id', name: 'cantiere', component: CantiereDetail, props: true },
    { path: '/imprese', name: 'imprese', component: ImpreseList },
    { path: '/artigiani', name: 'artigiani', component: ArtigianiList },
    // Le mansioni descrivono le anagrafiche condivise, quindi stanno nella base;
    // modificarle è da amministratori perché cambia le etichette a tutti.
    { path: '/mansioni', name: 'mansioni', component: MansioniView, meta: { admin: true } },

    // Modulo sicurezza cantieri
    { path: '/', name: 'dashboard', component: Dashboard, meta: { module: 'sicurezza' } },
    { path: '/tipi-documento', name: 'tipi-documento', component: DocumentTypes, meta: { module: 'sicurezza' } },

    // Modulo pianificazione e Gantt
    { path: '/pianificazione', name: 'pianificazione', component: Pianificazione, meta: { module: 'gantt' } },
    {
        path: '/pianificazione/:id',
        name: 'pianificazione-cantiere',
        component: PianificazioneCantiere,
        props: true,
        meta: { module: 'gantt' },
    },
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
function rottaIniziale(auth) {
    if (auth.hasModule('sicurezza')) {
        return { name: 'dashboard' };
    }

    const primo = auth.moduliDettaglio.find((m) => m.rotta && !m.core);

    return primo ? { name: primo.rotta } : { name: 'cantieri' };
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
        return rottaIniziale(auth);
    }

    // Rotte riservate agli amministratori
    if (to.meta.admin && !auth.isAdmin) {
        return rottaIniziale(auth);
    }

    // Rotte che amministrano l'installazione, non un tenant.
    if (to.meta.superadmin && !auth.isSuperadmin) {
        return rottaIniziale(auth);
    }

    // Rotte di un modulo non attivo per questo utente. Il controllo qui è solo
    // di comodità: la vera barriera è il middleware `module:` lato API.
    if (to.meta.module && !auth.hasModule(to.meta.module)) {
        return { name: 'moduli' };
    }
});

export default router;
