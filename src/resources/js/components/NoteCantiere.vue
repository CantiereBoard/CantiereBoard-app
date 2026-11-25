<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { richiama } from '../lib/richiamo';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import TestoFormattato from './TestoFormattato.vue';
import SceltaFile from './SceltaFile.vue';
import ElencoAllegati from './ElencoAllegati.vue';
import { haFormattazione } from '../lib/formattazione';

/**
 * Il taccuino del cantiere: quello che succede e va ricordato.
 *
 * Non è la `descrizione` del cantiere, che dice cos'è e si riscrive di rado —
 * qui si aggiunge, e ogni nota porta una data e un nome.
 *
 * ## Divise per categoria
 *
 * Ogni nota dice di che si tratta — appunto, rilievo, e le categorie che lo
 * studio aggiunge in Configurazione — e si leggono divise così: i rilievi tutti
 * insieme quando si disegna, gli appunti quando si telefona. La scelta è
 * obbligatoria e non ha un valore già messo: una categoria proposta in partenza
 * finirebbe su tutte le note di chi non guarda.
 *
 * Dopo il salvataggio la categoria resta quella: chi fa un rilievo ne scrive
 * dieci di fila.
 *
 * ## Con i file
 *
 * Foto scattate sul momento o dalla galleria, PDF e gli altri formati di un
 * cantiere, più d'uno per volta. Con almeno un file il testo può mancare: un
 * rilievo a volte è solo una serie di scatti.
 */
const props = defineProps({
    cantiereId: { type: [String, Number], required: true },
});

const auth = useAuthStore();

const note = ref([]);
const categorie = ref([]);
const caricate = ref(false);

const categoria = ref(null);
const testo = ref('');
const file = ref([]);
const salvando = ref(false);
const avanzamento = ref(null); // percentuale dell'invio, quando ci sono file
const errore = ref('');

/** Quale pila guardare: `null` le mostra tutte, una dopo l'altra. */
const filtro = ref(null);

async function carica() {
    const [n, c] = await Promise.all([
        api.get(`/cantieri/${props.cantiereId}/note`),
        api.get(`/cantieri/${props.cantiereId}/categorie-nota`),
    ]);
    note.value = n.data;
    categorie.value = c.data;
    caricate.value = true;
}

const route = useRoute();

// Arrivati da un collegamento a una nota precisa (la cronologia delle foto):
// la si mostra, senza filtri che la nascondano.
onMounted(async () => {
    await carica();

    if (route.query.nota) {
        filtro.value = null;
        richiama(`[data-nota="${Number(route.query.nota)}"]`);
    }
});

const pronta = computed(() => categoria.value !== null && (testo.value.trim() !== '' || file.value.length > 0));

const perCategoria = computed(() => {
    const pile = categorie.value.map((c) => ({ ...c, note: note.value.filter((n) => n.categoria?.id === c.id) }));

    // Una nota con una categoria che non è fra quelle dello studio — arrivata
    // da un cantiere spostato prima che le categorie si abbinassero — non deve
    // sparire: va in una pila sua, in fondo.
    const note_senza = note.value.filter((n) => !categorie.value.some((c) => c.id === n.categoria?.id));
    if (note_senza.length) pile.push({ id: 'senza', nome: 'Senza categoria', icona: '', colore: '#8b95a1', note: note_senza });

    return pile;
});

const pileVisibili = computed(() => perCategoria.value
    .filter((p) => p.note.length)
    .filter((p) => filtro.value === null || p.id === filtro.value));

async function aggiungi() {
    if (!pronta.value || salvando.value) return;

    salvando.value = true;
    errore.value = '';
    avanzamento.value = file.value.length ? 0 : null;

    try {
        const modulo = new FormData();
        modulo.append('categoria_nota_id', categoria.value);
        modulo.append('testo', testo.value.trim());
        for (const f of file.value) modulo.append('allegati[]', f);

        const { data } = await api.post(`/cantieri/${props.cantiereId}/note`, modulo, {
            // Da un telefono in cantiere dieci foto ci mettono: un numero che
            // sale dice che sta andando, e trattiene dal premere di nuovo.
            onUploadProgress: (e) => {
                if (e.total) avanzamento.value = Math.round((e.loaded / e.total) * 100);
            },
        });

        // In cima: l'elenco è dalla più recente, come lo manda il server.
        note.value.unshift(data);
        testo.value = '';
        file.value = [];
        // Si mostra la pila dove è finita, se se ne guardava un'altra: la nota
        // appena scritta che non si vede sembra non salvata.
        if (filtro.value !== null && filtro.value !== data.categoria?.id) filtro.value = null;
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : (e.response?.data?.message || 'Nota non salvata.');
    } finally {
        salvando.value = false;
        avanzamento.value = null;
    }
}

async function elimina(nota) {
    const conFile = nota.allegati?.length
        ? ` Se ne andranno anche ${nota.allegati.length === 1 ? 'il file allegato' : `i ${nota.allegati.length} file allegati`}.`
        : '';

    if (!confirm(`Eliminare questa nota?${conFile}`)) return;

    try {
        await api.delete(`/cantieri/${props.cantiereId}/note/${nota.id}`);
        note.value = note.value.filter((n) => n.id !== nota.id);
    } catch (e) {
        alert(e.response?.data?.message || 'Nota non eliminata.');
    }
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '';
}
</script>

<template>
    <div class="card">
        <h3 style="margin-top:0;">Note</h3>
        <p class="muted" style="margin-top:0;">
            Il taccuino del cantiere: quello che succede e va ricordato. Le vede
            chiunque abbia accesso al cantiere. Una nota non si modifica — si
            elimina e se ne scrive un'altra, così la data racconta le cose come
            sono andate.
        </p>

        <form class="nuova-nota" @submit.prevent="aggiungi">
            <div class="form-field" style="margin-bottom:8px;">
                <label>Di che nota si tratta? *</label>
                <div v-if="categorie.length" class="categorie" role="radiogroup" aria-label="Categoria della nota">
                    <button v-for="c in categorie" :key="c.id" type="button"
                            class="categoria" role="radio"
                            :class="{ scelta: categoria === c.id }"
                            :aria-checked="categoria === c.id"
                            :style="{ '--colore': c.colore }"
                            @click="categoria = c.id">
                        <span v-if="c.icona">{{ c.icona }}</span> {{ c.nome }}
                    </button>
                </div>
                <p v-else-if="caricate" class="muted" style="margin:0;">
                    Lo studio non ha ancora categorie per le note: senza, non se ne possono scrivere.
                    <router-link v-if="auth.isAdmin" :to="{ name: 'categorie-note' }">Creale in Configurazione</router-link>
                    <template v-else>Chiedi a chi amministra lo studio di crearle.</template>
                </p>
            </div>

            <textarea
                v-model="testo"
                v-cresce
                v-citazioni="cantiereId"
                rows="4"
                maxlength="5000"
                placeholder="Il committente ha chiesto di spostare il ponteggio…"
            ></textarea>

            <p class="muted aiuto-formato">
                Puoi usare <code>**grassetto**</code>, <code>*corsivo*</code>, titoli
                (righe che cominciano con <code>#</code>, <code>##</code> o <code>###</code>)
                ed elenchi: righe che cominciano con <code>-</code> oppure con <code>1.</code>
                Con <code>@</code> citi qualcuno dell'anagrafica del cantiere: rileggendo, un tocco sul nome dà i recapiti.
            </p>

            <!-- L'anteprima compare solo quando c'è qualcosa da vedere: per
                 un appunto semplice ripeterebbe la casella qui sopra. -->
            <div v-if="haFormattazione(testo)" class="anteprima-nota">
                <small class="muted">Anteprima</small>
                <TestoFormattato class="nota-testo" :testo="testo" />
            </div>

            <SceltaFile v-model="file" :disabled="salvando">
                <button class="btn btn-sm aggiungi" :disabled="!pronta || salvando"
                        :title="categoria === null ? 'Scegli prima di che nota si tratta' : ''">
                    <template v-if="salvando">
                        {{ avanzamento !== null && avanzamento < 100 ? `Invio… ${avanzamento}%` : 'Salvataggio…' }}
                    </template>
                    <template v-else>Aggiungi nota</template>
                </button>
            </SceltaFile>

            <small v-if="categoria === null && (testo.trim() || file.length)" class="muted promemoria">
                Scegli di che nota si tratta per poterla aggiungere.
            </small>
            <p v-if="errore" class="error">{{ errore }}</p>
        </form>

        <p v-if="caricate && !note.length" class="muted">Nessuna nota su questo cantiere.</p>

        <template v-else-if="note.length">
            <!-- Le pile, con quante note ha ciascuna: si sceglie quale guardare,
                 o si leggono tutte una sotto l'altra. -->
            <div class="filtri" role="tablist" aria-label="Quali note mostrare">
                <button type="button" class="filtro" :class="{ attivo: filtro === null }" @click="filtro = null">
                    Tutte <span class="muted">{{ note.length }}</span>
                </button>
                <button v-for="p in perCategoria.filter((x) => x.note.length)" :key="p.id" type="button"
                        class="filtro" :class="{ attivo: filtro === p.id }" @click="filtro = p.id">
                    <span v-if="p.icona">{{ p.icona }}</span> {{ p.nome }} <span class="muted">{{ p.note.length }}</span>
                </button>
            </div>

            <section v-for="p in pileVisibili" :key="p.id" class="pila">
                <h4 :style="{ '--colore': p.colore }">
                    <span v-if="p.icona">{{ p.icona }}</span> {{ p.nome }}
                    <span class="muted conteggio">{{ p.note.length }}</span>
                </h4>
                <ul class="note">
                    <li v-for="n in p.note" :key="n.id" :data-nota="n.id">
                        <TestoFormattato v-if="n.testo" class="nota-testo" :testo="n.testo" />
                        <ElencoAllegati :allegati="n.allegati" />
                        <div class="nota-piede">
                            <small class="muted">
                                {{ n.autore ?? 'utente eliminato' }} · {{ quando(n.creata_il) }}
                            </small>
                            <button v-if="n.eliminabile" class="btn btn-danger btn-sm" @click="elimina(n)">
                                Elimina
                            </button>
                        </div>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>

<style scoped>
.nuova-nota { margin-bottom: 16px; }

.nuova-nota textarea {
    width: 100%;
    resize: vertical;
    margin-bottom: 4px;
}

/* Sul telefono due righe sono un francobollo: la tastiera si prende mezzo
   schermo e quello che si è scritto sparisce subito sopra il bordo. Qui il
   campo parte più alto; `v-cresce` lo allunga comunque oltre, se serve. */
@media (max-width: 640px) {
    .nuova-nota textarea { min-height: 9em; }
}

.categorie { display: flex; flex-wrap: wrap; gap: 6px; }

/* La categoria scelta si riempie del suo colore; le altre ne hanno solo il
   bordo. Così si vede quale è scelta, e si riconoscono lo stesso. */
.categoria {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 12px;
    border-radius: 999px;
    border: 1.5px solid var(--colore);
    background: #fff;
    color: var(--colore);
    font-size: .88rem;
    font-weight: 600;
    cursor: pointer;
}
.categoria.scelta { background: var(--colore); color: #fff; }

.aggiungi { margin-left: auto; }
.promemoria { display: block; margin-top: 4px; }

/* I segni da scrivere, mostrati come si scrivono. */
.aiuto-formato { margin: 0 0 8px; font-size: .82rem; }
.aiuto-formato code { background: #eef1f5; padding: 1px 4px; border-radius: 3px; }

.anteprima-nota {
    margin: 0 0 10px;
    padding: 8px 12px;
    border: 1px dashed var(--border);
    border-radius: 6px;
}
.anteprima-nota > small { display: block; margin-bottom: 4px; font-size: .75rem; }

.filtri { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 6px; }

.filtro {
    padding: 4px 12px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: #fff;
    font-size: .86rem;
    cursor: pointer;
}
.filtro.attivo { border-color: var(--primary); box-shadow: inset 0 0 0 1px var(--primary); font-weight: 600; }
.filtro .muted { margin-left: 3px; font-weight: 400; }

.pila h4 {
    margin: 16px 0 0;
    padding: 0 0 6px 10px;
    border-left: 4px solid var(--colore);
    font-size: .95rem;
}
.pila .conteggio { font-weight: 400; margin-left: 4px; }

.note { list-style: none; margin: 0; padding: 0; }

.note li {
    padding: 10px 0;
    border-top: 1px solid var(--border);
}

.note li:last-child { border-bottom: 1px solid var(--border); }

/* Gli a capo di chi ha scritto la nota li tiene `TestoFormattato`, insieme a
   grassetti ed elenchi. */
.nota-testo { font-size: 14px; line-height: 1.5; }

.nota-piede {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 6px;
}
</style>
