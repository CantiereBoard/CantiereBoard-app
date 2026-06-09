import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import router from './router';
import { useAuthStore } from './stores/auth';
import './bootstrap.css';

const app = createApp(App);
const pinia = createPinia();

app.use(pinia);

// Ripristina la sessione salvata prima di montare il router
const auth = useAuthStore();
auth.restore();

app.use(router);
app.mount('#app');
