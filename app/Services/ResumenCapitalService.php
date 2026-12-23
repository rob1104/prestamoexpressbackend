<?php

namespace App\Services;

use App\Models\CarteraAjuste;
use App\Models\MovimientosCaja;
use Illuminate\Support\Facades\DB;

class ResumenCapitalService
{
    /**
     * Calcula los valores crudos del sistema (sin ajustes de migración) para el Resumen de Capital.
     */
    public function calcularSistema(): array
    {
        $capitalTrabajo = (float) (DB::table('sucursal_configs')->value('capital_trabajo') ?? 0);

        // Solo movimientos activos (estatus = 'A')
        $totalEntradasCaja = (float) DB::table('movimientos_cajas')
            ->where('tipo', 'ENTRADA')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->sum('monto');
        $totalSalidasCaja = (float) DB::table('movimientos_cajas')
            ->where('tipo', 'SALIDA')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->sum('monto');
        $saldoEnCaja = round($totalEntradasCaja - $totalSalidasCaja, 2);

        // Regla SICAE2015: concepto 35 = Cartera Sistema Anterior (gastos_cartera_pendiente)
        $gastosCarteraPendiente = (float) DB::table('movimientos_cajas')
            ->where('tipo', 'SALIDA')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->where('pagado', false)
            ->where('es_pago_relacionado', false)
            ->where('flujo_concepto_id', 35)
            ->sum('monto');

        // Gastos generales pendientes excluyendo concepto 35
        $gastosPendientes = (float) DB::table('movimientos_cajas')
            ->where('tipo', 'SALIDA')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->where('pagado', false)
            ->where('es_pago_relacionado', false)
            ->whereNull('boleta_id')
            ->where(function ($q) {
                $q->where('categoria_flujo', MovimientosCaja::CATEGORIA_GASTO_GENERAL)
                    ->orWhere(function ($q2) {
                        $q2->whereNull('categoria_flujo')->whereNotNull('flujo_concepto_id');
                    });
            })
            ->where(function ($q) {
                $q->whereNull('flujo_concepto_id')->orWhere('flujo_concepto_id', '!=', 35);
            })
            ->sum('monto');

        $contratosVigentes = (float) DB::table('boletas')->where('estatus', 'PE')->sum('prestamo');

        $comprasJoyeria = (float) DB::table('movimientos_cajas')
            ->where('tipo', 'SALIDA')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->where('observaciones', 'LIKE', '%Compra de Joyería%')
            ->sum('monto');

        $entradasPrestamo = (float) DB::table('pagos')->where('estatus', 'A')->sum('capital');
        $recargos = (float) DB::table('pagos')->where('estatus', 'A')->sum('recargosNormal');
        $almacenaje = (float) DB::table('pagos')->where('estatus', 'A')->sum(DB::raw('interestotal + ivaIC'));

        $ventasAparatos = (float) DB::table('ventas_electronicos_pagos')->where('estatus', 'A')->sum('importe');
        $ventasOro = (float) DB::table('ventas_joyeria_pagos')->where('estatus', 'A')->sum('importe');

        $otrasEntradas = (float) DB::table('movimientos_cajas')
            ->where('tipo', 'ENTRADA')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->whereNotNull('flujo_concepto_id')
            ->sum('monto');

        $abonitos = (float) DB::table('movimientos_cajas')
            ->where('tipo', 'ENTRADA')
            ->where('estatus', MovimientosCaja::ESTATUS_ACTIVO)
            ->where('observaciones', 'LIKE', '%Abonito%')
            ->sum('monto');

        return [
            'capital' => round($capitalTrabajo, 2),
            'gastos_cartera_pendiente' => round($gastosCarteraPendiente, 2),
            'gastos_pendientes_pago' => round($gastosPendientes, 2),
            'saldo_en_caja' => round($saldoEnCaja, 2),
            'contratos_vigentes' => round($contratosVigentes, 2),
            'compras_menores_100' => round($comprasJoyeria, 2),
            'entradas_prestamo' => round($entradasPrestamo, 2),
            'recargos' => round($recargos, 2),
            'almacenaje' => round($almacenaje, 2),
            'venta_aparatos' => round($ventasAparatos, 2),
            'venta_oro' => round($ventasOro, 2),
            'entradas_varias' => round($otrasEntradas, 2),
            'abonitos' => round($abonitos, 2),
            'ajuste_redondeo' => 0.0,
            'ajuste_diferencial' => 0.0,
        ];
    }

    /**
     * Combina valores calculados del sistema + el ajuste global activo de cartera_ajustes.
     */
    public function calcularConAjustes(?CarteraAjuste $ajuste = null): array
    {
        $sistema = $this->calcularSistema();
        $ajuste = $ajuste ?? CarteraAjuste::activoGlobal();

        $deltas = [];
        $final = ['capital' => $sistema['capital']];

        foreach (CarteraAjuste::CAMPOS_RESUMEN as $campo) {
            $d = $ajuste ? (float) ($ajuste->{$campo} ?? 0) : 0.0;
            $deltas[$campo] = round($d, 2);
            $final[$campo] = round($sistema[$campo] + $d, 2);
        }

        $sumaActivos = $final['gastos_cartera_pendiente']
            + $final['gastos_pendientes_pago']
            + $final['saldo_en_caja']
            + $final['contratos_vigentes']
            + $final['compras_menores_100'];

        $sumaPasivos = $final['entradas_prestamo']
            + $final['recargos']
            + $final['almacenaje']
            + $final['venta_aparatos']
            + $final['venta_oro']
            + $final['entradas_varias']
            + $final['abonitos'];

        $capitalCalculado = round($sumaActivos - $sumaPasivos + $final['ajuste_redondeo'] + $final['ajuste_diferencial'], 2);
        $diferencia = round($capitalCalculado - $final['capital'], 2);

        $final['capital_calculado'] = $capitalCalculado;
        $final['diferencia'] = $diferencia;
        $final['saldo_inicial_cartera_capital'] = $ajuste ? round((float) $ajuste->saldo_inicial_cartera_capital, 2) : 0.0;
        $final['saldo_inicial_cartera_comision'] = $ajuste ? round((float) $ajuste->saldo_inicial_cartera_comision, 2) : 0.0;

        return [
            'sistema' => $sistema,
            'deltas' => $deltas,
            'final' => $final,
            'ajuste_activo' => $ajuste,
        ];
    }
}
