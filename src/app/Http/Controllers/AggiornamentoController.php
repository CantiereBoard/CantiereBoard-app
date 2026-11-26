<?php

namespace App\Http\Controllers;

use App\Models\CorsoAggiornamento;
use App\Services\AlleggerimentoFoto;
use App\Services\CreditiAggiornamento;
use App\Services\SpazioOccupato;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * I corsi di aggiornamento di chi sta guardando, e il conto dei suoi crediti.
 *
 * Solo i propri: un corso di un altro risponde 404 e non 403, perché non c'è
 * niente da vietare — per chi chiede quel corso non esiste. Le rotte stanno
 * sotto `profilo/` come le altre cose personali, e per la stessa ragione le
 * lascia passare anche a chi ha l'accesso in sola lettura: i propri attestati
 * non sono dati dello studio.
 *
 * La modifica è una POST e non una PUT: porta con sé, se c'è, il file
 * dell'attestato, e PHP un corpo multipart lo legge solo in POST.
 */
class AggiornamentoController extends Controller
{
    public function __construct(private readonly CreditiAggiornamento $crediti) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->stato($request));
    }

    public function store(Request $request): JsonResponse
    {
        $utente = $request->user();
        $tipo = $request->input('tipo') === CorsoAggiornamento::TIPO_ABILITAZIONE
            ? CorsoAggiornamento::TIPO_ABILITAZIONE
            : CorsoAggiornamento::TIPO_AGGIORNAMENTO;

        $abilitazione = $this->abilitazione($request);

        if ($tipo === CorsoAggiornamento::TIPO_ABILITAZIONE && $abilitazione !== null) {
            throw ValidationException::withMessages([
                'tipo' => ["L'abilitazione è già registrata: se c'è da correggerla, modificala."],
            ]);
        }

        // Il conto parte dall'abilitazione: senza, un aggiornamento non avrebbe
        // una data da cui cominciare a valere, e il saldo sarebbe un numero a
        // caso.
        if ($tipo === CorsoAggiornamento::TIPO_AGGIORNAMENTO && $abilitazione === null) {
            throw ValidationException::withMessages([
                'tipo' => ["Prima dei corsi servono gli estremi dell'abilitazione."],
            ]);
        }

        $dati = $this->valida($request, $tipo);
        $this->controllaDate($request, $tipo, Carbon::parse($dati['data']), null);

        $corso = new CorsoAggiornamento([
            ...$dati,
            'user_id' => $utente->id,
            'tipo' => $tipo,
        ]);

        $this->allegaAttestato($corso, $request->file('attestato'));
        $corso->save();

        return response()->json($this->stato($request), 201);
    }

    public function update(Request $request, CorsoAggiornamento $corso): JsonResponse
    {
        $this->assicuraProprio($request, $corso);

        $dati = $this->valida($request, $corso->tipo);
        $this->controllaDate($request, $corso->tipo, Carbon::parse($dati['data']), $corso);

        $corso->fill($dati);
        $this->allegaAttestato($corso, $request->file('attestato'));
        $corso->save();

        return response()->json($this->stato($request));
    }

    public function destroy(Request $request, CorsoAggiornamento $corso): JsonResponse
    {
        $this->assicuraProprio($request, $corso);

        // Togliere l'abilitazione lasciando i corsi vorrebbe dire un conto
        // senza punto di partenza. Se è sbagliata si corregge; se è sparita del
        // tutto, i corsi se ne vanno prima.
        if ($corso->isAbilitazione()
            && CorsoAggiornamento::where('user_id', $corso->user_id)->whereKeyNot($corso->id)->exists()
        ) {
            throw ValidationException::withMessages([
                'corso' => ["L'abilitazione non si elimina finché ci sono corsi di aggiornamento: correggila invece."],
            ]);
        }

        if ($corso->attestato_path) {
            Storage::disk('public')->delete($corso->attestato_path);
        }

        $corso->delete();

        return response()->json($this->stato($request));
    }

    public function attestato(Request $request, CorsoAggiornamento $corso): StreamedResponse
    {
        $this->assicuraProprio($request, $corso);

        abort_unless($corso->attestato_path && Storage::disk('public')->exists($corso->attestato_path), 404);

        return Storage::disk('public')->download($corso->attestato_path, $corso->attestato_nome ?: 'attestato');
    }

    public function eliminaAttestato(Request $request, CorsoAggiornamento $corso): JsonResponse
    {
        $this->assicuraProprio($request, $corso);

        if ($corso->attestato_path) {
            Storage::disk('public')->delete($corso->attestato_path);
        }

        $corso->update(['attestato_path' => null, 'attestato_nome' => null, 'attestato_dimensione' => null]);

        return response()->json($this->stato($request));
    }

    // --- Helper ------------------------------------------------------------

    /**
     * Ogni risposta porta l'elenco e il conto rifatto: aggiungere un corso
     * sposta le scadenze, e la pagina deve vederle spostate senza una seconda
     * richiesta.
     */
    private function stato(Request $request): array
    {
        $utente = $request->user();

        $corsi = CorsoAggiornamento::query()
            ->where('user_id', $utente->id)
            ->orderBy('data')
            ->orderBy('id')
            ->get();

        return [
            'corsi' => $corsi->map(fn (CorsoAggiornamento $c) => [
                ...$c->toArray(),
                'titolo_mostrato' => $this->crediti->titolo($c),
            ])->values()->all(),
            'conto' => $this->crediti->calcola($corsi),
            'soglie' => [
                'preavviso_giorni' => CreditiAggiornamento::GIORNI_PREAVVISO,
                'anni' => CorsoAggiornamento::ANNI_VALIDITA,
            ],
        ];
    }

    private function valida(Request $request, string $tipo): array
    {
        $abilitazione = $tipo === CorsoAggiornamento::TIPO_ABILITAZIONE;

        $dati = $request->validate([
            'titolo' => ['nullable', 'string', 'max:255'],
            'ente' => ['required', 'string', 'max:255'],
            // Si registra quello che si è frequentato: un corso futuro
            // farebbe sembrare in regola chi non lo è ancora.
            'data' => ['required', 'date', 'before_or_equal:today'],
            'crediti' => $abilitazione ? ['nullable'] : ['required', 'numeric', 'min:0.5', 'max:200'],
            'note' => ['nullable', 'string', 'max:2000'],
            'attestato' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:20480'],
        ], [
            'data.before_or_equal' => 'La data non può essere nel futuro: si registrano i corsi già frequentati.',
            'attestato.mimes' => "L'attestato va caricato in PDF o come immagine (JPEG, PNG, WebP).",
            'attestato.max' => "L'attestato supera i 20 MB.",
            'crediti.min' => 'Un corso vale almeno mezzo credito.',
        ]);

        unset($dati['attestato']);

        // L'abilitazione copre da sola i suoi cinque anni: vale l'intera quota.
        $dati['crediti'] = $abilitazione
            ? CorsoAggiornamento::QUOTA
            : round((float) $dati['crediti'], 1);

        return $dati;
    }

    /** Nessun aggiornamento prima dell'abilitazione, in nessuna delle due direzioni. */
    private function controllaDate(Request $request, string $tipo, Carbon $data, ?CorsoAggiornamento $corso): void
    {
        $utente = $request->user();

        if ($tipo === CorsoAggiornamento::TIPO_ABILITAZIONE) {
            $primo = CorsoAggiornamento::query()
                ->where('user_id', $utente->id)
                ->where('tipo', CorsoAggiornamento::TIPO_AGGIORNAMENTO)
                ->min('data');

            if ($primo !== null && $data->gt(Carbon::parse($primo))) {
                throw ValidationException::withMessages([
                    'data' => ['Ci sono corsi di aggiornamento precedenti a questa data: l\'abilitazione viene prima.'],
                ]);
            }

            return;
        }

        $abilitazione = $this->abilitazione($request);

        if ($abilitazione !== null && $data->lt($abilitazione->data)) {
            throw ValidationException::withMessages([
                'data' => ['Il corso è precedente all\'abilitazione del '.$abilitazione->data->format('d/m/Y').'.'],
            ]);
        }
    }

    private function allegaAttestato(CorsoAggiornamento $corso, ?UploadedFile $file): void
    {
        if ($file === null) {
            return;
        }

        // Un attestato fotografato si riduce come ogni foto. Lo spazio si conta
        // al netto di quello che sostituisce, che se ne va.
        $file = app(AlleggerimentoFoto::class)->alleggerisci($file);
        app(SpazioOccupato::class)->assicuraPosto(
            request()->user(),
            (int) $file->getSize() - (int) ($corso->attestato_path ? $corso->attestato_dimensione : 0),
            campo: 'attestato',
        );

        // Il vecchio se ne va solo dopo che il nuovo è al suo posto.
        $vecchio = $corso->attestato_path;

        $corso->attestato_path = $file->store('attestati', 'public');
        $corso->attestato_nome = $file->getClientOriginalName();
        $corso->attestato_dimensione = $file->getSize();

        if ($vecchio) {
            Storage::disk('public')->delete($vecchio);
        }
    }

    private function abilitazione(Request $request): ?CorsoAggiornamento
    {
        return CorsoAggiornamento::query()
            ->where('user_id', $request->user()->id)
            ->where('tipo', CorsoAggiornamento::TIPO_ABILITAZIONE)
            ->first();
    }

    private function assicuraProprio(Request $request, CorsoAggiornamento $corso): void
    {
        abort_unless((int) $corso->user_id === (int) $request->user()->id, 404);
    }
}
