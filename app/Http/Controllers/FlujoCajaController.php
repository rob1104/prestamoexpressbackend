<?php

namespace App\Http\Controllers;

use App\Models\FlujoConcepto;
use App\Models\MovimientosCaja;
use App\Models\SucursalConfig;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

class FlujoCajaController extends Controller
{
    public function getConceptos()
    {
        $entradas = FlujoConcepto::where('tipo', 'ENTRADA')->where('activo', true)->get();
        $salidas = FlujoConcepto::where('tipo', 'SALIDA')->where('activo', true)->get();

        return response()->json([
            'entradas' => $entradas,
            'salidas' => $salidas
        ]);
    }

    public function historial(Request $request)
    {
        $query = MovimientosCaja::with([
            'caja',
            'conceptoFlujo',
            'folioRelacionado:id,tipo,categoria_flujo,monto',
            'movimientosPagados:id,folio_relacionado_id,monto,categoria_flujo',
        ])->orderBy('id', 'desc');

        if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
            $query->whereBetween('created_at', [
                $request->fecha_inicio . ' 00:00:00',
                $request->fecha_fin . ' 23:59:59'
            ]);
        }

        if ($request->filled('categoria_flujo')) {
            $query->where('categoria_flujo', $request->categoria_flujo);
        }

        if ($request->filled('estatus')) {
            $query->where('estatus', $request->estatus);
        }

        $perPage = min(max((int) $request->input('per_page', 50), 10), 200);
        $movimientos = $query->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $movimientos
        ]);
    }

    /**
     * Lista gastos generales o entradas por pagar pendientes (Estatus='A', Pagado='NO').
     */
    public function pendientes(Request $request)
    {
        $tipo = strtoupper($request->input('tipo', MovimientosCaja::CATEGORIA_GASTO_GENERAL));

        $query = MovimientosCaja::with('conceptoFlujo:id,nombre,tipo')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->where('pagado', false)
            ->whereNull('boleta_id')
            ->where('monto', '>', 0);

        if ($tipo === MovimientosCaja::CATEGORIA_ENTRADA_CAJA) {
            $query->where('tipo', 'ENTRADA')
                ->where('es_pago_relacionado', false)
                ->where(function ($q) {
                    $q->where('categoria_flujo', MovimientosCaja::CATEGORIA_ENTRADA_CAJA)
                        ->orWhereNull('categoria_flujo');
                })
                ->where('observaciones', 'not like', 'Fondo de caja inicial%');
        } else {
            $query->where('tipo', 'SALIDA')
                ->where('es_pago_relacionado', false)
                ->where(function ($q) {
                    $q->where('categoria_flujo', MovimientosCaja::CATEGORIA_GASTO_GENERAL)
                        ->orWhere(function ($q2) {
                            $q2->whereNull('categoria_flujo')->whereNotNull('flujo_concepto_id');
                        });
                });
        }

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('id', $search)
                    ->orWhere('referencia_id', 'like', "%{$search}%")
                    ->orWhere('observaciones', 'like', "%{$search}%")
                    ->orWhereHas('conceptoFlujo', function ($qc) use ($search) {
                        $qc->where('nombre', 'like', "%{$search}%");
                    });
            });
        }

        $items = $query->orderBy('created_at', 'asc')->orderBy('id', 'asc')->get();

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function registrarEntrada(Request $request)
    {
        $request->validate([
            'monto' => 'required|numeric|min:0.01',
            'denominaciones' => 'required|string',
            'concepto_id' => 'required|exists:flujo_conceptos,id',
            'observaciones' => 'nullable|string',
            'recibido_por' => 'nullable|string',
            'entregado_por' => 'nullable|string',
            'autorizado_por' => 'nullable|string',
            'adicional_1' => 'nullable|string',
            'adicional_2' => 'nullable|string',
            'es_pago_relacionado' => 'nullable|boolean',
            'modo_pago' => 'nullable|in:individual,multiple',
            'folios_relacionados' => 'nullable|array',
            'folios_relacionados.*' => 'integer|distinct',
            'fecha' => 'nullable|date'
        ]);

        $esPago = (bool) ($request->es_pago_relacionado ?? false);
        $folios = array_values(array_unique($request->input('folios_relacionados', [])));
        $modoPago = $request->input('modo_pago', count($folios) > 1 ? 'multiple' : 'individual');

        if ($esPago) {
            if (empty($folios)) {
                throw ValidationException::withMessages([
                    'folios_relacionados' => 'Debe seleccionar al menos un gasto general pendiente para pagar.',
                ]);
            }
            if ($modoPago === 'individual' && count($folios) > 1) {
                throw ValidationException::withMessages([
                    'folios_relacionados' => 'En modo individual solo puede seleccionar un gasto por entrada.',
                ]);
            }
        }

        $concepto = FlujoConcepto::findOrFail($request->concepto_id);

        $movimiento = DB::transaction(function () use ($request, $concepto, $esPago, $folios) {
            $gastosAPagar = collect();

            if ($esPago) {
                $gastosAPagar = MovimientosCaja::whereIn('id', $folios)
                    ->lockForUpdate()
                    ->get();

                if ($gastosAPagar->count() !== count($folios)) {
                    throw ValidationException::withMessages([
                        'folios_relacionados' => 'Uno o más gastos seleccionados no existen.',
                    ]);
                }

                foreach ($gastosAPagar as $gasto) {
                    if ($gasto->tipo !== 'SALIDA' || $gasto->estatus !== MovimientosCaja::ESTATUS_ACTIVO) {
                        throw ValidationException::withMessages([
                            'folios_relacionados' => "El folio #{$gasto->id} no es un gasto activo válido.",
                        ]);
                    }
                    if ($gasto->pagado) {
                        throw ValidationException::withMessages([
                            'folios_relacionados' => "El gasto #{$gasto->id} ya se encuentra pagado.",
                        ]);
                    }
                }

                $sumaGastos = round((float) $gastosAPagar->sum('monto'), 2);
                $montoEntrada = round((float) $request->monto, 2);

                if (abs($sumaGastos - $montoEntrada) > 0.01) {
                    throw ValidationException::withMessages([
                        'monto' => "El monto de la entrada (\${$montoEntrada}) debe coincidir con el total de los gastos seleccionados (\${$sumaGastos}).",
                    ]);
                }
            }

            $observacionFinal = $concepto->nombre;
            if (!empty($request->observaciones)) {
                $observacionFinal .= ' - ' . $request->observaciones;
            }
            if ($esPago && $gastosAPagar->isNotEmpty()) {
                $listaFolios = $gastosAPagar->pluck('id')->implode(', ');
                $observacionFinal .= " [PAGO GASTO(S): {$listaFolios}]";
            }

            $movimiento = new MovimientosCaja([
                'caja_id' => 1,
                'user_id' => Auth::id() ?? 1,
                'flujo_concepto_id' => $request->concepto_id,
                'tipo' => 'ENTRADA',
                'categoria_flujo' => MovimientosCaja::CATEGORIA_ENTRADA_CAJA,
                'monto' => $request->monto,
                'denominacion' => $request->denominaciones,
                'observaciones' => $observacionFinal,
                'recibido_por' => $request->recibido_por,
                'entregado_por' => $request->entregado_por,
                'autorizado_por' => $request->autorizado_por,
                'adicional_1' => $request->adicional_1,
                'adicional_2' => $request->adicional_2,
                'es_pago_relacionado' => $esPago,
                'pagado' => $esPago,
                'estatus' => MovimientosCaja::ESTATUS_ACTIVO,
            ]);

            if ($request->filled('fecha')) {
                $movimiento->created_at = $request->fecha . ' ' . now()->format('H:i:s');
            }

            $movimiento->save();

            if ($esPago && $gastosAPagar->isNotEmpty()) {
                MovimientosCaja::whereIn('id', $gastosAPagar->pluck('id'))
                    ->update([
                        'pagado' => true,
                        'folio_relacionado_id' => $movimiento->id,
                    ]);
            }

            return $movimiento->load('movimientosPagados:id,folio_relacionado_id,monto,categoria_flujo');
        });

        return response()->json([
            'status' => 'success',
            'message' => $esPago
                ? 'Entrada registrada y gasto(s) marcado(s) como pagado(s).'
                : 'Entrada registrada correctamente.',
            'data' => $movimiento
        ]);
    }

    public function registrarSalida(Request $request)
    {
        $request->validate([
            'monto' => 'required|numeric|min:0.01',
            'denominaciones' => 'required|string',
            'concepto_id' => 'required|exists:flujo_conceptos,id',
            'categoria_flujo' => 'nullable|in:GASTO_GENERAL,SALIDA_CAJA',
            'gasto_por_comprobar' => 'nullable|boolean',
            'observaciones' => 'nullable|string',
            'recibido_por' => 'nullable|string',
            'entregado_por' => 'nullable|string',
            'autorizado_por' => 'nullable|string',
            'adicional_1' => 'nullable|string',
            'adicional_2' => 'nullable|string',
            'es_pago_relacionado' => 'nullable|boolean',
            'modo_pago' => 'nullable|in:individual,multiple',
            'folios_relacionados' => 'nullable|array',
            'folios_relacionados.*' => 'integer|distinct',
            'fecha' => 'nullable|date'
        ]);

        $esPago = (bool) ($request->es_pago_relacionado ?? false);
        $folios = array_values(array_unique($request->input('folios_relacionados', [])));
        $modoPago = $request->input('modo_pago', count($folios) > 1 ? 'multiple' : 'individual');

        // Cuando paga una entrada de préstamos por pagar, en VB6 siempre es una SALIDA DE CAJA
        $categoriaFlujo = $esPago
            ? MovimientosCaja::CATEGORIA_SALIDA_CAJA
            : $request->input('categoria_flujo', MovimientosCaja::CATEGORIA_GASTO_GENERAL);

        $gastoPorComprobar = ($categoriaFlujo === MovimientosCaja::CATEGORIA_GASTO_GENERAL)
            ? (bool) ($request->gasto_por_comprobar ?? false)
            : false;

        if ($esPago) {
            if (empty($folios)) {
                throw ValidationException::withMessages([
                    'folios_relacionados' => 'Debe seleccionar al menos una entrada pendiente para pagar.',
                ]);
            }
            if ($modoPago === 'individual' && count($folios) > 1) {
                throw ValidationException::withMessages([
                    'folios_relacionados' => 'En modo individual solo puede seleccionar una entrada por salida.',
                ]);
            }
        }

        $concepto = FlujoConcepto::findOrFail($request->concepto_id);

        $movimiento = DB::transaction(function () use ($request, $concepto, $esPago, $folios, $categoriaFlujo, $gastoPorComprobar) {
            $entradasAPagar = collect();

            if ($esPago) {
                $entradasAPagar = MovimientosCaja::whereIn('id', $folios)
                    ->lockForUpdate()
                    ->get();

                if ($entradasAPagar->count() !== count($folios)) {
                    throw ValidationException::withMessages([
                        'folios_relacionados' => 'Una o más entradas seleccionadas no existen.',
                    ]);
                }

                foreach ($entradasAPagar as $entrada) {
                    if ($entrada->tipo !== 'ENTRADA' || $entrada->estatus !== MovimientosCaja::ESTATUS_ACTIVO) {
                        throw ValidationException::withMessages([
                            'folios_relacionados' => "El folio #{$entrada->id} no es una entrada activa válida.",
                        ]);
                    }
                    if ($entrada->pagado) {
                        throw ValidationException::withMessages([
                            'folios_relacionados' => "La entrada #{$entrada->id} ya se encuentra pagada.",
                        ]);
                    }
                }

                $sumaEntradas = round((float) $entradasAPagar->sum('monto'), 2);
                $montoSalida = round((float) $request->monto, 2);

                if (abs($sumaEntradas - $montoSalida) > 0.01) {
                    throw ValidationException::withMessages([
                        'monto' => "El monto de la salida (\${$montoSalida}) debe coincidir con el total de las entradas seleccionadas (\${$sumaEntradas}).",
                    ]);
                }
            }

            $observacionFinal = $concepto->nombre;
            if (!empty($request->observaciones)) {
                $observacionFinal .= ' - ' . $request->observaciones;
            }
            if ($esPago && $entradasAPagar->isNotEmpty()) {
                $listaFolios = $entradasAPagar->pluck('id')->implode(', ');
                $observacionFinal .= " [PAGO ENTRADA(S): {$listaFolios}]";
            }

            $movimiento = new MovimientosCaja([
                'caja_id' => 1,
                'user_id' => Auth::id() ?? 1,
                'flujo_concepto_id' => $request->concepto_id,
                'tipo' => 'SALIDA',
                'categoria_flujo' => $categoriaFlujo,
                'monto' => $request->monto,
                'denominacion' => $request->denominaciones,
                'observaciones' => $observacionFinal,
                'recibido_por' => $request->recibido_por,
                'entregado_por' => $request->entregado_por,
                'autorizado_por' => $request->autorizado_por,
                'adicional_1' => $request->adicional_1,
                'adicional_2' => $request->adicional_2,
                'es_pago_relacionado' => $esPago,
                'pagado' => $esPago,
                'gasto_por_comprobar' => $gastoPorComprobar,
                'estatus' => MovimientosCaja::ESTATUS_ACTIVO,
            ]);

            if ($request->filled('fecha')) {
                $movimiento->created_at = $request->fecha . ' ' . now()->format('H:i:s');
            }

            $movimiento->save();

            if ($esPago && $entradasAPagar->isNotEmpty()) {
                MovimientosCaja::whereIn('id', $entradasAPagar->pluck('id'))
                    ->update([
                        'pagado' => true,
                        'folio_relacionado_id' => $movimiento->id,
                    ]);
            }

            return $movimiento->load('movimientosPagados:id,folio_relacionado_id,monto,categoria_flujo');
        });

        return response()->json([
            'status' => 'success',
            'message' => $esPago
                ? 'Salida registrada y entrada(s) marcada(s) como pagada(s).'
                : ($categoriaFlujo === MovimientosCaja::CATEGORIA_GASTO_GENERAL
                    ? 'Gasto general registrado correctamente.'
                    : 'Salida de caja registrada correctamente.'),
            'data' => $movimiento
        ]);
    }

    /**
     * Cancelación suave (Estatus = 'C') estilo SICAE2015.
     * Si el movimiento cancelado pagaba uno o más folios, los revierte a Pagado = NO.
     */
    public function cancelar(Request $request, $id)
    {
        $request->validate([
            'motivo_cancelacion' => 'required|string|max:120',
        ]);

        $movimiento = DB::transaction(function () use ($request, $id) {
            $mov = MovimientosCaja::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($mov->estatus === MovimientosCaja::ESTATUS_CANCELADO) {
                throw ValidationException::withMessages([
                    'estatus' => 'Este movimiento ya se encuentra cancelado.',
                ]);
            }

            if ($mov->pagado && $mov->folio_relacionado_id && !$mov->es_pago_relacionado) {
                throw ValidationException::withMessages([
                    'pagado' => "Este movimiento ya fue pagado por el folio #{$mov->folio_relacionado_id}. Cancele primero el pago relacionado.",
                ]);
            }

            $mov->estatus = MovimientosCaja::ESTATUS_CANCELADO;
            $mov->user_cancelacion_id = Auth::id() ?? 1;
            $mov->motivo_cancelacion = trim($request->motivo_cancelacion);
            $mov->fecha_cancelacion = now()->toDateString();
            $mov->hora_cancelacion = now()->format('H:i:s');
            $mov->save();

            // Si era una Entrada/Salida que pagaba otros movimientos, revertirlos a pendientes
            MovimientosCaja::where('folio_relacionado_id', $mov->id)
                ->update([
                    'pagado' => false,
                    'folio_relacionado_id' => null,
                ]);

            return $mov;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Movimiento cancelado correctamente.',
            'data' => $movimiento,
        ]);
    }

    /**
     * Comprobación / cancelación de Gasto por Comprobar (0208010407).
     */
    public function comprobarGxc(Request $request, $id)
    {
        $request->validate([
            'folio_gxc' => 'nullable|integer',
            'observaciones' => 'nullable|string|max:120',
        ]);

        $movimiento = DB::transaction(function () use ($request, $id) {
            $mov = MovimientosCaja::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($mov->estatus !== MovimientosCaja::ESTATUS_ACTIVO) {
                throw ValidationException::withMessages([
                    'estatus' => 'No se puede comprobar un gasto cancelado.',
                ]);
            }

            if (!$mov->gasto_por_comprobar) {
                throw ValidationException::withMessages([
                    'gasto_por_comprobar' => 'Este movimiento no está marcado como Gasto por Comprobar (GxC).',
                ]);
            }

            $mov->gasto_por_comprobar = false;
            $mov->folio_gxc = $request->input('folio_gxc') ?: $mov->id;

            if ($request->filled('observaciones')) {
                $mov->observaciones = trim(($mov->observaciones ?? '') . ' [GxC COMPROBADO: ' . trim($request->observaciones) . ']');
            }

            $mov->save();

            return $mov;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Gasto por comprobar liquidado correctamente.',
            'data' => $movimiento,
        ]);
    }

    public function ticketUrlFirmada(Request $request, $id)
    {
        $url = URL::temporarySignedRoute(
            'caja.movimiento.ticket',
            now()->addMinutes(5),
            ['id' => $id]
        );

        return response()->json(['url' => $url]);
    }

    public function imprimirTicket($id)
    {
        $movimiento = MovimientosCaja::with('conceptoFlujo')->findOrFail($id);
        $sucursal = SucursalConfig::first();

        $observacionesExtras = $movimiento->observaciones;
        if ($movimiento->conceptoFlujo && str_starts_with($observacionesExtras, $movimiento->conceptoFlujo->nombre . ' - ')) {
            $observacionesExtras = substr($observacionesExtras, strlen($movimiento->conceptoFlujo->nombre . ' - '));
        } elseif ($movimiento->conceptoFlujo && $observacionesExtras === $movimiento->conceptoFlujo->nombre) {
            $observacionesExtras = '';
        }

        $pdf = Pdf::loadView('ticket-flujo', [
            'movimiento' => $movimiento,
            'sucursal' => $sucursal,
            'cajero' => 'Cajero ' . $movimiento->user_id,
            'observacionesExtras' => $observacionesExtras
        ])->setPaper([0, 0, 226.77, 800], 'portrait');

        return $pdf->stream("ticket_movimiento_{$movimiento->id}.pdf");
    }

    public function inventarioCaja(Request $request)
    {
        $movimientos = MovimientosCaja::where('estatus', MovimientosCaja::ESTATUS_ACTIVO)->get();

        $inventario = [
            'billetes' => [
                '1000' => 0, '500' => 0, '200' => 0, '100' => 0, '50' => 0, '20' => 0
            ],
            'monedas' => [
                '10' => 0, '5' => 0, '2' => 0, '1' => 0, '0.5' => 0, '0.2' => 0, '0.1' => 0, '0.01' => 0
            ],
            'total' => 0
        ];

        foreach ($movimientos as $mov) {
            $denom = $mov->denominacion;
            if (empty($denom)) continue;

            if (is_string($denom)) {
                $denom = json_decode($denom, true);
            }

            if (!is_array($denom)) continue;

            $factor = ($mov->tipo === 'ENTRADA') ? 1 : -1;

            if (isset($denom[0]) && is_array($denom[0]) && isset($denom[0]['valor'])) {
                foreach ($denom as $item) {
                    $val = floatval($item['valor']);
                    $cant = intval($item['cantidad'] ?? 0);
                    if ($val >= 20 && isset($inventario['billetes'][strval($val)])) {
                        $inventario['billetes'][strval($val)] += ($cant * $factor);
                    } else {
                        $key = $val == 0.5 ? '0.5' : ($val == 0.2 ? '0.2' : ($val == 0.1 ? '0.1' : ($val == 0.01 ? '0.01' : strval($val))));
                        if (isset($inventario['monedas'][$key])) {
                            $inventario['monedas'][$key] += ($cant * $factor);
                        }
                    }
                }
            } else if (isset($denom['billetes']) || isset($denom['monedas'])) {
                if (isset($denom['billetes']) && is_array($denom['billetes'])) {
                    foreach ($denom['billetes'] as $val => $cant) {
                        if (isset($inventario['billetes'][$val])) {
                            $inventario['billetes'][$val] += (intval($cant) * $factor);
                        }
                    }
                }
                if (isset($denom['monedas']) && is_array($denom['monedas'])) {
                    foreach ($denom['monedas'] as $val => $cant) {
                        $key = floatval($val) == 0.5 ? '0.5' : (floatval($val) == 0.2 ? '0.2' : (floatval($val) == 0.1 ? '0.1' : (floatval($val) == 0.01 ? '0.01' : strval($val))));
                        if (isset($inventario['monedas'][$key])) {
                            $inventario['monedas'][$key] += (intval($cant) * $factor);
                        }
                    }
                }
            } else {
                foreach ($denom as $k => $v) {
                    $cant = intval($v ?? 0);
                    if ($cant === 0) continue;

                    if (strpos($k, 'm') === 0) {
                        $val = str_replace('m', '', $k);
                        if ($val === '050') $val = '0.5';
                        if ($val === '001') $val = '0.01';
                        if (isset($inventario['monedas'][$val])) {
                            $inventario['monedas'][$val] += ($cant * $factor);
                        }
                    } else {
                        if (isset($inventario['billetes'][$k])) {
                            $inventario['billetes'][$k] += ($cant * $factor);
                        }
                    }
                }
            }
        }

        $total = 0;
        foreach ($inventario['billetes'] as $val => $cant) {
            $total += (floatval($val) * $cant);
        }
        foreach ($inventario['monedas'] as $val => $cant) {
            $total += (floatval($val) * $cant);
        }

        $inventario['total'] = $total;

        return response()->json($inventario);
    }
}
