<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de directores por departamento. sync() deja la tabla acorde al estado actual del usuario:
 * abre un periodo si es director activo y cierra los que ya no aplican (inactivo, otro rol u otro departamento).
 */
class DirectorHistory
{
    public static function sync(int $userId): void
    {
        if (!Schema::hasTable('director_history')) return;

        $user = User::find($userId);
        if (!$user) return;

        $isDirector = strtolower((string) $user->role) === 'director' && $user->active && $user->departament_id;
        $now = now();

        $open = DB::table('director_history')->where('user_id', $userId)->whereNull('ended_at');

        // Cierra periodos abiertos que ya no corresponden
        (clone $open)
            ->when($isDirector, fn($q) => $q->where('departament_id', '!=', $user->departament_id))
            ->update(['ended_at' => $now, 'updated_at' => $now]);

        if ($isDirector && !DB::table('director_history')
            ->where('user_id', $userId)->where('departament_id', $user->departament_id)->whereNull('ended_at')->exists()) {
            DB::table('director_history')->insert([
                'departament_id' => $user->departament_id,
                'user_id' => $userId,
                'started_at' => $now,
                'ended_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
