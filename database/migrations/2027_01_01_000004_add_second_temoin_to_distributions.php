<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distributions', function (Blueprint $table) {
            $table->string('temoin2_nom')->nullable();
            $table->string('temoin2_npi', 10)->nullable();
            $table->longText('temoin2_signature')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('distributions', function (Blueprint $table) {
            $table->dropColumn(['temoin2_nom', 'temoin2_npi', 'temoin2_signature']);
        });
    }
};
