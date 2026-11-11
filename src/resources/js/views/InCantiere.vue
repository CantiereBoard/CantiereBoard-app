<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import CoseDaFare from '../components/CoseDaFare.vue';
import Verbali from '../components/Verbali.vue';
import NomeAnagrafica from '../components/NomeAnagrafica.vue';

/**
 * Il cantiere visto da chi ci è dentro adesso, col telefono in mano.
 *
 * La scheda del cantiere ha otto linguette, e sul posto ne servono due o tre:
 * quali, dipende dal cappello che si porta. Il **direttore lavori** fa il giro
 * con l'elenco delle cose da controllare, e da lì va ai suoi verbali e ai
 * disegni. Il **coordinatore** scrive il verbale di sopralluogo e vuole sapere,
 * prima di parlare con le imprese, quali documenti mancano a chi.
 *
 * Il lato si sceglie da solo dalla figura che si ricopre sul cantiere; chi le
 * ricopre tutte e due, o nessuna, ha l'interruttore in cima. La scelta resta
 * nell'indirizzo, così ricaricando la pagina non si cambia lato.
 */
const props = defineProps({ id: { type: [String, Number], required: true } });

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

const cantiere = ref(null);
const checklist = ref(null);
const errore = ref('');

const moduliDelCantiere = computed(() => cantiere.value?.moduli_usati ?? []);

function usa(modulo) {
    return auth.hasModule(modulo) && moduliDelCantiere.value.includes(modulo);
}

/** La pagina del CSE vive dei documenti, cioè del modulo sicurezza. */
const conSicurezza = computed(() => usa('sicurezza'));

const come = ref(null);

/**
 * Il lato da cui partire.
 *
 * Coordinatore e non direttore: la sicurezza. In tutti gli altri casi — DL,
 * tutte e due le figure, nessuna — le cose da fare, che ci sono su ogni
 * cantiere e sono la cosa che si guarda per prima facendo il giro.
 */
function latoIniziale() {
    const chiesto = route.query.come;

    if (chiesto === 'cse' && conSicurezza.value) return 'cse';
    if (chiesto === 'dl') return 'dl';

    return cantiere.value?.coordinato && !cantiere.value?.diretto && conSicurezza.value ? 'cse' : 'dl';
}

watch(come, (valore) => {
    if (valore && route.query.come !== valore) {
        router.replace({ query: { ...route.query, come: valore } });
    }

    if (valore === 'cse' && !checklist.value) caricaChecklist();
});

/**
 * Se chi guarda può scrivere i verbali di sopralluogo: lo stesso permesso
 * della linguetta Sicurezza della scheda.
 */
const puoSicurezza = computed(() => auth.canWrite && cantiere.value?.permessi?.sicurezza !== false);

async function carica() {
    try {
        cantiere.value = (await api.get(`/cantieri/${props.id}`)).data;
        come.value = latoIniziale();
    } catch (e) {
        errore.value = e.response?.status === 404 || e.response?.status === 403
            ? 'Questo cantiere non c\'è più, o non è condiviso con te.'
            : (e.response?.data?.message || 'Non riesco ad aprire il cantiere.');
    }
}

async function caricaChecklist() {
    try {
        checklist.value = (await api.get(`/cantieri/${props.id}/checklist`)).data;
    } catch {
        checklist.value = { sezioni: [] };
    }
}

onMounted(carica);

/**
 * Chi deve ancora portare cosa, una riga per impresa.
 *
 * Gli scaduti stanno con i mancanti: in cantiere un DURC scaduto vale quanto
 * uno mai arrivato, e va chiesto con la stessa telefonata. I facoltativi no, e
 * nemmeno le imprese spente sul cantiere, che lì non lavorano più: è la stessa
 * regola dei conti della checklist.
 */
const mancanti = computed(() => (checklist.value?.sezioni ?? [])
    .filter((s) => s.attivo !== false)
    .map((s) => ({
        chiave: `${s.tipo}-${s.entita.id}`,
        tipo: s.tipo,
        id: s.entita.id,
        nome: s.tipo === 'cantiere' ? 'Documenti del cantiere' : s.entita.label,
        voci: s.documenti
            .filter((d) => d.stato === 'mancante' || d.stato === 'scaduto')
            .map((d) => ({ nome: d.document_type.nome, scaduto: d.stato === 'scaduto' })),
    }))
    .filter((r) => r.voci.length));

const collegamenti = computed(() => [
    usa('verbali') ? { scheda: 'verbali', etichetta: '📋 Verbali DL' } : null,
    usa('disegni') ? { scheda: 'disegni', etichetta: '📐 Disegni' } : null,
].filter(Boolean));

function versoScheda(scheda) {
    return { name: 'cantiere', params: { id: props.id }, query: { scheda } };
}

function dimenticaVerbaleChiesto() {
    if (route.query.verbale === undefined) return;

    const { verbale, ...resto } = route.query;
    router.replace({ query: resto });
}
</script>

<template>
    <div class="in-cantiere">
        <router-link :to="{ name: 'in-cantiere' }" class="cambia">← Cambia cantiere</router-link>

        <p v-if="errore" class="error">{{ errore }}</p>
        <p v-else-if="!cantiere" class="muted">Apro il cantiere…</p>

        <template v-else>
            <div class="testata">
                <h1>{{ cantiere.nome }}</h1>
                <p v-if="cantiere.indirizzo || cantiere.comune" class="muted luogo">
                    {{ [cantiere.indirizzo, cantiere.comune].filter(Boolean).join(', ') }}
                </p>
                <!-- Sotto il nome e non fra i pulsanti di un lato: serve tanto
                     al direttore lavori quanto al coordinatore, ed è la via
                     d'uscita per tutto quello che questa pagina non mostra. -->
                <router-link :to="versoScheda('cantiere')" class="scheda-completa">
                    Vai alla scheda completa del cantiere →
                </router-link>
            </div>

            <!-- Solo se c'è davvero una scelta: senza la sicurezza il lato del
                 coordinatore sarebbe una pagina vuota. -->
            <div v-if="conSicurezza" class="lati" role="tablist">
                <button type="button" role="tab" class="lato" :class="{ attivo: come === 'dl' }"
                        :aria-selected="come === 'dl'" @click="come = 'dl'">
                    🏗 Direzione lavori
                </button>
                <button type="button" role="tab" class="lato" :class="{ attivo: come === 'cse' }"
                        :aria-selected="come === 'cse'" @click="come = 'cse'">
                    🦺 Sicurezza (CSE)
                </button>
            </div>

            <!-- ==================== DIREZIONE LAVORI ==================== -->
            <template v-if="come === 'dl'">
                <div v-if="collegamenti.length" class="collegamenti">
                    <router-link v-for="c in collegamenti" :key="c.scheda" :to="versoScheda(c.scheda)"
                                 class="collegamento">
                        {{ c.etichetta }}
                    </router-link>
                </div>

                <CoseDaFare :cantiere-id="props.id" solo-ambito="cantiere" elenco-prima voci-a-schede />
            </template>

            <!-- ======================== SICUREZZA ======================= -->
            <!-- Prima i verbali: in cantiere il coordinatore è lì per il
                 sopralluogo, e il verbale è la cosa che scrive. I documenti
                 mancanti sono il promemoria da tenere sott'occhio dopo. -->
            <template v-else-if="come === 'cse'">
                <Verbali
                    tipo="sicurezza"
                    :cantiere-id="props.id"
                    :cantiere="cantiere"
                    :modificabile="puoSicurezza"
                    :da-aprire="route.query.verbale ?? null"
                    @aperto="dimenticaVerbaleChiesto"
                />

                <div class="card">
                    <h3 style="margin-top:0;">📄 Documenti che mancano</h3>

                    <p v-if="!checklist" class="muted">Controllo i documenti…</p>
                    <p v-else-if="!mancanti.length" class="muted">
                        ✅ Nessun documento obbligatorio mancante o scaduto.
                    </p>

                    <ul v-else class="mancanti">
                        <li v-for="r in mancanti" :key="r.chiave">
                            <strong>
                                <NomeAnagrafica v-if="r.tipo !== 'cantiere'" :tipo="r.tipo" :id="r.id" :nome="r.nome" />
                                <template v-else>{{ r.nome }}</template>
                            </strong>
                            <span class="voci">
                                <span v-for="v in r.voci" :key="v.nome" class="voce" :class="{ scaduto: v.scaduto }">
                                    {{ v.nome }}<template v-if="v.scaduto"> (scaduto)</template>
                                </span>
                            </span>
                        </li>
                    </ul>

                    <router-link :to="versoScheda('sicurezza')" class="btn btn-light btn-sm">
                        🦺 Apri la sicurezza completa
                    </router-link>
                </div>
            </template>
        </template>
    </div>
</template>

<style scoped>
.cambia { display: inline-block; margin-bottom: 8px; font-size: .9rem; }

.testata h1 { margin: 0; }
.scheda-completa { display: inline-block; margin-top: 6px; font-weight: 600; font-size: .92rem; }
.luogo { margin: 2px 0 0; }

.lati {
    display: flex;
    gap: 6px;
    margin: 14px 0;
    padding: 4px;
    background: #e8edf3;
    border-radius: 10px;
}

.lato {
    flex: 1;
    padding: 10px 8px;
    border: 0;
    border-radius: 8px;
    background: transparent;
    font: inherit;
    font-weight: 600;
    color: #44505d;
    cursor: pointer;
}

.lato.attivo { background: #fff; color: var(--primary); box-shadow: 0 1px 3px rgba(0, 0, 0, .12); }

/* Pulsanti grandi: si toccano col pollice, magari coi guanti. */
.collegamenti {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(100px, 1fr));
    gap: 10px;
    margin: 14px 0;
}

.collegamento {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 56px;
    padding: 10px;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 12px;
    font-weight: 700;
    text-align: center;
}

.collegamento:hover { border-color: var(--primary); }

.mancanti { list-style: none; margin: 0 0 12px; padding: 0; }

.mancanti li {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 8px 0;
    border-bottom: 1px solid var(--border);
}

.mancanti li:last-child { border-bottom: 0; }

.voci { display: flex; flex-wrap: wrap; gap: 4px; }

.voce {
    font-size: .82rem;
    padding: 1px 8px;
    border-radius: 999px;
    background: #fdecea;
    color: #9b2620;
}

.voce.scaduto { background: #fff3e0; color: #8a4b00; }
</style>
