import { onBeforeUnmount, reactive } from 'vue';
import api from './api';

/**
 * Immagini che si scaricano con il token: miniature, anteprime, foto intere.
 *
 * Un `<img src>` non porta l'intestazione di autorizzazione, quindi ogni
 * immagine si chiede all'API come blob e si mostra da un object URL — come fa
 * `usaFoto` per una foto alla volta. Qui sono tante insieme (la cronologia, il
 * pannello di un punto), e due cose cambiano:
 *
 * - si chiedono **una volta sola** per indirizzo, anche se due parti della
 *   pagina mostrano la stessa;
 * - se ne chiedono **poche per volta**: la cronologia di un cantiere sono
 *   centinaia di miniature, e partirle tutte insieme intaserebbe la rete del
 *   telefono proprio mentre si scorre.
 *
 * Gli object URL si revocano quando il componente se ne va.
 */
export function usaImmaginiProtette({ insieme = 4 } = {}) {
    const url = reactive({});
    const errori = reactive({});
    const coda = [];
    const chieste = new Set();
    let inCorso = 0;
    let smontato = false;

    function avanti() {
        while (inCorso < insieme && coda.length) {
            const indirizzo = coda.shift();
            inCorso++;

            api.get(indirizzo, { responseType: 'blob' })
                .then((risposta) => {
                    if (smontato) return;
                    url[indirizzo] = URL.createObjectURL(risposta.data);
                })
                .catch(() => { errori[indirizzo] = true; })
                .finally(() => {
                    inCorso--;
                    avanti();
                });
        }
    }

    /** Chiede l'immagine, se non è già arrivata o in arrivo. */
    function carica(indirizzo) {
        if (!indirizzo || chieste.has(indirizzo)) return;

        chieste.add(indirizzo);
        coda.push(indirizzo);
        avanti();
    }

    /** La si vuole subito, davanti alle altre: è quella che si è aperta. */
    function caricaSubito(indirizzo) {
        if (!indirizzo) return;

        const i = coda.indexOf(indirizzo);

        if (i >= 0) coda.splice(i, 1);
        else if (chieste.has(indirizzo)) return;   // già arrivata, o in arrivo

        chieste.add(indirizzo);
        coda.unshift(indirizzo);
        avanti();
    }

    onBeforeUnmount(() => {
        smontato = true;
        coda.length = 0;
        Object.values(url).forEach((u) => u && URL.revokeObjectURL(u));
    });

    return { url, errori, carica, caricaSubito };
}

/**
 * Carica l'immagine quando l'elemento entra in vista: la direttiva
 * `v-in-vista="() => carica(indirizzo)"`.
 *
 * Con un margine di mezzo schermo, così scorrendo la miniatura è già lì quando
 * ci si arriva.
 */
export const vInVista = {
    mounted(elemento, { value }) {
        if (!('IntersectionObserver' in window)) {
            value();
            return;
        }

        elemento._osservatore = new IntersectionObserver((voci) => {
            if (voci.some((v) => v.isIntersecting)) {
                value();
                elemento._osservatore.disconnect();
            }
        }, { rootMargin: '50% 0px' });

        elemento._osservatore.observe(elemento);
    },
    unmounted(elemento) {
        elemento._osservatore?.disconnect();
    },
};
