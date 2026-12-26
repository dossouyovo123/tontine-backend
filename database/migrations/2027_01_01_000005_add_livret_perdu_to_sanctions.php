<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MOTIFS = ['retard_reunion', 'absence_non_justifiee', 'retard_cotisation', 'non_respect_statuts', 'autre'];

    public function up(): void
    {
        Schema::table('sanctions', function (Blueprint $table) {
            $table->enum('motif', [...self::MOTIFS, 'livret_perdu'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('sanctions', function (Blueprint $table) {
            $table->enum('motif', self::MOTIFS)->change();
        });
    }
};
