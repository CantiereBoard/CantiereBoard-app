<script setup>
/**
 * Come si entra: la password e la verifica in due passaggi.
 *
 * La verifica si accende in tre mosse, sulla stessa scheda: si inquadra il
 * codice QR con l'app (Aegis, FreeOTP, 2FAS…), si scrive il primo codice che
 * l'app mostra insieme alla password, si conservano i codici di riserva.
 * Il codice di prova non è una formalità: è la sola prova che il telefono ha
 * davvero il seme giusto, e senza si rischia di accendere una serratura di
 * cui nessuno ha la chiave.
 */
import { ref, onMounted } from 'vue';
import QrcodeVue from 'qrcode.vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';

const emit = defineEmits(['avviso']);
const auth = useAuthStore();

const stato = ref(null);          // { attiva, dal, codici_riserva_rimasti }
const preparazione = ref(null);   // { segreto, indirizzo } mentre la si accende
const codiciRiserva = ref(null);  // in chiaro, solo appena generati
const modulo = ref({ password: '', codice: '' });
const spegnendo = ref(false);
const rifacendoCodici = ref(false);
const errori = ref({});
const inLavoro = ref(false);

async function carica() {
    try {
        stato.value = (await api.get('/profilo/due-fattori')).data;
    } catch (e) {
        emit('avviso', { testo: 'Non riesco a leggere lo stato della verifica in due passaggi.', tipo: 'errore' });
    }
}

function azzeraModulo() {
    modulo.value = { password: '', codice: '' };
    errori.value = {};
}

function sbaglio(e, ripiego) {
    errori.value = e.response?.data?.errors ?? { generale: [e.response?.data?.message || ripiego] };
}

const primo = (campo) => errori.value[campo]?.[0] ?? '';

async function inizia() {
    inLavoro.value = true;
    azzeraModulo();
    try {
        preparazione.value = (await api.post('/profilo/due-fattori/prepara')).data;
    } catch (e) {
        sbaglio(e, 'Non riesco a preparare la verifica in due passaggi.');
    } finally {
        inLavoro.value = false;
    }
}

async function attiva() {
    inLavoro.value = true;
    errori.value = {};
    try {
        const { data } = await api.post('/profilo/due-fattori/attiva', modulo.value);
        codiciRiserva.value = data.codici_riserva;
        preparazione.value = null;
        azzeraModulo();
        if (auth.user) auth.user.due_fattori = true;
        await carica();
        emit('avviso', { testo: 'Verifica in due passaggi accesa. Le altre sessioni aperte sono state chiuse.', tipo: 'ok' });
    } catch (e) {
        sbaglio(e, 'Non riesco ad accendere la verifica in due passaggi.');
    } finally {
        inLavoro.value = false;
    }
}

async function disattiva() {
    inLavoro.value = true;
    errori.value = {};
    try {
        await api.post('/profilo/due-fattori/disattiva', modulo.value);
        spegnendo.value = false;
        codiciRiserva.value = null;
        azzeraModulo();
        if (auth.user) auth.user.due_fattori = false;
        await carica();
        emit('avviso', { testo: 'Verifica in due passaggi spenta: per entrare basta di nuovo la password.', tipo: 'ok' });
    } catch (e) {
        sbaglio(e, 'Non riesco a spegnere la verifica in due passaggi.');
    } finally {
        inLavoro.value = false;
    }
}

async function rifaiCodici() {
    inLavoro.value = true;
    errori.value = {};
    try {
        codiciRiserva.value = (await api.post('/profilo/due-fattori/codici-riserva', { password: modulo.value.password })).data.codici_riserva;
        rifacendoCodici.value = false;
        azzeraModulo();
        await carica();
    } catch (e) {
        sbaglio(e, 'Non riesco a rifare i codici di riserva.');
    } finally {
        inLavoro.value = false;
    }
}

function annulla() {
    preparazione.value = null;
    spegnendo.value = false;
    rifacendoCodici.value = false;
    azzeraModulo();
}

function scaricaCodici() {
    const testo = `Codici di riserva di ${auth.user?.email ?? ''}\nOgnuno vale una volta sola, al posto del codice dell'app.\n\n${codiciRiserva.value.join('\n')}\n`;
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([testo], { type: 'text/plain' }));
    a.download = 'codici-di-riserva.txt';
    a.click();
    URL.revokeObjectURL(a.href);
}

const formatData = (iso) => (iso ? new Date(iso).toLocaleDateString('it-IT', { day: 'numeric', month: 'long', year: 'numeric' }) : '');

onMounted(carica);
</script>

<template>
    <div id="accesso" class="card" style="max-width:680px;">
        <h2 style="margin-top:0;">Accesso</h2>

        <p style="margin-top:0;">
            <router-link :to="{ name: 'cambia-password' }">Cambia la password</router-link>
        </p>

        <h3>Verifica in due passaggi</h3>
        <p class="muted" style="margin-top:0;">
            Oltre alla password, all'accesso si scrive un codice di sei cifre che un'app sul telefono rifà ogni
            trenta secondi. Chi scopre la tua password, senza il telefono, resta fuori. Va bene qualunque app di
            autenticazione: consigliamo <strong>Aegis</strong> (Android, libera e senza pubblicità, anche da
            F-Droid); su iPhone <strong>2FAS</strong> o <strong>FreeOTP</strong>.
        </p>

        <div v-if="!stato" class="muted">Caricamento…</div>

        <!-- I codici di riserva appena fatti: si vedono una volta sola. -->
        <div v-if="codiciRiserva" class="riserva">
            <strong>I tuoi codici di riserva</strong>
            <p class="muted">
                Se perdi il telefono, ognuno di questi vale una volta al posto del codice dell'app. Conservali
                fuori dal telefono (stampati, o nel gestore delle password): non li vedrai più.
            </p>
            <ul class="codici"><li v-for="c in codiciRiserva" :key="c"><code>{{ c }}</code></li></ul>
            <div class="azioni">
                <button type="button" class="btn btn-light btn-sm" @click="scaricaCodici">Scarica come file</button>
                <button type="button" class="btn btn-sm" @click="codiciRiserva = null">Li ho messi da parte</button>
            </div>
        </div>

        <template v-if="stato && !stato.attiva">
            <p v-if="!preparazione">
                <button type="button" class="btn" :disabled="inLavoro" @click="inizia">Accendi la verifica in due passaggi</button>
            </p>

            <form v-else class="passi" @submit.prevent="attiva">
                <p><strong>1.</strong> Nell'app, aggiungi un account e inquadra questo codice.</p>
                <div class="qr"><QrcodeVue :value="preparazione.indirizzo" :size="200" level="M" /></div>
                <p class="muted">
                    Stai usando il telefono stesso? Scegli l'inserimento a mano e scrivi questa chiave:
                    <code class="chiave">{{ preparazione.segreto }}</code>
                </p>

                <p><strong>2.</strong> Scrivi il codice che l'app mostra adesso, e la tua password.</p>
                <div class="form-field">
                    <label>Codice dell'app *</label>
                    <input v-model="modulo.codice" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required />
                    <p v-if="primo('codice')" class="error">{{ primo('codice') }}</p>
                </div>
                <div class="form-field">
                    <label>Password *</label>
                    <input v-model="modulo.password" type="password" autocomplete="current-password" required />
                    <p v-if="primo('password')" class="error">{{ primo('password') }}</p>
                </div>
                <p v-if="primo('generale')" class="error">{{ primo('generale') }}</p>
                <div class="azioni">
                    <button class="btn" :disabled="inLavoro">{{ inLavoro ? 'Controllo…' : 'Accendi' }}</button>
                    <button type="button" class="btn btn-light" @click="annulla">Annulla</button>
                </div>
            </form>
            <p v-if="!preparazione && primo('generale')" class="error">{{ primo('generale') }}</p>
        </template>

        <template v-if="stato?.attiva">
            <p>
                <span class="acceso">Accesa</span> dal {{ formatData(stato.dal) }}.
                Codici di riserva ancora validi: <strong>{{ stato.codici_riserva_rimasti }}</strong>
                <span v-if="stato.codici_riserva_rimasti <= 2" class="error"> — è il momento di rifarli.</span>
            </p>

            <div v-if="!spegnendo && !rifacendoCodici" class="azioni">
                <button type="button" class="btn btn-light btn-sm" @click="rifacendoCodici = true">Rifai i codici di riserva</button>
                <button type="button" class="btn btn-danger btn-sm" @click="spegnendo = true">Spegni</button>
            </div>

            <form v-if="rifacendoCodici" class="passi" @submit.prevent="rifaiCodici">
                <p class="muted">I codici di adesso smettono di valere.</p>
                <div class="form-field">
                    <label>Password *</label>
                    <input v-model="modulo.password" type="password" autocomplete="current-password" required />
                    <p v-if="primo('password')" class="error">{{ primo('password') }}</p>
                </div>
                <p v-if="primo('generale')" class="error">{{ primo('generale') }}</p>
                <div class="azioni">
                    <button class="btn" :disabled="inLavoro">Rifai i codici</button>
                    <button type="button" class="btn btn-light" @click="annulla">Annulla</button>
                </div>
            </form>

            <form v-if="spegnendo" class="passi" @submit.prevent="disattiva">
                <p class="muted">Per spegnerla servono la password e un codice dell'app (o uno di riserva).</p>
                <div class="form-field">
                    <label>Codice *</label>
                    <input v-model="modulo.codice" type="text" autocomplete="one-time-code" maxlength="32" required />
                    <p v-if="primo('codice')" class="error">{{ primo('codice') }}</p>
                </div>
                <div class="form-field">
                    <label>Password *</label>
                    <input v-model="modulo.password" type="password" autocomplete="current-password" required />
                    <p v-if="primo('password')" class="error">{{ primo('password') }}</p>
                </div>
                <p v-if="primo('generale')" class="error">{{ primo('generale') }}</p>
                <div class="azioni">
                    <button class="btn btn-danger" :disabled="inLavoro">Spegni</button>
                    <button type="button" class="btn btn-light" @click="annulla">Annulla</button>
                </div>
            </form>
        </template>
    </div>
</template>

<style scoped>
.passi { display: flex; flex-direction: column; gap: 6px; }
.passi p { margin: 4px 0; }
.qr { background: #fff; padding: 10px; align-self: flex-start; border: 1px solid var(--border); border-radius: 8px; }
.chiave { display: inline-block; font-size: .95rem; letter-spacing: .04em; word-break: break-all; }
.azioni { display: flex; gap: 8px; flex-wrap: wrap; }
.acceso { display: inline-block; padding: 1px 8px; border-radius: 999px; background: #e3f4e8; color: #1f6b3a; font-weight: 600; }
.riserva { border: 1px solid #e8d48a; background: #fff9e3; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; }
.riserva p { margin: 4px 0 8px; }
.codici { list-style: none; padding: 0; margin: 0 0 10px; display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 4px; }
.codici code { font-size: .95rem; }
</style>
