<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';
import { ordinaCategorie, messaggioDi, scaricaFile, classeStima, ORIGINI } from '../lib/sicurezza';
import EditorVoceSicurezza from './EditorVoceSicurezza.vue';
import { costruisciSvg, VOCE_INTERFERENZE } from '../lib/ganttImmagine';
import { rettangoliInterferenze } from '../lib/interferenze';
import CampoEuro from './CampoEuro.vue';
import InquadramentoArea from './InquadramentoArea.vue';
import TimbroTecnico from './TimbroTecnico.vue';

/**
 * Il PSC o il fascicolo dell'opera di un cantiere.
 *
 * La pagina segue la divisione che regge tutto il modulo: quello che è sempre
 * uguale e quello che è di questo cantiere. Le sezioni ricorrenti si leggono
 * col testo dello studio e si riscrivono solo dove serve; le domande del
 * contesto si rispondono con un sì o un no; le voci — lavorazioni o interventi
 * — si prendono dalla libreria o da un altro cantiere e si adattano qui.
 *
 * Il documento non si vede a schermo: si scarica. Un'anteprima fedele di un
 * PDF di trenta pagine nel browser non è più comoda del PDF stesso, e il Word
 * c'è per chi deve ritoccarlo.
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
    tipo: { type: String, required: true },
});

const caricamento = ref(true);
const errore = ref('');
const piano = ref(null);
const catalogo = ref(null);
const modificabile = ref(false);
const lavorazioniGantt = ref([]);

const parte = ref('voci');

async function carica() {
    caricamento.value = true;
    errore.value = '';
    try {
        const { data } = await api.get(`/cantieri/${props.cantiereId}/piani/${props.tipo}`);
        piano.value = data.piano;
        catalogo.value = data.catalogo;
        modificabile.value = data.modificabile;
        lavorazioniGantt.value = data.lavorazioni_gantt ?? [];
        preparaDati();
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        caricamento.value = false;
    }
}

onMounted(carica);
watch(() => [props.cantiereId, props.tipo], carica);

const parti = computed(() => [
    { chiave: 'voci', etichetta: catalogo.value ? cap(catalogo.value.voci) : '' },
    { chiave: 'testi', etichetta: 'Contesto e testi' },
    ...(props.tipo === 'psc' ? [{ chiave: 'rischi', etichetta: 'Misure per rischio' }, { chiave: 'interferenze', etichetta: 'Interferenze' }] : []),
    { chiave: 'dati', etichetta: props.tipo === 'psc' ? "Dati dell'opera" : 'Dati e schede' },
    { chiave: 'revisioni', etichetta: 'Revisioni' },
]);

// CSP e CSE possono essere la stessa persona: il timbro è uno, e si
// aggiorna in tutte e due le righe.
function timbroAggiornato(ruolo, versione) {
    const id = piano.value.timbri[ruolo].tecnico_id;
    for (const t of Object.values(piano.value.timbri)) {
        if (t?.tecnico_id === id) t.timbro_versione = versione;
    }
}

function cap(s) { return s ? s.charAt(0).toUpperCase() + s.slice(1) : s; }

async function inizia() {
    try {
        const { data } = await api.post(`/cantieri/${props.cantiereId}/piani/${props.tipo}`);
        piano.value = data.piano;
        preparaDati();
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

async function eliminaPiano() {
    const sigla = catalogo.value.sigla;
    const voci = piano.value.voci.length;
    const revisioni = piano.value.revisioni.length;
    const perdite = [
        `${voci} ${voci === 1 ? catalogo.value.voce : catalogo.value.voci}`,
        revisioni ? `${revisioni} ${revisioni === 1 ? 'revisione emessa' : 'revisioni emesse'}, che non si potranno più riscaricare` : null,
        'i testi e i dati scritti per questo cantiere',
    ].filter(Boolean);
    const avviso = `ATTENZIONE: stai per eliminare il ${sigla} di questo cantiere.\n\n`
        + `Si perdono per sempre:\n- ${perdite.join('\n- ')}\n\n`
        + `L'operazione non si può annullare. Eliminare il ${sigla}?`;
    if (!confirm(avviso)) return;
    // Una seconda domanda, perché il primo OK si dà per abitudine.
    if (!confirm(`Confermi l'eliminazione definitiva del ${sigla}?`)) return;
    try {
        await api.delete(`/piani/${piano.value.id}`);
        piano.value = null;
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

// --- Documento -----------------------------------------------------------

const scaricando = ref('');

async function scarica(formato, revisione = null) {
    scaricando.value = `${revisione?.id ?? 'bozza'}-${formato}`;
    errore.value = '';
    try {
        const url = revisione ? `/revisioni-piano/${revisione.id}/documento` : `/piani/${piano.value.id}/documento`;
        await scaricaFile(url, { formato });
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        scaricando.value = '';
    }
}

// --- Voci ----------------------------------------------------------------

const aperta = ref(null);
const salvandoVoce = ref(false);

async function salvaVoce(voce, dati) {
    salvandoVoce.value = true;
    errore.value = '';
    try {
        const { data } = await api.put(`/voci-piano/${voce.id}`, dati);
        sostituisciVoce(data);
        aperta.value = null;
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        salvandoVoce.value = false;
    }
}

/** Il dettaglio del collegamento, che nell'etichetta non ci sta. */
function titoloCollegamento(l) {
    return [`Collegata alla lavorazione «${l.nome}»`, l.gantt && `del Gantt «${l.gantt}»`, l.periodo, l.assegnatario]
        .filter(Boolean).join(' · ') + '. Si cambia aprendo la voce.';
}

function sostituisciVoce(nuova) {
    const i = piano.value.voci.findIndex((v) => v.id === nuova.id);
    if (i >= 0) piano.value.voci.splice(i, 1, nuova);
}

async function eliminaVoce(voce) {
    if (!confirm(`Togliere «${voce.nome}» dal piano?`)) return;
    try {
        await api.delete(`/voci-piano/${voce.id}`);
        piano.value.voci = piano.value.voci.filter((v) => v.id !== voce.id);
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

/**
 * Toglie una riga dalle tabelle scritte a mano. Una riga ancora vuota se ne va
 * e basta; una con qualcosa dentro chiede prima, perché quello che c'era scritto
 * non torna. La scheda della documentazione nasce già con un gruppo scelto: da
 * solo non è contenuto.
 */
function togliRiga(righe, i) {
    const scritta = Object.entries(righe[i]).some(([k, v]) => k !== 'gruppo' && String(v ?? '').trim() !== '');
    if (scritta && !confirm('Togliere questa riga? Quello che c\'è scritto si perde.')) return;

    righe.splice(i, 1);
}

async function sposta(voce, verso) {
    const voci = [...piano.value.voci];
    const i = voci.findIndex((v) => v.id === voce.id);
    const j = i + verso;
    if (j < 0 || j >= voci.length) return;
    [voci[i], voci[j]] = [voci[j], voci[i]];
    await salvaOrdine(voci);
}

/** Mostra subito il nuovo ordine e lo manda al server; se rifiuta, ricarica. */
async function salvaOrdine(voci) {
    piano.value.voci = voci;
    try {
        const { data } = await api.put(`/piani/${piano.value.id}/ordine`, { ordine: voci.map((v) => v.id) });
        piano.value.voci = data;
    } catch (e) {
        errore.value = await messaggioDi(e);
        carica();
    }
}

/*
 * Il trascinamento delle voci. Si afferra dalla maniglia, non dalla voce
 * intera: aperta, la voce contiene l'editor, e trascinarla mentre si
 * seleziona del testo sarebbe un dispetto. La riga d'arrivo dice dove cade —
 * sopra o sotto la voce su cui si passa, secondo la metà. Col dito il
 * trascinamento HTML non funziona: per quello restano le frecce.
 */
const trascinata = ref(null);
const arrivo = ref(null); // { id, dopo }

function iniziaTrascinamento(ev, voce) {
    trascinata.value = voce.id;
    ev.dataTransfer.effectAllowed = 'move';
    // Firefox non trascina niente senza un dato attaccato.
    ev.dataTransfer.setData('text/plain', String(voce.id));
    const scheda = ev.target.closest('.voce');
    if (scheda) ev.dataTransfer.setDragImage(scheda, 20, 20);
}

function sopraVoce(ev, voce) {
    if (trascinata.value === null) return;
    const r = ev.currentTarget.getBoundingClientRect();
    arrivo.value = { id: voce.id, dopo: ev.clientY > r.top + r.height / 2 };
}

function fineTrascinamento() {
    trascinata.value = null;
    arrivo.value = null;
}

async function rilasciaVoce() {
    const id = trascinata.value;
    const a = arrivo.value;
    fineTrascinamento();
    if (id === null || !a || a.id === id) return;
    const voci = piano.value.voci.filter((v) => v.id !== id);
    const mossa = piano.value.voci.find((v) => v.id === id);
    const k = voci.findIndex((v) => v.id === a.id) + (a.dopo ? 1 : 0);
    voci.splice(k, 0, mossa);
    if (voci.every((v, i) => v.id === piano.value.voci[i].id)) return;
    await salvaOrdine(voci);
}

/**
 * Riporta la voce in libreria. Se era venuta da lì, chiede se aggiornare
 * quella o crearne una nuova: la libreria la usano anche i colleghi, e
 * sovrascrivere una voce comune con la versione adattata a un cantiere non è
 * una cosa da fare senza saperlo.
 */
async function inLibreria(voce) {
    let aggiorna = false;
    if (voce.voce_libreria_id) {
        aggiorna = confirm(`«${voce.nome}» viene dalla libreria dello studio.\n\nOK: aggiorna la voce della libreria con questa versione.\nAnnulla: salvala come voce nuova.`);
    }
    try {
        const { data } = await api.post(`/voci-piano/${voce.id}/in-libreria`, { aggiorna });
        sostituisciVoce(data.voce);
        avviso.value = aggiorna ? 'Voce della libreria aggiornata.' : 'Salvata nella libreria dello studio.';
        setTimeout(() => { avviso.value = ''; }, 3500);
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

const avviso = ref('');

// --- Aggiungere una voce: dalla libreria, da un altro cantiere, da zero ---

const scelta = ref(null); // { q, libreria, cantieri, caricamento }

async function apriScelta() {
    scelta.value = { q: '', libreria: [], cantieri: [], caricamento: true, da: 'libreria' };
    await cercaOrigini();
}

let attesa = null;
function cercaPiuTardi() {
    clearTimeout(attesa);
    attesa = setTimeout(cercaOrigini, 250);
}

async function cercaOrigini() {
    if (!scelta.value) return;
    scelta.value.caricamento = true;
    try {
        const { data } = await api.get(`/cantieri/${props.cantiereId}/piani/${props.tipo}/origini`, { params: { q: scelta.value.q } });
        scelta.value.libreria = data.libreria;
        scelta.value.cantieri = data.cantieri;
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        if (scelta.value) scelta.value.caricamento = false;
    }
}

const libreriaPerCategoria = computed(() => {
    const gruppi = {};
    for (const v of scelta.value?.libreria ?? []) {
        (gruppi[v.categoria || 'Senza categoria'] ??= []).push(v);
    }
    return ordinaCategorie(gruppi);
});

// --- Importare le lavorazioni di un Gantt del cantiere (solo PSC) --------
//
// Il server propone che cosa fare di ciascuna: saltarla se è già nel piano,
// collegarla alla voce scritta a mano con lo stesso nome, crearla prendendo
// rischi e misure dalla voce di libreria omonima. Qui si spunta e si corregge.

const puoImportareGantt = computed(() => props.tipo === 'psc' && lavorazioniGantt.value.length > 0);

async function apriGantt(ganttId = null) {
    scelta.value.da = 'gantt';
    // Riletto dal proxy: l'oggetto appena creato non è reattivo.
    scelta.value.gantt ??= { diagrammi: [], scelto: null, righe: [], libreria: [], caricamento: false, importando: false };
    const g = scelta.value.gantt;
    if (ganttId === null && g.scelto !== null) return;
    g.caricamento = true;
    try {
        const { data } = await api.get(`/piani/${piano.value.id}/da-gantt`, { params: ganttId ? { gantt: ganttId } : {} });
        g.diagrammi = data.gantt;
        g.scelto = data.scelto;
        g.libreria = data.libreria;
        g.righe = data.lavorazioni.map((l) => ({
            ...l,
            // Il padre è il contenitore delle figlie: si propongono loro.
            spunta: !l.voce_presente && !l.padre,
            destinazione: l.voce_simile ?? '',
            libreria_id: l.libreria_simile ?? '',
        }));
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        g.caricamento = false;
    }
}

/** Le voci scritte a mano a cui si può collegare una lavorazione. */
const vociLibere = computed(() => (piano.value?.voci ?? []).filter((v) => !v.lavorazione_id));

/** Una voce si collega a una sola lavorazione: le altre righe non la offrono. */
function vocePresaAltrove(riga, voceId) {
    return scelta.value.gantt.righe.some((r) => r !== riga && r.spunta && r.destinazione === voceId);
}

const libreriaGanttPerCategoria = computed(() => {
    const gruppi = {};
    for (const v of scelta.value?.gantt?.libreria ?? []) {
        (gruppi[v.categoria || 'Senza categoria'] ??= []).push(v);
    }
    return ordinaCategorie(gruppi);
});

const righeDaImportare = computed(() => (scelta.value?.gantt?.righe ?? []).filter((r) => r.spunta && !r.voce_presente));

function spuntaTutte(valore) {
    for (const r of scelta.value.gantt.righe) {
        if (!r.voce_presente) r.spunta = valore && !r.padre;
    }
}

async function importaGantt() {
    const g = scelta.value.gantt;
    g.importando = true;
    errore.value = '';
    try {
        const { data } = await api.post(`/piani/${piano.value.id}/da-gantt`, {
            righe: righeDaImportare.value.map((r) => ({
                lavorazione_id: r.id,
                voce_id: r.destinazione || null,
                libreria_id: r.destinazione ? null : (r.libreria_id || null),
            })),
        });
        piano.value.voci = data.voci;
        scelta.value = null;
        avviso.value = [
            data.create && `${data.create} ${data.create === 1 ? catalogo.value.voce + ' aggiunta' : catalogo.value.voci + ' aggiunte'} dal Gantt`,
            data.collegate && `${data.collegate} ${data.collegate === 1 ? 'voce collegata' : 'voci collegate'} al Gantt`,
            data.saltate && `${data.saltate} già nel piano`,
        ].filter(Boolean).join(', ') + '.';
    } catch (e) {
        errore.value = await messaggioDi(e);
        g.importando = false;
    }
}

async function aggiungi(corpo) {
    try {
        const { data } = await api.post(`/piani/${piano.value.id}/voci`, corpo);
        piano.value.voci.push(data);
        scelta.value = null;
        aperta.value = data.id;
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

function nomiRischi(rischi) {
    const nomi = Object.fromEntries((catalogo.value?.rischi ?? []).map((r) => [r.chiave, r.nome]));
    return Object.keys(rischi ?? {}).map((k) => nomi[k]).filter(Boolean).join(', ');
}

/**
 * L'impresa esecutrice come la scrive il documento: quella della voce, se
 * scritta, altrimenti quella del Gantt collegato. Anche un segnaposto «da
 * definire» del Gantt si mostra, segnato come tale: dice già chi farà il
 * lavoro, anche se il nome vero non è ancora scelto.
 */
function impresaVoce(v) {
    const scritta = v.campi?.impresa?.trim();
    if (scritta) return { nome: scritta, daDefinire: false };
    const l = v.lavorazione;
    return l?.assegnatario ? { nome: l.assegnatario, daDefinire: !!l.assegnatario_da_definire } : null;
}

// --- Sezioni ricorrenti e domande del contesto --------------------------

const capitoli = computed(() => {
    const gruppi = [];
    for (const s of piano.value?.sezioni ?? []) {
        let g = gruppi.find((x) => x.titolo === s.capitolo);
        if (!g) gruppi.push(g = { titolo: s.capitolo, sezioni: [] });
        // Il titolo del gruppo (B.5, B.6) sopra la prima sezione che ci sta.
        const prima = s.gruppo && g.sezioni[g.sezioni.length - 1]?.gruppo !== s.gruppo;
        g.sezioni.push({ ...s, apreGruppo: prima ? s.gruppo : null });
    }
    return gruppi;
});

const inModifica = ref(null); // { chiave, testo }

function modificaSezione(s) {
    inModifica.value = { chiave: s.chiave, testo: s.testo_cantiere ?? (s.tipo === 'specifico' ? '' : s.testo_base) };
}

async function salvaSezione(s, valori) {
    errore.value = '';
    try {
        const { data } = await api.put(`/piani/${piano.value.id}`, {
            sezioni: { [s.chiave]: { presente: s.presente, testo: s.testo_cantiere, ...valori } },
        });
        piano.value.sezioni = data.piano.sezioni;
        inModifica.value = null;
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

function salvaTestoSezione(s) {
    // Un testo uguale a quello dello studio non è una riscrittura: salvarlo
    // come tale fermerebbe la sezione, che non seguirebbe più le correzioni
    // della libreria.
    const testo = inModifica.value.testo.trim() === (s.testo_base ?? '').trim() ? null : inModifica.value.testo;
    salvaSezione(s, { testo });
}

// --- Misure per rischio (PSC) ------------------------------------------

const rischiPresenti = computed(() => {
    const presenti = new Set();
    for (const v of piano.value?.voci ?? []) Object.keys(v.rischi ?? {}).forEach((k) => presenti.add(k));
    return (catalogo.value?.rischi ?? []).filter((r) => presenti.has(r.chiave));
});

const rischioInModifica = ref(null);

async function salvaTestoRischio(chiave, testo) {
    errore.value = '';
    const base = piano.value.testi_rischi[chiave]?.testo_base ?? '';
    try {
        const { data } = await api.put(`/piani/${piano.value.id}`, {
            testi_rischi: { [chiave]: testo !== null && testo.trim() === base.trim() ? null : testo },
        });
        piano.value.testi_rischi = data.piano.testi_rischi;
        rischioInModifica.value = null;
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

// --- Interferenze (PSC, capitolo E) --------------------------------------

/*
 * La tabella del capitolo E. Finché non è salvata, nel documento va quella
 * proposta dal Gantt — le coppie di lavorazioni che lavorano negli stessi
 * giorni — e qui la si vede come punto di partenza. Salvata, vale quella
 * scritta, anche se poi il Gantt cambia: «Riproponi» aggiunge le coppie nuove.
 */
const interferenze = ref([]);
const interferenzeSalvate = computed(() => Array.isArray(piano.value?.dati?.interferenze));
const salvandoInterferenze = ref(false);

function preparaInterferenze() {
    const righe = interferenzeSalvate.value ? piano.value.dati.interferenze : (piano.value?.interferenze_proposte ?? []);
    interferenze.value = righe.map((r) => ({ a: '', b: '', tipo: '', misure: '', imprese: '', ...r }));
}

const nomiVoci = computed(() => (piano.value?.voci ?? []).map((v) => v.nome));

function chiaveCoppia(r) {
    return [r.a, r.b].map((x) => (x ?? '').trim().toLowerCase()).sort().join('\u0000');
}

function riproponi() {
    const ci = new Set(interferenze.value.map(chiaveCoppia));
    const nuove = (piano.value.interferenze_proposte ?? []).filter((r) => !ci.has(chiaveCoppia(r)));
    interferenze.value.push(...nuove.map((r) => ({ ...r })));
    avviso.value = nuove.length ? `Aggiunte ${nuove.length} coppie dal cronoprogramma: salva per tenerle.` : 'Il cronoprogramma non propone coppie nuove.';
    setTimeout(() => { avviso.value = ''; }, 3500);
}

async function salvaInterferenze(righe) {
    salvandoInterferenze.value = true;
    errore.value = '';
    try {
        const { data } = await api.put(`/piani/${piano.value.id}`, { interferenze: righe });
        piano.value.dati = data.piano.dati;
        piano.value.interferenze_proposte = data.piano.interferenze_proposte;
        preparaInterferenze();
        avviso.value = righe === null ? 'Torna a valere la proposta del cronoprogramma.' : 'Interferenze salvate.';
        setTimeout(() => { avviso.value = ''; }, 2500);
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        salvandoInterferenze.value = false;
    }
}

/*
 * L'anteprima del Gantt sotto la tabella: il cronoprogramma così com'è, con
 * le sue lavorazioni e i suoi nomi, non rifatto con le voci del piano. Si
 * caricano i programmi a cui le voci sono collegate, uno o più d'uno; se un
 * Gantt non è leggibile il suo disegno semplicemente manca.
 */
const GIORNO_MS = 86_400_000;

const programmiCollegati = computed(() => {
    const perId = new Map();
    for (const v of piano.value?.voci ?? []) {
        const l = v.lavorazione;
        if (l?.gantt_id && !perId.has(l.gantt_id)) perId.set(l.gantt_id, { id: l.gantt_id, nome: l.gantt, scala: l.scala, dataZero: l.data_zero });
    }
    return [...perId.values()];
});

const programmiGantt = ref([]);

watch(() => programmiCollegati.value.map((p) => p.id).join(','), async () => {
    const caricati = await Promise.all(programmiCollegati.value.map(async (p) => {
        try {
            const { data } = await api.get(`/gantt/${p.id}/lavorazioni`);
            const righe = [];
            for (const l of data) {
                righe.push({ lavorazione: l, livello: 0 });
                for (const figlia of l.sotto_lavorazioni ?? []) righe.push({ lavorazione: figlia, livello: 1 });
            }
            return { ...p, righe };
        } catch {
            return null;
        }
    }));
    programmiGantt.value = caricati.filter(Boolean);
}, { immediate: true });

/*
 * Nella scheda delle interferenze il disegno le segna da subito, con lo
 * stesso rettangolo del Gantt e la sua voce di legenda: lì si guarda il
 * programma proprio per trovarle. Fra le lavorazioni resta pulito.
 */
function disegniGantt(conInterferenze) {
    return programmiGantt.value.map((p) => {
        const collocate = p.righe.filter((r) => r.lavorazione.data_inizio && r.lavorazione.data_fine);
        if (!collocate.length) return null;
        const dal = Math.min(...collocate.map((r) => Date.parse(r.lavorazione.data_inizio)));
        const al = Math.max(...collocate.map((r) => Date.parse(r.lavorazione.data_fine)));
        const giorni = Math.max(1, (al - dal) / GIORNO_MS + 1);
        // Tutto nella larghezza della pagina, colonna dei nomi compresa, ma non
        // sotto i 2 pixel al giorno: oltre, il disegno scorre di lato.
        const pixelPerGiorno = Math.max(2, Math.min(18, 820 / giorni));
        const titolo = programmiGantt.value.length > 1 ? p.nome : null;
        const interferenze = conInterferenze ? rettangoliInterferenze(p.righe) : [];

        return {
            nome: p.nome,
            svg: costruisciSvg({
                righe: p.righe, pixelPerGiorno, scala: p.scala, dataZero: p.dataZero, titolo,
                interferenze: interferenze.length ? interferenze : null,
                legenda: interferenze.length ? [VOCE_INTERFERENZE] : null,
            }),
        };
    }).filter((a) => a?.svg);
}

const anteprimeGantt = computed(() => disegniGantt(false));
const anteprimeConInterferenze = computed(() => disegniGantt(true));

/** Una riga nuova con la lavorazione già scritta: dal riepilogo a sinistra. */
function nuovaInterferenzaDa(voce) {
    const vuota = interferenze.value.find((r) => !r.a && !r.b);
    if (vuota) vuota.a = voce.nome;
    else interferenze.value.push({ a: voce.nome, b: '', tipo: '', misure: '', imprese: '' });
}

/** Le righe della tabella in cui compare una lavorazione, per il riepilogo. */
function righeCon(nome) {
    const n = (nome ?? '').trim().toLowerCase();
    return interferenze.value.filter((r) => [r.a, r.b].some((x) => (x ?? '').trim().toLowerCase() === n)).length;
}

function tornaAllaProposta() {
    if (!confirm('Buttare la tabella scritta e tornare a quella proposta dal cronoprogramma?')) return;
    salvaInterferenze(null);
}

// --- Dati dell'opera e tabelle del fascicolo ----------------------------

const dati = ref({});
const salvandoDati = ref(false);

function preparaDati() {
    const d = piano.value?.dati ?? {};
    dati.value = {
        natura_opera: d.natura_opera ?? '',
        descrizione: d.descrizione ?? '',
        responsabile_lavori: d.responsabile_lavori ?? '',
        durata_giorni: d.durata_giorni ?? '',
        importo: d.importo ?? '',
        max_lavoratori: d.max_lavoratori ?? '',
        uomini_giorno: d.uomini_giorno ?? '',
        dotazioni: (d.dotazioni ?? []).map((r) => ({ ...r })),
        documentazione: (d.documentazione ?? []).map((r) => ({ ...r })),
    };
    preparaInterferenze();
}

async function salvaDati() {
    salvandoDati.value = true;
    errore.value = '';
    try {
        const { data } = await api.put(`/piani/${piano.value.id}`, { dati: dati.value });
        piano.value.dati = data.piano.dati;
        preparaDati();
        avviso.value = 'Dati salvati.';
        setTimeout(() => { avviso.value = ''; }, 2500);
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        salvandoDati.value = false;
    }
}

const GRUPPI_DOCUMENTAZIONE = {
    contesto: 'III-1 Contesto e manutenzione',
    struttura: 'III-2 Struttura architettonica e statica',
    impianti: 'III-3 Impianti',
};

// --- Copiare da un altro cantiere dello studio ---------------------------

/**
 * Le parti che si possono copiare, con quelle proposte già spuntate.
 *
 * Proposte le parti che due cantieri simili hanno davvero in comune; spente
 * quelle che sono dell'altro cantiere — i numeri dell'opera, l'area e il
 * terreno, gli elaborati del fascicolo — che chi copia può comunque scegliere.
 */
const PARTI_COPIA = computed(() => [
    { chiave: 'voci', etichetta: catalogo.value ? cap(catalogo.value.voci) : '', proposta: true,
      nota: 'Senza il collegamento al Gantt e senza l\'impresa esecutrice, che qui saranno altri.' },
    { chiave: 'testi', etichetta: 'Testi ricorrenti riscritti', proposta: true },
    { chiave: 'contesto', etichetta: 'Risposte alle domande del contesto', proposta: true },
    { chiave: 'specifici', etichetta: 'Testi specifici del cantiere', proposta: false,
      nota: 'Area, terreno e simili: di solito sono di quel cantiere.' },
    ...(props.tipo === 'psc' ? [{ chiave: 'rischi', etichetta: 'Misure per rischio riscritte', proposta: true }] : []),
    { chiave: 'dati', etichetta: "Dati dell'opera", proposta: false,
      nota: 'Natura, descrizione, durata, importo, lavoratori: di solito sono di quel cantiere.' },
    ...(props.tipo === 'fascicolo' ? [{ chiave: 'schede', etichetta: 'Schede II-3 e III (dotazioni e documentazione)', proposta: false }] : []),
]);

const copia = ref(null); // { piani, caricamento, da, parti, voci_esistenti, copiando }

async function apriCopia() {
    copia.value = { piani: [], caricamento: true, da: null, parti: [], voci_esistenti: 'aggiungi', copiando: false };
    try {
        const { data } = await api.get(`/cantieri/${props.cantiereId}/piani/${props.tipo}/copiabili`);
        copia.value.piani = data.piani;
    } catch (e) {
        errore.value = await messaggioDi(e);
        copia.value = null;
    } finally {
        if (copia.value) copia.value.caricamento = false;
    }
}

const origineCopia = computed(() => copia.value?.piani.find((p) => p.id === copia.value.da) ?? null);

function scegliOrigine(p) {
    copia.value.da = p.id;
    // Si propongono le parti suggerite che lì hanno qualcosa: una parte vuota
    // copiata svuoterebbe quella di qui senza portare niente.
    copia.value.parti = PARTI_COPIA.value.filter((x) => x.proposta && p.quanti[x.chiave] > 0).map((x) => x.chiave);
}

/** Cosa si perde qui copiando: le parti scelte che in questo piano hanno già qualcosa. */
const sostituite = computed(() => {
    if (!piano.value || !copia.value) return [];
    const sezioniQui = (specie) => piano.value.sezioni.filter((s) => s.tipo === specie
        && (s.testo_cantiere !== null || (s.tipo === 'domanda' && s.presente !== null))).length;
    const d = piano.value.dati ?? {};
    const quanti = {
        testi: sezioniQui('standard'),
        contesto: sezioniQui('domanda'),
        specifici: sezioniQui('specifico'),
        rischi: Object.values(piano.value.testi_rischi ?? {}).filter((r) => r.testo_cantiere).length,
        dati: ['natura_opera', 'descrizione', 'responsabile_lavori', 'durata_giorni', 'importo', 'max_lavoratori', 'uomini_giorno'].filter((k) => d[k] !== undefined && d[k] !== null && d[k] !== '').length,
        schede: (d.dotazioni?.length ?? 0) + (d.documentazione?.length ?? 0),
        voci: copia.value.voci_esistenti === 'sostituisci' ? piano.value.voci.length : 0,
    };
    return PARTI_COPIA.value.filter((x) => copia.value.parti.includes(x.chiave) && quanti[x.chiave] > 0).map((x) => x.etichetta.toLowerCase());
});

async function eseguiCopia() {
    const c = copia.value;
    if (!c.da || !c.parti.length) return;
    if (sostituite.value.length && !confirm(`Copiando si sostituisce quello che questo cantiere ha già in: ${sostituite.value.join(', ')}. Continuare?`)) return;

    c.copiando = true;
    errore.value = '';
    try {
        const { data } = await api.post(`/cantieri/${props.cantiereId}/piani/${props.tipo}/copia`, {
            da_piano: c.da,
            parti: c.parti,
            voci_esistenti: c.voci_esistenti,
        });
        piano.value = data.piano;
        preparaDati();
        avviso.value = `Copiato da «${origineCopia.value?.cantiere.nome}».`;
        setTimeout(() => { avviso.value = ''; }, 3500);
        copia.value = null;
    } catch (e) {
        errore.value = await messaggioDi(e);
        c.copiando = false;
    }
}

// --- Revisioni -----------------------------------------------------------

const emissione = ref(null);

function apriEmissione() {
    const prossima = piano.value.revisioni.length ? Math.max(...piano.value.revisioni.map((r) => r.numero)) + 1 : 0;
    emissione.value = { numero: prossima, data: new Date().toISOString().slice(0, 10), motivo: prossima === 0 ? 'Prima emissione' : '' };
}

async function emetti() {
    try {
        const { data } = await api.post(`/piani/${piano.value.id}/revisioni`, { data: emissione.value.data, motivo: emissione.value.motivo });
        piano.value.revisioni.unshift(data);
        emissione.value = null;
        parte.value = 'revisioni';
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

async function eliminaRevisione(r) {
    if (!confirm(`Eliminare la revisione ${r.numero}? Le copie già consegnate la citano.`)) return;
    try {
        await api.delete(`/revisioni-piano/${r.id}`);
        piano.value.revisioni = piano.value.revisioni.filter((x) => x.id !== r.id);
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}
</script>

<template>
    <div class="card piano-sicurezza">
        <div v-if="caricamento" class="muted">Caricamento…</div>

        <template v-else-if="catalogo">
            <div class="toolbar" style="margin-bottom:6px; flex-wrap:wrap; gap:8px;">
                <h3 style="margin:0;">{{ catalogo.nome }}</h3>
                <div v-if="piano" class="azioni-documento">
                    <button class="btn btn-light btn-sm" :disabled="!!scaricando" @click="scarica('pdf')">
                        {{ scaricando === 'bozza-pdf' ? '…' : '⬇ Bozza PDF' }}
                    </button>
                    <button class="btn btn-light btn-sm" :disabled="!!scaricando" title="Per gli ultimi ritocchi: le modifiche fatte in Word non tornano qui." @click="scarica('docx')">
                        {{ scaricando === 'bozza-docx' ? '…' : '⬇ Word' }}
                    </button>
                    <button v-if="modificabile" class="btn btn-light btn-sm" title="Copia lavorazioni, testi e altre parti dal piano di un altro cantiere dello studio" @click="apriCopia">⧉ Copia da un altro cantiere</button>
                    <button v-if="modificabile" class="btn btn-sm" @click="apriEmissione">Emetti revisione</button>
                </div>
            </div>

            <p v-if="errore" class="error">{{ errore }}</p>
            <p v-if="avviso" class="avviso-ok">{{ avviso }}</p>

            <div v-if="!piano" class="vuoto">
                <p class="muted">
                    Questo cantiere non ha ancora un {{ catalogo.sigla }}. Si parte dai testi dello studio
                    e si aggiungono le {{ catalogo.voci }}, prendendole dalla libreria o da altri cantieri.
                </p>
                <div v-if="modificabile" style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button class="btn" @click="inizia">Inizia il {{ catalogo.sigla }}</button>
                    <button class="btn btn-light" @click="apriCopia">⧉ Copialo da un altro cantiere</button>
                </div>
            </div>

            <template v-else>
                <nav class="parti">
                    <button v-for="p in parti" :key="p.chiave" type="button" :class="{ attiva: parte === p.chiave }" @click="parte = p.chiave">
                        {{ p.etichetta }}
                        <span v-if="p.chiave === 'voci'" class="conta">{{ piano.voci.length }}</span>
                        <span v-if="p.chiave === 'revisioni' && piano.revisioni.length" class="conta">{{ piano.revisioni.length }}</span>
                    </button>
                </nav>

                <!-- ======================== VOCI ======================== -->
                <section v-show="parte === 'voci'">
                    <p class="muted spiega">
                        {{ tipo === 'psc'
                            ? 'Le lavorazioni del cantiere, nell\'ordine del cronoprogramma. Per ognuna si spuntano i rischi dall\'elenco comune: il capitolo dei rischi particolari si compone da solo.'
                            : 'Gli interventi di manutenzione prevedibili sull\'opera, uno per scheda II-1.' }}
                    </p>

                    <div v-if="!piano.voci.length" class="muted" style="margin:8px 0;">Nessuna {{ catalogo.voce }} ancora.</div>

                    <div v-for="(v, i) in piano.voci" :key="v.id" class="voce"
                         :class="{
                             aperta: aperta === v.id,
                             trascinata: trascinata === v.id,
                             'arrivo-sopra': arrivo?.id === v.id && !arrivo.dopo && trascinata !== v.id,
                             'arrivo-sotto': arrivo?.id === v.id && arrivo.dopo && trascinata !== v.id,
                         }"
                         @dragover="trascinata !== null && ($event.preventDefault(), sopraVoce($event, v))"
                         @drop.prevent="rilasciaVoce">
                        <div class="testa-voce">
                            <span v-if="modificabile && piano.voci.length > 1" class="maniglia" draggable="true"
                                  title="Trascina per cambiare l'ordine"
                                  @dragstart="iniziaTrascinamento($event, v)" @dragend="fineTrascinamento">⠿</span>
                            <button type="button" class="titolo-voce" @click="aperta = aperta === v.id ? null : v.id">
                                <span class="numero">{{ i + 1 }}</span>
                                <span class="nome">{{ v.nome }}</span>
                                <span v-if="tipo === 'psc'" :class="classeStima(v.stima_effettiva)">
                                    {{ v.stima_effettiva ? `${v.stima_effettiva} ${catalogo.stime[v.stima_effettiva]}` : 'senza stima' }}
                                </span>
                                <span v-if="aperta !== v.id && impresaVoce(v)" class="pill impresa"
                                      :class="{ 'da-definire': impresaVoce(v).daDefinire }"
                                      :title="impresaVoce(v).daDefinire
                                          ? `Impresa da definire nel Gantt: ${impresaVoce(v).nome}`
                                          : `Impresa esecutrice: ${impresaVoce(v).nome}`">🏗 {{ impresaVoce(v).nome }}</span>
                                <span v-if="v.adeguamenti?.length" class="pill adeguata"
                                      :title="`Scheda II-2.${i + 1}: ${v.adeguamenti.length} adeguament${v.adeguamenti.length === 1 ? 'o' : 'i'}`">
                                    II-2 · {{ v.adeguamenti.length }}
                                </span>
                                <span v-if="v.lavorazione" class="pill gantt" :title="titoloCollegamento(v.lavorazione)">
                                    <span class="programma">📅 {{ v.lavorazione.gantt ?? 'Gantt' }}</span>
                                    <span class="lavorazione">{{ v.lavorazione.nome }}</span>
                                </span>
                            </button>
                            <div v-if="modificabile" class="comandi">
                                <button class="btn btn-light btn-sm" :disabled="i === 0" title="Sposta su" @click="sposta(v, -1)">↑</button>
                                <button class="btn btn-light btn-sm" :disabled="i === piano.voci.length - 1" title="Sposta giù" @click="sposta(v, 1)">↓</button>
                                <button class="btn btn-light btn-sm" title="Salva nella libreria dello studio, per riusarla in altri cantieri" @click="inLibreria(v)">📚</button>
                                <button class="btn btn-danger btn-sm" title="Togli dal piano" @click="eliminaVoce(v)">✕</button>
                            </div>
                        </div>
                        <div v-if="aperta !== v.id && Object.keys(v.rischi).length" class="riassunto muted">{{ nomiRischi(v.rischi) }}</div>

                        <EditorVoceSicurezza
                            v-if="aperta === v.id"
                            :voce="v"
                            :tipo="tipo"
                            :catalogo="catalogo"
                            :modificabile="modificabile"
                            :lavorazioni-gantt="lavorazioniGantt"
                            :salvando="salvandoVoce"
                            :coordinatore="piano.coordinatore"
                            :numero="i + 1"
                            style="margin-top:10px;"
                            @salva="salvaVoce(v, $event)"
                            @annulla="aperta = null"
                        />
                    </div>

                    <button v-if="modificabile" class="btn btn-sm" style="margin-top:8px;" @click="apriScelta">+ Aggiungi {{ catalogo.voce }}</button>

                    <!-- Lo stesso disegno della scheda delle interferenze: le
                         voci seguono l'ordine del cronoprogramma, e averlo
                         sotto gli occhi aiuta a ordinarle e a collegarle. -->
                    <div v-if="tipo === 'psc'" class="anteprima-gantt">
                        <div class="titoletto">Anteprima del cronoprogramma</div>
                        <p v-if="!programmiCollegati.length" class="muted" style="font-size:.85rem;">
                            Nessuna lavorazione del piano è collegata al Gantt: si collega aprendo la lavorazione.
                        </p>
                        <div v-for="a in anteprimeGantt" :key="a.nome" class="disegno" v-html="a.svg"></div>
                    </div>
                </section>

                <!-- ================== SEZIONI E DOMANDE ================== -->
                <section v-show="parte === 'testi'">
                    <p class="muted spiega">
                        I testi ricorrenti vengono dalla libreria dello studio: si riscrivono qui solo se questo cantiere
                        ha bisogno di qualcosa di diverso. Ogni punto si stampa sempre: una domanda senza risposta vale «no»
                        e un testo specifico lasciato vuoto dice che il punto nel cantiere non è significativo.
                    </p>

                    <div v-for="c in capitoli" :key="c.titolo" class="capitolo">
                        <h4>{{ c.titolo }}</h4>

                        <template v-for="s in c.sezioni" :key="s.chiave">
                        <h5 v-if="s.apreGruppo" class="gruppo">{{ s.apreGruppo }}</h5>
                        <div class="sezione" :class="{ 'in-gruppo': s.gruppo }">
                            <div class="testa-sezione">
                                <strong>{{ s.titolo }}</strong>
                                <span v-if="s.tipo !== 'domanda' || s.presente" class="origine" :class="s.testo_cantiere ? 'cantiere' : s.origine_base">
                                    {{ s.testo_cantiere ? ORIGINI.cantiere : (s.tipo === 'specifico' ? 'Da scrivere per il cantiere' : ORIGINI[s.origine_base]) }}
                                </span>
                            </div>

                            <div v-if="s.tipo === 'domanda'" class="domanda">
                                <span>{{ s.domanda }}</span>
                                <div class="risposte">
                                    <label><input type="radio" :checked="s.presente === true" :disabled="!modificabile" @change="salvaSezione(s, { presente: true })" /> Sì</label>
                                    <label><input type="radio" :checked="s.presente === false" :disabled="!modificabile" @change="salvaSezione(s, { presente: false })" /> No</label>
                                    <label class="muted" title="Nel documento si stampa come «no»"><input type="radio" :checked="s.presente === null" :disabled="!modificabile" @change="salvaSezione(s, { presente: null })" /> Non risposto</label>
                                </div>
                                <p v-if="s.presente !== true" class="testo muted">{{ s.assente }}</p>
                            </div>

                            <template v-if="s.tipo !== 'domanda' || s.presente">
                                <div v-if="inModifica?.chiave === s.chiave">
                                    <textarea v-model="inModifica.testo" rows="8" style="width:100%; box-sizing:border-box;" :placeholder="s.traccia ?? ''"></textarea>
                                    <div class="comandi-sezione">
                                        <button class="btn btn-sm" @click="salvaTestoSezione(s)">Salva</button>
                                        <button class="btn btn-light btn-sm" @click="inModifica = null">Annulla</button>
                                    </div>
                                </div>
                                <template v-else>
                                    <p v-if="s.testo_cantiere || s.tipo !== 'specifico'" class="testo">{{ s.testo_cantiere ?? s.testo_base }}</p>
                                    <template v-else>
                                        <p class="testo da-fare">Da compilare: {{ s.traccia }}</p>
                                        <p v-if="s.assente" class="testo muted">Se resta vuoto, nel documento: «{{ s.assente }}»</p>
                                    </template>
                                    <div v-if="modificabile" class="comandi-sezione">
                                        <button class="btn btn-light btn-sm" @click="modificaSezione(s)">{{ s.tipo === 'specifico' ? 'Scrivi' : 'Riscrivi per questo cantiere' }}</button>
                                        <button v-if="s.testo_cantiere && s.tipo !== 'specifico'" class="btn btn-light btn-sm" @click="salvaSezione(s, { testo: null })">Torna al testo dello studio</button>
                                    </div>
                                </template>
                            </template>
                        </div>
                        </template>
                    </div>
                </section>

                <!-- ================== MISURE PER RISCHIO ================== -->
                <section v-if="tipo === 'psc'" v-show="parte === 'rischi'">
                    <p class="muted spiega">
                        Il capitolo C.3 elenca tutti i rischi particolari dell'indice: quelli che nessuna lavorazione spunta
                        si stampano come «non presente o non significativo». Per quelli individuati, qui sotto, il documento
                        riporta le lavorazioni interessate e le misure, che vengono dalla libreria dello studio e si riscrivono qui se serve.
                    </p>
                    <div v-if="!rischiPresenti.length" class="muted">Nessun rischio individuato: spunta i rischi nelle lavorazioni.</div>
                    <div v-for="r in rischiPresenti" :key="r.chiave" class="sezione">
                        <div class="testa-sezione">
                            <strong>{{ r.nome }}</strong>
                            <span class="origine" :class="piano.testi_rischi[r.chiave].testo_cantiere ? 'cantiere' : piano.testi_rischi[r.chiave].origine_base">
                                {{ piano.testi_rischi[r.chiave].testo_cantiere ? ORIGINI.cantiere : ORIGINI[piano.testi_rischi[r.chiave].origine_base] }}
                            </span>
                        </div>
                        <div v-if="rischioInModifica?.chiave === r.chiave">
                            <textarea v-model="rischioInModifica.testo" rows="6" style="width:100%; box-sizing:border-box;"></textarea>
                            <div class="comandi-sezione">
                                <button class="btn btn-sm" @click="salvaTestoRischio(r.chiave, rischioInModifica.testo)">Salva</button>
                                <button class="btn btn-light btn-sm" @click="rischioInModifica = null">Annulla</button>
                            </div>
                        </div>
                        <template v-else>
                            <p class="testo">{{ piano.testi_rischi[r.chiave].testo_cantiere ?? piano.testi_rischi[r.chiave].testo_base }}</p>
                            <div v-if="modificabile" class="comandi-sezione">
                                <button class="btn btn-light btn-sm" @click="rischioInModifica = { chiave: r.chiave, testo: piano.testi_rischi[r.chiave].testo_cantiere ?? piano.testi_rischi[r.chiave].testo_base }">Riscrivi per questo cantiere</button>
                                <button v-if="piano.testi_rischi[r.chiave].testo_cantiere" class="btn btn-light btn-sm" @click="salvaTestoRischio(r.chiave, null)">Torna al testo dello studio</button>
                            </div>
                        </template>
                    </div>
                </section>

                <!-- ===================== INTERFERENZE ===================== -->
                <section v-if="tipo === 'psc'" v-show="parte === 'interferenze'">
                    <p class="muted spiega">
                        La tabella del capitolo E.2. Il programma propone le coppie di lavorazioni collegate al Gantt che
                        lavorano negli stessi giorni; si correggono, si aggiungono o si tolgono, e per ognuna si sceglie
                        l'azione di coordinamento. Nel documento le date non compaiono.
                    </p>
                    <p v-if="!interferenzeSalvate" class="da-fare" style="font-size:.86rem;">
                        Proposta dal cronoprogramma, non ancora salvata: finché non la salvi il documento usa questa,
                        con l'azione «da definire».
                    </p>

                    <div class="interferenze-layout">
                        <aside class="riepilogo-lavorazioni">
                            <div class="titoletto">Lavorazioni del piano</div>
                            <div v-if="!piano.voci.length" class="muted">Nessuna lavorazione.</div>
                            <ol>
                                <li v-for="(v, i) in piano.voci" :key="v.id">
                                    <span class="numero-voce">{{ i + 1 }}.</span>
                                    <button type="button" :disabled="!modificabile" title="Nuova riga con questa lavorazione" @click="nuovaInterferenzaDa(v)">
                                        <span class="nome">{{ v.nome }}</span>
                                        <span v-if="!v.lavorazione" class="muted periodo">non collegata al Gantt</span>
                                    </button>
                                    <span v-if="righeCon(v.nome)" class="conta" :title="`In ${righeCon(v.nome)} righe della tabella`">{{ righeCon(v.nome) }}</span>
                                </li>
                            </ol>
                        </aside>

                        <div class="interferenze-corpo">
                        <datalist id="voci-piano-interferenze">
                            <option v-for="n in nomiVoci" :key="n" :value="n" />
                        </datalist>

                        <fieldset :disabled="!modificabile" style="border:0; padding:0; margin:0; min-width:0;">
                            <div v-if="!interferenze.length" class="muted" style="margin:6px 0;">
                                Nessuna interferenza: nel documento «Non sono previste lavorazioni contemporanee che richiedano azioni di coordinamento».
                            </div>
                            <table v-else class="tabella-righe tabella-interferenze">
                                <thead><tr><th>Lavorazione</th><th>Contemporanea a</th><th>Azione di coordinamento</th><th>Misure e DPI</th><th>Imprese</th><th></th></tr></thead>
                                <tbody>
                                    <tr v-for="(r, i) in interferenze" :key="i">
                                        <td><input v-model="r.a" list="voci-piano-interferenze" /></td>
                                        <td><input v-model="r.b" list="voci-piano-interferenze" /></td>
                                        <td>
                                            <select v-model="r.tipo">
                                                <option value="">Da definire</option>
                                                <option v-for="(n, k) in catalogo.azioni_interferenza" :key="k" :value="k">{{ n }}</option>
                                            </select>
                                        </td>
                                        <td><textarea v-model="r.misure" rows="2" placeholder="Es. in zone separate da recinzione; la seconda entra a getto finito"></textarea></td>
                                        <td><input v-model="r.imprese" /></td>
                                        <td><button type="button" class="btn btn-light btn-sm" title="Togli la riga" @click="togliRiga(interferenze, i)">✕</button></td>
                                    </tr>
                                </tbody>
                            </table>
                            <div v-if="modificabile" class="comandi-sezione" style="margin-top:8px;">
                                <button type="button" class="btn btn-light btn-sm" @click="interferenze.push({ a: '', b: '', tipo: '', misure: '', imprese: '' })">+ Riga</button>
                                <button type="button" class="btn btn-light btn-sm" title="Aggiunge le coppie contemporanee del Gantt che la tabella non ha ancora" @click="riproponi">↻ Riproponi dal cronoprogramma</button>
                                <button type="button" class="btn btn-sm" :disabled="salvandoInterferenze" @click="salvaInterferenze(interferenze)">{{ salvandoInterferenze ? 'Salvo…' : 'Salva' }}</button>
                                <button v-if="interferenzeSalvate" type="button" class="btn btn-light btn-sm" @click="tornaAllaProposta">Torna alla proposta</button>
                            </div>
                        </fieldset>
                        </div>
                    </div>

                    <div class="anteprima-gantt">
                        <div class="titoletto">Anteprima del cronoprogramma</div>
                        <p v-if="!programmiCollegati.length" class="muted" style="font-size:.85rem;">
                            Nessuna lavorazione del piano è collegata al Gantt: si collega aprendo la lavorazione.
                        </p>
                        <div v-for="a in anteprimeConInterferenze" :key="a.nome" class="disegno" v-html="a.svg"></div>
                    </div>
                </section>

                <!-- ======================== DATI ======================== -->
                <section v-show="parte === 'dati'">
                    <p class="muted spiega">
                        Indirizzo, committente, coordinatori, direttore dei lavori, tecnici e imprese vengono dalla scheda del cantiere:
                        qui c'è solo quello che la scheda non ha.
                    </p>
                    <form @submit.prevent="salvaDati">
                        <fieldset :disabled="!modificabile" style="border:0; padding:0; margin:0; min-width:0;">
                            <div class="form-row">
                                <div><label>Natura dell'opera</label><input v-model="dati.natura_opera" placeholder="Es. Ristrutturazione di edificio residenziale" /></div>
                                <div><label>Responsabile dei lavori</label><input v-model="dati.responsabile_lavori" placeholder="Nei lavori pubblici, se vuoto, vale il RUP del cantiere" /></div>
                            </div>
                            <div v-if="tipo === 'psc'" class="form-row">
                                <div><label>Durata presunta (giorni naturali)</label><input v-model="dati.durata_giorni" type="number" min="0" /></div>
                                <div><label>Ammontare presunto dei lavori (€)</label><CampoEuro v-model="dati.importo" /></div>
                            </div>
                            <div v-if="tipo === 'psc'" class="form-row">
                                <div><label>Numero massimo di lavoratori</label><input v-model="dati.max_lavoratori" type="number" min="0" /></div>
                                <div><label>Entità presunta (uomini-giorno)</label><input v-model="dati.uomini_giorno" type="number" min="0" /></div>
                            </div>
                            <div class="form-field">
                                <label>Descrizione sintetica dei lavori <span class="muted">(se vuota vale quella della scheda del cantiere)</span></label>
                                <textarea v-model="dati.descrizione" rows="4" style="width:100%; box-sizing:border-box;"></textarea>
                            </div>

                            <h4>Inquadramento dell'area</h4>
                            <InquadramentoArea :cantiere-id="cantiereId" :valore="piano.inquadramento" sola-lettura />

                            <template v-if="tipo === 'psc'">
                                <h4>Timbro e firma dei coordinatori</h4>
                                <p class="muted spiega">
                                    Un PNG per coordinatore con timbro e firma insieme, meglio se con lo sfondo trasparente: il PSC
                                    lo stampa nella tabella delle firme, nell'ultima pagina. È del tecnico, non del cantiere: caricato
                                    qui o nella sua scheda fra i <router-link to="/tecnici">tecnici</router-link>, vale per tutti i suoi PSC.
                                </p>
                                <div class="timbri-coordinatori">
                                    <div v-for="(etichetta, ruolo) in { csp: 'CSP', cse: 'CSE' }" :key="ruolo">
                                        <label>{{ etichetta }}<template v-if="piano.timbri?.[ruolo]"> · {{ piano.timbri[ruolo].nome }}</template></label>
                                        <TimbroTecnico v-if="piano.timbri?.[ruolo]" :tecnico-id="piano.timbri[ruolo].tecnico_id"
                                                       :versione="piano.timbri[ruolo].timbro_versione" :modificabile="modificabile"
                                                       @aggiornato="timbroAggiornato(ruolo, $event)" />
                                        <p v-else class="muted" style="font-size:.84rem;">
                                            Nessun {{ etichetta }} indicato: si sceglie nella
                                            <router-link :to="{ query: { scheda: 'cantiere' } }">scheda del cantiere</router-link>.
                                        </p>
                                    </div>
                                </div>
                            </template>

                            <template v-if="tipo === 'fascicolo'">
                                <h4>Scheda II-3 · Misure preventive in dotazione dell'opera</h4>
                                <table class="tabella-righe">
                                    <thead><tr><th>Misura</th><th>Ubicazione</th><th>Verifiche e controlli</th><th>Periodicità</th><th></th></tr></thead>
                                    <tbody>
                                        <tr v-for="(r, i) in dati.dotazioni" :key="i">
                                            <td><input v-model="r.misura" placeholder="Es. Linea vita" /></td>
                                            <td><input v-model="r.ubicazione" /></td>
                                            <td><input v-model="r.verifiche" /></td>
                                            <td><input v-model="r.periodicita" /></td>
                                            <td><button type="button" class="btn btn-light btn-sm" @click="togliRiga(dati.dotazioni, i)">✕</button></td>
                                        </tr>
                                    </tbody>
                                </table>
                                <button type="button" class="btn btn-light btn-sm" @click="dati.dotazioni.push({ misura: '', ubicazione: '', verifiche: '', periodicita: '' })">+ Riga</button>

                                <h4 style="margin-top:18px;">Schede III · Documentazione dell'opera</h4>
                                <table class="tabella-righe">
                                    <thead><tr><th>Scheda</th><th>Elaborato</th><th>Autore</th><th>Data</th><th>Collocazione</th><th></th></tr></thead>
                                    <tbody>
                                        <tr v-for="(r, i) in dati.documentazione" :key="i">
                                            <td>
                                                <select v-model="r.gruppo">
                                                    <option v-for="(n, k) in GRUPPI_DOCUMENTAZIONE" :key="k" :value="k">{{ n }}</option>
                                                </select>
                                            </td>
                                            <td><input v-model="r.elaborato" /></td>
                                            <td><input v-model="r.autore" /></td>
                                            <td><input v-model="r.data" placeholder="gg/mm/aaaa" /></td>
                                            <td><input v-model="r.collocazione" /></td>
                                            <td><button type="button" class="btn btn-light btn-sm" @click="togliRiga(dati.documentazione, i)">✕</button></td>
                                        </tr>
                                    </tbody>
                                </table>
                                <button type="button" class="btn btn-light btn-sm" @click="dati.documentazione.push({ gruppo: 'contesto', elaborato: '', autore: '', data: '', collocazione: '' })">+ Riga</button>
                            </template>
                        </fieldset>
                        <div v-if="modificabile" style="margin-top:14px;">
                            <button class="btn btn-sm" :disabled="salvandoDati">{{ salvandoDati ? 'Salvo…' : 'Salva' }}</button>
                        </div>
                    </form>
                </section>

                <!-- ===================== REVISIONI ====================== -->
                <section v-show="parte === 'revisioni'">
                    <p class="muted spiega">
                        Una revisione congela il documento com'era al momento dell'emissione: si riscarica identica anche
                        se poi cambiano la libreria o il cantiere. La bozza invece è sempre composta adesso.
                    </p>
                    <div v-if="!piano.revisioni.length" class="muted">Nessuna revisione emessa.</div>
                    <table v-else class="tabella-righe">
                        <thead><tr><th>Rev.</th><th>Data</th><th>Motivo</th><th>Emessa da</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="(r, i) in piano.revisioni" :key="r.id">
                                <td>{{ r.numero }}</td>
                                <td>{{ formatData(r.data) }}</td>
                                <td>{{ r.motivo }}</td>
                                <td>{{ r.autore?.name }}</td>
                                <td class="comandi">
                                    <button class="btn btn-light btn-sm" :disabled="!!scaricando" @click="scarica('pdf', r)">PDF</button>
                                    <button class="btn btn-light btn-sm" :disabled="!!scaricando" @click="scarica('docx', r)">Word</button>
                                    <button v-if="modificabile && i === 0" class="btn btn-danger btn-sm" @click="eliminaRevisione(r)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <div v-if="piano.eliminabile" style="margin-top:24px; border-top:1px solid var(--border); padding-top:12px;">
                        <button class="btn btn-danger btn-sm" @click="eliminaPiano">Elimina il {{ catalogo.sigla }} di questo cantiere</button>
                        <p class="muted spiega" style="margin-top:6px;">
                            Lo può eliminare solo chi l'ha creato<template v-if="piano.creato_da"> ({{ piano.creato_da }})</template>
                            o un amministratore dello studio.
                        </p>
                    </div>
                </section>
            </template>
        </template>

        <p v-else-if="errore" class="error">{{ errore }}</p>
    </div>

    <!-- Da dove prendere una voce -->
    <div v-if="scelta" class="modal-backdrop" @click.self="scelta = null">
        <div class="modal" style="max-width:760px;">
            <h3>Aggiungi {{ catalogo.voce }}</h3>
            <input v-if="scelta.da !== 'gantt'" v-model="scelta.q" placeholder="Cerca per nome…" style="width:100%; box-sizing:border-box; margin-bottom:10px;" @input="cercaPiuTardi" />

            <nav class="parti" style="margin-bottom:8px;">
                <button type="button" :class="{ attiva: scelta.da === 'libreria' }" @click="scelta.da = 'libreria'">Libreria dello studio <span class="conta">{{ scelta.libreria.length }}</span></button>
                <button type="button" :class="{ attiva: scelta.da === 'cantieri' }" @click="scelta.da = 'cantieri'">Da altri cantieri <span class="conta">{{ scelta.cantieri.length }}</span></button>
                <button v-if="puoImportareGantt" type="button" :class="{ attiva: scelta.da === 'gantt' }" @click="apriGantt()">📅 Dal Gantt</button>
            </nav>

            <div v-if="scelta.da === 'gantt'" class="da-gantt">
                <div v-if="scelta.gantt.diagrammi.length > 1" class="form-field">
                    <label>Quale Gantt</label>
                    <select :value="scelta.gantt.scelto ?? ''" @change="apriGantt(Number($event.target.value))">
                        <option value="" disabled>Scegli un diagramma…</option>
                        <option v-for="d in scelta.gantt.diagrammi" :key="d.id" :value="d.id">{{ d.nome }} ({{ d.quante }})</option>
                    </select>
                </div>

                <div v-if="scelta.gantt.caricamento" class="muted">Cerco…</div>
                <div v-else-if="scelta.gantt.scelto && !scelta.gantt.righe.length" class="muted">Questo Gantt non ha lavorazioni.</div>
                <template v-else-if="scelta.gantt.scelto">
                    <p class="muted" style="font-size:.82rem; margin:0 0 6px;">
                        Quelle già nel piano non si importano di nuovo. Una voce scritta a mano si può collegare alla
                        lavorazione invece di crearne un'altra; le nuove prendono rischi e misure dalla libreria, se scelta.
                        <a href="#" @click.prevent="spuntaTutte(true)">Tutte</a> · <a href="#" @click.prevent="spuntaTutte(false)">nessuna</a>
                    </p>
                    <div class="origini">
                        <div v-for="r in scelta.gantt.righe" :key="r.id" class="riga-gantt" :class="{ figlia: r.figlia, presente: r.voce_presente, spenta: !r.spunta }">
                            <label class="spunta">
                                <input type="checkbox" v-model="r.spunta" :disabled="!!r.voce_presente" />
                                <strong>{{ r.nome }}</strong>
                                <span v-if="r.voce_presente" class="pill">già nel piano</span>
                                <span v-else-if="r.padre" class="pill" title="Raggruppa le sotto-lavorazioni qui sotto">contenitore</span>
                            </label>
                            <span class="muted dettaglio">{{ [r.periodo, r.assegnatario].filter(Boolean).join(' · ') }}</span>
                            <div v-if="r.spunta && !r.voce_presente" class="scelte-riga">
                                <select v-if="vociLibere.length" v-model="r.destinazione">
                                    <option value="">Nuova {{ catalogo.voce }}</option>
                                    <option v-for="v in vociLibere" :key="v.id" :value="v.id" :disabled="vocePresaAltrove(r, v.id)">Collega a «{{ v.nome }}»</option>
                                </select>
                                <select v-if="!r.destinazione" v-model="r.libreria_id">
                                    <option value="">Senza voce di libreria</option>
                                    <optgroup v-for="(voci, categoria) in libreriaGanttPerCategoria" :key="categoria" :label="categoria">
                                        <option v-for="v in voci" :key="v.id" :value="v.id">📚 {{ v.nome }}</option>
                                    </optgroup>
                                </select>
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            <div v-else class="origini">
                <div v-if="scelta.caricamento" class="muted">Cerco…</div>
                <template v-else-if="scelta.da === 'libreria'">
                    <div v-if="!scelta.libreria.length" class="muted">Niente in libreria{{ scelta.q ? ' con questo nome' : '' }}.</div>
                    <div v-for="(voci, categoria) in libreriaPerCategoria" :key="categoria">
                        <div class="categoria">{{ categoria }}</div>
                        <button v-for="v in voci" :key="v.id" type="button" class="origine-voce" @click="aggiungi({ da_libreria: v.id })">
                            <strong>{{ v.nome }}</strong>
                            <span class="muted">{{ nomiRischi(v.rischi) }}</span>
                        </button>
                    </div>
                </template>
                <template v-else>
                    <div v-if="!scelta.cantieri.length" class="muted">Nessuna {{ catalogo.voce }} negli altri cantieri{{ scelta.q ? ' con questo nome' : '' }}.</div>
                    <button v-for="v in scelta.cantieri" :key="v.id" type="button" class="origine-voce" @click="aggiungi({ da_voce: v.id })">
                        <strong>{{ v.nome }}</strong> <span class="pill">{{ v.cantiere }}</span>
                        <span class="muted">{{ nomiRischi(v.rischi) }}</span>
                    </button>
                </template>
            </div>

            <div class="modal-actions">
                <button class="btn btn-light" @click="scelta = null">Annulla</button>
                <button v-if="scelta.da === 'gantt'" class="btn" :disabled="!righeDaImportare.length || scelta.gantt.importando" @click="importaGantt">
                    {{ scelta.gantt.importando ? 'Importo…' : `Importa ${righeDaImportare.length}` }}
                </button>
                <button v-else class="btn" @click="aggiungi({ nome: scelta.q })">Crea da zero{{ scelta.q ? ` «${scelta.q}»` : '' }}</button>
            </div>
        </div>
    </div>

    <!-- Copia da un altro cantiere dello studio -->
    <div v-if="copia" class="modal-backdrop" @click.self="copia = null">
        <form class="modal" style="max-width:720px;" @submit.prevent="eseguiCopia">
            <h3>Copia il {{ catalogo.sigla }} da un altro cantiere</h3>
            <p class="muted" style="font-size:.88rem; margin-top:0;">
                Fra i cantieri dello studio che vedi. Ogni parte copiata prende il posto della stessa parte di
                questo cantiere; le revisioni emesse non si copiano.
            </p>

            <div v-if="copia.caricamento" class="muted">Cerco…</div>
            <div v-else-if="!copia.piani.length" class="muted">Nessun altro cantiere dello studio ha un {{ catalogo.sigla }} da copiare.</div>

            <template v-else>
                <div class="form-field">
                    <label>Da quale cantiere</label>
                    <div class="origini" style="max-height:30vh;">
                        <button v-for="p in copia.piani" :key="p.id" type="button" class="origine-voce"
                                :class="{ scelta: copia.da === p.id }" @click="scegliOrigine(p)">
                            <strong>{{ p.cantiere.nome }}</strong>
                            <span v-if="p.cantiere.codice" class="pill" style="margin-left:6px;">{{ p.cantiere.codice }}</span>
                            <span class="muted">
                                {{ p.quanti.voci }} {{ catalogo.voci }}
                                · {{ p.ultima_revisione !== null ? `rev. ${p.ultima_revisione}` : 'nessuna revisione' }}
                                · aggiornato il {{ formatData(p.aggiornato) }}
                            </span>
                        </button>
                    </div>
                </div>

                <div v-if="origineCopia" class="form-field">
                    <label>Cosa copiare</label>
                    <div v-for="x in PARTI_COPIA" :key="x.chiave" class="parte-copia">
                        <label class="spunta" :class="{ muted: !origineCopia.quanti[x.chiave] }">
                            <input type="checkbox" :value="x.chiave" v-model="copia.parti" />
                            {{ x.etichetta }} <span class="conta">{{ origineCopia.quanti[x.chiave] }}</span>
                        </label>
                        <small v-if="x.nota" class="muted">{{ x.nota }}</small>
                        <div v-if="x.chiave === 'voci' && copia.parti.includes('voci') && piano?.voci.length" class="risposte" style="margin-left:22px;">
                            <label><input type="radio" value="aggiungi" v-model="copia.voci_esistenti" /> Aggiungile in coda alle {{ piano.voci.length }} di qui</label>
                            <label><input type="radio" value="sostituisci" v-model="copia.voci_esistenti" /> Sostituisci quelle di qui</label>
                        </div>
                    </div>
                    <p v-if="sostituite.length" class="da-fare" style="font-size:.85rem; margin:6px 0 0;">
                        Questo cantiere ha già qualcosa in: {{ sostituite.join(', ') }}. Copiando viene sostituito.
                    </p>
                </div>
            </template>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="copia = null">Annulla</button>
                <button class="btn" :disabled="!copia.da || !copia.parti.length || copia.copiando">
                    {{ copia.copiando ? 'Copio…' : 'Copia' }}
                </button>
            </div>
        </form>
    </div>

    <!-- Emissione di una revisione -->
    <div v-if="emissione" class="modal-backdrop" @click.self="emissione = null">
        <form class="modal" @submit.prevent="emetti">
            <h3>Emetti la revisione {{ emissione.numero }}</h3>
            <p class="muted" style="font-size:.88rem;">
                Il documento si congela così com'è adesso. Le modifiche successive andranno nella prossima revisione.
            </p>
            <div class="form-field"><label>Data</label><input v-model="emissione.data" type="date" required /></div>
            <div class="form-field"><label>Motivo</label><input v-model="emissione.motivo" maxlength="255" placeholder="Es. Ingresso nuova impresa, variante" /></div>
            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emissione = null">Annulla</button>
                <button class="btn">Emetti</button>
            </div>
        </form>
    </div>
</template>

<style scoped>
.azioni-documento { display: flex; gap: 6px; flex-wrap: wrap; }
.avviso-ok { color: var(--verde); font-size: .9rem; margin: 4px 0; }
.vuoto { padding: 10px 0; }
.spiega { font-size: .86rem; margin: 4px 0 12px; max-width: 900px; }
.timbri-coordinatori { display: flex; gap: 18px; flex-wrap: wrap; }
.timbri-coordinatori > div { flex: 1; min-width: 240px; }

.parti { display: flex; gap: 4px; flex-wrap: wrap; border-bottom: 1px solid var(--border); margin: 6px 0 12px; }
.parti button { background: none; border: 0; border-bottom: 2px solid transparent; padding: 7px 10px; cursor: pointer; font-size: .9rem; color: #44505d; }
.parti button.attiva { border-bottom-color: var(--primary); color: var(--primary); font-weight: 600; }
.conta { background: #eef1f5; border-radius: 9px; padding: 0 6px; font-size: .75rem; margin-left: 3px; }

.voce { border: 1px solid var(--border); border-radius: 8px; padding: 8px 10px; margin-bottom: 6px; background: #fff; }
.voce.aperta { border-color: #b8c0ca; box-shadow: 0 1px 4px rgba(0,0,0,.05); }
.voce.trascinata { opacity: .45; }
.voce.arrivo-sopra { box-shadow: 0 -3px 0 var(--primary); }
.voce.arrivo-sotto { box-shadow: 0 3px 0 var(--primary); }
.maniglia { cursor: grab; color: #8a95a3; font-size: 1.1rem; line-height: 1; padding: 2px 2px; user-select: none; flex: none; }
.maniglia:active { cursor: grabbing; }
.testa-voce { display: flex; align-items: center; gap: 8px; }
.titolo-voce { flex: 1; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; background: none; border: 0; text-align: left; cursor: pointer; padding: 2px 0; font-size: .95rem; color: inherit; }
.numero { background: var(--primary); color: #fff; border-radius: 50%; width: 22px; height: 22px; display: inline-flex; align-items: center; justify-content: center; font-size: .75rem; flex: none; }
.nome { font-weight: 600; }
.pill.adeguata { background: #fdf0de; color: #8a5413; }
/* Su due righe: sopra il programma, sotto la lavorazione. Due programmi
   possono avere lavorazioni con lo stesso nome. */
.pill.gantt { background: #e8f1fb; color: #1f4f82; max-width: 24em; display: inline-flex; flex-direction: column; line-height: 1.2; padding-top: 2px; padding-bottom: 2px; }
.pill.gantt > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pill.gantt .programma { font-size: .68rem; font-weight: 700; opacity: .85; }
.pill.gantt .lavorazione { font-size: .76rem; }
.pill.impresa { background: #eef0f3; color: #3a4654; max-width: 20em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pill.impresa.da-definire { background: #fff; border: 1px dashed #9aa5b1; font-style: italic; }
.comandi { display: flex; gap: 4px; flex: none; }
.riassunto { font-size: .8rem; margin: 3px 0 0 30px; }

.capitolo h4 { margin: 18px 0 6px; color: var(--primary-dark); }
.capitolo h5.gruppo { margin: 12px 0 6px; font-size: .92rem; color: #44505d; }
.sezione.in-gruppo { margin-left: 14px; }
.tabella-interferenze textarea { width: 100%; box-sizing: border-box; font: inherit; }
.tabella-interferenze td { vertical-align: top; }
.interferenze-layout { display: grid; grid-template-columns: minmax(150px, 190px) 1fr; gap: 16px; align-items: start; }
@media (max-width: 800px) { .interferenze-layout { grid-template-columns: 1fr; } }
.interferenze-corpo { min-width: 0; }
.titoletto { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: #6b7785; margin: 0 0 6px; }
.riepilogo-lavorazioni { border: 1px solid var(--border); border-radius: 8px; padding: 6px 8px; background: #fafbfc; position: sticky; top: 8px; max-height: 340px; overflow-y: auto; }
.riepilogo-lavorazioni ol { margin: 0; padding: 0; list-style: none; font-size: .76rem; line-height: 1.25; }
.riepilogo-lavorazioni li { display: grid; grid-template-columns: 1.6em 1fr auto; align-items: start; gap: 1px 4px; margin-bottom: 3px; }
.riepilogo-lavorazioni .numero-voce { color: #6b7785; text-align: right; }
.riepilogo-lavorazioni li button { background: none; border: 0; padding: 0; text-align: left; cursor: pointer; color: inherit; font: inherit; }
.riepilogo-lavorazioni li button:hover:not(:disabled) .nome { text-decoration: underline; }
.riepilogo-lavorazioni li button:disabled { cursor: default; }
.riepilogo-lavorazioni .periodo { display: block; font-size: .7rem; }
.anteprima-gantt { margin-top: 18px; border-top: 1px solid var(--border); padding-top: 10px; }
.anteprima-gantt .disegno { overflow-x: auto; border: 1px solid var(--border); border-radius: 6px; margin-bottom: 8px; }
.anteprima-gantt .disegno :deep(svg) { display: block; }
.sezione { border-left: 3px solid var(--border); padding: 4px 0 8px 10px; margin-bottom: 8px; }
.testa-sezione { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; }
.origine { font-size: .72rem; border-radius: 9px; padding: 1px 7px; background: #eef1f5; color: #44505d; }
.origine.cantiere { background: #e7f0fb; color: #1f3a5f; }
.origine.studio { background: #eaf6ee; color: #1d6b3a; }
.testo { white-space: pre-wrap; font-size: .88rem; margin: 4px 0; max-width: 900px; line-height: 1.45; }
.da-fare { color: #b4541a; font-style: italic; }
.domanda { font-size: .9rem; margin: 4px 0; }
.risposte { display: flex; gap: 14px; margin: 4px 0; }
.risposte label { font-weight: normal; }
.comandi-sezione { display: flex; gap: 6px; margin-top: 4px; flex-wrap: wrap; }

.tabella-righe { width: 100%; border-collapse: collapse; font-size: .86rem; margin-bottom: 6px; }
.tabella-righe th { text-align: left; font-weight: 600; padding: 4px; border-bottom: 1px solid var(--border); }
.tabella-righe td { padding: 3px 4px; border-bottom: 1px solid #f0f2f5; }
.tabella-righe input, .tabella-righe select { width: 100%; box-sizing: border-box; }

.origini { max-height: 50vh; overflow: auto; }
.categoria { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: #6b7785; margin: 10px 0 4px; }
.origine-voce { display: block; width: 100%; text-align: left; background: #fff; border: 1px solid var(--border); border-radius: 6px; padding: 6px 9px; margin-bottom: 4px; cursor: pointer; }
.origine-voce:hover { background: #f6f8fb; }
.origine-voce.scelta { border-color: var(--primary); background: #eef4fb; }
.parte-copia { margin-bottom: 6px; }
.parte-copia small { display: block; margin-left: 22px; font-size: .78rem; }
.parte-copia .spunta { font-weight: normal; display: flex; gap: 6px; align-items: center; }
.parte-copia input { width: auto; flex: 0 0 auto; }
.origine-voce .muted { display: block; font-size: .78rem; margin-top: 2px; }
.riga-gantt { border: 1px solid var(--border); border-radius: 6px; padding: 5px 9px; margin-bottom: 4px; background: #fff; }
.riga-gantt.figlia { margin-left: 22px; }
.riga-gantt.presente, .riga-gantt.spenta { background: #fafbfc; }
.riga-gantt.presente strong, .riga-gantt.spenta strong { font-weight: normal; color: #6b7785; }
.riga-gantt .spunta { font-weight: normal; display: flex; gap: 6px; align-items: center; margin: 0; }
.riga-gantt .spunta input { width: auto; flex: 0 0 auto; }
.riga-gantt .dettaglio { display: block; font-size: .76rem; margin-left: 22px; }
.scelte-riga { display: flex; gap: 6px; flex-wrap: wrap; margin: 4px 0 0 22px; }
.scelte-riga select { font-size: .82rem; width: auto; max-width: 320px; }
label { display: block; font-size: .85rem; font-weight: 600; margin-bottom: 4px; }
.form-row input, .form-row textarea { width: 100%; box-sizing: border-box; }
</style>
