<?php

namespace App\Providers;

use App\Models\Admin;
use App\Models\Benefice;
use App\Models\Depense;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Sanction;
use App\Observers\AuditObserver;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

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
        foreach ([Membre::class, Sanction::class, Distribution::class, Depense::class, Admin::class, Benefice::class] as $modele) {
            $modele::observe(AuditObserver::class);
        }

        // Une heure sans aucun appel déconnecte ; tant qu'on utilise l'app, la session continue.
        Sanctum::authenticateAccessTokensUsing(fn ($token, bool $valide) => $valide
            && ($token->last_used_at ?? $token->created_at)->gt(now()->subMinutes((int) config('tontine.inactivite_minutes', 60))));
    }
}
