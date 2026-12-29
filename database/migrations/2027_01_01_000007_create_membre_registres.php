<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Un registre par année : chaque membre y a son numéro, qui repart de 1 chaque année (décision du chef, 2026-12-29).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membre_registres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membre_id')->constrained('membres')->cascadeOnDelete();
            $table->unsignedSmallInteger('annee');
            $table->unsignedInteger('num_registre');
            $table->foreignId('tontine_id')->nullable()->constrained('tontines')->nullOnDelete();
            $table->date('date_inscription')->nullable();
            $table->timestamps();
            $table->unique(['annee', 'num_registre']);
            $table->unique(['membre_id', 'annee']);
        });

        Schema::table('membres', function (Blueprint $table) {
            $table->dropUnique(['num_registre']);
            $table->unsignedSmallInteger('annee_registre')->nullable()->after('num_registre');
        });

        $calc = app(\App\Services\TontineCalcService::class);
        $suivants = [];
        foreach (DB::table('membres')->orderBy('id')->get() as $m) {
            $annee = $m->date_inscription ? (int) substr($m->date_inscription, 0, 4) : 2026;
            $num = $m->num_registre;
            // Inscrit après le samedi de la semaine 52 : il appartient déjà au registre suivant, numéroté depuis 1.
            if ($m->date_inscription && substr($m->date_inscription, 0, 10) > $calc->dateSamedi(52, $annee)->toDateString()) {
                $annee++;
                $num = $suivants[$annee] = ($suivants[$annee] ?? 0) + 1;
            }
            DB::table('membres')->where('id', $m->id)->update(['annee_registre' => $annee, 'num_registre' => $num]);
            DB::table('membre_registres')->insert([
                'membre_id' => $m->id, 'annee' => $annee, 'num_registre' => $num,
                'tontine_id' => $m->tontine_id, 'date_inscription' => $m->date_inscription,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('membre_registres');
        Schema::table('membres', function (Blueprint $table) {
            $table->dropColumn('annee_registre');
            $table->unique('num_registre');
        });
    }
};
