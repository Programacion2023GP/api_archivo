<?php

namespace App\Http\Controllers;

use App\Models\ApiResponse;
use App\Models\Procedure;
use App\Models\SignaturesProcedure;
use App\Support\LotSigners;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * Acciones especiales sobre un lote (departamento + día). Requieren el permiso "cambiar_estatus"
 * (el rol administrativo NO lo reemplaza) y un motivo; todo queda en status_changes.
 */
class StatusChangeController extends Controller
{
    /** POST /statuschange/revert {startDate, departament_id, target_status (1|2|3|5), reason} */
    public function revert(Request $request)
    {
        try {
            if (!$this->canChangeStatus()) {
                return ApiResponse::error('No tiene permiso para cambiar el estatus', 403);
            }

            $v = Validator::make($request->all(), [
                'startDate' => 'required|date',
                'departament_id' => 'required|integer',
                'target_status' => 'required|integer|in:1,2,3,5',
                'reason' => 'required|string|min:5|max:1000',
            ]);
            if ($v->fails()) {
                return ApiResponse::validationError('Datos inválidos', $v->errors());
            }

            $date = Carbon::parse($request->startDate)->format('Y-m-d');
            $deptId = (int) $request->departament_id;
            $target = (int) $request->target_status;

            $error = null;
            DB::transaction(function () use ($request, $date, $deptId, $target, &$error) {
                $procedures = Procedure::whereDate('created_at', $date)->where('departament_id', $deptId)
                    ->lockForUpdate()->get(['id', 'statu_id']);

                if ($procedures->isEmpty()) {
                    $error = ApiResponse::error('No se encontró el lote', 404);
                    return;
                }

                $ids = $procedures->pluck('id')->all();
                $current = (int) $procedures->min('statu_id');

                if ($target >= $current) {
                    $error = ApiResponse::error('Solo se puede regresar a un estatus anterior al actual', 422);
                    return;
                }
                if ($target === 5 && $current < 6) {
                    $error = ApiResponse::error('El lote aún no está en transferencia', 422);
                    return;
                }

                // Si ya había transferencia (estatus 6 o 7) y se regresa, se borran sus datos
                if ($current >= 6 && Schema::hasTable('transfers')) {
                    DB::table('transfer_items')->whereIn('procedure_id', $ids)->delete();
                    DB::table('transfers')->where('departament_id', $deptId)->where('batch_date', $date)->delete();
                }

                // Regresar a revisado o antes reinicia las firmas: el lote se firma de nuevo
                if ($target <= 3) {
                    SignaturesProcedure::whereIn('procedure_id', $ids)->update(['signedBy' => false]);
                }

                $update = ['statu_id' => $target];
                if ($target <= 2) {
                    $update['reviewed_by'] = null; // se quita la revisión
                    $update['reviewed_at'] = null;
                }
                Procedure::whereIn('id', $ids)->update($update);

                $this->audit('revert', $deptId, $date, $current, $target, null, $request->reason);
            });

            if ($error) {
                return $error;
            }

            return ApiResponse::success(true, 'Estatus actualizado');
        } catch (Exception $e) {
            Log::error('StatusChange@revert : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /** POST /statuschange/signfor {startDate, departament_id, user_id, reason} — firma por un director pendiente. */
    public function signFor(Request $request)
    {
        try {
            if (!$this->canChangeStatus()) {
                return ApiResponse::error('No tiene permiso para cambiar el estatus', 403);
            }

            $v = Validator::make($request->all(), [
                'startDate' => 'required|date',
                'departament_id' => 'required|integer',
                'user_id' => 'required|integer',
                'reason' => 'required|string|min:5|max:1000',
            ]);
            if ($v->fails()) {
                return ApiResponse::validationError('Datos inválidos', $v->errors());
            }

            $date = Carbon::parse($request->startDate)->format('Y-m-d');
            $deptId = (int) $request->departament_id;
            $forUserId = (int) $request->user_id;

            $ids = Procedure::whereDate('created_at', $date)->where('departament_id', $deptId)->pluck('id');
            if ($ids->isEmpty()) {
                return ApiResponse::error('No se encontró el lote', 404);
            }

            $chain = LotSigners::forLot($deptId, $ids)->filter(fn($r) => !is_null($r->user_id))->values();
            $signer = $chain->firstWhere('user_id', $forUserId);
            if (!$signer) {
                return ApiResponse::error('Ese director no es firmante de este lote', 404);
            }

            // Mismo orden que la firma normal: antes deben haber firmado los de nivel inferior
            $lowerIds = $chain->where('level', '<', $signer->level)->pluck('user_id')->filter()->values();
            if ($lowerIds->isNotEmpty()) {
                $pendingLower = SignaturesProcedure::whereIn('procedure_id', $ids)
                    ->whereIn('user_id', $lowerIds)->where('signedBy', 0)->exists();
                if ($pendingLower) {
                    return ApiResponse::error('Aún faltan firmas de directores de nivel inferior', 409);
                }
            }

            $error = null;
            DB::transaction(function () use ($request, $ids, $date, $deptId, $forUserId, &$error) {
                $statuses = Procedure::whereIn('id', $ids)->lockForUpdate()->pluck('statu_id');
                if ((int) $statuses->min() !== 3 || (int) $statuses->max() !== 3) {
                    $error = ApiResponse::error('El lote debe estar en estatus revisado para firmar', 409);
                    return;
                }

                $n = SignaturesProcedure::whereIn('procedure_id', $ids)
                    ->where('user_id', $forUserId)->where('signedBy', 0)
                    ->update(['signedBy' => true]);

                if ($n === 0) {
                    $error = ApiResponse::error('Ese director no tiene firmas pendientes en este lote', 409);
                    return;
                }

                LotSigners::advanceIfAllSigned($ids);
                $this->audit('sign_for', $deptId, $date, 3, null, $forUserId, $request->reason);
            });

            if ($error) {
                return $error;
            }

            return ApiResponse::success(true, 'Firmado por el director seleccionado');
        } catch (Exception $e) {
            Log::error('StatusChange@signFor : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /**
     * GET /statuschange/history?startDate=&departament_id=
     * Historial de cambios: regresos de estatus, firmas por otro director y reasignaciones de firmante.
     * Sin filtros devuelve los 300 más recientes; con startDate + departament_id, solo los de ese lote.
     * Lo ve quien tenga "cambiar_estatus" o el rol administrativo (ver no es lo mismo que cambiar).
     */
    public function history(Request $request)
    {
        try {
            $isAdmin = strtolower(trim(Auth::user()->role)) === 'administrativo';
            if (!$isAdmin && !$this->canChangeStatus()) {
                return ApiResponse::error('No tiene permiso para ver el historial', 403);
            }

            $date = $request->filled('startDate') ? Carbon::parse($request->startDate)->format('Y-m-d') : null;
            $deptId = $request->filled('departament_id') ? (int) $request->departament_id : null;

            $statusNames = DB::table('status')->pluck('name', 'id');
            $rows = collect();

            if (Schema::hasTable('status_changes')) {
                $q = DB::table('status_changes as sc')
                    ->leftJoin('users as cu', 'cu.id', '=', 'sc.changed_by')
                    ->leftJoin('users as fu', 'fu.id', '=', 'sc.for_user_id')
                    ->leftJoin('departaments as d', 'd.id', '=', 'sc.departament_id')
                    ->select('sc.*', 'cu.fullName as changed_by_name', 'fu.fullName as for_user_name', 'd.name as departament');
                if ($deptId) {
                    $q->where('sc.departament_id', $deptId);
                }
                if ($date) {
                    $q->where('sc.batch_date', $date);
                }

                foreach ($q->orderByDesc('sc.id')->limit(300)->get() as $r) {
                    $isSys = str_starts_with((string) $r->action, 'sys_');
                    $rows->push([
                        'created_at' => $r->created_at,
                        'action' => $isSys ? 'system' : $r->action,
                        'departament' => $r->departament,
                        'batch_date' => $r->batch_date,
                        'detail' => $isSys ? 'Ajuste de Sistemas' : ($r->action === 'revert'
                            ? ucfirst($statusNames[$r->from_status] ?? $r->from_status) . ' → ' . ucfirst($statusNames[$r->to_status] ?? $r->to_status)
                            : 'Firmó por ' . ($r->for_user_name ?? ('usuario ' . $r->for_user_id))),
                        'reason' => $r->reason,
                        'changed_by' => $r->changed_by_name ?? ('usuario ' . $r->changed_by),
                    ]);
                }
            }

            if (Schema::hasTable('signature_reassignments')) {
                $q = DB::table('signature_reassignments as sr')
                    ->leftJoin('users as cu', 'cu.id', '=', 'sr.reassigned_by')
                    ->leftJoin('users as ou', 'ou.id', '=', 'sr.old_user_id')
                    ->leftJoin('users as nu', 'nu.id', '=', 'sr.new_user_id')
                    ->leftJoin('departaments as d', 'd.id', '=', 'sr.departament_id')
                    ->select('sr.*', 'cu.fullName as changed_by_name', 'ou.fullName as old_name', 'nu.fullName as new_name', 'd.name as departament');
                if ($deptId) {
                    $q->where('sr.departament_id', $deptId);
                }
                if ($date) {
                    $q->where('sr.batch_date', $date);
                }

                foreach ($q->orderByDesc('sr.id')->limit(300)->get() as $r) {
                    $rows->push([
                        'created_at' => $r->created_at,
                        'action' => 'reassign',
                        'departament' => $r->departament,
                        'batch_date' => $r->batch_date,
                        'detail' => ($r->old_name ?? ('usuario ' . $r->old_user_id)) . ' → ' . ($r->new_name ?? ('usuario ' . $r->new_user_id)),
                        'reason' => null,
                        'changed_by' => $r->changed_by_name ?? ('usuario ' . $r->reassigned_by),
                    ]);
                }
            }

            // Con un lote concreto: línea de tiempo completa (captura → concentrado) al inicio
            if ($date && $deptId) {
                $stages = $this->lotStages($date, $deptId);
                $manual = $rows->sortBy('created_at')->values();
                return ApiResponse::success($stages->concat($manual)->values(), null);
            }

            return ApiResponse::success($rows->sortByDesc('created_at')->take(300)->values(), null);
        } catch (Exception $e) {
            Log::error('StatusChange@history : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /** Etapas del lote en orden: captura, enviado, revisado, cada director, firmado, transferencia, concentrado. */
    private function lotStages(string $date, int $deptId)
    {
        $dept = DB::table('departaments')->where('id', $deptId)->value('name');
        $procs = DB::table('procedures as p')
            ->leftJoin('users as cu', 'cu.id', '=', 'p.user_id')
            ->leftJoin('users as ru', 'ru.id', '=', 'p.reviewed_by')
            ->where('p.departament_id', $deptId)
            ->whereDate('p.created_at', $date)
            ->select('p.id', 'p.statu_id', 'p.created_at', 'p.reviewed_at', 'p.reviewed_by', 'cu.fullName as capturista', 'ru.fullName as revisor')
            ->orderBy('p.id')
            ->get();

        $out = collect();
        if ($procs->isEmpty()) {
            return $out;
        }

        $lotStatus = (int) $procs->min('statu_id');
        $first = $procs->first();
        $push = function (string $label, bool $done, ?string $when, ?string $who, string $detail = '') use ($out, $dept, $date) {
            $out->push([
                'created_at' => $when,
                'action' => $done ? 'stage' : 'pending',
                'departament' => $dept,
                'batch_date' => $date,
                'detail' => $label . ($detail !== '' ? ' — ' . $detail : ''),
                'reason' => null,
                'changed_by' => $who ?? '',
            ]);
        };

        $push('CAPTURA', true, $first->created_at, $first->capturista);
        $push('ENVIADO', true, $first->created_at, $first->capturista);

        $reviewed = $procs->first(fn($r) => !is_null($r->reviewed_by));
        $push('REVISADO', $lotStatus >= 3 && $lotStatus != 4, $reviewed->reviewed_at ?? null, $reviewed->revisor ?? null);

        // Directores en orden de firma (nivel 0 = el más bajo)
        $signers = DB::table('signatures_procedure as sp')
            ->join('users as u', 'u.id', '=', 'sp.user_id')
            ->leftJoin('departaments as d', 'd.id', '=', 'sp.departament_id')
            ->whereIn('sp.procedure_id', $procs->pluck('id'))
            ->select('sp.user_id', 'u.fullName', 'd.name as dname', 'sp.level', 'sp.signedBy', 'sp.updated_at')
            ->orderBy('sp.level')
            ->get()
            ->groupBy('user_id');
        $lastSignAt = null;
        foreach ($signers->sortBy(fn($g) => $g->first()->level) as $g) {
            $f = $g->first();
            $signed = $g->every(fn($r) => (int) $r->signedBy === 1);
            $when = $signed ? $g->max('updated_at') : null;
            if ($signed && (!$lastSignAt || $when > $lastSignAt)) {
                $lastSignAt = $when;
            }
            $push('FIRMA', $signed, $when, $f->fullName, (string) ($f->dname ?? ''));
        }

        $push('FIRMADO', $lotStatus >= 5, $lotStatus >= 5 ? $lastSignAt : null, null);

        $t = DB::table('transfers as t')
            ->leftJoin('users as cu', 'cu.id', '=', 't.created_by')
            ->leftJoin('users as ku', 'ku.id', '=', 't.concentrated_by')
            ->where('t.departament_id', $deptId)->where('t.batch_date', $date)
            ->select('t.created_at', 't.finalized_at', 't.concentrated_at', 'cu.fullName as starter', 'ku.fullName as concentrator')
            ->first();

        $push('EN TRANSFERENCIA', $lotStatus >= 6, $t->created_at ?? null, $t->starter ?? null);
        $push('TRANSFERIDO', $lotStatus >= 7, $t->finalized_at ?? null, null);
        $push('CONCENTRADO', $lotStatus >= 8, $t->concentrated_at ?? null, $t->concentrator ?? null);

        return $out;
    }

    /** Solo el permiso explícito; ni el rol administrativo lo reemplaza. */
    private function canChangeStatus(): bool
    {
        return DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', Auth::user()->id)
            ->where('permissions.name', 'cambiar_estatus')
            ->exists();
    }

    private function audit(string $action, int $deptId, string $date, ?int $from, ?int $to, ?int $forUserId, string $reason): void
    {
        DB::table('status_changes')->insert([
            'departament_id' => $deptId,
            'batch_date' => $date,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'for_user_id' => $forUserId,
            'reason' => $reason,
            'changed_by' => Auth::user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
