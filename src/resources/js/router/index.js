import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';

import Login from '../views/Login.vue';
import Dashboard from '../views/Dashboard.vue';
import CantieriList from '../views/CantieriList.vue';
import CantiereDetail from '../views/CantiereDetail.vue';
import ImpreseList from '../views/ImpreseList.vue';
import ArtigianiList from '../views/ArtigianiList.vue';
import DocumentTypes from '../views/DocumentTypes.vue';
import Users from '../views/Users.vue';
import PubCantiere from '../views/PubCantiere.vue';

const routes = [
    { path: '/login', name: 'login', component: Login, meta: { public: true } },
    { path: '/pub/:token', name: 'pub-cantiere', component: PubCantiere, meta: { public: true } },
    { path: '/', name: 'dashboard', component: Dashboard },
    { path: '/cantieri', name: 'cantieri', component: CantieriList },
    { path: '/cantieri/:id', name: 'cantiere', component: CantiereDetail, props: true },
    { path: '/imprese', name: 'imprese', component: ImpreseList },
    { path: '/artigiani', name: 'artigiani', component: ArtigianiList },
    { path: '/tipi-documento', name: 'tipi-documento', component: DocumentTypes },
    { path: '/utenti', name: 'utenti', component: Users, meta: { admin: true } },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

router.beforeEach(async (to) => {
    const auth = useAuthStore();
    if (!to.meta.public && !auth.isAuthenticated) {
        return { name: 'login' };
    }
    if (auth.isAuthenticated) {
        await auth.ensureUser();
    }
    if (to.name === 'login' && auth.isAuthenticated) {
        return { name: 'dashboard' };
    }
    // Rotte riservate agli amministratori
    if (to.meta.admin && !auth.isAdmin) {
        return { name: 'dashboard' };
    }
});

export default router;
