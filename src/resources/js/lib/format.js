// Formattazione date in italiano (gg/mm/aaaa).
// Accetta sia "YYYY-MM-DD" sia un ISO datetime "YYYY-MM-DDTHH:MM:SSZ".
export function formatData(d) {
    if (!d) return '';
    const [y, m, g] = String(d).slice(0, 10).split('-');
    if (!y || !m || !g) return d;
    return `${g}/${m}/${y}`;
}

/**
 * Importi in euro, formato italiano.
 *
 * `null` non è zero: una lavorazione senza importo è una di cui non si sa
 * ancora quanto vale, e scrivere «0,00 €» racconterebbe una bugia precisa.
 */
export function formatEuro(valore, { seVuoto = '—' } = {}) {
    if (valore === null || valore === undefined || valore === '') return seVuoto;

    return new Intl.NumberFormat('it-IT', {
        style: 'currency',
        currency: 'EUR',
        maximumFractionDigits: 2,
    }).format(Number(valore));
}

/**
 * Dimensione di un file, con l'unità che le sta bene.
 *
 * Sui disegni serve: 700 kB e 40 MB sono due cose diverse quando si è in
 * cantiere con la rete del telefono, e «41.943.040 byte» non lo legge nessuno.
 */
export function formatDimensione(byte) {
    if (byte === null || byte === undefined || byte === '') return '';

    const unita = ['B', 'kB', 'MB', 'GB'];
    let valore = Number(byte);
    let i = 0;

    while (valore >= 1024 && i < unita.length - 1) {
        valore /= 1024;
        i += 1;
    }

    // Un decimale da MB in su: sotto sarebbe una precisione finta.
    return `${valore.toFixed(i >= 2 ? 1 : 0).replace('.', ',')} ${unita[i]}`;
}

/**
 * Data e ora in italiano: 24/08/2026, 16:31.
 *
 * Su ciò che qualcuno ha caricato o scritto la sola data non basta: in una
 * giornata di cantiere due revisioni della stessa tavola si susseguono nel giro
 * di ore, e senza l'ora non si sa quale sia l'ultima.
 */
export function formatDataOra(iso) {
    if (!iso) return '';

    return new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
}
