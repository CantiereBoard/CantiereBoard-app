<?php

namespace App\Services;

use App\Models\Verbale;

/**
 * Il corpo della mail con cui parte un verbale.
 *
 * ## Perché è configurabile
 *
 * Quella mail è la voce dello studio verso committenti e imprese, e ogni studio
 * ha il suo modo di scrivere: chi dà del lei, chi ricorda i termini per le
 * osservazioni, chi mette il numero di commessa. Un testo fisso nel codice
 * costringerebbe tutti allo stesso, e chi non ci si ritrova finirebbe per
 * mandare i verbali a mano da Outlook — cioè fuori dal programma, dove non
 * restano.
 *
 * ## Perché i segnaposti e non un editor completo
 *
 * Le parti che cambiano sono poche e sempre le stesse: il cantiere, la data,
 * chi c'era. `{{cantiere}}` si scrive senza sapere niente, si legge nel testo
 * anche da spento, e non può rompersi. Un editor con i campi trascinabili
 * costerebbe dieci volte tanto per lo stesso risultato.
 *
 * Un segnaposto sconosciuto **resta scritto com'è** invece di sparire: chi
 * batte `{{cantiere_nome}}` deve vederlo nell'anteprima e correggersi, non
 * ritrovarsi una riga monca in una mail già partita.
 *
 * ## Il testo è di chi lo scrive, l'HTML no
 *
 * Quello che si sostituisce finisce in una mail HTML, e i valori arrivano da
 * dati inseriti da persone: nomi di imprese, titoli di verbali. La sostituzione
 * qui produce **testo semplice**, e a trasformarlo in HTML — con l'escatura e i
 * ritorni a capo — ci pensa la vista. Nessun pezzo di questo file scrive tag.
 */
class TestoMailVerbale
{
    /** La chiave sotto cui il testo sta nelle impostazioni dell'organizzazione. */
    public const CHIAVE = 'corpo_mail_verbale';

    /**
     * I segnaposti, con la spiegazione che compare nelle impostazioni.
     *
     * L'ordine è quello in cui si usano scrivendo, non quello alfabetico.
     *
     * @return array<string, string>
     */
    public static function segnaposti(): array
    {
        return [
            'cantiere' => 'Nome del cantiere',
            'codice_cantiere' => 'Codice della commessa, se c\'è',
            'indirizzo_cantiere' => 'Indirizzo del cantiere',
            'data_verbale' => 'Data del verbale (gg/mm/aaaa)',
            'titolo' => 'Titolo del verbale, se c\'è',
            'provvedimento' => 'Sui provvedimenti del CSE, quale: «contestazione scritta», «sospensione per pericolo grave e imminente», …',
            'committente' => 'Nome del committente',
            'direttore_lavori' => 'Nome del direttore lavori',
            'cse' => 'Nome del coordinatore per l\'esecuzione',
            'rup' => 'Nome del RUP, nei lavori pubblici',
            'imprese_presenti' => 'Elenco delle imprese presenti, separate da virgola',
            'artigiani_presenti' => 'Elenco degli artigiani presenti',
            'autore' => 'Chi ha scritto il verbale',
            'organizzazione' => 'Nome del tuo studio',
            'oggi' => 'La data di oggi (gg/mm/aaaa)',
        ];
    }

    /**
     * Il testo di partenza, quello che si trova nelle impostazioni la prima
     * volta e a cui si torna con «ripristina».
     *
     * Cambia con la specie di verbale perché cambia chi lo riceve e perché:
     * un sopralluogo va al coordinatore e parla di sicurezza, un verbale di
     * cantiere va al committente e parla di lavori.
     */
    public static function predefinito(string $tipo): string
    {
        // Un provvedimento del CSE è un atto, non un resoconto: la mail dice
        // che cos'è e rimanda al documento, che ha la formula e la firma.
        if ($tipo === Verbale::PROVVEDIMENTO) {
            return "Buongiorno,\n\n"
                ."in allegato la {{provvedimento}} del {{data_verbale}} "
                ."relativa al cantiere {{cantiere}}.\n\n"
                ."Si prega di prenderne visione e di dare riscontro scritto.\n\n"
                ."{{autore}}\n"
                ."Coordinatore per la sicurezza in fase di esecuzione\n"
                .'{{organizzazione}}';
        }

        if ($tipo === Verbale::CANTIERE) {
            return "Buongiorno,\n\n"
                ."in allegato il verbale della riunione di cantiere del {{data_verbale}} "
                ."relativo al cantiere {{cantiere}}.\n\n"
                ."Presenti: {{imprese_presenti}}\n\n"
                ."Restiamo a disposizione per ogni chiarimento.\n\n"
                ."{{autore}}\n"
                .'{{organizzazione}}';
        }

        return "Buongiorno,\n\n"
            ."in allegato il verbale di sopralluogo del {{data_verbale}} "
            ."relativo al cantiere {{cantiere}}.\n\n"
            ."Si invitano le imprese a prendere visione di quanto rilevato e a dare "
            ."riscontro delle azioni intraprese.\n\n"
            ."{{autore}}\n"
            .'{{organizzazione}}';
    }

    /**
     * Il testo configurato per questa specie di verbale, o quello predefinito.
     *
     * Un testo svuotato torna al predefinito invece di mandare una mail senza
     * corpo: una mail con solo un allegato finisce nello spam e non dice
     * nemmeno di cosa si tratta.
     */
    public function configurato(Verbale $verbale): string
    {
        $testi = $verbale->cantiere?->organization?->impostazione(self::CHIAVE, []) ?? [];
        $suo = is_array($testi) ? trim((string) ($testi[$verbale->tipo] ?? '')) : '';

        return $suo !== '' ? $suo : self::predefinito($verbale->tipo);
    }

    /** Il corpo pronto: il testo dello studio con i segnaposti sostituiti. */
    public function componi(Verbale $verbale): string
    {
        return $this->sostituisci($this->configurato($verbale), $verbale);
    }

    /**
     * Sostituisce i segnaposti in un testo qualunque.
     *
     * Serve anche all'anteprima delle impostazioni, che mostra il testo con
     * dei valori d'esempio invece che con quelli di un verbale vero.
     *
     * @param  array<string, string>  $valori
     */
    public function sostituisci(string $testo, ?Verbale $verbale = null, array $valori = []): string
    {
        $valori = $valori ?: ($verbale ? $this->valori($verbale) : []);

        return preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/i',
            // Un segnaposto che non esiste resta scritto com'è: chi ha sbagliato
            // a batterlo lo vede nell'anteprima invece che in una mail partita.
            fn (array $trovato) => $valori[strtolower($trovato[1])] ?? $trovato[0],
            $testo
        ) ?? $testo;
    }

    /**
     * Cosa vale ogni segnaposto per questo verbale.
     *
     * Un valore che non c'è diventa stringa vuota e non «null» scritto in
     * mezzo alla frase: un cantiere senza codice deve dare una riga senza
     * codice, non una riga con un errore dentro.
     *
     * @return array<string, string>
     */
    public function valori(Verbale $verbale): array
    {
        $cantiere = $verbale->cantiere;

        return [
            'cantiere' => (string) ($cantiere?->nome ?? ''),
            'codice_cantiere' => (string) ($cantiere?->codice ?? ''),
            'indirizzo_cantiere' => (string) ($cantiere?->indirizzo ?? ''),
            'data_verbale' => $verbale->data_verbale?->format('d/m/Y') ?? '',
            'titolo' => (string) ($verbale->titolo ?? ''),
            'provvedimento' => $verbale->isProvvedimento() ? mb_strtolower(\App\Support\ProvvedimentiCse::nome($verbale->provvedimento)) : '',
            'committente' => (string) ($cantiere?->committente ?? ''),
            'direttore_lavori' => (string) ($cantiere?->direttore_lavori_nome ?? ''),
            'cse' => (string) ($cantiere?->cse_nome ?? ''),
            'rup' => (string) ($cantiere?->lavoro_pubblico ? ($cantiere->rup_nome ?? '') : ''),
            'imprese_presenti' => $verbale->impresePresenti->pluck('ragione_sociale')->join(', '),
            'artigiani_presenti' => $verbale->artigianiPresenti
                ->map(fn ($a) => trim("{$a->cognome} {$a->nome}"))
                ->join(', '),
            'autore' => (string) ($verbale->creatore?->name ?? ''),
            'organizzazione' => (string) ($cantiere?->organization?->nome ?? ''),
            'oggi' => now()->format('d/m/Y'),
        ];
    }

    /**
     * Valori finti per l'anteprima nelle impostazioni.
     *
     * Non si prende un verbale vero: le impostazioni si aprono anche quando di
     * verbali non ce n'è ancora nessuno, ed è proprio allora che uno scrive il
     * testo.
     *
     * @return array<string, string>
     */
    public static function esempio(string $organizzazione = ''): array
    {
        return [
            'cantiere' => 'Via Roma 12',
            'codice_cantiere' => '2026-014',
            'indirizzo_cantiere' => 'Via Roma 12, Bergamo',
            'data_verbale' => now()->format('d/m/Y'),
            'titolo' => 'Sopralluogo settimanale',
            'provvedimento' => 'contestazione scritta',
            'committente' => 'Condominio Via Roma 12',
            'direttore_lavori' => 'Ing. Mario Rossi',
            'cse' => 'Arch. Laura Bianchi',
            'rup' => 'Ing. Paolo Neri',
            'imprese_presenti' => 'Edilcostruzioni Srl, Impianti Verdi Snc',
            'artigiani_presenti' => 'Bruno Ferrari',
            'autore' => 'Fosco',
            'organizzazione' => $organizzazione ?: 'Studio tecnico',
            'oggi' => now()->format('d/m/Y'),
        ];
    }
}
