<?php

namespace App\Support;

use App\Models\Procedure;
use App\Models\SignaturesProcedure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Firmantes requeridos de un lote (departamento + día).
 *
 * Fuente de verdad: las filas de signatures_procedure del propio lote (la "foto" de los
 * directores al momento de capturar). Solo para lotes anteriores a esa foto (sin level)
 * se usa la cadena de directores vigente (sp_authorization_chain).
 */
class LotSigners
{
    /**
     * @param  int         $departamentId
     * @param  iterable    $individualIds  ids de procedures del lote
     * @return Collection  de objetos {user_id, name, group, level, department_id}, ordenados por level
     */
    /**
     * Si ya no queda ninguna firma pendiente en el lote, lo pasa a "firmado" (5).
     * Solo avanza desde "revisado" (3). Devuelve true si el lote pasó a firmado.
     */
    public static function advanceIfAllSigned($individualIds): bool
    {
        $pending = SignaturesProcedure::whereIn('procedure_id', $individualIds)
            ->where(function ($q) {
                $q->where('signedBy', 0)->orWhereNull('signedBy');
            })
            ->exists();

        if ($pending) {
            return false;
        }

        return Procedure::whereIn('id', $individualIds)->where('statu_id', 3)->update(['statu_id' => 5]) > 0;
    }

    /** ¿Ya se corrió la migración que agrega level y departament_id a signatures_procedure? */
    public static function frozenColumnsExist(): bool
    {
        static $exists = null;

        return $exists ??= Schema::hasColumn('signatures_procedure', 'level')
            && Schema::hasColumn('signatures_procedure', 'departament_id');
    }

    public static function forLot(int $departamentId, $individualIds): Collection
    {
        if (!self::frozenColumnsExist()) {
            return self::liveChain($departamentId);
        }

        $rows = DB::table('signatures_procedure as sp')
            ->leftJoin('users as u', 'u.id', '=', 'sp.user_id')
            ->leftJoin('departaments as d', 'd.id', '=', 'sp.departament_id')
            ->whereIn('sp.procedure_id', $individualIds)
            ->select('sp.user_id', 'sp.level', 'sp.departament_id', 'u.fullName', 'd.name as group_name')
            ->get();

        if ($rows->isNotEmpty() && $rows->every(fn ($r) => !is_null($r->level))) {
            return $rows->groupBy('user_id')->map(function ($group) {
                $r = $group->sortBy('level')->first();

                return (object) [
                    'user_id' => (int) $r->user_id,
                    'name' => $r->fullName ?? '(Usuario no encontrado)',
                    'group' => $r->group_name,
                    'level' => (int) $r->level,
                    'department_id' => $r->departament_id,
                ];
            })->sortBy('level')->values();
        }

        // Lote anterior a la foto de firmantes: se usa la cadena vigente
        return self::liveChain($departamentId);
    }

    private static function liveChain(int $departamentId): Collection
    {
        $live = DB::select('CALL sp_authorization_chain(?)', [$departamentId]);
        DB::disconnect(); // CALL deja resultados pendientes en MySQL

        return collect($live)
            ->filter(fn ($row) => !is_null($row->user_id))
            ->map(fn ($row) => (object) [
                'user_id' => $row->user_id,
                'name' => $row->name,
                'group' => $row->group,
                'level' => $row->level,
                'department_id' => $row->department_id,
            ])
            ->values();
    }
}
