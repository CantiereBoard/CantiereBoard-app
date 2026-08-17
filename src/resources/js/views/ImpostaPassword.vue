<script setup>
import { ref, computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../lib/api';

const route = useRoute();
const router = useRouter();

// Token ed email arrivano dal link dell'email; `invito` cambia solo le parole,
// perché per chi arriva qui la prima volta non si tratta di "reimpostare".
const token = String(route.query.token ?? '');
const email = String(route.query.email ?? '');
const invito = route.query.invito === '1';

const password = ref('');
const conferma = ref('');
const salvando = ref(false);
const errore = ref('');
const fatto = ref(false);

const linkValido = computed(() => token !== '' && email !== '');
const troppoCorta = computed(() => password.value.length > 0 && password.value.length < 8);
const nonCoincidono = computed(() => conferma.value.length > 0 && password.value !== conferma.value);

async function salva() {
    salvando.value = true;
    errore.value = '';

    try {
        await api.post('/password/imposta', {
            token,
            email,
            password: password.value,
            password_confirmation: conferma.value,
        });

        fatto.value = true;
        // Un attimo per leggere la conferma, poi si entra dall'accesso: il
        // token è stato consumato e questa pagina non serve più.
        setTimeout(() => router.push({ name: 'login' }), 2200);
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : 'Operazione non riuscita. Riprova.';
    } finally {
        salvando.value = false;
    }
}
</script>

<template>
    <div class="login-wrap">
        <form class="login-card" @submit.prevent="salva">
            <h1 class="marchio">
                <img src="/brand/logo-full.svg" alt="CantiereBoard — L'ERP per i tuoi cantieri" />
            </h1>
            <p class="muted" style="text-align:center; margin-top:-6px;">
                {{ invito ? 'Scegli la tua password' : 'Nuova password' }}
            </p>

            <p v-if="!linkValido" class="error">
                Questo link è incompleto. Aprilo direttamente dall'email, oppure
                richiedine un altro dalla pagina di accesso.
            </p>

            <p v-else-if="fatto" class="esito">
                Password impostata. Ti stiamo portando alla pagina di accesso…
            </p>

            <template v-else>
                <p class="muted" style="font-size:.9rem;">
                    <template v-if="invito">
                        Benvenuto. Scegli la password con cui entrerai in
                        <strong>{{ email }}</strong>: nessun altro potrà leggerla.
                    </template>
                    <template v-else>
                        Stai reimpostando la password di <strong>{{ email }}</strong>.
                    </template>
                </p>

                <div class="form-field">
                    <label>Nuova password</label>
                    <input v-model="password" type="password" required autofocus autocomplete="new-password" />
                    <small v-if="troppoCorta" class="error">Servono almeno 8 caratteri.</small>
                </div>

                <div class="form-field">
                    <label>Ripeti la password</label>
                    <input v-model="conferma" type="password" required autocomplete="new-password" />
                    <small v-if="nonCoincidono" class="error">Le due password non coincidono.</small>
                </div>

                <button
                    class="btn"
                    style="width:100%; justify-content:center;"
                    :disabled="salvando || troppoCorta || nonCoincidono"
                >{{ salvando ? 'Salvataggio…' : 'Imposta la password' }}</button>

                <p v-if="errore" class="error">{{ errore }}</p>

                <p class="muted" style="font-size:.82rem; margin-bottom:0;">
                    Impostando la password verranno chiuse le sessioni aperte con quella
                    vecchia.
                </p>
            </template>

            <p style="text-align:center; margin-bottom:0;">
                <router-link :to="{ name: 'login' }" class="muted" style="font-size:.9rem;">
                    ← Vai all'accesso
                </router-link>
            </p>
        </form>
    </div>
</template>

<style scoped>
.esito {
    padding: 12px 14px;
    background: #e3f6ea;
    border-radius: 8px;
    color: #14713a;
    font-size: .92rem;
    line-height: 1.5;
}
</style>
