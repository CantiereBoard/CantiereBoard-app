import { ref } from 'vue';
import api from './api';

/**
 * I cantieri preferiti: quelli con la stellina.
 *
 * Stanno nelle preferenze dell'utente — sono di chi li segna, non del cantiere —
 * e servono in più posti: l'elenco dei cantieri, la scheda di un cantiere e la
 * barra dei collegamenti rapidi in cima a ogni pagina. Un elenco solo, condiviso fra i
 * componenti, perché due copie si contraddirebbero appena si mette una stellina
 * da una parte e si guarda dall'altra.
 *
 * Si chiedono una volta per sessione: sono una manciata di numeri, e riscaricarli
 * a ogni cambio di pagina sarebbe una richiesta per niente.
 */
const preferiti = ref([]);
let caricati = null;

/** I preferiti col nome, per la barra in cima alle pagine: [{ id, nome }]. */
const elenco = ref([]);
let elencoCaricato = null;

function leggiElenco() {
    elencoCaricato = api.get('/profilo/preferiti')
        .then((r) => { elenco.value = r.data ?? []; })
        .catch(() => { elenco.value = []; });

    return elencoCaricato;
}

export function usaPreferiti() {
    /** Carica l'elenco una volta sola; le chiamate successive aspettano la stessa. */
    function carica() {
        caricati ??= api.get('/profilo/preferenze')
            .then((r) => {
                preferiti.value = (r.data?.cantieri_preferiti ?? []).map(Number);
            })
            .catch(() => {
                // Senza preferenze la stellina resta spenta: è un di più, e non
                // deve impedire di usare la pagina.
                preferiti.value = [];
            });

        return caricati;
    }

    /** Come `carica`, per l'elenco coi nomi. */
    function caricaElenco() {
        return elencoCaricato ?? leggiElenco();
    }

    /**
     * Dimentica tutto: cambiando utente i preferiti sono di un altro, e la
     * copia di sessione non deve sopravvivere al logout.
     */
    function azzera() {
        caricati = null;
        elencoCaricato = null;
        preferiti.value = [];
        elenco.value = [];
    }

    const preferito = (id) => preferiti.value.includes(Number(id));

    /**
     * Mette o toglie la stellina, mostrando subito il risultato.
     *
     * Se il salvataggio non riesce si torna indietro: una stellina che resta
     * accesa su qualcosa che il server non ha registrato è peggio di una che non
     * si accende.
     */
    async function commuta(id) {
        const numero = Number(id);
        const prima = [...preferiti.value];

        preferiti.value = preferito(numero)
            ? preferiti.value.filter((x) => x !== numero)
            : [...preferiti.value, numero];

        try {
            await api.put('/profilo/preferenze', { cantieri_preferiti: preferiti.value });
        } catch {
            preferiti.value = prima;
            return;
        }

        // I nomi li sa il server: si rilegge l'elenco solo se la barra l'aveva
        // già chiesto, così chi non la mostra non paga una richiesta in più.
        if (elencoCaricato) {
            leggiElenco();
        }
    }

    return { preferiti, elenco, carica, caricaElenco, azzera, preferito, commuta };
}
