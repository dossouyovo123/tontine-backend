<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Un versement libre peut couvrir plusieurs semaines : ses morceaux partagent le même lot.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cotisation_versements', function (Blueprint $table) {
            $table->uuid('lot')->nullable()->after('cotisation_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('cotisation_versements', function (Blueprint $table) {
            $table->dropIndex(['lot']);
            $table->dropColumn('lot');
        });
    }
};
