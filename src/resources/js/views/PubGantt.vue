<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import api from '../lib/api';
import DiagrammaGantt from '../components/DiagrammaGantt.vue';
import ListaLavorazioni from '../components/ListaLavorazioni.vue';

/**
 * Il diagramma di un cantiere, per chi ha il link e nient'altro.
 *
 * Non è l'applicazione con i pulsanti spenti: è una pagina di sola lettura,
 * senza menu, senza login, senza niente da premere. Chi ci arriva è un'impresa
 * o un committente a cui è stato mandato l'indirizzo, e la domanda che si fa è
 * una sola — quando tocca a me.
 *
 * Diagramma e lista sono le stesse due letture che si hanno dentro: la barra
 * dice *quando*, la tabella dice *cosa*, e su un telefono la seconda è l'unica
 * che si legge davvero. Gli importi non ci sono, né qui né nella risposta del
 * server.
 */
const route = useRoute();

const ZOOM = [
    { etichetta: 'Anno', px: 4 },
    { etichetta: 'Mese', px: 12 },
    { etichetta: 'Settimana', px: 26 },
];

const dati = ref(null);
const caricamento = ref(true);
const errore = ref('');
const vista = ref('diagramma');
const zoom = ref(1);
// Le fasce delle interferenze sul diagramma: si accendono per guardare.
const mostraInterferenze = ref(false);

const righe = computed(() => {
    const risultato = [];

    for (const l of dati.value?.lavorazioni ?? []) {
        risultato.push({ lavorazione: l, livello: 0 });

        for (const figlia of l.sotto_lavorazioni ?? []) {
            risultato.push({ lavorazione: figlia, livello: 1 });
        }
    }

    return risultato;
});

const collocate = computed(() => righe.value.filter((r) => r.lavorazione.data_inizio));

onMounted(async () => {
    try {
        dati.value = (await api.get(`/pub/gantt/${route.params.token}`)).data;
    } catch (e) {
        errore.value = e.response?.status === 404
            ? 'Questo diagramma non è più condiviso. Chiedi un indirizzo nuovo a chi te lo ha mandato.'
            : 'Non è stato possibile caricare il diagramma. Riprova fra poco.';
    } finally {
        caricamento.value = false;
    }
});

</script>

<template>
    <!-- Testata e piede li mette la cornice delle pagine pubbliche: vedi
         LayoutPubblico. -->
    <div class="pub-gantt">

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <p v-else-if="errore" class="card muted">{{ errore }}</p>

        <template v-else-if="dati">
            <h1>{{ dati.cantiere.nome || dati.gantt.nome }}</h1>
            <p class="subtitle" style="margin-top:0;">
                {{ dati.gantt.nome }} · programma dei lavori
                <template v-if="dati.gantt.scala === 'relativa'">
                    · giorni contati dall'apertura del cantiere
                </template>
            </p>

            <div v-if="righe.length" class="card barra">
                <div class="gruppo">
                    <button class="btn btn-sm" :class="vista === 'diagramma' ? '' : 'btn-light'"
                            @click="vista = 'diagramma'">Diagramma</button>
                    <button class="btn btn-sm" :class="vista === 'lista' ? '' : 'btn-light'"
                            @click="vista = 'lista'">Lista</button>
                </div>

                <div v-if="vista === 'diagramma'" class="gruppo">
                    <button
                        v-for="(z, i) in ZOOM"
                        :key="z.etichetta"
                        class="btn btn-sm"
                        :class="i === zoom ? '' : 'btn-light'"
                        @click="zoom = i"
                    >{{ z.etichetta }}</button>
                </div>

                <div v-if="vista === 'diagramma'" class="gruppo">
                    <button class="btn btn-sm" :class="mostraInterferenze ? '' : 'btn-light'"
                            :aria-pressed="mostraInterferenze"
                            title="Segna in rosso i giorni in cui una lavorazione si svolge insieme ad altre"
                            @click="mostraInterferenze = !mostraInterferenze">⚠ Interferenze</button>
                </div>
            </div>

            <p v-if="!righe.length" class="card muted">
                Questo programma non ha ancora lavorazioni.
            </p>

            <template v-else-if="vista === 'diagramma'">
                <!-- `modificabile: false`: le barre si aprono ma non si
                     trascinano, e il dialogo di modifica non esiste in questa
                     pagina — il componente non emette niente che qualcuno qui
                     stia ascoltando.
                     `altezza-libera`: chi guarda non ha strumenti da tenere a
                     portata, e due barre di scorrimento verticali una dentro
                     l'altra si contendono la rotella. Si scende con la pagina,
                     e la barra dei mesi scende con lei. -->
                <DiagrammaGantt
                    altezza-libera
                    :righe="collocate"
                    :pixel-per-giorno="ZOOM[zoom].px"
                    :modificabile="false"
                    :scala="dati.gantt.scala"
                    :data-zero="dati.gantt.data_zero"
                    :interferenze="mostraInterferenze"
                />

                <p v-if="collocate.length < righe.length" class="muted da-collocare">
                    {{ righe.length - collocate.length }}
                    {{ righe.length - collocate.length === 1 ? 'lavorazione non è' : 'lavorazioni non sono' }}
                    ancora collocata nel tempo, quindi non compare nel diagramma.
                    {{ righe.length - collocate.length === 1 ? 'La trovi' : 'Le trovi' }}
                    nella lista.
                </p>
            </template>

            <ListaLavorazioni
                v-else
                :righe="righe"
                :scala="dati.gantt.scala"
                :data-zero="dati.gantt.data_zero"
                :con-importi="false"
                :modificabile="false"
            />

            <p class="muted piede">
                Si aggiorna da sé: quando il programma cambia, cambia anche qui.
            </p>
        </template>
    </div>
</template>

<style scoped>
/* Nessun menu e nessuna barra laterale: la pagina si regge da sola, e il
   contenuto sta al centro con un margine che non lo incolli al bordo. */
.pub-gantt { padding: 22px 26px 40px; }

.barra {
    display: flex;
    flex-wrap: wrap;
    gap: 18px;
    align-items: center;
    margin-bottom: 14px;
    padding: 12px 14px;
}

.gruppo { display: flex; gap: 6px; flex-wrap: wrap; }
.da-collocare { margin-top: 12px; font-size: 13px; }

.piede {
    margin-top: 26px;
    padding-top: 14px;
    border-top: 1px solid var(--border);
    font-size: 12.5px;
}

@media (max-width: 768px) {
    .pub-gantt { padding: 16px 14px 32px; }
}
</style>
