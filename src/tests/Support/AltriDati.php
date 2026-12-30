<?php

namespace Tests\Support;

use App\Models\CalendarioPersonale;
use App\Models\CanaleNotifica;
use App\Models\CollegamentoCaldav;
use App\Models\ListaCaldav;
use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\Disegno;
use App\Models\Lavorazione;
use App\Models\NotaCantiere;
use App\Models\Promemoria;
use App\Models\PromemoriaConsegna;
use App\Models\User;
use App\Models\Verbale;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Quello che la demo non crea e alle prove serve: un esempio per ogni specie
 * di dato che ha una rotta sua (pratiche, preventivi, piani di sicurezza,
 * livelli delle tavole, calendari personali, ...). Senza, la prova
 * dell'isolamento non avrebbe un id da chiedere per quelle rotte.
 *
 * Si passa dalle API, come nella demo, tranne dove la creazione chiama un
 * servizio esterno (un calendario si scarica appena aggiunto, un canale ntfy
 * controlla che l'indirizzo risponda) o non ha una rotta (le notifiche nella
 * campanella le scrive il comando dei promemoria).
 */
final class AltriDati
{
    public static function aggiungi(User $admin, User $editor): void
    {
        $cantiere = Cantiere::withoutGlobalScopes()->where('organization_id', $admin->organization_id)->orderBy('id')->firstOrFail();
        self::nelCantiere($admin, $cantiere);
        self::delloStudioEPersonali($admin, $cantiere);
    }

    /**
     * Quello che sta dentro il cantiere. Il cantiere deve avere già una nota,
     * una cosa da fare, un verbale, una tavola e un'impresa collegata.
     */
    public static function nelCantiere(User $admin, Cantiere $cantiere): void
    {
        $c = $cantiere->id;
        $oggi = today()->toDateString();

        self::api($admin, 'POST', "cantieri/{$c}/pratiche", ['tipo' => 'Permesso di costruire', 'data' => $oggi]);
        self::api($admin, 'POST', "cantieri/{$c}/contatti", ['nome' => 'Carla', 'cognome' => 'Committente', 'ruolo' => 'Committente']);
        self::api($admin, 'POST', "cantieri/{$c}/verifiche", ['descrizione' => 'Controllo dei parapetti']);
        self::api($admin, 'POST', "cantieri/{$c}/inviti", ['email' => 'in-attesa-'.$c.'@altrove.example']);

        $impresa = $cantiere->imprese()->withoutGlobalScopes()->value('imprese.id');
        self::api($admin, 'POST', "cantieri/{$c}/preventivi", [
            'oggetto' => 'Opere murarie', 'importo' => 1000, 'fornitore_type' => 'impresa', 'fornitore_id' => $impresa,
        ]);

        $nota = NotaCantiere::where('cantiere_id', $c)->orderBy('id')->firstOrFail();
        self::api($admin, 'POST', "cantieri/{$c}/note/{$nota->id}/aggiornamenti", ['testo' => 'Risolto']);

        $cosa = CosaDaFare::where('cantiere_id', $c)->orderBy('id')->firstOrFail();
        self::api($admin, 'POST', "cantieri/{$c}/cose-da-fare/{$cosa->id}/commenti", ['testo' => 'Ci penso io']);

        // Una bozza: sul verbale inviato le foto non si toccano più.
        $verbale = Verbale::where('cantiere_id', $c)->where('stato', '!=', 'inviato')->orderBy('id')->firstOrFail();
        self::api($admin, 'POST', "verbali/{$verbale->id}/foto", [], ['foto' => UploadedFile::fake()->image('ponteggio.jpg', 64, 48)]);

        // Il piano di sicurezza, una voce, una revisione emessa, e una voce
        // della libreria dello studio.
        $piano = self::api($admin, 'POST', "cantieri/{$c}/piani/psc")['piano']['id'];
        self::api($admin, 'POST', "piani/{$piano}/voci", ['nome' => 'Scavi']);
        self::api($admin, 'POST', "piani/{$piano}/revisioni", ['data' => $oggi]);

        $disegno = Disegno::where('cantiere_id', $c)->orderBy('id')->firstOrFail();
        self::api($admin, 'POST', "disegni/{$disegno->id}/gruppi", ['nome' => 'Strutture', 'livelli' => []]);
        self::api($admin, 'POST', "disegni/{$disegno->id}/inquadrature", ['nome' => 'Ingresso', 'min_x' => 0, 'min_y' => 0, 'max_x' => 10, 'max_y' => 10]);
        self::api($admin, 'POST', "disegni/{$disegno->id}/lucidi", ['nome' => 'Appunti', 'tratti' => []]);
        self::api($admin, 'POST', "disegni/{$disegno->id}/link", [
            'nome' => 'Impresa',
            'stato' => ['accesi' => [], 'spenti' => [], 'colori' => 'originali', 'vista' => ['min_x' => 0, 'min_y' => 0, 'max_x' => 10, 'max_y' => 10]],
            'lucidi' => [],
        ]);
        self::api($admin, 'PUT', "disegni/{$disegno->id}/punti-comuni", ['nome' => 'Piano terra', 'punti' => ['A' => ['x' => 0, 'y' => 0]]]);
    }

    /** La libreria dello studio e le cose personali di chi è indicato. */
    public static function delloStudioEPersonali(User $admin, Cantiere $cantiere): void
    {
        $c = $cantiere->id;
        $oggi = today()->toDateString();

        self::api($admin, 'POST', 'libreria-sicurezza/voci', ['tipo' => 'psc', 'nome' => 'Lavori in quota']);

        // Le cose personali, che appartengono a una persona e non allo studio.
        self::api($admin, 'POST', 'profilo/aggiornamento/corsi', ['tipo' => 'abilitazione', 'ente' => 'Ordine degli ingegneri', 'data' => today()->subYears(2)->toDateString()]);
        self::api($admin, 'POST', 'profilo/aggiornamento/corsi', ['ente' => 'Ordine degli ingegneri', 'data' => $oggi, 'crediti' => 4]);
        self::api($admin, 'POST', 'profilo/giornata/impegni', ['data' => $oggi, 'ora_inizio' => '09:00', 'ora_fine' => '10:00', 'titolo' => 'Sopralluogo']);
        self::api($admin, 'POST', 'profilo/giornata/telefonate', ['data' => $oggi, 'chi' => 'Geometra Rossi', 'numero' => '333 1234567', 'cantiere_id' => $c]);

        CalendarioPersonale::create([
            'user_id' => $admin->id, 'nome' => 'Personale', 'url' => 'https://calendario.example/personale.ics',
            'colore' => '#7c4dbd', 'attivo' => true, 'letto_il' => now(),
        ]);
        // Le cose da fare personali; il collegamento a mano, perché
        // aggiungerlo dalla rotta cercherebbe subito gli elenchi sul server.
        self::api($admin, 'POST', 'profilo/da-fare/voci', ['titolo' => 'Rinnovare l\'iscrizione all\'ordine', 'priorita' => 'alta']);
        $collegamento = CollegamentoCaldav::query()->forceCreate([
            'organization_id' => $admin->organization_id, 'user_id' => $admin->id, 'nome' => 'Nextcloud',
            'url' => 'https://caldav.example', 'utente' => 'prove', 'password' => 'segreta', 'letto_il' => now(),
        ]);
        ListaCaldav::query()->forceCreate([
            'organization_id' => $admin->organization_id, 'user_id' => $admin->id, 'collegamento_caldav_id' => $collegamento->id,
            'url' => 'https://caldav.example/remote.php/dav/calendars/prove/attivita/', 'nome' => 'Attività', 'colore' => '#0082c9', 'attiva' => true,
        ]);
        CanaleNotifica::create([
            'user_id' => $admin->id, 'tipo' => 'ntfy', 'etichetta' => 'Telefono',
            'configurazione' => ['url' => 'https://ntfy.example/cantieri', 'username' => null, 'password' => null], 'attivo' => true,
        ]);

        $lavorazione = Lavorazione::whereHas('gantt', fn ($q) => $q->where('cantiere_id', $c))->orderBy('id')->firstOrFail();
        $promemoria = Promemoria::create([
            'lavorazione_id' => $lavorazione->id, 'creato_da' => $admin->id, 'notifica_il' => now()->subHour(), 'destinatari' => 'autore',
        ]);
        PromemoriaConsegna::create(['promemoria_id' => $promemoria->id, 'user_id' => $admin->id]);
    }

    public static function api(User $chi, string $metodo, string $percorso, array $dati = [], array $file = []): array
    {
        $token = $chi->createToken('prove')->plainTextToken;

        $richiesta = Request::create('/api/'.$percorso, $metodo, $dati, [], $file, [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'REMOTE_ADDR' => '127.0.0.1',
        ]);

        app('auth')->forgetGuards();
        $risposta = app(Kernel::class)->handle($richiesta);

        if ($risposta->getStatusCode() >= 300) {
            throw new RuntimeException("{$metodo} /api/{$percorso} ha risposto {$risposta->getStatusCode()}: ".mb_substr((string) $risposta->getContent(), 0, 600));
        }

        return json_decode((string) $risposta->getContent(), true) ?: [];
    }
}
