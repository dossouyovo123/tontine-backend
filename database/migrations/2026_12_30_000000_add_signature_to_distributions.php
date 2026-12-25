<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distributions', function (Blueprint $table) {
            $table->text('recu')->nullable()->after('note');
            $table->longText('signature')->nullable()->after('recu');
            $table->timestamp('signe_le')->nullable()->after('signature');
            $table->foreignId('remis_par')->nullable()->after('signe_le')->constrained('admins')->nullOnDelete();
        });

        // La phrase du reçu était rangée dans la note : on la déplace pour libérer la note de l'admin.
        DB::table('distributions')->where('note', 'like', 'Je soussigné%')->update([
            'recu' => DB::raw('note'),
            'note' => null,
        ]);
    }

    public function down(): void
    {
        DB::table('distributions')->whereNull('note')->whereNotNull('recu')->update(['note' => DB::raw('recu')]);

        Schema::table('distributions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('remis_par');
            $table->dropColumn(['recu', 'signature', 'signe_le']);
        });
    }
};
