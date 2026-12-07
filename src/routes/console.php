<?php

use App\Services\EsportazioneCantiere;
use Illuminate\Support\Facades\Schedule;
use Laravel\Sanctum\PersonalAccessToken;

/*
|--------------------------------------------------------------------------
| Attività pianificate
|--------------------------------------------------------------------------
|
| Perché girino serve un solo processo che tenga lo scheduler in vita:
|
|     docker compose exec -d app php artisan schedule:work
|
| oppure una riga di cron sull'host che chiami `schedule:run` ogni minuto.
| Senza, i promemoria restano in attesa e non vengono mai spediti.
|
*/

// Ogni minuto: la risoluzione con cui l'utente imposta l'orario di un
// promemoria è il minuto, quindi controllare più di rado li farebbe arrivare
// in ritardo. withoutOverlapping evita che un giro lento si accavalli al
// successivo e provi a spedire due volte gli stessi promemoria.
Schedule::command('promemoria:invia')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// Ogni ora: i disegni aperti «senza salvarli» e mai chiusi — il browser morto
// di colpo — restano sul disco finché qualcuno non li raccoglie.
Schedule::command('disegni:pulisci-temporanei')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Ogni ora: gli zip dei cantieri esportati che non sono partiti — il browser
// chiuso a metà download, una costruzione interrotta — e sono rimasti sul disco.
Schedule::call(fn () => EsportazioneCantiere::pulisciAvanzati())
    ->name('esportazioni:pulisci-avanzati')
    ->hourly()
    ->withoutOverlapping();

// Ogni ora: il testo dei documenti che al caricamento non si è potuto
// leggere, e — al primo giro dopo il rilascio — di tutti quelli di prima.
Schedule::command('documenti:estrai-testo')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Ogni ora: la data di scatto delle foto caricate prima che la si leggesse,
// per la cronologia delle fotografie. Il primo giro dopo il rilascio si porta
// in pari, i successivi non trovano niente.
Schedule::command('fotografie:date-di-scatto')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Ogni cinque minuti: le segnalazioni rimaste indietro partono per Redmine,
// e le risposte scritte lì arrivano a chi aveva segnalato. Cinque minuti
// bastano per una risposta che si legge per mail, e sono poche chiamate.
Schedule::command('segnalazioni:sincronizza')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Una volta al giorno, di mattina: gli avvisi sui crediti di aggiornamento
// ragionano a giorni, e arrivare all'ora in cui si apre la posta basta.
Schedule::command('aggiornamento:avvisa')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->runInBackground();

// Una volta al giorno: i token fermi da più di `sanctum.inattivita_giorni`
// non valgono già più (AppServiceProvider), qui si tolgono dalla tabella,
// che altrimenti cresce di una riga a ogni login per sempre.
Schedule::call(fn () => PersonalAccessToken::query()
    ->where(fn ($q) => $q
        ->where('last_used_at', '<', now()->subDays(config('sanctum.inattivita_giorni')))
        ->orWhere(fn ($q) => $q->whereNull('last_used_at')
            ->where('created_at', '<', now()->subDays(config('sanctum.inattivita_giorni')))))
    ->delete())
    ->name('token:pulisci-inattivi')
    ->dailyAt('03:30')
    ->withoutOverlapping();

// Solo nella demo: ogni notte tutto torna com'era, con le date di oggi. Il
// comando si rifiuta da sé dove la demo non è configurata per intero (vedi
// config/demo.php); la condizione qui evita solo di vederlo nell'elenco
// delle attività di un'installazione vera.
//
// Anche in manutenzione: è il comando stesso a lasciarla in manutenzione
// quando fallisce, e senza questa riga lo scheduler lo salterebbe da lì in
// poi. La demo resterebbe sulla pagina «torno subito» per sempre invece di
// riprovare la notte dopo.
if (config('demo.attiva')) {
    Schedule::command('demo:ripristina --forza')
        ->dailyAt(config('demo.ora_ripristino'))
        ->evenInMaintenanceMode()
        ->withoutOverlapping();
}
