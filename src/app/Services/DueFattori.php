<?php

namespace App\Services;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Str;

/**
 * La verifica in due passaggi di un utente: preparare, attivare, controllare
 * un codice, spegnere.
 *
 * Un posto solo per la domanda «questo codice apre?», perché la fanno in tre:
 * l'accesso, chi la spegne e chi rigenera i codici di riserva. Tre risposte
 * scritte a mano sono il modo in cui una delle tre finisce per accettare un
 * codice già usato.
 */
final class DueFattori
{
    /** Quanti codici di riserva: abbastanza per un anno di telefoni persi. */
    public const CODICI_RISERVA = 10;

    public static function attiva(User $utente): bool
    {
        return $utente->due_fattori_attivo_dal !== null && $utente->due_fattori_segreto !== null;
    }

    /**
     * Un seme nuovo, ancora spento: l'accesso non chiede niente finché
     * l'utente non ha dimostrato con un codice di averlo nell'app.
     */
    public static function prepara(User $utente): string
    {
        $segreto = Totp::nuovoSegreto();

        $utente->forceFill([
            'due_fattori_segreto' => $segreto,
            'due_fattori_attivo_dal' => null,
            'due_fattori_ultimo_passo' => null,
            'due_fattori_riserva' => null,
        ])->save();

        return $segreto;
    }

    /**
     * Accende la verifica se il codice è giusto, e restituisce i codici di
     * riserva in chiaro — l'unica volta che esistono così.
     *
     * @return list<string>|null null se il codice non va
     */
    public static function conferma(User $utente, string $codice): ?array
    {
        if ($utente->due_fattori_segreto === null || self::attiva($utente)) {
            return null;
        }

        $passo = Totp::verifica($utente->due_fattori_segreto, self::pulisci($codice));
        if ($passo === null) {
            return null;
        }

        $utente->forceFill([
            'due_fattori_attivo_dal' => now(),
            'due_fattori_ultimo_passo' => $passo,
        ])->save();

        return self::nuoviCodiciRiserva($utente);
    }

    /**
     * Se il codice apre: un codice dell'app non ancora usato, o uno di
     * riserva, che da quel momento non vale più.
     */
    public static function verifica(User $utente, ?string $codice): bool
    {
        if (! self::attiva($utente) || $codice === null) {
            return false;
        }

        $codice = self::pulisci($codice);

        $passo = Totp::verifica($utente->due_fattori_segreto, $codice, $utente->due_fattori_ultimo_passo);
        if ($passo !== null) {
            $utente->forceFill(['due_fattori_ultimo_passo' => $passo])->save();

            return true;
        }

        $riserva = self::riserva($utente);
        $hash = self::impronta($codice);
        foreach ($riserva as $n => $salvato) {
            if (hash_equals($salvato, $hash)) {
                unset($riserva[$n]);
                $utente->forceFill(['due_fattori_riserva' => json_encode(array_values($riserva))])->save();

                return true;
            }
        }

        return false;
    }

    /**
     * Codici di riserva nuovi al posto dei vecchi, che smettono di valere.
     *
     * @return list<string>
     */
    public static function nuoviCodiciRiserva(User $utente): array
    {
        // Dieci caratteri da un alfabeto senza i segni che si confondono
        // scrivendoli a mano (0/o, 1/l/i): circa cinquanta bit l'uno, troppi
        // da indovinare anche senza il freno dei tentativi. Per questo basta
        // conservarne lo SHA-256 e non serve bcrypt, che a ogni accesso
        // sbagliato costerebbe dieci confronti lenti.
        $alfabeto = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codici = [];
        for ($i = 0; $i < self::CODICI_RISERVA; $i++) {
            $c = '';
            for ($j = 0; $j < 10; $j++) {
                $c .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
            }
            $codici[] = substr($c, 0, 5).'-'.substr($c, 5);
        }

        $utente->forceFill([
            'due_fattori_riserva' => json_encode(array_map(fn ($c) => self::impronta(self::pulisci($c)), $codici)),
        ])->save();

        return $codici;
    }

    public static function codiciRiservaRimasti(User $utente): int
    {
        return count(self::riserva($utente));
    }

    public static function spegni(User $utente): void
    {
        $utente->forceFill([
            'due_fattori_segreto' => null,
            'due_fattori_attivo_dal' => null,
            'due_fattori_ultimo_passo' => null,
            'due_fattori_riserva' => null,
        ])->save();
    }

    public static function indirizzo(User $utente): ?string
    {
        if ($utente->due_fattori_segreto === null) {
            return null;
        }

        $emittente = $utente->organization?->nome
            ? config('app.name').' · '.$utente->organization->nome
            : (string) config('app.name');

        return Totp::indirizzo($utente->due_fattori_segreto, $utente->email, $emittente);
    }

    /** Spazi e trattini via, minuscolo: «123 456» e «ABCDE-FGHIJ» valgono. */
    private static function pulisci(string $codice): string
    {
        return Str::lower(preg_replace('/[\s-]/', '', $codice));
    }

    private static function impronta(string $codice): string
    {
        return hash('sha256', $codice);
    }

    /** @return list<string> */
    private static function riserva(User $utente): array
    {
        return array_values(json_decode((string) $utente->due_fattori_riserva, true) ?: []);
    }
}
