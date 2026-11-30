<?php

namespace App\Http\Controllers;

use App\Models\ApiResponse;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class DirectorHistoryController extends Controller
{
    /** GET /director/history[?departament_id=] — periodos, el más reciente primero. */
    public function index(Request $request)
    {
        try {
            if (!Schema::hasTable('director_history')) return ApiResponse::success([], 'Sin historial');

            $rows = DB::table('director_history as h')
                ->join('departaments as d', 'd.id', 'h.departament_id')
                ->join('users as u', 'u.id', 'h.user_id')
                ->select('h.id', 'd.name as departament', 'u.fullName as director', 'h.started_at', 'h.ended_at')
                ->when($request->query('departament_id'), fn($q, $id) => $q->where('h.departament_id', (int) $id))
                ->orderByDesc('h.started_at')
                ->limit(500)
                ->get();

            return ApiResponse::success($rows, 'Historial de directores');
        } catch (Exception $e) {
            Log::error('DirectorHistory: ' . $e->getMessage());
            return ApiResponse::error('No se pudo cargar el historial de directores', 500);
        }
    }
}
