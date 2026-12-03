<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Nessuno studio vede o tocca i dati di un altro.
 *
 * Le prove non elencano le rotte a mano: le leggono dal router, tutte quelle
 * che richiedono un accesso. Una rotta nuova entra da sola nella prova, e se ha
 * un parametro che la prova non sa riempire la prova fallisce e lo dice, così
 * nessuna rotta resta fuori senza che qualcuno l'abbia deciso.
 *
 * Tre domande, sempre a nome dell'amministratore di B, che nel proprio studio
 * può tutto:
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
    /**
     * Rotte lasciate fuori, ognuna con il motivo. Una rotta finisce qui solo
     * se non riguarda dati di uno studio.
     */
    private const FUORI = [
        'POST api/logout' => 'chiude l\'accesso, non legge dati',
    ];

    /**
     * I parametri `{id}` che non passano dal model binding: la specie la dice
     * il `{tipo}` che li precede.
     */
    private const SPECIE = [
        'impresa' => \App\Models\Impresa::class,
        'artigiano' => \App\Models\Artigiano::class,
        'tecnico' => \App\Models\Tecnico::class,
        'allegato' => \App\Models\Allegato::class,
        'verbale' => \App\Models\FotoVerbale::class,
    ];

    /** Le risposte che chiudono la porta. */
    private const NEGATO = [403, 404];

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
    }

    public function test_con_gli_id_di_un_altro_studio_ogni_rotta_risponde_403_o_404(): void
    {
        $this->controllaAccessi(fn (Route $rotta) => array_fill_keys($rotta->parameterNames(), 'A'));
    }

    public function test_un_figlio_di_un_altro_studio_sotto_un_genitore_proprio_risponde_403_o_404(): void
    {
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

    public function test_le_letture_non_mostrano_dati_di_un_altro_studio(): void
    {
        // Il segno c'è davvero: A, nei propri elenchi, lo vede. Senza questo
        // controllo un segno che non arriva nelle risposte farebbe passare la
        // prova senza aver provato niente.
        app('auth')->forgetGuards();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        $this->getJson('/api/cantieri')->assertOk()->assertSee(DueStudi::SEGNO);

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

    /**
     * Le rotte con accesso, nell'ordine letture, scritture, cancellazioni.
     *
     * @param  list<string>  $metodi
     * @return list<array{string, Route}>
     */
    private function rotte(array $metodi): array
    {
        $elenco = [];

        foreach (app('router')->getRoutes() as $rotta) {
            if (! str_starts_with($rotta->uri(), 'api/') || ! in_array('auth:sanctum', $rotta->gatherMiddleware(), true)) {
                continue;
            }

            foreach (array_intersect($metodi, $rotta->methods()) as $metodo) {
                if (! isset(self::FUORI["{$metodo} {$rotta->uri()}"])) {
                    $elenco[] = [$metodo, $rotta];
                }
            }
        }

        $ordine = ['GET' => 0, 'POST' => 1, 'PUT' => 1, 'PATCH' => 1, 'DELETE' => 2];
        usort($elenco, fn ($x, $y) => $ordine[$x[0]] <=> $ordine[$y[0]]);

        return $elenco;
    }

    /**
     * L'indirizzo della rotta con i parametri presi dallo studio indicato.
     *
     * @param  array<string, 'A'|'B'>  $studi
     * @param  list<string>  $nonRiempite
     */
    private function riempi(Route $rotta, array $studi, array &$nonRiempite): ?string
    {
        $modelli = [];
        foreach ($rotta->signatureParameters(['subClass' => Model::class]) as $parametro) {
            $modelli[$parametro->getName()] = $parametro->getType()->getName();
        }

        $uri = '/'.$rotta->uri();
        $valori = [];
        $daB = true;

        foreach ($rotta->parameterNames() as $nome) {
            $valore = $this->valore($rotta, $nome, $modelli[$nome] ?? null, $studi[$nome], $valori);

            if ($valore === null) {
                $nonRiempite[] = "{$rotta->uri()}: {{$nome}} (studio {$studi[$nome]})";

                return null;
            }

            $valori[$nome] = $valore;
            $daB = $daB && ($studi[$nome] === 'B' || ! $this->eUnDato($rotta, $nome, $modelli[$nome] ?? null, $valori));
            $uri = str_replace(['{'.$nome.'}', '{'.$nome.'?}'], (string) $valore, $uri);
        }

        // Una rotta in cui nessun parametro è un dato di A (solo valori fissi
        // come {tipo}, o solo dati di B) non chiede niente di A: nelle prove
        // degli accessi non c'è niente da negare.
        if ($daB && in_array('A', $studi, true)) {
            return null;
        }

        return $uri;
    }

    /** Il parametro è l'id di un dato, e non una scelta fra valori fissi. */
    private function eUnDato(Route $rotta, string $nome, ?string $classe, array $valori): bool
    {
        return $classe !== null || ($nome === 'id' && isset(self::SPECIE[$valori['tipo'] ?? '']));
    }

    /**
     * @param  class-string<Model>|null  $classe
     * @param  array<string, int|string>  $precedenti  i parametri già riempiti
     */
    private function valore(Route $rotta, string $nome, ?string $classe, string $studio, array $precedenti): int|string|null
    {
        if ($classe !== null) {
            $modello = new $classe;
            $legami = [];
            foreach ($precedenti as $genitore => $id) {
                $legami[Str::snake($genitore).'_id'] = $id;
            }

            return DueStudi::idDi($studio, $modello->getTable(), $modello->getRouteKeyName(), $legami)
                ?? DueStudi::idDi($studio, $modello->getTable(), $modello->getRouteKeyName());
        }

        // Un id la cui specie la dice il {tipo} che lo precede.
        if ($nome === 'id' && isset($precedenti['tipo'], self::SPECIE[$precedenti['tipo']])) {
            return $this->valore($rotta, 'id', self::SPECIE[$precedenti['tipo']], $studio, []);
        }

        // Parametri che non sono dati di uno studio, ma una scelta fra valori
        // fissi: se ne prende uno valido, perché la prova arrivi al controllo
        // che conta.
        $vincolo = $rotta->wheres[$nome] ?? null;
        if ($vincolo !== null && preg_match('/^[a-z_|]+$/', $vincolo)) {
            return explode('|', $vincolo)[0];
        }

        return match (true) {
            $nome === 'chiave' => 'rischio.'.array_key_first(config('psc.rischi')),
            $nome === 'tipo' && str_contains($rotta->uri(), '/piani/') => 'psc',
            $nome === 'tipo' && str_contains($rotta->uri(), 'canali/tipo/') => 'email',
            default => null,
        };
    }

    private function chiedi(string $metodo, string $uri): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs(DueStudi::utente('adminB'), ['*']);

        return $this->json($metodo, $uri);
    }

    private function intorno(string $corpo): string
    {
        $dove = strpos($corpo, DueStudi::SEGNO);

        return '…'.mb_substr(substr($corpo, max(0, $dove - 120), 160), 0, 160).'…';
    }
}
