<?php

namespace App\Models\Concerns;

/**
 * Quello che una voce della libreria e una voce di un piano hanno in comune: i
 * rischi citati per chiave e i campi propri della specie.
 *
 * Il trait esiste perché le due si copiano l'una nell'altra — dalla libreria
 * al cantiere, dal cantiere alla libreria — e le regole su cosa vale come
 * rischio o come campo devono essere le stesse dalle due parti.
 */
trait FormaDiVoce
{
    /** I campi che si copiano fra libreria e piano, così come sono. */
    public const CONTENUTO = ['nome', 'descrizione', 'rischi', 'altri_rischi', 'misure', 'campi'];

    /**
     * I rischi che il catalogo conosce, con una stima valida.
     *
     * Una chiave tolta dal catalogo o una stima fuori scala non arrivano in
     * stampa: meglio un rischio in meno che una riga senza nome.
     *
     * @return array<string, int>
     */
    public function rischiNoti(): array
    {
        $catalogo = config('psc.rischi', []);
        $stime = config('psc.stime', []);
        $rischi = [];

        // Nell'ordine del catalogo e non in quello di spunta: è l'ordine in cui
        // il lettore li ritrova da una lavorazione all'altra.
        foreach ($catalogo as $chiave => $_) {
            $stima = (int) ($this->rischi[$chiave] ?? 0);
            if (isset($stime[$stima])) {
                $rischi[$chiave] = $stima;
            }
        }

        return $rischi;
    }

    /** Il contenuto da copiare in un'altra voce. */
    public function contenuto(): array
    {
        return $this->only(self::CONTENUTO);
    }
}
