<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MembreController;
use App\Http\Controllers\Api\CotisationController;
use App\Http\Controllers\Api\SanctionController;
use App\Http\Controllers\Api\DistributionController;
use App\Http\Controllers\Api\ComplementController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\TontineController; // ← NOUVEAU
use App\Http\Controllers\Api\{AdminController, AuditController, BeneficeController, CaisseController, DepenseController, PointSamediController};

/*
|--------------------------------------------------------------------------
| API Routes — MaTontine  /api/v1
|
| ⚠️  RÈGLE CRITIQUE ANTI-404 :
|     Les routes avec un SEGMENT FIXE doivent toujours être déclarées
|     AVANT les routes avec un paramètre dynamique {id}.
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // ── AUTH PUBLIQUES ────────────────────────────────────────────────────
    Route::post('login',           [AuthController::class, 'login']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('verify-otp',      [AuthController::class, 'verifyOtp']);
    Route::post('reset-password',  [AuthController::class, 'resetPassword']);
    Route::get('storage/{path}', [\App\Http\Controllers\Api\StorageController::class, 'serve'])
     ->where('path', '.*');

    // ── ROUTES PROTÉGÉES ──────────────────────────────────────────────────
    Route::middleware('auth:sanctum')->group(function () {

        // Accessibles même avec un mot de passe provisoire, pour pouvoir le changer.
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get ('me',     [AuthController::class, 'me']);
        Route::put ('me',     [AuthController::class, 'updateProfile']);

        Route::middleware('password.changed')->group(function () {

            // ── PRINCIPAL ET SECONDAIRES ──────────────────────────────────
            Route::get('caisse', [CaisseController::class, 'index']);

            Route::get('tontines/{tontine}', [TontineController::class, 'show']);
            Route::get('tontines',           [TontineController::class, 'index']);

            Route::get ('membres/{membre}/historique',  [MembreController::class,     'historique']);
            Route::get ('membres/{membre}/pdf',         [MembreController::class,     'exportPdf']);
            Route::get ('membres/{membre}/cotisations', [CotisationController::class, 'parMembre']);
            Route::apiResource('membres', MembreController::class)->only(['index', 'show', 'store']);
            // Comme l'inscription, la réinscription est ouverte aux admins secondaires.
            Route::post('membres/{membre}/reinscrire', [MembreController::class, 'reinscrire']);

            Route::prefix('cotisations')->group(function () {
                Route::post('encaisser',            [CotisationController::class, 'encaisser']);
                Route::get ('semaine/{semaine?}',   [CotisationController::class, 'semaine']);
                Route::get ('point/{semaine}',      [PointSamediController::class, 'show'])->whereNumber('semaine');
                Route::get ('/',                    [CotisationController::class, 'index']);
                Route::put ('{cotisation}/annuler', [CotisationController::class, 'annuler']);
            });

            Route::apiResource('sanctions', SanctionController::class)->only(['index', 'show']);

            // Les secondaires voient tout ; seules les actions restent au principal.
            Route::get('dashboard',         [DashboardController::class, 'index']);
            Route::get('stats/cotisations', [DashboardController::class, 'statsCotisations']);
            Route::get('stats/sanctions',   [DashboardController::class, 'statsSanctions']);
            Route::get('stats/membres',     [DashboardController::class, 'statsMembres']);

            // Segment fixe 'soldes' AVANT {distribution}
            Route::get('distributions/soldes',             [DistributionController::class, 'soldes']);
            Route::get('distributions',                    [DistributionController::class, 'index']);
            Route::get('distributions/{distribution}',     [DistributionController::class, 'show']);
            Route::get('distributions/{distribution}/pdf', [DistributionController::class, 'exportPdf']);

            Route::get('benefices/stats', [BeneficeController::class, 'stats']);
            Route::get('benefices',       [BeneficeController::class, 'index']);

            Route::apiResource('depenses', DepenseController::class)->only(['index', 'show']);

            // ── PRINCIPAL UNIQUEMENT ──────────────────────────────────────
            Route::middleware('principal')->group(function () {

                Route::get ('admins',                   [AdminController::class, 'index']);
                Route::post('admins',                   [AdminController::class, 'store']);
                Route::post('admins/{admin}/desactiver', [AdminController::class, 'desactiver']);
                Route::post('admins/{admin}/reactiver',  [AdminController::class, 'reactiver']);

                Route::get('audit', [AuditController::class, 'index']);

                Route::post('membres/{membre}/abandonner', [MembreController::class, 'abandonner']);
                Route::post('membres/{membre}/reactiver',  [MembreController::class, 'reactiver']);
                Route::apiResource('membres', MembreController::class)->only(['update', 'destroy']);

                Route::put ('sanctions/{sanction}/annuler',     [SanctionController::class, 'annuler']);
                Route::post('sanctions/{sanction}/marquer-paye', [SanctionController::class, 'marquerPaye']);
                Route::apiResource('sanctions', SanctionController::class)->only(['store', 'destroy']);

                Route::post  ('distributions',                [DistributionController::class, 'store']);
                Route::put   ('distributions/{distribution}', [DistributionController::class, 'update']);
                Route::delete('distributions/{distribution}', [DistributionController::class, 'destroy']);

                Route::post('complements/{complement}/approuver', [ComplementController::class, 'approuver']);
                Route::post('complements/{complement}/refuser',   [ComplementController::class, 'refuser']);
                Route::post('complements/{complement}/attribuer', [ComplementController::class, 'attribuerMoto']);
                Route::get ('complements/{complement}/pdf',       [ComplementController::class, 'exportPdf']);
                Route::apiResource('complements', ComplementController::class)->except(['update']);

                // Segment fixe 'calculer' et 'stats' AVANT {benefice}
                Route::post  ('benefices/calculer',   [BeneficeController::class, 'calculer']);
                Route::delete('benefices/{benefice}', [BeneficeController::class, 'destroy']);

                // POST pour update (multipart/form-data + image)
                Route::post('depenses/{depense}/update', [DepenseController::class, 'update']);
                Route::apiResource('depenses', DepenseController::class)->only(['store', 'destroy']);
            });
        });
    });
});
