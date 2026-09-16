<script setup>
import { useAuthStore } from '../stores/auth';

/**
 * Il promemoria per chi amministra l'installazione: un utente non si sposta di
 * organizzazione da qui.
 *
 * Sta nelle pagine Utenti e Organizzazioni perché è lì che viene da cercare il
 * campo che non c'è. Lo vede solo il super amministratore: è l'unico che può
 * lanciare il comando, e a un amministratore di studio direbbe una cosa che
 * non può fare.
 */
const auth = useAuthStore();
</script>

<template>
    <p v-if="auth.isSuperadmin" class="nota-spostamento">
        <strong>Spostare un utente in un'altra organizzazione</strong> non si fa da qui: i suoi
        cantieri, le anagrafiche e i documenti vanno con lui, e se ne occupa il comando da console
        <code>php artisan utente:sposta &lt;email&gt; --verso=&lt;slug&gt;</code>.
        Senza <code>--esegui</code> mostra solo cosa farebbe. Dettagli in
        <code>docs/spostare-un-utente.md</code>.
    </p>
</template>

<style scoped>
.nota-spostamento {
    margin: 0 0 16px;
    padding: 10px 14px;
    border-left: 3px solid var(--primary);
    border-radius: 0 6px 6px 0;
    background: #eef3f9;
    font-size: .86rem;
    color: #44505d;
    line-height: 1.5;
}

.nota-spostamento code {
    padding: 1px 5px;
    border-radius: 4px;
    background: #fff;
    font-size: .82rem;
    overflow-wrap: anywhere;
}
</style>
