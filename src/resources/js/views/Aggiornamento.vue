<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { formatData } from '../lib/format';
import TestoConLink from '../components/TestoConLink.vue';

/**
 * I crediti di aggiornamento del coordinatore: i corsi fatti, quanti crediti
 * valgono oggi e quando scendono sotto i quaranta.
 *
 * Il conto lo fa il server (CreditiAggiornamento): la pagina, la dashboard e
 * gli avvisi devono dire la stessa cosa, e tre copie dello stesso calcolo
 * prima o poi non la dicono.
 *
 * ## La linea del tempo
 *
 * Con un corso solo da quaranta ore la scadenza è una data e basta. Con dieci
 * corsi da quattro le date sono dieci, e da un elenco non si capisce quali
 * contano: la linea del tempo fa vedere il saldo che sale e scende, la soglia
 * dei quaranta, e ogni corso come una barra lunga i cinque anni in cui vale.
 * Da oggi in avanti il saldo è quello che resterebbe **senza altri corsi**: è
 * una previsione e si vede sbiadita.
 */
const GIORNO_MS = 86_400_000;

const dati = ref(null);
const caricamento = ref(true);
const errore = ref('');

// Senza lo storico intero la vista parte cinque anni fa: prima di allora non
// c'è niente che conti ancora. Chi ha l'abilitazione del 2008 vedrebbe
// altrimenti quindici anni di barre grigie e la parte che serve schiacciata in
// un angolo.
const tuttoLoStorico = ref(false);

async function carica() {
    try {
        dati.value = (await api.get('/profilo/aggiornamento')).data;
    } finally {
        caricamento.value = false;
    }
}
onMounted(carica);

const conto = computed(() => dati.value?.conto ?? null);
const corsi = computed(() => dati.value?.corsi ?? []);
const abilitazione = computed(() => corsi.value.find((c) => c.tipo === 'abilitazione') ?? null);
const aggiornamenti = computed(() => corsi.value.filter((c) => c.tipo !== 'abilitazione').slice().reverse());
const preavviso = computed(() => dati.value?.soglie?.preavviso_giorni ?? 180);

// --- Numeri e date ---------------------------------------------------------

function crediti(x) {
    return Number(x).toLocaleString('it-IT', { maximumFractionDigits: 1 });
}

function giorno(iso) {
    const [y, m, d] = iso.slice(0, 10).split('-').map(Number);
    return Date.UTC(y, m - 1, d);
}

function piuUnGiorno(iso) {
    return new Date(giorno(iso) + GIORNO_MS).toISOString().slice(0, 10);
}

/** «fra 12 giorni», «fra 5 mesi», «fra 3 anni»: la precisione che serve a decidere. */
function fraQuanto(giorni) {
    if (giorni <= 0) return 'oggi';
    if (giorni === 1) return 'domani';
    if (giorni < 60) return `fra ${giorni} giorni`;
    if (giorni < 730) return `fra ${Math.round(giorni / 30.44)} mesi`;

    return `fra ${Math.floor(giorni / 365.25)} anni`;
}

// --- La linea del tempo ------------------------------------------------------

const vista = computed(() => {
    const c = conto.value;
    if (!c?.abilitazione) return null;

    const oggi = giorno(c.oggi);
    const cinqueAnniFa = new Date(oggi);
    cinqueAnniFa.setUTCFullYear(cinqueAnniFa.getUTCFullYear() - 5);

    const inizio = tuttoLoStorico.value
        ? giorno(c.inizio)
        : Math.max(giorno(c.inizio), cinqueAnniFa.getTime());

    return { inizio, fine: giorno(c.fine) + GIORNO_MS, oggi };
});

/** Posizione di una data sulla linea, in percentuale. */
function x(ms) {
    const v = vista.value;
    const p = ((ms - v.inizio) / (v.fine - v.inizio)) * 100;

    return Math.min(100, Math.max(0, p));
}

const ALTEZZA = 150;

const massimo = computed(() => {
    const c = conto.value;
    const picco = Math.max(...(c?.serie ?? []).map((t) => t.saldo), c?.quota ?? 40);

    return Math.ceil((picco * 1.15) / 10) * 10;
});

function y(saldo) {
    return ALTEZZA - (saldo / massimo.value) * ALTEZZA;
}

/**
 * Un rettangolo per ogni tratto a saldo costante: messi uno accanto all'altro
 * fanno la scala. Verde sopra quota, rosso sotto; dopo oggi sbiaditi, perché
 * lì il saldo è quello che resterebbe senza altri corsi.
 */
const tratti = computed(() => {
    const c = conto.value;
    const v = vista.value;
    if (!c?.serie || !v) return [];

    const pezzi = [];

    for (const t of c.serie) {
        const dal = giorno(t.dal);
        const al = giorno(t.al) + GIORNO_MS;
        if (al <= v.inizio || dal >= v.fine) continue;

        // Il tratto che contiene oggi si spezza in due: prima reale, dopo
        // previsto.
        const confini = dal < v.oggi && al > v.oggi ? [[dal, v.oggi], [v.oggi, al]] : [[dal, al]];

        for (const [a, b] of confini) {
            pezzi.push({
                x1: x(a) * 10,
                x2: x(b) * 10,
                y: y(t.saldo),
                saldo: t.saldo,
                sotto: t.saldo < c.quota,
                futuro: a >= v.oggi,
            });
        }
    }

    return pezzi;
});

/** Il contorno superiore della scala, come una linea sola. */
const profilo = computed(() => tratti.value
    .map((t, i) => `${i === 0 ? 'M' : 'L'}${t.x1},${t.y} L${t.x2},${t.y}`)
    .join(' '));

const anni = computed(() => {
    const v = vista.value;
    if (!v) return [];

    const primo = new Date(v.inizio).getUTCFullYear() + 1;
    const ultimo = new Date(v.fine).getUTCFullYear();
    const passo = ultimo - primo > 14 ? 2 : 1;
    const elenco = [];

    for (let a = primo; a <= ultimo; a += passo) {
        elenco.push({ anno: a, x: x(Date.UTC(a, 0, 1)), alterno: (a - primo) % (passo * 2) !== 0 });
    }

    return elenco;
});

/** Le barre dei corsi: dall'attestato all'ultimo giorno in cui vale. */
const barre = computed(() => {
    const v = vista.value;
    if (!v) return [];

    return corsi.value
        .filter((c) => giorno(piuUnGiorno(c.valido_fino_al)) > v.inizio)
        .map((c) => {
            const dal = giorno(c.data);
            const al = giorno(c.valido_fino_al) + GIORNO_MS;
            const mancano = (al - v.oggi) / GIORNO_MS;

            let stato = 'valido';
            if (al <= v.oggi) stato = 'scaduto';
            else if (mancano <= preavviso.value) stato = 'in-scadenza';

            return {
                ...c,
                stato,
                sinistra: x(dal),
                larghezza: Math.max(0.6, x(al) - x(dal)),
                tagliata: dal < v.inizio,
            };
        });
});

const nascosti = computed(() => corsi.value.length - barre.value.length);

// Il suggerimento del grafico: la data sotto il puntatore e il saldo di quel
// giorno. Senza, per sapere quanti crediti si avevano a giugno si dovrebbe
// stimare l'altezza di un gradino.
const puntatore = ref(null);

function muovi(evento) {
    const riquadro = evento.currentTarget.getBoundingClientRect();
    const quota = (evento.clientX - riquadro.left) / riquadro.width;
    const v = vista.value;
    const ms = v.inizio + quota * (v.fine - v.inizio);
    const iso = new Date(ms).toISOString().slice(0, 10);
    const tratto = conto.value.serie.find((t) => t.dal <= iso && iso <= t.al);

    if (!tratto) {
        puntatore.value = null;
        return;
    }

    puntatore.value = {
        sinistra: quota * 100,
        data: iso,
        saldo: tratto.saldo,
        futuro: ms > v.oggi,
    };
}

// --- Modulo del corso --------------------------------------------------------

const form = ref(null);
const salvando = ref(false);

function nuovaAbilitazione() {
    errore.value = '';
    form.value = { id: null, tipo: 'abilitazione', titolo: '', ente: '', data: '', crediti: '', note: '', file: null, ha_attestato: false };
}

function nuovoCorso() {
    errore.value = '';
    form.value = { id: null, tipo: 'aggiornamento', titolo: '', ente: '', data: '', crediti: '', note: '', file: null, ha_attestato: false };
}

function modifica(c) {
    errore.value = '';
    form.value = {
        id: c.id,
        tipo: c.tipo,
        titolo: c.titolo ?? '',
        ente: c.ente,
        data: c.data.slice(0, 10),
        crediti: c.crediti,
        note: c.note ?? '',
        file: null,
        ha_attestato: c.ha_attestato,
        attestato_nome: c.attestato_nome,
    };
}

function scegliFile(evento) {
    form.value.file = evento.target.files[0] ?? null;
}

function messaggioErrore(e, ripiego) {
    const errs = e.response?.data?.errors;

    return errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || ripiego);
}

async function salva() {
    salvando.value = true;
    errore.value = '';

    const f = form.value;
    const corpo = new FormData();
    corpo.append('tipo', f.tipo);
    corpo.append('titolo', f.titolo ?? '');
    corpo.append('ente', f.ente);
    corpo.append('data', f.data);
    if (f.tipo !== 'abilitazione') corpo.append('crediti', String(f.crediti).replace(',', '.'));
    corpo.append('note', f.note ?? '');
    if (f.file) corpo.append('attestato', f.file);

    try {
        const risposta = f.id
            ? await api.post(`/profilo/aggiornamento/corsi/${f.id}`, corpo)
            : await api.post('/profilo/aggiornamento/corsi', corpo);

        dati.value = risposta.data;
        form.value = null;
    } catch (e) {
        errore.value = messaggioErrore(e, 'Salvataggio non riuscito.');
    } finally {
        salvando.value = false;
    }
}

async function togliAttestato() {
    if (!confirm("Togliere l'attestato da questo corso? Il corso resta.")) return;

    dati.value = (await api.delete(`/profilo/aggiornamento/corsi/${form.value.id}/attestato`)).data;
    form.value.ha_attestato = false;
}

async function elimina(c) {
    const cosa = c.tipo === 'abilitazione' ? "l'abilitazione" : `il corso «${c.titolo_mostrato}»`;
    if (!confirm(`Eliminare ${cosa}? I suoi crediti escono dal conto.`)) return;

    try {
        dati.value = (await api.delete(`/profilo/aggiornamento/corsi/${c.id}`)).data;
    } catch (e) {
        alert(messaggioErrore(e, 'Eliminazione non riuscita.'));
    }
}

async function scaricaAttestato(c) {
    const risposta = await api.get(`/profilo/aggiornamento/corsi/${c.id}/attestato`, { responseType: 'blob' });
    const url = window.URL.createObjectURL(risposta.data);
    const a = document.createElement('a');
    a.href = url;
    a.download = c.attestato_nome || 'attestato';
    a.click();
    window.URL.revokeObjectURL(url);
}
</script>

<template>
    <div class="pagina">
        <div class="toolbar">
            <div>
                <h1>Aggiornamento CSP/CSE</h1>
                <p class="subtitle" style="margin:0;">
                    Nei cinque anni precedenti a ogni giorno servono almeno
                    {{ conto?.quota ?? 40 }} crediti di aggiornamento. Qui si
                    registrano i corsi man mano che si fanno, e si vede quando
                    i crediti scendono sotto quota.
                </p>
            </div>
            <button v-if="abilitazione" class="btn" @click="nuovoCorso">+ Nuovo corso</button>
        </div>

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <!-- Si comincia dall'abilitazione: è il primo corso della serie, e il
             conto non ha un punto di partenza senza. -->
        <section v-else-if="!abilitazione" class="card inizio">
            <h2>Per cominciare, l'abilitazione</h2>
            <p class="muted">
                Gli estremi del corso da 120 ore: l'ente che l'ha rilasciato, la
                data dell'attestato e, se lo hai sotto mano, il file. Per i
                cinque anni dopo quella data l'abilitazione vale da sola tutti
                i {{ conto?.quota ?? 40 }} crediti; da lì in poi contano i corsi
                di aggiornamento.
            </p>
            <button class="btn" @click="nuovaAbilitazione">Inserisci l'abilitazione</button>
        </section>

        <template v-else-if="conto">
            <!-- Lo stato di oggi e la prossima cosa da fare. -->
            <section class="card stato" :class="!conto.in_regola ? 'ko' : (conto.prossima?.giorni <= preavviso ? 'attento' : 'ok')">
                <div class="saldo">
                    <span class="numero">{{ crediti(conto.saldo) }}</span>
                    <span class="su">/ {{ conto.quota }} crediti validi oggi</span>
                </div>

                <div class="frase">
                    <template v-if="!conto.in_regola">
                        <span class="badge badge-rosso">Sotto quota</span>
                        <p>
                            Dal <strong>{{ formatData(conto.sotto_dal) }}</strong> i crediti
                            degli ultimi cinque anni non bastano: ne mancano
                            <strong>{{ crediti(conto.mancano) }}</strong> per tornare in regola.
                        </p>
                    </template>
                    <template v-else-if="conto.prossima">
                        <span class="badge" :class="conto.prossima.giorni <= preavviso ? 'badge-arancione' : 'badge-verde'">
                            In regola
                        </span>
                        <p>
                            Il <strong>{{ formatData(conto.prossima.data) }}</strong>
                            ({{ fraQuanto(conto.prossima.giorni) }}) scadono i crediti di
                            {{ conto.prossima.corsi.map((c) => c.titolo).join(', ') }} e scendi a
                            {{ crediti(conto.prossima.saldo_dopo) }}. Per restare in regola ti
                            servono <strong>{{ crediti(conto.prossima.mancano) }} crediti</strong>
                            entro il {{ formatData(conto.prossima.ultimo_giorno) }}.
                        </p>
                    </template>
                </div>
            </section>

            <!-- La linea del tempo -->
            <section class="card">
                <div class="testata">
                    <h2>Linea del tempo</h2>
                    <label class="interruttore">
                        <input v-model="tuttoLoStorico" type="checkbox" />
                        Tutto lo storico
                    </label>
                </div>

                <div class="linea">
                    <div class="etichette"></div>
                    <div class="pista asse">
                        <span v-for="a in anni" :key="a.anno" class="anno" :class="{ alterno: a.alterno }" :style="{ left: `${a.x}%` }">{{ a.anno }}</span>
                    </div>

                    <div class="etichette grafico-etichette">
                        <span class="muted">Crediti validi</span>
                    </div>
                    <div class="pista grafico" @mousemove="muovi" @mouseleave="puntatore = null">
                        <svg :viewBox="`0 0 1000 ${ALTEZZA}`" preserveAspectRatio="none" role="img"
                             :aria-label="`Crediti validi nel tempo: oggi ${crediti(conto.saldo)} su ${conto.quota}`">
                            <line v-for="a in anni" :key="a.anno" :x1="a.x * 10" :x2="a.x * 10" y1="0" :y2="ALTEZZA" class="griglia" />
                            <rect v-for="(t, i) in tratti" :key="i"
                                  :x="t.x1" :width="Math.max(0, t.x2 - t.x1)" :y="t.y" :height="ALTEZZA - t.y"
                                  class="area" :class="{ sotto: t.sotto, futuro: t.futuro }" />
                            <path :d="profilo" class="profilo" />
                            <line x1="0" x2="1000" :y1="y(conto.quota)" :y2="y(conto.quota)" class="soglia" />
                            <line :x1="x(vista.oggi) * 10" :x2="x(vista.oggi) * 10" y1="0" :y2="ALTEZZA" class="oggi" />
                        </svg>
                        <span class="etichetta-soglia" :style="{ top: `${(y(conto.quota) / ALTEZZA) * 100}%` }">{{ conto.quota }}</span>
                        <span class="etichetta-oggi" :style="{ left: `${x(vista.oggi)}%` }">oggi</span>

                        <div v-if="puntatore" class="cursore" :style="{ left: `${puntatore.sinistra}%` }">
                            <div class="suggerimento" :class="{ destra: puntatore.sinistra > 70 }">
                                <strong>{{ crediti(puntatore.saldo) }} crediti</strong>
                                <span>{{ formatData(puntatore.data) }}<template v-if="puntatore.futuro"> · senza altri corsi</template></span>
                            </div>
                        </div>
                    </div>

                    <template v-for="b in barre" :key="b.id">
                        <div class="etichette voce" :title="`${b.titolo_mostrato} — ${b.ente}`">
                            <strong>{{ b.titolo_mostrato }}</strong>
                            <small class="muted">
                                {{ b.tipo === 'abilitazione' ? `vale ${conto.quota}` : `${crediti(b.crediti)} crediti` }}
                            </small>
                        </div>
                        <div class="pista corsia">
                            <div class="barra" :class="[b.stato, { abilitazione: b.tipo === 'abilitazione', tagliata: b.tagliata }]"
                                 :style="{ left: `${b.sinistra}%`, width: `${b.larghezza}%` }"
                                 :title="`${b.titolo_mostrato}: dal ${formatData(b.data)} al ${formatData(b.valido_fino_al)}`"></div>
                            <div class="riga-oggi" :style="{ left: `${x(vista.oggi)}%` }"></div>
                        </div>
                    </template>
                </div>

                <div class="legenda">
                    <span><i class="campione area-ok"></i> sopra quota</span>
                    <span><i class="campione area-ko"></i> sotto quota</span>
                    <span><i class="campione linea-soglia"></i> soglia dei {{ conto.quota }}</span>
                    <span><i class="campione barra-valido"></i> corso valido</span>
                    <span><i class="campione barra-in-scadenza"></i> scade entro {{ Math.round(preavviso / 30) }} mesi</span>
                    <span><i class="campione barra-scaduto"></i> scaduto</span>
                </div>
                <p class="muted nota">
                    Da oggi in avanti il saldo è quello che resterebbe senza fare altri corsi.
                    <template v-if="nascosti && !tuttoLoStorico">
                        {{ nascosti === 1 ? 'Un corso scaduto da più di cinque anni non si vede' : `${nascosti} corsi scaduti da più di cinque anni non si vedono` }}:
                        accendi «Tutto lo storico».
                    </template>
                </p>
            </section>

            <!-- Lo scadenziario: le stesse date del grafico, da leggere. -->
            <section v-if="conto.scadenze.length" class="card" style="padding:0;">
                <h2 class="titolo-tabella">Prossime scadenze</h2>
                <p class="muted spiega">
                    «Servono» è quanti crediti nuovi bisogna aver fatto entro quel giorno:
                    un corso fatto oggi vale cinque anni e le copre tutte.
                </p>
                <table>
                    <thead>
                        <tr>
                            <th>Dal</th>
                            <th>Escono dal conto</th>
                            <th>Crediti</th>
                            <th>Restano</th>
                            <th>Servono</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in conto.scadenze" :key="s.data" :class="{ scoperta: s.mancano > 0 }">
                            <td data-label="Dal">
                                <strong>{{ formatData(s.data) }}</strong>
                                <small class="muted blocco">{{ fraQuanto(s.giorni) }}</small>
                            </td>
                            <td data-label="Escono">{{ s.corsi.map((c) => c.titolo).join(', ') }}</td>
                            <td data-label="Crediti">−{{ crediti(s.crediti) }}</td>
                            <td data-label="Restano">{{ crediti(s.saldo_dopo) }}</td>
                            <td data-label="Servono">
                                <span v-if="s.mancano > 0" class="badge" :class="s.giorni <= preavviso ? 'badge-rosso' : 'badge-arancione'">
                                    {{ crediti(s.mancano) }}
                                </span>
                                <span v-else class="muted">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <!-- I corsi -->
            <section class="card" style="padding:0;">
                <h2 class="titolo-tabella">Corsi</h2>
                <table>
                    <thead>
                        <tr>
                            <th>Data</th>
                            <th>Corso</th>
                            <th>Crediti</th>
                            <th>Vale fino al</th>
                            <th aria-label="Azioni"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in [...aggiornamenti, abilitazione]" :key="c.id">
                            <td data-label="Data">{{ formatData(c.data) }}</td>
                            <td data-label="Corso">
                                <strong>{{ c.titolo_mostrato }}</strong>
                                <span v-if="c.tipo === 'abilitazione'" class="pill">abilitazione</span>
                                <small class="muted blocco">{{ c.ente }}<template v-if="c.note"> · <TestoConLink :testo="c.note" /></template></small>
                            </td>
                            <td data-label="Crediti">
                                <template v-if="c.tipo === 'abilitazione'">vale {{ conto.quota }}</template>
                                <template v-else>{{ crediti(c.crediti) }}</template>
                            </td>
                            <td data-label="Vale fino al">{{ formatData(c.valido_fino_al) }}</td>
                            <td class="azioni">
                                <button v-if="c.ha_attestato" class="btn btn-light btn-sm" @click="scaricaAttestato(c)">📄 Attestato</button>
                                <button class="btn btn-light btn-sm" @click="modifica(c)">Modifica</button>
                                <button class="btn btn-danger btn-sm" @click="elimina(c)">Elimina</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>

        <div v-if="form" class="modal-backdrop" @click.self="form = null">
            <form class="modal" @submit.prevent="salva">
                <h3 v-if="form.tipo === 'abilitazione'">{{ form.id ? 'Modifica abilitazione' : 'Abilitazione CSP/CSE' }}</h3>
                <h3 v-else>{{ form.id ? 'Modifica corso' : 'Nuovo corso di aggiornamento' }}</h3>

                <div class="form-field">
                    <label>Ente *</label>
                    <input v-model="form.ente" required autofocus placeholder="Ordine degli ingegneri, ente di formazione…" />
                </div>
                <div class="form-field">
                    <label>Titolo</label>
                    <input v-model="form.titolo"
                           :placeholder="form.tipo === 'abilitazione' ? 'Corso di 120 ore (Allegato XIV)' : 'Rischio elettrico nei cantieri'" />
                </div>
                <div class="form-row">
                    <div class="form-field">
                        <label>{{ form.tipo === 'abilitazione' ? "Data dell'attestato *" : 'Data *' }}</label>
                        <input v-model="form.data" type="date" required />
                    </div>
                    <div v-if="form.tipo !== 'abilitazione'" class="form-field">
                        <label>Crediti *</label>
                        <input v-model="form.crediti" type="number" min="0.5" step="0.5" required placeholder="8" />
                    </div>
                </div>
                <small v-if="form.tipo === 'abilitazione'" class="muted blocco" style="margin:-4px 0 12px;">
                    Per i cinque anni dopo questa data l'abilitazione vale da sola
                    tutti i {{ conto?.quota ?? 40 }} crediti.
                </small>

                <div class="form-field">
                    <label>Attestato</label>
                    <p v-if="form.ha_attestato" class="muted" style="margin:0 0 6px;">
                        Caricato: {{ form.attestato_nome || 'attestato' }}.
                        Sceglierne un altro lo sostituisce.
                        <button type="button" class="link" @click="togliAttestato">Toglilo</button>
                    </p>
                    <input type="file" accept=".pdf,image/jpeg,image/png,image/webp" @change="scegliFile" />
                </div>

                <div class="form-field">
                    <label>Note</label>
                    <textarea v-model="form.note" rows="2"></textarea>
                </div>

                <p v-if="errore" class="error">{{ errore }}</p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="form = null">Annulla</button>
                    <button class="btn" :disabled="salvando">{{ salvando ? 'Salvataggio…' : 'Salva' }}</button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
.pagina { max-width: 1132px; }

h2 { margin: 0 0 12px; font-size: 1.05rem; }

.inizio p { max-width: 640px; }

/* Lo stato di oggi: il numero grande è la risposta, la frase dice cosa fare. */
.stato { display: flex; flex-wrap: wrap; gap: 14px 28px; align-items: center; border-left: 5px solid var(--verde); }
.stato.ko { border-left-color: var(--rosso); }
.stato.attento { border-left-color: var(--arancione); }
.saldo { display: flex; align-items: baseline; gap: 8px; white-space: nowrap; }
.saldo .numero { font-size: 2.4rem; font-weight: 700; color: var(--primary); line-height: 1; }
.saldo .su { color: #6b7785; }
.frase { flex: 1; min-width: 260px; }
.frase p { margin: 6px 0 0; line-height: 1.45; }

.testata { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 8px; }
.testata h2 { margin: 0; }
.interruttore { display: flex; align-items: center; gap: 6px; font-size: .88rem; cursor: pointer; white-space: nowrap; }
.interruttore input { width: auto; margin: 0; }

/* Due colonne: i nomi dei corsi a sinistra, il tempo a destra. I nomi fuori
   dalla pista perché una barra di un corso da due ore è larga un pixel, e un
   nome dentro non ci starebbe mai. */
.linea {
    display: grid;
    grid-template-columns: 190px 1fr;
    column-gap: 12px;
    row-gap: 4px;
    align-items: center;
}

.etichette { min-width: 0; display: flex; flex-direction: column; font-size: 13px; line-height: 1.2; }
.etichette strong { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 600; }
.etichette small { font-size: 11.5px; }
.grafico-etichette { align-self: stretch; justify-content: center; }

.pista { position: relative; min-width: 0; }

.asse { height: 20px; }
.anno { position: absolute; top: 2px; transform: translateX(-50%); font-size: 11.5px; color: #6b7785; }

.grafico { height: 150px; border-bottom: 1px solid var(--border); cursor: crosshair; }
.grafico svg { display: block; width: 100%; height: 100%; }
.griglia { stroke: #eef1f5; stroke-width: 1; vector-effect: non-scaling-stroke; }
.area { fill: #cdeed9; }
.area.sotto { fill: #f7cdc9; }
.area.futuro { opacity: .5; }
.profilo { fill: none; stroke: var(--primary); stroke-width: 2; vector-effect: non-scaling-stroke; }
.soglia { stroke: var(--rosso); stroke-width: 1.5; stroke-dasharray: 6 4; vector-effect: non-scaling-stroke; }
.oggi { stroke: var(--primary-dark); stroke-width: 1.5; vector-effect: non-scaling-stroke; }

.etichetta-soglia {
    position: absolute;
    left: 4px;
    transform: translateY(-120%);
    font-size: 11px;
    font-weight: 700;
    color: var(--rosso);
}

.etichetta-oggi {
    position: absolute;
    top: -2px;
    transform: translateX(4px);
    font-size: 11px;
    font-weight: 700;
    color: var(--primary-dark);
}

.cursore { position: absolute; top: 0; bottom: 0; width: 0; border-left: 1px dashed #6b7785; pointer-events: none; }
.suggerimento {
    position: absolute;
    top: 8px;
    left: 8px;
    display: flex;
    flex-direction: column;
    padding: 5px 9px;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 6px;
    box-shadow: 0 2px 8px rgba(15, 34, 49, .12);
    font-size: 12px;
    white-space: nowrap;
}
.suggerimento.destra { left: auto; right: 8px; }

.corsia { height: 24px; }
.barra {
    position: absolute;
    top: 5px;
    height: 14px;
    border-radius: 4px;
    background: var(--verde);
}
.barra.in-scadenza { background: var(--arancione); }
.barra.scaduto { background: #c9d0d7; }
.barra.abilitazione { background-image: repeating-linear-gradient(135deg, rgba(255,255,255,.35) 0 4px, transparent 4px 8px); }
/* Comincia prima della vista: il bordo sinistro dritto dice che continua. */
.barra.tagliata { border-top-left-radius: 0; border-bottom-left-radius: 0; }
.riga-oggi { position: absolute; top: 0; bottom: 0; border-left: 1.5px solid var(--primary-dark); opacity: .35; }

.legenda { display: flex; flex-wrap: wrap; gap: 6px 16px; margin-top: 14px; font-size: 12.5px; color: #44505d; }
.campione { display: inline-block; width: 14px; height: 10px; margin-right: 4px; border-radius: 2px; vertical-align: middle; }
.area-ok { background: #cdeed9; }
.area-ko { background: #f7cdc9; }
.linea-soglia { height: 0; border-top: 2px dashed var(--rosso); border-radius: 0; }
.barra-valido { background: var(--verde); }
.barra-in-scadenza { background: var(--arancione); }
.barra-scaduto { background: #c9d0d7; }
.nota { margin: 8px 0 0; font-size: .84rem; }

.titolo-tabella { padding: 16px 18px 0; }
.spiega { margin: -6px 18px 10px; font-size: .84rem; }
.blocco { display: block; }
tr.scoperta td:first-child strong { color: var(--rosso); }
.azioni { text-align: right; white-space: nowrap; }

.link { border: 0; background: none; padding: 0; color: var(--primary); font: inherit; text-decoration: underline; cursor: pointer; }

@media (max-width: 700px) {
    .linea { grid-template-columns: 110px 1fr; column-gap: 8px; }
    .anno { font-size: 10.5px; }
    /* Dieci anni in trecento pixel non ci stanno: uno sì e uno no. */
    .anno.alterno { display: none; }
}
</style>
