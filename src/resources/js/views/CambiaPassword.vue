<script setup>
import { ref, computed } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';

/**
 * La schermata da cui si passa quando la password va rifatta.
 *
 * Ci si arriva in due modi: perché si è deciso di cambiarla, o perché il
 * sistema lo chiede — e allora non si va da nessun'altra parte finché non è
 * fatta. Le regole si sono irrigidite e le password già in uso non si possono
 * controllare: sono hash, ed è tutto il senso di conservarle così. L'unica
 * risposta onesta è chiederlo a tutti una volta.
 */
const auth = useAuthStore();
const router = useRouter();

const attuale = ref('');
const nuova = ref('');
const conferma = ref('');
const errori = ref({});
const salvando = ref(false);
const fatto = ref(false);

/** Se ci è stato mandato il sistema, non c'è un «annulla» da offrire. */
const obbligata = computed(() => auth.user?.deve_cambiare_password === true);
const regole = computed(() => auth.user?.regole_password ?? '');

async function salva() {
    if (salvando.value) return;

    salvando.value = true;
    errori.value = {};

    try {
        await api.put('/profilo/password', {
            attuale: attuale.value,
            password: nuova.value,
            password_confirmation: conferma.value,
        });

        // Il permesso viene dal server, ma qui va tolto subito: la guardia del
        // router lo rilegge al primo spostamento.
        if (auth.user) auth.user.deve_cambiare_password = false;

        fatto.value = true;
        attuale.value = nuova.value = conferma.value = '';

        setTimeout(() => router.push({ name: 'home' }), 900);
    } catch (e) {
        errori.value = e.response?.data?.errors ?? {};

        if (!Object.keys(errori.value).length) {
            errori.value = { password: [e.response?.data?.message || 'Non riesco a cambiare la password.'] };
        }
    } finally {
        salvando.value = false;
    }
}

const primo = (campo) => errori.value[campo]?.[0] ?? '';
</script>

<template>
    <div class="pagina">
        <h1>Scegli una password nuova</h1>

        <p v-if="obbligata" class="avviso">
            Le regole sulle password sono cambiate. Prima di continuare devi
            sceglierne una nuova: è una cosa sola, e si fa una volta.
        </p>

        <p v-else class="muted">Serve la password che usi adesso.</p>

        <form class="card modulo" @submit.prevent="salva">
            <div class="form-field">
                <label>Password attuale *</label>
                <input v-model="attuale" type="password" required autocomplete="current-password" />
                <p v-if="primo('attuale')" class="error campo-errore">{{ primo('attuale') }}</p>
            </div>

            <div class="form-field">
                <label>Password nuova *</label>
                <input v-model="nuova" type="password" required autocomplete="new-password" />
                <p class="muted regole">{{ regole }}</p>
                <p v-if="primo('password')" class="error campo-errore">{{ primo('password') }}</p>
            </div>

            <div class="form-field">
                <label>Ripeti la password nuova *</label>
                <input v-model="conferma" type="password" required autocomplete="new-password" />
            </div>

            <p v-if="fatto" class="ok">Password aggiornata. Ti riporto dentro…</p>

            <div class="azioni">
                <button class="btn" :disabled="salvando">
                    {{ salvando ? 'Salvo…' : 'Cambia password' }}
                </button>
                <button v-if="obbligata" type="button" class="btn btn-light" @click="auth.logout()">Esci</button>
            </div>
        </form>
    </div>
</template>

<style scoped>
.pagina { max-width: 520px; margin: 0 auto; padding: 24px 16px; }
.modulo { display: flex; flex-direction: column; gap: 14px; padding: 20px; }
.avviso {
    background: #fff8e6;
    border-left: 3px solid var(--arancione, #f79009);
    padding: 10px 14px;
    border-radius: 0 8px 8px 0;
}
.regole { font-size: .84rem; margin: 4px 0 0; }
.campo-errore { margin: 4px 0 0; font-size: .85rem; }
.ok { color: var(--verde, #12b76a); font-weight: 500; margin: 0; }
.azioni { display: flex; gap: 10px; }
</style>
