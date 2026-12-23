<?php

namespace App\Http\Controllers;

use App\Enums\TipoMovimientoPago;
use App\Models\Boleta;
use App\Models\BoletaPago;
use App\Models\MovimientosCaja;
use App\Models\SucursalConfig;
use App\Services\AbonitoService;
use App\Services\FechaVencimientoService;
use App\Services\RecargoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BoletaMovimientoPagoController extends Controller
{
    public function __construct(
        private readonly FechaVencimientoService $fechaService,
        private readonly RecargoService $recargoService,
    ) {}

    public function registrarPago(Request $request)
    {
        $request->validate([
            'boleta_id'      => 'required|exists:boletas,id',
            'pagos_ids'      => 'required|array|min:1',
            'pagos_ids.*'    => 'integer',
            'total_pagado'   => 'required|numeric|min:0',
            'total_recibido' => 'required|numeric|min:0',
            'interes'        => 'nullable|numeric|min:0',
            'recargos'       => 'nullable|numeric|min:0',
            'caja_id'        => 'nullable|integer',
            'denominaciones' => 'nullable',
        ]);

        return DB::transaction(function () use ($request) {
            try {
                $boleta = Boleta::with(['bloqueoActivo', 'reporteActivo'])
                    ->where('id', $request->boleta_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($boleta->tipo_prestamo !== 'pagos') {
                    return response()->json(['message' => 'Esta operación aplica únicamente a boletas en plan de pagos.'], 422);
                }

                if ($boleta->estatus !== 'PE') {
                    return response()->json(['message' => 'La boleta ya no está vigente (estatus: ' . $boleta->estatus . ').'], 422);
                }

                if ($boleta->bloqueoActivo) {
                    return response()->json(['message' => 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo], 422);
                }

                $pagosIds = array_values(array_unique($request->pagos_ids));

                // Bloquear y validar que todas las cuotas pertenezcan a la boleta y estén pendientes
                $cuotas = DB::table('calendario_pagos')
                    ->where('boleta_id', $boleta->id)
                    ->whereIn('id', $pagosIds)
                    ->where('estatus', 'PE')
                    ->lockForUpdate()
                    ->get();

                if ($cuotas->count() !== count($pagosIds)) {
                    return response()->json([
                        'message' => 'Una o más cuotas seleccionadas no pertenecen a esta boleta o ya fueron pagadas.',
                    ], 422);
                }

                $hoy = now();
                $numPagos = $cuotas->pluck('num_pago')->all();

                // Obtener desglose capital/comisión desde boleta_pagos
                $boletaPagos = BoletaPago::where('boleta_id', $boleta->id)
                    ->whereIn('num_pago', $numPagos)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('num_pago');

                $capitalTotal = '0.00';
                $interesTotal = '0.00';
                $recargosCalculados = '0.00';
                $maxDiasVencidos = 0;

                foreach ($cuotas as $cuota) {
                    $diasVenc = $this->fechaService->calcularDiasVencidos($cuota->fecha_vencimiento, $hoy);
                    if ($diasVenc > $maxDiasVencidos) {
                        $maxDiasVencidos = $diasVenc;
                    }

                    $recargoCuota = $this->recargoService->calcular($cuota->monto, $diasVenc);
                    $recargosCalculados = bcadd($recargosCalculados, number_format($recargoCuota, 2, '.', ''), 2);

                    $bp = $boletaPagos->get($cuota->num_pago);
                    if ($bp) {
                        $capitalTotal = bcadd($capitalTotal, number_format((float) $bp->importe, 2, '.', ''), 2);
                        $interesTotal = bcadd($interesTotal, number_format((float) $bp->comision, 2, '.', ''), 2);
                    } else {
                        $capitalTotal = bcadd($capitalTotal, number_format((float) $cuota->monto, 2, '.', ''), 2);
                    }
                }

                $recargosFinal = $request->has('recargos')
                    ? max(0, round((float) $request->recargos, 2))
                    : (float) $recargosCalculados;

                // Cargo de reporte de extravío en Plan Pagos (PN) si aplica y aún no fue pagado (SICAE2015)
                $costoReporte = 0.00;
                if ($boleta->reporteActivo && !$boleta->reporteActivo->pagado) {
                    $config = SucursalConfig::first();
                    $costoReporte = (float) ($config->costo_reporte_extravio ?? 0);
                }

                $subtotalCuotas = bcadd($capitalTotal, $interesTotal, 2);
                $totalCalculado = round((float) $subtotalCuotas + $recargosFinal + $costoReporte, 2);

                $aplicarAbonitos = (bool) $request->input('aplicar_abonitos', true);
                $abonitoService = app(AbonitoService::class);
                $abonitoAplicable = $aplicarAbonitos ? $abonitoService->calcularAplicable($boleta->id, $totalCalculado) : 0.00;
                $efectivoRequerido = round(max(0, $totalCalculado - $abonitoAplicable), 2);
                $totalRecibido = round((float) $request->total_recibido, 2);

                if ($totalRecibido < $efectivoRequerido) {
                    return response()->json([
                        'message' => "El monto recibido (\${$totalRecibido}) es menor al efectivo a pagar (\${$efectivoRequerido}).",
                    ], 422);
                }

                $cajaId = (int) ($request->caja_id ?? 1);
                $userId = Auth::id() ?? 1;

                // Actualizar calendario_pagos
                DB::table('calendario_pagos')
                    ->where('boleta_id', $boleta->id)
                    ->whereIn('id', $pagosIds)
                    ->update([
                        'estatus'    => 'PA',
                        'fecha_pago' => $hoy->format('Y-m-d'),
                        'updated_at' => $hoy,
                    ]);

                // Sincronizar boleta_pagos
                BoletaPago::where('boleta_id', $boleta->id)
                    ->whereIn('num_pago', $numPagos)
                    ->update([
                        'estatus'          => 'PA',
                        'fecha_pago'       => $hoy,
                        'user_id'          => $userId,
                        'caja_id'          => $cajaId,
                        'importe_recibido' => $totalRecibido,
                        'cambio'           => round($totalRecibido - $totalCalculado, 2),
                        'updated_at'       => $hoy,
                    ]);

                // Registrar entrada en MovimientosCaja (antes faltaba!)
                $denominaciones = $request->denominaciones;
                if (is_string($denominaciones)) {
                    $decoded = json_decode($denominaciones, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $denominaciones = $decoded;
                    }
                }

                $movimientoCaja = null;
                if ($efectivoRequerido > 0) {
                    $movimientoCaja = MovimientosCaja::create([
                        'caja_id'       => $cajaId,
                        'boleta_id'     => $boleta->id,
                        'user_id'       => $userId,
                        'tipo'          => 'ENTRADA',
                        'monto'         => $efectivoRequerido,
                        'denominacion'  => $denominaciones,
                        'observaciones' => 'Pago Cuota(s) #' . implode(',', $numPagos) . ' Plan Pagos - Boleta #' . $boleta->id
                            . ($abonitoAplicable > 0 ? " (Abonito aplicado: \${$abonitoAplicable})" : ''),
                    ]);
                }

                // Registrar pago contable con TipoMovimientoPago::PAGO_CUOTA y capital real
                $pagoId = DB::table('pagos')->insertGetId([
                    'boleta_id'           => $boleta->id,
                    'no_pago'             => max($numPagos),
                    'fecha'               => $hoy->format('Y-m-d'),
                    'tipo_movimiento'     => TipoMovimientoPago::PAGO_CUOTA->value,
                    'prestamo'            => $boleta->prestamo,
                    'capital'             => (float) $capitalTotal,
                    'interestotal'        => (float) $interesTotal,
                    'interescapitalizado' => (float) $interesTotal,
                    'ivaIC'               => 0.00,
                    'recargosNormal'      => $recargosFinal,
                    'recargoscorridos'    => 0,
                    'dias_vencidos'       => $maxDiasVencidos,
                    'importe'             => $totalCalculado,
                    'totalPagado'         => $efectivoRequerido,
                    'totalRecibido'       => $totalRecibido,
                    'tipoPrestamo'        => 'PG',
                    'user_id'             => $userId,
                    'caja_id'             => $cajaId,
                    'estatus'             => 'A',
                    'created_at'          => $hoy,
                    'updated_at'          => $hoy,
                ]);

                $abonitoAplicado = $abonitoService->aplicarAlPago($boleta->id, $pagoId, $totalCalculado, $aplicarAbonitos);

                if ($costoReporte > 0 && $boleta->reporteActivo) {
                    $boleta->reporteActivo->update(['pagado' => true]);
                }

                $pendientes = DB::table('calendario_pagos')
                    ->where('boleta_id', $boleta->id)
                    ->where('estatus', 'PE')
                    ->count();

                if ($pendientes === 0) {
                    $boleta->update(['estatus' => 'LI']);
                }

                return response()->json([
                    'status'             => 'success',
                    'message'            => 'Pago registrado correctamente',
                    'pago_id'            => $pagoId,
                    'movimiento_caja_id' => $movimientoCaja?->id,
                    'total_pagado'       => $totalCalculado,
                    'abonito_aplicado'   => $abonitoAplicado,
                    'efectivo_pagado'    => $efectivoRequerido,
                    'costo_reporte'      => $costoReporte,
                    'capital_pagado'     => (float) $capitalTotal,
                    'interes_pagado'     => (float) $interesTotal,
                    'recargos'           => $recargosFinal,
                    'es_liquidacion'     => ($pendientes === 0),
                ]);
            } catch (\Exception $e) {
                Log::error('Error registrando pago: ' . $e->getMessage());
                return response()->json(['message' => 'Error interno: ' . $e->getMessage()], 500);
            }
        });
    }

    /**
     * Consulta la boleta y su calendario de pagos con recargos calculados por cuota (SICAe2015).
     */
    public function consultaBoleta($id)
    {
        $boleta = Boleta::with(['cliente', 'partidas', 'categoria', 'bloqueoActivo', 'reporteActivo'])
            ->where('id', $id)
            ->where('tipo_prestamo', 'pagos')
            ->first();

        if (!$boleta) {
            return response()->json(['message' => 'Folio no encontrado en el sistema de pagos'], 404);
        }

        if ($boleta->estatus !== 'PE') {
            return response()->json(['message' => 'Folio no encontrado o ya liquidado'], 404);
        }

        $hoy = now()->startOfDay();
        $recargosTotales = 0.00;

        $calendario = DB::table('calendario_pagos')
            ->where('boleta_id', $id)
            ->orderBy('num_pago', 'asc')
            ->get()
            ->map(function ($pago) use ($hoy, &$recargosTotales) {
                $diasVencidos = $pago->estatus === 'PE'
                    ? $this->fechaService->calcularDiasVencidos($pago->fecha_vencimiento, $hoy)
                    : 0;
                $recargo = $diasVencidos > 0
                    ? $this->recargoService->calcular($pago->monto, $diasVencidos)
                    : 0.00;

                $pago->dias_vencidos = $diasVencidos;
                $pago->recargo = $recargo;
                $recargosTotales += $recargo;

                return $pago;
            });

        $interesAcumulado = (float) $boleta->comision;

        return response()->json([
            'boleta'     => $boleta,
            'calendario' => $calendario,
            'calculos'   => [
                'interes'          => round($interesAcumulado, 2),
                'recargos'         => round($recargosTotales, 2),
                'bonificacion'     => 0,
                'total'            => round(((float) $boleta->prestamo + $interesAcumulado + $recargosTotales), 2),
                'bloqueada'        => $boleta->bloqueoActivo !== null,
                'reporte_extravio' => $boleta->reporteActivo !== null,
            ],
        ]);
    }
}
