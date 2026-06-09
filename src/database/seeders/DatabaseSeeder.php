<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Utente amministratore di default (modificare la password dopo il primo accesso).
        User::firstOrCreate(
            ['email' => 'admin@gsc.local'],
            [
                'name' => 'Amministratore',
                'password' => Hash::make('password'),
            ]
        );

        $this->seedDocumentTypes();
    }

    protected function seedDocumentTypes(): void
    {
        $tipi = [
            // scope, nome, obbligatorio, richiede_scadenza
            // --- Documenti di cantiere ---
            ['cantiere', 'PSC - Piano di Sicurezza e Coordinamento', true, false],
            ['cantiere', 'Fascicolo dell\'opera', true, false],
            ['cantiere', 'Notifica preliminare', true, false],
            ['cantiere', 'Designazione CSP/CSE', true, false],
            ['cantiere', 'Cronoprogramma lavori', false, false],

            // --- Documenti di impresa ---
            ['impresa', 'POS - Piano Operativo di Sicurezza', true, false],
            ['impresa', 'DURC', true, true],
            ['impresa', 'Visura camerale', true, true],
            ['impresa', 'Idoneità tecnico professionale (All. XVII)', true, false],
            ['impresa', 'DVR - Documento Valutazione Rischi', true, false],
            ['impresa', 'Assicurazione RC', true, true],
            ['impresa', 'Organico medio annuo', false, false],

            // --- Documenti di artigiano / lavoratore autonomo ---
            ['artigiano', 'Visura / Iscrizione CCIAA', true, true],
            ['artigiano', 'DURC', true, true],
            ['artigiano', 'Assicurazione RC', false, true],
            ['artigiano', 'Documento di identità', true, false],
            ['artigiano', 'Attestati formazione', false, true],
        ];

        foreach ($tipi as [$scope, $nome, $obbligatorio, $scadenza]) {
            DocumentType::firstOrCreate(
                ['nome' => $nome, 'scope' => $scope],
                ['obbligatorio' => $obbligatorio, 'richiede_scadenza' => $scadenza]
            );
        }
    }
}
