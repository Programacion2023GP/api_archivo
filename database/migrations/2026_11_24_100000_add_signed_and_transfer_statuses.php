<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Estatus nuevos del flujo:
     *  5 = firmado           (automático: firmó el último director de la cadena)
     *  6 = en transferencia  (se inició la captura de la Transferencia primaria)
     *  7 = transferido       (Transferencia primaria finalizada)
     * Además agrega el permiso para gestionar transferencias.
     */
    public function up(): void
    {
        $now = now();

        foreach ([5 => 'firmado', 6 => 'en transferencia', 7 => 'transferido'] as $id => $name) {
            if (!DB::table('status')->where('id', $id)->exists()) {
                DB::table('status')->insert([
                    'id' => $id,
                    'name' => $name,
                    'active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if (!DB::table('permissions')->where('name', 'transferencia_gestionar')->exists()) {
            DB::table('permissions')->insert([
                'name' => 'transferencia_gestionar',
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('status')->whereIn('id', [5, 6, 7])->delete();
        DB::table('permissions')->where('name', 'transferencia_gestionar')->delete();
    }
};
