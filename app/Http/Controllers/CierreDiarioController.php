<?php

namespace App\Http\Controllers;

use App\Models\CierreDiario;
use App\Models\SucursalConfig;
use App\Services\CierreService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class CierreDiarioController extends Controller
{
    public function status()
    {
        $status = CierreService::checkStatus();
        return response()->json($status);
    }

    public function historial(Request $request)
    {
        $limit = (int) $request->input('limit', 60);
        $cierres = CierreDiario::orderByDesc('fecha_cierre')
            ->limit($limit)
            ->get();

        return response()->json($cierres);
    }

    public function ejecutarCierreManualmente(Request $request)
    {
        try {
            $fecha = $request->input('fecha');
            $resultado = CierreService::ejecutarCierreManualmente($fecha);

            // Adjuntar inmediatamente las 7 URLs firmadas de descarga de reportes del corte
            if (!empty($resultado['fecha_corte'])) {
                $resultado['reportes'] = $this->generarPaqueteUrls($resultado['fecha_corte']);
            }

            return response()->json($resultado);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Genera las 7 URLs firmadas para descargar el paquete oficial de reportes VB6 de un día de corte.
     */
    public function reportesUrls(Request $request)
    {
        $fecha = $request->input('fecha', now()->toDateString());

        return response()->json([
            'fecha' => $fecha,
            'reportes' => $this->generarPaqueteUrls($fecha),
        ]);
    }

    public function regresarCierre(Request $request)
    {
        $validated = $request->validate([
            'motivo' => 'required|string|min:3|max:200',
        ]);

        try {
            $resultado = CierreService::regresarUltimoCierre($validated['motivo']);
            return response()->json($resultado);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function generarPaqueteUrls(string $fecha): array
    {
        $config = SucursalConfig::first();
        $diasAdj = (int) ($config->dias_adjudicar ?? 15);
        $expira = now()->addMinutes(30);

        return [
            [
                'key' => 'cartera',
                'titulo' => 'CARTERA',
                'codigo_vb6' => 'Sicae0208020103.RPT',
                'descripcion' => 'Reporte de Cartera (3 páginas: Resumen, Pagos vs Tradicional y Resumen de Capital)',
                'url' => URL::temporarySignedRoute('reportes.cartera.pdf', $expira, [
                    'fecha' => $fecha,
                    'dias_adjudicar' => $diasAdj,
                ]),
            ],
            [
                'key' => 'flujo_caja',
                'titulo' => 'FLUJO DE CAJA GENERAL CORPORATIVO',
                'codigo_vb6' => 'Sicae0208020102.RPT',
                'descripcion' => 'Corte de Moneda Nacional, Entradas/Salidas, Corte de Dólares y Arqueo Final',
                'url' => URL::temporarySignedRoute('reporte.flujocaja.pdf', $expira, [
                    'fecha_inicio' => $fecha,
                    'fecha_fin' => $fecha,
                    'caja_id' => 1,
                ]),
            ],
            [
                'key' => 'movimientos_gastos_generales',
                'titulo' => 'MOVIMIENTOS (GASTOS GENERALES)',
                'codigo_vb6' => 'Sicae0208020101-130.RPT',
                'descripcion' => 'Detalle de gastos generales del día con concepto, observación y firmas',
                'url' => URL::temporarySignedRoute('reportes.corte.movimientos_flujo.pdf', $expira, [
                    'tipo' => 'gastos_generales',
                    'fecha_inicio' => $fecha,
                    'fecha_fin' => $fecha,
                ]),
            ],
            [
                'key' => 'movimientos_entradas_caja',
                'titulo' => 'MOVIMIENTOS (ENTRADAS DE CAJA)',
                'codigo_vb6' => 'Sicae0208020101-132.RPT',
                'descripcion' => 'Detalle de entradas manuales a caja del día con concepto y firmas',
                'url' => URL::temporarySignedRoute('reportes.corte.movimientos_flujo.pdf', $expira, [
                    'tipo' => 'entradas_caja',
                    'fecha_inicio' => $fecha,
                    'fecha_fin' => $fecha,
                ]),
            ],
            [
                'key' => 'movimientos_salidas_caja',
                'titulo' => 'MOVIMIENTOS (SALIDAS DE CAJA)',
                'codigo_vb6' => 'Sicae0208020101-134.RPT',
                'descripcion' => 'Detalle de salidas manuales de caja del día con concepto y firmas',
                'url' => URL::temporarySignedRoute('reportes.corte.movimientos_flujo.pdf', $expira, [
                    'tipo' => 'salidas_caja',
                    'fecha_inicio' => $fecha,
                    'fecha_fin' => $fecha,
                ]),
            ],
            [
                'key' => 'gastos_pendientes',
                'titulo' => 'GASTOS PENDIENTES DE PAGO',
                'codigo_vb6' => 'Sicae0208020108.RPT',
                'descripcion' => 'Gastos acumulados pendientes de pago agrupados por clasificación al corte',
                'url' => URL::temporarySignedRoute('reportes.gastos-pendientes.pdf', $expira, [
                    'fecha_corte' => $fecha,
                ]),
            ],
            [
                'key' => 'entradas_prestamos_por_pagar',
                'titulo' => 'ENTRADAS DE PRÉSTAMOS POR PAGAR',
                'codigo_vb6' => 'Sicae0208020115.RPT',
                'descripcion' => 'Entradas de préstamos por pagar (No Pagados / Pagados) agrupadas por concepto',
                'url' => URL::temporarySignedRoute('reportes.corte.entradas_prestamos.pdf', $expira, [
                    'fecha_inicio' => $fecha,
                    'fecha_fin' => $fecha,
                    'estatus' => 'NO PAGADOS',
                ]),
            ],
        ];
    }
}
