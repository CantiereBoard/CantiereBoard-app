<?php

namespace App\Support;

use App\Models\Cantiere;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * I limiti che il piano di un'organizzazione mette a utenti e cantieri.
 *
 * Un posto solo che sa leggerli (`config/piani.php`), così chi crea un utente
 * o un cantiere chiede «c'è posto?» e non deve sapere quale piano lo dice.
 */
final class Piani
{
    public const UTENTI = 'utenti';

    public const CANTIERI = 'cantieri';

    /** I dati del piano dell'organizzazione, o null se il suo piano non ha limiti. */
    public static function di(?Organization $organizzazione): ?array
    {
        $piano = $organizzazione?->piano;

        if ($piano === null || $piano === '') {
            return null;
        }

        $definito = config("piani.piani.{$piano}");

        return is_array($definito) ? $definito : null;
    }

    /** Quanti `$risorsa` può avere lo studio, o null se nessun limite. */
    public static function limite(?Organization $organizzazione, string $risorsa): ?int
    {
        $valore = self::di($organizzazione)[$risorsa] ?? null;

        return is_numeric($valore) ? (int) $valore : null;
    }

    /** Quanti `$risorsa` lo studio ha già. */
    public static function inUso(Organization $organizzazione, string $risorsa): int
    {
        return match ($risorsa) {
            // User non ha lo scope del tenant; Cantiere sì, e va tolto: chi
            // conta può essere il superadmin, che guarda un altro studio.
            self::UTENTI => User::query()->where('organization_id', $organizzazione->id)->count(),
            self::CANTIERI => Cantiere::senzaFiltroOrganizzazione()->where('organization_id', $organizzazione->id)->count(),
        };
    }

    /**
     * Ferma con un 422 chi sta per aggiungere un `$risorsa` oltre il limite.
     *
     * Un errore di validazione e non un 403: l'operazione è permessa, è il
     * piano a non avere più posto, e il messaggio deve arrivare nel modulo
     * dove l'utente l'ha chiesta, come ogni altro campo che non va.
     */
    public static function assicuraPosto(?Organization $organizzazione, string $risorsa): void
    {
        $limite = self::limite($organizzazione, $risorsa);

        if ($limite === null || self::inUso($organizzazione, $risorsa) < $limite) {
            return;
        }

        $nome = self::di($organizzazione)['nome'] ?? $organizzazione->piano;

        $quanti = match ($risorsa) {
            self::UTENTI => $limite === 1 ? 'un solo utente' : "al massimo {$limite} utenti",
            self::CANTIERI => $limite === 1 ? 'un solo cantiere' : "al massimo {$limite} cantieri",
        };

        throw ValidationException::withMessages([
            'piano' => ["Il piano {$nome} comprende {$quanti}: per aggiungerne un altro serve un piano superiore."],
        ]);
    }

    /**
     * I piani configurati, per la tendina del pannello Organizzazioni.
     *
     * @return list<array{chiave: string, nome: string, descrizione: ?string, utenti: ?int, cantieri: ?int, tutti_i_moduli: bool}>
     */
    public static function elenco(): array
    {
        $piani = [];

        foreach ((array) config('piani.piani', []) as $chiave => $piano) {
            if (! is_array($piano)) {
                continue;
            }

            $piani[] = [
                'chiave' => (string) $chiave,
                'nome' => (string) ($piano['nome'] ?? $chiave),
                'descrizione' => $piano['descrizione'] ?? null,
                'utenti' => is_numeric($piano[self::UTENTI] ?? null) ? (int) $piano[self::UTENTI] : null,
                'cantieri' => is_numeric($piano[self::CANTIERI] ?? null) ? (int) $piano[self::CANTIERI] : null,
                'tutti_i_moduli' => (bool) ($piano['tutti_i_moduli'] ?? false),
            ];
        }

        return $piani;
    }

    /** Le chiavi dei piani configurati. @return list<string> */
    public static function chiavi(): array
    {
        return array_column(self::elenco(), 'chiave');
    }

    /** Se l'iscrizione autonoma è aperta su questa installazione. */
    public static function iscrizioneAperta(): bool
    {
        return (bool) config('piani.iscrizione_aperta') && ! Demo::attiva();
    }
}
