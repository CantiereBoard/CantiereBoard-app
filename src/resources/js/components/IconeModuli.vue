<script setup>
/**
 * I moduli attivi di un utente o di uno studio, come fila di icone.
 *
 * Negli elenchi degli amministratori i nomi per esteso andavano a capo in
 * modo disordinato e allungavano ogni riga: l'icona basta a riconoscere il
 * modulo, e il nome compare passandoci sopra (o col lettore di schermo).
 */
import { computed } from 'vue';

const props = defineProps({
    // Chiavi dei moduli attivi.
    chiavi: { type: Array, default: () => [] },
    // Catalogo { chiave, nome, icona } da cui prendere nome e icona.
    catalogo: { type: Array, default: () => [] },
});

const moduli = computed(() =>
    props.chiavi
        .filter((k) => k !== 'core')
        .map((k) => {
            const m = props.catalogo.find((d) => d.chiave === k);
            return { chiave: k, nome: m?.nome ?? k, icona: m?.icona ?? null };
        })
);
</script>

<template>
    <span v-if="moduli.length" class="icone-moduli">
        <span
            v-for="m in moduli"
            :key="m.chiave"
            class="icona-modulo"
            :title="m.nome"
            :aria-label="m.nome"
            role="img"
        >{{ m.icona || m.nome.charAt(0).toUpperCase() }}</span>
    </span>
    <span v-else class="muted">nessuno</span>
</template>

<style scoped>
.icone-moduli {
    display: inline-flex;
    flex-wrap: wrap;
    gap: 4px;
}
.icona-modulo {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    border-radius: 8px;
    background: #eef1f5;
    font-size: 15px;
    line-height: 1;
    cursor: default;
}
</style>
