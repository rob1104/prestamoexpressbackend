<?php

namespace App\Http\Controllers;

use App\Enums\TipoMovimientoPago;
use App\Models\Boleta;
use App\Models\BoletaPago;
use App\Models\BoletaTradicional;
use App\Models\MovimientosCaja;
use App\Models\NotaCredito;
use App\Models\SucursalConfig;
use App\Services\FechaVencimientoService;
use App\Services\FinancialCalculatorService;
use App\Services\RecargoService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Movimientos especiales de Plan Pagos (SICAe2015: SisCasaEmpeño0204.frm / movimientos_pagos.vb):
 * - Liquidación Anticipada (LA) con penalización = SUM(almacenaje futuro)
 * - Abono a Capital (AC) sobre últimas cuotas en orden inverso cobrando solo capital
 * - Cámbiate a Tradicional (CT) con interés proporcional
 */
class PlanPagosEspecialController extends Controller
{
    public function __construct(
        private readonly FinancialCalculatorService $calculator,
        private readonly FechaVencimientoService $fechaService,
        private readonly RecargoService $recargoService,
    ) {}

    public function cotizarLiquidacionAnticipada($boletaId)
    {
        $boleta = Boleta::with(['bloqueoActivo', 'reporteActivo'])->findOrFail($boletaId);

        $validacion = $this->validarElegibilidadLA($boleta);
        if ($validacion !== true) {
            return response()->json(['message' => $validacion], 422);
        }

        $calculo = $this->calcularDatosLA($boleta);

        return response()->json($calculo);
    }

    public function liquidacionAnticipada(Request $request)
    {
        $request->validate([
            'boleta_id' => 'required|exists:boletas,id',
            'total_recibido' => 'required|numeric|min:0',
            'caja_id' => 'nullable|integer',
            'denominaciones' => 'nullable',
        ]);

        return DB::transaction(function () use ($request) {
            $boleta = Boleta::with(['bloqueoActivo', 'reporteActivo'])
                ->where('id', $request->boleta_id)
                ->lockForUpdate()
                ->firstOrFail();

            $validacion = $this->validarElegibilidadLA($boleta);
            if ($validacion !== true) {
                return response()->json(['message' => $validacion], 422);
            }

            $calc = $this->calcularDatosLA($boleta);
            $totalPagar = $calc['total_pagar'];
            $totalRecibido = round((float) $request->total_recibido, 2);

            if ($totalRecibido < $totalPagar) {
                return response()->json([
                    'message' => "El monto recibido (\${$totalRecibido}) es menor al total a pagar (\${$totalPagar}).",
                ], 422);
            }

            $hoy = now();
            $cajaId = (int) ($request->caja_id ?? 1);
            $userId = Auth::id() ?? 1;

            DB::table('calendario_pagos')
                ->where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->update([
                    'estatus' => 'PA',
                    'fecha_pago' => $hoy->format('Y-m-d'),
                    'updated_at' => $hoy,
                ]);

            BoletaPago::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->update([
                    'estatus' => 'PA',
                    'fecha_pago' => $hoy,
                    'user_id' => $userId,
                    'caja_id' => $cajaId,
                    'updated_at' => $hoy,
                ]);

            $estatusLa = DB::getDriverName() === 'sqlite' ? 'LI' : 'FA';
            $boleta->update(['estatus' => $estatusLa]);

            MovimientosCaja::create([
                'caja_id' => $cajaId,
                'boleta_id' => $boleta->id,
                'user_id' => $userId,
                'tipo' => 'ENTRADA',
                'monto' => $totalPagar,
                'denominacion' => $this->normalizarDenominaciones($request->denominaciones),
                'observaciones' => "Liquidación Anticipada Plan Pagos - Boleta #{$boleta->id}",
            ]);

            DB::table('pagos')->insert([
                'boleta_id' => $boleta->id,
                'no_pago' => $calc['ultima_cuota'],
                'fecha' => $hoy->format('Y-m-d'),
                'tipo_movimiento' => TipoMovimientoPago::LIQUIDACION->value,
                'prestamo' => $boleta->prestamo,
                'capital' => $calc['capital_total'],
                'interestotal' => round($calc['interes_primera_cuota'] + $calc['penalizacion_almacenaje'], 2),
                'interescapitalizado' => $calc['interes_primera_cuota'],
                'ivaIC' => 0.00,
                'recargosNormal' => $calc['recargos'],
                'recargoscorridos' => 0.00,
                'dias_vencidos' => $calc['dias_vencidos'],
                'importe' => $totalPagar,
                'totalPagado' => $totalPagar,
                'totalRecibido' => $totalRecibido,
                'tipoPrestamo' => 'PG',
                'user_id' => $userId,
                'caja_id' => $cajaId,
                'estatus' => 'A',
                'created_at' => $hoy,
                'updated_at' => $hoy,
            ]);

            if ($calc['bonificacion_intereses'] > 0) {
                NotaCredito::create([
                    'boleta_id' => $boleta->id,
                    'tipo_prestamo' => 'pagos',
                    'cantidad' => $calc['bonificacion_intereses'],
                    'cantidad_sugerida' => $calc['bonificacion_intereses'],
                    'estatus' => 'aplicado',
                    'caja_id' => $cajaId,
                    'user_id' => $userId,
                ]);
            }

            return response()->json([
                'message' => 'Liquidación anticipada procesada correctamente.',
                'resumen' => $calc,
                'cambio' => round($totalRecibido - $totalPagar, 2),
            ]);
        });
    }

    /**
     * Abono a Capital en Plan Pagos (AC): liquida las últimas N cuotas pendientes cobrando solo capital.
     */
    public function abonoCapitalPagos(Request $request)
    {
        $request->validate([
            'boleta_id' => 'required|exists:boletas,id',
            'cantidad_cuotas' => 'required|integer|min:1',
            'total_recibido' => 'required|numeric|min:0',
            'caja_id' => 'nullable|integer',
            'denominaciones' => 'nullable',
        ]);

        return DB::transaction(function () use ($request) {
            $boleta = Boleta::with(['bloqueoActivo'])
                ->where('id', $request->boleta_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($boleta->tipo_prestamo !== 'pagos' || $boleta->estatus !== 'PE') {
                return response()->json(['message' => 'La boleta no es elegible para abono a capital en plan de pagos.'], 422);
            }

            if ($boleta->bloqueoActivo) {
                return response()->json(['message' => 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo], 422);
            }

            $pagadas = DB::table('calendario_pagos')
                ->where('boleta_id', $boleta->id)
                ->where('estatus', 'PA')
                ->count();

            if ($pagadas < 1) {
                return response()->json(['message' => 'Debe tener al menos 1 cuota pagada para realizar abono a capital.'], 422);
            }

            $pendientes = DB::table('calendario_pagos')
                ->where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->orderByDesc('num_pago')
                ->lockForUpdate()
                ->get();

            if ($pendientes->count() <= 1) {
                return response()->json(['message' => 'Se requiere más de una cuota pendiente para abonar a capital.'], 422);
            }

            // SICAe2015: no se permite AC si existen cuotas vencidas
            $hoy = now();
            foreach ($pendientes as $c) {
                if ($this->fechaService->calcularDiasVencidos($c->fecha_vencimiento, $hoy) > 0) {
                    return response()->json(['message' => 'No se permite abono a capital con cuotas vencidas.'], 422);
                }
            }

            $cantidad = (int) $request->cantidad_cuotas;
            if ($cantidad >= $pendientes->count()) {
                return response()->json(['message' => 'Para liquidar todas las cuotas pendientes utilice Liquidación Anticipada.'], 422);
            }

            $seleccionadas = $pendientes->take($cantidad);
            $numPagos = $seleccionadas->pluck('num_pago')->all();
            $idsCalendario = $seleccionadas->pluck('id')->all();

            $boletaPagos = BoletaPago::where('boleta_id', $boleta->id)
                ->whereIn('num_pago', $numPagos)
                ->lockForUpdate()
                ->get();

            $capitalAbono = '0.00';
            $interesCondonado = '0.00';
            foreach ($boletaPagos as $bp) {
                $capitalAbono = bcadd($capitalAbono, number_format((float) $bp->importe, 2, '.', ''), 2);
                $interesCondonado = bcadd($interesCondonado, number_format((float) $bp->comision, 2, '.', ''), 2);
            }

            // Redondeo a pesos igual que SICAe2015 (Round(SUM(Capital), 0))
            $totalPagar = (float) round((float) $capitalAbono, 0);
            $totalRecibido = round((float) $request->total_recibido, 2);

            if ($totalRecibido < $totalPagar) {
                return response()->json([
                    'message' => "El monto recibido (\${$totalRecibido}) es menor al capital a abonar (\${$totalPagar}).",
                ], 422);
            }

            $cajaId = (int) ($request->caja_id ?? 1);
            $userId = Auth::id() ?? 1;

            DB::table('calendario_pagos')
                ->whereIn('id', $idsCalendario)
                ->update([
                    'estatus' => 'PA',
                    'fecha_pago' => $hoy->format('Y-m-d'),
                    'updated_at' => $hoy,
                ]);

            BoletaPago::where('boleta_id', $boleta->id)
                ->whereIn('num_pago', $numPagos)
                ->update([
                    'estatus' => 'AC',
                    'fecha_pago' => $hoy,
                    'user_id' => $userId,
                    'caja_id' => $cajaId,
                    'updated_at' => $hoy,
                ]);

            MovimientosCaja::create([
                'caja_id' => $cajaId,
                'boleta_id' => $boleta->id,
                'user_id' => $userId,
                'tipo' => 'ENTRADA',
                'monto' => $totalPagar,
                'denominacion' => $this->normalizarDenominaciones($request->denominaciones),
                'observaciones' => 'Abono a Capital Plan Pagos cuotas #' . implode(',', $numPagos) . " - Boleta #{$boleta->id}",
            ]);

            DB::table('pagos')->insert([
                'boleta_id' => $boleta->id,
                'no_pago' => max($numPagos),
                'fecha' => $hoy->format('Y-m-d'),
                'tipo_movimiento' => TipoMovimientoPago::ABONO_CAPITAL->value,
                'prestamo' => $boleta->prestamo,
                'capital' => $totalPagar,
                'interestotal' => 0.00,
                'interescapitalizado' => 0.00,
                'ivaIC' => 0.00,
                'recargosNormal' => 0.00,
                'recargoscorridos' => 0.00,
                'dias_vencidos' => 0,
                'importe' => $totalPagar,
                'totalPagado' => $totalPagar,
                'totalRecibido' => $totalRecibido,
                'tipoPrestamo' => 'PG',
                'user_id' => $userId,
                'caja_id' => $cajaId,
                'estatus' => 'A',
                'created_at' => $hoy,
                'updated_at' => $hoy,
            ]);

            return response()->json([
                'message' => 'Abono a capital en plan de pagos aplicado correctamente.',
                'cuotas_liquidadas' => $numPagos,
                'capital_abonado' => $totalPagar,
                'interes_condonado' => (float) $interesCondonado,
                'cambio' => round($totalRecibido - $totalPagar, 2),
            ]);
        });
    }

    /**
     * Cámbiate a Tradicional (CT): calcula interés proporcional transcurrido, cierra boleta PF ('FC')
     * y abre nueva boleta Tradicional por el capital insoluto.
     */
    public function cambiateTradicional(Request $request)
    {
        $request->validate([
            'boleta_id' => 'required|exists:boletas,id',
            'plazo_dias' => 'nullable|integer|in:7,15,30',
            'total_recibido' => 'required|numeric|min:0',
            'caja_id' => 'nullable|integer',
            'denominaciones' => 'nullable',
        ]);

        return DB::transaction(function () use ($request) {
            $boleta = Boleta::with(['partidas', 'bloqueoActivo'])
                ->where('id', $request->boleta_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($boleta->tipo_prestamo !== 'pagos' || $boleta->estatus !== 'PE') {
                return response()->json(['message' => 'La boleta no está vigente en plan de pagos.'], 422);
            }

            if ($boleta->bloqueoActivo) {
                return response()->json(['message' => 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo], 422);
            }

            $pendientes = BoletaPago::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->orderBy('num_pago')
                ->lockForUpdate()
                ->get();

            if ($pendientes->isEmpty()) {
                return response()->json(['message' => 'No existen cuotas pendientes para cambiar de plan.'], 422);
            }

            $hoy = now();
            $primeraPendiente = $pendientes->first();
            $anterior = BoletaPago::where('boleta_id', $boleta->id)
                ->where('num_pago', $primeraPendiente->num_pago - 1)
                ->first();

            $fechaInicioPeriodo = $anterior
                ? Carbon::parse($anterior->fecha_vencimiento)->startOfDay()
                : Carbon::parse($boleta->fecha_boleta)->startOfDay();

            $diasTranscurridos = max(0, (int) $fechaInicioPeriodo->diffInDays($hoy->copy()->startOfDay(), false));
            $diasPeriodo = match ((int) ($boleta->periodo_id ?? 4)) {
                1 => 7,
                2 => 14,
                3 => 15,
                default => 30,
            };

            // Fórmula DameInteresProporcionalCambiate de SICAe2015
            $interesProporcional = (float) round(((float) $primeraPendiente->comision / $diasPeriodo) * $diasTranscurridos, 0);
            $capitalInsoluto = round((float) $pendientes->sum('importe'), 2);
            $totalRecibido = round((float) $request->total_recibido, 2);

            if ($totalRecibido < $interesProporcional) {
                return response()->json([
                    'message' => "El monto recibido (\${$totalRecibido}) es menor a la comisión proporcional (\${$interesProporcional}).",
                ], 422);
            }

            $cajaId = (int) ($request->caja_id ?? 1);
            $userId = Auth::id() ?? 1;

            // Cerrar boleta PF con estatus 'FC' (o 'CF' en SQLite por constraint inicial)
            $estatusCt = DB::getDriverName() === 'sqlite' ? 'CF' : 'FC';
            $boleta->update(['estatus' => $estatusCt]);
            DB::table('calendario_pagos')
                ->where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->update(['estatus' => 'FC', 'updated_at' => $hoy]);
            BoletaPago::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->update(['estatus' => 'FC', 'updated_at' => $hoy]);

            if ($interesProporcional > 0) {
                MovimientosCaja::create([
                    'caja_id' => $cajaId,
                    'boleta_id' => $boleta->id,
                    'user_id' => $userId,
                    'tipo' => 'ENTRADA',
                    'monto' => $interesProporcional,
                    'denominacion' => $this->normalizarDenominaciones($request->denominaciones),
                    'observaciones' => "Comisión proporcional Cámbiate a Tradicional - Boleta #{$boleta->id}",
                ]);
            }

            // Crear nueva boleta Tradicional por el capital insoluto
            $plazoDias = (int) $request->input('plazo_dias', 30);
            $config = SucursalConfig::first();
            $calcTrad = $this->calculator->calcularTradicional($capitalInsoluto, $plazoDias, $hoy, null, $config);

            $nuevaBoleta = Boleta::create([
                'cliente_id' => $boleta->cliente_id,
                'categoria_id' => $boleta->categoria_id,
                'user_id' => $userId,
                'no_bolsa' => $boleta->no_bolsa,
                'tipo_prestamo' => 'tradicional',
                'meses' => 1,
                'prestamo' => $capitalInsoluto,
                'prestamo_original' => $capitalInsoluto,
                'valor_comercial' => $calcTrad['valor_comercial'],
                'p_interes' => $calcTrad['p_interes'],
                'comision' => $calcTrad['comision'],
                'iva_comision' => $calcTrad['iva_comision'],
                'total_pagar' => $calcTrad['total_pagar'],
                'fecha_boleta' => $hoy->format('Y-m-d'),
                'fecha_vencimiento' => $calcTrad['fecha_vencimiento'],
                'estatus' => 'PE',
                'aceptar_pago_facil' => true,
            ]);

            $desglose = $calcTrad['desglose'];
            BoletaTradicional::create([
                'boleta_id' => $nuevaBoleta->id,
                'refrendo' => 1,
                'fecha_vencimiento' => $calcTrad['fecha_vencimiento'],
                'dias_reales' => $plazoDias,
                'capital' => $capitalInsoluto,
                'interes' => $calcTrad['comision'],
                'almacenaje' => $desglose['almacenaje'],
                'administracion' => $desglose['administracion'],
                'custodia' => $desglose['custodia'],
                'interesdividido' => $desglose['interesdividido'],
                'iva_interes' => $desglose['iva_interes'],
                'estatus' => 'PE',
                'user_id' => $userId,
            ]);

            foreach ($boleta->partidas as $p) {
                $nuevaBoleta->partidas()->create([
                    'tipo' => $p->tipo,
                    'subtipo' => $p->subtipo,
                    'gramos_cantidad' => $p->gramos_cantidad,
                    'costo_unitario' => $p->costo_unitario,
                    'valor' => $p->valor,
                    'descripcion' => $p->descripcion,
                ]);
            }

            return response()->json([
                'message' => 'Cambio a Plan Tradicional procesado correctamente.',
                'boleta_anterior_id' => $boleta->id,
                'boleta_nueva' => $nuevaBoleta->load('partidas'),
                'interes_proporcional' => $interesProporcional,
                'capital_insoluto' => $capitalInsoluto,
            ], 201);
        });
    }

    private function validarElegibilidadLA(Boleta $boleta): true|string
    {
        if ($boleta->tipo_prestamo !== 'pagos' || $boleta->estatus !== 'PE') {
            return 'La boleta no está vigente en plan de pagos.';
        }

        if ($boleta->bloqueoActivo) {
            return 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo;
        }

        if ($boleta->reporteActivo) {
            return 'La boleta tiene un reporte de extravío activo; no se permite liquidación anticipada.';
        }

        $pagadas = DB::table('calendario_pagos')
            ->where('boleta_id', $boleta->id)
            ->where('estatus', 'PA')
            ->count();

        if ($pagadas < 1) {
            return 'Se requiere al menos 1 pago realizado para liquidación anticipada.';
        }

        return true;
    }

    private function calcularDatosLA(Boleta $boleta): array
    {
        $config = SucursalConfig::first();
        $pendientes = BoletaPago::where('boleta_id', $boleta->id)
            ->where('estatus', 'PE')
            ->orderBy('num_pago')
            ->get();

        $primera = $pendientes->first();
        $futuras = $pendientes->slice(1);
        $hoy = now();

        $diasVencidos = $primera
            ? $this->fechaService->calcularDiasVencidos($primera->fecha_vencimiento, $hoy)
            : 0;
        $recargos = $primera
            ? $this->recargoService->calcular((float) $primera->total, $diasVencidos)
            : 0.00;

        $capitalPrimera = $primera ? (float) $primera->importe : 0.00;
        $interesPrimera = $primera ? (float) $primera->comision : 0.00;

        $capitalFuturo = '0.00';
        $almacenajeFuturo = '0.00';
        $bonificacionIntereses = '0.00';

        foreach ($futuras as $f) {
            $capitalFuturo = bcadd($capitalFuturo, number_format((float) $f->importe, 2, '.', ''), 2);

            $almacenajeCuota = (float) $f->almacenaje;
            if ($almacenajeCuota <= 0 && (float) $f->comision > 0) {
                $desg = $this->calculator->desglosarComision((float) $f->comision, $config);
                $almacenajeCuota = $desg['almacenaje'];
            }

            $almacenajeFuturo = bcadd($almacenajeFuturo, number_format($almacenajeCuota, 2, '.', ''), 2);
            $bonifCuota = bcsub(number_format((float) $f->comision, 2, '.', ''), number_format($almacenajeCuota, 2, '.', ''), 2);
            $bonificacionIntereses = bcadd($bonificacionIntereses, $bonifCuota, 2);
        }

        // SICAe2015: LComision = Round(Sum(PAlmacenaje futuro), 0)
        $penalizacionAlmacenaje = (float) round((float) $almacenajeFuturo, 0);
        $capitalTotal = round($capitalPrimera + (float) $capitalFuturo, 2);
        $totalPagar = round($capitalTotal + $interesPrimera + $recargos + $penalizacionAlmacenaje, 2);

        return [
            'boleta_id' => $boleta->id,
            'cuotas_pendientes' => $pendientes->count(),
            'ultima_cuota' => $pendientes->last()?->num_pago ?? 1,
            'dias_vencidos' => $diasVencidos,
            'recargos' => $recargos,
            'capital_total' => $capitalTotal,
            'interes_primera_cuota' => $interesPrimera,
            'penalizacion_almacenaje' => $penalizacionAlmacenaje,
            'bonificacion_intereses' => (float) $bonificacionIntereses,
            'total_pagar' => $totalPagar,
        ];
    }

    private function normalizarDenominaciones(mixed $denominaciones): mixed
    {
        if (is_string($denominaciones)) {
            $decoded = json_decode($denominaciones, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $denominaciones;
        }

        return $denominaciones;
    }
}
