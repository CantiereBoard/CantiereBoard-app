/**
 * Quanto è larga una scritta, davvero.
 *
 * Serve al diagramma di Gantt per decidere cosa fare di un nome che non ci sta:
 * rimpicciolirlo, mandarlo a capo, o farlo uscire dalla barra. Sono tre risposte
 * diverse alla stessa domanda, e nessuna si può dare senza sapere di quanto
 * sfora — il CSS da solo sa solo troncare.
 *
 * La misura si fa su un canvas fuori schermo: è lo stesso motore che poi disegna
 * il testo, quindi il numero è quello vero e non una stima a caratteri.
 */

let contesto = null;

function pennello() {
    if (contesto === null) {
        contesto = document.createElement('canvas').getContext('2d');
    }

    return contesto;
}

/**
 * @param {string} testo
 * @param {number} corpo dimensione in px
 * @param {string} famiglia la font-family, presa dall'elemento vero
 * @param {number|string} peso
 */
export function larghezzaTesto(testo, corpo, famiglia, peso = 400) {
    const ctx = pennello();

    // Senza contesto 2D non si misura niente: si risponde 0, così chi chiama
    // conclude che il testo ci sta e lascia fare al CSS — che troncherà, ma
    // almeno non romperà la pagina.
    if (ctx === null) return 0;

    ctx.font = `${peso} ${corpo}px ${famiglia}`;

    return ctx.measureText(testo ?? '').width;
}

/**
 * Come scrivere un nome nello spazio che c'è.
 *
 * - ci sta: niente da fare;
 * - **manca poco**: si rimpicciolisce fino al minimo, e si legge tutto su una
 *   riga. Un corpo leggermente più piccolo si nota appena; tre puntini di
 *   sospensione nascondono un'informazione;
 * - **manca tanto**: due righe, con il corpo ridotto quel tanto che basta a
 *   starci dentro l'altezza della riga. Oltre le due righe si tronca, perché la
 *   riga del diagramma ha un'altezza fissa — la stessa della sua corsia, e
 *   cambiarla scollerebbe i nomi dalle barre.
 *
 * @returns {object} stile inline da applicare all'etichetta
 */
export function stileEtichetta(testo, disponibile, {
    corpo = 13,
    minimo = 10.5,
    famiglia = 'sans-serif',
    peso = 400,
    corpoTornante = 11,
} = {}) {
    if (!testo || disponibile <= 0) return {};

    const intera = larghezzaTesto(testo, corpo, famiglia, peso);

    if (intera <= disponibile) return {};

    // Di quanto va stretta: 0.9 vuol dire che manca un decimo.
    const rapporto = disponibile / intera;

    // Rimpicciolire fino al minimo basta? Allora una riga sola.
    if (corpo * rapporto >= minimo) {
        return { fontSize: `${(corpo * rapporto).toFixed(2)}px` };
    }

    return {
        fontSize: `${corpoTornante}px`,
        whiteSpace: 'normal',
        lineHeight: '1.15',
        // Due righe e non tre: la terza non ci starebbe nell'altezza della riga.
        display: '-webkit-box',
        WebkitBoxOrient: 'vertical',
        WebkitLineClamp: '2',
        overflow: 'hidden',
    };
}

/** La font-family effettiva di un elemento, per misurare con la sua. */
export function famigliaDi(elemento) {
    if (!elemento) return 'sans-serif';

    return window.getComputedStyle(elemento).fontFamily || 'sans-serif';
}
