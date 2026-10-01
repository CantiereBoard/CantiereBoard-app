<?php

namespace App\Http\Controllers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Impresa;
use App\Models\Tecnico;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * La scheda di un'impresa, di un artigiano o di un tecnico: chi è e come lo si
 * chiama.
 *
 * Esiste perché quei nomi compaiono dappertutto — in una lavorazione, in un
 * preventivo, fra i presenti a un verbale, nella checklist della sicurezza — e
 * la domanda che viene dopo averli letti è quasi sempre la stessa: «e adesso
 * chi chiamo?». Fino a ieri la risposta era andare nell'elenco delle imprese,
 * cercarlo e aprirlo, uscendo dalla pagina su cui si stava lavorando.
 *
 * ## Perché non bastano `GET /imprese/{id}` e compagnia
 *
 * Quelli rispondono a chi ha l'anagrafica **condivisa**. Ma un'impresa può
 * benissimo lavorare su un cantiere condiviso con te senza che la sua scheda
 * sia condivisa con te: il nome lo vedi, la scheda no. È la situazione normale
 * di chi riceve un cantiere da un collega, ed è proprio quella in cui il numero
 * di telefono serve.
 *
 * Qui la regola è quindi **un'altra, e più larga di proposito**: la scheda si
 * apre se l'anagrafica è tua o condivisa con te, **oppure** se lavora su un
 * cantiere che vedi. Niente di più: un'impresa di un altro studio resta fuori
 * per lo scope sul tenant, e una di cui non tocchi nessun cantiere resta
 * invisibile come prima.
 *
 * I tecnici non hanno condivisione — li vede tutta l'organizzazione — quindi
 * per loro la prima condizione basta già.
 *
 * ## Cosa NON c'è dentro
 *
 * Solo l'anagrafica e i recapiti. Niente documenti, niente cantieri, niente
 * importi: chi apre questa scheda vuole sapere chi chiamare, e il resto ha già
 * la sua pagina. Ed è anche il motivo per cui la regola d'accesso larga non
 * apre niente di delicato.
 */
class SchedaAnagraficaController extends Controller
{
    /** tipo => [classe, tabella pivot col cantiere, colonna] */
    private const TIPI = [
        'impresa' => [Impresa::class, 'cantiere_impresa', 'impresa_id'],
        'artigiano' => [Artigiano::class, 'cantiere_artigiano', 'artigiano_id'],
        'tecnico' => [Tecnico::class, 'cantiere_tecnico', 'tecnico_id'],
    ];

    public function __invoke(Request $request, string $tipo, int $id): JsonResponse
    {
        abort_unless(isset(self::TIPI[$tipo]), 404);

        [$classe, $pivot, $colonna] = self::TIPI[$tipo];

        $relazioni = $tipo === 'tecnico'
            ? ['indirizziEmail', 'referenti']
            : ['indirizziEmail', 'referenti', 'mansioni:id,nome'];

        // Lo scope globale sul tenant è già addosso alla query: un'anagrafica
        // di un'altra organizzazione qui non esiste proprio.
        $anagrafica = $classe::with($relazioni)->findOrFail($id);

        abort_unless(
            $anagrafica->isVisibleTo($request->user())
                || $this->lavoraSuUnCantiereVisibile($request->user(), $pivot, $colonna, $id),
            403,
            'Questa anagrafica non lavora su nessuno dei tuoi cantieri.'
        );

        return response()->json($this->scheda($tipo, $anagrafica));
    }

    /**
     * Se l'anagrafica è associata ad almeno un cantiere che l'utente vede.
     *
     * Con `exists()` e una sottoquery invece di portarsi in memoria gli id dei
     * cantieri: chi amministra li vede tutti, e su uno studio con trecento
     * commesse sarebbe una lista lunga per rispondere sì o no.
     */
    private function lavoraSuUnCantiereVisibile(User $utente, string $pivot, string $colonna, int $id): bool
    {
        return DB::table($pivot)
            ->where($colonna, $id)
            ->whereIn('cantiere_id', Cantiere::visibiliA($utente)->select('cantieri.id'))
            ->exists();
    }

    /**
     * I dati della scheda, nella forma che il modale disegna.
     *
     * Le tre anagrafiche hanno campi diversi e un'unica forma in uscita:
     * un'intestazione, un elenco di dati e i recapiti. Così il componente non
     * deve sapere che un'impresa ha la ragione sociale e un tecnico l'albo.
     */
    private function scheda(string $tipo, Model $a): array
    {
        return [
            'tipo' => $tipo,
            'id' => $a->id,
            'etichetta' => $a->etichetta(),
            'sottotitolo' => $this->sottotitolo($tipo, $a),
            'colore' => $a->colore,
            'archiviato' => $a->isArchiviato(),
            'mansioni' => $tipo === 'tecnico' ? [] : $a->mansioni->pluck('nome')->all(),
            'dati' => array_values(array_filter(
                $this->dati($tipo, $a),
                fn (array $r) => ($r['valore'] ?? '') !== '' && $r['valore'] !== null
            )),
            'email' => $a->indirizziEmail->map(fn ($e) => [
                'email' => $e->email,
                'etichetta' => $e->etichetta,
            ])->all(),
            'referenti' => $a->referenti->map(fn ($r) => [
                'nome' => $r->nome,
                'ruolo' => $r->ruolo,
                'telefono' => $r->telefono,
            ])->all(),
            'note' => $a->note,
        ];
    }

    /** La riga sotto al nome: la ditta dell'artigiano, l'incarico del tecnico. */
    private function sottotitolo(string $tipo, Model $a): ?string
    {
        return match ($tipo) {
            'artigiano' => $a->ragione_sociale,
            'tecnico' => trim(implode(' · ', array_filter([$a->ruolo, $a->studio]))) ?: null,
            default => null,
        };
    }

/**
     * @return list<array{etichetta: string, valore: mixed, tipo?: string}>
     */
    private function dati(string $tipo, Model $a): array
    {
        $comuni = [
            ['etichetta' => 'Partita IVA', 'valore' => $a->partita_iva],
            ['etichetta' => 'Codice fiscale', 'valore' => $a->codice_fiscale],
            ['etichetta' => 'Indirizzo', 'valore' => trim(implode(', ', array_filter([$a->indirizzo, $a->comune])))],
            // Con il `tipo`, perché una PEC è un indirizzo a cui si scrive e non
            // un dato da leggere: è l'unica riga di questo elenco che la scheda
            // disegna come recapito invece che come testo.
            ['etichetta' => 'PEC', 'valore' => $a->pec, 'tipo' => 'email'],
        ];

        return match ($tipo) {
            'tecnico' => [
                ['etichetta' => 'Albo', 'valore' => $a->albo],
                ...$comuni,
            ],
            default => $comuni,
        };
    }
}
