/**
 * Il taglio delle righe per organizzazione e per proprietario.
 *
 * Sta qui e non dentro FiltroOrganizzazione.vue perché il componente disegna le
 * tendine e basta: le pagine che filtrano lato server non tagliano niente nel
 * browser, e quelle che lo fanno devono tagliare tutte allo stesso modo — una
 * pagina che confrontasse `organization_id` invece di `organizzazione.id`
 * funzionerebbe finché qualcuno non smette di serializzare quella colonna.
 *
 * `null` vuol dire «tutte»: è il valore con cui i filtri nascono e quello a cui
 * tornano quando la scelta sparisce dall'elenco.
 */
export function filtraPerOrganizzazione(voci, organizzazione = null, proprietario = null) {
    if (organizzazione === null && proprietario === null) return voci;

    return voci.filter((v) => (organizzazione === null || v.organizzazione?.id === organizzazione)
        && (proprietario === null || v.proprietario?.id === proprietario));
}
