<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { formatData as fmtData } from '../lib/format';
import DocumentiPubblici from '../components/DocumentiPubblici.vue';

const route = useRoute();
const token = route.params.token;

const checklist = ref(null);
const loading = ref(true);
const errore = ref('');

const ruoloLabels = { affidataria: 'Affidataria', esecutrice: 'Esecutrice', subappaltatrice: 'Subappaltatrice', altro: 'Altro' };
const statoLabels = { progettazione: 'In progettazione', esecuzione: 'In esecuzione', chiuso: 'Chiuso' };

onMounted(async () => {
    try {
        const res = await fetch(`/api/pub/cantieri/${token}`, { headers: { Accept: 'application/json' } });
        if (!res.ok) { errore.value = res.status === 404 ? 'Link non valido o cantiere non trovato.' : 'Errore nel caricamento.'; return; }
        checklist.value = await res.json();
    } catch {
        errore.value = 'Impossibile raggiungere il server.';
    } finally {
        loading.value = false;
    }
});

/**
 * Il cantiere per primo, aperto: è quello per cui si apre la pagina.
 */
const sezioneCantiere = computed(() => checklist.value?.sezioni.find((s) => s.tipo === 'cantiere') ?? null);

/**
 * Imprese e artigiani insieme, in ordine alfabetico, ognuno chiuso.
 *
 * Chi apre questo collegamento — un ispettore, il committente, un'impresa che
 * cerca il POS di un'altra — cerca **un nome**, non scorre venti schede aperte
 * una sotto l'altra. Divisi per tipo lo costringevano anche a sapere prima se
 * quel nome è un'impresa o un artigiano. L'ordine è quello dell'italiano: senza
 * badare a maiuscole e accenti, «Àrgine» sta vicino ad «Arco».
 */
const altreSezioni = computed(() => (checklist.value?.sezioni ?? [])
    .filter((s) => s.tipo !== 'cantiere')
    .sort((a, b) => String(a.entita.label).localeCompare(String(b.entita.label), 'it', { sensitivity: 'base' })));

</script>

<template>
    <div class="pub">

        <!-- Intestazione -->
        <header class="pub-header">
            <span class="pub-header__logo">🦺</span>
            <span class="pub-header__title">CantiereBoard — L'ERP per i tuoi cantieri</span>
        </header>

        <div class="pub-container">

            <div v-if="loading" class="pub-state">Caricamento…</div>

            <div v-else-if="errore" class="pub-state pub-state--error">
                <div class="pub-state__title">{{ errore }}</div>
                <div class="pub-state__hint">Verifica che il link sia corretto o contatta chi te lo ha inviato.</div>
            </div>

            <div v-else-if="checklist">

                <!-- Intestazione cantiere -->
                <div class="cantiere-head">
                    <h1 class="cantiere-head__nome">{{ checklist.cantiere.nome }}</h1>
                    <span class="badge badge--stato">
                        {{ statoLabels[checklist.cantiere.stato] ?? checklist.cantiere.stato }}
                    </span>

                    <!-- Dati cantiere -->
                    <div class="cantiere-meta">
                        <div v-if="checklist.cantiere.codice" class="meta-item">
                            <div class="meta-item__label">Codice</div>
                            <div class="meta-item__value">{{ checklist.cantiere.codice }}</div>
                        </div>
                        <div v-if="checklist.cantiere.committente" class="meta-item">
                            <div class="meta-item__label">Committente</div>
                            <div class="meta-item__value">{{ checklist.cantiere.committente }}</div>
                        </div>
                        <div v-if="checklist.cantiere.indirizzo || checklist.cantiere.comune" class="meta-item">
                            <div class="meta-item__label">Luogo</div>
                            <div class="meta-item__value">{{ [checklist.cantiere.indirizzo, checklist.cantiere.comune].filter(Boolean).join(', ') }}</div>
                        </div>
                        <div v-if="checklist.cantiere.data_inizio" class="meta-item">
                            <div class="meta-item__label">Inizio lavori</div>
                            <div class="meta-item__value">{{ fmtData(checklist.cantiere.data_inizio) }}</div>
                        </div>
                        <div v-if="checklist.cantiere.data_fine_presunta" class="meta-item">
                            <div class="meta-item__label">Fine prevista</div>
                            <div class="meta-item__value">{{ fmtData(checklist.cantiere.data_fine_presunta) }}</div>
                        </div>
                    </div>
                    <div v-if="checklist.cantiere.descrizione" class="cantiere-head__descr">
                        {{ checklist.cantiere.descrizione }}
                    </div>
                </div>

                <!-- Il cantiere: aperto, come prima. -->
                <div v-if="sezioneCantiere" class="card">
                    <h2 class="card__title">
                        <span class="badge badge--tipo">cantiere</span>
                        <span class="card__entita">{{ sezioneCantiere.entita.label }}</span>
                    </h2>
                    <DocumentiPubblici :sezione="sezioneCantiere" :token="token" />
                </div>

                <!-- Imprese e artigiani: solo il nome, e i documenti a
                     richiesta. Il tipo e il ruolo stanno dentro, perché fuori
                     allungherebbero una riga che deve servire a trovare un nome. -->
                <div v-if="altreSezioni.length" class="card elenco-soggetti">
                    <details v-for="sezione in altreSezioni" :key="`${sezione.tipo}-${sezione.entita.id}`" class="soggetto">
                        <summary class="soggetto__nome">
                            <span class="soggetto__freccia" aria-hidden="true">▸</span>
                            {{ sezione.entita.label }}
                        </summary>

                        <div class="soggetto__corpo">
                            <div class="soggetto__dettagli">
                                <span class="badge badge--tipo">{{ sezione.tipo }}</span>
                                <span v-if="sezione.entita.ruolo" class="card__ruolo">
                                    {{ ruoloLabels[sezione.entita.ruolo] ?? sezione.entita.ruolo }}
                                </span>
                                <span v-if="sezione.entita.descrizione" class="card__ruolo">
                                    <template v-if="sezione.entita.ruolo">· </template>{{ sezione.entita.descrizione }}
                                </span>
                            </div>
                            <DocumentiPubblici :sezione="sezione" :token="token" />
                        </div>
                    </details>
                </div>

                <!-- Verbali -->
                <div v-if="checklist.verbali && checklist.verbali.length" class="verbali">
                    <h2 class="verbali__heading">Verbali</h2>
                    <div v-for="v in checklist.verbali" :key="v.id" class="card verbale">
                        <div class="verbale__head">
                            <strong class="verbale__data">{{ fmtData(v.data_verbale) }}</strong>
                            <span v-if="v.titolo" class="verbale__titolo">{{ v.titolo }}</span>
                        </div>
                        <div v-if="v.tags && v.tags.length" class="verbale__tags">
                            <span v-for="t in v.tags" :key="t" class="verbale__tag">{{ t }}</span>
                        </div>
                        <div v-if="v.imprese_presenti.length || v.artigiani_presenti.length" class="verbale__presenti">
                            <span class="verbale__presenti-label">Presenti:</span>
                            {{ [...v.imprese_presenti, ...v.artigiani_presenti].join(' · ') }}
                        </div>
                        <div v-if="v.contenuto" class="verbale__contenuto">{{ v.contenuto }}</div>
                    </div>
                </div>

                <p class="pub-footer">Pagina pubblica di sola lettura · CantiereBoard</p>
            </div>
        </div>
    </div>
</template>

<style scoped>
.pub {
    min-height: 100vh;
    background: #f4f6f9;
    font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    color: #1c2733;
}

.pub-header {
    background: #0F2231;
    color: #dfe6ee;
    padding: 14px 20px;
    display: flex;
    align-items: center;
    gap: 10px;
}
.pub-header__logo { font-size: 1.3rem; }
.pub-header__title { font-weight: 700; font-size: 1rem; }

.pub-container {
    max-width: 960px;
    margin: 0 auto;
    padding: 24px 16px;
}

.pub-state { text-align: center; color: #6b7785; padding: 60px 0; }
.pub-state--error { color: #d6342c; }
.pub-state__title { font-size: 1.1rem; font-weight: 600; }
.pub-state__hint { color: #6b7785; margin-top: 8px; font-size: .9rem; }

/* Intestazione cantiere */
.cantiere-head { margin-bottom: 24px; }
.cantiere-head__nome { margin: 0 0 8px; font-size: 1.5rem; line-height: 1.2; }
.cantiere-head__descr { margin-top: 12px; color: #44505d; font-size: .92rem; }

.cantiere-meta {
    margin-top: 16px;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: 12px;
}
.meta-item__label {
    font-size: .72rem;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #6b7785;
}
.meta-item__value { font-weight: 500; }

.badge {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: .8rem;
    font-weight: 600;
}
.badge--stato { background: #e3f6ea; color: #1aa251; }
.badge--tipo { background: #eef1f5; color: #44505d; font-size: .75rem; padding: 2px 9px; }

/* Card sezione */
.card {
    background: #fff;
    border: 1px solid #e2e6ec;
    border-radius: 12px;
    padding: 16px;
    margin-bottom: 16px;
}
.card__title {
    margin: 0 0 14px;
    font-size: 1.05rem;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}
.card__ruolo { color: #6b7785; font-size: .85rem; font-weight: 400; }
.card__sottotitolo { color: #6b7785; font-size: .9rem; margin: -4px 0 4px; }

/* Imprese e artigiani: una riga per nome dentro un riquadro solo. Il
   triangolino è disegnato a mano perché quello di sistema sparisce appena il
   riepilogo diventa flex, e senza la riga sembra un titolo e non un comando. */
.elenco-soggetti { padding: 4px 16px; }
.soggetto { border-bottom: 1px solid #f0f2f5; }
.soggetto:last-child { border-bottom: none; }
.soggetto__nome {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 13px 2px;
    font-weight: 600;
    font-size: 1rem;
    cursor: pointer;
    list-style: none;
}
.soggetto__nome::-webkit-details-marker { display: none; }
.soggetto__nome:hover { color: #1f3a5f; }
.soggetto__freccia { display: inline-block; color: #9aa3ad; transition: transform .12s ease; }
.soggetto[open] .soggetto__freccia { transform: rotate(90deg); }
.soggetto__corpo { padding: 0 2px 12px 22px; }
.soggetto__dettagli { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-bottom: 4px; }

/* Verbali */
.verbali__heading { font-size: 1.15rem; margin: 28px 0 12px; color: #1c2733; }
.verbale__head { display: flex; align-items: baseline; flex-wrap: wrap; gap: 8px; }
.verbale__data { font-size: 1rem; }
.verbale__titolo { color: #44505d; }
.verbale__tags { margin-top: 8px; }
.verbale__tag {
    display: inline-block;
    background: #eef1f5;
    color: #44505d;
    padding: 2px 9px;
    border-radius: 999px;
    font-size: .76rem;
    margin: 0 4px 4px 0;
}
.verbale__presenti { margin-top: 8px; font-size: .88rem; color: #44505d; }
.verbale__presenti-label { color: #6b7785; text-transform: uppercase; font-size: .72rem; letter-spacing: .04em; margin-right: 4px; }
.verbale__contenuto { margin-top: 10px; white-space: pre-wrap; line-height: 1.5; color: #1c2733; font-size: .92rem; }

.pub-footer { text-align: center; color: #9aa3ad; font-size: .8rem; margin-top: 24px; }

/* Mobile */
@media (max-width: 600px) {
    .pub-header { padding: 12px 16px; }
    .pub-header__title { font-size: .92rem; }
    .pub-container { padding: 18px 12px; }
    .cantiere-head__nome { font-size: 1.3rem; }
    .card { padding: 14px 12px; }
    .elenco-soggetti { padding: 2px 12px; }
    .soggetto__corpo { padding-left: 4px; }
}
</style>
