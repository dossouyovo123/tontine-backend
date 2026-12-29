<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Retire les semaines vides comptées à un membre pour une année où il n'est pas inscrit au registre
// (inscrit après la semaine 52, la semaine 52 lui était comptée). Aucune ligne avec de l'argent n'est touchée,
// et l'historique des années où le membre est inscrit reste intact.
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('cotisations')
            ->where('statut', 'impaye')
            ->where('montant', 0)
            ->whereNotExists(fn ($q) => $q->from('membre_registres')
                ->whereColumn('membre_registres.membre_id', 'cotisations.membre_id')
                ->whereColumn('membre_registres.annee', 'cotisations.annee'))
            ->pluck('id');

        DB::table('cotisations')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        // Lignes vides, regénérées à la demande si besoin.
    }
};
