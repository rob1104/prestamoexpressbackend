<?php

namespace App\Http\Middleware;

use App\Services\CierreService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replica exactamente las validaciones de SisCasaEmpeño0000.frm (Boton_Click):
 * 1. ValidaCierre(FechaSISTEMACierre) = "SI" -> no deben existir días atrasados sin cerrar.
 * 2. ValidaCierre(FechaSISTEMA) = "NO" -> si HOY ya fue cerrado, se bloquean nuevas operaciones.
 */
class CheckCierreDiario
{
    public function handle(Request $request, Closure $next): Response
    {
        $status = CierreService::checkStatus();

        if ($status['pendiente']) {
            return response()->json([
                'status' => 'error',
                'code' => 'CIERRE_PENDIENTE',
                'message' => "Debe cerrar {$status['dias_faltantes']} día(s) pendiente(s) antes de operar.",
            ], 403);
        }

        if (!empty($status['hoy_cerrado'])) {
            return response()->json([
                'status' => 'error',
                'code' => 'DIA_CERRADO',
                'message' => 'El corte diario de hoy ya fue realizado. El sistema no acepta más movimientos por hoy.',
            ], 403);
        }

        return $next($request);
    }
}
