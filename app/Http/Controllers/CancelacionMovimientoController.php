<?php

namespace App\Http\Controllers;

use App\Enums\TipoMovimientoPago;
use App\Models\Abonito;
use App\Models\Boleta;
use App\Models\BoletaPago;
use App\Models\BoletaTradicional;
use App\Models\CierreDiario;
use App\Models\MovimientosCaja;
use App\Models\NotaCredito;
use App\Models\Pago;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Reverso controlado de movimientos de pago (SICAe2015: SisCasaEmpeño0208010601.frm).
 * Nunca elimina registros financieros; marca estatus = 'C' y genera asiento compensatorio en caja.
 */
class CancelacionMovimientoController extends Controller
{
    public function index(Request $request)
    {
        $fecha = $request->input('fecha', now()->toDateString());

        $pagos = Pago::with(['boleta.cliente', 'user'])
            ->whereDate('fecha', $fecha)
            ->orderByDesc('id')
            ->get();

        return response()->json($pagos);
    }

    public function cancelar(Request $request, $pagoId)
    {
        $validated = $request->validate([
            'motivo' => 'required|string|max:190',
        ]);

        return DB::transaction(function () use ($pagoId, $validated) {
            $pago = Pago::where('id', $pagoId)->lockForUpdate()->firstOrFail();

            if ($pago->estatus === 'C') {
                return response()->json(['message' => 'Este movimiento ya fue cancelado previamente.'], 422);
            }

            // Regla SICAE2015: no permitir cancelar movimientos de días ya cerrados
            $diaCerrado = CierreDiario::whereDate('fecha_cierre', $pago->fecha)->exists();
            if ($diaCerrado) {
                return response()->json([
                    'message' => 'No se puede cancelar un movimiento de un día ya cerrado. Regrese el cierre primero si es necesario.',
                ], 422);
            }

            $boleta = Boleta::where('id', $pago->boleta_id)->lockForUpdate()->firstOrFail();
            $motivo = mb_strtoupper(trim($validated['motivo']));
            $hoy = now();

            // 1. Marcar el pago como cancelado (sin borrar)
            DB::table('pagos')->where('id', $pago->id)->update([
                'estatus' => 'C',
                'user_cancelacion_id' => Auth::id(),
                'fecha_cancelacion' => $hoy->format('Y-m-d'),
                'motivo_cancelacion' => $motivo,
                'updated_at' => $hoy,
            ]);

            // 2. Asiento compensatorio en caja (SALIDA del monto cobrado)
            MovimientosCaja::create([
                'caja_id' => (int) ($pago->caja_id ?? 1),
                'boleta_id' => $boleta->id,
                'user_id' => Auth::id(),
                'tipo' => 'SALIDA',
                'monto' => (float) $pago->totalPagado,
                'observaciones' => "Cancelación movimiento #{$pago->id} - Boleta #{$boleta->id} ({$motivo})",
            ]);

            // 3. Cancelar Nota de Crédito generada en el mismo día para la boleta (si existiera)
            NotaCredito::where('boleta_id', $boleta->id)
                ->whereDate('created_at', $pago->fecha)
                ->where('estatus', 'aplicado')
                ->update([
                    'estatus' => 'cancelado',
                    'motivo_cancelacion' => $motivo,
                    'fecha_cancelacion' => $hoy,
                    'user_cancelo_id' => Auth::id(),
                ]);

            // 4. Revivir Abonitos aplicados por este pago (ReviveABONITOS de SICAe2015)
            Abonito::where('pago_id', $pago->id)
                ->where('estatus', 'SI')
                ->update([
                    'estatus' => 'NO',
                    'pago_id' => null,
                ]);

            // 5. Revertir estatus de boleta y periodos según tipo_movimiento
            $tipo = TipoMovimientoPago::tryFrom((int) $pago->tipo_movimiento);

            if ($tipo === TipoMovimientoPago::REFRENDO) {
                // Cancelar el nuevo periodo PE generado y reactivar el refrendo original
                BoletaTradicional::where('boleta_id', $boleta->id)
                    ->where('refrendo', '>', $pago->no_pago)
                    ->where('estatus', 'PE')
                    ->update([
                        'estatus' => 'CA',
                        'user_cancel_id' => Auth::id(),
                        'fecha_cancelacion' => $hoy,
                        'motivo_cancelacion' => $motivo,
                    ]);

                $periodoAnterior = BoletaTradicional::where('boleta_id', $boleta->id)
                    ->where('refrendo', $pago->no_pago)
                    ->latest('id')
                    ->first();

                if ($periodoAnterior) {
                    $periodoAnterior->update(['estatus' => 'PE']);
                    $boleta->update([
                        'estatus' => 'PE',
                        'fecha_vencimiento' => $periodoAnterior->fecha_vencimiento,
                    ]);
                }
            } elseif ($tipo === TipoMovimientoPago::LIQUIDACION) {
                $boleta->update(['estatus' => 'PE']);
                if ($boleta->tipo_prestamo === 'pagos') {
                    // Reversión de Liquidación Anticipada (LA) en Plan Pagos
                    DB::table('calendario_pagos')
                        ->where('boleta_id', $boleta->id)
                        ->where('estatus', 'PA')
                        ->whereDate('fecha_pago', $pago->fecha)
                        ->update([
                            'estatus' => 'PE',
                            'fecha_pago' => null,
                            'updated_at' => $hoy,
                        ]);

                    BoletaPago::where('boleta_id', $boleta->id)
                        ->where('estatus', 'PA')
                        ->whereDate('fecha_pago', $pago->fecha)
                        ->update([
                            'estatus' => 'PE',
                            'fecha_pago' => null,
                            'updated_at' => $hoy,
                        ]);
                } else {
                    $ultimoTrad = BoletaTradicional::where('boleta_id', $boleta->id)->latest('id')->first();
                    if ($ultimoTrad) {
                        $ultimoTrad->update(['estatus' => 'PE']);
                    }
                }
            } elseif ($tipo === TipoMovimientoPago::ABONO_CAPITAL) {
                if ($boleta->tipo_prestamo === 'pagos') {
                    // Reversión de Abono a Capital (AC) en Plan Pagos
                    $numPagosAC = BoletaPago::where('boleta_id', $boleta->id)
                        ->where('estatus', 'AC')
                        ->whereDate('fecha_pago', $pago->fecha)
                        ->pluck('num_pago')
                        ->all();

                    if (!empty($numPagosAC)) {
                        BoletaPago::where('boleta_id', $boleta->id)
                            ->whereIn('num_pago', $numPagosAC)
                            ->update([
                                'estatus' => 'PE',
                                'fecha_pago' => null,
                                'updated_at' => $hoy,
                            ]);

                        DB::table('calendario_pagos')
                            ->where('boleta_id', $boleta->id)
                            ->whereIn('num_pago', $numPagosAC)
                            ->update([
                                'estatus' => 'PE',
                                'fecha_pago' => null,
                                'updated_at' => $hoy,
                            ]);
                    }
                    $boleta->update(['estatus' => 'PE']);
                } else {
                    BoletaTradicional::where('boleta_id', $boleta->id)
                        ->where('refrendo', '>', $pago->no_pago)
                        ->where('estatus', 'PE')
                        ->update([
                            'estatus' => 'CA',
                            'user_cancel_id' => Auth::id(),
                            'fecha_cancelacion' => $hoy,
                            'motivo_cancelacion' => $motivo,
                        ]);

                    $periodoAnterior = BoletaTradicional::where('boleta_id', $boleta->id)
                        ->where('refrendo', $pago->no_pago)
                        ->latest('id')
                        ->first();

                    if ($periodoAnterior) {
                        $periodoAnterior->update(['estatus' => 'PE']);
                        $boleta->update([
                            'estatus' => 'PE',
                            'prestamo' => $periodoAnterior->capital,
                            'comision' => $periodoAnterior->interes,
                            'total_pagar' => round((float) $periodoAnterior->capital + (float) $periodoAnterior->interes, 2),
                            'fecha_vencimiento' => $periodoAnterior->fecha_vencimiento,
                        ]);
                    }
                }
            } elseif ($tipo === TipoMovimientoPago::PAGO_CUOTA) {
                // Revertir cuotas pagadas en la fecha de este pago (o hasta num_pago)
                DB::table('calendario_pagos')
                    ->where('boleta_id', $boleta->id)
                    ->where('estatus', 'PA')
                    ->whereDate('fecha_pago', $pago->fecha)
                    ->update([
                        'estatus' => 'PE',
                        'fecha_pago' => null,
                        'updated_at' => $hoy,
                    ]);

                BoletaPago::where('boleta_id', $boleta->id)
                    ->where('estatus', 'PA')
                    ->whereDate('fecha_pago', $pago->fecha)
                    ->update([
                        'estatus' => 'PE',
                        'fecha_pago' => null,
                        'updated_at' => $hoy,
                    ]);

                $boleta->update(['estatus' => 'PE']);
            }

            return response()->json([
                'message' => 'Movimiento cancelado y revertido correctamente.',
                'pago_id' => $pago->id,
                'boleta_id' => $boleta->id,
            ]);
        });
    }
}
