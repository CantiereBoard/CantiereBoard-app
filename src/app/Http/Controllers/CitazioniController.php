<?php

namespace App\Http\Controllers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\ContattoCantiere;
use App\Models\Impresa;
use App\Models\Tecnico;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Le persone che si possono citare con @ in una nota, in una cosa da fare, in
 * un verbale: tutta l'anagrafica del cantiere, poi il resto della rubrica
 * dello studio (vedi `rubrica()`).
 *
 * Una citazione è `@[Nome](tipo:id)` dentro il testo, e rileggendo il nome si
 * tocca e si aprono i recapiti. Punta sempre a una **scheda**: un'impresa, un
 * artigiano, un tecnico, oppure un contatto utile che ha i dati suoi. Un
 * referente — il capocantiere di un'impresa — si cita per nome ma apre la
 * scheda della sua impresa, che lo elenca con il telefono: è lì che stanno i
 * suoi recapiti, e una scheda per ogni referente sarebbe un secondo posto
 * dove tenerli aggiornati.
 *
 * Nel modulo base e non in un modulo: note e cose da fare sono di tutti.
 */
class CitazioniController extends Controller
{
    public function citabili(Request $request, Cantiere $cantiere): JsonResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');

        $cantiere->load([
            'imprese.referenti', 'artigiani.referenti', 'tecnici.referenti',
            'direttoreLavori', 'csp', 'cse', 'rup', 'contattiUtili.anagrafica',
        ]);

        $persone = [];
        $aggiungi = function (string $tipo, int $id, ?string $nome, ?string $dettaglio, bool $attivo = true) use (&$persone) {
            $nome = trim((string) $nome);
            if ($nome === '') {
                return;
            }
            $chiave = "{$tipo}:{$id}:".mb_strtolower($nome);
            // La stessa persona può arrivare da due strade — il CSE è anche
            // fra i tecnici del cantiere — e basta una riga, con l'incarico
            // più parlante.
            if (isset($persone[$chiave])) {
                $persone[$chiave]['dettaglio'] ??= $dettaglio;

                return;
            }
            $persone[$chiave] = compact('tipo', 'id', 'nome', 'dettaglio', 'attivo');
        };

        $ruoli = ['affidataria' => 'impresa affidataria', 'esecutrice' => 'impresa esecutrice', 'subappaltatrice' => 'subappaltatrice'];

        foreach ([
            ['impresa', $cantiere->imprese],
            ['artigiano', $cantiere->artigiani],
            ['tecnico', $cantiere->tecnici],
        ] as [$tipo, $anagrafiche]) {
            foreach ($anagrafiche as $a) {
                $attivo = $a->pivot->attivo !== false && $a->pivot->attivo !== 0;
                $incarico = $tipo === 'impresa'
                    ? ($ruoli[$a->pivot->ruolo] ?? null) ?: $a->pivot->descrizione
                    : $a->pivot->descrizione;

                $aggiungi($tipo, $a->id, $a->etichetta(), $incarico ?: null, $attivo);

                foreach ($a->referenti as $r) {
                    $aggiungi($tipo, $a->id, $r->nome, trim(implode(' · ', array_filter([$r->ruolo, $a->etichetta()]))), $attivo);
                }
            }
        }

        foreach (['direttoreLavori' => 'direttore dei lavori', 'csp' => 'CSP', 'cse' => 'CSE', 'rup' => 'RUP'] as $relazione => $figura) {
            if ($t = $cantiere->{$relazione}) {
                $aggiungi('tecnico', $t->id, $t->etichetta(), $figura);
            }
        }

        foreach ($cantiere->contattiUtili as $c) {
            if ($c->anagrafica) {
                $aggiungi($c->anagrafica_type, $c->anagrafica_id, $c->etichetta, $c->ruolo);
            } else {
                $aggiungi('contatto', $c->id, $c->etichetta, $c->ruolo);
            }
        }

        $elenco = array_values($persone);
        usort($elenco, fn ($a, $b) => [! $a['attivo'], mb_strtolower($a['nome'])] <=> [! $b['attivo'], mb_strtolower($b['nome'])]);

        return response()->json([...$elenco, ...$this->rubrica($request, $cantiere, $persone)]);
    }

    /**
     * Il resto della rubrica dello studio, in coda a chi lavora sul cantiere.
     *
     * In un verbale si nomina spesso chi sul cantiere non c'è ancora: l'impresa
     * dei serramenti che entrerà il mese prossimo, il fornitore del ponteggio
     * di cui si è parlato in riunione. Scrivere «@ragona» deve dare «Impresa
     * Edile Ragona Massimo» scritta giusta anche lì, invece di lasciare il nome
     * da battere a mano — ed è proprio il nome lungo che si sbaglia.
     *
     * Viene **dopo** quelli del cantiere, che restano i primi a comparire:
     * l'elenco si filtra lato client nell'ordine in cui arriva, e chi scrive
     * «@rossi» su un cantiere dove lavora l'idraulico Rossi vuole lui, non gli
     * altri tre Rossi della rubrica. Il dettaglio dice da dove viene, perché la
     * differenza si veda prima di sceglierlo.
     *
     * **Solo a chi è dello studio.** Un ospite (docs/ospiti.md) vede le schede
     * delle anagrafiche dei cantieri su cui lavora, non la rubrica di chi lo
     * ospita: lo scope gliela lascerebbe passare solo in parte, e la regola
     * va detta qui invece di affidarla a quello che lo scope lascia passare.
     * Le archiviate no: sono archiviate perché non si vogliono più fra i piedi.
     *
     * @param  array<string, array<string, mixed>>  $giaPresenti
     * @return list<array<string, mixed>>
     */
    private function rubrica(Request $request, Cantiere $cantiere, array $giaPresenti): array
    {
        if ($request->user()->ospiteDi($cantiere->organization_id)) {
            return [];
        }

        $presenti = [];
        foreach ($giaPresenti as $p) {
            $presenti["{$p['tipo']}:{$p['id']}"] = true;
        }

        $altre = [];
        foreach ([
            'impresa' => [Impresa::class, 'impresa in anagrafica'],
            'artigiano' => [Artigiano::class, 'artigiano in anagrafica'],
            'tecnico' => [Tecnico::class, 'tecnico in anagrafica'],
        ] as $tipo => [$classe, $dettaglio]) {
            $classe::query()
                ->where('organization_id', $cantiere->organization_id)
                ->attivi()
                ->get()
                ->each(function ($a) use ($tipo, $dettaglio, $presenti, &$altre) {
                    $nome = trim($a->etichetta());
                    if ($nome === '' || isset($presenti["{$tipo}:{$a->id}"])) {
                        return;
                    }
                    $altre[] = ['tipo' => $tipo, 'id' => $a->id, 'nome' => $nome, 'dettaglio' => "{$dettaglio}, non nel cantiere", 'attivo' => true, 'fuori' => true];
                });
        }

        usort($altre, fn ($a, $b) => mb_strtolower($a['nome']) <=> mb_strtolower($b['nome']));

        return $altre;
    }

    /**
     * La scheda di un contatto utile con i dati suoi, nella stessa forma di
     * quella delle anagrafiche: la finestra che la mostra è la stessa.
     */
    public function contatto(Request $request, ContattoCantiere $contatto): JsonResponse
    {
        abort_unless($contatto->cantiere?->isVisibleTo($request->user()), 403, 'Contatto non accessibile.');

        $dati = [
            ['etichetta' => 'Indirizzo', 'valore' => trim(implode(', ', array_filter([$contatto->indirizzo, $contatto->comune])))],
            ['etichetta' => 'PEC', 'valore' => $contatto->pec, 'tipo' => 'email'],
            ['etichetta' => 'Partita IVA', 'valore' => $contatto->partita_iva],
            ['etichetta' => 'Codice fiscale', 'valore' => $contatto->codice_fiscale],
        ];

        return response()->json([
            'tipo' => 'contatto',
            'id' => $contatto->id,
            'etichetta' => $contatto->etichetta,
            'sottotitolo' => trim(implode(' · ', array_filter([$contatto->ruolo, $contatto->cantiere?->nome]))) ?: null,
            'colore' => null,
            'archiviato' => false,
            'mansioni' => [],
            'dati' => array_values(array_filter($dati, fn ($r) => ($r['valore'] ?? '') !== '' && $r['valore'] !== null)),
            'email' => $contatto->email ? [['email' => $contatto->email, 'etichetta' => null]] : [],
            'referenti' => $contatto->telefono
                ? [['nome' => $contatto->etichetta, 'ruolo' => $contatto->ruolo, 'telefono' => $contatto->telefono]]
                : [],
            'note' => $contatto->nota,
        ]);
    }
}
