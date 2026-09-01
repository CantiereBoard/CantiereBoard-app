<?php

namespace App\Regole;

use Illuminate\Validation\Rules\Password;

/**
 * Che cosa vuol dire «password sicura», in un posto solo.
 *
 * Prima la stessa domanda aveva tre risposte diverse: otto caratteri
 * nell'anagrafica degli utenti, otto nel primo accesso, dodici nel comando che
 * crea l'amministratore. Tre regole per lo stesso fatto sono un modo garantito
 * per averne una debole senza accorgersene — e la più debole è quella che
 * conta, perché è la strada che un attaccante prende.
 *
 * ## Perché queste e non altre
 *
 * **Dodici caratteri.** La lunghezza è l'unica cosa che cresce in fretta contro
 * chi prova a indovinare: ogni carattere in più moltiplica il lavoro. Otto,
 * oggi, si sfondano con l'hardware di un privato.
 *
 * **Maiuscole, minuscole e numeri, ma non i simboli.** Obbligare al simbolo
 * produce `Password1!` — e cioè una password prevedibile che passa ogni
 * controllo. I simboli si possono usare, e chi li usa fa bene; costringere no.
 *
 * **Non deve essere già finita in una fuga di dati.** È il controllo che vale
 * più di tutti gli altri messi insieme: `Password123` rispetta ogni regola di
 * composizione ed è nelle prime posizioni di ogni elenco. Laravel lo verifica
 * mandando **cinque caratteri** dell'hash SHA-1 al servizio di Have I Been
 * Pwned, che risponde con tutti gli hash che cominciano così: la password non
 * esce di qui, nemmeno cifrata. Se il servizio non risponde la regola **passa**
 * — un server senza rete non deve impedire di cambiare la propria password.
 */
final class PasswordSicura
{
    public const LUNGHEZZA_MINIMA = 12;

    /** La regola da comporre con `required`, `confirmed` e quello che serve. */
    public static function regola(): Password
    {
        return Password::min(self::LUNGHEZZA_MINIMA)
            ->letters()
            ->mixedCase()
            ->numbers()
            ->uncompromised();
    }

    /**
     * Come si dice a una persona, per scriverlo accanto al campo.
     *
     * Sta qui e non nel frontend perché è la stessa cosa detta due volte, e la
     * seconda è quella che invecchia: cambiando la regola, il testo che la
     * spiega cambia con lei.
     */
    public static function spiegazione(): string
    {
        return 'Almeno '.self::LUNGHEZZA_MINIMA.' caratteri, con maiuscole, minuscole e numeri. '
            .'Non può essere una password già comparsa in una fuga di dati nota.';
    }
}
