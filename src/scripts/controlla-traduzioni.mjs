#!/usr/bin/env node
/**
 * Confronta ogni lingua con l'italiano, che è l'elenco completo delle chiavi
 * (vedi resources/js/i18n/index.js e docs/traduzioni.md).
 *
 *   npm run traduzioni            riepilogo per lingua
 *   npm run traduzioni -- en      le frasi ancora da tradurre in inglese
 *
 * Una frase **mancante** non è un errore: si mostra in italiano finché
 * qualcuno non la traduce. Sono errori, e fanno uscire con 1:
 *
 * - una chiave che in italiano non c'è più (refuso, o testo tolto dal
 *   codice): nessuno la mostrerebbe mai, e chi la traduce lavora a vuoto;
 * - segnaposti diversi dall'italiano: «{ora}» tradotto in «{time}» fa
 *   comparire la parola fra graffe invece dell'ora.
 *
 * Niente dipendenze: deve girare con il solo Node, anche fuori dal container.
 */
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const cartella = join(dirname(fileURLToPath(import.meta.url)), '..', 'resources', 'js', 'i18n');

/** { 'nav.cantieri': 'Cantieri', ... } da un oggetto annidato. */
function appiattisci(oggetto, prefisso = '', dove = {}) {
    for (const [chiave, valore] of Object.entries(oggetto)) {
        const piena = prefisso ? `${prefisso}.${chiave}` : chiave;
        if (valore !== null && typeof valore === 'object') appiattisci(valore, piena, dove);
        else dove[piena] = String(valore);
    }

    return dove;
}

const leggi = (lingua) => appiattisci(JSON.parse(readFileSync(join(cartella, `${lingua}.json`), 'utf8')));
const segnaposti = (frase) => [...frase.matchAll(/\{\s*([\w.]+)\s*\}/g)].map((m) => m[1]).sort().join(',');

const italiano = leggi('it');
const chiavi = Object.keys(italiano);
const lingue = readdirSync(cartella).filter((f) => f.endsWith('.json') && f !== 'it.json').map((f) => f.slice(0, -5));
const sola = process.argv[2];
let errori = 0;

console.log(`Italiano (lingua di partenza): ${chiavi.length} frasi.\n`);

for (const lingua of lingue) {
    if (sola && lingua !== sola) continue;

    const tradotte = leggi(lingua);
    const mancanti = chiavi.filter((k) => !(k in tradotte) || tradotte[k].trim() === '');
    const inPiu = Object.keys(tradotte).filter((k) => !(k in italiano));
    const segnapostiDiversi = chiavi.filter((k) => k in tradotte && tradotte[k].trim() !== '' && segnaposti(tradotte[k]) !== segnaposti(italiano[k]));
    const percentuale = Math.floor(((chiavi.length - mancanti.length) / chiavi.length) * 100);

    console.log(`${lingua}: ${percentuale}% (${chiavi.length - mancanti.length} di ${chiavi.length})`);

    for (const k of inPiu) console.log(`  ERRORE  ${k}: non esiste in it.json`);
    for (const k of segnapostiDiversi) {
        console.log(`  ERRORE  ${k}: segnaposti {${segnaposti(tradotte[k])}} invece di {${segnaposti(italiano[k])}}`);
    }
    errori += inPiu.length + segnapostiDiversi.length;

    if (sola) {
        for (const k of mancanti) console.log(`  da tradurre  ${k}: ${italiano[k]}`);
    } else if (mancanti.length) {
        console.log(`  ${mancanti.length} da tradurre: npm run traduzioni -- ${lingua}`);
    }
}

process.exit(errori ? 1 : 0);
