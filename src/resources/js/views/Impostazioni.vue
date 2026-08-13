<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();

const stato = ref(null);          // ciò che è salvato sul server
const form = ref({ ntfy_url: '', ntfy_username: '', ntfy_password: '' });
const cambiaSegreto = ref(false); // il segreto si sostituisce, non si rilegge
const salvando = ref(false);
const provando = ref(false);
const errore = ref('');
const esito = ref(null);

const ETICHETTE_MODALITA = {
    nessuno: 'Nessun canale configurato',
    pubblico: 'Topic pubblico, senza autenticazione',
    'utente-password': 'Topic protetto con utente e password',
    token: 'Topic protetto con access token',
};

const modalita = computed(() => ETICHETTE_MODALITA[stato.value?.modalita] ?? '');
const configurato = computed(() => !!stato.value?.ntfy_url);

/**
 * Se il campo del segreto è in mano all'utente: quando non ce n'è uno salvato,
 * oppure quando ha chiesto di sostituirlo.
 *
 * Una sola condizione per mostrare il campo e per inviarlo. Tenerle separate è
 * già costato un bug: il campo si vedeva alla prima configurazione ma non
 * veniva spedito, perché la spedizione guardava solo "Sostituisci" — un
 * pulsante che compare unicamente quando un segreto esiste già. Risultato: il
 * primo token non si poteva salvare.
 */
const segretoModificabile = computed(() => !stato.value?.ha_password || cambiaSegreto.value);

async function carica() {
    const { data } = await api.get('/profilo/ntfy');
    stato.value = data;
    form.value = {
        ntfy_url: data.ntfy_url ?? '',
        ntfy_username: data.ntfy_username ?? '',
        ntfy_password: '',
    };
    cambiaSegreto.value = false;
}
onMounted(carica);

async function salva() {
    salvando.value = true;
    errore.value = '';
    esito.value = null;

    try {
        const payload = {
            ntfy_url: form.value.ntfy_url,
            ntfy_username: form.value.ntfy_username,
        };

        // Il campo password si invia solo quando l'utente lo ha davanti:
        // ometterlo dice al backend di lasciare invariato il segreto salvato,
        // così si può correggere l'URL senza reinserire un token illeggibile.
        if (segretoModificabile.value) {
            payload.ntfy_password = form.value.ntfy_password;
        }

        const { data } = await api.put('/profilo/ntfy', payload);
        stato.value = data;
        form.value.ntfy_password = '';
        cambiaSegreto.value = false;
        esito.value = { ok: true, messaggio: 'Impostazioni salvate.' };
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : (e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvando.value = false;
    }
}

async function prova() {
    provando.value = true;
    errore.value = '';
    esito.value = null;

    try {
        const { data } = await api.post('/profilo/ntfy/prova');
        esito.value = { ok: true, messaggio: data.messaggio };
    } catch (e) {
        esito.value = { ok: false, messaggio: e.response?.data?.messaggio || 'Invio non riuscito.' };
    } finally {
        provando.value = false;
    }
}

async function rimuovi() {
    if (!confirm('Rimuovere il canale ntfy? Non riceverai più notifiche push.')) return;

    await api.put('/profilo/ntfy', { ntfy_url: '', ntfy_username: '', ntfy_password: '' });
    await carica();
    esito.value = { ok: true, messaggio: 'Canale rimosso.' };
}
</script>

<template>
    <div>
        <h1>Impostazioni</h1>
        <p class="subtitle" style="margin-top:0;">
            {{ auth.user?.name }} · {{ auth.roleLabel }}<template v-if="auth.organization"> · {{ auth.organization.nome }}</template>
        </p>

        <div class="card" style="max-width:640px;">
            <h2 style="margin-top:0;">Notifiche push (ntfy)</h2>
            <p class="muted" style="margin-top:0;">
                <a href="https://ntfy.sh" target="_blank" rel="noopener">ntfy</a> recapita le
                notifiche sul telefono senza registrazioni. Installa l'app, iscriviti a un
                topic e incolla qui il suo indirizzo: ogni promemoria che ricevi
                nell'applicazione arriverà anche lì.
            </p>

            <form @submit.prevent="salva">
                <div class="form-field">
                    <label>Indirizzo del topic</label>
                    <input v-model="form.ntfy_url" type="url" placeholder="https://ntfy.sh/mio-topic-cantieri" />
                    <small class="muted">
                        Funziona con ntfy.sh e con qualunque istanza tua. Lascia vuoto per
                        non ricevere notifiche push.
                    </small>
                </div>

                <fieldset class="protezione">
                    <legend>Se il topic è protetto</legend>
                    <p class="muted" style="margin-top:0;">
                        Un topic pubblico non richiede nulla. Per uno protetto hai due modi:
                        compila <strong>utente e password</strong> del tuo account ntfy,
                        oppure lascia vuoto l'utente e incolla un
                        <strong>access token</strong> nel campo sotto.
                    </p>

                    <div class="form-field">
                        <label>Utente <span class="muted">(vuoto se usi un token)</span></label>
                        <input v-model="form.ntfy_username" autocomplete="off" />
                    </div>

                    <div class="form-field">
                        <label>Password o access token</label>

                        <template v-if="!segretoModificabile">
                            <div class="segreto-salvato">
                                <span class="badge badge-verde">Salvato</span>
                                <button type="button" class="btn btn-light btn-sm" @click="cambiaSegreto = true">
                                    Sostituisci
                                </button>
                            </div>
                            <small class="muted">
                                Il segreto non viene mai rimandato al browser: puoi solo
                                sostituirlo.
                            </small>
                        </template>

                        <template v-else>
                            <input v-model="form.ntfy_password" type="password" autocomplete="new-password"
                                   placeholder="password oppure tk_..." />
                            <small v-if="stato?.ha_password" class="muted">
                                Lascia vuoto e salva per cancellare il segreto e tornare a un
                                topic pubblico.
                            </small>
                        </template>
                    </div>
                </fieldset>

                <p v-if="configurato" class="muted" style="margin:0 0 12px;">
                    Modalità in uso: <strong>{{ modalita }}</strong>
                </p>

                <p v-if="errore" class="error">{{ errore }}</p>
                <p v-if="esito" :class="esito.ok ? 'esito-ok' : 'error'">{{ esito.messaggio }}</p>

                <div style="display:flex; gap:10px; flex-wrap:wrap;">
                    <button class="btn" :disabled="salvando">
                        {{ salvando ? 'Salvataggio…' : 'Salva' }}
                    </button>
                    <button type="button" class="btn btn-light" :disabled="!configurato || provando" @click="prova">
                        {{ provando ? 'Invio…' : 'Invia notifica di prova' }}
                    </button>
                    <button type="button" class="btn btn-danger" v-if="configurato" @click="rimuovi">
                        Rimuovi canale
                    </button>
                </div>

                <p class="muted" style="margin-bottom:0; font-size:.85rem;">
                    La prova è l'unico modo per sapere davvero se le credenziali funzionano:
                    un topic protetto accetta la configurazione e fallisce solo al primo
                    invio reale.
                </p>
            </form>
        </div>
    </div>
</template>

<style scoped>
.protezione {
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 14px 16px 4px;
    margin: 4px 0 16px;
}

.protezione legend {
    padding: 0 6px;
    font-size: .82rem;
    font-weight: 600;
    color: #5d6873;
}

.segreto-salvato {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 0;
}

.esito-ok {
    color: var(--verde);
    font-weight: 600;
}
</style>
