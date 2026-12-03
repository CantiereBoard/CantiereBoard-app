<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\InvitoCantiere;
use App\Models\User;
use App\Notifiche\Messaggio;
use App\Notifiche\Notificatore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gli inviti a un cantiere per le persone di un altro studio: chi li manda e
 * chi li riceve. Il perché di ogni scelta è in docs/ospiti.md.
 *
 * Due regole tengono insieme tutto:
 *
 * - **chi invita non scopre niente.** Che l'email abbia un account o no, la
 *   risposta è la stessa e nell'elenco compare l'email che ha scritto lui,
 *   in attesa. L'avviso parte solo se l'account c'è, e chi invita non lo sa;
 * - **chi riceve vede solo i suoi.** Gli inviti si cercano per l'email
 *   dell'utente collegato. Un id di un invito altrui risponde 404, come uno
 *   che non esiste.
 */
class InvitoCantiereController extends Controller
{
    // --- Dal lato del cantiere -------------------------------------------

    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->puoInvitare($cantiere, $request->user());

        return response()->json($cantiere->inviti()->orderBy('email')->get()
            ->map(fn (InvitoCantiere $i) => $this->perChiInvita($i))
            ->all());
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $chi = $request->user();
        $this->puoInvitare($cantiere, $chi);

        $dati = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'capabilities' => ['array'],
            'capabilities.*' => ['in:'.implode(',', Cantiere::CAPABILITIES)],
        ]);

        $email = InvitoCantiere::normalizza($dati['email']);
        $destinatario = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        // Un collega dello studio si condivide dall'elenco, e subito: un invito
        // da accettare sarebbe un passaggio in più per niente. Dirlo non
        // rivela nulla: i colleghi chi condivide li vede già.
        if ($destinatario !== null && (int) $destinatario->organization_id === (int) $cantiere->organization_id) {
            return response()->json(['message' => 'È un collega dello studio: condividi il cantiere scegliendolo dall\'elenco.'], 422);
        }

        // Chi è già dentro compare già fra i membri: anche qui non si rivela
        // niente che non si veda.
        if ($destinatario !== null && $cantiere->utenti()->whereKey($destinatario->id)->exists()) {
            return response()->json(['message' => 'Questa persona ha già accesso al cantiere.'], 422);
        }

        $invito = InvitoCantiere::updateOrCreate(
            ['cantiere_id' => $cantiere->id, 'email' => $email],
            ['capabilities' => $this->concedibili($cantiere, $chi, $dati['capabilities'] ?? []), 'invitato_da' => $chi->id],
        );

        if ($destinatario !== null && $invito->wasRecentlyCreated) {
            $this->avvisa($destinatario, $cantiere, $chi);
        }

        return response()->json($this->perChiInvita($invito), 201);
    }

    public function destroy(Request $request, Cantiere $cantiere, InvitoCantiere $invito): JsonResponse
    {
        $this->puoInvitare($cantiere, $request->user());
        abort_unless((int) $invito->cantiere_id === (int) $cantiere->id, 404);

        $invito->delete();

        return response()->json(null, 204);
    }

    // --- Dal lato di chi riceve ------------------------------------------

    public function miei(Request $request): JsonResponse
    {
        $inviti = InvitoCantiere::perUtente($request->user())
            ->with(['cantiere.organization:id,nome', 'autore:id,name'])
            ->orderByDesc('created_at')
            ->get()
            // Un cantiere eliminato porta via i suoi inviti; uno archiviato no,
            // ma si accetta lo stesso: è il proprietario a decidere.
            ->filter(fn (InvitoCantiere $i) => $i->cantiere !== null);

        return response()->json($inviti->map(fn (InvitoCantiere $i) => [
            'id' => $i->id,
            'cantiere' => [
                'nome' => $i->cantiere->nome,
                'comune' => $i->cantiere->comune,
            ],
            'studio' => $i->cantiere->organization?->nome,
            'invitato_da' => $i->autore?->name,
            'capabilities' => $i->capabilities ?? [],
            'creato_il' => $i->created_at?->toIso8601String(),
        ])->values()->all());
    }

    public function accetta(Request $request, InvitoCantiere $invito): JsonResponse
    {
        $utente = $request->user();
        $this->mio($invito, $utente);

        $cantiere = $invito->cantiere;
        abort_if($cantiere === null, 404);

        DB::transaction(function () use ($invito, $cantiere, $utente) {
            $cantiere->utenti()->syncWithoutDetaching([
                $utente->id => ['role' => 'member', 'capabilities' => $invito->capabilities ?? []],
            ]);
            $invito->delete();
        });

        return response()->json(['cantiere_id' => $cantiere->id]);
    }

    public function rifiuta(Request $request, InvitoCantiere $invito): JsonResponse
    {
        $this->mio($invito, $request->user());

        $invito->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------------

    /**
     * Invita chi può condividere: proprietario, amministratori dello studio
     * titolare, chi ha la spunta «condividi». Un ospite mai (lo esclude
     * `userCan`): chi entra nel cantiere lo decide lo studio che ne è titolare.
     */
    private function puoInvitare(Cantiere $cantiere, User $utente): void
    {
        abort_unless($cantiere->isVisibleTo($utente), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->userCan($utente, 'condividi'), 403, 'Non hai il permesso di invitare persone in questo cantiere.');
    }

    private function mio(InvitoCantiere $invito, User $utente): void
    {
        abort_unless($invito->email === InvitoCantiere::normalizza((string) $utente->email), 404);
    }

    /**
     * Le capacità che l'invito porta: mai «condividi», che un ospite non può
     * usare; e chi non è proprietario né amministra concede solo quelle che
     * ha.
     */
    private function concedibili(Cantiere $cantiere, User $chi, array $richieste): array
    {
        return array_values(array_filter(
            array_unique($richieste),
            fn (string $c) => $c !== 'condividi' && $cantiere->userCan($chi, $c),
        ));
    }

    private function perChiInvita(InvitoCantiere $invito): array
    {
        return [
            'id' => $invito->id,
            'email' => $invito->email,
            'capabilities' => $invito->capabilities ?? [],
            'creato_il' => $invito->created_at?->toIso8601String(),
        ];
    }

    /**
     * Dice alla persona che ha un invito. Come per la condivisione, un avviso
     * non partito non annulla l'invito: lo trova comunque entrando.
     */
    private function avvisa(User $destinatario, Cantiere $cantiere, User $chi): void
    {
        $base = rtrim((string) config('app.url'), '/');
        $studio = $cantiere->organization?->nome;

        try {
            app(Notificatore::class)->inviaA($destinatario, new Messaggio(
                titolo: "Invito al cantiere: {$cantiere->nome}",
                testo: "{$chi->name}".($studio ? " ({$studio})" : '')." ti ha invitato a lavorare sul cantiere «{$cantiere->nome}». "
                    .'Lo accetti o lo rifiuti dall\'elenco dei tuoi cantieri.',
                link: $base === '' ? null : "{$base}/cantieri",
            ));
        } catch (Throwable $e) {
            Log::warning("[inviti] avviso a {$destinatario->id} non riuscito: {$e->getMessage()}");
        }
    }
}
