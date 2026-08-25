<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use App\Models\EtichettaDaFare;
use App\Models\Mansione;
use App\Models\Organization;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedDocumentTypes();
        $this->seedMansioni();
        $this->seedEtichetteDaFare();
    }

    /**
     * Mansioni di partenza: un elenco corto e di uso comune, da cui ogni
     * organizzazione parte per costruirsi il proprio.
     *
     * firstOrCreate e non updateOrCreate: una mansione rinominata dall'utente
     * non deve tornare al nome originale al primo riavvio del container, e una
     * cancellata di proposito non deve riapparire… ma questo secondo caso
     * accade comunque, perché il seeder non sa distinguere "mai creata" da
     * "creata e poi eliminata". È il compromesso di un elenco iniziale.
     */
    protected function seedMansioni(): void
    {
        $mansioni = [
            'Edile / muratore',
            'Movimento terra e scavi',
            'Carpenteria metallica',
            'Coperture e lattoneria',
            'Impermeabilizzazioni',
            'Elettricista',
            'Idraulico / termoidraulico',
            'Infissi e serramenti',
            'Cartongesso',
            'Pavimenti e rivestimenti',
            'Pittore e decoratore',
            'Ponteggi',
        ];

        foreach (Organization::orderBy('id')->get() as $organizzazione) {
            foreach ($mansioni as $nome) {
                Mansione::withoutGlobalScopes()->firstOrCreate([
                    'organization_id' => $organizzazione->id,
                    'nome' => $nome,
                ]);
            }
        }
    }

    /**
     * Etichette di partenza per le cose da fare in studio.
     *
     * Sei, non venti: servono a far vedere subito a cosa serve la funzione, e
     * un elenco lungo di suggerimenti scoraggia proprio la potatura che lo
     * terrebbe utile. Icona e colore sono quelli di partenza, e l'amministratore
     * li cambia dalla sua pagina.
     *
     * `firstOrCreate` come per le mansioni, con lo stesso compromesso: una
     * etichetta rinominata non torna al nome originale, una eliminata di
     * proposito invece riappare, perché il seeder non sa distinguerla da una
     * mai creata.
     */
    protected function seedEtichetteDaFare(): void
    {
        $etichette = [
            // nome, icona, colore
            ['Telefonata', '📞', '#4a7788'],
            ['Mail', '✉️', '#3d5a99'],
            ['Disegno', '📐', '#7a3e6c'],
            ['Pratica', '🏛', '#8a5a2b'],
            ['Sopralluogo', '🔍', '#2f6f4f'],
            ['Contabilità', '💶', '#6b6f2f'],
        ];

        foreach (Organization::orderBy('id')->get() as $organizzazione) {
            foreach ($etichette as [$nome, $icona, $colore]) {
                EtichettaDaFare::withoutGlobalScopes()->firstOrCreate(
                    ['organization_id' => $organizzazione->id, 'nome' => $nome],
                    ['icona' => $icona, 'colore' => $colore],
                );
            }
        }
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
