/**
 * Chi deve dire la sua prima che la tavola aperta se ne vada.
 *
 * La tavola si lascia da posti che non si conoscono fra loro: il pulsante
 * «Tutti i disegni», il menu delle versioni, le linguette del cantiere — che
 * smontano la pagina dei disegni senza passare dal router. Il visualizzatore
 * aperto si registra qui, e chi sta per toglierlo di mezzo glielo chiede.
 * Una tavola alla volta: ce n'è una sola aperta.
 */
let guardiano = null;

export function registraUscita(chiedi) {
    guardiano = chiedi;

    return () => {
        if (guardiano === chiedi) guardiano = null;
    };
}

/** Vero se si può andare: niente da perdere, o chi guarda ha detto di sì. */
export async function puoUscire() {
    return guardiano ? guardiano() : true;
}
