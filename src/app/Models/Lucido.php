<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un foglio di appunti presi a mano sopra una tavola.
 *
 * Il nome è quello del mestiere: il lucido è il foglio trasparente che si posa
 * sopra il disegno per segnarci sopra senza toccarlo. Qui vale alla lettera —
 * il DXF non viene modificato, i tratti stanno in un'altra tabella e si
 * accendono e si spengono a piacere.
 *
 * I permessi sono quelli del disegno, che sono quelli del cantiere: chi vede il
 * cantiere legge gli appunti, chi può scriverci ne salva di nuovi. Chi ha la
 * sola lettura può comunque annotare, ma sul foglio di sessione, che resta nel
 * suo browser e non passa mai di qui.
 */
class Lucido extends Model
{
    use HasFactory;

    /** L'inflector inglese da «Lucido» ricaverebbe `lucidos`. */
    protected $table = 'lucidi';

    protected $fillable = ['disegno_id', 'user_id', 'nome', 'tratti'];

    /**
     * I segni del foglio, **sempre in fila**: una lista, nell'ordine in cui
     * sono stati scritti.
     *
     * Non è scontato. `validated()` ricompone l'elenco seguendo le regole, e
     * la prima, `tipo`, ce l'hanno solo testi e quote: un tratto a mano seguito
     * da un testo usciva come `{"1": testo, "0": tratto}`. Salvato così era un
     * oggetto e non un array, e il visualizzatore, riaprendo la tavola, si
     * fermava su `tratti.map`. Lo si rimette in fila qui, all'entrata e
     * all'uscita, così vale per chiunque scriva un foglio e anche per quelli
     * già salvati storti.
     */
    protected function tratti(): Attribute
    {
        return Attribute::make(
            get: fn ($valore) => self::inFila(is_string($valore) ? json_decode($valore, true) : $valore),
            set: fn ($valore) => json_encode(self::inFila($valore)),
        );
    }

    /**
     * Un elenco di segni rimesso in fila per indice.
     *
     * @return list<mixed>
     */
    public static function inFila($segni): array
    {
        if (! is_array($segni)) {
            return [];
        }

        ksort($segni, SORT_NUMERIC);

        return array_values($segni);
    }

    /**
     * Il disegno resta fuori dal JSON anche quando è caricato.
     *
     * I controlli sui permessi lo tirano dentro per forza — `isVisibleTo`
     * chiede al disegno, che chiede al cantiere — e senza questa riga salvare
     * un foglio si porterebbe indietro la tavola intera, cantiere compreso, in
     * una risposta che doveva contenere degli appunti.
     */
    protected $hidden = ['disegno_id', 'user_id', 'disegno'];

    /** Chi l'ha scritto, come per i disegni: solo il nome, non l'utente intero. */
    protected $appends = ['scritto_da'];

    public function disegno(): BelongsTo
    {
        return $this->belongsTo(Disegno::class);
    }

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function getScrittoDaAttribute(): ?string
    {
        return $this->utente?->name;
    }

    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->disegno?->isVisibleTo($user);
    }
}
