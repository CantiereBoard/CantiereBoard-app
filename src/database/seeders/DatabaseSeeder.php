<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use App\Models\Organization;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedDocumentTypes();
    }

    protected function seedDocumentTypes(): void
    {
        $tipi = [
            // scope, nome, obbligatorio, richiede_scadenza
            // --- Documenti di cantiere ---
            ['cantiere', 'PSC - Piano di Sicurezza e Coordinamento', true, false],
            ['cantiere', 'FSC - Fascicolo dell\'opera', true, false],
            ['cantiere', 'Notifica preliminare', true, false],
            // ['cantiere', 'Designazione CSP/CSE', true, false],
            // ['cantiere', 'Cronoprogramma lavori', false, false],

            // --- Documenti di impresa ---
            ['impresa', 'POS - Piano Operativo di Sicurezza', true, false],
            ['impresa', 'DURC', true, true],
            ['impresa', 'Visura camerale', true, true],
            // ['impresa', 'Idoneità tecnico professionale (All. XVII)', true, false],
            // ['impresa', 'DVR - Documento Valutazione Rischi', true, false],
            // ['impresa', 'Assicurazione RC', true, true],
            ['impresa', 'Organico medio annuo', false, false],
            ['impresa', 'Attestati formazione', false, true],

            // --- Documenti di artigiano / lavoratore autonomo ---
            ['artigiano', 'Visura / Iscrizione CCIAA', true, true],
            ['artigiano', 'DURC', true, true],
            // ['artigiano', 'Assicurazione RC', false, true],
            ['artigiano', 'Documento di identità', true, false],
            ['artigiano', 'Attestati formazione', false, true],
        ];

        // updateOrCreate (anziché firstOrCreate): mantiene allineati attributi
        // e ordine di visualizzazione a ogni esecuzione. Resta additivo: non
        // elimina i tipi non in lista (es. quelli aggiunti a mano dall'interfaccia).
        // L'indice della lista definisce l'ordine in pagina.
        //
        // I tipi di documento appartengono al tenant, quindi l'elenco va
        // replicato per ogni organizzazione: da qui in poi ognuna è libera di
        // personalizzare i propri senza toccare quelli delle altre.
        // organization_id fa parte della chiave di ricerca: senza, la seconda
        // organizzazione sovrascriverebbe le righe della prima.
        foreach (Organization::orderBy('id')->get() as $organizzazione) {
            foreach ($tipi as $i => [$scope, $nome, $obbligatorio, $scadenza]) {
                DocumentType::withoutGlobalScopes()->updateOrCreate(
                    [
                        'organization_id' => $organizzazione->id,
                        'nome' => $nome,
                        'scope' => $scope,
                    ],
                    [
                        'obbligatorio' => $obbligatorio,
                        'richiede_scadenza' => $scadenza,
                        'ordine' => $i + 1,
                    ]
                );
            }
        }
    }
}
