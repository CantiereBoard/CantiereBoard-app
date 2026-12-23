<script setup>
import { nextTick, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAuthStore } from '../stores/auth';
import api from '../lib/api';
import SceltaLingua from '../components/SceltaLingua.vue';

const auth = useAuthStore();
const router = useRouter();
const { t } = useI18n();

const email = ref('');
const password = ref('');
// La verifica in due passaggi: compare il campo del codice solo quando il
// server dice che serve, dopo la password giusta.
const serveCodice = ref(false);
const codice = ref('');
const campoCodice = ref(null);
const error = ref('');
const loading = ref(false);

// Nella demo pubblica le credenziali stanno qui, con un pulsante per entrare
// con ciascun account: chi arriva vuole provare, non copiare una password.
// Fuori dalla demo `/api/demo` risponde `{ demo: null }` e la pagina resta
// quella di sempre (vedi config/demo.php).
const demo = ref(null);
// Il link per aprire uno studio compare solo se il server dice che si può
// (ISCRIZIONE_APERTA nel .env): su un'installazione chiusa non c'è.
const iscrizioneAperta = ref(false);
onMounted(async () => {
    try {
        demo.value = (await api.get('/demo')).data?.demo ?? null;
    } catch (e) {
        demo.value = null;
    }
    try {
        iscrizioneAperta.value = (await api.get('/iscrizione')).data?.aperta === true;
    } catch (e) {
        iscrizioneAperta.value = false;
    }
});

function entraCome(account) {
    email.value = account.email;
    password.value = account.password;
    submit();
}

async function submit() {
    error.value = '';
    loading.value = true;
    try {
        const esito = await auth.login(email.value, password.value, serveCodice.value ? codice.value : null);
        if (esito.serveCodice) {
            serveCodice.value = true;
            await nextTick();
            campoCodice.value?.focus();
            return;
        }
        // La `home` è la dashboard personale, che non appartiene a nessun
        // modulo. La rotta `dashboard` è quella delle scadenze, del modulo
        // sicurezza: chi non ce l'ha veniva rimbalzato dalla guardia su
        // `moduli`, e chi ce l'aveva atterrava comunque sulla pagina sbagliata.
        router.push({ name: 'home' });
    } catch (e) {
        error.value = e.response?.data?.errors?.codice?.[0] || e.response?.data?.message || t('login.nonRiuscito');
        codice.value = '';
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <div class="login-wrap">
        <form class="login-card" @submit.prevent="submit">
            <!-- Il logo porta già nome e payoff: ripeterli in testo sarebbe
                 leggerli due volte. Resta un h1 perché la pagina deve avere un
                 titolo, e l'alt lo fornisce a chi non vede l'immagine. -->
            <h1 class="marchio">
                <img src="/brand/logo-full.svg" :alt="t('app.logoAlt')" />
            </h1>
            <div v-if="demo" class="login-demo">
                <p class="login-demo-titolo">{{ t('login.demoTitolo') }}</p>
                <p class="login-demo-testo">{{ t('login.demoTesto', { ora: demo.ora_ripristino }) }}</p>
                <div v-for="a in demo.account" :key="a.email" class="login-demo-account">
                    <div>
                        <strong>{{ a.etichetta }}</strong> · {{ a.nome }}
                        <span class="login-demo-descrizione">{{ a.descrizione }}</span>
                        <code>{{ a.email }}</code> / <code>{{ a.password }}</code>
                    </div>
                    <button type="button" class="btn" :disabled="loading" @click="entraCome(a)">{{ t('login.entra') }}</button>
                </div>
            </div>
            <div class="form-field">
                <label>{{ t('login.email') }}</label>
                <input v-model="email" type="email" required autofocus />
            </div>
            <div class="form-field">
                <label>{{ t('login.password') }}</label>
                <input v-model="password" type="password" required />
            </div>
            <div v-if="serveCodice" class="form-field">
                <label>{{ t('login.codice') }}</label>
                <!-- one-time-code: il telefono propone da sé il codice
                     ricevuto, e i gestori di password sanno che non è la
                     password. -->
                <input ref="campoCodice" v-model="codice" type="text" inputmode="numeric" autocomplete="one-time-code"
                       maxlength="32" required />
                <small class="muted">{{ t('login.codiceAiuto') }}</small>
            </div>
            <button class="btn" style="width:100%; justify-content:center;" :disabled="loading">
                {{ loading ? t('login.accesso') : t('login.accedi') }}
            </button>
            <p v-if="error" class="error">{{ error }}</p>
            <p style="text-align:center; margin-bottom:0;">
                <router-link :to="{ name: 'password-dimenticata' }" class="muted" style="font-size:.9rem;">
                    {{ t('login.dimenticata') }}
                </router-link>
            </p>
            <p v-if="iscrizioneAperta" class="login-iscrizione">
                {{ t('login.nuovoAccount') }}
                <router-link :to="{ name: 'iscrizione' }">{{ t('login.iscriviti') }}</router-link>
            </p>
            <!-- Prima di accedere, non dopo: l'informativa va data a chi sta
                 per consegnare i propri dati, e qui li consegna. -->
            <p class="login-informative">
                <router-link :to="{ name: 'privacy' }">{{ t('app.privacy') }}</router-link>
                ·
                <router-link :to="{ name: 'cookie' }">{{ t('app.cookie') }}</router-link>
            </p>
            <!-- Sotto il modulo e non in un menu: chi non legge l'italiano
                 deve trovarla senza capire il resto della pagina. -->
            <p class="login-lingua"><SceltaLingua /></p>
        </form>
    </div>
</template>

<style scoped>
.login-demo {
    margin: 0 0 18px;
    padding: 12px 14px;
    border-radius: 10px;
    background: #eef6ff;
    border: 1px solid #c6dcf5;
    font-size: .88rem;
    line-height: 1.45;
}
.login-demo-titolo { margin: 0 0 4px; font-weight: 700; color: var(--primary); }
.login-demo-testo { margin: 0 0 10px; color: #3d4955; }
.login-demo-account {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 0;
    border-top: 1px solid #d5e4f4;
}
.login-demo-account > div { flex: 1; min-width: 0; }
.login-demo-descrizione { display: block; color: #55606d; font-size: .82rem; }
.login-demo-account code { font-size: .8rem; word-break: break-all; }
.login-demo-account .btn { flex: 0 0 auto; }
.login-iscrizione { text-align: center; margin: 14px 0 0; font-size: .92rem; }
.login-lingua { text-align: center; margin: 10px 0 0; color: #55606d; }
</style>
