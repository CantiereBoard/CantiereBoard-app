<?php

namespace App\Support;

/**
 * Da un nome scritto di seguito a titolo, nome e cognome.
 *
 * Serve ogni volta che un campo solo deve diventare i due dell'anagrafica: il
 * nome di un utente che diventa un tecnico, la ragione sociale di un'impresa
 * che diventa un artigiano. È un'ipotesi, non una regola — «Ing. Mario Rossi»
 * si divide bene, «Edil Rossi & Figli snc» no — e infatti chi la usa la propone
 * all'utente invece di applicarla in silenzio.
 */
class Nomi
{
    /** I titoli che in cantiere precedono un nome, e che non sono il nome. */
    public const TITOLI = ['ing', 'arch', 'geom', 'dott', 'dr', 'prof', 'avv', 'p.i', 'perito', 'sig'];

    /**
     * La prima parola fa il nome e il resto il cognome; con una parola sola
     * diventa tutta cognome, che è dove si cerca in un elenco.
     *
     * @return array{0: string, 1: string, 2: string} titolo, nome, cognome
     */
    public static function scomponi(string $completo): array
    {
        $parti = preg_split('/\s+/', trim($completo), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $titolo = '';

        if (count($parti) > 1 && in_array(mb_strtolower(rtrim($parti[0], '.')), self::TITOLI, true)) {
            $titolo = array_shift($parti);
        }

        if ($parti === []) {
            return [$titolo, '', ''];
        }

        if (count($parti) === 1) {
            return [$titolo, '', $parti[0]];
        }

        return [$titolo, array_shift($parti), implode(' ', $parti)];
    }
}
