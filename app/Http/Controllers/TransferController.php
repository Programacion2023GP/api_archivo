<?php

namespace App\Http\Controllers;

use App\Models\ApiResponse;
use App\Models\Departament;
use App\Models\Procedure;
use App\Models\Transfer;
use App\Models\TransferItem;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Transferencia primaria (archivo de trámite -> archivo de concentración).
 *
 * Un "lote" es departamento + día de captura (igual que changeStatus / signatureByUser).
 * Flujo de estatus del lote: 5 firmado -> 6 en transferencia (start) -> 7 transferido (finish)
 * -> 8 concentrado (el responsable del archivo de concentración revisa y firma).
 */
class TransferController extends Controller
{
    private const STATUS_SIGNED = 5;
    private const STATUS_IN_TRANSFER = 6;
    private const STATUS_TRANSFERRED = 7;
    private const STATUS_CONCENTRATED = 8;

    // ─────────────────────────────────────────────────────────────────────
    // Endpoints
    // ─────────────────────────────────────────────────────────────────────

    /** GET /transfer/show/{date}/{departament_id} */
    public function show($date, $departament_id)
    {
        try {
            $date = Carbon::parse($date)->format('Y-m-d');

            if (!$this->canAccessDepartament((int) $departament_id)) {
                return ApiResponse::error('No tiene acceso a este departamento', 403);
            }

            return ApiResponse::success($this->payload($date, (int) $departament_id), 'Transferencia obtenida correctamente');
        } catch (Exception $e) {
            Log::error('Transfer@show : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /**
     * POST /transfer/concentrate {startDate, departament_id}
     * El responsable del archivo de concentración revisa el lote transferido y firma de recibido (8).
     * Solo el rol "Concentracion" puede hacerlo (ni el administrativo lo sustituye).
     */
    public function concentrate(Request $request)
    {
        try {
            if (!$this->isConcentration()) {
                return ApiResponse::error('Solo el responsable del archivo de concentración puede firmar esta revisión', 403);
            }
            if (!$request->filled('startDate') || !$request->filled('departament_id')) {
                return ApiResponse::error('Faltan datos del lote', 422);
            }

            $date = Carbon::parse($request->startDate)->format('Y-m-d');
            $deptId = (int) $request->departament_id;

            $error = null;
            DB::transaction(function () use ($date, $deptId, &$error) {
                $procedures = $this->lotQuery($date, $deptId)->lockForUpdate()->get(['id', 'statu_id']);
                if ($procedures->isEmpty()) {
                    $error = ApiResponse::error('No se encontraron trámites en el lote', 404);
                    return;
                }
                if ($procedures->contains(fn($p) => (int) $p->statu_id !== self::STATUS_TRANSFERRED)) {
                    $error = ApiResponse::error('El lote debe estar transferido para poder revisarlo', 409);
                    return;
                }

                $transfer = Transfer::where('departament_id', $deptId)->where('batch_date', $date)->lockForUpdate()->first();
                if (!$transfer) {
                    $error = ApiResponse::error('El lote no tiene transferencia', 409);
                    return;
                }
                if (!Auth::user()->signature) {
                    $error = ApiResponse::error('Primero registre su firma en su usuario', 422);
                    return;
                }

                $transfer->concentrated_by = Auth::user()->id;
                $transfer->concentrated_at = now();
                $transfer->save();

                Procedure::whereIn('id', $procedures->pluck('id'))->update(['statu_id' => self::STATUS_CONCENTRATED]);
            });

            if ($error) {
                return $error;
            }

            return ApiResponse::success($this->payload($date, $deptId), 'Lote recibido en el archivo de concentración');
        } catch (Exception $e) {
            Log::error('Transfer@concentrate : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /** POST /transfer/start  {startDate, departament_id} */
    public function start(Request $request)
    {
        try {
            if (!$this->canManage()) {
                return ApiResponse::error('No tiene permiso para gestionar transferencias', 403);
            }
            if (!$request->filled('startDate') || !$request->filled('departament_id')) {
                return ApiResponse::error('Faltan datos del lote', 422);
            }

            $date = Carbon::parse($request->startDate)->format('Y-m-d');
            $deptId = (int) $request->departament_id;

            if (!$this->canAccessDepartament($deptId)) {
                return ApiResponse::error('No tiene acceso a este departamento', 403);
            }

            $result = DB::transaction(function () use ($date, $deptId) {
                $procedures = $this->lotQuery($date, $deptId)->lockForUpdate()->get(['id', 'statu_id']);

                if ($procedures->isEmpty()) {
                    return ['error' => 'No se encontraron trámites en el lote', 'code' => 404];
                }
                if ($procedures->contains(fn($p) => (int) $p->statu_id !== self::STATUS_SIGNED)) {
                    return ['error' => 'El lote debe estar firmado por todos los directores para iniciar la transferencia', 'code' => 409];
                }
                if (Transfer::where('departament_id', $deptId)->where('batch_date', $date)->exists()) {
                    return ['error' => 'Este lote ya tiene una transferencia', 'code' => 409];
                }

                $transfer = Transfer::create([
                    'departament_id' => $deptId,
                    'batch_date' => $date,
                    'created_by' => Auth::user()->id,
                ]);

                foreach ($procedures as $procedure) {
                    TransferItem::create([
                        'transfer_id' => $transfer->id,
                        'procedure_id' => $procedure->id,
                    ]);
                }

                Procedure::whereIn('id', $procedures->pluck('id'))->update(['statu_id' => self::STATUS_IN_TRANSFER]);

                return ['ok' => true];
            });

            if (isset($result['error'])) {
                return ApiResponse::error($result['error'], $result['code']);
            }

            return ApiResponse::success($this->payload($date, $deptId), 'Transferencia iniciada');
        } catch (Exception $e) {
            Log::error('Transfer@start : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /** POST /transfer/save  (guarda el borrador mientras el lote está "en transferencia") */
    public function save(Request $request)
    {
        try {
            $check = $this->guardAndSave($request, false);
            if ($check['error'] ?? null) {
                return $check['error'];
            }

            return ApiResponse::success($this->payload($check['date'], $check['deptId']), 'Transferencia guardada');
        } catch (Exception $e) {
            Log::error('Transfer@save : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    /** POST /transfer/finish  (guarda, valida lo obligatorio y pasa el lote a "transferido") */
    public function finish(Request $request)
    {
        try {
            $check = $this->guardAndSave($request, true);
            if ($check['error'] ?? null) {
                return $check['error'];
            }

            return ApiResponse::success($this->payload($check['date'], $check['deptId']), 'Transferencia finalizada');
        } catch (Exception $e) {
            Log::error('Transfer@finish : ' . $e->getMessage());
            return ApiResponse::error('Ocurrió un error', 500);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Lógica compartida
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Valida permisos/estatus, guarda encabezado y renglones. Si $finish, además exige
     * los datos obligatorios y marca el lote como transferido (7).
     * Devuelve ['date'=>..., 'deptId'=>...] o ['error' => JsonResponse].
     */
    private function guardAndSave(Request $request, bool $finish): array
    {
        if (!$this->canManage()) {
            return ['error' => ApiResponse::error('No tiene permiso para gestionar transferencias', 403)];
        }

        $validator = Validator::make($request->all(), [
            'startDate' => 'required|date',
            'departament_id' => 'required|integer',
            'items' => 'nullable|array',
            'items.*.procedure_id' => 'required|integer',
            'items.*.battery' => 'nullable|string|max:255',
            'items.*.shelf' => 'nullable|string|max:255',
            'items.*.level' => 'nullable|string|max:255',
            'items.*.concentration_box' => 'nullable|string|max:255',
            'items.*.observations' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['error' => ApiResponse::validationError('Datos inválidos', $validator->errors())];
        }

        $date = Carbon::parse($request->startDate)->format('Y-m-d');
        $deptId = (int) $request->departament_id;

        if (!$this->canAccessDepartament($deptId)) {
            return ['error' => ApiResponse::error('No tiene acceso a este departamento', 403)];
        }

        $error = null;

        DB::transaction(function () use ($request, $date, $deptId, $finish, &$error) {
            $transfer = Transfer::where('departament_id', $deptId)->where('batch_date', $date)->lockForUpdate()->first();
            if (!$transfer) {
                $error = ApiResponse::error('Primero debe iniciar la transferencia', 409);
                return;
            }

            $procedures = $this->lotQuery($date, $deptId)->lockForUpdate()->get(['id', 'statu_id']);
            if ($procedures->contains(fn($p) => (int) $p->statu_id !== self::STATUS_IN_TRANSFER)) {
                $error = ApiResponse::error('La transferencia ya no se puede editar', 409);
                return;
            }

            $lotIds = $procedures->pluck('id')->all();
            foreach ((array) $request->input('items', []) as $row) {
                if (!in_array((int) $row['procedure_id'], $lotIds, true)) {
                    continue; // ignora renglones que no son del lote
                }
                TransferItem::where('transfer_id', $transfer->id)
                    ->where('procedure_id', $row['procedure_id'])
                    ->update([
                        'battery' => $row['battery'] ?? null,
                        'shelf' => $row['shelf'] ?? null,
                        'level' => $row['level'] ?? null,
                        'concentration_box' => $row['concentration_box'] ?? null,
                        'observations' => $row['observations'] ?? null,
                    ]);
            }

            if ($finish) {
                $missing = [];
                $withoutBox = TransferItem::where('transfer_id', $transfer->id)
                    ->where(function ($q) {
                        $q->whereNull('concentration_box')->orWhere('concentration_box', '');
                    })->count();
                if ($withoutBox > 0) {
                    $missing[] = "caja de concentración ({$withoutBox} expediente(s) sin caja)";
                }

                if ($missing) {
                    // Lo capturado hasta aquí queda guardado como borrador; solo no se finaliza.
                    $error = ApiResponse::error('Falta capturar: ' . implode(', ', $missing), 422);
                    return;
                }

                $transfer->finalized_at = now();
                $transfer->save();
                Procedure::whereIn('id', $lotIds)->update(['statu_id' => self::STATUS_TRANSFERRED]);
            }
        });

        return $error ? ['error' => $error] : ['date' => $date, 'deptId' => $deptId];
    }

    /** Datos completos del lote para la pantalla y el Excel de Transferencia. */
    /** Mismos firmantes que el inventario: elaboró, revisó y directores que firmaron. */
    private function signers(string $date, int $deptId, $transfer = null): array
    {
        $ids = Procedure::whereDate('created_at', $date)->where('departament_id', $deptId)->orderBy('id')->pluck('id');
        $first = Procedure::whereDate('created_at', $date)->where('departament_id', $deptId)->orderBy('id')->first();

        $pack = function ($userId) {
            if (!$userId) return ['name' => '', 'signature_b64' => ''];
            $u = DB::table('users')->where('id', $userId)->first();
            return [
                'name' => $u->fullName ?? '',
                'signature_b64' => $this->imageToBase64($u->signature ?? null) ?? '',
            ];
        };

        $autorizados = DB::table('signatures_procedure as sp')
            ->join('users as u', 'u.id', 'sp.user_id')
            ->whereIn('sp.procedure_id', $ids)
            ->where('sp.signedBy', 1)
            ->select('u.id', 'u.fullName', 'u.signature', DB::raw('MIN(sp.id) as first_id'))
            ->groupBy('u.id', 'u.fullName', 'u.signature')
            ->orderBy('first_id')
            ->get()
            ->map(fn($r) => [
                'name' => $r->fullName ?? '',
                'signature_b64' => $this->imageToBase64($r->signature) ?? '',
            ])->values();

        return [
            'elaboro' => $pack($first->user_id ?? null),
            'reviso' => $pack(Procedure::whereDate('created_at', $date)->where('departament_id', $deptId)->whereNotNull('reviewed_by')->orderBy('id')->value('reviewed_by')),
            'autorizados' => $autorizados,
            // Revisó (24): el responsable del archivo de concentración, cuando ya firmó
            'concentracion' => $pack($transfer->concentrated_by ?? null),
        ];
    }

    private function payload(string $date, int $deptId): array
    {
        $transfer = Transfer::where('departament_id', $deptId)->where('batch_date', $date)->first();

        $items = Procedure::select(
            'procedures.id as procedure_id',
            'procedures.boxes',
            'procedures.file_number',
            'procedures.archive_code',
            'procedures.description',
            'procedures.startDate',
            'procedures.endDate',
            'procedures.totalPages',
            'procedures.fisic',
            'procedures.electronic',
            'procedures.statu_id',
            'p.name as process',
            'ti.id as transfer_item_id',
            'ti.battery',
            'ti.shelf',
            'ti.level',
            'ti.concentration_box',
            'ti.observations'
        )
            ->leftJoin('proccess as p', 'p.id', 'procedures.process_id')
            ->leftJoin('transfer_items as ti', 'ti.procedure_id', 'procedures.id')
            ->whereDate('procedures.created_at', $date)
            ->where('procedures.departament_id', $deptId)
            ->orderBy('procedures.id')
            ->get();

        // Sección = departamento raíz; Serie = cadena completa (igual que detailsProcedure)
        $allDepartments = Departament::all()->keyBy('id');
        [, $namePaths, $rootNames] = (new ProcedureController())->buildPaths($allDepartments);
        $seccion = $rootNames[$deptId] ?? '';
        $childChain = $namePaths[$deptId] ?? null;
        $serie = $childChain ? ($seccion . ',' . $childChain) : $seccion;

        $signers = $this->signers($date, $deptId, $transfer);

        return [
            'status_id' => (int) ($items->min('statu_id') ?? 0),
            'signers' => $signers,
            'seccion' => $seccion,
            'serie' => $serie,
            'transfer' => $transfer,
            'items' => $items,
        ];
    }

    private function lotQuery(string $date, int $deptId)
    {
        return Procedure::whereDate('created_at', $date)->where('departament_id', $deptId);
    }

    /** Administrativo o con el permiso "transferencia_gestionar". */
    private function canManage(): bool
    {
        $user = Auth::user();
        if (strtolower(trim($user->role)) === 'administrativo') {
            return true;
        }

        return DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', $user->id)
            ->where('permissions.name', 'transferencia_gestionar')
            ->exists();
    }

    private function isConcentration(): bool
    {
        return strtolower(trim((string) Auth::user()?->role)) === 'concentracion';
    }

    /** Mismo alcance que ProcedureController@index: admin todo, director su subárbol, resto su depto. */
    private function canAccessDepartament(int $deptId): bool
    {
        $user = Auth::user();
        $role = strtolower(trim($user->role));

        if ($role === 'administrativo' || $role === 'concentracion') {
            return true;
        }
        if ($role === 'director') {
            $dept = Departament::with('childrenRecursive')->find($user->departament_id);
            if ($dept) {
                return in_array($deptId, $this->collectIds($dept), true);
            }
        }

        return (int) $user->departament_id === $deptId;
    }

    private function collectIds($department, array &$ids = []): array
    {
        $ids[] = $department->id;
        foreach ($department->childrenRecursive ?? [] as $child) {
            $this->collectIds($child, $ids);
        }

        return array_unique($ids);
    }
}
