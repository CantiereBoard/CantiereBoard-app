<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from './stores/auth';
import CampanellaNotifiche from './components/CampanellaNotifiche.vue';
import RicercaGlobale from './components/RicercaGlobale.vue';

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
            <!-- Sopra il menu: si cerca prima di sapere in che pagina andare. -->
            <RicercaGlobale />

            <nav @click="menuOpen = false">
                <router-link v-if="piuModuli" :to="{ name: 'moduli' }">Moduli</router-link>

                <!-- Anagrafiche condivise: lo stesso cantiere serve a tutti i
                     moduli, quindi sta sopra e fuori da ognuno di essi. -->
                <div v-if="piuModuli" class="nav-sezione">📁 Anagrafiche</div>
                <router-link :to="{ name: 'cantieri' }">Cantieri</router-link>
                <router-link :to="{ name: 'imprese' }">Imprese</router-link>
                <router-link :to="{ name: 'artigiani' }">Artigiani</router-link>
                <router-link v-if="isAdmin" :to="{ name: 'mansioni' }">Mansioni</router-link>

                <!-- Modulo sicurezza cantieri -->
                <template v-if="auth.hasModule('sicurezza')">
                    <div v-if="piuModuli" class="nav-sezione">🦺 Sicurezza</div>
                    <router-link :to="{ name: 'dashboard' }">Dashboard</router-link>
                    <router-link :to="{ name: 'tipi-documento' }">Tipi documento</router-link>
                </template>

                <!-- Modulo pianificazione e Gantt -->
                <template v-if="auth.hasModule('gantt')">
                    <div v-if="piuModuli" class="nav-sezione">📅 Pianificazione</div>
                    <router-link :to="{ name: 'pianificazione' }">Diagrammi di Gantt</router-link>
                </template>

                <div v-if="piuModuli" class="nav-sezione">👤 Account</div>
                <router-link :to="{ name: 'impostazioni' }">Impostazioni</router-link>
                <router-link v-if="isAdmin" :to="{ name: 'utenti' }">Utenti</router-link>
                <router-link v-if="auth.isSuperadmin" :to="{ name: 'organizzazioni' }">Organizzazioni</router-link>
            </nav>
            <div v-if="auth.user" class="user-box">
                <CampanellaNotifiche />
                <span class="user-nome">
                    {{ auth.user.name }}
                    <span class="pill">{{ auth.roleLabel }}</span>
                </span>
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

/* La campanella sta accanto al nome, in fondo alla barra: è l'unico punto
   sempre visibile in ogni pagina. */
.user-box {
    display: flex;
    align-items: center;
    gap: 8px;
}

.user-nome {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
}

.user-nome .pill { margin-left: 4px; }
</style>
