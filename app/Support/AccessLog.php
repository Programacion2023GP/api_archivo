<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de accesos: inicios de sesión (correctos y fallidos) y cierres de sesión.
 * Nunca guarda contraseñas. Si la tabla no existe, no hace nada.
 */
class AccessLog
{
    public static function record(Request $request, string $event, ?int $userId = null, ?string $payroll = null, ?string $reason = null): void
    {
        try {
            if (!Schema::hasTable('access_logs')) return;

            DB::table('access_logs')->insert([
                'user_id' => $userId,
                'payroll' => $payroll !== null ? mb_substr($payroll, 0, 50) : null,
                'event' => $event,
                'reason' => $reason,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // La bitácora nunca debe impedir iniciar sesión
            Log::warning('AccessLog: ' . $e->getMessage());
        }
    }
}
