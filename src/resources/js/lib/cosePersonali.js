/**
 * Le mie cose da fare, lette da fuori della loro pagina: la dashboard, la
 * giornata e il kanban le mostrano accanto alle cose da fare dei cantieri.
 *
 * Le personali arrivano con una richiesta sola; le attività degli elenchi
 * collegati (Nextcloud e simili) una richiesta per elenco, ognuna quando
 * arriva: un server lento non deve tenere ferma la pagina che le ospita, né
 * le altre liste. Un elenco che non risponde lascia il suo errore in
 * `errori` e niente voci.
 *
 * Tutte le voci hanno la stessa forma, qualunque sia la fonte:
 *
 *   chiave     unica fra personali ed elenchi
 *   tipo       'personale' | 'caldav'
 *   fonte      «Personale» o il nome dell'elenco; colore quello dell'elenco
 *   titolo, note, scadenza (Y-m-d o Y-m-dTH:i), priorita, fatta, colonna
 *   ricorrente solo le attività CalDAV: non si spuntano da qui
 *
 * Le scritture passano dalle stesse rotte della pagina «Le mie cose da fare».
 *
 * **Le attività di Nextcloud si spengono schermata per schermata** (la
 * preferenza `caldav_spento`, che arriva con l'utente): spente, gli elenchi
 * collegati non si chiedono nemmeno al server. Riaccese, si caricano allora.
 */
import { ref } from 'vue';
import api from './api';
import { pesoPriorita } from './priorita';
import { useAuthStore } from '../stores/auth';

function daPersonale(v) {
    return { ...v, tipo: 'personale', chiave: `p-${v.id}`, fonte: 'Personale', colore: null, lista: null, ricorrente: false };
}

function daLista(v, lista) {
    return { ...v, tipo: 'caldav', chiave: `r-${lista.id}-${v.href}`, fonte: lista.nome, colore: lista.colore, lista };
}

/** Il giorno di qui, non quello di Greenwich: a mezzanotte e mezza è già domani. */
export function oggiLocale() {
    return new Date().toLocaleDateString('sv-SE');
}

/** Prima la scadenza più vicina, poi la priorità, poi il titolo. */
export function confrontaPersonali(a, b) {
    const sa = a.scadenza || '9999';
    const sb = b.scadenza || '9999';
    if (sa !== sb) return sa < sb ? -1 : 1;
    const pa = pesoPriorita(a.priorita);
    const pb = pesoPriorita(b.priorita);
    if (pa !== pb) return pa - pb;

    return a.titolo.localeCompare(b.titolo);
}

/** Lo stato di una scrittura che il server ha rifiutato, in una frase. */
export function messaggioErrore(e, ripiego) {
    const errs = e.response?.data?.errors;

    return errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || ripiego);
}

/**
 * Se una voce può andare in una colonna del kanban, e se no perché. CalDAV non
 * conosce l'attesa, e un'attività che si ripete si chiude da Nextcloud.
 */
export function colonnaVietata(voce, colonna) {
    if (voce.tipo !== 'caldav') return null;
    if (colonna === 'in_attesa') return 'Nextcloud e gli altri server CalDAV non hanno lo stato «in attesa».';
    if (colonna === 'fatta' && voce.ricorrente) return 'È un\'attività che si ripete: segnala fatta da Nextcloud, che sa passare alla prossima volta.';

    return null;
}

/**
 * Se le attività degli elenchi collegati si vedono in una schermata, e come
 * cambiarlo: la scelta si salva fra le preferenze e vale su ogni dispositivo.
 * Serve anche alla pagina «Le mie cose da fare», che non usa il resto.
 */
export function useInterruttoreCaldav(schermata) {
    const auth = useAuthStore();
    const accese = ref(!(auth.user?.caldav_spento ?? []).includes(schermata));

    async function commuta(valore) {
        accese.value = valore;
        const prima = auth.user?.caldav_spento ?? [];
        const spente = valore ? prima.filter((s) => s !== schermata) : [...new Set([...prima, schermata])];
        if (auth.user) auth.user.caldav_spento = spente;

        try {
            await api.put('/profilo/preferenze', { caldav_spento: spente });
        } catch {
            // Non salvata: vale finché si resta sulla pagina, e non è un errore da mostrare.
        }
    }

    return { accese, commuta };
}

export function useCosePersonali(schermata) {
    const voci = ref([]);
    const errori = ref([]);
    const caricate = ref(false);
    /** Gli elenchi collegati e accesi: se non ce n'è nessuno, l'interruttore non serve. */
    const liste = ref([]);
    const interruttore = useInterruttoreCaldav(schermata);
    const caldavAccese = interruttore.accese;

    async function caricaLista(lista) {
        try {
            const { data } = await api.get(`/profilo/da-fare/liste/${lista.id}/voci`);
            voci.value = [...voci.value.filter((v) => v.lista?.id !== lista.id), ...data.voci.map((v) => daLista(v, lista))];
            if (data.errore) errori.value = [...errori.value, { fonte: lista.nome, errore: data.errore }];
        } catch (e) {
            errori.value = [...errori.value, { fonte: lista.nome, errore: messaggioErrore(e, 'Elenco non leggibile.') }];
        }
    }

    /** Aspetta solo le personali: gli elenchi collegati arrivano dopo, ciascuno per sé. */
    async function carica() {
        try {
            const { data } = await api.get('/profilo/da-fare');
            liste.value = data.collegamenti.flatMap((c) => c.liste.filter((l) => l.attiva));

            voci.value = data.voci.map(daPersonale);
            errori.value = [];
            if (caldavAccese.value) liste.value.forEach(caricaLista);
        } catch (e) {
            errori.value = [{ fonte: 'Personale', errore: messaggioErrore(e, 'Non riesco a leggere le cose da fare personali.') }];
        } finally {
            caricate.value = true;
        }
    }

    async function scrivi(voce, campi) {
        const { data } = voce.tipo === 'caldav'
            ? await api.put(`/profilo/da-fare/liste/${voce.lista.id}/voci`, { href: voce.href, ...campi })
            : await api.put(`/profilo/da-fare/voci/${voce.id}`, campi);

        const nuova = voce.tipo === 'caldav' ? daLista(data, voce.lista) : daPersonale(data);
        voci.value = voci.value.map((v) => (v.chiave === voce.chiave ? nuova : v));

        return nuova;
    }

    /**
     * Cambia una voce subito e la scrive dopo; se il server rifiuta torna
     * com'era e l'errore risale a chi ha chiamato, che sa dove mostrarlo.
     */
    async function cambia(voce, subito, campi) {
        const prima = { ...voce };
        Object.assign(voce, subito);

        try {
            return await scrivi(voce, campi);
        } catch (e) {
            Object.assign(voce, prima);
            throw e;
        }
    }

    function spunta(voce) {
        const fatta = !voce.fatta;

        return cambia(voce, { fatta, colonna: fatta ? 'fatta' : 'da_fare' }, { fatta });
    }

    function sposta(voce, colonna) {
        const vietata = colonnaVietata(voce, colonna);
        if (vietata) return Promise.reject(Object.assign(new Error(vietata), { response: { data: { message: vietata } } }));

        return cambia(voce, { colonna, fatta: colonna === 'fatta' }, { colonna });
    }

    /** Spente: via le attività e i loro errori. Riaccese: si chiedono adesso. */
    async function commutaCaldav(valore) {
        await interruttore.commuta(valore);

        if (valore) {
            liste.value.forEach(caricaLista);
        } else {
            voci.value = voci.value.filter((v) => v.tipo !== 'caldav');
            errori.value = errori.value.filter((e) => e.fonte === 'Personale');
        }
    }

    return { voci, errori, caricate, liste, caldavAccese, carica, spunta, sposta, commutaCaldav };
}
