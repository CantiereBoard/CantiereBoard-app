<script setup>
import { watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { usaPreferiti } from '../lib/preferiti';

/**
 * I cantieri preferiti, a un clic da qualunque pagina.
 *
 * Sta nel layout, sopra il titolo, e non nella sola dashboard: i preferiti sono
 * i cantieri su cui si torna dieci volte al giorno, e ci si torna da dove si è,
 * non passando ogni volta dalla dashboard. Senza preferiti non occupa spazio.
 */
const auth = useAuthStore();
const route = useRoute();
const { elenco, caricaElenco, azzera } = usaPreferiti();

// Cambiando utente l'elenco è di un altro: si butta e si rilegge.
watch(() => auth.user?.id, (id, prima) => {
    if (prima !== undefined && id !== prima) {
        azzera();
    }
    if (id) {
        caricaElenco();
    }
}, { immediate: true });

/** Il cantiere in cui si è già: si vede acceso, per sapere dove si sta. */
const qui = (id) => route.name === 'cantiere' && String(route.params.id) === String(id);
</script>

<template>
    <nav v-if="elenco.length" class="barra-preferiti" aria-label="Cantieri preferiti">
        <router-link
            v-for="c in elenco"
            :key="c.id"
            class="preferito"
            :class="{ qui: qui(c.id) }"
            :to="{ name: 'cantiere', params: { id: c.id } }"
        >★ {{ c.nome }}</router-link>
    </nav>
</template>

<style scoped>
.barra-preferiti {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 8px;
    margin: -12px 0 14px;
}

.preferito {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 11px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    color: var(--primary);
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
}

.preferito:hover { border-color: var(--arancio-marchio); color: var(--arancio-marchio); }
.preferito.qui { border-color: var(--arancio-marchio); background: var(--arancio-marchio); color: #fff; }

@media (max-width: 768px) {
    .barra-preferiti { margin-top: 0; }
}
</style>
