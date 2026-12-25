<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cotisations', function (Blueprint $table) {
            $table->enum('statut', ['paye', 'impaye', 'partiel'])->default('impaye')->change();
        });

        // Un versement par remise d'argent : la caisse crédite chaque admin de ce qu'il a réellement reçu.
        Schema::create('cotisation_versements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cotisation_id')->constrained('cotisations')->cascadeOnDelete();
            $table->unsignedInteger('montant');
            $table->foreignId('encaisse_par')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('encaisse_le');
            $table->timestamp('annule_le')->nullable();
            $table->timestamps();

            $table->index(['encaisse_le', 'annule_le']);
        });

        // Les semaines déjà payées deviennent un versement unique, pour garder la caisse des jours passés.
        DB::table('cotisations')
            ->where('statut', 'paye')
            ->orderBy('id')
            ->chunkById(500, function ($cotisations) {
                DB::table('cotisation_versements')->insert($cotisations->map(fn ($c) => [
                    'cotisation_id' => $c->id,
                    'montant'       => $c->montant,
                    'encaisse_par'  => $c->encaisse_par,
                    'encaisse_le'   => $c->encaisse_le ?? $c->updated_at,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('cotisation_versements');

        DB::table('cotisations')->where('statut', 'partiel')->update(['statut' => 'impaye', 'montant' => 0]);

        Schema::table('cotisations', function (Blueprint $table) {
            $table->enum('statut', ['paye', 'impaye'])->default('impaye')->change();
        });
    }
};
