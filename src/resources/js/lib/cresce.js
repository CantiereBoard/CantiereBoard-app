/**
 * `v-cresce`: una textarea alta quanto il suo testo.
 *
 * Dentro una modale che scorre già da sé, una textarea con la sua barra fa due
 * scorrimenti uno dentro l'altro: la rotella muove ora il testo ora la
 * finestra, e i pulsanti in fondo si raggiungono a tentativi. Facendola
 * crescere con quello che contiene, lo scorrimento resta uno solo — quello
 * della modale — e il testo si legge tutto di seguito.
 *
 * `rows` resta l'altezza minima: un campo vuoto deve comunque sembrare un posto
 * dove scrivere, non una riga sola.
 */
function adatta(el) {
    // Un campo nascosto — una scheda non ancora aperta — non ha misure:
    // `scrollHeight` vale zero e lo si ridurrebbe a una striscia alta quanto i
    // bordi. Si lascia all'altezza di `rows`; si misurerà al primo testo.
    if (!el.getClientRects().length) {
        el.style.height = '';
        return;
    }

    // Si misura da `auto`, o una textarea cresciuta non tornerebbe mai più
    // bassa quando si cancella. Lo scorrimento della modale si rimette dov'era:
    // nel momento in cui il campo si accorcia per misurarsi, il contenitore
    // potrebbe accorgersi di essere più corto e saltare in alto.
    const contenitore = el.closest('.modal, .modal-backdrop');
    const prima = contenitore?.scrollTop;

    el.style.height = 'auto';
    // I bordi: con `box-sizing: border-box` l'altezza li comprende, e
    // `scrollHeight` no.
    const bordi = el.offsetHeight - el.clientHeight;
    el.style.height = `${el.scrollHeight + bordi}px`;

    if (contenitore && prima !== undefined) contenitore.scrollTop = prima;
}

export default {
    mounted(el) {
        el.addEventListener('input', () => adatta(el));
        // Dopo il primo disegno: un testo arrivato già pieno — l'anteprima di
        // una mail, un verbale riaperto — va misurato quando ha la sua larghezza.
        requestAnimationFrame(() => adatta(el));
    },
    // Il testo cambia anche senza che si scriva: un richiamo infilato da un
    // pulsante, un modulo ricaricato.
    updated(el) {
        adatta(el);
    },
};
