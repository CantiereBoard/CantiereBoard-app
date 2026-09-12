/**
 * Il vocabolario dei puntini dei documenti.
 *
 * Sta in un posto solo perché lo usano in tre: il puntino che si disegna, la
 * legenda che lo spiega, e le schermate che contano quanti ce n'è per tipo.
 * Prima ogni pagina aveva i suoi colori scritti a mano nel proprio CSS, e il
 * risultato è che volevano dire cose diverse — nella dashboard l'arancione era
 * «in scadenza», nel cantiere era «scaduto».
 *
 * Le chiavi sono quelle che manda il server (`Document::STATO_*`) e dicono il
 * **significato**, non il colore: il colore è la cosa che cambia.
 */
export const STATI_DOCUMENTO = {
    valido: {
        nome: 'Valido',
        plurale: 'Validi',
        spiegazione: 'Caricato, e la scadenza è lontana o non ce n\'è.',
    },
    in_scadenza: {
        nome: 'In scadenza',
        plurale: 'In scadenza',
        spiegazione: 'Caricato, ma scade entro trenta giorni: è il momento di rinnovarlo.',
    },
    scaduto: {
        nome: 'Scaduto',
        plurale: 'Scaduti',
        spiegazione: 'Caricato, ma la data è passata: come non averlo.',
    },
    mancante: {
        nome: 'Mancante',
        plurale: 'Mancanti',
        spiegazione: 'Obbligatorio e mai caricato.',
    },
    facoltativo: {
        nome: 'Facoltativo',
        plurale: 'Facoltativi',
        spiegazione: 'Non obbligatorio e non caricato: nessun allarme.',
    },
};

/** L'ordine in cui si leggono: dal peggio al meglio, come si guarda un elenco. */
export const ORDINE_STATI = ['mancante', 'scaduto', 'in_scadenza', 'valido', 'facoltativo'];

export function nomeStato(stato) {
    return STATI_DOCUMENTO[stato]?.nome ?? stato;
}

/**
 * Il nome al plurale, per le intestazioni di colonna e i contatori.
 *
 * Un conteggio si legge al plurale — «4 mancanti» — tranne quando vale uno, e
 * «1 scaduti» accanto a «1 mancante» è il genere di sciatteria che fa dubitare
 * anche del numero.
 */
export function nomeStatoPlurale(stato) {
    return STATI_DOCUMENTO[stato]?.plurale ?? nomeStato(stato);
}

/** «4 mancanti», «1 scaduto», «3 in scadenza». */
export function conteggioStato(quanti, stato) {
    return `${quanti} ${(quanti === 1 ? nomeStato(stato) : nomeStatoPlurale(stato)).toLowerCase()}`;
}
