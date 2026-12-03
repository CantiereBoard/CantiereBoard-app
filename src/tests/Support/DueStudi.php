<?php

namespace Tests\Support;

use App\Enums\Ruolo;
use App\Models\Organization;
use App\Models\User;
use App\Support\Moduli;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Due studi con gli stessi dati, A e B, su cui provare l'isolamento.
 *
 * Tutti e due si riempiono con il seeder della demo, che crea ogni specie di
 * dato passando dalle API: cantieri, imprese, Gantt con lavorazioni, tavole con
 * punti foto, foto, note, cose da fare, verbali, documenti. Così per ogni rotta
 * che riceve un id c'è un id di A da dare a un utente di B, e un id di B da
 * mettere accanto a uno di A.
 *
 * ## Chi è di chi
 *
 * A si crea per primo, B dopo. Per ogni tabella si ricorda l'id più alto dopo
 * A: le righe fino a quello sono di A, quelle sopra di B. È una regola che non
 * ha bisogno di sapere come ogni tabella si lega al suo studio (direttamente,
 * attraverso il cantiere, attraverso il Gantt, ...), e quindi vale anche per le
 * tabelle che arriveranno.
 *
 * ## Il segno di A
 *
 * Nei campi che si leggono a schermo (nome, titolo, ragione sociale, ...) le
 * righe di A ricevono in coda un segno, SEGNO. Se una risposta data a un utente
 * di B lo contiene, B sta vedendo qualcosa di A. È il modo di accorgersi delle
 * fughe negli elenchi, dove non c'è un id da chiedere ma una query che
 * potrebbe prendere troppo.
 *
 * Il database si prepara una volta per giro di prove: il seeder impiega una
 * trentina di secondi, e ogni prova che modifica i dati li rimette a posto da
 * sola con una transazione.
 */
final class DueStudi
{
    public const SEGNO = 'QQSTUDIOAQQ';

    /** I campi che ricevono il segno, dove esistono e sono testo. */
    private const CAMPI_SEGNATI = [
        'nome', 'name', 'cognome', 'titolo', 'ragione_sociale', 'descrizione',
        'testo', 'oggetto', 'indirizzo', 'note', 'contenuto', 'didascalia',
    ];

    /**
     * Tabelle che non ricevono il segno. Oltre a quelle tecniche, le scelte
     * dello studio che un ospite vede legittimamente lavorando nel suo
     * cantiere: il nome dello studio, le categorie con cui scrive una nota, i
     * tipi di documento, le mansioni delle imprese collegate.
     */
    private const NON_SEGNATE = [
        'migrations', 'personal_access_tokens', 'jobs', 'failed_jobs',
        'organizations', 'categorie_nota', 'document_types', 'mansioni',
    ];

    private static bool $pronto = false;

    /** Se la preparazione è fallita, le prove successive non la ripetono. */
    private static ?\Throwable $errore = null;

    /** tabella => id più alto di A. */
    private static array $confine = [];

    /** tabella => id più alto di B; sopra c'è il cantiere condiviso. */
    private static array $confineB = [];

    private static int $cantiereCondiviso;

    private static int $studioA;

    private static int $studioB;

    /** @var array<string, int> chiave => id utente */
    private static array $utenti = [];

    public static function prepara(): void
    {
        if (self::$pronto) {
            return;
        }
        if (self::$errore !== null) {
            throw self::$errore;
        }

        try {
            self::costruisci();
        } catch (\Throwable $e) {
            self::$errore = $e;
            throw $e;
        }

        self::$pronto = true;
    }

    private static function costruisci(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true, '--seed' => true]);
        File::deleteDirectory(storage_path('framework/testing/public'));

        // A: il primo studio, quello che la migrazione crea da sola.
        $a = Organization::orderBy('id')->firstOrFail();
        $a->update(['nome' => 'Studio Prove A']);
        (new DemoSeeder)->inStudio($a, [
            'admin' => ['nome' => 'Anna Amministratrice', 'email' => 'admin@a.example', 'ruolo' => Ruolo::Admin->value],
            'editor' => ['nome' => 'Aldo Utente', 'email' => 'editor@a.example', 'ruolo' => Ruolo::Editor->value],
        ])->run();
        AltriDati::aggiungi(User::where('email', 'admin@a.example')->firstOrFail(), User::where('email', 'editor@a.example')->firstOrFail());

        self::$confine = self::idPiuAlti();

        // B: un secondo studio, creato come lo crea `org:crea`.
        $b = Organization::create(['nome' => 'Studio Prove B', 'slug' => 'studio-prove-b', 'attiva' => true]);
        DB::table('module_organization')->insert(array_map(fn (string $m) => [
            'organization_id' => $b->id,
            'module' => $m,
            'attivo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], array_keys(Moduli::assegnabili())));
        Artisan::call('db:seed', ['--force' => true]);
        (new DemoSeeder)->inStudio($b, [
            'admin' => ['nome' => 'Bruno Amministratore', 'email' => 'admin@b.example', 'ruolo' => Ruolo::Admin->value],
            'editor' => ['nome' => 'Bice Utente', 'email' => 'editor@b.example', 'ruolo' => Ruolo::Editor->value],
        ])->run();
        AltriDati::aggiungi(User::where('email', 'admin@b.example')->firstOrFail(), User::where('email', 'editor@b.example')->firstOrFail());

        self::$studioA = $a->id;
        self::$studioB = $b->id;
        foreach (['admin@a.example' => 'adminA', 'editor@a.example' => 'editorA', 'admin@b.example' => 'adminB', 'editor@b.example' => 'editorB'] as $email => $chiave) {
            self::$utenti[$chiave] = (int) User::where('email', $email)->value('id');
        }

        self::$confineB = self::idPiuAlti();
        self::segnaA();

        self::$cantiereCondiviso = CantiereCondiviso::costruisci($a->id, self::utente('adminB'), self::utente('editorB'));
    }

    /** Il cantiere di A di cui le persone di B sono ospiti. */
    public static function cantiereCondiviso(): int
    {
        return self::$cantiereCondiviso;
    }

    public static function utente(string $chiave): User
    {
        return User::findOrFail(self::$utenti[$chiave]);
    }

    public static function studioA(): int
    {
        return self::$studioA;
    }

    public static function studioB(): int
    {
        return self::$studioB;
    }

    /**
     * Un id della tabella che appartiene allo studio richiesto, o null.
     * 'A' e 'B' sono i due studi; 'X' è quello che sta nel cantiere di A
     * condiviso con B (vedi CantiereCondiviso).
     *
     * @param  array<string, int>  $legami  colonna => valore, applicati solo dove la colonna esiste
     */
    public static function idDi(string $studio, string $tabella, string $chiave = 'id', array $legami = []): int|string|null
    {
        if (! Schema::hasTable($tabella)) {
            return null;
        }

        $query = DB::table($tabella);
        $confine = self::$confine[$tabella] ?? 0;
        $confineB = self::$confineB[$tabella] ?? 0;
        match ($studio) {
            'A' => $query->where('id', '<=', $confine),
            'B' => $query->where('id', '>', $confine)->where('id', '<=', $confineB),
            'X' => $query->where('id', '>', $confineB),
        };

        if (Schema::hasColumn($tabella, 'organization_id')) {
            $query->where('organization_id', $studio === 'B' ? self::$studioB : self::$studioA);
        }

        foreach ($legami as $colonna => $valore) {
            if (Schema::hasColumn($tabella, $colonna)) {
                $query->where($colonna, $valore);
            }
        }

        // Il più recente: è anche il più «ricco», perché il seeder crea prima
        // le cose semplici e poi quelle che le usano.
        return $query->orderByDesc('id')->value($chiave);
    }

    /** @return array<string, int> */
    private static function idPiuAlti(): array
    {
        $confine = [];

        foreach (Schema::getTableListing() as $tabella) {
            $tabella = str_contains($tabella, '.') ? substr($tabella, strrpos($tabella, '.') + 1) : $tabella;
            if (Schema::hasColumn($tabella, 'id')) {
                $confine[$tabella] = (int) DB::table($tabella)->max('id');
            }
        }

        return $confine;
    }

    /** Mette il segno nei campi leggibili delle righe di A. */
    private static function segnaA(): void
    {
        foreach (self::$confine as $tabella => $confine) {
            if ($confine === 0 || in_array($tabella, self::NON_SEGNATE, true)) {
                continue;
            }

            $colonne = collect(Schema::getColumns($tabella))
                ->filter(fn (array $c) => in_array($c['name'], self::CAMPI_SEGNATI, true)
                    && preg_match('/^(varchar|char|text|mediumtext|longtext|tinytext)\b/', $c['type']))
                ->pluck('name');

            if ($colonne->isEmpty()) {
                continue;
            }

            $query = DB::table($tabella)->where('id', '<=', $confine);
            if (Schema::hasColumn($tabella, 'organization_id')) {
                // Le righe di partenza comuni (organization_id nullo) non sono di A.
                $query->where('organization_id', self::$studioA);
            } elseif (! self::eDiUnoStudio($tabella)) {
                continue;
            }

            $query->update($colonne->mapWithKeys(fn (string $c) => [
                $c => DB::raw("CASE WHEN `{$c}` IS NULL OR `{$c}` = '' THEN `{$c}` ELSE CONCAT(`{$c}`, ' ".self::SEGNO."') END"),
            ])->all());
        }
    }

    /**
     * Le tabelle senza organization_id sono di uno studio se le loro righe
     * nascono dentro un cantiere o un'altra cosa dello studio, cioè se dopo B
     * ne contengono di nuove. Le tabelle di riferimento comuni a tutti non
     * crescono quando si crea uno studio.
     */
    private static function eDiUnoStudio(string $tabella): bool
    {
        return (int) DB::table($tabella)->max('id') > (self::$confine[$tabella] ?? 0);
    }
}
