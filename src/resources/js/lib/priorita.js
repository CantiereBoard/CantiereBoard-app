/**
 * La priorità di una cosa da fare in studio: alta, media o bassa.
 *
 * Sta qui e non dentro un componente perché la stessa scala compare in tre
 * posti — la scheda del cantiere, la dashboard e l'archivio esportato — e tre
 * copie dello stesso elenco divergono al primo ritocco: basta che una dica
 * «Alta» e un'altra «Urgente» perché sembrino due cose diverse.
 *
 * L'ordine è quello di importanza, non quello alfabetico: è anche l'ordine in
 * cui si ordina l'elenco, e il posto di ciascuna nell'array è il suo peso.
 */
export const PRIORITA = [
    { chiave: 'alta', nome: 'Alta', pallino: '🔴', classe: 'priorita-alta' },
    { chiave: 'media', nome: 'Media', pallino: '🟠', classe: 'priorita-media' },
    { chiave: 'bassa', nome: 'Bassa', pallino: '⚪', classe: 'priorita-bassa' },
];

/** Quella di chi non sceglie: come il valore predefinito del server. */
export const PRIORITA_PREDEFINITA = 'media';

export function priorita(chiave) {
    return PRIORITA.find((p) => p.chiave === chiave) ?? null;
}

/**
 * Quanto conta, come numero: 0 è la più urgente.
 *
 * Una voce senza priorità — quelle di cantiere — finisce in fondo invece di
 * rompere il confronto.
 */
export function pesoPriorita(chiave) {
    const posto = PRIORITA.findIndex((p) => p.chiave === chiave);

    return posto === -1 ? PRIORITA.length : posto;
}
