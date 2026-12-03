<?php

namespace Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Il giro delle rotte delle prove di accesso: le legge dal router, ne riempie
 * i parametri con i dati di uno studio (DueStudi::idDi) e le chiede a nome di
 * `$this->chi`. Lo usano IsolamentoFraStudiTest e OspitiTest.
 */
trait PercorreLeRotte
{
    /**
     * Rotte lasciate fuori, ognuna con il motivo. Una rotta finisce qui solo
     * se non riguarda dati di uno studio.
     */
    protected const FUORI = [
        'POST api/logout' => 'chiude l\'accesso, non legge dati',
    ];

    /**
     * I parametri `{id}` che non passano dal model binding: la specie la dice
     * il `{tipo}` che li precede.
     */
    protected const SPECIE = [
        'impresa' => \App\Models\Impresa::class,
        'artigiano' => \App\Models\Artigiano::class,
        'tecnico' => \App\Models\Tecnico::class,
        'allegato' => \App\Models\Allegato::class,
        'verbale' => \App\Models\FotoVerbale::class,
    ];

    /**
     * Le rotte con accesso, nell'ordine letture, scritture, cancellazioni.
     *
     * @param  list<string>  $metodi
     * @return list<array{string, Route}>
     */
    protected function rotte(array $metodi): array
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
     * @param  array<string, 'A'|'B'|'X'>  $studi
     * @param  list<string>  $nonRiempite
     */
    protected function riempi(Route $rotta, array $studi, array &$nonRiempite): ?string
    {
        $modelli = [];
        foreach ($rotta->signatureParameters(['subClass' => Model::class]) as $parametro) {
            $modelli[$parametro->getName()] = $parametro->getType()->getName();
        }

        $uri = '/'.$rotta->uri();
        $valori = [];
        $conDati = [];

        foreach ($rotta->parameterNames() as $nome) {
            $valore = $this->valore($rotta, $nome, $modelli[$nome] ?? null, $studi[$nome], $valori);

            if ($valore === null) {
                $nonRiempite[] = "{$rotta->uri()}: {{$nome}} (studio {$studi[$nome]})";

                return null;
            }

            $valori[$nome] = $valore;
            if ($this->eUnDato($rotta, $nome, $modelli[$nome] ?? null, $valori)) {
                $conDati[$studi[$nome]] = true;
            }
            $uri = str_replace(['{'.$nome.'}', '{'.$nome.'?}'], (string) $valore, $uri);
        }

        // Una rotta in cui nessun parametro è un dato di A (solo valori fissi
        // come {tipo}, o solo dati di B) non chiede niente di A: nelle prove
        // degli accessi non c'è niente da negare. Lo stesso per il cantiere
        // condiviso.
        foreach (['A', 'X'] as $studio) {
            if (in_array($studio, $studi, true) && ! isset($conDati[$studio])) {
                return null;
            }
        }

        return $uri;
    }

    /** Il parametro è l'id di un dato, e non una scelta fra valori fissi. */
    protected function eUnDato(Route $rotta, string $nome, ?string $classe, array $valori): bool
    {
        return $classe !== null || ($nome === 'id' && isset(self::SPECIE[$valori['tipo'] ?? '']));
    }

    /**
     * @param  class-string<Model>|null  $classe
     * @param  array<string, int|string>  $precedenti  i parametri già riempiti
     */
    protected function valore(Route $rotta, string $nome, ?string $classe, string $studio, array $precedenti): int|string|null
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

    protected function chiedi(string $metodo, string $uri): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->chi === 'olga'
            ? \App\Models\User::where('email', 'olga@a.example')->firstOrFail()
            : DueStudi::utente($this->chi), ['*']);

        return $this->json($metodo, $uri);
    }
}
