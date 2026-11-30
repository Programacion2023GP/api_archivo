<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('director_history')) {
            Schema::create('director_history', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('departament_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->dateTime('started_at');
                $table->dateTime('ended_at')->nullable();
                $table->timestamps();
            });
        }

        DB::statement("INSERT INTO director_history (departament_id, user_id, started_at, ended_at, created_at, updated_at)
            SELECT u.departament_id, u.id, u.created_at, CASE WHEN u.active = 1 THEN NULL ELSE u.updated_at END, NOW(), NOW()
            FROM users u
            WHERE LOWER(u.role) = 'director' AND u.departament_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM director_history h WHERE h.user_id = u.id)");
    }

    public function down(): void
    {
        Schema::dropIfExists('director_history');
    }
};
