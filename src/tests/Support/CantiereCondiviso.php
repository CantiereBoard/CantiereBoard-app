<?php

namespace Tests\Support;

use App\Enums\Ruolo;
use App\Models\Cantiere;
use App\Models\CategoriaNota;
use App\Models\CosaDaFare;
use App\Models\User;
use App\Support\Moduli;
use Database\Seeders\Demo\MaterialeDemo;
use Illuminate\Support\Facades\Hash;

/**
 * Un cantiere dello studio A condiviso con due persone dello studio B, il suo
 * amministratore e un utente: il caso dell'ospite (docs/ospiti.md).
 *
 * Si crea **dopo** che le righe di A hanno ricevuto il segno (vedi
 * DueStudi): tutto quello che sta in questo cantiere è senza segno, e le
 * persone di B lo possono vedere. Per questo è nuovo e completo, con un
 * proprietario nuovo e anagrafiche nuove: se usasse le cose segnate di A, la
 * prova degli elenchi non saprebbe più distinguere quello che l'ospite deve
 * vedere da quello che non deve.
 *
 * Le persone di B entrano dall'invito per email, come in produzione.
 */
final class CantiereCondiviso
{
    public const IMPRESA = 'Impresa del cantiere condiviso';

    public static function costruisci(int $studioA, User $adminB, User $editorB): int
    {
        $materiale = new MaterialeDemo;
        $oggi = today();

        $olga = new User;
        $olga->organization_id = $studioA;
        $olga->name = 'Olga Proprietaria';
        $olga->email = 'olga@a.example';
        $olga->password = Hash::make('password');
        $olga->role = Ruolo::Editor->value;
        $olga->save();
        $olga->sincronizzaModuli(array_keys(Moduli::assegnabili()));

        try {
            $c = AltriDati::api($olga, 'POST', 'cantieri', [
                'nome' => 'Cantiere condiviso',
                'comune' => 'Ferrara',
                'data_inizio' => $oggi->copy()->subDays(10)->toDateString(),
                'data_fine_presunta' => $oggi->copy()->addDays(60)->toDateString(),
            ])['id'];

            $impresa = AltriDati::api($olga, 'POST', 'imprese', ['ragione_sociale' => self::IMPRESA])['id'];
            $artigiano = AltriDati::api($olga, 'POST', 'artigiani', ['nome' => 'Ugo', 'cognome' => 'Artigiano del condiviso'])['id'];
            $tecnico = AltriDati::api($olga, 'POST', 'tecnici', ['nome' => 'Tea', 'cognome' => 'Tecnica del condiviso'])['id'];
            AltriDati::api($olga, 'POST', "cantieri/{$c}/imprese", ['impresa_id' => $impresa, 'ruolo' => 'affidataria']);
            AltriDati::api($olga, 'POST', "cantieri/{$c}/artigiani", ['artigiano_id' => $artigiano]);
            AltriDati::api($olga, 'POST', "cantieri/{$c}/tecnici", ['tecnico_id' => $tecnico]);
            AltriDati::api($olga, 'PUT', "cantieri/{$c}", ['nome' => 'Cantiere condiviso', 'comune' => 'Ferrara', 'direttore_lavori_tecnico_id' => $tecnico]);

            $gantt = AltriDati::api($olga, 'POST', "cantieri/{$c}/gantt", ['nome' => 'Programma', 'mostra_in_calendario' => true])['id'];
            AltriDati::api($olga, 'POST', "gantt/{$gantt}/lavorazioni", [
                'nome' => 'Scavi', 'tipo' => 'lavorazione', 'avanzamento' => 20, 'confermata' => true,
                'data_inizio' => $oggi->copy()->subDays(5)->toDateString(), 'data_fine' => $oggi->copy()->addDays(5)->toDateString(),
                'assegnatario_type' => 'impresa', 'assegnatario_id' => $impresa,
            ]);

            $tavola = AltriDati::api($olga, 'POST', "cantieri/{$c}/disegni", ['nome' => 'Pianta'], ['file' => $materiale->piantaDxf('pianta.dxf')]);
            AltriDati::api($olga, 'POST', "disegni/{$tavola['id']}/punti-foto", ['x' => 1, 'y' => 1, 'titolo' => 'Ingresso'], ['foto' => [$materiale->foto('punto.jpg', 'Ingresso', 0)]]);
            AltriDati::api($olga, 'POST', "cantieri/{$c}/fotografie", [], ['foto' => [$materiale->foto('cantiere.jpg', 'Recinzione', 1)]]);
            AltriDati::api($olga, 'POST', "cantieri/{$c}/foto", [], ['foto' => $materiale->foto('copertina.jpg', 'Fronte', 2)]);

            // Una categoria nuova: quelle dello studio esistono già, e la
            // nota deve averne una.
            $categoria = CategoriaNota::withoutGlobalScopes()->create(['organization_id' => $studioA, 'nome' => 'Diario']);
            AltriDati::api($olga, 'POST', "cantieri/{$c}/note", ['categoria_nota_id' => $categoria->id, 'testo' => 'Consegna lavori']);
            AltriDati::api($olga, 'POST', "cantieri/{$c}/cose-da-fare", ['testo' => 'Chiedere il POS', 'ambito' => CosaDaFare::CANTIERE]);
            AltriDati::api($olga, 'POST', "cantieri/{$c}/verbali", [
                'tipo' => 'cantiere', 'titolo' => 'Riunione iniziale', 'data_verbale' => $oggi->toDateString(), 'contenuto' => 'Presenti tutti.',
            ]);
            AltriDati::api($olga, 'POST', 'documents', [
                'titolo' => 'Notifica preliminare', 'documentable_type' => 'cantiere', 'documentable_id' => $c, 'cantiere_id' => $c,
            ], ['file' => $materiale->pdf('notifica.pdf', 'Notifica preliminare', ['Documento' => 'Notifica preliminare'])]);

            AltriDati::nelCantiere($olga, Cantiere::withoutGlobalScopes()->findOrFail($c));

            // L'invito, e l'ingresso dal lato di chi lo riceve.
            foreach ([$adminB, $editorB] as $ospite) {
                $invito = AltriDati::api($olga, 'POST', "cantieri/{$c}/inviti", [
                    'email' => $ospite->email, 'capabilities' => ['pianificazione', 'sicurezza'],
                ]);
                AltriDati::api($ospite, 'POST', "inviti/{$invito['id']}/accetta");
            }
        } finally {
            $materiale->pulisci();
        }

        return $c;
    }
}
