<?php

namespace App\Models\Concerns;

use App\Models\IndirizzoEmail;
use App\Models\Referente;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Più indirizzi email e più referenti: imprese, artigiani e tecnici.
 *
 * Tre anagrafiche con lo stesso bisogno, quindi una sola implementazione — le
 * relazioni, il salvataggio dal modulo, la pulizia quando la scheda se ne va.
 */
trait HaContatti
{
    /**
     * Le righe dei contatti non hanno una foreign key — sono polimorfe — e
     * quindi non se ne vanno da sole con l'anagrafica.
     */
    protected static function bootHaContatti(): void
    {
        static::deleting(function ($modello): void {
            $modello->indirizziEmail()->delete();
            $modello->referenti()->delete();
        });
    }

    public function indirizziEmail(): MorphMany
    {
        return $this->morphMany(IndirizzoEmail::class, 'contattabile')->orderBy('ordine')->orderBy('id');
    }

    public function referenti(): MorphMany
    {
        return $this->morphMany(Referente::class, 'contattabile')->orderBy('ordine')->orderBy('id');
    }

    /**
     * Tutti gli indirizzi, nell'ordine in cui sono stati scritti.
     *
     * @return list<string>
     */
    public function indirizzi(): array
    {
        return $this->indirizziEmail->pluck('email')->values()->all();
    }

    /**
     * Il primo indirizzo: quello da mostrare quando lo spazio è di una riga.
     *
     * Non è «l'indirizzo» dell'anagrafica — gli altri contano allo stesso modo —
     * è solo quello che si legge per primo.
     */
    public function emailPrincipale(): ?string
    {
        return $this->indirizziEmail->first()?->email;
    }

    /** Le regole di validazione dei contatti, uguali per le tre anagrafiche. */
    public static function regoleContatti(): array
    {
        return [
            'indirizzi_email' => ['sometimes', 'array', 'max:20'],
            'indirizzi_email.*.email' => ['required', 'email', 'max:255'],
            'indirizzi_email.*.etichetta' => ['nullable', 'string', 'max:60'],
            'referenti' => ['sometimes', 'array', 'max:20'],
            'referenti.*.nome' => ['nullable', 'string', 'max:255'],
            'referenti.*.ruolo' => ['nullable', 'string', 'max:60'],
            'referenti.*.telefono' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Rifà email e referenti con quelli arrivati dal modulo.
     *
     * Si riscrivono per intero: il modulo manda sempre l'elenco completo, e
     * tenere traccia di cosa è stato aggiunto, tolto o spostato non darebbe
     * niente in cambio. Un campo che non arriva non si tocca — un aggiornamento
     * parziale non deve svuotare i contatti per omissione.
     *
     * Un indirizzo ripetuto si tiene una volta, e un referente senza né nome né
     * telefono è una riga lasciata vuota nel modulo: non si salva.
     */
    public function sincronizzaContatti(array $dati): void
    {
        if (array_key_exists('indirizzi_email', $dati)) {
            $visti = [];
            $righe = [];

            foreach ($dati['indirizzi_email'] ?? [] as $voce) {
                $email = trim((string) $voce['email']);
                $chiave = mb_strtolower($email);

                if ($email === '' || isset($visti[$chiave])) {
                    continue;
                }

                $visti[$chiave] = true;
                $righe[] = ['email' => $email, 'etichetta' => trim((string) ($voce['etichetta'] ?? '')) ?: null, 'ordine' => count($righe)];
            }

            $this->indirizziEmail()->delete();
            $this->indirizziEmail()->createMany($righe);
        }

        if (array_key_exists('referenti', $dati)) {
            $righe = [];

            foreach ($dati['referenti'] ?? [] as $voce) {
                $nome = trim((string) ($voce['nome'] ?? ''));
                $telefono = trim((string) ($voce['telefono'] ?? ''));

                if ($nome === '' && $telefono === '') {
                    continue;
                }

                $righe[] = [
                    'nome' => $nome ?: null,
                    'ruolo' => trim((string) ($voce['ruolo'] ?? '')) ?: null,
                    'telefono' => $telefono ?: null,
                    'ordine' => count($righe),
                ];
            }

            $this->referenti()->delete();
            $this->referenti()->createMany($righe);
        }

        $this->unsetRelation('indirizziEmail');
        $this->unsetRelation('referenti');
    }
}
