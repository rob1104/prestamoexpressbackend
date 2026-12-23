<?php

namespace App\Http\Controllers;

use App\Models\SucursalConfig;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Genera reportes PDF con diseño idéntico a Crystal Reports de SICAe2015:
 * - Sicae0208020101-130.RPT: MOVIMIENTOS (GASTOS GENERALES)
 * - Sicae0208020101-132.RPT: MOVIMIENTOS (ENTRADAS A CAJA)
 * - Sicae0208020101-134.RPT: MOVIMIENTOS (SALIDAS DE CAJA)
 * - Sicae0208020115.RPT: ENTRADAS DE PRÉSTAMOS POR PAGAR
 */
class ReporteCorteVb6Controller extends Controller
{
    public function movimientosFlujoPdf(Request $request)
    {
        $tipo = $request->input('tipo', 'gastos_generales');
        $f1 = $request->input('fecha_inicio', now()->toDateString());
        $f2 = $request->input('fecha_fin', $f1);
        $fechaInicio = $f1 . ' 00:00:00';
        $fechaFin = $f2 . ' 23:59:59';

        $sucursal = SucursalConfig::first();

        $meta = match ($tipo) {
            'entradas_caja' => [
                'titulo' => 'MOVIMIENTOS - ENTRADAS A CAJA',
                'rpt' => 'Sicae0208020101-132.RPT',
                'tipo_caja' => 'ENTRADA',
                'archivo' => "Movimientos_Entradas_Caja_{$f1}.pdf",
            ],
            'salidas_caja' => [
                'titulo' => 'MOVIMIENTOS - SALIDAS DE CAJA',
                'rpt' => 'Sicae0208020101-134.RPT',
                'tipo_caja' => 'SALIDA',
                'archivo' => "Movimientos_Salidas_Caja_{$f1}.pdf",
            ],
            default => [
                'titulo' => 'MOVIMIENTOS - GASTOS GENERALES',
                'rpt' => 'Sicae0208020101-130.RPT',
                'tipo_caja' => 'SALIDA',
                'archivo' => "Movimientos_Gastos_Generales_{$f1}.pdf",
            ],
        };

        $query = DB::table('movimientos_cajas as m')
            ->leftJoin('flujo_conceptos as c', 'm.flujo_concepto_id', '=', 'c.id')
            ->leftJoin('users as u', 'm.user_id', '=', 'u.id')
            ->whereBetween('m.created_at', [$fechaInicio, $fechaFin])
            ->where('m.tipo', $meta['tipo_caja'])
            ->where('m.estatus', 'A')
            ->whereNull('m.boleta_id')
            ->where('m.monto', '>', 0);

        if ($tipo === 'gastos_generales') {
            $query->where(function ($q) {
                $q->where('m.categoria_flujo', 'GASTO_GENERAL')
                    ->orWhere(function ($q2) {
                        $q2->whereNull('m.categoria_flujo')->whereNotNull('m.flujo_concepto_id');
                    });
            });
        } elseif ($tipo === 'salidas_caja') {
            $query->where(function ($q) {
                $q->where('m.categoria_flujo', 'SALIDA_CAJA')
                    ->orWhere(function ($q2) {
                        $q2->whereNull('m.categoria_flujo')->whereNull('m.flujo_concepto_id');
                    });
            });
        } elseif ($tipo === 'entradas_caja') {
            $query->where(function ($q) {
                $q->where('m.categoria_flujo', 'ENTRADA_CAJA')
                    ->orWhereNull('m.categoria_flujo');
            });
        }

        $filas = $query->select(
            'm.id as folio',
            'm.created_at',
            'm.monto as importe',
            'm.observaciones',
            'm.recibido_por',
            'm.entregado_por',
            'm.autorizado_por',
            DB::raw("COALESCE(c.nombre, 'MOVIMIENTO GENERAL') as concepto"),
            DB::raw("COALESCE(u.name, 'SISTEMA') as usuario")
        )->orderBy('c.nombre')->orderBy('m.id')->get();

        $agrupados = $filas->groupBy('concepto');
        $granTotal = (float) $filas->sum('importe');

        $pdf = Pdf::loadView('reportes.vb6_movimientos_flujo', [
            'sucursal' => $sucursal,
            'titulo' => $meta['titulo'],
            'rpt' => $meta['rpt'],
            'rango' => 'DEL ' . strtoupper($this->formatoFechaSicae($f1)) . ' AL ' . strtoupper($this->formatoFechaSicae($f2)),
            'fechaImpresion' => strtoupper($this->formatoFechaSicae(now()->toDateString())),
            'horaImpresion' => strtolower(now()->format('h:ia')),
            'agrupados' => $agrupados,
            'granTotal' => $granTotal,
            'totalRegistros' => $filas->count(),
        ])->setPaper('letter', 'portrait');

        return $pdf->stream($meta['archivo']);
    }

    /**
     * Sicae0208020115.RPT — ENTRADAS DE PRÉSTAMOS POR PAGAR.
     */
    public function entradasPrestamosPdf(Request $request)
    {
        $f1 = $request->input('fecha_inicio', now()->toDateString());
        $f2 = $request->input('fecha_fin', $f1);
        $estatus = strtoupper($request->input('estatus', 'NO PAGADOS'));
        $sucursal = SucursalConfig::first();

        $query = DB::table('movimientos_cajas as m')
            ->leftJoin('flujo_conceptos as c', 'm.flujo_concepto_id', '=', 'c.id')
            ->where('m.tipo', 'ENTRADA')
            ->where('m.estatus', 'A')
            ->where('m.es_pago_relacionado', 0)
            ->whereNull('m.boleta_id')
            ->where('m.monto', '>', 0)
            ->where(function ($q) {
                $q->where('c.nombre', 'LIKE', '%PRESTAMO%')
                    ->orWhere('m.observaciones', 'LIKE', '%PRESTAMO%');
            });

        // Regla SICAe2015: en PAGADOS filtra rango de fechas y pagado=1; en NO PAGADOS muestra todos los pendientes hasta f2
        if ($estatus === 'PAGADOS') {
            $query->whereBetween('m.created_at', [$f1 . ' 00:00:00', $f2 . ' 23:59:59'])
                ->where('m.pagado', 1);
        } else {
            $query->where('m.created_at', '<=', $f2 . ' 23:59:59')
                ->where('m.pagado', 0);
        }

        $filas = $query->select(
            'm.id as folio',
            'm.created_at',
            'm.observaciones as observacion',
            'm.monto as importe',
            DB::raw("COALESCE(c.nombre, 'ENTRADAS DE PRESTAMOS POR PAGAR') as clasificacion")
        )->orderBy('c.nombre')->orderBy('m.id')->get();

        $agrupaciones = $filas->groupBy('clasificacion')->map(function ($items, $clasificacion) {
            return [
                'clasificacion' => $clasificacion,
                'movimientos' => $items->map(fn ($r) => [
                    'folio' => $r->folio,
                    'fecha' => $this->formatoFechaSicae(substr((string) $r->created_at, 0, 10)),
                    'observacion' => $r->observacion ?: '-',
                    'importe' => (float) $r->importe,
                ])->values(),
                'total_clasificacion' => (float) $items->sum('importe'),
            ];
        })->values();

        $granTotal = (float) $filas->sum('importe');

        $pdf = Pdf::loadView('reportes.vb6_entradas_prestamos', [
            'sucursal' => $sucursal,
            'rango' => 'DEL ' . strtoupper($this->formatoFechaSicae($f1)) . ' AL ' . strtoupper($this->formatoFechaSicae($f2)),
            'estatus' => $estatus,
            'fechaImpresion' => strtoupper($this->formatoFechaSicae(now()->toDateString())),
            'horaImpresion' => strtolower(now()->format('h:ia')),
            'agrupaciones' => $agrupaciones,
            'gran_total' => $granTotal,
        ])->setPaper('letter', 'portrait');

        return $pdf->stream("Entradas_Prestamos_Por_Pagar_{$f1}.pdf");
    }

    private function formatoFechaSicae(string $fecha): string
    {
        $meses = [
            '01' => 'ene', '02' => 'feb', '03' => 'mar', '04' => 'abr',
            '05' => 'may', '06' => 'jun', '07' => 'jul', '08' => 'ago',
            '09' => 'sep', '10' => 'oct', '11' => 'nov', '12' => 'dic',
        ];
        $c = Carbon::parse($fecha);

        return $c->format('d') . '-' . ($meses[$c->format('m')] ?? 'ene') . '-' . $c->format('Y');
    }
}
