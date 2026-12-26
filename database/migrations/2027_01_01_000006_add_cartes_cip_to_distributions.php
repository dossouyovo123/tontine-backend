<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distributions', function (Blueprint $table) {
            $table->string('cip_membre')->nullable();
            $table->string('cip_temoin')->nullable();
            $table->string('cip_temoin2')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('distributions', function (Blueprint $table) {
            $table->dropColumn(['cip_membre', 'cip_temoin', 'cip_temoin2']);
        });
    }
};
