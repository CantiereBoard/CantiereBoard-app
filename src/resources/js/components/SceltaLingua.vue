<script setup>
import { useI18n } from 'vue-i18n';
import { LINGUE, cambiaLingua } from '../i18n';

/**
 * La tendina della lingua: nel piè del menu e sulla pagina di accesso, dove
 * serve prima di tutto il resto — chi non legge l'italiano deve poter
 * cambiare lingua prima di capire dove si scrive la password.
 *
 * I nomi delle lingue sono scritti nella lingua stessa («English», non
 * «Inglese»): chi la cerca la riconosce anche se il resto della pagina non
 * lo capisce.
 */
const { locale, t } = useI18n();
</script>

<template>
    <label class="scelta-lingua">
        <span class="sr-only">{{ t('lingua.etichetta') }}</span>
        <span aria-hidden="true">🌐</span>
        <select :value="locale" :aria-label="t('lingua.etichetta')" @change="cambiaLingua($event.target.value)">
            <option v-for="(nome, codice) in LINGUE" :key="codice" :value="codice" :lang="codice">{{ nome }}</option>
        </select>
    </label>
</template>

<style scoped>
.scelta-lingua {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .85rem;
}

.scelta-lingua select {
    width: auto;
    padding: 2px 4px;
    font-size: .85rem;
    background: transparent;
    color: inherit;
    border: 1px solid currentColor;
    border-radius: 6px;
    opacity: .85;
}

.scelta-lingua select option { color: #1d2733; }

.sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0 0 0 0);
    white-space: nowrap;
}
</style>
