<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();
const router = useRouter();

const email = ref('');
const password = ref('');
const error = ref('');
const loading = ref(false);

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
