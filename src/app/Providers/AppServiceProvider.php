<?php

namespace App\Providers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Impresa;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Alias stabili per i campi documentable_type dei documenti.
        Relation::enforceMorphMap([
            'cantiere' => Cantiere::class,
            'impresa' => Impresa::class,
            'artigiano' => Artigiano::class,
        ]);
    }
}
