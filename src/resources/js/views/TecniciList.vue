<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import ShareModal from '../components/ShareModal.vue';
import FiltriElenco from '../components/FiltriElenco.vue';

/**
 * L'anagrafica dei tecnici: progettisti, strutturisti, geologi, collaudatori,
 * il geometra delle pratiche.
 *
 * Come quella degli artigiani, con una differenza che si vede nel modulo: un
 * tecnico può essere **un collega** — uno che qui dentro ha già un accesso — o
 * **un esterno**. Scegliere il collega riempie i campi e lascia il legame;
 * l'esterno si scrive a mano e basta.
 *
 * Il nome resta scritto sulla scheda in tutti e due i casi: la riga
 * dell'anagrafica dev'essere leggibile per conto suo, anche il giorno che
 * quell'utente non c'è più.
 */
const auth = useAuthStore();

const condividi = ref(null);

const tecnici = ref([]);
const colleghi = ref([]);
const ricerca = ref('');
const showModal = ref(false);
const saving = ref(false);
const errore = ref('');
const form = ref(blank());

function blank() {
    return {
        id: null, user_id: null, nome: '', cognome: '', ruolo: '', studio: '', albo: '',
        // Lo stesso grigio-azzurro neutro con cui nascono le altre anagrafiche.
        colore: '#4a7788',
        partita_iva: '', codice_fiscale: '', email: '', pec: '', telefono: '',
        indirizzo: '', comune: '', note: '',
    };
}

const organizzazione = computed(() => auth.organization?.nome ?? 'questa organizzazione');

async function load() {
    tecnici.value = (await api.get('/tecnici', { params: { q: ricerca.value || undefined } })).data;
}

watch(ricerca, load);

onMounted(async () => {
    // L'elenco dei colleghi serve solo dentro il modulo, ma si chiede una volta
    // sola: sono pochi e non cambiano mentre si compila una scheda.
    colleghi.value = await api.get('/users').then((r) => (Array.isArray(r.data) ? r.data : [])).catch(() => []);
    await load();
});

function nuovo() { form.value = blank(); errore.value = ''; showModal.value = true; }

function modifica(t) {
    form.value = { ...blank(), ...t };
    errore.value = '';
    showModal.value = true;
}

/**
 * Scegliere un collega riempie i campi vuoti e tiene il legame.
 *
 * Riempie **solo quelli vuoti**: chi ha già scritto l'email di studio del
 * collega non se la vede sostituire da quella con cui accede al gestionale.
 */
function collega(id) {
    form.value.user_id = id ? Number(id) : null;

    const utente = colleghi.value.find((u) => String(u.id) === String(id));
    if (!utente) return;

    if (!form.value.nome && !form.value.cognome) {
        // L'utente ha un campo solo per il nome: la prima parola fa da nome e
        // il resto da cognome. È la divisione giusta quasi sempre, e quando non
        // lo è si corregge nei due campi qui sotto, che sono lì aperti.
        const parti = String(utente.name ?? '').trim().split(/\s+/).filter(Boolean);

        form.value.nome = parti.length > 1 ? parti[0] : '';
        form.value.cognome = parti.length > 1 ? parti.slice(1).join(' ') : (parti[0] ?? '');
    }

    if (!form.value.email) form.value.email = utente.email ?? '';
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
                    strutture, impianti, geologi, collaudi, pratiche. Anagrafica di
                    <strong>{{ organizzazione }}</strong>, e possono essere colleghi dello
                    studio o professionisti esterni.
                    <template v-if="!auth.isAdmin">
                        Qui vedi quelli che hai creato o che ti sono stati condivisi.
                    </template>
                </p>
            </div>
            <button class="btn" @click="nuovo">+ Nuovo tecnico</button>
        </div>

        <FiltriElenco
            v-model:q="ricerca"
            segnaposto="Cerca per nome, incarico, studio, comune…"
            :risultati="tecnici.length"
        />

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nominativo</th><th>Incarico</th><th>Studio</th><th>Contatti</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="t in tecnici" :key="t.id">
                        <td>
                            <span class="pallino" :style="{ background: t.colore }"></span>
                            <strong>{{ t.cognome }} {{ t.nome }}</strong>
                            <!-- Interno o esterno è la prima cosa che si vuole
                                 sapere di un tecnico: dice a chi si telefona e
                                 chi invece è già qui dentro. -->
                            <span v-if="t.user_id" class="pill" title="È anche un utente del gestionale">
                                interno
                            </span>
                            <div v-if="t.albo" class="muted">{{ t.albo }}</div>
                        </td>
                        <td data-label="Incarico" :class="{ vuota: !t.ruolo }">{{ t.ruolo || '—' }}</td>
                        <td data-label="Studio" :class="{ vuota: !t.studio }">{{ t.studio || '—' }}</td>
                        <td data-label="Contatti" class="muted">{{ t.email || t.telefono || '—' }}</td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="condividi = t">Condividi</button>
                            <button class="btn btn-light btn-sm" @click="modifica(t)">Modifica</button>
                            <button class="btn btn-light btn-sm" @click="archivia(t)">Archivia</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(t)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!tecnici.length"><td colspan="5" class="empty">Nessun tecnico corrisponde ai filtri.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica tecnico' : 'Nuovo tecnico' }}</h3>

                <div class="form-field">
                    <label>È un collega dello studio?</label>
                    <select :value="form.user_id ?? ''" @change="collega($event.target.value)">
                        <option value="">No, è un tecnico esterno</option>
                        <option v-for="u in colleghi" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>
                    <small class="muted">
                        Scegliendo un collega i campi qui sotto si riempiono con i suoi dati e
                        la scheda resta legata al suo accesso. I dati si possono comunque
                        correggere: quello che conta per i cantieri è quanto sta scritto qui.
                    </small>
                </div>

                <div class="form-row">
                    <div><label>Cognome *</label><input v-model="form.cognome" required /></div>
                    <div><label>Nome *</label><input v-model="form.nome" required /></div>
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
                <div class="form-row">
                    <div><label>Email</label><input v-model="form.email" type="email" /></div>
                    <div><label>PEC</label><input v-model="form.pec" type="email" /></div>
                </div>
                <div class="form-row">
                    <div><label>Telefono</label><input v-model="form.telefono" /></div>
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

        <ShareModal v-if="condividi" resource="tecnici" :id="condividi.id" with-capabilities
                    :title="`${condividi.cognome} ${condividi.nome}`" @close="condividi = null" />
    </div>
</template>

<style scoped>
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
</style>
