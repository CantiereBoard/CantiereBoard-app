<script setup>
import { computed } from 'vue';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();

// Il lanciatore mostra i moduli fra cui scegliere: la base non è una scelta,
// è il tronco comune (cantieri, imprese, artigiani) sempre presente nel menu.
const moduli = computed(() => auth.moduliDettaglio.filter((m) => m.rotta && !m.core));
</script>

<template>
    <div>
        <h1>Moduli</h1>

        <p v-if="auth.organization" class="muted">
            Organizzazione: <strong>{{ auth.organization.nome }}</strong>
        </p>

        <div v-if="moduli.length" class="moduli-griglia">
            <router-link
                v-for="modulo in moduli"
                :key="modulo.chiave"
                :to="{ name: modulo.rotta }"
                class="modulo-card"
            >
                <span class="modulo-icona">{{ modulo.icona }}</span>
                <span class="modulo-nome">{{ modulo.nome }}</span>
                <span class="modulo-descrizione">{{ modulo.descrizione }}</span>
            </router-link>
        </div>

        <div v-else class="card">
            <h2>Nessun modulo attivo</h2>
            <p class="muted">
                Il tuo utente non ha ancora accesso a nessun modulo.
                Chiedi a un amministratore di abilitartene almeno uno dalla
                schermata Utenti.
            </p>
        </div>
    </div>
</template>

<style scoped>
.moduli-griglia {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
    gap: 16px;
    margin-top: 16px;
}

.modulo-card {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 20px;
    border: 1px solid #e2e6ea;
    border-radius: 10px;
    background: #fff;
    text-decoration: none;
    color: inherit;
    transition: border-color .15s, box-shadow .15s;
}

.modulo-card:hover {
    border-color: #2f9e69;
    box-shadow: 0 2px 10px rgba(0, 0, 0, .06);
}

.modulo-icona {
    font-size: 30px;
}

.modulo-nome {
    font-weight: 700;
}

.modulo-descrizione {
    font-size: 13px;
    color: #6b7280;
}
</style>
