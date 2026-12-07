<script setup>
/**
 * Email e referenti di un'impresa, un artigiano o un tecnico: due elenchi che
 * si allungano quanto serve.
 *
 * Un'impresa vera ha l'amministrazione, il capocantiere e l'ufficio sicurezza,
 * e tre persone da chiamare a seconda di cosa succede. L'etichetta accanto a
 * un indirizzo — «amministrazione», «verbali» — non è un ornamento: è quello che
 * si legge nel verbale quando si sceglie a chi mandarlo.
 *
 * Il componente lavora sugli array che riceve (`v-model:indirizzi` e
 * `v-model:referenti`) e li restituisce interi a ogni modifica: il modulo che lo
 * ospita manda al server l'elenco completo, e il server li riscrive (vedi
 * HaContatti).
 */
const props = defineProps({
    indirizzi: { type: Array, default: () => [] },
    referenti: { type: Array, default: () => [] },
});

const emit = defineEmits(['update:indirizzi', 'update:referenti']);

function cambiaIndirizzo(i, campo, valore) {
    emit('update:indirizzi', props.indirizzi.map((r, j) => (j === i ? { ...r, [campo]: valore } : r)));
}

function aggiungiIndirizzo() {
    emit('update:indirizzi', [...props.indirizzi, { email: '', etichetta: '' }]);
}

function togliIndirizzo(i) {
    const r = props.indirizzi[i];
    if ((r.email || r.etichetta) && !confirm(r.email ? `Togliere l'indirizzo ${r.email}?` : 'Togliere questo indirizzo?')) return;
    emit('update:indirizzi', props.indirizzi.filter((_, j) => j !== i));
}

function cambiaReferente(i, campo, valore) {
    emit('update:referenti', props.referenti.map((r, j) => (j === i ? { ...r, [campo]: valore } : r)));
}

function aggiungiReferente() {
    emit('update:referenti', [...props.referenti, { nome: '', ruolo: '', telefono: '' }]);
}

function togliReferente(i) {
    const r = props.referenti[i];
    if ((r.nome || r.ruolo || r.telefono) && !confirm(r.nome ? `Togliere il referente «${r.nome}»?` : 'Togliere questo referente?')) return;
    emit('update:referenti', props.referenti.filter((_, j) => j !== i));
}
</script>

<template>
    <div class="contatti">
        <div class="form-field">
            <label>Email</label>
            <div v-for="(r, i) in indirizzi" :key="`e${i}`" class="riga riga-email">
                <input :value="r.email" type="email" placeholder="nome@dominio.it" required
                       @input="cambiaIndirizzo(i, 'email', $event.target.value)" />
                <input :value="r.etichetta" maxlength="60" placeholder="a cosa serve (es. amministrazione)"
                       @input="cambiaIndirizzo(i, 'etichetta', $event.target.value)" />
                <button type="button" class="btn btn-light btn-sm togli" :aria-label="`Togli ${r.email || 'questo indirizzo'}`"
                        @click="togliIndirizzo(i)">×</button>
            </div>
            <p v-if="!indirizzi.length" class="muted vuoto">Nessun indirizzo.</p>
            <button type="button" class="btn btn-light btn-sm" @click="aggiungiIndirizzo">+ Email</button>
        </div>

        <div class="form-field">
            <label>Referenti e telefoni</label>
            <div v-for="(r, i) in referenti" :key="`r${i}`" class="riga riga-referente">
                <input :value="r.nome" maxlength="255" placeholder="Nome (facoltativo)"
                       @input="cambiaReferente(i, 'nome', $event.target.value)" />
                <input :value="r.ruolo" maxlength="60" placeholder="Ruolo (es. capocantiere)"
                       @input="cambiaReferente(i, 'ruolo', $event.target.value)" />
                <input :value="r.telefono" maxlength="50" type="tel" placeholder="Telefono"
                       @input="cambiaReferente(i, 'telefono', $event.target.value)" />
                <button type="button" class="btn btn-light btn-sm togli" aria-label="Togli questo referente"
                        @click="togliReferente(i)">×</button>
            </div>
            <p v-if="!referenti.length" class="muted vuoto">Nessun referente.</p>
            <button type="button" class="btn btn-light btn-sm" @click="aggiungiReferente">+ Referente</button>
        </div>
    </div>
</template>

<style scoped>
.riga { display: grid; gap: 6px; align-items: center; margin-bottom: 6px; }
.riga-email { grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr) auto; }
.riga-referente { grid-template-columns: minmax(0, 1fr) minmax(0, .8fr) minmax(0, .8fr) auto; }
.togli { padding: 4px 10px; }
.vuoto { margin: 0 0 6px; font-size: .84rem; }

/* Sul telefono ogni contatto va in colonna: tre caselle affiancate in
   trecento pixel non lasciano leggere nemmeno il segnaposto. */
@media (max-width: 640px) {
    .riga-email, .riga-referente {
        grid-template-columns: minmax(0, 1fr) auto;
        padding-bottom: 6px;
        border-bottom: 1px dashed var(--border);
    }
    .riga-email > input:not(:first-child),
    .riga-referente > input:not(:first-child) { grid-column: 1; }
    .riga > .togli { grid-column: 2; grid-row: 1; }
}
</style>
