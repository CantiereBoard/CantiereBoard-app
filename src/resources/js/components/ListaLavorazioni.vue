<script setup>
import { computed } from 'vue';
import { giorniFermi, giorniLavorati, interruzioni } from '../lib/interruzioni';
import { formatData, formatEuro } from '../lib/format';
import NomeAnagrafica from './NomeAnagrafica.vue';

/**
 * Le lavorazioni in tabella: la terza lettura dello stesso piano.
 *
 * Il diagramma mostra *quando*, il calendario mostra *in che giorno*, la lista
 * mostra **tutto insieme** — nomi per esteso, assegnatari, avanzamenti e
 * importi uno sotto l'altro, confrontabili a colpo d'occhio. È anche l'unica
 * vista che comprende le lavorazioni non ancora collocate nel tempo, che nel
 * diagramma sono una riga vuota e nel calendario non ci sono affatto.
 *
 * L'ordine è quello del diagramma, non un ordinamento per colonna: le due
 * viste devono raccontare la stessa cosa nella stessa sequenza, altrimenti
 * passare dall'una all'altra costringe a ricercare ogni volta la riga.
 */
const props = defineProps({
    // Righe già appiattite: { lavorazione, livello } — livello 0 o 1.
    righe: { type: Array, required: true },
    // 'reale' | 'relativa'
    scala: { type: String, default: 'reale' },
    dataZero: { type: String, default: null },
    // Gli importi si tolgono dove il piano si mostra a chi non è di casa: sono
    // il valore del contratto, e non c'entrano con quando si fanno le cose.
    // Il backend della pagina pubblica non li manda nemmeno; questa è la
    // colonna che altrimenti resterebbe lì vuota a chiedersi perché.
    conImporti: { type: Boolean, default: true },
    // Dove il piano si guarda e basta — la pagina pubblica — la spunta non ha
    // senso: chi legge non ha nulla da dichiarare terminato.
    modificabile: { type: Boolean, default: true },
});

const emit = defineEmits(['apri', 'inserisci', 'termina', 'sposta']);

/**
 * Nella scala relativa il Giorno 1 è l'apertura: prima non c'è un giorno da
 * scrivere, e la freccia indietro si spegne lì.
 */
function alPrimoGiorno(l) {
    return relativa.value && props.dataZero && giorno(l.data_inizio) <= giorno(props.dataZero);
}

const GIORNO_MS = 86_400_000;

function giorno(valore) {
    const [a, m, g] = String(valore).slice(0, 10).split('-').map(Number);

    return Date.UTC(a, m - 1, g);
}

const relativa = computed(() => props.scala === 'relativa');

/** Il periodo come lo legge chi guarda: date vere oppure numeri di giorno. */
function periodo(l) {
    if (!l.data_inizio) return null;

    if (!relativa.value) {
        return l.tipo === 'milestone'
            ? formatData(l.data_inizio)
            : `${formatData(l.data_inizio)} → ${formatData(l.data_fine)}`;
    }

    if (!props.dataZero) return '—';

    const dal = Math.round((giorno(l.data_inizio) - giorno(props.dataZero)) / GIORNO_MS) + 1;

    if (l.tipo === 'milestone') return `Giorno ${dal}`;

    const al = Math.round((giorno(l.data_fine) - giorno(props.dataZero)) / GIORNO_MS) + 1;

    return `Giorno ${dal} → ${al}`;
}

/**
 * Estremi inclusi: una lavorazione che comincia e finisce lo stesso giorno dura 1.
 * Le pause non contano: la durata è quanto si lavora, e la colonna lo dice.
 */
function durata(l) {
    if (!l.data_inizio || l.tipo === 'milestone') return null;

    return giorniLavorati(l);
}

function maturato(l) {
    return l.importo === null || l.importo === undefined
        ? null
        : l.importo * (l.avanzamento ?? 0) / 100;
}

/**
 * I totali della tabella.
 *
 * Le lavorazioni senza importo si contano invece di essere trattate come zero:
 * un totale che le ignora in silenzio sembra completo e non lo è.
 */
const totali = computed(() => {
    let importo = 0;
    let maturati = 0;
    let senzaImporto = 0;
    let aForfait = 0;

    for (const { lavorazione: l } of props.righe) {
        // Le lavorazioni comprese in un forfait hanno il loro valore altrove:
        // sommarlo qui conterebbe due volte gli stessi soldi, e contarle fra
        // quelle senza importo direbbe che manca un dato che invece c'è.
        if (l.preventivo) {
            aForfait++;
            continue;
        }

        if (l.importo === null || l.importo === undefined) {
            senzaImporto++;
            continue;
        }

        importo += l.importo;
        maturati += maturato(l);
    }

    return { importo, maturati, senzaImporto, aForfait };
});
</script>

<template>
    <div class="card lista-lavorazioni">
        <p v-if="!righe.length" class="muted" style="margin:0;">
            Nessuna lavorazione in questo diagramma.
        </p>

        <table v-else>
            <thead>
                <tr>
                    <th>Lavorazione</th>
                    <th>Assegnata a</th>
                    <th>{{ relativa ? 'Giorni' : 'Periodo' }}</th>
                    <th class="numero">Durata</th>
                    <th class="numero">Avanz.</th>
                    <template v-if="conImporti">
                        <th class="numero">Importo</th>
                        <th class="numero">Maturato</th>
                    </template>
                </tr>
            </thead>

            <tbody>
                <tr
                    v-for="{ lavorazione: l, livello } in righe"
                    :key="l.id"
                    :class="{ figlia: livello > 0, provvisoria: !l.confermata, 'non-collocata': !l.data_inizio }"
                    @click="emit('apri', l)"
                >
                    <td class="nome">
                        <!-- Aggiunge una lavorazione sopra questa riga, invece
                             che in coda: si posiziona sulla riga intera. -->
                        <button
                            v-if="modificabile"
                            type="button"
                            class="inserisci"
                            title="Aggiungi una lavorazione qui"
                            @click.stop="emit('inserisci', l)"
                        ><span>+</span></button>
                        <span v-if="livello > 0" class="ramo">└─</span>
                        <span v-if="l.tipo === 'milestone'" class="rombo" title="Milestone">◆</span>
                        {{ l.nome }}
                        <span v-if="!l.confermata" class="pill provvisoria">da confermare</span>
                        <!-- Aspetta una decisione: si vede qui e nella dashboard,
                             senza dover aprire la lavorazione. -->
                        <span v-if="l.da_programmare" class="pill da-programmare">da programmare</span>
                    </td>

                    <td data-label="Assegnata a">
                        <!-- Il nome apre la scheda dell'anagrafica, fermando il clic
                             che aprirebbe la lavorazione. Nella pagina pubblica non
                             succede niente: da lì il server manda nome e colore ma
                             non l'id, e senza id il nome resta testo. -->
                        <template v-if="l.assegnatario">
                            <NomeAnagrafica
                                :tipo="l.assegnatario.tipo"
                                :id="l.assegnatario.id"
                                :nome="l.assegnatario.nome"
                                :colore="l.assegnatario.colore || '#7a8794'"
                            />
                        </template>
                        <span v-else class="muted">—</span>
                    </td>

                    <td :data-label="relativa ? 'Giorni' : 'Periodo'">
                        <span v-if="periodo(l)">{{ periodo(l) }}</span>
                        <span v-else class="muted">da collocare</span>
                        <!-- Lo spostamento rapido: un giorno prima o dopo,
                             salvato subito, con le dipendenti che seguono come
                             quando si trascina la barra. -->
                        <span v-if="modificabile && l.data_inizio" class="sposta" @click.stop>
                            <button type="button" title="Anticipa di un giorno" aria-label="Anticipa di un giorno"
                                    :disabled="alPrimoGiorno(l)"
                                    @click="emit('sposta', { lavorazione: l, giorni: -1 })">◀</button>
                            <button type="button" title="Posticipa di un giorno" aria-label="Posticipa di un giorno"
                                    @click="emit('sposta', { lavorazione: l, giorni: 1 })">▶</button>
                        </span>
                    </td>

                    <td class="numero" data-label="Durata">
                        <span v-if="durata(l)">{{ durata(l) }} g</span>
                        <span v-if="interruzioni(l).length" class="muted interrotta"
                              :title="`Ferma ${giorniFermi(l)} giorni in ${interruzioni(l).length === 1 ? 'una pausa' : interruzioni(l).length + ' pause'}`">⏸ {{ giorniFermi(l) }}</span>
                        <span v-else class="muted">—</span>
                    </td>

                    <!-- La spunta sta nella colonna dell'avanzamento perché è
                         quello che cambia: «terminata» non è uno stato a parte,
                         è il 100%. Il click non deve propagarsi alla riga, o
                         segnare e aprire il dettaglio sarebbero lo stesso gesto. -->
                    <td class="numero" data-label="Avanzamento">
                        <label
                            v-if="modificabile"
                            class="spunta"
                            :title="l.avanzamento === 100 ? 'Togli il segno di terminata' : 'Segna come terminata'"
                            @click.stop
                        >
                            <input
                                type="checkbox"
                                :checked="l.avanzamento === 100"
                                @change="emit('termina', { lavorazione: l, terminata: $event.target.checked })"
                            />
                            <span :class="{ completa: l.avanzamento === 100 }">{{ l.avanzamento ?? 0 }}%</span>
                        </label>
                        <span v-else :class="{ completa: l.avanzamento === 100 }">{{ l.avanzamento ?? 0 }}%</span>
                    </td>
                    <template v-if="conImporti">
                        <!-- A forfait il prezzo c'è, ma non è suo: scrivere «—»
                             lo farebbe leggere come «non lo sappiamo ancora». -->
                        <td class="numero" data-label="Importo">
                            <span v-if="l.preventivo" class="pill" :title="l.preventivo.oggetto">a forfait</span>
                            <span v-else>{{ formatEuro(l.importo) }}</span>
                        </td>
                        <td class="numero" data-label="Maturato">
                            <span v-if="l.preventivo" class="muted">—</span>
                            <span v-else>{{ formatEuro(maturato(l)) }}</span>
                        </td>
                    </template>
                </tr>
            </tbody>

            <tfoot v-if="conImporti">
                <tr>
                    <td colspan="5">
                        Totale
                        <small v-if="totali.senzaImporto" class="muted">
                            — {{ totali.senzaImporto }}
                            {{ totali.senzaImporto === 1 ? 'lavorazione' : 'lavorazioni' }}
                            senza importo, quindi non {{ totali.senzaImporto === 1 ? 'compresa' : 'comprese' }}
                        </small>
                        <small v-if="totali.aForfait" class="muted">
                            — {{ totali.aForfait }}
                            {{ totali.aForfait === 1 ? 'lavorazione è compresa' : 'lavorazioni sono comprese' }}
                            in un forfait, e il loro valore sta nel preventivo
                        </small>
                    </td>
                    <td class="numero" data-label="Totale importo">{{ formatEuro(totali.importo) }}</td>
                    <td class="numero" data-label="Totale maturato">{{ formatEuro(totali.maturati) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>

<style scoped>
/* Accanto alla durata, i giorni fermi: la durata è quanto si lavora, e senza
   questo segno una lavorazione da 10 giorni distesa su un mese sembrerebbe un
   errore di date. */
.interrotta { display: block; font-size: 11px; white-space: nowrap; }

/* Le due frecce accanto al periodo: piccole, perché la riga resta da leggere,
   ma abbastanza grandi da prenderle col dito. */
.sposta { display: inline-flex; gap: 2px; margin-left: 6px; vertical-align: middle; }
.sposta button {
    width: 24px; height: 22px; padding: 0;
    border: 1px solid var(--border); border-radius: 4px;
    background: #fff; color: #5d6873; font-size: 10px; line-height: 1; cursor: pointer;
}
.sposta button:hover:not(:disabled) { background: #eef4fb; color: var(--primary); border-color: var(--primary); }
.sposta button:disabled { opacity: .35; cursor: default; }
@media (hover: none) { .sposta button { width: 30px; height: 28px; } }

.lista-lavorazioni { overflow-x: auto; }

table { width: 100%; border-collapse: collapse; font-size: 14px; }

th {
    text-align: left;
    font-size: .78rem;
    letter-spacing: .04em;
    text-transform: uppercase;
    color: #6b7280;
    padding: 0 10px 8px;
    border-bottom: 1px solid var(--border);
    white-space: nowrap;
}

td { padding: 8px 10px; border-bottom: 1px solid #f1f4f7; }
th.numero, td.numero { text-align: right; white-space: nowrap; }

/* Relativa perché il «+» a cavallo del bordo superiore si stenda su tutta la
   riga, non sulla sola prima cella. */
tbody tr { cursor: pointer; position: relative; }
tbody tr:hover { background: #eef4fb; }

.nome { font-weight: 600; }
tbody tr.figlia .nome { padding-left: 26px; font-weight: 400; color: #48545f; }

/* Stessa grammatica del diagramma: attenuato vuol dire "non ancora collocato",
   tratteggiato vuol dire "ancora un'ipotesi". */
tbody tr.non-collocata .nome { color: #98a2ad; }
/* I due stati di attesa con gli stessi segni del diagramma: tratteggio per
   l'ipotesi, puntini viola per la decisione che manca. Erano due bollini
   arancioni quasi identici, e per distinguerli bisognava leggerli. */
.nome .pill.provvisoria { background: #fff; border: 1.5px dashed #8b95a1; color: #5f6b77; }
.nome .pill.da-programmare { background: #fff; border: 2px dotted #7c4dbd; color: #7c4dbd; font-weight: 600; }

/* Su mobile la prima cella fa da titolo della scheda, come nelle altre
   tabelle del progetto: niente etichetta sopra, ma un po' più di corpo. */
@media (max-width: 768px) {
    .nome { font-size: 15px; }
}

/* La percentuale e la sua spunta restano insieme e allineate a destra come i
   numeri accanto: la casella non deve sembrare una colonna in più. */
.spunta {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    cursor: pointer;
}

.spunta input { cursor: pointer; margin: 0; accent-color: var(--verde); }

.completa { color: var(--verde); font-weight: 600; }

.ramo { color: #b6bfc8; font-size: 11px; margin-right: 4px; }
.rombo { color: #4a5563; margin-right: 3px; }

/* Il «+» fra una riga e l'altra: una striscia sottile sul bordo superiore di
   ogni riga, che inserisce la nuova lavorazione proprio lì invece che in coda.
   Il pallino si affaccia appena si passa sulla riga; la linea compare solo
   sulla striscia, per dire esattamente fra quali due righe finirà. */
.inserisci {
    position: absolute;
    left: 0;
    right: 0;
    top: -6px;
    height: 12px;
    z-index: 4;
    padding: 0;
    border: 0;
    background: transparent;
    cursor: pointer;
}

.inserisci::before {
    content: '';
    position: absolute;
    left: 20px;
    right: 8px;
    top: 5px;
    height: 2px;
    border-radius: 1px;
    background: var(--primary);
    opacity: 0;
    transition: opacity .12s;
}

.inserisci span {
    position: absolute;
    left: 4px;
    top: -1px;
    width: 14px;
    height: 14px;
    border-radius: 50%;
    background: var(--primary);
    color: #fff;
    font-size: 12px;
    font-weight: 700;
    line-height: 14px;
    text-align: center;
    opacity: 0;
    transition: opacity .12s;
}

tbody tr:hover .inserisci span { opacity: .45; }
.inserisci:hover span,
.inserisci:hover::before,
.inserisci:focus-visible span,
.inserisci:focus-visible::before { opacity: 1; }

/* Senza puntatore che passa sopra non c'è niente che lo faccia affacciare:
   sugli schermi tattili il pallino resta sempre lì, discreto. */
@media (hover: none) {
    .inserisci span { opacity: .45; }
}

tfoot td {
    padding-top: 10px;
    border-top: 2px solid var(--border);
    border-bottom: 0;
    font-weight: 700;
}

tfoot small { font-weight: 400; }

/* Sotto i 768px il foglio di stile globale impila le tabelle in schede, una
   riga per lavorazione, con l'intestazione di colonna presa da data-label. Qui
   resta da rimediare a ciò che quella trasformazione non può sapere: i numeri
   allineati a destra in una scheda vanno a sinistra come tutto il resto, e la
   riga dei totali va distinta dalle altre, che ormai le somigliano. */
@media (max-width: 768px) {
    td.numero { text-align: left; }

    tfoot td {
        border-top: 0;
        padding-top: 6px;
    }

    tfoot tr {
        border-color: var(--primary-dark);
        border-width: 2px;
    }
}
</style>
