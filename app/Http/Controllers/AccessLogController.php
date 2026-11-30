<?php

namespace App\Http\Controllers;

use App\Models\ApiResponse;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AccessLogController extends Controller
{
    /** Solo administrativo o quien tenga el permiso "sistemas". */
    private function canView(): bool
    {
        $user = Auth::user();
        if (!$user) return false;
        if (in_array(strtolower((string) $user->role), ['administrativo', 'sistemas'], true)) return true;

        return DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', $user->id)
            ->where('permissions.name', 'sistemas')
            ->exists();
    }

    /** GET /accesslog?limit=500 — accesos más recientes primero. */
    public function index(Request $request)
    {
        try {
            if (!$this->canView()) return ApiResponse::error('No tiene permiso para ver la bitácora de accesos', 403);
            if (!Schema::hasTable('access_logs')) return ApiResponse::success([], 'Sin bitácora');

            $limit = min(max((int) $request->query('limit', 500), 1), 2000);

            $rows = DB::table('access_logs as a')
                ->leftJoin('users as u', 'u.id', 'a.user_id')
                ->select('a.id', 'a.event', 'a.reason', 'a.payroll', 'a.ip_address', 'a.user_agent', 'a.created_at', 'u.fullName as user')
                ->orderByDesc('a.id')
                ->limit($limit)
                ->get();

            return ApiResponse::success($rows, 'Bitácora de accesos');
        } catch (Exception $e) {
            Log::error('AccessLog index: ' . $e->getMessage());
            return ApiResponse::error('No se pudo cargar la bitácora de accesos', 500);
        }
    }
}
