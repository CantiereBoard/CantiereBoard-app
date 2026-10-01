/**
 * I contatti di un'anagrafica — indirizzi email e referenti con il loro numero
 * — nelle forme che servono alle schermate.
 *
 * Una funzione sola per imprese, artigiani e tecnici: nelle tre pagine devono
 * dire la stessa cosa, e tre copie divergerebbero al primo ritocco.
 */
/**
 * Una copia modificabile dei contatti, per il modulo di una scheda.
 *
 * Qui c'era anche `riassuntoContatti()`, che riduceva i recapiti a una stringa
 * per la cella di un elenco. È sparita quando quei recapiti sono diventati
 * cose da usare: una stringa non si può chiamare né scrivere, e il riassunto
 * lo disegna adesso `components/RiassuntoContatti.vue`.
 */
export function contattiPerModulo(entita) {
    return {
        indirizzi_email: (entita?.indirizzi_email ?? []).map((r) => ({ email: r.email, etichetta: r.etichetta ?? '' })),
        referenti: (entita?.referenti ?? []).map((r) => ({ nome: r.nome ?? '', ruolo: r.ruolo ?? '', telefono: r.telefono ?? '' })),
    };
}
