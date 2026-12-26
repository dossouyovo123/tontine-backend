<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membres', function (Blueprint $table) {
            // 'hebdo' ou 'mensuel' (salariés : un versement par mois, date limite au dernier samedi).
            $table->string('frequence', 10)->default('hebdo');
        });
    }

    public function down(): void
    {
        Schema::table('membres', function (Blueprint $table) {
            $table->dropColumn('frequence');
        });
    }
};
