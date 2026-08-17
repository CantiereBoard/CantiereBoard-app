<script setup>
import { ref } from 'vue';
import api from '../lib/api';

const email = ref('');
const inviando = ref(false);
const messaggio = ref('');
const errore = ref('');

async function invia() {
    inviando.value = true;
    errore.value = '';
    messaggio.value = '';

    try {
        const { data } = await api.post('/password/richiedi', { email: email.value });
        messaggio.value = data.messaggio;
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : 'Richiesta non riuscita. Riprova fra qualche istante.';
    } finally {
        inviando.value = false;
    }
}
</script>

<template>
    <div class="login-wrap">
        <form class="login-card" @submit.prevent="invia">
            <h1 class="marchio">
                <img src="/brand/logo-full.svg" alt="CantiereBoard — L'ERP per i tuoi cantieri" />
            </h1>
            <p class="muted" style="text-align:center; margin-top:-6px;">Recupero password</p>

            <!-- A messaggio ricevuto il modulo sparisce: rimandare la stessa
                 richiesta non serve a niente, il broker la limiterebbe comunque. -->
            <template v-if="!messaggio">
                <p class="muted" style="font-size:.9rem;">
                    Inserisci l'indirizzo con cui accedi: ti manderemo un link per
                    scegliere una nuova password.
                </p>

                <div class="form-field">
                    <label>Email</label>
                    <input v-model="email" type="email" required autofocus />
                </div>

                <button class="btn" style="width:100%; justify-content:center;" :disabled="inviando">
                    {{ inviando ? 'Invio…' : 'Invia il link' }}
                </button>

                <p v-if="errore" class="error">{{ errore }}</p>
            </template>

            <p v-else class="esito">{{ messaggio }}</p>

            <p style="text-align:center; margin-bottom:0;">
                <router-link :to="{ name: 'login' }" class="muted" style="font-size:.9rem;">
                    ← Torna all'accesso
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
