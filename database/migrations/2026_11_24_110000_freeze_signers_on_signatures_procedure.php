<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Los firmantes de un lote se "congelan" al capturarlo: cada fila de signatures_procedure
     * guarda de qué departamento de la cadena es la firma y en qué orden (level).
     * Así, si después cambia un director, los lotes en proceso conservan a quien les correspondía.
     */
    public function up(): void
    {
        Schema::table('signatures_procedure', function (Blueprint $table) {
            $table->unsignedBigInteger('departament_id')->nullable()->after('user_id')->index();
            $table->unsignedSmallInteger('level')->nullable()->after('departament_id');
        });

        // Auditoría de reasignaciones de firmante
        Schema::create('signature_reassignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('departament_id')->index();
            $table->date('batch_date');
            $table->unsignedBigInteger('old_user_id');
            $table->unsignedBigInteger('new_user_id');
            $table->unsignedBigInteger('reassigned_by');
            $table->unsignedInteger('rows_updated')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signature_reassignments');
        Schema::table('signatures_procedure', function (Blueprint $table) {
            $table->dropIndex(['departament_id']);
            $table->dropColumn(['departament_id', 'level']);
        });
    }
};
