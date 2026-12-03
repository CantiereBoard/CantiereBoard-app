<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DueStudi;
use Tests\Support\PercorreLeRotte;
use Tests\TestCase;

/**
 * Nessuno studio vede o tocca i dati di un altro.
 *
 * Le prove non elencano le rotte a mano: le leggono dal router, tutte quelle
 * che richiedono un accesso. Una rotta nuova entra da sola nella prova, e se ha
 * un parametro che la prova non sa riempire la prova fallisce e lo dice, così
 * nessuna rotta resta fuori senza che qualcuno l'abbia deciso.
 *
 * Tre domande, a nome dell'amministratore di B (che nel proprio studio può
 * tutto) e di un utente di B. Tutti e due sono anche ospiti di un cantiere di
 * A (vedi CantiereCondiviso): il varco che questo apre nello scope non deve
 * far passare nient'altro di A.
 *
 * 1. con gli id di A, ogni rotta risponde 403 o 404;
 * 2. con il primo id di B e i successivi di A (il cantiere suo, la nota di un
 *    altro), idem: è il caso in cui il controllo sul cantiere passa e quello
 *    sul figlio manca;
 * 3. ogni rotta di lettura, con gli id di B o senza id, non contiene niente
 *    che porti il segno di A (vedi DueStudi).
 */
class IsolamentoFraStudiTest extends TestCase
{
    use PercorreLeRotte;

    /** Le risposte che chiudono la porta. */
    private const NEGATO = [403, 404];

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
    }

    /** @return array<string, array{string}> */
    public static function personeDiB(): array
    {
        return ['amministratore di B' => ['adminB'], 'utente di B' => ['editorB']];
    }

    private string $chi = 'adminB';

    #[DataProvider('personeDiB')]
    public function test_con_gli_id_di_un_altro_studio_ogni_rotta_risponde_403_o_404(string $chi): void
    {
        $this->chi = $chi;
        $this->controllaAccessi(fn (Route $rotta) => array_fill_keys($rotta->parameterNames(), 'A'));
    }

    #[DataProvider('personeDiB')]
    public function test_un_figlio_di_un_altro_studio_sotto_un_genitore_proprio_risponde_403_o_404(string $chi): void
    {
        $this->chi = $chi;
        $this->controllaAccessi(function (Route $rotta) {
            $nomi = $rotta->parameterNames();
            if (count($nomi) < 2) {
                return null;
            }

            $studi = array_fill_keys($nomi, 'A');
            $studi[$nomi[0]] = 'B';

            return $studi;
        });
    }

    #[DataProvider('personeDiB')]
    public function test_le_letture_non_mostrano_dati_di_un_altro_studio(string $chi): void
    {
        // Il segno c'è davvero: A, nei propri elenchi, lo vede. Senza questo
        // controllo un segno che non arriva nelle risposte farebbe passare la
        // prova senza aver provato niente.
        app('auth')->forgetGuards();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        $this->getJson('/api/cantieri')->assertOk()->assertSee(DueStudi::SEGNO);
        $this->chi = $chi;

        $fughe = [];
        $nonRiempite = [];

        DB::beginTransaction();
        try {
            foreach ($this->rotte(['GET']) as [$metodo, $rotta]) {
                $uri = $this->riempi($rotta, array_fill_keys($rotta->parameterNames(), 'B'), $nonRiempite);
                if ($uri === null) {
                    continue;
                }

                $risposta = $this->chiedi($metodo, $uri);
                $corpo = (string) $risposta->getContent();

                if (str_contains($corpo, DueStudi::SEGNO)) {
                    $fughe[] = "{$metodo} {$uri} ({$risposta->getStatusCode()}): ".$this->intorno($corpo);
                }
            }
        } finally {
            DB::rollBack();
        }

        $this->assertSame([], $nonRiempite, "Parametri che la prova non sa riempire:\n".implode("\n", array_unique($nonRiempite)));
        $this->assertSame([], $fughe, "Risposte a B che contengono dati di A:\n".implode("\n", $fughe));
    }

    /**
     * @param  callable(Route): (array<string, 'A'|'B'>|null)  $studiPerParametro
     */
    private function controllaAccessi(callable $studiPerParametro): void
    {
        $aperte = [];
        $nonRiempite = [];
        $provate = 0;

        // Prima le letture, poi le scritture, per ultime le cancellazioni: se
        // una porta è aperta, una cancellazione riuscita non deve nascondere
        // le altre facendo sparire i dati che le altre richieste cercano.
        DB::beginTransaction();
        try {
            foreach ($this->rotte(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']) as [$metodo, $rotta]) {
                if ($rotta->parameterNames() === []) {
                    continue;
                }

                $studi = $studiPerParametro($rotta);
                if ($studi === null) {
                    continue;
                }

                $uri = $this->riempi($rotta, $studi, $nonRiempite);
                if ($uri === null) {
                    continue;
                }

                $provate++;
                $risposta = $this->chiedi($metodo, $uri);

                if (! in_array($risposta->getStatusCode(), self::NEGATO, true)) {
                    $aperte[] = "{$metodo} {$uri} -> {$risposta->getStatusCode()}: ".mb_substr((string) $risposta->getContent(), 0, 160);
                }
            }
        } finally {
            DB::rollBack();
        }

        $this->assertSame([], $nonRiempite, "Parametri che la prova non sa riempire:\n".implode("\n", array_unique($nonRiempite)));
        $this->assertGreaterThan(20, $provate, 'La prova ha provato troppe poche rotte: qualcosa non va nella preparazione.');
        $this->assertSame([], $aperte, "Rotte che lasciano passare B sui dati di A:\n".implode("\n", $aperte));
    }

    private function intorno(string $corpo): string
    {
        $dove = strpos($corpo, DueStudi::SEGNO);

        return '…'.mb_substr(substr($corpo, max(0, $dove - 120), 160), 0, 160).'…';
    }
}
