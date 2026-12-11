/**
 * I colori della penna, gli stessi per le tavole e per le foto.
 *
 * Quattro bastavano per una freccia, non per distinguere chi fa cosa: sopra
 * una pianta si segnano l'idraulico, l'elettricista e le demolizioni, e con
 * rosso, blu, verde e nero il quarto argomento non ha più un colore suo. Sono
 * colori pieni e lontani fra loro, che si riconoscono anche sottili e anche
 * sopra il grigio delle linee di un DXF.
 *
 * Il bianco non c'è: sopra una tavola, che ha il fondo bianco, sarebbe una
 * penna che non scrive. Le foto, che sono scure quanto chiare, lo aggiungono
 * per conto loro.
 *
 * Il server accetta qualunque `#rrggbb`: aggiungere un colore qui non chiede
 * di toccare altro, e i fogli già scritti con un colore tolto restano come sono.
 */
export const COLORI_APPUNTI = [
    { nome: 'Rosso', valore: '#d92d20' },
    { nome: 'Arancione', valore: '#f79009' },
    { nome: 'Giallo', valore: '#fdb022' },
    { nome: 'Verde', valore: '#12b76a' },
    { nome: 'Azzurro', valore: '#0ba5ec' },
    { nome: 'Blu', valore: '#1570ef' },
    { nome: 'Viola', valore: '#7a5af8' },
    { nome: 'Rosa', valore: '#ee46bc' },
    { nome: 'Marrone', valore: '#93370d' },
    { nome: 'Grigio', valore: '#667085' },
    { nome: 'Nero', valore: '#101828' },
];
