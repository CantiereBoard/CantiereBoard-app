import { createI18n } from 'vue-i18n';
import it from './it.json';
import en from './en.json';

/**
 * Le lingue dell'interfaccia. Come aggiungerne una o correggere una
 * traduzione: docs/traduzioni.md.
 *
 * ## L'italiano è la lingua di partenza
 *
 * Il portale è nato in italiano e il testo si scrive prima lì: `it.json` è
 * l'elenco completo delle chiavi, e ogni altra lingua lo traduce. Una chiave
 * che manca in `en.json` si mostra in italiano (`fallbackLocale`): una frase
 * ancora da tradurre resta leggibile invece di comparire come
 * `nav.dashboard`, e la traduzione può andare avanti un pezzo alla volta.
 *
 * Le pagine non ancora passate per `t()` hanno l'italiano scritto dentro il
 * componente: restano in italiano in ogni lingua finché qualcuno non le
 * porta qui. Quali sono lo dice docs/traduzioni.md.
 *
 * ## Chiavi, non frasi
 *
 * Le chiavi dicono dove sta il testo (`nav.cantieri`, `login.accedi`), non
 * lo ripetono: chi corregge la frase italiana non deve toccare il codice né
 * le altre lingue, e vue-i18n darebbe un significato a `@`, `|` e `{}` dentro
 * una chiave.
 *
 * ## Dove si ricorda la scelta
 *
 * Nel browser (`localStorage`), non sull'utente. È una preferenza di chi usa
 * quel dispositivo, vale già sulla pagina di accesso — prima di sapere chi
 * sei — e non chiede una colonna nuova da portarsi dietro nello spostamento
 * fra studi e nell'archivio esportato. Al primo accesso si parte dalla lingua
 * del browser, se è fra quelle disponibili.
 */

/** codice => nome della lingua scritto nella lingua stessa, come lo cerca chi la parla. */
export const LINGUE = {
    it: 'Italiano',
    en: 'English',
};

const CHIAVE = 'cb.lingua';

function linguaIniziale() {
    try {
        const scelta = localStorage.getItem(CHIAVE);
        if (scelta && LINGUE[scelta]) return scelta;
    } catch {
        // Senza memoria del browser si parte dalla lingua del browser.
    }

    for (const l of navigator.languages ?? [navigator.language]) {
        const codice = String(l ?? '').slice(0, 2).toLowerCase();
        if (LINGUE[codice]) return codice;
    }

    return 'it';
}

const iniziale = linguaIniziale();

export const i18n = createI18n({
    legacy: false,
    locale: iniziale,
    fallbackLocale: 'it',
    messages: { it, en },
    // Il ripiego sull'italiano è voluto (vedi sopra): non va annunciato in
    // console a ogni frase non ancora tradotta.
    fallbackWarn: false,
    missingWarn: import.meta.env.DEV,
});

document.documentElement.lang = iniziale;

/** La lingua attiva, per chi non sta in un componente (lib/api.js). */
export function linguaAttiva() {
    return i18n.global.locale.value;
}

export function cambiaLingua(codice) {
    if (!LINGUE[codice]) return;

    i18n.global.locale.value = codice;
    document.documentElement.lang = codice;

    try {
        localStorage.setItem(CHIAVE, codice);
    } catch {
        // Vale fino alla chiusura della pagina.
    }
}
