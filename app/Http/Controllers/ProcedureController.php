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
use Illuminate\Support\Facades\Storage;

class ProcedureController extends Controller
{
    public function getAuthorizationChain($departament_id)
    {
        try {
            // Llamar al stored procedure
            $results = DB::select('CALL sp_authorization_chain(?)', [$departament_id]);

            // Ver los resultados

            return ApiResponse::success($results, "Registros procesados correctamente");
        } catch (Exception $e) {
            return ApiResponse::error('error', 500);
        }
    }
    public function index()
    {
        try {
            $status = Status::where('active', 1)->get();
            $procedures = ProceduresCreatedAt::query();

            $userRole = strtolower(trim(Auth::user()->role));

            // Filtros por rol (sin cambios)
            // Permiso "ver_todos_tramites": ve los lotes de todos los departamentos
            $verTodos = DB::table('user_permissions')
                ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
                ->where('user_permissions.user_id', Auth::user()->id)
                ->where('permissions.name', 'ver_todos_tramites')
                ->exists();

            if ($verTodos || $userRole == 'administrativo' || $userRole == 'concentracion'  || $userRole == 'sistemas') {
                // administrador, responsable de concentración y quien tenga el permiso ven todos (concentración se filtra más abajo)
            } else if ($userRole == 'director') {
                $directorDept = Departament::with('childrenRecursive')
                    ->find(Auth::user()->departament_id);
                if ($directorDept) {
                    $departmentIds = $this->getAllDepartmentIds($directorDept);
                    $procedures = $procedures->whereIn('departament_id', $departmentIds);
                } else {
                    $procedures = $procedures->where('departament_id', Auth::user()->departament_id);
                }
            } else {
                $procedures = $procedures->where('user_id', Auth::user()->id)
                    ->where('departament_id', Auth::user()->departament_id);
            }

            $procedures = $procedures->orderByDesc('order_date')->get();

            // Para cada procedimiento, construir la cadena completa
            $procedures->each(function ($procedure) use ($status) {
                // 1. (los firmantes requeridos se leen del propio lote, más abajo)

                // 2. Obtener firmas ya realizadas de TODOS los trámites del grupo
                //    (signatures_procedure usa el id de cada trámite individual,
                //     mientras que el índice del listado es el id del grupo procedures_created_at)
                $individualIds = Procedure::where('departament_id', $procedure->departament_id)
                    ->whereRaw('DATE(created_at) = ?', [Carbon::parse($procedure->order_date)->format('Y-m-d')])
                    ->pluck('id');

                // Firmantes requeridos = los guardados en el lote al capturarlo (no la cadena vigente)
                $requiredSigners = LotSigners::forLot((int) $procedure->departament_id, $individualIds)
                    ->map(fn($s) => (array) $s)
                    ->values()
                    ->all();

                $signed = SignaturesProcedure::whereIn('procedure_id', $individualIds)
                    ->where('signedBy', 1)
                    ->get()
                    ->keyBy('user_id'); // índice por user_id

                // La vista muestra el nombre del último firmante; cuando el lote ya está
                // firmado/en transferencia/transferido (5, 6, 7, 8) se muestra el estatus real.
                $lotStatusId = (int) Procedure::whereIn('id', $individualIds)->min('statu_id');
                $procedure->lot_status_id = $lotStatusId;
                if ($lotStatusId >= 5) {
                    $procedure->status = $status->firstWhere('id', $lotStatusId)->name ?? $procedure->status;
                }

                // 3. Construir la cadena combinada
                $chain = [];

                // Estados base (solicitud, revisión, etc.) – opcional, puedes mantenerlos
                $statusUpTo3 = $status->where('id', '<=', 3)
                    ->map(function ($item) use ($procedure) {
                        return [
                            'procedure_id' => 0,
                            'name' => strtoupper($item->name),
                            'active' => $item->active ?? 0,
                            'status' => $procedure->statu_id > $item->id ? 'completado' : 'pendiente',
                            'position' => $item->id,
                            'type' => 'base'
                        ];
                    })->values();
                $chain = array_merge($chain, $statusUpTo3->toArray());

                // 4. Agregar cada firmante requerido con su estado real
                foreach ($requiredSigners as $signer) {
                    $alreadySigned = $signed->has($signer['user_id']);
                    $chain[] = [
                        'procedure_id' => $procedure->id,
                        'user_id' => $signer['user_id'],
                        'name' => $signer['name'],
                        'group' => $signer['group'],
                        'level' => $signer['level'],
                        'status' => $alreadySigned ? 'completado' : 'pendiente',
                        'signedBy' => $alreadySigned,
                        'signed_at' => $alreadySigned ? $signed[$signer['user_id']]->updated_at : null,
                        'type' => 'signature'
                    ];
                }

                // 5. Pasos posteriores a las firmas: firmado -> en transferencia -> transferido
                foreach ($status->whereIn('id', [5, 6, 7, 8])->sortBy('id') as $item) {
                    $chain[] = [
                        'procedure_id' => 0,
                        'name' => strtoupper($item->name),
                        'active' => $item->active ?? 0,
                        // el último paso (8) queda completado al llegar a él
                        'status' => ($lotStatusId > $item->id || ((int) $item->id === 8 && $lotStatusId >= 8)) ? 'completado' : 'pendiente',
                        'position' => $item->id,
                        'type' => 'base'
                    ];
                }

                $procedure->authorization_chain = $chain;
            });

            // El responsable de concentración solo ve lotes ya transferidos (7) o recibidos (8)
            if ($userRole == 'concentracion') {
                $procedures = $procedures->filter(fn($p) => ($p->lot_status_id ?? 0) >= 7)->values();
            }

            return ApiResponse::success($procedures, 'Procesos obtenidos correctamente');
        } catch (Exception $e) {
            return ApiResponse::error('Ocurrió un error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Ejecuta el procedimiento almacenado sp_authorization_chain
     * y devuelve los firmantes requeridos (directores según jerarquía del árbol)
     */
    private function getRequiredSigners($departament_id)
    {
        $results = DB::select('CALL sp_authorization_chain(?)', [$departament_id]);
        // Limpiar la conexión porque CALL puede dejar resultados pendientes (MySQL)
        DB::disconnect(); // o DB::connection()->getPdo()->nextRowset();
        return collect($results)->map(function ($row) {
            return [
                'user_id' => $row->user_id,
                'name' => $row->name,
                'group' => $row->group,
                'level' => $row->level,
                'department_id' => $row->department_id
            ];
        })->filter(function ($signer) {
            // Solo los que tienen user_id válido (los grupos sin director tienen null)
            return !is_null($signer['user_id']);
        })->values()->toArray();
    }
    /**
     * Obtiene recursivamente todos los IDs de departamentos incluyendo hijos
     */
    private function getAllDepartmentIds($department, &$ids = [])
    {
        // Agregar el ID del departamento actual
        $ids[] = $department->id;

        // Recorrer los hijos recursivamente
        if ($department->childrenRecursive) {
            foreach ($department->childrenRecursive as $child) {
                $this->getAllDepartmentIds($child, $ids);
            }
        }

        return array_unique($ids); // Eliminar duplicados por si acaso
    }


    public function createOrUpdate(Request $request)
    {
        try {
            $items     = $request->all();
            $procedures = [];
            $processes  = Proccess::select('id', 'departament_id')->get();

            // Pre-cargar departamentos y construir paths UNA sola vez
            $allDepartments = Departament::all()->keyBy('id');
            [$paths, $namePaths, $rootNames, $rootCodes] = $this->buildPaths($allDepartments);

            // Contador de consecutivos por dept+year para este batch
            $consecutiveByYearDept = [];

            foreach ($items as $item) {
                $process       = $processes->firstWhere('id', $item['process_id']);
                $departamentId = $process ? $process->departament_id : Auth::user()->departament_id;
                $chain         = DB::select('CALL sp_authorization_chain(?)', [$departamentId]);
                $year          = $item['year'] ?? null;

                $data = [
                    'year'                      => $year,
                    'boxes'                     => $item['boxes']                     ?? null,
                    'process_id'                => $item['process_id']                ?? null,
                    'user_id'                   => Auth::user()->id,
                    'departament_id'            => $departamentId,
                    'description'               => $item['description']               ?? null,
                    'fisic'                     => $item['fisic']                     ?? false,
                    'electronic'                => $item['electronic']                ?? false,
                    'startDate'                 => $item['startDate']                 ?? null,
                    'endDate'                   => $item['endDate']                   ?? null,
                    'totalPages'                => $item['totalPages']                ?? null,
                    'administrative_value'      => $item['administrative_value']      ?? false,
                    'accounting_fiscal_value'   => $item['accounting_fiscal_value']   ?? false,
                    'legal_value'               => $item['legal_value']              ?? false,
                    'retention_period_current'  => $item['retention_period_current']  ?? false,
                    'retention_period_archive'  => $item['retention_period_archive']  ?? false,
                    'location_building'         => $item['location_building']         ?? null,
                    'location_furniture'        => $item['location_furniture']        ?? null,
                    'location_position'         => $item['location_position']         ?? null,
                    'observation'               => $item['observation']               ?? null,
                    'errorDescriptionField'     => $item['errorDescriptionField']     ?? null,
                    'error'                     => !empty($item['error'])             ?? false,
                    'statu_id'                  => !empty($item['errorDescriptionField']) ? 4 : ($item['statu_id'] ?? 2),
                    'errorFieldsKey'            => $item['errorFieldsKey']            ?? null,
                ];

                // Al marcar como revisado (3) queda registrado quién lo revisó
                if ((int) $data['statu_id'] === 3) {
                    $canReview = DB::table('user_permissions')
                        ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
                        ->where('user_permissions.user_id', Auth::user()->id)
                        ->where('permissions.name', 'revisar')
                        ->exists();
                    if (!$canReview) {
                        return ApiResponse::error('No tiene permiso para revisar trámites', 403);
                    }
                    $data['reviewed_by'] = Auth::user()->id;
                    $data['reviewed_at'] = now();
                }

                if (isset($item['id']) && !empty($item['id'])) {
                    $procedure = Procedure::find($item['id']);
                    if ($procedure) {
                        // Bloquear ediciones sobre trámites ya revisados (rechazados sí se pueden corregir)
                        if (in_array((int) $procedure->statu_id, [3, 5, 6, 7, 8], true)) {
                            continue;
                        }
                        unset($data['user_id']);
                        $procedure->update($data);
                        $procedures[] = $procedure;
                        continue; // En update no recalculamos consecutivo
                    }
                }

                // ── Consecutivo al momento de crear ──────────────────────────
                // El consecutivo se agrupa por LOTE DIARIO (dept+año+día), no por registro individual:
                // todos los trámites capturados el mismo día para el mismo departamento comparten
                // el mismo número, y el número solo avanza cuando cambia el día.
                $key = "{$departamentId}_{$year}";

                if (!isset($consecutiveByYearDept[$key])) {
                    $today = Carbon::now()->format('Y-m-d');

                    // Días distintos ya registrados este año para el departamento, sin contar hoy
                    $previousDays = (int) Procedure::where('departament_id', $departamentId)
                        ->where('year', $year)
                        ->whereDate('created_at', '<', $today)
                        ->selectRaw('COUNT(DISTINCT DATE(created_at)) as total')
                        ->value('total');

                    $consecutiveByYearDept[$key] = $previousDays + 1;
                }

                $consecutive = str_pad($consecutiveByYearDept[$key], 3, '0', STR_PAD_LEFT);

                // Calcular y guardar directamente en el registro
                $classificationCode         = optional($process)->classification_code;
                $data['file_number']        = ($paths[$departamentId] ?? '') . '-' . $consecutive;
                $data['archive_code']       = ($rootCodes[$departamentId] ?? '')
                    . '-' . $classificationCode
                    . '/' . ($paths[$departamentId] ?? '')
                    . '-' . $consecutive
                    . '/' . $year;

                $procedure    = Procedure::create($data);
                $procedures[] = $procedure;

                foreach ($chain as $chainItem) {
                    if (is_null($chainItem->user_id)) {
                        continue; // departamento de la cadena sin director: no hay quién firme
                    }
                    $signatureData = [
                        'procedure_id' => $procedure->id,
                        'user_id'      => $chainItem->user_id,
                    ];
                    // La foto del firmante (departamento y orden) solo si ya existe la migración
                    if (LotSigners::frozenColumnsExist()) {
                        $signatureData['departament_id'] = $chainItem->department_id;
                        $signatureData['level'] = $chainItem->level;
                    }
                    SignaturesProcedure::create($signatureData);
                }
            }

            return ApiResponse::success($procedures, "Registros procesados correctamente");
        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }


    public function buildPaths($allDepartments): array
    {
        $paths      = [];
        $namePaths  = [];
        $rootNames  = [];
        $rootCodes  = []; // ← classification_code del padre raíz

        foreach ($allDepartments as $department) {
            if (is_null($department->departament_id)) {
                $paths[$department->id]     = $department->abbreviation;
                $namePaths[$department->id] = null;
                $rootNames[$department->id] = $department->name;
                $rootCodes[$department->id] = $department->classification_code; // ← él mismo es raíz
            } else {
                $paths[$department->id]     = $this->buildPathWithCache($department, $allDepartments, $paths);
                $namePaths[$department->id] = $this->buildNamePathWithCache($department, $allDepartments, $namePaths);
                $rootNames[$department->id] = $this->findRootName($department, $allDepartments);
                $rootCodes[$department->id] = $this->findRootCode($department, $allDepartments); // ← busca su raíz
            }
        }

        return [$paths, $namePaths, $rootNames, $rootCodes];
    }

    private function findRootCode($department, $allDepartments): string
    {
        $current = $department;

        while (!is_null($current->departament_id)) {
            $current = $allDepartments[$current->departament_id] ?? null;
            if ($current === null) break;
        }

        return $current?->classification_code ?? '';
    }

    private function findRootName($department, $allDepartments): string
    {
        $current = $department;

        while (!is_null($current->departament_id)) {
            $current = $allDepartments[$current->departament_id] ?? null;
            if ($current === null) break;
        }

        return $current?->name ?? '';
    }

    private function buildPathWithCache($department, $allDepartments, &$paths)
    {
        if (isset($paths[$department->id])) {
            return $paths[$department->id];
        }

        if (is_null($department->departament_id)) {
            $paths[$department->id] = $department->abbreviation;
            return $department->abbreviation;
        }

        $chain   = [];
        $current = $department;

        while ($current !== null) {
            if (isset($paths[$current->id])) {
                $base   = $paths[$current->id];
                $suffix = array_map(fn($d) => $d->abbreviation, array_reverse($chain));
                $path   = $suffix ? $base . '-' . implode('-', $suffix) : $base;

                $paths[$department->id] = $path;
                return $path;
            }

            $chain[]  = $current;
            $parentId = $current->departament_id;
            $current  = $parentId ? ($allDepartments[$parentId] ?? null) : null;
        }

        $root        = end($chain);
        $withoutRoot = array_slice($chain, 0, count($chain) - 1);
        $abbreviations = array_merge(
            [$root->abbreviation],
            array_map(fn($d) => $d->abbreviation, $withoutRoot)
        );

        $fullPath               = implode('-', $abbreviations);
        $paths[$department->id] = $fullPath;
        return $fullPath;
    }

    private function buildNamePathWithCache($department, $allDepartments, &$namePaths)
    {
        if (array_key_exists($department->id, $namePaths)) {
            return $namePaths[$department->id];
        }

        if (is_null($department->departament_id)) {
            $namePaths[$department->id] = null;
            return null;
        }

        $chain   = [];
        $current = $department;

        while ($current !== null) {
            if (array_key_exists($current->id, $namePaths)) {
                $base   = $namePaths[$current->id];
                $suffix = array_map(fn($d) => $d->name, array_reverse($chain));
                $path   = $base
                    ? $base . ',' . implode(',', $suffix)
                    : implode(',', $suffix);

                $namePaths[$department->id] = $path;
                return $path;
            }

            $chain[]  = $current;
            $parentId = $current->departament_id;
            $current  = $parentId ? ($allDepartments[$parentId] ?? null) : null;
        }

        $root        = end($chain);
        $withoutRoot = array_slice($chain, 0, count($chain) - 1);
        $names       = array_map(fn($d) => $d->name, $withoutRoot);

        $fullPath                   = implode(',', $names);
        $namePaths[$department->id] = $fullPath;
        return $fullPath;
    }

    public function detailsProcedure($created_at, $departament_id = 0)
    {
        try {
            $user = Auth::user();
            $date = date('Y-m-d', strtotime($created_at));

            $query = Procedure::select(
                'procedures.*',
                'p.name as process',
                's.name as status',
                'u.signature as signature',
                'p.classification_code',
                'u.fullName as user_created',
                'r.fullName as reviewed_user',
                'r.signature as reviewed_signature'
            )
                ->leftJoin('proccess as p', 'p.id', 'procedures.process_id')
                ->leftJoin('status as s',   's.id', 'procedures.statu_id')
                ->leftJoin('users as u',    'u.id', 'procedures.user_id')
                ->leftJoin('users as r',    'r.id', 'procedures.reviewed_by')
                ->whereDate('procedures.created_at', $date)
                ->orderBy('procedures.id');

            $deptFilter = in_array(strtolower($user->role), ['administrativo', 'director', 'concentracion'])
                ? $departament_id
                : $user->departament_id;

            $query->where('procedures.departament_id', $deptFilter);

            $allProcedures = $query->get();

            // ── Cache de firmas: convierte cada path UNA sola vez ────────────
            $signatureCache = [];

            $toBase64Cached = function (?string $path) use (&$signatureCache): ?string {

                    $signatureCache[$path] = $this->imageToBase64($path);

                return $signatureCache[$path];
            };

            // ── SECCIÓN (departamento raíz, el "papá" hasta arriba del árbol) ──
            // y SERIE (cadena completa papá,hijo,hijo... hasta el departamento del trámite)
            $allDepartments = Departament::all()->keyBy('id');
            [, $namePaths, $rootNames] = $this->buildPaths($allDepartments);

            $seccion = $rootNames[$deptFilter] ?? '';
            $childChain = $namePaths[$deptFilter] ?? null; // papá excluido, hijo,hijo,...
            $serie = $childChain ? ($seccion . ',' . $childChain) : $seccion;

            $allProcedures = $allProcedures->map(function ($item) use ($toBase64Cached, $seccion, $serie) {
                $item->fileNumber  = $item->file_number;
                $item->archiveCode = $item->archive_code;
                $item->seccion     = $seccion;
                $item->serie       = $serie;

                // Firma: una conversión por path único
                $item->signature_b64          = $toBase64Cached($item->signature);
                $item->reviewed_signature_b64 = $toBase64Cached($item->reviewed_signature);

                return $item;
            });

            return ApiResponse::success($allProcedures, 'Procesos obtenidos correctamente');
        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
    public function changeStatus(Request $request)
    {
        try {
            // Revisar (3) y rechazar (4) son parte del paso de revisión:
            // solo quien tiene el permiso "revisar" (o un administrativo) puede hacerlo.
            // Firmado (5), en transferencia (6) y transferido (7) los asigna solo el sistema
            if ((int) $request->status >= 5) {
                return ApiResponse::error('Ese estatus no se puede asignar manualmente', 422);
            }

            if (in_array((int) $request->status, [3, 4], true)) {
                $hasReviewPermission = DB::table('user_permissions')
                    ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
                    ->where('user_permissions.user_id', Auth::user()->id)
                    ->where('permissions.name', 'revisar')
                    ->exists();

                // Revisar depende solo del permiso "revisar" (el rol administrativo ya no lo da por sí solo)
                if (!$hasReviewPermission) {
                    return ApiResponse::error('No tiene permiso para revisar trámites', 403);
                }
            }

            $updateData = [
                'statu_id' => $request->status
            ];

            if ($request->status == 3) {
                $updateData['reviewed_by'] = Auth::user()->id;
                $updateData['reviewed_at'] = now();
            }

            $procedure = Procedure::whereRaw('DATE(created_at) = ?', [
                Carbon::parse($request->startDate)->format('Y-m-d')
            ])
                ->where('departament_id', $request->departament_id)
                ->update($updateData);

            // Si el lote no tiene firmas que esperar (departamento sin directores en su cadena),
            // al quedar revisado (3) pasa directo a firmado (5) para poder continuar a Transferencia.
            if ((int) $request->status === 3) {
                $lotIds = Procedure::whereRaw('DATE(created_at) = ?', [
                    Carbon::parse($request->startDate)->format('Y-m-d')
                ])->where('departament_id', $request->departament_id)->pluck('id');

                if ($lotIds->isNotEmpty() && !SignaturesProcedure::whereIn('procedure_id', $lotIds)->exists()) {
                    Procedure::whereIn('id', $lotIds)->update(['statu_id' => 5]);
                }
            }

            return ApiResponse::success($procedure, 'Procesos actualizados correctamente');
        } catch (Exception $e) {
            return ApiResponse::error('ocurrio un error', 500);
        }
    }
}
