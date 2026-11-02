/**
 * Confrontare e evidenziare una parola cercata, senza badare a maiuscole e
 * accenti.
 *
 * Il database confronta così (la collazione di MariaDB): «perche» trova
 * «perché», «ROSSI» trova «Rossi». Qui si fa lo stesso, perché la pagina deve
 * evidenziare esattamente quello che il server ha trovato — una parola trovata
 * e poi non segnata sembra un errore della ricerca.
 */

/** Un carattere senza accento e in minuscolo, se resta lungo uguale. */
function piegaCarattere(c) {
    const piegato = c.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

    // «ß» in minuscolo resta sé stesso, ma certi caratteri cambiano lunghezza:
    // allora si tiene l'originale, così le posizioni nel testo piegato sono le
    // stesse di quello vero e l'evidenziazione cade al posto giusto.
    return piegato.length === c.length ? piegato : c;
}

/** Il testo intero piegato, carattere per carattere. */
export function piega(testo) {
    return Array.from(String(testo ?? ''), piegaCarattere).join('');
}

/** Se `testo` contiene `termine`, alla maniera del database. */
export function contiene(testo, termine) {
    const t = piega(termine).trim();

    return t !== '' && piega(testo).includes(t);
}

/**
 * Il testo spezzato in pezzi, con segnati quelli che corrispondono al termine.
 *
 * Pezzi e non HTML: il testo viene da un verbale o da un PDF, cioè da chiunque,
 * e passarlo da `v-html` per aggiungere un `<mark>` vorrebbe dire fidarsi di
 * lui.
 *
 * @returns {{ testo: string, trovato: boolean }[]}
 */
export function pezzi(testo, termine) {
    const originale = String(testo ?? '');
    const cercato = piega(termine).trim();

    if (cercato === '' || originale === '') {
        return [{ testo: originale, trovato: false }];
    }

    // Per unità UTF-16, come le posizioni di `indexOf`: `piega` lavora per
    // carattere ma tiene la lunghezza, quindi gli indici coincidono.
    const piegato = piega(originale);
    const risultato = [];
    let da = 0;
    let dove = piegato.indexOf(cercato);

    while (dove !== -1) {
        if (dove > da) risultato.push({ testo: originale.slice(da, dove), trovato: false });
        risultato.push({ testo: originale.slice(dove, dove + cercato.length), trovato: true });
        da = dove + cercato.length;
        dove = piegato.indexOf(cercato, da);
    }

    if (da < originale.length) risultato.push({ testo: originale.slice(da), trovato: false });

    return risultato;
}
