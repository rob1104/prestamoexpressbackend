<?php

namespace App\Http\Controllers;

use App\Models\ArqueoCaja;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ArqueoCajaController extends Controller
{
    /**
     * Resumen teórico y comparativo del día (equivalente a DameSaldoCaja + SICAECortesBilleteMonedaNacional).
     */
    public function resumen(Request $request)
    {
        $cajaId = (int) $request->input('caja_id', 1);
        $fecha = $request->input('fecha', now()->toDateString());

        $resumen = $this->calcularResumenCaja($cajaId, $fecha);

        $ultimoArqueo = ArqueoCaja::with('user:id,name')
            ->where('caja_id', $cajaId)
            ->where('fecha_arqueo', $fecha)
            ->orderByDesc('contador')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'status' => 'success',
            'data' => array_merge($resumen, [
                'ultimo_arqueo' => $ultimoArqueo,
            ]),
        ]);
    }

    /**
     * Historial de arqueos realizados por caja y rango de fechas.
     */
    public function index(Request $request)
    {
        $query = ArqueoCaja::with(['user:id,name', 'caja'])
            ->orderByDesc('fecha_arqueo')
            ->orderByDesc('contador')
            ->orderByDesc('id');

        if ($request->filled('caja_id')) {
            $query->where('caja_id', (int) $request->input('caja_id'));
        }

        if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
            $query->whereBetween('fecha_arqueo', [
                $request->input('fecha_inicio'),
                $request->input('fecha_fin'),
            ]);
        }

        $arqueos = $query->paginate(25);

        return response()->json([
            'status' => 'success',
            'data' => $arqueos,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'caja_id' => 'required|integer',
            'fecha_arqueo' => 'nullable|date',
            'observaciones' => 'nullable|string|max:200',
            'desglose' => 'required|array',
        ]);

        $cajaId = (int) $request->input('caja_id');
        $fecha = $request->input('fecha_arqueo', now()->toDateString());
        $desglose = $request->input('desglose');

        // Calcular Importe Arqueo incluyendo todas las denominaciones de SICAECortesBilleteMonedaNacional
        $importeArqueo = 0;

        // Billetes: B1000, B500, B200, B100, B50, B20
        $importeArqueo += (int) ($desglose['billetes']['1000'] ?? 0) * 1000;
        $importeArqueo += (int) ($desglose['billetes']['500'] ?? 0) * 500;
        $importeArqueo += (int) ($desglose['billetes']['200'] ?? 0) * 200;
        $importeArqueo += (int) ($desglose['billetes']['100'] ?? 0) * 100;
        $importeArqueo += (int) ($desglose['billetes']['50'] ?? 0) * 50;
        $importeArqueo += (int) ($desglose['billetes']['20'] ?? 0) * 20;

        // Monedas: M100, M50, M20, M10, M5, M2, M1, C50, C20, C10, C01
        $importeArqueo += (int) ($desglose['monedas']['100'] ?? 0) * 100;
        $importeArqueo += (int) ($desglose['monedas']['50'] ?? 0) * 50;
        $importeArqueo += (int) ($desglose['monedas']['20'] ?? 0) * 20;
        $importeArqueo += (int) ($desglose['monedas']['10'] ?? 0) * 10;
        $importeArqueo += (int) ($desglose['monedas']['5'] ?? 0) * 5;
        $importeArqueo += (int) ($desglose['monedas']['2'] ?? 0) * 2;
        $importeArqueo += (int) ($desglose['monedas']['1'] ?? 0) * 1;
        $importeArqueo += (int) ($desglose['monedas']['0_50'] ?? 0) * 0.50;
        $importeArqueo += (int) ($desglose['monedas']['0_20'] ?? 0) * 0.20;
        $importeArqueo += (int) ($desglose['monedas']['0_10'] ?? 0) * 0.10;
        $importeArqueo += (int) ($desglose['monedas']['0_01'] ?? 0) * 0.01;

        $importeArqueo = round($importeArqueo, 2);

        $resumen = $this->calcularResumenCaja($cajaId, $fecha);
        $importeSistema = round((float) $resumen['importe_sistema'], 2);
        $diferencia = round($importeArqueo - $importeSistema, 2);

        $estadoCuadre = abs($diferencia) < 0.01
            ? 'CUADRADO'
            : ($diferencia > 0 ? 'SOBRANTE' : 'FALTANTE');

        $arqueo = ArqueoCaja::create([
            'caja_id' => $cajaId,
            'user_id' => Auth::id() ?? 1,
            'fecha_arqueo' => $fecha,
            'contador' => $resumen['siguiente_contador'],
            'importe_sistema' => $importeSistema,
            'importe_arqueo' => $importeArqueo,
            'diferencia' => $diferencia,
            'fondo_fijo' => $resumen['fondo_fijo'],
            'gastos_por_comprobar' => $resumen['gastos_por_comprobar'],
            'estado_cuadre' => $estadoCuadre,
            'observaciones' => $request->input('observaciones'),
            'desglose' => $desglose,
        ]);

        $arqueo->load('user:id,name');

        return response()->json([
            'message' => 'Arqueo guardado exitosamente',
            'arqueo' => $arqueo,
            'resumen' => $resumen,
        ], 201);
    }

    /**
     * Calcula saldo inicial, entradas/salidas del día, GxC pendientes y contador de corte.
     */
    private function calcularResumenCaja(int $cajaId, string $fecha): array
    {
        $inicioDia = Carbon::parse($fecha)->format('Y-m-d') . ' 00:00:00';
        $finDia = Carbon::parse($fecha)->format('Y-m-d') . ' 23:59:59';

        // 1. Saldo inicial (histórico antes del día)
        $entradasHist = (float) DB::table('pagos')
                ->where('fecha', '<', $inicioDia)
                ->where('estatus', 'A')
                ->where('caja_id', $cajaId)
                ->sum('importe') +
            (float) DB::table('movimientos_cajas')
                ->where('created_at', '<', $inicioDia)
                ->where('tipo', 'ENTRADA')
                ->where('estatus', 'A')
                ->where('caja_id', $cajaId)
                ->whereNull('boleta_id')
                ->sum('monto');

        $salidasHist = (float) DB::table('boletas')
                ->where('fecha_boleta', '<', $inicioDia)
                ->whereNotIn('estatus', ['ANULADO', 'CA'])
                ->selectRaw('COALESCE(SUM(COALESCE(prestamo_original, prestamo)), 0) as total')
                ->value('total') +
            (float) DB::table('movimientos_cajas')
                ->where('created_at', '<', $inicioDia)
                ->where('tipo', 'SALIDA')
                ->where('estatus', 'A')
                ->where('caja_id', $cajaId)
                ->whereNull('boleta_id')
                ->sum('monto');

        $saldoInicial = round($entradasHist - $salidasHist, 2);

        // 2. Entradas del día
        $pagosDia = (float) DB::table('pagos')
            ->whereBetween('fecha', [$inicioDia, $finDia])
            ->where('estatus', 'A')
            ->where('caja_id', $cajaId)
            ->sum('importe');

        $movsDia = DB::table('movimientos_cajas')
            ->whereBetween('created_at', [$inicioDia, $finDia])
            ->where('estatus', 'A')
            ->where('caja_id', $cajaId)
            ->whereNull('boleta_id')
            ->selectRaw("
                COALESCE(SUM(CASE WHEN tipo = 'ENTRADA' AND (categoria_flujo = 'APERTURA' OR observaciones LIKE 'Fondo de caja inicial%') THEN monto ELSE 0 END), 0) as apertura_fondo,
                COALESCE(SUM(CASE WHEN tipo = 'ENTRADA' AND NOT (categoria_flujo = 'APERTURA' OR observaciones LIKE 'Fondo de caja inicial%') THEN monto ELSE 0 END), 0) as entradas_caja,
                COALESCE(SUM(CASE WHEN tipo = 'SALIDA' AND (categoria_flujo = 'GASTO_GENERAL' OR (categoria_flujo IS NULL AND flujo_concepto_id IS NOT NULL)) AND gasto_por_comprobar = 0 THEN monto ELSE 0 END), 0) as gastos_generales,
                COALESCE(SUM(CASE WHEN tipo = 'SALIDA' AND (categoria_flujo = 'GASTO_GENERAL' OR (categoria_flujo IS NULL AND flujo_concepto_id IS NOT NULL)) AND gasto_por_comprobar = 1 THEN monto ELSE 0 END), 0) as gastos_por_comprobar,
                COALESCE(SUM(CASE WHEN tipo = 'SALIDA' AND (categoria_flujo = 'SALIDA_CAJA' OR (categoria_flujo IS NULL AND flujo_concepto_id IS NULL)) THEN monto ELSE 0 END), 0) as salidas_caja
            ")
            ->first();

        $aperturaFondo = round((float) ($movsDia->apertura_fondo ?? 0), 2);
        $entradasCaja = round((float) ($movsDia->entradas_caja ?? 0), 2);
        $totalEntradasDia = round($pagosDia + $entradasCaja + $aperturaFondo, 2);

        // 3. Salidas del día
        $prestamosDia = (float) DB::table('boletas')
            ->whereBetween('fecha_boleta', [$inicioDia, $finDia])
            ->whereNotIn('estatus', ['ANULADO', 'CA'])
            ->selectRaw('COALESCE(SUM(COALESCE(prestamo_original, prestamo)), 0) as total')
            ->value('total');

        $gastosGeneralesDia = round((float) ($movsDia->gastos_generales ?? 0), 2);
        $gxcDia = round((float) ($movsDia->gastos_por_comprobar ?? 0), 2);
        $salidasCajaDia = round((float) ($movsDia->salidas_caja ?? 0), 2);
        $totalSalidasDia = round($prestamosDia + $gastosGeneralesDia + $gxcDia + $salidasCajaDia, 2);

        $importeSistema = round($saldoInicial + $totalEntradasDia - $totalSalidasDia, 2);

        // GxC acumulados pendientes hasta la fecha (informativo como en Sicae0208020102.RPT)
        $gxcAcumulados = (float) DB::table('movimientos_cajas')
            ->where('created_at', '<=', $finDia)
            ->where('tipo', 'SALIDA')
            ->where('estatus', 'A')
            ->where('caja_id', $cajaId)
            ->where('gasto_por_comprobar', 1)
            ->sum('monto');

        $maxContador = (int) ArqueoCaja::where('caja_id', $cajaId)
            ->where('fecha_arqueo', $fecha)
            ->max('contador');

        return [
            'caja_id' => $cajaId,
            'fecha' => $fecha,
            'siguiente_contador' => $maxContador + 1,
            'saldo_inicial' => $saldoInicial,
            'entradas_dia' => [
                'pagos' => round($pagosDia, 2),
                'entradas_caja' => $entradasCaja,
                'apertura_fondo' => $aperturaFondo,
                'total' => $totalEntradasDia,
            ],
            'salidas_dia' => [
                'prestamos' => round($prestamosDia, 2),
                'gastos_generales' => $gastosGeneralesDia,
                'gastos_por_comprobar' => $gxcDia,
                'salidas_caja' => $salidasCajaDia,
                'total' => $totalSalidasDia,
            ],
            'importe_sistema' => $importeSistema,
            'fondo_fijo' => $aperturaFondo,
            'gastos_por_comprobar' => round($gxcAcumulados, 2),
            'saldo_neto_sin_fondo' => round($importeSistema - $aperturaFondo, 2),
        ];
    }
}
