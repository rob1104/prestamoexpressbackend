<?php

namespace App\Http\Controllers;

use App\Enums\TipoMovimientoPago;
use App\Models\BoletaPago;
use App\Models\MovimientosCaja;
use App\Models\Pago;
use App\Models\SucursalConfig;
use App\Services\FinancialCalculatorService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Corte de Sábado (Salida semanal de Almacenaje y Recargos).
 * Replicando la lógica de semana Domingo → Sábado de SICAE2015 (cierre.txt L.2231–2246):
 *   Weekday 1 (Domingo) -> inicio = fecha
 *   Weekday 7 (Sábado)  -> inicio = fecha - 6 días
 */
class CorteSabadoController extends Controller
{
    public function __construct(private readonly FinancialCalculatorService $calculator)
    {
    }

    public function preview(Request $request)
    {
        $fecha = $request->input('fecha', now()->toDateString());
        $cajaId = (int) $request->input('caja_id', 1);

        return response()->json([
            'status' => 'success',
            'data' => $this->calcularSemana($fecha, $cajaId),
        ]);
    }

    public function ejecutar(Request $request)
    {
        $validated = $request->validate([
            'fecha' => 'nullable|date',
            'caja_id' => 'nullable|integer',
            'separar_movimientos' => 'nullable|boolean',
            'observaciones' => 'nullable|string|max:180',
        ]);

        $fecha = $validated['fecha'] ?? now()->toDateString();
        $cajaId = (int) ($validated['caja_id'] ?? 1);
        $separar = (bool) ($validated['separar_movimientos'] ?? false);
        $obsExtra = trim((string) ($validated['observaciones'] ?? ''));

        $resultado = DB::transaction(function () use ($fecha, $cajaId, $separar, $obsExtra) {
            $datos = $this->calcularSemana($fecha, $cajaId);

            if ($datos['ya_ejecutado']) {
                throw ValidationException::withMessages([
                    'fecha' => "El Corte de Sábado de la semana {$datos['fecha_inicio']} al {$datos['fecha_fin']} ya fue ejecutado.",
                ]);
            }

            if ($datos['total_salida'] <= 0) {
                throw ValidationException::withMessages([
                    'total' => 'No hay almacenaje ni recargos acumulados para dar salida en esta semana.',
                ]);
            }

            $userId = Auth::id() ?? 1;
            $refBase = "SAB-{$datos['fecha_fin']}";
            $sufijo = $obsExtra ? " - {$obsExtra}" : '';
            $movimientos = [];

            if ($separar) {
                if ($datos['total_almacenaje'] > 0) {
                    $movimientos[] = MovimientosCaja::create([
                        'caja_id' => $cajaId,
                        'user_id' => $userId,
                        'tipo' => 'SALIDA',
                        'categoria_flujo' => MovimientosCaja::CATEGORIA_SALIDA_CAJA,
                        'estatus' => MovimientosCaja::ESTATUS_ACTIVO,
                        'referencia_id' => $refBase,
                        'monto' => $datos['total_almacenaje'],
                        'observaciones' => "Corte de Sábado - Almacenaje ({$datos['fecha_inicio']} al {$datos['fecha_fin']}){$sufijo}",
                    ]);
                }

                if ($datos['total_recargos'] > 0) {
                    $movimientos[] = MovimientosCaja::create([
                        'caja_id' => $cajaId,
                        'user_id' => $userId,
                        'tipo' => 'SALIDA',
                        'categoria_flujo' => MovimientosCaja::CATEGORIA_SALIDA_CAJA,
                        'estatus' => MovimientosCaja::ESTATUS_ACTIVO,
                        'referencia_id' => $refBase,
                        'monto' => $datos['total_recargos'],
                        'observaciones' => "Corte de Sábado - Recargos ({$datos['fecha_inicio']} al {$datos['fecha_fin']}){$sufijo}",
                    ]);
                }
            } else {
                $movimientos[] = MovimientosCaja::create([
                    'caja_id' => $cajaId,
                    'user_id' => $userId,
                    'tipo' => 'SALIDA',
                    'categoria_flujo' => MovimientosCaja::CATEGORIA_SALIDA_CAJA,
                    'estatus' => MovimientosCaja::ESTATUS_ACTIVO,
                    'referencia_id' => $refBase,
                    'monto' => $datos['total_salida'],
                    'observaciones' => "Corte de Sábado - Almacenaje y Recargos ({$datos['fecha_inicio']} al {$datos['fecha_fin']}){$sufijo}",
                ]);
            }

            return [
                'resumen' => $this->calcularSemana($fecha, $cajaId),
                'movimientos' => $movimientos,
            ];
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Corte de Sábado ejecutado: se registró la salida de almacenaje y recargos en caja.',
            'data' => $resultado,
        ], 201);
    }

    /**
     * Calcula el acumulado Domingo -> fecha (Sábado) idéntico a cierre.txt (VB6 Weekday 1..7).
     */
    private function calcularSemana(string $fechaStr, int $cajaId): array
    {
        $fechaFin = Carbon::parse($fechaStr)->startOfDay();
        // Carbon::dayOfWeek => 0 (Domingo) .. 6 (Sábado) -> coincide con VB6 Weekday - 1
        $diasDesdeDomingo = $fechaFin->dayOfWeek;
        $fechaInicio = $fechaFin->copy()->subDays($diasDesdeDomingo);

        $inicioSql = $fechaInicio->format('Y-m-d');
        $finSql = $fechaFin->format('Y-m-d');
        $config = SucursalConfig::first();

        $pagos = Pago::with(['boleta.tradicional'])
            ->whereBetween('fecha', [$inicioSql, $finSql])
            ->where('estatus', 'A')
            ->where('caja_id', $cajaId)
            ->whereIn('tipo_movimiento', TipoMovimientoPago::todos())
            ->orderBy('fecha')
            ->get();

        $porDia = [];
        $cursor = $fechaInicio->copy();
        $nombresDias = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
        while ($cursor->lte($fechaFin)) {
            $key = $cursor->format('Y-m-d');
            $porDia[$key] = [
                'fecha' => $key,
                'dia' => $nombresDias[$cursor->dayOfWeek],
                'cantidad_pagos' => 0,
                'almacenaje' => 0.0,
                'recargos' => 0.0,
                'subtotal' => 0.0,
            ];
            $cursor->addDay();
        }

        $totalAlmacenaje = 0.0;
        $totalRecargos = 0.0;

        foreach ($pagos as $pago) {
            $key = Carbon::parse($pago->fecha)->format('Y-m-d');
            if (!isset($porDia[$key])) {
                continue;
            }

            $almacenaje = $this->calcularAlmacenajePago($pago, $config);
            $recargos = round((float) $pago->recargosNormal + (float) ($pago->recargoscorridos ?? 0), 2);

            $porDia[$key]['cantidad_pagos'] += 1;
            $porDia[$key]['almacenaje'] = round($porDia[$key]['almacenaje'] + $almacenaje, 2);
            $porDia[$key]['recargos'] = round($porDia[$key]['recargos'] + $recargos, 2);
            $porDia[$key]['subtotal'] = round($porDia[$key]['almacenaje'] + $porDia[$key]['recargos'], 2);

            $totalAlmacenaje = round($totalAlmacenaje + $almacenaje, 2);
            $totalRecargos = round($totalRecargos + $recargos, 2);
        }

        $refBase = "SAB-{$finSql}";
        $movsExistentes = MovimientosCaja::where('referencia_id', $refBase)
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->where('tipo', 'SALIDA')
            ->get(['id', 'monto', 'observaciones', 'created_at']);

        return [
            'fecha_inicio' => $inicioSql,
            'fecha_fin' => $finSql,
            'es_sabado' => $fechaFin->dayOfWeek === Carbon::SATURDAY,
            'caja_id' => $cajaId,
            'cantidad_pagos' => $pagos->count(),
            'total_almacenaje' => $totalAlmacenaje,
            'total_recargos' => $totalRecargos,
            'total_salida' => round($totalAlmacenaje + $totalRecargos, 2),
            'dias' => array_values($porDia),
            'ya_ejecutado' => $movsExistentes->isNotEmpty(),
            'movimientos_corte' => $movsExistentes,
        ];
    }

    private function calcularAlmacenajePago(Pago $pago, ?SucursalConfig $config): float
    {
        $boleta = $pago->boleta;
        $interesCobrado = (float) $pago->interestotal;

        if ($interesCobrado <= 0) {
            return 0.0;
        }

        if ($boleta && $boleta->tipo_prestamo === 'tradicional') {
            $trad = $boleta->tradicional->firstWhere('refrendo', $pago->no_pago)
                ?? $boleta->tradicional->first();

            if ($trad && (float) $trad->interes > 0 && (float) $trad->almacenaje > 0) {
                $pct = (float) $trad->almacenaje / (float) $trad->interes;
                return round($interesCobrado * $pct, 2);
            }
        } elseif ($boleta) {
            $bp = BoletaPago::where('boleta_id', $boleta->id)
                ->where('num_pago', $pago->no_pago)
                ->first();

            if ($bp && (float) $bp->almacenaje > 0) {
                return round((float) $bp->almacenaje, 2);
            }
        }

        $desglose = $this->calculator->desglosarComision($interesCobrado, $config);
        return round((float) ($desglose['almacenaje'] ?? 0), 2);
    }
}
