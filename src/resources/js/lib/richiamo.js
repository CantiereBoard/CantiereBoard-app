import { nextTick } from 'vue';

/**
 * Porta in vista l'elemento chiesto da un collegamento e lo fa lampeggiare.
 *
 * Serve ai collegamenti che puntano a una cosa precisa dentro un elenco — la
 * nota da cui viene una foto, la cosa da fare — dove aprire la linguetta non
 * basta: fra quaranta note quella giusta va trovata, e un elenco che si apre
 * in cima lascia a chi guarda il lavoro di cercarla.
 *
 * Se l'elemento non c'è — una voce nascosta fino a una data, una nota tolta
 * nel frattempo — non succede niente: la linguetta giusta è comunque aperta.
 */
export async function richiama(selettore) {
    await nextTick();

    const elemento = document.querySelector(selettore);

    if (!elemento) return;

    // Le voci fatte o rinviate stanno in una sezione chiusa: la si apre.
    let sezione = elemento.closest('details');
    while (sezione) {
        sezione.open = true;
        sezione = sezione.parentElement?.closest('details');
    }

    elemento.scrollIntoView({ block: 'center', behavior: 'smooth' });
    elemento.classList.add('richiamata');
    window.setTimeout(() => elemento.classList.remove('richiamata'), 2600);
}
