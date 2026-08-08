import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';

import Login from '../views/Login.vue';
import Moduli from '../views/Moduli.vue';
import Dashboard from '../views/Dashboard.vue';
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
    { path: '/pub/:token', name: 'pub-cantiere', component: PubCantiere, meta: { public: true } },

    { path: '/moduli', name: 'moduli', component: Moduli },
    { path: '/utenti', name: 'utenti', component: Users, meta: { admin: true } },

    // Modulo sicurezza cantieri
    { path: '/', name: 'dashboard', component: Dashboard, meta: { module: 'sicurezza' } },
    { path: '/cantieri', name: 'cantieri', component: CantieriList, meta: { module: 'sicurezza' } },
    { path: '/cantieri/:id', name: 'cantiere', component: CantiereDetail, props: true, meta: { module: 'sicurezza' } },
    { path: '/imprese', name: 'imprese', component: ImpreseList, meta: { module: 'sicurezza' } },
    { path: '/artigiani', name: 'artigiani', component: ArtigianiList, meta: { module: 'sicurezza' } },
    { path: '/tipi-documento', name: 'tipi-documento', component: DocumentTypes, meta: { module: 'sicurezza' } },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

/**
 * Dove mandare un utente che non può stare dove stava andando.
 *
 * Non è sempre la dashboard: quella appartiene al modulo sicurezza, e chi non
 * ce l'ha finirebbe in un rimbalzo infinito. Si prova con il primo modulo
 * disponibile e si ripiega sull'elenco dei moduli, che è sempre raggiungibile.
 */
function rottaIniziale(auth) {
    if (auth.hasModule('sicurezza')) {
        return { name: 'dashboard' };
    }

    const primo = auth.moduliDettaglio.find((m) => m.rotta);

    return primo ? { name: primo.rotta } : { name: 'moduli' };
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

    // Rotte di un modulo non attivo per questo utente. Il controllo qui è solo
    // di comodità: la vera barriera è il middleware `module:` lato API.
    if (to.meta.module && !auth.hasModule(to.meta.module)) {
        return { name: 'moduli' };
    }
});

export default router;
