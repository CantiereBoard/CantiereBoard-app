<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from './stores/auth';

const auth = useAuthStore();
const router = useRouter();
const route = useRoute();

const loggedIn = computed(() => auth.isAuthenticated);
const showLayout = computed(() => loggedIn.value && !route.meta.public);
const isAdmin = computed(() => auth.isAdmin);

// Il menu mostra solo i moduli attivi. Con un modulo solo, la voce di raccordo
// "Moduli" e le intestazioni di sezione sarebbero rumore: compaiono da due in su.
// La base non conta, è sempre presente.
const moduliConPagina = computed(() => auth.moduliDettaglio.filter((m) => m.rotta && !m.core));
const piuModuli = computed(() => moduliConPagina.value.length > 1);

// Drawer del menu su mobile: chiuso di default, si chiude a ogni navigazione.
const menuOpen = ref(false);
watch(() => route.fullPath, () => { menuOpen.value = false; });

async function logout() {
    await auth.logout();
    router.push({ name: 'login' });
}
</script>

<template>
    <div v-if="showLayout" class="layout" :class="{ 'menu-open': menuOpen }">
        <!-- Barra superiore solo mobile -->
        <header class="topbar">
            <button class="hamburger" @click="menuOpen = true" aria-label="Apri menu">☰</button>
            <span class="topbar-brand"><span class="brand-icon">🧱</span> ERPbunt</span>
        </header>

        <!-- Sfondo cliccabile quando il drawer è aperto -->
        <div class="sidebar-backdrop" @click="menuOpen = false"></div>

        <aside class="sidebar">
            <div class="brand">
                <span class="brand-icon">🧱</span>
                <span>ERPbunt</span>
            </div>
            <nav @click="menuOpen = false">
                <router-link v-if="piuModuli" :to="{ name: 'moduli' }">Moduli</router-link>

                <!-- Anagrafiche condivise: lo stesso cantiere serve a tutti i
                     moduli, quindi sta sopra e fuori da ognuno di essi. -->
                <div v-if="piuModuli" class="nav-sezione">📁 Anagrafiche</div>
                <router-link :to="{ name: 'cantieri' }">Cantieri</router-link>
                <router-link :to="{ name: 'imprese' }">Imprese</router-link>
                <router-link :to="{ name: 'artigiani' }">Artigiani</router-link>

                <!-- Modulo sicurezza cantieri -->
                <template v-if="auth.hasModule('sicurezza')">
                    <div v-if="piuModuli" class="nav-sezione">🦺 Sicurezza</div>
                    <router-link :to="{ name: 'dashboard' }">Dashboard</router-link>
                    <router-link :to="{ name: 'tipi-documento' }">Tipi documento</router-link>
                </template>

                <!-- Modulo pianificazione e Gantt: le voci arrivano con il port -->

                <router-link v-if="isAdmin" :to="{ name: 'utenti' }">Utenti</router-link>
            </nav>
            <div v-if="auth.user" class="user-box">
                {{ auth.user.name }}
                <span class="pill" style="margin-left:6px;">{{ auth.roleLabel }}</span>
            </div>
            <button class="logout" @click="logout">Esci</button>
        </aside>
        <main class="content">
            <router-view />
        </main>
    </div>
    <router-view v-else />
</template>

<style scoped>
/* Intestazione di gruppo nel menu: separa le voci di un modulo dalle altre
   quando i moduli attivi sono più di uno. */
.nav-sezione {
    margin: 14px 0 4px;
    padding: 0 12px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
    opacity: .55;
}
</style>
