<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import FiltriElenco from '../components/FiltriElenco.vue';
import ContattiAnagrafica from '../components/ContattiAnagrafica.vue';
import { riassuntoContatti, contattiPerModulo } from '../lib/contatti';

/**
 * L'anagrafica dei tecnici: progettisti, strutturisti, geologi, collaudatori,
 * il geometra delle pratiche.
 *
 * **I colleghi dello studio ci sono già**: ce n'è uno per ogni accesso, e ce li
 * mette il programma. Qui si aggiungono gli **esterni** — il geologo, lo
 * strutturista, il collaudatore — che un accesso non ce l'hanno e non devono
 * averlo per comparire in un cronoprogramma o per essere il CSE di un cantiere.
 *
 * Per questo il modulo non chiede «è un collega?»: se lo è, è già qui. E per
 * questo non c'è la condivisione, che sulle altre due anagrafiche c'è: questo
 * elenco lo vede tutta l'organizzazione.
 */
const auth = useAuthStore();

const tecnici = ref([]);
const ricerca = ref('');
// '' = tutti, '1' = le persone dello studio, '0' = i professionisti esterni.
// Sono due elenchi diversi nella testa di chi cerca: «chi di noi segue questo?»
// e «chi era il geologo che avevamo usato?».
const provenienza = ref('');
const showModal = ref(false);
const saving = ref(false);
const errore = ref('');
const form = ref(blank());

function blank() {
    return {
        id: null, titolo: '', nome: '', cognome: '', ruolo: '', studio: '', albo: '',
        // Lo stesso grigio-azzurro neutro con cui nascono le altre anagrafiche.
        colore: '#4a7788',
        partita_iva: '', codice_fiscale: '', pec: '',
        indirizzo: '', comune: '', note: '', indirizzi_email: [], referenti: [],
    };
}

const organizzazione = computed(() => auth.organization?.nome ?? 'questa organizzazione');

async function load() {
    tecnici.value = (await api.get('/tecnici', {
        params: {
            q: ricerca.value || undefined,
            interni: provenienza.value === '' ? undefined : provenienza.value,
        },
    })).data;
}

watch([ricerca, provenienza], load);

onMounted(load);

function nuovo() { form.value = blank(); errore.value = ''; showModal.value = true; }

function modifica(t) {
    form.value = { ...blank(), ...t, ...contattiPerModulo(t) };
    errore.value = '';
    showModal.value = true;
}

async function salva() {
    saving.value = true;
    errore.value = '';
    try {
        if (form.value.id) {
            await api.put(`/tecnici/${form.value.id}`, form.value);
        } else {
            await api.post('/tecnici', form.value);
        }
        showModal.value = false;
        await load();
    } catch (e) {
        const dati = e.response?.data;
        errore.value = dati?.errors ? Object.values(dati.errors).flat().join(' ')
            : (dati?.message || 'Salvataggio non riuscito.');
    } finally {
        saving.value = false;
    }
}

async function archivia(t) {
    if (!confirm(`Archiviare «${t.cognome} ${t.nome}»? Sparirà dagli elenchi correnti ma non viene eliminato: lo ritrovi nell'Archivio e puoi ripristinarlo.`)) return;

    await api.post(`/tecnici/${t.id}/archivia`);
    await load();
}

async function elimina(t) {
    if (!confirm(`Eliminare il tecnico «${t.cognome} ${t.nome}»?`)) return;
    try {
        await api.delete(`/tecnici/${t.id}`);
        await load();
    } catch (e) {
        alert(e.response?.data?.message || 'Eliminazione non riuscita.');
    }
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Tecnici</h1>
                <p class="subtitle" style="margin:0;">
                    Chi sul cantiere porta una firma invece di una squadra: progettisti,
                    strutture, impianti, geologi, collaudi, pratiche. È l'anagrafica di
                    <strong>{{ organizzazione }}</strong> e la vedono tutti.
                    Le <strong>persone dello studio ci sono già</strong> — una per ogni
                    accesso al gestionale — e qui si aggiungono i professionisti esterni.
                </p>
            </div>
            <button class="btn" @click="nuovo">+ Nuovo tecnico esterno</button>
        </div>

        <FiltriElenco
            v-model:q="ricerca"
            segnaposto="Cerca per nome, incarico, studio, comune…"
            :risultati="tecnici.length"
        />

        <div class="provenienza">
            <button class="tag" :class="{ attivo: provenienza === '' }" @click="provenienza = ''">Tutti</button>
            <button class="tag" :class="{ attivo: provenienza === '1' }" @click="provenienza = '1'">Dello studio</button>
            <button class="tag" :class="{ attivo: provenienza === '0' }" @click="provenienza = '0'">Esterni</button>
        </div>

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nominativo</th><th>Incarico</th><th>Studio</th><th>Contatti</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="t in tecnici" :key="t.id">
                        <td>
                            <span class="pallino" :style="{ background: t.colore }"></span>
                            <!-- Il titolo prima, smorzato: in un elenco
                                 ordinato per cognome è un'informazione, non
                                 la chiave con cui si cerca. -->
                            <span v-if="t.titolo" class="muted titolo">{{ t.titolo }}</span>
                            <strong>{{ t.cognome }} {{ t.nome }}</strong>
                            <!-- Interno o esterno è la prima cosa che si vuole
                                 sapere di un tecnico: dice a chi si telefona e
                                 chi invece è già qui dentro. -->
                            <span v-if="t.user_id" class="pill" title="Ha un accesso al gestionale: la scheda segue il suo nome utente">
                                dello studio
                            </span>
                            <div v-if="t.albo" class="muted">{{ t.albo }}</div>
                        </td>
                        <td data-label="Incarico" :class="{ vuota: !t.ruolo }">{{ t.ruolo || '—' }}</td>
                        <td data-label="Studio" :class="{ vuota: !t.studio }">{{ t.studio || '—' }}</td>
                        <td data-label="Contatti" class="muted">{{ riassuntoContatti(t) }}</td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="modifica(t)">Modifica</button>
                            <button class="btn btn-light btn-sm" @click="archivia(t)">Archivia</button>
                            <!-- Chi è dello studio non si elimina da qui: la sua
                                 scheda rispecchia un accesso, e tornerebbe. Si
                                 archivia, oppure si toglie l'accesso. -->
                            <button v-if="!t.user_id" class="btn btn-danger btn-sm" @click="elimina(t)">
                                Elimina
                            </button>
                        </td>
                    </tr>
                    <tr v-if="!tecnici.length"><td colspan="5" class="empty">Nessun tecnico corrisponde ai filtri.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica tecnico' : 'Nuovo tecnico esterno' }}</h3>

                <p v-if="!form.id" class="muted" style="margin-top:0;">
                    Per i colleghi dello studio non serve: hanno già una scheda, una per
                    ogni accesso al gestionale.
                </p>

                <div class="form-row tre-campi">
                    <div><label>Titolo</label><input v-model="form.titolo" placeholder="Ing." /></div>
                    <div><label>Cognome *</label><input v-model="form.cognome" required /></div>
                    <div><label>Nome</label><input v-model="form.nome" /></div>
                </div>
                <div class="form-row">
                    <div>
                        <label>Incarico</label>
                        <input v-model="form.ruolo" placeholder="progettista, strutture, pratiche…" />
                    </div>
                    <div><label>Studio o società</label><input v-model="form.studio" /></div>
                </div>
                <div class="form-row">
                    <div>
                        <label>Albo</label>
                        <input v-model="form.albo" placeholder="Ordine degli ingegneri di … n. 1234" />
                    </div>
                    <div><label>Colore nel Gantt</label><input v-model="form.colore" type="color" /></div>
                </div>
                <div class="form-row">
                    <div><label>Partita IVA</label><input v-model="form.partita_iva" /></div>
                    <div><label>Codice fiscale</label><input v-model="form.codice_fiscale" /></div>
                </div>
                <!-- Più indirizzi e più referenti: vedi ContattiAnagrafica. -->
                <ContattiAnagrafica v-model:indirizzi="form.indirizzi_email" v-model:referenti="form.referenti" />
                <div class="form-row">
                    <div><label>PEC</label><input v-model="form.pec" type="email" /></div>
                    <div><label>Comune</label><input v-model="form.comune" /></div>
                </div>
                <div class="form-field"><label>Indirizzo</label><input v-model="form.indirizzo" /></div>
                <div class="form-field"><label>Note</label><textarea v-model="form.note" rows="2"></textarea></div>

                <p v-if="errore" class="error">{{ errore }}</p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false">Annulla</button>
                    <button class="btn" :disabled="saving">Salva</button>
                </div>
            </form>
        </div>

    </div>
</template>

<style scoped>
/* Titolo, cognome e nome su una riga sola: sono un dato solo spezzato in tre,
   e separarli in righe diverse li farebbe sembrare tre domande. */
.form-row.tre-campi { grid-template-columns: 90px 1fr 1fr; }
@media (max-width: 700px) { .form-row.tre-campi { grid-template-columns: 1fr; } }

/* Studio ed esterni: due elenchi diversi nella stessa pagina, e si passa
   dall'uno all'altro senza scrivere niente. */
.provenienza { display: flex; gap: 6px; flex-wrap: wrap; margin: -6px 0 16px; }

.tag {
    padding: 4px 11px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    font-size: 12.5px;
    color: #44505d;
    cursor: pointer;
}

.tag:hover { border-color: var(--primary); }
.tag.attivo { background: var(--primary); border-color: var(--primary); color: #fff; font-weight: 600; }

/* Il colore con cui compare nel diagramma, accanto al nome: è la stessa
   pastiglia che si vede sulle barre, e qui dice quale sarà. */
.pallino {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    margin-right: 7px;
    vertical-align: baseline;
}

.pill { margin-left: 6px; }
.titolo { margin-right: 4px; }
</style>
