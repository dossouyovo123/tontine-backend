<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distributions', function (Blueprint $table) {
            $table->string('membre_npi', 10)->nullable();
            $table->string('temoin_nom')->nullable();
            $table->string('temoin_npi', 10)->nullable();
            $table->longText('temoin_signature')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('distributions', function (Blueprint $table) {
            $table->dropColumn(['membre_npi', 'temoin_nom', 'temoin_npi', 'temoin_signature']);
        });
    }
};
