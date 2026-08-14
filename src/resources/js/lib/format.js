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
