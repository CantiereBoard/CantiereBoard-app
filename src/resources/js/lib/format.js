// Formattazione date in italiano (gg/mm/aaaa).
// Accetta sia "YYYY-MM-DD" sia un ISO datetime "YYYY-MM-DDTHH:MM:SSZ".
export function formatData(d) {
    if (!d) return '';
    const [y, m, g] = String(d).slice(0, 10).split('-');
    if (!y || !m || !g) return d;
    return `${g}/${m}/${y}`;
}
