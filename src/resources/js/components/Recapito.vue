<script setup>
import { computed } from 'vue';
import { suTelefono, linkChiamata, linkWhatsapp, puoRicevereWhatsapp, sembraEmail } from '../lib/recapiti';

/**
 * Un recapito che si usa: un indirizzo si scrive, un numero si chiama.
 *
 * Fino a ieri telefoni e indirizzi erano testo da leggere e ribattere altrove.
 * In cantiere, con il telefono in mano, ribattere un numero preso da uno
 * schermo è il modo più veloce per sbagliarlo.
 *
 * ## Cosa compare, e dove
 *
 * - **Email**: il testo stesso è il collegamento, e apre il programma di posta.
 *   Un'icona in più non servirebbe: cliccare un indirizzo per scriverci è il
 *   gesto che tutti si aspettano già.
 * - **Telefono**: il numero resta testo — si legge e si detta — e accanto
 *   compaiono le azioni:
 *   - **📞 chiama**, solo sul telefono. Su un computer `tel:` finisce a
 *     qualunque programma si sia preso l'associazione (Skype, Teams) e apre
 *     una finestra che nessuno aveva chiesto;
 *   - **WhatsApp**, sempre — sul telefono apre l'applicazione, sul computer
 *     WhatsApp Web — ma **solo sui cellulari**: a un fisso aprirebbe una chat
 *     che non riceverà mai niente (vedi `puoRicevereWhatsapp`).
 *
 * Le due icone sono piccole e grigie: in una tabella questi recapiti compaiono
 * a decine, e due pulsanti colorati per riga coprirebbero quello che si sta
 * leggendo.
 */
const props = defineProps({
    /** Il valore da mostrare: un numero di telefono o un indirizzo email. */
    valore: { type: String, default: '' },
    /** 'telefono' | 'email'. Omesso, si decide dal valore. */
    tipo: { type: String, default: null },
    /** Cosa mostrare quando non c'è niente: di solito un trattino. */
    seVuoto: { type: String, default: '—' },
});

const testo = computed(() => String(props.valore ?? '').trim());

const specie = computed(() => props.tipo ?? (sembraEmail(testo.value) ? 'email' : 'telefono'));

const chiamata = computed(() => (suTelefono ? linkChiamata(testo.value) : null));
const whatsapp = computed(() => (puoRicevereWhatsapp(testo.value) ? linkWhatsapp(testo.value) : null));
</script>

<template>
    <span v-if="!testo" class="muted">{{ seVuoto }}</span>

    <a v-else-if="specie === 'email'" class="recapito-mail" :href="`mailto:${testo}`" @click.stop>{{ testo }}</a>

    <span v-else class="recapito-tel">
        <span class="numero">{{ testo }}</span>

        <!-- `@click.stop` su tutte e due: questi recapiti stanno spesso dentro
             righe che aprono qualcos'altro, e il clic deve fermarsi qui. -->
        <a
            v-if="chiamata"
            class="azione"
            :href="chiamata"
            :title="`Chiama ${testo}`"
            :aria-label="`Chiama ${testo}`"
            @click.stop
        >📞</a>

        <a
            v-if="whatsapp"
            class="azione whatsapp"
            :href="whatsapp"
            target="_blank"
            rel="noopener"
            :title="`Scrivi a ${testo} su WhatsApp`"
            :aria-label="`Scrivi a ${testo} su WhatsApp`"
            @click.stop
        >
            <!-- La cornetta nel fumetto, disegnata qui: un'emoji di WhatsApp
                 non esiste, e un'immagine esterna sarebbe una dipendenza da
                 un dominio che non controlliamo. -->
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.46 1.32 4.96L2 22l5.25-1.38a9.9 9.9 0 0 0 4.79 1.22h.01c5.46 0 9.91-4.45 9.91-9.91C21.96 6.45 17.5 2 12.04 2zm0 18.15h-.01a8.2 8.2 0 0 1-4.19-1.15l-.3-.18-3.12.82.83-3.04-.2-.31a8.22 8.22 0 0 1-1.26-4.38c0-4.54 3.7-8.23 8.25-8.23 2.2 0 4.27.86 5.83 2.42a8.19 8.19 0 0 1 2.41 5.82c0 4.54-3.7 8.23-8.24 8.23zm4.52-6.16c-.25-.12-1.47-.72-1.69-.81-.23-.08-.39-.12-.56.13-.16.24-.64.8-.79.97-.14.16-.29.18-.54.06-.25-.12-1.05-.39-1.99-1.23-.74-.66-1.23-1.47-1.38-1.72-.14-.25-.01-.38.11-.5.11-.11.25-.29.37-.43.13-.15.17-.25.25-.41.08-.17.04-.31-.02-.43-.06-.12-.56-1.34-.76-1.84-.2-.48-.41-.42-.56-.43h-.48c-.17 0-.43.06-.66.31-.23.25-.86.85-.86 2.07s.89 2.4 1.01 2.56c.12.17 1.75 2.67 4.23 3.74.59.26 1.05.41 1.41.52.59.19 1.13.16 1.56.1.48-.07 1.47-.6 1.67-1.18.21-.58.21-1.07.15-1.18-.06-.1-.23-.17-.48-.29z"/>
            </svg>
        </a>
    </span>
</template>

<style scoped>
.recapito-tel { display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }

.numero { overflow-wrap: anywhere; }

/* Le azioni non devono pesare: il dato è il numero, queste sono due scorciatoie
   accanto. Si accendono al passaggio del mouse, come i nomi apribili. */
.azione {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 20px;
    height: 20px;
    border-radius: 5px;
    font-size: 12px;
    line-height: 1;
    text-decoration: none;
    opacity: .65;
}

.azione:hover,
.azione:focus-visible { opacity: 1; background: #eef1f5; }

/* Il verde è quello di WhatsApp: un'icona di servizio si riconosce dal colore
   prima che dalla forma, e qui è l'unico posto in cui lo usiamo. */
.whatsapp svg { width: 15px; height: 15px; fill: #25d366; display: block; }

.recapito-mail { overflow-wrap: anywhere; }
</style>
