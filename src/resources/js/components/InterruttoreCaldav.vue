<script setup>
/**
 * L'interruttore che accende e spegne, in una schermata, le attività degli
 * elenchi collegati (Nextcloud e gli altri server CalDAV). Lo stato e il
 * salvataggio sono di chi lo usa (`useInterruttoreCaldav`): qui c'è solo la
 * casella, uguale in tutte le schermate.
 */
defineProps({ accese: { type: Boolean, required: true } });
defineEmits(['cambia']);
</script>

<template>
    <label class="interruttore-caldav" title="Le attività di Nextcloud e degli altri elenchi CalDAV collegati. La scelta vale solo per questa schermata, e resta.">
        <input type="checkbox" role="switch" :checked="accese" @change="$emit('cambia', $event.target.checked)" />
        <span>Attività di Nextcloud</span>
    </label>
</template>

<style scoped>
.interruttore-caldav {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: .85rem;
    font-weight: 500;
    margin: 0;
    color: #3b4652;
    cursor: pointer;
    white-space: nowrap;
    user-select: none;
}

.interruttore-caldav input { width: auto; margin: 0; }
</style>
