<?php

namespace App\Http\Middleware;

use App\Enums\Ruolo;
use App\Models\User;
use App\Support\Demo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nella demo, le poche operazioni che un visitatore non deve poter fare.
 *
 * Gli account sono pubblici e condivisi da chiunque passi, quindi la regola è:
 * si può fare tutto quello che si farebbe con il programma vero, tranne tre
 * famiglie di cose.
 *
 * 1. **Rovinare la demo agli altri fino alla notte.** Cambiare la password di
 *    un account pubblico, o eliminarlo, o toglierlo dall'amministrazione,
 *    lascerebbe fuori tutti quelli che arrivano dopo.
 * 2. **Portare qualcosa fuori dal server.** Un collegamento pubblico farebbe
 *    della demo un posto dove pubblicare file a nome del dominio; i canali di
 *    notifica e i calendari esterni farebbero partire richieste verso
 *    indirizzi scelti da chiunque; le segnalazioni finirebbero nel Redmine del
 *    progetto. La posta non è in elenco perché in demo va comunque solo nel
 *    log (vedi AppServiceProvider): un verbale «inviato» si può provare.
 *
 * 3. **Caricare file.** Qualunque file, su qualunque rotta: una foto o un PDF
 *    caricato resta lì fino alla notte sotto gli occhi di ogni visitatore, e
 *    la demo diventerebbe un posto dove mettere materiale illegale o
 *    inappropriato. Il controllo guarda la richiesta, non la rotta, così vale
 *    anche per i caricamenti che verranno. Disegni, foto e documenti li mette
 *    il seeder, compreso il materiale preparato da chi gestisce la demo
 *    (database/seeders/Demo/materiale, vedi docs/demo.md).
 *
 * Tutto il resto, compreso cancellare cantieri o creare utenti, resta
 * permesso: lo rimette a posto il ripristino notturno, ed è proprio quello
 * che un visitatore vuole provare.
 *
 * In più, un tetto alle scritture per indirizzo IP (vedi SCRITTURE_AL_MINUTO).
 *
 * Fuori dalla demo questo middleware non fa niente.
 */
class ProtezioneDemo
{
    /**
     * [metodi, rotta, motivo]: la rotta è un'espressione sul modello della
     * rotta abbinata (`api/users/{user}`), non sul path della richiesta.
     *
     * Il path arriva com'è stato scritto, ancora codificato, mentre il router
     * lo abbina dopo averlo decodificato: `api/profilo/%70assword` raggiunge
     * la rotta della password ma non somiglia a `api/profilo/password`. Con il
     * path, una lettera codificata bastava a passare ogni blocco. Il modello
     * della rotta è uno solo comunque sia scritto l'indirizzo.
     */
    private const BLOCCATE = [
        [['PUT'], '#^api/profilo/password$#', 'Nella demo la password degli account non si cambia: la usano tutti i visitatori.'],
        [['POST', 'PUT', 'PATCH', 'DELETE'], '#^api/profilo/due-fattori(/|$)#', 'Nella demo la verifica in due passaggi è spenta: un codice sul telefono di un visitatore chiuderebbe fuori tutti gli altri.'],
        [['POST'], '#^api/password/(richiedi|imposta)$#', 'Nella demo le password non si reimpostano: sono quelle scritte nella pagina di accesso.'],
        [['POST', 'PUT', 'PATCH', 'DELETE'], '#^api/profilo/canali(/|$)#', 'Nella demo le notifiche non escono dal server: niente email, Telegram, ntfy o notifiche push.'],
        [['POST', 'PUT', 'PATCH'], '#^api/profilo/giornata/calendari(/|$)#', 'Nella demo non ci si iscrive a calendari esterni.'],
        [['POST', 'PUT', 'PATCH'], '#^api/profilo/da-fare/collegamenti(/|$)#', 'Nella demo non ci si collega a server esterni.'],
        [['POST'], '#^api/segnalazioni(/|$)#', 'Nella demo le segnalazioni sono spente: per un problema scrivi sul repository del progetto.'],
        [['POST'], '#^api/cantieri/\{cantiere\}/token-pubblico$#', 'Nella demo i collegamenti pubblici sono spenti: renderebbero i file caricati raggiungibili da chiunque.'],
        [['POST'], '#^api/gantt/\{gantt\}/pubblica$#', 'Nella demo i collegamenti pubblici sono spenti: renderebbero i dati raggiungibili da chiunque.'],
        [['POST'], '#^api/disegni/\{disegno\}/link$#', 'Nella demo i link alle tavole sono spenti: renderebbero i disegni raggiungibili da chiunque.'],
    ];

    /**
     * Quante richieste che scrivono può fare un indirizzo IP in un minuto.
     *
     * Fuori dalla demo le rotte autenticate non hanno un freno generale, e non
     * serve: chi entra è qualcuno dello studio. Qui entra chiunque, e ogni
     * nota, lavorazione o voce del registro è una riga in più nel database,
     * che sta sullo stesso disco della produzione: uno script che crea note
     * senza sosta lo riempirebbe in qualche ora, e la quota dello studio
     * conta i file, non le righe. Centoventi al minuto sono due al secondo
     * per un minuto intero, più di quanto faccia una persona che trascina
     * barre nel Gantt o carica una cartella di foto; uno script si ferma
     * dopo i primi secondi.
     *
     * Il seeder della demo passa dalle stesse rotte, da console e tutto
     * dallo stesso indirizzo: lui resta fuori dal conto. Le prove no, girano
     * anche loro da console ma devono poter vedere il freno.
     */
    private const SCRITTURE_AL_MINUTO = 120;

    public function handle(Request $request, Closure $next): Response
    {
        if (! Demo::attiva() || $request->isMethodSafe()) {
            return $next($request);
        }

        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            $chiave = 'demo-scritture:'.$request->ip();

            if (RateLimiter::tooManyAttempts($chiave, self::SCRITTURE_AL_MINUTO)) {
                return response()->json([
                    'message' => 'Nella demo si possono fare al massimo '.self::SCRITTURE_AL_MINUTO.' modifiche al minuto. Riprova fra '.RateLimiter::availableIn($chiave).' secondi.',
                    'demo' => true,
                ], 429);
            }

            RateLimiter::hit($chiave, 60);
        }

        // Il middleware sta nel gruppo api, quindi la rotta è già abbinata. Se
        // un giorno non lo fosse, il path decodificato è quello che vede il
        // router.
        $percorso = $request->route()?->uri() ?? $request->decodedPath();
        $metodo = $request->method();

        foreach (self::BLOCCATE as [$metodi, $schema, $motivo]) {
            if (in_array($metodo, $metodi, true) && preg_match($schema, $percorso)) {
                return $this->rifiuta($motivo);
            }
        }

        if ($request->allFiles() !== [] && ! $this->puoCaricare($request)) {
            return $this->rifiuta('Nella demo non si caricano file: disegni, foto e documenti sono quelli di esempio, e si possono aprire, annotare e scaricare.');
        }

        // Gli account pubblici, e il superadmin di chi gestisce la demo, non si
        // modificano, non si eliminano e non si reinvitano (l'invito
        // reimposterebbe la password).
        if (preg_match('#^api/users/\{user\}(/reinvita|/due-fattori)?$#', $percorso) && in_array($metodo, ['PUT', 'PATCH', 'DELETE', 'POST'], true)) {
            $bersaglio = $request->route('user');
            if (! $bersaglio instanceof User) {
                $bersaglio = User::find($bersaglio);
            }

            if (Demo::protetto($bersaglio)) {
                return $this->rifiuta('Nella demo gli account pubblici non si modificano e non si eliminano: puoi crearne di nuovi e provare su quelli.');
            }
        }

        return $next($request);
    }

    /**
     * Chi può mandare file nella demo: il seeder, che la riempie di notte, e
     * il superadmin di chi la gestisce, per provare un disegno prima di
     * metterlo nel materiale (vedi docs/demo.md). Il superadmin per ruolo
     * vero, non per la modalità in cui sta guardando.
     */
    private function puoCaricare(Request $request): bool
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return true;
        }

        return $request->user()?->ruoloReale() === Ruolo::Superadmin;
    }

    private function rifiuta(string $motivo): Response
    {
        return response()->json(['message' => $motivo, 'demo' => true], 403);
    }
}
