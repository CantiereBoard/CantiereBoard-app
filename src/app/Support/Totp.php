<?php

namespace App\Support;

/**
 * I codici a tempo delle app di autenticazione (RFC 6238), scritti qui.
 *
 * Una libreria non serve: l'algoritmo è un HMAC-SHA1 su un contatore e una
 * troncatura, una trentina di righe. Una dipendenza in più per questo sarebbe
 * codice altrui da aggiornare proprio nel punto in cui si entra.
 *
 * I parametri sono quelli che ogni app capisce senza che nessuno tocchi
 * niente — SHA1, sei cifre, trenta secondi — e non a caso: Aegis e le altre
 * accettano anche SHA256 o otto cifre, ma qualche app no, e un'impostazione
 * che una sola app non regge diventa la telefonata di chi non riesce a
 * entrare.
 */
final class Totp
{
    public const PERIODO = 30;

    public const CIFRE = 6;

    /**
     * Quanti intervalli prima e dopo quello di adesso si accettano: uno per
     * parte. Copre l'orologio del telefono avanti o indietro di mezzo minuto e
     * il tempo di scrivere il codice, senza allargare troppo il bersaglio di
     * chi prova a indovinare.
     */
    public const TOLLERANZA = 1;

    private const ALFABETO = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Un seme nuovo: 160 bit, la lunghezza che l'RFC raccomanda per SHA1. */
    public static function nuovoSegreto(): string
    {
        return self::base32(random_bytes(20));
    }

    /** L'intervallo di trenta secondi in cui cade un istante. */
    public static function passo(?int $istante = null): int
    {
        return intdiv($istante ?? time(), self::PERIODO);
    }

    /** Il codice di un intervallo, con gli zeri davanti. */
    public static function codice(string $segreto, int $passo): string
    {
        $hash = hash_hmac('sha1', pack('J', $passo), self::daBase32($segreto), true);
        $inizio = ord($hash[19]) & 0x0F;
        $numero = (unpack('N', substr($hash, $inizio, 4))[1] & 0x7FFFFFFF) % (10 ** self::CIFRE);

        return str_pad((string) $numero, self::CIFRE, '0', STR_PAD_LEFT);
    }

    /**
     * L'intervallo a cui il codice corrisponde, o null se non è giusto.
     *
     * Non accetta un intervallo uguale o precedente a `$ultimo`, cioè un
     * codice già usato: senza, lo stesso codice entrerebbe di nuovo finché
     * resta nella finestra di tolleranza.
     */
    public static function verifica(string $segreto, string $codice, ?int $ultimo = null, ?int $istante = null): ?int
    {
        if (! preg_match('/^\d{'.self::CIFRE.'}$/', $codice)) {
            return null;
        }

        $adesso = self::passo($istante);

        for ($scarto = -self::TOLLERANZA; $scarto <= self::TOLLERANZA; $scarto++) {
            $passo = $adesso + $scarto;
            if ($ultimo !== null && $passo <= $ultimo) {
                continue;
            }
            // Confronto a tempo costante: un confronto che si ferma al primo
            // carattere diverso dice, a chi misura bene, quante cifre ha preso.
            if (hash_equals(self::codice($segreto, $passo), $codice)) {
                return $passo;
            }
        }

        return null;
    }

    /**
     * L'indirizzo `otpauth://` che il codice QR porta all'app: nome dello
     * studio e email nell'etichetta, così chi ha più account li distingue.
     */
    public static function indirizzo(string $segreto, string $account, string $emittente): string
    {
        $etichetta = rawurlencode($emittente).':'.rawurlencode($account);

        return 'otpauth://totp/'.$etichetta.'?'.http_build_query([
            'secret' => $segreto,
            'issuer' => $emittente,
            'algorithm' => 'SHA1',
            'digits' => self::CIFRE,
            'period' => self::PERIODO,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private static function base32(string $byte): string
    {
        $bit = '';
        foreach (str_split($byte) as $c) {
            $bit .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }

        $testo = '';
        foreach (str_split($bit, 5) as $gruppo) {
            $testo .= self::ALFABETO[bindec(str_pad($gruppo, 5, '0'))];
        }

        return $testo;
    }

    private static function daBase32(string $testo): string
    {
        $bit = '';
        foreach (str_split(strtoupper(preg_replace('/[\s=]/', '', $testo))) as $c) {
            $valore = strpos(self::ALFABETO, $c);
            if ($valore !== false) {
                $bit .= str_pad(decbin($valore), 5, '0', STR_PAD_LEFT);
            }
        }

        $byte = '';
        foreach (str_split($bit, 8) as $gruppo) {
            if (strlen($gruppo) === 8) {
                $byte .= chr(bindec($gruppo));
            }
        }

        return $byte;
    }
}
