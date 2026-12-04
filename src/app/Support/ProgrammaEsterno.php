<?php

namespace App\Support;

use Symfony\Component\Process\Process;

/**
 * Un programma esterno che legge file caricati da altri: LibreDWG, Poppler.
 *
 * Sono parser scritti in C di formati complicati, e lavorano su file che
 * arrivano da chiunque abbia un account (nella demo: da chiunque). Un file
 * costruito apposta può farli girare a vuoto, mangiarsi la memoria, scrivere un
 * file senza fine o, nel caso peggiore, sfruttare un errore di memoria. Il
 * timeout c'era già; qui si aggiungono due cose.
 *
 * 1. **Un ambiente vuoto.** Un processo figlio eredita le variabili d'ambiente
 *    del PHP, e con Laravel lì dentro ci sono la password del database e
 *    APP_KEY. Un parser non ne ha bisogno, e chi riuscisse a fargli eseguire
 *    codice le troverebbe pronte. Gli si passa solo il PATH.
 * 2. **Limiti del sistema operativo**, con `prlimit`: memoria (lo spazio di
 *    indirizzi, così un'allocazione enorme fallisce invece di far intervenire
 *    l'OOM killer sul container), grandezza massima di un file scritto, tempo
 *    di CPU, niente core dump. Valgono anche se il processo ignora i segnali
 *    del timeout.
 *
 * `prlimit` sta in util-linux, che nell'immagine Docker c'è sempre. Su una
 * macchina che non lo ha (un Mac di sviluppo) il programma parte senza limiti,
 * come prima: meglio un convertitore senza freni che nessun convertitore.
 *
 * Non è una gabbia: il processo gira con lo stesso utente del PHP e vede gli
 * stessi file. Per quella servirebbe un sandbox (bubblewrap, nsjail) che dentro
 * un container non privilegiato non parte.
 */
final class ProgrammaEsterno
{
    private const PATH = '/usr/local/bin:/usr/bin:/bin';

    private static ?string $prlimit = null;

    private static bool $cercato = false;

    /**
     * @param  list<string>  $comando  il binario e i suoi argomenti
     * @param  int  $memoriaMb  spazio di indirizzi massimo
     * @param  int  $fileMb  grandezza massima di un file che scrive
     * @param  int  $cpuSecondi  tempo di CPU massimo, oltre al timeout di orologio
     */
    public static function processo(array $comando, int $memoriaMb, int $fileMb, int $cpuSecondi): Process
    {
        $prefisso = [];

        if (($prlimit = self::prlimit()) !== null) {
            $prefisso = [
                $prlimit,
                '--as='.($memoriaMb * 1024 * 1024),
                '--fsize='.($fileMb * 1024 * 1024),
                '--cpu='.max(1, $cpuSecondi),
                '--core=0',
                '--',
            ];
        }

        // `env -i` e non un elenco di variabili da togliere: Symfony unisce
        // sempre l'ambiente del PHP a quello passato, e toglierle una per una
        // vorrebbe dire sapere in anticipo quali ci sono.
        return new Process(['env', '-i', 'PATH='.self::PATH, 'LC_ALL=C.UTF-8', ...$prefisso, ...$comando]);
    }

    private static function prlimit(): ?string
    {
        if (! self::$cercato) {
            self::$cercato = true;
            foreach (explode(':', self::PATH) as $cartella) {
                if (is_executable($cartella.'/prlimit')) {
                    self::$prlimit = $cartella.'/prlimit';
                    break;
                }
            }
        }

        return self::$prlimit;
    }
}
