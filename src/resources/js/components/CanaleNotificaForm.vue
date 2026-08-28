<script setup>
import { ref, computed, watch } from 'vue';
import api from '../lib/api';
import { iscrivi, supportato } from '../lib/push';

/**
 * Il modulo di un canale di notifica, **disegnato dallo schema** che manda il
 * server.
 *
 * Questo componente non sa cosa sia un topic ntfy né un bot Telegram: riceve
 * l'elenco dei campi e li mette in pagina. È il motivo per cui aggiungere un
 * canale nuovo non richiede di toccare il frontend.
 *
 * L'unica eccezione è il canale che si configura **dal dispositivo** invece che
 * da un modulo: le push del browser non hanno niente da digitare, l'iscrizione
 * la produce il browser dopo aver chiesto il permesso. Lo schema lo dichiara
 * (`modo: 'dispositivo'`) e qui compare un pulsante al posto dei campi.
 */
const props = defineProps({
    // Lo schema del tipo: { chiave, nome, presentazione, campi[] }
    tipo: { type: Object, required: true },
    // Il canale da modificare, oppure null se se ne sta creando uno.
    canale: { type: Object, default: null },
});

const emit = defineEmits(['salvato', 'annulla']);

const valori = ref({});
const etichetta = ref('');
// Per i segreti già salvati: l'utente ha chiesto di sostituirli.
const sostituisci = ref({});
const errori = ref({});
const erroreGenerale = ref('');
const salvando = ref(false);

/** Si configura chiedendo l'iscrizione al browser, non compilando campi. */
const daDispositivo = computed(() => props.tipo.modo === 'dispositivo');
const pushSupportato = supportato();

function inizializza() {
    valori.value = {};
    sostituisci.value = {};
    errori.value = {};
    erroreGenerale.value = '';
    etichetta.value = props.canale?.etichetta ?? '';

    for (const campo of props.tipo.campi) {
        // I segreti non tornano mai dal server: il campo parte sempre vuoto.
        valori.value[campo.chiave] = props.canale?.configurazione?.[campo.chiave] ?? '';
    }
}
watch(() => [props.tipo, props.canale], inizializza, { immediate: true });

/**
 * Se il campo è in mano all'utente in questo momento.
 *
 * **Una sola condizione** decide se mostrarlo e se spedirlo. Tenerle separate
 * è già costato un bug: il campo del segreto si vedeva alla prima
 * configurazione ma la spedizione guardava solo il pulsante "Sostituisci",
 * che compare unicamente quando un segreto esiste già. Risultato: il primo
 * token non si poteva salvare, e il server — vedendo il campo assente —
 * lasciava tutto com'era senza segnalare nulla.
 */
function modificabile(campo) {
    if (campo.tipo !== 'segreto') return true;

    return !props.canale?.segreti?.[campo.chiave] || !!sostituisci.value[campo.chiave];
}

function erroreDi(campo) {
    return errori.value[`configurazione.${campo.chiave}`]?.[0] ?? '';
}

async function salva() {
    salvando.value = true;
    errori.value = {};
    erroreGenerale.value = '';

    const configurazione = {};
    for (const campo of props.tipo.campi) {
        if (modificabile(campo)) {
            configurazione[campo.chiave] = valori.value[campo.chiave] ?? '';
        }
    }

    try {
        // Le push si iscrivono *adesso*, non prima: chiedere il permesso
        // aprendo il modulo sarebbe una finestra di sistema che nessuno ha
        // chiesto, ed è il modo migliore per farsi negare il permesso per
        // sempre.
        if (daDispositivo.value) {
            Object.assign(configurazione, await iscrivi(props.tipo.dati?.chiave_pubblica));
        }
    } catch (e) {
        erroreGenerale.value = e.message || 'Attivazione non riuscita.';
        salvando.value = false;

        return;
    }

    try {
        const corpo = { etichetta: etichetta.value, configurazione };
        const { data } = props.canale
            ? await api.put(`/profilo/canali/${props.canale.id}`, corpo)
            : await api.post('/profilo/canali', { ...corpo, tipo: props.tipo.chiave, attivo: true });

        emit('salvato', data);
    } catch (e) {
        errori.value = e.response?.data?.errors ?? {};

        // Gli errori sui campi si vedono già sotto ciascuno: qui resta solo
        // quello che non appartiene a nessun campo.
        const fuoriCampo = Object.entries(errori.value)
            .filter(([chiave]) => !chiave.startsWith('configurazione.'))
            .flatMap(([, messaggi]) => messaggi);

        erroreGenerale.value = fuoriCampo.join(' ')
            || (Object.keys(errori.value).length ? '' : (e.response?.data?.message || 'Salvataggio non riuscito.'));
    } finally {
        salvando.value = false;
    }
}
</script>

<template>
    <form class="canale-form" @submit.prevent="salva">
        <p class="muted presentazione">{{ tipo.presentazione }}</p>

        <template v-if="daDispositivo">
            <p v-if="!pushSupportato" class="error">
                Questo browser non supporta le notifiche push. Su iPhone e iPad servono
                iOS 16.4 o successivo e l'app installata sulla schermata Home.
            </p>
            <p v-else-if="!tipo.dati?.chiave_pubblica" class="error">
                Il server non ha ancora le chiavi VAPID: vanno generate una volta sola
                con <code>php artisan webpush:chiavi</code>.
            </p>
            <p v-else class="muted">
                Salvando, il browser chiederà il permesso di mostrare notifiche.
                {{ canale ? 'Il dispositivo verrà iscritto di nuovo da qui.' : '' }}
            </p>
        </template>

        <div v-for="campo in tipo.campi" :key="campo.chiave" class="form-field">
            <label>
                {{ campo.etichetta }}
                <span v-if="!campo.obbligatorio" class="muted">(facoltativo)</span>
            </label>

            <template v-if="modificabile(campo)">
                <input
                    v-model="valori[campo.chiave]"
                    :type="campo.tipo === 'segreto' ? 'password' : (campo.tipo === 'url' ? 'url' : 'text')"
                    :placeholder="campo.esempio || ''"
                    :autocomplete="campo.tipo === 'segreto' ? 'new-password' : 'off'"
                />
                <small v-if="canale?.segreti?.[campo.chiave]" class="muted">
                    Lascia vuoto e salva per cancellare il segreto.
                </small>
            </template>

            <template v-else>
                <div class="segreto-salvato">
                    <span class="badge badge-verde">Salvato</span>
                    <button type="button" class="btn btn-light btn-sm" @click="sostituisci[campo.chiave] = true">
                        Sostituisci
                    </button>
                </div>
                <small class="muted">Il segreto non viene mai rimandato al browser: puoi solo sostituirlo.</small>
            </template>

            <small v-if="campo.aiuto" class="muted">{{ campo.aiuto }}</small>
            <p v-if="erroreDi(campo)" class="error campo-errore">{{ erroreDi(campo) }}</p>
        </div>

        <div class="form-field">
            <label>Nome del canale <span class="muted">(facoltativo)</span></label>
            <input v-model="etichetta" maxlength="80" placeholder="Telefono di lavoro" />
            <small class="muted">Serve solo a riconoscerlo se ne hai più d'uno dello stesso tipo.</small>
        </div>

        <p v-if="erroreGenerale" class="error">{{ erroreGenerale }}</p>

        <div class="azioni">
            <button
                class="btn"
                :disabled="salvando || (daDispositivo && (!pushSupportato || !tipo.dati?.chiave_pubblica))"
            >
                <template v-if="salvando">{{ daDispositivo ? 'Attivazione…' : 'Salvataggio…' }}</template>
                <template v-else>{{ daDispositivo ? 'Attiva su questo dispositivo' : 'Salva' }}</template>
            </button>
            <button type="button" class="btn btn-light" @click="emit('annulla')">Annulla</button>
        </div>
    </form>
</template>

<style scoped>
.canale-form {
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 16px;
    margin-top: 12px;
    background: #fbfcfd;
}

.presentazione { margin-top: 0; }

/* Gli errori del browser hanno più di una frase: il guasto, cosa fare e
   l'alternativa. Su una riga sola si leggono come un muro, e la prima cosa che
   si perde è proprio il rimedio. */
.error { white-space: pre-line; }
.campo-errore { margin: 4px 0 0; font-size: .85rem; }
.segreto-salvato { display: flex; align-items: center; gap: 10px; padding: 6px 0; }
.azioni { display: flex; gap: 10px; flex-wrap: wrap; }
</style>
