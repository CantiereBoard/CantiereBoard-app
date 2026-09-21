<?php

namespace App\Services;

use App\Models\Cantiere;
use App\Models\Document;
use App\Models\DocumentType;
use Illuminate\Support\Collection;

class DocumentChecklistService
{
    /**
     * Costruisce la checklist completa di un cantiere: documenti del cantiere,
     * documenti di ogni impresa e di ogni artigiano associato, con lo stato di
     * ogni casella (vedi `Document::STATO_*`).
     */
    public function perCantiere(Cantiere $cantiere): array
    {
        $cantiere->loadMissing([
            'imprese',
            'artigiani',
            'documenti.documentType',
            'tuttiIDocumenti.documentType',
        ]);

        $tipiPerScope = DocumentType::all()->groupBy('scope');

        // Documenti che fanno riferimento a questo cantiere, raggruppati per entita'.
        $docsCantiere = $cantiere->tuttiIDocumenti;

        $sezioni = [];

        // --- Sezione cantiere ---
        $sezioni[] = [
            'tipo' => 'cantiere',
            // Il cantiere non si spegne: le sue scadenze sono il cantiere.
            'attivo' => true,
            'entita' => [
                'id' => $cantiere->id,
                'label' => $cantiere->nome,
            ],
            'documenti' => $this->caselle(
                $tipiPerScope->get(DocumentType::SCOPE_CANTIERE, collect()),
                $cantiere->documenti
            ),
            'allegati' => $this->allegatiListati($cantiere->documenti),
        ];

        // --- Sezioni imprese ---
        foreach ($cantiere->imprese as $impresa) {
            $docsImpresa = $docsCantiere->where('documentable_type', 'impresa')
                ->where('documentable_id', $impresa->id);

            $sezioni[] = [
                'tipo' => 'impresa',
                // Attiva finché non si dice il contrario: il pivot ha il
                // default a `true`, e una riga più vecchia della colonna vale
                // attiva anche lei.
                'attivo' => (bool) ($impresa->pivot->attivo ?? true),
                'entita' => [
                    'id' => $impresa->id,
                    'label' => $impresa->ragione_sociale,
                    'ruolo' => $impresa->pivot->ruolo ?? null,
                    'descrizione' => $impresa->pivot->descrizione ?? null,
                ],
                'documenti' => $this->caselle(
                    $tipiPerScope->get(DocumentType::SCOPE_IMPRESA, collect()),
                    $docsImpresa
                ),
                'allegati' => $this->allegatiListati($docsImpresa),
            ];
        }

        // --- Sezioni artigiani ---
        foreach ($cantiere->artigiani as $artigiano) {
            $docsArtigiano = $docsCantiere->where('documentable_type', 'artigiano')
                ->where('documentable_id', $artigiano->id);

            $sezioni[] = [
                'tipo' => 'artigiano',
                'attivo' => (bool) ($artigiano->pivot->attivo ?? true),
                'entita' => [
                    'id' => $artigiano->id,
                    'label' => $artigiano->nominativo,
                    // La ditta accanto al nome: i documenti della sicurezza
                    // (DURC, visura) sono intestati a lei, non alla persona.
                    'ragione_sociale' => $artigiano->ragione_sociale,
                    'descrizione' => $artigiano->pivot->descrizione ?? null,
                ],
                'documenti' => $this->caselle(
                    $tipiPerScope->get(DocumentType::SCOPE_ARTIGIANO, collect()),
                    $docsArtigiano
                ),
                'allegati' => $this->allegatiListati($docsArtigiano),
            ];
        }

        return [
            'cantiere' => [
                'id'                => $cantiere->id,
                'nome'              => $cantiere->nome,
                'codice'            => $cantiere->codice,
                'indirizzo'         => $cantiere->indirizzo,
                'comune'            => $cantiere->comune,
                'committente'       => $cantiere->committente,
                'descrizione'       => $cantiere->descrizione,
                'data_inizio'       => $cantiere->data_inizio?->toDateString(),
                'data_fine_presunta'=> $cantiere->data_fine_presunta?->toDateString(),
                'stato'             => $cantiere->stato,
                'token_pubblico'    => $cantiere->token_pubblico,
            ],
            'sezioni' => $sezioni,
            'riepilogo' => $this->riepilogoDaSezioni($sezioni),
        ];
    }

    /**
     * Genera l'elenco delle caselle (una per tipo di documento) con lo stato.
     */
    protected function caselle(Collection $tipi, Collection $documenti): array
    {
        return $tipi->sortBy('ordine')->map(function (DocumentType $tipo) use ($documenti) {
            // Documento piu' recente del tipo richiesto, se presente.
            //
            // A parità di `created_at` — che ha la precisione del secondo, e
            // due caricamenti di fila ci stanno dentro — vince l'id più alto.
            // Senza, l'ordine fra i due è quello in cui il database li ha
            // restituiti, e la dashboard, che li sceglie in SQL, potrebbe
            // mostrare l'altro: due schermate che si smentiscono sullo stesso
            // documento.
            $doc = $documenti
                ->where('document_type_id', $tipo->id)
                ->sortByDesc(fn (Document $d) => [$d->created_at?->getTimestamp() ?? 0, $d->id])
                ->first();

            return [
                'document_type' => [
                    'id' => $tipo->id,
                    'nome' => $tipo->nome,
                    'obbligatorio' => $tipo->obbligatorio,
                    'richiede_scadenza' => $tipo->richiede_scadenza,
                ],
                'stato' => Document::statoPerTipo($tipo, $doc),
                'documento' => $doc ? [
                    'id' => $doc->id,
                    'nome_file' => $doc->nome_file,
                    'data_scadenza' => optional($doc->data_scadenza)->toDateString(),
                    'scaduto' => $doc->scaduto,
                    // Serve anche al documento e non solo alla casella: la
                    // data di scadenza si colora come il puntino, e senza
                    // questo la riga direbbe «in scadenza» col puntino e
                    // «tutto a posto» con la data.
                    'in_scadenza' => $doc->in_scadenza,
                    'note' => $doc->note,
                ] : null,
            ];
        })->values()->all();
    }

    /**
     * Allegati liberi (senza tipo predefinito) di un'entità.
     */
    protected function allegatiListati(Collection $documenti): array
    {
        return $documenti
            ->whereNull('document_type_id')
            ->sortByDesc('created_at')
            ->map(fn (Document $doc) => [
                'id' => $doc->id,
                'titolo' => $doc->titolo,
                'nome_file' => $doc->nome_file,
                'data_scadenza' => optional($doc->data_scadenza)->toDateString(),
                'scaduto' => $doc->scaduto,
                'in_scadenza' => $doc->in_scadenza,
                'note' => $doc->note,
            ])
            ->values()
            ->all();
    }

    protected function riepilogoDaSezioni(array $sezioni): array
    {
        $conta = [
            Document::STATO_MANCANTE => 0,
            Document::STATO_SCADUTO => 0,
            Document::STATO_IN_SCADENZA => 0,
            Document::STATO_VALIDO => 0,
        ];

        foreach ($sezioni as $sezione) {
            // Le sezioni spente non entrano nei conti. Un'impresa che ha
            // finito lascerebbe il cantiere «da sistemare» per sempre, e un
            // avviso che non si può togliere è un avviso che si impara a
            // ignorare — insieme a quelli veri.
            if (($sezione['attivo'] ?? true) === false) {
                continue;
            }

            foreach ($sezione['documenti'] as $casella) {
                if (array_key_exists($casella['stato'], $conta)) {
                    $conta[$casella['stato']]++;
                }
            }
        }

        return [
            'mancanti_obbligatori' => $conta[Document::STATO_MANCANTE],
            'scaduti' => $conta[Document::STATO_SCADUTO],
            'in_scadenza' => $conta[Document::STATO_IN_SCADENZA],
            'validi' => $conta[Document::STATO_VALIDO],
            // «In regola» guarda quello che **manca adesso**: un documento in
            // scadenza è ancora valido, e dire che il cantiere non è a posto
            // perché fra tre settimane scadrà un DURC vorrebbe dire non essere
            // mai a posto. Il preavviso serve a muoversi, non ad accusare.
            'in_regola' => $conta[Document::STATO_MANCANTE] === 0
                && $conta[Document::STATO_SCADUTO] === 0,
        ];
    }
}
