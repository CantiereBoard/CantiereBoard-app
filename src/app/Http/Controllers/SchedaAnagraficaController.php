<?php

namespace App\Http\Controllers;

use App\Models\Artigiano;
use App\Models\Impresa;
use App\Models\Tecnico;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
 * ## Chi la vede
 *
 * Chiunque, dentro la sua organizzazione: le tre anagrafiche sono la rubrica
 * dello studio (vedi `VisibileATuttaLOrganizzazione`). Il confine è lo scope
 * sul tenant, che vale a monte: un'impresa di un altro studio qui non esiste
 * proprio.
 *
 * Questa rotta è nata quando imprese e artigiani si condividevano una per una
 * e portava una regola più larga — «la scheda si apre anche se l'anagrafica
 * non è tua, purché lavori su un cantiere che vedi». Quella regola non serve
 * più: la rotta resta perché la forma della risposta è sua, fatta per il
 * modale. È anche l'unica lettura di una scheda singola: il `GET /imprese/{id}`
 * di apiResource non c'è più.
 *
 * ## Cosa NON c'è dentro
 *
 * Solo l'anagrafica e i recapiti. Niente documenti, niente cantieri, niente
 * importi: chi apre questa scheda vuole sapere chi chiamare, e il resto ha già
 * la sua pagina.
 */
class SchedaAnagraficaController extends Controller
{
    /** tipo => classe del modello */
    private const TIPI = [
        'impresa' => Impresa::class,
        'artigiano' => Artigiano::class,
        'tecnico' => Tecnico::class,
    ];

    public function __invoke(Request $request, string $tipo, int $id): JsonResponse
    {
        abort_unless(isset(self::TIPI[$tipo]), 404);

        $classe = self::TIPI[$tipo];

        $relazioni = $tipo === 'tecnico'
            ? ['indirizziEmail', 'referenti']
            : ['indirizziEmail', 'referenti', 'mansioni:id,nome'];

        // Lo scope globale sul tenant è già addosso alla query: un'anagrafica
        // di un'altra organizzazione qui non esiste proprio.
        $anagrafica = $classe::with($relazioni)->findOrFail($id);

        // Un ospite (docs/ospiti.md) apre la scheda di un'anagrafica di un
        // altro studio: se lo scope l'ha lasciata passare, è collegata a un
        // cantiere su cui lavora, e chi chiamare gli serve quanto agli altri.
        $ospite = $request->user()->ospiteDi($anagrafica->organization_id);
        abort_unless($ospite || $anagrafica->isVisibleTo($request->user()), 403, 'Anagrafica non accessibile.');

        $scheda = $this->scheda($tipo, $anagrafica);

        // Le note sono dello studio, non del cantiere: «paga in ritardo» non
        // si dice a chi viene da fuori.
        if ($ospite) {
            $scheda['note'] = null;
        }

        return response()->json($scheda);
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
