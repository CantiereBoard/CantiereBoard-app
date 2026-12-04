<script setup>
import { ref, computed, watch } from 'vue';

/**
 * Il modulo di una voce del PSC o del fascicolo: una lavorazione o un
 * intervento di manutenzione.
 *
 * Lo stesso per la libreria dello studio e per il piano del cantiere, perché
 * le voci passano dall'una all'altro e devono avere la stessa forma da tutte e
 * due le parti. Cambia poco: nel cantiere c'è il collegamento al Gantt e la
 * stima scritta a mano, in libreria la categoria.
 *
 * Lavora su una copia e restituisce le modifiche solo al «Salva»: una voce si
 * scrive per un quarto d'ora, e salvarla a ogni tasto vorrebbe dire una
 * richiesta per lettera e nessun modo di tornare indietro.
 */
const props = defineProps({
    voce: { type: Object, required: true },
    tipo: { type: String, required: true },
    // rischi [{chiave, nome}], stime {1: 'Basso'…}, campi_voce, etichetta_misure
    catalogo: { type: Object, required: true },
    modificabile: { type: Boolean, default: true },
    lavorazioniGantt: { type: Array, default: () => [] },
    inLibreria: { type: Boolean, default: false },
    salvando: { type: Boolean, default: false },
    // Il CSE del cantiere: chi firma di solito un adeguamento scritto
    // durante i lavori. Si propone, non si impone.
    coordinatore: { type: String, default: null },
    // Il numero della voce nel piano: la scheda II-2.n adegua la II-1.n.
    numero: { type: Number, default: null },
});

const emit = defineEmits(['salva', 'annulla']);

const bozza = ref(null);
const soloSpuntati = ref(false);

function copia(v) {
    return {
        nome: v.nome ?? '',
        categoria: v.categoria ?? '',
        descrizione: v.descrizione ?? '',
        rischi: { ...(v.rischi ?? {}) },
        altri_rischi: v.altri_rischi ?? '',
        misure: v.misure ?? '',
        campi: { ...(v.campi ?? {}) },
        stima: v.stima ?? null,
        lavorazione_id: v.lavorazione_id ?? null,
        adeguamenti: (v.adeguamenti ?? []).map((a) => ({
            data: a.data ?? '', punto: a.punto ?? '', modifica: a.modifica ?? '',
            dotazione: a.dotazione ?? '', ausiliarie: a.ausiliarie ?? '', autore: a.autore ?? '',
        })),
    };
}

/*
 * Le schede II-2 (docs/psc.md): solo per un intervento del fascicolo nel
 * cantiere. In libreria no: gli adeguamenti sono di quell'opera.
 */
const conAdeguamenti = computed(() => props.tipo === 'fascicolo' && !props.inLibreria);

function oggi() {
    const d = new Date();
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}

function aggiungiAdeguamento() {
    bozza.value.adeguamenti.push({
        data: oggi(), punto: '', modifica: '', dotazione: '', ausiliarie: '', autore: props.coordinatore ?? '',
    });
}

function togliAdeguamento(i) {
    const a = bozza.value.adeguamenti[i];
    if ((a.modifica || a.dotazione || a.ausiliarie) && !confirm("Togliere questo adeguamento dalla scheda II-2?")) return;
    bozza.value.adeguamenti.splice(i, 1);
}

watch(() => props.voce, (v) => { bozza.value = copia(v); }, { immediate: true });

const rischiMostrati = computed(() => (soloSpuntati.value
    ? props.catalogo.rischi.filter((r) => bozza.value.rischi[r.chiave])
    : props.catalogo.rischi));

const quantiRischi = computed(() => Object.values(bozza.value.rischi).filter(Boolean).length);

/** La stima che il server calcolerebbe: la più alta fra i rischi. */
const stimaCalcolata = computed(() => {
    const stime = Object.values(bozza.value.rischi).filter(Boolean).map(Number);
    return stime.length ? Math.max(...stime) : null;
});

function impostaRischio(chiave, valore) {
    const rischi = { ...bozza.value.rischi };
    if (valore) {
        rischi[chiave] = Number(valore);
    } else {
        delete rischi[chiave];
    }
    bozza.value.rischi = rischi;
}

const etichettaDescrizione = computed(() => (props.tipo === 'psc' ? 'Descrizione della lavorazione' : "Descrizione dell'intervento"));

// Nel fascicolo la periodicità sta in alto, accanto al nome: è la prima cosa
// che si cerca in una scheda di manutenzione. Gli altri campi seguono le misure.
const campiInAlto = computed(() => Object.entries(props.catalogo.campi_voce ?? {})
    .filter(([k]) => ['contesto', 'periodicita', 'impresa'].includes(k)));
const campiInBasso = computed(() => Object.entries(props.catalogo.campi_voce ?? {})
    .filter(([k]) => !['contesto', 'periodicita', 'impresa'].includes(k)));

function salva() {
    const dati = { ...bozza.value };
    if (!props.inLibreria) {
        delete dati.categoria;
    } else {
        delete dati.stima;
        delete dati.lavorazione_id;
    }
    if (conAdeguamenti.value) {
        // Una riga aggiunta e lasciata vuota non è un adeguamento: si lascia
        // cadere invece di farla rifiutare dal server.
        dati.adeguamenti = bozza.value.adeguamenti
            .filter((a) => [a.modifica, a.dotazione, a.ausiliarie].some((t) => t.trim() !== ''))
            .map((a) => ({ ...a, punto: a.punto || null }));
    } else {
        delete dati.adeguamenti;
    }
    emit('salva', dati);
}

/**
 * Le lavorazioni divise per diagramma, nell'ordine in cui arrivano (il server
 * le manda già raggruppate). Con un solo diagramma il gruppo non serve.
 */
const programmi = computed(() => {
    const gruppi = [];
    for (const l of props.lavorazioniGantt) {
        let g = gruppi[gruppi.length - 1];
        if (!g || g.id !== l.gantt_id) {
            g = { id: l.gantt_id, nome: l.gantt ?? 'Gantt', lavorazioni: [] };
            gruppi.push(g);
        }
        g.lavorazioni.push(l);
    }
    return gruppi;
});

function etichettaGantt(l) {
    return [l.nome, l.periodo, l.assegnatario].filter(Boolean).join(' · ');
}

/*
 * La lavorazione scelta, mostrata su due righe: sopra il programma, sotto la
 * lavorazione. Con più programmi due lavorazioni possono chiamarsi uguali, e
 * la tendina chiusa mostrava solo il nome. Le opzioni di una tendina non
 * vanno a capo: la tendina vera sta sopra il riquadro, trasparente, e si apre
 * dove si clicca.
 */
const sceltaGantt = computed(() => props.lavorazioniGantt.find((l) => l.id === bozza.value?.lavorazione_id) ?? null);
</script>

<template>
    <form v-if="bozza" class="editor-voce" @submit.prevent="salva">
        <fieldset :disabled="!modificabile" style="border:0; padding:0; margin:0; min-width:0;">
            <div class="form-row">
                <div>
                    <label>Nome</label>
                    <input v-model="bozza.nome" required maxlength="255" />
                </div>
                <div v-if="inLibreria">
                    <label>Categoria</label>
                    <input v-model="bozza.categoria" maxlength="80" placeholder="Es. Coperture, Impianti, Demolizioni" />
                </div>
                <div v-else-if="tipo === 'psc' && lavorazioniGantt.length">
                    <label>Lavorazione del Gantt</label>
                    <div class="scelta-gantt">
                        <div class="riquadro" aria-hidden="true">
                            <template v-if="sceltaGantt">
                                <span class="programma">📅 {{ sceltaGantt.gantt ?? 'Gantt' }}</span>
                                <span class="lavorazione">{{ etichettaGantt(sceltaGantt) }}</span>
                            </template>
                            <span v-else class="lavorazione muted">— nessuna —</span>
                            <span class="freccia">▾</span>
                        </div>
                    <select v-model="bozza.lavorazione_id" aria-label="Lavorazione del Gantt">
                        <option :value="null">— nessuna —</option>
                        <template v-if="programmi.length > 1">
                            <optgroup v-for="g in programmi" :key="g.id" :label="g.nome">
                                <option v-for="l in g.lavorazioni" :key="l.id" :value="l.id">{{ etichettaGantt(l) }}</option>
                            </optgroup>
                        </template>
                        <template v-else>
                            <option v-for="l in lavorazioniGantt" :key="l.id" :value="l.id">{{ etichettaGantt(l) }}</option>
                        </template>
                    </select>
                    </div>
                </div>
            </div>

            <div class="form-field">
                <label>{{ etichettaDescrizione }}</label>
                <textarea v-model="bozza.descrizione" rows="3"></textarea>
            </div>

            <div v-for="[chiave, nome] in campiInAlto" :key="chiave" class="form-field">
                <label>{{ nome }}</label>
                <input v-if="chiave !== 'contesto'" v-model="bozza.campi[chiave]"
                       :placeholder="chiave === 'impresa' && !inLibreria ? 'Se vuoto e collegata al Gantt, vale l\'impresa del Gantt' : ''" />
                <textarea v-else v-model="bozza.campi[chiave]" rows="2"></textarea>
            </div>

            <div class="form-field">
                <div class="testa-rischi">
                    <label style="margin:0;">Rischi <span class="muted">({{ quantiRischi }} individuati)</span></label>
                    <label class="muted solo-individuati">
                        <input v-model="soloSpuntati" type="checkbox" /> solo quelli individuati
                    </label>
                </div>
                <div class="griglia-rischi">
                    <label v-for="r in rischiMostrati" :key="r.chiave" class="rischio" :class="{ acceso: bozza.rischi[r.chiave] }">
                        <span>{{ r.nome }}</span>
                        <select :value="bozza.rischi[r.chiave] ?? ''" @change="impostaRischio(r.chiave, $event.target.value)">
                            <option value="">—</option>
                            <option v-for="(nome, s) in catalogo.stime" :key="s" :value="s">{{ s }} {{ nome }}</option>
                        </select>
                    </label>
                </div>
            </div>

            <div class="form-field">
                <label>Altri rischi <span class="muted">(non presenti nell'elenco)</span></label>
                <textarea v-model="bozza.altri_rischi" rows="2"></textarea>
            </div>

            <div class="form-field">
                <label>{{ catalogo.etichetta_misure }}</label>
                <textarea v-model="bozza.misure" rows="6" placeholder="Una riga che comincia con «- » diventa una voce di elenco."></textarea>
            </div>

            <div v-for="[chiave, nome] in campiInBasso" :key="chiave" class="form-field">
                <label>{{ nome }}</label>
                <textarea v-model="bozza.campi[chiave]" rows="3"></textarea>
            </div>

            <div v-if="conAdeguamenti" class="form-field adeguamenti">
                <label style="margin:0;">
                    Adeguamenti <span class="muted">— scheda II-2{{ numero ? `.${numero}` : '' }}</span>
                </label>
                <p class="muted spiega">
                    Quando l'opera realizzata cambia rispetto a questa scheda — un accesso spostato, un ancoraggio
                    aggiunto, un impianto diverso — si scrive qui che cosa è cambiato e come cambiano le misure.
                    Le misure scritte sopra restano quelle del progetto.
                </p>
                <div v-for="(a, i) in bozza.adeguamenti" :key="i" class="adeguamento">
                    <div class="form-row tre">
                        <div>
                            <label>Data</label>
                            <input v-model="a.data" type="date" required />
                        </div>
                        <div>
                            <label>Punto critico</label>
                            <select v-model="a.punto">
                                <option value="">—</option>
                                <option v-for="(nome, k) in catalogo.punti_critici" :key="k" :value="k">{{ nome }}</option>
                            </select>
                        </div>
                        <div>
                            <label>Redatto da</label>
                            <input v-model="a.autore" maxlength="255" />
                        </div>
                    </div>
                    <div class="form-field">
                        <label>Modifica intervenuta nell'opera</label>
                        <textarea v-model="a.modifica" rows="2" required></textarea>
                    </div>
                    <div class="form-row">
                        <div>
                            <label>{{ catalogo.etichetta_misure }}</label>
                            <textarea v-model="a.dotazione" rows="3"></textarea>
                        </div>
                        <div>
                            <label>Misure preventive e protettive ausiliarie</label>
                            <textarea v-model="a.ausiliarie" rows="3"></textarea>
                        </div>
                    </div>
                    <button v-if="modificabile" type="button" class="btn btn-light btn-sm" @click="togliAdeguamento(i)">✕ Togli</button>
                </div>
                <button v-if="modificabile" type="button" class="btn btn-light btn-sm" @click="aggiungiAdeguamento">+ Aggiungi adeguamento</button>
            </div>

            <div v-if="tipo === 'psc' && !inLibreria" class="form-field">
                <label>Stima del rischio della fase</label>
                <select v-model="bozza.stima" style="max-width:320px;">
                    <option :value="null">
                        Automatica: la più alta fra i rischi{{ stimaCalcolata ? ` (${stimaCalcolata} ${catalogo.stime[stimaCalcolata]})` : '' }}
                    </option>
                    <option v-for="(nome, s) in catalogo.stime" :key="s" :value="Number(s)">{{ s }} {{ nome }}</option>
                </select>
            </div>
        </fieldset>

        <div v-if="modificabile" class="azioni">
            <button type="submit" class="btn btn-sm" :disabled="salvando">{{ salvando ? 'Salvo…' : 'Salva' }}</button>
            <button type="button" class="btn btn-light btn-sm" @click="emit('annulla')">Chiudi</button>
        </div>
    </form>
</template>

<style scoped>
.scelta-gantt { position: relative; }
.scelta-gantt .riquadro { border: 1px solid var(--border); border-radius: 6px; padding: 5px 28px 5px 10px; background: #fff; min-height: 38px; box-sizing: border-box; display: flex; flex-direction: column; justify-content: center; }
.scelta-gantt:focus-within .riquadro { border-color: var(--primary); box-shadow: 0 0 0 2px rgba(31, 79, 130, .15); }
.scelta-gantt .programma { font-size: .74rem; color: #1f4f82; font-weight: 600; }
.scelta-gantt .lavorazione { font-size: .9rem; }
.scelta-gantt .freccia { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); color: #6b7785; }
.editor-voce .scelta-gantt select { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
.editor-voce label { display: block; font-size: .85rem; font-weight: 600; margin-bottom: 4px; }
.editor-voce textarea, .editor-voce input:not([type=checkbox]), .editor-voce select { width: 100%; box-sizing: border-box; }
.editor-voce .solo-individuati { display: inline-flex; align-items: center; gap: 5px; margin: 0; font-weight: normal; }
.editor-voce .solo-individuati input { width: auto; }
.testa-rischi { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; flex-wrap: wrap; margin-bottom: 6px; }
.griglia-rischi { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(280px, 100%), 1fr)); gap: 4px 12px; max-width: 980px; }
.rischio { display: flex !important; align-items: center; justify-content: space-between; gap: 8px; font-weight: normal !important;
    padding: 3px 6px; border-radius: 6px; border: 1px solid transparent; margin: 0 !important; }
.rischio span { font-size: .85rem; }
.rischio select { width: 104px !important; flex: none; font-size: .8rem; padding: 2px; }
.rischio.acceso { background: #fff4e5; border-color: #f2d3a6; }
.azioni { display: flex; gap: 8px; margin-top: 6px; }
.adeguamenti .spiega { font-size: .82rem; margin: 2px 0 8px; }
.adeguamento { border: 1px solid var(--border); border-left: 3px solid #c9822b; border-radius: 6px; padding: 8px 10px; margin-bottom: 8px; background: #fffaf3; }
.adeguamento .form-row.tre { grid-template-columns: 160px 1fr 1fr; }
@media (max-width: 720px) { .adeguamento .form-row.tre { grid-template-columns: 1fr; } }
</style>
