<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Document;
use App\Models\Verbale;
use App\Services\DocumentChecklistService;
use App\Support\Testo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PubCantiereController extends Controller
{
    public function show(string $token, DocumentChecklistService $service): JsonResponse
    {
        $cantiere = $this->cantiere($token);

        $payload = $this->soloDocumentiDisponibili($service->perCantiere($cantiere));

        // Verbali pubblici: solo quelli **di sopralluogo** e solo quelli
        // inviati, ordinati per data (più recenti prima), con titolo,
        // contenuto, tag e presenze.
        //
        // I verbali di cantiere restano fuori, e non per dimenticanza: questa
        // pagina si apre con un indirizzo che si gira a chiunque, e nasce per
        // mostrare lo stato documentale della sicurezza. Una riunione di
        // cantiere parla di tempi, varianti e prezzi — roba che riguarda il
        // committente e le imprese, non chi ha in mano il collegamento.
        $payload['verbali'] = $this->verbaliPubblici($cantiere)
            ->with(['impresePresenti:id,ragione_sociale', 'artigianiPresenti:id,nome,cognome'])
            ->orderByDesc('data_verbale')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($v) => [
                'id' => $v->id,
                'titolo' => $v->titolo,
                'data_verbale' => $v->data_verbale->format('Y-m-d'),
                // Le citazioni come «@Nome»: chi ha il link non ha schede da
                // aprire, e la forma intera porta gli id interni dello studio.
                'contenuto' => Testo::citazioniInChiaro($v->contenuto),
                'tags' => $v->tags ?? [],
                'imprese_presenti' => $v->impresePresenti->pluck('ragione_sociale'),
                'artigiani_presenti' => $v->artigianiPresenti->map(fn ($a) => trim("{$a->cognome} {$a->nome}")),
            ]);

        return response()->json($payload);
    }

    /**
     * Cerca una parola fra quello che la pagina mostra: i verbali, e i
     * documenti del cantiere e di chi ci lavora — **anche dentro i PDF**.
     *
     * Chi apre la pagina — un ispettore, il committente, un'impresa — cerca
     * spesso una cosa che sta dentro un documento: il nome di un lavoratore nel
     * POS di un'altra impresa, il numero di un attestato, il ponteggio di cui
     * si è parlato in un sopralluogo. Il testo dei PDF lo legge
     * `TestoDocumento` al caricamento, e qui lo si interroga.
     *
     * Risponde con gli id da tenere e, per ciascuno, il pezzo di testo in cui
     * la parola compare: l'elenco lo filtra la pagina, che i dati li ha già.
     *
     * I confini sono quelli di `show()` e non uno di più: solo i documenti
     * che stanno nella checklist pubblicata, solo i verbali di sopralluogo
     * inviati. Un documento caricato e non mostrato non deve farsi trovare
     * nemmeno come «c'è una corrispondenza».
     */
    public function cerca(Request $request, string $token, DocumentChecklistService $service): JsonResponse
    {
        $cantiere = $this->cantiere($token);

        $termine = trim((string) $request->query('q', ''));

        // Sotto i due caratteri risponderebbe mezzo cantiere: come la
        // ricerca globale.
        if (mb_strlen($termine) < 2) {
            return response()->json(['termine' => $termine, 'documenti' => [], 'verbali' => []]);
        }

        $come = '%'.addcslashes($termine, '%_\\').'%';

        $mostrati = $this->idDocumentiMostrati($this->soloDocumentiDisponibili($service->perCantiere($cantiere)));

        $documenti = $mostrati === [] ? [] : Document::query()
            ->whereIn('id', $mostrati)
            ->where(fn ($q) => $q
                ->where('testo', 'like', $come)
                ->orWhere('nome_file', 'like', $come)
                ->orWhere('titolo', 'like', $come)
                ->orWhere('note', 'like', $come)
                ->orWhereHas('documentType', fn ($t) => $t->where('nome', 'like', $come)))
            // Non il testo intero, che arriva a 3 MB a documento e con una
            // parola comune corrisponderebbe in tutti: una finestra intorno
            // alla prima volta che compare, ritagliata dal database. LOCATE
            // confronta con la collation della colonna, come il LIKE, quindi
            // trova lo stesso punto anche fra maiuscole e accenti.
            ->select('id')
            ->selectRaw('SUBSTRING(testo, GREATEST(LOCATE(?, testo) - 300, 1), 800) AS finestra', [$termine])
            ->get()
            ->map(fn (Document $d) => [
                'id' => $d->id,
                'estratto' => Testo::estratto($d->finestra, $termine),
            ])
            ->all();

        $verbali = $this->verbaliPubblici($cantiere)
            ->where(fn ($q) => $q
                ->where('titolo', 'like', $come)
                ->orWhere('contenuto', 'like', $come)
                ->orWhere('tags', 'like', $come)
                ->orWhereHas('impresePresenti', fn ($i) => $i->where('ragione_sociale', 'like', $come))
                ->orWhereHas('artigianiPresenti', fn ($a) => $a
                    ->where('cognome', 'like', $come)
                    ->orWhere('nome', 'like', $come)))
            ->get(['id', 'contenuto'])
            ->map(fn (Verbale $v) => [
                'id' => $v->id,
                'estratto' => Testo::estratto($v->contenuto, $termine),
            ])
            ->all();

        return response()->json(compact('termine', 'documenti', 'verbali'));
    }

    /**
     * I verbali che la pagina pubblica mostra: solo quelli di sopralluogo, e
     * solo quelli inviati. Una regola sola per la pagina e per la ricerca,
     * perché due copie finirebbero per non dire la stessa cosa.
     */
    private function verbaliPubblici(Cantiere $cantiere): HasMany
    {
        return $cantiere->verbali()
            ->where('tipo', Verbale::SICUREZZA)
            ->where('stato', 'inviato');
    }

    /** Gli id dei documenti scaricabili dalla pagina: caselle e allegati liberi. */
    private function idDocumentiMostrati(array $checklist): array
    {
        $ids = [];

        foreach ($checklist['sezioni'] as $sezione) {
            foreach ($sezione['documenti'] as $casella) {
                $ids[] = $casella['documento']['id'];
            }

            foreach ($sezione['allegati'] ?? [] as $allegato) {
                $ids[] = $allegato['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Rimuove dalla checklist ogni traccia dei documenti mancanti: la pagina
     * pubblica mostra solo i documenti effettivamente caricati. Non viene
     * esposto né l'elenco dei tipi mancanti né alcun conteggio.
     */
    protected function soloDocumentiDisponibili(array $checklist): array
    {
        // Le imprese e gli artigiani spenti sul cantiere non ci lavorano più,
        // o non ancora: chi apre il link non deve trovarli fra quelli in
        // cantiere, né scaricarne o cercarne i documenti. Stare qui li toglie
        // insieme dalla pagina, dalla ricerca e dal download.
        $checklist['sezioni'] = array_values(array_filter(
            $checklist['sezioni'],
            fn ($sezione) => ($sezione['attivo'] ?? true) !== false
        ));

        foreach ($checklist['sezioni'] as &$sezione) {
            // Tiene solo le caselle con un documento caricato; scarta i tipi vuoti.
            $sezione['documenti'] = array_values(array_filter(
                $sezione['documenti'],
                fn ($casella) => $casella['documento'] !== null
            ));
        }
        unset($sezione);

        // Il riepilogo conteggia anche i mancanti: non deve uscire dal backend.
        unset($checklist['riepilogo']);

        return $checklist;
    }

    public function downloadDocumento(string $token, Document $document, DocumentChecklistService $service): StreamedResponse
    {
        $cantiere = $this->cantiere($token);

        // Si scarica solo quello che la pagina mostra, con gli stessi confini
        // della ricerca. Non basta che il documento sia del cantiere: le
        // versioni sostituite e i documenti fuori dalla checklist pubblicata
        // sono del cantiere anche loro, e con gli id in fila si trovavano.
        $mostrati = $this->idDocumentiMostrati($this->soloDocumentiDisponibili($service->perCantiere($cantiere)));

        abort_unless(in_array($document->id, $mostrati, true), 404);
        abort_unless(Storage::disk('public')->exists($document->file_path), 404);

        return Storage::disk('public')->download($document->file_path, $document->nome_file);
    }

    /**
     * Il cantiere del token, se la sua pagina pubblica può rispondere.
     *
     * 404 e non 403 anche quando il cantiere c'è ma la pagina è spenta: chi ha
     * il link non deve sapere se lo studio è sospeso o il cantiere archiviato.
     * Vedi `Cantiere::pubblicabile()`.
     */
    private function cantiere(string $token): Cantiere
    {
        $cantiere = Cantiere::where('token_pubblico', $token)->firstOrFail();

        abort_unless($cantiere->pubblicabile('sicurezza'), 404);

        return $cantiere;
    }
}
