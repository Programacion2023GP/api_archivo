<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Encabezado: una transferencia por lote (departamento + día de captura)
        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('departament_id')->index();
            $table->date('batch_date');                       // día de captura del lote
            $table->string('transfer_number')->nullable();    // NÚM. TRANSFERENCIA PRIMARIA (4)
            $table->date('delivery_date')->nullable();        // FECHA DE ENTREGA
            $table->decimal('weight_kg', 10, 2)->nullable();  // peso aproximado
            $table->decimal('linear_meters', 10, 2)->nullable();
            $table->foreignId('created_by')->index();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();

            $table->unique(['departament_id', 'batch_date']);
        });

        // Detalle: una fila por expediente (procedures) con los campos nuevos
        Schema::create('transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_id')->index();
            $table->foreignId('procedure_id')->unique();
            $table->string('battery')->nullable();            // BATERÍA
            $table->string('shelf')->nullable();              // ANAQUEL
            $table->string('level')->nullable();              // NIVEL
            $table->string('concentration_box')->nullable();  // CAJA en archivo de concentración
            $table->text('observations')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_items');
        Schema::dropIfExists('transfers');
    }
};
