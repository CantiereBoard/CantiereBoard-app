<script setup>
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import api from '../lib/api';

const auth = useAuthStore();
const router = useRouter();

const email = ref('');
const password = ref('');
const error = ref('');
const loading = ref(false);

// Nella demo pubblica le credenziali stanno qui, con un pulsante per entrare
// con ciascun account: chi arriva vuole provare, non copiare una password.
// Fuori dalla demo `/api/demo` risponde `{ demo: null }` e la pagina resta
// quella di sempre (vedi config/demo.php).
const demo = ref(null);
onMounted(async () => {
    try {
        demo.value = (await api.get('/demo')).data?.demo ?? null;
    } catch (e) {
        demo.value = null;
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
        await auth.login(email.value, password.value);
        // La `home` è la dashboard personale, che non appartiene a nessun
        // modulo. La rotta `dashboard` è quella delle scadenze, del modulo
        // sicurezza: chi non ce l'ha veniva rimbalzato dalla guardia su
        // `moduli`, e chi ce l'aveva atterrava comunque sulla pagina sbagliata.
        router.push({ name: 'home' });
    } catch (e) {
        error.value = e.response?.data?.message || 'Accesso non riuscito.';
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
                <img src="/brand/logo-full.svg" alt="CantiereBoard — L'ERP per i tuoi cantieri" />
            </h1>
            <div v-if="demo" class="login-demo">
                <p class="login-demo-titolo">Demo pubblica</p>
                <p class="login-demo-testo">
                    Prova CantiereBoard con uno di questi account. Li usano tutti i visitatori:
                    non inserire dati veri. Ogni notte alle {{ demo.ora_ripristino }} tutto torna
                    come prima.
                </p>
                <div v-for="a in demo.account" :key="a.email" class="login-demo-account">
                    <div>
                        <strong>{{ a.etichetta }}</strong> · {{ a.nome }}
                        <span class="login-demo-descrizione">{{ a.descrizione }}</span>
                        <code>{{ a.email }}</code> / <code>{{ a.password }}</code>
                    </div>
                    <button type="button" class="btn" :disabled="loading" @click="entraCome(a)">Entra</button>
                </div>
            </div>
            <div class="form-field">
                <label>Email</label>
                <input v-model="email" type="email" required autofocus />
            </div>
            <div class="form-field">
                <label>Password</label>
                <input v-model="password" type="password" required />
            </div>
            <button class="btn" style="width:100%; justify-content:center;" :disabled="loading">
                {{ loading ? 'Accesso…' : 'Accedi' }}
            </button>
            <p v-if="error" class="error">{{ error }}</p>
            <p style="text-align:center; margin-bottom:0;">
                <router-link :to="{ name: 'password-dimenticata' }" class="muted" style="font-size:.9rem;">
                    Password dimenticata?
                </router-link>
            </p>
            <!-- Prima di accedere, non dopo: l'informativa va data a chi sta
                 per consegnare i propri dati, e qui li consegna. -->
            <p class="login-informative">
                <router-link :to="{ name: 'privacy' }">Privacy</router-link>
                ·
                <router-link :to="{ name: 'cookie' }">Cookie</router-link>
            </p>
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
</style>
