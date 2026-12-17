<script setup>
/**
 * Le mie cose da fare: l'elenco personale, fuori dai cantieri, e accanto gli
 * elenchi collegati da Nextcloud o da un altro server CalDAV.
 *
 * Le personali stanno qui; quelle degli elenchi collegati stanno sul server, e
 * ogni spunta, aggiunta o modifica si scrive là subito (vedi AttivitaCaldav).
 * Ogni elenco si carica per conto suo: un server lento o spento mostra il suo
 * errore al suo posto, e non tiene ferma la pagina.
 *
 * Una spunta si vede subito e si scrive dopo: se il server la rifiuta torna
 * com'era, con il motivo. Le attività spuntate di un elenco collegato restano
 * in vista, barrate, fino al prossimo caricamento: per tornare indietro da
 * un clic sbagliato.
 */
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';
import { PRIORITA, priorita as descrivi, pesoPriorita } from '../lib/priorita';
import Avviso from '../components/Avviso.vue';
import TestoConLink from '../components/TestoConLink.vue';
import InterruttoreCaldav from '../components/InterruttoreCaldav.vue';
import { useInterruttoreCaldav } from '../lib/cosePersonali';

const DOVE_KEY = 'cb.cosePersonali.dove';

const caricando = ref(true);
const errore = ref('');
const avviso = ref(null);

const personali = ref([]);
const giorniFatte = ref(30);
const collegamenti = ref([]);
/** id dell'elenco → { voci, errore, caricando } */
const remote = ref({});

const mostraFatte = ref(false);
const cerca = ref('');

const nuova = ref({ titolo: '', scadenza: '', priorita: '' });
const dove = ref(localStorage.getItem(DOVE_KEY) || 'personali');
const aggiungendo = ref(false);

/** La voce aperta in modifica: chiave → campi in scrittura. */
const inModifica = ref(null);
const inLavoro = ref(new Set());

const listeTutte = computed(() => collegamenti.value.flatMap((c) => c.liste
    .filter((l) => l.attiva)
    .map((l) => ({ ...l, collegamento: c.nome }))));

/**
 * Le attività di Nextcloud si spengono anche qui, con l'interruttore in cima:
 * spente, gli elenchi spariscono dalla pagina e dalla scelta di dove
 * aggiungere, e non si chiedono al server.
 */
const caldav = useInterruttoreCaldav('pagina');
const liste = computed(() => (caldav.accese.value ? listeTutte.value : []));

async function commutaCaldav(valore) {
    await caldav.commuta(valore);
    if (valore) liste.value.forEach((l) => caricaLista(l));
}

/** Dove va una voce nuova: un elenco spento non è una scelta. */
const doveVero = computed(() => (liste.value.some((l) => String(l.id) === String(dove.value)) ? dove.value : 'personali'));

// Il giorno di qui, non quello di Greenwich: a mezzanotte e mezza è già domani.
const oggi = new Date().toLocaleDateString('sv-SE');

function messaggio(e, ripiego) {
    const errs = e.response?.data?.errors;

    return errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || ripiego);
}

async function carica() {
    try {
        const { data } = await api.get('/profilo/da-fare');
        personali.value = data.voci;
        giorniFatte.value = data.giorni_fatte;
        collegamenti.value = data.collegamenti;
        errore.value = '';

        if (dove.value !== 'personali' && !listeTutte.value.some((l) => String(l.id) === String(dove.value))) {
            dove.value = 'personali';
        }

        liste.value.forEach((l) => caricaLista(l));
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a leggere le cose da fare.');
    } finally {
        caricando.value = false;
    }
}

async function caricaLista(lista, rileggi = false) {
    remote.value[lista.id] = { voci: remote.value[lista.id]?.voci ?? [], errore: null, caricando: true };

    try {
        const { data } = await api.get(`/profilo/da-fare/liste/${lista.id}/voci`, { params: rileggi ? { rileggi: 1 } : {} });
        remote.value[lista.id] = { voci: data.voci, errore: data.errore, caricando: false };
    } catch (e) {
        remote.value[lista.id] = { voci: [], errore: messaggio(e, 'Elenco non leggibile.'), caricando: false };
    }
}

// ---------------------------------------------------------------------
// Ordine e filtro
// ---------------------------------------------------------------------

/** Prima quelle con la scadenza più vicina, poi per priorità, poi per titolo. */
function confronta(a, b) {
    if (a.fatta !== b.fatta) return a.fatta ? 1 : -1;
    const sa = a.scadenza || '9999';
    const sb = b.scadenza || '9999';
    if (sa !== sb) return sa < sb ? -1 : 1;
    const pa = pesoPriorita(a.priorita);
    const pb = pesoPriorita(b.priorita);
    if (pa !== pb) return pa - pb;

    return a.titolo.localeCompare(b.titolo);
}

function corrisponde(v) {
    const q = cerca.value.trim().toLowerCase();

    return !q || v.titolo.toLowerCase().includes(q) || (v.note || '').toLowerCase().includes(q);
}

const personaliAperte = computed(() => personali.value.filter((v) => !v.fatta && corrisponde(v)).sort(confronta));
const personaliFatte = computed(() => personali.value.filter((v) => v.fatta && corrisponde(v))
    .sort((a, b) => (b.fatta_il || '').localeCompare(a.fatta_il || '')));

/**
 * Le attività di un elenco, con le sotto-attività subito sotto la loro: come
 * le mostra Nextcloud. Una sotto-attività il cui genitore non c'è (chiuso, o
 * filtrato) torna al primo livello invece di sparire.
 */
function alberoDi(lista) {
    const voci = (remote.value[lista.id]?.voci ?? []).filter(corrisponde);
    const uid = new Set(voci.map((v) => v.uid));
    const figli = new Map();
    const radici = [];

    for (const v of voci) {
        if (v.genitore && uid.has(v.genitore) && v.genitore !== v.uid) {
            if (!figli.has(v.genitore)) figli.set(v.genitore, []);
            figli.get(v.genitore).push(v);
        } else {
            radici.push(v);
        }
    }

    const fuori = [];
    const visti = new Set();
    const scendi = (elenco, livello) => {
        for (const v of [...elenco].sort(confronta)) {
            if (visti.has(v.href)) continue;
            visti.add(v.href);
            fuori.push({ voce: v, livello });
            scendi(figli.get(v.uid) ?? [], Math.min(livello + 1, 3));
        }
    };
    scendi(radici, 0);

    return fuori;
}

function chiave(v, lista) {
    return lista ? `r-${lista.id}-${v.href}` : `p-${v.id}`;
}

function scadenzaClasse(v) {
    if (!v.scadenza || v.fatta) return '';
    const giorno = v.scadenza.slice(0, 10);

    return giorno < oggi ? 'scaduta' : (giorno === oggi ? 'oggi' : '');
}

function scadenzaTesto(v) {
    if (!v.scadenza) return '';
    const giorno = v.scadenza.slice(0, 10);
    const ora = v.scadenza.length > 10 ? ` ${v.scadenza.slice(11, 16)}` : '';

    return (giorno === oggi ? 'oggi' : formatData(giorno)) + ora;
}

// ---------------------------------------------------------------------
// Scritture
// ---------------------------------------------------------------------

function inCorso(k, si) {
    const s = new Set(inLavoro.value);
    si ? s.add(k) : s.delete(k);
    inLavoro.value = s;
}

/** Scrive una voce, personale o dell'elenco, e la sostituisce con la risposta. */
async function scrivi(v, lista, campi) {
    if (lista) {
        const { data } = await api.put(`/profilo/da-fare/liste/${lista.id}/voci`, { href: v.href, ...campi });
        return data;
    }

    const { data } = await api.put(`/profilo/da-fare/voci/${v.id}`, campi);
    return data;
}

async function spunta(v, lista) {
    const k = chiave(v, lista);
    if (inLavoro.value.has(k)) return;

    const prima = v.fatta;
    v.fatta = !prima;
    inCorso(k, true);

    try {
        Object.assign(v, await scrivi(v, lista, { fatta: v.fatta }));
    } catch (e) {
        v.fatta = prima;
        avviso.value = { testo: messaggio(e, 'Non riesco a segnarla.'), tipo: 'errore' };
    } finally {
        inCorso(k, false);
    }
}

async function aggiungi() {
    if (!nuova.value.titolo.trim()) return;
    aggiungendo.value = true;
    localStorage.setItem(DOVE_KEY, String(dove.value));

    const campi = {
        titolo: nuova.value.titolo.trim(),
        scadenza: nuova.value.scadenza || null,
        priorita: nuova.value.priorita || null,
    };

    try {
        if (doveVero.value === 'personali') {
            const { data } = await api.post('/profilo/da-fare/voci', campi);
            personali.value.push(data);
        } else {
            const { data } = await api.post(`/profilo/da-fare/liste/${doveVero.value}/voci`, campi);
            remote.value[doveVero.value]?.voci.push(data);
        }
        nuova.value = { titolo: '', scadenza: '', priorita: nuova.value.priorita };
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco ad aggiungerla.'), tipo: 'errore' };
    } finally {
        aggiungendo.value = false;
    }
}

function apri(v, lista) {
    inModifica.value = {
        chiave: chiave(v, lista),
        titolo: v.titolo,
        note: v.note || '',
        scadenza: v.scadenza ? v.scadenza.slice(0, 10) : '',
        priorita: v.priorita || '',
    };
}

async function salva(v, lista) {
    const m = inModifica.value;
    const campi = {};

    if (m.titolo.trim() && m.titolo.trim() !== v.titolo) campi.titolo = m.titolo.trim();
    if (m.note !== (v.note || '')) campi.note = m.note || null;
    // Solo se cambiata: una scadenza con l'ora, venuta da Nextcloud, non va
    // ridotta al solo giorno per aver corretto il titolo.
    if (m.scadenza !== (v.scadenza ? v.scadenza.slice(0, 10) : '')) campi.scadenza = m.scadenza || null;
    if (m.priorita !== (v.priorita || '')) campi.priorita = m.priorita || null;

    if (!Object.keys(campi).length) {
        inModifica.value = null;
        return;
    }

    const k = chiave(v, lista);
    inCorso(k, true);

    try {
        Object.assign(v, await scrivi(v, lista, campi));
        inModifica.value = null;
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Modifica non salvata.'), tipo: 'errore' };
    } finally {
        inCorso(k, false);
    }
}

async function elimina(v, lista) {
    const anche = lista ? ` Sparisce anche da «${lista.nome}» su ${lista.collegamento}.` : '';
    if (!confirm(`Eliminare «${v.titolo}»?${anche}`)) return;

    const k = chiave(v, lista);
    inCorso(k, true);

    try {
        if (lista) {
            await api.delete(`/profilo/da-fare/liste/${lista.id}/voci`, { params: { href: v.href } });
            remote.value[lista.id].voci = remote.value[lista.id].voci.filter((x) => x.href !== v.href);
        } else {
            await api.delete(`/profilo/da-fare/voci/${v.id}`);
            personali.value = personali.value.filter((x) => x.id !== v.id);
        }
        inModifica.value = null;
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a eliminarla.'), tipo: 'errore' };
    } finally {
        inCorso(k, false);
    }
}

onMounted(carica);
</script>

<template>
    <div>
        <Avviso v-if="avviso" :testo="avviso.testo" :tipo="avviso.tipo" @chiudi="avviso = null" />

        <div class="toolbar">
            <div>
                <h1 style="margin-bottom:4px;">Le mie cose da fare</h1>
                <p class="subtitle" style="margin:0;">
                    Quelle che non riguardano un cantiere. Le vedi solo tu.
                </p>
            </div>
            <InterruttoreCaldav v-if="listeTutte.length" :accese="caldav.accese.value" @cambia="commutaCaldav" />
        </div>

        <p v-if="errore" class="error">{{ errore }}</p>
        <div v-if="caricando" class="empty">Caricamento…</div>

        <template v-else>
            <form class="card nuova" @submit.prevent="aggiungi">
                <input v-model="nuova.titolo" class="titolo" maxlength="255" placeholder="Cosa c'è da fare?" aria-label="Cosa c'è da fare" />
                <input v-model="nuova.scadenza" type="date" aria-label="Scadenza" title="Scadenza (facoltativa)" />
                <select v-model="nuova.priorita" aria-label="Priorità">
                    <option value="">Priorità</option>
                    <option v-for="p in PRIORITA" :key="p.chiave" :value="p.chiave">{{ p.pallino }} {{ p.nome }}</option>
                </select>
                <select v-if="liste.length" v-model="dove" aria-label="In quale elenco">
                    <option value="personali">Personali</option>
                    <option v-for="l in liste" :key="l.id" :value="String(l.id)">{{ l.nome }} · {{ l.collegamento }}</option>
                </select>
                <button class="btn" :disabled="aggiungendo || !nuova.titolo.trim()">{{ aggiungendo ? 'Aggiungo…' : 'Aggiungi' }}</button>
            </form>

            <div class="filtri">
                <input v-model="cerca" type="search" placeholder="Cerca…" aria-label="Cerca" />
                <router-link v-if="!collegamenti.length" :to="{ name: 'impostazioni', hash: '#cose-personali' }" class="muted collega">
                    Collega Nextcloud o un altro server CalDAV →
                </router-link>
            </div>

            <!-- Le personali -->
            <section class="card elenco">
                <h2><span class="pallino" style="background: var(--primary);"></span>Personali</h2>
                <p v-if="!personaliAperte.length" class="muted vuoto">
                    {{ cerca ? 'Nessuna corrisponde.' : 'Niente da fare: scrivi qui sopra la prossima.' }}
                </p>
                <ul>
                    <template v-for="v in personaliAperte" :key="chiave(v)">
                        <li :class="{ fatta: v.fatta }">
                            <input type="checkbox" :checked="v.fatta" :disabled="inLavoro.has(chiave(v))" @change="spunta(v, null)" :aria-label="`Fatta: ${v.titolo}`" />
                            <div class="corpo" @click="apri(v, null)">
                                <span class="testo"><TestoConLink :testo="v.titolo" /></span>
                                <span v-if="v.priorita" class="pri" :title="`Priorità ${descrivi(v.priorita)?.nome}`">{{ descrivi(v.priorita)?.pallino }}</span>
                                <span v-if="v.scadenza" class="scad" :class="scadenzaClasse(v)">{{ scadenzaTesto(v) }}</span>
                                <small v-if="v.note" class="note muted"><TestoConLink :testo="v.note" /></small>
                            </div>
                        </li>
                        <li v-if="inModifica?.chiave === chiave(v)" class="modifica">
                            <input v-model="inModifica.titolo" maxlength="255" aria-label="Titolo" />
                            <textarea v-model="inModifica.note" rows="2" placeholder="Note" aria-label="Note"></textarea>
                            <div class="riga">
                                <input v-model="inModifica.scadenza" type="date" aria-label="Scadenza" />
                                <select v-model="inModifica.priorita" aria-label="Priorità">
                                    <option value="">Nessuna priorità</option>
                                    <option v-for="p in PRIORITA" :key="p.chiave" :value="p.chiave">{{ p.pallino }} {{ p.nome }}</option>
                                </select>
                                <button type="button" class="btn btn-sm" :disabled="inLavoro.has(chiave(v))" @click="salva(v, null)">Salva</button>
                                <button type="button" class="btn btn-sm btn-light" @click="inModifica = null">Annulla</button>
                                <button type="button" class="btn btn-sm btn-danger elimina" @click="elimina(v, null)">Elimina</button>
                            </div>
                        </li>
                    </template>
                </ul>

                <template v-if="personaliFatte.length">
                    <button type="button" class="link" @click="mostraFatte = !mostraFatte">
                        {{ mostraFatte ? 'Nascondi le fatte' : `Mostra le fatte (${personaliFatte.length})` }}
                    </button>
                    <ul v-if="mostraFatte">
                        <li v-for="v in personaliFatte" :key="chiave(v)" class="fatta">
                            <input type="checkbox" checked :disabled="inLavoro.has(chiave(v))" @change="spunta(v, null)" :aria-label="`Riapri: ${v.titolo}`" />
                            <div class="corpo">
                                <span class="testo">{{ v.titolo }}</span>
                                <small class="muted">fatta il {{ formatData(v.fatta_il) }}</small>
                            </div>
                            <button type="button" class="btn btn-sm btn-light" title="Elimina" @click="elimina(v, null)">✕</button>
                        </li>
                    </ul>
                    <p v-if="mostraFatte" class="muted nota-fatte">Le fatte restano qui {{ giorniFatte }} giorni.</p>
                </template>
            </section>

            <!-- Gli elenchi collegati -->
            <section v-for="l in liste" :key="l.id" class="card elenco">
                <h2>
                    <span class="pallino" :style="{ background: l.colore || '#0082c9' }"></span>{{ l.nome }}
                    <small class="muted">{{ l.collegamento }}</small>
                    <button type="button" class="btn btn-sm btn-light rileggi" :disabled="remote[l.id]?.caricando"
                            title="Rileggi dal server" @click="caricaLista(l, true)">↻</button>
                </h2>
                <p v-if="remote[l.id]?.errore" class="error">⚠ {{ remote[l.id].errore }}</p>
                <p v-else-if="remote[l.id]?.caricando && !remote[l.id].voci.length" class="muted vuoto">Lo leggo…</p>
                <p v-else-if="!alberoDi(l).length" class="muted vuoto">{{ cerca ? 'Nessuna corrisponde.' : 'Niente di aperto.' }}</p>
                <ul>
                    <template v-for="{ voce: v, livello } in alberoDi(l)" :key="chiave(v, l)">
                        <li :class="{ fatta: v.fatta }" :style="{ paddingLeft: `${livello * 22}px` }">
                            <input type="checkbox" :checked="v.fatta" :disabled="inLavoro.has(chiave(v, l)) || v.ricorrente"
                                   :title="v.ricorrente ? 'Si ripete: segnala fatta da Nextcloud o dal programma che usi' : ''"
                                   @change="spunta(v, l)" :aria-label="`Fatta: ${v.titolo}`" />
                            <div class="corpo" @click="apri(v, l)">
                                <span class="testo"><TestoConLink :testo="v.titolo" /></span>
                                <span v-if="v.ricorrente" class="muted" title="Si ripete">🔁</span>
                                <span v-if="v.priorita" class="pri" :title="`Priorità ${descrivi(v.priorita)?.nome}`">{{ descrivi(v.priorita)?.pallino }}</span>
                                <span v-if="v.scadenza" class="scad" :class="scadenzaClasse(v)">{{ scadenzaTesto(v) }}</span>
                                <small v-if="v.note" class="note muted"><TestoConLink :testo="v.note" /></small>
                            </div>
                        </li>
                        <li v-if="inModifica?.chiave === chiave(v, l)" class="modifica">
                            <input v-model="inModifica.titolo" maxlength="255" aria-label="Titolo" />
                            <textarea v-model="inModifica.note" rows="2" placeholder="Note" aria-label="Note"></textarea>
                            <div class="riga">
                                <input v-model="inModifica.scadenza" type="date" aria-label="Scadenza" />
                                <select v-model="inModifica.priorita" aria-label="Priorità">
                                    <option value="">Nessuna priorità</option>
                                    <option v-for="p in PRIORITA" :key="p.chiave" :value="p.chiave">{{ p.pallino }} {{ p.nome }}</option>
                                </select>
                                <button type="button" class="btn btn-sm" :disabled="inLavoro.has(chiave(v, l))" @click="salva(v, l)">Salva</button>
                                <button type="button" class="btn btn-sm btn-light" @click="inModifica = null">Annulla</button>
                                <button type="button" class="btn btn-sm btn-danger elimina" @click="elimina(v, l)">Elimina</button>
                            </div>
                        </li>
                    </template>
                </ul>
            </section>
        </template>
    </div>
</template>

<style scoped>
.nuova { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; padding: 12px; }
.nuova .titolo { flex: 1 1 260px; }
.nuova input[type="date"], .nuova select { width: auto; }

.filtri { display: flex; gap: 12px; align-items: center; margin: 12px 0; flex-wrap: wrap; }
.filtri input { max-width: 280px; }
.collega { font-size: .9rem; }

.elenco { margin-bottom: 14px; }
.elenco h2 { font-size: 1.05rem; margin: 0 0 8px; display: flex; align-items: center; gap: 8px; }
.elenco h2 small { font-weight: 400; font-size: .8rem; }
.rileggi { margin-left: auto; }
.pallino { width: 12px; height: 12px; border-radius: 50%; display: inline-block; flex: none; }
.vuoto { margin: 4px 0; }

.elenco ul { list-style: none; padding: 0; margin: 0; }
.elenco li { display: flex; align-items: flex-start; gap: 10px; padding: 7px 0; border-bottom: 1px solid var(--border); }
.elenco li:last-child { border-bottom: 0; }
.elenco li > input[type="checkbox"] { width: 18px; height: 18px; margin: 2px 0 0; flex: none; cursor: pointer; }
.corpo { flex: 1; display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; cursor: pointer; min-width: 0; }
.testo { overflow-wrap: anywhere; }
.note { flex-basis: 100%; white-space: pre-line; max-height: 3.6em; overflow: hidden; }
.scad { font-size: .8rem; padding: 1px 7px; border-radius: 10px; background: var(--border); white-space: nowrap; }
.scad.oggi { background: #fde7c4; color: #8a4b00; }
.scad.scaduta { background: #fbd5d5; color: var(--rosso); }
.fatta .testo { text-decoration: line-through; opacity: .6; }

.modifica { display: grid !important; gap: 6px; background: var(--bg, #f7f7f9); padding: 10px !important; border-radius: 8px; }
.modifica .riga { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
.modifica .riga input, .modifica .riga select { width: auto; }
.modifica .elimina { margin-left: auto; }

.link { background: none; border: 0; padding: 0; margin-top: 8px; color: var(--primary); font-size: .85rem; cursor: pointer; text-decoration: underline; }
.nota-fatte { font-size: .8rem; margin: 6px 0 0; }

@media (max-width: 560px) {
    .nuova > * { flex: 1 1 100%; }
    .nuova input[type="date"], .nuova select { width: 100%; }
}
</style>
