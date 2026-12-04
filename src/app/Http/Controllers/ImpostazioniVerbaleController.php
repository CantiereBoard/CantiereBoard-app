<?php

namespace App\Http\Controllers;

use App\Enums\Ruolo;
use App\Models\User;
use App\Models\Verbale;
use App\Services\TestoMailDocumenti;
use App\Services\TestoMailVerbale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Il testo base della mail con cui partono i verbali.
 *
 * Uno per specie di verbale, e ciascuno visibile solo a chi ha il modulo che lo
 * riguarda: chi non fa sicurezza non deve trovarsi in impostazioni una casella
 * per una mail che non manderà mai.
 *
 * ## Chi può cambiarlo
 *
 * Lo **legge** chiunque, perché è quello che parte a suo nome quando preme
 * «invia» e deve poterlo sapere prima. Lo **cambia** un amministratore, come
 * per le mansioni e le etichette: è la voce dello studio verso committenti e
 * imprese, e un testo che ognuno riscrive a modo suo farebbe arrivare allo
 * stesso cantiere tre mail diverse.
 *
 * ## Anche la mail dei documenti
 *
 * Accanto ai verbali sta il testo con cui si chiedono a un'impresa i documenti
 * scaduti (vedi `TestoMailDocumenti`): è la stessa voce dello studio verso le
 * stesse imprese, con le stesse regole — lo legge chiunque, lo cambia un
 * amministratore — e una pagina a parte per una casella sola la si
 * cercherebbe senza trovarla. Ha i suoi segnaposti, quindi ogni sezione porta
 * i propri.
 */
class ImpostazioniVerbaleController extends Controller
{
    public function index(Request $request, TestoMailVerbale $testi): JsonResponse
    {
        $utente = $request->user();
        $organizzazione = $utente->organization;
        $salvati = $organizzazione?->impostazione(TestoMailVerbale::CHIAVE, []) ?? [];
        $salvati = is_array($salvati) ? $salvati : [];

        $esempio = TestoMailVerbale::esempio($organizzazione?->nome ?? '');

        $sezioni = [];

        foreach ($this->tipiVisibili($utente) as $tipo) {
            $corpo = trim((string) ($salvati[$tipo] ?? ''));
            $predefinito = TestoMailVerbale::predefinito($tipo);

            $sezioni[] = [
                'tipo' => $tipo,
                'nome' => match ($tipo) {
                    Verbale::CANTIERE => 'Verbali di cantiere',
                    Verbale::PROVVEDIMENTO => 'Provvedimenti del CSE',
                    default => 'Verbali di sopralluogo',
                },
                'modulo' => Verbale::MODULO[$tipo],
                // Il testo com'è salvato, vuoto compreso: l'interfaccia deve
                // poter dire «stai usando quello predefinito».
                'corpo' => $corpo,
                'predefinito' => $predefinito,
                // L'anteprima si fa qui e non nel browser: la sostituzione è
                // una sola, e due copie della stessa regola divergono.
                'anteprima' => $testi->sostituisci($corpo !== '' ? $corpo : $predefinito, null, $esempio),
                'segnaposti' => $this->segnaposti(TestoMailVerbale::segnaposti(), $esempio),
            ];
        }

        // Il sollecito dei documenti è del modulo sicurezza: a chi non lo usa
        // non serve, come la casella dei sopralluoghi.
        if (in_array('sicurezza', $utente->moduliAttivi(), true)) {
            $corpo = trim((string) ($organizzazione?->impostazione(TestoMailDocumenti::CHIAVE, '') ?? ''));
            $predefinito = TestoMailDocumenti::predefinito();
            $esempioDoc = TestoMailDocumenti::esempio($organizzazione?->nome ?? '');

            $sezioni[] = [
                'tipo' => self::DOCUMENTI,
                'nome' => 'Mail di richiesta dei documenti',
                'spiegazione' => 'È il testo proposto quando dalla scheda sicurezza di un cantiere si '
                    .'chiedono a un\'impresa o a un artigiano i documenti mancanti, scaduti o in scadenza. '
                    .'Chi la manda lo rilegge nell\'anteprima e può ritoccarlo prima di inviarlo.',
                'corpo' => $corpo,
                'predefinito' => $predefinito,
                'anteprima' => app(TestoMailDocumenti::class)->sostituisci($corpo !== '' ? $corpo : $predefinito, $esempioDoc),
                'segnaposti' => $this->segnaposti(TestoMailDocumenti::segnaposti(), $esempioDoc),
            ];
        }

        return response()->json([
            'sezioni' => $sezioni,
            'segnaposti' => $this->segnaposti(TestoMailVerbale::segnaposti(), $esempio),
            'modificabile' => $utente->amministra(),
            // A chi non può cambiarlo non basta sapere che «lo cambia un
            // amministratore»: deve sapere **chi**, o per chiedere una
            // correzione dovrebbe prima scoprire chi amministra — e la pagina
            // Utenti non la vede.
            'gestori' => $utente->amministra() ? [] : $this->gestori($utente),
        ]);
    }

    /** La sezione che non è un verbale: la richiesta dei documenti. */
    private const DOCUMENTI = 'documenti';

    /**
     * @param  array<string, string>  $segnaposti
     * @param  array<string, string>  $esempio
     * @return list<array{chiave: string, segnaposto: string, spiegazione: string, esempio: string}>
     */
    private function segnaposti(array $segnaposti, array $esempio): array
    {
        return array_map(
            fn (string $chiave, string $spiegazione) => [
                'chiave' => $chiave,
                'segnaposto' => '{{'.$chiave.'}}',
                'spiegazione' => $spiegazione,
                'esempio' => $esempio[$chiave] ?? '',
            ],
            array_keys($segnaposti),
            array_values($segnaposti),
        );
    }

    /**
     * Chi, in questo studio, può cambiare il testo.
     *
     * Gli amministratori dell'**organizzazione dell'utente**, non quelli
     * dell'installazione: a chi chiede una correzione serve un collega a cui
     * parlare, non il nome di chi gestisce il server. Con l'indirizzo, così
     * la richiesta parte da qui.
     *
     * @return list<array{nome: string, email: string}>
     */
    private function gestori(User $utente): array
    {
        if ($utente->organization_id === null) {
            return [];
        }

        return User::query()
            ->where('organization_id', $utente->organization_id)
            ->whereIn('role', [Ruolo::Admin->value, Ruolo::Superadmin->value])
            ->orderBy('name')
            ->get(['name', 'email'])
            ->map(fn (User $u) => ['nome' => $u->name, 'email' => $u->email])
            ->all();
    }

    public function update(Request $request, TestoMailVerbale $testi): JsonResponse
    {
        $utente = $request->user();

        abort_unless($utente->amministra(), 403, 'Il testo delle mail lo cambia un amministratore.');

        $dati = $request->validate([
            'tipo' => ['required', Rule::in($this->tipiModificabili($utente))],
            // Lungo quanto serve, ma non un romanzo: è il corpo di una mail che
            // accompagna un allegato, non il verbale stesso.
            'corpo' => ['nullable', 'string', 'max:5000'],
        ]);

        $organizzazione = $utente->organization;

        abort_if($organizzazione === null, 422, 'Nessuna organizzazione a cui salvare le impostazioni.');

        $corpo = trim((string) ($dati['corpo'] ?? ''));

        // Il testo dei documenti è uno solo e sta sotto la sua chiave; svuotato
        // la toglie, come per i verbali, e torna in vigore il predefinito.
        if ($dati['tipo'] === self::DOCUMENTI) {
            $organizzazione->impostaChiave(TestoMailDocumenti::CHIAVE, $corpo !== '' ? $corpo : null);

            return $this->index($request, $testi);
        }

        $salvati = $organizzazione->impostazione(TestoMailVerbale::CHIAVE, []);
        $salvati = is_array($salvati) ? $salvati : [];

        // Il testo svuotato **toglie** la chiave invece di salvare una stringa
        // vuota: così torna in vigore il predefinito, ed è quello che uno si
        // aspetta cancellando tutto.

        if ($corpo === '') {
            unset($salvati[$dati['tipo']]);
        } else {
            $salvati[$dati['tipo']] = $corpo;
        }

        $organizzazione->impostaChiave(TestoMailVerbale::CHIAVE, $salvati);

        return $this->index($request, $testi);
    }

    /**
     * Tutto quello che questo utente può trovarsi nelle impostazioni: le specie
     * di verbale, e la richiesta dei documenti se usa la sicurezza.
     *
     * @return list<string>
     */
    protected function tipiModificabili($utente): array
    {
        return [
            ...$this->tipiVisibili($utente),
            ...(in_array('sicurezza', $utente->moduliAttivi(), true) ? [self::DOCUMENTI] : []),
        ];
    }

    /**
     * Le specie di verbale di cui questo utente si occupa.
     *
     * @return list<string>
     */
    protected function tipiVisibili($utente): array
    {
        $moduli = $utente->moduliAttivi();

        return array_values(array_filter(
            [Verbale::SICUREZZA, Verbale::PROVVEDIMENTO, Verbale::CANTIERE],
            fn (string $tipo) => in_array(Verbale::MODULO[$tipo], $moduli, true),
        ));
    }
}
