<?php

namespace App\Http\Controllers;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\PuntoFoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Un allegato di nota, cosa da fare o commento: si guarda e, dove si può, si
 * toglie.
 *
 * Il controllo è quello del cantiere a cui appartiene, qualunque cosa lo porti:
 * chi vede il cantiere vede le sue note e le sue cose da fare, e con loro i
 * loro file.
 */
class AllegatoController extends Controller
{
    public function scarica(Request $request, Allegato $allegato): StreamedResponse
    {
        $this->visibile($allegato, $request);

        abort_unless(Storage::disk('public')->exists($allegato->path), 404, 'Il file non è più sul server.');

        // `inline`: una foto o un PDF si guardano nel browser. Chi li vuole
        // salvare usa il suo menu, e gli altri formati il browser li scarica
        // da sé.
        return Storage::disk('public')->response($allegato->path, $allegato->nome);
    }

    /**
     * Toglie una foto da una cosa da fare.
     *
     * Solo da lì: note e commenti sono appunti datati e firmati, e come il loro
     * testo non si ritoccano — si eliminano interi. Una cosa da fare invece si
     * segue e si aggiorna, e la foto sbagliata va tolta senza buttare la voce.
     */
    public function elimina(Request $request, Allegato $allegato): JsonResponse
    {
        $cantiere = $this->visibile($allegato, $request);
        $cosa = $allegato->allegabile;

        abort_unless($cosa instanceof CosaDaFare, 422, 'Questo allegato si toglie solo eliminando quello che lo porta.');

        $utente = $request->user();
        abort_unless(
            $allegato->user_id === $utente->id
                || $cosa->user_id === $utente->id
                || $cantiere->isOwner($utente)
                || $cantiere->amministrataDa($utente),
            403,
            'Puoi togliere solo le foto che hai caricato tu.'
        );

        Storage::disk('public')->delete($allegato->path);
        $allegato->delete();

        return response()->json(['eliminato' => true]);
    }

    private function visibile(Allegato $allegato, Request $request)
    {
        $cantiere = $allegato->cantiere();

        // Un allegato senza cantiere è rimasto senza chi lo portava: non si
        // mostra a nessuno, come se non ci fosse.
        abort_if($cantiere === null, 404);
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');

        // Le foto dei punti sono allegati anche loro, ma stanno su una tavola:
        // valgono le regole della tavola (una temporanea è solo di chi l'ha
        // aperta) e quelle della cronologia, che i punti li mostra solo a chi
        // ha i disegni. Senza, con gli id in fila si scaricavano da qui.
        if ($allegato->allegabile instanceof PuntoFoto) {
            abort_unless(PuntoFoto::accessibileA($allegato->allegabile, $request->user()), 403, 'Tavola non accessibile.');
        }

        // Le foto caricate dalla linguetta Foto stanno solo lì: le vede chi
        // vedrebbe la linguetta, cioè chi ha il modulo su un cantiere che lo usa.
        if ($allegato->allegabile instanceof Cantiere) {
            abort_unless(
                $cantiere->usaModulo('fotografie') && in_array('fotografie', $request->user()->moduliAttivi(), true),
                403,
                'Le fotografie non sono accessibili.'
            );
        }

        return $cantiere;
    }
}
