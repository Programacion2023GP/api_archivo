<?php

namespace App\Http\Controllers;

use App\Models\ApiResponse;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Control de Sistemas: arreglos rápidos de lotes sin entrar a la base de datos.
 * Solo quien tenga el permiso "sistemas". Cada acción queda en status_changes (action = sys_*).
 */
class SistemasController extends Controller
{
    private function isSistemas(): bool
    {
        // Rol "sistemas" o permiso "sistemas"
        if (strtolower(trim((string) Auth::user()->role)) === 'sistemas') {
            return true;
        }
        return DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', Auth::user()->id)
            ->where('permissions.name', 'sistemas')
            ->exists();
    }

    /** GET /sistemas/lots?q= — lotes recientes (departamento + día) con su estado. */
    public function lots(Request $request)
    {
        try {
            if (!$this->isSistemas()) {
                return ApiResponse::error('Solo Sistemas puede usar este control', 403);
            }

            $statusNames = DB::table('status')->pluck('name', 'id');

            $rows = DB::table('procedures as p')
                ->join('departaments as d', 'd.id', '=', 'p.departament_id')
                ->leftJoin('users as r', 'r.id', '=', 'p.reviewed_by')
                ->selectRaw('p.departament_id, d.name as departament, DATE(p.created_at) as lot_date,
                    COUNT(*) as procedures, MIN(p.statu_id) as status_id, MAX(r.fullName) as reviewer')
                ->groupBy('p.departament_id', 'd.name', DB::raw('DATE(p.created_at)'))
                ->orderByDesc('lot_date')
                ->limit(400)
                ->get();

            $lots = $rows->map(function ($r) use ($statusNames) {
                $ids = DB::table('procedures')->where('departament_id', $r->departament_id)
                    ->whereDate('created_at', $r->lot_date)->pluck('id');
                $sig = DB::table('signatures_procedure')->whereIn('procedure_id', $ids)
                    ->selectRaw('COUNT(DISTINCT user_id) as total, COUNT(DISTINCT CASE WHEN signedBy = 1 THEN user_id END) as signed')
                    ->first();
                return [
                    'key' => $r->departament_id . '|' . $r->lot_date,
                    'departament_id' => (int) $r->departament_id,
                    'departament' => $r->departament,
                    'lot_date' => $r->lot_date,
                    'procedures' => (int) $r->procedures,
                    'status_id' => (int) $r->status_id,
                    'status' => $statusNames[$r->status_id] ?? (string) $r->status_id,
                    'reviewer' => $r->reviewer,
                    'signers_total' => (int) ($sig->total ?? 0),
                    'signers_signed' => (int) ($sig->signed ?? 0),
                ];
            })->values();

            return ApiResponse::success($lots, null);
        } catch (Exception $e) {
            Log::error('Sistemas@lots : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /** GET /sistemas/lot?startDate&departament_id — detalle: firmantes, revisor, transferencia. */
    public function lot(Request $request)
    {
        try {
            if (!$this->isSistemas()) {
                return ApiResponse::error('Solo Sistemas puede usar este control', 403);
            }
            [$date, $deptId] = $this->lotKey($request);
            $ids = $this->lotIds($date, $deptId);
            if ($ids->isEmpty()) {
                return ApiResponse::error('No se encontró el lote', 404);
            }

            $signers = DB::table('signatures_procedure as sp')
                ->join('users as u', 'u.id', '=', 'sp.user_id')
                ->whereIn('sp.procedure_id', $ids)
                ->selectRaw('sp.user_id, u.fullName, MIN(sp.level) as level, MIN(sp.signedBy) as signed')
                ->groupBy('sp.user_id', 'u.fullName')
                ->orderBy('level')
                ->get()
                ->map(fn($s) => ['user_id' => (int) $s->user_id, 'name' => $s->fullName, 'level' => $s->level, 'signed' => (int) $s->signed === 1]);

            $reviewer = DB::table('procedures as p')->leftJoin('users as u', 'u.id', '=', 'p.reviewed_by')
                ->whereIn('p.id', $ids)->whereNotNull('p.reviewed_by')->select('p.reviewed_by', 'u.fullName')->first();

            $transfer = Schema::hasTable('transfers')
                ? DB::table('transfers')->where('departament_id', $deptId)->where('batch_date', $date)->first()
                : null;

            return ApiResponse::success([
                'departament' => DB::table('departaments')->where('id', $deptId)->value('name'),
                'lot_date' => $date,
                'procedures' => $ids->count(),
                'status_id' => (int) DB::table('procedures')->whereIn('id', $ids)->min('statu_id'),
                'reviewer_id' => $reviewer->reviewed_by ?? null,
                'reviewer' => $reviewer->fullName ?? null,
                'signers' => $signers,
                'has_transfer' => (bool) $transfer,
                'concentrated' => (bool) ($transfer->concentrated_by ?? null),
            ], null);
        } catch (Exception $e) {
            Log::error('Sistemas@lot : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /**
     * POST /sistemas/lot/action
     * {startDate, departament_id, action: set_status|set_reviewer|set_signed|delete_lot, reason, ...}
     */
    public function action(Request $request)
    {
        try {
            if (!$this->isSistemas()) {
                return ApiResponse::error('Solo Sistemas puede usar este control', 403);
            }
            $reason = trim((string) $request->reason);
            if (mb_strlen($reason) < 5) {
                return ApiResponse::error('Escribe el motivo del cambio (mínimo 5 caracteres)', 422);
            }
            [$date, $deptId] = $this->lotKey($request);
            $ids = $this->lotIds($date, $deptId);
            if ($ids->isEmpty()) {
                return ApiResponse::error('No se encontró el lote', 404);
            }
            $current = (int) DB::table('procedures')->whereIn('id', $ids)->min('statu_id');
            $statusNames = DB::table('status')->pluck('name', 'id');
            $action = (string) $request->action;
            $note = '';
            $error = null;

            DB::transaction(function () use ($request, $action, $ids, $date, $deptId, $current, $statusNames, &$note, &$error) {
                switch ($action) {
                    case 'set_status':
                        $target = (int) $request->status;
                        if ($target < 2 || $target > 8) {
                            $error = ApiResponse::error('Estatus inválido', 422);
                            return;
                        }
                        // Datos que dependen del estatus
                        if ($target < 6 && Schema::hasTable('transfers')) {
                            DB::table('transfer_items')->whereIn('procedure_id', $ids)->delete();
                            DB::table('transfers')->where('departament_id', $deptId)->where('batch_date', $date)->delete();
                        } elseif ($target < 8 && Schema::hasTable('transfers')) {
                            DB::table('transfers')->where('departament_id', $deptId)->where('batch_date', $date)
                                ->update(['concentrated_by' => null, 'concentrated_at' => null]);
                        }
                        if ($target <= 3) {
                            DB::table('signatures_procedure')->whereIn('procedure_id', $ids)->update(['signedBy' => 0]);
                        } elseif ($target >= 5) {
                            DB::table('signatures_procedure')->whereIn('procedure_id', $ids)->update(['signedBy' => 1]);
                        }
                        $upd = ['statu_id' => $target, 'updated_at' => now()];
                        if ($target <= 2) {
                            $upd['reviewed_by'] = null;
                            $upd['reviewed_at'] = null;
                        }
                        DB::table('procedures')->whereIn('id', $ids)->update($upd);
                        $note = 'Estatus: ' . ($statusNames[$current] ?? $current) . ' → ' . ($statusNames[$target] ?? $target);
                        break;

                    case 'set_reviewer':
                        $uid = (int) $request->user_id;
                        $name = DB::table('users')->where('id', $uid)->value('fullName');
                        if (!$name) {
                            $error = ApiResponse::error('Usuario no encontrado', 404);
                            return;
                        }
                        if (!$this->canReview($uid)) {
                            $error = ApiResponse::error('Ese usuario no tiene el permiso "revisar"', 422);
                            return;
                        }
                        DB::table('procedures')->whereIn('id', $ids)->update(['reviewed_by' => $uid, 'reviewed_at' => DB::raw('COALESCE(reviewed_at, NOW())')]);
                        $note = 'Revisor asignado: ' . $name;
                        break;

                    case 'set_signed':
                        $uid = (int) $request->user_id;
                        $signed = filter_var($request->signed, FILTER_VALIDATE_BOOLEAN);
                        $name = DB::table('users')->where('id', $uid)->value('fullName');
                        $n = DB::table('signatures_procedure')->whereIn('procedure_id', $ids)->where('user_id', $uid)
                            ->update(['signedBy' => $signed ? 1 : 0, 'updated_at' => now()]);
                        if (!$n) {
                            $error = ApiResponse::error('Ese usuario no es firmante del lote', 404);
                            return;
                        }
                        $note = ($signed ? 'Marcó firmado a ' : 'Quitó la firma a ') . $name;
                        break;

                    case 'delete_lot':
                        if ($request->confirm !== 'ELIMINAR') {
                            $error = ApiResponse::error('Escribe ELIMINAR para confirmar', 422);
                            return;
                        }
                        if (Schema::hasTable('transfers')) {
                            DB::table('transfer_items')->whereIn('procedure_id', $ids)->delete();
                            DB::table('transfers')->where('departament_id', $deptId)->where('batch_date', $date)->delete();
                        }
                        DB::table('signatures_procedure')->whereIn('procedure_id', $ids)->delete();
                        DB::table('procedures')->whereIn('id', $ids)->delete();
                        $note = 'Lote eliminado (' . $ids->count() . ' trámites)';
                        break;

                    default:
                        $error = ApiResponse::error('Acción no válida', 422);
                        return;
                }

                DB::table('status_changes')->insert([
                    'departament_id' => $deptId,
                    'batch_date' => $date,
                    'action' => 'sys_' . substr(str_replace(['set_', '_lot'], '', $action), 0, 14),
                    'from_status' => $current,
                    'to_status' => $action === 'set_status' ? (int) $request->status : null,
                    'for_user_id' => in_array($action, ['set_reviewer', 'set_signed'], true) ? (int) $request->user_id : null,
                    'reason' => $note . ' · ' . trim((string) $request->reason),
                    'changed_by' => Auth::user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

            return $error ?: ApiResponse::success(true, $note);
        } catch (Exception $e) {
            Log::error('Sistemas@action : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /** GET /sistemas/users — usuarios activos con el permiso "revisar" (los únicos que pueden ser revisor). */
    public function users()
    {
        if (!$this->isSistemas()) {
            return ApiResponse::error('Solo Sistemas puede usar este control', 403);
        }
        return ApiResponse::success(
            DB::table('users as u')
                ->join('user_permissions as up', 'up.user_id', '=', 'u.id')
                ->join('permissions as pm', 'pm.id', '=', 'up.permission_id')
                ->where('pm.name', 'revisar')
                ->where('u.active', 1)->where('u.payroll', '!=', '000000')
                ->select('u.id', 'u.fullName', 'u.payroll', 'u.role')
                ->distinct()->orderBy('u.fullName')->get(),
            null
        );
    }

    private function canReview(int $userId): bool
    {
        return DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', $userId)
            ->where('permissions.name', 'revisar')
            ->exists();
    }

    private function lotKey(Request $request): array
    {
        return [Carbon::parse($request->startDate)->format('Y-m-d'), (int) $request->departament_id];
    }

    private function lotIds(string $date, int $deptId)
    {
        return DB::table('procedures')->where('departament_id', $deptId)->whereDate('created_at', $date)->pluck('id');
    }
}
