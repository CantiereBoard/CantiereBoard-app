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
        router.push({ name: 'dashboard' });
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
            <h1>🧱 CantiereBoard</h1>
            <p class="muted" style="text-align:center; margin-top:-6px;">
                L'ERP per i tuoi cantieri
            </p>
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
        </form>
    </div>
</template>
