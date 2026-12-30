<?php

use App\Http\Controllers\AggiornamentoController;
use App\Http\Controllers\ArtigianoController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\IscrizioneController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\CanaliNotificaController;
use App\Http\Controllers\CantiereController;
use App\Http\Controllers\ComputoController;
use App\Http\Controllers\ContattoCantiereController;
use App\Http\Controllers\CitazioniController;
use App\Http\Controllers\CosaDaFareController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EsportazioneCantiereController;
use App\Http\Controllers\EsportazioneWedgeController;
use App\Http\Controllers\EtichettaDaFareController;
use App\Http\Controllers\FotografieController;
use App\Http\Controllers\DisegnoController;
use App\Http\Controllers\DocumentTypeController;
use App\Http\Controllers\GanttController;
use App\Http\Controllers\CosePersonaliController;
use App\Http\Controllers\GiornataController;
use App\Http\Controllers\ImpresaController;
use App\Http\Controllers\ImpresaDaDefinireController;
use App\Http\Controllers\InCantiereController;
use App\Http\Controllers\InvitoCantiereController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\InformativaController;
use App\Http\Controllers\IntestazionePersonaleController;
use App\Http\Controllers\SostegnoController;
use App\Http\Controllers\KanbanController;
use App\Http\Controllers\LavorazioneController;
use App\Http\Controllers\MansioneController;
use App\Http\Controllers\MiaDashboardController;
use App\Http\Controllers\NotaCantiereController;
use App\Http\Controllers\AllegatoController;
use App\Http\Controllers\CategoriaNotaController;
use App\Http\Controllers\NotificheController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\DueFattoriController;
use App\Http\Controllers\PasswordPropriaController;
use App\Http\Controllers\PreferenzeController;
use App\Http\Controllers\PraticaEdiliziaController;
use App\Http\Controllers\PreventivoController;
use App\Http\Controllers\PromemoriaController;
use App\Http\Controllers\PubCantiereController;
use App\Http\Controllers\PubGanttController;
use App\Http\Controllers\PuntiComuniController;
use App\Http\Controllers\LinkDisegnoController;
use App\Http\Controllers\RapportoCspController;
use App\Http\Controllers\RicercaController;
use App\Http\Controllers\MaestranzeController;
use App\Http\Controllers\SchedaAnagraficaController;
use App\Http\Controllers\SpazioController;
use App\Http\Controllers\TecnicoController;
use App\Http\Controllers\TimelineCantieriController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ImpostazioniVerbaleController;
use App\Http\Controllers\OrganizzazioneProfiloController;
use App\Http\Controllers\SollecitoDocumentiController;
use App\Http\Controllers\StampaGanttController;
use App\Http\Controllers\VerbaleController;
use App\Http\Controllers\VerificaCantiereController;
use App\Http\Controllers\LibreriaSicurezzaController;
use App\Http\Controllers\PianoSicurezzaController;
use App\Http\Controllers\SegnalazioneController;
use Illuminate\Support\Facades\Route;

// --- Pagine pubbliche (nessuna autenticazione richiesta) ---
//
// Il token nell'indirizzo è l'unica cosa che separa un estraneo dai documenti
// di un cantiere, e qui non c'è una sessione da bloccare né una password da
// sbagliare: senza un limite di frequenza, provare indirizzi a caso è gratis e
// silenzioso. Trenta al minuto per IP non danno fastidio a nessuno che il link
// ce l'abbia — si apre una pagina, non trenta — e tolgono ogni senso al
// tentativo di trovarne uno per tentativi.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/pub/cantieri/{token}', [PubCantiereController::class, 'show']);
    Route::get('/pub/cantieri/{token}/documenti/{document}', [PubCantiereController::class, 'downloadDocumento']);
    // Lo stesso token del feed .ics: pubblicare accende la pagina e il
    // calendario insieme, revocare li spegne insieme.
    Route::get('/pub/gantt/{token}', [PubGanttController::class, 'show']);
    // Un link in sola lettura a una tavola: lo stato e il file. Due richieste
    // per apertura, ben dentro i trenta al minuto.
    Route::get('/pub/disegni/{token}', [LinkDisegnoController::class, 'pubblico']);
    Route::get('/pub/disegni/{token}/file', [LinkDisegnoController::class, 'file']);
});

// Quello che la Content Security Policy ha bloccato: lo manda il browser da
// solo, senza token (vedi PoliticaContenuti). Con un limite suo: nel gruppo
// qui sopra una pagina che genera molti rapporti, o un ufficio intero dietro
// lo stesso indirizzo, consumava i 30 al minuto dei download pubblici.
Route::middleware('throttle:csp')->post('/csp', RapportoCspController::class);

// La ricerca dentro la pagina pubblica: fuori dal gruppo per avere un limite
// suo, che scrivendo si consuma in fretta (vedi AppServiceProvider).
Route::middleware('throttle:ricerca-pubblica')
    ->get('/pub/cantieri/{token}/cerca', [PubCantiereController::class, 'cerca']);

// I recapiti del gestore e i parametri che le pagine /privacy e /cookie
// riportano. Senza login: l'informativa si legge prima di avere un account.
Route::middleware('throttle:60,1')->get('/informativa', InformativaController::class);

// Le credenziali pubbliche della demo, per la pagina di accesso: null fuori
// dalla demo. Vedi config/demo.php.
Route::middleware('throttle:60,1')->get('/demo', DemoController::class);

// I canali per le donazioni della pagina «Sostieni il progetto». Senza login
// come l'informativa: la pagina si linka dal README e dal sito.
Route::middleware('throttle:60,1')->get('/sostegno', SostegnoController::class);

// --- Autenticazione ---
// Il limite 'accesso' (AppServiceProvider) frena per indirizzo IP chi prova
// password a raffica: senza, queste tre rotte reggono qualunque numero di
// tentativi.
Route::middleware('throttle:accesso')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);

    // Recupero password e primo accesso su invito: pubbliche per forza di cose,
    // perché chi le usa non riesce ad autenticarsi. La protezione è il token a
    // tempo salvato in password_reset_tokens.
    Route::post('/password/richiedi', [PasswordController::class, 'richiedi']);
    Route::post('/password/imposta', [PasswordController::class, 'imposta']);

    // L'iscrizione autonoma, se il .env la apre (ISCRIZIONE_APERTA, vedi
    // config/piani.php): chiusa, la POST risponde 404 e la GET dice soltanto
    // che è chiusa, perché la pagina di accesso non mostri il link.
    Route::get('/iscrizione', [IscrizioneController::class, 'stato']);
    Route::post('/iscrizione', [IscrizioneController::class, 'store'])->middleware('throttle:iscrizione');
});

// Il middleware 'scrittura' vale per tutto il gruppo autenticato: nega in
// blocco POST/PUT/DELETE agli utenti di sola lettura, così un permesso
// dimenticato su una singola rotta non diventa una falla.
// 'modalita-editor' viene subito dopo l'autenticazione: deve aver già ridotto
// il ruolo quando gli altri middleware e i controller lo leggono.
Route::middleware(['auth:sanctum', 'modalita-editor', 'scrittura', 'password-aggiornata'])->group(function () {

    // =====================================================================
    // Base: sempre disponibile a chiunque sia autenticato
    // =====================================================================

    Route::get('/me', [AuthController::class, 'me']);

    // Le informazioni di base del proprio studio: le legge chiunque ne faccia
    // parte, le cambia un amministratore (il controllo è nel controller, come
    // per i testi delle mail dei verbali).
    Route::get('impostazioni/organizzazione', [OrganizzazioneProfiloController::class, 'index']);
    Route::put('impostazioni/organizzazione', [OrganizzazioneProfiloController::class, 'update']);
    Route::post('impostazioni/organizzazione/logo', [OrganizzazioneProfiloController::class, 'caricaLogo']);
    Route::delete('impostazioni/organizzazione/logo', [OrganizzazioneProfiloController::class, 'eliminaLogo']);

    // «Cosa devo fare adesso»: il riepilogo di una persona attraverso tutti i
    // cantieri che vede. Fuori dai moduli — ogni riquadro dentro sa se il suo
    // modulo c'è — perché la pagina esiste comunque.
    Route::get('mia-dashboard', MiaDashboardController::class);
    // «Sono in cantiere»: i cantieri fra cui scegliere, con la figura che vi
    // si ricopre. Fuori dai moduli come la dashboard: la pagina del direttore
    // lavori non ne chiede nessuno.
    Route::get('in-cantiere', InCantiereController::class);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Impostazioni personali: i canali su cui ricevere le notifiche (ntfy,
    // Telegram, …). Il parametro si chiama {canale} e non {canali_notifica}
    // perché il binding lo cerca per nome nella firma del controller.
    // Come questo utente vuole vedere l'applicazione.
    // La propria password. Fuori dal blocco di chi deve cambiarla, ovviamente:
    // è l'unica cosa che gli resta da fare.
    Route::put('profilo/password', PasswordPropriaController::class);

    // La verifica in due passaggi (codici di un'app come Aegis). Le scritture
    // chiedono la password e qualcuna un codice: con il freno, una sessione
    // rubata non diventa il posto da cui provarli a raffica.
    Route::get('profilo/due-fattori', [DueFattoriController::class, 'stato']);
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('profilo/due-fattori/prepara', [DueFattoriController::class, 'prepara']);
        Route::post('profilo/due-fattori/attiva', [DueFattoriController::class, 'attiva']);
        Route::post('profilo/due-fattori/codici-riserva', [DueFattoriController::class, 'codiciRiserva']);
        Route::post('profilo/due-fattori/disattiva', [DueFattoriController::class, 'disattiva']);
    });

    // Lo spazio occupato: il proprio e quello dello studio; il riepilogo dice
    // dove è andato, e a chi amministra anche di chi.
    Route::get('profilo/spazio', [SpazioController::class, 'mio']);
    Route::get('spazio', [SpazioController::class, 'riepilogo']);

    // Come ci si presenta sui cantieri personali: nome, sottotitolo, sito e
    // logo. Lo cambia ciascuno per sé, anche chi ha la sola lettura.
    Route::get('profilo/intestazione', [IntestazionePersonaleController::class, 'index']);
    Route::put('profilo/intestazione', [IntestazionePersonaleController::class, 'update']);
    Route::post('profilo/intestazione/logo', [IntestazionePersonaleController::class, 'caricaLogo']);
    Route::delete('profilo/intestazione/logo', [IntestazionePersonaleController::class, 'eliminaLogo']);

    Route::get('profilo/preferenze', [PreferenzeController::class, 'index']);
    Route::put('profilo/preferenze', [PreferenzeController::class, 'update']);
    // I preferiti col loro nome, per la barra in cima a ogni pagina.
    Route::get('profilo/preferiti', [PreferenzeController::class, 'preferiti']);

    Route::get('profilo/canali', [CanaliNotificaController::class, 'index']);
    Route::post('profilo/canali', [CanaliNotificaController::class, 'store']);
    Route::put('profilo/canali/{canale}', [CanaliNotificaController::class, 'update']);
    Route::delete('profilo/canali/{canale}', [CanaliNotificaController::class, 'destroy']);
    Route::post('profilo/canali/{canale}/prova', [CanaliNotificaController::class, 'prova']);
    // I canali sempre presenti — l'email — non hanno un id da indirizzare: si
    // provano per tipo. Nessuna ambiguità con la rotta qui sopra, che ha un
    // segmento in meno.
    Route::post('profilo/canali/tipo/{tipo}/prova', [CanaliNotificaController::class, 'provaTipo']);
    // Accendere e spegnere un canale sempre presente: per tipo, perché quei
    // canali non hanno un id da indirizzare. Vedi `commutaImplicito()`.
    Route::put('profilo/canali/tipo/{tipo}', [CanaliNotificaController::class, 'commutaImplicito']);

    // Modulo aggiornamento: i corsi del coordinatore e il conto dei suoi
    // crediti. Sotto `profilo/` perché sono della persona e non dello studio —
    // ed è anche quello che li lascia scrivere a chi ha l'accesso in sola
    // lettura: registrare i propri attestati non tocca i dati di nessuno.
    Route::middleware('module:aggiornamento')->prefix('profilo/aggiornamento')->group(function () {
        Route::get('/', [AggiornamentoController::class, 'index']);
        Route::post('corsi', [AggiornamentoController::class, 'store']);
        Route::post('corsi/{corso}', [AggiornamentoController::class, 'update']);
        Route::delete('corsi/{corso}', [AggiornamentoController::class, 'destroy']);
        Route::get('corsi/{corso}/attestato', [AggiornamentoController::class, 'attestato']);
        Route::delete('corsi/{corso}/attestato', [AggiornamentoController::class, 'eliminaAttestato']);
    });

    // Modulo giornata: il foglio dell'agenda di oggi e i calendari personali.
    // Sotto `profilo/` come l'aggiornamento: sono di una persona, e li scrive
    // anche chi ha la sola lettura — la propria agenda non tocca i dati di
    // nessuno.
    Route::middleware('module:giornata')->prefix('profilo/giornata')->group(function () {
        Route::get('/', [GiornataController::class, 'index']);
        // Gli eventi dei calendari personali, a parte: leggerli può voler dire
        // scaricarli da fuori, e il foglio non deve aspettarli.
        Route::get('eventi', [GiornataController::class, 'eventi']);
        // Cancella l'intero foglio del giorno indicato in `?data=`.
        Route::delete('/', [GiornataController::class, 'svuota']);
        Route::post('impegni', [GiornataController::class, 'store']);
        Route::put('impegni/{impegno}', [GiornataController::class, 'update']);
        Route::delete('impegni/{impegno}', [GiornataController::class, 'destroy']);
        Route::post('telefonate', [GiornataController::class, 'aggiungiTelefonata']);
        Route::put('telefonate/{telefonata}', [GiornataController::class, 'modificaTelefonata']);
        Route::delete('telefonate/{telefonata}', [GiornataController::class, 'eliminaTelefonata']);

        Route::get('calendari', [GiornataController::class, 'calendari']);
        // Aggiungere un calendario lo scarica subito per controllarlo: una
        // richiesta verso fuori, e quindi un limite.
        Route::middleware('throttle:20,1')->post('calendari', [GiornataController::class, 'aggiungiCalendario']);
        Route::middleware('throttle:20,1')->put('calendari/{calendario}', [GiornataController::class, 'modificaCalendario']);
        Route::middleware('throttle:20,1')->post('calendari/{calendario}/aggiorna', [GiornataController::class, 'aggiornaCalendario']);
        Route::delete('calendari/{calendario}', [GiornataController::class, 'eliminaCalendario']);
    });

    // Modulo cose personali: l'elenco di cose da fare di una persona, fuori
    // dai cantieri, e gli elenchi di attività collegati da Nextcloud o da un
    // altro server CalDAV. Sotto `profilo/` come la giornata: li scrive anche
    // chi ha la sola lettura, perché non toccano i dati dello studio.
    Route::middleware('module:cose_personali')->prefix('profilo/da-fare')->group(function () {
        Route::get('/', [CosePersonaliController::class, 'index']);
        Route::post('voci', [CosePersonaliController::class, 'store']);
        Route::put('voci/{cosa}', [CosePersonaliController::class, 'update']);
        Route::delete('voci/{cosa}', [CosePersonaliController::class, 'destroy']);

        // Le attività di un elenco collegato: si leggono e si scrivono sul
        // server CalDAV, una richiesta verso fuori ciascuna.
        Route::get('liste/{lista}/voci', [CosePersonaliController::class, 'vociLista']);
        Route::middleware('throttle:60,1')->post('liste/{lista}/voci', [CosePersonaliController::class, 'aggiungiInLista']);
        Route::middleware('throttle:60,1')->put('liste/{lista}/voci', [CosePersonaliController::class, 'modificaInLista']);
        Route::middleware('throttle:60,1')->delete('liste/{lista}/voci', [CosePersonaliController::class, 'eliminaInLista']);
        Route::put('liste/{lista}', [CosePersonaliController::class, 'modificaLista']);

        Route::get('collegamenti', [CosePersonaliController::class, 'collegamenti']);
        Route::middleware('throttle:20,1')->post('collegamenti', [CosePersonaliController::class, 'aggiungiCollegamento']);
        Route::middleware('throttle:20,1')->put('collegamenti/{collegamento}', [CosePersonaliController::class, 'modificaCollegamento']);
        Route::middleware('throttle:20,1')->post('collegamenti/{collegamento}/aggiorna', [CosePersonaliController::class, 'aggiornaCollegamento']);
        Route::delete('collegamenti/{collegamento}', [CosePersonaliController::class, 'eliminaCollegamento']);
    });

    // La campanella. Fuori dai moduli di proposito: i promemoria nascono dalla
    // pianificazione, ma una notifica già recapitata deve restare leggibile
    // anche se quel modulo viene spento.
    Route::get('notifiche', [NotificheController::class, 'index']);
    // L'archivio, per la pagina dedicata: scorre all'indietro senza il tetto
    // di 50 della campanella.
    Route::get('notifiche/archivio', [NotificheController::class, 'archivio']);
    Route::post('notifiche/{consegna}/letta', [NotificheController::class, 'segnaLetta']);
    Route::post('notifiche/tutte-lette', [NotificheController::class, 'segnaTutteLette']);

    // Utenti: elenco accessibile a tutti (serve per la condivisione),
    // creazione/modifica/eliminazione riservate agli amministratori.
    Route::get('users', [UserController::class, 'index']);
    Route::middleware('admin')->group(function () {
        // Prima di 'users/{user}' non serve alcun accorgimento d'ordine:
        // non esiste una GET su singolo utente con cui possa collidere.
        Route::get('users/opzioni', [UserController::class, 'opzioni']);
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{user}', [UserController::class, 'update']);
        Route::post('users/{user}/reinvita', [UserController::class, 'reinvita']);
        // Per chi ha perso il telefono e i codici di riserva.
        Route::delete('users/{user}/due-fattori', [DueFattoriController::class, 'azzera']);
        Route::delete('users/{user}', [UserController::class, 'destroy']);
    });

    // Il registro delle attività: modulo `audit`, e per soli amministratori.
    //
    // I due middleware dicono due cose diverse e servono entrambi. `module`
    // risponde a "l'organizzazione ha comprato questa funzione"; `admin` a
    // "questa persona può guardare il lavoro degli altri". Un editor a cui
    // venisse concesso il modulo per sbaglio resterebbe comunque fuori.
    Route::middleware(['module:audit', 'admin'])->group(function () {
        Route::get('audit/eventi', [AuditController::class, 'index']);
        Route::get('audit/utenti', [AuditController::class, 'utenti']);
    });

    // Organizzazioni: il provisioning del SaaS, riservato al superadmin perché
    // è l'unico ruolo che amministra l'installazione e non un tenant.
    Route::middleware('ruolo:superadmin')->group(function () {
        Route::get('organizzazioni', [OrganizationController::class, 'index']);
        Route::get('organizzazioni/piani', [OrganizationController::class, 'piani']);
        Route::post('organizzazioni', [OrganizationController::class, 'store']);
        Route::put('organizzazioni/{organization}', [OrganizationController::class, 'update']);
        Route::delete('organizzazioni/{organization}', [OrganizationController::class, 'destroy']);
        Route::put('organizzazioni/{organization}/quota', [SpazioController::class, 'quotaOrganizzazione']);
    });

    // --- Anagrafiche condivise fra i moduli -------------------------------
    //
    // Cantieri, imprese e artigiani NON appartengono a un modulo: sono lo
    // stesso oggetto che i moduli guardano da lati diversi. Sullo stesso
    // cantiere il modulo sicurezza carica i documenti e il modulo gantt
    // pianifica le lavorazioni, assegnandole alle imprese e agli artigiani
    // già registrati qui.
    //
    // Se stessero dentro 'sicurezza', spegnere quel modulo farebbe sparire il
    // cantiere anche a chi usa solo la pianificazione.

    // Condivisione delle entità con altri utenti
    Route::post('cantieri/{cantiere}/utenti', [CantiereController::class, 'attachUtente']);
    Route::put('cantieri/{cantiere}/utenti/{user}', [CantiereController::class, 'updateUtente']);
    Route::delete('cantieri/{cantiere}/utenti/{user}', [CantiereController::class, 'detachUtente']);
    Route::post('cantieri/{cantiere}/utenti/{user}/proprieta', [CantiereController::class, 'trasferisciProprieta']);

    // Gli inviti per le persone di un altro studio (docs/ospiti.md): chi
    // condivide li manda e li ritira dal cantiere, chi li riceve li trova fra
    // i suoi e li accetta o li rifiuta.
    Route::get('cantieri/{cantiere}/inviti', [InvitoCantiereController::class, 'index']);
    Route::post('cantieri/{cantiere}/inviti', [InvitoCantiereController::class, 'store'])->middleware('throttle:30,1');
    Route::delete('cantieri/{cantiere}/inviti/{invito}', [InvitoCantiereController::class, 'destroy']);
    Route::get('inviti', [InvitoCantiereController::class, 'miei']);
    Route::post('inviti/{invito}/accetta', [InvitoCantiereController::class, 'accetta']);
    Route::delete('inviti/{invito}', [InvitoCantiereController::class, 'rifiuta']);
    // Imprese e artigiani non si condividono più uno per uno: li vede tutta
    // l'organizzazione, come i tecnici. Il pivot con gli utenti resta e dice chi
    // ha creato la scheda. Qui restano i soli cantieri, che condivisi lo sono
    // davvero: quello è il lavoro di qualcuno.

    // Archiviazione: mette da parte senza eliminare. Le rotte stanno prima
    // degli apiResource perché «archivia» non deve essere scambiato per l'id
    // di una risorsa.
    Route::post('cantieri/{cantiere}/archivia', [CantiereController::class, 'archivia']);
    Route::delete('cantieri/{cantiere}/archivia', [CantiereController::class, 'ripristina']);
    Route::post('imprese/{impresa}/archivia', [ImpresaController::class, 'archivia']);
    Route::delete('imprese/{impresa}/archivia', [ImpresaController::class, 'ripristina']);
    Route::post('artigiani/{artigiano}/archivia', [ArtigianoController::class, 'archivia']);
    Route::delete('artigiani/{artigiano}/archivia', [ArtigianoController::class, 'ripristina']);
    Route::post('tecnici/{tecnico}/archivia', [TecnicoController::class, 'archivia']);
    // Timbro e firma, un PNG solo: il PSC lo stampa dove il tecnico è CSP o CSE.
    Route::post('tecnici/{tecnico}/timbro', [TecnicoController::class, 'caricaTimbro']);
    Route::get('tecnici/{tecnico}/timbro', [TecnicoController::class, 'timbro']);
    Route::delete('tecnici/{tecnico}/timbro', [TecnicoController::class, 'togliTimbro']);
    Route::delete('tecnici/{tecnico}/archivia', [TecnicoController::class, 'ripristina']);

    // Ricerca globale: una casella sola che attraversa i tipi. Rispetta gli
    // stessi confini di tutto il resto — tenant, condivisione, moduli.
    Route::get('ricerca', RicercaController::class);

    // Lo storico dei lavori su una linea del tempo: quando è stato fatto cosa
    // e quanto è durato. Sta fra le anagrafiche perché nasce dalle date del
    // cantiere; i cronoprogrammi le fanno solo da ripiego, e il controller ci
    // arriva solo per chi ha quel modulo.
    //
    // Indirizzo suo e non `cantieri/timeline`: quello finirebbe per essere
    // scambiato per l'id di un cantiere da `apiResource` qui sotto.
    Route::get('timeline-cantieri', TimelineCantieriController::class);

    // Mansioni: leggibili da tutti perché servono ai filtri e ai moduli di
    // modifica; modificarle è da amministratori, perché rinominarne una cambia
    // le etichette a tutta l'organizzazione.
    Route::get('mansioni', [MansioneController::class, 'index']);
    Route::middleware('admin')->group(function () {
        Route::post('mansioni', [MansioneController::class, 'store']);
        Route::put('mansioni/{mansione}', [MansioneController::class, 'update']);
        Route::delete('mansioni/{mansione}', [MansioneController::class, 'destroy']);
    });

    // Etichette delle cose da fare in studio: telefonata, mail, disegno…
    // Stessa divisione delle mansioni, e per lo stesso motivo: le legge
    // chiunque, perché servono a scrivere e a filtrare, ma l'elenco lo governa
    // un amministratore — se lo allunga ognuno per conto proprio si riempie di
    // sinonimi e smette di servire.
    Route::get('etichette-da-fare', [EtichettaDaFareController::class, 'index']);
    Route::middleware('admin')->group(function () {
        Route::post('etichette-da-fare', [EtichettaDaFareController::class, 'store']);
        Route::put('etichette-da-fare/{etichetta}', [EtichettaDaFareController::class, 'update']);
        Route::delete('etichette-da-fare/{etichetta}', [EtichettaDaFareController::class, 'destroy']);
    });

    // Categorie delle note di cantiere: appunto, rilievo… Stessa divisione
    // delle etichette: le legge chiunque, l'elenco lo governa un amministratore.
    Route::get('categorie-nota', [CategoriaNotaController::class, 'index']);
    Route::middleware('admin')->group(function () {
        Route::post('categorie-nota', [CategoriaNotaController::class, 'store']);
        Route::put('categorie-nota/{categoria}', [CategoriaNotaController::class, 'update']);
        Route::delete('categorie-nota/{categoria}', [CategoriaNotaController::class, 'destroy']);
    });

    // La scheda di un'impresa, di un artigiano o di un tecnico: chi è e come
    // lo si chiama. Serve ai nomi che compaiono dappertutto — in una
    // lavorazione, in un preventivo, fra i presenti a un verbale — e che senza
    // questa non portano da nessuna parte.
    //
    // Indirizzo suo e non `imprese/{id}` perché è uno solo per le tre specie,
    // e la forma della risposta è fatta per il modale: solo chi è e come lo si
    // chiama. Vedi il controller.
    Route::get('anagrafiche/{tipo}/{id}', SchedaAnagraficaController::class)
        ->whereIn('tipo', ['impresa', 'artigiano', 'tecnico'])
        ->whereNumber('id');

    // Le maestranze come insieme: non creare doppioni, e togliere quelli che ci
    // sono. Un indirizzo solo per le tre specie, come la scheda qui sopra: chi
    // sta scrivendo un nome non sta pensando a quale delle tre tabelle finirà.
    // Vedi MaestranzeController, FusioneAnagrafica e MaestranzeSimili.
    Route::prefix('anagrafiche/{tipo}')
        ->whereIn('tipo', ['impresa', 'artigiano', 'tecnico'])
        ->group(function () {
            // Mentre si scrive un nome, e appena prima di salvarlo.
            Route::get('simili', [MaestranzeController::class, 'simili']);
            Route::post('doppioni', [MaestranzeController::class, 'doppioni']);

            // Prima di togliere o di unire: dove compare, e i due valori di
            // ogni campo affiancati.
            Route::get('{id}/utilizzo', [MaestranzeController::class, 'utilizzo'])->whereNumber('id');
            Route::get('{id}/confronto', [MaestranzeController::class, 'confronto'])->whereNumber('id');

            Route::post('{id}/unisci', [MaestranzeController::class, 'unisci'])->whereNumber('id');
            // In DELETE, col corpo che dice con cosa sostituirla: quello che
            // succede è che una scheda sparisce, e così lo legge anche il
            // registro delle attività.
            Route::delete('{id}', [MaestranzeController::class, 'sostituisci'])->whereNumber('id');
        });

    // Anagrafiche riutilizzabili su più cantieri.
    // I nomi dei parametri sono forzati al singolare per combaciare con il
    // route-model binding dei controller (Impresa $impresa, ecc.): l'inflector
    // inglese non gestisce i plurali italiani (imprese -> imprese).
    // Da impresa ad artigiano e viceversa: la differenza fra le due è una sola
    // — l'artigiano non ha dipendenti — e cambia. Vedi ConversioneAnagrafica.
    // L'anteprima è una lettura, la conversione una modifica come le altre.
    Route::get('imprese/{impresa}/conversione', [ImpresaController::class, 'anteprimaConversione']);
    Route::post('imprese/{impresa}/conversione', [ImpresaController::class, 'convertiInArtigiano']);
    Route::get('artigiani/{artigiano}/conversione', [ArtigianoController::class, 'anteprimaConversione']);
    Route::post('artigiani/{artigiano}/conversione', [ArtigianoController::class, 'convertiInImpresa']);

    // Senza `show` e `destroy`: la scheda si legge da `anagrafiche/{tipo}/{id}`
    // e si toglie da `DELETE anagrafiche/{tipo}/{id}` (MaestranzeController),
    // che sa cosa fare dei cantieri e dei documenti che la citano. Le due
    // rotte di apiResource erano una seconda porta con regole sue.
    $soloElenco = ['index', 'store', 'update'];
    Route::apiResource('imprese', ImpresaController::class)->only($soloElenco)->parameters(['imprese' => 'impresa']);
    Route::apiResource('artigiani', ArtigianoController::class)->only($soloElenco)->parameters(['artigiani' => 'artigiano']);
    // «Tecnici» al plurale, «tecnico» al singolare: l'inflector inglese di
    // Laravel non lo sa, e senza i parametri espliciti cercherebbe {tecnici}.
    Route::apiResource('tecnici', TecnicoController::class)->only($soloElenco)->parameters(['tecnici' => 'tecnico']);

    // Cantieri e le imprese/artigiani che vi lavorano
    Route::apiResource('cantieri', CantiereController::class)->parameters(['cantieri' => 'cantiere']);
    Route::post('cantieri/{cantiere}/imprese', [CantiereController::class, 'attachImpresa']);
    Route::put('cantieri/{cantiere}/imprese/{impresa}', [CantiereController::class, 'updateImpresa']);
    Route::delete('cantieri/{cantiere}/imprese/{impresa}', [CantiereController::class, 'detachImpresa']);
    // Quali moduli si usano su questo cantiere: scelta del proprietario, non
    // una concessione. Sta nella base perché riguarda tutti i moduli insieme.
    Route::put('cantieri/{cantiere}/moduli', [CantiereController::class, 'moduli']);
    // Di chi è il cantiere sui documenti: dello studio o del proprietario.
    Route::put('cantieri/{cantiere}/intestazione', [CantiereController::class, 'intestazione']);

    // La foto che fa riconoscere il cantiere nell'elenco. Vederla è una
    // lettura come le altre; caricarla e toglierla passano dal middleware
    // `scrittura` come ogni modifica.
    Route::get('cantieri/{cantiere}/foto', [CantiereController::class, 'foto']);
    Route::post('cantieri/{cantiere}/foto', [CantiereController::class, 'caricaFoto']);
    Route::delete('cantieri/{cantiere}/foto', [CantiereController::class, 'eliminaFoto']);

    // Il cantiere intero in un archivio ZIP. È una GET perché non cambia
    // niente: la scarica anche chi ha accesso in sola lettura. Il freno è
    // suo (AppServiceProvider): ogni chiamata scrive sul disco un archivio
    // che può essere grande quanto lo studio.
    Route::get('cantieri/{cantiere}/esporta', EsportazioneCantiereController::class)
        ->middleware('throttle:esportazione');

    // Le note libere del cantiere. Fuori dai moduli come il resto della sua
    // scheda: chi vede il cantiere le legge, a prescindere da cosa ci fa sopra.
    Route::get('cantieri/{cantiere}/note', [NotaCantiereController::class, 'index']);
    Route::post('cantieri/{cantiere}/note', [NotaCantiereController::class, 'store']);
    Route::delete('cantieri/{cantiere}/note/{nota}', [NotaCantiereController::class, 'destroy']);
    Route::post('cantieri/{cantiere}/note/{nota}/aggiornamenti', [NotaCantiereController::class, 'aggiorna']);
    Route::delete('cantieri/{cantiere}/note/{nota}/aggiornamenti/{aggiornamento}', [NotaCantiereController::class, 'eliminaAggiornamento']);
    // Le categorie fra cui scegliere scrivendo una nota: quelle dello studio
    // del cantiere, che per il superadmin non è il suo.
    Route::get('cantieri/{cantiere}/categorie-nota', [NotaCantiereController::class, 'categorie']);

    // I file attaccati a note, cose da fare e commenti: si guardano dopo il
    // controllo di accesso al loro cantiere, e le foto di una cosa da fare si
    // tolgono una per una.
    Route::get('allegati/{allegato}', [AllegatoController::class, 'scarica']);
    Route::delete('allegati/{allegato}', [AllegatoController::class, 'elimina']);

    // Le pratiche edilizie: il fascicolo amministrativo del cantiere. Fuori dai
    // moduli come le note — riguardano il cantiere in quanto tale. A differenza
    // delle note hanno la modifica: il numero di protocollo torna dall'ufficio
    // giorni dopo il deposito, e la pratica va completata, non riscritta.
    Route::get('cantieri/{cantiere}/pratiche', [PraticaEdiliziaController::class, 'index']);
    Route::post('cantieri/{cantiere}/pratiche', [PraticaEdiliziaController::class, 'store']);
    Route::put('cantieri/{cantiere}/pratiche/{pratica}', [PraticaEdiliziaController::class, 'update']);
    Route::delete('cantieri/{cantiere}/pratiche/{pratica}', [PraticaEdiliziaController::class, 'destroy']);

    // I contatti utili del cantiere: l'amministratore di condominio, il
    // custode che apre il cancello, l'ufficio tecnico. Fuori dai moduli come le
    // note e le pratiche — un numero di telefono serve a chi segue i documenti
    // come a chi segue il programma lavori — e **mai** nelle pagine pubbliche:
    // quelle espongono lo stato documentale, non la rubrica del cantiere.
    Route::get('cantieri/{cantiere}/contatti', [ContattoCantiereController::class, 'index']);
    Route::post('cantieri/{cantiere}/contatti', [ContattoCantiereController::class, 'store']);
    Route::put('cantieri/{cantiere}/contatti/{contatto}', [ContattoCantiereController::class, 'update']);
    Route::delete('cantieri/{cantiere}/contatti/{contatto}', [ContattoCantiereController::class, 'destroy']);

    // Chi si può citare con @ in note, cose da fare e verbali: tutta
    // l'anagrafica del cantiere. E la scheda di un contatto utile con i dati
    // suoi, che la citazione apre come apre quella di un'impresa.
    Route::get('cantieri/{cantiere}/citabili', [CitazioniController::class, 'citabili']);
    Route::get('contatti-cantiere/{contatto}/scheda', [CitazioniController::class, 'contatto']);

    // I preventivi a forfait: le cifre pattuite con un'impresa o un artigiano.
    // Fuori dai moduli come le pratiche — l'accordo economico è del cantiere, e
    // chi ha spento la pianificazione deve comunque vedere quanto ha pattuito.
    // L'elenco porta con sé il riepilogo degli importi, che tiene dentro anche
    // le lavorazioni fuori dai forfait: è un totale solo, e ricomporlo nel
    // browser vorrebbe dire scaricare tutti i diagrammi per mostrare tre righe.
    Route::get('cantieri/{cantiere}/preventivi', [PreventivoController::class, 'index']);
    Route::post('cantieri/{cantiere}/preventivi', [PreventivoController::class, 'store']);
    Route::put('cantieri/{cantiere}/preventivi/{preventivo}', [PreventivoController::class, 'update']);
    Route::delete('cantieri/{cantiere}/preventivi/{preventivo}', [PreventivoController::class, 'destroy']);

    // Cose da fare: la lista con la spunta. Come le note, fuori dai moduli —
    // «chiedere il DURC a Rossi» riguarda il cantiere, non un modo di seguirlo.
    Route::get('cantieri/{cantiere}/cose-da-fare', [CosaDaFareController::class, 'index']);
    Route::post('cantieri/{cantiere}/cose-da-fare', [CosaDaFareController::class, 'store']);
    Route::put('cantieri/{cantiere}/cose-da-fare/{cosa}', [CosaDaFareController::class, 'update']);
    Route::put('cantieri/{cantiere}/cose-da-fare/{cosa}/fatto', [CosaDaFareController::class, 'fatto']);
    Route::post('cantieri/{cantiere}/cose-da-fare/{cosa}/foto', [CosaDaFareController::class, 'foto']);
    Route::delete('cantieri/{cantiere}/cose-da-fare/{cosa}', [CosaDaFareController::class, 'destroy']);

    // Commenti: una cosa da fare in cantiere si segue nel tempo, e ogni
    // sopralluogo aggiunge la sua riga con la sua foto.
    Route::post('cantieri/{cantiere}/cose-da-fare/{cosa}/commenti', [CosaDaFareController::class, 'commenta']);
    Route::delete('cantieri/{cantiere}/cose-da-fare/{cosa}/commenti/{commento}', [CosaDaFareController::class, 'eliminaCommento']);

    // Modulo kanban: le stesse cose da fare in studio, di tutti i cantieri,
    // su una lavagna sola. Spostare una scheda cambia lo stato della voce vera.
    Route::middleware('module:kanban')->prefix('kanban')->group(function () {
        Route::get('/', [KanbanController::class, 'index']);
        Route::put('{cosa}', [KanbanController::class, 'sposta']);
    });

    Route::post('cantieri/{cantiere}/artigiani', [CantiereController::class, 'attachArtigiano']);
    Route::put('cantieri/{cantiere}/artigiani/{artigiano}', [CantiereController::class, 'updateArtigiano']);
    Route::delete('cantieri/{cantiere}/artigiani/{artigiano}', [CantiereController::class, 'detachArtigiano']);

    Route::post('cantieri/{cantiere}/tecnici', [CantiereController::class, 'attachTecnico']);
    Route::put('cantieri/{cantiere}/tecnici/{tecnico}', [CantiereController::class, 'updateTecnico']);
    Route::delete('cantieri/{cantiere}/tecnici/{tecnico}', [CantiereController::class, 'detachTecnico']);

    // =====================================================================
    // Modulo sicurezza cantieri
    // Il lato documentale del cantiere: cosa serve, cosa manca, cosa scade.
    // =====================================================================

    // Il testo base della mail con cui partono i verbali, uno per specie.
    // Lo legge chiunque — parte a suo nome quando preme «invia» — e lo cambia
    // un amministratore: e' la voce dello studio verso committenti e imprese.
    Route::get('impostazioni/verbali', [ImpostazioniVerbaleController::class, 'index']);
    Route::put('impostazioni/verbali', [ImpostazioniVerbaleController::class, 'update']);

    // --- Verbali ----------------------------------------------------------
    //
    // Fuori dai gruppi dei moduli, e non per svista: i verbali sono di due
    // specie — di sopralluogo, che appartengono alla sicurezza, e di cantiere,
    // che appartengono al modulo `verbali` — e quale modulo serva dipende dal
    // `tipo` della singola riga, che il middleware non può guardare. Il
    // controllo lo fa il controller, che il tipo ce l'ha davanti: vedi
    // `VerbaleController::assicuraAccesso()`.
    Route::get('cantieri/{cantiere}/verbali', [VerbaleController::class, 'index']);
    Route::post('cantieri/{cantiere}/verbali', [VerbaleController::class, 'store']);
    Route::put('verbali/{verbale}', [VerbaleController::class, 'update']);
    Route::delete('verbali/{verbale}', [VerbaleController::class, 'destroy']);
    Route::post('verbali/{verbale}/invia', [VerbaleController::class, 'invia']);
    // L'esito di un provvedimento del CSE, dopo l'invio: l'impresa si è
    // adeguata, il committente ha risposto. Non tocca il documento spedito.
    Route::put('verbali/{verbale}/esito', [VerbaleController::class, 'esito']);

    // Il PDF del verbale, lo stesso che parte allegato alla mail: si scarica
    // dall'elenco, bozze comprese — che lo dicono nel nome del file.
    Route::get('verbali/{verbale}/pdf', [VerbaleController::class, 'pdf']);

    // Le foto di un verbale: si caricano, si descrivono, si riordinano, si
    // guardano dopo il controllo di accesso — come le foto delle cose da fare,
    // e per la stessa ragione: una foto di cantiere ritrae persone e stati dei
    // luoghi, e non sta a un indirizzo che chiunque può provare.
    Route::post('verbali/{verbale}/foto', [VerbaleController::class, 'caricaFoto']);
    Route::put('verbali/{verbale}/foto/{foto}', [VerbaleController::class, 'aggiornaFoto']);
    Route::delete('verbali/{verbale}/foto/{foto}', [VerbaleController::class, 'eliminaFoto']);
    Route::get('verbali/{verbale}/foto/{foto}', [VerbaleController::class, 'scaricaFoto']);

    Route::middleware('module:sicurezza')->group(function () {

        // Riepilogo di scadenze e documenti mancanti su tutti i cantieri
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // Il catalogo dei provvedimenti del CSE (art. 92 D.Lgs. 81/2008):
        // specie, inosservanze, proposte, esiti. È la legge, non un dato.
        Route::get('provvedimenti-cse/catalogo', [VerbaleController::class, 'catalogoProvvedimenti']);

        // Stato di completezza documentale di un cantiere
        Route::get('cantieri/{cantiere}/checklist', [CantiereController::class, 'checklist']);

        // Le verifiche ricorrenti da fare a ogni sopralluogo. Qui solo
        // l'elenco: l'esito si dà nel verbale di sopralluogo.
        Route::get('cantieri/{cantiere}/verifiche', [VerificaCantiereController::class, 'index']);
        Route::post('cantieri/{cantiere}/verifiche', [VerificaCantiereController::class, 'store']);
        Route::put('cantieri/{cantiere}/verifiche/ordine', [VerificaCantiereController::class, 'ordina']);
        Route::put('verifiche/{verifica}', [VerificaCantiereController::class, 'update']);
        Route::delete('verifiche/{verifica}', [VerificaCantiereController::class, 'destroy']);

        // La mail che chiede a un'impresa o a un artigiano i documenti scaduti
        // o in scadenza: prima l'anteprima, da rileggere e ritoccare, poi l'invio.
        Route::get('cantieri/{cantiere}/sollecito-documenti/{tipo}/{id}', [SollecitoDocumentiController::class, 'anteprima'])
            ->whereIn('tipo', ['impresa', 'artigiano'])->whereNumber('id');
        Route::post('cantieri/{cantiere}/sollecito-documenti/{tipo}/{id}', [SollecitoDocumentiController::class, 'invia'])
            ->whereIn('tipo', ['impresa', 'artigiano'])->whereNumber('id');

        // Token della pagina pubblica: espone la checklist documentale del
        // cantiere a chi ha il link, quindi vive con il modulo sicurezza.
        Route::post('cantieri/{cantiere}/token-pubblico', [CantiereController::class, 'generaToken']);
        Route::delete('cantieri/{cantiere}/token-pubblico', [CantiereController::class, 'revocaToken']);

        // I tipi li legge chiunque lavori alla sicurezza, perché dicono cosa
        // manca; cambiarli è da amministratori. Eliminare un tipo si porta via
        // a cascata tutti i documenti caricati con quel tipo, in ogni cantiere
        // dello studio: non è un gesto da lasciare a ogni editor.
        Route::get('document-types', [DocumentTypeController::class, 'index']);
        Route::middleware('admin')->group(function () {
            Route::post('document-types', [DocumentTypeController::class, 'store']);
            Route::put('document-types/{documentType}', [DocumentTypeController::class, 'update']);
            Route::delete('document-types/{documentType}', [DocumentTypeController::class, 'destroy']);
        });

        // Documenti e allegati
        Route::post('documents', [DocumentController::class, 'store']);
        Route::put('documents/{document}', [DocumentController::class, 'update']);
        Route::get('documents/{document}/download', [DocumentController::class, 'download']);
        Route::delete('documents/{document}', [DocumentController::class, 'destroy']);
    });

    // =====================================================================
    // Modulo segnalazioni
    // Difetti, proposte e domande, gestiti in Redmine. Aperte anche alla sola
    // lettura: vedi EnsureUserCanWrite.
    // =====================================================================

    Route::middleware('module:segnalazioni')->group(function () {
        Route::get('segnalazioni', [SegnalazioneController::class, 'index']);
        Route::post('segnalazioni', [SegnalazioneController::class, 'store'])->middleware('throttle:10,1');
    });

    // =====================================================================
    // Modulo PSC e fascicolo
    // Il piano di sicurezza e coordinamento e il fascicolo dell'opera,
    // composti dalla libreria dello studio. Vedi docs/psc.md.
    // =====================================================================

    Route::middleware('module:psc')->group(function () {

        // La libreria dello studio: lavorazioni e interventi tipo, testi
        // ricorrenti, misure dei rischi. La scrive chi ha il modulo.
        Route::get('libreria-sicurezza', [LibreriaSicurezzaController::class, 'index']);
        Route::get('libreria-sicurezza/esporta', [LibreriaSicurezzaController::class, 'esporta']);
        Route::post('libreria-sicurezza/importa', [LibreriaSicurezzaController::class, 'importa']);
        Route::post('libreria-sicurezza/voci', [LibreriaSicurezzaController::class, 'storeVoce']);
        Route::put('libreria-sicurezza/voci/{voce}', [LibreriaSicurezzaController::class, 'updateVoce']);
        Route::delete('libreria-sicurezza/voci/{voce}', [LibreriaSicurezzaController::class, 'destroyVoce']);
        Route::put('libreria-sicurezza/testi/{chiave}', [LibreriaSicurezzaController::class, 'aggiornaTesto'])
            ->where('chiave', '[a-z_]+\.[a-z_]+');

        // Il piano del cantiere, uno per specie: {tipo} è 'psc' o 'fascicolo'.
        Route::get('cantieri/{cantiere}/piani/{tipo}', [PianoSicurezzaController::class, 'show']);
        Route::post('cantieri/{cantiere}/piani/{tipo}', [PianoSicurezzaController::class, 'store']);
        // Da dove prendere una voce: libreria e piani degli altri cantieri.
        Route::get('cantieri/{cantiere}/piani/{tipo}/origini', [PianoSicurezzaController::class, 'origini']);
        // Copiare un piano intero, o le parti scelte, da un altro cantiere
        // dello stesso studio.
        Route::get('cantieri/{cantiere}/piani/{tipo}/copiabili', [PianoSicurezzaController::class, 'copiabili']);
        Route::post('cantieri/{cantiere}/piani/{tipo}/copia', [PianoSicurezzaController::class, 'copia']);

        Route::put('piani/{piano}', [PianoSicurezzaController::class, 'update']);
        Route::delete('piani/{piano}', [PianoSicurezzaController::class, 'destroy']);
        // L'immagine dell'area: una per cantiere, la stampano PSC e fascicolo.
        Route::post('cantieri/{cantiere}/inquadramento', [PianoSicurezzaController::class, 'caricaInquadramento']);
        Route::get('cantieri/{cantiere}/inquadramento', [PianoSicurezzaController::class, 'immagineInquadramento']);
        Route::delete('cantieri/{cantiere}/inquadramento', [PianoSicurezzaController::class, 'togliInquadramento']);
        Route::post('piani/{piano}/voci', [PianoSicurezzaController::class, 'aggiungiVoce']);
        Route::put('piani/{piano}/ordine', [PianoSicurezzaController::class, 'ordinaVoci']);
        Route::get('piani/{piano}/da-gantt', [PianoSicurezzaController::class, 'daGantt']);
        Route::post('piani/{piano}/da-gantt', [PianoSicurezzaController::class, 'importaDaGantt']);
        Route::put('voci-piano/{voce}', [PianoSicurezzaController::class, 'aggiornaVoce']);
        Route::delete('voci-piano/{voce}', [PianoSicurezzaController::class, 'eliminaVoce']);
        Route::post('voci-piano/{voce}/in-libreria', [PianoSicurezzaController::class, 'salvaInLibreria']);

        // Il documento: la bozza composta adesso, o una revisione congelata.
        // ?formato=docx per il Word, altrimenti PDF. GET perché non cambia
        // niente: lo scarica anche chi ha la sola lettura.
        Route::get('piani/{piano}/documento', [PianoSicurezzaController::class, 'documento']);
        Route::post('piani/{piano}/revisioni', [PianoSicurezzaController::class, 'emetti']);
        Route::get('revisioni-piano/{revisione}/documento', [PianoSicurezzaController::class, 'documentoRevisione']);
        Route::delete('revisioni-piano/{revisione}', [PianoSicurezzaController::class, 'eliminaRevisione']);
    });

    // =====================================================================
    // Modulo pianificazione e Gantt
    // Il lato temporale dello stesso cantiere: chi fa cosa e quando.
    // =====================================================================

    Route::middleware('module:gantt')->group(function () {

        // Diagrammi di un cantiere
        Route::get('cantieri/{cantiere}/gantt', [GanttController::class, 'index']);
        // Vista d'insieme: le lavorazioni di tutti i diagrammi marcati per il
        // calendario, in una lista piatta.
        Route::get('cantieri/{cantiere}/calendario', [GanttController::class, 'calendario']);
        Route::post('cantieri/{cantiere}/gantt', [GanttController::class, 'store']);
        // Le imprese non ancora scelte del cantiere: quante lavorazioni hanno,
        // e il passaggio a quella vera quando la si sceglie. Nascono dal
        // dialogo della lavorazione, scrivendone il nome.
        Route::get('cantieri/{cantiere}/imprese-da-definire', [ImpresaDaDefinireController::class, 'index']);
        Route::post('cantieri/{cantiere}/imprese-da-definire/{daDefinire}/sostituisci', [ImpresaDaDefinireController::class, 'sostituisci']);
        Route::delete('cantieri/{cantiere}/imprese-da-definire/{daDefinire}', [ImpresaDaDefinireController::class, 'destroy']);
        Route::put('gantt/{gantt}', [GanttController::class, 'update']);
        Route::delete('gantt/{gantt}', [GanttController::class, 'destroy']);
        // Copia nello stesso cantiere: uno scenario da provare senza toccare
        // quello buono.
        Route::post('gantt/{gantt}/duplica', [GanttController::class, 'duplica']);

        // Colloca nel tempo un diagramma a giorni relativi: traslazione, non
        // riscrittura del piano.
        Route::post('gantt/{gantt}/fissa-inizio', [GanttController::class, 'fissaInizio']);
        // …e il percorso inverso: torna a contare i giorni dal primo.
        Route::post('gantt/{gantt}/rendi-relativo', [GanttController::class, 'rendiRelativo']);

        // Annulla e rifai: lo stato del programma prima e dopo ogni modifica,
        // e il ripristino di uno di quegli stati. Vedi `IstantaneaGantt`.
        Route::get('gantt/{gantt}/istantanea', [GanttController::class, 'istantanea']);

        // Il cronoprogramma in PDF: tabella e diagramma a fogli con il
        // cartiglio. POST perché i fogli li disegna il browser.
        // Il limite perché la rendono anche i lettori (è esclusa da 'scrittura') e
        // ogni richiesta tiene dompdf occupato per secondi.
        Route::post('gantt/{gantt}/pdf', [StampaGanttController::class, 'stampa'])->middleware('throttle:10,1');
        Route::post('gantt/{gantt}/ripristina', [GanttController::class, 'ripristina']);

        // Pubblicazione: genera o revoca il token del feed .ics
        Route::post('gantt/{gantt}/pubblica', [GanttController::class, 'pubblica']);
        Route::delete('gantt/{gantt}/pubblica', [GanttController::class, 'revocaPubblicazione']);

        // Computo metrico: lo stesso formato CSV nelle due direzioni.
        // L'importazione è in due passi — prima si guarda, poi si scrive —
        // perché in mezzo c'è da abbinare i nomi delle imprese all'anagrafica.
        Route::get('gantt/{gantt}/computo', [ComputoController::class, 'esporta']);
        Route::post('gantt/{gantt}/computo/anteprima', [ComputoController::class, 'anteprima']);
        Route::post('gantt/{gantt}/computo', [ComputoController::class, 'importa']);

        // Lavorazioni
        Route::get('gantt/{gantt}/lavorazioni', [LavorazioneController::class, 'index']);
        Route::post('gantt/{gantt}/lavorazioni', [LavorazioneController::class, 'store']);
        Route::put('lavorazioni/{lavorazione}', [LavorazioneController::class, 'update']);
        Route::delete('lavorazioni/{lavorazione}', [LavorazioneController::class, 'destroy']);
        Route::put('lavorazioni/{lavorazione}/dipendenze', [LavorazioneController::class, 'dipendenze']);

        // Riordino: arriva la sequenza di visualizzazione completa, non i
        // singoli spostamenti.
        Route::put('gantt/{gantt}/ordine', [LavorazioneController::class, 'riordina']);

        // Promemoria: al massimo uno per lavorazione, quindi salvare è sempre
        // un upsert e non serve una rotta di creazione distinta.
        Route::put('lavorazioni/{lavorazione}/promemoria', [PromemoriaController::class, 'salva']);
        Route::delete('lavorazioni/{lavorazione}/promemoria', [PromemoriaController::class, 'elimina']);
    });

    // =====================================================================
    // Modulo disegni
    // Le tavole dello stesso cantiere, da guardare senza avere un CAD.
    // =====================================================================

    Route::middleware('module:disegni')->group(function () {

        Route::get('cantieri/{cantiere}/disegni', [DisegnoController::class, 'index']);
        Route::post('cantieri/{cantiere}/disegni', [DisegnoController::class, 'store']);

        // Una pagina per appunti: non si carica, la scrive il server con lo
        // sfondo scelto. Lo sfondo si cambia dal foglio aperto, quando si vuole.
        Route::post('cantieri/{cantiere}/disegni/foglio', [DisegnoController::class, 'creaFoglio']);
        Route::put('disegni/{disegno}/sfondo', [DisegnoController::class, 'cambiaSfondo']);

        // Il singolo disegno porta con sé lo stato dei livelli, che l'elenco
        // non manda: sono decine di righe per tavola e servono solo a chi apre.
        Route::get('disegni/{disegno}', [DisegnoController::class, 'show']);
        Route::put('disegni/{disegno}', [DisegnoController::class, 'update']);
        Route::delete('disegni/{disegno}', [DisegnoController::class, 'destroy']);

        // Un disegno aperto solo per guardarlo (`temporaneo` al caricamento)
        // che si decide di tenere, finché è ancora aperto.
        Route::post('disegni/{disegno}/conserva', [DisegnoController::class, 'conserva']);

        // I due file dello stesso disegno: quello che legge il browser e quello
        // che è stato caricato. Sono GET perché non cambiano niente — le scarica
        // anche chi ha accesso in sola lettura, che è poi chi guarda i disegni.
        Route::get('disegni/{disegno}/dxf', [DisegnoController::class, 'dxf']);
        Route::get('disegni/{disegno}/originale', [DisegnoController::class, 'originale']);

        // La miniatura: l'immagine piccola che fa riconoscere la tavola
        // nell'elenco. La compone il browser — è l'unico che sa disegnare un
        // disegno — e la manda qui; leggerla è di chiunque veda il cantiere,
        // cambiarla è una modifica come le altre.
        Route::get('disegni/{disegno}/miniatura', [DisegnoController::class, 'miniatura']);
        Route::post('disegni/{disegno}/miniatura', [DisegnoController::class, 'impostaMiniatura']);

        // Come ci si mette a posto una tavola: quali livelli accendere
        // (gruppi) e dove inquadrare. Appartengono al disegno, arrivano con il
        // suo elenco, e si passano da una tavola all'altra per scelta.
        //
        // Crearli è una modifica, quindi la sola lettura ne resta fuori — ci
        // pensa il middleware `scrittura` sull'intero gruppo autenticato.
        // **Applicarli invece non tocca niente e non passa di qui**: succede
        // nel browser, così le scorciatoie servono anche a chi guarda e basta,
        // che è poi la maggior parte di chi apre un disegno.
        Route::post('disegni/{disegno}/gruppi', [DisegnoController::class, 'creaGruppo']);
        Route::put('gruppi-livelli/{gruppo}', [DisegnoController::class, 'aggiornaGruppo']);
        Route::delete('gruppi-livelli/{gruppo}', [DisegnoController::class, 'eliminaGruppo']);

        Route::post('disegni/{disegno}/inquadrature', [DisegnoController::class, 'creaInquadratura']);
        Route::put('inquadrature/{inquadratura}', [DisegnoController::class, 'aggiornaInquadratura']);
        Route::delete('inquadrature/{inquadratura}', [DisegnoController::class, 'eliminaInquadratura']);

        // Gli appunti presi a mano sopra la tavola. Salvarli sul disegno è una
        // modifica come le altre; annotare senza salvare no, e infatti non
        // passa di qui — il foglio di sessione vive nel browser di chi guarda.
        Route::post('disegni/{disegno}/lucidi', [DisegnoController::class, 'creaLucido']);
        Route::post('disegni/{disegno}/lucidi/unisci', [DisegnoController::class, 'unisciLucidi']);
        Route::put('lucidi/{lucido}', [DisegnoController::class, 'aggiornaLucido']);
        // Chi scrive su un foglio lo prende, e gli altri non lo riscrivono (PresaFoglio).
        Route::post('lucidi/{lucido}/presa', [DisegnoController::class, 'prendiLucido']);
        Route::delete('lucidi/{lucido}/presa', [DisegnoController::class, 'lasciaLucido']);
        Route::delete('lucidi/{lucido}', [DisegnoController::class, 'eliminaLucido']);

        // Il PDF di quello che si sta guardando, appunti compresi. È un POST
        // perché l'immagine della tavola annotata la compone il browser e
        // arriva nel corpo della richiesta, ma non salva niente: per questo
        // resta aperto anche alla sola lettura (vedi `EnsureUserCanWrite`).
        Route::post('disegni/{disegno}/appunti/pdf', [DisegnoController::class, 'pdfAppunti']);

        // Il disegno con dentro i fogli di appunti come layer veri, da riaprire
        // in CAD. Esce in DXF anche da un DWG: vedi `dxfConAppunti()`.
        // È un POST perché i fogli arrivano dal browser — il foglio di sessione
        // il server non ce l'ha — e non perché salvi qualcosa.
        Route::post('disegni/{disegno}/appunti/dxf', [DisegnoController::class, 'dxfConAppunti']);

        // Prendersi il lavoro già fatto su un'altra tavola. Rotta a sé e non un
        // campo del caricamento: capita di accorgersene dopo, e allora l'unica
        // alternativa sarebbe ricaricare il file.
        Route::post('disegni/{disegno}/eredita', [DisegnoController::class, 'ereditaDa']);

        // I link in sola lettura: la tavola com'è adesso — livelli,
        // inquadratura, appunti — per chi non ha un account. Crearli e
        // revocarli è di chi scrive sul cantiere. Vedi LinkDisegnoController.
        Route::get('disegni/{disegno}/link', [LinkDisegnoController::class, 'index']);
        Route::post('disegni/{disegno}/link', [LinkDisegnoController::class, 'store']);
        Route::put('link-disegni/{link}', [LinkDisegnoController::class, 'update']);
        Route::delete('link-disegni/{link}', [LinkDisegnoController::class, 'destroy']);

        // Le versioni: la revisione della stessa tavola, con appunti, gruppi,
        // inquadrature e link che restano dove sono. La versione attuale è il
        // disegno; queste sono le precedenti, da guardare e da scaricare.
        Route::post('disegni/{disegno}/versioni', [DisegnoController::class, 'caricaVersione']);
        Route::get('versioni-disegni/{versione}/vista', [DisegnoController::class, 'vistaVersione']);
        Route::get('versioni-disegni/{versione}/originale', [DisegnoController::class, 'originaleVersione']);
        Route::delete('versioni-disegni/{versione}', [DisegnoController::class, 'eliminaVersione']);
    });

    // --- Modulo fotografie --------------------------------------------------
    // I punti sulle tavole con le loro foto, le etichette e la cronologia di
    // tutte le foto del cantiere. Che il cantiere usi il modulo — e per i
    // punti anche i disegni — lo controlla `FotografieController`.
    Route::middleware('module:fotografie')->group(function () {
        Route::get('cantieri/{cantiere}/fotografie', [FotografieController::class, 'cronologia']);
        // Le sole etichette usate, per suggerirle sulle tavole.
        Route::get('cantieri/{cantiere}/fotografie/etichette', [FotografieController::class, 'etichetteCantiere']);
        // Foto caricate dalla linguetta stessa, attaccate al cantiere e basta.
        Route::post('cantieri/{cantiere}/fotografie', [FotografieController::class, 'caricaFoto']);
        Route::delete('cantieri/{cantiere}/fotografie/{allegato}', [FotografieController::class, 'eliminaFotoCantiere']);
        // Le foto scelte nella cronologia, tutte insieme: le chiavi stanno nel corpo.
        Route::put('cantieri/{cantiere}/fotografie/etichette', [FotografieController::class, 'etichetteMultiple']);
        Route::delete('cantieri/{cantiere}/fotografie', [FotografieController::class, 'eliminaFotoMultiple']);

        Route::get('disegni/{disegno}/punti-foto', [FotografieController::class, 'punti']);
        // La firma dei punti: la tavola aperta la chiede di continuo per
        // mostrare in tempo reale le foto che arrivano dal telefono.
        Route::get('disegni/{disegno}/punti-foto/firma', [FotografieController::class, 'firmaPunti']);
        // Le foto posizionate in uno ZIP pronto per Wedge (tavole + wedge.json).
        Route::get('cantieri/{cantiere}/fotografie/wedge', EsportazioneWedgeController::class)
            ->middleware('throttle:esportazione');
        Route::get('cantieri/{cantiere}/fotografie/wedge/riepilogo', [EsportazioneWedgeController::class, 'riepilogo']);
        // I punti comuni fra le tavole: con quelli una foto messa sul DXF si
        // vede anche sul PDF dello stesso piano, ed esce per Wedge.
        Route::get('disegni/{disegno}/punti-comuni', [PuntiComuniController::class, 'index']);
        Route::put('disegni/{disegno}/punti-comuni', [PuntiComuniController::class, 'salva']);
        Route::delete('disegni/{disegno}/punti-comuni/{riferimento}', [PuntiComuniController::class, 'elimina']);
        Route::post('disegni/{disegno}/punti-foto', [FotografieController::class, 'creaPunto']);
        // POST e non PUT: può portare l'anteprima rifatta, cioè un file, e PHP
        // non legge i file di una PUT multipart.
        Route::post('punti-foto/{punto}', [FotografieController::class, 'aggiornaPunto']);
        Route::delete('punti-foto/{punto}', [FotografieController::class, 'eliminaPunto']);
        Route::get('punti-foto/{punto}/anteprima', [FotografieController::class, 'anteprima']);
        Route::post('punti-foto/{punto}/foto', [FotografieController::class, 'aggiungiFoto']);
        Route::delete('punti-foto/{punto}/foto/{allegato}', [FotografieController::class, 'eliminaFoto']);

        // Una foto qualsiasi del cantiere — `allegato` (note, cose da fare,
        // punti, cantiere) o `verbale` — per la cronologia.
        Route::put('fotografie/{tipo}/{id}/etichette', [FotografieController::class, 'etichette'])
            ->whereIn('tipo', ['allegato', 'verbale'])->whereNumber('id');
        Route::get('fotografie/{tipo}/{id}/miniatura', [FotografieController::class, 'miniatura'])
            ->whereIn('tipo', ['allegato', 'verbale'])->whereNumber('id');

        // Appunti e quote scritti sopra una foto. Il PDF è un POST perché
        // l'immagine composta arriva dal browser, e come per le tavole lo può
        // chiedere anche chi ha la sola lettura (vedi `EnsureUserCanWrite`).
        Route::get('fotografie/{tipo}/{id}/appunti', [FotografieController::class, 'appunti'])
            ->whereIn('tipo', ['allegato', 'verbale'])->whereNumber('id');
        Route::put('fotografie/{tipo}/{id}/appunti', [FotografieController::class, 'salvaAppunti'])
            ->whereIn('tipo', ['allegato', 'verbale'])->whereNumber('id');
        Route::post('fotografie/{tipo}/{id}/appunti/pdf', [FotografieController::class, 'pdfAppunti'])
            ->whereIn('tipo', ['allegato', 'verbale'])->whereNumber('id');
    });

});
