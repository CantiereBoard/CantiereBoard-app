<?php

namespace App\Http\Controllers;

use App\Models\Gantt;
use App\Services\GeneratoreIcs;
use Illuminate\Http\Response;

/**
 * Feed iCalendar pubblico di un diagramma.
 *
 * Rotta senza autenticazione: i client di calendario (Nextcloud, iOS, Android,
 * Outlook, Thunderbird) sottoscrivono un URL e lo interrogano periodicamente
 * senza poter fare login. La protezione è il token non indovinabile, che esiste
 * solo finché il diagramma è pubblicato e viene azzerato quando si revoca.
 *
 * Per la stessa ragione la rotta sta fuori dal middleware `module:gantt`: chi
 * ha sottoscritto il calendario non è un utente autenticato e non ha moduli.
 * A monte, il token può esistere solo se qualcuno con il modulo attivo lo ha
 * generato.
 */
class FeedIcsController extends Controller
{
    public function __construct(private readonly GeneratoreIcs $generatore) {}

    public function gantt(string $token): Response
    {
        // withoutGlobalScopes non serve su Gantt (non ha lo scope sul tenant),
        // ma la relazione con il cantiere sì: senza utente autenticato lo scope
        // non filtra nulla, ed è esattamente il comportamento voluto qui.
        $gantt = Gantt::where('token_pubblico', $token)
            ->where('pubblico', true)
            ->with('cantiere')
            ->first();

        abort_if($gantt === null, 404, 'Calendario non trovato.');

        // A giorni relativi il calendario c'è ma è vuoto: le date del piano sono
        // un'ancora convenzionale. Vuoto e non 404, perché chi l'ha sottoscritto
        // quando le date erano vere deve veder sparire gli eventi — con un
        // errore il suo programma terrebbe quelli vecchi, che non valgono più.
        //
        // Lo stesso vale quando la pubblicazione è spenta dal cantiere: studio
        // sospeso, cantiere archiviato, modulo tolto (`Cantiere::pubblicabile()`).
        // Il calendario si svuota invece di sparire, così da chi l'ha
        // sottoscritto spariscono anche gli eventi.
        $attivo = $gantt->haCalendario() && (bool) $gantt->cantiere?->pubblicabile('gantt');

        $lavorazioni = $attivo
            ? $gantt->lavorazioni()->datate()->with('assegnatario')->get()
            : collect();

        $ics = $this->generatore->perGantt($gantt, $lavorazioni);

        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            // Alcuni client scaricano il file invece di sottoscriverlo: un nome
            // sensato è meglio di "token.ics".
            'Content-Disposition' => 'inline; filename="'.$this->nomeFile($gantt).'"',
            // Il calendario cambia spesso: nessuna cache intermedia deve
            // servire una versione vecchia a chi si è appena sottoscritto.
            'Cache-Control' => 'no-cache, must-revalidate',
            // Il feed è raggiungibile senza autenticazione e contiene i nomi
            // delle lavorazioni di un cantiere: non è roba da motori di
            // ricerca. Qui serve l'intestazione perché un .ics non ha un
            // <head> in cui mettere un meta tag.
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function nomeFile(Gantt $gantt): string
    {
        $base = str($gantt->cantiere?->nome.' '.$gantt->nome)->slug()->value();

        return ($base !== '' ? $base : 'calendario').'.ics';
    }
}
