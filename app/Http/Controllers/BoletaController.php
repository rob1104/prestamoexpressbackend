<?php

namespace App\Http\Controllers;

use App\Enums\TipoMovimientoPago;
use App\Models\Boleta;
use App\Models\BoletaPago;
use App\Models\BoletaTradicional;
use App\Models\CalendarioPago;
use App\Models\MovimientosCaja;
use App\Models\NotaCredito;
use App\Models\Pago;
use App\Models\Promocion;
use App\Models\SucursalConfig;
use App\Services\FechaVencimientoService;
use App\Services\FinancialCalculatorService;
use App\Services\RecargoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BoletaController extends Controller
{
    public function __construct(
        private readonly FinancialCalculatorService $calculator,
        private readonly FechaVencimientoService $fechaService,
        private readonly RecargoService $recargoService,
    ) {}

    public function index(Request $request)
    {
        $query = Boleta::with(['cliente', 'user']);

        if ($request->filled('search')) {
            $searchTerm = $request->search;
            $query->whereHas('cliente', function ($q) use ($searchTerm) {
                $q->where('nombre', 'LIKE', "%$searchTerm%")
                    ->orWhere('id', 'LIKE', "$searchTerm%");
            });
        }
        if ($request->filled('tipos')) {
            $query->whereIn('tipo_prestamo', $request->tipos);
        }
        if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
            $query->whereBetween('fecha_boleta', [$request->fecha_inicio, $request->fecha_fin]);
        }

        if ($request->filled('folio_exacto')) {
            $query->where('id', $request->folio_exacto);
        }

        $sortBy = $request->input('sortBy', 'id');
        $descending = filter_var($request->input('descending', true), FILTER_VALIDATE_BOOLEAN);
        $direccion = $descending ? 'desc' : 'asc';
        if ($sortBy) {
            $query->orderBy($sortBy, $direccion);
        }

        $rowsPerPage = $request->input('rowsPerPage', 50);
        $rowsPerPage = $rowsPerPage > 0 ? $rowsPerPage : 15;
        $boletas = $query->paginate($rowsPerPage);

        return response()->json($boletas);
    }

    public function downloadPdf($id)
    {
        $boleta = Boleta::with(['cliente', 'partidas', 'tradicional'])->findOrFail($id);
        $sucursal = SucursalConfig::first();
        $pdf = Pdf::loadView('contratoBoleta', compact('boleta', 'sucursal'));
        $pdf->setPaper('legal', 'portrait');

        return $pdf->stream("Contrato_Boleta_Folio_$boleta->id.pdf");
    }

    public function show($id)
    {
        $boleta = Boleta::with(['cliente', 'partidas', 'tradicional', 'categoria', 'bloqueoActivo', 'reporteActivo'])
            ->where('id', $id)
            ->where('tipo_prestamo', 'tradicional')
            ->first();

        if (!$boleta) {
            return response()->json(['message' => 'Folio no encontrado en el sistema tradicional'], 404);
        }

        if ($boleta->estatus !== 'PE') {
            return response()->json(['message' => 'Folio no encontrado o ya liquidado'], 404);
        }

        $pagos = Pago::where('boleta_id', $boleta->id)->get();

        // Cálculo financiero autoritativo server-side para mostrar al cajero
        $tradActual = $boleta->tradicional->where('estatus', 'PE')->sortByDesc('id')->first()
            ?? $boleta->tradicional->sortByDesc('id')->first();

        $fechaVenc = $tradActual?->fecha_vencimiento ?? $boleta->fecha_vencimiento;
        $diasPlazo = (int) ($tradActual?->dias_reales ?? 30);
        $capital = (float) ($tradActual?->capital ?? $boleta->prestamo);
        $interes = (float) ($tradActual?->interes ?? $boleta->comision);

        $diasVencidos = $this->fechaService->calcularDiasVencidos($fechaVenc);
        $recargos = $this->recargoService->calcular($capital + $interes, $diasVencidos);
        $bonificacion = $this->calculator->calcularBonificacionPagoFacil(
            $interes,
            $diasPlazo,
            $fechaVenc,
            (bool) ($boleta->aceptar_pago_facil ?? true)
        );

        return response()->json([
            'boleta' => $boleta,
            'pagos' => $pagos,
            'calculos' => [
                'dias_vencidos' => $diasVencidos,
                'recargos' => $recargos,
                'bonificacion' => $bonificacion,
                'bloqueada' => $boleta->bloqueoActivo !== null,
                'reporte_extravio' => $boleta->reporteActivo !== null,
            ],
        ]);
    }

    public function detalles($id)
    {
        $boleta = Boleta::with(['cliente', 'partidas', 'user', 'categoria'])->findOrFail($id);

        if ($boleta->tipo_prestamo === 'tradicional') {
            $boleta->load(['pagos', 'tradicional' => function ($query) {
                $query->orderBy('id', 'desc');
            }]);
        } elseif ($boleta->tipo_prestamo === 'pagos') {
            $boleta->load(['calendarioPagos' => function ($query) {
                $query->orderBy('num_pago', 'asc');
            }]);
        }

        return response()->json($boleta);
    }

    public function store(Request $request)
    {
        $request->validate([
            'cliente_id'            => 'required|exists:clientes,id',
            'categoria_id'          => 'required',
            'no_bolsa'              => 'required|integer',
            'fecha_boleta'          => 'required|date',
            'fecha_vencimiento'     => 'required',
            'prestamo'              => 'required|numeric|min:1',
            'partidas'              => 'required|array|min:1',
            'fecha_vencimiento_raw' => 'required',
        ]);

        // Validación de cliente boletinado (SICAe2015: 0208010808.frm)
        $cliente = \App\Models\Cliente::find($request->cliente_id);
        if ($cliente && $cliente->boletinado) {
            $user = Auth::user();
            $puedeAutorizar = $user && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['Administrador', 'SUPERVISOR']);
            if (!$request->boolean('autorizado_boletinado') || !$puedeAutorizar) {
                return response()->json([
                    'message' => 'CLIENTE BOLETINADO: ' . ($cliente->motivo_boletinado ?: 'Restringido para nuevos préstamos.') . ' Requiere autorización de Supervisor/Administrador.',
                    'code' => 'CLIENTE_BOLETINADO',
                ], 422);
            }
        }

        try {
            return DB::transaction(function () use ($request) {
                $config = SucursalConfig::first();
                if (!$config) {
                    throw new Exception('No se encontró la configuración de la sucursal.');
                }

                $tipoPrestamo = $request->tipo_prestamo ?? 'tradicional';
                $prestamo = round((float) $request->prestamo, 2);
                $promocion = $request->filled('promocion_id')
                    ? Promocion::find($request->promocion_id)
                    : null;
                $diasRegalo = (int) ($promocion->dias_regalo ?? 0);

                if ($tipoPrestamo === 'pagos' && (int) $request->numero_pagos > 0) {
                    $meses = (int) ($request->meses ?? 1);
                    $periodoId = (int) ($request->periodo_id ?? 4);
                    $tasaMensual = $request->filled('p_interes')
                        ? (float) $request->p_interes
                        : $this->calculator->determinarTasaPagos((int) $request->categoria_id, $prestamo, $meses, $promocion, $config);

                    $calculoPagos = $this->calculator->generarTablaAmortizacion(
                        $prestamo,
                        $meses,
                        $periodoId,
                        $tasaMensual,
                        $request->fecha_boleta,
                        $diasRegalo,
                        $config
                    );

                    $boleta = Boleta::create([
                        'cliente_id'        => $request->cliente_id,
                        'categoria_id'      => $request->categoria_id,
                        'promocion_id'      => $promocion?->id,
                        'user_id'           => Auth::id() ?? 1,
                        'no_bolsa'          => $request->no_bolsa,
                        'tipo_prestamo'     => 'pagos',
                        'meses'             => $meses,
                        'periodo_id'        => $periodoId,
                        'numero_pagos'      => $calculoPagos['numero_pagos'],
                        'prestamo'          => $prestamo,
                        'prestamo_original' => $prestamo,
                        'valor_comercial'   => $calculoPagos['valor_comercial'],
                        'p_interes'         => $calculoPagos['p_interes'],
                        'comision'          => $calculoPagos['comision'],
                        'iva_comision'      => $calculoPagos['iva_comision'],
                        'pago_fijo'         => $calculoPagos['pago_fijo'],
                        'ultimo_pago'       => $calculoPagos['ultimo_pago'],
                        'total_pagar'       => $calculoPagos['total_pagar'],
                        'fecha_boleta'      => $request->fecha_boleta,
                        'fecha_vencimiento' => $calculoPagos['fecha_vencimiento'],
                        'estatus'           => 'PE',
                        'aceptar_pago_facil' => false,
                    ]);

                    $fechasPagos = [];
                    $pagosAPreGenerar = [];
                    $now = now();

                    foreach ($calculoPagos['calendario'] as $cuota) {
                        $fechasPagos[] = [
                            'boleta_id'         => $boleta->id,
                            'num_pago'          => $cuota['num_pago'],
                            'fecha_vencimiento' => $cuota['fecha_vencimiento_raw'],
                            'monto'             => $cuota['pago_requerido'],
                            'estatus'           => 'PE',
                            'created_at'        => $now,
                            'updated_at'        => $now,
                        ];

                        $pagosAPreGenerar[] = [
                            'boleta_id'         => $boleta->id,
                            'num_pago'          => $cuota['num_pago'],
                            'fecha_vencimiento' => $cuota['fecha_vencimiento_raw'],
                            'importe'           => $cuota['capital'],
                            'comision'          => $cuota['comision'],
                            'almacenaje'        => $cuota['desglose']['almacenaje'] ?? 0,
                            'administracion'    => $cuota['desglose']['administracion'] ?? 0,
                            'custodia'          => $cuota['desglose']['custodia'] ?? 0,
                            'interesdividido'   => $cuota['desglose']['interesdividido'] ?? 0,
                            'iva_interes'       => $cuota['desglose']['iva_interes'] ?? 0,
                            'saldo_inicial'     => $cuota['saldo_inicial'] ?? 0,
                            'saldo_final'       => $cuota['saldo_final'] ?? 0,
                            'total'             => $cuota['pago_requerido'],
                            'fecha_pago'        => null,
                            'importe_recibido'  => 0,
                            'cambio'            => 0,
                            'user_id'           => Auth::id() ?? 1,
                            'caja_id'           => $request->caja_id ?? 1,
                            'estatus'           => 'PE',
                            'created_at'        => $now,
                            'updated_at'        => $now,
                        ];
                    }

                    CalendarioPago::insert($fechasPagos);
                    BoletaPago::insert($pagosAPreGenerar);
                } else {
                    $plazoDias = (int) ($request->plazo_dias ?? 30);
                    $tasaManual = $request->filled('p_interes') ? (float) $request->p_interes : null;

                    $calculoTrad = $this->calculator->calcularTradicional(
                        $prestamo,
                        $plazoDias,
                        $request->fecha_boleta,
                        $promocion,
                        $config,
                        $tasaManual
                    );

                    $minPagoFacil = (float) ($config->min_pago_facil ?? 0);
                    $aceptarPagoFacil = $request->has('aceptar_pago_facil')
                        ? (bool) $request->aceptar_pago_facil
                        : ($plazoDias >= 30 && $prestamo >= $minPagoFacil);

                    $boleta = Boleta::create([
                        'cliente_id'         => $request->cliente_id,
                        'categoria_id'       => $request->categoria_id,
                        'promocion_id'       => $promocion?->id,
                        'user_id'            => Auth::id() ?? 1,
                        'no_bolsa'           => $request->no_bolsa,
                        'tipo_prestamo'      => 'tradicional',
                        'meses'              => $request->meses ?? 1,
                        'prestamo'           => $prestamo,
                        'prestamo_original'  => $prestamo,
                        'valor_comercial'    => $calculoTrad['valor_comercial'],
                        'p_interes'          => $calculoTrad['p_interes'],
                        'comision'           => $calculoTrad['comision'],
                        'iva_comision'       => $calculoTrad['iva_comision'],
                        'total_pagar'        => $calculoTrad['total_pagar'],
                        'fecha_boleta'       => $request->fecha_boleta,
                        'fecha_vencimiento'  => $calculoTrad['fecha_vencimiento'],
                        'estatus'            => 'PE',
                        'aceptar_pago_facil' => $aceptarPagoFacil,
                        'numero_pagos'       => null,
                    ]);

                    $desglose = $calculoTrad['desglose'];

                    BoletaTradicional::create([
                        'boleta_id'         => $boleta->id,
                        'refrendo'          => 1,
                        'fecha_vencimiento' => $calculoTrad['fecha_vencimiento'],
                        'dias_reales'       => $plazoDias,
                        'capital'           => $prestamo,
                        'interes'           => $calculoTrad['comision'],
                        'almacenaje'        => $desglose['almacenaje'],
                        'administracion'    => $desglose['administracion'],
                        'custodia'          => $desglose['custodia'],
                        'interesdividido'   => $desglose['interesdividido'],
                        'iva_interes'       => $desglose['iva_interes'],
                        'estatus'           => 'PE',
                        'user_id'           => Auth::id() ?? 1,
                    ]);
                }

                // Guardar el detalle de las prendas
                foreach ($request->partidas as $item) {
                    $boleta->partidas()->create([
                        'tipo'            => $item['tipo'],
                        'subtipo'         => $item['subtipo'],
                        'gramos_cantidad' => $item['gramos_cantidad'],
                        'costo_unitario'  => $item['costo_unitario'],
                        'valor'           => $item['valor'],
                        'descripcion'     => $item['descripcion'] ?? null,
                    ]);
                }

                // Vencimiento inicial
                $boleta->vencimientos()->create([
                    'no_pago'           => 1,
                    'fecha_vencimiento' => $boleta->fecha_vencimiento,
                    'capital'           => $boleta->prestamo,
                    'comision'          => $boleta->comision,
                    'iva_comision'      => $boleta->iva_comision ?? 0,
                    'total'             => $boleta->total_pagar,
                    'estatus'           => 'pendiente',
                    'usuario_id'        => Auth::id() ?? 1,
                ]);

                // Movimiento contable inicial
                $boleta->movimientos()->create([
                    'tipo'              => 'empeño',
                    'capital_original'  => $boleta->prestamo,
                    'comision_original' => $boleta->comision,
                    'importe_pagado'    => 0,
                    'estatus'           => 'aplicado',
                    'usuario_id'        => Auth::id() ?? 1,
                    'fecha_movimiento'  => now(),
                ]);

                $pagos = $boleta->tipo_prestamo === 'tradicional'
                    ? BoletaTradicional::where('boleta_id', $boleta->id)->get()
                    : CalendarioPago::where('boleta_id', $boleta->id)->orderBy('num_pago', 'asc')->get();

                return response()->json([
                    'status'          => 'success',
                    'message'         => 'Boleta generada con éxito',
                    'boleta'          => $boleta->load('partidas', 'cliente', 'user'),
                    'pagos'           => $pagos,
                    'historial_pagos' => $pagos,
                ], 201);
            });
        } catch (Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Error al guardar: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function procesarLiquidacion(Request $request)
    {
        $request->validate([
            'boleta_id'      => 'required|exists:boletas,id',
            'importe_pago'   => 'required|numeric|min:0',
            'recargos'       => 'required|numeric|min:0',
            'dias_vencidos'  => 'required|integer|min:0',
            'total_pagado'   => 'required|numeric|min:0',
            'total_recibido' => 'required|numeric|min:0',
            'bonificacion'   => 'nullable|numeric|min:0',
            'denominaciones' => 'required',
        ]);

        return DB::transaction(function () use ($request) {
            $boleta = Boleta::with(['cliente', 'bloqueoActivo', 'reporteActivo'])
                ->where('id', $request->boleta_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($boleta->tipo_prestamo !== 'tradicional') {
                return response()->json(['message' => 'Esta operación aplica únicamente a boletas tradicionales.'], 422);
            }

            if ($boleta->estatus !== 'PE') {
                return response()->json(['message' => 'Esta boleta ya no está vigente (estatus actual: ' . $boleta->estatus . ').'], 422);
            }

            if ($boleta->bloqueoActivo) {
                return response()->json(['message' => 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo], 422);
            }

            if ($boleta->reporteActivo) {
                return response()->json(['message' => 'La boleta cuenta con un reporte de extravío activo; no se permite liquidar hasta resolverlo.'], 422);
            }

            $trad = BoletaTradicional::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$trad) {
                return response()->json(['message' => 'No se encontró un periodo vigente para liquidar.'], 422);
            }

            $hoy = now();
            $capital = (float) $trad->capital;
            $interes = (float) $trad->interes;
            $diasVencidos = $this->fechaService->calcularDiasVencidos($trad->fecha_vencimiento, $hoy);
            $recargosCalculados = $this->recargoService->calcular($capital + $interes, $diasVencidos);
            $recargos = $request->has('recargos') ? max(0, round((float) $request->recargos, 2)) : $recargosCalculados;

            $bonificacionCalculada = $this->calculator->calcularBonificacionPagoFacil(
                $interes,
                (int) $trad->dias_reales,
                $trad->fecha_vencimiento,
                (bool) ($boleta->aceptar_pago_facil ?? true),
                $hoy
            );
            $bonificacionNC = $bonificacionCalculada;

            $totalCalculado = round($capital + $interes + $recargos - $bonificacionNC, 2);
            $aplicarAbonitos = (bool) $request->input('aplicar_abonitos', true);
            $abonitoService = app(\App\Services\AbonitoService::class);
            $abonitoAplicable = $aplicarAbonitos ? $abonitoService->calcularAplicable($boleta->id, $totalCalculado) : 0.00;
            $efectivoRequerido = round(max(0, $totalCalculado - $abonitoAplicable), 2);
            $totalRecibido = round((float) $request->total_recibido, 2);

            if ($totalRecibido < $efectivoRequerido) {
                return response()->json([
                    'message' => "El monto recibido (\${$totalRecibido}) es menor al efectivo a pagar (\${$efectivoRequerido}).",
                ], 422);
            }

            $cajaId = (int) ($request->caja_id ?? 1);
            $denominaciones = $this->normalizarDenominaciones($request->denominaciones);

            if ($efectivoRequerido > 0) {
                MovimientosCaja::create([
                    'caja_id'       => $cajaId,
                    'boleta_id'     => $boleta->id,
                    'user_id'       => Auth::id(),
                    'tipo'          => 'ENTRADA',
                    'monto'         => $efectivoRequerido,
                    'denominacion'  => $denominaciones,
                    'observaciones' => 'Liquidación Préstamo Tradicional - Boleta #' . $boleta->id
                        . ($abonitoAplicable > 0 ? " (Abonito aplicado: \${$abonitoAplicable})" : ''),
                ]);
            }

            $pagoId = DB::table('pagos')->insertGetId([
                'boleta_id'           => $boleta->id,
                'no_pago'             => $trad->refrendo,
                'fecha'               => $hoy->format('Y-m-d'),
                'tipo_movimiento'     => TipoMovimientoPago::LIQUIDACION->value,
                'prestamo'            => $capital,
                'capital'             => $capital,
                'interestotal'        => $interes,
                'interescapitalizado' => $interes,
                'ivaIC'               => (float) $trad->iva_interes,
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
                    'cantidad_sugerida' => $bonificacionCalculada,
                    'estatus'           => 'aplicado',
                    'caja_id'           => $cajaId,
                    'user_id'           => Auth::id(),
                ]);
            }

            $boleta->update(['estatus' => 'LI']);
            $trad->update(['estatus' => 'LI']);

            $nombreCompleto = trim(
                ($boleta->cliente->nombre ?? 'PÚBLICO GENERAL') . ' ' .
                ($boleta->cliente->apellido_paterno ?? '') . ' ' .
                ($boleta->cliente->apellido_materno ?? '')
            );

            $ticketData = [
                'folio_contrato'  => $boleta->id,
                'numero_refrendo' => $trad->refrendo,
                'no_bolsa'        => $boleta->no_bolsa,
                'prestamo'        => $capital,
                'recargos'        => $recargos,
                'bonificacion'    => $bonificacionNC,
                'total_pagado'    => $totalCalculado,
                'abonito_aplicado'=> $abonitoAplicado,
                'efectivo_pagado' => $efectivoRequerido,
                'recibido'        => $totalRecibido,
                'cambio'          => round($totalRecibido - $efectivoRequerido, 2),
                'cliente'         => [
                    'id'     => $boleta->cliente_id ?? '000',
                    'nombre' => strtoupper($nombreCompleto ?: 'PÚBLICO GENERAL'),
                ],
            ];

            return response()->json([
                'message'     => 'Liquidación procesada correctamente',
                'ticket_data' => $ticketData,
            ]);
        });
    }

    public function procesarAbono(Request $request)
    {
        $request->validate([
            'boleta_id'      => 'required|exists:boletas,id',
            'importe_pago'   => 'required|numeric|min:0',
            'abono_capital'  => 'required|numeric|min:1',
            'recargos'       => 'required|numeric|min:0',
            'dias_vencidos'  => 'required|integer|min:0',
            'total_pagado'   => 'required|numeric|min:0',
            'total_recibido' => 'required|numeric|min:0',
            'denominaciones' => 'required',
        ]);

        return DB::transaction(function () use ($request) {
            $boleta = Boleta::with(['cliente', 'bloqueoActivo', 'reporteActivo'])
                ->where('id', $request->boleta_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($boleta->tipo_prestamo !== 'tradicional') {
                return response()->json(['message' => 'Esta operación aplica únicamente a boletas tradicionales.'], 422);
            }

            if ($boleta->estatus !== 'PE') {
                return response()->json(['message' => 'Esta boleta ya no admite abonos (estatus: ' . $boleta->estatus . ').'], 422);
            }

            if ($boleta->bloqueoActivo) {
                return response()->json(['message' => 'Boleta bloqueada: ' . $boleta->bloqueoActivo->motivo], 422);
            }

            if ($boleta->reporteActivo) {
                return response()->json(['message' => 'La boleta cuenta con un reporte de extravío activo; no se permite abono a capital.'], 422);
            }

            $abonoCapital = round((float) $request->abono_capital, 2);
            if ($abonoCapital >= (float) $boleta->prestamo) {
                return response()->json(['message' => 'El abono debe ser menor al préstamo. Utilice Liquidación.'], 422);
            }

            $ultimoRefrendo = BoletaTradicional::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$ultimoRefrendo) {
                return response()->json(['message' => 'No se encontró un periodo vigente para abonar.'], 422);
            }

            $hoy = now();
            $capitalActual = (float) $ultimoRefrendo->capital;
            $interesActual = (float) $ultimoRefrendo->interes;
            $diasPlazo = (int) ($ultimoRefrendo->dias_reales ?: 30);

            $diasVencidos = $this->fechaService->calcularDiasVencidos($ultimoRefrendo->fecha_vencimiento, $hoy);
            $recargosCalculados = $this->recargoService->calcular($capitalActual + $interesActual, $diasVencidos);
            $recargos = $request->has('recargos') ? max(0, round((float) $request->recargos, 2)) : $recargosCalculados;

            $bonificacionNC = $this->calculator->calcularBonificacionPagoFacil(
                $interesActual,
                $diasPlazo,
                $ultimoRefrendo->fecha_vencimiento,
                (bool) ($boleta->aceptar_pago_facil ?? true),
                $hoy
            );

            $totalCalculado = round($interesActual + $abonoCapital + $recargos - $bonificacionNC, 2);
            $aplicarAbonitos = (bool) $request->input('aplicar_abonitos', true);
            $abonitoService = app(\App\Services\AbonitoService::class);
            $abonitoAplicable = $aplicarAbonitos ? $abonitoService->calcularAplicable($boleta->id, $totalCalculado) : 0.00;
            $efectivoRequerido = round(max(0, $totalCalculado - $abonitoAplicable), 2);
            $totalRecibido = round((float) $request->total_recibido, 2);

            if ($totalRecibido < $efectivoRequerido) {
                return response()->json([
                    'message' => "El monto recibido (\${$totalRecibido}) es menor al efectivo a pagar (\${$efectivoRequerido}).",
                ], 422);
            }

            $cajaId = (int) ($request->caja_id ?? 1);
            $denominaciones = $this->normalizarDenominaciones($request->denominaciones);

            if ($efectivoRequerido > 0) {
                MovimientosCaja::create([
                    'caja_id'       => $cajaId,
                    'boleta_id'     => $boleta->id,
                    'user_id'       => Auth::id(),
                    'tipo'          => 'ENTRADA',
                    'monto'         => $efectivoRequerido,
                    'denominacion'  => $denominaciones,
                    'observaciones' => 'Abono a Capital Préstamo Tradicional - Boleta #' . $boleta->id
                        . ($abonitoAplicable > 0 ? " (Abonito aplicado: \${$abonitoAplicable})" : ''),
                ]);
            }

            $pagoId = DB::table('pagos')->insertGetId([
                'boleta_id'           => $boleta->id,
                'no_pago'             => $ultimoRefrendo->refrendo,
                'fecha'               => $hoy->format('Y-m-d'),
                'tipo_movimiento'     => TipoMovimientoPago::ABONO_CAPITAL->value,
                'prestamo'            => $capitalActual,
                'capital'             => $abonoCapital,
                'interestotal'        => $interesActual,
                'interescapitalizado' => $interesActual,
                'ivaIC'               => (float) $ultimoRefrendo->iva_interes,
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

            // Recalcular nuevo saldo y comisión con bcmath (conservando prestamo_original intacto)
            $nuevoPrestamo = (float) bcsub(
                number_format($capitalActual, 2, '.', ''),
                number_format($abonoCapital, 2, '.', ''),
                2
            );
            $nuevaComisionTotal = round(
                (float) bcmul(
                    number_format($nuevoPrestamo, 2, '.', ''),
                    bcdiv((string) $boleta->p_interes, '100', 8),
                    6
                ),
                2
            );

            $config = SucursalConfig::first();
            $desglose = $this->calculator->desglosarComision($nuevaComisionTotal, $config);
            $nuevaFechaVenc = $this->fechaService->calcularFechaVencimientoTradicional($hoy, $diasPlazo);
            $nuevaFechaStr = $nuevaFechaVenc->format('Y-m-d');

            $boleta->update([
                'prestamo'          => $nuevoPrestamo,
                'comision'          => $nuevaComisionTotal,
                'total_pagar'       => round($nuevoPrestamo + $nuevaComisionTotal, 2),
                'fecha_vencimiento' => $nuevaFechaStr,
            ]);

            $ultimoRefrendo->update(['estatus' => 'PA']);

            BoletaTradicional::create([
                'boleta_id'         => $boleta->id,
                'refrendo'          => $ultimoRefrendo->refrendo + 1,
                'fecha_vencimiento' => $nuevaFechaStr,
                'dias_reales'       => $diasPlazo,
                'capital'           => $nuevoPrestamo,
                'interes'           => $nuevaComisionTotal,
                'almacenaje'        => $desglose['almacenaje'],
                'administracion'    => $desglose['administracion'],
                'custodia'          => $desglose['custodia'],
                'interesdividido'   => $desglose['interesdividido'],
                'iva_interes'       => $desglose['iva_interes'],
                'estatus'           => 'PE',
                'user_id'           => Auth::id(),
            ]);

            $nombreCompleto = trim(($boleta->cliente->nombre ?? 'PÚBLICO') . ' ' . ($boleta->cliente->apellido_paterno ?? ''));

            return response()->json([
                'message'     => 'Abono procesado correctamente',
                'ticket_data' => [
                    'folio_contrato'    => $boleta->id,
                    'numero_refrendo'   => $ultimoRefrendo->refrendo,
                    'no_bolsa'          => $boleta->no_bolsa,
                    'prestamo'          => $nuevoPrestamo,
                    'recargos'          => $recargos,
                    'bonificacion'      => $bonificacionNC,
                    'total_pagado'      => $totalCalculado,
                    'recibido'          => $totalRecibido,
                    'cambio'            => round($totalRecibido - $totalCalculado, 2),
                    'fecha_vencimiento' => $nuevaFechaStr,
                    'cliente'           => ['id' => $boleta->cliente_id, 'nombre' => strtoupper($nombreCompleto)],
                ],
            ]);
        });
    }

    public function cancelar(Request $request, $id)
    {
        $request->validate([
            'motivo' => 'required|string|max:1000',
        ]);

        return DB::transaction(function () use ($request, $id) {
            $boleta = Boleta::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($boleta->estatus === 'CA') {
                return response()->json(['message' => 'La boleta ya se encuentra cancelada'], 422);
            }

            if (in_array($boleta->estatus, ['LI', 'EN', 'CV'])) {
                return response()->json(['message' => 'No se puede cancelar una boleta liquidada o enajenada'], 422);
            }

            $motivo = $request->input('motivo');
            $hoy = now();

            $boleta->update([
                'estatus'            => 'CA',
                'motivo_cancelacion' => $motivo,
                'cancelada_at'       => $hoy,
            ]);

            // Cancelar periodos / calendario / pagos asociados sin borrar historial
            BoletaTradicional::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->update([
                    'estatus'            => 'CA',
                    'user_cancel_id'     => Auth::id(),
                    'fecha_cancelacion'  => $hoy,
                    'motivo_cancelacion' => $motivo,
                ]);

            DB::table('calendario_pagos')
                ->where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->update(['estatus' => 'CA', 'updated_at' => $hoy]);

            BoletaPago::where('boleta_id', $boleta->id)
                ->where('estatus', 'PE')
                ->update([
                    'estatus'                => 'CA',
                    'usuario_cancelacion_id' => Auth::id(),
                    'fecha_cancelacion'      => $hoy,
                    'motivo_cancelacion'     => $motivo,
                ]);

            // Si ya se había entregado efectivo en caja por este empeño, registrar devolución compensatoria
            $salidaPrestamo = MovimientosCaja::where('boleta_id', $boleta->id)
                ->where('tipo', 'SALIDA')
                ->first();

            if ($salidaPrestamo) {
                MovimientosCaja::create([
                    'caja_id'       => $salidaPrestamo->caja_id ?? 1,
                    'boleta_id'     => $boleta->id,
                    'user_id'       => Auth::id(),
                    'tipo'          => 'ENTRADA',
                    'monto'         => (float) ($boleta->prestamo_original ?? $boleta->prestamo),
                    'observaciones' => "Reverso por cancelación de boleta #{$boleta->id} ({$motivo})",
                ]);
            }

            return response()->json(['message' => 'Boleta cancelada exitosamente', 'boleta' => $boleta]);
        });
    }

    /**
     * Simulador de Cálculo de Pagos a Futuro (SICAe2015: SisCasaEmpeño030504.frm).
     */
    public function simular(Request $request)
    {
        $validated = $request->validate([
            'tipo_prestamo' => 'required|in:tradicional,pagos',
            'prestamo' => 'required|numeric|min:1',
            'categoria_id' => 'nullable|integer',
            'fecha_boleta' => 'nullable|date',
            'plazo_dias' => 'nullable|integer|in:1,7,15,30',
            'meses' => 'nullable|integer|min:1|max:12',
            'periodo_id' => 'nullable|integer|in:1,2,3,4',
            'promocion_id' => 'nullable|exists:promocions,id',
        ]);

        $config = SucursalConfig::first();
        $fecha = $validated['fecha_boleta'] ?? now()->toDateString();
        $promocion = !empty($validated['promocion_id']) ? Promocion::find($validated['promocion_id']) : null;

        if ($validated['tipo_prestamo'] === 'tradicional') {
            $plazoDias = (int) ($validated['plazo_dias'] ?? 30);
            $resultado = $this->calculator->calcularTradicional(
                (float) $validated['prestamo'],
                $plazoDias,
                $fecha,
                $promocion,
                $config
            );

            // Escenarios Pago Fácil (15, 21 y 30 días)
            $resultado['pago_facil'] = $plazoDias >= 30 ? [
                ['dias' => 15, 'fecha' => $this->fechaService->calcularFechaVencimientoTradicional($fecha, 15)->format('Y-m-d'), 'monto' => round($resultado['prestamo'] + ($resultado['comision'] * 0.50), 2)],
                ['dias' => 21, 'fecha' => $this->fechaService->calcularFechaVencimientoTradicional($fecha, 21)->format('Y-m-d'), 'monto' => round($resultado['prestamo'] + ($resultado['comision'] * 0.75), 2)],
                ['dias' => 30, 'fecha' => $resultado['fecha_vencimiento'], 'monto' => $resultado['total_pagar']],
            ] : [];

            return response()->json($resultado);
        }

        $meses = (int) ($validated['meses'] ?? 3);
        $periodoId = (int) ($validated['periodo_id'] ?? 4);
        $categoriaId = (int) ($validated['categoria_id'] ?? 1);
        $tasaMensual = $this->calculator->determinarTasaPagos($categoriaId, (float) $validated['prestamo'], $meses, $promocion, $config);
        $diasRegalo = (int) ($promocion->dias_regalo ?? 0);

        $resultado = $this->calculator->generarTablaAmortizacion(
            (float) $validated['prestamo'],
            $meses,
            $periodoId,
            $tasaMensual,
            $fecha,
            $diasRegalo,
            $config
        );

        return response()->json($resultado);
    }

    /**
     * Copiar una boleta existente a un nuevo folio vigente (SICAe2015: 0208010101).
     */
    public function copiar(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $origen = Boleta::with(['partidas', 'cliente'])->findOrFail($id);
            $hoy = now();
            $config = SucursalConfig::first();
            $userId = Auth::id() ?? 1;
            $capital = (float) ($request->input('prestamo') ?: $origen->prestamo);
            $cajaId = (int) $request->input('caja_id', 1);

            if ($origen->tipo_prestamo === 'pagos') {
                $meses = (int) ($request->input('meses') ?: ($origen->meses ?: 3));
                $periodoId = (int) ($request->input('periodo_id') ?: ($origen->periodo_id ?: 4));
                $tasa = $this->calculator->determinarTasaPagos($origen->categoria_id, $capital, $meses, null, $config);
                $tabla = $this->calculator->generarTablaAmortizacion($capital, $meses, $periodoId, $tasa, $hoy, 0, $config);

                $nueva = Boleta::create([
                    'cliente_id' => $origen->cliente_id,
                    'categoria_id' => $origen->categoria_id,
                    'user_id' => $userId,
                    'no_bolsa' => $origen->no_bolsa,
                    'tipo_prestamo' => 'pagos',
                    'meses' => $meses,
                    'periodo_id' => $periodoId,
                    'prestamo' => $capital,
                    'prestamo_original' => $capital,
                    'valor_comercial' => $tabla['valor_comercial'],
                    'p_interes' => $tabla['p_interes'],
                    'comision' => $tabla['comision'],
                    'iva_comision' => $tabla['iva_comision'],
                    'total_pagar' => $tabla['total_pagar'],
                    'fecha_boleta' => $hoy->format('Y-m-d'),
                    'fecha_vencimiento' => $tabla['fecha_vencimiento'],
                    'estatus' => 'PE',
                    'aceptar_pago_facil' => true,
                ]);

                foreach ($tabla['calendario'] as $cuota) {
                    DB::table('calendario_pagos')->insert([
                        'boleta_id' => $nueva->id,
                        'num_pago' => $cuota['num_pago'],
                        'fecha_vencimiento' => $cuota['fecha_vencimiento_raw'],
                        'monto' => $cuota['pago_requerido'],
                        'estatus' => 'PE',
                        'created_at' => $hoy,
                        'updated_at' => $hoy,
                    ]);

                    BoletaPago::create([
                        'boleta_id' => $nueva->id,
                        'num_pago' => $cuota['num_pago'],
                        'fecha_vencimiento' => $cuota['fecha_vencimiento_raw'],
                        'saldo_inicial' => $cuota['saldo_inicial'],
                        'importe' => $cuota['capital'],
                        'comision' => $cuota['comision'],
                        'total' => $cuota['pago_requerido'],
                        'saldo_final' => $cuota['saldo_final'],
                        'almacenaje' => $cuota['desglose']['almacenaje'],
                        'administracion' => $cuota['desglose']['administracion'],
                        'custodia' => $cuota['desglose']['custodia'],
                        'interesdividido' => $cuota['desglose']['interesdividido'],
                        'iva_interes' => $cuota['desglose']['iva_interes'],
                        'estatus' => 'PE',
                        'user_id' => $userId,
                    ]);
                }
            } else {
                $plazoDias = (int) $request->input('plazo_dias', 30);
                $calc = $this->calculator->calcularTradicional($capital, $plazoDias, $hoy, null, $config);

                $nueva = Boleta::create([
                    'cliente_id' => $origen->cliente_id,
                    'categoria_id' => $origen->categoria_id,
                    'user_id' => $userId,
                    'no_bolsa' => $origen->no_bolsa,
                    'tipo_prestamo' => 'tradicional',
                    'meses' => 1,
                    'prestamo' => $capital,
                    'prestamo_original' => $capital,
                    'valor_comercial' => $calc['valor_comercial'],
                    'p_interes' => $calc['p_interes'],
                    'comision' => $calc['comision'],
                    'iva_comision' => $calc['iva_comision'],
                    'total_pagar' => $calc['total_pagar'],
                    'fecha_boleta' => $hoy->format('Y-m-d'),
                    'fecha_vencimiento' => $calc['fecha_vencimiento'],
                    'estatus' => 'PE',
                    'aceptar_pago_facil' => true,
                ]);

                $desglose = $calc['desglose'];
                BoletaTradicional::create([
                    'boleta_id' => $nueva->id,
                    'refrendo' => 1,
                    'fecha_vencimiento' => $calc['fecha_vencimiento'],
                    'dias_reales' => $plazoDias,
                    'capital' => $capital,
                    'interes' => $calc['comision'],
                    'almacenaje' => $desglose['almacenaje'],
                    'administracion' => $desglose['administracion'],
                    'custodia' => $desglose['custodia'],
                    'interesdividido' => $desglose['interesdividido'],
                    'iva_interes' => $desglose['iva_interes'],
                    'estatus' => 'PE',
                    'user_id' => $userId,
                ]);
            }

            foreach ($origen->partidas as $p) {
                $nueva->partidas()->create([
                    'tipo' => $p->tipo,
                    'subtipo' => $p->subtipo,
                    'gramos_cantidad' => $p->gramos_cantidad,
                    'costo_unitario' => $p->costo_unitario,
                    'valor' => $p->valor,
                    'descripcion' => $p->descripcion,
                ]);
            }

            MovimientosCaja::create([
                'caja_id' => $cajaId,
                'boleta_id' => $nueva->id,
                'user_id' => $userId,
                'tipo' => 'SALIDA',
                'categoria_flujo' => MovimientosCaja::CATEGORIA_PRESTAMO,
                'monto' => $capital,
                'observaciones' => "Nuevo folio copiado desde Boleta #{$origen->id}",
            ]);

            return response()->json([
                'message' => "Folio copiado correctamente (#{$origen->id} → #{$nueva->id}).",
                'boleta_origen_id' => $origen->id,
                'boleta_nueva' => $nueva->load('partidas'),
            ], 201);
        });
    }

    /**
     * Resumen unificado de comprobantes para reimpresión de tickets (SICAe2015: 02080107XX).
     */
    public function ticketResumen($id)
    {
        $boleta = Boleta::with(['cliente', 'partidas', 'categoria', 'reporteActivo'])->findOrFail($id);
        $sucursal = SucursalConfig::first();
        $ultimoPago = DB::table('pagos')
            ->where('boleta_id', $boleta->id)
            ->orderByDesc('id')
            ->first();
        $abonitos = DB::table('abonitos')
            ->where('boleta_id', $boleta->id)
            ->orderByDesc('id')
            ->get();
        $plazos = DB::table('boleta_plazos')
            ->where('boleta_id', $boleta->id)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'sucursal' => $sucursal,
            'boleta' => $boleta,
            'ultimo_pago' => $ultimoPago,
            'abonitos' => $abonitos,
            'plazos' => $plazos,
            'reporte_extravio' => $boleta->reporteActivo,
        ]);
    }

    /**
     * Evita doble serialización JSON cuando el frontend envía string JSON
     * y MovimientosCaja tiene cast 'denominacion' => 'array'.
     */
    private function normalizarDenominaciones(mixed $denominaciones): mixed
    {
        if (is_string($denominaciones)) {
            $decoded = json_decode($denominaciones, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $denominaciones;
        }

        return $denominaciones;
    }
}
