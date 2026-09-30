<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import { formatData as fmtData } from '../lib/format';
import StatoDot from '../components/StatoDot.vue';
import LegendaStati from '../components/LegendaStati.vue';
import NomeAnagrafica from '../components/NomeAnagrafica.vue';
import { nomeStatoPlurale, conteggioStato } from '../lib/statiDocumento';
import { useAuthStore } from '../stores/auth';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';

const router = useRouter();
const auth = useAuthStore();
const data = ref(null);
const loading = ref(true);

// Il filtro del superadmin, che qui vede i cantieri di tutti gli studi.
//
// Lo applica il **server**, a differenza degli elenchi: i totali in cima —
// scaduti, in scadenza, mancanti — li somma il server su tutto l'insieme, e
// nascondere delle righe nel browser lascerebbe quei numeri a contare anche
// gli studi che non si stanno guardando. Un numero grande che non torna con
// l'elenco sotto è peggio di nessun numero.
const organizzazioni = ref([]);
const organizzazioneScelta = ref(null);

// Stato apertura accordion: chiuso di default per ogni cantiere.
const aperti = ref({});

async function carica() {
    const params = organizzazioneScelta.value ? { organizzazione: organizzazioneScelta.value } : {};

    data.value = (await api.get('/dashboard', { params })).data;
}

async function cambiaOrganizzazione(id) {
    organizzazioneScelta.value = id;
    loading.value = true;

    try {
        await carica();
    } finally {
        loading.value = false;
    }
}

onMounted(async () => {
    try {
        if (auth.isSuperadmin) {
            organizzazioni.value = (await api.get('/organizzazioni')).data;
        }

        await carica();
    } finally {
        loading.value = false;
    }
});

/**
 * La pagina è divisa in due: i cantieri di cui chi guarda è CSP o CSE, e gli
 * altri.
 *
 * Le scadenze dei documenti sono il lavoro dei due coordinatori della
 * sicurezza. Su un cantiere che non si coordina i documenti li tiene in regola
 * un altro, e un elenco unico di righe rosse — senza sapere quali chiedano
 * qualcosa a te — è il modo di smettere di leggerle tutte.
 *
 * Gli altri cantieri restano in pagina, sotto: chi amministra e chi si sostituisce
 * a un collega in ferie deve poterli guardare.
 */
const SEZIONI = [
    {
        coordinato: true,
        titolo: 'Cantieri di cui sei CSP o CSE',
        spiegazione: 'Questi documenti tocca a te tenerli in regola.',
    },
    {
        coordinato: false,
        titolo: 'Altri cantieri',
        spiegazione: 'Qui la sicurezza la coordina qualcun altro: è un riepilogo, non una cosa da fare.',
    },
];

// Notifiche raggruppate per cantiere, con contatori.
const gruppiNotifiche = computed(() => {
    if (!data.value) return [];
    const map = new Map();
    for (const n of data.value.notifiche) {
        if (!map.has(n.cantiere_id)) {
            map.set(n.cantiere_id, {
                cantiere_id: n.cantiere_id, cantiere: n.cantiere, coordinato: n.coordinato, items: [],
                mancante: 0, scaduto: 0, in_scadenza: 0,
            });
        }
        const g = map.get(n.cantiere_id);
        g.items.push(n);
        // `tipo` è lo stato che manda il server: si conta con la sua stessa
        // parola, così aggiungerne uno domani non richiede di toccare questo.
        g[n.tipo]++;
    }
    return Array.from(map.values());
});

/**
 * Le colonne di conteggio della tabella, nell'ordine in cui si guardano: prima
 * quello che blocca, poi quello che avvisa, poi quello che va bene. Sono gli
 * stati del vocabolario comune, meno «facoltativo»: un documento che nessuno
 * ha chiesto non è un numero da tenere d'occhio.
 */
const COLONNE = ['mancante', 'scaduto', 'in_scadenza', 'valido'];

/** Il riepilogo del cantiere usa nomi suoi: qui si legge per stato. */
function quanti(cantiere, stato) {
    const r = cantiere.riepilogo;

    return {
        mancante: r.mancanti_obbligatori,
        scaduto: r.scaduti,
        in_scadenza: r.in_scadenza,
        valido: r.validi,
    }[stato] ?? 0;
}

const notifichePerSezione = (coordinato) => gruppiNotifiche.value.filter((g) => g.coordinato === coordinato);
const cantieriPerSezione = (coordinato) => (data.value?.cantieri ?? []).filter((c) => c.coordinato === coordinato);

function toggle(id) {
    aperti.value[id] = !aperti.value[id];
}

function vaiAlCantiere(id) {
    router.push({ name: 'cantiere', params: { id } });
}
</script>

<template>
    <div>
        <h1>Scadenze documenti</h1>
        <p class="subtitle">
            Lo stato documentale dei cantieri, diviso fra quelli di cui sei CSP o CSE —
            dove i documenti tocca a te — e gli altri.
        </p>

        <FiltroOrganizzazione
            :model-value="organizzazioneScelta"
            :organizzazioni="organizzazioni"
            @update:model-value="cambiaOrganizzazione"
        />

        <div v-if="loading" class="empty">Caricamento…</div>

        <template v-else>
            <!-- Il numero grande è quanto c'è in studio; quello piccolo quanto
                 ne risponde chi sta guardando. -->
            <div class="grid grid-3">
                <div class="card">
                    <div class="muted">Cantieri</div>
                    <div style="font-size:2rem; font-weight:700;">{{ data.totali.cantieri }}</div>
                    <div class="muted tuoi">{{ data.totali.cantieri_coordinati }} di cui sei CSP o CSE</div>
                </div>
                <div class="card">
                    <div class="muted">Documenti scaduti</div>
                    <div class="totale rosso">{{ data.totali.scaduti.tutti }}</div>
                    <div class="muted tuoi">{{ data.totali.scaduti.coordinati }} sui cantieri che coordini</div>
                </div>
                <div class="card">
                    <div class="muted">In scadenza</div>
                    <div class="totale arancione">{{ data.totali.in_scadenza.tutti }}</div>
                    <div class="muted tuoi">{{ data.totali.in_scadenza.coordinati }} sui cantieri che coordini</div>
                </div>
                <div class="card">
                    <div class="muted">Obbligatori mancanti</div>
                    <div class="totale rosso">{{ data.totali.mancanti.tutti }}</div>
                    <div class="muted tuoi">{{ data.totali.mancanti.coordinati }} sui cantieri che coordini</div>
                </div>
            </div>

            <h2>Notifiche</h2>

            <div v-if="!data.notifiche.length" class="card empty">
                Tutto in regola. Nessuna scadenza o documento mancante. ✅
            </div>

            <template v-for="sezione in SEZIONI" :key="`n-${sezione.coordinato}`">
            <div v-if="notifichePerSezione(sezione.coordinato).length" class="card sezione">
                <h3 class="titolo-sezione">{{ sezione.titolo }}</h3>
                <p class="muted spiegazione">{{ sezione.spiegazione }}</p>

                <div v-for="g in notifichePerSezione(sezione.coordinato)" :key="g.cantiere_id" class="accordion">
                    <button class="accordion-header" @click="toggle(g.cantiere_id)">
                        <span class="acc-chevron">{{ aperti[g.cantiere_id] ? '▾' : '▸' }}</span>
                        <strong class="acc-title">{{ g.cantiere }}</strong>
                        <span class="acc-counters">
                            <span v-if="g.mancante" class="badge badge-rosso">{{ conteggioStato(g.mancante, 'mancante') }}</span>
                            <span v-if="g.scaduto" class="badge badge-rosso">{{ conteggioStato(g.scaduto, 'scaduto') }}</span>
                            <span v-if="g.in_scadenza" class="badge badge-arancione">{{ conteggioStato(g.in_scadenza, 'in_scadenza') }}</span>
                            <span class="pill acc-total">{{ g.items.length }}</span>
                        </span>
                    </button>
                    <div v-show="aperti[g.cantiere_id]" class="accordion-body">
                        <div v-for="(n, i) in g.items" :key="i"
                             class="notif" :class="`notif-${n.tipo}`"
                             @click="vaiAlCantiere(n.cantiere_id)" style="cursor:pointer;">
                            <StatoDot :stato="n.tipo" />
                            <div style="flex:1;">
                                <strong>{{ n.documento }}</strong>
                                <span class="muted"> —
                                    <NomeAnagrafica
                                        :tipo="n.entita_tipo === 'cantiere' ? null : n.entita_tipo"
                                        :id="n.entita_id"
                                        :nome="n.entita"
                                    />
                                    <span class="pill">{{ n.entita_tipo }}</span>
                                </span>
                                <div class="muted">
                                    <template v-if="n.tipo === 'scaduto'">scaduto il {{ fmtData(n.data_scadenza) }}</template>
                                    <template v-else-if="n.tipo === 'in_scadenza'">scade il {{ fmtData(n.data_scadenza) }}</template>
                                    <template v-else>documento obbligatorio non caricato</template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
            </template>

            <!-- Una volta sola per tutte e due le sezioni: i puntini vogliono
                 dire la stessa cosa di sopra e di sotto. -->
            <LegendaStati v-if="data.notifiche.length" :stati="['mancante', 'scaduto', 'in_scadenza']" />

            <h2>Cantieri</h2>

            <template v-for="sezione in SEZIONI" :key="`c-${sezione.coordinato}`">
            <div v-if="cantieriPerSezione(sezione.coordinato).length" class="sezione">
                <h3 class="titolo-sezione">{{ sezione.titolo }}</h3>
                <p class="muted spiegazione">{{ sezione.spiegazione }}</p>

                <div class="card" style="padding:0;">
                <table>
                    <thead>
                        <tr>
                            <th>Cantiere</th><th>Stato</th>
                            <th v-for="s in COLONNE" :key="s">{{ nomeStatoPlurale(s) }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in cantieriPerSezione(sezione.coordinato)" :key="c.id" @click="vaiAlCantiere(c.id)" style="cursor:pointer;">
                            <td><strong>{{ c.nome }}</strong></td>
                            <td data-label="Stato"><span class="pill">{{ c.stato }}</span></td>
                            <td v-for="s in COLONNE" :key="s"
                                :data-label="nomeStatoPlurale(s)" :class="{ vuota: !quanti(c, s) }">
                                <span class="conteggio" :class="quanti(c, s) ? `conteggio-${s}` : ''">{{ quanti(c, s) }}</span>
                            </td>
                            <td data-label="Esito">
                                <span v-if="c.riepilogo.in_regola" class="badge badge-verde">In regola</span>
                                <span v-else class="badge badge-rosso">Da sistemare</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>
            </template>

            <div v-if="!data.cantieri.length" class="card empty">
                Nessun cantiere. Creane uno nella sezione Cantieri.
            </div>

        </template>
    </div>
</template>

<style scoped>
.sezione { margin-bottom: 18px; }
.titolo-sezione { margin: 0 0 2px; font-size: 1rem; }
.spiegazione { margin: 0 0 12px; font-size: .86rem; }
.tuoi { font-size: .82rem; margin-top: 2px; }

.totale { font-size: 2rem; font-weight: 700; }
.totale.rosso { color: var(--rosso); }
.totale.arancione { color: var(--arancione); }

/* Il numero in tabella prende il colore del suo puntino solo quando non è
   zero: una colonna di zeri colorati griderebbe tutta uguale, e il punto della
   pagina è vedere dove guardare. */
.conteggio { font-weight: 700; }
.conteggio-mancante, .conteggio-scaduto { color: var(--rosso); }
.conteggio-in_scadenza { color: var(--arancione); }
.conteggio-valido { color: var(--verde); }

.legenda { margin-top: 10px; }
</style>
