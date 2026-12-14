<script setup>
/**
 * Le impostazioni delle «mie cose da fare»: i collegamenti a Nextcloud o a un
 * altro server CalDAV, e per ognuno gli elenchi di attività trovati.
 *
 * Si collega con indirizzo, utente e password: il server cerca subito gli
 * elenchi, e se non li trova non salva niente. La password non torna mai al
 * browser — si può solo sostituire. Su Nextcloud si consiglia una password per
 * applicazione: si revoca da sola, e funziona anche con la verifica in due
 * passaggi.
 */
import { ref, onMounted } from 'vue';
import api from '../lib/api';

const emit = defineEmits(['avviso']);

const collegamenti = ref([]);
const nuovo = ref({ nome: '', url: '', utente: '', password: '' });
const aggiungendo = ref(false);
const errore = ref('');
const inLavoro = ref(null);
const modificaAccesso = ref({});   // id → { url, utente, password } in scrittura

function messaggio(e, ripiego) {
    const errs = e.response?.data?.errors;

    return errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || ripiego);
}

async function carica() {
    try {
        collegamenti.value = (await api.get('/profilo/da-fare/collegamenti')).data;
    } catch (e) {
        emit('avviso', { testo: 'Non riesco a leggere i collegamenti delle cose da fare.', tipo: 'errore' });
    }
}

function sostituisci(c, data) {
    collegamenti.value = collegamenti.value.map((x) => (x.id === c.id ? data : x));
}

async function aggiungi() {
    aggiungendo.value = true;
    errore.value = '';

    try {
        const { data } = await api.post('/profilo/da-fare/collegamenti', nuovo.value);
        collegamenti.value = [...collegamenti.value, data].sort((a, b) => a.nome.localeCompare(b.nome));
        nuovo.value = { nome: '', url: '', utente: '', password: '' };
        const quante = data.liste.length;
        emit('avviso', { testo: `Collegato «${data.nome}»: ${quante === 1 ? 'un elenco trovato' : `${quante} elenchi trovati`}.`, tipo: 'ok' });
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a collegarmi.');
    } finally {
        aggiungendo.value = false;
    }
}

async function salvaAccesso(c) {
    inLavoro.value = c.id;
    const campi = { ...modificaAccesso.value[c.id] };
    if (!campi.password) delete campi.password;

    try {
        const { data } = await api.put(`/profilo/da-fare/collegamenti/${c.id}`, campi);
        sostituisci(c, data);
        delete modificaAccesso.value[c.id];
        emit('avviso', { testo: 'Collegamento aggiornato.', tipo: 'ok' });
    } catch (e) {
        emit('avviso', { testo: messaggio(e, 'Modifica non salvata.'), tipo: 'errore' });
    } finally {
        inLavoro.value = null;
    }
}

async function ricerca(c) {
    inLavoro.value = c.id;

    try {
        const { data } = await api.post(`/profilo/da-fare/collegamenti/${c.id}/aggiorna`);
        sostituisci(c, data);
        emit('avviso', { testo: `Elenchi di «${c.nome}» ricercati.`, tipo: 'ok' });
    } catch (e) {
        emit('avviso', { testo: messaggio(e, 'Non riesco a raggiungere il server.'), tipo: 'errore' });
        await carica();
    } finally {
        inLavoro.value = null;
    }
}

async function elimina(c) {
    if (!confirm(`Scollegare «${c.nome}»? I suoi elenchi spariscono da qui; sul server non cambia niente.`)) return;

    try {
        await api.delete(`/profilo/da-fare/collegamenti/${c.id}`);
        collegamenti.value = collegamenti.value.filter((x) => x.id !== c.id);
    } catch (e) {
        emit('avviso', { testo: messaggio(e, 'Non riesco a scollegare.'), tipo: 'errore' });
    }
}

async function modificaLista(lista, campi) {
    try {
        const { data } = await api.put(`/profilo/da-fare/liste/${lista.id}`, campi);
        Object.assign(lista, data);
    } catch (e) {
        emit('avviso', { testo: messaggio(e, 'Modifica non salvata.'), tipo: 'errore' });
    }
}

function quando(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : null;
}

onMounted(carica);
</script>

<template>
    <div id="cose-personali" class="card" style="max-width:680px;">
        <h2 style="margin-top:0;">Le mie cose da fare</h2>

        <h3>Nextcloud e altri server CalDAV</h3>
        <p class="muted" style="margin-top:0;">
            Gli elenchi dell'app <em>Attività</em> di Nextcloud compaiono accanto alle tue cose da fare, e
            spuntarli qui li spunta anche là. Va bene qualunque server CalDAV: ownCloud, Radicale, Baïkal,
            SOGo, mailbox.org… Scrivi l'indirizzo del server (per Nextcloud basta
            <em>https://cloud.tuodominio.it</em>), il tuo utente e una <strong>password per applicazione</strong>:
            in Nextcloud <em>Impostazioni personali → Sicurezza → Crea nuova password per applicazione</em>.
            Si può revocare in ogni momento senza toccare la password vera. Il server deve essere raggiungibile
            da Internet.
        </p>

        <ul v-if="collegamenti.length" class="collegamenti">
            <li v-for="c in collegamenti" :key="c.id">
                <div class="riga">
                    <div class="nome">
                        <strong>{{ c.nome }}</strong>
                        <small class="muted">{{ c.utente }} su {{ c.host }}</small>
                    </div>
                    <button type="button" class="btn btn-sm btn-light" :disabled="inLavoro === c.id" @click="ricerca(c)"
                            title="Cerca di nuovo gli elenchi, per quelli creati dopo">
                        {{ inLavoro === c.id ? 'Cerco…' : 'Ricerca elenchi' }}
                    </button>
                    <button type="button" class="btn btn-sm btn-light" title="Scollega" @click="elimina(c)">✕</button>
                </div>
                <p v-if="c.errore" class="errore">⚠ {{ c.errore }}</p>
                <p v-else-if="c.letto_il" class="muted letto">Elenchi cercati il {{ quando(c.letto_il) }}</p>

                <ul class="liste">
                    <li v-for="l in c.liste" :key="l.id" :class="{ spento: !l.attiva }">
                        <input type="color" :value="l.colore || '#0082c9'" title="Colore"
                               @change="modificaLista(l, { colore: $event.target.value })" />
                        <span class="nome-lista">{{ l.nome }}</span>
                        <label class="attivo">
                            <input type="checkbox" :checked="l.attiva" @change="modificaLista(l, { attiva: $event.target.checked })" />
                            si vede
                        </label>
                    </li>
                </ul>

                <div v-if="modificaAccesso[c.id]" class="accesso">
                    <input v-model="modificaAccesso[c.id].url" type="text" placeholder="Indirizzo del server" />
                    <input v-model="modificaAccesso[c.id].utente" type="text" placeholder="Utente" autocomplete="off" />
                    <input v-model="modificaAccesso[c.id].password" type="password" placeholder="Password nuova (vuota: la stessa)" autocomplete="new-password" />
                    <div class="azioni">
                        <button type="button" class="btn btn-sm" :disabled="inLavoro === c.id" @click="salvaAccesso(c)">Salva e ricollega</button>
                        <button type="button" class="btn btn-sm btn-light" @click="delete modificaAccesso[c.id]">Annulla</button>
                    </div>
                </div>
                <button v-else type="button" class="link"
                        @click="modificaAccesso[c.id] = { url: c.url, utente: c.utente, password: '' }">
                    Cambia indirizzo o password
                </button>
            </li>
        </ul>

        <form class="nuovo" @submit.prevent="aggiungi">
            <div class="form-field">
                <label>Indirizzo del server</label>
                <input v-model="nuovo.url" required type="text" placeholder="https://cloud.tuodominio.it" />
            </div>
            <div class="form-field">
                <label>Nome <small class="muted">(facoltativo)</small></label>
                <input v-model="nuovo.nome" maxlength="100" placeholder="Nextcloud" />
            </div>
            <div class="form-field">
                <label>Utente</label>
                <input v-model="nuovo.utente" required autocomplete="off" />
            </div>
            <div class="form-field">
                <label>Password per applicazione</label>
                <input v-model="nuovo.password" required type="password" autocomplete="new-password" />
            </div>
            <p v-if="errore" class="errore">{{ errore }}</p>
            <button class="btn" :disabled="aggiungendo">{{ aggiungendo ? 'Cerco gli elenchi…' : 'Collega' }}</button>
        </form>
    </div>
</template>

<style scoped>
h3 { font-size: 1rem; margin: 18px 0 6px; }

.collegamenti { list-style: none; padding: 0; margin: 0 0 14px; display: grid; gap: 8px; }
.collegamenti > li { border: 1px solid var(--border); border-radius: 8px; padding: 8px 10px; }
.riga { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.nome { display: flex; flex-direction: column; flex: 1; min-width: 140px; }
.errore { color: var(--rosso); font-size: .88rem; margin: 6px 0 0; }
.letto { font-size: .8rem; margin: 4px 0 0; }

.liste { list-style: none; padding: 0; margin: 8px 0 0; display: grid; gap: 4px; }
.liste li { display: flex; align-items: center; gap: 8px; }
.liste li.spento .nome-lista { opacity: .55; }
.liste input[type="color"] { width: 26px; height: 22px; padding: 0; border: 0; background: none; cursor: pointer; }
.nome-lista { flex: 1; }
.attivo { display: flex; align-items: center; gap: 5px; font-weight: 400; font-size: .85rem; white-space: nowrap; }
.attivo input { width: auto; margin: 0; }

.accesso { display: grid; gap: 6px; margin-top: 8px; }
.accesso .azioni { display: flex; gap: 6px; }
.link { background: none; border: 0; padding: 0; margin-top: 6px; color: var(--primary); font-size: .82rem; cursor: pointer; text-decoration: underline; }

.nuovo { display: grid; grid-template-columns: 1fr 1fr; gap: 0 12px; align-items: end; border-top: 1px solid var(--border); padding-top: 12px; }
.nuovo .errore, .nuovo .btn { grid-column: 1 / -1; justify-self: start; }

@media (max-width: 560px) {
    .nuovo { grid-template-columns: 1fr; }
}
</style>
