import { ref, onBeforeUnmount } from 'vue';
import api from './api';

/**
 * Foto protette, caricate su richiesta.
 *
 * Le foto di cantiere non stanno a un indirizzo pubblico: si scaricano dall'API
 * con il token, il che vuol dire che un `<img src>` non basta — va presa come
 * blob e trasformata in un object URL.
 *
 * Su richiesta e non insieme all'elenco: sono scatti da telefono di qualche
 * megabyte l'uno, e chi è in cantiere con la rete che ha non deve pagarli tutti
 * per vederne uno.
 *
 * Gli object URL vanno **revocati a mano** — il browser non li libera da solo —
 * e questo è il motivo per cui la faccenda vive in un posto solo invece che
 * ripetuta in ogni componente che mostra una foto.
 */
export function usaFoto() {
    const urls = ref({});
    const inCorso = ref(null);
    const errore = ref('');

    function dimentica(chiave) {
        if (!urls.value[chiave]) return;

        URL.revokeObjectURL(urls.value[chiave]);

        const copia = { ...urls.value };
        delete copia[chiave];
        urls.value = copia;
    }

    /** Mostra la foto se è nascosta, la nasconde se è già a video. */
    async function commuta(chiave, indirizzo) {
        if (urls.value[chiave]) {
            dimentica(chiave);

            return;
        }

        inCorso.value = chiave;
        errore.value = '';

        try {
            const risposta = await api.get(indirizzo, { responseType: 'blob' });
            urls.value = { ...urls.value, [chiave]: URL.createObjectURL(risposta.data) };
        } catch (e) {
            errore.value = 'Non riesco a caricare la foto.';
        } finally {
            inCorso.value = null;
        }
    }

    onBeforeUnmount(() => {
        for (const url of Object.values(urls.value)) URL.revokeObjectURL(url);
    });

    return { urls, inCorso, errore, commuta, dimentica };
}

/**
 * Il browser sa distinguere fotocamera e galleria?
 *
 * Su un telefono la scelta è vera: `capture` apre la fotocamera, senza si apre
 * il rullino. Su un computer entrambe aprirebbero lo stesso selettore di file,
 * quindi mostrare due pulsanti prometterebbe qualcosa che non succede.
 */
export function daTelefono() {
    return typeof window !== 'undefined' && window.matchMedia?.('(pointer: coarse)').matches === true;
}
