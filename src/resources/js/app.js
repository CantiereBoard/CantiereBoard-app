import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import router from './router';
import { i18n } from './i18n';
import { useAuthStore } from './stores/auth';
import cresce from './lib/cresce';
import { vCitazioni } from './lib/citazioni';
import { avviaStatistiche } from './lib/statistiche';
// Prima di tutto il resto: Chrome annuncia l'installazione mentre l'app carica.
import './lib/installazione';
import './bootstrap.css';

const app = createApp(App);
const pinia = createPinia();

app.use(pinia);
// Le lingue dell'interfaccia: vedi i18n/index.js e docs/traduzioni.md.
app.use(i18n);

// Le textarea che crescono col testo: vedi `lib/cresce.js`.
app.directive('cresce', cresce);
// Le citazioni con @ nei campi di testo: vedi lib/citazioni.js.
app.directive('citazioni', vCitazioni);

// Ripristina la sessione salvata prima di montare il router
const auth = useAuthStore();
auth.restore();

app.use(router);
app.mount('#app');

// Umami, solo se l'installazione l'ha acceso: vedi lib/statistiche.js.
avviaStatistiche();

// Registra il service worker (PWA installabile su Android).
// L'invito a installarla dal telefono e' InvitoInstallazione.vue.
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
