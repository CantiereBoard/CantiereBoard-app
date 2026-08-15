<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import CanaleNotificaForm from '../components/CanaleNotificaForm.vue';
import Avviso from '../components/Avviso.vue';
import { disdici } from '../lib/push';

const auth = useAuthStore();

const tipi = ref([]);        // gli schemi dei canali disponibili
const canali = ref([]);      // l'email sempre presente, più quelli aggiunti

// Cosa si sta compilando: { tipo, canale } — canale null se è nuovo.
const inModifica = ref(null);
const scegliTipo = ref(false);

const avviso = ref(null);    // { testo, tipo }
const provando = ref(null);  // id del canale in prova

async function carica() {
    const { data } = await api.get('/profilo/canali');
    tipi.value = data.tipi;
    canali.value = data.canali;
}
onMounted(carica);

function schemaDi(canale) {
    return tipi.value.find((t) => t.chiave === canale.tipo) ?? null;
}

function nuovo(tipo) {
    scegliTipo.value = false;
    inModifica.value = { tipo, canale: null };
}

function modifica(canale) {
    const tipo = schemaDi(canale);
    if (tipo) inModifica.value = { tipo, canale };
}

function salvato(canale) {
    aggiorna(canale, true);
    inModifica.value = null;
    avviso.value = { testo: 'Canale salvato. Manda una notifica di prova per essere sicuro che funzioni.', tipo: 'ok' };
}

async function prova(canale) {
    provando.value = chiaveDi(canale);
    avviso.value = null;

    try {
        // I canali sempre presenti non hanno un id: si provano per tipo.
        const { data } = canale.implicito
            ? await api.post(`/profilo/canali/tipo/${canale.tipo}/prova`)
            : await api.post(`/profilo/canali/${canale.id}/prova`);

        if (data.canale) aggiorna(data.canale);

        avviso.value = { testo: data.messaggio, tipo: 'ok' };
    } catch (e) {
        // Il server spiega *perché* non ha funzionato — "chat non trovata",
        // "token non valido" — ed è l'unica informazione che serve davvero.
        avviso.value = { testo: e.response?.data?.messaggio || 'Invio non riuscito.', tipo: 'errore' };
    } finally {
        provando.value = null;
    }
}

async function commuta(canale) {
    const { data } = await api.put(`/profilo/canali/${canale.id}`, { attivo: !canale.attivo });
    aggiorna(data);
}

async function elimina(canale) {
    if (!confirm(`Eliminare il canale ${canale.nome_tipo} (${canale.descrizione})?`)) return;

    await api.delete(`/profilo/canali/${canale.id}`);

    // Le push hanno una controparte nel browser: senza disdire, questo
    // dispositivo resterebbe iscritto a un servizio che nessuno userà più.
    if (canale.tipo === 'webpush') await disdici();

    canali.value = canali.value.filter((c) => c.id !== canale.id);
    avviso.value = { testo: 'Canale eliminato.', tipo: 'ok' };
}

/** Chiave stabile per una riga: i canali sempre presenti non hanno un id. */
function chiaveDi(canale) {
    return canale.implicito ? `tipo:${canale.tipo}` : canale.id;
}

/** I tipi che si possono aggiungere: quelli sempre presenti ci sono già. */
const tipiAggiungibili = computed(() => tipi.value.filter((t) => t.modo !== 'account'));

function aggiorna(canale, aggiungiSeManca = false) {
    const i = canali.value.findIndex((c) => c.id === canale.id);

    if (i >= 0) canali.value[i] = canale;
    else if (aggiungiSeManca) canali.value.push(canale);
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : null;
}
</script>

<template>
    <div>
        <Avviso v-if="avviso" :testo="avviso.testo" :tipo="avviso.tipo" @chiudi="avviso = null" />

        <h1>Impostazioni</h1>
        <p class="subtitle" style="margin-top:0;">
            {{ auth.user?.name }} · {{ auth.roleLabel }}<template v-if="auth.organization"> · {{ auth.organization.nome }}</template>
        </p>

        <div class="card" style="max-width:680px;">
            <h2 style="margin-top:0;">Canali di notifica</h2>
            <p class="muted" style="margin-top:0;">
                Ogni promemoria che ricevi nell'applicazione viene rilanciato su tutti i
                canali attivi qui sotto. L'<strong>email</strong> c'è sempre e va
                all'indirizzo con cui accedi: è il recapito su cui il sistema sa di
                poterti trovare. Gli altri si aggiungono a quello — puoi tenerne più
                d'uno acceso insieme, per esempio ntfy sul telefono e Telegram sul
                computer, o sospenderne uno senza perderne la configurazione.
            </p>

            <ul class="elenco-canali">
                <li v-for="canale in canali" :key="chiaveDi(canale)" :class="{ sospeso: !canale.attivo }">
                    <div class="riga">
                        <div class="chi">
                            <span class="badge badge-grigio">{{ canale.nome_tipo }}</span>
                            <strong>{{ canale.descrizione }}</strong>
                            <span v-if="canale.implicito" class="badge badge-verde">Sempre attivo</span>
                            <span v-else-if="!canale.attivo" class="badge badge-arancione">Sospeso</span>
                        </div>

                        <div class="azioni">
                            <button class="btn btn-light btn-sm" :disabled="provando === chiaveDi(canale)"
                                    @click="prova(canale)">
                                {{ provando === chiaveDi(canale) ? 'Invio…' : 'Prova' }}
                            </button>

                            <!-- Un canale sempre presente non si modifica, non
                                 si sospende e non si elimina: l'unica cosa che
                                 si può fare è provarlo. -->
                            <template v-if="!canale.implicito">
                                <button class="btn btn-light btn-sm" @click="modifica(canale)">Modifica</button>
                                <button class="btn btn-light btn-sm" @click="commuta(canale)">
                                    {{ canale.attivo ? 'Sospendi' : 'Riattiva' }}
                                </button>
                                <button class="btn btn-danger btn-sm" @click="elimina(canale)">Elimina</button>
                            </template>
                        </div>
                    </div>

                    <small class="muted stato">
                        <template v-if="canale.implicito">
                            Va all'indirizzo con cui accedi e non si spegne: è il recapito su
                            cui il sistema sa di poterti trovare.
                        </template>
                        <template v-else-if="canale.provato_il">
                            Ultima prova riuscita il {{ quando(canale.provato_il) }}.
                        </template>
                        <template v-else>
                            Mai provato: manda una notifica di prova per sapere se funziona davvero.
                        </template>
                    </small>
                </li>
            </ul>

            <CanaleNotificaForm
                v-if="inModifica"
                :key="`${inModifica.tipo.chiave}-${inModifica.canale?.id ?? 'nuovo'}`"
                :tipo="inModifica.tipo"
                :canale="inModifica.canale"
                @salvato="salvato"
                @annulla="inModifica = null"
            />

            <template v-else>
                <div v-if="scegliTipo" class="scelta-tipo">
                    <p class="muted" style="margin-top:0;">Che canale vuoi aggiungere?</p>
                    <div class="tipi">
                        <button v-for="tipo in tipiAggiungibili" :key="tipo.chiave" class="btn btn-light" @click="nuovo(tipo)">
                            {{ tipo.nome }}
                        </button>
                        <button class="btn btn-light" @click="scegliTipo = false">Annulla</button>
                    </div>
                </div>

                <button v-else class="btn" style="margin-top:12px;" @click="scegliTipo = true">
                    Aggiungi un canale
                </button>
            </template>

            <p class="muted nota">
                La prova è l'unico modo per sapere davvero se un canale funziona: un
                servizio esterno accetta qualunque configurazione gli si salvi addosso e
                fallisce solo al primo invio vero, che senza questa prova arriverebbe di
                notte con un promemoria che serviva.
            </p>
        </div>
    </div>
</template>

<style scoped>
.elenco-canali {
    list-style: none;
    margin: 0;
    padding: 0;
}

.elenco-canali li {
    padding: 12px 0;
    border-top: 1px solid var(--border);
}

.elenco-canali li:last-child { border-bottom: 1px solid var(--border); }
.elenco-canali li.sospeso .chi strong { color: #8b95a1; }

.riga {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    justify-content: space-between;
}

.chi {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    min-width: 0;
}

.azioni { display: flex; gap: 6px; flex-wrap: wrap; }
.stato { display: block; margin-top: 4px; }
.vuoto { padding: 10px 0; }

.scelta-tipo {
    border: 1px dashed var(--border);
    border-radius: 8px;
    padding: 14px 16px;
    margin-top: 12px;
}

.tipi { display: flex; gap: 8px; flex-wrap: wrap; }
.nota { margin-bottom: 0; font-size: .85rem; }
</style>
