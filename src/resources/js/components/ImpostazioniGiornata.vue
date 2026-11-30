<script setup>
/**
 * Le impostazioni della «mia giornata»: le ore del foglio e i calendari
 * personali a cui iscriversi.
 *
 * Le ore si salvano alla scelta, come la pagina iniziale. I calendari si
 * aggiungono con l'indirizzo iCal **privato** del servizio: il server lo legge
 * subito per controllarlo, lo tiene cifrato, e al browser rimanda solo l'host —
 * l'indirizzo intero non si rilegge più, si può solo sostituire.
 */
import { ref, onMounted } from 'vue';
import api from '../lib/api';

const emit = defineEmits(['avviso']);

const ORE = Array.from({ length: 25 }, (_, i) => i);
const COLORI = ['#7c4dbd', '#1f77b4', '#2ca02c', '#d62728', '#e8870b', '#17becf', '#8c564b', '#e377c2'];

const inizio = ref(8);
const fine = ref(19);
const salvandoOre = ref(false);

const calendari = ref([]);
const nuovo = ref({ nome: '', url: '', colore: COLORI[0] });
const aggiungendo = ref(false);
const errore = ref('');
const inLavoro = ref(null);
const sostituisci = ref({});   // id → nuovo indirizzo in scrittura

function etichettaOra(o) {
    return `${String(o).padStart(2, '0')}:00`;
}

async function carica() {
    try {
        const [{ data: preferenze }, { data: elenco }] = await Promise.all([
            api.get('/profilo/preferenze'),
            api.get('/profilo/giornata/calendari'),
        ]);
        inizio.value = Number.isInteger(preferenze.giornata_inizio) ? preferenze.giornata_inizio : 8;
        fine.value = Number.isInteger(preferenze.giornata_fine) ? preferenze.giornata_fine : 19;
        calendari.value = elenco;
    } catch (e) {
        emit('avviso', { testo: 'Non riesco a leggere le impostazioni della giornata.', tipo: 'errore' });
    }
}

async function salvaOre() {
    if (fine.value <= inizio.value) {
        emit('avviso', { testo: 'La giornata deve finire dopo che è cominciata.', tipo: 'errore' });
        return;
    }

    salvandoOre.value = true;

    try {
        await api.put('/profilo/preferenze', { giornata_inizio: inizio.value, giornata_fine: fine.value });
        emit('avviso', { testo: 'Ore della giornata salvate.', tipo: 'ok' });
    } catch (e) {
        emit('avviso', { testo: e.response?.data?.message || 'Non riesco a salvare le ore.', tipo: 'errore' });
    } finally {
        salvandoOre.value = false;
    }
}

function messaggio(e, ripiego) {
    const errs = e.response?.data?.errors;

    return errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || ripiego);
}

async function aggiungi() {
    aggiungendo.value = true;
    errore.value = '';

    try {
        const { data } = await api.post('/profilo/giornata/calendari', nuovo.value);
        calendari.value = [...calendari.value, data].sort((a, b) => a.nome.localeCompare(b.nome));
        nuovo.value = { nome: '', url: '', colore: COLORI[calendari.value.length % COLORI.length] };
        emit('avviso', { testo: `Calendario «${data.nome}» aggiunto.`, tipo: 'ok' });
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco ad aggiungere il calendario.');
    } finally {
        aggiungendo.value = false;
    }
}

async function modifica(c, campi) {
    inLavoro.value = c.id;

    try {
        const { data } = await api.put(`/profilo/giornata/calendari/${c.id}`, campi);
        Object.assign(c, data);
        return true;
    } catch (e) {
        emit('avviso', { testo: messaggio(e, 'Modifica non salvata.'), tipo: 'errore' });
        return false;
    } finally {
        inLavoro.value = null;
    }
}

async function sostituisciIndirizzo(c) {
    if (await modifica(c, { url: sostituisci.value[c.id] })) {
        delete sostituisci.value[c.id];
        emit('avviso', { testo: 'Indirizzo sostituito.', tipo: 'ok' });
    }
}

async function aggiorna(c) {
    inLavoro.value = c.id;

    try {
        const { data } = await api.post(`/profilo/giornata/calendari/${c.id}/aggiorna`);
        Object.assign(c, data);
        emit('avviso', data.errore
            ? { testo: data.errore, tipo: 'errore' }
            : { testo: `«${c.nome}» riletto.`, tipo: 'ok' });
    } catch (e) {
        emit('avviso', { testo: messaggio(e, 'Non riesco a rileggere il calendario.'), tipo: 'errore' });
    } finally {
        inLavoro.value = null;
    }
}

async function elimina(c) {
    if (!confirm(`Togliere il calendario «${c.nome}»? I suoi eventi spariscono dal foglio della giornata; il calendario vero non cambia.`)) return;

    try {
        await api.delete(`/profilo/giornata/calendari/${c.id}`);
        calendari.value = calendari.value.filter((x) => x.id !== c.id);
    } catch (e) {
        emit('avviso', { testo: messaggio(e, 'Non riesco a togliere il calendario.'), tipo: 'errore' });
    }
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : null;
}

onMounted(carica);
</script>

<template>
    <div class="card" style="max-width:680px;">
        <h2 style="margin-top:0;">La mia giornata</h2>

        <h3>Ore del foglio</h3>
        <p class="muted" style="margin-top:0;">
            Da che ora a che ora si vede l'agenda della giornata. Gli impegni fuori da queste ore
            restano salvati, e il foglio si allarga per mostrarli.
        </p>
        <div class="ore">
            <label>Dalle
                <select v-model.number="inizio" :disabled="salvandoOre" @change="salvaOre">
                    <option v-for="o in ORE.slice(0, 24)" :key="o" :value="o">{{ etichettaOra(o) }}</option>
                </select>
            </label>
            <label>alle
                <select v-model.number="fine" :disabled="salvandoOre" @change="salvaOre">
                    <option v-for="o in ORE.slice(1)" :key="o" :value="o" :disabled="o <= inizio">{{ etichettaOra(o) }}</option>
                </select>
            </label>
        </div>

        <h3>Calendari personali</h3>
        <p class="muted" style="margin-top:0;">
            I loro eventi si vedono in trasparenza sotto gli impegni, per sapere cosa si sovrappone.
            Serve l'indirizzo <strong>iCal privato</strong>: in Google Calendar è in
            <em>Impostazioni del calendario → Integra calendario → Indirizzo segreto in formato iCal</em>;
            in Outlook in <em>Calendari condivisi → Pubblica un calendario → ICS</em>; in iCloud
            condividendo il calendario come pubblico; in Nextcloud <em>⋯ accanto al calendario → Condividi →
            Condividi link (+)</em>, poi <em>⋯ accanto al link → Copia link di sottoscrizione</em> (non
            l'indirizzo CalDAV, che chiede la password). Si legge soltanto, e si rilegge ogni quarto d'ora.
        </p>

        <ul v-if="calendari.length" class="calendari">
            <li v-for="c in calendari" :key="c.id" :class="{ spento: !c.attivo }">
                <div class="riga">
                    <input type="color" :value="c.colore" title="Colore" :disabled="inLavoro === c.id"
                           @change="modifica(c, { colore: $event.target.value })" />
                    <div class="nome">
                        <strong>{{ c.nome }}</strong>
                        <small class="muted">{{ c.host }}</small>
                    </div>
                    <label class="attivo" :title="c.attivo ? 'Nascondi dal foglio' : 'Mostra sul foglio'">
                        <input type="checkbox" :checked="c.attivo" :disabled="inLavoro === c.id"
                               @change="modifica(c, { attivo: $event.target.checked })" />
                        sul foglio
                    </label>
                    <button type="button" class="btn btn-sm btn-light" :disabled="inLavoro === c.id" @click="aggiorna(c)">
                        Rileggi
                    </button>
                    <button type="button" class="btn btn-sm btn-light" title="Togli il calendario" @click="elimina(c)">✕</button>
                </div>
                <p v-if="c.errore" class="errore">⚠ {{ c.errore }}</p>
                <p v-else-if="c.letto_il" class="muted letto">Letto l'ultima volta il {{ quando(c.letto_il) }}</p>

                <div v-if="sostituisci[c.id] !== undefined" class="sostituisci">
                    <input v-model="sostituisci[c.id]" type="url" placeholder="Il nuovo indirizzo iCal" />
                    <button type="button" class="btn btn-sm" :disabled="!sostituisci[c.id] || inLavoro === c.id"
                            @click="sostituisciIndirizzo(c)">Sostituisci</button>
                    <button type="button" class="btn btn-sm btn-light" @click="delete sostituisci[c.id]">Annulla</button>
                </div>
                <button v-else type="button" class="link" @click="sostituisci[c.id] = ''">Cambia indirizzo</button>
            </li>
        </ul>

        <form class="nuovo" @submit.prevent="aggiungi">
            <div class="form-field">
                <label>Nome</label>
                <input v-model="nuovo.nome" required maxlength="100" placeholder="Personale, Famiglia, Studio…" />
            </div>
            <div class="form-field">
                <label>Indirizzo iCal</label>
                <input v-model="nuovo.url" required type="text" placeholder="https://calendar.google.com/calendar/ical/…/basic.ics" />
            </div>
            <div class="form-field colore">
                <label>Colore</label>
                <input v-model="nuovo.colore" type="color" />
            </div>
            <p v-if="errore" class="errore">{{ errore }}</p>
            <button class="btn" :disabled="aggiungendo">{{ aggiungendo ? 'Lo sto leggendo…' : 'Iscriviti al calendario' }}</button>
        </form>
    </div>
</template>

<style scoped>
h3 { font-size: 1rem; margin: 18px 0 6px; }
.ore { display: flex; gap: 16px; align-items: center; flex-wrap: wrap; }
.ore label { display: flex; gap: 8px; align-items: center; font-weight: 400; }
.ore select { width: auto; }

.calendari { list-style: none; padding: 0; margin: 0 0 14px; display: grid; gap: 8px; }
.calendari li { border: 1px solid var(--border); border-radius: 8px; padding: 8px 10px; }
.calendari li.spento { opacity: .6; }
.riga { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.riga input[type="color"] { width: 32px; height: 28px; padding: 0; border: 0; background: none; cursor: pointer; }
.nome { display: flex; flex-direction: column; flex: 1; min-width: 140px; }
.attivo { display: flex; align-items: center; gap: 5px; font-weight: 400; font-size: .88rem; white-space: nowrap; }
.attivo input { width: auto; margin: 0; }
.errore { color: var(--rosso); font-size: .88rem; margin: 6px 0 0; }
.letto { font-size: .8rem; margin: 4px 0 0; }
.sostituisci { display: flex; gap: 6px; margin-top: 6px; }
.sostituisci input { flex: 1; }
.link { background: none; border: 0; padding: 0; margin-top: 4px; color: var(--primary); font-size: .82rem; cursor: pointer; text-decoration: underline; }

.nuovo { display: grid; grid-template-columns: 1fr 2fr auto; gap: 0 12px; align-items: end; border-top: 1px solid var(--border); padding-top: 12px; }
.nuovo .colore input { width: 44px; height: 36px; padding: 0; border: 0; background: none; }
.nuovo .errore, .nuovo .btn { grid-column: 1 / -1; justify-self: start; }

@media (max-width: 560px) {
    .nuovo { grid-template-columns: 1fr; }
}
</style>
