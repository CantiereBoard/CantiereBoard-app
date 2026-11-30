<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { ordinaCategorie, messaggioDi, ORIGINI } from '../lib/sicurezza';
import EditorVoceSicurezza from '../components/EditorVoceSicurezza.vue';

/**
 * La libreria dello studio per il PSC e il fascicolo.
 *
 * È la parte che si ripete da un cantiere all'altro, scritta una volta: le
 * lavorazioni e gli interventi tipo, i testi ricorrenti dei capitoli, le
 * misure di ciascun rischio. I piani dei cantieri partono da qui e se ne
 * discostano solo dove serve.
 *
 * Si arricchisce anche dai cantieri: una lavorazione scritta bene per un PSC si
 * porta qui con il pulsante 📚, e il prossimo PSC la trova già pronta.
 */
const auth = useAuthStore();
const modificabile = computed(() => auth.canWrite);

const caricamento = ref(true);
const errore = ref('');
const libreria = ref(null);
const parte = ref('psc');
const filtro = ref('');

async function carica() {
    caricamento.value = true;
    try {
        const { data } = await api.get('/libreria-sicurezza');
        libreria.value = data;
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        caricamento.value = false;
    }
}

onMounted(carica);

// Quante voci ha ciascuna libreria: si vede senza aprire la linguetta.
const conta = (tipo) => (libreria.value?.voci ?? []).filter((v) => v.tipo === tipo).length;

const parti = computed(() => libreria.value ? [
    { chiave: 'psc', etichetta: 'Lavorazioni tipo (PSC)', quante: conta('psc') },
    { chiave: 'fascicolo', etichetta: 'Interventi tipo (fascicolo)', quante: conta('fascicolo') },
    { chiave: 'testi', etichetta: 'Testi ricorrenti' },
    { chiave: 'rischi', etichetta: 'Misure per rischio' },
] : []);

function catalogoDi(tipo) {
    return {
        rischi: libreria.value.rischi.map((r) => ({ chiave: r.chiave, nome: r.nome })),
        stime: libreria.value.stime,
        campi_voce: libreria.value.campi_voce[tipo],
        etichetta_misure: libreria.value.etichetta_misure[tipo],
    };
}

const vociPerCategoria = computed(() => {
    const q = filtro.value.trim().toLowerCase();
    const gruppi = {};
    for (const v of libreria.value?.voci ?? []) {
        if (v.tipo !== parte.value) continue;
        if (q && !`${v.nome} ${v.categoria ?? ''}`.toLowerCase().includes(q)) continue;
        (gruppi[v.categoria || 'Senza categoria'] ??= []).push(v);
    }
    return ordinaCategorie(gruppi);
});

// --- Voci ------------------------------------------------------------------

const aperta = ref(null);
const salvando = ref(false);

async function salvaVoce(voce, dati) {
    salvando.value = true;
    errore.value = '';
    try {
        if (voce.id) {
            const { data } = await api.put(`/libreria-sicurezza/voci/${voce.id}`, dati);
            const i = libreria.value.voci.findIndex((v) => v.id === voce.id);
            libreria.value.voci.splice(i, 1, data);
        } else {
            const { data } = await api.post('/libreria-sicurezza/voci', { ...dati, tipo: voce.tipo });
            libreria.value.voci.push(data);
            nuova.value = null;
        }
        aperta.value = null;
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        salvando.value = false;
    }
}

async function eliminaVoce(voce) {
    if (!confirm(`Eliminare «${voce.nome}» dalla libreria? Le copie già messe nei piani dei cantieri restano.`)) return;
    try {
        await api.delete(`/libreria-sicurezza/voci/${voce.id}`);
        libreria.value.voci = libreria.value.voci.filter((v) => v.id !== voce.id);
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

const nuova = ref(null);

function nomiRischi(rischi) {
    const nomi = Object.fromEntries(libreria.value.rischi.map((r) => [r.chiave, r.nome]));
    return Object.keys(rischi ?? {}).map((k) => nomi[k]).filter(Boolean).join(', ');
}

// --- Esporta e importa ------------------------------------------------------

/**
 * La libreria in un file JSON, e di ritorno. Il file è la copia che il
 * coordinatore si tiene: la porta in un altro studio, la ricarica in una
 * libreria nuova. L'importazione aggiunge e non riscrive — le voci con lo
 * stesso nome restano quelle dello studio — e lo dice a fine giro.
 */
const avviso = ref('');
const importando = ref(false);
const sceltaFile = ref(null);

async function esporta() {
    errore.value = '';
    try {
        const risposta = await api.get('/libreria-sicurezza/esporta', { responseType: 'blob' });
        const url = URL.createObjectURL(risposta.data);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'libreria-sicurezza.json';
        a.click();
        URL.revokeObjectURL(url);
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

async function importa(evento) {
    const file = evento.target.files?.[0];
    evento.target.value = '';
    if (!file) return;

    errore.value = '';
    avviso.value = '';
    let voci;
    try {
        voci = JSON.parse(await file.text())?.voci;
    } catch {
        voci = null;
    }
    if (!Array.isArray(voci)) {
        errore.value = 'Il file non è una libreria esportata: manca l\'elenco delle voci.';
        return;
    }

    importando.value = true;
    try {
        const { data } = await api.post('/libreria-sicurezza/importa', { voci });
        libreria.value.voci.push(...data.aggiunte);
        avviso.value = `Aggiunte ${data.aggiunte.length} voci` + (data.saltate ? `; ${data.saltate} c'erano già o non erano valide, e sono rimaste come prima.` : '.');
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        importando.value = false;
    }
}

// --- Testi ------------------------------------------------------------------

const inModifica = ref(null); // { chiave, testo }

/**
 * `riga` è un testo o un rischio: tutti e due hanno `catalogo` e `studio`, e la
 * chiave del testo dello studio — per i rischi «rischio.caduta_alto» — arriva a
 * parte.
 */
async function salvaTesto(riga, testo, chiave = riga.chiave) {
    errore.value = '';
    try {
        // Uguale al testo di partenza vale come nessuna riscrittura: lo studio
        // continua a seguire il catalogo.
        const pulito = testo !== null && testo.trim() === (riga.catalogo ?? '').trim() ? null : testo;
        const { data } = await api.put(`/libreria-sicurezza/testi/${chiave}`, { testo: pulito });
        riga.studio = data.studio;
        inModifica.value = null;
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}

const testiPerDocumento = computed(() => {
    const gruppi = {};
    for (const t of libreria.value?.testi ?? []) {
        const doc = libreria.value.documenti[t.documento]?.nome ?? t.documento;
        gruppi[doc] ??= {};
        (gruppi[doc][t.capitolo] ??= []).push(t);
    }
    return gruppi;
});
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h2 style="margin:0;">📘 Libreria PSC e fascicolo</h2>
                <p class="muted" style="margin:4px 0 0; font-size:.9rem; max-width:860px;">
                    La parte che si ripete da un cantiere all'altro. I piani dei cantieri partono da qui; una lavorazione
                    scritta per un cantiere si salva in libreria con il pulsante 📚 della sua scheda.
                </p>
            </div>
            <div v-if="libreria" style="display:flex; gap:6px;">
                <button class="btn btn-light btn-sm" title="Scarica le lavorazioni e gli interventi tipo in un file JSON" @click="esporta">⤓ Esporta</button>
                <template v-if="modificabile">
                    <button class="btn btn-light btn-sm" :disabled="importando" title="Aggiunge le voci di un file esportato; quelle con lo stesso nome restano come sono" @click="sceltaFile.click()">
                        {{ importando ? 'Importo…' : '⤒ Importa…' }}
                    </button>
                    <input ref="sceltaFile" type="file" accept=".json,application/json" hidden @change="importa" />
                </template>
            </div>
        </div>

        <p v-if="errore" class="error">{{ errore }}</p>
        <p v-if="avviso" class="avviso">{{ avviso }}</p>
        <div v-if="caricamento" class="muted">Caricamento…</div>

        <div v-else-if="libreria" class="card">
            <nav class="parti">
                <button v-for="p in parti" :key="p.chiave" type="button" :class="{ attiva: parte === p.chiave }" @click="parte = p.chiave; aperta = null; nuova = null">
                    {{ p.etichetta }}
                    <span v-if="p.quante !== undefined" class="conta">{{ p.quante }}</span>
                </button>
            </nav>

            <!-- ==================== VOCI TIPO ==================== -->
            <section v-if="parte === 'psc' || parte === 'fascicolo'">
                <div class="toolbar" style="gap:8px; flex-wrap:wrap;">
                    <input v-model="filtro" placeholder="Cerca per nome o categoria…" style="max-width:320px;" />
                    <button v-if="modificabile" class="btn btn-sm" @click="nuova = { tipo: parte, nome: '', rischi: {}, campi: {} }; aperta = null">
                        + Nuova {{ libreria.documenti[parte].voce }}
                    </button>
                </div>

                <div v-if="nuova" class="voce aperta">
                    <EditorVoceSicurezza :voce="nuova" :tipo="parte" :catalogo="catalogoDi(parte)" in-libreria
                                         :salvando="salvando" @salva="salvaVoce(nuova, $event)" @annulla="nuova = null" />
                </div>

                <div v-for="(voci, categoria) in vociPerCategoria" :key="categoria">
                    <div class="categoria">{{ categoria }}</div>
                    <div v-for="v in voci" :key="v.id" class="voce" :class="{ aperta: aperta === v.id }">
                        <div class="testa-voce">
                            <button type="button" class="titolo-voce" @click="aperta = aperta === v.id ? null : v.id">
                                <span class="nome">{{ v.nome }}</span>
                                <span class="muted riassunto">{{ nomiRischi(v.rischi) }}</span>
                            </button>
                            <button v-if="modificabile" class="btn btn-danger btn-sm" @click="eliminaVoce(v)">✕</button>
                        </div>
                        <EditorVoceSicurezza v-if="aperta === v.id" :voce="v" :tipo="v.tipo" :catalogo="catalogoDi(v.tipo)"
                                             in-libreria :modificabile="modificabile" :salvando="salvando" style="margin-top:10px;"
                                             @salva="salvaVoce(v, $event)" @annulla="aperta = null" />
                    </div>
                </div>
                <div v-if="!Object.keys(vociPerCategoria).length && !nuova" class="muted" style="margin-top:10px;">
                    Nessuna voce{{ filtro ? ' con questo nome' : '' }}. Si scrivono qui, si salvano dai piani dei cantieri con 📚 o si caricano da un file con «Importa».
                </div>
            </section>

            <!-- ================ TESTI E MISURE ================ -->
            <section v-else>
                <p class="muted" style="font-size:.86rem; max-width:860px;">
                    {{ parte === 'testi'
                        ? 'I testi delle sezioni che si ripetono in ogni piano. Riscritti qui valgono per tutti i piani dello studio che non li hanno riscritti per sé; vuoti tornano al testo di partenza.'
                        : 'Le misure di ciascun rischio, stampate nel capitolo dei rischi particolari di ogni PSC in cui il rischio compare.' }}
                </p>

                <template v-if="parte === 'testi'">
                    <div v-for="(capitoli, documento) in testiPerDocumento" :key="documento">
                        <h3>{{ documento }}</h3>
                        <div v-for="(righe, capitolo) in capitoli" :key="capitolo">
                            <h4 class="capitolo">{{ capitolo }}</h4>
                            <div v-for="t in righe" :key="t.chiave" class="sezione">
                                <div class="testa-sezione">
                                    <strong>{{ t.titolo }}</strong>
                                    <span v-if="t.domanda" class="muted" style="font-size:.8rem;">— se sì: {{ t.domanda }}</span>
                                    <span class="origine" :class="t.studio ? 'studio' : 'catalogo'">{{ t.studio ? ORIGINI.studio : ORIGINI.catalogo }}</span>
                                </div>
                                <div v-if="inModifica?.chiave === t.chiave">
                                    <textarea v-model="inModifica.testo" rows="8" style="width:100%; box-sizing:border-box;"></textarea>
                                    <div class="comandi-sezione">
                                        <button class="btn btn-sm" @click="salvaTesto(t, inModifica.testo)">Salva</button>
                                        <button class="btn btn-light btn-sm" @click="inModifica = null">Annulla</button>
                                    </div>
                                </div>
                                <template v-else>
                                    <p class="testo">{{ t.studio ?? t.catalogo }}</p>
                                    <div v-if="modificabile" class="comandi-sezione">
                                        <button class="btn btn-light btn-sm" @click="inModifica = { chiave: t.chiave, testo: t.studio ?? t.catalogo }">Riscrivi</button>
                                        <button v-if="t.studio" class="btn btn-light btn-sm" @click="salvaTesto(t, null)">Torna al testo di partenza</button>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </template>

                <template v-else>
                    <div v-for="r in libreria.rischi" :key="r.chiave" class="sezione">
                        <div class="testa-sezione">
                            <strong>{{ r.nome }}</strong>
                            <span class="origine" :class="r.studio ? 'studio' : 'catalogo'">{{ r.studio ? ORIGINI.studio : ORIGINI.catalogo }}</span>
                        </div>
                        <div v-if="inModifica?.chiave === `rischio.${r.chiave}`">
                            <textarea v-model="inModifica.testo" rows="6" style="width:100%; box-sizing:border-box;"></textarea>
                            <div class="comandi-sezione">
                                <button class="btn btn-sm" @click="salvaTesto(r, inModifica.testo, `rischio.${r.chiave}`)">Salva</button>
                                <button class="btn btn-light btn-sm" @click="inModifica = null">Annulla</button>
                            </div>
                        </div>
                        <template v-else>
                            <p class="testo">{{ r.studio ?? r.catalogo }}</p>
                            <div v-if="modificabile" class="comandi-sezione">
                                <button class="btn btn-light btn-sm" @click="inModifica = { chiave: `rischio.${r.chiave}`, testo: r.studio ?? r.catalogo }">Riscrivi</button>
                                <button v-if="r.studio" class="btn btn-light btn-sm" @click="salvaTesto(r, null, `rischio.${r.chiave}`)">Torna al testo di partenza</button>
                            </div>
                        </template>
                    </div>
                </template>
            </section>
        </div>
    </div>
</template>

<style scoped>
.parti { display: flex; gap: 4px; flex-wrap: wrap; border-bottom: 1px solid var(--border); margin: 0 0 12px; }
.parti button { background: none; border: 0; border-bottom: 2px solid transparent; padding: 7px 10px; cursor: pointer; font-size: .9rem; color: #44505d; }
.parti button.attiva { border-bottom-color: var(--primary); color: var(--primary); font-weight: 600; }
.parti .conta { display: inline-block; min-width: 1.4em; margin-left: 4px; padding: 0 6px; border-radius: 9px; background: #eef1f5; color: #5b6673; font-size: .75rem; font-weight: 600; text-align: center; line-height: 1.5; }
.parti button.attiva .conta { background: var(--primary); color: #fff; }
.categoria { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: #6b7785; margin: 14px 0 4px; }
.voce { border: 1px solid var(--border); border-radius: 8px; padding: 8px 10px; margin-bottom: 6px; background: #fff; }
.voce.aperta { border-color: #b8c0ca; }
.testa-voce { display: flex; align-items: center; gap: 8px; }
.titolo-voce { flex: 1; display: flex; flex-direction: column; gap: 2px; background: none; border: 0; text-align: left; cursor: pointer; padding: 2px 0; color: inherit; }
.nome { font-weight: 600; font-size: .95rem; }
.riassunto { font-size: .78rem; }
h4.capitolo { margin: 16px 0 6px; color: var(--primary-dark); }
.sezione { border-left: 3px solid var(--border); padding: 4px 0 8px 10px; margin-bottom: 8px; }
.testa-sezione { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; }
.origine { font-size: .72rem; border-radius: 9px; padding: 1px 7px; background: #eef1f5; color: #44505d; }
.origine.studio { background: #eaf6ee; color: #1d6b3a; }
.testo { white-space: pre-wrap; font-size: .88rem; margin: 4px 0; max-width: 900px; line-height: 1.45; }
.comandi-sezione { display: flex; gap: 6px; margin-top: 4px; flex-wrap: wrap; }
.avviso { color: var(--verde); font-size: .85rem; margin-top: 8px; }
</style>
