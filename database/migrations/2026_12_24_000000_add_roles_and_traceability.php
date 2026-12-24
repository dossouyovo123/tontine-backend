<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->enum('role', ['principal', 'secondaire'])->default('secondaire');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
        });

        // Les comptes existants avant la V2 sont ceux du gérant.
        DB::table('admins')->update(['role' => 'principal']);

        Schema::table('cotisations', function (Blueprint $table) {
            $table->foreignId('encaisse_par')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('encaisse_le')->nullable();
            $table->foreignId('annule_par')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('annule_le')->nullable();
            $table->string('motif_annulation')->nullable();
        });

        Schema::table('membres', function (Blueprint $table) {
            $table->foreignId('cree_par')->nullable()->constrained('admins')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('membres', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cree_par');
        });

        Schema::table('cotisations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('encaisse_par');
            $table->dropConstrainedForeignId('annule_par');
            $table->dropColumn(['encaisse_le', 'annule_le', 'motif_annulation']);
        });

        Schema::table('admins', function (Blueprint $table) {
            $table->dropColumn(['role', 'is_active', 'must_change_password']);
        });
    }
};
