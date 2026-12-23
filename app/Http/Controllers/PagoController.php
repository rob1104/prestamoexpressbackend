<?php

namespace App\Http\Controllers;

use App\Enums\TipoMovimientoPago;
use App\Models\Boleta;
use App\Models\BoletaTradicional;
use App\Models\MovimientosCaja;
use App\Models\NotaCredito;
use App\Models\SucursalConfig;
use App\Services\AbonitoService;
use App\Services\FechaVencimientoService;
use App\Services\FinancialCalculatorService;
use App\Services\RecargoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PagoController extends Controller
{
    public function __construct(
        private readonly FinancialCalculatorService $calculator,
        private readonly FechaVencimientoService $fechaService,
        private readonly RecargoService $recargoService,
    ) {}

    public function registrarRefrendo(Request $request)
    {
        $request->validate([
            'boleta_id'      => 'required|exists:boletas,id',
            'importe_pago'   => 'nullable|numeric|min:0',
            'recargos'       => 'nullable|numeric|min:0',
            'dias_vencidos'  => 'nullable|integer|min:0',
            'total_pagado'   => 'required|numeric|min:0',
            'total_recibido' => 'required|numeric|min:0',
            'caja_id'        => 'nullable|integer',
            'denominaciones' => 'required',
        ]);

        return DB::transaction(function () use ($request) {
            $boleta = Boleta::with(['cliente', 'bloqueoActivo', 'reporteActivo'])
                ->where('id', $request->boleta_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($boleta->tipo_prestamo !== 'tradicional') {
                return response()->json(['message' => 'El refrendo aplica únicamente a boletas tradicionales.'], 422);
            }

            if ($boleta->estatus !== 'PE') {
                return response()->json(['message' => 'La boleta no está vigente para refrendo (estatus: ' . $boleta->estatus . ').'], 422);
            }

            if ($boleta->bloqueoActivo) {
                return response()->json(['message' => 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo], 422);
            }

            $tradicionalActual = BoletaTradicional::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$tradicionalActual) {
                return response()->json(['message' => 'No se encontró un periodo vigente para refrendar.'], 422);
            }

            $hoy = now();
            $config = SucursalConfig::first();
            $capital = (float) $tradicionalActual->capital;
            $interes = (float) $tradicionalActual->interes;
            $diasPlazo = (int) ($tradicionalActual->dias_reales ?: 30);

            $diasVencidos = $this->fechaService->calcularDiasVencidos($tradicionalActual->fecha_vencimiento, $hoy);
            $recargosCalculados = $this->recargoService->calcular($capital + $interes, $diasVencidos);
            $recargos = $request->has('recargos') ? max(0, round((float) $request->recargos, 2)) : $recargosCalculados;

            $bonificacionNC = $this->calculator->calcularBonificacionPagoFacil(
                $interes,
                $diasPlazo,
                $tradicionalActual->fecha_vencimiento,
                (bool) ($boleta->aceptar_pago_facil ?? true),
                $hoy
            );

            // Cargo de reporte de extravío si aplica y aún no ha sido pagado
            $costoReporte = 0.00;
            if ($boleta->reporteActivo && !$boleta->reporteActivo->pagado) {
                $costoReporte = (float) ($config->costo_reporte_extravio ?? 0);
            }

            $totalCalculado = round($interes + $recargos + $costoReporte - $bonificacionNC, 2);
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
            $denominaciones = $request->denominaciones;
            if (is_string($denominaciones)) {
                $decoded = json_decode($denominaciones, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $denominaciones = $decoded;
                }
            }

            if ($efectivoRequerido > 0) {
                MovimientosCaja::create([
                    'caja_id'       => $cajaId,
                    'boleta_id'     => $boleta->id,
                    'user_id'       => Auth::id(),
                    'tipo'          => 'ENTRADA',
                    'monto'         => $efectivoRequerido,
                    'denominacion'  => $denominaciones,
                    'observaciones' => 'Refrendo Préstamo Tradicional - Boleta #' . $boleta->id
                        . ($abonitoAplicable > 0 ? " (Abonito aplicado: \${$abonitoAplicable})" : ''),
                ]);
            }

            $pagoId = DB::table('pagos')->insertGetId([
                'boleta_id'           => $boleta->id,
                'no_pago'             => $tradicionalActual->refrendo,
                'fecha'               => $hoy->format('Y-m-d'),
                'tipo_movimiento'     => TipoMovimientoPago::REFRENDO->value,
                'prestamo'            => $capital,
                'capital'             => 0.00,
                'interestotal'        => $interes,
                'interescapitalizado' => $interes,
                'ivaIC'               => (float) $tradicionalActual->iva_interes,
                'recargosNormal'      => $recargos,
                'recargoscorridos'    => 0,
                'dias_vencidos'       => $diasVencidos,
                'importe'             => $totalCalculado,
                'user_id'             => Auth::id(),
                'totalPagado'         => $efectivoRequerido,
                'totalRecibido'       => $totalRecibido,
                'tipoPrestamo'        => 'TR',
                'caja_id'             => $cajaId,
                'estatus'             => 'A',
                'created_at'          => $hoy,
                'updated_at'          => $hoy,
            ]);

            $abonitoAplicado = $abonitoService->aplicarAlPago($boleta->id, $pagoId, $totalCalculado, $aplicarAbonitos);

            if ($bonificacionNC > 0) {
                NotaCredito::create([
                    'boleta_id'         => $boleta->id,
                    'tipo_prestamo'     => 'tradicional',
                    'cantidad'          => $bonificacionNC,
                    'cantidad_sugerida' => $bonificacionNC,
                    'estatus'           => 'aplicado',
                    'caja_id'           => $cajaId,
                    'user_id'           => Auth::id(),
                ]);
            }

            if ($costoReporte > 0 && $boleta->reporteActivo) {
                $boleta->reporteActivo->update(['pagado' => true]);
            }

            $tradicionalActual->update(['estatus' => 'RE']);

            $desglose = $this->calculator->desglosarComision($interes, $config);
            $nuevaFechaVenc = $this->fechaService->calcularFechaVencimientoTradicional($hoy, $diasPlazo);
            $nuevaFechaStr = $nuevaFechaVenc->format('Y-m-d');

            $trad = BoletaTradicional::create([
                'boleta_id'         => $boleta->id,
                'refrendo'          => $tradicionalActual->refrendo + 1,
                'fecha_vencimiento' => $nuevaFechaStr,
                'dias_reales'       => $diasPlazo,
                'capital'           => $capital,
                'interes'           => $interes,
                'almacenaje'        => $desglose['almacenaje'],
                'administracion'    => $desglose['administracion'],
                'custodia'          => $desglose['custodia'],
                'interesdividido'   => $desglose['interesdividido'],
                'iva_interes'       => $desglose['iva_interes'],
                'estatus'           => 'PE',
                'user_id'           => Auth::id(),
            ]);

            // Actualizar fecha de vencimiento en cabecera de boleta
            $boleta->update(['fecha_vencimiento' => $nuevaFechaStr]);

            $fecha1 = $this->fechaService->calcularFechaVencimientoTradicional($hoy, 15);
            $fecha2 = $this->fechaService->calcularFechaVencimientoTradicional($hoy, 21);
            $fecha3 = $nuevaFechaVenc;
            $meses = ['Jan' => 'ene', 'Feb' => 'feb', 'Mar' => 'mar', 'Apr' => 'abr', 'May' => 'may', 'Jun' => 'jun', 'Jul' => 'jul', 'Aug' => 'ago', 'Sep' => 'sep', 'Oct' => 'oct', 'Nov' => 'nov', 'Dec' => 'dic'];

            $pagoFacil = [
                [
                    'fecha' => $fecha1->format('d') . '-' . $meses[$fecha1->format('M')] . '-' . $fecha1->format('Y'),
                    'monto' => round($capital + ($interes * 0.50), 2),
                ],
                [
                    'fecha' => $fecha2->format('d') . '-' . $meses[$fecha2->format('M')] . '-' . $fecha2->format('Y'),
                    'monto' => round($capital + ($interes * 0.75), 2),
                ],
                [
                    'fecha' => $fecha3->format('d') . '-' . $meses[$fecha3->format('M')] . '-' . $fecha3->format('Y'),
                    'monto' => round($capital + $interes, 2),
                ],
            ];

            return response()->json([
                'status'      => 'success',
                'message'     => 'Refrendo procesado con éxito',
                'ticket_data' => [
                    'folio'             => $boleta->id,
                    'no_pago'           => $tradicionalActual->refrendo,
                    'fecha_vencimiento' => $nuevaFechaVenc->format('d-M-Y'),
                    'cliente_id'        => $boleta->cliente->id,
                    'cliente_nombre'    => trim($boleta->cliente->nombre . ' ' . $boleta->cliente->apellido_paterno . ' ' . $boleta->cliente->apellido_materno),
                    'total_pagado'      => $totalCalculado,
                    'abonito_aplicado'  => $abonitoAplicado,
                    'efectivo_pagado'   => $efectivoRequerido,
                    'recibido'          => $totalRecibido,
                    'cambio'            => round($totalRecibido - $efectivoRequerido, 2),
                    'dias'              => $trad->dias_reales,
                    'no_bolsa'          => $boleta->no_bolsa,
                    'pago_facil'        => $pagoFacil,
                    'bonificacion'      => $bonificacionNC,
                    'costo_reporte'     => $costoReporte,
                ],
            ]);
        });
    }
}
