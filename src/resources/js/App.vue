<script setup>
import { computed } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from './stores/auth';

const auth = useAuthStore();
const router = useRouter();
const route = useRoute();

const loggedIn = computed(() => auth.isAuthenticated);
const showLayout = computed(() => loggedIn.value && !route.meta.public);
const isAdmin = computed(() => auth.isAdmin);

async function logout() {
    await auth.logout();
    router.push({ name: 'login' });
}
</script>

<template>
    <div v-if="showLayout" class="layout">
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
                <router-link v-if="isAdmin" :to="{ name: 'utenti' }">Utenti</router-link>
            </nav>
            <div v-if="auth.user" class="user-box">
                {{ auth.user.name }}<span v-if="isAdmin" class="pill" style="margin-left:6px;">admin</span>
            </div>
            <button class="logout" @click="logout">Esci</button>
        </aside>
        <main class="content">
            <router-view />
        </main>
    </div>
    <router-view v-else />
</template>
