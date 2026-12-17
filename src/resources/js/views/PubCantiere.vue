<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { formatData as fmtData } from '../lib/format';
import { contiene } from '../lib/ricerca';
import DocumentiPubblici from '../components/DocumentiPubblici.vue';
import TestoEvidenziato from '../components/TestoEvidenziato.vue';
import TestoConLink from '../components/TestoConLink.vue';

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
const tutteLeAltre = computed(() => (checklist.value?.sezioni ?? [])
    .filter((s) => s.tipo !== 'cantiere')
    .sort((a, b) => String(a.entita.label).localeCompare(String(b.entita.label), 'it', { sensitivity: 'base' })));

// --- Ricerca -------------------------------------------------------------

/**
 * Cerca nei verbali e nei documenti della pagina, anche dentro i PDF.
 *
 * Il testo dei PDF sta solo sul server, quindi si chiede a lui: risponde con
 * cosa tenere e con il pezzo di testo in cui la parola compare. La pagina poi
 * filtra quello che ha già, senza ricaricarlo.
 *
 * Mentre si cerca si vede solo quello che corrisponde, e le imprese con un
 * documento trovato si aprono da sole: chi cerca un nome in un POS non deve
 * aprire venti righe per scoprire in quale sta.
 */
const termine = ref('');
const risultati = ref(null);   // null = non si sta cercando: si vede tutto
const cercando = ref(false);
const erroreRicerca = ref('');

let attesa = null;
let ultima = 0;

watch(termine, (valore) => {
    clearTimeout(attesa);
    erroreRicerca.value = '';

    if (valore.trim().length < 2) {
        risultati.value = null;
        cercando.value = false;

        return;
    }

    cercando.value = true;
    attesa = setTimeout(() => cerca(valore.trim()), 350);
});

async function cerca(parola) {
    // Le risposte possono arrivare in disordine: vale solo l'ultima chiesta.
    const questa = ++ultima;

    try {
        const res = await fetch(
            `/api/pub/cantieri/${token}/cerca?q=${encodeURIComponent(parola)}`,
            { headers: { Accept: 'application/json' } },
        );

        if (questa !== ultima) return;

        if (!res.ok) {
            erroreRicerca.value = res.status === 429
                ? 'Troppe ricerche in poco tempo: aspetta qualche secondo e riprova.'
                : 'La ricerca non è riuscita.';

            return;
        }

        const dati = await res.json();
        risultati.value = {
            termine: parola,
            documenti: Object.fromEntries(dati.documenti.map((d) => [d.id, d.estratto])),
            verbali: Object.fromEntries(dati.verbali.map((v) => [v.id, v.estratto])),
        };
    } catch {
        if (questa === ultima) erroreRicerca.value = 'Impossibile raggiungere il server.';
    } finally {
        if (questa === ultima) cercando.value = false;
    }
}

/** La parola da evidenziare: quella di cui si stanno mostrando i risultati. */
const evidenzia = computed(() => risultati.value?.termine ?? '');

/** Gli estratti dei documenti trovati, che le righe mostrano sotto il nome. */
const estratti = computed(() => {
    const out = {};

    for (const [id, estratto] of Object.entries(risultati.value?.documenti ?? {})) {
        if (estratto) out[id] = estratto;
    }

    return out;
});

/** Una sezione con i soli documenti trovati. */
function soloTrovati(sezione) {
    const trovati = risultati.value.documenti;

    return {
        ...sezione,
        documenti: sezione.documenti.filter((c) => c.documento.id in trovati),
        allegati: (sezione.allegati ?? []).filter((a) => a.id in trovati),
    };
}

const haDocumenti = (sezione) => sezione.documenti.length > 0 || (sezione.allegati ?? []).length > 0;

const cantiereMostrato = computed(() => {
    if (!sezioneCantiere.value || !risultati.value) return sezioneCantiere.value;

    const filtrata = soloTrovati(sezioneCantiere.value);

    return haDocumenti(filtrata) ? filtrata : null;
});

/**
 * Le imprese e gli artigiani da mostrare. Mentre si cerca restano quelli con
 * un documento trovato — con quei documenti soli — e quelli il cui **nome**
 * corrisponde, con tutti i loro documenti: chi scrive il nome di un'impresa
 * vuole vedere le sue carte, non sapere che nessuna contiene il suo nome.
 */
const altreSezioni = computed(() => {
    if (!risultati.value) return tutteLeAltre.value.map((sezione) => ({ sezione, aperta: false }));

    return tutteLeAltre.value.flatMap((sezione) => {
        if (contiene(sezione.entita.label, risultati.value.termine)) {
            return [{ sezione, aperta: true }];
        }

        const filtrata = soloTrovati(sezione);

        return haDocumenti(filtrata) ? [{ sezione: filtrata, aperta: true }] : [];
    });
});

const verbaliMostrati = computed(() => {
    const tutti = checklist.value?.verbali ?? [];

    return risultati.value ? tutti.filter((v) => v.id in risultati.value.verbali) : tutti;
});

const quantiTrovati = computed(() => {
    if (!risultati.value) return 0;

    return Object.keys(risultati.value.documenti).length
        + Object.keys(risultati.value.verbali).length
        // Le imprese trovate per nome, che documenti trovati magari non ne hanno.
        + tutteLeAltre.value.filter((s) => contiene(s.entita.label, risultati.value.termine)).length;
});

</script>

<template>
    <!-- Testata e piede li mette la cornice delle pagine pubbliche: vedi
         LayoutPubblico. -->
    <div class="pub">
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
                        <TestoConLink :testo="checklist.cantiere.descrizione" />
                    </div>
                </div>

                <!-- La ricerca: verbali e documenti, anche dentro i PDF. -->
                <div class="ricerca">
                    <input
                        v-model="termine"
                        type="search"
                        class="ricerca__campo"
                        placeholder="Cerca nei verbali e nei documenti, anche dentro i PDF…"
                        aria-label="Cerca nei verbali e nei documenti"
                    />
                    <div class="ricerca__stato" aria-live="polite">
                        <template v-if="erroreRicerca">{{ erroreRicerca }}</template>
                        <template v-else-if="cercando">Ricerca…</template>
                        <template v-else-if="risultati && quantiTrovati === 0">
                            Nessun risultato per «{{ risultati.termine }}».
                        </template>
                        <template v-else-if="risultati">
                            {{ quantiTrovati === 1 ? '1 risultato' : `${quantiTrovati} risultati` }}
                            per «{{ risultati.termine }}».
                        </template>
                        <template v-else-if="termine.trim().length === 1">Scrivi almeno due caratteri.</template>
                        <!-- Detto prima, non dopo una ricerca andata a vuoto:
                             una scansione è una fotografia, e dentro non si cerca. -->
                        <template v-else>I PDF scansionati come immagine si trovano solo per nome.</template>
                    </div>
                </div>

                <!-- Il cantiere: aperto, come prima. -->
                <div v-if="cantiereMostrato" class="card">
                    <h2 class="card__title">
                        <span class="badge badge--tipo">cantiere</span>
                        <span class="card__entita">{{ cantiereMostrato.entita.label }}</span>
                    </h2>
                    <DocumentiPubblici :sezione="cantiereMostrato" :token="token" :termine="evidenzia" :estratti="estratti" />
                </div>

                <!-- Imprese e artigiani: solo il nome, e i documenti a
                     richiesta. Il tipo e il ruolo stanno dentro, perché fuori
                     allungherebbero una riga che deve servire a trovare un nome. -->
                <div v-if="altreSezioni.length" class="card elenco-soggetti">
                    <!-- La chiave cambia con la ricerca: una riga aperta dai
                         risultati e poi chiusa a mano deve riaprirsi alla
                         ricerca dopo, e tornare chiusa quando si smette. -->
                    <details
                        v-for="{ sezione, aperta } in altreSezioni"
                        :key="`${sezione.tipo}-${sezione.entita.id}-${evidenzia}`"
                        class="soggetto"
                        :open="aperta"
                    >
                        <summary class="soggetto__nome">
                            <span class="soggetto__freccia" aria-hidden="true">▸</span>
                            <!-- In uno span: il riepilogo è un flex con lo spazio
                                 fra i figli, e i pezzi evidenziati si
                                 staccherebbero dal resto del nome. -->
                            <span><TestoEvidenziato :testo="sezione.entita.label" :termine="evidenzia" /></span>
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
                            <DocumentiPubblici :sezione="sezione" :token="token" :termine="evidenzia" :estratti="estratti" />
                        </div>
                    </details>
                </div>

                <!-- Verbali -->
                <div v-if="verbaliMostrati.length" class="verbali">
                    <h2 class="verbali__heading">Verbali</h2>
                    <div v-for="v in verbaliMostrati" :key="v.id" class="card verbale">
                        <div class="verbale__head">
                            <strong class="verbale__data">{{ fmtData(v.data_verbale) }}</strong>
                            <span v-if="v.titolo" class="verbale__titolo"><TestoEvidenziato :testo="v.titolo" :termine="evidenzia" /></span>
                        </div>
                        <div v-if="v.tags && v.tags.length" class="verbale__tags">
                            <span v-for="t in v.tags" :key="t" class="verbale__tag"><TestoEvidenziato :testo="t" :termine="evidenzia" /></span>
                        </div>
                        <div v-if="v.imprese_presenti.length || v.artigiani_presenti.length" class="verbale__presenti">
                            <span class="verbale__presenti-label">Presenti:</span>
                            <TestoEvidenziato :testo="[...v.imprese_presenti, ...v.artigiani_presenti].join(' · ')" :termine="evidenzia" />
                        </div>
                        <!-- Il testo intero e non l'estratto: il verbale qui si
                             legge per intero comunque, e la parola si ritrova
                             evidenziata dove sta. -->
                        <div v-if="v.contenuto" class="verbale__contenuto"><TestoEvidenziato :testo="v.contenuto" :termine="evidenzia" /></div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</template>

<style scoped>
.pub {
    font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    color: #1c2733;
}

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

/* Ricerca */
.ricerca { margin-bottom: 18px; }
.ricerca__campo {
    width: 100%;
    box-sizing: border-box;
    padding: 11px 14px;
    font: inherit;
    font-size: 1rem;
    border: 1px solid #cfd6df;
    border-radius: 10px;
    background: #fff;
    color: #1c2733;
}
.ricerca__campo:focus { outline: 2px solid #1f3a5f33; border-color: #1f3a5f; }
.ricerca__stato { margin-top: 6px; min-height: 1.2em; font-size: .85rem; color: #6b7785; }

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


/* Mobile */
@media (max-width: 600px) {
    .pub-container { padding: 18px 12px; }
    .cantiere-head__nome { font-size: 1.3rem; }
    .card { padding: 14px 12px; }
    .elenco-soggetti { padding: 2px 12px; }
    .soggetto__corpo { padding-left: 4px; }
}
</style>
