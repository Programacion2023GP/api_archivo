<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permiso especial "cambiar_estatus": regresar un lote a un estatus anterior
     * o firmar por un director pendiente. Todo queda registrado en status_changes.
     */
    public function up(): void
    {
        if (!DB::table('permissions')->where('name', 'cambiar_estatus')->exists()) {
            DB::table('permissions')->insert([
                'name' => 'cambiar_estatus',
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::create('status_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('departament_id')->index();
            $table->date('batch_date');
            $table->string('action', 20);                       // revert | sign_for
            $table->unsignedTinyInteger('from_status')->nullable();
            $table->unsignedTinyInteger('to_status')->nullable();
            $table->unsignedBigInteger('for_user_id')->nullable(); // director por quien se firmó
            $table->text('reason');
            $table->unsignedBigInteger('changed_by');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('status_changes');
        DB::table('permissions')->where('name', 'cambiar_estatus')->delete();
    }
};
