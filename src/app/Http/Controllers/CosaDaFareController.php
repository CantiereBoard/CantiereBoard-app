<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\CommentoCosaDaFare;
use App\Models\CosaDaFare;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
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
            $cantiere->coseDaFare()->with(['autore:id,name', 'esecutore:id,name', 'commenti.autore:id,name'])->get()
                ->map(fn (CosaDaFare $c) => $this->mostra($c, $request->user(), $cantiere))
                ->all()
        );
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'max:500'],
            'ambito' => ['required', Rule::in([CosaDaFare::CANTIERE, CosaDaFare::STUDIO])],
            'foto' => self::REGOLE_FOTO,
        ]);

        $cosa = new CosaDaFare([
            'cantiere_id' => $cantiere->id,
            'ambito' => $dati['ambito'],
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

    /**
     * Aggiunge un commento, con la sua foto.
     *
     * La foto sta sul commento e non sulla voce perché è **quella di quel
     * giorno**: il parapetto com'era al primo sopralluogo e com'è al secondo
     * sono due informazioni, e tenerne una sola vorrebbe dire scegliere quale
     * buttare.
     */
    public function commenta(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'max:2000'],
            'foto' => self::REGOLE_FOTO,
        ]);

        $commento = new CommentoCosaDaFare([
            'cosa_da_fare_id' => $cosa->id,
            'user_id' => $request->user()->id,
            'testo' => trim($dati['testo']),
        ]);

        if ($foto = $request->file('foto')) {
            $commento->foto_path = $foto->store('cose-da-fare', 'public');
            $commento->foto_nome = mb_substr($foto->getClientOriginalName(), 0, 255);
        }

        $commento->save();
        $commento->setRelation('autore', $request->user());

        return response()->json($this->mostraCommento($commento, $request->user(), $cantiere), 201);
    }

    public function scaricaFotoCommento(
        Request $request,
        Cantiere $cantiere,
        CosaDaFare $cosa,
        CommentoCosaDaFare $commento,
    ): StreamedResponse {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);
        abort_unless($commento->cosa_da_fare_id === $cosa->id, 404);

        abort_if($commento->foto_path === null, 404);
        abort_unless(Storage::disk('public')->exists($commento->foto_path), 404);

        return Storage::disk('public')->response($commento->foto_path, $commento->foto_nome ?: 'foto.jpg');
    }

    public function eliminaCommento(
        Request $request,
        Cantiere $cantiere,
        CosaDaFare $cosa,
        CommentoCosaDaFare $commento,
    ): JsonResponse {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);
        abort_unless($commento->cosa_da_fare_id === $cosa->id, 404);

        abort_unless(
            $this->puoEliminareCommento($commento, $request->user(), $cantiere),
            403,
            'Puoi eliminare solo i commenti che hai scritto tu.'
        );

        if ($commento->foto_path !== null) {
            Storage::disk('public')->delete($commento->foto_path);
        }

        $commento->delete();

        return response()->json(['eliminato' => true]);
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

        // I file non restano orfani sul disco: nessuno li cercherà mai più.
        // Le righe dei commenti se ne vanno da sole con la foreign key, ma i
        // loro file no — quelli li conosce solo PHP.
        if ($cosa->foto_path !== null) {
            Storage::disk('public')->delete($cosa->foto_path);
        }

        foreach ($cosa->commenti()->whereNotNull('foto_path')->pluck('foto_path') as $percorso) {
            Storage::disk('public')->delete($percorso);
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
            'ambito' => $cosa->ambito,
            'testo' => $cosa->testo,
            'fatta' => $cosa->isFatta(),
            'autore' => $cosa->autore?->name,
            'creata_il' => $cosa->created_at?->toIso8601String(),
            'fatto_il' => $cosa->fatto_il?->toIso8601String(),
            'fatto_da' => $cosa->esecutore?->name,
            'ha_foto' => $cosa->foto_path !== null,
            'eliminabile' => $this->puoEliminare($cosa, $utente, $cantiere),
            'commenti' => $cosa->relationLoaded('commenti')
                ? $cosa->commenti->map(fn (CommentoCosaDaFare $c) => $this->mostraCommento($c, $utente, $cantiere))->all()
                : [],
        ];
    }

    /** @return array<string, mixed> */
    private function mostraCommento(CommentoCosaDaFare $commento, User $utente, Cantiere $cantiere): array
    {
        return [
            'id' => $commento->id,
            'testo' => $commento->testo,
            'autore' => $commento->autore?->name,
            'scritto_il' => $commento->created_at?->toIso8601String(),
            'ha_foto' => $commento->foto_path !== null,
            'eliminabile' => $this->puoEliminareCommento($commento, $utente, $cantiere),
        ];
    }

    private function puoEliminareCommento(CommentoCosaDaFare $commento, User $utente, Cantiere $cantiere): bool
    {
        return $commento->user_id === $utente->id
            || $cantiere->isOwner($utente)
            || $utente->amministra();
    }
}
