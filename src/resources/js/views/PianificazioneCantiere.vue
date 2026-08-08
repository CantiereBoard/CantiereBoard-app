<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import DiagrammaGantt from '../components/DiagrammaGantt.vue';
import LavorazioneDialog from '../components/LavorazioneDialog.vue';

const props = defineProps({ id: { type: [String, Number], required: true } });

const auth = useAuthStore();

const cantiere = ref(null);
const diagrammi = ref([]);
const attivoId = ref(null);
const albero = ref([]);
const caricamento = ref(true);
const caricamentoLavorazioni = ref(false);

// Larghezza di un giorno: tre livelli, sufficienti a passare da una settimana
// a un anno senza perdere la leggibilità.
const ZOOM = [
    { etichetta: 'Mese', px: 8 },
    { etichetta: 'Settimana', px: 16 },
    { etichetta: 'Giorno', px: 30 },
];
const zoom = ref(1);

const dialogo = ref(null);       // { lavorazione, padreIniziale }
const rinomina = ref(null);      // diagramma in corso di rinomina
const nuovoNome = ref('');

const attivo = computed(() => diagrammi.value.find((g) => g.id === attivoId.value) ?? null);

/** Imprese e artigiani del cantiere, normalizzati per il menu di assegnazione. */
const assegnatari = computed(() => {
    if (!cantiere.value) return [];

    return [
        ...(cantiere.value.imprese ?? []).map((i) => ({
            tipo: 'impresa', id: i.id, nome: i.ragione_sociale, colore: i.colore,
        })),
        ...(cantiere.value.artigiani ?? []).map((a) => ({
            tipo: 'artigiano', id: a.id, nome: a.nominativo, colore: a.colore,
        })),
    ];
});

/** L'albero appiattito in righe, che è ciò che il diagramma sa disegnare. */
const righe = computed(() => {
    const risultato = [];

    for (const l of albero.value) {
        risultato.push({ lavorazione: l, livello: 0 });
        for (const figlia of l.sotto_lavorazioni ?? []) {
            risultato.push({ lavorazione: figlia, livello: 1 });
        }
    }

    return risultato;
});

/** Le stesse lavorazioni in lista piatta: serve ai menu del dialogo. */
const piatte = computed(() => righe.value.map((r) => r.lavorazione));

const senzaDate = computed(() => piatte.value.filter((l) => !l.data_inizio));

const urlFeed = computed(() => (
    attivo.value?.token_pubblico
        ? `${window.location.origin}/calendario/${attivo.value.token_pubblico}.ics`
        : null
));

async function caricaTutto() {
    caricamento.value = true;
    try {
        const [datiCantiere, datiDiagrammi] = await Promise.all([
            api.get(`/cantieri/${props.id}`),
            api.get(`/cantieri/${props.id}/gantt`),
        ]);

        cantiere.value = datiCantiere.data;
        diagrammi.value = datiDiagrammi.data;

        // Si apre sul primo diagramma: chi entra vuole vedere qualcosa, non
        // dover scegliere.
        if (diagrammi.value.length && !attivoId.value) {
            attivoId.value = diagrammi.value[0].id;
        }
    } finally {
        caricamento.value = false;
    }
}
onMounted(caricaTutto);

async function caricaLavorazioni() {
    if (!attivoId.value) {
        albero.value = [];
        return;
    }

    caricamentoLavorazioni.value = true;
    try {
        albero.value = (await api.get(`/gantt/${attivoId.value}/lavorazioni`)).data;
    } finally {
        caricamentoLavorazioni.value = false;
    }
}
watch(attivoId, caricaLavorazioni, { immediate: true });

async function creaDiagramma() {
    const nome = prompt('Nome del diagramma', diagrammi.value.length ? '' : 'Programma lavori');
    if (!nome) return;

    const { data } = await api.post(`/cantieri/${props.id}/gantt`, { nome });
    diagrammi.value.push(data);
    attivoId.value = data.id;
}

async function salvaRinomina() {
    await api.put(`/gantt/${rinomina.value.id}`, {
        nome: nuovoNome.value,
        mostra_in_calendario: rinomina.value.mostra_in_calendario,
    });
    rinomina.value.nome = nuovoNome.value;
    rinomina.value = null;
}

async function eliminaDiagramma(g) {
    if (!confirm(`Eliminare il diagramma "${g.nome}" e tutte le sue lavorazioni?`)) return;

    await api.delete(`/gantt/${g.id}`);
    diagrammi.value = diagrammi.value.filter((d) => d.id !== g.id);
    attivoId.value = diagrammi.value[0]?.id ?? null;
}

async function pubblica() {
    const { data } = await api.post(`/gantt/${attivo.value.id}/pubblica`);
    Object.assign(attivo.value, data);
}

async function revoca() {
    if (!confirm('Revocare la pubblicazione? Chi ha già sottoscritto il calendario smetterà di ricevere aggiornamenti.')) return;

    const { data } = await api.delete(`/gantt/${attivo.value.id}/pubblica`);
    Object.assign(attivo.value, data, { token_pubblico: null });
}

function copiaFeed() {
    navigator.clipboard?.writeText(urlFeed.value);
}

function apriNuova(padreIniziale = null) {
    dialogo.value = { lavorazione: null, padreIniziale };
}

function apriEsistente(lavorazione) {
    dialogo.value = { lavorazione, padreIniziale: null };
}

async function dopoSalvataggio() {
    dialogo.value = null;
    await caricaLavorazioni();
}
</script>

<template>
    <div v-if="caricamento" class="empty">Caricamento…</div>

    <div v-else-if="cantiere">
        <router-link :to="{ name: 'pianificazione' }" class="muted">← Tutti i cantieri</router-link>

        <div class="toolbar" style="margin-top:8px;">
            <div>
                <h1>{{ cantiere.nome }}</h1>
                <p class="subtitle" style="margin:0;">
                    Pianificazione ·
                    <router-link :to="{ name: 'cantiere', params: { id: cantiere.id } }">
                        vai alla scheda del cantiere
                    </router-link>
                </p>
            </div>
            <button v-if="auth.canWrite" class="btn" @click="creaDiagramma">+ Nuovo diagramma</button>
        </div>

        <div v-if="!diagrammi.length" class="card empty">
            Questo cantiere non ha ancora diagrammi.
            <template v-if="auth.canWrite">Creane uno per iniziare a pianificare le lavorazioni.</template>
        </div>

        <template v-else>
            <!-- Selettore dei diagrammi -->
            <div class="schede-diagrammi">
                <button
                    v-for="g in diagrammi"
                    :key="g.id"
                    class="scheda-diagramma"
                    :class="{ attiva: g.id === attivoId }"
                    @click="attivoId = g.id"
                >
                    {{ g.nome }}
                    <span v-if="g.pubblico" class="pill" title="Calendario pubblicato">🔗</span>
                </button>
            </div>

            <div v-if="attivo" class="card barra-strumenti">
                <div class="gruppo">
                    <label class="muted">Scala</label>
                    <div class="zoom">
                        <button
                            v-for="(z, i) in ZOOM"
                            :key="z.etichetta"
                            class="btn btn-sm"
                            :class="i === zoom ? '' : 'btn-light'"
                            @click="zoom = i"
                        >{{ z.etichetta }}</button>
                    </div>
                </div>

                <div class="gruppo" v-if="auth.canWrite">
                    <button class="btn btn-sm" @click="apriNuova()">+ Lavorazione</button>
                    <button class="btn btn-light btn-sm" @click="rinomina = attivo; nuovoNome = attivo.nome">
                        Rinomina
                    </button>
                    <button class="btn btn-danger btn-sm" @click="eliminaDiagramma(attivo)">Elimina</button>
                </div>
            </div>

            <!-- Diagramma -->
            <div v-if="caricamentoLavorazioni" class="empty">Caricamento lavorazioni…</div>
            <DiagrammaGantt
                v-else
                :righe="righe"
                :pixel-per-giorno="ZOOM[zoom].px"
                @apri="apriEsistente"
            />

            <!-- Lavorazioni senza date: non stanno nel diagramma, ma esistono -->
            <div v-if="senzaDate.length" class="card" style="margin-top:16px;">
                <h2 style="margin-top:0;">Da collocare nel tempo</h2>
                <p class="muted" style="margin-top:0;">
                    Queste lavorazioni non hanno ancora date, quindi non compaiono nel
                    diagramma né nel calendario.
                </p>
                <ul class="da-collocare">
                    <li v-for="l in senzaDate" :key="l.id">
                        <button class="collegamento" @click="apriEsistente(l)">{{ l.nome }}</button>
                        <span v-if="l.assegnatario" class="pill">{{ l.assegnatario.nome }}</span>
                    </li>
                </ul>
            </div>

            <!-- Pubblicazione del calendario -->
            <div v-if="attivo && auth.canWrite" class="card" style="margin-top:16px;">
                <h2 style="margin-top:0;">Calendario pubblico</h2>

                <template v-if="!attivo.pubblico">
                    <p class="muted" style="margin-top:0;">
                        Pubblicando il diagramma ottieni un indirizzo <code>.ics</code> da
                        incollare in Nextcloud, iOS, Android, Outlook o Thunderbird: le
                        lavorazioni compariranno nel calendario e si aggiorneranno da sole.
                        L'indirizzo non è indovinabile, ma chi lo riceve può vederlo senza
                        autenticarsi.
                    </p>
                    <button class="btn" @click="pubblica">Pubblica il calendario</button>
                </template>

                <template v-else>
                    <p class="muted" style="margin-top:0;">Indirizzo da incollare nel tuo calendario:</p>
                    <div class="feed">
                        <code>{{ urlFeed }}</code>
                        <button class="btn btn-light btn-sm" @click="copiaFeed">Copia</button>
                    </div>
                    <p class="muted" style="font-size:.85rem;">
                        Revocando la pubblicazione l'indirizzo viene azzerato: chi lo aveva
                        non rientra nemmeno ripubblicando.
                    </p>
                    <button class="btn btn-danger btn-sm" @click="revoca">Revoca</button>
                </template>
            </div>
        </template>

        <!-- Rinomina diagramma -->
        <div v-if="rinomina" class="modal-backdrop" @click.self="rinomina = null">
            <form class="modal" @submit.prevent="salvaRinomina">
                <h3>Diagramma</h3>
                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="nuovoNome" required />
                </div>
                <label class="riga-check">
                    <input v-model="rinomina.mostra_in_calendario" type="checkbox" />
                    <span>Includi le sue lavorazioni nel calendario</span>
                </label>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="rinomina = null">Annulla</button>
                    <button class="btn">Salva</button>
                </div>
            </form>
        </div>

        <LavorazioneDialog
            v-if="dialogo"
            :gantt-id="attivoId"
            :lavorazione="dialogo.lavorazione"
            :padre-iniziale="dialogo.padreIniziale"
            :altre="piatte"
            :assegnatari="assegnatari"
            @salvata="dopoSalvataggio"
            @eliminata="dopoSalvataggio"
            @chiudi="dialogo = null"
        />
    </div>
</template>

<style scoped>
.schede-diagrammi {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}

.scheda-diagramma {
    padding: 8px 14px;
    border: 1px solid var(--border);
    border-radius: 8px 8px 0 0;
    background: #f0f3f6;
    cursor: pointer;
    font-size: 13.5px;
    font-weight: 600;
    color: #5d6873;
}

.scheda-diagramma.attiva {
    background: #fff;
    color: var(--primary);
    border-bottom-color: #fff;
}

.barra-strumenti {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
    margin-bottom: 14px;
    padding: 12px 16px;
}

.gruppo { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.zoom { display: flex; gap: 4px; }

.da-collocare { list-style: none; margin: 0; padding: 0; }

.da-collocare li {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 0;
    border-top: 1px solid #f1f4f7;
}

.collegamento {
    background: none;
    border: 0;
    padding: 0;
    color: var(--primary);
    font: inherit;
    cursor: pointer;
    text-align: left;
}

.collegamento:hover { text-decoration: underline; }

.feed {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 10px 12px;
    background: #f4f6f9;
    border-radius: 8px;
}

.feed code { font-size: 12.5px; word-break: break-all; }

.riga-check {
    display: flex;
    align-items: center;
    gap: 9px;
    margin: 4px 0 0;
    font-weight: 400;
    cursor: pointer;
}

.riga-check input { width: auto; }
</style>
