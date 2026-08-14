<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\NotaCantiere;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Le note libere di un cantiere.
 *
 * Le vede chiunque veda il cantiere: sono appunti di lavoro condivisi, non
 * privati — chi scrive su una commessa condivisa sa che gli altri leggeranno.
 *
 * **Non c'è la modifica**, di proposito. Una nota è un appunto datato e
 * firmato; poterla riscrivere giorni dopo significherebbe poter far dire a
 * qualcuno una cosa che non ha detto. Chi sbaglia cancella e riscrive, e la
 * data nuova racconta quello che è successo davvero.
 *
 * Non appartiene a nessun modulo: una nota resta leggibile anche a chi ha solo
 * la sicurezza o solo il gantt, come il resto della scheda del cantiere.
 */
class NotaCantiereController extends Controller
{
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json(
            $cantiere->note()->with('autore:id,name')->get()
                ->map(fn (NotaCantiere $nota) => $this->mostra($nota, $request->user(), $cantiere))
                ->all()
        );
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'max:5000'],
        ]);

        $nota = $cantiere->note()->create([
            'user_id' => $request->user()->id,
            'testo' => trim($dati['testo']),
        ]);

        $nota->setRelation('autore', $request->user());

        return response()->json($this->mostra($nota, $request->user(), $cantiere), 201);
    }

    public function destroy(Request $request, Cantiere $cantiere, NotaCantiere $nota): JsonResponse
    {
        $this->visibile($cantiere, $request);

        // La nota dev'essere di questo cantiere: senza il controllo, l'id di
        // una nota altrui passato a una rotta a cui si ha accesso la
        // cancellerebbe.
        abort_unless($nota->cantiere_id === $cantiere->id, 404);

        abort_unless(
            $this->puoEliminare($nota, $request->user(), $cantiere),
            403,
            'Puoi eliminare solo le note che hai scritto tu.'
        );

        $nota->delete();

        return response()->json(['eliminata' => true]);
    }

    private function visibile(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    /**
     * Chi cancella: l'autore, oppure chi comanda sul cantiere.
     *
     * Il secondo caso serve alle note di un collaboratore che se n'è andato e a
     * quelle di chi è stato eliminato dal sistema, che resterebbero lì senza
     * firma e senza nessuno che possa toglierle.
     */
    private function puoEliminare(NotaCantiere $nota, User $utente, Cantiere $cantiere): bool
    {
        return $nota->user_id === $utente->id
            || $cantiere->isOwner($utente)
            || $utente->amministra();
    }

    /** @return array<string, mixed> */
    private function mostra(NotaCantiere $nota, User $utente, Cantiere $cantiere): array
    {
        return [
            'id' => $nota->id,
            'testo' => $nota->testo,
            'autore' => $nota->autore?->name,
            'mia' => $nota->user_id === $utente->id,
            'creata_il' => $nota->created_at?->toIso8601String(),
            'eliminabile' => $this->puoEliminare($nota, $utente, $cantiere),
        ];
    }
}
