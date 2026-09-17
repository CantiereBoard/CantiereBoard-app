/**
 * Come si riassumono i contatti di un'anagrafica in una cella di tabella.
 *
 * Il primo indirizzo o, se non c'è, il primo telefono, e «+2» se ce ne sono
 * altri: la colonna è stretta, e la scheda li mostra tutti. Una funzione sola
 * per imprese, artigiani e tecnici, che nelle tre pagine devono dire la stessa
 * cosa.
 */
export function riassuntoContatti(entita) {
    const indirizzi = entita?.indirizzi_email ?? [];
    const referenti = (entita?.referenti ?? []).filter((r) => r.telefono);
    const primo = indirizzi[0]?.email ?? referenti[0]?.telefono ?? null;

    if (!primo) return '—';

    const altri = indirizzi.length + referenti.length - 1;

    return altri > 0 ? `${primo} (+${altri})` : primo;
}

/** Una copia modificabile dei contatti, per il modulo di una scheda. */
export function contattiPerModulo(entita) {
    return {
        indirizzi_email: (entita?.indirizzi_email ?? []).map((r) => ({ email: r.email, etichetta: r.etichetta ?? '' })),
        referenti: (entita?.referenti ?? []).map((r) => ({ nome: r.nome ?? '', ruolo: r.ruolo ?? '', telefono: r.telefono ?? '' })),
    };
}
