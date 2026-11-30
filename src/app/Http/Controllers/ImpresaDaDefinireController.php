<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\ImpresaDaDefinire;
use App\Models\Lavorazione;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Le imprese non ancora scelte di un cantiere, viste da sole.
 *
 * Nascono scrivendone il nome in una lavorazione (vedi `LavorazioneController`);
 * qui finiscono. Il loro destino è lasciare il posto all'impresa vera quando la
 * si sceglie: **sostituire** passa all'impresa vera tutte le lavorazioni che
 * portavano quel nome, in tutti i programmi del cantiere, e toglie il nome
 * provvisorio. Riassegnarle una a una sarebbe noioso e, peggio, facile da
 * lasciare a metà — con mezzo programma ancora affidato a un nome che non
 * esiste più.
 */
class ImpresaDaDefinireController extends Controller
{
    /** L'elenco, con quante lavorazioni le usano: è quello che decide cosa farne. */
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraLettura($request, $cantiere);

        return response()->json($cantiere->impreseDaDefinire()
            ->withCount('lavorazioni')
            ->get()
            ->map(fn (ImpresaDaDefinire $i) => $this->riga($i)));
    }

    /**
     * Passa le lavorazioni all'impresa (o artigiano, o tecnico) vera.
     *
     * L'incaricato dev'essere già associato al cantiere, come per ogni
     * assegnazione: scegliere l'impresa vuol dire anche metterla fra quelle
     * che ci lavorano, ed è da «Chi ci lavora» che la si aggiunge.
     *
     * Non si annulla con il Ctrl+Z del Gantt: il nome provvisorio non c'è più,
     * e lo stato di prima punterebbe a lui. È una decisione, non un ritocco, e
     * l'interfaccia la chiede con una conferma.
     */
    public function sostituisci(Request $request, Cantiere $cantiere, ImpresaDaDefinire $daDefinire): JsonResponse
    {
        $this->assicuraScrittura($request, $cantiere, $daDefinire);

        $data = $request->validate([
            'assegnatario_type' => ['required', Rule::in(['impresa', 'artigiano', 'tecnico'])],
            'assegnatario_id' => ['required', 'integer'],
        ]);

        $relazione = match ($data['assegnatario_type']) {
            'impresa' => $cantiere->imprese(),
            'artigiano' => $cantiere->artigiani(),
            'tecnico' => $cantiere->tecnici(),
        };

        if (! $relazione->whereKey((int) $data['assegnatario_id'])->exists()) {
            throw ValidationException::withMessages([
                'assegnatario_id' => ['Questa impresa, artigiano o tecnico non è associato al cantiere: aggiungilo prima da «Chi ci lavora».'],
            ]);
        }

        $sostituite = DB::transaction(function () use ($daDefinire, $data) {
            // Tutte, in ogni programma del cantiere: le imprese da definire
            // sono del cantiere, e la copia o lo scenario alternativo
            // parlavano della stessa.
            $quante = Lavorazione::query()
                ->where('assegnatario_type', 'da_definire')
                ->where('assegnatario_id', $daDefinire->id)
                ->update([
                    'assegnatario_type' => $data['assegnatario_type'],
                    'assegnatario_id' => (int) $data['assegnatario_id'],
                    'updated_at' => now(),
                ]);

            $daDefinire->delete();

            return $quante;
        });

        return response()->json(['sostituite' => $sostituite]);
    }

    /**
     * Toglie un nome che nessuna lavorazione usa più.
     *
     * Restano quando si cambia idea su una barra, e continuerebbero a
     * comparire fra i suggerimenti. Uno ancora in uso non si toglie: le sue
     * barre resterebbero senza nessuno, ed è la sostituzione la strada giusta.
     */
    public function destroy(Request $request, Cantiere $cantiere, ImpresaDaDefinire $daDefinire): JsonResponse
    {
        $this->assicuraScrittura($request, $cantiere, $daDefinire);

        if ($daDefinire->lavorazioni()->exists()) {
            throw ValidationException::withMessages([
                'da_definire' => ['Ci sono lavorazioni affidate a questo nome: sostituiscilo con l\'impresa vera, o riassegnale prima.'],
            ]);
        }

        $daDefinire->delete();

        return response()->json(null, 204);
    }

    private function assicuraLettura(Request $request, Cantiere $cantiere): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('gantt'), 403, 'La pianificazione non è in uso su questo cantiere.');
    }

    private function assicuraScrittura(Request $request, Cantiere $cantiere, ImpresaDaDefinire $daDefinire): void
    {
        $this->assicuraLettura($request, $cantiere);
        // Il nome nell'indirizzo dev'essere di questo cantiere: altrimenti il
        // permesso su un cantiere aprirebbe le imprese di un altro.
        abort_unless((int) $daDefinire->cantiere_id === (int) $cantiere->id, 404);
        abort_unless($cantiere->puoModificare($request->user(), Cantiere::PIANIFICAZIONE), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');
    }

    private function riga(ImpresaDaDefinire $impresa): array
    {
        return [
            'id' => $impresa->id,
            'nome' => $impresa->nome,
            'colore' => $impresa->colore,
            'lavorazioni_count' => (int) ($impresa->lavorazioni_count ?? 0),
        ];
    }
}
