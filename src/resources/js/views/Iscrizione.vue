<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import api from '../lib/api';

const { t } = useI18n();

const form = ref({ nome: '', studio: '', email: '', privacy: false, sito: '' });
const stato = ref(null);
const inviando = ref(false);
const messaggio = ref('');
const errore = ref('');

// Chi arriva qui con l'iscrizione chiusa (un link vecchio, un indirizzo
// scritto a mano) vede due righe e la strada per l'accesso, non un modulo che
// risponderebbe 404.
onMounted(async () => {
    try {
        stato.value = (await api.get('/iscrizione')).data;
    } catch (e) {
        stato.value = { aperta: false };
    }
});

async function invia() {
    inviando.value = true;
    errore.value = '';

    try {
        const { data } = await api.post('/iscrizione', form.value);
        messaggio.value = data.messaggio;
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : (e.response?.data?.message || t('iscrizione.nonRiuscita'));
    } finally {
        inviando.value = false;
    }
}
</script>

<template>
    <div class="login-wrap">
        <form class="login-card" @submit.prevent="invia">
            <h1 class="marchio">
                <img src="/brand/logo-full.svg" :alt="t('app.logoAlt')" />
            </h1>
            <p class="muted" style="text-align:center; margin-top:-6px;">{{ t('iscrizione.titolo') }}</p>

            <p v-if="stato && !stato.aperta" class="muted">{{ t('iscrizione.chiusa') }}</p>

            <template v-else-if="stato && !messaggio">
                <p v-if="stato.piano" class="iscrizione-piano">
                    {{ t('iscrizione.piano', {
                        nome: stato.piano.nome,
                        utenti: t('iscrizione.utenti', stato.piano.utenti),
                        cantieri: t('iscrizione.cantieri', stato.piano.cantieri),
                    }) }}
                </p>

                <div class="form-field">
                    <label>{{ t('iscrizione.nome') }}</label>
                    <input v-model="form.nome" type="text" required autofocus autocomplete="name" />
                </div>
                <div class="form-field">
                    <label>{{ t('iscrizione.studio') }}</label>
                    <input v-model="form.studio" type="text" required autocomplete="organization" />
                </div>
                <div class="form-field">
                    <label>{{ t('iscrizione.email') }}</label>
                    <input v-model="form.email" type="email" required autocomplete="email" />
                </div>

                <!-- Fuori dallo schermo e fuori dal tab: una persona non lo
                     vede e non lo riempie. Vedi IscrizioneController. -->
                <div class="iscrizione-esca" aria-hidden="true">
                    <label>Sito</label>
                    <input v-model="form.sito" type="text" tabindex="-1" autocomplete="off" />
                </div>

                <label class="iscrizione-privacy">
                    <input v-model="form.privacy" type="checkbox" required />
                    <span>
                        {{ t('iscrizione.privacyPrima') }}
                        <router-link :to="{ name: 'privacy' }" target="_blank">{{ t('iscrizione.privacyLink') }}</router-link>
                    </span>
                </label>

                <p class="muted" style="font-size:.88rem;">{{ t('iscrizione.spiegazione') }}</p>

                <button class="btn" style="width:100%; justify-content:center;" :disabled="inviando">
                    {{ inviando ? t('iscrizione.invio') : t('iscrizione.invia') }}
                </button>

                <p v-if="errore" class="error">{{ errore }}</p>
            </template>

            <p v-else-if="messaggio" class="esito">{{ messaggio }}</p>

            <p style="text-align:center; margin-bottom:0;">
                <router-link :to="{ name: 'login' }" class="muted" style="font-size:.9rem;">
                    {{ t('iscrizione.tornaAccesso') }}
                </router-link>
            </p>
        </form>
    </div>
</template>

<style scoped>
.iscrizione-piano {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #eef6ff;
    border: 1px solid #c6dcf5;
    font-size: .88rem;
    line-height: 1.45;
}
.iscrizione-privacy {
    display: flex;
    gap: 8px;
    align-items: flex-start;
    margin: 4px 0 10px;
    font-size: .9rem;
}
.iscrizione-privacy input { margin-top: 3px; }
.iscrizione-esca {
    position: absolute;
    left: -10000px;
    width: 1px;
    height: 1px;
    overflow: hidden;
}
.esito {
    padding: 12px 14px;
    background: #e3f6ea;
    border-radius: 8px;
    color: #14713a;
    font-size: .92rem;
    line-height: 1.5;
}
</style>
