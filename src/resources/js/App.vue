<script setup>
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from './stores/auth';

const auth = useAuthStore();
const router = useRouter();

const loggedIn = computed(() => auth.isAuthenticated);

async function logout() {
    await auth.logout();
    router.push({ name: 'login' });
}
</script>

<template>
    <div v-if="loggedIn" class="layout">
        <aside class="sidebar">
            <div class="brand">
                <span class="brand-icon">🦺</span>
                <span>Sicurezza Cantieri</span>
            </div>
            <nav>
                <router-link :to="{ name: 'dashboard' }">Dashboard</router-link>
                <router-link :to="{ name: 'cantieri' }">Cantieri</router-link>
                <router-link :to="{ name: 'imprese' }">Imprese</router-link>
                <router-link :to="{ name: 'artigiani' }">Artigiani</router-link>
                <router-link :to="{ name: 'tipi-documento' }">Tipi documento</router-link>
            </nav>
            <button class="logout" @click="logout">Esci</button>
        </aside>
        <main class="content">
            <router-view />
        </main>
    </div>
    <router-view v-else />
</template>
