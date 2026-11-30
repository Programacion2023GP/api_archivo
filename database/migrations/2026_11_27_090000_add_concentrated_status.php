<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Último estatus del flujo: 8 = concentrado (el responsable del archivo de concentración
     * revisó y firmó el lote ya transferido). Se guarda quién y cuándo en la transferencia.
     */
    public function up(): void
    {
        if (!DB::table('status')->where('id', 8)->exists()) {
            DB::table('status')->insert([
                'id' => 8,
                'name' => 'concentrado',
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('transfers', function (Blueprint $table) {
            if (!Schema::hasColumn('transfers', 'concentrated_by')) {
                $table->unsignedBigInteger('concentrated_by')->nullable()->after('finalized_at');
            }
            if (!Schema::hasColumn('transfers', 'concentrated_at')) {
                $table->dateTime('concentrated_at')->nullable()->after('concentrated_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropColumn(['concentrated_by', 'concentrated_at']);
        });
        DB::table('status')->where('id', 8)->delete();
    }
};
