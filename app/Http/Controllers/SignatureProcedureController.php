<?php

namespace App\Http\Controllers;

use App\Models\ApiResponse;
use App\Models\Departament;
use App\Models\Proccess;
use App\Models\Procedure;
use App\Models\ProceduresCreatedAt;
use App\Models\SignaturesProcedure;
use App\Models\SignedByProcedure;
use App\Models\Status;
use App\Support\LotSigners;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SignatureProcedureController extends Controller
{
    public function signatureByUser(Request $request)
    {
        try {
            // Siempre firma el Enlace autenticado (nunca el user_id que mande el cliente)
            $userId = Auth::user()->id;

            if (!$request->filled('startDate') || !$request->filled('departament_id')) {
                return ApiResponse::error('Faltan datos del trámite a firmar', 422);
            }

            // signatures_procedure.procedure_id apunta al trámite INDIVIDUAL (tabla procedures)
            $individualIds = Procedure::where('departament_id', $request->departament_id)
                ->whereRaw('DATE(created_at) = ?', [Carbon::parse($request->startDate)->format('Y-m-d')])
                ->pluck('id');

            if ($individualIds->isEmpty()) {
                return ApiResponse::error('No se encontraron trámites para firmar', 404);
            }

            // Solo se puede firmar un lote ya revisado (3): nada de enviado (2) ni rechazado (4)
            $statuses = Procedure::whereIn('id', $individualIds)->pluck('statu_id')->map(fn($v) => (int) $v);
            if ($statuses->min() < 3 || $statuses->contains(4)) {
                return ApiResponse::error('El lote debe estar revisado antes de firmarse', 409);
            }

            // Cadena de autorización: nivel 0 = director de más bajo rango, nivel más alto = el de más arriba
            // (los firmantes salen del propio lote; ver App\Support\LotSigners)
            $chain = LotSigners::forLot((int) $request->departament_id, $individualIds);
            $chain = $chain->filter(fn($row) => !is_null($row->user_id))->values();

            $currentSigner = $chain->firstWhere('user_id', $userId);

            if (!$currentSigner) {
                return ApiResponse::error('No tiene una firma pendiente para este trámite', 403);
            }

            // No puede firmar si algún director de nivel inferior aún no ha firmado
            $lowerLevelUserIds = $chain->where('level', '<', $currentSigner->level)
                ->pluck('user_id')
                ->filter()
                ->values();

            if ($lowerLevelUserIds->isNotEmpty()) {
                $pendingLowerLevel = SignaturesProcedure::whereIn('procedure_id', $individualIds)
                    ->whereIn('user_id', $lowerLevelUserIds)
                    ->where('signedBy', 0)
                    ->exists();

                if ($pendingLowerLevel) {
                    return ApiResponse::error('Aún faltan firmas de directores de nivel inferior', 409);
                }
            }

            $signatureUser = DB::transaction(function () use ($userId, $individualIds) {
                $updated = SignaturesProcedure::where('user_id', $userId)
                    ->where('signedBy', 0)
                    ->whereIn('procedure_id', $individualIds)
                    ->update(['signedBy' => true]);

                // Si ya firmaron todos los directores de la cadena, el lote pasa a "firmado" (5).
                // Solo avanza desde "revisado" (3); un lote rechazado o en captura no se toca.
                if ($updated > 0) {
                    LotSigners::advanceIfAllSigned($individualIds);
                }

                return $updated;
            });

            return ApiResponse::success($signatureUser, 'Firmado');
        } catch (Exception $e) {
            Log::error("signatureByUser : " . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }
    /** GET /signature/directors — directores activos, para elegir al nuevo firmante (solo administrativo). */
    public function directors()
    {
        try {
            if (strtolower(trim(Auth::user()->role)) !== 'administrativo') {
                return ApiResponse::error('Solo un administrativo puede consultar esto', 403);
            }

            $directors = DB::table('users')
                ->leftJoin('departaments', 'departaments.id', '=', 'users.departament_id')
                ->whereRaw('LOWER(users.role) = ?', ['director'])
                ->where('users.active', 1)
                ->orderBy('users.fullName')
                ->get(['users.id', 'users.fullName', 'departaments.name as departament']);

            return ApiResponse::success($directors, null);
        } catch (Exception $e) {
            Log::error('directors : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /**
     * POST /signature/reassign {startDate, departament_id, old_user_id, new_user_id}
     * Cambia al firmante que aún NO ha firmado en un lote (p. ej. el director se fue).
     * Solo administrativo. Las firmas ya hechas no se tocan. Queda registrado en signature_reassignments.
     */
    public function reassign(Request $request)
    {
        try {
            if (strtolower(trim(Auth::user()->role)) !== 'administrativo') {
                return ApiResponse::error('Solo un administrativo puede reasignar firmantes', 403);
            }

            $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
                'startDate' => 'required|date',
                'departament_id' => 'required|integer',
                'old_user_id' => 'required|integer',
                'new_user_id' => 'required|integer|different:old_user_id',
            ]);
            if ($v->fails()) {
                return ApiResponse::validationError('Datos inválidos', $v->errors());
            }

            $date = Carbon::parse($request->startDate)->format('Y-m-d');
            $ids = Procedure::where('departament_id', $request->departament_id)
                ->whereRaw('DATE(created_at) = ?', [$date])
                ->pluck('id');

            if ($ids->isEmpty()) {
                return ApiResponse::error('No se encontró el lote', 404);
            }

            $newUser = DB::table('users')->where('id', $request->new_user_id)->first();
            if (!$newUser || strtolower(trim($newUser->role)) !== 'director' || !$newUser->active) {
                return ApiResponse::error('El nuevo firmante debe ser un director activo', 422);
            }

            if (SignaturesProcedure::whereIn('procedure_id', $ids)->where('user_id', $request->new_user_id)->exists()) {
                return ApiResponse::error('Ese director ya forma parte de las firmas de este lote', 409);
            }

            $updated = DB::transaction(function () use ($request, $ids, $date) {
                $n = SignaturesProcedure::whereIn('procedure_id', $ids)
                    ->where('user_id', $request->old_user_id)
                    ->where(function ($q) {
                        $q->where('signedBy', 0)->orWhereNull('signedBy');
                    })
                    ->update(['user_id' => $request->new_user_id]);

                if ($n > 0) {
                    DB::table('signature_reassignments')->insert([
                        'departament_id' => $request->departament_id,
                        'batch_date' => $date,
                        'old_user_id' => $request->old_user_id,
                        'new_user_id' => $request->new_user_id,
                        'reassigned_by' => Auth::user()->id,
                        'rows_updated' => $n,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return $n;
            });

            if ($updated === 0) {
                return ApiResponse::error('Ese firmante no tiene firmas pendientes en este lote', 409);
            }

            return ApiResponse::success($updated, 'Firmante reasignado');
        } catch (Exception $e) {
            Log::error('reassign : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    public function listAutorized(Request $request)
    {
        try {
            // Resolver los trámites del grupo: por fecha+departamento (preferido)
            // o por procedure_id directo (compatibilidad)
            if ($request->filled('startDate') && $request->filled('departament_id')) {
                $individualIds = Procedure::where('departament_id', $request->departament_id)
                    ->whereRaw('DATE(created_at) = ?', [Carbon::parse($request->startDate)->format('Y-m-d')])
                    ->pluck('id');
            } else {
                $individualIds = collect([$request->procedure_id]);
            }

            $results = DB::table('signatures_procedure')
                ->select('signatures_procedure.*', 'u.fullName', 'u.signature')
                ->join('users as u', 'u.id', '=', 'signatures_procedure.user_id')
                ->whereIn('signatures_procedure.procedure_id', $individualIds)
                ->where('signedBy', 1)
                ->get();

            $results = $results->map(function ($item) {
                // Convertir la firma a base64
                $item->signature_b64 = $this->imageToBase64($item->signature);

                // Opcional: mantener la URL original si la necesitas

                return $item;
            });
            return ApiResponse::success($results, null);
        } catch (Exception $e) {
            Log::error("signatureByUser : " . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }
}
