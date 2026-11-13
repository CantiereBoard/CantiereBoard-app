import api from './api';

/**
 * Piccoli aiuti condivisi dal modulo PSC e fascicolo: la scheda del cantiere e
 * la libreria dello studio parlano la stessa lingua — stime, rischi, origine
 * di un testo — e devono chiamarle allo stesso modo.
 */

/** Il messaggio d'errore di una risposta, anche quando è arrivata come blob. */
export async function messaggioDi(e) {
    let dati = e.response?.data;

    // Un documento chiesto come blob porta l'errore dentro il blob: senza
    // leggerlo l'utente vedrebbe «Operazione non riuscita» anche per un 403
    // che dice esattamente cosa manca.
    if (dati instanceof Blob) {
        try {
            dati = JSON.parse(await dati.text());
        } catch {
            dati = null;
        }
    }

    const errori = dati?.errors;

    return errori
        ? Object.values(errori).flat().join(' ')
        : (dati?.message || 'Operazione non riuscita.');
}

/**
 * Scarica un file dall'API con il token, con il nome deciso dal server.
 *
 * Passa dall'API e non da un collegamento diretto per la stessa ragione dei
 * verbali: il documento è di un cantiere, e un indirizzo che chiunque può
 * provare non va bene.
 */
export async function scaricaFile(url, params = {}) {
    const risposta = await api.get(url, { params, responseType: 'blob' });

    const intestazione = risposta.headers['content-disposition'] ?? '';
    const trovato = /filename[^;=\n]*=(?:UTF-8'')?"?([^";\n]*)"?/i.exec(intestazione);
    const nome = trovato ? decodeURIComponent(trovato[1]) : 'documento';

    const indirizzo = URL.createObjectURL(risposta.data);
    const a = document.createElement('a');
    a.href = indirizzo;
    a.download = nome;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(indirizzo);
}

/** Il colore della stima, lo stesso dappertutto: verde, arancio, rosso. */
export function classeStima(stima) {
    return { 1: 'badge badge-verde', 2: 'badge badge-arancione', 3: 'badge badge-rosso' }[stima] ?? 'badge badge-grigio';
}

/** Da dove viene il testo che si sta leggendo. */
export const ORIGINI = {
    cantiere: 'Scritto per questo cantiere',
    studio: 'Testo dello studio',
    catalogo: 'Testo di partenza',
};

/**
 * Le categorie in ordine alfabetico, con «Senza categoria» in fondo: sono le
 * voci appena salvate da un cantiere, e in cima coprirebbero quelle ordinate.
 */
export function ordinaCategorie(gruppi) {
    const senza = 'Senza categoria';
    return Object.fromEntries(Object.entries(gruppi)
        .sort(([a], [b]) => (a === senza) - (b === senza) || a.localeCompare(b)));
}
