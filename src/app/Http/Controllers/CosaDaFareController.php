<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Le cose da fare di un cantiere.
 *
 * Le vede e le spunta chiunque veda il cantiere: è una lista di lavoro
 * condivisa, e una voce che solo chi l'ha scritta può chiudere sarebbe inutile
 * proprio quando serve — «l'ha già fatto qualcun altro».
 *
 * **Eliminare** invece è più stretto: l'autore o chi comanda sul cantiere. Una
 * voce cancellata non lascia traccia, e cancellare il promemoria di un collega
 * è un modo silenzioso di far sparire un problema.
 *
 * ## La foto non è pubblica
 *
 * Sta sul disco `public` come i documenti — è lo stesso disco, non lo stesso
 * significato — e si scarica solo da qui, dopo il controllo di accesso. Una
 * foto di cantiere può ritrarre persone e stati dei luoghi: non è roba da
 * lasciare a un indirizzo che chiunque può provare.
 */
class CosaDaFareController extends Controller
{
    /** Foto da telefono: 10 MB coprono abbondantemente uno scatto moderno. */
    private const REGOLE_FOTO = ['nullable', 'image', 'max:10240'];

    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json(
            $cantiere->coseDaFare()->with(['autore:id,name', 'esecutore:id,name'])->get()
                ->map(fn (CosaDaFare $c) => $this->mostra($c, $request->user(), $cantiere))
                ->all()
        );
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'max:500'],
            'foto' => self::REGOLE_FOTO,
        ]);

        $cosa = new CosaDaFare([
            'cantiere_id' => $cantiere->id,
            'user_id' => $request->user()->id,
            'testo' => trim($dati['testo']),
        ]);

        $this->salvaFoto($request, $cosa);
        $cosa->save();
        $cosa->setRelation('autore', $request->user());

        return response()->json($this->mostra($cosa, $request->user(), $cantiere), 201);
    }

    /**
     * Spunta e despunta.
     *
     * Il verbo è lo stesso perché è la stessa azione vista da due parti, e
     * chiudere per sbaglio una voce senza poterla riaprire costringerebbe a
     * riscriverla — perdendo chi l'aveva scritta e quando.
     */
    public function fatto(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        $dati = $request->validate(['fatto' => ['required', 'boolean']]);

        $cosa->fatto_il = $dati['fatto'] ? now() : null;
        $cosa->fatto_da = $dati['fatto'] ? $request->user()->id : null;
        $cosa->save();

        $cosa->load(['autore:id,name', 'esecutore:id,name']);

        return response()->json($this->mostra($cosa, $request->user(), $cantiere));
    }

    /** Aggiunge o sostituisce la foto di una voce già scritta. */
    public function foto(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        $request->validate(['foto' => ['required', 'image', 'max:10240']]);

        $this->salvaFoto($request, $cosa);
        $cosa->save();
        $cosa->load(['autore:id,name', 'esecutore:id,name']);

        return response()->json($this->mostra($cosa, $request->user(), $cantiere));
    }

    /** Scarica la foto, dopo il controllo di accesso. */
    public function scaricaFoto(Request $request, Cantiere $cantiere, CosaDaFare $cosa): StreamedResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        abort_if($cosa->foto_path === null, 404);
        abort_unless(Storage::disk('public')->exists($cosa->foto_path), 404);

        // `inline`: la foto si guarda, non si scarica. Chi la vuole salvare usa
        // il menu del browser.
        return Storage::disk('public')->response($cosa->foto_path, $cosa->foto_nome ?: 'foto.jpg');
    }

    public function destroy(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        abort_unless(
            $this->puoEliminare($cosa, $request->user(), $cantiere),
            403,
            'Puoi eliminare solo le voci che hai scritto tu.'
        );

        // Il file non resta orfano sul disco: nessuno lo cercherà mai più.
        if ($cosa->foto_path !== null) {
            Storage::disk('public')->delete($cosa->foto_path);
        }

        $cosa->delete();

        return response()->json(['eliminata' => true]);
    }

    private function salvaFoto(Request $request, CosaDaFare $cosa): void
    {
        $foto = $request->file('foto');

        if ($foto === null) {
            return;
        }

        // Sostituendo una foto la vecchia se ne va: tenerla occuperebbe spazio
        // per un file che nessuna riga indica più.
        if ($cosa->foto_path !== null) {
            Storage::disk('public')->delete($cosa->foto_path);
        }

        $cosa->foto_path = $foto->store('cose-da-fare', 'public');
        $cosa->foto_nome = mb_substr($foto->getClientOriginalName(), 0, 255);
    }

    private function visibile(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    /**
     * La voce dev'essere di questo cantiere: senza il controllo, l'id di una
     * voce altrui passato a una rotta a cui si ha accesso la spunterebbe.
     */
    private function diQuestoCantiere(CosaDaFare $cosa, Cantiere $cantiere): void
    {
        abort_unless($cosa->cantiere_id === $cantiere->id, 404);
    }

    private function puoEliminare(CosaDaFare $cosa, User $utente, Cantiere $cantiere): bool
    {
        return $cosa->user_id === $utente->id
            || $cantiere->isOwner($utente)
            || $utente->amministra();
    }

    /** @return array<string, mixed> */
    private function mostra(CosaDaFare $cosa, User $utente, Cantiere $cantiere): array
    {
        return [
            'id' => $cosa->id,
            'testo' => $cosa->testo,
            'fatta' => $cosa->isFatta(),
            'autore' => $cosa->autore?->name,
            'creata_il' => $cosa->created_at?->toIso8601String(),
            'fatto_il' => $cosa->fatto_il?->toIso8601String(),
            'fatto_da' => $cosa->esecutore?->name,
            'ha_foto' => $cosa->foto_path !== null,
            'eliminabile' => $this->puoEliminare($cosa, $utente, $cantiere),
        ];
    }
}
